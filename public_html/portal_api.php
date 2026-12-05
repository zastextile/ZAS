<?php
/*
  PORTAL API — read-only JSON for the ZAS B2B website's SERVER (Cloudflare).
  ==========================================================================

  Not for browsers and not for people: there is no login. Every request is
  signed by the website's server with a shared secret (HMAC-SHA256), carries a
  timestamp (±300 s) and a one-time nonce, and may only read what staff have
  shared on portal_share.php. See README_CUSTOMER_PORTAL_API.md.

    portal_api.php?r=/party/142/invoices&page=1

  RULES THAT NEVER BEND
   - GET only, HTTPS only. Nothing is ever written except the call log and the
     used nonce.
   - Every record is checked twice: a share row ON for that customer, and the
     record still passing the rules in includes/portal.php (locked invoice, not
     a draft proforma, final + latest + customer document type).
   - "Not shared", "another customer's" and "does not exist" are the same 404.
   - Every field sent is chosen here by name. Costing, freight, PKR, bank,
     supplier, staff and audit data are never selected.
   - Portal names / prices (portal_item_overrides) replace the app's own in
     what is sent; the app's data is never changed.
*/

ini_set('session.use_cookies', '0');          // the website's server needs no session cookie
ini_set('display_errors', '0');
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/portal.php';

$PA_T0 = microtime(true);
$PA_KEY = null;
$PA_PARTY = null;
$PA_ROUTE = '';

function pa_log(int $code): void {
    global $PA_T0, $PA_KEY, $PA_PARTY, $PA_ROUTE;
    try {
        db()->prepare("INSERT INTO portal_api_log (key_id, method, route, party_id, status_code, ms, ip, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, " . portal_sqlnow() . ")")
            ->execute([$PA_KEY, substr((string)($_SERVER['REQUEST_METHOD'] ?? ''), 0, 10), mb_substr($PA_ROUTE, 0, 190), $PA_PARTY, $code,
                       (int)round((microtime(true) - $PA_T0) * 1000), substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45)]);
    } catch (Throwable $e) {}
}

function pa_headers(): void {
    /* NO CACHE MAY EVER KEEP AN ANSWER (5 Dec 2026: the website got an empty invoice list
       while the page showed two invoices shared). A cache in front of the app — Varnish on
       Cloudways, or one on the website's side — keys on the address only; the key, nonce and
       signature travel in headers, so a stored answer would be served again stale, and
       without any signature check. Every way of saying "do not store" is sent, and Vary on
       the one-time nonce makes each request a different object even to a cache that ignores
       the rest. */
    header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
    header('Surrogate-Control: no-store');
    header('Vary: X-ZAS-Key, X-ZAS-Nonce, X-ZAS-Signature');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
}

function pa_send(int $code, array $body): void {
    pa_log($code);
    http_response_code($code);
    pa_headers();
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function pa_fail(int $code, string $err, string $msg): void { pa_send($code, ['ok' => false, 'error' => $err, 'message' => $msg]); }
function pa_404(): void { pa_fail(404, 'not_found', 'Not found.'); }
function pa_ok($data, ?array $paging = null): void {
    $b = ['ok' => true, 'data' => $data];
    if ($paging) $b += $paging;
    $b['generated_at'] = date('c');
    pa_send(200, $b);
}

/* ------------------------------------------------------------ the gate */

portal_ensure_schema();
$PA_ROUTE = '/' . trim((string)($_GET['r'] ?? ''), '/');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') { header('Allow: GET'); pa_fail(405, 'method_not_allowed', 'GET only.'); }

$https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
      || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
      || getenv('ZAS_PORTAL_ALLOW_HTTP') === '1';          // the CLI test only; never set on the server
if (!$https) pa_fail(403, 'https_required', 'HTTPS only.');

$keyId = (string)($_SERVER['HTTP_X_ZAS_KEY'] ?? '');
$ts    = (string)($_SERVER['HTTP_X_ZAS_TIMESTAMP'] ?? '');
$nonce = strtolower((string)($_SERVER['HTTP_X_ZAS_NONCE'] ?? ''));
$sig   = strtolower((string)($_SERVER['HTTP_X_ZAS_SIGNATURE'] ?? ''));
$keys  = portal_api_keys();
if ($keyId === '' || !isset($keys[$keyId]) || !$keys[$keyId]['enabled']) pa_fail(403, 'forbidden', 'Unknown or disabled key.');
$PA_KEY = $keyId;
if (!ctype_digit($ts) || abs(time() - (int)$ts) > 300) pa_fail(401, 'expired', 'Timestamp outside the allowed window.');
if (!preg_match('/^[0-9a-f]{32}$/', $nonce)) pa_fail(401, 'bad_nonce', 'Nonce must be 32 hex characters.');
$body = (string)file_get_contents('php://input');
$toSign = 'GET' . "\n" . (string)($_SERVER['REQUEST_URI'] ?? '') . "\n" . $ts . "\n" . $nonce . "\n" . hash('sha256', $body);
if (!preg_match('/^[0-9a-f]{64}$/', $sig) || !hash_equals(hash_hmac('sha256', $toSign, $keys[$keyId]['secret']), $sig))
    pa_fail(401, 'bad_signature', 'Signature does not match.');
try {
    db()->prepare("INSERT INTO portal_api_nonces (key_id, nonce, created_at) VALUES (?, ?, " . portal_sqlnow() . ")")->execute([$keyId, $nonce]);
} catch (Throwable $e) {
    pa_fail(401, 'replay', 'This nonce was already used.');
}
$st = db()->prepare("SELECT COUNT(*) FROM portal_api_log WHERE key_id = ? AND created_at >= ?");
$st->execute([$keyId, date('Y-m-d H:i:s', time() - 60)]);
if ((int)$st->fetchColumn() >= 120) pa_fail(429, 'rate_limited', 'Too many requests — at most 120 a minute.');
if (random_int(1, 50) === 1) { try { db()->prepare("DELETE FROM portal_api_nonces WHERE created_at < ?")->execute([date('Y-m-d H:i:s', time() - 3600)]); } catch (Throwable $e) {} }
if (random_int(1, 500) === 1) { try { db()->prepare("DELETE FROM portal_api_log WHERE created_at < ?")->execute([date('Y-m-d H:i:s', time() - 90 * 86400)]); } catch (Throwable $e) {} }

/* -------------------------------------------------------------- helpers */

function pa_page(): array {
    $page = max(1, (int)($_GET['page'] ?? 1));
    $per  = min(50, max(1, (int)($_GET['per_page'] ?? 25)));
    return [$page, $per];
}
function pa_slice(array $rows, int $page, int $per): array {
    return [array_slice($rows, ($page - 1) * $per, $per), ['page' => $page, 'per_page' => $per, 'total' => count($rows)]];
}
function pa_num($v, int $dec = 2): ?float { return $v === null || $v === '' ? null : round((float)$v, $dec); }
function pa_date($v): ?string { return $v ? substr((string)$v, 0, 10) : null; }
function pa_dt($v): ?string { if (!$v) return null; $t = strtotime((string)$v); return $t ? date('c', $t) : null; }
/* MySQL's own clock may differ from PHP's (the server can run on UTC). The
   portal's tables use PHP's clock; an app column written by MySQL itself
   (shipments.updated_at) is compared through this offset. */
function pa_db_shift(): int {
    static $d = null;
    if ($d === null) {
        try { $d = (int)db()->query("SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW())")->fetchColumn() - (int)date('Z'); } catch (Throwable $e) { $d = 0; }
    }
    return $d;                       // seconds to add to a PHP-local time to get MySQL's
}
function pa_since(): ?string {
    $s = trim((string)($_GET['since'] ?? ''));
    if ($s === '') return null;
    $t = strtotime($s);
    if (!$t) pa_fail(400, 'bad_request', 'since must be an ISO-8601 date-time.');
    return date('Y-m-d H:i:s', $t);
}

/** The customer of a /party/{id} route, or of ?party= on the record routes. */
function pa_party(int $id): array {
    global $PA_PARTY;
    $p = $id > 0 ? portal_party($id) : null;
    if (!$p) pa_404();
    $PA_PARTY = (int)$p['id'];
    return $p;
}
function pa_query_party(): array {
    $id = (int)($_GET['party'] ?? 0);
    if ($id <= 0) pa_fail(400, 'bad_request', 'party is required.');
    return pa_party($id);
}

function pa_items(int $shipmentId): array {
    $st = db()->prepare("SELECT * FROM shipment_items WHERE shipment_id = ? ORDER BY line_no, id");
    $st->execute([$shipmentId]);
    return portal_apply_items('invoice', $shipmentId, $st->fetchAll(PDO::FETCH_ASSOC));
}
function pa_charges(int $shipmentId): array {
    $st = db()->prepare("SELECT charge_name, amount FROM shipment_charges WHERE shipment_id = ? ORDER BY id");
    $st->execute([$shipmentId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
/** The invoice total as the portal shows it (portal prices included). */
function pa_invoice_total(int $shipmentId): float {
    $t = 0.0;
    foreach (pa_items($shipmentId) as $i) $t += (float)$i['amount'];
    foreach (pa_charges($shipmentId) as $c) $t += (float)$c['amount'];
    return round($t, 2);
}
function pa_shipments(array $ids): array {
    if (!$ids) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = db()->prepare("SELECT * FROM shipments WHERE id IN ($in) AND status = 'approved_locked' ORDER BY invoice_date DESC, id DESC");
    $st->execute(array_values($ids));
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function pa_logistics(int $shipmentId): ?array {
    try {
        $st = db()->prepare("SELECT vessel_name, voyage_no, etd_pakistan, eta_destination, actual_arrival_date, bl_no, bl_date, last_event, last_location, tracking_updated_at
                               FROM shipment_logistics WHERE shipment_id = ?");
        $st->execute([$shipmentId]);
        $l = $st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { $l = null; }
    if (!$l) return null;
    return ['vessel_name' => $l['vessel_name'], 'voyage_no' => $l['voyage_no'], 'etd' => pa_date($l['etd_pakistan']), 'eta' => pa_date($l['eta_destination']),
            'actual_arrival_date' => pa_date($l['actual_arrival_date']), 'bl_no' => $l['bl_no'], 'bl_date' => pa_date($l['bl_date']),
            'last_event' => $l['last_event'], 'last_location' => $l['last_location'], 'tracking_updated_at' => pa_dt($l['tracking_updated_at'])];
}
function pa_events(string $type, int $id): array {
    $st = db()->prepare("SELECT event_at, status, location, note FROM portal_track_events WHERE subject_type = ? AND subject_id = ? AND visible = 1 ORDER BY event_at DESC, id DESC LIMIT 100");
    $st->execute([$type, $id]);
    return array_map(fn($e) => ['event_at' => pa_dt($e['event_at']), 'status' => $e['status'], 'location' => $e['location'], 'note' => $e['note']], $st->fetchAll(PDO::FETCH_ASSOC));
}
function pa_containers(int $shipmentId, bool $withEvents): array {
    try {
        $st = db()->prepare("SELECT c.id, c.container_no, c.seal_no, c.cartons, m.label AS size_type
                               FROM shipment_containers c LEFT JOIN exp_masters m ON m.id = c.container_type_id
                              WHERE c.shipment_id = ? ORDER BY c.id");
        $st->execute([$shipmentId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
    $out = [];
    foreach ($rows as $c) {
        $x = ['id' => (int)$c['id'], 'container_no' => $c['container_no'], 'size_type' => $c['size_type'], 'seal_no' => $c['seal_no'], 'cartons' => pa_num($c['cartons'], 0)];
        if ($withEvents) $x['events'] = pa_events('container', (int)$c['id']);
        $out[] = $x;
    }
    return $out;
}

/** product_id => product_code (Product Master), for the ids given; empty if the master is not there. */
function pa_product_codes(array $ids): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) return [];
    try {
        $st = db()->prepare("SELECT id, product_code FROM products WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
        $st->execute($ids);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['id']] = ($r['product_code'] ?? '') !== '' ? (string)$r['product_code'] : null;
        return $out;
    } catch (Throwable $e) { return []; }
}

function pa_invoice_head(array $s, array $share): array {
    $rates = (int)$share['show_rates'] === 1;
    $qty = 0.0;
    foreach (pa_items((int)$s['id']) as $i) $qty += (float)$i['qty'];      // portal quantities included
    return ['id' => (int)$s['id'], 'invoice_no' => $s['invoice_no'], 'invoice_date' => pa_date($s['invoice_date']), 'po_no' => $s['po_no'],
            'currency' => $s['currency'], 'total' => $rates ? pa_invoice_total((int)$s['id']) : null, 'total_qty' => round($qty, 3),
            'cartons' => pa_num($s['total_packages'], 0), 'logistics_status' => $s['logistics_status'] ?? null, 'show_rates' => $rates];
}

function pa_packing_lines(int $shipmentId): array {
    $st = db()->prepare("SELECT * FROM packing_items WHERE shipment_id = ? ORDER BY line_no, id");
    $st->execute([$shipmentId]);
    $rows = portal_apply_items('packing', $shipmentId, $st->fetchAll(PDO::FETCH_ASSOC));
    /* the product code comes from the invoice line the packing row belongs to */
    $pidOf = [];
    $ii = db()->prepare("SELECT id, product_id FROM shipment_items WHERE shipment_id = ?");
    $ii->execute([$shipmentId]);
    foreach ($ii->fetchAll(PDO::FETCH_ASSOC) as $r) $pidOf[(int)$r['id']] = (int)($r['product_id'] ?? 0);
    $codes = pa_product_codes(array_values($pidOf));
    $lines = []; $t = ['cartons' => 0, 'qty' => 0.0, 'net_kg' => 0.0, 'gross_kg' => 0.0];
    foreach ($rows as $p) {
        $iid = (int)($p['invoice_item_id'] ?? 0);
        $lines[] = ['line_id' => (int)$p['id'], 'invoice_line_id' => $iid ?: null, 'packing_group_id' => !empty($p['packing_group_id']) ? (int)$p['packing_group_id'] : null,
                    'product_code' => $codes[$pidOf[$iid] ?? 0] ?? null,
                    'carton_from' => (int)$p['carton_from'], 'carton_to' => (int)$p['carton_to'], 'packages' => (int)($p['packages'] ?? 0),
                    'unit' => $p['pack_unit_title'] ?? 'Carton', 'product' => $p['product_name'], 'description' => $p['des_col'],
                    'option' => $p['optional_value'] !== '' ? $p['optional_value'] : null,
                    'pcs_per_carton' => pa_num($p['qty_per_carton'], 3), 'qty' => pa_num($p['total_qty'], 3),
                    'net_kg' => pa_num($p['net_weight'], 3), 'gross_kg' => pa_num($p['gross_weight'], 3)];
        $t['cartons'] += (int)($p['packages'] ?? 0); $t['qty'] += (float)$p['total_qty'];
        $t['net_kg'] += (float)$p['net_weight']; $t['gross_kg'] += (float)$p['gross_weight'];
    }
    return [$lines, ['cartons' => $t['cartons'], 'qty' => round($t['qty'], 3), 'net_kg' => round($t['net_kg'], 3), 'gross_kg' => round($t['gross_kg'], 3)]];
}

/**
 * PRODUCTION PROGRESS, PER PROFORMA LINE AND FOR THE WHOLE PI — in pieces of the
 * ordered product (a duvet set counts once, not once per part).
 *
 * From the Daily Production records, the same figures as Production Reports ›
 * Finished products (zpr_finished): for each stage, how many whole products
 * have been through it = the fewest any of the product's parts allows.
 *   cut       the first stage
 *   stitched  the stage named Stitching / Singer / Sewing, else the last stage
 *             before any packing stage (null when there is only one stage)
 *   packed    a stage named Packing (null when there is none)
 *   ready     complete products (sets made, for a set)
 *   dispatched per line: null — invoice lines carry no link back to a PI line
 * Lines the production system does not follow get progress = null.
 *
 * Whole PI: ordered = the PI's quantity; cut / stitched / packed / ready = the
 * sum over its lines (null when no line tracks that stage); dispatched = the
 * quantity on the locked invoice made from this PI (0 if none yet; null when
 * that invoice was made from several PIs together and cannot be split).
 */
function pa_progress(array $proformaIds): array {
    $out = [];
    if (!$proformaIds) return $out;
    $want = array_flip($proformaIds);
    $lines = [];
    try {
        require_once __DIR__ . '/includes/zprod.php';
        require_once __DIR__ . '/includes/zp_report.php';
        foreach (zpr_finished() as $f) {
            if (!isset($want[(int)$f['f']])) continue;
            $ord = (float)$f['ord'];
            $by = [];                                            // stage name => whole products through it
            foreach ($f['parts'] as [$pn, $per, $st, $good])
                foreach ($st as [$name, $need, $thr]) {
                    $perS = ($ord > 0 && $need > 0) ? $need / $ord : 1.0;
                    $g = $perS > 0 ? floor($thr / $perS + 0.0001) : 0;
                    $by[$name] = isset($by[$name]) ? min($by[$name], $g) : $g;
                }
            $names = array_map(fn($x) => (string)$x[0], $f['stages']);
            if (!$names) continue;                               // no production steps for this product: progress stays null
            $pick = function (callable $test) use ($names) { foreach ($names as $n) if ($test($n)) return $n; return null; };
            $packN = $pick(fn($n) => (bool)preg_match('/pack/i', $n));
            $stitchN = $pick(fn($n) => (bool)preg_match('/stitch|singer|sew/i', $n));
            if ($stitchN === null) { $rest = array_values(array_filter($names, fn($n) => $n !== $packN)); $stitchN = count($rest) > 1 ? end($rest) : null; }
            $cap = fn($v) => $v === null ? null : round(min((float)$v, $ord), 2);
            $lines[(int)$f['item']] = [
                'cut' => $names ? $cap($by[$names[0]] ?? 0) : null,
                'stitched' => $stitchN !== null ? $cap($by[$stitchN] ?? 0) : null,
                'packed' => $packN !== null ? $cap($by[$packN] ?? 0) : null,
                'ready' => $cap((float)$f['done']),
                'dispatched' => null,
            ];
        }
    } catch (Throwable $e) { $lines = []; }

    foreach ($proformaIds as $pid) {
        $st = db()->prepare("SELECT id, qty FROM proforma_items WHERE proforma_id = ?");
        $st->execute([$pid]);
        $items = $st->fetchAll(PDO::FETCH_ASSOC);
        $pi = ['ordered' => round(array_sum(array_map(fn($r) => (float)$r['qty'], $items)), 2), 'cut' => null, 'stitched' => null, 'packed' => null, 'ready' => null, 'dispatched' => 0.0];
        foreach ($items as $r)
            foreach (['cut', 'stitched', 'packed', 'ready'] as $k) {
                $v = $lines[(int)$r['id']][$k] ?? null;
                if ($v !== null) $pi[$k] = round(($pi[$k] ?? 0) + $v, 2);
            }
        /* dispatched: the locked invoice this PI was converted into */
        try {
            $sid = (int)(db()->query("SELECT COALESCE(converted_shipment_id, 0) FROM proforma_invoices WHERE id = " . (int)$pid)->fetchColumn());
            if ($sid > 0) {
                $locked = (string)db()->query("SELECT status FROM shipments WHERE id = $sid")->fetchColumn() === 'approved_locked';
                $shared = (int)db()->query("SELECT COUNT(*) FROM proforma_invoices WHERE converted_shipment_id = $sid")->fetchColumn();
                if ($locked) $pi['dispatched'] = $shared > 1 ? null : round((float)db()->query("SELECT COALESCE(SUM(qty), 0) FROM shipment_items WHERE shipment_id = $sid")->fetchColumn(), 2);
            }
        } catch (Throwable $e) { $pi['dispatched'] = null; }      // an install without the link: not tracked
        $out[(int)$pid] = ['pi' => $pi, 'lines' => $lines];
    }
    return $out;
}

/* --------------------------------------------------------------- routes */

$parts = array_values(array_filter(explode('/', $PA_ROUTE), 'strlen'));
$n = count($parts);
try {
    /* /health */
    if ($PA_ROUTE === '/health') pa_ok(['ok' => true, 'version' => PORTAL_API_VERSION, 'time' => date('c')]);

    /* /parties?q= — customers the website admin can link to */
    if ($PA_ROUTE === '/parties') {
        [$page, $per] = pa_page();
        $q = trim((string)($_GET['q'] ?? ''));
        $sql = "SELECT id, code, name, country, city, email FROM inv_parties WHERE is_active = 1 AND party_type IN ('customer','both')";
        $p = [];
        if ($q !== '') { $sql .= " AND (name LIKE ? OR code LIKE ?)"; $like = '%' . addcslashes($q, '\\%_') . '%'; $p = [$like, $like]; }
        $st = db()->prepare($sql . " ORDER BY name LIMIT 2000");
        $st->execute($p);
        $rows = array_map(fn($r) => ['id' => (int)$r['id'], 'code' => $r['code'], 'name' => $r['name'], 'country' => $r['country'] ?? null, 'city' => $r['city'], 'email' => $r['email'] ?? null],
                          $st->fetchAll(PDO::FETCH_ASSOC));
        [$slice, $pg] = pa_slice($rows, $page, $per);
        pa_ok($slice, $pg);
    }

    /* /party/{id}[/...] */
    if ($n >= 2 && $parts[0] === 'party' && ctype_digit($parts[1])) {
        $party = pa_party((int)$parts[1]);
        $P = (int)$party['id'];
        $what = $parts[2] ?? '';
        if ($n > 3) pa_404();

        if ($what === '') {
            $count = function (string $type) use ($P): int { $c = 0; foreach (portal_shared_ids($type, $P) as $id) if (portal_entity_row($type, $id)) $c++; return $c; };
            $pc = db()->prepare("SELECT COUNT(*) FROM portal_parcels WHERE party_id = ? AND is_shared = 1");
            $pc->execute([$P]);
            pa_ok(['id' => $P, 'code' => $party['code'], 'name' => $party['name'], 'country' => $party['country'] ?? null, 'currency' => $party['currency'] ?? null,
                   'payment_terms' => $party['payment_terms'] ?? null, 'incoterm' => $party['incoterm'] ?? null, 'destination_port' => $party['destination_port'] ?? null,
                   'contact_person' => $party['contact_person'] ?? null, 'email' => $party['email'] ?? null,
                   'counts' => ['proformas' => $count('proforma'), 'invoices' => $count('invoice'), 'documents' => $count('document'), 'parcels' => (int)$pc->fetchColumn()],
                   'statement_shared' => (bool)portal_shared_for('statement', $P, $P)]);
        }

        if ($what === 'invoices') {
            [$page, $per] = pa_page();
            $rows = pa_shipments(portal_shared_ids('invoice', $P));
            [$slice, $pg] = pa_slice($rows, $page, $per);
            $out = [];
            foreach ($slice as $s) {
                $share = portal_shared_for('invoice', (int)$s['id'], $P);
                if (!$share) continue;
                $trk = (bool)portal_shared_for('tracking', (int)$s['id'], $P);
                $x = pa_invoice_head($s, $share) + ['packing_shared' => (bool)portal_shared_for('packing', (int)$s['id'], $P), 'tracking_shared' => $trk,
                                                      'pi_nos' => null, 'etd' => null, 'eta' => null, 'arrived_on' => null, 'vessel_name' => null];
                /* shipment facts for the list ("on the way / arrived"), only when its tracking is shared */
                if ($trk) {
                    try {
                        $pn = db()->prepare("SELECT pi_no FROM proforma_invoices WHERE converted_shipment_id = ? ORDER BY pi_no");
                        $pn->execute([(int)$s['id']]);
                        $x['pi_nos'] = array_map('strval', $pn->fetchAll(PDO::FETCH_COLUMN));
                    } catch (Throwable $e) { $x['pi_nos'] = []; }
                    $lg = pa_logistics((int)$s['id']);
                    $x['etd'] = $lg['etd'] ?? null; $x['eta'] = $lg['eta'] ?? null; $x['arrived_on'] = $lg['actual_arrival_date'] ?? null; $x['vessel_name'] = $lg['vessel_name'] ?? null;
                }
                $out[] = $x;
            }
            pa_ok($out, $pg);
        }

        if ($what === 'packing') {
            [$page, $per] = pa_page();
            $rows = pa_shipments(portal_shared_ids('packing', $P));
            [$slice, $pg] = pa_slice($rows, $page, $per);
            $out = [];
            foreach ($slice as $s) {
                [, $tot] = pa_packing_lines((int)$s['id']);
                $out[] = ['invoice_id' => (int)$s['id'], 'invoice_no' => $s['invoice_no'], 'invoice_date' => pa_date($s['invoice_date'])] + $tot;
            }
            pa_ok($out, $pg);
        }

        if ($what === 'proformas') {
            [$page, $per] = pa_page();
            $ids = portal_shared_ids('proforma', $P);
            $rows = [];
            foreach ($ids as $id) { $pf = portal_entity_row('proforma', $id); if ($pf) $rows[] = $pf; }
            usort($rows, fn($a, $b) => strcmp((string)$b['pi_date'], (string)$a['pi_date']) ?: ((int)$b['id'] <=> (int)$a['id']));
            [$slice, $pg] = pa_slice($rows, $page, $per);
            $prog = pa_progress(array_map(fn($r) => (int)$r['id'], $slice));
            $out = [];
            foreach ($slice as $pf) {
                $share = portal_share_row('proforma', (int)$pf['id']);
                $rates = (int)$share['show_rates'] === 1;
                $st = db()->prepare("SELECT * FROM proforma_items WHERE proforma_id = ? ORDER BY sort_order, id");
                $st->execute([(int)$pf['id']]);
                $items = portal_apply_items('proforma', (int)$pf['id'], $st->fetchAll(PDO::FETCH_ASSOC));
                $codes = pa_product_codes(array_column($items, 'product_id'));
                $total = 0.0; $lines = [];
                foreach ($items as $it) {
                    $total += (float)$it['amount'];
                    $lines[] = ['line_id' => (int)$it['id'], 'product_code' => $codes[(int)($it['product_id'] ?? 0)] ?? null, 'description' => trim($it['product_name'] . (trim((string)$it['description']) !== '' ? ' — ' . $it['description'] : '') . (trim((string)$it['size']) !== '' ? ' (' . $it['size'] . ')' : '')),
                                'product' => $it['product_name'], 'size' => trim((string)$it['size']) !== '' ? $it['size'] : null,
                                'qty' => pa_num($it['qty'], 3), 'unit' => $it['unit'], 'rate' => $rates ? pa_num($it['unit_price'], 4) : null, 'amount' => $rates ? pa_num($it['amount']) : null,
                                'progress' => $prog[(int)$pf['id']]['lines'][(int)$it['id']] ?? null];
                }
                /* the buyer's PO: the app keeps none on a proforma today, so it is null unless such a column appears */
                $po = $pf['po_no'] ?? ($pf['buyer_po'] ?? ($pf['customer_po'] ?? null));
                /* one picture for the customer: progress follows the quantities the portal shows (a portal qty
                   is the same or less than the real one), so no stage ever reads more than the line */
                $piProg = $prog[(int)$pf['id']]['pi'] ?? null;
                if ($piProg !== null) {
                    $piProg['ordered'] = round(array_sum(array_map(fn($l) => (float)$l['qty'], $lines)), 2);
                    foreach (['cut', 'stitched', 'packed', 'ready'] as $k) $piProg[$k] = null;
                    foreach ($lines as &$ln) {
                        if (!is_array($ln['progress'])) continue;
                        foreach (['cut', 'stitched', 'packed', 'ready'] as $k) {
                            if ($ln['progress'][$k] === null) continue;
                            $ln['progress'][$k] = round(min((float)$ln['progress'][$k], (float)$ln['qty']), 2);
                            $piProg[$k] = round(($piProg[$k] ?? 0) + $ln['progress'][$k], 2);
                        }
                    }
                    unset($ln);
                }
                $out[] = ['id' => (int)$pf['id'], 'pi_no' => $pf['pi_no'], 'date' => pa_date($pf['pi_date']), 'currency' => $pf['currency'],
                          'total' => $rates ? round($total, 2) : null, 'status' => $pf['status'], 'production_status' => $pf['production_status'] ?? null,
                          'po_no' => ($po !== null && trim((string)$po) !== '') ? (string)$po : null,
                          'show_rates' => $rates, 'items' => $lines, 'progress' => $piProg];
            }
            pa_ok($out, $pg);
        }

        if ($what === 'documents') {
            [$page, $per] = pa_page();
            $rows = [];
            foreach (portal_shared_ids('document', $P) as $id) {
                $d = portal_entity_row('document', $id);
                if (!$d) continue;
                $sh = portal_share_row('document', $id);
                $rows[] = ['id' => (int)$d['id'], 'invoice_no' => $d['invoice_no'], 'doc_type' => $d['type_label'], 'version' => (int)$d['version'],
                           'stage' => $d['stage'], 'uploaded_at' => pa_dt($d['uploaded_at']), 'shared_at' => pa_dt($sh['shared_at'] ?? null),
                           'file_name' => $d['original_name'], 'size_bytes' => $d['file_size'] !== null ? (int)$d['file_size'] : null, 'mime' => $d['mime_type']];
            }
            [$slice, $pg] = pa_slice($rows, $page, $per);
            pa_ok($slice, $pg);
        }

        if ($what === 'tracking') {
            $since = pa_since();
            $containers = [];
            foreach (pa_shipments(portal_shared_ids('tracking', $P)) as $s) {
                $log = pa_logistics((int)$s['id']);
                foreach (pa_containers((int)$s['id'], true) as $c) {
                    $last = $c['events'][0] ?? null;
                    $upd = max((string)($last['event_at'] ?? ''), (string)($log['tracking_updated_at'] ?? ''));
                    if ($since && ($upd === '' || strtotime($upd) < strtotime($since))) continue;
                    $containers[] = ['invoice_id' => (int)$s['id'], 'invoice_no' => $s['invoice_no'], 'container_no' => $c['container_no'], 'size_type' => $c['size_type'],
                                     'status' => $last['status'] ?? ($s['logistics_status'] ?? null), 'last_event' => $log['last_event'] ?? null,
                                     'last_location' => $last['location'] ?? ($log['last_location'] ?? null), 'eta' => $log['eta'] ?? null,
                                     'vessel_name' => $log['vessel_name'] ?? null, 'updated_at' => $upd !== '' ? $upd : null, 'events' => $c['events']];
                }
            }
            $st = db()->prepare("SELECT * FROM portal_parcels WHERE party_id = ? AND is_shared = 1" . ($since ? " AND COALESCE(updated_at, created_at) >= ?" : '') . " ORDER BY id DESC LIMIT 200");
            $st->execute($since ? [$P, $since] : [$P]);
            $parcels = array_map(fn($p) => pa_parcel_out($p, true), $st->fetchAll(PDO::FETCH_ASSOC));
            pa_ok(['containers' => $containers, 'parcels' => $parcels]);
        }

        if ($what === 'statement') {
            if (!portal_shared_for('statement', $P, $P)) pa_404();
            $ids = portal_statement_invoice_ids($P);      // linked to the customer, or older ones shared with them
            $lines = [];
            foreach (pa_shipments($ids) as $s) {
                $lines[] = ['date' => pa_date($s['invoice_date']), 'type' => 'invoice', 'invoice_no' => $s['invoice_no'], 'reference' => $s['invoice_no'],
                            'currency' => strtoupper((string)($s['currency'] ?: 'USD')), 'debit' => round((float)$s['total_amount'], 2), 'credit' => 0.0];
            }
            if ($ids) {
                $in = implode(',', array_fill(0, count($ids), '?'));
                try {
                    $st = db()->prepare("SELECT p.paid_on, p.reference, p.amount, p.currency, s.currency AS inv_currency, s.invoice_no
                                           FROM shipment_payments p JOIN shipments s ON s.id = p.shipment_id
                                          WHERE p.shipment_id IN ($in) AND p.is_void = 0 AND s.status = 'approved_locked'");
                    $st->execute($ids);
                    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p)
                        $lines[] = ['date' => pa_date($p['paid_on']), 'type' => 'payment', 'invoice_no' => $p['invoice_no'], 'reference' => $p['reference'],
                                    'currency' => strtoupper((string)($p['currency'] ?: $p['inv_currency'] ?: 'USD')), 'debit' => 0.0, 'credit' => round((float)$p['amount'], 2)];
                } catch (Throwable $e) {}
            }
            usort($lines, fn($a, $b) => strcmp((string)$a['date'], (string)$b['date']) ?: strcmp($a['type'], $b['type']));
            $byCur = [];
            foreach ($lines as $l) {
                $c = &$byCur[$l['currency']];
                $c ??= ['lines' => [], 'debit_total' => 0.0, 'credit_total' => 0.0, 'balance' => 0.0];
                $c['balance'] = round($c['balance'] + $l['debit'] - $l['credit'], 2);
                $c['debit_total'] = round($c['debit_total'] + $l['debit'], 2);
                $c['credit_total'] = round($c['credit_total'] + $l['credit'], 2);
                $c['lines'][] = $l + ['balance' => $c['balance']];
                unset($c);
            }
            pa_ok(['party_id' => $P, 'currencies' => $byCur]);
        }

        if ($what === 'changes') {
            $since = pa_since();
            if (!$since) pa_fail(400, 'bad_request', 'since is required.');
            $out = [];
            $add = function (string $type, int $id, $at) use (&$out) { $k = "$type:$id"; $t = pa_dt($at); if (!isset($out[$k]) || $out[$k]['changed_at'] < $t) $out[$k] = ['type' => $type, 'id' => $id, 'changed_at' => $t]; };
            $st = db()->prepare("SELECT entity_type, entity_id, updated_at FROM portal_shares WHERE party_id = ? AND updated_at >= ?");
            $st->execute([$P, $since]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $add($r['entity_type'], (int)$r['entity_id'], $r['updated_at']);
            $inv = portal_shared_ids('invoice', $P);
            $trk = portal_shared_ids('tracking', $P);
            if ($inv) {
                $in = implode(',', array_fill(0, count($inv), '?'));
                try {
                    $st = db()->prepare("SELECT id, updated_at FROM shipments WHERE id IN ($in) AND updated_at >= ?");
                    $st->execute(array_merge($inv, [date('Y-m-d H:i:s', strtotime($since) + pa_db_shift())]));
                    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $add('invoice', (int)$r['id'], date('Y-m-d H:i:s', strtotime((string)$r['updated_at']) - pa_db_shift()));
                } catch (Throwable $e) { /* no updated_at on this install */ }
                $st = db()->prepare("SELECT parent_id, MAX(updated_at) u FROM portal_item_overrides WHERE entity_type = 'invoice' AND parent_id IN ($in) AND updated_at >= ? GROUP BY parent_id");
                $st->execute(array_merge($inv, [$since]));
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $add('invoice', (int)$r['parent_id'], $r['u']);
            }
            $pfs = portal_shared_ids('proforma', $P);
            if ($pfs) {
                $in = implode(',', array_fill(0, count($pfs), '?'));
                $st = db()->prepare("SELECT parent_id, MAX(updated_at) u FROM portal_item_overrides WHERE entity_type = 'proforma' AND parent_id IN ($in) AND updated_at >= ? GROUP BY parent_id");
                $st->execute(array_merge($pfs, [$since]));
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $add('proforma', (int)$r['parent_id'], $r['u']);
            }
            if ($trk) {
                $in = implode(',', array_fill(0, count($trk), '?'));
                $st = db()->prepare("SELECT shipment_id, MAX(created_at) u FROM portal_track_events WHERE subject_type = 'container' AND shipment_id IN ($in) AND created_at >= ? GROUP BY shipment_id");
                $st->execute(array_merge($trk, [$since]));
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $add('tracking', (int)$r['shipment_id'], $r['u']);
            }
            $st = db()->prepare("SELECT id, COALESCE(updated_at, created_at) u FROM portal_parcels WHERE party_id = ? AND is_shared = 1 AND COALESCE(updated_at, created_at) >= ?");
            $st->execute([$P, $since]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $add('parcel', (int)$r['id'], $r['u']);
            $st = db()->prepare("SELECT e.subject_id, MAX(e.created_at) u FROM portal_track_events e JOIN portal_parcels p ON p.id = e.subject_id
                                  WHERE e.subject_type = 'parcel' AND p.party_id = ? AND p.is_shared = 1 AND e.created_at >= ? GROUP BY e.subject_id");
            $st->execute([$P, $since]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $add('parcel', (int)$r['subject_id'], $r['u']);
            $rows = array_values($out);
            usort($rows, fn($a, $b) => strcmp((string)$b['changed_at'], (string)$a['changed_at']));
            pa_ok($rows);
        }
        pa_404();
    }

    /* /invoice/{id}?party= */
    if ($n === 2 && $parts[0] === 'invoice' && ctype_digit($parts[1])) {
        $P = (int)pa_query_party()['id'];
        $id = (int)$parts[1];
        $share = portal_shared_for('invoice', $id, $P);
        if (!$share) pa_404();
        $s = portal_shipment($id);
        $rates = (int)$share['show_rates'] === 1;
        $opt = (int)($s['optional_column_enabled'] ?? 0) === 1;
        $items = [];
        $rowsI = pa_items($id);
        $codes = pa_product_codes(array_column($rowsI, 'product_id'));
        foreach ($rowsI as $it)
            $items[] = ['line_id' => (int)$it['id'], 'line_no' => (int)$it['line_no'], 'product_code' => $codes[(int)($it['product_id'] ?? 0)] ?? null, 'product' => $it['product_name'], 'description' => $it['des_col'],
                        'option' => $opt && trim((string)$it['optional_value']) !== '' ? $it['optional_value'] : null,
                        'qty' => pa_num($it['qty'], 3), 'unit' => $it['unit'], 'rate' => $rates ? pa_num($it['rate'], 4) : null, 'amount' => $rates ? pa_num($it['amount']) : null];
        $tracking = (bool)portal_shared_for('tracking', $id, $P);
        pa_ok(pa_invoice_head($s, $share) + [
            'buyer_name' => $s['buyer_name'], 'buyer_country' => $s['buyer_country'], 'destination_port' => $s['destination_port'], 'payment_terms' => $s['payment_terms'],
            'option_title' => $opt ? ($s['optional_column_title'] ?: null) : null, 'items' => $items,
            'charges' => $rates ? array_map(fn($c) => ['name' => $c['charge_name'], 'amount' => pa_num($c['amount'])], pa_charges($id)) : null,
            'packing_shared' => (bool)portal_shared_for('packing', $id, $P), 'tracking_shared' => $tracking,
            'logistics' => $tracking ? pa_logistics($id) : null, 'containers' => $tracking ? pa_containers($id, false) : null]);
    }

    /* /packing/{invoice_id}?party= */
    if ($n === 2 && $parts[0] === 'packing' && ctype_digit($parts[1])) {
        $P = (int)pa_query_party()['id'];
        $id = (int)$parts[1];
        if (!portal_shared_for('packing', $id, $P)) pa_404();
        $s = portal_shipment($id);
        [$lines, $tot] = pa_packing_lines($id);
        pa_ok(['invoice_id' => $id, 'invoice_no' => $s['invoice_no'], 'invoice_date' => pa_date($s['invoice_date']), 'lines' => $lines, 'totals' => $tot]);
    }

    /* /document/{id}/file?party= — streamed, never a URL */
    if ($n === 3 && $parts[0] === 'document' && ctype_digit($parts[1]) && $parts[2] === 'file') {
        $P = (int)pa_query_party()['id'];
        $id = (int)$parts[1];
        if (!portal_shared_for('document', $id, $P)) pa_404();
        $d = portal_document($id);
        require_once __DIR__ . '/includes/storage.php';
        pa_log(200);
        pa_headers();
        exp_send_document($d);
        exit;
    }

    /* /parcel/{id}?party= */
    if ($n === 2 && $parts[0] === 'parcel' && ctype_digit($parts[1])) {
        $P = (int)pa_query_party()['id'];
        $st = db()->prepare("SELECT * FROM portal_parcels WHERE id = ? AND party_id = ? AND is_shared = 1");
        $st->execute([(int)$parts[1], $P]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        if (!$p) pa_404();
        pa_ok(pa_parcel_out($p, true));
    }

    /* /print/{invoice|packing|proforma}/{id}?party= — the app's own print page, after the share check */
    if ($n === 3 && $parts[0] === 'print' && in_array($parts[1], ['invoice', 'packing', 'proforma'], true) && ctype_digit($parts[2])) {
        $P = (int)pa_query_party()['id'];
        $kind = $parts[1]; $id = (int)$parts[2];
        $share = portal_shared_for($kind, $id, $P);
        if (!$share) pa_404();
        $file = ['invoice' => (int)$share['show_rates'] === 1 ? 'invoice_print.php' : 'invoice_print_norate.php',
                 'packing' => 'packing_print.php', 'proforma' => 'proforma_print.php'][$kind];
        if ($kind === 'proforma' && (int)$share['show_rates'] !== 1) pa_fail(409, 'rates_hidden', 'This proforma is shared without rates; there is no print without rates.');
        define('ZAS_PORTAL_RENDER', $kind . ':' . $id);
        $_GET = ['id' => (string)$id];
        ob_start();
        include __DIR__ . '/' . $file;
        $html = (string)ob_get_clean();
        /* the website shows it as a page of its own: hide the app's toolbar (its Back link
           points inside the app) and let images such as the signature load from here */
        $base = 'https://' . preg_replace('/[^A-Za-z0-9.:-]/', '', (string)($_SERVER['HTTP_HOST'] ?? '')) . rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/') . '/';
        $html = preg_replace('~<head([^>]*)>~i', '<head$1><base href="' . htmlspecialchars($base, ENT_QUOTES) . '"><style>.toolbar{display:none!important}</style>', $html, 1);
        pa_log(200);
        http_response_code(200);
        pa_headers();
        header('Content-Type: text/html; charset=utf-8');
        echo $html;
        exit;
    }

    pa_404();
} catch (Throwable $e) {
    error_log('portal_api: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    pa_fail(500, 'server_error', 'Something went wrong.');
}

function pa_parcel_out(array $p, bool $events): array {
    $o = ['id' => (int)$p['id'], 'kind' => $p['kind'], 'contents' => $p['contents'], 'courier' => $p['courier'], 'awb_no' => $p['awb_no'],
          'tracking_url' => $p['tracking_url'], 'sent_on' => pa_date($p['sent_on']), 'eta' => pa_date($p['eta']), 'status' => $p['status'],
          'last_event' => $p['last_event'], 'last_location' => $p['last_location'], 'delivered_on' => pa_date($p['delivered_on']),
          'updated_at' => pa_dt($p['updated_at'] ?: $p['created_at'])];
    if ($events) $o['events'] = pa_events('parcel', (int)$p['id']);
    return $o;
}
