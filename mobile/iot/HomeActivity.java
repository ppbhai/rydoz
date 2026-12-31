package com.example.taurus;

import android.Manifest;
import android.annotation.SuppressLint;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.graphics.Bitmap;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.os.Environment;
import android.os.Handler;
import android.provider.MediaStore;
import android.view.View;
import android.webkit.PermissionRequest;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.ProgressBar;
import android.widget.Toast;
import android.webkit.CookieManager;

import androidx.appcompat.app.AppCompatActivity;
import androidx.core.app.ActivityCompat;
import androidx.core.content.ContextCompat;
import androidx.core.content.FileProvider;

import java.io.File;
import java.io.IOException;

public class HomeActivity extends AppCompatActivity {

    private WebView webView;
    private ProgressBar loader;

    // Connects this screen to the Bluetooth service (RydozBleService).
    private RydozBleService.Host bleHost;

    private static final String WEBSITE_URL = "https://gujmart.in/rydoz/public";

    private boolean doubleBackToExitPressedOnce = false;

    private ValueCallback<Uri[]> filePathCallback;
    private Uri cameraImageUri;

    private static final int FILE_CHOOSER_REQUEST_CODE = 100;
    private static final int CAMERA_PERMISSION_CODE = 101;
    private static final int BLUETOOTH_PERMISSION_CODE = 102;
    private static final int NOTIFICATION_PERMISSION_CODE = 103;

    @SuppressLint("JavascriptInterface")
    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        setContentView(R.layout.activity_home);

        webView = findViewById(R.id.webv);
        loader = findViewById(R.id.loader);

        // Camera permission first, then Bluetooth / Nearby devices permission
        if (ContextCompat.checkSelfPermission(this, Manifest.permission.CAMERA)
                != PackageManager.PERMISSION_GRANTED) {

            ActivityCompat.requestPermissions(this,
                    new String[]{Manifest.permission.CAMERA},
                    CAMERA_PERMISSION_CODE);

        } else {
            requestBluetoothPermissions();
        }

        CookieManager cookieManager = CookieManager.getInstance();
        cookieManager.setAcceptCookie(true);
        if (Build.VERSION.SDK_INT >= 21) {
            cookieManager.setAcceptThirdPartyCookies(webView, true);
        }

        WebSettings webSettings = webView.getSettings();
        webSettings.setJavaScriptEnabled(true);
        webSettings.setDomStorageEnabled(true);
        webSettings.setSaveFormData(true);
        webSettings.setDatabaseEnabled(true);
        webSettings.setAllowFileAccess(true);
        webSettings.setAllowContentAccess(true);
        webSettings.setLoadsImagesAutomatically(true);
        webSettings.setBlockNetworkImage(false);
        webSettings.setCacheMode(WebSettings.LOAD_DEFAULT);
        webSettings.setUseWideViewPort(true);
        webSettings.setLoadWithOverviewMode(true);
        webSettings.setBuiltInZoomControls(false);
        webSettings.setDisplayZoomControls(false);
        webSettings.setMediaPlaybackRequiresUserGesture(false);

        webView.setLayerType(View.LAYER_TYPE_HARDWARE, null);

        webView.setWebViewClient(new WebViewClient() {

            @Override
            public void onPageStarted(WebView view, String url, Bitmap favicon) {
                loader.setVisibility(View.VISIBLE);
            }

            @Override
            public void onPageFinished(WebView view, String url) {
                loader.setVisibility(View.GONE);

                if (url.contains("userlogin")) {
                    CookieManager.getInstance().flush();
                }
            }

            @Override
            public boolean shouldOverrideUrlLoading(WebView view, String url) {

                if (url.contains("userlogout")) {

                    CookieManager cookieManager = CookieManager.getInstance();

                    cookieManager.removeAllCookies(null);
                    cookieManager.removeSessionCookies(null);
                    cookieManager.flush();

                    view.clearCache(true);
                    view.clearHistory();

                    //view.loadUrl("https://gujmart.in/rydoz/public/userlogin");

                    return true;
                }

                view.loadUrl(url);
                return true;
            }
        });

        webView.setWebChromeClient(new WebChromeClient() {

            @Override
            public void onPermissionRequest(final PermissionRequest request) {
                runOnUiThread(() -> request.grant(request.getResources()));
            }

            @Override
            public void onProgressChanged(WebView view, int newProgress) {

                if (newProgress < 100) {
                    loader.setVisibility(View.VISIBLE);
                } else {
                    loader.setVisibility(View.GONE);
                }
            }

            @Override
            public boolean onShowFileChooser(WebView webView,
                                             ValueCallback<Uri[]> filePathCallback,
                                             FileChooserParams fileChooserParams) {

                if (HomeActivity.this.filePathCallback != null) {
                    HomeActivity.this.filePathCallback.onReceiveValue(null);
                }

                HomeActivity.this.filePathCallback = filePathCallback;

                Intent takePictureIntent = new Intent(MediaStore.ACTION_IMAGE_CAPTURE);

                File photoFile = null;
                try {
                    photoFile = createImageFile();
                } catch (IOException e) {
                    e.printStackTrace();
                }

                if (photoFile != null) {
                    cameraImageUri = FileProvider.getUriForFile(
                            HomeActivity.this,
                            getPackageName() + ".provider",
                            photoFile
                    );
                    takePictureIntent.putExtra(MediaStore.EXTRA_OUTPUT, cameraImageUri);
                }

                Intent contentIntent = new Intent(Intent.ACTION_GET_CONTENT);
                contentIntent.addCategory(Intent.CATEGORY_OPENABLE);
                contentIntent.setType("image/*");

                Intent[] intentArray = new Intent[]{takePictureIntent};

                Intent chooser = new Intent(Intent.ACTION_CHOOSER);
                chooser.putExtra(Intent.EXTRA_INTENT, contentIntent);
                chooser.putExtra(Intent.EXTRA_TITLE, "Select Image");
                chooser.putExtra(Intent.EXTRA_INITIAL_INTENTS, intentArray);

                startActivityForResult(chooser, FILE_CHOOSER_REQUEST_CODE);

                return true;
            }
        });

        // The website calls window.ScooterBle, so this name must not change.
        // The page opens only after the Bluetooth service is ready. Do not add
        // another addJavascriptInterface(...) or loadUrl(...) here.
        bleHost = new RydozBleService.Host(this, webView, "ScooterBle",
                () -> webView.loadUrl(WEBSITE_URL));
    }

    @Override
    protected void onStart() {
        super.onStart();
        if (bleHost != null) {
            bleHost.onStart();
        }
    }

    @Override
    protected void onStop() {
        if (bleHost != null) {
            bleHost.onStop();
        }
        super.onStop();
    }

    @Override
    protected void onDestroy() {
        // Does not disconnect the scooter: the service keeps it connected.
        if (bleHost != null) {
            bleHost.close();
        }
        super.onDestroy();
    }

    // Android 13+: shows the "Rydoz Bluetooth" notification and its Stop all button.
    private void requestNotificationPermission() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU
                && ContextCompat.checkSelfPermission(this, Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED) {

            ActivityCompat.requestPermissions(this,
                    new String[]{Manifest.permission.POST_NOTIFICATIONS},
                    NOTIFICATION_PERMISSION_CODE);
        }
    }

    private void requestBluetoothPermissions() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {

            if (ContextCompat.checkSelfPermission(this, Manifest.permission.BLUETOOTH_SCAN) != PackageManager.PERMISSION_GRANTED
                    || ContextCompat.checkSelfPermission(this, Manifest.permission.BLUETOOTH_CONNECT) != PackageManager.PERMISSION_GRANTED) {

                ActivityCompat.requestPermissions(this,
                        new String[]{
                                Manifest.permission.BLUETOOTH_SCAN,
                                Manifest.permission.BLUETOOTH_CONNECT
                        },
                        BLUETOOTH_PERMISSION_CODE);
            } else {
                requestNotificationPermission();
            }

        } else {

            if (ContextCompat.checkSelfPermission(this, Manifest.permission.ACCESS_FINE_LOCATION) != PackageManager.PERMISSION_GRANTED) {

                ActivityCompat.requestPermissions(this,
                        new String[]{Manifest.permission.ACCESS_FINE_LOCATION},
                        BLUETOOTH_PERMISSION_CODE);
            }
        }
    }

    @Override
    public void onRequestPermissionsResult(int requestCode, String[] permissions, int[] grantResults) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults);

        if (requestCode == CAMERA_PERMISSION_CODE) {

            if (grantResults.length > 0 && grantResults[0] == PackageManager.PERMISSION_GRANTED) {
                Toast.makeText(this, "Camera permission allowed", Toast.LENGTH_SHORT).show();
            } else {
                Toast.makeText(this, "Camera permission required for upload/QR scan", Toast.LENGTH_LONG).show();
            }

            // Camera permission dialog complete thay pachhi Nearby devices / Bluetooth permission ask thase
            requestBluetoothPermissions();
        }

        if (requestCode == BLUETOOTH_PERMISSION_CODE) {
            boolean granted = true;

            if (grantResults.length == 0) {
                granted = false;
            } else {
                for (int result : grantResults) {
                    if (result != PackageManager.PERMISSION_GRANTED) {
                        granted = false;
                        break;
                    }
                }
            }

            if (granted) {
                Toast.makeText(this, "Nearby devices permission allowed", Toast.LENGTH_SHORT).show();

                // The page may have opened before the permission was allowed. Scan again now.
                webView.evaluateJavascript("window.ScooterIot && window.ScooterIot.startNearbyScan()", null);
                requestNotificationPermission();
            } else {
                Toast.makeText(this, "Nearby devices permission required for scooter connection", Toast.LENGTH_LONG).show();
            }
        }
    }

    private File createImageFile() throws IOException {
        String fileName = "IMG_" + System.currentTimeMillis();
        File storageDir = getExternalFilesDir(Environment.DIRECTORY_PICTURES);
        return File.createTempFile(fileName, ".jpg", storageDir);
    }

    @Override
    protected void onActivityResult(int requestCode, int resultCode, Intent data) {

        super.onActivityResult(requestCode, resultCode, data);

        if (requestCode == FILE_CHOOSER_REQUEST_CODE) {

            if (filePathCallback == null) return;

            Uri[] results = null;

            if (resultCode == RESULT_OK) {
                if (data == null || data.getData() == null) {
                    if (cameraImageUri != null) {
                        results = new Uri[]{cameraImageUri};
                    }
                } else {
                    results = new Uri[]{data.getData()};
                }
            }

            filePathCallback.onReceiveValue(results);
            filePathCallback = null;
        }
    }

    @Override
    public void onBackPressed() {

        String HOME_URL = "https://gujmart.in/rydoz/public/index";
        String currentUrl = webView.getUrl();

        if (currentUrl != null && currentUrl.matches("https://gujmart.in/rydoz/public/collect-payment/.*")) {

            if (webView.canGoBack()) {
                webView.goBack();
            }

            return;
        }

        if (currentUrl != null && !currentUrl.equals(HOME_URL)) {
            webView.loadUrl(HOME_URL);
        } else {

            if (doubleBackToExitPressedOnce) {
                super.onBackPressed();
                return;
            }

            this.doubleBackToExitPressedOnce = true;
            Toast.makeText(this, "Press back again to exit", Toast.LENGTH_SHORT).show();

            new Handler().postDelayed(() -> doubleBackToExitPressedOnce = false, 2000);
        }
    }
}