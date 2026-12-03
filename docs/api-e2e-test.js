/*
 * TechBorrow REST API v1 - end-to-end test (browser module).
 *
 * TEST ONLY. Run against a LOCAL/disposable database that has:
 *   database/techborrow_db.sql, database/migrations/001_create_api_tokens.sql,
 *   docs/demo-accounts.sql and docs/api-test-fixtures.sql imported.
 * It creates requests, notifications, an announcement, a registered test user and
 * borrow/return records, and drives the admin web forms (review, release, return)
 * to check that the web workflow and the API work together.
 *
 * Usage: open http://localhost/techborrow/api/v1/ in a browser, open the DevTools console and run:
 *   const t = await import('/techborrow/docs/api-e2e-test.js');
 *   const report = await t.run();            // phase 1 (everything except token expiry)
 *   // then in MySQL: UPDATE api_tokens SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE device_name = 'E2E expiry';
 *   const report2 = await t.runExpiry();     // phase 2
 */

const APP = '/techborrow';
const API = APP + '/api/v1';
const PASSWORD = 'BorrowDemo#2026';
const ACCOUNTS = {
  instructor: 'demo.instructor@example.test',
  instructor2: 'demo.instructor2@example.test',
  admin: 'demo.admin@example.test',
  student: 'demo.student@example.test',
};

const results = [];
export const samples = {};

function check(name, condition, detail) {
  results.push({ name, pass: !!condition, detail: condition ? undefined : detail });
  return !!condition;
}

async function call(method, path, { body, token, raw, headers = {} } = {}) {
  const h = { Accept: 'application/json', ...headers };
  if (body !== undefined && !raw) h['Content-Type'] = 'application/json';
  if (token) h.Authorization = 'Bearer ' + token;
  const res = await fetch(API + path, {
    method,
    headers: h,
    body: raw !== undefined ? raw : body !== undefined ? JSON.stringify(body) : undefined,
    credentials: 'omit',
  });
  const text = await res.text();
  let json = null;
  try { json = JSON.parse(text); } catch (e) { /* not JSON */ }
  return { status: res.status, json, text, headers: res.headers };
}

function envelopeOk(r) {
  return r.json && typeof r.json.success === 'boolean' && typeof r.json.message === 'string' && 'data' in r.json;
}

function sample(key, r) {
  samples[key] = { status: r.status, body: r.json };
}

async function login(role, deviceName = 'E2E ' + role) {
  const r = await call('POST', '/auth/login', { body: { email: ACCOUNTS[role], password: PASSWORD, device_name: deviceName } });
  return r.status === 200 ? r.json.data.token : null;
}

async function webForm(path, fields) {
  const form = new URLSearchParams(fields);
  const res = await fetch(APP + path, { method: 'POST', body: form, credentials: 'same-origin', redirect: 'follow' });
  return { status: res.status, url: res.url, html: await res.text() };
}

function plusHours(base, hours) {
  const d = new Date(base.getTime() + hours * 3600000);
  const p = (n) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}T${p(d.getHours())}:${p(d.getMinutes())}`;
}

export async function run() {
  results.length = 0;
  const stamp = Date.now();

  // ---------------------------------------------------------------- Infrastructure
  let r = await call('GET', '');
  check('GET /api/v1 health returns 200 JSON envelope', r.status === 200 && envelopeOk(r), r.text);
  r = await call('GET', '/does-not-exist');
  check('Unknown route returns 404 JSON', r.status === 404 && envelopeOk(r) && r.json.success === false, r.text);
  r = await call('DELETE', '/equipment');
  check('Wrong method returns 405 with Allow header', r.status === 405 && (r.headers.get('Allow') || '').includes('GET'), r.status);
  // Browsers do not let scripts set the Origin header, so this page's own origin is sent.
  // (Disallowed origins are covered by the curl checks in docs/API-AND-POSTMAN.md.)
  r = await fetch(API + '/equipment', { method: 'OPTIONS' });
  check('OPTIONS preflight returns 204 and echoes the allowed origin', r.status === 204 && r.headers.get('Access-Control-Allow-Origin') === location.origin, { status: r.status, acao: r.headers.get('Access-Control-Allow-Origin') });
  check('CORS never uses wildcard / credentials', r.headers.get('Access-Control-Allow-Origin') !== '*' && !r.headers.get('Access-Control-Allow-Credentials'), '');

  // ---------------------------------------------------------------- Authentication
  r = await call('POST', '/auth/login', { body: { email: ACCOUNTS.instructor, password: 'wrong-password' } });
  check('Login with wrong password -> 401', r.status === 401 && r.json.data === null, r.text);
  sample('login_401', r);
  r = await call('POST', '/auth/login', { body: { email: 'nobody@example.test', password: 'whatever' } });
  check('Login with unknown email -> 401 (same message)', r.status === 401 && r.json.message === 'Invalid login credentials or inactive account.', r.text);
  r = await call('POST', '/auth/login', { body: {} });
  check('Login without fields -> 422 with field errors', r.status === 422 && r.json.errors && r.json.errors.email && r.json.errors.password, r.text);
  sample('login_422', r);
  r = await call('POST', '/auth/login', { raw: '{not json', headers: { 'Content-Type': 'application/json' } });
  check('Login with malformed JSON -> 400', r.status === 400, r.text);

  r = await call('POST', '/auth/login', { body: { email: ACCOUNTS.instructor, password: PASSWORD, device_name: 'E2E instructor' } });
  sample('login_200', r);
  const tInstructor = r.status === 200 ? r.json.data.token : null;
  check('Instructor login -> 200 with token', r.status === 200 && /^tb_[a-f0-9]{64}$/.test(tInstructor || ''), r.text);
  check('Login response never exposes password_hash', !r.text.includes('password_hash') && !r.text.includes('$2y$'), '');
  check('Login returns expires_at / expires_in / Bearer', r.json && r.json.data && r.json.data.token_type === 'Bearer' && r.json.data.expires_in > 0 && !!r.json.data.expires_at, r.text);

  const tInstructor2 = await login('instructor2');
  const tAdmin = await login('admin');
  const tStudent = await login('student');
  check('Admin, student and second instructor can log in', !!(tInstructor2 && tAdmin && tStudent), { tInstructor2: !!tInstructor2, tAdmin: !!tAdmin, tStudent: !!tStudent });

  r = await call('GET', '/auth/me', { token: tInstructor });
  sample('me_200', r);
  check('GET /auth/me returns the token owner', r.status === 200 && r.json.data.email === ACCOUNTS.instructor && r.json.data.role === 'instructor', r.text);
  check('/auth/me never exposes password_hash', !r.text.includes('password_hash'), '');

  r = await call('GET', '/auth/me');
  sample('missing_token_401', r);
  check('Missing bearer token -> 401 + WWW-Authenticate', r.status === 401 && (r.headers.get('WWW-Authenticate') || '').startsWith('Bearer'), r.text);
  r = await call('GET', '/auth/me', { token: 'not-a-real-token' });
  check('Malformed token -> 401', r.status === 401, r.text);
  r = await call('GET', '/auth/me', { token: 'tb_' + '0'.repeat(64) });
  check('Well-formed but unknown token -> 401', r.status === 401 && r.json.message === 'Invalid authentication token.', r.text);
  r = await fetch(API + '/auth/me', { headers: { Authorization: 'Basic ' + btoa('a:b') } });
  check('Non-Bearer Authorization scheme -> 401', r.status === 401, r.status);

  // Token reserved for the expiry test (phase 2)
  const tExpiry = await login('instructor', 'E2E expiry');
  check('Second concurrent instructor token issued', !!tExpiry && tExpiry !== tInstructor, '');
  window.__tbExpiryToken = tExpiry;

  // ---------------------------------------------------------------- Registration
  const regEmail = `api.e2e.${stamp}@example.test`;
  r = await call('POST', '/auth/register', { body: { full_name: 'API E2E Instructor', email: regEmail, department: 'QA', password: 'Sample-Pass-1', confirm_password: 'Sample-Pass-1' } });
  sample('register_201', r);
  check('Register -> 201 instructor account', r.status === 201 && r.json.data.role === 'instructor' && r.json.data.account_status === 'active', r.text);
  r = await call('POST', '/auth/register', { body: { full_name: 'Dup', email: regEmail, department: 'QA', password: 'Sample-Pass-1', confirm_password: 'Sample-Pass-1' } });
  check('Register duplicate email -> 409', r.status === 409, r.text);
  r = await call('POST', '/auth/register', { body: { full_name: 'X', email: 'not-an-email', department: '', password: '123', confirm_password: '456' } });
  sample('register_422', r);
  check('Register invalid data -> 422 with all field errors', r.status === 422 && ['email', 'department', 'password', 'confirm_password'].every((k) => r.json.errors && r.json.errors[k]), r.text);
  const tNew = (await call('POST', '/auth/login', { body: { email: regEmail, password: 'Sample-Pass-1' } })).json?.data?.token;
  check('Newly registered account can log in', !!tNew, '');

  // ---------------------------------------------------------------- Equipment & categories
  r = await call('GET', '/equipment');
  check('Equipment without token -> 401', r.status === 401, r.status);
  r = await call('GET', '/equipment', { token: tInstructor });
  sample('equipment_list', r);
  const all = r.json?.data || [];
  const byCode = Object.fromEntries(all.map((e) => [e.equipment_code, e]));
  check('Equipment list -> 200 array', r.status === 200 && Array.isArray(all) && all.length >= 3, r.text);
  check('Archived equipment is hidden', !byCode['APITEST-PRJ-OLD'], Object.keys(byCode));
  check('Maintenance item flagged not requestable', byCode['APITEST-ARD-002'] && byCode['APITEST-ARD-002'].is_requestable === false, byCode['APITEST-ARD-002']);
  check('Serial numbers are not exposed', !r.text.includes('serial_number'), '');
  const projector = byCode['APITEST-PRJ-001'];
  const arduino = byCode['APITEST-ARD-001'];
  const raspberry = byCode['APITEST-ARD-002'];

  r = await call('GET', '/equipment?search=arduino', { token: tInstructor });
  check('Equipment search filters by name', r.status === 200 && r.json.data.some((e) => e.equipment_code === 'APITEST-ARD-001') && !r.json.data.some((e) => e.equipment_code === 'APITEST-PRJ-001'), r.text);
  r = await call('GET', '/equipment?search=' + encodeURIComponent('%'), { token: tInstructor });
  check('LIKE wildcard in search is treated literally', r.status === 200 && r.json.data.length === 0, r.json?.data?.length);
  r = await call('GET', '/equipment?requestable_only=1', { token: tStudent });
  check('requestable_only hides maintenance items (student token allowed)', r.status === 200 && !r.json.data.some((e) => e.equipment_code === 'APITEST-ARD-002'), r.text);
  r = await call('GET', `/equipment?category_id=${projector.category.category_id}`, { token: tAdmin });
  check('category_id filter works (admin token allowed)', r.status === 200 && r.json.data.every((e) => e.category.category_id === projector.category.category_id), r.text);
  r = await call('GET', '/equipment?category_id=abc', { token: tInstructor });
  check('Invalid category_id -> 422', r.status === 422, r.text);

  r = await call('GET', `/equipment/${projector.equipment_id}`, { token: tInstructor });
  sample('equipment_detail', r);
  check('Equipment details include availability (now)', r.status === 200 && r.json.data.availability && r.json.data.availability.total === 3 && r.json.data.availability.available === 3, r.text);
  r = await call('GET', `/equipment/${raspberry.equipment_id}`, { token: tInstructor });
  check('Maintenance item availability is 0 with message', r.status === 200 && r.json.data.availability.available === 0 && r.json.data.availability.message !== '', r.text);
  r = await call('GET', '/equipment/999999', { token: tInstructor });
  check('Unknown equipment -> 404', r.status === 404, r.text);
  r = await call('GET', `/equipment/${projector.equipment_id}?start_datetime=2026-12-10T10:00&due_datetime=2026-12-10T09:00`, { token: tInstructor });
  check('Equipment availability with start >= due -> 422', r.status === 422, r.text);

  r = await call('GET', '/categories', { token: tInstructor });
  sample('categories', r);
  check('Categories list with equipment_count (archived excluded)', r.status === 200 && r.json.data.some((c) => c.name === 'API Test - Projectors' && c.equipment_count === 1), r.text);

  // ---------------------------------------------------------------- Dashboard & roles
  r = await call('GET', '/dashboard', { token: tInstructor });
  sample('dashboard_instructor', r);
  check('Instructor dashboard -> 200', r.status === 200 && r.json.data.role === 'instructor' && typeof r.json.data.stats.pending === 'number', r.text);
  r = await call('GET', '/dashboard', { token: tAdmin });
  sample('dashboard_admin', r);
  check('Admin dashboard uses getDashboardStats()', r.status === 200 && r.json.data.role === 'admin' && typeof r.json.data.stats.total_equipment === 'number', r.text);
  r = await call('GET', '/dashboard', { token: tStudent });
  sample('forbidden_403', r);
  check('Student dashboard -> 403', r.status === 403, r.text);
  r = await call('GET', '/requests', { token: tAdmin });
  check('Admin cannot use instructor /requests -> 403', r.status === 403, r.text);
  r = await call('POST', '/requests', { token: tStudent, body: {} });
  check('Student cannot submit API requests -> 403', r.status === 403, r.text);
  r = await call('GET', '/my-borrowed-items', { token: tStudent });
  check('Student cannot read /my-borrowed-items -> 403', r.status === 403, r.text);

  // ---------------------------------------------------------------- Borrowing requests
  // Use a period starting from the server's "now" (taken from a fresh record) to be timezone-safe.
  const now = new Date();
  const start = plusHours(now, 48);
  const due = plusHours(now, 52);

  r = await call('POST', '/requests', { token: tInstructor, body: { purpose: 'API E2E - lab', location_room: 'Room 304', start_datetime: start, due_datetime: due, items: [{ equipment_id: projector.equipment_id, quantity: 1 }, { equipment_id: arduino.equipment_id, quantity: 1 }, { equipment_id: arduino.equipment_id, quantity: 1 }] } });
  sample('request_201', r);
  const created = r.json?.data;
  check('Submit request -> 201 pending', r.status === 201 && created && created.status === 'pending' && created.review === null, r.text);
  const ard = created?.items?.find((i) => i.equipment_id === arduino.equipment_id);
  check('Duplicate equipment lines are merged (1+1 = 2)', created && created.items.length === 2 && ard && ard.quantity_requested === 2 && ard.quantity_approved === 0, created && created.items);

  r = await call('POST', '/requests', { token: tInstructor, body: { purpose: 'x', location_room: 'y', start_datetime: due, due_datetime: start, items: [{ equipment_id: projector.equipment_id, quantity: 1 }] } });
  sample('request_422', r);
  check('Request with start >= due -> 422', r.status === 422 && r.json.errors.due_datetime, r.text);
  r = await call('POST', '/requests', { token: tInstructor, body: { purpose: '', location_room: '', start_datetime: 'tomorrow', due_datetime: '', items: [] } });
  check('Request missing fields -> 422 for each field', r.status === 422 && ['purpose', 'location_room', 'start_datetime', 'due_datetime', 'items'].every((k) => r.json.errors[k]), r.text);
  r = await call('POST', '/requests', { token: tInstructor, body: { purpose: 'x', location_room: 'y', start_datetime: start, due_datetime: due, items: [{ equipment_id: projector.equipment_id, quantity: 0 }] } });
  check('Request with quantity 0 -> 422', r.status === 422 && r.json.errors['items.0'], r.text);
  r = await call('POST', '/requests', { token: tInstructor, body: { purpose: 'x', location_room: 'y', start_datetime: start, due_datetime: due, items: [{ equipment_id: 999999, quantity: 1 }] } });
  check('Request for unknown equipment -> 422', r.status === 422, r.text);
  r = await call('POST', '/requests', { token: tInstructor, body: { purpose: 'x', location_room: 'y', start_datetime: start, due_datetime: due, items: [{ equipment_id: raspberry.equipment_id, quantity: 1 }] } });
  sample('request_409', r);
  check('Request for maintenance equipment -> 409 not available', r.status === 409 && /not available/.test(r.json.message), r.text);
  r = await call('POST', '/requests', { token: tInstructor, body: { purpose: 'x', location_room: 'y', start_datetime: start, due_datetime: due, items: [{ equipment_id: projector.equipment_id, quantity: 4 }] } });
  check('Request above total quantity -> 409 exceeds', r.status === 409 && /exceeds the available quantity of 3/.test(r.json.message), r.text);
  r = await call('POST', '/requests', { token: tInstructor, body: { purpose: 'API E2E - duplicate submission', location_room: 'Room 304', start_datetime: start, due_datetime: due, items: [{ equipment_id: projector.equipment_id, quantity: 1 }] } });
  const second = r.json?.data;
  check('Identical second request is allowed (pending does not reserve stock, as in web app)', r.status === 201, r.text);

  r = await call('GET', '/requests', { token: tInstructor });
  sample('requests_list', r);
  check('GET /requests lists own requests with items', r.status === 200 && r.json.data.some((q) => q.request_id === created.request_id && q.items.length === 2), r.text);
  r = await call('GET', '/requests?status=pending', { token: tInstructor });
  check('GET /requests?status=pending filters', r.status === 200 && r.json.data.every((q) => q.status === 'pending'), r.text);
  r = await call('GET', '/requests?status=bogus', { token: tInstructor });
  check('Invalid status filter -> 422', r.status === 422, r.text);
  r = await call('GET', '/requests', { token: tInstructor2 });
  check("Other instructor's list does not contain these requests", r.status === 200 && !r.json.data.some((q) => q.request_id === created.request_id), r.text);
  r = await call('GET', `/requests/${created.request_id}`, { token: tInstructor });
  sample('request_detail', r);
  check('GET /requests/{id} own -> 200', r.status === 200 && r.json.data.request_id === created.request_id, r.text);
  r = await call('GET', `/requests/${created.request_id}`, { token: tInstructor2 });
  sample('not_found_404', r);
  check("Another user's request -> 404", r.status === 404, r.text);
  r = await call('POST', `/requests/${created.request_id}/cancel`, { token: tInstructor });
  check('Cancel endpoint is not offered (no web cancel rule) -> 404', r.status === 404, r.status);

  // ---------------------------------------------------------------- Notifications
  r = await call('GET', '/notifications', { token: tInstructor });
  sample('notifications', r);
  const notes = r.json?.data?.notifications || [];
  const note = notes.find((n) => n.title === 'Borrowing request submitted' && !n.is_read);
  check('Submitting creates the same web notification', r.status === 200 && !!note && r.json.data.unread_count >= 1, r.text);
  r = await call('POST', `/notifications/${note.notification_id}/read`, { token: tInstructor2 });
  check("Marking another user's notification -> 404", r.status === 404, r.text);
  r = await call('POST', `/notifications/${note.notification_id}/read`, { token: tInstructor });
  sample('notification_read', r);
  check('Mark own notification read -> 200 is_read=true', r.status === 200 && r.json.data.is_read === true, r.text);
  r = await call('GET', '/notifications?unread_only=1', { token: tInstructor });
  check('unread_only excludes the read notification', r.status === 200 && !r.json.data.notifications.some((n) => n.notification_id === note.notification_id), r.text);
  r = await call('GET', '/notifications?limit=0', { token: tInstructor });
  check('Invalid limit -> 422', r.status === 422, r.text);

  // ---------------------------------------------------------------- Web admin workflow (existing forms) + borrowed items
  let w = await webForm('/index.php', { email: ACCOUNTS.admin, password: PASSWORD });
  check('Existing web login still works (admin)', w.url.includes('/admin/dashboard.php'), w.url);
  w = await webForm('/actions/create-announcement.php', { action: 'create', title: `API E2E announcement ${stamp}`, message: 'Equipment room closes early on Friday.' });
  check('Admin web form created an announcement', w.status === 200, w.status);
  w = await webForm('/actions/review-request.php', { request_id: String(created.request_id), decision: 'approve', reason: 'Approved by E2E test.' });
  check('Admin web review approves the API-created request', w.status === 200, w.status);
  w = await webForm('/actions/review-request.php', { request_id: String(second.request_id), decision: 'reject', reason: 'Duplicate request.' });
  r = await call('GET', `/requests/${created.request_id}`, { token: tInstructor });
  check('API shows approval + review reason', r.json?.data?.status === 'approved' && r.json.data.review && r.json.data.review.decision === 'approve' && r.json.data.items.every((i) => i.quantity_approved > 0), r.text);
  r = await call('GET', `/requests/${second.request_id}`, { token: tInstructor });
  check('API shows rejected request as unavailable', r.json?.data?.status === 'unavailable' && r.json.data.review.decision === 'reject', r.text);

  r = await call('GET', `/equipment/${projector.equipment_id}?start_datetime=${start}&due_datetime=${due}`, { token: tInstructor });
  check('Approved request reserves stock for its period (3 - 1 = 2)', r.status === 200 && r.json.data.availability.available === 2, r.text);

  w = await webForm('/actions/release-item.php', { request_id: String(created.request_id) });
  r = await call('GET', '/my-borrowed-items', { token: tInstructor });
  sample('borrowed_items', r);
  const out = (r.json?.data || []).filter((b) => b.request_id === created.request_id);
  check('After web release, /my-borrowed-items shows 2 item rows', r.status === 200 && out.length === 2 && out.every((b) => b.status === 'borrowed' && b.quantity_outstanding > 0), { status: r.status, out, flash: (w.html.match(/alert-(danger|success)[^>]*>([^<]+)/) || [])[2] });
  r = await call('GET', '/my-borrowed-items', { token: tInstructor2 });
  check("Second instructor does not see the first instructor's borrowed items", r.status === 200 && !r.json.data.some((b) => b.request_id === created.request_id), r.text);
  r = await call('GET', '/dashboard', { token: tInstructor });
  check('Instructor dashboard borrowed count >= 1', r.json?.data?.stats?.borrowed >= 1, r.text);

  if (out.length) {
    // process-return.php rejects return times in the future using PHP's clock, which can differ from MySQL's
    // clock (release_datetime comes from MySQL NOW()). Use a time safely in the past for the test.
    const returnAt = plusHours(new Date(out[0].release_datetime), -14);
    w = await webForm('/actions/process-return.php', { transaction_id: String(out[0].transaction_id), return_datetime: returnAt, condition: 'good', remarks: 'Returned complete (E2E).' });
    r = await call('GET', '/return-history', { token: tInstructor });
    sample('return_history', r);
    const hist = (r.json?.data || []).filter((b) => b.transaction_id === out[0].transaction_id);
    check('After web return, /return-history shows the returned items', r.status === 200 && hist.length === 2 && hist.every((b) => b.status === 'returned' && b.return_condition === 'good' && b.quantity_outstanding === 0), { status: r.status, hist, flash: (w.html.match(/alert-(danger|success)[^>]*>([^<]+)/) || [])[2] });
    r = await call('GET', '/my-borrowed-items', { token: tInstructor });
    check('Returned transaction no longer in /my-borrowed-items', !r.json.data.some((b) => b.transaction_id === out[0].transaction_id), r.text);
  }
  await fetch(APP + '/logout.php', { credentials: 'same-origin' });

  // ---------------------------------------------------------------- Announcements
  r = await call('GET', '/announcements', { token: tStudent });
  sample('announcements', r);
  check('Announcements readable by any role; newest first', r.status === 200 && r.json.data[0] && r.json.data[0].title === `API E2E announcement ${stamp}` && r.json.data[0].created_by_name === 'TechBorrow Demo Admin', r.text);
  r = await call('GET', '/announcements?limit=1', { token: tInstructor });
  check('Announcements limit works', r.status === 200 && r.json.data.length === 1, r.text);

  // ---------------------------------------------------------------- Profile
  r = await call('GET', '/profile', { token: tNew });
  sample('profile', r);
  check('GET /profile', r.status === 200 && r.json.data.email === regEmail, r.text);
  r = await call('PUT', '/profile', { token: tNew, body: { full_name: '', email: 'bad', department: '' } });
  sample('profile_422', r);
  check('PUT /profile invalid -> 422', r.status === 422 && r.json.errors.full_name && r.json.errors.email && r.json.errors.department, r.text);
  r = await call('PUT', '/profile', { token: tNew, body: { full_name: 'API E2E Instructor', email: ACCOUNTS.instructor2, department: 'QA' } });
  check('PUT /profile with an email used by another account -> 409', r.status === 409, r.text);
  r = await call('PUT', '/profile', { token: tNew, body: { full_name: 'API E2E Instructor (edited)', email: regEmail, department: 'QA Dept', new_password: 'short', confirm_password: 'short' } });
  check('PUT /profile password < 8 chars -> 422', r.status === 422 && r.json.errors.new_password, r.text);
  const tNewOther = (await call('POST', '/auth/login', { body: { email: regEmail, password: 'Sample-Pass-1', device_name: 'E2E other device' } })).json?.data?.token;
  r = await call('PUT', '/profile', { token: tNew, body: { full_name: 'API E2E Instructor (edited)', email: regEmail, department: 'QA Dept', new_password: 'Sample-Pass-2', confirm_password: 'Sample-Pass-2' } });
  sample('profile_put', r);
  check('PUT /profile updates name/department/password', r.status === 200 && r.json.data.full_name === 'API E2E Instructor (edited)' && r.json.data.department === 'QA Dept', r.text);
  r = await call('GET', '/auth/me', { token: tNewOther });
  check('Password change revokes the other device token', r.status === 401 && /revoked/.test(r.json.message), r.text);
  r = await call('GET', '/auth/me', { token: tNew });
  check('Current token still valid after password change', r.status === 200, r.text);
  r = await call('POST', '/auth/login', { body: { email: regEmail, password: 'Sample-Pass-2' } });
  check('New password works for login', r.status === 200, r.text);
  r = await call('PUT', '/profile', { token: tNew, raw: 'full_name=Form+Encoded&email=' + encodeURIComponent(regEmail) + '&department=QA', headers: { 'Content-Type': 'application/x-www-form-urlencoded' } });
  check('PUT /profile also accepts form-encoded bodies', r.status === 200 && r.json.data.full_name === 'Form Encoded', r.text);

  // ---------------------------------------------------------------- Logout / revocation
  r = await call('POST', '/auth/logout', { token: tInstructor2 });
  sample('logout', r);
  check('POST /auth/logout -> 200', r.status === 200, r.text);
  r = await call('GET', '/auth/me', { token: tInstructor2 });
  sample('revoked_401', r);
  check('Revoked token -> 401 revoked', r.status === 401 && /revoked/.test(r.json.message), r.text);
  r = await call('POST', '/auth/logout', { token: tInstructor2 });
  check('Logging out twice -> 401', r.status === 401, r.text);

  // ---------------------------------------------------------------- Swagger / OpenAPI
  const spec = await fetch(APP + '/api/openapi.yaml');
  const specText = await spec.text();
  check('openapi.yaml is served', spec.status === 200 && specText.startsWith('openapi: 3.0'), spec.status);
  const docs = await fetch(APP + '/api/docs');
  const docsHtml = await docs.text();
  check('Swagger UI page /api/docs is served with pinned version', docs.status === 200 && docsHtml.includes('swagger-ui-dist@5.17.14') && docsHtml.includes('/techborrow/api/openapi.yaml'), docs.status);
  for (const p of ['/api/config/api.php', '/api/bootstrap.php', '/api/helpers/database.php', '/api/middleware/auth.php', '/database/migrations/001_create_api_tokens.sql']) {
    const res = await fetch(APP + p);
    const body = await res.text();
    check(`Internal file not exposed: ${p}`, res.status === 403 || res.status === 404 || body.trim() === '', res.status);
  }
  const direct = await fetch(APP + '/api/v1/auth.php');
  check('Endpoint include files cannot be executed directly', direct.status === 404, direct.status);

  // ---------------------------------------------------------------- Existing web app unaffected
  const page = await fetch(APP + '/index.php', { credentials: 'omit' });
  const html = await page.text();
  check('Web login page still renders', page.status === 200 && html.includes('Sign In'), page.status);
  w = await webForm('/index.php', { email: ACCOUNTS.instructor, password: PASSWORD });
  check('Web instructor login still works', w.url.includes('/instructor/dashboard.php'), w.url);
  const mr = await fetch(APP + '/instructor/my-requests.php', { credentials: 'same-origin' });
  const mrHtml = await mr.text();
  check('Web "My Requests" lists the API-created request', mrHtml.includes('API E2E - lab'), mr.status);
  await fetch(APP + '/logout.php', { credentials: 'same-origin' });

  return summary();
}

export async function runExpiry() {
  results.length = 0;
  const token = window.__tbExpiryToken;
  const r = await call('GET', '/auth/me', { token });
  samples.expired_401 = { status: r.status, body: r.json };
  check('Expired token -> 401 expired', r.status === 401 && /expired/.test(r.json.message), r.text);
  return summary();
}

function summary() {
  const failed = results.filter((x) => !x.pass);
  return { total: results.length, passed: results.length - failed.length, failed, all: results.map((x) => (x.pass ? 'PASS ' : 'FAIL ') + x.name) };
}
