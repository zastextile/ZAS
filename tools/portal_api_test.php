<?php
declare(strict_types=1);
/*
  PORTAL API TEST — signs real requests against a local copy of the app.

    php tools/portal_api_test.php

  It needs a SCRATCH MySQL database (its name must contain "test"); every table
  in it is dropped and rebuilt. It never runs against the live database:
  it refuses if public_html/config/config.php already exists, writes a
  temporary one for the run and deletes it at the end (the same rule as
  tests/run_att.sh).

    PORTAL_TEST_HOST / PORTAL_TEST_DB / PORTAL_TEST_USER / PORTAL_TEST_PASS
    (defaults: 127.0.0.1 / zas_att_test2 / zas / zaspw)

  Checks: a valid call is 200; bad signature, old timestamp and a reused nonce
  are 401; an unshared invoice and another customer's document are 404; a
  draft proforma is never listed; internal document types are never listed,
  even with a share row forced into the table; costing / freight / PKR fields
  never appear in any response; show_rates = 0 hides rates; portal names and
  prices show on the portal and never change the invoice.
*/

$ROOT = dirname(__DIR__);
$PUB  = $ROOT . '/public_html';
$CFG  = $PUB . '/config/config.php';
$host = getenv('PORTAL_TEST_HOST') ?: '127.0.0.1';
$dbn  = getenv('PORTAL_TEST_DB') ?: 'zas_att_test2';
$dbu  = getenv('PORTAL_TEST_USER') ?: 'zas';
$dbp  = getenv('PORTAL_TEST_PASS'); if ($dbp === false) $dbp = 'zaspw';
if (stripos($dbn, 'test') === false) { fwrite(STDERR, "Refusing: the database name must contain \"test\".\n"); exit(2); }
if (is_file($CFG)) { fwrite(STDERR, "Refusing: $CFG exists — this test never runs next to a real config.\n"); exit(2); }

$P = 0; $F = 0;
function ok(bool $c, string $m, string $extra = ''): void { global $P, $F; if ($c) { $P++; echo "  ok  $m\n"; } else { $F++; echo "  FAIL: $m" . ($extra !== '' ? " — $extra" : '') . "\n"; } }

$up = sys_get_temp_dir() . '/zportal_' . getmypid();
@mkdir($up, 0777, true);
@mkdir(dirname($CFG), 0777, true);
file_put_contents($CFG, "<?php return " . var_export(['db_host' => $host, 'db_name' => $dbn, 'db_user' => $dbu, 'db_pass' => $dbp, 'db_charset' => 'utf8mb4',
    'timezone' => 'Asia/Karachi', 'session_name' => 'ZAS_PORTAL_TEST', 'app_name' => 'ZAS (portal test)', 'upload_dir' => $up], true) . ";\n");
$srv = null;
register_shutdown_function(function () use ($CFG, $up, &$srv) {
    if (is_resource($srv)) { proc_terminate($srv, 9); proc_close($srv); }
    @unlink($CFG); @rmdir(dirname($CFG));
    array_map('unlink', glob($up . '/*') ?: []); @rmdir($up);
    echo "removed the temporary test config\n";
});

/* ------------------------------------------------------------ a clean database */
$pdo = new PDO("mysql:host=$host;dbname=$dbn;charset=utf8mb4", $dbu, $dbp, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($pdo->query("SELECT table_name tn FROM information_schema.tables WHERE table_schema = DATABASE()")->fetchAll() as $t) $pdo->exec('DROP TABLE IF EXISTS `' . $t['tn'] . '`');
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
foreach (array_filter(array_map('trim', explode(';', (string)file_get_contents($PUB . '/sql/schema.sql')))) as $sql) $pdo->exec($sql);

$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require $PUB . '/includes/bootstrap.php';
foreach (['inventory', 'parties', 'export', 'costing', 'packing', 'portal'] as $f) require_once $PUB . "/includes/$f.php";
inv_ensure_schema(); costing_ensure_schema(); pty_ensure_schema(); exp_ensure_schema();
if (function_exists('pack_ensure_schema')) pack_ensure_schema();
foreach (["ALTER TABLE proforma_invoices ADD COLUMN production_enabled TINYINT(1) NOT NULL DEFAULT 0",
          "ALTER TABLE proforma_invoices ADD COLUMN production_status ENUM('not_started','in_progress','completed') NOT NULL DEFAULT 'not_started'",
          "ALTER TABLE packing_items ADD COLUMN invoice_item_id INT NULL", "ALTER TABLE packing_items ADD COLUMN pack_unit_title VARCHAR(60) NOT NULL DEFAULT 'Carton'",
          "ALTER TABLE shipment_items ADD COLUMN product_id INT NULL", "ALTER TABLE proforma_items ADD COLUMN product_id INT NULL",
          "ALTER TABLE proforma_invoices ADD COLUMN converted_shipment_id INT NULL",
          "CREATE TABLE IF NOT EXISTS products (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(190) NOT NULL, category VARCHAR(120) NULL, product_code VARCHAR(60) NULL, default_unit VARCHAR(20) NULL, notes TEXT NULL, is_active TINYINT(1) NOT NULL DEFAULT 1)"] as $s) {
    try { $pdo->exec($s); } catch (Throwable $e) {}
}
portal_ensure_schema();

echo "1. Two customers, their invoices, proformas, documents\n";
$q = fn(string $sql, array $p = []) => (function () use ($pdo, $sql, $p) { $st = $pdo->prepare($sql); $st->execute($p); return $st; })();
$pdo->exec("INSERT INTO users (id, name, email, password_hash, role) VALUES (1, 'Test Admin', 'admin@portal.test', 'x', 'admin')");
$q("INSERT INTO inv_parties (id, code, name, party_type, country, currency, email, is_active) VALUES
    (11, 'C-NOR', 'Nordic Home AB', 'customer', 'Sweden', 'USD', 'buyer@nordic.test', 1),
    (12, 'C-BRT', 'Brit Linen Ltd', 'customer', 'UK', 'GBP', 'ops@brit.test', 1),
    (13, 'C-OLD', 'Closed Buyer', 'customer', 'DE', 'EUR', NULL, 0),
    (14, 'S-YRN', 'Yarn Supplier', 'supplier', 'PK', 'PKR', NULL, 1)");
$q("INSERT INTO shipments (id, invoice_no, invoice_date, buyer_name, currency, status, total_amount, total_qty, total_packages, po_no, party_id, created_by, optional_column_enabled, optional_column_title) VALUES
    (1, 'ZT-118', '2026-11-14', 'Nordic Home AB', 'USD', 'approved_locked', 14250.00, 2100, 105, 'PO-77', 11, 1, 1, 'Style'),
    (2, 'ZT-131', '2026-11-28', 'Nordic Home AB', 'USD', 'draft', 5000.00, 500, 20, NULL, 11, 1, 0, NULL),
    (3, 'ZT-120', '2026-11-20', 'Brit Linen Ltd', 'GBP', 'approved_locked', 7000.00, 900, 30, NULL, 12, 1, 0, NULL),
    (4, 'ZT-090', '2025-06-01', 'Nordic Home', 'USD', 'approved_locked', 3000.00, 300, 10, NULL, NULL, 1, 0, NULL),
    (5, 'ZT-085', '2025-05-01', 'Nordic Home', 'USD', 'approved_locked', 2000.00, 200, 8, NULL, NULL, 1, 0, NULL),
    (6, 'ZT-086', '2025-05-02', 'Nordic Home', 'USD', 'approved_locked', 4444.00, 400, 9, NULL, NULL, 1, 0, NULL),
    (7, 'ZT-087', '2025-05-03', 'Brit Linen', 'USD', 'approved_locked', 8888.00, 800, 9, NULL, NULL, 1, 0, NULL),
    (8, 'ZT-088', '2025-05-04', 'Nordic Home', 'USD', 'approved_locked', 6666.00, 600, 9, NULL, NULL, 1, 0, NULL)");
/* older invoices with no customer on them: ZT-085 shared with Nordic as a packing list only, ZT-086 never shared,
   ZT-087 shared with Brit, ZT-088 shared with Nordic and then switched off — each with a payment */
$q("INSERT INTO shipment_payments (shipment_id, paid_on, amount, currency, reference, is_void) VALUES
    (5, '2025-05-20', 500.00, 'USD', 'TT-085', 0), (6, '2025-05-21', 111.00, 'USD', 'TT-086', 0), (7, '2025-05-22', 888.00, 'USD', 'TT-087', 0), (8, '2025-05-23', 666.00, 'USD', 'TT-088', 0)");
$q("INSERT INTO shipment_items (id, shipment_id, line_no, product_name, des_col, optional_value, qty, unit, rate, amount) VALUES
    (1, 1, 1, 'Duvet Cover Set', 'Single 135x200', 'NH-01', 1200, 'set', 6.25, 7500),
    (2, 1, 2, 'Duvet Cover Set', 'Double 200x200', 'NH-02', 900, 'set', 7.50, 6750),
    (3, 2, 1, 'Pillow Case', '50x75', '', 500, 'pc', 10, 5000),
    (4, 3, 1, 'Fitted Sheet', '160x200', '', 900, 'pc', 7.7778, 7000),
    (5, 4, 1, 'Old Towel', '', '', 300, 'pc', 10, 3000)");
$q("INSERT INTO shipment_charges (shipment_id, charge_name, amount) VALUES (1, 'Discount', 0)");
$q("INSERT INTO products (id, name, product_code) VALUES (501, 'Duvet Cover Set Single', 'DCS-S-135'), (502, 'Duvet Cover Set Double', 'DCS-D-200')");
$q("UPDATE shipment_items SET product_id = 501 WHERE id = 1"); $q("UPDATE shipment_items SET product_id = 502 WHERE id = 2");
$q("INSERT INTO packing_items (shipment_id, invoice_item_id, line_no, product_name, des_col, optional_value, pack_unit_title, carton_from, carton_to, packages, qty_per_carton, total_qty, net_weight, gross_weight) VALUES
    (1, 1, 1, 'Duvet Cover Set', 'Single 135x200', 'NH-01', 'Carton', 1, 60, 60, 20, 1200, 540, 582),
    (1, 2, 2, 'Duvet Cover Set', 'Double 200x200', 'NH-02', 'Carton', 61, 105, 45, 20, 900, 495, 531)");
/* the secrets a response must never carry */
$q("INSERT INTO shipment_logistics (shipment_id, vessel_name, voyage_no, eta_destination, bl_no, freight_provider_id, freight_agreed_amount, freight_agreed_currency, freight_quote_ref, last_event, last_location)
    VALUES (1, 'MSC ALINA', '612W', '2026-12-20', 'MSCU123', 7, 1234.56, 'USD', 'FQ-SECRET-9', 'Loaded', 'Karachi')");
$q("INSERT INTO shipment_containers (id, shipment_id, container_no, seal_no, cartons) VALUES (1, 1, 'MSCU7654321', 'SL-55', 105), (2, 3, 'BRIT0000001', NULL, 30)");
$q("INSERT INTO shipment_payments (shipment_id, paid_on, amount, currency, reference, pkr_credited, pkr_rate, is_void) VALUES
    (1, '2026-11-30', 5000.00, 'USD', 'TT-REF-1', 99999.99, 278.1234, 0), (1, '2026-12-01', 777.00, 'USD', 'VOIDED', 1, 1, 1)");
$q("INSERT INTO shipment_costs (shipment_id, currency, amount, pkr_amount, bill_no, notes) VALUES (1, 'PKR', 424242, 424242, 'COST-SECRET', 'secret cost')");
$type = fn(string $l) => (int)$q("SELECT id FROM exp_masters WHERE kind = 'doc_type' AND label = ?", [$l])->fetchColumn();
foreach ([[1, 1, 'Customer Commercial Invoice', 'final', 1, null], [2, 1, 'Customs Invoice', 'final', 1, null], [3, 1, 'BL', 'draft', 1, null],
          [4, 1, 'Certificate of Origin', 'final', 1, 5], [5, 1, 'Certificate of Origin', 'final', 2, null], [6, 3, 'BL', 'final', 1, null],
          [7, 1, 'Chamber Packing List', 'final', 1, null], [8, 1, 'Freight Invoice', null, 1, null], [9, 1, 'Form E', null, 1, null]] as [$id, $sid, $lab, $stage, $ver, $sup]) {
    file_put_contents("$up/doc$id.pdf", "%PDF-1.4 test document $id");
    $q("INSERT INTO shipment_documents (id, shipment_id, doc_type_id, stage, version, original_name, storage_driver, storage_key, mime_type, file_size, superseded_by)
        VALUES (?, ?, ?, ?, ?, ?, 'local', ?, 'application/pdf', 30, ?)", [$id, $sid, $type($lab), $stage, $ver, "doc$id.pdf", "doc$id.pdf", $sup]);
}
$q("INSERT INTO proforma_invoices (id, pi_no, pi_date, customer_name, currency, status, party_id, production_enabled) VALUES
    (1, 'PI-977', '2026-10-01', 'Nordic Home AB', 'USD', 'confirmed', 11, 1),
    (2, 'PI-980', '2026-11-01', 'Nordic Home AB', 'USD', 'draft', 11, 1),
    (3, 'PI-981', '2026-11-02', 'Nordic Home AB', 'USD', 'sent', 11, 0)");
$q("INSERT INTO proforma_items (proforma_id, product_name, description, size, qty, unit, unit_price, amount, sort_order) VALUES
    (1, 'Duvet Cover Set', 'Percale', 'Double', 2257, 'set', 7.5, 16927.5, 1), (2, 'Draft Item', '', '', 10, 'pc', 1, 10, 1), (3, 'Sent Item', '', '', 10, 'pc', 1, 10, 1)");
$q("UPDATE proforma_items SET product_id = 502 WHERE proforma_id = 1");
/* v2: PI-977 gets a second line the production system does not follow */
$q("INSERT INTO products (id, name, product_code) VALUES (503, 'Pillow Case Standard', 'PC-STD')");
$q("INSERT INTO proforma_items (proforma_id, product_name, description, size, qty, unit, unit_price, amount, sort_order, product_id) VALUES (1, 'Pillow Case', 'Oxford', 'Standard', 500, 'pc', 1, 500, 2, 503)");
/* Daily Production for PI-977 line 1 (one part, three stages): 2,000 cut, 1,200 stitched, 500 packed */
require_once $PUB . '/includes/zprod.php';
zp_ensure_schema();
/* on a brand-new database zp_ensure_schema() adds these before zp_entries exists; a live install has them */
foreach (["ALTER TABLE zp_entries ADD COLUMN op_kind VARCHAR(8) NOT NULL DEFAULT 'part' AFTER op_id", "ALTER TABLE zp_entries ADD COLUMN stage_id INT NULL DEFAULT NULL AFTER op_id"] as $sql) { try { $pdo->exec($sql); } catch (Throwable $e) {} }
$q("INSERT INTO zp_stage (seq, name) VALUES (3, 'Packing')");
$stageId = fn(string $n) => (int)$q("SELECT id FROM zp_stage WHERE name = ?", [$n])->fetchColumn();
$q("INSERT INTO zp_parts (id, part_name) VALUES (901, 'Duvet Cover Double')");
$q("INSERT INTO zp_product_parts (product_id, part_id, sort_order) VALUES (502, 901, 1)");
$pl1 = (int)$q("SELECT id FROM proforma_items WHERE proforma_id = 1 ORDER BY id LIMIT 1")->fetchColumn();
foreach ([['Cutting', 'Cut', 2000], ['Stitching', 'Stitch', 1200], ['Packing', 'Pack', 500]] as $i => [$stg, $op, $done]) {
    $q("INSERT INTO zp_part_ops (part_id, stage_id, seq, stage, operation_name, rate, is_active) VALUES (901, ?, ?, ?, ?, 1, 1)", [$stageId($stg), $i + 1, $stg, $op]);
    $oid = (int)$pdo->lastInsertId();
    $q("INSERT INTO zp_entries (entry_date, worker_id, proforma_id, proforma_item_id, product_id, part_id, op_id, op_kind, stage_id, stage, qty, rate_applied, amount, status)
        VALUES ('2026-12-01', 1, 1, ?, 502, 901, ?, 'part', ?, ?, ?, 1, ?, 'active')", [$pl1, $oid, $stageId($stg), $stg, $done, $done]);
}

echo "2. Sharing, through the same function the staff page uses\n";
$set = fn(string $t, int $id, int $p, bool $on, ?bool $r = null) => portal_set_share($t, $id, $p, $on, $r, 1);
ok($set('invoice', 1, 11, true) === '', 'a locked invoice can be shared');
ok($set('packing', 1, 11, true) === '' && $set('tracking', 1, 11, true) === '', '  its packing list and tracking too');
ok(str_contains($set('invoice', 2, 11, true), 'Draft'), 'a draft invoice cannot be shared (refused with the reason)');
ok(str_contains($set('invoice', 3, 11, true), 'another customer'), 'another customer\'s invoice cannot be shared with this one');
ok($set('invoice', 3, 12, true) === '', '  but it can with its own customer');
ok($set('document', 1, 11, true) === '' && $set('document', 5, 11, true) === '' && $set('document', 9, 11, true) === '', 'final customer documents can be shared');
foreach ([2 => 'Customs Invoice', 7 => 'Chamber Packing List', 8 => 'Freight Invoice'] as $d => $l)
    ok(str_contains($set('document', $d, 11, true), 'Internal'), "  $l never can");
ok(str_contains($set('document', 3, 11, true), 'Draft'), '  a draft BL cannot');
ok(str_contains($set('document', 4, 11, true), 'Old version'), '  a superseded version cannot');
ok($set('document', 6, 12, true) === '', 'Brit\'s BL is shared with Brit');
ok($set('proforma', 1, 11, true) === '', 'a confirmed proforma in production can be shared');
ok(str_contains($set('proforma', 2, 11, true), 'Draft') && str_contains($set('proforma', 3, 11, true), 'Not in production'), '  a draft, or one not in production, cannot');
ok($set('statement', 11, 11, true) === '', 'the statement can be shared');
echo "2b. Rates hidden by default (v2)\n";
ok((int)$q("SELECT show_rates FROM portal_shares WHERE entity_type = 'invoice' AND entity_id = 1")->fetchColumn() === 0
   && (int)$q("SELECT show_rates FROM portal_shares WHERE entity_type = 'proforma' AND entity_id = 1")->fetchColumn() === 0, 'a new share starts with rates hidden (show_rates = 0)');
$q("INSERT INTO portal_shares (entity_type, entity_id, party_id, is_shared, show_rates, updated_at) VALUES ('proforma', 3, 11, 0, 1, ?)", [date('Y-m-d H:i:s')]);
$q("DELETE FROM portal_meta WHERE k = 'schema_version'"); portal_build_schema();
ok((int)$q("SELECT show_rates FROM portal_shares WHERE entity_type = 'proforma' AND entity_id = 3")->fetchColumn() === 1, '  a row already there keeps its setting when the schema update runs');
$q("INSERT INTO portal_shares (entity_type, entity_id, party_id, is_shared, updated_at) VALUES ('proforma', 4, 11, 0, ?)", [date('Y-m-d H:i:s')]);
ok((int)$q("SELECT show_rates FROM portal_shares WHERE entity_type = 'proforma' AND entity_id = 4")->fetchColumn() === 0, '  the column default is 0');
$q("DELETE FROM portal_shares WHERE entity_type = 'proforma' AND entity_id IN (3, 4)");
$n = portal_set_rates_all(11, true, 1);
ok($n >= 3 && (int)$q("SELECT COUNT(*) FROM portal_shares WHERE party_id = 11 AND entity_type IN ('invoice','packing','proforma') AND show_rates = 0")->fetchColumn() === 0, "bulk: \"Show rates for all records of this customer\" ($n changed)");
ok((int)$q("SELECT show_rates FROM portal_shares WHERE entity_type = 'invoice' AND entity_id = 3")->fetchColumn() === 0, '  another customer\'s record is not touched');
ok((int)$q("SELECT COUNT(*) FROM audit_logs WHERE section_changed = 'portal' AND field_changed LIKE 'share.rates_all%party #11%' AND new_value LIKE 'rates shown%'")->fetchColumn() === 1, '  and it is in the history');
portal_set_rates_all(11, false, 1);
ok((int)$q("SELECT COUNT(*) FROM portal_shares WHERE party_id = 11 AND entity_type IN ('invoice','packing','proforma') AND show_rates = 1")->fetchColumn() === 0
   && (int)$q("SELECT COUNT(*) FROM audit_logs WHERE field_changed LIKE 'share.rates_all%party #11%' AND new_value LIKE 'rates hidden%'")->fetchColumn() === 1, 'bulk: "Hide rates for all" — and logged');
ok(portal_set_rates_all(11, false, 1) === 0, '  running it again changes nothing');
/* the rest of this test reads amounts, so rates go back on for the records it checks */
$set('invoice', 1, 11, true, true); $set('invoice', 4, 11, true, true); $set('proforma', 1, 11, true, true);
ok($set('packing', 5, 11, true) === '' && $set('invoice', 7, 12, true) === '' && $set('invoice', 8, 11, true) === '' && $set('invoice', 8, 11, false) === '',
   'older unlinked invoices: ZT-085 shared with Nordic (packing list only), ZT-087 with Brit, ZT-088 shared then switched off');
ok($set('invoice', 4, 11, true) === '', 'an unlinked old invoice can be shared with the customer staff pick');
/* someone forces share rows for things the rules forbid: the API must still refuse them */
$q("INSERT INTO portal_shares (entity_type, entity_id, party_id, is_shared, show_rates, shared_at, updated_at) VALUES
    ('document', 2, 11, 1, 1, NOW(), NOW()), ('document', 7, 11, 1, 1, NOW(), NOW()), ('proforma', 2, 11, 1, 1, NOW(), NOW()), ('document', 4, 11, 1, 1, NOW(), NOW())");
$q("INSERT INTO portal_shares (entity_type, entity_id, party_id, is_shared, show_rates, shared_at, updated_at) VALUES ('invoice', 2, 11, 1, 1, NOW(), NOW())");
ok(portal_save_override('invoice', 1, 'Nordic Duvet Set (Single)', '9', 1) === '', 'a portal name and price on invoice line 1');
ok(portal_save_override('proforma', (int)$q("SELECT id FROM proforma_items WHERE proforma_id = 1")->fetchColumn(), 'Nordic Duvet', '', 1) === '', 'a portal name on the proforma line');
ok(str_contains(portal_save_override('invoice', 2, '', 'abc', 1), 'number'), '  a price that is not a number is refused');
$q("INSERT INTO portal_track_events (subject_type, subject_id, shipment_id, event_at, status, location, note, visible) VALUES
    ('container', 1, 1, '2026-12-02 10:00:00', 'Departed', 'Karachi', NULL, 1), ('container', 1, 1, '2026-12-03 10:00:00', 'Internal', 'Desk', 'HIDDEN-NOTE', 0)");
$q("INSERT INTO portal_parcels (id, party_id, shipment_id, kind, contents, courier, awb_no, status, is_shared, created_at, updated_at) VALUES
    (1, 11, 1, 'original_documents', 'Original BL', 'DHL', '1234567890', 'in_transit', 1, ?, ?), (2, 11, NULL, 'samples', 'SECRET-PARCEL', 'TCS', '999', 'booked', 0, ?, ?)", array_fill(0, 4, date('Y-m-d H:i:s')));
$q("INSERT INTO portal_track_events (subject_type, subject_id, event_at, status, location, visible) VALUES ('parcel', 1, '2026-12-04 09:00:00', 'in_transit', 'Leipzig', 1)");

echo "3. Signed requests to a local server\n";
$secret = bin2hex(random_bytes(32));
$port = 8761;
$env = array_merge(getenv(), ['ZAS_PORTAL_KEYS' => json_encode(['web1' => $secret, 'off1' => ['secret' => $secret, 'enabled' => false]]), 'ZAS_PORTAL_ALLOW_HTTP' => '1']);
$srv = proc_open(['php', '-S', "127.0.0.1:$port", '-t', $PUB], [1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes, $PUB, $env);
for ($i = 0; $i < 50; $i++) { $c = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2); if ($c) { fclose($c); break; } usleep(100000); }

$ALL = '';
function call(string $route, array $q = [], array $o = []): array {
    global $port, $secret, $ALL;
    $uri = '/portal_api.php?r=' . rawurlencode($route) . ($q ? '&' . http_build_query($q) : '');
    $ts = (string)($o['ts'] ?? time());
    $nonce = $o['nonce'] ?? bin2hex(random_bytes(16));
    $method = $o['method'] ?? 'GET';
    $sig = hash_hmac('sha256', $method . "\n" . $uri . "\n" . $ts . "\n" . $nonce . "\n" . hash('sha256', ''), $o['secret'] ?? $secret);
    if (isset($o['sig'])) $sig = $o['sig'];
    $ch = curl_init("http://127.0.0.1:$port$uri");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HEADER => true,
        CURLOPT_HTTPHEADER => ['X-ZAS-Key: ' . ($o['key'] ?? 'web1'), "X-ZAS-Timestamp: $ts", "X-ZAS-Nonce: $nonce", "X-ZAS-Signature: $sig"]]);
    $raw = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $body = substr($raw, $hs);
    $ALL .= "\n" . $body;
    return ['code' => $code, 'json' => json_decode($body, true), 'body' => $body, 'headers' => substr($raw, 0, $hs), 'nonce' => $nonce];
}

$r = call('/health');
ok($r['code'] === 200 && $r['json']['ok'] === true, 'a valid signed call: 200', $r['body']);
ok(stripos($r['headers'], 'Cache-Control: private, no-store') !== false && stripos($r['headers'], 'nosniff') !== false && stripos($r['headers'], 'application/json') !== false, '  with no-store, nosniff and JSON headers');
ok(stripos($r['headers'], 'Surrogate-Control: no-store') !== false && stripos($r['headers'], 'Vary: X-ZAS-Key, X-ZAS-Nonce, X-ZAS-Signature') !== false && stripos($r['headers'], 'Expires: 0') !== false,
   '  and no cache in front of the app may keep it (Surrogate-Control, Vary on the nonce, Expires)');
$r = call('/health', ['_' => 'cachebuster']);
ok($r['code'] === 200, '  an extra query parameter (a cache-buster from the website) is accepted and signed like the rest');
$r = call('/health', [], ['sig' => str_repeat('a', 64)]);
ok($r['code'] === 401 && $r['json']['error'] === 'bad_signature', 'a bad signature: 401 bad_signature', $r['body']);
$r = call('/health', [], ['secret' => bin2hex(random_bytes(32))]);
ok($r['code'] === 401 && $r['json']['error'] === 'bad_signature', '  signed with the wrong secret: 401');
$r = call('/health', [], ['ts' => time() - 400]);
ok($r['code'] === 401 && $r['json']['error'] === 'expired', 'a timestamp 400 s old: 401 expired', $r['body']);
$n = bin2hex(random_bytes(16));
$a = call('/health', [], ['nonce' => $n]); $b = call('/health', [], ['nonce' => $n]);
ok($a['code'] === 200 && $b['code'] === 401 && $b['json']['error'] === 'replay', 'the same nonce twice: the second is 401 replay', $b['body']);
ok(call('/health', [], ['key' => 'nobody'])['code'] === 403 && call('/health', [], ['key' => 'off1'])['code'] === 403, 'an unknown or disabled key: 403');
ok(call('/health', [], ['method' => 'POST'])['code'] === 405, 'POST: 405');
ok(call('/party/14')['code'] === 404 && call('/party/13')['code'] === 404 && call('/party/999')['code'] === 404, 'a supplier, an inactive customer, a missing one: all 404');

$r = call('/parties', ['q' => 'nor']);
ok($r['code'] === 200 && count($r['json']['data']) === 1 && $r['json']['data'][0]['code'] === 'C-NOR' && !isset($r['json']['data'][0]['address']), '/parties?q= finds active customers only, with the agreed fields');
$r = call('/party/11');
ok($r['code'] === 200 && $r['json']['data']['counts']['invoices'] === 2 && $r['json']['data']['counts']['documents'] === 3 && $r['json']['data']['statement_shared'] === true, '/party/11: profile, counts of what really passes (2 invoices, 3 documents), statement on', json_encode($r['json']['data']['counts'] ?? null));

$r = call('/party/11/invoices');
$nos = array_column($r['json']['data'] ?? [], 'invoice_no');
ok($r['code'] === 200 && $nos === ['ZT-118', 'ZT-090'] && $r['json']['total'] === 2 && $r['json']['per_page'] === 25, 'invoices: the two shared locked ones, never the draft (even with a forced share row)', json_encode($nos));
ok(($r['json']['data'][0]['total'] ?? null) == 17550, '  the total follows the portal price (1200 × 9 + 6750 = 17,550)', (string)($r['json']['data'][0]['total'] ?? ''));
ok(call('/invoice/2', ['party' => 11])['code'] === 404, 'the draft invoice: 404');
ok(call('/invoice/3', ['party' => 11])['code'] === 404, 'Brit\'s invoice asked for as Nordic: 404 (the same as missing)');
ok(call('/invoice/1')['code'] === 400, 'a record route without ?party=: 400');
$r = call('/invoice/1', ['party' => 11]);
$it = $r['json']['data']['items'] ?? [];
ok($r['code'] === 200 && ($it[0]['product'] ?? '') === 'Nordic Duvet Set (Single)' && ($it[0]['rate'] ?? 0) == 9 && ($it[0]['amount'] ?? 0) == 10800, 'invoice 1: line 1 shows the portal name and price', json_encode($it[0] ?? null));
ok(($it[1]['product'] ?? '') === 'Duvet Cover Set' && ($it[1]['rate'] ?? 0) == 7.5, '  line 2 keeps the app\'s own');
ok(($it[0]['line_id'] ?? 0) === 1 && ($it[1]['line_id'] ?? 0) === 2 && ($it[0]['product_code'] ?? '') === 'DCS-S-135' && ($it[1]['product_code'] ?? '') === 'DCS-D-200', '  every line carries its database id (line_id) and the product code', json_encode([$it[0]['line_id'] ?? null, $it[0]['product_code'] ?? null]));
ok((string)$q("SELECT product_name FROM shipment_items WHERE id = 1")->fetchColumn() === 'Duvet Cover Set' && (float)$q("SELECT rate FROM shipment_items WHERE id = 1")->fetchColumn() === 6.25, '  the invoice itself is unchanged (Duvet Cover Set at 6.25)');
ok(($r['json']['data']['logistics']['vessel_name'] ?? '') === 'MSC ALINA' && count($r['json']['data']['containers'] ?? []) === 1, '  tracking shared: vessel and container are there');
$r = call('/packing/1', ['party' => 11]);
ok($r['code'] === 200 && ($r['json']['data']['lines'][0]['product'] ?? '') === 'Nordic Duvet Set (Single)' && ($r['json']['data']['totals']['cartons'] ?? 0) === 105, 'packing list: lines with the portal name, totals (105 cartons)');
$pl = $r['json']['data']['lines'] ?? [];
$pids = array_map('intval', $q("SELECT id FROM packing_items WHERE shipment_id = 1 ORDER BY line_no, id")->fetchAll(PDO::FETCH_COLUMN));
ok(array_column($pl, 'line_id') === $pids && ($pl[0]['invoice_line_id'] ?? 0) === 1 && ($pl[1]['product_code'] ?? '') === 'DCS-D-200', '  each packing line: its own id (line_id), its invoice line id and the product code');
ok(call('/packing/4', ['party' => 11])['code'] === 404, '  the unlinked invoice\'s packing list was not shared: 404');

$r = call('/party/11/documents');
$types = array_column($r['json']['data'] ?? [], 'doc_type');
sort($types);
ok($types === ['Certificate of Origin', 'Customer Commercial Invoice', 'Form E'], 'documents: only final, latest, customer types — never customs, chamber, freight, a draft or an old version', json_encode($types));
ok(($r['json']['data'][0]['version'] ?? null) !== null && !isset($r['json']['data'][0]['storage_key']), '  no storage key or path is sent');
$r = call('/document/1/file', ['party' => 11]);
ok($r['code'] === 200 && str_contains($r['body'], 'test document 1') && stripos($r['headers'], 'attachment') !== false, 'a shared document streams as an attachment');
ok(call('/document/6/file', ['party' => 11])['code'] === 404, 'Brit\'s BL asked for as Nordic: 404');
ok(call('/document/2/file', ['party' => 11])['code'] === 404 && call('/document/7/file', ['party' => 11])['code'] === 404, 'customs / chamber documents with a forced share row: 404');
ok(call('/document/4/file', ['party' => 11])['code'] === 404, 'the old version with a forced share row: 404');

$r = call('/party/11/proformas');
$pis = array_column($r['json']['data'] ?? [], 'pi_no');
ok($pis === ['PI-977'], 'proformas: the draft is never listed (even with a forced share row)', json_encode($pis));
ok(($r['json']['data'][0]['items'][0]['description'] ?? '') !== '' && str_starts_with($r['json']['data'][0]['items'][0]['description'], 'Nordic Duvet'), '  its line shows the portal name');
$pfl = (int)$q("SELECT id FROM proforma_items WHERE proforma_id = 1")->fetchColumn();
ok(($r['json']['data'][0]['items'][0]['line_id'] ?? 0) === $pfl && ($r['json']['data'][0]['items'][0]['product_code'] ?? '') === 'DCS-D-200', '  and its line_id and product code');

$r = call('/party/11/tracking');
$c0 = $r['json']['data']['containers'][0] ?? [];
ok($r['code'] === 200 && ($c0['container_no'] ?? '') === 'MSCU7654321' && count($c0['events'] ?? []) === 1, 'tracking: the container with its one visible event', json_encode($c0['events'] ?? null));
ok(count($r['json']['data']['parcels'] ?? []) === 1 && ($r['json']['data']['parcels'][0]['awb_no'] ?? '') === '1234567890', '  and only the shared parcel');
ok(call('/parcel/1', ['party' => 11])['code'] === 200 && call('/parcel/2', ['party' => 11])['code'] === 404 && call('/parcel/1', ['party' => 12])['code'] === 404, 'parcel: shared 200, unshared 404, another customer 404');

$r = call('/party/11/statement');
$usd = $r['json']['data']['currencies']['USD'] ?? [];
ok($r['code'] === 200 && ($usd['debit_total'] ?? 0) == 19250 && ($usd['credit_total'] ?? 0) == 5500 && ($usd['balance'] ?? 0) == 13750,
   'statement: real invoice amounts (14,250 + 3,000 + 2,000), the non-void payments (5,000 + 500), balance 13,750', json_encode([$usd['debit_total'] ?? null, $usd['credit_total'] ?? null, $usd['balance'] ?? null]));
$inv = array_values(array_unique(array_column(array_filter($usd['lines'] ?? [], fn($l) => $l['type'] === 'invoice'), 'invoice_no')));
sort($inv);
ok($inv === ['ZT-085', 'ZT-090', 'ZT-118'], '  invoices: the linked one AND the older unlinked ones shared with Nordic (as invoice, or as packing list only)', json_encode($inv));
$refs = array_column($usd['lines'] ?? [], 'reference');
ok(in_array('TT-085', $refs, true) && !array_intersect(['TT-086', 'TT-087', 'TT-088', 'VOIDED'], $refs), '  the shared older invoice brings its payment; the others\' payments and the void one stay out');
ok(!str_contains($r['body'], 'ZT-086') && !str_contains($r['body'], 'ZT-087') && !str_contains($r['body'], 'ZT-088'), '  never: the unshared one, the one shared with Brit, the one switched off');
$bal = array_column($usd['lines'] ?? [], 'balance');
ok($bal && end($bal) == 13750 && ($usd['lines'][0]['invoice_no'] ?? '') === 'ZT-085', '  oldest first, running balance ends at 13,750');
ok(call('/party/12/statement')['code'] === 404, '  not shared for Brit: 404');
ok($set('statement', 12, 12, true) === '', 'Brit\'s statement shared');
$r = call('/party/12/statement');
$b = $r['json']['data']['currencies'] ?? [];
ok($r['code'] === 200 && ($b['GBP']['debit_total'] ?? 0) == 7000 && ($b['USD']['debit_total'] ?? 0) == 8888 && ($b['USD']['credit_total'] ?? 0) == 888 && !str_contains($r['body'], 'ZT-085') && !str_contains($r['body'], 'ZT-118'),
   '  Brit: its linked GBP invoice and the older USD one shared with Brit — none of Nordic\'s', json_encode(array_map(fn($c) => [$c['debit_total'], $c['credit_total']], $b)));
ok($set('statement', 12, 12, false) === '', '  (switched off again)');

$r = call('/party/11/changes', ['since' => date('c', time() - 3600)]);
ok($r['code'] === 200 && in_array('invoice', array_column($r['json']['data'], 'type'), true) && in_array('parcel', array_column($r['json']['data'], 'type'), true), 'changes since an hour ago lists invoices and parcels');
ok(call('/party/11/changes')['code'] === 400, '  without since: 400');

$r = call('/print/invoice/1', ['party' => 11]);
ok($r['code'] === 200 && str_contains($r['body'], 'Nordic Duvet Set (Single)') && str_contains($r['body'], '.toolbar{display:none') && stripos($r['headers'], 'text/html') !== false, 'print: the app\'s own invoice page, with the portal name, toolbar hidden');
ok(call('/print/invoice/2', ['party' => 11])['code'] === 404 && call('/print/invoice/3', ['party' => 11])['code'] === 404, '  a draft or another customer\'s invoice: 404');
$r = call('/print/packing/1', ['party' => 11]);
ok($r['code'] === 200 && str_contains($r['body'], 'Nordic Duvet Set (Single)'), 'print: the packing list');
$r = call('/print/proforma/1', ['party' => 11]);
ok($r['code'] === 200 && str_contains($r['body'], 'PI-977') && str_contains($r['body'], 'Nordic Duvet'), 'print: the proforma, with the portal name');

echo "3b. Portal quantity — the same or less, never more\n";
ok(str_contains(portal_save_override('invoice', 2, '', '', 1, '901'), 'cannot be more'), 'a portal qty above the real 900 is refused');
ok(str_contains(portal_save_override('invoice', 2, '', '', 1, '0'), 'above 0') && str_contains(portal_save_override('invoice', 2, '', '', 1, 'abc'), 'above 0'), '  0 or not a number is refused');
ok(portal_save_override('invoice', 2, '', '', 1, '880') === '', 'a portal qty of 880 (less than 900) is kept');
$r = call('/invoice/1', ['party' => 11]);
$it = $r['json']['data']['items'] ?? [];
ok(($it[1]['qty'] ?? 0) == 880 && ($it[1]['amount'] ?? 0) == 6600 && ($it[1]['line_id'] ?? 0) === 2, '  line 2 shows 880 and its amount follows (880 × 7.50 = 6,600)', json_encode($it[1] ?? null));
ok(($r['json']['data']['total'] ?? 0) == 17400 && ($r['json']['data']['total_qty'] ?? 0) == 2080, '  the invoice total and total qty follow (17,400 · 2,080)', json_encode([$r['json']['data']['total'] ?? null, $r['json']['data']['total_qty'] ?? null]));
ok((float)$q("SELECT qty FROM shipment_items WHERE id = 2")->fetchColumn() == 900 && (float)$q("SELECT amount FROM shipment_items WHERE id = 2")->fetchColumn() == 6750, '  the invoice itself still says 900 and 6,750');
$r = call('/packing/1', ['party' => 11]);
ok(($r['json']['data']['totals']['qty'] ?? 0) == 2100, '  the packing list keeps the real pieces (2,100)');
$r = call('/print/invoice/1', ['party' => 11]);
ok($r['code'] === 200 && str_contains($r['body'], '6,600'), '  the printed invoice shows the portal amount');
ok(portal_save_override('invoice', 2, '', '', 1, '900') === '' && (int)$q("SELECT COUNT(*) FROM portal_item_overrides WHERE item_id = 2 AND entity_type = 'invoice'")->fetchColumn() === 0, 'setting it back to the real 900 removes the portal line');
ok(portal_save_override('invoice', 2, '', '', 1, '880') === '', '(880 again for the rest of the test)');
$pfl = (int)$q("SELECT id FROM proforma_items WHERE proforma_id = 1")->fetchColumn();
ok(str_contains(portal_save_override('proforma', $pfl, 'Nordic Duvet', '', 1, '2258'), 'cannot be more') && portal_save_override('proforma', $pfl, 'Nordic Duvet', '', 1, '2250') === '', 'a proforma line: 2,258 refused, 2,250 kept (ordered 2,257)');
$r = call('/party/11/proformas');
ok(($r['json']['data'][0]['items'][0]['qty'] ?? 0) == 2250 && ($r['json']['data'][0]['total'] ?? 0) == 17375, '  the proforma shows 2,250 and its total follows (16,875 + the pillow line 500)');

echo "3c. Proformas v2: PO and progress per line\n";
$r = call('/party/11/proformas');
$pf = $r['json']['data'][0] ?? [];
if (getenv('PORTAL_EXAMPLE')) file_put_contents(getenv('PORTAL_EXAMPLE'), json_encode($r['json'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
ok(array_key_exists('po_no', $pf) && $pf['po_no'] === null && !array_key_exists('delivery_date', $pf), 'po_no is there (null: the app keeps no PO on a proforma); no delivery date is sent (owner: cancelled)', json_encode([$pf['po_no'] ?? 'missing']));
$l1 = $pf['items'][0] ?? []; $l2 = $pf['items'][1] ?? [];
ok(count($pf['items'] ?? []) === 2 && ($l1['size'] ?? '') === 'Double' && ($l2['product_code'] ?? '') === 'PC-STD' && ($l2['unit'] ?? '') === 'pc', 'two lines, each with line_id, product code, size, qty and unit');
ok(($l1['progress'] ?? null) == ['cut' => 2000, 'stitched' => 1200, 'packed' => 500, 'ready' => 500, 'dispatched' => null], 'line 1 progress from the production records: 2,000 cut · 1,200 stitched · 500 packed · 500 ready', json_encode($l1['progress'] ?? null));
ok(array_key_exists('progress', $l2) && $l2['progress'] === null, 'line 2, which production does not follow: progress null');
ok(($pf['progress'] ?? null) == ['ordered' => 2750, 'cut' => 2000, 'stitched' => 1200, 'packed' => 500, 'ready' => 500, 'dispatched' => 0], 'the whole PI: ordered 2,750 (the quantities the portal shows: 2,250 + 500), the stages summed, nothing dispatched yet', json_encode($pf['progress'] ?? null));
$q("UPDATE zp_entries SET qty = 2300 WHERE stage = 'Cutting'");
$r = call('/party/11/proformas');
ok(($r['json']['data'][0]['items'][0]['progress']['cut'] ?? 0) == 2250 && ($r['json']['data'][0]['progress']['cut'] ?? 0) == 2250, '  2,300 cut on a line the portal shows as 2,250: it reads 2,250, never more than the line');
$q("UPDATE zp_entries SET qty = 2000 WHERE stage = 'Cutting'");
$q("UPDATE proforma_invoices SET converted_shipment_id = 1 WHERE id = 1");
$r = call('/party/11/proformas');
ok(($r['json']['data'][0]['progress']['dispatched'] ?? null) == 2100, 'converted into locked invoice ZT-118: dispatched = its 2,100 pieces');
$q("UPDATE proforma_invoices SET converted_shipment_id = 1 WHERE id = 3");
$r = call('/party/11/proformas');
ok(array_key_exists('dispatched', $r['json']['data'][0]['progress'] ?? []) && $r['json']['data'][0]['progress']['dispatched'] === null, '  an invoice made from two PIs together cannot be split: null');
$q("UPDATE proforma_invoices SET converted_shipment_id = NULL WHERE id = 3");

echo "3d. Invoice list v2: shipment facts only when tracking is shared\n";
$r = call('/party/11/invoices');
$byNo = []; foreach ($r['json']['data'] ?? [] as $x) $byNo[$x['invoice_no']] = $x;
$a = $byNo['ZT-118'] ?? []; $b = $byNo['ZT-090'] ?? [];
ok(($a['eta'] ?? '') === '2026-12-20' && ($a['vessel_name'] ?? '') === 'MSC ALINA' && ($a['pi_nos'] ?? null) === ['PI-977'] && array_key_exists('etd', $a) && array_key_exists('arrived_on', $a), 'ZT-118 (tracking shared): pi_nos, etd, eta, arrived_on, vessel', json_encode(array_intersect_key($a, array_flip(['pi_nos', 'etd', 'eta', 'arrived_on', 'vessel_name']))));
ok(array_key_exists('eta', $b) && $b['eta'] === null && $b['vessel_name'] === null && $b['pi_nos'] === null && $b['etd'] === null && $b['arrived_on'] === null, 'ZT-090 (tracking not shared): all of them null');

echo "3e. Party 18 case: two locked invoices, one with no invoice date, paging\n";
$q("INSERT INTO inv_parties (id, code, name, party_type, is_active) VALUES (18, 'CUS-0009', 'ZAS TEXTILE', 'customer', 1)");
$q("INSERT INTO shipments (id, invoice_no, invoice_date, buyer_name, currency, status, total_amount, total_qty, party_id, created_by) VALUES
    (21, 'ZAS 5248', '2026-11-30', 'ZAS TEXTILE', 'USD', 'approved_locked', 1000, 10, 18, 1),
    (22, 'ZAS/5246', NULL, 'Zas Textile (typed)', 'USD', 'approved_locked', 500, 5, NULL, 1)");
ok($set('invoice', 21, 18, true) === '' && $set('invoice', 22, 18, true) === '', 'ZAS 5248 (linked) and ZAS/5246 (typed buyer name, no date) shared with party 18');
$r = call('/party/18/invoices');
$nos = array_column($r['json']['data'] ?? [], 'invoice_no');
ok($r['code'] === 200 && $nos === ['ZAS 5248', 'ZAS/5246'] && $r['json']['total'] === 2, '/party/18/invoices returns both, the one with no date last; total 2', $r['body']);
ok(array_key_exists('invoice_date', $r['json']['data'][1] ?? []) && $r['json']['data'][1]['invoice_date'] === null, '  no invoice date is sent as null');
$r1 = call('/party/18/invoices', ['page' => 1, 'per_page' => 1]); $r2 = call('/party/18/invoices', ['page' => 2, 'per_page' => 1]); $r3 = call('/party/18/invoices', ['page' => 3, 'per_page' => 1]);
ok(count($r1['json']['data']) === 1 && count($r2['json']['data']) === 1 && $r3['json']['data'] === [] && $r1['json']['total'] === 2 && $r3['json']['total'] === 2
   && $r1['json']['data'][0]['invoice_no'] !== $r2['json']['data'][0]['invoice_no'], '  paging: one per page, page 3 empty, total always 2 (the full count)');
$r = call('/party/18/invoices', ['page' => 0, 'per_page' => 0]);
ok(count($r['json']['data']) === 1 && $r['json']['page'] === 1 && $r['json']['per_page'] === 1, '  page 0 / per_page 0 are read as 1, never as "nothing"');

echo "4. Rates off\n";
ok($set('invoice', 1, 11, true, false) === '', 'show_rates switched off for invoice 1');
$r = call('/invoice/1', ['party' => 11]);
$it = $r['json']['data']['items'] ?? [];
ok($r['code'] === 200 && array_key_exists('total', $r['json']['data']) && $r['json']['data']['total'] === null && array_key_exists('rate', $it[0] ?? []) && $it[0]['rate'] === null && $it[0]['amount'] === null && $r['json']['data']['charges'] === null, '  no rate, amount, charges or total is sent');
$r = call('/print/invoice/1', ['party' => 11]);
ok($r['code'] === 200 && !str_contains($r['body'], '10,800') && !str_contains($r['body'], '6,750'), '  the print is the no-rate invoice');
ok($set('proforma', 1, 11, true, false) === '', 'show_rates switched off for PI-977');
$r = call('/party/11/proformas');
$pf = $r['json']['data'][0] ?? [];
$noMoney = $pf && $pf['total'] === null && !array_filter($pf['items'], fn($i) => $i['rate'] !== null || $i['amount'] !== null);
ok($noMoney && !str_contains($r['body'], '"rate":7.5') && !str_contains($r['body'], '17375'), '  /proformas: no rate, amount or total anywhere');
$r = call('/print/proforma/1', ['party' => 11]);
ok($r['code'] === 409 && ($r['json']['error'] ?? '') === 'rates_hidden', '  /print/proforma: 409 rates_hidden');
$r = call('/packing/1', ['party' => 11]);
ok($r['code'] === 200 && !preg_match('/"(rate|amount|total)"/', $r['body']), '  /packing: no rate, amount or total');
$r = call('/print/packing/1', ['party' => 11]);
ok($r['code'] === 200 && !str_contains($r['body'], '6,750') && !str_contains($r['body'], '10,800') && !str_contains($r['body'], '14,250'), '  /print/packing: no amounts');
$r = call('/party/11/invoices');
$z = array_values(array_filter($r['json']['data'] ?? [], fn($x) => $x['invoice_no'] === 'ZT-118'))[0] ?? [];
ok($z && $z['total'] === null && $z['show_rates'] === false, '  /invoices list: no total for ZT-118');

echo "5. Nothing secret, anywhere\n";
foreach (['freight_agreed', 'freight_provider', 'freight_quote', 'FQ-SECRET-9', '1234.56', 'pkr_credited', 'pkr_rate', '99999.99', '278.1234', 'COST-SECRET', '424242', 'secret cost',
          'storage_key', 'created_by', 'Test Admin', 'HIDDEN-NOTE', 'SECRET-PARCEL', 'VOIDED', 'Customs Invoice', 'Chamber', 'Freight Invoice', 'PI-980', 'ZT-131', 'Yarn Supplier', 'password'] as $bad)
    ok(stripos($ALL, $bad) === false, "never in any response: $bad");

echo "6. The log and the rate limit\n";
$lg = $q("SELECT COUNT(*) FROM portal_api_log WHERE key_id = 'web1'")->fetchColumn();
ok((int)$lg > 30, "every call is logged ($lg rows)");
ok((int)$q("SELECT COUNT(*) FROM audit_logs WHERE section_changed = 'portal'")->fetchColumn() > 10, 'every share and portal name went to the audit log');

for ($i = 0; $i < 125; $i++) $q("INSERT INTO portal_api_log (key_id, method, route, status_code, ms, created_at) VALUES ('web1', 'GET', '/fill', 200, 1, ?)", [date('Y-m-d H:i:s')]);
$r = call('/health');
ok($r['code'] === 429 && $r['json']['error'] === 'rate_limited', 'more than 120 calls in a minute: 429', $r['body']);

echo "7. Where the key file may live\n";
/* Cloudways locks the app folder, so the file goes in private_html (beside public_html, never served) */
$pv = $ROOT . '/private_html'; $made = !is_dir($pv);
if ($made) @mkdir($pv, 0755, true);
if (!is_file("$pv/portal_keys.php")) {
    file_put_contents("$pv/portal_keys.php", "<?php\nreturn ['pv1' => '" . str_repeat('ab', 32) . "', 'short' => 'abc'];\n");
    $k = portal_api_keys();
    ok(isset($k['pv1']) && $k['pv1']['enabled'] && !isset($k['short']), 'a key file in private_html is read (a too-short secret is ignored)', json_encode(array_keys($k)));
    @unlink("$pv/portal_keys.php");
    ok(portal_api_keys() === [], '  with no file and no ZAS_PORTAL_KEYS, there are no keys at all');
}
if ($made) @rmdir($pv);

echo "\nPORTAL API: $P passed, $F failed\n";
exit($F ? 1 : 0);
