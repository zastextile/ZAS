<?php
declare(strict_types=1);

/**
 * ZAS Attendance REST API — /api/v1
 *
 * One front controller rather than a file per endpoint, so that the four
 * things that must happen on EVERY request happen in one place and cannot be
 * forgotten on a new route: session, CSRF, authorisation, JSON errors.
 *
 * Milestone 1 implements auth, employees and shifts. Routes belonging to
 * later milestones are declared below and answer 501 rather than 404, so the
 * PWA can tell "not built yet" from "wrong address".
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

require_once dirname(__DIR__, 2) . '/includes/att/Db.php';
require_once dirname(__DIR__, 2) . '/includes/att/Time.php';
require_once dirname(__DIR__, 2) . '/includes/att/Policy.php';
require_once dirname(__DIR__, 2) . '/includes/att/Audit.php';
require_once dirname(__DIR__, 2) . '/includes/att/Roles.php';
require_once dirname(__DIR__, 2) . '/includes/att/Employees.php';
require_once dirname(__DIR__, 2) . '/includes/att/Shifts.php';
require_once dirname(__DIR__, 2) . '/includes/att/Receipts.php';
require_once dirname(__DIR__, 2) . '/includes/att/AttendanceService.php';
require_once dirname(__DIR__, 2) . '/includes/att/HodService.php';
require_once dirname(__DIR__, 2) . '/includes/att/Reconciler.php';
require_once dirname(__DIR__, 2) . '/includes/att/SyncService.php';
require_once dirname(__DIR__, 2) . '/includes/att/HrService.php';
require_once dirname(__DIR__, 2) . '/includes/att/AdminService.php';
require_once dirname(__DIR__, 2) . '/includes/att/PhoneKeys.php';
/* The ERP's own R2 client. Functions only; loading it changes nothing. */
require_once dirname(__DIR__, 2) . '/includes/storage.php';
require_once dirname(__DIR__, 2) . '/includes/att/Storage.php';
require_once dirname(__DIR__, 2) . '/includes/att/Images.php';
require_once dirname(__DIR__, 2) . '/includes/att/PhotoService.php';
require_once dirname(__DIR__, 2) . '/includes/att/OvertimeService.php';
require_once dirname(__DIR__, 2) . '/includes/att/ReportService.php';
require_once dirname(__DIR__, 2) . '/includes/att/AttBackup.php';
require_once dirname(__DIR__, 2) . '/includes/att/SystemCheck.php';
require_once dirname(__DIR__, 2) . '/includes/att/EntryAdmin.php';
require_once dirname(__DIR__, 2) . '/includes/att/FinanceService.php';
require_once dirname(__DIR__, 2) . '/includes/att/CardService.php';
require_once dirname(__DIR__, 2) . '/includes/att/CanteenService.php';
require_once dirname(__DIR__, 2) . '/includes/att/Http.php';

use Att\AdminService;
use Att\CardService;
use Att\CanteenService;
use Att\AttendanceService;
use Att\Audit;
use Att\Db;
use Att\Employees;
use Att\EntryAdmin;
use Att\FinanceService as Fin;
use Att\HodService;
use Att\HrService;
use Att\Http;
use Att\Images;
use Att\OvertimeService as OT;
use Att\ReportService;
use Att\PhotoService;
use Att\PhoneKeys;
use Att\Policy;
use Att\Roles;
use Att\Shifts;
use Att\SyncService;
use Att\Time;

/* UTC for everything the attendance code stores — see Att\Db::useUtc(). */
try { Db::useUtc(); } catch (Throwable $e) { error_log('[att-api] could not set UTC: ' . $e->getMessage()); }

/* ---------------------------------------------------------------- routing */

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

/* Works whether the server rewrites to /api/v1/... or the script is reached
   directly with ?route=. PATH_INFO covers the rewrite case. */
$route = (string) ($_GET['route'] ?? '');
if ($route === '') {
    $path  = (string) ($_SERVER['PATH_INFO'] ?? '');
    if ($path === '') {
        $uri  = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '';
        $path = (string) preg_replace('#^.*/api/v1#', '', $uri);
    }
    $route = $path;
}
$route = '/' . trim($route, '/');

/* LET GO OF THE SESSION AT ONCE (18 Nov 2026 slow log: 51 of 75 stuck
   requests were waiting in session_start). PHP keeps a session locked until
   the request ends, so one slow call from a phone made every later call from
   that phone queue behind it, each one holding a PHP worker, until none were
   left and the server answered 502. Only these routes write to the session;
   every other route only reads it, and $_SESSION stays readable after this. */
if (session_status() === PHP_SESSION_ACTIVE
    && !in_array($route, ['/auth/login', '/auth/phone-resume', '/auth/logout', '/auth/me', '/auth/phone-key'], true)) {
    session_write_close();
}

try {
    switch (true) {

        // ------------------------------------------------------------- auth

        case $method === 'POST' && $route === '/auth/login':
            handle_login();
            break;

        /* REMEMBER THIS PHONE — see includes/att/PhoneKeys.php. A signed-in
           gate or HOD phone asks for its key once ... */
        case $method === 'POST' && $route === '/auth/phone-key':
            Http::requireCsrf();
            $u = Http::requireUser();
            if (!Roles::can('attgate', 'c') && !Roles::can('atthod', 'c')) {
                Http::fail('FORBIDDEN', 'Only a gate or HOD login keeps a phone signed in.', 403);
            }
            $r = PhoneKeys::issue((int) $u['id'], (string) Http::input('device_uuid', ''));
            if (!$r['ok']) {
                Http::fail($r['reason_code'], $r['error'], 422);
            }
            Http::json($r);
            break;

        /* ... and signs itself back in with it when the server says "signed out". */
        case $method === 'POST' && $route === '/auth/phone-resume':
            $dev = (string) Http::input('device_uuid', '');
            Http::rateLimit('phone_resume:ip:' . Http::clientIp(), 60, 300);
            if ($dev !== '') {
                Http::rateLimit('phone_resume:dev:' . substr(preg_replace('/[^0-9a-fA-F-]/', '', $dev), 0, 36), 20, 300);
            }
            $r = PhoneKeys::check($dev, (string) Http::input('token', ''));
            if (!$r['ok']) {
                Http::fail($r['reason_code'], $r['error'], 401);
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }
            $_SESSION['user_id'] = (int) $r['user_id'];
            unset($_SESSION['pw_fp']);
            Audit::record('auth.phone_resume', 'user', (int) $r['user_id'], null, ['device_uuid' => $dev], (int) $r['user_id']);
            Http::json(['ok' => true, 'csrf_token' => function_exists('csrf_token') ? csrf_token() : ($_SESSION['_csrf'] ?? '')]);
            break;

        case $method === 'POST' && $route === '/auth/logout':
            Http::requireCsrf();
            $uid = (int) ($_SESSION['user_id'] ?? 0);
            $dev = (string) Http::input('device_uuid', '');
            if ($uid > 0 && $dev !== '') {
                PhoneKeys::revokeDevice($dev, $uid);    // signing out of a phone ends its key too
            }
            $_SESSION = [];
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }
            if ($uid > 0) {
                Audit::record('auth.logout', 'user', $uid, null, null, $uid);
            }
            Http::json(['ok' => true]);
            break;

        case $method === 'GET' && $route === '/auth/me':
            $u = Http::requireUser();
            $uid = (int) $u['id'];
            Http::json([
                'ok' => true,
                'user' => [
                    'id'         => $uid,
                    'name'       => $u['name'] ?? '',
                    'email'      => $u['email'] ?? '',
                    'erp_role'   => $u['role'] ?? '',
                    'att_roles'  => Roles::forUser($uid),
                    'is_admin'   => Roles::isAdmin($uid),
                ],
                /* What the phone app should SHOW. Showing a tab is not
                   permission to use it: every request is checked again. */
                'can' => [
                    'gate' => Roles::can('attgate', 'c'),
                    'hod'  => Roles::can('atthod', 'c'),
                    'flag' => Roles::can('attflag', 'c'),
                    'ot'   => Roles::can('attot', 'c'),
                ],
                'flag_reasons' => PhotoService::REASONS,
                /* The departments whose arrivals this person confirms. The
                   phone's employee list can be wider than this — a HOD who is
                   also a gatekeeper sees everyone at the gate — so the HOD
                   tab narrows to these. null = every department (an
                   administrator). The server checks it again on every
                   confirmation, whatever the phone does. */
                'hod_departments' => (function () use ($uid): ?array {
                    $scope = Roles::departmentScope($uid, Roles::HOD);
                    if ($scope === null) {
                        return null;
                    }
                    return array_values(array_map(fn($d) => ['id' => (int) $d['id'], 'name' => (string) $d['name']],
                        array_filter(Employees::departments(false), fn($d) => in_array((int) $d['id'], $scope, true))));
                })(),
                'csrf_token' => function_exists('csrf_token') ? csrf_token() : ($_SESSION['_csrf'] ?? ''),
                'server_time' => Time::iso(Time::nowUtc()),
                'server_epoch_ms' => (int) round(microtime(true) * 1000),
                'policies' => [
                    'duplicate_window_seconds'  => Policy::int('duplicate_window_seconds'),
                    'sync_backlog_warn_minutes' => Policy::int('sync_backlog_warn_minutes'),
                    'app_pin_required'          => Policy::bool('app_pin_required', false),
                    'app_lock_minutes'          => Policy::int('app_lock_minutes', 30),
                ],
            ]);
            break;

        // -------------------------------------------------------- employees

        case $method === 'GET' && $route === '/employees':
            $u     = require_gate_or_hod();
            auto_out_if_due();      // so the morning's first lookup already sees last night's forgotten exits closed
            $scope = employee_scope_for((int) $u['id']);
            Http::json([
                'ok'        => true,
                'employees' => Employees::search((string) Http::input('query', ''), $scope),
            ]);
            break;

        case $method === 'GET' && $route === '/employees/sync-snapshot':
            $u     = require_gate_or_hod();
            auto_out_if_due();      // so the morning's first lookup already sees last night's forgotten exits closed
            $scope = employee_scope_for((int) $u['id']);
            Http::json(array_merge(['ok' => true], Employees::syncSnapshot($scope)));
            break;

        /* Small faces for the HOD's waiting list, up to 40 codes in one go.
           Same rule as one photo: a gatekeeper or HOD, only employees in the
           departments they may see; each face sent is one audit line. The
           phone holds them in memory only (never in its storage or cache). */
        case $method === 'GET' && $route === '/employees/photos':
            $u = require_gate_or_hod();
            if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
            Http::rateLimit('photos:user:' . (int) $u['id'], 600, 600);
            $codes = array_slice(array_values(array_unique(array_filter(array_map('trim', explode(',', (string) Http::input('codes', '')))))), 0, 40);
            $out = [];
            if ($codes !== []) {
                $scope = employee_scope_for((int) $u['id']);
                $sql = 'SELECT id, code FROM att_employees WHERE code IN (' . implode(',', array_fill(0, count($codes), '?')) . ')';
                $p = $codes;
                if ($scope !== null) {
                    if ($scope === []) { Http::json(['ok' => true, 'photos' => (object) []]); }
                    $sql .= ' AND department_id IN (' . implode(',', array_fill(0, count($scope), '?')) . ')';
                    $p = array_merge($p, $scope);
                }
                $byId = [];
                foreach (Db::all($sql, $p) as $r) { $byId[(int) $r['id']] = (string) $r['code']; }
                foreach (PhotoService::thumbs(array_keys($byId), (int) $u['id'], 'HOD confirmation list') as $id => $url) { $out[$byId[$id]] = $url; }
            }
            Http::json(['ok' => true, 'photos' => (object) $out]);
            break;

        /* The employee's reference photo, for the gatekeeper or HOD who has
           just typed or scanned the code. The picture itself comes back —
           not a link to it — after the same department check as the lookup
           below, and each view is one line in the audit log. */
        case $method === 'GET' && preg_match('#^/employees/([^/]+)/photo$#', $route, $m) === 1:
            $u = require_gate_or_hod();
            // Enough for a busy gate; not enough to walk off with the album.
            Http::rateLimit('photo:user:' . (int) $u['id'], 900, 600);
            $emp   = Employees::findByCodeOrQr(urldecode($m[1]));
            $scope = employee_scope_for((int) $u['id']);
            if ($emp === null || ($scope !== null && !in_array((int) $emp['department_id'], $scope, true))) {
                Http::fail('EMPLOYEE_NOT_FOUND', 'No employee with that code.', 404);
            }
            send_image(PhotoService::reference((int) $emp['id'], (int) $u['id'], 'code entered on a phone'));
            break;

        case $method === 'GET' && preg_match('#^/employees/([^/]+)$#', $route, $m) === 1:
            $u    = require_gate_or_hod();
            $emp  = Employees::findByCodeOrQr(urldecode($m[1]));
            if ($emp === null) {
                Http::fail('EMPLOYEE_NOT_FOUND', 'No employee with that code.', 404);
            }
            $scope = employee_scope_for((int) $u['id']);
            if ($scope !== null && !in_array((int) $emp['department_id'], $scope, true)) {
                // Same answer as "does not exist": a scoped user must not be
                // able to probe for people outside their department.
                Http::fail('EMPLOYEE_NOT_FOUND', 'No employee with that code.', 404);
            }
            // Where the picture is kept is the server's business only.
            $emp['has_photo'] = $emp['reference_photo_key'] !== null;
            unset($emp['reference_photo_key'], $emp['reference_photo_etag'], $emp['reference_photo_at']);
            Http::json(['ok' => true, 'employee' => $emp]);
            break;

        // ----------------------------------------------------------- shifts

        case $method === 'GET' && $route === '/shifts':
            Http::requirePermission('attadm', 'v');
            Http::json(['ok' => true, 'shifts' => Shifts::all(false)]);
            break;

        case $method === 'POST' && $route === '/shifts/assignments':
            Http::requireCsrf();
            $u = Http::requirePermission('attadm', 'c');

            $employeeId = (int) Http::input('employee_id', 0);
            $shiftId    = (int) Http::input('shift_id', 0);
            $workDate   = (string) Http::input('work_date', '');

            if ($employeeId <= 0 || $shiftId <= 0 || $workDate === '') {
                Http::fail('VALIDATION', 'employee_id, shift_id and work_date are required.', 422);
            }
            if (Employees::find($employeeId) === null) {
                Http::fail('EMPLOYEE_NOT_FOUND', 'No such employee.', 404);
            }
            $id = Shifts::assign($employeeId, $shiftId, $workDate, 'assigned', (int) $u['id']);
            Http::json(['ok' => true, 'shift_instance_id' => $id], 201);
            break;

        // ------------------------------------------------------- attendance

        case $method === 'POST' && ($route === '/attendance/in' || $route === '/attendance/out'):
            Http::requireCsrf();
            $u = Http::requirePermission('attgate', 'c');
            handle_gate_event($route === '/attendance/in' ? 'in' : 'out', (int) $u['id']);
            break;

        case $method === 'GET' && $route === '/attendance/movements':
            $u = Http::requirePermission('attgate', 'v');
            Http::json([
                'ok' => true,
                'movements' => AttendanceService::movements(
                    employee_scope_for((int) $u['id']),
                    ((int) Http::input('employee_id', 0)) ?: null,
                    Http::input('date') ? (string) Http::input('date') : null,
                    (int) Http::input('limit', 200)
                ),
            ]);
            break;

        case $method === 'GET' && $route === '/attendance/entry-cycles':
            $u = Http::requirePermission('attgate', 'v');
            Http::json([
                'ok' => true,
                'entry_cycles' => AttendanceService::entryCycles(
                    employee_scope_for((int) $u['id']),
                    ((int) Http::input('employee_id', 0)) ?: null,
                    Http::input('date') ? (string) Http::input('date') : null,
                    (int) Http::input('limit', 200)
                ),
            ]);
            break;

        // -------------------------------------------------------------- HOD

        case $method === 'GET' && $route === '/hod/pending':
            $u = Http::requirePermission('atthod', 'v');
            Http::json([
                'ok' => true,
                // Scope comes from att_user_roles, never from the request: a
                // department_id sent by the client is not even read.
                'pending' => HodService::pending(
                    Roles::departmentScope((int) $u['id'], Roles::HOD),
                    Http::input('date') ? (string) Http::input('date') : null
                ),
            ]);
            break;

        case $method === 'POST' && $route === '/hod/confirm':
            Http::requireCsrf();
            $u = Http::requirePermission('atthod', 'c');
            $employeeId = (int) Http::input('employee_id', 0);
            $code = trim((string) Http::input('employee_code', ''));
            if ($employeeId <= 0 && $code !== '') {
                $employeeId = (int) (Employees::findByCodeOrQr($code)['id'] ?? 0);
            }
            Http::json(HodService::confirm([
                'event_uuid'      => (string) Http::input('event_uuid', ''),
                'hod_user_id'     => (int) $u['id'],          // session, never the body
                'entry_cycle_id'  => (int) Http::input('entry_cycle_id', 0),
                'employee_id'     => $employeeId,
                'gate_event_uuid' => (string) Http::input('gate_event_uuid', ''),
                'device_id'       => (int) Http::input('device_id', 0),
                'device_sequence' => Http::input('device_sequence'),
                'device_time'     => (string) Http::input('occurred_at', ''),
                'timezone'        => (string) Http::input('timezone', ''),
                'source'          => (string) Http::input('source', 'online'),
            ]));
            break;

        case $method === 'POST' && $route === '/hod/confirm-bulk':
            Http::requireCsrf();
            $u = Http::requirePermission('atthod', 'c');
            $ids   = Http::input('entry_cycle_ids', []);
            $uuids = Http::input('event_uuids', []);
            if (!is_array($ids) || !is_array($uuids)) {
                Http::fail('VALIDATION', 'entry_cycle_ids and event_uuids must be lists.', 422);
            }
            $out = HodService::confirmBulk($ids, $uuids, (int) $u['id'], [
                'device_id'   => (int) Http::input('device_id', 0),
                'device_time' => (string) Http::input('confirmed_at', ''),
                'timezone'    => (string) Http::input('timezone', ''),
            ]);
            Http::json($out, ($out['ok'] ?? false) ? 200 : 422);
            break;

        case $method === 'GET' && $route === '/hod/movements':
            $u = Http::requirePermission('atthod', 'v');
            $scope = Roles::departmentScope((int) $u['id'], Roles::HOD);
            $date  = Http::input('date') ? (string) Http::input('date') : null;
            Http::json([
                'ok'        => true,
                'movements' => AttendanceService::movements($scope, null, $date),
                'arrivals'  => HodService::arrivals($scope, $date),
            ]);
            break;

        // ---------------------------------------------------- devices & sync

        case $method === 'POST' && $route === '/devices/register':
            Http::requireCsrf();
            $u = Http::requireUser();
            $gate = Roles::can('attgate', 'c');
            $hod  = Roles::can('atthod', 'c');
            if (!$gate && !$hod) {
                Http::fail('FORBIDDEN', 'You do not have permission for this action.', 403);
            }
            // The scope follows what this person may do. The phone does not
            // get to say what kind of device it is.
            $out = SyncService::registerDevice(
                (string) Http::input('device_uuid', ''),
                (string) Http::input('label', ''),
                $gate && $hod ? 'both' : ($gate ? 'gate' : 'hod'),
                (int) $u['id'],
                Http::input('app_version') ? (string) Http::input('app_version') : null
            );
            Http::json($out, ($out['ok'] ?? false) ? 200 : (($out['reason_code'] ?? '') === 'VALIDATION' ? 422 : 403));
            break;

        case $method === 'GET' && $route === '/devices':
            Http::requirePermission('attadm', 'v');
            Http::json(['ok' => true, 'devices' => HrService::devices()]);
            break;

        case $method === 'POST' && preg_match('#^/devices/(\d+)/revoke$#', $route, $m) === 1:
            Http::requireCsrf();
            $u = Http::requirePermission('attadm', 'u');
            $reason = trim((string) Http::input('reason', ''));
            if ($reason === '') {
                Http::fail('REASON_REQUIRED', 'Say why the device is being withdrawn.', 422);
            }
            Http::json(['ok' => true, 'revoked' => SyncService::revokeDevice((int) $m[1], (int) $u['id'], $reason)]);
            break;

        case $method === 'POST' && $route === '/sync/events':
            Http::requireCsrf();
            $u = Http::requireUser();
            auto_out_if_due();
            $allowed = [];
            if (Roles::can('attgate', 'c')) { $allowed[] = 'GATE_IN'; $allowed[] = 'GATE_OUT'; }
            if (Roles::can('atthod', 'c'))  { $allowed[] = 'HOD_CONFIRM'; }
            if ($allowed === []) {
                Http::fail('FORBIDDEN', 'You do not have permission for this action.', 403);
            }
            /* Generous, and per user: a phone that was offline all morning
               sends its whole queue in a few requests, and throttling that is
               throttling the catch-up the design depends on. */
            Http::rateLimit('sync:user:' . (int) $u['id'], 240, 60);
            $events = Http::input('events', []);
            if (!is_array($events)) {
                Http::fail('VALIDATION', 'events must be a list.', 422);
            }
            $out = SyncService::processBatch($events, (int) $u['id'], (bool) Http::input('more', false), $allowed,
                Http::input('device_now') ? (string) Http::input('device_now') : null);
            Http::json($out, ($out['ok'] ?? false) ? 200 : 413);
            break;

        case $method === 'GET' && $route === '/sync/status':
            $u = Http::requireUser();
            Http::json(SyncService::status(SyncService::resolveDevice(Http::input('device_id')), (int) $u['id']));
            break;

        case $method === 'GET' && $route === '/sync/changes':
            $u = Http::requirePermission('atthod', 'v');
            Http::json(SyncService::changes(Http::input('cursor') ? (string) Http::input('cursor') : null, (int) $u['id']));
            break;

        // --------------------------------------------------------------- HR

        case $method === 'GET' && $route === '/hr/reconciliation':
            Http::requirePermission('atthr', 'v');
            auto_out_if_due();
            Http::json(array_merge(['ok' => true], HrService::queue()));
            break;

        case $method === 'POST' && $route === '/hr/reconciliation/resolve':
            Http::requireCsrf();
            $u = Http::requirePermission('atthr', 'u');
            $kind   = (string) Http::input('kind', '');
            $reason = (string) Http::input('reason', '');
            $out = match ($kind) {
                'arrival' => HrService::resolveArrival(
                    (int) Http::input('hod_arrival_id', 0), (string) Http::input('action', ''),
                    ((int) Http::input('entry_cycle_id', 0)) ?: null, $reason, (int) $u['id']),
                'cycle'   => HrService::closeCycle(
                    (int) Http::input('entry_cycle_id', 0),
                    Time::parse((string) Http::input('closed_at', ''), (string) Http::input('timezone', 'Asia/Karachi')),
                    $reason, (int) $u['id']),
                'event'   => HrService::reviewEvent(
                    (string) Http::input('event_uuid', ''), (string) Http::input('action', ''), $reason, (int) $u['id']),
                default   => ['ok' => false, 'reason_code' => 'VALIDATION', 'error' => 'kind must be arrival, cycle or event.'],
            };
            Http::json($out, ($out['ok'] ?? false) ? 200 : 422);
            break;

        // -------------------------------------------------------- overtime
        /* Blueprint §4. Who does what, by permission letter:
             attot   c   HOD: request, for their own departments only
             attotap u   HR / Accounts / Admin: approve, reject, amend
             attotvf u   HR / Accounts / Admin (a gatekeeper only if Settings
                         allows it): enter next-day actual minutes
             attpay  u   Accounts / Admin: rate, finalize, correct
           The department a HOD may ask for comes from att_user_roles on the
           server; a department_id sent by a phone is checked against it. */

        case $method === 'POST' && $route === '/overtime/requests':
            Http::requireCsrf();
            $u = Http::requirePermission('attot', 'c');
            admin_answer(OT::createRequest(Http::body(), ot_request_scope((int) $u['id']), (int) $u['id']));
            break;

        /* Who a requester may ask for overtime for: their departments and
           the active people in them. */
        case $method === 'GET' && $route === '/overtime/employees':
            $u = Http::requirePermission('attot', 'v');
            $scope = ot_request_scope((int) $u['id']);
            $depts = array_values(array_filter(Employees::departments(true), fn($d) => $scope === null || in_array((int) $d['id'], $scope, true)));
            Http::json(['ok' => true, 'departments' => $depts,
                        'employees' => $depts === [] ? [] : Employees::syncSnapshot(array_map(fn($d) => (int) $d['id'], $depts))['employees']]);
            break;

        case $method === 'GET' && $route === '/overtime/requests':
            $u = Http::requireUser();
            Http::json(OT::requests([
                'status' => Http::input('status', 'all'), 'from' => Http::input('from', ''), 'to' => Http::input('to', ''),
                'department_id' => Http::input('department_id', 0),
            ], ot_view_scope((int) $u['id'])));
            break;

        case $method === 'GET' && preg_match('#^/overtime/requests/(\d+)$#', $route, $m) === 1:
            $u = Http::requireUser();
            admin_answer(OT::request((int) $m[1], ot_view_scope((int) $u['id'])));
            break;

        case $method === 'POST' && preg_match('#^/overtime/requests/(\d+)/decisions$#', $route, $m) === 1:
            Http::requireCsrf();
            $u  = Http::requirePermission('attotap', 'u');
            $ed = Http::input('employee_decisions', []);
            admin_answer(OT::decide((int) $m[1], (string) Http::input('request_uuid', ''), is_array($ed) ? array_values($ed) : [], (int) $u['id']));
            break;

        case $method === 'GET' && $route === '/overtime/verification':
            Http::requirePermission('attotvf', 'v');
            Http::json(OT::verification((string) Http::input('date', ''), null));
            break;

        case $method === 'POST' && preg_match('#^/overtime/requests/(\d+)/verify-hours$#', $route, $m) === 1:
            Http::requireCsrf();
            $u = Http::requirePermission('attotvf', 'u');
            admin_answer(OT::verify((int) $m[1], (int) Http::input('request_employee_id', 0), Http::input('actual_minutes', null),
                (string) Http::input('verification_note', ''), Http::input('evidence_refs', null), (int) $u['id'], ot_may_verify((int) $u['id'])));
            break;

        case $method === 'POST' && preg_match('#^/overtime/requests/(\d+)/dispute$#', $route, $m) === 1:
            Http::requireCsrf();
            $u = Http::requirePermission('attotvf', 'u');
            admin_answer(OT::dispute((int) $m[1], (int) Http::input('request_employee_id', 0), (string) Http::input('verification_note', ''),
                (int) $u['id'], ot_may_verify((int) $u['id'])));
            break;

        case $method === 'POST' && preg_match('#^/overtime/requests/(\d+)/amend$#', $route, $m) === 1:
            Http::requireCsrf();
            $change = (string) Http::input('change', '');
            if ($change === 'actual_minutes') {
                $u = Http::requirePermission('attotvf', 'u');
                if (!ot_is_officer((int) $u['id'])) {
                    Http::fail('FORBIDDEN', 'Only HR, Accounts or Admin can amend verified minutes.', 403);
                }
            } else {
                $u = Http::requirePermission('attotap', 'u');
            }
            admin_answer(OT::amend((int) $m[1], (int) Http::input('request_employee_id', 0), $change, Http::input('value', null),
                (string) Http::input('reason', ''), (int) $u['id']));
            break;

        case $method === 'GET' && preg_match('#^/overtime/lines/(\d+)/history$#', $route, $m) === 1:
            $u = Http::requireUser();
            if (!Roles::can('attotap', 'v') && !Roles::can('attotvf', 'v') && !Roles::can('attpay', 'v')) {
                Http::fail('FORBIDDEN', 'You do not have permission for this action.', 403);
            }
            Http::json(OT::history((int) $m[1]));
            break;

        case $method === 'GET' && $route === '/overtime/payroll':
            Http::requirePermission('attpay', 'v');
            admin_answer(OT::payroll((string) Http::input('from', ''), (string) Http::input('to', '')));
            break;

        case $method === 'POST' && $route === '/overtime/payroll/rate':
            Http::requireCsrf();
            $u = Http::requirePermission('attpay', 'u');
            admin_answer(OT::setRate((int) Http::input('request_employee_id', 0), (string) Http::input('rate_type', ''),
                (string) Http::input('manual_rate', ''), (int) $u['id']));
            break;

        case $method === 'POST' && $route === '/overtime/payroll/finalize':
            Http::requireCsrf();
            $u = Http::requirePermission('attpay', 'u');
            admin_answer(OT::finalize((string) Http::input('run_uuid', ''), (string) Http::input('from', ''), (string) Http::input('to', ''),
                (string) Http::input('expected_total', ''), (string) Http::input('note', ''), (int) $u['id']));
            break;

        case $method === 'POST' && $route === '/overtime/payroll/correct':
            Http::requireCsrf();
            $u = Http::requirePermission('attpay', 'u');
            admin_answer(OT::correct((int) Http::input('request_employee_id', 0), Http::input('minutes', null), (string) Http::input('rate_type', ''),
                (string) Http::input('manual_rate', ''), (string) Http::input('reason', ''), (int) $u['id']));
            break;

        case $method === 'GET' && $route === '/overtime/payroll/runs':
            Http::requirePermission('attpay', 'v');
            Http::json(OT::runs());
            break;

        case $method === 'GET' && preg_match('#^/overtime/payroll/runs/(\d+)/export$#', $route, $m) === 1:
            $u = Http::requirePermission('attpay', 'v');
            $r = OT::runLines((int) $m[1]);
            if (!$r['ok']) {
                Http::fail('NOT_FOUND', $r['error'], 404);
            }
            Audit::record('ot.payroll_export', 'att_ot_payroll_run', (int) $m[1], null, ['lines' => count($r['lines'])], (int) $u['id']);
            send_csv('overtime-' . $r['run']['period_from'] . '-to-' . $r['run']['period_to'] . '.csv',
                ['Work date', 'Department', 'Code', 'Name', 'Approved hours', 'Actual hours', 'Rate type', 'Rate', 'Payable hours', 'Amount (finalized)', 'Amount now (after corrections)'],
                array_map(fn($l) => [$l['work_date'], $l['department_name'], $l['employee_code'], $l['full_name'], ot_hours($l['approved_minutes']), ot_hours($l['actual_minutes']),
                                     $l['rate_type'], $l['manual_rate'], ot_hours($l['payable_minutes']), $l['payable_amount'], $l['effective_amount'] ?? $l['payable_amount']], $r['lines']));
            break;

        // ----------------------------------------------------- capture & flag
        /* A flag is the ONLY thing a still can be attached to, and nothing in
           /attendance/in, /attendance/out or /sync/events can make one.
           Phones name the scan a flag is about by that scan's own id
           (POST /flags), because offline they cannot know the entry number.
           The three /attendance/{cycle_id}/... routes are the ones
           API_CONTRACT.md lists, for a caller that does know it. */

        case $method === 'POST' && $route === '/flags':
            Http::requireCsrf();
            $u = Http::requirePermission('attflag', 'c');
            flag_answer(PhotoService::createFlag(Http::body(), (int) $u['id']));
            break;

        case $method === 'POST' && preg_match('#^/flags/([0-9a-fA-F-]{36})/photo$#', $route, $m) === 1:
            Http::requireCsrf();
            $u = Http::requirePermission('attflag', 'c');
            Http::rateLimit('flagphoto:user:' . (int) $u['id'], 120, 600);
            flag_answer(PhotoService::storeFlagPhoto($m[1], uploaded_image(max(65536, Policy::int('photo_max_bytes', 5242880))), (int) $u['id']));
            break;

        case $method === 'POST' && preg_match('#^/attendance/(\d+)/flag$#', $route, $m) === 1:
            Http::requireCsrf();
            $u  = Http::requirePermission('attflag', 'c');
            $in = Http::body();
            $in['entry_cycle_id'] = (int) $m[1];
            unset($in['gate_event_uuid']);
            if (trim((string) ($in['flag_uuid'] ?? '')) === '') {
                $b = random_bytes(16);
                $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
                $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
                $in['flag_uuid'] = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
            }
            flag_answer(PhotoService::createFlag($in, (int) $u['id']));
            break;

        /* Where to send the still. The contract's name says "URL" and the
           answer is one — on this server. The bytes are checked and re-made
           here before anything is stored, so no phone is ever handed a way
           to write into the bucket directly. */
        case $method === 'POST' && preg_match('#^/attendance/(\d+)/photo-upload-url$#', $route, $m) === 1:
            Http::requireCsrf();
            Http::requirePermission('attflag', 'c');
            $flag = Db::one('SELECT flag_uuid, photo_key, photo_purged_at FROM att_flags WHERE flag_uuid = ? AND entry_cycle_id = ?',
                [strtolower(trim((string) Http::input('flag_uuid', ''))), (int) $m[1]]);
            if ($flag === null) {
                Http::fail('FLAG_NOT_FOUND', 'Flag the entry first; a photo belongs to a flag.', 404);
            }
            if ($flag['photo_key'] !== null || $flag['photo_purged_at'] !== null) {
                Http::fail('PHOTO_EXISTS', 'This flag already has a photo.', 409);
            }
            Http::json(['ok' => true, 'upload' => [
                'method'    => 'POST',
                'url'       => 'api/v1/index.php?route=' . rawurlencode('/flags/' . $flag['flag_uuid'] . '/photo'),
                'field'     => 'photo',
                'max_bytes' => max(65536, Policy::int('photo_max_bytes', 5242880)),
                'accepts'   => Images::ALLOWED,
            ]]);
            break;

        case $method === 'POST' && preg_match('#^/attendance/(\d+)/photo-confirm$#', $route, $m) === 1:
            Http::requireCsrf();
            Http::requirePermission('attflag', 'c');
            $flag = Db::one('SELECT id, photo_key, photo_sha256, photo_bytes, photo_stored_at FROM att_flags WHERE flag_uuid = ? AND entry_cycle_id = ?',
                [strtolower(trim((string) Http::input('flag_uuid', ''))), (int) $m[1]]);
            if ($flag === null) {
                Http::fail('FLAG_NOT_FOUND', 'That flag does not exist.', 404);
            }
            if ($flag['photo_key'] === null) {
                Http::fail('PHOTO_NOT_STORED', 'No photo has been stored for this flag.', 409);
            }
            $sha = strtolower(trim((string) Http::input('sha256', '')));
            if ($sha !== '' && !hash_equals((string) $flag['photo_sha256'], $sha)) {
                Http::fail('PHOTO_MISMATCH', 'The stored photo is not the one this phone sent.', 409);
            }
            Http::json(['ok' => true, 'flag_id' => (int) $flag['id'], 'stored' => true,
                        'bytes' => (int) $flag['photo_bytes'], 'stored_at' => Http::iso((string) $flag['photo_stored_at'])]);
            break;

        case $method === 'GET' && $route === '/hr/flags':
            Http::requirePermission('atthr', 'v');
            try { PhotoService::purgeIfDue(); } catch (Throwable $e) { error_log('[att-api] retention purge: ' . $e->getMessage()); }
            Http::json(PhotoService::flags());
            break;

        case $method === 'GET' && preg_match('#^/hr/flags/(\d+)/photo$#', $route, $m) === 1:
            $u = Http::requirePermission('atthr', 'v');
            Http::rateLimit('photo:user:' . (int) $u['id'], 900, 600);
            send_image(PhotoService::flagPhoto((int) $m[1], Http::input('which', 'flag') === 'reference' ? 'reference' : 'flag', (int) $u['id']));
            break;

        case $method === 'POST' && preg_match('#^/hr/flags/(\d+)/review$#', $route, $m) === 1:
            Http::requireCsrf();
            $u = Http::requirePermission('atthr', 'u');
            admin_answer(PhotoService::reviewFlag((int) $m[1], (string) Http::input('reason', ''), (int) $u['id']));
            break;

        // ------------------------------------------------- reference photos

        case $method === 'GET' && $route === '/admin/photos/status':
            Http::requirePermission('attadm', 'v');
            Http::json(PhotoService::status());
            break;

        case $method === 'POST' && $route === '/admin/photos/test':
            Http::requireCsrf();
            $u = Http::requirePermission('attadm', 'u');
            admin_answer(PhotoService::selfTest((int) $u['id']));
            break;

        case $method === 'POST' && $route === '/admin/photos/import':
            Http::requireCsrf();
            $u    = Http::requirePermission('attadm', 'u');
            $skip = Http::input('skip', []);
            @set_time_limit(120);
            admin_answer(PhotoService::importBatch((int) Http::input('limit', 10),
                is_array($skip) ? array_values(array_filter($skip, 'is_string')) : [],
                (bool) Http::input('notice_given', false), (int) $u['id']));
            break;

        case $method === 'GET' && $route === '/admin/employees/photo':
            $u = Http::requirePermission('attadm', 'v');
            Http::rateLimit('photo:user:' . (int) $u['id'], 900, 600);
            send_image(PhotoService::reference((int) Http::input('id', 0), (int) $u['id'], 'setup screen'));
            break;

        case $method === 'POST' && $route === '/admin/employees/photo':
            Http::requireCsrf();
            $u = Http::requirePermission('attadm', 'u');
            admin_answer(PhotoService::setReference((int) ($_POST['id'] ?? 0), uploaded_image(Images::MAX_SOURCE),
                in_array((string) ($_POST['notice_given'] ?? ''), ['1', 'true', 'on'], true), (int) $u['id']));
            break;

        case $method === 'POST' && $route === '/admin/employees/photo/remove':
            Http::requireCsrf();
            $u = Http::requirePermission('attadm', 'u');
            admin_answer(PhotoService::removeReference((int) Http::input('id', 0), (string) Http::input('reason', ''), (int) $u['id']));
            break;

        // ------------------------------------------------------------ setup
        /* The Attendance Setup screen. Not in API_CONTRACT.md — the contract
           lists what the phones and reports need and leaves the masters to
           the implementation — so these live under /admin and nothing a
           phone uses depends on them.

           Departments, employees and shifts are open to whoever holds the
           "Employees, Shifts, Devices" permission. Who holds which attendance
           job, and the settings, are for an ERP admin only: handing out
           access is not something a setup clerk should be able to do for
           themselves. */

        case $method === 'GET' && $route === '/admin/overview':
            Http::requirePermission('attadm', 'v');
            Http::json(AdminService::overview());
            break;

        case $method === 'GET' && $route === '/admin/departments':
            Http::requirePermission('attadm', 'v');
            Http::json(AdminService::departments());
            break;

        case $method === 'POST' && $route === '/admin/departments':
            Http::requireCsrf();
            $id = ((int) Http::input('id', 0)) ?: null;
            $u  = Http::requirePermission('attadm', $id === null ? 'c' : 'u');
            $active = Http::input('active', null);
            admin_answer(AdminService::saveDepartment($id, (string) Http::input('name', ''),
                $active === null ? null : (bool) $active, (int) $u['id']));
            break;

        case $method === 'POST' && $route === '/admin/departments/regular-shift':
            Http::requireCsrf();
            $u = Http::requirePermission('attadm', 'u');
            $sid = (int) Http::input('shift_id', 0);
            admin_answer(AdminService::setRegularShift((int) Http::input('department_id', 0), $sid > 0 ? $sid : null, (int) $u['id']));
            break;

        case $method === 'POST' && $route === '/admin/departments/seed':
            Http::requireCsrf();
            $u = Http::requirePermission('attadm', 'c');
            Http::json(['ok' => true, 'added' => Employees::seedDepartmentsFromInventory((int) $u['id'])]);
            break;

        case $method === 'GET' && $route === '/admin/employees':
            Http::requirePermission('attadm', 'v');
            Http::json(AdminService::employees([
                'query' => Http::input('query', ''), 'department_id' => Http::input('department_id', 0),
                'state' => Http::input('state', 'active'), 'page' => Http::input('page', 1),
            ]));
            break;

        case $method === 'POST' && $route === '/admin/employees':
            Http::requireCsrf();
            $id = ((int) Http::input('id', 0)) ?: null;
            $u  = Http::requirePermission('attadm', $id === null ? 'c' : 'u');
            admin_answer(AdminService::saveEmployee($id, Http::body(), (int) $u['id']));
            break;

        case $method === 'POST' && $route === '/admin/employees/active':
            Http::requireCsrf();
            $active = (bool) Http::input('active', false);
            // Taking somebody off the roll is the 'delete' letter; nothing is
            // ever actually deleted.
            $u = Http::requirePermission('attadm', $active ? 'u' : 'd');
            admin_answer(AdminService::setEmployeeActive((int) Http::input('id', 0), $active,
                (string) Http::input('reason', ''), (int) $u['id']));
            break;

        /* DELETING, for what was entered by mistake: Admin only, and only
           when nothing has happened to the person or department yet
           (AdminService::deleteEmployee / deleteDepartment say why not). */
        case $method === 'POST' && ($route === '/admin/employees/delete' || $route === '/admin/departments/delete'):
            Http::requireCsrf();
            $u = require_erp_admin();
            admin_answer($route === '/admin/employees/delete'
                ? AdminService::deleteEmployee((int) Http::input('id', 0), (string) Http::input('reason', ''), (int) $u['id'])
                : AdminService::deleteDepartment((int) Http::input('id', 0), (string) Http::input('reason', ''), (int) $u['id']));
            break;

        case $method === 'POST' && $route === '/admin/employees/import':
            Http::requireCsrf();
            $u    = Http::requirePermission('attadm', 'c');
            $rows = Http::input('rows', []);
            admin_answer(AdminService::importEmployees(
                is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [],
                (bool) Http::input('commit', false), (bool) Http::input('create_departments', false), (int) $u['id']));
            break;

        case $method === 'GET' && $route === '/admin/workers':
            Http::requirePermission('attadm', 'v');
            Http::json(AdminService::unlinkedWorkers());
            break;

        case $method === 'GET' && $route === '/admin/shifts':
            Http::requirePermission('attadm', 'v');
            Http::json(AdminService::shifts());
            break;

        case $method === 'POST' && $route === '/admin/shifts':
            Http::requireCsrf();
            $id = ((int) Http::input('id', 0)) ?: null;
            $u  = Http::requirePermission('attadm', $id === null ? 'c' : 'u');
            admin_answer(AdminService::saveShift($id, Http::body(), (int) $u['id']));
            break;

        case $method === 'POST' && $route === '/admin/shifts/assign':
            Http::requireCsrf();
            $u   = Http::requirePermission('attadm', 'c');
            $wd  = Http::input('weekdays', []);
            $ids = Http::input('employee_ids', []);
            admin_answer(AdminService::assignRange(
                (int) Http::input('shift_id', 0), (string) Http::input('from', ''), (string) Http::input('to', ''),
                is_array($wd) ? array_values($wd) : [], (int) Http::input('department_id', 0),
                is_array($ids) ? array_values($ids) : [], (int) $u['id']));
            break;

        /* Day off: the shift taken away on chosen days, so they read as day off, not absent. */
        case $method === 'POST' && $route === '/admin/shifts/day-off':
            Http::requireCsrf();
            $u   = Http::requirePermission('attadm', 'c');
            $wd  = Http::input('weekdays', []);
            $cs  = Http::input('codes', '');
            admin_answer(AdminService::dayOff(
                (string) Http::input('from', ''), (string) Http::input('to', ''), is_array($wd) ? array_values($wd) : [],
                (int) Http::input('department_id', 0), is_array($cs) ? array_values($cs) : (preg_split('/[\s,;]+/', trim((string) $cs), -1, PREG_SPLIT_NO_EMPTY) ?: []),
                (string) Http::input('reason', ''), (int) $u['id']));
            break;

        case $method === 'GET' && $route === '/admin/users':
            require_erp_admin();
            Http::json(AdminService::users());
            break;

        case $method === 'POST' && ($route === '/admin/jobs/grant' || $route === '/admin/jobs/revoke'):
            Http::requireCsrf();
            $u = require_erp_admin();
            $args = [(int) Http::input('user_id', 0), (string) Http::input('role', ''),
                     (int) Http::input('department_id', 0), (int) $u['id']];
            admin_answer($route === '/admin/jobs/grant' ? AdminService::grantJob(...$args) : AdminService::revokeJob(...$args));
            break;

        case $method === 'GET' && $route === '/admin/settings':
            Http::requirePermission('attadm', 'v');
            Http::json(AdminService::settings());
            break;

        case $method === 'POST' && $route === '/admin/settings':
            Http::requireCsrf();
            $u = require_erp_admin();
            $values = Http::input('values', []);
            admin_answer(AdminService::saveSettings(is_array($values) ? $values : [], (int) $u['id']));
            break;

        // ---------------------------------------------------------- reports
        /* Read-only. HR, Accounts and Admin see every department; a HOD sees
           their own departments only. ?format=csv downloads the same rows. */

        case $method === 'GET' && $route === '/reports/dashboard':
            $u = Http::requirePermission('attrep', 'v');
            auto_out_if_due();
            Http::json(ReportService::dashboard(report_scope((int) $u['id'])));
            break;

        /* Live: who is coming, inside, going — for the Live tab. */
        case $method === 'GET' && $route === '/reports/live':
            $u = Http::requirePermission('attrep', 'v');
            auto_out_if_due();
            Http::json(ReportService::live(report_scope((int) $u['id'])));
            break;

        /* A face on the Live tab: the reference photo itself (never a link),
           only for someone the viewer may report on, each view audited. */
        /* Many small faces in one request (up to 40). Same checks as one
           face: signed in, Reports, only people the viewer may report on;
           every face sent is audited. The session is released first so the
           browser's other requests are not held up while photos are made. */
        case $method === 'GET' && $route === '/reports/live/photos':
            $u = Http::requirePermission('attrep', 'v');
            if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
            Http::rateLimit('livephotos:user:' . (int) $u['id'], 600, 600);
            $ids = array_slice(array_values(array_filter(array_map('intval', explode(',', (string) Http::input('ids', ''))), fn($i) => $i > 0)), 0, 40);
            $scope = report_scope((int) $u['id']);
            if ($ids !== [] && $scope !== null) {
                $ok = $scope === [] ? [] : array_map('intval', array_column(Db::all('SELECT id FROM att_employees WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
                         AND department_id IN (' . implode(',', array_fill(0, count($scope), '?')) . ')', array_merge($ids, $scope)), 'id'));
                $ids = array_values(array_intersect($ids, $ok));
            }
            header('Cache-Control: private, no-store');
            Http::json(['ok' => true, 'photos' => (object) PhotoService::thumbs($ids, (int) $u['id'], 'live dashboard')]);
            break;

        case $method === 'GET' && $route === '/reports/live/photo':
            $u = Http::requirePermission('attrep', 'v');
            if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
            Http::rateLimit('livephoto:user:' . (int) $u['id'], 2400, 600);
            $id = (int) Http::input('id', 0);
            $dept = Db::value('SELECT department_id FROM att_employees WHERE id = ?', [$id]);
            $scope = report_scope((int) $u['id']);
            if ($dept === null || $dept === false || ($scope !== null && !in_array((int) $dept, $scope, true))) {
                Http::fail('NOT_FOUND', 'No such employee.', 404);
            }
            send_image(PhotoService::reference($id, (int) $u['id'], 'live dashboard'));
            break;

        case $method === 'GET' && in_array($route, ['/reports/attendance', '/reports/movements', '/reports/overtime'], true):
            $u = Http::requirePermission('attrep', 'v');
            if ($route === '/reports/overtime' && !Roles::can('attotap', 'v') && !Roles::can('attpay', 'v') && !Roles::can('attot', 'v')) {
                Http::fail('FORBIDDEN', 'You do not have permission for this action.', 403);
            }
            $f = ['from' => Http::input('from', ''), 'to' => Http::input('to', ''), 'department_id' => Http::input('department_id', 0), 'employee' => Http::input('employee', ''), 'roll' => Http::input('roll', '')];
            $scope = report_scope((int) $u['id']);
            $r = match ($route) {
                '/reports/attendance' => ReportService::attendance($f, $scope),
                '/reports/movements'  => ReportService::movements($f, $scope),
                default               => ReportService::overtime($f, $scope),
            };
            if (!$r['ok'] || Http::input('format', '') !== 'csv') {
                admin_answer($r);
            }
            Audit::record('report.export', 'att_report', 0, null, ['report' => $route, 'from' => $r['from'], 'to' => $r['to'], 'rows' => count($r['rows'])], (int) $u['id']);
            $t = fn($v) => $v === null ? '' : (new DateTimeImmutable((string) $v))->setTimezone(new DateTimeZone('Asia/Karachi'))->format('Y-m-d H:i');
            $h = fn($m) => ot_hours($m);
            $name = trim($route, '/');
            $name = str_replace('reports/', '', $name) . '-' . $r['from'] . '-to-' . $r['to'] . '.csv';
            if ($route === '/reports/attendance') {
                send_csv($name, ['Work date', 'Code', 'Name', 'Department', 'Shift', 'Shift start', 'Shift end', 'First IN', 'Last OUT', 'Entries', 'Present minutes',
                                 'Late minutes', 'Left early minutes (potential)', 'Unconfirmed by HOD', 'Status', 'Approved OT hours', 'Actual OT hours', 'Not scanned out (system OUT)'],
                    array_map(fn($x) => [$x['work_date'], $x['employee_code'], $x['full_name'], $x['department_name'], $x['shift_name'], $t($x['starts_at']), $t($x['ends_at']),
                        $t($x['first_in']), $t($x['last_out']), $x['entries'], $x['present_minutes'], $x['late_minutes'], $x['early_minutes'], $x['unconfirmed'], $x['status'],
                        $h($x['ot_approved_minutes']), $h($x['ot_actual_minutes']), $x['auto_out'] > 0 ? 'yes — closed at shift end' : ''], $r['rows']));
            } elseif ($route === '/reports/movements') {
                send_csv($name, ['Time', 'IN/OUT', 'Code', 'Name', 'Department', 'Entry no.', 'Recorded by', 'Phone', 'Sent', 'Received by server', 'HOD confirmed', 'HOD'],
                    array_map(fn($x) => [$t($x['occurred_at']), match ($x['event_type']) { 'GATE_IN' => 'IN', 'ADMIN_IN' => 'IN (added by administrator)', 'AUTO_OUT' => 'OUT (system, not scanned)', 'FIXED_OUT' => 'OUT (put in by HR / administrator)', default => 'OUT' } . (!empty($x['edited']) ? ' — time corrected, scanned ' . $t($x['scanned_at']) : ''), $x['employee_code'], $x['full_name'], $x['department_name'],
                        $x['entry_sequence'], $x['recorded_by'], $x['phone'], $x['source'] === 'offline_replay' ? 'later (offline)' : ($x['source'] === 'system' ? 'by the system' : 'at once'), $t($x['received_at']),
                        $t($x['hod_confirmed_at']), $x['hod_name']], $r['rows']));
            } else {
                send_csv($name, ['Work date', 'Department', 'Code', 'Name', 'Reason', 'Asked hours', 'Decision', 'Approved hours', 'Checked', 'Actual hours', 'Rate type', 'Rate', 'Amount', 'Payroll',
                                 'Requested by', 'Decided by', 'Checked by'],
                    array_map(fn($x) => [$x['work_date'], $x['department_name'], $x['employee_code'], $x['full_name'], $x['reason'], $h($x['estimated_minutes']), $x['approval_status'],
                        $h($x['approved_minutes']), $x['verification_status'], $h($x['actual_minutes']), $x['rate_type'], $x['manual_rate'], $x['amount'], $x['payroll_status'],
                        $x['requested_by'], $x['decided_by'], $x['verified_by']], $r['rows']));
            }
            break;

        /* Is the server ready? Admin only: it names settings and versions. */
        case $method === 'GET' && $route === '/admin/system-check':
            require_erp_admin();
            Http::json(Att\SystemCheck::run(true));
            break;

        case $method === 'POST' && preg_match('#^/admin/devices/(\d+)/label$#', $route, $m) === 1:
            Http::requireCsrf();
            $u = Http::requirePermission('attadm', 'u');
            admin_answer(AdminService::renameDevice((int) $m[1], (string) Http::input('label', ''), (int) $u['id']));
            break;

        /* The administrator's own changes to entries: add, edit, delete.
           Administrator only — the same people who hand out every access. */
        case $method === 'GET' && $route === '/admin/entries':
            require_erp_admin();
            admin_answer(EntryAdmin::list((string) Http::input('date', ''), (string) Http::input('employee', '')));
            break;

        case $method === 'POST' && $route === '/admin/entries':
            Http::requireCsrf();
            $u = require_erp_admin();
            $tz = (string) Http::input('timezone', 'Asia/Karachi');
            admin_answer(EntryAdmin::add((string) Http::input('employee_code', ''),
                Time::parse((string) Http::input('in_at', ''), $tz), Time::parse((string) Http::input('out_at', ''), $tz),
                (string) Http::input('reason', ''), (int) $u['id']));
            break;

        /* Bulk add — the one-time opening. apply=0 only checks and counts; apply=1 writes. */
        case $method === 'POST' && $route === '/admin/entries/bulk':
            Http::requireCsrf();
            $u = require_erp_admin();
            admin_answer(EntryAdmin::bulk([
                'from' => (string) Http::input('from', ''), 'to' => (string) Http::input('to', ''),
                'days' => (string) Http::input('days', '123456'), 'department_id' => (int) Http::input('department_id', 0),
                'codes' => (string) Http::input('codes', ''), 'mode' => (string) Http::input('mode', 'shift'),
                'in_time' => (string) Http::input('in_time', ''), 'out_time' => (string) Http::input('out_time', ''),
                'reason' => (string) Http::input('reason', ''),
            ], (bool) Http::input('apply', false), (int) $u['id']));
            break;

        /* People Finance › Entries (owner, 23 Nov 2026): a date range, and one
           change to many ticked entries. Administrator only, like the rest. */
        case $method === 'GET' && $route === '/admin/entries/range':
            require_erp_admin();
            admin_answer(EntryAdmin::listRange((string) Http::input('from', ''), (string) Http::input('to', ''),
                (int) Http::input('department_id', 0), (string) Http::input('q', '')));
            break;

        case $method === 'POST' && $route === '/admin/entries/bulk-edit':
            Http::requireCsrf();
            $u = require_erp_admin();
            $ids = Http::input('ids', []);
            admin_answer(EntryAdmin::bulkEdit(is_array($ids) ? $ids : [], [
                'action' => (string) Http::input('action', ''), 'in_time' => (string) Http::input('in_time', ''),
                'out_time' => (string) Http::input('out_time', ''), 'in_minutes' => (int) Http::input('in_minutes', 0),
                'out_minutes' => (int) Http::input('out_minutes', 0), 'fill' => (string) Http::input('fill', 'time'),
                'reason' => (string) Http::input('reason', ''),
            ], (bool) Http::input('apply', false), (int) $u['id']));
            break;

        case $method === 'POST' && preg_match('#^/admin/entries/(\d+)/(edit|delete)$#', $route, $m) === 1:
            Http::requireCsrf();
            $u = require_erp_admin();
            $tz = (string) Http::input('timezone', 'Asia/Karachi');
            admin_answer($m[2] === 'delete'
                ? EntryAdmin::delete((int) $m[1], (string) Http::input('reason', ''), (int) $u['id'])
                : EntryAdmin::edit((int) $m[1], Time::parse((string) Http::input('in_at', ''), $tz), Time::parse((string) Http::input('out_at', ''), $tz),
                    (string) Http::input('reason', ''), (int) $u['id']));
            break;

        /* ---------------------------------------------------------------
           PEOPLE FINANCE. fin_caps() says who is asking and what they may
           do; FinanceService checks it again for the thing itself (which
           kind of sheet, whose department, their own sheet or not). */
        /* ---------------------------------------------------------------
           CARDS (owner, 23 Nov 2026): People Finance › Cards. Whoever sets up
           pay (Admin, Accounts, HR) links cards and switches the canteen on;
           a HOD sees only their own people. The page sends a fingerprint of
           the card, never its number. */
        case $method === 'GET' && $route === '/finance/cards':
            [, $caps] = fin_caps('setup');
            admin_answer(CardService::people($caps['departments']));
            break;

        case $method === 'POST' && $route === '/finance/cards/link':
            Http::requireCsrf();
            [$u, $caps] = fin_caps('setup');
            admin_answer(CardService::link((int) Http::input('employee_id', 0), (string) Http::input('card', ''), Http::input('replace', false) === true,
                (string) Http::input('reason', ''), $caps['departments'], (int) $u['id']));
            break;

        case $method === 'POST' && $route === '/finance/cards/unlink':
            Http::requireCsrf();
            [$u, $caps] = fin_caps('setup');
            admin_answer(CardService::unlink((int) Http::input('employee_id', 0), (string) Http::input('reason', ''), $caps['departments'], (int) $u['id']));
            break;

        case $method === 'POST' && $route === '/finance/cards/canteen':
            Http::requireCsrf();
            [$u, $caps] = fin_caps('setup');
            $ids = Http::input('employee_ids', []);
            admin_answer(CardService::canteen(is_array($ids) ? $ids : [], Http::input('on', false) === true, $caps['departments'], (int) $u['id']));
            break;

        case $method === 'POST' && $route === '/finance/cards/limit':
            Http::requireCsrf();
            [$u, $caps] = fin_caps('setup');
            $ids = Http::input('employee_ids', []);
            admin_answer(CardService::setLimit(is_array($ids) ? $ids : [], fin_paisa(Http::input('limit_paisa')), $caps['departments'], (int) $u['id']));
            break;

        /* GET CANTEEN CHARGES (owner, 24 Nov 2026): Prepare pay asks the canteen
           what is owed up to the Thursday on or before the sheet's last day. Only
           people who prepare pay; the key never leaves the server. */
        case $method === 'POST' && $route === '/finance/canteen/fetch':
            Http::requireCsrf();
            [$u, $caps] = fin_caps();
            if (!$caps['salary'] && !$caps['wage']) {
                Http::fail('FORBIDDEN', 'Only the people who prepare pay can get canteen charges.', 403);
            }
            admin_answer(CanteenService::fetch((string) Http::input('to', ''), (int) $u['id']));
            break;

        /* ID CARD PRINTING (owner, 24 Nov 2026): the job title, and the photo
           for the printed card. Same people as the Cards page; each photo
           shown is one line in the audit log, as everywhere else. */
        case $method === 'POST' && $route === '/finance/cards/designation':
            Http::requireCsrf();
            [$u, $caps] = fin_caps('setup');
            $ids = Http::input('employee_ids', []);
            admin_answer(CardService::setDesignation(is_array($ids) ? $ids : [], (string) Http::input('designation', ''), $caps['departments'], (int) $u['id']));
            break;

        case $method === 'GET' && $route === '/finance/cards/photo':
            [$u, $caps] = fin_caps('setup');
            $eid = (int) Http::input('id', 0);
            if (!CardService::visible($eid, $caps['departments'])) {
                Http::fail('NOT_FOUND', 'No such employee.', 404);
            }
            Http::rateLimit('photo:user:' . (int) $u['id'], 900, 600);
            send_image(PhotoService::reference($eid, (int) $u['id'], 'ID card'));
            break;

        case $method === 'POST' && $route === '/finance/cards/who':
            Http::requireCsrf();
            [, $caps] = fin_caps('setup');
            admin_answer(CardService::who((string) Http::input('card', ''), $caps['departments']));
            break;

        /* THE CANTEEN APP'S CARD CHECK — server to server, no user session.
           Locked by a key kept only in config/config.php ('canteen_link_key',
           at least 32 characters). With no key set, the address is closed. */
        case $method === 'POST' && $route === '/canteen/card-check':
            $key = (string) ($GLOBALS['config']['canteen_link_key'] ?? '');
            if (strlen($key) < 32) {
                Http::fail('NOT_SET_UP', 'The canteen link is not switched on.', 503);
            }
            if (!hash_equals($key, (string) ($_SERVER['HTTP_X_LINK_KEY'] ?? ''))) {
                Http::fail('FORBIDDEN', 'Wrong or missing key.', 403);
            }
            admin_answer(CardService::check(strtolower(trim((string) Http::input('card', '')))));
            break;

        case $method === 'GET' && $route === '/finance/overview':
            [$u, $caps] = fin_caps();
            admin_answer(Fin::overview($caps, (int) $u['id']) + ['caps' => $caps + ['staff' => Fin::mayEditStaff((int) $u['id']), 'photo' => Roles::can('attadm', 'u'), 'delete_staff' => (bool) $caps['admin']], 'departments' => Employees::departments()]);
            break;

        case $method === 'GET' && $route === '/finance/people':
            [, $caps] = fin_caps();
            admin_answer(Fin::people($caps));
            break;

        /* ONE FORM FOR AN EMPLOYEE: the person, their pay and their opening
           balance, for one or for many (FinanceService::saveStaff). */
        case $method === 'POST' && $route === '/finance/staff':
            Http::requireCsrf();
            [$u, $caps] = fin_caps();
            $rows = Http::input('rows', []);
            admin_answer(Fin::saveStaff(is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [], (string) Http::input('reason', ''),
                $caps, Fin::mayEditStaff((int) $u['id']), (int) $u['id']));
            break;

        case $method === 'POST' && preg_match('#^/finance/staff/(\d+)/active$#', $route, $m) === 1:
            Http::requireCsrf();
            [$u] = fin_caps();
            if (!Fin::mayEditStaff((int) $u['id'])) {
                Http::fail('FORBIDDEN', 'Only HR or an admin can take somebody off the roll or put them back.', 403);
            }
            admin_answer(AdminService::setEmployeeActive((int) $m[1], (bool) Http::input('active', false), (string) Http::input('reason', ''), (int) $u['id']));
            break;

        /* Many people at once from People Finance › Employees: left / back on the roll (HR or admin), delete (admin). */
        case $method === 'POST' && $route === '/finance/staff/bulk':
            Http::requireCsrf();
            [$u, $caps] = fin_caps();
            if (!Fin::mayEditStaff((int) $u['id'])) {
                Http::fail('FORBIDDEN', 'Only HR or an admin can change many employees at once.', 403);
            }
            $ids = Http::input('ids', []);
            admin_answer(Fin::bulkStaff(is_array($ids) ? $ids : [], (string) Http::input('action', ''), (string) Http::input('reason', ''), (bool) $caps['admin'], (int) $u['id']));
            break;

        case $method === 'GET' && $route === '/finance/staff/workers':
            [$u] = fin_caps();
            if (!Fin::mayEditStaff((int) $u['id'])) {
                Http::json(['ok' => true, 'available' => false, 'workers' => []]);
            }
            Http::json(AdminService::unlinkedWorkers());
            break;

        case $method === 'GET' && preg_match('#^/finance/people/(\d+)/statement(/export)?$#', $route, $m) === 1:
            [, $caps] = fin_caps();
            $today = Fin::today();
            $stm = Fin::statement((int) $m[1], (string) Http::input('from', substr($today, 0, 8) . '01'), (string) Http::input('to', $today), $caps);
            if (empty($m[2]) || !$stm['ok']) {
                admin_answer($stm);
            }
            $rs = static fn(int $p): string => number_format($p / 100, 2, '.', '');
            $out = [['Employee', $stm['employee']['full_name'], $stm['employee']['code'], '', '', '', ''], ['Account', 'Wages payable', '', '', '', '', ''],
                    ['From', $stm['from'], 'To', $stm['to'], '', '', ''], ['Date', 'Reference', 'Description', 'Earnings', 'Deductions', 'Paid', 'Balance'],
                    [$stm['from'], 'OPENING', 'Balance brought forward', '', '', '', $rs($stm['opening_paisa'])]];
            foreach ($stm['rows'] as $r) {
                $out[] = !empty($r['memo'])          // an advance or loan given: no figure in the columns, it comes back as a deduction
                    ? [$r['date'], $r['ref'], $r['label'], '', '', '', $rs($r['balance'])]
                    : [$r['date'], $r['ref'], $r['label'], $rs($r['earned']), $rs($r['deducted']), $rs($r['paid']), $rs($r['balance'])];
            }
            $out[] = ['', 'PERIOD TOTALS', 'All entries in the selected dates', $rs($stm['totals']['earned']), $rs($stm['totals']['deducted']), $rs($stm['totals']['paid']), $rs($stm['closing_paisa'])];
            if (!empty($stm['advance_left_paisa'])) {
                $out[] = ['', 'ADVANCE / LOAN', 'Still to recover from the pay sheets', '', '', '', $rs($stm['advance_left_paisa'])];
            }
            send_csv('statement-' . $stm['employee']['code'] . '-' . $stm['from'] . '-to-' . $stm['to'] . '.csv', ['All amounts PKR', '', '', '', '', '', ''], $out);
            break;

        case $method === 'POST' && $route === '/finance/people/bulk-profile':
            Http::requireCsrf();
            [$u] = fin_caps('setup');
            $items = Http::input('items', []);
            admin_answer(Fin::saveProfiles(is_array($items) ? array_values(array_filter($items, 'is_array')) : [], (string) Http::input('reason', ''), (int) $u['id']));
            break;

        case $method === 'GET' && ($route === '/finance/ledger' || $route === '/finance/ledger/export'):
            [, $caps] = fin_caps();
            $today = Fin::today();
            $lg = Fin::ledgerSummary($caps, (string) Http::input('from', substr($today, 0, 8) . '01'), (string) Http::input('to', $today));
            if ($route === '/finance/ledger' || !$lg['ok']) {
                admin_answer($lg);
            }
            $rs = static fn(int $p): string => number_format($p / 100, 2, '.', '');
            send_csv('people-ledger-' . $lg['from'] . '-to-' . $lg['to'] . '.csv', ['Code', 'Name', 'Department', 'Paid as', 'Owed before', 'Earned', 'Deducted', 'Paid', 'Owed at end', 'Advance left (today)', 'Loan left (today)', 'Net (+ we owe / - he owes)'],
                array_map(static fn(array $r): array => [$r['code'], $r['full_name'], $r['department_name'], (string) $r['pay_type'], $rs($r['before_paisa']), $rs($r['earned']), $rs($r['deducted']), $rs($r['paid']), $rs($r['closing_paisa']),
                    $rs($r['advance_left_paisa']), $rs($r['loan_left_paisa']), $rs($r['net_paisa'])], $lg['rows']));
            break;

        case $method === 'POST' && preg_match('#^/finance/people/(\d+)/profile$#', $route, $m) === 1:
            Http::requireCsrf();
            [$u] = fin_caps('setup');
            admin_answer(Fin::saveProfile((int) $m[1], Http::body(), (string) Http::input('reason', ''), (int) $u['id']));
            break;

        case $method === 'POST' && preg_match('#^/finance/people/(\d+)/opening$#', $route, $m) === 1:
            Http::requireCsrf();
            [$u] = fin_caps('pay');
            admin_answer(Fin::setOpening((int) $m[1], fin_paisa(Http::input('amount_paisa')), (string) Http::input('reason', ''), (int) $u['id']));
            break;

        case $method === 'GET' && preg_match('#^/finance/people/(\d+)/ledger$#', $route, $m) === 1:
            [, $caps] = fin_caps();
            admin_answer(Fin::ledger((int) $m[1], $caps));
            break;

        case $method === 'GET' && $route === '/finance/advances':
            [, $caps] = fin_caps();
            admin_answer(Fin::advances($caps));
            break;

        case $method === 'POST' && $route === '/finance/advances':
            Http::requireCsrf();
            [$u] = fin_caps('pay');
            admin_answer(Fin::giveAdvance(Http::body(), (int) $u['id']));
            break;

        case $method === 'POST' && preg_match('#^/finance/advances/(\d+)/change$#', $route, $m) === 1:
            Http::requireCsrf();
            [$u] = fin_caps('pay');
            $rf = Http::input('recover_from');
            admin_answer(Fin::changeAdvance((int) $m[1], Http::input('per_pay_paisa'), (string) Http::input('reason', ''), (int) $u['id'], $rf === null ? null : (string) $rf));
            break;

        case $method === 'POST' && preg_match('#^/finance/advances/(\d+)/cancel$#', $route, $m) === 1:
            Http::requireCsrf();
            [$u] = fin_caps('pay');
            admin_answer(Fin::cancelAdvance((int) $m[1], (string) Http::input('reason', ''), (int) $u['id']));
            break;

        /* ADD EARNING / ADD DEDUCTION / RECORD PAYMENT from the Employee
           Ledger: an entry sheet that waits for a second person's approval
           (FinanceService::createEntry). */
        case $method === 'POST' && $route === '/finance/entries':
            Http::requireCsrf();
            [$u, $caps] = fin_caps();
            $rows = Http::input('rows', []);
            admin_answer(Fin::createEntry((string) Http::input('mode', ''), (string) Http::input('date', ''),
                is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [], (string) Http::input('reason', ''), $caps, (int) $u['id'],
                Http::input('approve_now', false) === true));
            break;

        case $method === 'GET' && preg_match('#^/finance/people/(\d+)/entry-info$#', $route, $m) === 1:
            [, $caps] = fin_caps();
            admin_answer(Fin::entryInfo((int) $m[1], $caps));
            break;

        /* MARK ATTENDANCE: a week of daily-wage workers, Full / Half / Absent
           for each day — Admin and HR (FinanceService::weekGrid / saveWeek). */
        case $method === 'GET' && $route === '/finance/attendance':
            [, $caps] = fin_caps();
            admin_answer(Fin::weekGrid((string) Http::input('from', ''), (int) Http::input('department_id', 0), $caps));
            break;

        case $method === 'POST' && $route === '/finance/attendance':
            Http::requireCsrf();
            [$u, $caps] = fin_caps();
            $marks = Http::input('marks', []); $times = Http::input('times', []);
            admin_answer(Fin::saveWeek(is_array($marks) ? array_values(array_filter($marks, 'is_array')) : [], is_array($times) ? $times : [],
                (string) Http::input('reason', ''), $caps, (int) $u['id']));
            break;

        /* PRODUCTION ADJUSTMENT for many contractors: what Production booked,
           and the corrections typed against it (FinanceService::productionBill
           / adjustProduction — every figure is worked out on the server). */
        case $method === 'GET' && $route === '/finance/production':
            [, $caps] = fin_caps();
            $today = Fin::today();
            admin_answer(Fin::productionBill((string) Http::input('from', substr($today, 0, 8) . '01'), (string) Http::input('to', $today), (int) Http::input('department_id', 0), $caps));
            break;

        case $method === 'POST' && $route === '/finance/production/adjust':
            Http::requireCsrf();
            [$u, $caps] = fin_caps();
            $rows = Http::input('rows', []);
            admin_answer(Fin::adjustProduction((string) Http::input('from', ''), (string) Http::input('to', ''), is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [],
                (string) Http::input('reason', ''), $caps, (int) $u['id'], Http::input('approve_now', false) === true));
            break;

        case $method === 'GET' && $route === '/finance/preview':
            [, $caps] = fin_caps();
            admin_answer(Fin::preview((string) Http::input('kind', ''), (string) Http::input('from', ''), (string) Http::input('to', ''), $caps));
            break;

        case $method === 'GET' && $route === '/finance/sheets':
            [$u, $caps] = fin_caps();
            admin_answer(Fin::sheets($caps, (int) $u['id'], Http::input('status') === null ? null : (string) Http::input('status')));
            break;

        case $method === 'POST' && $route === '/finance/sheets':
            Http::requireCsrf();
            [$u, $caps] = fin_caps();
            $items = Http::input('items', []);
            admin_answer(Fin::createSheet((string) Http::input('kind', ''), (string) Http::input('from', ''), (string) Http::input('to', ''),
                is_array($items) ? array_values(array_filter($items, 'is_array')) : [], $caps, (int) $u['id']));
            break;

        case $method === 'GET' && preg_match('#^/finance/sheets/(\d+)$#', $route, $m) === 1:
            [$u, $caps] = fin_caps();
            admin_answer(Fin::sheet((int) $m[1], $caps, (int) $u['id']));
            break;

        case $method === 'GET' && preg_match('#^/finance/sheets/(\d+)/export$#', $route, $m) === 1:
            [$u, $caps] = fin_caps();
            $sh = Fin::sheet((int) $m[1], $caps, (int) $u['id']);
            if (!$sh['ok']) {
                admin_answer($sh);
            }
            $rs = static fn(int $p): string => number_format($p / 100, 2, '.', '');
            $rows = [];
            foreach ($sh['items'] as $i) {
                $earn = 0; $ded = 0; $carry = 0; $notes = [];
                foreach ($i['lines'] as $l) {
                    if ($l['side'] === 'earn') { $earn += $l['amount_paisa']; } elseif ($l['side'] === 'deduct') { $ded += $l['amount_paisa']; } else { $carry += $l['amount_paisa']; }
                    if ($l['reason'] !== null && $l['reason'] !== '') { $notes[] = $l['label'] . ': ' . $l['reason']; }
                }
                $rows[] = [$i['code'], $i['full_name'], $i['department_name'], $rs($earn), $rs($carry), $rs($ded), $rs($i['amount_paisa']), $i['method'], implode(' | ', $notes)];
            }
            send_csv('pay-sheet-' . $sh['sheet']['ref'] . '.csv', ['Code', 'Name', 'Department', 'Earned', 'Owed from before', 'Deducted', 'To pay', 'Bank or cash', 'Amendments'], $rows);
            break;

        case $method === 'POST' && preg_match('#^/finance/sheets/(\d+)/pay-one$#', $route, $m) === 1:
            Http::requireCsrf();
            [$u, $caps] = fin_caps();
            admin_answer(Fin::payOne((int) $m[1], (int) Http::input('employee_id', 0), fin_paisa(Http::input('amount_paisa')),
                (string) Http::input('pay_date', ''), (string) Http::input('method', ''), (string) Http::input('reason', ''), $caps, (int) $u['id']));
            break;

        case $method === 'POST' && preg_match('#^/finance/sheets/(\d+)/(amend|approve|return|pay|cancel|remove)$#', $route, $m) === 1:
            Http::requireCsrf();
            [$u, $caps] = fin_caps();
            $sid = (int) $m[1]; $uid = (int) $u['id']; $why = (string) Http::input('reason', '');
            $items = Http::input('items', []);
            admin_answer(match ($m[2]) {
                'amend'   => Fin::amendSheet($sid, is_array($items) ? array_values(array_filter($items, 'is_array')) : [], $caps, $uid),
                'approve' => Fin::approve($sid, $caps, $uid),
                'return'  => Fin::sendBack($sid, $why, $caps, $uid),
                'pay'     => Fin::pay($sid, (string) Http::input('pay_date', ''), $why, $caps, $uid),
                'cancel'  => Fin::cancelSheet($sid, $why, $caps, $uid),
                'remove'  => Fin::removeFromSheet($sid, (int) Http::input('employee_id', 0), $why, $caps, $uid),
            });
            break;

        default:
            Http::fail('NO_ROUTE', 'Unknown endpoint.', 404, ['route' => $route, 'method' => $method]);
    }
} catch (Throwable $e) {
    /* Never leak a stack trace or a query to a handset. The detail goes to the
       server log, the caller gets something it can act on. */
    error_log('[att-api] ' . $route . ' :: ' . $e->getMessage());
    Http::fail('SERVER_ERROR', 'The server could not complete that request.', 500);
}

/* -------------------------------------------------------------- handlers */

/**
 * The bytes of the one uploaded picture, or a refusal.
 * What the file IS gets decided later, by reading it (Att\Images) — its name
 * and the type the browser claimed are not looked at here or anywhere.
 */
function uploaded_image(int $maxBytes): string
{
    $f   = $_FILES['photo'] ?? null;
    $err = is_array($f) ? (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        Http::fail('IMAGE_TOO_LARGE', 'That picture is too large to upload.', 413);
    }
    if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) {
        Http::fail('VALIDATION', 'No picture was received.', 422);
    }
    if ((int) filesize((string) $f['tmp_name']) > $maxBytes) {
        Http::fail('IMAGE_TOO_LARGE', 'That picture is larger than ' . round($maxBytes / 1048576, 1) . ' MB.', 413);
    }
    $bytes = file_get_contents((string) $f['tmp_name']);
    if ($bytes === false || $bytes === '') {
        Http::fail('VALIDATION', 'The picture could not be read.', 422);
    }
    return $bytes;
}

/**
 * Send a picture to a caller who has already been authorised.
 * no-store, because a private picture must not be left in a phone's cache
 * (blueprint §6: "minimal local cache"); nosniff, so a browser shows it as the
 * image the server says it is and nothing else.
 */
function send_image(array $r): never
{
    if (!($r['ok'] ?? false)) {
        $code = (string) ($r['reason_code'] ?? '');
        Http::fail($code, (string) ($r['error'] ?? ''), in_array($code, ['NO_PHOTO', 'NOT_FOUND'], true) ? 404 : 503);
    }
    http_response_code(200);
    header('Content-Type: ' . $r['mime']);
    header('Content-Length: ' . strlen($r['bytes']));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: inline');
    echo $r['bytes'];
    exit;
}

/**
 * An answer about a flag or its photo. 409/503 mean "keep it and try again";
 * 4xx otherwise means the server has decided and the phone should stop.
 */
function flag_answer(array $out): never
{
    if ($out['ok'] ?? false) {
        Http::json($out, 200);
    }
    $code = (string) ($out['reason_code'] ?? '');
    $status = match (true) {
        $code === 'GATE_EVENT_NOT_RECEIVED'                              => 409,
        (bool) ($out['retry'] ?? false)                                  => 503,
        in_array($code, ['FLAG_NOT_FOUND', 'CYCLE_NOT_FOUND'], true)     => 404,
        $code === 'IMAGE_TOO_LARGE'                                      => 413,
        $code === 'PHOTO_EXISTS'                                         => 409,
        default                                                          => 422,
    };
    Http::json($out, $status);
}

/** Which departments a report covers for this user. null = all. */
function report_scope(int $userId): array|null
{
    if (ot_is_officer($userId)) {
        return null;
    }
    if (Roles::has($userId, Roles::HOD)) {
        return Roles::departmentScope($userId, Roles::HOD) ?? [];
    }
    return [];      // the permission without a job: sees no department's people
}

/** Departments this user may request overtime for. null = any (an admin). */
function ot_request_scope(int $userId): ?array
{
    return Roles::isAdmin($userId) ? null : (Roles::departmentScope($userId, Roles::HOD) ?? []);
}

/** Which requests this user may see: officers see all, a HOD their own departments. */
function ot_view_scope(int $userId): ?array
{
    if (Roles::can('attotap', 'v') || Roles::can('attotvf', 'v') || Roles::can('attpay', 'v')) {
        return null;
    }
    if (Roles::can('attot', 'v')) {
        return ot_request_scope($userId);
    }
    Http::fail('FORBIDDEN', 'You do not have permission for this action.', 403);
}

/** HR, Accounts or Admin — the officers blueprint §4 names. */
function ot_is_officer(int $userId): bool
{
    return Roles::isAdmin($userId) || Roles::has($userId, Roles::HR) || Roles::has($userId, Roles::ACCOUNTS);
}

/**
 * Blueprint §4: next-day minutes are entered by HR/Admin/Accounts "or
 * explicitly permitted gatekeeper". Explicitly = the verify permission in
 * User Access AND the setting switched on; a gatekeeper with only one of the
 * two cannot.
 */
function ot_may_verify(int $userId): bool
{
    if (ot_is_officer($userId) || !Roles::has($userId, Roles::GATEKEEPER)) {
        return true;
    }
    return Policy::bool('gatekeeper_may_verify_ot', false);
}

/**
 * A spreadsheet download. A cell that begins with = + - @ is read by Excel as
 * a formula, which is how a name typed as "=HYPERLINK(...)" becomes a link
 * on the accountant's machine; such text cells get a leading apostrophe.
 * Numbers are left alone.
 *
 * @param list<string> $head
 * @param list<list<mixed>> $rows
 */
function send_csv(string $name, array $head, array $rows): never
{
    $safe = static function ($v): string {
        if ($v === null) {
            return '';
        }
        $v = (string) $v;
        if (!is_numeric($v) && preg_match('/^[=+\-@\t\r]/', $v)) {
            $v = "'" . $v;
        }
        return '"' . str_replace('"', '""', $v) . '"';
    };
    $out = "\xEF\xBB\xBF" . implode(',', array_map($safe, $head)) . "\r\n";
    foreach ($rows as $r) {
        $out .= implode(',', array_map($safe, $r)) . "\r\n";
    }
    http_response_code(200);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '', $name) . '"');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    echo $out;
    exit;
}

/** A service answer, with a status code a caller can branch on. */
function admin_answer(array $out): never
{
    if ($out['ok'] ?? false) {
        Http::json($out, 200);
    }
    $code = (string) ($out['reason_code'] ?? '');
    Http::json($out, match ($code) { 'NOT_FOUND' => 404, 'FORBIDDEN' => 403, 'PAYROLL_LOCKED', 'ALREADY_DECIDED', 'TOTAL_CHANGED', 'STALE' => 409, default => 422 });
}

/**
 * The employee list, lookup and photo are for the two people who face the
 * employee: the gatekeeper and the HOD. Either permission opens them; WHO
 * each may see is then decided by employee_scope_for() — a HOD gets their own
 * department and nobody else.
 *
 * These routes used to ask for the gate permission alone. A HOD given the job
 * from the People tab holds only the HOD permission, so their phone could not
 * load its employee list at all: codes typed on it showed no name. Found when
 * the photo was added, because there was then no face either.
 */
function require_gate_or_hod(): array
{
    $u = Http::requireUser();
    if (!Roles::can('attgate', 'v') && !Roles::can('atthod', 'v')) {
        Http::fail('FORBIDDEN', 'You do not have permission for this action.', 403);
    }
    return $u;
}

/**
 * Only an ERP admin account. Deliberately not a zu_perm letter: the people
 * who may hand out attendance access are the same people who may hand out
 * every other access in the ERP, and nobody else.
 */
/* The forgotten-exit rule (AttendanceService::autoCloseDue), at most every
   five minutes, on the requests that happen all day anyway. A failure here
   must never stop a scan being recorded. */
/* Overtime in a spreadsheet: hours to two decimals (90 minutes = 1.5).
   The amount beside it is still worked out from the exact minutes. */
function ot_hours(mixed $m): string
{
    return $m === null || $m === '' ? '' : rtrim(rtrim(number_format(((int) $m) / 60, 2, '.', ''), '0'), '.');
}

function auto_out_if_due(): void
{
    try {
        AttendanceService::autoCloseIfDue();
    } catch (Throwable $e) {
        error_log('[att-api] auto OUT: ' . $e->getMessage());
    }
}

/**
 * People Finance: who is asking, and what may they do. Refuses anybody with
 * no part in it; $need names one power the route cannot do without.
 *
 * @return array{0:array,1:array}
 */
function fin_caps(?string $need = null): array
{
    $u = Http::requireUser();
    $caps = Fin::caps((int) $u['id']);
    if (!$caps['any'] || ($need !== null && empty($caps[$need]))) {
        Http::fail('FORBIDDEN', 'You do not have permission for this action.', 403);
    }
    return [$u, $caps];
}

/* A whole number of paisa, or -1 so the service refuses it. Never a float. */
function fin_paisa(mixed $v): int
{
    return (is_int($v) || (is_string($v) && preg_match('/^\d{1,13}$/', $v) === 1)) ? (int) $v : -1;
}

function require_erp_admin(): array
{
    $u = Http::requireUser();
    if (($u['role'] ?? '') !== 'admin') {
        Http::fail('FORBIDDEN', 'Only an administrator can change this.', 403);
    }
    return $u;
}

/**
 * POST /attendance/in and /attendance/out.
 *
 * The operator is ALWAYS the signed-in user — API_CONTRACT's closing line,
 * "Never trust client operator/role IDs". A handset that sends operator_id
 * is ignored, not obeyed.
 *
 * The receipt comes back with HTTP 200 even when it says REJECTED. That is
 * deliberate: the request was understood and answered, and the phone must
 * store the receipt and stop retrying. A 4xx would make its outbox treat a
 * settled decision as a transport failure and queue it forever.
 */
function handle_gate_event(string $direction, int $operatorId): void
{
    $employeeCode = trim((string) Http::input('employee_code', ''));
    $employeeId   = (int) Http::input('employee_id', 0);

    if ($employeeId <= 0 && $employeeCode !== '') {
        $emp = Employees::findByCodeOrQr($employeeCode);
        $employeeId = (int) ($emp['id'] ?? 0);
    }

    /* Through SyncService like every other event, so a scan held for review
       keeps its envelope and HR can re-run it once the cause is fixed. */
    $receipt = SyncService::process([
        'event_uuid'      => (string) Http::input('event_uuid', ''),
        'event_type'      => $direction === 'in' ? 'GATE_IN' : 'GATE_OUT',
        'employee_id'     => $employeeId,
        'employee_code'   => $employeeCode,
        'device_id'       => Http::input('device_id', 0),
        'device_sequence' => (int) Http::input('device_sequence', 0),
        'occurred_at'     => (string) Http::input('occurred_at', ''),
        'timezone'        => (string) Http::input('timezone', ''),
    ], $operatorId, true);

    Http::json($receipt, 200);
}

function handle_login(): void
{
    $email    = strtolower(trim((string) Http::input('email', '')));
    $password = (string) Http::input('password', '');

    /* Rate limited per email AND per IP. Per email alone lets one attacker
       work through many accounts from one machine; per IP alone lets a
       distributed attempt work through one account. */
    Http::rateLimit('login:ip:' . Http::clientIp(), 30, 300);
    if ($email !== '') {
        Http::rateLimit('login:email:' . $email, 10, 300);
    }

    if ($email === '' || $password === '') {
        Http::fail('VALIDATION', 'Email and password are required.', 422);
    }

    $user = Db::one('SELECT * FROM users WHERE LOWER(email) = ? AND is_active = 1', [$email]);

    /* One message and one timing for "no such user" and "wrong password".
       Telling them apart tells an attacker which emails exist. */
    if ($user === null || !password_verify($password, (string) $user['password_hash'])) {
        Audit::record('auth.login_failed', 'user', (int) ($user['id'] ?? 0), null, ['email' => $email], null);
        Http::fail('BAD_CREDENTIALS', 'That email and password do not match.', 401);
    }

    $uid = (int) $user['id'];

    /* Session fixation: a session id that existed before the login must not
       survive it. */
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
    $_SESSION['user_id'] = $uid;

    Audit::record('auth.login', 'user', $uid, null, null, $uid);

    Http::json([
        'ok' => true,
        'user' => [
            'id'        => $uid,
            'name'      => $user['name'] ?? '',
            'att_roles' => Roles::forUser($uid),
            'is_admin'  => Roles::isAdmin($uid),
        ],
        'csrf_token'  => function_exists('csrf_token') ? csrf_token() : ($_SESSION['_csrf'] ?? ''),
        'server_time' => Time::iso(Time::nowUtc()),
    ]);
}

/**
 * The department scope to apply to an employee query for this user.
 * null = every department. A HOD gets their own; everyone else is judged by
 * the roles they actually hold.
 *
 * @return list<int>|null
 */
function employee_scope_for(int $userId): ?array
{
    if (Roles::isAdmin($userId)) {
        return null;
    }
    foreach ([Roles::HR, Roles::ACCOUNTS, Roles::GATEKEEPER] as $unscoped) {
        if (Roles::has($userId, $unscoped)) {
            return null; // a gatekeeper sees everyone who walks through the gate
        }
    }
    /* Ticked for the gate in User Access without the Gatekeeper job on Setup ›
       People: the server already accepts this person's scans of anybody, so
       the phone must be able to show whose code was typed. Seeing the names
       follows the same permission as recording the scans. */
    if (Roles::can('attgate', 'c', $userId)) {
        return null;
    }
    if (Roles::has($userId, Roles::HOD)) {
        return Roles::departmentScope($userId, Roles::HOD) ?? null;
    }
    return []; // holds no attendance role: sees nobody
}
