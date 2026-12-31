package com.example.taurus;

import android.annotation.SuppressLint;
import android.app.Activity;
import android.bluetooth.BluetoothAdapter;
import android.bluetooth.BluetoothDevice;
import android.bluetooth.BluetoothGatt;
import android.bluetooth.BluetoothGattCallback;
import android.bluetooth.BluetoothGattCharacteristic;
import android.bluetooth.BluetoothGattDescriptor;
import android.bluetooth.BluetoothProfile;
import android.bluetooth.le.BluetoothLeScanner;
import android.bluetooth.le.ScanCallback;
import android.bluetooth.le.ScanFilter;
import android.bluetooth.le.ScanRecord;
import android.bluetooth.le.ScanResult;
import android.bluetooth.le.ScanSettings;
import android.content.Context;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.os.Build;
import android.os.Handler;
import android.os.Looper;
import android.os.ParcelUuid;
import android.os.SystemClock;
import android.webkit.JavascriptInterface;
import android.webkit.WebView;

import org.json.JSONException;
import org.json.JSONObject;

import java.lang.ref.WeakReference;
import java.nio.charset.StandardCharsets;
import java.util.ArrayDeque;
import java.util.Arrays;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.UUID;

public class AndroidScooterBleBridge {
    private static final UUID SERVICE_UUID = UUID.fromString("7b6a1000-2f6d-4e7f-9b2e-30a0bbd80101");
    private static final UUID COMMAND_UUID = UUID.fromString("7b6a1001-2f6d-4e7f-9b2e-30a0bbd80101");
    private static final UUID TELEMETRY_UUID = UUID.fromString("7b6a1002-2f6d-4e7f-9b2e-30a0bbd80101");
    private static final UUID CCCD_UUID = UUID.fromString("00002902-0000-1000-8000-00805f9b34fb");
    private static final int NEARBY_MANUFACTURER_ID = 0xFFFF;
    private static final int NEARBY_PROTOCOL_VERSION = 1;
    private static final int REQUEST_ENABLE_BLUETOOTH = 7001;
    private static final int COMMAND_WRITE_RETRY_MS = 250;

    private final Context context;
    private final BluetoothAdapter bluetoothAdapter;

    private BluetoothGatt gatt;
    private BluetoothGattCharacteristic commandCharacteristic;
    private BluetoothGattCharacteristic telemetryCharacteristic;
    private String pendingScooterId = "";
    private String pendingCommand = "";
    private String lastTelemetryJson = "";
    private ScanCallback activeScanCallback;
    private ScanCallback nearbyScanCallback;
    private boolean nearbyScanRequested = false;
    private boolean connecting = false;
    private int nearbyPacketCount = 0;
    private int nearbyScooterCount = 0;
    private static final long REFRESH_MS = 15_000L;
    private static final long NORMAL_SCAN_MS = 90_000L;
    private static final long DISCOVERY_MS = 6_000L;
    private static final long TAP_GUARD_MS = 1_500L;
    private static final long SCAN_WINDOW_MS = 30_000L;
    private static final int MAX_NEARBY_STARTS = 4;
    private static final long AUTO_MONITOR_RETRY_MS = 60_000L;
    private static final long HIDDEN_SAMPLE_MS = 5_000L;

    private final ArrayDeque<Long> scanStarts = new ArrayDeque<>();
    private BluetoothLeScanner nearbyScanner, targetScanner, monitorScanner;
    private Runnable nearbyTimeout, discoveryTimeout, targetTimeout, connectTimeout;
    private boolean manualScan, deferredRefresh, deferredDiscovery, resumeOnShow;
    private long nearbyStartedAt, scanBlockedUntil, nearbyEpoch;
    private int lastScanError;
    private String discoveryResult = "off";

    // Only application context is held strongly. The service can outlive a WebView.
    private WeakReference<Activity> activityRef = new WeakReference<>(null);
    private WeakReference<WebView> viewRef = new WeakReference<>(null);
    private boolean visible;
    private long uiEpoch;
    private ScanCallback monitorCallback;
    private String monitorError = "";
    private boolean monitorStoppedByUser;
    private long nextAutoMonitorAt;
    private final LinkedHashMap<String, BatterySample> recent = new LinkedHashMap<>();
    private final Handler mainHandler = new Handler(Looper.getMainLooper());

    interface Lifetime {
        boolean begin();
        void end();
    }
    private Lifetime lifetime;
    private boolean started;

    public AndroidScooterBleBridge(Context context, WebView webView, BluetoothAdapter bluetoothAdapter) {
        this.context = context.getApplicationContext();
        this.bluetoothAdapter = bluetoothAdapter;
        if (webView != null) {
            attachUi(context instanceof Activity ? (Activity) context : null, webView, true);
        }
    }

    synchronized void setLifetime(Lifetime owner) {
        lifetime = owner;
    }

    final synchronized void attachUi(Activity owner, WebView view, boolean shown) {
        activityRef = new WeakReference<>(owner);
        viewRef = new WeakReference<>(view);
        visible = shown;
        monitorStoppedByUser = false;
        nextAutoMonitorAt = 0L;
        uiEpoch++;
    }

    public synchronized void setUiVisible(WebView view, boolean shown) {
        if (viewRef.get() != view || shown == visible) return;
        visible = shown;
        uiEpoch++;
        if (shown) {
            restoreSession("{}");
            if (resumeOnShow) requestNearby(false, false);
            resumeOnShow = false;
        } else {
            resumeOnShow = nearbyScanRequested;
            stopNearbyScan("{}");
        }
    }

    public synchronized void detachUi(WebView view) {
        if (viewRef.get() != view) return;
        setUiVisible(view, false);
        // Only an open page can report the online count, so do not keep
        // scanning after the app is closed. A connected scooter is not affected.
        stopMonitor();
        viewRef.clear();
        activityRef.clear();
        uiEpoch++;
    }

    // This method never starts a connection, writes a command or starts a scan.
    // Call it after installing JS event listeners on a newly loaded page.
    @JavascriptInterface
    public synchronized String restoreSession(String json) {
        boolean connected = gatt != null && commandCharacteristic != null;
        if (connected) {
            emitJs("window.dispatchEvent(new CustomEvent('scooter:ble-restored',{detail:{scooterId:"
                    + JSONObject.quote(pendingScooterId) + "}}))");
            if (!lastTelemetryJson.isEmpty()) emitTelemetry(lastTelemetryJson);
        }
        long now = SystemClock.elapsedRealtime();
        for (BatterySample sample : recent.values()) {
            if (now - sample.at <= 60_000L) sendSample(sample, true);
        }
        return "{\"ok\":true,\"connected\":" + connected + ",\"connecting\":" + connecting
                + ",\"monitoring\":" + (monitorCallback != null)
                + ",\"monitorError\":" + JSONObject.quote(monitorError)
                + ",\"scooterId\":" + JSONObject.quote(connected ? pendingScooterId : "") + "}";
    }

    synchronized boolean hasWork() {
        return monitorCallback != null || connecting || activeScanCallback != null || gatt != null;
    }

    private boolean beginWork() {
        if (started || lifetime == null) return true;
        if (!visible || !lifetime.begin()) return false;
        started = true;
        return true;
    }

    private void finishWorkIfIdle() {
        if (!hasWork() && started) {
            started = false;
            if (lifetime != null) lifetime.end();
        }
    }

    synchronized void shutdown() {
        resumeOnShow = false;
        stopNearbyScan("{}");
        stopMonitor();
        disconnect("{}");
    }

    /** "Stop all" in the notification. Stays off until the app is opened again. */
    synchronized void stopAllByUser() {
        monitorStoppedByUser = true;
        shutdown();
    }

    @JavascriptInterface
    @SuppressLint("MissingPermission")
    public synchronized String isBluetoothEnabled(String json) {
        boolean available = bluetoothAdapter != null;
        boolean enabled = available && !missingConnectPermission() && bluetoothAdapter.isEnabled();

        return "{\"ok\":true,\"available\":" + (available ? "true" : "false")
                + ",\"enabled\":" + (enabled ? "true" : "false") + "}";
    }

    @JavascriptInterface
    @SuppressLint("MissingPermission")
    public synchronized String requestBluetoothEnable(String json) {
        if (bluetoothAdapter == null) {
            emitStatus("Bluetooth adapter unavailable.");
            return "{\"ok\":false,\"available\":false,\"enabled\":false}";
        }

        if (missingConnectPermission()) {
            return linkError("nearby_permission", "Allow Nearby devices access first.");
        }
        if (bluetoothAdapter.isEnabled()) {
            return "{\"ok\":true,\"available\":true,\"enabled\":true,\"requested\":false}";
        }

        Intent intent = new Intent(BluetoothAdapter.ACTION_REQUEST_ENABLE);

        Activity activity = activityRef.get();
        if (!visible) return linkError("not_visible", "Open the app to enable Bluetooth.");
        mainHandler.post(() -> {
            try {
                if (activity != null) {
                    activity.startActivityForResult(intent, REQUEST_ENABLE_BLUETOOTH);
                } else {
                    intent.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
                    context.startActivity(intent);
                }
            } catch (SecurityException denied) {
                synchronized (AndroidScooterBleBridge.this) {
                    emitStatus("Allow Nearby devices access first.");
                }
            }
        });

        emitStatus("Turn on Bluetooth to continue.");
        return "{\"ok\":true,\"available\":true,\"enabled\":false,\"requested\":true}";
    }

    @JavascriptInterface
    @SuppressLint("MissingPermission")
    public synchronized String connect(String json) {
        try {
            JSONObject payload = new JSONObject(json);
            String id = payload.optString("scooterId").trim();
            String mac = payload.optString("mac").trim();
            if (id.equals(pendingScooterId) && commandCharacteristic != null && gatt != null
                    && (mac.isEmpty() || mac.equalsIgnoreCase(gatt.getDevice().getAddress()))) {
                emitStatus("Already connected.");
                emitConnected(id);
                return "{\"ok\":true,\"alreadyConnected\":true}";
            }
            if (id.equals(pendingScooterId) && connecting) {
                return "{\"ok\":true,\"connecting\":true}";
            }
            if (!visible) return linkError("not_visible", "Open the app to connect.");
            if (missingConnectPermission()) return linkError("nearby_permission", "Allow Nearby devices access.");
            if (bluetoothAdapter == null || !bluetoothAdapter.isEnabled()) {
                return linkError("bluetooth_off", "Turn on Bluetooth to continue.");
            }
            if (mac.isEmpty() && id.isEmpty()) return linkError("missing_id", "Scan scooter IoT QR first.");
            if (!mac.isEmpty() && !BluetoothAdapter.checkBluetoothAddress(mac.toUpperCase(java.util.Locale.US))) {
                return linkError("invalid_mac", "Invalid Bluetooth address.");
            }
            if (mac.isEmpty() && scanPermissionError() != null) {
                return linkError("scan_permission", "Allow Bluetooth scanning permissions.");
            }
            if (mac.isEmpty()) {
                long now = SystemClock.elapsedRealtime();
                scanWaitMs(now);
                if (now < scanBlockedUntil || scanStarts.size() >= MAX_NEARBY_STARTS + 1) {
                    return linkError("scan_cooldown", "Please wait before connecting by QR again.");
                }
            }
            if (!beginWork()) return linkError("service_start_failed", "Open the app and retry connecting.");
            pauseNearbyScan();
            if (hasLink() || (!pendingScooterId.isEmpty() && !id.equals(pendingScooterId))) {
                pendingCommand = "";
            }
            releaseLink();
            pendingScooterId = id;
            connecting = true;
            if (!mac.isEmpty()) {
                openGatt(bluetoothAdapter.getRemoteDevice(mac.toUpperCase(java.util.Locale.US)));
                return "{\"ok\":true,\"mac\":true}";
            }
            scanForScooter(id);
            return "{\"ok\":true}";
        } catch (JSONException invalid) {
            return linkError("invalid_json", "Invalid connection details.");
        } catch (SecurityException | IllegalStateException | IllegalArgumentException error) {
            failLink("Could not start the scooter connection. Check Bluetooth and permissions.");
            return "{\"ok\":false,\"error\":\"connect_failed\"}";
        }
    }

    private String linkError(String code, String message) {
        emitStatus(message);
        return "{\"ok\":false,\"error\":" + JSONObject.quote(code) + "}";
    }

    private boolean hasLink() {
        return gatt != null || connecting || activeScanCallback != null;
    }

    @JavascriptInterface
    public synchronized String disconnect(String json) {
        pendingCommand = "";
        releaseLink();
        finishWorkIfIdle();
        emitStatus("Bluetooth disconnected.");
        resumeNearbyScan();
        return "{\"ok\":true}";
    }

    @SuppressLint("MissingPermission")
    private void stopTargetScan() {
        if (targetTimeout != null) mainHandler.removeCallbacks(targetTimeout);
        targetTimeout = null;
        ScanCallback old = activeScanCallback;
        BluetoothLeScanner scanner = targetScanner;
        targetScanner = null;
        activeScanCallback = null;
        if (old == null || scanner == null) return;
        try { scanner.stopScan(old); }
        catch (SecurityException | IllegalStateException ignored) { }
    }

    @SuppressLint("MissingPermission")
    private void releaseLink() {
        stopTargetScan();
        if (connectTimeout != null) mainHandler.removeCallbacks(connectTimeout);
        connectTimeout = null;
        BluetoothGatt old = gatt;
        gatt = null;
        connecting = false;
        commandCharacteristic = null;
        telemetryCharacteristic = null;
        lastTelemetryJson = "";
        if (old != null) {
            try { old.disconnect(); } catch (SecurityException | IllegalStateException ignored) { }
            try { old.close(); } catch (SecurityException | IllegalStateException ignored) { }
        }
    }

    private void failLink(String message) {
        pendingCommand = "";
        releaseLink();
        finishWorkIfIdle();
        emitStatus(message);
        resumeNearbyScan();
    }

    @SuppressLint("MissingPermission")
    private void scanForScooter(String scooterId) {
        targetScanner = bluetoothAdapter.getBluetoothLeScanner();
        if (targetScanner == null) throw new IllegalStateException("Scanner unavailable");
        String expected = "RYDOZ-" + scooterId;
        emitStatus("Searching for scooter...");
        ScanCallback callback = new ScanCallback() {
            @Override public void onScanResult(int type, ScanResult result) {
                receiveTarget(this, result, expected);
            }
            @Override public void onBatchScanResults(List<ScanResult> results) {
                if (results != null) {
                    for (ScanResult result : results) receiveTarget(this, result, expected);
                }
            }
            @Override public void onScanFailed(int code) {
                synchronized (AndroidScooterBleBridge.this) {
                    if (this != activeScanCallback) return;
                    if (code == 6) scanBlockedUntil = SystemClock.elapsedRealtime() + SCAN_WINDOW_MS;
                    failLink("Scooter scan failed (" + code + "). Please try again.");
                }
            }
        };
        activeScanCallback = callback;
        long now = SystemClock.elapsedRealtime();
        scanWaitMs(now);
        scanStarts.addLast(now);
        targetTimeout = () -> {
            synchronized (AndroidScooterBleBridge.this) {
                if (activeScanCallback == callback) failLink("Scooter not found. Check power and distance.");
            }
        };
        mainHandler.postDelayed(targetTimeout, 12_000L);
        targetScanner.startScan(null, new ScanSettings.Builder()
                .setScanMode(ScanSettings.SCAN_MODE_LOW_LATENCY).build(), callback);
    }

    @SuppressLint("MissingPermission")
    private synchronized void receiveTarget(ScanCallback source, ScanResult result, String expected) {
        if (source != activeScanCallback || result == null || result.getDevice() == null) return;
        try {
            ScanRecord record = result.getScanRecord();
            String name = record == null ? null : record.getDeviceName();
            if (name == null || name.isEmpty()) name = result.getDevice().getName();
            boolean hasService = record != null && record.getServiceUuids() != null
                    && record.getServiceUuids().contains(new ParcelUuid(SERVICE_UUID));
            // Retain the original service fallback for unnamed peripherals.
            // A different named Rydoz must not win a race against the requested ID.
            if (!expected.equals(name) && (!hasService || (name != null && name.startsWith("RYDOZ-")))) return;
            stopTargetScan();
            openGatt(result.getDevice());
        } catch (SecurityException | IllegalStateException | IllegalArgumentException error) {
            failLink("Could not connect to this scooter.");
        }
    }

    @SuppressLint("MissingPermission")
    private void openGatt(BluetoothDevice device) {
        emitStatus("Connecting to scooter...");
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
            gatt = device.connectGatt(context, false, gattCallback, BluetoothDevice.TRANSPORT_LE);
        } else {
            gatt = device.connectGatt(context, false, gattCallback);
        }
        if (gatt == null) throw new IllegalStateException("GATT unavailable");
        BluetoothGatt current = gatt;
        connectTimeout = () -> {
            synchronized (AndroidScooterBleBridge.this) {
                if (current == gatt && connecting) failLink("Could not connect. Please try again.");
            }
        };
        mainHandler.postDelayed(connectTimeout, 12_000L);
    }

    @JavascriptInterface
    public synchronized String sendCommand(String json) {
        try {
            JSONObject payload = new JSONObject(json);
            String command = payload.optString("command").trim();

            if (commandCharacteristic == null || gatt == null) {
                pendingCommand = command;
                emitStatus("Connecting to scooter...");
                return "{\"ok\":true,\"queued\":true}";
            }

            boolean started = writeCommand(command);
            return "{\"ok\":" + (started ? "true" : "false") + "}";
        } catch (SecurityException | IllegalStateException denied) {
            return linkError("bluetooth_unavailable", "Check Bluetooth and permissions.");
        } catch (JSONException error) {
            return "{\"ok\":false,\"error\":\"invalid_json\"}";
        }
    }

    @JavascriptInterface
    @SuppressLint("MissingPermission")
    public synchronized String readTelemetry(String json) {
        if (gatt == null || telemetryCharacteristic == null) {
            return "{\"ok\":false,\"error\":\"not_connected\"}";
        }

        boolean started;
        try {
            started = gatt.readCharacteristic(telemetryCharacteristic);
        } catch (SecurityException | IllegalStateException denied) {
            return linkError("bluetooth_unavailable", "Check Bluetooth and permissions.");
        }

        if (!started) {
            emitStatus("Could not read scooter data.");
        }

        return "{\"ok\":" + (started ? "true" : "false") + ",\"telemetry\":" + (lastTelemetryJson.isEmpty() ? "null" : lastTelemetryJson) + "}";
    }

    @JavascriptInterface
    public synchronized String getLastTelemetry() {
        return lastTelemetryJson.isEmpty() ? "{}" : lastTelemetryJson;
    }

    // WebView calls the bridge on its own thread. BLE and GATT callbacks also
    // enter this monitor, so an old session cannot stop or update a newer one.
    @JavascriptInterface
    public synchronized String startNearbyScan(String json) {
        JSONObject options = optionsOrEmpty(json);
        if (options.optBoolean("refresh", false)) {
            return requestNearby(true, options.optBoolean("systemDiscovery", true));
        }
        return requestNearby(false, false);
    }

    /** For the user's Refresh button only. Never call this on a repeating timer. */
    @JavascriptInterface
    public synchronized String refreshNearbyScan(String json) {
        return requestNearby(true, optionsOrEmpty(json).optBoolean("systemDiscovery", true));
    }

    private static JSONObject optionsOrEmpty(String json) {
        if (json != null && !json.trim().isEmpty()) {
            try {
                return new JSONObject(json);
            } catch (JSONException ignored) {
                // The original startNearbyScan accepted an unused string argument.
            }
        }
        return new JSONObject();
    }

    /** Call when leaving the Nearby screen. Does not disconnect a scooter. */
    @JavascriptInterface
    public synchronized String stopNearbyScan(String json) {
        nearbyScanRequested = false;
        deferredRefresh = false;
        deferredDiscovery = false;
        pauseNearbyScan();
        return "{\"ok\":true,\"stopped\":true}";
    }

    @JavascriptInterface
    public synchronized String getNearbyScanInfo() {
        return "{\"scanning\":" + (nearbyScanCallback != null)
                + ",\"monitoring\":" + (monitorCallback != null)
                + ",\"cachedDevices\":" + recent.size()
                + ",\"blePackets\":" + nearbyPacketCount
                + ",\"validBatteryPackets\":" + nearbyScooterCount
                + ",\"systemDiscovery\":" + JSONObject.quote(discoveryResult)
                + ",\"lastScanError\":" + lastScanError + "}";
    }

    private boolean missingConnectPermission() {
        return Build.VERSION.SDK_INT >= 31 && context.getApplicationInfo().targetSdkVersion >= 31
                && context.checkSelfPermission("android.permission.BLUETOOTH_CONNECT")
                != PackageManager.PERMISSION_GRANTED;
    }

    private String scanPermissionError() {
        if (Build.VERSION.SDK_INT < 23) return null;
        int target = context.getApplicationInfo().targetSdkVersion;
        if (Build.VERSION.SDK_INT >= 31 && target >= 31) {
            return missingConnectPermission()
                    || context.checkSelfPermission("android.permission.BLUETOOTH_SCAN")
                    != PackageManager.PERMISSION_GRANTED ? "nearby_permission" : null;
        }
        if (context.checkSelfPermission("android.permission.ACCESS_FINE_LOCATION")
                == PackageManager.PERMISSION_GRANTED) return null;
        if ((Build.VERSION.SDK_INT < 29 || target < 29)
                && context.checkSelfPermission("android.permission.ACCESS_COARSE_LOCATION")
                == PackageManager.PERMISSION_GRANTED) return null;
        return "location_permission";
    }

    private String nearbyError(String code, String message) {
        emitNearbyScanStatus(message);
        return "{\"ok\":false,\"error\":" + JSONObject.quote(code) + "}";
    }

    // Keep one slot in our local budget for a connection scan. The OS may
    // impose a different limit, or another component may scan under this UID.
    private long scanWaitMs(long now) {
        while (!scanStarts.isEmpty() && now - scanStarts.peekFirst() >= SCAN_WINDOW_MS) {
            scanStarts.removeFirst();
        }
        return scanStarts.size() < MAX_NEARBY_STARTS ? 0
                : scanStarts.peekFirst() + SCAN_WINDOW_MS - now;
    }

    @SuppressLint("MissingPermission")
    private String requestNearby(boolean refresh, boolean systemDiscovery) {
        if (!visible) return nearbyError("not_visible", "Open the app to refresh nearby devices.");
        String permission = scanPermissionError();
        if (permission != null) {
            pauseNearbyScan();
            return nearbyError(permission, permission.equals("location_permission")
                    ? "Allow Location access for Bluetooth scanning."
                    : "Allow Nearby devices access for Bluetooth scanning.");
        }
        if (bluetoothAdapter == null) {
            return nearbyError("scanner_unavailable", "Bluetooth is not available on this device.");
        }
        try {
            if (!bluetoothAdapter.isEnabled()) {
                pauseNearbyScan();
                return nearbyError("bluetooth_off", "Turn on Bluetooth to scan nearby scooters.");
            }
            if (!refresh) {
                nearbyScanRequested = true;
                autoStartMonitor();
            }
            if (!refresh && monitorCallback != null) {
                return "{\"ok\":true,\"alreadyScanning\":true,\"monitoring\":true}";
            }
            // While a link is being established, keep the adapter free.
            // An established GATT can share a BLE scan, but not heavy discovery.
            // The page's normal scan is allowed too: a scooter left connected
            // must not stop the other batteries from showing in the list.
            if (connecting || activeScanCallback != null) {
                if (refresh) {
                    deferredRefresh = true;
                    deferredDiscovery = systemDiscovery;
                }
                emitNearbyScanStatus("Bluetooth is busy. Nearby scanning will resume when ready.");
                return "{\"ok\":true,\"deferred\":true}";
            }
            if (!refresh && nearbyScanCallback != null) {
                return "{\"ok\":true,\"alreadyScanning\":true}";
            }
            long now = SystemClock.elapsedRealtime();
            if (refresh && nearbyScanCallback != null && manualScan
                    && now - nearbyStartedAt < TAP_GUARD_MS) {
                return "{\"ok\":true,\"coalesced\":true}";
            }
            long wait = Math.max(scanWaitMs(now), scanBlockedUntil - now);
            if (wait > 0) {
                // Leave a working scan in place when no new one can be started.
                emitNearbyScanStatus("Please wait " + ((wait + 999) / 1000) + " s before refreshing.");
                return "{\"ok\":false,\"error\":\"scan_cooldown\",\"retryAfterMs\":" + wait + "}";
            }

            stopNearbyScanner();
            if (!systemDiscovery) stopOwnDiscovery();
            BluetoothLeScanner scanner = bluetoothAdapter.getBluetoothLeScanner();
            if (scanner == null) {
                stopOwnDiscovery();
                return nearbyError("scanner_unavailable", "Bluetooth scanner unavailable. Please retry.");
            }
            ScanSettings settings = new ScanSettings.Builder()
                    .setScanMode(refresh ? ScanSettings.SCAN_MODE_LOW_LATENCY
                            : ScanSettings.SCAN_MODE_BALANCED)
                    .setReportDelay(0L)
                    .build();

            ScanCallback callback = new ScanCallback() {
                @Override public void onScanResult(int type, ScanResult result) {
                    receiveNearby(this, result);
                }
                @Override public void onBatchScanResults(List<ScanResult> results) {
                    if (results != null) {
                        for (ScanResult result : results) receiveNearby(this, result);
                    }
                }
                @Override public void onScanFailed(int code) {
                    failNearby(this, code);
                }
            };
            nearbyScanner = scanner;
            nearbyScanCallback = callback;
            manualScan = refresh;
            nearbyStartedAt = now;
            nearbyPacketCount = 0;
            nearbyScooterCount = 0;
            lastScanError = 0;
            discoveryResult = "off";
            scanStarts.addLast(now);
            scanner.startScan(null, settings, callback);
            if (nearbyScanCallback != callback) {
                return "{\"ok\":false,\"error\":\"scan_failed\"}";
            }

            // Only the manual path requests adapter discovery. It is best effort.
            // Battery/RSSI/MAC still come exclusively from BLE advertisements.
            if (systemDiscovery) discoveryResult = gatt == null ? requestDiscovery() : "skipped_connected";
            nearbyTimeout = () -> finishNearby(callback, refresh);
            mainHandler.postDelayed(nearbyTimeout, refresh ? REFRESH_MS : NORMAL_SCAN_MS);
            emitNearbyScanStatus("Searching for scooters...");
            return "{\"ok\":true,\"refresh\":" + refresh + ",\"systemDiscovery\":"
                    + JSONObject.quote(discoveryResult) + "}";
        } catch (SecurityException denied) {
            pauseNearbyScan();
            return nearbyError("permission_denied", "Allow Bluetooth scan and connect permissions.");
        } catch (IllegalStateException | IllegalArgumentException unavailable) {
            pauseNearbyScan();
            return nearbyError("scanner_unavailable", "Bluetooth scanner unavailable. Please retry.");
        }
    }

    @SuppressLint("MissingPermission")
    private String requestDiscovery() {
        try {
            if (bluetoothAdapter.isDiscovering()) return "already_running";
            if (discoveryTimeout != null) {
                mainHandler.removeCallbacks(discoveryTimeout);
                discoveryTimeout = null;
            }
            if (!bluetoothAdapter.startDiscovery()) return "unavailable";
            discoveryTimeout = new Runnable() {
                @Override public void run() {
                    synchronized (AndroidScooterBleBridge.this) {
                        if (discoveryTimeout == this) stopOwnDiscovery();
                    }
                }
            };
            mainHandler.postDelayed(discoveryTimeout, DISCOVERY_MS);
            return "requested";
        } catch (SecurityException | IllegalStateException ignored) {
            return "unavailable";
        }
    }

    @SuppressLint("MissingPermission")
    private void stopOwnDiscovery() {
        if (discoveryTimeout == null) return;
        mainHandler.removeCallbacks(discoveryTimeout);
        discoveryTimeout = null;
        try {
            bluetoothAdapter.cancelDiscovery();
        } catch (SecurityException | IllegalStateException ignored) {
            // Bluetooth may have been turned off since startDiscovery().
        }
    }

    private synchronized void receiveNearby(ScanCallback source, ScanResult result) {
        if (source != nearbyScanCallback) return;
        try {
            acceptAdvertisement(result, false);
        } catch (SecurityException denied) {
            pauseNearbyScan();
            emitNearbyScanStatus("Allow Nearby devices access and refresh.");
        }
    }

    private synchronized void failNearby(ScanCallback source, int code) {
        if (source != nearbyScanCallback) return;
        lastScanError = code;
        pauseNearbyScan();
        if (code == 6) { // SCAN_FAILED_SCANNING_TOO_FREQUENTLY on API 33+
            scanBlockedUntil = SystemClock.elapsedRealtime() + SCAN_WINDOW_MS;
            emitNearbyScanStatus("Bluetooth scan limited (6). Wait 30 seconds and retry.");
        } else {
            emitNearbyScanStatus("Bluetooth scan failed (" + code + "). Please try again.");
        }
    }

    private synchronized void finishNearby(ScanCallback source, boolean refresh) {
        if (source != nearbyScanCallback) return;
        int packets = nearbyPacketCount;
        int matches = nearbyScooterCount;
        pauseNearbyScan();
        if (refresh && nearbyScanRequested) {
            // A page that was listening before the tap gets its normal scan back.
            // There is no repeating refresh loop.
            resumeNearbyScan();
        } else {
            nearbyScanRequested = false;
        }
        if (monitorCallback != null) {
            emitNearbyScanStatus("Refresh complete. Battery monitoring is active.");
        } else if (matches == 0) {
            emitNearbyScanStatus(packets == 0
                    ? "No BLE packets received. Check Bluetooth, permissions and scooter power."
                    : "BLE devices detected, but no compatible Rydoz battery data received.");
        } else if (nearbyScanCallback == null) {
            emitNearbyScanStatus("Scan complete. Tap Refresh to scan again.");
        }
    }

    @SuppressLint("MissingPermission")
    private void stopNearbyScanner() {
        nearbyEpoch++;
        if (nearbyTimeout != null) mainHandler.removeCallbacks(nearbyTimeout);
        nearbyTimeout = null;
        ScanCallback old = nearbyScanCallback;
        BluetoothLeScanner scanner = nearbyScanner;
        nearbyScanCallback = null;
        nearbyScanner = null;
        if (old != null && scanner != null) {
            try {
                scanner.stopScan(old);
            } catch (SecurityException | IllegalStateException ignored) {
                // An adapter reset may have invalidated the scanner already.
            }
        }
    }

    private void pauseNearbyScan() {
        stopNearbyScanner();
        stopOwnDiscovery();
    }

    private synchronized void resumeNearbyScan() {
        if (connecting || activeScanCallback != null || gatt != null) return;
        if (deferredRefresh) {
            boolean discover = deferredDiscovery;
            deferredRefresh = false;
            deferredDiscovery = false;
            requestNearby(true, discover);
        } else if (nearbyScanRequested) {
            requestNearby(false, false);
        }
    }

    /** The Background Monitoring switch. Also undoes an earlier Off or "Stop all". */
    @JavascriptInterface
    public synchronized String startBatteryMonitor(String json) {
        monitorStoppedByUser = false;
        return startMonitor(false);
    }

    /**
     * Android stops the normal scan when staff open another app, and the online
     * count then falls to 0. Start the monitor while the app is still open. If it
     * cannot start, say nothing: the caller continues with the normal scan.
     */
    private void autoStartMonitor() {
        if (lifetime == null || monitorCallback != null || monitorStoppedByUser
                || connecting || activeScanCallback != null) return;
        long now = SystemClock.elapsedRealtime();
        if (now < nextAutoMonitorAt) return;
        nextAutoMonitorAt = now + AUTO_MONITOR_RETRY_MS;
        startMonitor(true);
    }

    private String monitorRefused(boolean quiet, String code, String message) {
        if (!quiet) emitNearbyScanStatus(message);
        return "{\"ok\":false,\"error\":" + JSONObject.quote(code) + "}";
    }

    /**
     * This one filtered scan is independent of temporary UI scans and GATT.
     * It can only be started while the app is visible.
     */
    @SuppressLint("MissingPermission")
    private String startMonitor(boolean quiet) {
        if (monitorCallback != null) return "{\"ok\":true,\"monitoring\":true}";
        if (lifetime == null) return monitorRefused(quiet, "service_required", "Install the Rydoz BLE service first.");
        if (!visible) return monitorRefused(quiet, "not_visible", "Start monitoring while the app is open.");
        String permission = scanPermissionError();
        if (permission != null) return monitorRefused(quiet, permission, "Allow Bluetooth scanning permissions first.");
        if ((Build.VERSION.SDK_INT == 29 || Build.VERSION.SDK_INT == 30)
                && context.checkSelfPermission("android.permission.ACCESS_BACKGROUND_LOCATION")
                != PackageManager.PERMISSION_GRANTED) {
            return monitorRefused(quiet, "background_location", "Allow background location for Android 10/11 monitoring.");
        }
        try {
            if (bluetoothAdapter == null || !bluetoothAdapter.isEnabled()) {
                return monitorRefused(quiet, "bluetooth_off", "Turn on Bluetooth to monitor batteries.");
            }
            long now = SystemClock.elapsedRealtime();
            if (scanWaitMs(now) > 0 || now < scanBlockedUntil) {
                return monitorRefused(quiet, "scan_cooldown", "Wait 30 seconds before starting the monitor.");
            }
            BluetoothLeScanner scanner = bluetoothAdapter.getBluetoothLeScanner();
            if (scanner == null) return monitorRefused(quiet, "scanner_unavailable", "Bluetooth scanner unavailable.");
            if (!beginWork()) return monitorRefused(quiet, "service_start_failed", "Could not start background monitoring.");

            // OR filters for the two wire formats in the supplied firmware bridge.
            List<ScanFilter> filters = Arrays.asList(
                    new ScanFilter.Builder().setManufacturerData(NEARBY_MANUFACTURER_ID,
                            new byte[]{(byte) NEARBY_PROTOCOL_VERSION}).build(),
                    new ScanFilter.Builder().setServiceData(new ParcelUuid(SERVICE_UUID), new byte[0]).build()
            );
            ScanSettings settings = new ScanSettings.Builder()
                    .setScanMode(ScanSettings.SCAN_MODE_LOW_POWER).setReportDelay(0L).build();
            ScanCallback callback = new ScanCallback() {
                @Override public void onScanResult(int type, ScanResult result) {
                    receiveMonitor(this, result);
                }
                @Override public void onBatchScanResults(List<ScanResult> results) {
                    if (results != null) {
                        for (ScanResult result : results) receiveMonitor(this, result);
                    }
                }
                @Override public void onScanFailed(int code) {
                    synchronized (AndroidScooterBleBridge.this) {
                        if (this != monitorCallback) return;
                        if (code == 6) scanBlockedUntil = SystemClock.elapsedRealtime() + SCAN_WINDOW_MS;
                        monitorFailed("monitor_scan_" + code);
                    }
                }
            };
            monitorError = "";
            monitorScanner = scanner;
            monitorCallback = callback;
            scanStarts.addLast(now);
            scanner.startScan(filters, settings, callback);
            if (monitorCallback != callback) return "{\"ok\":false,\"error\":\"monitor_failed\"}";
            if (nearbyScanCallback != null && !manualScan) pauseNearbyScan();
            emitNearbyScanStatus("Battery monitoring enabled.");
            return "{\"ok\":true,\"monitoring\":true}";
        } catch (SecurityException | IllegalStateException | IllegalArgumentException error) {
            monitorFailed("monitor_unavailable");
            return "{\"ok\":false,\"error\":\"monitor_unavailable\"}";
        }
    }

    private synchronized void receiveMonitor(ScanCallback source, ScanResult result) {
        if (source != monitorCallback) return;
        try {
            acceptAdvertisement(result, true);
        } catch (SecurityException denied) {
            monitorFailed("permission_denied");
        }
    }

    private void monitorFailed(String code) {
        monitorError = code;
        stopMonitor();
        emitNearbyScanStatus("Battery monitoring stopped (" + code + ").");
    }

    @JavascriptInterface
    public synchronized String stopBatteryMonitor(String json) {
        monitorStoppedByUser = true;
        stopMonitor();
        return "{\"ok\":true,\"monitoring\":false}";
    }

    @SuppressLint("MissingPermission")
    private void stopMonitor() {
        ScanCallback old = monitorCallback;
        monitorCallback = null;
        BluetoothLeScanner scanner = monitorScanner;
        monitorScanner = null;
        if (scanner != null && old != null) {
            try { scanner.stopScan(old); }
            catch (SecurityException | IllegalStateException ignored) { }
        }
        recent.clear();
        finishWorkIfIdle();
        if (old != null && visible && nearbyScanRequested && nearbyScanCallback == null
                && !hasLink() && monitorError.isEmpty()) resumeNearbyScan();
    }

    private static final class BatterySample {
        final String id, mac;
        final int battery, rssi;
        final boolean charging;
        final long at = SystemClock.elapsedRealtime();
        final long receivedAt = System.currentTimeMillis();
        long hiddenSentAt;
        BatterySample(String id, int battery, boolean charging, ScanResult result) {
            this.id = id;
            this.battery = battery;
            this.charging = charging;
            this.rssi = result.getRssi();
            this.mac = result.getDevice().getAddress();
        }
    }

    @SuppressLint("MissingPermission")
    private void acceptAdvertisement(ScanResult result, boolean fromMonitor) {
        if (result == null || result.getDevice() == null || result.getScanRecord() == null) return;
        if (!fromMonitor) nearbyPacketCount++;
        ScanRecord record = result.getScanRecord();
        byte[] payload = record.getManufacturerSpecificData(NEARBY_MANUFACTURER_ID);
        BatterySample sample = null;
        if (payload != null && payload.length >= 3 && (payload[0] & 0xFF) == NEARBY_PROTOCOL_VERSION) {
            int battery = payload[1] & 0xFF;
            boolean flag = payload.length >= 4 && (payload[2] == 0 || payload[2] == 1);
            int offset = flag ? 3 : 2;
            String id = new String(payload, offset, payload.length - offset, StandardCharsets.UTF_8).trim();
            if (!id.isEmpty() && battery <= 100) {
                sample = new BatterySample(id, battery, flag && payload[2] == 1, result);
            }
        }
        if (sample == null) {
            JSONObject data = parseJson(record.getServiceData(new ParcelUuid(SERVICE_UUID)));
            if (data == null || !data.has("battery")) return;
            int battery = data.optInt("battery", -1);
            String id = data.optString("id", "").trim();
            if (id.isEmpty()) {
                String name = record.getDeviceName();
                if (name == null || name.isEmpty()) name = result.getDevice().getName();
                if (name != null && name.startsWith("RYDOZ-")) id = name.substring(6).trim();
            }
            if (battery < 0 || battery > 100 || id.isEmpty()) return;
            boolean charging = data.optBoolean("charging", data.optBoolean("chg", false));
            sample = new BatterySample(id, battery, charging, result);
        }
        if (!fromMonitor) nearbyScooterCount++;
        if (monitorCallback != null) {
            // Do not move the deduplication window on every duplicate.
            BatterySample old = recent.get(sample.mac);
            if (old != null && sample.at - old.at < 350 && sample.battery == old.battery
                    && sample.charging == old.charging && sample.id.equals(old.id)) return;
            if (old != null) sample.hiddenSentAt = old.hiddenSentAt;
            recent.remove(sample.mac);
            recent.put(sample.mac, sample);
            if (recent.size() > 64) recent.remove(recent.keySet().iterator().next());
        }
        if (visible) {
            emitNearbyScanStatus("Found " + sample.id + " at " + sample.battery + "%.");
            sendSample(sample, false);
        } else if (fromMonitor && sample.at - sample.hiddenSentAt >= HIDDEN_SAMPLE_MS) {
            // The page keeps reporting the online count while staff use another
            // app, so it still needs readings. Fewer are enough when hidden.
            sample.hiddenSentAt = sample.at;
            postJs(sampleScript(sample, false), -1, true);
        }
    }

    private JSONObject parseJson(byte[] bytes) {
        if (bytes == null || bytes.length == 0) {
            return null;
        }

        try {
            return new JSONObject(new String(bytes, StandardCharsets.UTF_8));
        } catch (JSONException error) {
            return null;
        }
    }

    private final BluetoothGattCallback gattCallback = new BluetoothGattCallback() {
        @SuppressLint("MissingPermission")
        @Override
        public void onConnectionStateChange(BluetoothGatt bluetoothGatt, int status, int newState) {
            synchronized (AndroidScooterBleBridge.this) {
                if (bluetoothGatt != gatt) return;
                try {
                    if (status != BluetoothGatt.GATT_SUCCESS || newState == BluetoothProfile.STATE_DISCONNECTED) {
                        failLink("Bluetooth disconnected.");
                    } else if (newState == BluetoothProfile.STATE_CONNECTED) {
                        if (!bluetoothGatt.discoverServices()) failLink("Could not discover scooter services.");
                    }
                } catch (SecurityException | IllegalStateException unavailable) {
                    failLink("Bluetooth unavailable. Please check permissions.");
                }
            }
        }

        @SuppressLint("MissingPermission")
        @Override
        public void onServicesDiscovered(BluetoothGatt bluetoothGatt, int status) {
            synchronized (AndroidScooterBleBridge.this) {
                if (bluetoothGatt != gatt) return;
                try {
                    if (status != BluetoothGatt.GATT_SUCCESS || bluetoothGatt.getService(SERVICE_UUID) == null) {
                        failLink("Scooter service unavailable. Please try again.");
                        return;
                    }

                    commandCharacteristic = bluetoothGatt.getService(SERVICE_UUID).getCharacteristic(COMMAND_UUID);
                    telemetryCharacteristic = bluetoothGatt.getService(SERVICE_UUID).getCharacteristic(TELEMETRY_UUID);

                    if (commandCharacteristic == null) {
                        failLink("Scooter command characteristic unavailable.");
                        return;
                    }
                    if (connectTimeout != null) mainHandler.removeCallbacks(connectTimeout);
                    connectTimeout = null;
                    if (telemetryCharacteristic != null) {
                        bluetoothGatt.setCharacteristicNotification(telemetryCharacteristic, true);
                        BluetoothGattDescriptor descriptor = telemetryCharacteristic.getDescriptor(CCCD_UUID);

                        if (descriptor != null) {
                            descriptor.setValue(BluetoothGattDescriptor.ENABLE_NOTIFICATION_VALUE);
                            bluetoothGatt.writeDescriptor(descriptor);
                        }
                    }

                    connecting = false;
                    emitConnected(pendingScooterId);
                    if (deferredRefresh && visible) {
                        boolean discover = deferredDiscovery;
                        deferredRefresh = false;
                        deferredDiscovery = false;
                        requestNearby(true, discover);
                    }

                    if (pendingCommand != null && !pendingCommand.isEmpty()) {
                        writeCommand(pendingCommand);
                        pendingCommand = "";
                    }
                } catch (SecurityException | IllegalStateException unavailable) {
                    failLink("Bluetooth unavailable. Please check permissions.");
                }
            }
        }

        @Override
        public void onCharacteristicChanged(BluetoothGatt bluetoothGatt, BluetoothGattCharacteristic characteristic) {
            synchronized (AndroidScooterBleBridge.this) {
                if (bluetoothGatt != gatt) return;
                try {
                    if (characteristic.getValue() != null && TELEMETRY_UUID.equals(characteristic.getUuid())) {
                        String telemetry = new String(characteristic.getValue(), StandardCharsets.UTF_8);
                        handleTelemetry(telemetry);
                    }
                } catch (SecurityException | IllegalStateException unavailable) {
                    failLink("Bluetooth unavailable. Please check permissions.");
                }
            }
        }

        @Override
        public void onCharacteristicRead(BluetoothGatt bluetoothGatt, BluetoothGattCharacteristic characteristic, int status) {
            synchronized (AndroidScooterBleBridge.this) {
                if (bluetoothGatt != gatt) return;
                try {
                    if (characteristic.getValue() != null && TELEMETRY_UUID.equals(characteristic.getUuid()) && status == BluetoothGatt.GATT_SUCCESS) {
                        String telemetry = new String(characteristic.getValue(), StandardCharsets.UTF_8);
                        handleTelemetry(telemetry);
                    }
                } catch (SecurityException | IllegalStateException unavailable) {
                    failLink("Bluetooth unavailable. Please check permissions.");
                }
            }
        }

        @Override
        public void onCharacteristicWrite(BluetoothGatt bluetoothGatt, BluetoothGattCharacteristic characteristic, int status) {
            synchronized (AndroidScooterBleBridge.this) {
                if (bluetoothGatt != gatt) return;
                try {
                    if (COMMAND_UUID.equals(characteristic.getUuid())) {
                        if (status != BluetoothGatt.GATT_SUCCESS) {
                            emitStatus("Could not send command. Please try again.");
                        }
                    }
                } catch (SecurityException | IllegalStateException unavailable) {
                    failLink("Bluetooth unavailable. Please check permissions.");
                }
            }
        }
    };

    private void emitStatus(String message) {
        emitJs("window.dispatchEvent(new CustomEvent('scooter:ble-status',{detail:{message:" + JSONObject.quote(message) + "}}))");
    }

    @SuppressLint("MissingPermission")
    private boolean writeCommand(String command) {
        if (commandCharacteristic == null || gatt == null) {
            pendingCommand = command;
            return true;
        }

        commandCharacteristic.setWriteType(BluetoothGattCharacteristic.WRITE_TYPE_DEFAULT);
        commandCharacteristic.setValue((command + "\n").getBytes(StandardCharsets.UTF_8));

        boolean started = gatt.writeCharacteristic(commandCharacteristic);

        if (!started) {
            emitStatus("Sending command...");
            BluetoothGatt owner = gatt;
            mainHandler.postDelayed(() -> {
                synchronized (AndroidScooterBleBridge.this) {
                    if (gatt != owner) return;
                    try {
                        retryCommandWrite(command);
                    } catch (SecurityException | IllegalStateException denied) {
                        emitStatus("Could not send command. Check Bluetooth and permissions.");
                    }
                }
            }, COMMAND_WRITE_RETRY_MS);
        }

        return started;
    }

    @SuppressLint("MissingPermission")
    private void retryCommandWrite(String command) {
        if (commandCharacteristic == null || gatt == null) {
            pendingCommand = command;
            return;
        }

        commandCharacteristic.setWriteType(BluetoothGattCharacteristic.WRITE_TYPE_DEFAULT);
        commandCharacteristic.setValue((command + "\n").getBytes(StandardCharsets.UTF_8));

        boolean started = gatt.writeCharacteristic(commandCharacteristic);

        if (!started) {
            pendingCommand = command;
            emitStatus("Sending command...");
        }
    }

    private void emitConnected(String scooterId) {
        emitJs("window.dispatchEvent(new CustomEvent('scooter:ble-connected',{detail:{scooterId:" + JSONObject.quote(scooterId) + "}}))");
    }

    private void handleTelemetry(String json) {
        JSONObject data = parseJson(json.getBytes(StandardCharsets.UTF_8));
        if (data == null) return;
        lastTelemetryJson = data.toString();
        emitTelemetry(lastTelemetryJson);
    }

    private void emitTelemetry(String json) {
        emitJs("window.dispatchEvent(new CustomEvent('scooter:telemetry',{detail:JSON.parse("
                + JSONObject.quote(json) + ")}))");
    }

    private void sendSample(BatterySample sample, boolean cached) {
        emitNearbyJs(sampleScript(sample, cached));
    }

    private static String sampleScript(BatterySample sample, boolean cached) {
        return "window.dispatchEvent(new CustomEvent('scooter:nearby-telemetry',{detail:{"
                + "scooterId:" + JSONObject.quote(sample.id)
                + ",battery:" + sample.battery
                + ",charging:" + sample.charging
                + ",rssi:" + sample.rssi
                + ",mac:" + JSONObject.quote(sample.mac)
                + ",cached:" + cached + ",receivedAt:" + sample.receivedAt
                + "}}))";
    }

    private void emitNearbyScanStatus(String message) {
        emitNearbyJs("window.dispatchEvent(new CustomEvent('scooter:nearby-scan-status',{detail:{message:"
                + JSONObject.quote(message) + "}}))");
    }

    private void emitJs(String script) { postJs(script, -1, false); }
    private void emitNearbyJs(String script) { postJs(script, nearbyEpoch, false); }

    // Only monitor readings use allowHidden. Everything else waits for the app to open.
    private void postJs(String script, long scanEpoch, boolean allowHidden) {
        if ((!visible && !allowHidden) || viewRef.get() == null) return;
        long target = uiEpoch;
        mainHandler.post(() -> {
            WebView view;
            synchronized (AndroidScooterBleBridge.this) {
                if ((!visible && !allowHidden) || target != uiEpoch || (scanEpoch >= 0 && scanEpoch != nearbyEpoch)) return;
                view = viewRef.get();
            }
            if (view != null) view.evaluateJavascript(script, null);
        });
    }
}
