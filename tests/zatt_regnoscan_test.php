<?php
declare(strict_types=1);

/* MONTHLY REGISTER — A FOR EVERY WORKING DAY NOT COME (owner, 30 Nov 2026:
 * "some emp which not came … why some not show RED A on that cell").
 *
 * A shift day is on record only if somebody assigned it or the person scanned
 * IN, so a person with no roster who stayed home had no row and showed "·".
 * October 2026, weekly off Friday; nobody at all comes on Sunday the 25th
 * (a closed day). Checked:
 *   - Rostered: an assigned day not come is A, as before
 *   - No Roster: the two weekdays missed are A; Fridays say چھٹی (weekly off,
 *     in Urdu, without making the box bigger); the 25th is "·"
 *   - Joined Late: "·" before their first day, A on the day missed after it
 *   - Own Off Sat: their own weekly off (Saturday) stays "·" although the
 *     factory works Saturdays
 *   - Left Mid: hidden; with "who left" ticked, no A after their last day
 *   - pay is not touched: People Finance still counts assigned days only
 */

$B = __DIR__ . '/app_src/public_html/';
$P = 0; $F = 0;
function ok($c, $m) { global $P, $F; if ($c) { $P++; } else { $F++; echo "  FAIL: $m\n"; } }

$dsn = getenv('ATT_TEST_DSN') ?: 'mysql:host=127.0.0.1;port=3306;dbname=zas_att_test;charset=utf8mb4';
$dbu = getenv('ATT_TEST_USER') ?: 'zas';
$dbp = getenv('ATT_TEST_PASS'); if ($dbp === false) { $dbp = 'zaspw'; }
if (!is_file($B . 'config/config.php')) { echo "SKIP: no test config — run tests/run_att.sh\n"; exit(0); }
foreach (['Db','Time','Migrations','Policy','Audit','Roles','Employees','Shifts','Receipts','AttendanceService','HodService','Reconciler',
          'SyncService','OvertimeService','ReportService','HrService','AdminService','EntryAdmin'] as $c) {
    require_once $B . "includes/att/$c.php";
}
use Att\Db;
use Att\EntryAdmin as E;
use Att\Employees;
use Att\Migrations;
use Att\Policy;
use Att\ReportService as R;
use Att\Shifts;

try {
    $pdo = new PDO($dsn, $dbu, $dbp, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
} catch (Throwable $e) { echo "SKIP: no MySQL available ({$e->getMessage()})\n"; exit(0); }
Db::bind($pdo);
Db::useUtc();
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($pdo->query("SELECT table_name AS tn FROM information_schema.tables WHERE table_schema = DATABASE()")->fetchAll() as $t) {
    $pdo->exec('DROP TABLE IF EXISTS `' . $t['tn'] . '`');
}
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
$pdo->exec("CREATE TABLE users (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(150) NOT NULL,
            email VARCHAR(190) NOT NULL UNIQUE, password_hash VARCHAR(255) NOT NULL,
            role VARCHAR(40) NOT NULL DEFAULT 'colleague', department VARCHAR(60) NULL,
            can_see_rates TINYINT(1) NOT NULL DEFAULT 0, is_active TINYINT(1) NOT NULL DEFAULT 1)");
$pdo->exec("CREATE TABLE zu_perm (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, module VARCHAR(24) NOT NULL,
            actions VARCHAR(12) NOT NULL DEFAULT '', updated_by INT NULL, updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_user_module (user_id, module), INDEX(user_id))");
(new Migrations($B . 'sql/att'))->up();
$pdo->prepare("INSERT INTO users (name,email,password_hash,role) VALUES (?,?,?,?)")->execute(['Admin Person', 'admin@zas.test', password_hash('CorrectHorse9', PASSWORD_DEFAULT), 'admin']);
$admin = (int) $pdo->lastInsertId();

echo "1. October: weekly off Friday, the 25th closed\n";
$day = Shifts::create(['name' => 'Day', 'start_time' => '09:00', 'end_time' => '17:00', 'grace_in_minutes' => 10, 'grace_out_minutes' => 10]);
Policy::set('default_shift_id', (string) $day, null, 'string');
Policy::set('auto_shift_on_gate_in', '1', null, 'bool');
Policy::set('auto_out_enabled', '0', null, 'bool');
Policy::set('weekly_off_day', '5', null, 'int'); Policy::flush();
$did = Employees::createDepartment('Stitching');
$id = [];
foreach (['R001' => 'Rostered Absent', 'N001' => 'No Roster', 'J001' => 'Joined Late', 'O001' => 'Own Off Sat', 'L001' => 'Left Mid'] as $c => $nm) {
    $id[$c] = Employees::create(['code' => $c, 'full_name' => $nm, 'department_id' => $did]);
}
Db::run('UPDATE att_employees SET weekly_off_day = 6 WHERE code = ?', ['O001']);
$k = fn(string $local) => new DateTimeImmutable($local, new DateTimeZone('Asia/Karachi'));
$skip = ['R001' => [6], 'N001' => [8, 15], 'J001' => [22], 'O001' => [], 'L001' => []];
for ($d = 1; $d <= 31; $d++) {
    $date = sprintf('2026-10-%02d', $d);
    $wd = (int) (new DateTimeImmutable($date))->format('N');
    if ($wd === 5 || $d === 25) { continue; }                                   // Friday off; the 25th nobody came
    Db::run('INSERT INTO att_shift_instances (employee_id, shift_id, work_date, starts_at, ends_at, source) VALUES (?, ?, ?, ?, ?, ?)',
        [$id['R001'], $day, $date, $date . ' 04:00:00', $date . ' 12:00:00', 'assigned']);
    foreach ($skip as $c => $miss) {
        if (in_array($d, $miss, true)) { continue; }
        if ($c === 'J001' && $d < 20) { continue; }
        if ($c === 'L001' && $d > 10) { continue; }
        if ($c === 'O001' && $wd === 6) { continue; }
        $r = E::add($c, $k("$date 08:50"), $k("$date 17:05"), 'test', $admin);
        if (!$r['ok']) { echo "seed failed $c $date: {$r['error']}\n"; }
    }
}
Db::run("UPDATE att_employees SET active = 0 WHERE code = 'L001'");

$rep = R::attendance(['from' => '2026-10-01', 'to' => '2026-10-31'], null);
ok(!isset($rep['roll']), 'the other reports do not get the roll — only the register asks for it');
$rep = R::attendance(['from' => '2026-10-01', 'to' => '2026-10-31', 'roll' => '1'], null);
$roll = []; foreach ($rep['roll'] ?? [] as $x) { $roll[$x['employee_code']] = $x; }
ok(count($roll) === 5, 'the register gets everybody who has scanned IN (5)', count($roll));
ok(($roll['J001']['first_day'] ?? '') === '2026-10-20' && ($roll['L001']['last_day'] ?? '') === '2026-10-10' && $roll['L001']['employee_active'] === 0,
   '  with their first and last day on record, and whether they left');
ok(($roll['O001']['own_off_day'] ?? null) === 6 && $rep['weekly_off'] === 5, '  their own weekly off, and the factory\'s (Friday)');
ok(!in_array('2026-10-25', $rep['open_days'], true) && in_array('2026-10-26', $rep['open_days'], true) && !in_array('2026-10-02', $rep['open_days'], true),
   '  the days the factory was open: not the 25th, not Fridays');
$one = R::attendance(['from' => '2026-10-01', 'to' => '2026-10-31', 'roll' => '1', 'employee' => 'No Roster'], null);
ok(count($one['roll']) === 1 && $one['roll'][0]['employee_code'] === 'N001', '  the employee search narrows the roll too');
ok(R::attendance(['from' => '2026-10-01', 'to' => '2026-10-31', 'roll' => '1'], [])['roll'] === [], '  a HOD with no departments gets nobody');
$fin = file_get_contents($B . 'includes/att/FinanceService.php');
ok(str_contains($fin, "AND si.source = 'assigned'") && !str_contains($fin, 'open_days'), 'pay is unchanged: unpaid leave still counts assigned shift days only');

echo "2. In a browser\n";
$port = 8743;
$srv = proc_open(sprintf('exec php -S 127.0.0.1:%d -t %s', $port, escapeshellarg(rtrim($B, '/'))), [1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes);
register_shutdown_function(static function () use ($srv) { if (is_resource($srv)) { proc_terminate($srv, 9); proc_close($srv); } });
for ($i = 0; $i < 60; $i++) { $cc = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2); if ($cc) { fclose($cc); break; } usleep(200000); }
$work = __DIR__ . '/.zattregnoscan';
@mkdir($work, 0777, true);
file_put_contents($work . '/run.js', <<<'JS'
const { chromium } = require('playwright');
const BASE = process.argv[2]; const SHOTS = process.argv[3] || '';
const out = [];
const check = (name, pass, extra) => out.push({ name, pass: !!pass, extra: extra === undefined ? '' : String(extra) });
const loaded = (p) => p.waitForFunction(() => !/^Loading…$/.test(document.getElementById('attr-body').textContent.trim()), null, { timeout: 30000 });
(async () => {
  const browser = await chromium.launch();
  try {
    const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 }, deviceScaleFactor: SHOTS ? 2 : 1 });
    const p = await ctx.newPage();
    const errs = []; p.on('pageerror', e => errs.push(e.message));
    await p.goto(BASE + '/att/manifest.webmanifest');
    await p.evaluate(async () => fetch('../api/v1/index.php?route=%2Fauth%2Flogin', { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ email: 'admin@zas.test', password: 'CorrectHorse9' }) }));
    await p.goto(BASE + '/att_reports.php#reg'); await loaded(p);
    await p.fill('#r-month', '2026-10'); await p.click('#r-show');
    await p.waitForSelector('#reg-box table.reg');
    const cells = async (name) => (await p.locator('#reg-box tbody tr', { hasText: name }).locator('td.d').allTextContents());
    const at = (c, days) => days.map(d => c[d - 1]).join('');
    const R = await cells('Rostered Absent'), N = await cells('No Roster'), J = await cells('Joined Late'), O = await cells('Own Off Sat');
    check('Rostered Absent: the assigned day not come (6th) is A, as before', R[5] === 'A', R.join(''));
    check('No Roster: the 8th and 15th, not come, are now A', at(N, [8, 15]) === 'AA', N.join(''));
    check('  Fridays say چھٹی (weekly off), in Urdu', [2, 9, 16, 23, 30].every(d => N[d - 1] === 'چھٹی'), N.join(''));
    const wo = p.locator('#reg-box tbody tr', { hasText: 'No Roster' }).locator('td.wo').first();
    const box = await wo.evaluate(td => { const th = document.querySelector('#reg-box thead th.d'); const kp = td.parentNode.querySelector('td.kP');
      return { w: td.offsetWidth, thw: th.offsetWidth, h: td.offsetHeight, kh: kp.offsetHeight, over: td.scrollWidth - td.clientWidth, lang: td.lang, font: getComputedStyle(td).fontFamily }; });
    check('  the word fits the box: same width as the day column, the row no taller, nothing spills', box.w === box.thw && box.h === box.kh && box.over <= 0, JSON.stringify(box));
    check('  written in a real Urdu font (Noto Nastaliq Urdu), marked as Urdu', /Nastaliq/.test(box.font) && box.lang === 'ur', box.font);
    check('  the 25th, when nobody in the factory came, stays "·"', N[24] === '·', N.join(''));
    check('  every other day is P', N.filter(c => c === 'P').length === 31 - 5 - 1 - 2, N.join(''));        // 5 Fridays, the 25th, 2 missed
    check('Joined Late: "·" before their first day (20th), A on the 22nd', J.slice(0, 19).every(c => c === '·') && J[19] === 'P' && J[21] === 'A', J.join(''));
    check('Own Off Sat: their own Saturdays stay "·" (چھٹی is for Friday only), and they have no A', at(O, [3, 10, 17, 24, 31]) === '·····' && N[2] !== 'A' && !O.includes('A'), O.join(''));
    check('  and on the Fridays the factory was off, they get چھٹی too', [2, 9, 16, 23, 30].every(d => O[d - 1] === 'چھٹی'), O.join(''));
    check('the hover on an added A says so', /did not come · no scan this day/.test(await p.locator('#reg-box tbody tr', { hasText: 'No Roster' }).locator('td.d').nth(7).getAttribute('title')));
    check('Left Mid is hidden while "who left" is off', (await p.locator('#reg-box tbody tr', { hasText: 'Left Mid' }).count()) === 0);
    await p.check('#with-left');
    const L = await cells('Left Mid');
    check('  ticked: present to the 10th, nothing after (no A after leaving)', L.slice(10).every(c => c === '·') && L[0] === 'P', L.join(''));
    await p.uncheck('#with-left');
    check('the Absent column adds them up: No Roster 2', /\b2\b/.test((await p.locator('#reg-box tbody tr', { hasText: 'No Roster' }).locator('td.tot').nth(2).textContent())));
    check('the legend: چھٹی Friday off, "·" other off / closed / not joined', /چھٹی\s*Friday off/.test(await p.textContent('.reglegend')) && /other off \/ closed \/ not joined/.test(await p.textContent('.reglegend')));
    check('Joined Late: a Friday before their first day is "·", not چھٹی', J[8] === '·' && J[22] === 'چھٹی', J.join(''));
    if (SHOTS) await p.screenshot({ path: SHOTS + '/register-noscan.png', fullPage: true });
    check('no script error', errs.length === 0, errs.join(' | '));
  } catch (e) { check('the browser run completed', false, e && e.message); }
  finally { await browser.close(); }
  console.log('RESULT' + JSON.stringify(out));
})();
JS);
$raw = (string) shell_exec('cd ' . escapeshellarg($work) . ' && timeout 180 node run.js ' . escapeshellarg("http://127.0.0.1:$port") . ' ' . escapeshellarg((string) (getenv('REG_SHOTS') ?: '')) . ' 2>&1');
$results = [];
if (preg_match('/RESULT(\[.*\])\s*$/s', $raw, $m)) { $results = json_decode($m[1], true) ?: []; }
ok(count($results) >= 17, 'the browser run reported its checks (' . count($results) . ')' . (count($results) ? '' : "\n$raw"));
foreach ($results as $r) { ok($r['pass'], $r['name'] . ($r['pass'] ? '' : ' — ' . $r['extra'])); }

echo "\nREGISTER — A FOR EVERY DAY NOT COME: $P passed, $F failed\n";
exit($F === 0 ? 0 : 1);
