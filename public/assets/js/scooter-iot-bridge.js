(function () {
    const SERVICE_UUID = '7b6a1000-2f6d-4e7f-9b2e-30a0bbd80101';
    const COMMAND_UUID = '7b6a1001-2f6d-4e7f-9b2e-30a0bbd80101';
    const TELEMETRY_UUID = '7b6a1002-2f6d-4e7f-9b2e-30a0bbd80101';
    const textDecoder = new TextDecoder();
    const MIN_ASSIGN_BATTERY_PERCENT = 10;
    const LIVE_STATS_INTERVAL_MS = 60000;
    // In the background a scooter's readings can be 30-40 seconds apart, and the
    // server clears the count after 2 minutes without a report.
    const HIDDEN_REPORT_INTERVAL_MS = 30000;
    const HIDDEN_SEEN_MS = 120000;

    let webDevice = null;
    let commandCharacteristic = null;
    let telemetryCharacteristic = null;
    let activeScooterId = '';
    let pendingSubmit = null;
    let activeForm = null;
    let latestTelemetry = null;
    const nearbyScooters = new Map();
    const latestTelemetryByScooter = new Map();
    let liveStatsTimer = null;
    let liveStatsReportTimeout = null;
    let lastLiveStatsReportAt = 0;
    let hiddenReportRequest = null;
    let listeningSince = Date.now();
    let nearbyScanKeepAliveTimer = null;
    const NEARBY_SCAN_RESTART_MS = 25000;
    let bluetoothEnablePrompted = false;
    const BLUETOOTH_GATE_DISMISSED_KEY = 'rydozBluetoothGateDismissed';
    let bluetoothGateDismissed = window.localStorage?.getItem(BLUETOOTH_GATE_DISMISSED_KEY) === '1';

    // Error codes returned by the Android app's Bluetooth bridge.
    const NATIVE_BLE_ERRORS = {
        bluetooth_off: 'Turn on Bluetooth to continue.',
        nearby_permission: 'Allow Nearby devices permission in phone settings, then try again.',
        scan_permission: 'Allow Bluetooth permission in phone settings, then try again.',
        permission_denied: 'Allow Nearby devices permission in phone settings, then try again.',
        location_permission: 'Allow Location permission in phone settings, then try again.',
        background_location: 'Set Location permission to "Allow all the time" in phone settings, then try again.',
        scan_cooldown: 'Please wait 30 seconds, then try again.',
        service_start_failed: 'Could not start Bluetooth. Close the app, open it again and retry.',
        invalid_mac: 'Could not connect to this scooter.',
        not_visible: 'Open the app and try again.',
    };

    function setStatus(form, message, state) {
        const status = form?.querySelector('[data-iot-status]');

        if (!status) {
            return;
        }

        status.textContent = message;
        status.dataset.state = state || 'idle';
    }

    function iotSubmitButtons(form) {
        return Array.from(form?.querySelectorAll('button[type="submit"], input[type="submit"]') || []);
    }

    // Whether the submit button on an assign/complete row should be enabled
    // depends on which fields the branch has turned on for it:
    //  - a vehicle-number field present (with or without IoT also on): just
    //    require a value in it - typing or scanning the ID is enough, no
    //    Bluetooth connection is required even if IoT is also enabled.
    //  - only an IoT device field present: require an actual Bluetooth
    //    connection before allowing submit.
    //  - neither field present: never gated, always enabled.
    function recomputeSubmitEnabled(form) {
        if (!form?.matches?.('form.assign-row')) {
            return;
        }

        const rideNumberInput = form.querySelector('[data-ride-number-input]');
        const iotDeviceInput = form.querySelector('[data-iot-device-input]');
        let enabled = true;

        if (rideNumberInput) {
            enabled = rideNumberInput.value.trim() !== '';
        } else if (iotDeviceInput) {
            enabled = Boolean(form.dataset.connectedScooterId);
        }

        iotSubmitButtons(form).forEach((button) => {
            button.disabled = !enabled;
            button.dataset.iotRequiresConnection = 'true';
        });
    }

    function markFormConnected(form, scooterId) {
        if (!form) {
            return;
        }

        form.dataset.connectedScooterId = scooterId || '';
        recomputeSubmitEnabled(form);
    }

    function markFormDisconnected(form) {
        if (!form) {
            return;
        }

        delete form.dataset.connectedScooterId;
        recomputeSubmitEnabled(form);
    }

    function setGlobalStatus(message, state) {
        const form = activeForm || document.querySelector('form[data-iot-command]');
        setStatus(form, message, state);
    }

    function normalizeScooterId(value) {
        return parseScooterPayload(value).scooterId;
    }

    function parseScooterPayload(value) {
        const raw = (value || '').trim();
        const lowerRaw = raw.toLowerCase();
        const parsed = {
            raw,
            scooterId: '',
            mac: '',
        };

        if (lowerRaw.startsWith('scooter:')) {
            const parts = raw.split(';').map((part) => part.trim()).filter(Boolean);
            parsed.scooterId = parts[0].slice(8).trim();

            parts.slice(1).forEach((part) => {
                const separatorIndex = part.indexOf(':');

                if (separatorIndex === -1) {
                    return;
                }

                const key = part.slice(0, separatorIndex).trim().toLowerCase();
                const partValue = part.slice(separatorIndex + 1).trim();

                if (key === 'mac') {
                    parsed.mac = partValue;
                }
            });

            return parsed;
        }

        try {
            const url = new URL(raw);
            parsed.scooterId = url.searchParams.get('scooter') || url.searchParams.get('iot') || url.pathname.split('/').filter(Boolean).pop() || raw;
            parsed.mac = url.searchParams.get('mac') || '';
            return parsed;
        } catch (error) {
            parsed.scooterId = raw;
            return parsed;
        }
    }

    function syncVehicleNumberFromIotInput(input) {
        const form = input?.closest('form');
        const scooterId = normalizeScooterId(input?.value || '');

        if (!form || !scooterId) {
            return scooterId;
        }

        input.value = scooterId;

        const targetId = input.dataset.rideNumberTarget;
        const vehicleNumberInput = targetId
            ? document.getElementById(targetId)
            : form.querySelector('input[name="ride_number"]');

        if (vehicleNumberInput) {
            vehicleNumberInput.value = scooterId;
            vehicleNumberInput.dispatchEvent(new Event('input', { bubbles: true }));
            vehicleNumberInput.dispatchEvent(new Event('change', { bubbles: true }));
        }

        return scooterId;
    }

    function hasNativeBridge() {
        return Boolean(window.ScooterBle && typeof window.ScooterBle.connect === 'function');
    }

    async function nativeCall(name, payload) {
        if (!window.ScooterBle || typeof window.ScooterBle[name] !== 'function') {
            throw new Error('Bluetooth control is only available in the installed app.');
        }

        const result = window.ScooterBle[name](JSON.stringify(payload || {}));

        if (result && typeof result.then === 'function') {
            return result;
        }

        return result;
    }

    async function isNativeBluetoothEnabled() {
        if (!hasNativeBridge() || typeof window.ScooterBle.isBluetoothEnabled !== 'function') {
            return true;
        }

        const result = safeJson(await nativeCall('isBluetoothEnabled'));

        return result.available !== false && result.enabled === true;
    }

    async function requestNativeBluetoothEnable() {
        if (!hasNativeBridge() || typeof window.ScooterBle.requestBluetoothEnable !== 'function') {
            return;
        }

        const result = safeJson(await nativeCall('requestBluetoothEnable'));

        if (result.error === 'nearby_permission') {
            window.showAppToast?.(NATIVE_BLE_ERRORS.nearby_permission, 'error');
        }
    }

    function removeBluetoothGate() {
        const gate = document.getElementById('iotBluetoothGate');

        if (!gate) {
            return;
        }

        gate.remove();
        window.dispatchEvent(new Event('scooter:bluetooth-enabled'));
    }

    function dismissBluetoothGate() {
        bluetoothGateDismissed = true;
        window.localStorage?.setItem(BLUETOOTH_GATE_DISMISSED_KEY, '1');
        document.getElementById('iotBluetoothGate')?.remove();
    }

    async function closeBluetoothGateWhenEnabled(button = null) {
        const originalText = button?.textContent || '';

        if (button) {
            button.disabled = true;
            button.textContent = 'Checking...';
        }

        for (let attempt = 0; attempt < 20; attempt++) {
            if (await isNativeBluetoothEnabled().catch(() => false)) {
                bluetoothGateDismissed = false;
                window.localStorage?.removeItem(BLUETOOTH_GATE_DISMISSED_KEY);
                removeBluetoothGate();
                return true;
            }

            await new Promise((resolve) => window.setTimeout(resolve, 500));
        }

        if (button) {
            button.disabled = false;
            button.textContent = originalText;
        }

        return false;
    }

    function showBluetoothGate(force = false) {
        if (bluetoothGateDismissed && !force) {
            return;
        }

        if (document.getElementById('iotBluetoothGate')) {
            return;
        }

        const gate = document.createElement('div');
        gate.id = 'iotBluetoothGate';
        gate.style.cssText = 'position:fixed;inset:0;z-index:2147483647;display:flex;align-items:center;justify-content:center;padding:24px;background:rgba(10,16,24,.62);color:#fff;text-align:center;';
        gate.innerHTML = `
            <div style="max-width:360px;width:100%;background:#fff;color:#101828;border-radius:14px;padding:24px;box-shadow:0 24px 60px rgba(0,0,0,.28);">
                <div style="width:48px;height:48px;border-radius:50%;margin:0 auto 16px;background:#e8f1ff;color:#0d6efd;display:flex;align-items:center;justify-content:center;font-size:24px;">
                    <i class="fas fa-bluetooth-b"></i>
                </div>
                <h2 style="font-size:20px;line-height:1.3;margin:0 0 8px;font-weight:700;">Turn on Bluetooth</h2>
                <p style="font-size:14px;line-height:1.5;margin:0 0 18px;color:#667085;">Bluetooth is needed only for IoT scooter actions. You can continue using the app without it.</p>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                    <button type="button" data-bluetooth-cancel style="border:1px solid #d0d5dd;border-radius:10px;background:#fff;color:#344054;padding:12px 14px;font-weight:700;">Cancel</button>
                    <button type="button" data-bluetooth-enable style="border:0;border-radius:10px;background:#0d6efd;color:#fff;padding:12px 14px;font-weight:700;">Turn On</button>
                </div>
            </div>
        `;

        gate.querySelector('[data-bluetooth-enable]')?.addEventListener('click', async (event) => {
            const button = event.currentTarget;

            await requestNativeBluetoothEnable().catch(() => {});
            await closeBluetoothGateWhenEnabled(button);
        });
        gate.querySelector('[data-bluetooth-cancel]')?.addEventListener('click', () => {
            dismissBluetoothGate();
        });

        document.body.appendChild(gate);
    }

    async function enforceNativeBluetoothEnabled(promptToEnable = false) {
        if (!hasNativeBridge()) {
            return true;
        }

        const enabled = await isNativeBluetoothEnabled();

        if (enabled) {
            bluetoothGateDismissed = false;
            window.localStorage?.removeItem(BLUETOOTH_GATE_DISMISSED_KEY);
            removeBluetoothGate();
            return true;
        }

        showBluetoothGate(promptToEnable);

        if (promptToEnable && !bluetoothEnablePrompted) {
            bluetoothEnablePrompted = true;
            await requestNativeBluetoothEnable().catch(() => {});
        }

        return false;
    }

    async function connectNative(scooterId, mac) {
        if (!await enforceNativeBluetoothEnabled(true)) {
            throw new Error('Turn on Bluetooth to continue.');
        }

        const connected = waitForWindowEvent(
            'scooter:ble-connected',
            (event) => (event.detail?.scooterId || scooterId) === scooterId,
            15000
        );
        const result = safeJson(await nativeCall('connect', { scooterId, mac, serviceUuid: SERVICE_UUID }));

        if (result.ok === false && NATIVE_BLE_ERRORS[result.error]) {
            connected.catch(() => {});
            throw new Error(NATIVE_BLE_ERRORS[result.error]);
        }

        await connected;
        activeScooterId = scooterId;
        return true;
    }

    async function sendNative(command) {
        await nativeCall('sendCommand', { scooterId: activeScooterId, command });
        return true;
    }

    async function connectWebBluetooth(scooterId) {
        throw new Error('Bluetooth control is only available in the installed app.');
    }

    async function sendWebBluetooth(command) {
        throw new Error('Bluetooth control is only available in the installed app.');
    }

    async function disconnectBluetooth() {
        if (hasNativeBridge() && typeof window.ScooterBle.disconnect === 'function') {
            await nativeCall('disconnect');
        }

        if (webDevice?.gatt?.connected) {
            webDevice.gatt.disconnect();
        }

        commandCharacteristic = null;
        telemetryCharacteristic = null;
        activeScooterId = '';
        markFormDisconnected(activeForm);
    }

    async function readNativeTelemetry() {
        if (!hasNativeBridge() || typeof window.ScooterBle.readTelemetry !== 'function') {
            return null;
        }

        const immediateResult = safeJson(await nativeCall('readTelemetry'));
        const parsedImmediateTelemetry = safeJson(immediateResult.telemetry);
        const immediateTelemetry = parsedImmediateTelemetry && !parsedImmediateTelemetry.raw
            ? parsedImmediateTelemetry
            : null;

        if (immediateTelemetry) {
            rememberTelemetry(immediateTelemetry);
        }

        await wait(900);

        if (typeof window.ScooterBle.getLastTelemetry !== 'function') {
            return immediateTelemetry;
        }

        const latestTelemetry = safeJson(window.ScooterBle.getLastTelemetry());

        if (latestTelemetry && !latestTelemetry.raw && latestTelemetry.id) {
            rememberTelemetry(latestTelemetry);
            return latestTelemetry;
        }

        return immediateTelemetry;
    }

    async function readWebTelemetry() {
        if (!telemetryCharacteristic) {
            return null;
        }

        const value = await telemetryCharacteristic.readValue();
        const telemetry = safeJson(textDecoder.decode(value));
        rememberTelemetry(telemetry);
        return telemetry;
    }

    async function readFinalTelemetry() {
        if (hasNativeBridge()) {
            return readNativeTelemetry();
        }

        return readWebTelemetry();
    }

    function safeJson(value) {
        if (value && typeof value === 'object') {
            return value;
        }

        try {
            return JSON.parse(value);
        } catch (error) {
            return { raw: value };
        }
    }

    function rememberTelemetry(data) {
        if (data && !data.raw) {
            latestTelemetry = data;
        }

        if (data && !data.raw && data.id) {
            latestTelemetryByScooter.set(data.id, data);
        }
    }

    function telemetryBattery(data) {
        if (!data || data.raw || typeof data.battery === 'undefined') {
            return null;
        }

        const battery = Number(data.battery);

        return Number.isFinite(battery) ? battery : null;
    }

    function telemetryKm(data) {
        if (!data || data.raw || typeof data.km === 'undefined') {
            return null;
        }

        const km = Number(data.km);

        return Number.isFinite(km) ? km : null;
    }

    function telemetryActualSeconds(data) {
        if (!data || data.raw) {
            return null;
        }

        const value = data.actual_scooter_on_seconds ?? data.onSeconds ?? data.seconds;

        if (typeof value === 'undefined') {
            return null;
        }

        const seconds = Number(value);

        // Zero is rejected rather than accepted as a measurement: the firmware
        // floors a real captured on-time at one second, so a zero means the
        // controller lost its counter (it rebooted mid-ride with nothing
        // stored), not that the ride took no time. Treating it as a reading
        // would overwrite a good value with 0 and save a false 00:00:00.
        return Number.isFinite(seconds) && seconds > 0 ? Math.round(seconds) : null;
    }

    function telemetryCharging(data) {
        if (!data || data.raw || typeof data.charging === 'undefined') {
            return false;
        }

        return data.charging === true || data.charging === 1 || data.charging === '1' || data.charging === 'true';
    }

    // The native Android bridge reports low-level Bluetooth/BLE internals
    // (scan failure codes, packet/advertisement counts, GATT service lookups,
    // debug hints like "close nRF Connect" or "restart ESP32", etc). None of
    // that is meaningful to branch staff, so translate every raw message —
    // from both the connect flow (scooter:ble-status) and the nearby battery
    // scan (scooter:nearby-scan-status) — into a short, plain-language line
    // before it's ever shown. Order matters: more specific patterns first.
    function friendlyBleStatus(message) {
        const text = String(message || '').trim();

        // "Found SCOOTER001 at 82%." is already simple and useful — keep it.
        if (/^found\s+\S+\s+at\s+\d+%/i.test(text)) {
            return text;
        }

        if (/turn on bluetooth|bluetooth (adapter|must be turned on)/i.test(text)) {
            return 'Turn on Bluetooth to continue.';
        }

        if (/scanner unavailable/i.test(text)) {
            return 'Bluetooth is not available on this device.';
        }

        if (/already connected/i.test(text)) {
            return 'Already connected.';
        }

        if (/connection already in progress|command queued|retry queued/i.test(text)) {
            return 'Connecting...';
        }

        if (/no ble packets|no compatible rydoz/i.test(text)) {
            return 'No scooter found nearby. Make sure it is powered on and nearby.';
        }

        if (/scan limited/i.test(text)) {
            return NATIVE_BLE_ERRORS.scan_cooldown;
        }

        if (/monitoring stopped/i.test(text)) {
            return 'Background monitoring stopped.';
        }

        if (/scan(ning)? failed/i.test(text)) {
            return 'Bluetooth scan failed. Please try again.';
        }

        if (/service (discovery failed|not found|unavailable)|scooter services|characteristic unavailable/i.test(text)) {
            return 'Could not connect to this scooter. Make sure it is powered nearby and try again.';
        }

        if (/not found|connect timeout/i.test(text)) {
            return 'Scooter not found. Make sure it is powered on and nearby.';
        }

        if (/invalid (scooter|bluetooth)|invalid.*mac/i.test(text)) {
            return 'Could not connect to this scooter.';
        }

        if (/command (write|could not)|telemetry read could not start/i.test(text)) {
            return 'Could not talk to the scooter. Please try again.';
        }

        if (/packet|scanner (active|started)|waiting for advertisements/i.test(text)) {
            return 'Searching for scooter...';
        }

        if (/^scanning for|^searching for/i.test(text)) {
            return 'Searching for scooter...';
        }

        if (/^connecting/i.test(text)) {
            return 'Connecting to scooter...';
        }

        if (/disconnected/i.test(text)) {
            return 'Bluetooth disconnected.';
        }

        return text;
    }

    function formatConnectedMessage(scooterId, telemetry) {
        const parts = [`Bluetooth connected${scooterId ? `: ${scooterId}` : ''}`];
        const battery = telemetryBattery(telemetry);
        const km = telemetryKm(telemetry);

        if (battery !== null) {
            parts.push(`Battery ${battery}%${telemetryCharging(telemetry) ? ' Charging' : ''}`);
        }

        if (km !== null) {
            parts.push(`${km.toFixed(3)} km`);
        }

        return parts.join(' | ');
    }

    function setBatteryInput(form, battery) {
        setHiddenInput(form, '[data-iot-battery-input]', battery !== null ? String(battery) : '');
    }

    function nearbyBattery(scooterId) {
        const scooter = nearbyScooters.get(normalizeScooterId(scooterId || ''));
        const battery = Number(scooter?.battery);

        return Number.isFinite(battery) ? battery : null;
    }

    function setActualSecondsInput(form, seconds) {
        setHiddenInput(form, '[data-iot-actual-seconds-input]', seconds !== null ? String(seconds) : '');
    }

    async function refreshTelemetry(form, scooterId) {
        const telemetry = await readFinalTelemetry();
        const remembered = latestTelemetryByScooter.get(scooterId || activeScooterId) || latestTelemetry;
        const selectedTelemetry = telemetry && !telemetry.raw ? telemetry : remembered;

        if (selectedTelemetry) {
            rememberTelemetry(selectedTelemetry);
            captureTelemetryOnMatchingForms(selectedTelemetry, form);
        }

        return selectedTelemetry || null;
    }

    async function ensureAssignableBattery(form, scooterId) {
        setStatus(form, 'Checking scooter battery...', 'pending');
        let telemetry = null;
        let battery = nearbyBattery(scooterId);

        for (let attempt = 0; attempt < 6 && battery === null; attempt++) {
            telemetry = await refreshTelemetry(form, scooterId).catch(() => null);
            battery = telemetryBattery(telemetry) ?? nearbyBattery(scooterId);

            if (battery === null) {
                await wait(700);
            }
        }

        setBatteryInput(form, battery);

        if (battery === null) {
            throw new Error('IoT battery was not received. Keep Bluetooth connected and try Assign again.');
        }

        if (battery <= MIN_ASSIGN_BATTERY_PERCENT) {
            throw new Error(`Battery ${battery}% is too low. Assign another scooter.`);
        }

        setStatus(form, formatConnectedMessage(scooterId, telemetry), 'connected');
        return telemetry;
    }

    // A single BLE read right after STOP would sometimes miss the final
    // trip km / actual-on-time (the notify hadn't arrived yet, or the read
    // simply failed), leaving the trip KM and scooter-on-time blank/zero on
    // the completed ride. Retry the same way ensureAssignableBattery() does
    // for the assign flow, until both values are present or attempts run out.
    async function ensureFinalTelemetry(form, scooterId, fallbackTelemetry = null) {
        let telemetry = null;

        for (let attempt = 0; attempt < 5; attempt++) {
            telemetry = await refreshTelemetry(form, scooterId).catch(() => null);

            const hasKm = telemetryKm(telemetry) !== null;
            const hasActualSeconds = telemetryActualSeconds(telemetry) !== null;

            if (hasKm && hasActualSeconds) {
                return telemetry;
            }

            await wait(600);
        }

        // `telemetry || fallbackTelemetry` alone never reached the fallback:
        // refreshTelemetry() returns its own remembered reading rather than
        // null when a BLE read fails, so the last attempt is almost always a
        // truthy object - including one from a controller that rebooted and
        // reports nothing useful. Prefer whichever reading actually carries
        // values, so a usable pre-STOP reading is not discarded.
        const attemptScore = (data) =>
            (telemetryKm(data) !== null ? 1 : 0) + (telemetryActualSeconds(data) !== null ? 1 : 0);

        return attemptScore(telemetry) >= attemptScore(fallbackTelemetry)
            ? (telemetry || fallbackTelemetry)
            : fallbackTelemetry;
    }

    function wait(ms) {
        return new Promise((resolve) => window.setTimeout(resolve, ms));
    }

    function waitForWindowEvent(name, predicate, timeoutMs) {
        return new Promise((resolve, reject) => {
            const timeout = window.setTimeout(() => {
                window.removeEventListener(name, onEvent);
                reject(new Error('Bluetooth connection timed out.'));
            }, timeoutMs);

            function onEvent(event) {
                if (predicate && !predicate(event)) {
                    return;
                }

                window.clearTimeout(timeout);
                window.removeEventListener(name, onEvent);
                resolve(event);
            }

            window.addEventListener(name, onEvent);
        });
    }

    function renderNearbyScooters() {
        const list = document.querySelector('[data-nearby-scooter-list]');
        const empty = document.querySelector('[data-nearby-scooter-empty]');
        const search = document.querySelector('[data-nearby-scooter-search]');
        const term = (search?.value || '').trim().toLowerCase();
        const activeTab = document.querySelector('[data-vehicle-tab].is-active');
        const activeVehicle = (activeTab?.dataset.vehicleName || '').trim();
        const vehicleMap = window.RydozScooterVehicleMap || {};
        const sortToggle = document.querySelector('[data-nearby-sort-toggle]');
        const sortDescending = sortToggle?.dataset.sortDirection === 'desc';

        if (!list) {
            return;
        }

        const scooters = Array.from(nearbyScooters.values())
            .filter((scooter) => {
                const matchesVehicle = activeVehicle === '' || vehicleMap[scooter.scooterId] === activeVehicle;

                return matchesVehicle && (term === '' || scooter.scooterId.toLowerCase().includes(term));
            })
            .sort((left, right) => sortDescending ? right.battery - left.battery : left.battery - right.battery);

        list.replaceChildren(...scooters.map((scooter) => {
            const item = document.createElement('div');
            const name = document.createElement('strong');
            const battery = document.createElement('span');

            item.className = 'nearby-scooter-row';
            name.textContent = scooter.scooterId;
            battery.className = 'nearby-scooter-battery';
            battery.textContent = `${scooter.battery}%${scooter.charging ? ' Charging' : ''}`;
            battery.dataset.level = scooter.battery <= 20 ? 'low' : scooter.battery <= 50 ? 'medium' : 'good';

            item.append(name, battery);
            return item;
        }));

        if (empty) {
            empty.hidden = scooters.length > 0;
            if (activeVehicle !== '' && scooters.length === 0) {
                empty.textContent = 'Battery data is available for IoT scooters.';
            } else if (nearbyScooters.size > 0 && scooters.length === 0) {
                empty.textContent = 'No scooter matches search.';
            } else if (nearbyScooters.size === 0 && !empty.textContent.trim()) {
                empty.textContent = 'Searching for powered scooters...';
            }
        }
    }

    function pageShowsNearbyScooters() {
        return Boolean(document.querySelector('[data-nearby-scooter-list]')
            || document.querySelector('form[data-iot-command]'));
    }

    async function startNearbyScan() {
        const empty = document.querySelector('[data-nearby-scooter-empty]');

        if (!pageShowsNearbyScooters()) {
            return;
        }

        if (!hasNativeBridge()) {
            if (empty) {
                empty.textContent = 'Nearby battery scan is available in the Android app.';
            }
            return;
        }

        if (typeof window.ScooterBle.startNearbyScan !== 'function') {
            if (empty) {
                empty.textContent = 'Update and reinstall the Android app to enable nearby battery scanning.';
            }
            return;
        }

        if (!await enforceNativeBluetoothEnabled(false)) {
            if (empty) {
                empty.textContent = 'Turn on Bluetooth to scan nearby scooters.';
            }
            return;
        }

        await nativeCall('startNearbyScan');
    }

    // Refresh button only: asks the app for a fresh, fast scan. Android limits
    // how often a scan may start, so never call this from a timer - the page
    // load and keep-alive use startNearbyScan().
    async function refreshNearbyScan() {
        if (!hasNativeBridge() || typeof window.ScooterBle.refreshNearbyScan !== 'function') {
            return startNearbyScan();
        }

        if (!await enforceNativeBluetoothEnabled(true)) {
            const empty = document.querySelector('[data-nearby-scooter-empty]');

            if (empty) {
                empty.textContent = 'Turn on Bluetooth to scan nearby scooters.';
            }
            return;
        }

        const result = safeJson(await nativeCall('refreshNearbyScan', { systemDiscovery: true }));

        if (result.ok === false) {
            showNativeBleError(result);
            renderNearbyScooters();
        }
    }

    function showNativeBleError(result) {
        const seconds = Math.ceil(Number(result.retryAfterMs) / 1000);
        const message = result.error === 'scan_cooldown' && seconds > 0
            ? `Please wait ${seconds} seconds, then try again.`
            : NATIVE_BLE_ERRORS[result.error] || 'Bluetooth is not ready. Please try again.';

        window.showAppToast?.(message, 'error');
    }

    // null = this app version has no background monitoring.
    function isBatteryMonitorOn() {
        if (!hasNativeBridge()
            || typeof window.ScooterBle.startBatteryMonitor !== 'function'
            || typeof window.ScooterBle.getNearbyScanInfo !== 'function') {
            return null;
        }

        return safeJson(window.ScooterBle.getNearbyScanInfo()).monitoring === true;
    }

    async function setBatteryMonitor(on) {
        const result = safeJson(await nativeCall(on ? 'startBatteryMonitor' : 'stopBatteryMonitor'));

        if (result.ok === false) {
            showNativeBleError(result);
        }

        return isBatteryMonitorOn();
    }

    // The app keeps a scooter connected while this page is closed or hidden, and
    // the connection can also end in that time without this page being told. Ask
    // the app for the real state, so connect() does not trust an old connection.
    // This only reads: it never connects or sends a scooter command.
    function restoreNativeSession() {
        if (!hasNativeBridge() || typeof window.ScooterBle.restoreSession !== 'function') {
            return;
        }

        const session = safeJson(window.ScooterBle.restoreSession('{}'));

        if (activeScooterId && !(session.connected === true && session.scooterId === activeScooterId)) {
            activeScooterId = '';
        }
    }

    // Pages without a scooter list or IoT form (the home page, for example)
    // still report the online count, so their scan must be restarted as well:
    // the app ends each scan after 90 seconds.
    function keepNearbyScanRunning() {
        if (liveStatsTimer && !pageShowsNearbyScooters()) {
            return nativeCall('startNearbyScan');
        }

        return startNearbyScan();
    }

    // Android's BLE scanner can silently stop delivering results after the
    // app has been open a while (background throttling, OEM battery savers,
    // internal scan-session limits), which made batteries appear to vanish
    // from the nearby list. Periodically re-issue the scan, and immediately
    // when the app/WebView comes back to the foreground, so it keeps going.
    function startNearbyScanKeepAlive() {
        if (nearbyScanKeepAliveTimer) {
            return;
        }

        nearbyScanKeepAliveTimer = window.setInterval(() => {
            if (document.hidden) {
                return;
            }

            keepNearbyScanRunning().catch(() => {});
        }, NEARBY_SCAN_RESTART_MS);

        document.addEventListener('visibilitychange', () => {
            if (!document.hidden) {
                listeningSince = Date.now();
                restoreNativeSession();
                keepNearbyScanRunning().catch(() => {});
            }
        });
    }

    async function reportLiveStats() {
        const url = document.querySelector('meta[name="scooter-live-stats-url"]')?.content;
        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;

        if (!url || !csrfToken) {
            return;
        }

        const hidden = document.hidden;
        const staleBefore = Date.now() - (hidden ? HIDDEN_SEEN_MS : LIVE_STATS_INTERVAL_MS);
        const scooters = Array.from(nearbyScooters.values())
            .filter((scooter) => scooter.seenAt >= staleBefore)
            .map((scooter) => ({
                scooterId: scooter.scooterId,
                battery: scooter.battery,
                charging: scooter.charging === true,
            }));

        // An empty list does not mean that the scooters are off while the app is
        // in the background, or when it has just been opened and has not listened
        // for a full minute yet. Do not overwrite the last count with 0: the
        // server clears it after 2 minutes without a report.
        if (scooters.length === 0 && (hidden || Date.now() - listeningSince < LIVE_STATS_INTERVAL_MS)) {
            return;
        }

        lastLiveStatsReportAt = Date.now();

        // Android pauses a hidden page after a minute: only keepalive requests
        // still leave it, and their answers wait until the app is opened. The
        // browser limits unanswered ones, so close the previous report first.
        hiddenReportRequest?.abort();
        const request = hidden ? new AbortController() : null;
        hiddenReportRequest = request;

        await fetch(url, {
            method: 'POST',
            keepalive: hidden,
            signal: request?.signal,
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: JSON.stringify({ scooters }),
        }).catch((error) => {
            if (request?.signal.aborted) {
                return; // Closed above, because a newer report replaced it.
            }

            lastLiveStatsReportAt = 0; // Not delivered: the next reading may retry.
            throw error;
        });
    }

    function scheduleLiveStatsReport(delayMs = 1200) {
        if (liveStatsReportTimeout) {
            window.clearTimeout(liveStatsReportTimeout);
        }

        liveStatsReportTimeout = window.setTimeout(() => {
            liveStatsReportTimeout = null;
            reportLiveStats().catch((error) => {
                console.warn('Live scooter stats could not be reported.', error);
            });
        }, delayMs);
    }

    // Background Monitoring keeps sending readings while staff use another app.
    // Report directly from a reading and never from a page timer: Android stops
    // all timers of a hidden page after about a minute.
    function reportHiddenLiveStats() {
        if (Date.now() - lastLiveStatsReportAt < HIDDEN_REPORT_INTERVAL_MS) {
            return;
        }

        reportLiveStats().catch((error) => {
            console.warn('Live scooter stats could not be reported.', error);
        });
    }

    function startLiveStatsReporting() {
        if (liveStatsTimer || !hasNativeBridge() || typeof window.ScooterBle.startNearbyScan !== 'function') {
            return;
        }

        enforceNativeBluetoothEnabled()
            .then((enabled) => {
                if (!enabled) {
                    return;
                }

                nativeCall('startNearbyScan').catch((error) => {
                    console.warn('Live scooter scan could not start.', error);
                });

                liveStatsTimer = window.setInterval(() => {
                    if (document.hidden) {
                        return;
                    }

                    reportLiveStats().catch((error) => {
                        console.warn('Live scooter stats could not be reported.', error);
                    });
                }, LIVE_STATS_INTERVAL_MS);

                window.setTimeout(() => {
                    reportLiveStats().catch(() => {});
                }, 8000);
            })
            .catch(() => {});
    }

    async function connect(scooterId, form) {
        const payload = parseScooterPayload(scooterId);
        const normalizedId = payload.scooterId;

        if (!normalizedId) {
            throw new Error('Scan the scooter IoT QR first.');
        }

        if (hasNativeBridge() && activeScooterId === normalizedId) {
            const telemetry = latestTelemetryByScooter.get(normalizedId) || latestTelemetry;
            setStatus(form, formatConnectedMessage(normalizedId, telemetry), 'connected');
            markFormConnected(form, normalizedId);
            return normalizedId;
        }

        setStatus(form, 'Connecting Bluetooth...', 'pending');
        activeForm = form || activeForm;

        if (hasNativeBridge()) {
            await connectNative(normalizedId, payload.mac);
        } else {
            await connectWebBluetooth(normalizedId);
        }

        const telemetry = await refreshTelemetry(form, normalizedId).catch(() => null);
        setStatus(form, formatConnectedMessage(normalizedId, telemetry), 'connected');
        markFormConnected(form, normalizedId);
        return normalizedId;
    }

    async function sendCommand(command, form) {
        if (hasNativeBridge()) {
            return sendNative(command);
        }

        return sendWebBluetooth(command);
    }

    function setHiddenInput(form, selector, value) {
        const input = form?.querySelector(selector);

        if (input && typeof value !== 'undefined' && value !== null && value !== '') {
            input.value = value;
        }
    }

    function setIotTelemetryInputs(form, data) {
        if (!form || !data || data.raw) {
            return false;
        }

        let captured = false;
        const km = telemetryKm(data);
        const battery = telemetryBattery(data);
        const actualSeconds = telemetryActualSeconds(data);

        if (km !== null) {
            setHiddenInput(form, '[data-iot-distance-input]', km.toFixed(3));
            captured = true;
        }

        if (battery !== null) {
            setBatteryInput(form, battery);
            captured = true;
        }

        if (actualSeconds !== null) {
            setActualSecondsInput(form, actualSeconds);
            captured = true;
        }

        return captured;
    }

    function formMatchesScooter(form, scooterId) {
        if (!form || !scooterId) {
            return false;
        }

        const iotInput = form.querySelector('[data-iot-device-input]');
        const rideNumberInput = form.querySelector('input[name="ride_number"]');

        return normalizeScooterId(iotInput?.value || '') === scooterId
            || normalizeScooterId(rideNumberInput?.value || '') === scooterId
            || form.dataset.connectedScooterId === scooterId;
    }

    function captureTelemetryOnMatchingForms(data, preferredForm = null) {
        if (!data || data.raw) {
            return;
        }

        const scooterId = normalizeScooterId(data.id || activeScooterId || '');

        if (preferredForm) {
            setIotTelemetryInputs(preferredForm, data);
        }

        document.querySelectorAll('form[data-iot-command]').forEach((form) => {
            if (form === preferredForm) {
                return;
            }

            if (!scooterId || formMatchesScooter(form, scooterId)) {
                setIotTelemetryInputs(form, data);
            }
        });
    }

    function prepareTripTelemetry(form, scooterId) {
        const telemetry = latestTelemetryByScooter.get(scooterId || activeScooterId) || latestTelemetry;

        if (!form || !telemetry) {
            return false;
        }

        if (setIotTelemetryInputs(form, telemetry) && telemetryKm(telemetry) !== null) {
            return true;
        }

        return false;
    }

    function captureKmOnForm(form, data) {
        if (!form || !data || typeof data.km === 'undefined') {
            return false;
        }

        setIotTelemetryInputs(form, data);
        return true;
    }

    async function scanOrConnect(button) {
        const form = button.closest('form');
        const input = document.getElementById(button.dataset.iotTarget);
        const scannerTarget = input?.id;

        if (!input || !scannerTarget) {
            return;
        }

        activeForm = form;

        if (typeof window.openScanner === 'function') {
            window.openScanner(scannerTarget);
            return;
        }

        await connect(input.value, form);
    }

    async function handleSubmit(event) {
        const form = event.target;
        const command = form.dataset.iotCommand;

        if (!command || pendingSubmit === form) {
            pendingSubmit = null;
            return;
        }

        activeForm = form;

        const input = form.querySelector('[data-iot-device-input]');
        const fallbackRideNumberInput = form.querySelector('input[name="ride_number"]');

        if (input && !input.value.trim() && fallbackRideNumberInput?.value?.trim()) {
            input.value = fallbackRideNumberInput.value.trim();
        }

        if (!input || !input.value.trim()) {
            return;
        }

        event.preventDefault();

        try {
            const preparedScooterId = syncVehicleNumberFromIotInput(input);
            const scooterId = await connect(input.value, form);
            input.value = scooterId || preparedScooterId;
            syncVehicleNumberFromIotInput(input);
            if (command === 'START') {
                await ensureAssignableBattery(form, scooterId);
            }
            setStatus(form, command === 'START' ? 'Powering scooter on...' : 'Powering scooter off...', 'pending');
            let stopTelemetryBeforeCommand = null;
            if (command === 'START') {
                await wait(650);
                await sendCommand('RESET_KM', form);
                await wait(250);
            } else if (command === 'STOP') {
                setStatus(form, 'Reading scooter data...', 'pending');
                stopTelemetryBeforeCommand = await refreshTelemetry(form, scooterId).catch(() => null);
                if (stopTelemetryBeforeCommand) {
                    captureTelemetryOnMatchingForms(stopTelemetryBeforeCommand, form);
                }
                await wait(300);
                setStatus(form, 'Powering scooter off...', 'pending');
            }
            await sendCommand(command, form);
            setStatus(form, command === 'START' ? 'Scooter powered on' : 'Scooter powered off', 'connected');
            if (command === 'START') {
                await wait(1200);
                const telemetry = await refreshTelemetry(form, scooterId).catch(() => null);
                const battery = telemetryBattery(telemetry) ?? nearbyBattery(scooterId);

                if (battery !== null) {
                    setBatteryInput(form, battery);
                }
            } else if (command === 'STOP') {
                setStatus(form, 'Waiting for final KM...', 'pending');
                await wait(900);
                const telemetry = await ensureFinalTelemetry(
                    form,
                    scooterId,
                    stopTelemetryBeforeCommand || latestTelemetryByScooter.get(scooterId) || latestTelemetry
                );
                if (telemetry) {
                    captureTelemetryOnMatchingForms(telemetry, form);
                }
                const hasKm = prepareTripTelemetry(form, scooterId);
                const battery = telemetryBattery(telemetry);
                const actualSeconds = telemetryActualSeconds(telemetry);
                setBatteryInput(form, battery);
                const km = telemetryKm(telemetry);
                captureTelemetryOnMatchingForms(telemetry, form);

                if (hasNativeBridge() && !hasKm && battery === null && actualSeconds === null) {
                    throw new Error('Could not read the scooter\'s data. Scan/connect the scooter and try Complete again.');
                }

                setStatus(
                    form,
                    hasKm
                        ? `Final KM captured: ${(km ?? Number(form.querySelector('[data-iot-distance-input]')?.value || 0)).toFixed(3)} km${battery !== null ? ` | Battery ${battery}%` : ''}${actualSeconds !== null ? ` | On ${actualSeconds}s` : ''}`
                        : `Final KM not received${battery !== null ? ` | Battery ${battery}%` : ''}${actualSeconds !== null ? ` | On ${actualSeconds}s` : ''}.`,
                    hasKm || battery !== null || actualSeconds !== null ? 'connected' : 'error'
                );
            }
            await disconnectBluetooth();
            pendingSubmit = form;
            form.requestSubmit();
        } catch (error) {
            await disconnectBluetooth().catch(() => {});
            setStatus(form, error.message || 'Bluetooth command failed.', 'error');
            window.showAppToast?.(error.message || 'Bluetooth command failed.', 'error');
        }
    }

    document.addEventListener('DOMContentLoaded', () => {
        enforceNativeBluetoothEnabled(false).catch(() => {});

        window.addEventListener('scooter:bluetooth-enabled', () => {
            startNearbyScan().catch(() => {});
            startNearbyScanKeepAlive();
            startLiveStatsReporting();
        });

        document.querySelectorAll('[data-iot-scan]').forEach((button) => {
            button.addEventListener('click', () => {
                scanOrConnect(button).catch((error) => {
                    const form = button.closest('form');
                    setStatus(form, error.message || 'Bluetooth connection failed.', 'error');
                    window.showAppToast?.(error.message || 'Bluetooth connection failed.', 'error');
                });
            });
        });

        document.querySelectorAll('form.assign-row').forEach((form) => {
            recomputeSubmitEnabled(form);

            if (form.matches('form[data-iot-command]')) {
                form.addEventListener('submit', handleSubmit);
            }

            form.querySelector('[data-iot-device-input]')?.addEventListener('input', () => {
                markFormDisconnected(form);
            });

            form.querySelector('[data-ride-number-input]')?.addEventListener('input', () => {
                recomputeSubmitEnabled(form);
            });
        });

        window.addEventListener('scooter:ble-status', (event) => {
            if (/^bluetooth (disconnected|unavailable)/i.test(event.detail?.message || '')) {
                activeScooterId = '';
            }

            const message = friendlyBleStatus(event.detail?.message || 'Bluetooth status updated.');
            const state = /failed|not|unavailable|error|disconnect/i.test(message) ? 'error' : 'pending';
            setGlobalStatus(message, state);
        });

        window.addEventListener('scooter:ble-connected', (event) => {
            const scooterId = event.detail?.scooterId || activeScooterId || '';
            const telemetry = latestTelemetryByScooter.get(scooterId) || latestTelemetry;
            setGlobalStatus(formatConnectedMessage(scooterId, telemetry), 'connected');
        });

        window.addEventListener('scooter:ble-restored', (event) => {
            const scooterId = event.detail?.scooterId || '';

            document.querySelectorAll('form[data-iot-command]').forEach((form) => {
                if (formMatchesScooter(form, scooterId)) {
                    setStatus(form, formatConnectedMessage(scooterId, latestTelemetryByScooter.get(scooterId)), 'connected');
                }
            });
        });

        window.addEventListener('scooter:telemetry', (event) => {
            const data = event.detail || {};
            const form = activeForm || document.querySelector('form[data-iot-command]');

            if (!form || data.raw) {
                return;
            }

            // The scooter pushes a fresh reading roughly once a second while
            // connected. Keep capturing that data (battery/km/on-time land in
            // the form's hidden inputs here), but don't turn it into a
            // constantly-changing status line — handleSubmit() already shows
            // one clear message per step ("Powering scooter on...", "Scooter
            // powered on", "Final KM captured: ..."), and overwriting that
            // every second with a raw on/off + battery + km feed just reads
            // as flicker.
            rememberTelemetry(data);
            captureTelemetryOnMatchingForms(data, form);

            if (typeof data.battery !== 'undefined') {
                setBatteryInput(form, Number(data.battery));
            }
        });

        window.addEventListener('scooter:nearby-telemetry', (event) => {
            const data = event.detail || {};

            if (!data.scooterId || typeof data.battery === 'undefined') {
                return;
            }

            // A cached reading is replayed by the app after it comes back to the
            // front. Keep its real time, and never let it replace a newer one.
            const seenAt = data.cached === true && Number(data.receivedAt) > 0
                ? Number(data.receivedAt)
                : Date.now();

            if (data.cached === true && nearbyScooters.get(data.scooterId)?.seenAt >= seenAt) {
                return;
            }

            nearbyScooters.set(data.scooterId, {
                scooterId: data.scooterId,
                battery: Number(data.battery),
                charging: data.charging === true || data.charging === 1 || data.charging === '1' || data.charging === 'true',
                rssi: Number(data.rssi),
                mac: data.mac || '',
                seenAt,
            });
            renderNearbyScooters();

            if (document.hidden) {
                reportHiddenLiveStats();
            } else {
                scheduleLiveStatsReport();
            }
        });

        window.addEventListener('scooter:nearby-scan-status', (event) => {
            const empty = document.querySelector('[data-nearby-scooter-empty]');

            if (empty && nearbyScooters.size === 0) {
                empty.textContent = friendlyBleStatus(event.detail?.message) || 'Searching for scooter...';
            }
        });

        window.addEventListener('scooter:qr-scanned', (event) => {
            const input = event.detail?.input;

            if (!input?.matches?.('[data-iot-device-input]')) {
                return;
            }

            const scooterId = syncVehicleNumberFromIotInput(input);

            connect(scooterId, input.closest('form')).catch((error) => {
                setStatus(input.closest('form'), error.message || 'Bluetooth connection failed.', 'error');
                markFormDisconnected(input.closest('form'));
            });
        });

        restoreNativeSession();
        startNearbyScan().catch((error) => {
            console.warn('Nearby scooter scan could not start.', error);
        });
        startNearbyScanKeepAlive();
        startLiveStatsReporting();

        window.setInterval(() => {
            if (document.hidden) {
                return;
            }

            // Readings of a nearby scooter can be 30-40 seconds apart.
            const staleBefore = Date.now() - LIVE_STATS_INTERVAL_MS;
            let changed = false;

            nearbyScooters.forEach((scooter, scooterId) => {
                if (scooter.seenAt < staleBefore) {
                    nearbyScooters.delete(scooterId);
                    changed = true;
                }
            });

            if (changed) {
                renderNearbyScooters();
            }
        }, 10000);
    });

    window.ScooterIot = {
        connect,
        sendCommand,
        disconnect: disconnectBluetooth,
        normalizeScooterId,
        startNearbyScan,
        refreshNearbyScan,
        isBatteryMonitorOn,
        setBatteryMonitor,
        renderNearbyScooters,
        serviceUuid: SERVICE_UUID,
        commandUuid: COMMAND_UUID,
        telemetryUuid: TELEMETRY_UUID,
    };
})();
