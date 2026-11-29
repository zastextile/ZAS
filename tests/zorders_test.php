<?php
/* Order Status (owner, 22 Nov 2026): each stage counts the pieces that have
   been through EVERY operation of it; overall is the last stage. Lifts the
   measuring functions out of the module and runs them on plain numbers. */
$P = 0; $F = 0;
function ok($c, $m) { global $P, $F; if ($c) { $P++; echo "  ok  $m\n"; } else { $F++; echo "  FAIL: $m\n"; } }
function lift(string $src, string $fn): string {
    $i = strpos($src, "function $fn("); if ($i === false) { echo "missing $fn\n"; exit(1); }
    $a = strpos($src, '{', $i); $d = 0;
    for ($j = $a; $j < strlen($src); $j++) { if ($src[$j] === '{') $d++; elseif ($src[$j] === '}') { $d--; if ($d === 0) return substr($src, $i, $j - $i + 1); } }
    exit(1);
}
$src = file_get_contents(__DIR__ . '/../public_html/includes/zprod.php');
define('ZP_NO_SIZE', -1.0);
function zp_stage_all(bool $a = false): array { return [['id' => 1, 'name' => 'Cutting'], ['id' => 2, 'name' => 'Stitching'], ['id' => 3, 'name' => 'Packing']]; }
function zp_part_ops(int $pt, bool $a = false): array { return $GLOBALS['OPS'][$pt] ?? []; }
function zp_product_parts(int $pid): array { return $GLOBALS['PARTS'][$pid] ?? []; }
function zp_pieces_needed(array $l, int $pt): float { return (float)$l['ordered_qty'] * ($GLOBALS['PER'][$pt] ?? 1); }
function zp_sets_made_map(bool $f = false): array { return $GLOBALS['SETS'] ?? []; }
foreach (['zp_part_stage_ops', 'zp_stage_through', 'zp_line_flow'] as $fn) eval(lift($src, $fn));

/* a pillow cover: cut; overlock + hem; pack */
$GLOBALS['PARTS'][6] = [['id' => 3, 'part_name' => 'Pillow Cover']];
$GLOBALS['OPS'][3] = [['id' => 9, 'stage_id' => 1, 'stage' => 'Cutting'], ['id' => 10, 'stage_id' => 2, 'stage' => 'Stitching'],
                      ['id' => 11, 'stage_id' => 2, 'stage' => 'Stitching'], ['id' => 12, 'stage_id' => 3, 'stage' => 'Packing']];
$line = ['item_id' => 1, 'product_id' => 6, 'ordered_qty' => 600];
$prog = ['op' => [1 => [3 => [9 => 600, 10 => 600, 11 => 300, 12 => 200]]]];
$f = zp_line_flow($line, $prog);

echo "1. A stage counts pieces through EVERY operation\n";
ok($f['stages'][0]['done'] == 600 && $f['stages'][0]['need'] == 600, 'cutting 600 of 600');
ok($f['stages'][1]['done'] == 300, 'stitching is 300 — Overlock 600 and Hem 300 is 300 pieces sewn, not 900');
ok($f['stages'][2]['done'] == 200, 'packing 200');
ok($f['pct'] == 33.3, 'overall is the LAST stage: 200 / 600 = 33.3%, got ' . $f['pct']);
ok($f['behind'] === 'Pillow Cover (Stitching)', 'waiting on the earliest stage still open: ' . $f['behind']);

echo "2. Never more than the order needs\n";
$prog2 = ['op' => [1 => [3 => [9 => 700, 10 => 700, 11 => 700, 12 => 650]]]];
$f2 = zp_line_flow($line, $prog2);
ok($f2['stages'][0]['done'] == 600 && $f2['pct'] == 100.0, 'over-booking is capped at what is needed: 100%');
ok($f2['behind'] === '', 'a finished line waits on nothing');

echo "3. A set: every part counts\n";
$GLOBALS['PARTS'][9] = [['id' => 3, 'part_name' => 'Pillow Cover'], ['id' => 5, 'part_name' => 'Sheet']];
$GLOBALS['OPS'][5] = [['id' => 20, 'stage_id' => 1, 'stage' => 'Cutting'], ['id' => 21, 'stage_id' => 3, 'stage' => 'Packing']];
$GLOBALS['PER'] = [3 => 2, 5 => 1];          // two pillow covers and one sheet per set
$set = ['item_id' => 2, 'product_id' => 9, 'ordered_qty' => 100];
$f3 = zp_line_flow($set, ['op' => [2 => [3 => [9 => 200], 5 => [20 => 50]]]]);
ok($f3['stages'][0]['need'] == 300 && $f3['stages'][0]['done'] == 250, 'cutting needs 200 covers + 100 sheets; 250 done');
ok(!isset($f3['stages'][1]['need']) || $f3['stages'][1]['need'] == 200, 'stitching counts only the part that is stitched');
ok($f3['behind'] === 'Sheet (Cutting)', 'the slowest part at the earliest open stage: ' . $f3['behind']);

echo "4a. Work already booked protects its order line (22 Nov 2026)\n";
eval(lift($src, 'zp_line_min_qty'));
function db() { throw new RuntimeException('no db'); }
/* pillow: 1 per set on a Single line, 2 on a Double — zp_pieces_needed() is the stub above (PER) */
$GLOBALS['PER'] = [3 => 2];
[$mn, $wy] = zp_line_min_qty(['product_id' => 6, 'ordered_qty' => 1500], ['ops' => [3 => [9 => 2000, 10 => 600]], 'set' => []]);
ok($mn == 1000.0, '2,000 pillows cut at 2 per set: the line cannot go below 1,000 sets, got ' . $mn);
ok(str_contains($wy, '2,000') && str_contains($wy, '2 per set'), 'and it says why: ' . $wy);
$GLOBALS['PER'] = [3 => 1];
[$mn] = zp_line_min_qty(['product_id' => 6, 'ordered_qty' => 1500], ['ops' => [3 => [9 => 2000]], 'set' => []]);
ok($mn == 2000.0, '2,000 covers at 1 per set: at least 2,000 sets (the row 49 case), got ' . $mn);
$pf = file_get_contents(__DIR__ . '/../public_html/proforma.php');
ok(strpos($pf, '$gBad = zp_line_change_problems($pfid, $gRows);') < strpos($pf, 'UPDATE proforma_invoices SET pi_no=?'), 'the proforma save checks booked work BEFORE writing anything');
ok(substr_count($pf, 'zp_line_change_problems($pfid, $gRows)') === 2, 'the CSV import is checked the same way');
ok(str_contains($pf, "button[title=\"Remove this line\"]") && str_contains($pf, 'pfBookedProblems()'), 'the screen warns before Save, so nothing typed is lost');
ok(str_contains($src, "cannot be removed") && str_contains($src, 'the product cannot change') && str_contains($src, 'the size cannot change'), 'a booked line cannot be removed or change product or size');
ok(str_contains($src, "'over' => \$over"), 'Order Status flags any line booked beyond what it needs');

echo "4. The pages — Order Status now lives in Production Reports (owner, 29 Nov 2026)\n";
$od = file_get_contents(__DIR__ . '/../public_html/includes/zp_order_detail.php');
$pr = file_get_contents(__DIR__ . '/../public_html/production_reports.php');
$js = file_get_contents(__DIR__ . '/../public_html/assets/js/zprep.js');
ok(!file_exists(__DIR__ . '/../public_html/production_orders.php'), 'the separate Order Status page is gone');
foreach (['includes/menu.php', 'proforma.php', 'production_dashboard.php', 'production_amend.php', 'assets/js/zprep.js'] as $f)
    ok(!str_contains(file_get_contents(__DIR__ . '/../public_html/' . $f), 'production_orders.php'), "  and nothing links to it: $f");
ok(!preg_match('/\\b(INSERT|UPDATE|DELETE)\\b/i', preg_replace('!/\*.*?\*/!s', '', $od)), 'the order panel writes nothing');
ok(str_contains($pr, "if ((\$_GET['json'] ?? '') === '1' && (int)(\$_GET['order'] ?? 0) > 0) {") && str_contains($pr, 'JSON_HEX_TAG | JSON_HEX_AMP'), 'one order is fetched only when it is opened, and cannot close a script tag');
ok(str_contains($pr, "if (!is_admin() && !is_colleague() && !is_production_staff())"), 'the same people as before may open it');
ok(str_contains($pr, "\$D['openOrder'] = max(0, (int)(\$_GET['order'] ?? 0));"), 'old ?order= links open the order panel');
ok(str_contains($js, "if (g.nolink) return 'nolink'; if (!g.last) return 'new'; if (g.pct >= 99.95) return 'done';"), 'status: not started / in progress / stalled (7 days) / done, as before');
$db = file_get_contents(__DIR__ . '/../public_html/production_dashboard.php');
ok(str_contains($db, '.zd-wrap table.zp-t{min-width:0}'), 'the dashboard tables fit their cards');

echo "8. Work summary and show / hide (owner, 22 Nov 2026)\n";
ok(substr_count($od, 'FROM zp_entries e') === 1 && str_contains($od, "WHERE e.status='active' AND e.proforma_id=?"), 'the work summary is ONE grouped query for the order');
ok(str_contains($od, "if (\$money) { \$row['r'] = round((float)\$r['r'], 2); \$row['a'] = round((float)\$r['a'], 2); }"), '  rate and wages are only sent to people allowed to see them');
ok(str_contains($js, "(by[lvl] === 'o' ? plan(e[1][0]) : '')"), 'planned · left shows on operation rows only');
ok(str_contains($js, "Wr.forEach(function (r) { var k = (r.t + '|' + r.o + '|' + r.s).toLowerCase(); OPDONE[k]"), '  and counts every booking on that operation, not the filtered ones');
ok(str_contains($od, 'LEFT JOIN zp_line_set_ops lo ON lo.id = e.op_id AND e.op_kind = \'line\''), 'set work copied onto an order line is named too');
ok(str_contains($js, ".noparts .opp{display:none}") || str_contains(file_get_contents(__DIR__ . '/../public_html/assets/css/zprep.css'), '.zpr .noparts .opp{display:none}'), 'the per-part lines are hidden until Show parts is ticked');
ok(str_contains($js, "store('zpr_ord_parts'") && str_contains($js, "store('zo_ws_by'"), 'the chosen view is remembered in this browser');
echo "\n$P passed, $F failed\n";
exit($F ? 1 : 0);
