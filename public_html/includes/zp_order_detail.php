<?php
/*
  ONE ORDER, IN DETAIL — the order panel of Production Reports
  ============================================================
  Owner, 29 Nov 2026: "remove production_orders.php … this report already
  have in production_reports.php". Order Status was merged into Reports:
  its list became Finished products › By order (with Status and Last work),
  and its one-order page became this panel. The figures are the ones Order
  Status showed — the same zp_order_status() and the same queries, moved here:

    header   PI, customer, status, ordered, first / last day worked, wages
    stages   pieces through EVERY operation of each stage / pieces needed
    lines    size × stage, each part on its own, sets made, waiting on, extra
    work     every booking, grouped by day, worker, operation and rate
             (grouping, search and the Excel file are done in the browser)
    plan     what each part needs at each stage on the whole order, so an
             operation row can say "planned · left"
    days     pieces per stage per day

  Asked for only when somebody opens an order (?order=ID&json=1), so the
  Reports page itself carries none of it. Read only — nothing here writes.
  Money (rates, wages) only for logins allowed to see rates.
*/

function zpo_detail(int $pfId, bool $money): array {
    zp_ensure_schema();
    $all = zp_order_status($pfId);
    $O = $all[$pfId] ?? null;
    if (!$O) return ['ok' => false, 'error' => 'That order is not switched on for production.'];

    $days = [];
    try {
        $st = db()->prepare("SELECT entry_date d, stage, SUM(qty) q, SUM(amount) w FROM zp_entries
                             WHERE status='active' AND proforma_id=? GROUP BY entry_date, stage ORDER BY entry_date");
        $st->execute([$pfId]);
        foreach ($st->fetchAll() as $r) {
            $days[$r['d']] ??= ['d' => $r['d'], 'st' => [], 'w' => 0.0];
            $days[$r['d']]['st'][(string)$r['stage']] = round((float)$r['q'], 2);
            $days[$r['d']]['w'] += $money ? (float)$r['w'] : 0;
        }
    } catch (Throwable $e) {}

    $work = [];
    try {
        $st = db()->prepare("SELECT e.entry_date d, e.worker_id wid, COALESCE(w.worker_name, CONCAT('Worker #', e.worker_id)) wn,
                                    COALESCE(p.name, CONCAT('Product #', e.product_id)) pn, COALESCE(e.op_kind,'part') k,
                                    COALESCE(pt.part_name, IF(COALESCE(e.op_kind,'part')='part', CONCAT('Part #', e.part_id), 'Set work')) ptn,
                                    e.op_id oid, COALESCE(CASE COALESCE(e.op_kind,'part') WHEN 'part' THEN o.operation_name WHEN 'line' THEN lo.operation_name ELSE so.operation_name END, CONCAT('Operation #', e.op_id)) opn,
                                    COALESCE(e.stage, '') st, e.rate_applied r, SUM(e.qty) q, SUM(e.amount) a, COUNT(*) n
                             FROM zp_entries e
                             LEFT JOIN zp_workers w   ON w.id  = e.worker_id
                             LEFT JOIN products p     ON p.id  = e.product_id
                             LEFT JOIN zp_parts pt    ON pt.id = e.part_id
                             LEFT JOIN zp_part_ops o  ON o.id  = e.op_id AND COALESCE(e.op_kind,'part') = 'part'
                             LEFT JOIN zp_set_ops so  ON so.id = e.op_id AND e.op_kind = 'set'
                             LEFT JOIN zp_line_set_ops lo ON lo.id = e.op_id AND e.op_kind = 'line'
                             WHERE e.status='active' AND e.proforma_id=?
                             GROUP BY e.entry_date, e.worker_id, e.product_id, e.part_id, e.op_kind, e.op_id, e.stage, e.rate_applied
                             ORDER BY e.entry_date");
        $st->execute([$pfId]);
        foreach ($st->fetchAll() as $r) {
            $row = ['d' => $r['d'], 'w' => (string)$r['wn'], 'p' => (string)$r['pn'], 't' => (string)$r['ptn'],
                    'o' => (string)$r['opn'], 's' => (string)$r['st'], 'q' => round((float)$r['q'], 2), 'n' => (int)$r['n']];
            if ($money) { $row['r'] = round((float)$r['r'], 2); $row['a'] = round((float)$r['a'], 2); }
            $work[] = $row;
        }
    } catch (Throwable $e) {}

    /* what each part needs at each stage, over the whole order — an
       operation's "left" is this minus what that operation has done */
    $planned = [];
    foreach ($O['lines'] as $l)
        foreach ($l['pp'] ?? [] as $pos => $byPart)
            foreach ($byPart as $pn => [$need]) {
                $k = mb_strtolower($pn) . '|' . mb_strtolower((string)($O['stages'][$pos]['name'] ?? ''));
                $planned[$k] = ($planned[$k] ?? 0) + (float)$need;
            }

    /* the proforma line's own description */
    $desc = [];
    $ids = array_column($O['lines'], 'item');
    if ($ids) {
        try {
            $q = db()->prepare("SELECT id, description FROM proforma_items WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
            $q->execute($ids); $desc = $q->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (Throwable $e) {}
    }

    $stages = [];
    foreach ($O['stages'] as $pos => $sg) $stages[] = ['pos' => (int)$pos, 'name' => (string)$sg['name'], 'need' => round((float)$sg['need'], 2), 'done' => round((float)$sg['done'], 2)];
    $lines = [];
    foreach ($O['lines'] as $l) {
        $st = []; $pp = [];
        foreach ($l['stages'] as $pos => $sg) $st[(string)$pos] = [round((float)$sg['need'], 2), round((float)$sg['done'], 2)];
        foreach ($l['pp'] ?? [] as $pos => $byPart) foreach ($byPart as $pn => [$need, $thr]) $pp[(string)$pos][] = [(string)$pn, round((float)$need, 2), round((float)$thr, 2)];
        $over = [];
        foreach ($l['over'] ?? [] as $what => $extra) $over[] = [(string)$what, round((float)$extra, 2)];
        $lines[] = ['item' => (int)$l['item'], 'product' => (string)$l['product'], 'size' => trim((string)$l['size']),
                    'desc' => trim((string)($desc[(int)$l['item']] ?? '')), 'ordered' => (float)$l['ordered'],
                    'st' => (object)$st, 'pp' => (object)$pp, 'set' => (bool)$l['is_set'], 'sets' => (float)$l['sets'],
                    'pct' => (float)$l['pct'], 'behind' => (string)$l['behind'], 'over' => $over];
    }
    return ['ok' => true, 'id' => $pfId, 'pi' => (string)$O['pi_no'], 'cust' => (string)$O['customer'], 'status' => (string)$O['status'],
            'ordered' => (float)$O['ordered'], 'pct' => (float)$O['pct'], 'sets' => (float)($O['sets'] ?? 0),
            'first' => (string)$O['first'], 'last' => (string)$O['last'],
            'wages' => $money ? round((float)$O['wages'], 2) : 0, 'pcs' => round((float)$O['pcs'], 2),
            'stages' => $stages, 'lines' => $lines, 'work' => $work, 'plan' => (object)$planned, 'days' => array_values($days), 'money' => $money,
            'rates' => function_exists('is_admin') && (is_admin() || is_colleague())];
}

/* Status and last day worked for every order switched on — for Finished
   products › By order (the list Order Status used to be). One query. */
function zpo_order_meta(): array {
    $o = [];
    try {
        foreach (db()->query("SELECT pf.id, pf.pi_no, pf.customer_name, MAX(e.entry_date) l, MIN(e.entry_date) f
                              FROM proforma_invoices pf LEFT JOIN zp_entries e ON e.proforma_id = pf.id AND e.status='active'
                              WHERE pf.production_enabled = 1 GROUP BY pf.id, pf.pi_no, pf.customer_name")->fetchAll() as $r)
            $o[(string)(int)$r['id']] = ['pi' => (string)$r['pi_no'], 'cust' => (string)($r['customer_name'] ?? ''), 'last' => (string)($r['l'] ?? ''), 'first' => (string)($r['f'] ?? '')];
    } catch (Throwable $e) {}
    return $o;
}
