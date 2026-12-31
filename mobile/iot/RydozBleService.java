package com.example.taurus;

import android.app.Activity;
import android.app.Notification;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.app.Service;
import android.bluetooth.BluetoothAdapter;
import android.bluetooth.BluetoothManager;
import android.content.BroadcastReceiver;
import android.content.ComponentName;
import android.content.Context;
import android.content.Intent;
import android.content.IntentFilter;
import android.content.ServiceConnection;
import android.content.pm.ServiceInfo;
import android.os.Binder;
import android.os.Build;
import android.os.Handler;
import android.os.IBinder;
import android.os.Looper;
import android.util.Log;
import android.webkit.WebView;

/** Same-process started + bound service. Use one Host per Rydoz WebView. */
public final class RydozBleService extends Service {
    private static final String CHANNEL = "rydoz_bluetooth";
    private static final String STOP = "com.example.taurus.rydoz.STOP";
    private static final int NOTIFICATION_ID = 7312;
    private final Handler main = new Handler(Looper.getMainLooper());
    private final LocalBinder binder = new LocalBinder();
    private AndroidScooterBleBridge bridge;
    private BluetoothAdapter adapter;
    private boolean foreground;
    private boolean receiverRegistered;
    private boolean destroyed;

    private final class LocalBinder extends Binder {
        AndroidScooterBleBridge getBridge() { return bridge; }
    }

    // Verify the real adapter state before acting on a system broadcast.
    private final BroadcastReceiver stateReceiver = new BroadcastReceiver() {
        @Override public void onReceive(Context context, Intent intent) {
            if (!BluetoothAdapter.ACTION_STATE_CHANGED.equals(intent.getAction())) return;
            try {
                if (adapter == null || adapter.getState() == BluetoothAdapter.STATE_OFF) bridge.shutdown();
            } catch (SecurityException revoked) {
                bridge.shutdown();
            }
        }
    };

    @Override public void onCreate() {
        super.onCreate();
        BluetoothManager manager = (BluetoothManager) getSystemService(BLUETOOTH_SERVICE);
        adapter = manager == null ? null : manager.getAdapter();
        bridge = new AndroidScooterBleBridge(getApplicationContext(), null, adapter);
        bridge.setLifetime(new AndroidScooterBleBridge.Lifetime() {
            @Override public boolean begin() {
                Intent start = new Intent(RydozBleService.this, RydozBleService.class);
                try {
                    ComponentName name = Build.VERSION.SDK_INT >= 26
                            ? startForegroundService(start) : startService(start);
                    return name != null;
                } catch (IllegalStateException | SecurityException error) {
                    Log.w("RydozBLE", "Foreground service start rejected", error);
                    return false;
                }
            }
            @Override public void end() {
                main.post(() -> { if (!destroyed && foreground) stopIfIdle(); });
            }
        });
        IntentFilter filter = new IntentFilter(BluetoothAdapter.ACTION_STATE_CHANGED);
        if (Build.VERSION.SDK_INT >= 33) {
            registerReceiver(stateReceiver, filter, Context.RECEIVER_EXPORTED);
        } else {
            registerReceiver(stateReceiver, filter);
        }
        receiverRegistered = true;
    }

    @Override public IBinder onBind(Intent intent) { return binder; }

    @Override public int onStartCommand(Intent intent, int flags, int startId) {
        if (intent != null && STOP.equals(intent.getAction())) {
            bridge.stopAllByUser();
            stopIfIdle();
            return START_NOT_STICKY;
        }
        try {
            Notification notification = buildNotification();
            if (Build.VERSION.SDK_INT >= 29) {
                startForeground(NOTIFICATION_ID, notification,
                        ServiceInfo.FOREGROUND_SERVICE_TYPE_CONNECTED_DEVICE);
            } else {
                startForeground(NOTIFICATION_ID, notification);
            }
            foreground = true;
        } catch (RuntimeException unavailable) {
            Log.e("RydozBLE", "Check foreground service declaration and Bluetooth grants", unavailable);
            bridge.shutdown();
        }
        // A failure or a fast Disconnect can arrive before this start request.
        stopIfIdle();
        return START_NOT_STICKY;
    }

    private Notification buildNotification() {
        Notification.Builder builder;
        if (Build.VERSION.SDK_INT >= 26) {
            NotificationManager manager = (NotificationManager) getSystemService(NOTIFICATION_SERVICE);
            manager.createNotificationChannel(new NotificationChannel(
                    CHANNEL, "Rydoz Bluetooth", NotificationManager.IMPORTANCE_LOW));
            builder = new Notification.Builder(this, CHANNEL);
        } else {
            builder = new Notification.Builder(this).setPriority(Notification.PRIORITY_LOW);
        }
        int flags = PendingIntent.FLAG_UPDATE_CURRENT;
        if (Build.VERSION.SDK_INT >= 23) flags |= PendingIntent.FLAG_IMMUTABLE;
        // Return to the HomeActivity that is already open. Opening the launcher
        // screen here could start a second copy, and only one can own Bluetooth.
        Intent open = new Intent(this, HomeActivity.class)
                .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_SINGLE_TOP
                        | Intent.FLAG_ACTIVITY_CLEAR_TOP);
        builder.setContentIntent(PendingIntent.getActivity(this, 8, open, flags));
        Intent stop = new Intent(this, RydozBleService.class).setAction(STOP);
        return builder.setSmallIcon(android.R.drawable.stat_sys_data_bluetooth)
                .setContentTitle("Rydoz Bluetooth")
                .setContentText("Scooter connection or battery monitoring is active.")
                .setOnlyAlertOnce(true).setOngoing(true)
                .addAction(android.R.drawable.ic_menu_close_clear_cancel, "Stop all",
                        PendingIntent.getService(this, 9, stop, flags))
                .build();
    }

    private void stopIfIdle() {
        if (bridge.hasWork()) return;
        if (foreground) stopForeground(true);
        foreground = false;
        stopSelf();
    }

    @Override public void onDestroy() {
        destroyed = true;
        if (receiverRegistered) unregisterReceiver(stateReceiver);
        main.removeCallbacksAndMessages(null);
        bridge.setLifetime(null);
        bridge.shutdown();
        if (foreground) stopForeground(true);
        super.onDestroy();
    }

    /**
     * Construct in Activity.onCreate, AFTER configuring the trusted WebView
     * but BEFORE loadUrl/restoreState. Call onStart, onStop and close as shown
     * in the integration example. Never add a second bridge under the same name.
     */
    public static final class Host implements ServiceConnection {
        private final Activity owner;
        private final WebView view;
        private final String jsName;
        private final Runnable loadPage;
        private AndroidScooterBleBridge session;
        private boolean bound, shown, closed;

        public Host(Activity owner, WebView view, String jsName, Runnable loadPage) {
            this.owner = owner;
            this.view = view;
            this.jsName = jsName;
            this.loadPage = loadPage;
            Intent intent = new Intent(owner, RydozBleService.class);
            bound = owner.bindService(intent, this, Context.BIND_AUTO_CREATE);
            if (!bound) throw new IllegalStateException("Declare RydozBleService in AndroidManifest.xml");
        }

        @Override public void onServiceConnected(ComponentName name, IBinder service) {
            if (closed) return;
            session = ((LocalBinder) service).getBridge();
            session.attachUi(owner, view, shown);
            view.addJavascriptInterface(session, jsName);
            loadPage.run();
        }

        @Override public void onServiceDisconnected(ComponentName name) {
            if (closed) return;
            view.removeJavascriptInterface(jsName);
            session = null;
        }

        public void onStart() {
            shown = true;
            if (session != null) session.setUiVisible(view, true);
        }

        public void onStop() {
            shown = false;
            if (session != null) session.setUiVisible(view, false);
        }

        public void close() {
            if (closed) return;
            closed = true;
            if (session != null) session.detachUi(view);
            view.removeJavascriptInterface(jsName);
            if (bound) owner.unbindService(this);
            bound = false;
            session = null;
        }
    }
}
