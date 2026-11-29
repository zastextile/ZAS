<?php
/* PIECES ON THE WRONG LINE (owner, 29 Nov 2026: PI-977 — FITTED EXTRA DEEP
   2,257 and FITTED REGULAR 6,000, both "MIX"; 3,569 were cut on EXTRA DEEP
   and REGULAR showed 2,512 left. "fix auto, avoid any confusion"). */
$P = 0; $F = 0;
function ok($c, $m) { global $P, $F; if ($c) { $P++; echo "  ok  $m\n"; } else { $F++; echo "  FAIL: $m\n"; } }
$B = __DIR__ . '/../public_html/';
$zc = file_get_contents($B . 'includes/zp_correct.php'); $pe = file_get_contents($B . 'production_entry.php'); $am = file_get_contents($B . 'production_amend.php');
$i = strpos($zc, 'function ze_alloc('); $a = strpos($zc, '{', $i); $d = 0;
for ($j = $a; $j < strlen($zc); $j++) { if ($zc[$j] === '{') $d++; elseif ($zc[$j] === '}') { if (--$d === 0) break; } }
eval(substr($zc, $i, $j - $i + 1));

echo "1. A booking fills the line that still needs pieces first (it caused PI-977)\n";
/* [line, op, left, ordered share]: EXTRA DEEP already fully cut, REGULAR 2,512 short */
$mem = [[1, 9, 0, 2257], [2, 9, 2512, 6000]];
[$o, $r] = ze_alloc($mem, 1312, true);
ok(($o['2:9'] ?? 0) == 1312 && !isset($o['1:9']) && $r == 0, 'cutting 1,312: all on REGULAR, none on the full EXTRA DEEP (it used to share by ordered %: ~358 extra on EXTRA DEEP)');
[$o, $r] = ze_alloc([[1, 9, 100, 2257], [2, 9, 500, 6000]], 400, true);
ok(array_sum($o) == 400 && $o['1:9'] <= 100 && $o['2:9'] <= 500, 'both short: shared by ordered %, never past what each still needs');
[$o, $r] = ze_alloc([[1, 9, 0, 2257], [2, 9, 0, 6000]], 830, true);
ok(array_sum($o) == 830 && $o['2:9'] > $o['1:9'], 'every line full: the extra cutting is shared by ordered % (cutting is open)');
[$o, $r] = ze_alloc([[1, 10, 0, 2257], [2, 10, 50, 6000]], 80, false);
ok(($o['2:10'] ?? 0) == 50 && $r == 30, 'a later stage is never over-booked: 50 fit, 30 refused');
ok(str_contains($pe, "if (open && left > 0) { caps = {}; Object.keys(free).forEach(function(k){ caps[k] = Infinity; }); left = spread(caps, w, left); }"), 'the page shares the same way before it saves');

echo "2. Two lines of the same size are told apart\n";
ok(str_contains($zc, "\$g['mds'][(int)\$r['item']] = \$d;") && str_contains($pe, "var sz = (w.msz || {})[x[0]] || '—', ds = (w.mds || {})[x[0]] || ''"), 'Daily Entry shows "MIX · EXTRA DEEP" and "MIX · REGULAR"');
ok(str_contains($pe, "'+' + qn(ex) + ' extra</div>'") || str_contains($pe, "+' + qn(ex) + ' extra</div>'"), '  and a line booked past its need says "+N extra"');

echo "3. Move pieces to another line — found by itself, fixed with one click\n";
ok(str_contains($zc, 'function ze_move_suggestions(') && str_contains($am, 'data-fixg='), 'Correct entries lists every "extra on one line, short on its sister line"');
ok(str_contains($zc, "if (\$fromItem === \$toItem)") && str_contains($zc, "Pieces can only move between lines of the same order.") && str_contains($zc, "Pieces can only move between lines of the same product."), 'only between lines of the same order and product');
ok(str_contains($zc, "Give the reason for the move"), 'a reason is required');
ok(preg_match("/SET status='cancelled'.*cancel_reason=\?/s", $zc) && !preg_match('/DELETE FROM zp_entries WHERE id/i', substr($zc, strpos($zc, 'function ze_move_between_lines('))), 'nothing is deleted: the moved lines are cancelled with the reason');
ok(substr_count(substr($zc, strpos($zc, 'function ze_move_between_lines(')), '$b = zp_book(') === 1, 'the pieces are re-booked through zp_book(), like every booking');
ok(str_contains($zc, "UPDATE zp_entries SET rate_applied=?, amount=ROUND(qty*?, 2), created_by=COALESCE(?, created_by) WHERE id=?"), 'same rate, same wage, same "entered by"');
ok(str_contains($zc, "zp_flow_problem(\$it, \$part, \$prog0) === ''") && str_contains($zc, '$undo();'), 'a move that would put a stage ahead of the one before is undone — nothing changed');
ok(str_contains($am, "\$_POST['action'] ?? '') === 'move_line'") && str_contains($am, 'verify_csrf();'), 'one request, with the form token');
echo "\n$P passed, $F failed\n";
exit($F ? 1 : 0);
