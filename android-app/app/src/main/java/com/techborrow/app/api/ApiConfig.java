package com.techborrow.app.api;

import android.content.Context;
import android.content.SharedPreferences;

/**
 * Configurable base URL for the TechBorrow REST API.
 *
 * The base URL is NOT hard-coded to "localhost": on an Android device "localhost"
 * is the phone itself, not the computer running XAMPP.
 *
 *  - Android emulator  -> http://10.0.2.2/techborrow/api/v1/   (10.0.2.2 = the host computer)
 *  - Physical device   -> http://<computer LAN IP>/techborrow/api/v1/  e.g. http://192.168.1.10/techborrow/api/v1/
 *                         (phone and computer on the same Wi-Fi network)
 *  - Production        -> https://<your domain>/api/v1/
 *
 * The value is stored in private SharedPreferences so it can be changed at runtime
 * (e.g. from a hidden settings screen) without rebuilding the APK.
 * Cleartext http:// is only permitted for the hosts listed in
 * res/xml/network_security_config.xml.
 */
public final class ApiConfig {
    public static final String EMULATOR_BASE_URL = "http://10.0.2.2/techborrow/api/v1/";
    /** Replace with your computer's LAN IP (ipconfig > IPv4 Address) for physical-device testing. */
    public static final String LAN_BASE_URL_EXAMPLE = "http://192.168.1.10/techborrow/api/v1/";
    /** Default used when nothing has been configured. */
    public static final String DEFAULT_BASE_URL = EMULATOR_BASE_URL;

    public static final int CONNECT_TIMEOUT_MS = 10000;
    public static final int READ_TIMEOUT_MS = 20000;

    private static final String PREFS = "techborrow_api";
    private static final String KEY_BASE_URL = "base_url";

    private ApiConfig() {
    }

    public static String getBaseUrl(Context context) {
        SharedPreferences prefs = context.getApplicationContext().getSharedPreferences(PREFS, Context.MODE_PRIVATE);
        return normalize(prefs.getString(KEY_BASE_URL, DEFAULT_BASE_URL));
    }

    public static void setBaseUrl(Context context, String baseUrl) {
        String normalized = normalize(baseUrl);
        if (!normalized.startsWith("http://") && !normalized.startsWith("https://")) {
            throw new IllegalArgumentException("Base URL must start with http:// or https://");
        }
        context.getApplicationContext()
                .getSharedPreferences(PREFS, Context.MODE_PRIVATE)
                .edit()
                .putString(KEY_BASE_URL, normalized)
                .apply();
    }

    /** Returns true when running inside the Android emulator (best-effort heuristic). */
    public static boolean isProbablyEmulator() {
        String fingerprint = android.os.Build.FINGERPRINT;
        String model = android.os.Build.MODEL;
        String product = android.os.Build.PRODUCT;
        return (fingerprint != null && (fingerprint.startsWith("generic") || fingerprint.contains("emulator")))
                || (model != null && (model.contains("Emulator") || model.contains("Android SDK built for")))
                || (product != null && (product.contains("sdk_gphone") || product.contains("emulator")));
    }

    private static String normalize(String value) {
        String trimmed = value == null ? "" : value.trim();
        if (trimmed.isEmpty()) {
            trimmed = DEFAULT_BASE_URL;
        }
        return trimmed.endsWith("/") ? trimmed : trimmed + "/";
    }
}
