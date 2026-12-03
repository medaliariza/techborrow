package com.techborrow.app.api;

import android.content.Context;
import android.content.SharedPreferences;

/**
 * Stores the bearer token in app-private SharedPreferences (not readable by other
 * apps; android:allowBackup="false" keeps it out of backups). For stronger
 * protection, wrap it with the Android Keystore / Jetpack EncryptedSharedPreferences
 * if the project later adopts Gradle dependencies.
 * The token is never written to Logcat.
 */
public final class TokenStore {
    private static final String PREFS = "techborrow_auth";
    private static final String KEY_TOKEN = "access_token";
    private static final String KEY_EXPIRES_AT = "expires_at";

    private final SharedPreferences prefs;

    public TokenStore(Context context) {
        this.prefs = context.getApplicationContext().getSharedPreferences(PREFS, Context.MODE_PRIVATE);
    }

    public String getToken() {
        return prefs.getString(KEY_TOKEN, null);
    }

    public String getExpiresAt() {
        return prefs.getString(KEY_EXPIRES_AT, null);
    }

    public boolean hasToken() {
        String token = getToken();
        return token != null && !token.isEmpty();
    }

    public void save(String token, String expiresAt) {
        prefs.edit().putString(KEY_TOKEN, token).putString(KEY_EXPIRES_AT, expiresAt).apply();
    }

    public void clear() {
        prefs.edit().remove(KEY_TOKEN).remove(KEY_EXPIRES_AT).apply();
    }
}
