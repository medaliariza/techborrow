package com.techborrow.app.api;

import android.content.Context;
import android.net.Uri;
import android.os.Handler;
import android.os.Looper;

import org.json.JSONArray;
import org.json.JSONException;
import org.json.JSONObject;

import java.io.ByteArrayOutputStream;
import java.io.IOException;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.nio.charset.Charset;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

/**
 * Minimal client for the TechBorrow REST API (api/v1), using only classes that
 * ship with Android (HttpURLConnection + org.json) so no Gradle dependency is needed.
 *
 * Every call runs on a background thread and delivers the parsed response envelope
 * ({ success, message, data }) on the main thread.
 *
 * Usage:
 * <pre>
 * TechBorrowApiClient api = new TechBorrowApiClient(context);
 * api.login("demo.instructor@example.test", password, android.os.Build.MODEL, new TechBorrowApiClient.Callback() {
 *     public void onResult(TechBorrowApiClient.ApiResponse r) {
 *         if (r.success) { ... r.data ... } else { show(r.message); }
 *     }
 * });
 * </pre>
 * A 401 response clears the stored token so the app can return to the login screen.
 */
public final class TechBorrowApiClient {

    /** Parsed response envelope. */
    public static final class ApiResponse {
        public final int httpStatus;
        public final boolean success;
        public final String message;
        /** JSONObject, JSONArray or null, depending on the endpoint. */
        public final Object data;
        /** Field validation errors for HTTP 422, otherwise null. */
        public final JSONObject errors;

        ApiResponse(int httpStatus, boolean success, String message, Object data, JSONObject errors) {
            this.httpStatus = httpStatus;
            this.success = success;
            this.message = message;
            this.data = data;
            this.errors = errors;
        }

        public JSONObject dataObject() {
            return data instanceof JSONObject ? (JSONObject) data : null;
        }

        public JSONArray dataArray() {
            return data instanceof JSONArray ? (JSONArray) data : null;
        }

        public boolean isUnauthorized() {
            return httpStatus == 401;
        }
    }

    public interface Callback {
        void onResult(ApiResponse response);
    }

    private static final Charset UTF_8 = Charset.forName("UTF-8");
    private static final ExecutorService EXECUTOR = Executors.newFixedThreadPool(3);

    private final Context context;
    private final TokenStore tokenStore;
    private final Handler mainHandler = new Handler(Looper.getMainLooper());

    public TechBorrowApiClient(Context context) {
        this.context = context.getApplicationContext();
        this.tokenStore = new TokenStore(this.context);
    }

    public TokenStore getTokenStore() {
        return tokenStore;
    }

    // ---------------------------------------------------------------- Authentication

    /** 1. Log in; on success the token is stored automatically. */
    public void login(String email, String password, String deviceName, final Callback callback) {
        JSONObject body = new JSONObject();
        put(body, "email", email);
        put(body, "password", password);
        put(body, "device_name", deviceName);
        execute("POST", "auth/login", body, false, new Callback() {
            @Override
            public void onResult(ApiResponse response) {
                JSONObject data = response.dataObject();
                if (response.success && data != null) {
                    tokenStore.save(data.optString("token", null), data.optString("expires_at", null));
                }
                callback.onResult(response);
            }
        });
    }

    public void register(String fullName, String email, String department, String password, String confirmPassword, Callback callback) {
        JSONObject body = new JSONObject();
        put(body, "full_name", fullName);
        put(body, "email", email);
        put(body, "department", department);
        put(body, "password", password);
        put(body, "confirm_password", confirmPassword);
        execute("POST", "auth/register", body, false, callback);
    }

    /** 2. Authenticated user's information. */
    public void me(Callback callback) {
        execute("GET", "auth/me", null, true, callback);
    }

    /** 13. Log out: revokes the token on the server and always clears it locally. */
    public void logout(final Callback callback) {
        execute("POST", "auth/logout", null, true, new Callback() {
            @Override
            public void onResult(ApiResponse response) {
                tokenStore.clear();
                callback.onResult(response);
            }
        });
    }

    // ---------------------------------------------------------------- Data

    /** 3. Dashboard. */
    public void dashboard(Callback callback) {
        execute("GET", "dashboard", null, true, callback);
    }

    /** 4. Browse equipment (search and categoryId are optional; pass null/0 to omit). */
    public void listEquipment(String search, int categoryId, boolean requestableOnly, Callback callback) {
        Uri.Builder query = new Uri.Builder();
        if (search != null && !search.trim().isEmpty()) {
            query.appendQueryParameter("search", search.trim());
        }
        if (categoryId > 0) {
            query.appendQueryParameter("category_id", String.valueOf(categoryId));
        }
        if (requestableOnly) {
            query.appendQueryParameter("requestable_only", "1");
        }
        execute("GET", "equipment" + queryString(query), null, true, callback);
    }

    /** 5. Equipment details; startDatetime/dueDatetime (yyyy-MM-dd'T'HH:mm) are optional. */
    public void equipmentDetails(int equipmentId, String startDatetime, String dueDatetime, Callback callback) {
        Uri.Builder query = new Uri.Builder();
        if (startDatetime != null && dueDatetime != null) {
            query.appendQueryParameter("start_datetime", startDatetime);
            query.appendQueryParameter("due_datetime", dueDatetime);
        }
        execute("GET", "equipment/" + equipmentId + queryString(query), null, true, callback);
    }

    public void categories(Callback callback) {
        execute("GET", "categories", null, true, callback);
    }

    /**
     * 6. Submit a borrowing request.
     * items: JSONArray of {"equipment_id": int, "quantity": int}.
     * Dates use yyyy-MM-dd'T'HH:mm, e.g. "2026-12-08T08:00".
     */
    public void submitRequest(String purpose, String locationRoom, String startDatetime, String dueDatetime, JSONArray items, Callback callback) {
        JSONObject body = new JSONObject();
        put(body, "purpose", purpose);
        put(body, "location_room", locationRoom);
        put(body, "start_datetime", startDatetime);
        put(body, "due_datetime", dueDatetime);
        put(body, "items", items);
        execute("POST", "requests", body, true, callback);
    }

    /** 7. Borrowing request history (status may be null). */
    public void listRequests(String status, Callback callback) {
        Uri.Builder query = new Uri.Builder();
        if (status != null && !status.isEmpty()) {
            query.appendQueryParameter("status", status);
        }
        execute("GET", "requests" + queryString(query), null, true, callback);
    }

    public void requestDetails(int requestId, Callback callback) {
        execute("GET", "requests/" + requestId, null, true, callback);
    }

    /** 8. Equipment currently borrowed. */
    public void myBorrowedItems(Callback callback) {
        execute("GET", "my-borrowed-items", null, true, callback);
    }

    /** 9. Return history. */
    public void returnHistory(Callback callback) {
        execute("GET", "return-history", null, true, callback);
    }

    /** 10. Announcements. */
    public void announcements(Callback callback) {
        execute("GET", "announcements", null, true, callback);
    }

    /** 11. Notifications. */
    public void notifications(boolean unreadOnly, Callback callback) {
        execute("GET", unreadOnly ? "notifications?unread_only=1" : "notifications", null, true, callback);
    }

    public void markNotificationRead(int notificationId, Callback callback) {
        execute("POST", "notifications/" + notificationId + "/read", null, true, callback);
    }

    public void profile(Callback callback) {
        execute("GET", "profile", null, true, callback);
    }

    /** 12. Update profile. newPassword/confirmPassword may be null to keep the current password. */
    public void updateProfile(String fullName, String email, String department, String newPassword, String confirmPassword, Callback callback) {
        JSONObject body = new JSONObject();
        put(body, "full_name", fullName);
        put(body, "email", email);
        put(body, "department", department);
        if (newPassword != null && !newPassword.isEmpty()) {
            put(body, "new_password", newPassword);
            put(body, "confirm_password", confirmPassword);
        }
        execute("PUT", "profile", body, true, callback);
    }

    // ---------------------------------------------------------------- Transport

    private void execute(final String method, final String path, final JSONObject body, final boolean authenticated, final Callback callback) {
        final String url = ApiConfig.getBaseUrl(context) + path;
        final String token = authenticated ? tokenStore.getToken() : null;

        EXECUTOR.execute(new Runnable() {
            @Override
            public void run() {
                final ApiResponse response = perform(method, url, body, token);
                if (response.isUnauthorized() && authenticated) {
                    tokenStore.clear();
                }
                mainHandler.post(new Runnable() {
                    @Override
                    public void run() {
                        callback.onResult(response);
                    }
                });
            }
        });
    }

    private static ApiResponse perform(String method, String url, JSONObject body, String token) {
        HttpURLConnection connection = null;
        try {
            connection = (HttpURLConnection) new URL(url).openConnection();
            connection.setRequestMethod(method);
            connection.setConnectTimeout(ApiConfig.CONNECT_TIMEOUT_MS);
            connection.setReadTimeout(ApiConfig.READ_TIMEOUT_MS);
            connection.setUseCaches(false);
            connection.setRequestProperty("Accept", "application/json");
            if (token != null && !token.isEmpty()) {
                connection.setRequestProperty("Authorization", "Bearer " + token);
            }
            if (body != null) {
                byte[] payload = body.toString().getBytes(UTF_8);
                connection.setDoOutput(true);
                connection.setRequestProperty("Content-Type", "application/json; charset=utf-8");
                connection.setFixedLengthStreamingMode(payload.length);
                OutputStream out = connection.getOutputStream();
                try {
                    out.write(payload);
                } finally {
                    out.close();
                }
            }

            int status = connection.getResponseCode();
            InputStream stream = status >= 400 ? connection.getErrorStream() : connection.getInputStream();
            String text = stream == null ? "" : readAll(stream);
            return parse(status, text);
        } catch (IOException exception) {
            return new ApiResponse(0, false, "Cannot reach the TechBorrow server. Check the API base URL and that the phone and computer are on the same network.", null, null);
        } finally {
            if (connection != null) {
                connection.disconnect();
            }
        }
    }

    private static ApiResponse parse(int status, String text) {
        if (status == 204 || text.isEmpty()) {
            return new ApiResponse(status, status >= 200 && status < 300, "", null, null);
        }
        try {
            JSONObject json = new JSONObject(text);
            Object data = json.opt("data");
            if (data == JSONObject.NULL) {
                data = null;
            }
            return new ApiResponse(
                    status,
                    json.optBoolean("success", false),
                    json.optString("message", ""),
                    data,
                    json.optJSONObject("errors"));
        } catch (JSONException exception) {
            return new ApiResponse(status, false, "The server returned an unexpected response (HTTP " + status + ").", null, null);
        }
    }

    private static String readAll(InputStream stream) throws IOException {
        try {
            ByteArrayOutputStream buffer = new ByteArrayOutputStream();
            byte[] chunk = new byte[8192];
            int read;
            while ((read = stream.read(chunk)) != -1) {
                buffer.write(chunk, 0, read);
            }
            return new String(buffer.toByteArray(), UTF_8);
        } finally {
            stream.close();
        }
    }

    private static String queryString(Uri.Builder builder) {
        String query = builder.build().getEncodedQuery();
        return query == null || query.isEmpty() ? "" : "?" + query;
    }

    private static void put(JSONObject object, String key, Object value) {
        try {
            object.put(key, value == null ? JSONObject.NULL : value);
        } catch (JSONException exception) {
            throw new IllegalArgumentException(exception);
        }
    }
}
