<?php
/*
  CUSTOMER PORTAL — what the B2B website may show each customer.
  ==============================================================

  Pick a customer, switch each record On or Off. Only what is On (and still
  passes the rules: locked invoice, non-draft proforma, final + latest
  customer document) is ever sent to the website by portal_api.php.

  Tabs: Proformas | Invoices & packing lists | Documents | Container tracking |
        Courier parcels | Statement | History

  PORTAL LINES. Under an invoice or proforma, "Portal lines" lets staff give a
  line the name this buyer knows it by, a different price, and a quantity on
  the SAFE SIDE only (the same or less than the real one, never more) — for
  the portal only. The invoice itself, its print for staff and every report
  keep the app's own; nothing is written back. The packing list keeps its
  real cartons and pieces.

  Every change goes to the app's audit log (section "portal"). Access: admin,
  or the "Customer portal sharing" tick box in User Access (v = look,
  u = change).
*/
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/inventory.php';
require_once __DIR__ . '/includes/parties.php';
require_once __DIR__ . '/includes/export.php';
require_once __DIR__ . '/includes/portal.php';
require_login();
if (is_staff() || is_production_staff() || !portal_can_view_page()) { http_response_code(403); exit('Not permitted.'); }
pty_ensure_schema();
exp_ensure_schema();
portal_ensure_schema();

$canEdit = portal_can_share();
$uid = (int)(current_user()['id'] ?? 0);
$TABS = ['pf' => 'Proformas', 'inv' => 'Invoices & packing lists', 'doc' => 'Documents', 'trk' => 'Container tracking',
         'par' => 'Courier parcels', 'stm' => 'Statement', 'his' => 'History'];
$P = (int)($_GET['party'] ?? $_POST['party'] ?? 0);
$tab = (string)($_GET['tab'] ?? $_POST['tab'] ?? 'inv');
if (!isset($TABS[$tab])) $tab = 'inv';
$back = function (string $msg = '', string $err = '', string $anchor = '') use (&$P, &$tab) {
    if ($msg !== '') $_SESSION['flash'] = $msg;
    if ($err !== '') $_SESSION['error'] = $err;
    redirect('portal_share.php?party=' . $P . '&tab=' . $tab . (isset($_POST['q']) && $_POST['q'] !== '' ? '&q=' . rawurlencode((string)$_POST['q']) : '') . ($anchor !== '' ? '#' . $anchor : ''));
};

/* ================================================================ POST */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (!$canEdit) { http_response_code(403); exit('No permission to change the customer portal.'); }
    if (!portal_party($P)) $back('', 'Pick an active customer first.');
    $a = (string)($_POST['action'] ?? '');
    $anchor = preg_replace('/[^a-z0-9_-]/i', '', (string)($_POST['anchor'] ?? ''));
    try {
        if ($a === 'share') {
            $type = (string)$_POST['type']; $id = (int)$_POST['id'];
            $rates = isset($_POST['rates']) ? ((string)$_POST['rates'] === '1') : null;
            $on = (string)($_POST['on'] ?? '') === '1';
            if ($rates !== null && !isset($_POST['on'])) {                 // the rates switch alone: keep the share as it is
                $cur = portal_share_row($type, $id);
                $on = $cur && (int)$cur['is_shared'] === 1 && (int)$cur['party_id'] === $P;
                if (!$on) $back('', 'Switch the record on first, then choose rates.', $anchor);
            }
            $err = portal_set_share($type, $id, $P, $on, $rates, $uid);
            $err === '' ? $back($on ? 'Shared with the customer.' : 'No longer shared.', '', $anchor) : $back('', $err, $anchor);
        }
        if ($a === 'rates_all') {
            $on = (string)($_POST['on'] ?? '') === '1';
            $n = portal_set_rates_all($P, $on, $uid);
            $back(($on ? 'Rates shown' : 'Rates hidden') . " on all this customer's invoices, packing lists and proformas ($n changed).", '', $anchor);
        }
        if ($a === 'bulk_docs') {
            $sid = (int)$_POST['shipment_id'];
            $n = 0; $skip = 0;
            $st = db()->prepare("SELECT d.id FROM shipment_documents d WHERE d.shipment_id = ? AND d.is_archived = 0 AND d.superseded_by IS NULL");
            $st->execute([$sid]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $did) {
                $d = portal_document((int)$did);
                if (!portal_document_ok($d)) { $skip++; continue; }
                $s = portal_share_row('document', (int)$did);
                if ($s && (int)$s['is_shared'] === 1) continue;
                portal_set_share('document', (int)$did, $P, true, null, $uid, 'bulk') === '' ? $n++ : $skip++;
            }
            $back("Shared $n document" . ($n === 1 ? '' : 's') . ($skip ? " · $skip skipped (internal, draft or old version)" : '') . '.', '', $anchor);
        }
        if ($a === 'override') {
            $type = (string)$_POST['type'];
            $ids = (array)($_POST['item_id'] ?? []); $names = (array)($_POST['pname'] ?? []); $rates = (array)($_POST['prate'] ?? []); $qtys = (array)($_POST['pqty'] ?? []);
            $errs = [];
            foreach ($ids as $i => $iid) { $e = portal_save_override($type, (int)$iid, (string)($names[$i] ?? ''), (string)($rates[$i] ?? ''), $uid, (string)($qtys[$i] ?? '')); if ($e !== '') $errs[] = $e; }
            $errs ? $back('', implode(' ', array_unique($errs)), $anchor) : $back('Portal lines saved. The ' . ($type === 'invoice' ? 'invoice' : 'proforma') . ' itself is unchanged.', '', $anchor);
        }
        if ($a === 'event') {
            $cid = (int)$_POST['container_id'];
            $st = db()->prepare("SELECT c.id, c.shipment_id FROM shipment_containers c JOIN shipments s ON s.id = c.shipment_id WHERE c.id = ?");
            $st->execute([$cid]);
            $c = $st->fetch(PDO::FETCH_ASSOC);
            if (!$c) $back('', 'Container not found.', $anchor);
            $at = strtotime((string)$_POST['event_at']) ?: time();
            $status = mb_substr(trim((string)$_POST['status']), 0, 40);
            $loc = mb_substr(trim((string)$_POST['location']), 0, 190);
            $note = mb_substr(trim((string)$_POST['note']), 0, 255);
            if ($status === '') $back('', 'Give the event a status.', $anchor);
            $vis = isset($_POST['visible']) ? 1 : 0;
            db()->prepare("INSERT INTO portal_track_events (subject_type, subject_id, shipment_id, event_at, status, location, note, visible, created_by, created_at) VALUES ('container', ?, ?, ?, ?, ?, ?, ?, ?, " . portal_sqlnow() . ")")
                ->execute([$cid, (int)$c['shipment_id'], date('Y-m-d H:i:s', $at), $status, $loc ?: null, $note ?: null, $vis, $uid]);
            /* the Logistics screen's own "last event" follows (values only) */
            $ev = mb_substr($status . ($note !== '' ? ' — ' . $note : ''), 0, 190);
            $u = db()->prepare("UPDATE shipment_logistics SET last_event = ?, last_location = ?, tracking_updated_at = " . portal_sqlnow() . " WHERE shipment_id = ?");
            $u->execute([$ev, $loc ?: null, (int)$c['shipment_id']]);
            if ($u->rowCount() === 0) {
                try { db()->prepare("INSERT INTO shipment_logistics (shipment_id, last_event, last_location, tracking_updated_at) VALUES (?, ?, ?, " . portal_sqlnow() . ")")
                          ->execute([(int)$c['shipment_id'], $ev, $loc ?: null]); } catch (Throwable $e) { /* the row is there: nothing changed */ }
            }
            portal_audit((int)$c['shipment_id'], 'track.container', "container #$cid", '', "$status · $loc" . ($vis ? '' : ' (hidden)'));
            $back('Event added.', '', $anchor);
        }
        if ($a === 'event_visible') {
            $eid = (int)$_POST['event_id'];
            $st = db()->prepare("SELECT * FROM portal_track_events WHERE id = ?");
            $st->execute([$eid]);
            $ev = $st->fetch(PDO::FETCH_ASSOC);
            if ($ev) {
                db()->prepare("UPDATE portal_track_events SET visible = 1 - visible WHERE id = ?")->execute([$eid]);
                portal_audit($ev['shipment_id'] ? (int)$ev['shipment_id'] : null, 'track.visible', $ev['subject_type'] . " event #$eid", (int)$ev['visible'] ? 'visible' : 'hidden', (int)$ev['visible'] ? 'hidden' : 'visible');
            }
            $back('Saved.', '', $anchor);
        }
        if ($a === 'parcel_save') {
            $id = (int)($_POST['parcel_id'] ?? 0);
            $kind = (string)$_POST['kind'];
            if (!isset(PORTAL_PARCEL_KINDS[$kind])) $kind = 'other';
            $url = trim((string)$_POST['tracking_url']);
            if ($url !== '' && !preg_match('~^https?://~i', $url)) $back('', 'The tracking link must start with https://', $anchor);
            $d = fn($k) => ($v = trim((string)($_POST[$k] ?? ''))) !== '' && strtotime($v) ? date('Y-m-d', strtotime($v)) : null;
            $sid = (int)($_POST['shipment_id'] ?? 0) ?: null;
            $pid = (int)($_POST['proforma_id'] ?? 0) ?: null;
            $vals = [$kind, mb_substr(trim((string)$_POST['contents']), 0, 255), mb_substr(trim((string)$_POST['courier']), 0, 60), mb_substr(trim((string)$_POST['awb_no']), 0, 80),
                     $url !== '' ? mb_substr($url, 0, 255) : null, $d('sent_on'), $d('eta'), $sid, $pid];
            if ($id > 0) {
                $st = db()->prepare("SELECT * FROM portal_parcels WHERE id = ? AND party_id = ?");
                $st->execute([$id, $P]);
                $old = $st->fetch(PDO::FETCH_ASSOC);
                if (!$old) $back('', 'Parcel not found.', $anchor);
                db()->prepare("UPDATE portal_parcels SET kind = ?, contents = ?, courier = ?, awb_no = ?, tracking_url = ?, sent_on = ?, eta = ?, shipment_id = ?, proforma_id = ?, updated_by = ?, updated_at = " . portal_sqlnow() . " WHERE id = ?")
                    ->execute(array_merge($vals, [$uid, $id]));
                portal_audit($sid, 'parcel.edit', "parcel #$id → party #$P", array_intersect_key($old, array_flip(['kind', 'contents', 'courier', 'awb_no', 'sent_on', 'eta'])),
                             ['kind' => $vals[0], 'contents' => $vals[1], 'courier' => $vals[2], 'awb_no' => $vals[3], 'sent_on' => $vals[5], 'eta' => $vals[6]]);
                $back('Parcel saved.', '', $anchor);
            }
            db()->prepare("INSERT INTO portal_parcels (kind, contents, courier, awb_no, tracking_url, sent_on, eta, shipment_id, proforma_id, party_id, is_shared, status, created_by, updated_by, created_at, updated_at)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'booked', ?, ?, " . portal_sqlnow() . ", " . portal_sqlnow() . ")")
                ->execute(array_merge($vals, [$P, isset($_POST['share']) ? 1 : 0, $uid, $uid]));
            $nid = (int)db()->lastInsertId();
            portal_audit($sid, 'parcel.add', "parcel #$nid → party #$P", '', ['kind' => $kind, 'courier' => $vals[2], 'awb_no' => $vals[3], 'shared' => isset($_POST['share'])]);
            $back('Parcel added.', '', 'parcel-' . $nid);
        }
        if ($a === 'parcel_event') {
            $id = (int)$_POST['parcel_id'];
            $st = db()->prepare("SELECT * FROM portal_parcels WHERE id = ? AND party_id = ?");
            $st->execute([$id, $P]);
            $p = $st->fetch(PDO::FETCH_ASSOC);
            if (!$p) $back('', 'Parcel not found.', $anchor);
            $status = (string)$_POST['status'];
            if (!isset(PORTAL_PARCEL_STATUS[$status])) $back('', 'Pick a status.', $anchor);
            $at = strtotime((string)$_POST['event_at']) ?: time();
            $loc = mb_substr(trim((string)$_POST['location']), 0, 190);
            $note = mb_substr(trim((string)$_POST['note']), 0, 255);
            $vis = isset($_POST['visible']) ? 1 : 0;
            db()->prepare("INSERT INTO portal_track_events (subject_type, subject_id, shipment_id, event_at, status, location, note, visible, created_by, created_at) VALUES ('parcel', ?, ?, ?, ?, ?, ?, ?, ?, " . portal_sqlnow() . ")")
                ->execute([$id, $p['shipment_id'], date('Y-m-d H:i:s', $at), $status, $loc ?: null, $note ?: null, $vis, $uid]);
            if ($vis) {
                db()->prepare("UPDATE portal_parcels SET status = ?, last_event = ?, last_location = ?, delivered_on = ?, updated_by = ?, updated_at = " . portal_sqlnow() . " WHERE id = ?")
                    ->execute([$status, mb_substr(PORTAL_PARCEL_STATUS[$status] . ($note !== '' ? ' — ' . $note : ''), 0, 190), $loc ?: null,
                               $status === 'delivered' ? date('Y-m-d', $at) : $p['delivered_on'], $uid, $id]);
            }
            portal_audit($p['shipment_id'] ? (int)$p['shipment_id'] : null, 'track.parcel', "parcel #$id → party #$P", $p['status'], $status . ($loc !== '' ? " · $loc" : '') . ($vis ? '' : ' (hidden)'));
            $back('Parcel updated.', '', 'parcel-' . $id);
        }
        if ($a === 'parcel_share') {
            $id = (int)$_POST['parcel_id']; $on = (string)$_POST['on'] === '1' ? 1 : 0;
            $st = db()->prepare("SELECT * FROM portal_parcels WHERE id = ? AND party_id = ?");
            $st->execute([$id, $P]);
            $p = $st->fetch(PDO::FETCH_ASSOC);
            if (!$p) $back('', 'Parcel not found.', $anchor);
            db()->prepare("UPDATE portal_parcels SET is_shared = ?, updated_by = ?, updated_at = " . portal_sqlnow() . " WHERE id = ?")->execute([$on, $uid, $id]);
            portal_audit($p['shipment_id'] ? (int)$p['shipment_id'] : null, 'share.parcel', "parcel #$id → party #$P", (int)$p['is_shared'] ? 'shared' : 'off', $on ? 'shared' : 'off');
            $back($on ? 'Parcel shared.' : 'Parcel no longer shared.', '', 'parcel-' . $id);
        }
        $back('', 'Unknown action.');
    } catch (Throwable $e) {
        error_log('portal_share: ' . $e->getMessage());
        $back('', 'Could not save: ' . $e->getMessage(), $anchor);
    }
}

/* ================================================================ READ */
$customers = pty_customers();
$party = $P ? portal_party($P) : null;
if (!$party) $P = 0;

/* share rows: [type][id] => row */
$S = [];
$loadShares = function (string $type, array $ids) use (&$S) {
    if (!$ids) return;
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = db()->prepare("SELECT * FROM portal_shares WHERE entity_type = ? AND entity_id IN ($in)");
    $st->execute(array_merge([$type], array_values($ids)));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $S[$type][(int)$r['entity_id']] = $r;
};
$sharedIds = function (array $types) use (&$P): array {
    $in = implode(',', array_fill(0, count($types), '?'));
    $st = db()->prepare("SELECT DISTINCT entity_id FROM portal_shares WHERE party_id = ? AND entity_type IN ($in)");
    $st->execute(array_merge([$P], $types));
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
};

$invoices = $proformas = $docs = [];
$q = trim((string)($_GET['q'] ?? ''));
$unlinked = [];
if ($P) {
    $ids = $sharedIds(['invoice', 'packing', 'tracking']);
    $in = $ids ? ' OR id IN (' . implode(',', $ids) . ')' : '';
    $st = db()->prepare("SELECT id, invoice_no, invoice_date, buyer_name, status, currency, total_amount, party_id, logistics_status FROM shipments WHERE party_id = ?$in ORDER BY invoice_date DESC, id DESC LIMIT 300");
    $st->execute([$P]);
    $invoices = $st->fetchAll(PDO::FETCH_ASSOC);
    $invIds = array_map(fn($r) => (int)$r['id'], $invoices);
    foreach (['invoice', 'packing', 'tracking'] as $t) $loadShares($t, $invIds);

    $ids = $sharedIds(['proforma']);
    $in = $ids ? ' OR pf.id IN (' . implode(',', $ids) . ')' : '';
    $st = db()->prepare("SELECT pf.id, pf.pi_no, pf.pi_date, pf.status, pf.currency, pf.customer_name, pf.party_id, pf.production_enabled, pf.converted_shipment_id, pf.production_status,
                                (SELECT COALESCE(SUM(amount), 0) FROM proforma_items i WHERE i.proforma_id = pf.id) AS total
                           FROM proforma_invoices pf WHERE pf.party_id = ?$in ORDER BY pf.pi_date DESC, pf.id DESC LIMIT 300");
    $st->execute([$P]);
    $proformas = $st->fetchAll(PDO::FETCH_ASSOC);
    $loadShares('proforma', array_map(fn($r) => (int)$r['id'], $proformas));

    if ($invIds) {
        try {
            $in = implode(',', $invIds);
            $docs = db()->query("SELECT d.id, d.shipment_id, d.doc_type_id, d.stage, d.version, d.original_name, d.file_size, d.uploaded_at, d.superseded_by, d.is_archived, m.label AS type_label
                                   FROM shipment_documents d LEFT JOIN exp_masters m ON m.id = d.doc_type_id
                                  WHERE d.shipment_id IN ($in) AND d.is_archived = 0
                                  ORDER BY d.shipment_id DESC, m.sort_order, d.stage, d.version DESC")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) { $docs = []; }
        $loadShares('document', array_map(fn($r) => (int)$r['id'], $docs));
    }
    $loadShares('statement', [$P]);

    /* unlinked: locked invoices / live proformas with no customer, found by the name typed on them */
    if ($q !== '' && in_array($tab, ['inv', 'pf'], true)) {
        $like = '%' . addcslashes($q, '\\%_') . '%';
        if ($tab === 'inv') {
            $st = db()->prepare("SELECT id, invoice_no, invoice_date, buyer_name, status, currency, total_amount, party_id FROM shipments
                                  WHERE (party_id IS NULL OR party_id = 0) AND status = 'approved_locked' AND (buyer_name LIKE ? OR invoice_no LIKE ?) ORDER BY invoice_date DESC LIMIT 50");
            $st->execute([$like, $like]);
            $unlinked = $st->fetchAll(PDO::FETCH_ASSOC);
            foreach (['invoice', 'packing'] as $t) $loadShares($t, array_map(fn($r) => (int)$r['id'], $unlinked));
        } else {
            $st = db()->prepare("SELECT id, pi_no, pi_date, customer_name, status, currency, party_id, production_enabled, converted_shipment_id FROM proforma_invoices
                                  WHERE (party_id IS NULL OR party_id = 0) AND status <> 'draft' AND (customer_name LIKE ? OR pi_no LIKE ?) ORDER BY pi_date DESC LIMIT 50");
            $st->execute([$like, $like]);
            $unlinked = $st->fetchAll(PDO::FETCH_ASSOC);
            $loadShares('proforma', array_map(fn($r) => (int)$r['id'], $unlinked));
        }
    }
}

/* the On/Off switch: one small form; disabled with the reason when a rule says no */
function ps_switch(string $type, int $id, array $S, int $P, string $reason, string $anchor, bool $canEdit, string $label = ''): string {
    $row = $S[$type][$id] ?? null;
    $other = $row && (int)$row['is_shared'] === 1 && (int)$row['party_id'] !== $P;
    $on = $row && (int)$row['is_shared'] === 1 && !$other;
    if ($other) return '<span class="pill grey" title="Switch it off on that customer first">Another customer</span>';
    if (!$on && $reason !== '') return '<span class="pill grey" title="' . e($reason) . '">' . e($reason) . '</span>';
    /* on, but the record no longer passes (an admin unlocked the invoice, a type became internal …):
       the website is NOT sent it — say so, and let staff switch it off */
    $stale = $on && $reason !== '';
    $h = '<form method="post" class="swf">' . csrf_field()
       . '<input type="hidden" name="action" value="share"><input type="hidden" name="party" value="' . $P . '"><input type="hidden" name="tab" value="' . e($GLOBALS['tab']) . '">'
       . '<input type="hidden" name="type" value="' . e($type) . '"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="anchor" value="' . e($anchor) . '">'
       . '<input type="hidden" name="on" value="' . ($on ? '0' : '1') . '">'
       . '<button class="sw ' . ($on && !$stale ? 'on' : '') . '"' . ($canEdit ? '' : ' disabled') . ' title="' . ($stale ? 'Switched on, but not sent: ' . e($reason) . ' — click to switch off' : ($on ? 'Shared — click to stop sharing' : 'Not shared — click to share')) . '" aria-pressed="' . ($on ? 'true' : 'false') . '">'
       . '<i></i><span>' . e($label !== '' ? $label : ($on ? 'On' : 'Off')) . '</span></button></form>'
       . ($stale ? ' <span class="pill amber" title="The website does not receive it while this is so">Not sent: ' . e($reason) . '</span>' : '');
    return $h;
}
function ps_rates(string $type, int $id, array $S, int $P, string $anchor, bool $canEdit): string {
    $row = $S[$type][$id] ?? null;
    if (!$row || (int)$row['is_shared'] !== 1 || (int)$row['party_id'] !== $P) return '<span class="muted">—</span>';
    $on = (int)$row['show_rates'] === 1;
    return '<form method="post" class="swf">' . csrf_field()
         . '<input type="hidden" name="action" value="share"><input type="hidden" name="party" value="' . $P . '"><input type="hidden" name="tab" value="' . e($GLOBALS['tab']) . '">'
         . '<input type="hidden" name="type" value="' . e($type) . '"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="anchor" value="' . e($anchor) . '">'
         . '<input type="hidden" name="rates" value="' . ($on ? '0' : '1') . '">'
         . '<button class="sw ' . ($on ? 'on' : '') . '"' . ($canEdit ? '' : ' disabled') . ' title="' . ($on ? 'Rates shown — click to hide' : 'Rates hidden — click to show') . '"><i></i><span>' . ($on ? 'Rates' : 'No rates') . '</span></button></form>';
}
function ps_money($v, $cur): string { return e(strtoupper((string)$cur)) . ' ' . number_format((float)$v, 2); }

/* the portal-names editor under one invoice or proforma */
function ps_override_box(string $type, int $parentId, int $P, bool $canEdit, string $anchor): string {
    $tbl = $type === 'invoice' ? 'shipment_items' : 'proforma_items';
    $col = $type === 'invoice' ? 'shipment_id' : 'proforma_id';
    $ord = $type === 'invoice' ? 'line_no, id' : 'sort_order, id';
    $rateCol = $type === 'invoice' ? 'rate' : 'unit_price';
    $st = db()->prepare("SELECT * FROM $tbl WHERE $col = ? ORDER BY $ord");
    $st->execute([$parentId]);
    $lines = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$lines) return '';
    $ov = portal_overrides($type, $parentId);
    $n = 0; foreach ($lines as $l) if (portal_override_for($ov, $l, 'product_name')) $n++;
    $h = '<details class="ovr"><summary>Portal lines' . ($n ? ' <span class="pill blue">' . $n . ' changed</span>' : '') . '</summary>'
       . '<p class="muted" style="margin:4px 0 6px">Only the customer portal sees these; the ' . ($type === 'invoice' ? 'invoice' : 'proforma') . ' in this app, its print and every report stay as they are. Portal qty: the same or less than the real qty, never more. Empty = the app’s own.</p>'
       . '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="override"><input type="hidden" name="type" value="' . $type . '">'
       . '<input type="hidden" name="party" value="' . $P . '"><input type="hidden" name="tab" value="' . e($GLOBALS['tab']) . '"><input type="hidden" name="anchor" value="' . e($anchor) . '">'
       . '<div class="xwrap"><table class="xtable ovt"><thead><tr><th>Item in the app</th><th class="num">Qty</th><th class="num">Rate</th><th>Portal name</th><th class="num">Portal qty</th><th class="num">Portal price</th></tr></thead><tbody>';
    foreach ($lines as $l) {
        $o = portal_override_for($ov, $l, 'product_name');
        $h .= '<tr><td>' . e($l['product_name']) . ($type === 'invoice' && trim((string)$l['des_col']) !== '' ? '<div class="muted">' . e($l['des_col']) . '</div>' : '')
            . ($type === 'proforma' && trim((string)$l['size']) !== '' ? '<div class="muted">' . e($l['size']) . '</div>' : '') . '</td>'
            . '<td class="num">' . e(rtrim(rtrim(number_format((float)$l['qty'], 3, '.', ','), '0'), '.')) . ' ' . e((string)$l['unit']) . '</td>'
            . '<td class="num">' . number_format((float)$l[$rateCol], 4) . '</td>'
            . '<td><input type="hidden" name="item_id[]" value="' . (int)$l['id'] . '"><input class="xin" name="pname[]" maxlength="255" value="' . e($o['portal_name'] ?? '') . '" placeholder="same as the app"' . ($canEdit ? '' : ' readonly') . '></td>'
            . '<td class="num"><input class="xin num" name="pqty[]" inputmode="decimal" value="' . e($o && ($o['portal_qty'] ?? null) !== null ? rtrim(rtrim((string)$o['portal_qty'], '0'), '.') : '') . '" placeholder="same" title="The same or less than ' . e(rtrim(rtrim(number_format((float)$l['qty'], 3, '.', ''), '0'), '.')) . '" data-max="' . (float)$l['qty'] . '"' . ($canEdit ? '' : ' readonly') . '></td>'
            . '<td class="num"><input class="xin num" name="prate[]" inputmode="decimal" value="' . e($o && $o['portal_rate'] !== null ? rtrim(rtrim((string)$o['portal_rate'], '0'), '.') : '') . '" placeholder="same"' . ($canEdit ? '' : ' readonly') . '></td></tr>';
    }
    $h .= '</tbody></table></div>' . ($canEdit ? '<div style="margin-top:6px"><button class="xbtn">Save portal lines</button></div>' : '') . '</form></details>';
    return $h;
}

page_header('Customer portal');
flash();
?>
<style>
/* COMPACT, LIKE THE OTHER WORK SCREENS (owner, 5 Dec 2026: "simple … no big free space … like SAP Fiori and
   Oracle Fusion"): hairline panels, 30px rows, normal weights, one accent. Scoped to .psh. */
.psh{--pa:#0a6ed1;--pa-soft:#eaf3fd;--line:#dde2eb;--line2:#eef1f5;--t1:#1d2d3e;--t2:#556b82;--t3:#8396a8;font-size:12.5px;color:var(--t1)}
.psh .phd{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin:0 0 8px}
.psh .phd h1{font-size:16px;font-weight:600;margin:0;color:var(--t1)}
.psh .phd .lead{font-size:11.5px;color:var(--t3);margin:0}
.psh .tb{display:flex;gap:6px;align-items:center;flex-wrap:wrap;background:#fff;border:1px solid var(--line);border-radius:6px;padding:6px 8px;margin-bottom:8px}
.psh .tb .lb{font-size:11px;color:var(--t2);margin-right:2px}
.psh .xcard{background:#fff;border:1px solid var(--line);border-radius:6px;padding:8px 10px;margin-bottom:8px;box-shadow:none}
.psh .xcard h2{font-size:13px;font-weight:600;margin:0 0 6px;color:var(--t1)}
.psh .xin{display:block;width:100%;height:28px;padding:3px 8px;border:1px solid #c5cdd6;border-radius:4px;background:#fff;color:var(--t1);font:inherit;font-size:12.5px;box-sizing:border-box;outline:none}
.psh .xin:focus{border-color:var(--pa);box-shadow:0 0 0 1px var(--pa)}
.psh .xin[readonly]{background:#f5f6f7;color:var(--t2)}
.psh textarea.xin{height:auto}
.psh .xin.num{text-align:right}
.psh .xbtn{display:inline-flex;align-items:center;height:28px;padding:0 12px;border:1px solid var(--pa);border-radius:4px;background:var(--pa);color:#fff;font:inherit;font-size:12.5px;font-weight:500;cursor:pointer;text-decoration:none;white-space:nowrap}
.psh .xbtn.sec{background:#fff;color:var(--pa);border-color:#b8c7d6}
.psh .xbtn.sm{height:24px;padding:0 8px;font-size:11.5px}
.psh .xbtn:hover{filter:brightness(.96)}
.psh .xgrid{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:6px 10px}
.psh .xlabel{display:block;font-size:11px;color:var(--t2)}
.psh .xlabel .xin{margin-top:2px}
.psh .xspan2{grid-column:span 2}
.psh .xwrap{overflow-x:auto}
.psh .xtable{width:100%;border-collapse:collapse;font-size:12.5px}
.psh .xtable th{height:28px;padding:0 8px;text-align:left;font-size:11px;font-weight:500;color:var(--t2);background:#f7f9fa;border-bottom:1px solid var(--line);white-space:nowrap}
.psh .xtable td{height:30px;padding:3px 8px;border-bottom:1px solid var(--line2);vertical-align:middle}
.psh .xtable tbody tr:hover td{background:#f7fafd}
.psh .xtable .num{text-align:right;font-variant-numeric:tabular-nums}
.psh .xtable b,.psh b{font-weight:600}
.psh .xnote{padding:8px 10px;border:1px solid var(--line);border-left:3px solid var(--pa);border-radius:4px;background:#fff;font-size:12px;color:var(--t2)}
.psh .facts{display:flex;flex-wrap:wrap;gap:0;background:#fff;border:1px solid var(--line);border-radius:6px;margin-bottom:8px}
.psh .facts div{padding:5px 12px;border-right:1px solid var(--line2);font-size:11px;color:var(--t2);white-space:nowrap}
.psh .facts div:last-child{border-right:0}
.psh .facts b{display:inline;margin-left:5px;font-size:13px;font-weight:600;color:var(--t1)}
.psh .ptabs{display:flex;gap:0;flex-wrap:wrap;border-bottom:1px solid var(--line);margin:0 0 8px;background:#fff;border-radius:6px 6px 0 0;padding:0 4px}
.psh .ptab{padding:7px 10px 6px;font-size:12.5px;color:var(--t2);text-decoration:none;border-bottom:2px solid transparent;margin-bottom:-1px;white-space:nowrap}
.psh .ptab:hover{color:var(--t1)}
.psh .ptab.on{color:var(--pa);border-bottom-color:var(--pa);font-weight:500}
.psh .swf{display:inline;margin:0}
.psh .sw{display:inline-flex;align-items:center;gap:5px;border:0;background:none;color:var(--t2);padding:0;font:inherit;font-size:11.5px;cursor:pointer;white-space:nowrap}
.psh .sw i{width:24px;height:13px;border-radius:7px;background:#c5cdd6;position:relative;transition:background .15s;flex:none}
.psh .sw i::after{content:'';position:absolute;top:2px;left:2px;width:9px;height:9px;border-radius:50%;background:#fff;transition:left .15s}
.psh .sw.on{color:#107e3e}.psh .sw.on i{background:#107e3e}.psh .sw.on i::after{left:13px}
.psh .sw[disabled]{opacity:.55;cursor:not-allowed}
.psh .pill{display:inline-block;padding:0 6px;line-height:17px;border-radius:3px;font-size:10.5px;font-weight:500;white-space:nowrap}
.psh .pill.grey{background:#eef1f5;color:var(--t2)}.psh .pill.blue{background:var(--pa-soft);color:var(--pa)}.psh .pill.amber{background:#fef3e6;color:#9a5a06}.psh .pill.green{background:#e8f5ec;color:#107e3e}
.psh .muted{color:var(--t3);font-size:11px}
.psh .ovr{margin:2px 0 0}.psh .ovr summary{cursor:pointer;font-size:11px;color:var(--pa)}
.psh .ovt td{height:auto;padding:2px 6px}.psh .ovt .xin{height:24px;font-size:12px}
.psh .ovt td:nth-child(5) .xin,.psh .ovt td:nth-child(6) .xin{width:86px;margin-left:auto}
.psh .ovt .xin.over{border-color:#c92d4b;box-shadow:0 0 0 1px #c92d4b}
.psh .evlist{margin:2px 0 0;padding:0;list-style:none;font-size:11.5px;color:var(--t2)}
.psh .evlist li{padding:1px 0}.psh .evlist li.hid{opacity:.45}
.psh .mini{display:grid;grid-template-columns:150px 140px minmax(120px,1fr) minmax(120px,1fr) auto auto;gap:4px 6px;align-items:end;margin-top:4px}
.psh .mini .xin{height:26px;font-size:12px}
.psh .mini label{font-size:10.5px;color:var(--t2)}
.psh .row{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.psh .cust{display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin:0}
.psh .cust .xin{flex:1 1 260px;width:auto;margin:0}
.psh .sep{border-top:1px solid var(--line2);padding:6px 0}
@media(max-width:760px){.psh .mini{grid-template-columns:1fr 1fr}.psh .xspan2{grid-column:span 1}.psh .tb .xin{width:100%}}
</style>

<div class="zskin psh">
<div class="phd"><h1>Customer portal</h1><p class="lead">What the ZAS website shows each customer — only what is switched on is sent.</p></div>

<form method="get" class="tb" id="custForm">
  <span class="lb">Customer</span>
  <input class="xin" id="custQ" placeholder="Search name or code" autocomplete="off" style="width:190px">
  <select class="xin" name="party" id="custSel" onchange="this.form.submit()" style="width:auto;min-width:260px;flex:1 1 260px;max-width:460px">
    <option value="">— pick a customer —</option>
    <?php foreach ($customers as $c): ?>
      <option value="<?= (int)$c['id'] ?>" <?= (int)$c['id'] === $P ? 'selected' : '' ?>><?= e($c['code']) ?> — <?= e($c['name']) ?><?= !empty($c['country']) ? ' · ' . e($c['country']) : '' ?></option>
    <?php endforeach; ?>
  </select>
  <input type="hidden" name="tab" value="<?= e($tab) ?>">
  <button class="xbtn sec">Open</button>
  <?php if (!$canEdit): ?><span class="muted">View only — ask an admin for “Customer portal sharing” (update) in User Access.</span><?php endif; ?>
</form>

<?php if (!$P): ?>
  <div class="xnote">Pick a customer to see what is shared with them. Customers come from Parties (type Customer or Both).</div>
<?php else:
  /* what the website really receives: switched on AND still passing the rules */
  $cntOn = function (string $t) use ($P) { $n = 0; foreach (portal_shared_ids($t, $P) as $id) if (portal_entity_row($t, $id)) $n++; return $n; };
  $lf = db()->prepare("SELECT MAX(created_at) FROM portal_api_log WHERE party_id = ? AND status_code = 200");
  $lf->execute([$P]); $lastFetch = $lf->fetchColumn();
  $pc = db()->prepare("SELECT COUNT(*) FROM portal_parcels WHERE party_id = ? AND is_shared = 1"); $pc->execute([$P]);
?>
<div class="facts">
  <div>Proformas<b><?= $cntOn('proforma') ?></b></div>
  <div>Invoices<b><?= $cntOn('invoice') ?></b></div>
  <div>Documents<b><?= $cntOn('document') ?></b></div>
  <div>Parcels<b><?= (int)$pc->fetchColumn() ?></b></div>
  <div>Last website fetch<b style="font-size:12px"><?= $lastFetch ? e(date('d M Y H:i', strtotime((string)$lastFetch))) : 'never' ?></b></div>
</div>

<?php
  $rc = db()->prepare("SELECT SUM(show_rates = 1) shown, SUM(show_rates = 0) hidden FROM portal_shares WHERE party_id = ? AND is_shared = 1 AND entity_type IN ('invoice','proforma')");
  $rc->execute([$P]); $rcount = $rc->fetch(PDO::FETCH_ASSOC) ?: ['shown' => 0, 'hidden' => 0];
?>
<div class="tb" style="padding:4px 8px">
  <span class="lb">Rates</span>
  <span class="muted">shown on <?= (int)$rcount['shown'] ?> · hidden on <?= (int)$rcount['hidden'] ?> shared record<?= ((int)$rcount['shown'] + (int)$rcount['hidden']) === 1 ? '' : 's' ?> · new shares start with rates hidden</span>
  <?php if ($canEdit): foreach ([[0, 'Hide rates for all records of this customer'], [1, 'Show rates for all records of this customer']] as [$v, $lbl]): ?>
    <form method="post" class="swf"><?= csrf_field() ?><input type="hidden" name="action" value="rates_all"><input type="hidden" name="party" value="<?= $P ?>"><input type="hidden" name="tab" value="<?= e($tab) ?>">
      <input type="hidden" name="on" value="<?= $v ?>"><button class="xbtn sm sec"<?= $v ? ' onclick="return confirm(\'Show rates and amounts to this customer on every shared invoice and proforma?\')"' : '' ?>><?= e($lbl) ?></button></form>
  <?php endforeach; endif; ?>
</div>

<div class="ptabs">
  <?php foreach ($TABS as $k => $l): ?><a class="ptab <?= $tab === $k ? 'on' : '' ?>" href="portal_share.php?party=<?= $P ?>&amp;tab=<?= $k ?>"><?= e($l) ?></a><?php endforeach; ?>
</div>

<?php if ($tab === 'pf'): ?>
<div class="xcard">
  <h2>Proformas — <?= e($party['name']) ?></h2>
  <?php if (!$proformas): ?><div class="xnote">No proformas for this customer. Older proformas with only a typed name are under “Unlinked records” below.</div><?php else: ?>
  <div class="xwrap"><table class="xtable">
    <thead><tr><th>PI</th><th>Date</th><th>Status</th><th>Production</th><th class="num">Total</th><th>Portal</th><th>Rates</th></tr></thead><tbody>
    <?php foreach ($proformas as $pf): $id = (int)$pf['id']; $anc = 'pf-' . $id; $why = portal_block_reason('proforma', $pf); ?>
      <tr id="<?= $anc ?>"><td><b><?= e($pf['pi_no']) ?></b><?= ($pf['party_id'] ?? null) ? '' : ' <span class="pill amber">unlinked</span>' ?>
            <?php if (empty($why)) echo ps_override_box('proforma', $id, $P, $canEdit, $anc); ?></td>
        <td><?= $pf['pi_date'] ? e(date('d M Y', strtotime($pf['pi_date']))) : '—' ?></td>
        <td><span class="pill grey"><?= e(ucfirst((string)$pf['status'])) ?></span></td>
        <td><?= (int)$pf['production_enabled'] ? '<span class="pill green">' . e(str_replace('_', ' ', (string)($pf['production_status'] ?: 'on'))) . '</span>' : ((int)$pf['converted_shipment_id'] ? '<span class="pill blue">converted</span>' : '<span class="muted">—</span>') ?></td>
        <td class="num"><?= ps_money($pf['total'], $pf['currency']) ?></td>
        <td><?= ps_switch('proforma', $id, $S, $P, $why, $anc, $canEdit) ?></td>
        <td><?= ps_rates('proforma', $id, $S, $P, $anc, $canEdit) ?></td></tr>
    <?php endforeach; ?>
  </tbody></table></div><?php endif; ?>
</div>
<?php endif; ?>

<?php if ($tab === 'inv'): ?>
<div class="xcard">
  <h2>Invoices &amp; packing lists — <?= e($party['name']) ?></h2>
  <?php if (!$invoices): ?><div class="xnote">No invoices for this customer. Older invoices with only a typed buyer name are under “Unlinked records” below.</div><?php else: ?>
  <div class="xwrap"><table class="xtable">
    <thead><tr><th>Invoice</th><th>Date</th><th>Status</th><th class="num">Total</th><th>Invoice</th><th>Packing list</th><th>Rates on PDF</th></tr></thead><tbody>
    <?php foreach ($invoices as $s): $id = (int)$s['id']; $anc = 'inv-' . $id; $why = portal_block_reason('invoice', $s); ?>
      <tr id="<?= $anc ?>"><td><b><?= e($s['invoice_no']) ?></b><?= ($s['party_id'] ?? null) ? '' : ' <span class="pill amber">unlinked</span>' ?>
            <div class="muted"><?= e($s['buyer_name']) ?></div>
            <?php if ($why === '') echo ps_override_box('invoice', $id, $P, $canEdit, $anc); ?></td>
        <td><?= $s['invoice_date'] ? e(date('d M Y', strtotime($s['invoice_date']))) : '—' ?></td>
        <td><span class="pill <?= $why === '' ? 'green' : 'grey' ?>"><?= $why === '' ? 'Locked' : e($why) ?></span></td>
        <td class="num"><?= ps_money($s['total_amount'], $s['currency']) ?></td>
        <td><?= ps_switch('invoice', $id, $S, $P, $why, $anc, $canEdit) ?></td>
        <td><?= ps_switch('packing', $id, $S, $P, $why, $anc, $canEdit) ?></td>
        <td><?= ps_rates('invoice', $id, $S, $P, $anc, $canEdit) ?></td></tr>
    <?php endforeach; ?>
  </tbody></table></div><?php endif; ?>
</div>
<?php endif; ?>

<?php if (in_array($tab, ['inv', 'pf'], true)): ?>
<div class="xcard" id="unlinked">
  <h2>Unlinked records</h2>
  <p class="muted" style="margin:-6px 0 10px">Older <?= $tab === 'inv' ? 'locked invoices' : 'proformas' ?> that only have a typed buyer name. Find them by that name (or the number) and share them with <b><?= e($party['name']) ?></b>. Check the name before you switch one on.</p>
  <form method="get" class="cust">
    <input type="hidden" name="party" value="<?= $P ?>"><input type="hidden" name="tab" value="<?= e($tab) ?>">
    <input class="xin" name="q" value="<?= e($q) ?>" placeholder="Buyer name as typed, or <?= $tab === 'inv' ? 'invoice' : 'PI' ?> number" style="flex:1 1 260px">
    <button class="xbtn sec">Search</button>
  </form>
  <?php if ($q !== ''): ?>
    <?php if (!$unlinked): ?><p class="muted" style="margin-top:10px">Nothing unlinked matches “<?= e($q) ?>”.</p><?php else: ?>
    <div class="xwrap" style="margin-top:10px"><table class="xtable"><tbody>
      <?php foreach ($unlinked as $u): $id = (int)$u['id']; $anc = 'un-' . $id; ?>
        <?php if ($tab === 'inv'): $why = portal_block_reason('invoice', $u); ?>
          <tr id="<?= $anc ?>"><td><b><?= e($u['invoice_no']) ?></b><div class="muted"><?= e($u['buyer_name']) ?></div></td><td><?= $u['invoice_date'] ? e(date('d M Y', strtotime($u['invoice_date']))) : '—' ?></td>
            <td class="num"><?= ps_money($u['total_amount'], $u['currency']) ?></td>
            <td><?= ps_switch('invoice', $id, $S, $P, $why, $anc, $canEdit, 'Invoice') ?></td><td><?= ps_switch('packing', $id, $S, $P, $why, $anc, $canEdit, 'Packing list') ?></td></tr>
        <?php else: $why = portal_block_reason('proforma', $u); ?>
          <tr id="<?= $anc ?>"><td><b><?= e($u['pi_no']) ?></b><div class="muted"><?= e($u['customer_name']) ?></div></td><td><?= $u['pi_date'] ? e(date('d M Y', strtotime($u['pi_date']))) : '—' ?></td>
            <td><span class="pill grey"><?= e(ucfirst((string)$u['status'])) ?></span></td><td><?= ps_switch('proforma', $id, $S, $P, $why, $anc, $canEdit, 'Proforma') ?></td></tr>
        <?php endif; ?>
      <?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($tab === 'doc'):
  /* latest version per invoice / type / stage, with a badge when an older version was shared and this one is not */
  $byShip = [];
  $olderShared = [];
  foreach ($docs as $d) {
      $k = $d['shipment_id'] . ':' . $d['doc_type_id'] . ':' . ($d['stage'] ?? '');
      if (!empty($d['superseded_by'])) { $r = $S['document'][(int)$d['id']] ?? null; if ($r && (int)$r['is_shared'] === 1 && (int)$r['party_id'] === $P) $olderShared[$k] = true; continue; }
      $byShip[(int)$d['shipment_id']][] = $d + ['k' => $k];
  }
  $invById = []; foreach ($invoices as $s) $invById[(int)$s['id']] = $s;
?>
<div class="xcard">
  <h2>Documents — <?= e($party['name']) ?></h2>
  <p class="muted" style="margin:-6px 0 10px">Only the latest final version of a customer document can be shared. Customs, chamber, GD, bank, freight, clearing, transport and commission papers never can. A new version arrives switched off.</p>
  <?php if (!$byShip): ?><div class="xnote">No documents uploaded on this customer’s invoices yet.</div><?php endif; ?>
  <?php foreach ($byShip as $sid => $list): $s = $invById[$sid] ?? null; if (!$s) continue; $anc = 'docs-' . $sid; ?>
    <div id="<?= $anc ?>" style="margin-bottom:14px">
      <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:4px">
        <b><?= e($s['invoice_no']) ?></b><span class="muted"><?= $s['invoice_date'] ? e(date('d M Y', strtotime($s['invoice_date']))) : '' ?></span>
        <?php if ($canEdit): ?>
        <form method="post" class="swf" style="margin-left:auto"><?= csrf_field() ?><input type="hidden" name="action" value="bulk_docs"><input type="hidden" name="party" value="<?= $P ?>"><input type="hidden" name="tab" value="doc">
          <input type="hidden" name="shipment_id" value="<?= $sid ?>"><input type="hidden" name="anchor" value="<?= $anc ?>">
          <button class="xbtn sm sec" title="Skips internal types, drafts and old versions">Share all final customer documents of this invoice</button></form>
        <?php endif; ?>
      </div>
      <div class="xwrap"><table class="xtable">
        <thead><tr><th>Type</th><th>Stage</th><th>Version</th><th>File</th><th>Uploaded</th><th>Portal</th></tr></thead><tbody>
        <?php foreach ($list as $d): $id = (int)$d['id']; $why = portal_block_reason('document', $d);
              $row = $S['document'][$id] ?? null; $isOn = $row && (int)$row['is_shared'] === 1 && (int)$row['party_id'] === $P; ?>
          <tr id="doc-<?= $id ?>"><td><?= e($d['type_label'] ?? '—') ?><?= !$isOn && $why === '' && isset($olderShared[$d['k']]) ? ' <span class="pill amber">new version not shared</span>' : '' ?></td>
            <td><?= e($d['stage'] ? ucfirst($d['stage']) : '—') ?></td><td>V<?= (int)$d['version'] ?></td>
            <td><?= e($d['original_name']) ?><?= $d['file_size'] ? ' <span class="muted">' . number_format((int)$d['file_size'] / 1024, 0) . ' KB</span>' : '' ?></td>
            <td><?= $d['uploaded_at'] ? e(date('d M Y', strtotime($d['uploaded_at']))) : '' ?></td>
            <td><?= ps_switch('document', $id, $S, $P, $why, $anc, $canEdit) ?></td></tr>
        <?php endforeach; ?>
      </tbody></table></div>
    </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if ($tab === 'trk'): ?>
<div class="xcard">
  <h2>Container tracking — <?= e($party['name']) ?></h2>
  <p class="muted" style="margin:-6px 0 10px">Switch tracking on per invoice. Each event you add here also becomes the shipment’s “last event” on the Logistics Board. Untick “visible” for a note the customer should not see.</p>
  <datalist id="ctStatus"><?php foreach (['Gated in', 'Loaded on vessel', 'Departed', 'Transshipment', 'Arrived', 'Discharged', 'Customs cleared', 'Delivered', 'Delayed'] as $o): ?><option value="<?= e($o) ?>"><?php endforeach; ?></datalist>
  <?php $any = false; foreach ($invoices as $s): $id = (int)$s['id']; $why = portal_block_reason('tracking', $s); if ($why !== '') continue; $any = true; $anc = 'trk-' . $id;
        $cs = db()->prepare("SELECT c.id, c.container_no, c.seal_no, c.cartons, m.label AS size_type FROM shipment_containers c LEFT JOIN exp_masters m ON m.id = c.container_type_id WHERE c.shipment_id = ? ORDER BY c.id");
        $cs->execute([$id]); $conts = $cs->fetchAll(PDO::FETCH_ASSOC);
        $lg = db()->prepare("SELECT vessel_name, eta_destination, last_event, last_location, tracking_updated_at FROM shipment_logistics WHERE shipment_id = ?"); $lg->execute([$id]); $log = $lg->fetch(PDO::FETCH_ASSOC) ?: []; ?>
    <div id="<?= $anc ?>" style="border-top:1px solid #eef1f6;padding:10px 0">
      <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
        <b><?= e($s['invoice_no']) ?></b>
        <span class="muted"><?= e(trim(($log['vessel_name'] ?? '') . ($log['eta_destination'] ?? null ? ' · ETA ' . date('d M Y', strtotime($log['eta_destination'])) : ''))) ?></span>
        <span style="margin-left:auto"><?= ps_switch('tracking', $id, $S, $P, '', $anc, $canEdit, (($S['tracking'][$id]['is_shared'] ?? 0) && (int)($S['tracking'][$id]['party_id'] ?? 0) === $P) ? 'Tracking on' : 'Tracking off') ?></span>
      </div>
      <?php if (!empty($log['last_event'])): ?><div class="muted">Last: <?= e($log['last_event']) ?><?= !empty($log['last_location']) ? ' · ' . e($log['last_location']) : '' ?></div><?php endif; ?>
      <?php if (!$conts): ?><p class="muted">No containers on this invoice yet (add them on the shipment’s Logistics tab).</p><?php endif; ?>
      <?php foreach ($conts as $c):
            $ev = db()->prepare("SELECT * FROM portal_track_events WHERE subject_type = 'container' AND subject_id = ? ORDER BY event_at DESC, id DESC LIMIT 8"); $ev->execute([(int)$c['id']]); ?>
        <div style="margin:8px 0 0 10px">
          <b><?= e($c['container_no'] ?: 'Container') ?></b> <span class="muted"><?= e(trim(($c['size_type'] ?? '') . ($c['seal_no'] ? ' · seal ' . $c['seal_no'] : ''))) ?></span>
          <ul class="evlist">
            <?php foreach ($ev->fetchAll(PDO::FETCH_ASSOC) as $e2): ?>
              <li class="<?= (int)$e2['visible'] ? '' : 'hid' ?>"><?= e(date('d M Y H:i', strtotime($e2['event_at']))) ?> · <b><?= e($e2['status']) ?></b><?= $e2['location'] ? ' · ' . e($e2['location']) : '' ?><?= $e2['note'] ? ' — ' . e($e2['note']) : '' ?>
                <?php if ($canEdit): ?><form method="post" class="swf"><?= csrf_field() ?><input type="hidden" name="action" value="event_visible"><input type="hidden" name="party" value="<?= $P ?>"><input type="hidden" name="tab" value="trk"><input type="hidden" name="event_id" value="<?= (int)$e2['id'] ?>"><input type="hidden" name="anchor" value="<?= $anc ?>"><button class="xbtn sm sec" style="padding:1px 7px"><?= (int)$e2['visible'] ? 'Hide' : 'Show' ?></button></form><?php endif; ?></li>
            <?php endforeach; ?>
          </ul>
          <?php if ($canEdit): ?>
          <form method="post" class="mini"><?= csrf_field() ?><input type="hidden" name="action" value="event"><input type="hidden" name="party" value="<?= $P ?>"><input type="hidden" name="tab" value="trk">
            <input type="hidden" name="container_id" value="<?= (int)$c['id'] ?>"><input type="hidden" name="anchor" value="<?= $anc ?>">
            <label>When<input class="xin" type="datetime-local" name="event_at" value="<?= date('Y-m-d\TH:i') ?>"></label>
            <label>Status<input class="xin" name="status" list="ctStatus" required maxlength="40"></label>
            <label>Location<input class="xin" name="location" maxlength="190"></label>
            <label>Note<input class="xin" name="note" maxlength="255"></label>
            <label style="display:flex;gap:5px;align-items:center"><input type="checkbox" name="visible" checked> visible to customer</label>
            <button class="xbtn sm">Add event</button>
          </form>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endforeach; if (!$any): ?><div class="xnote">Tracking can be shared for locked invoices only; this customer has none yet.</div><?php endif; ?>
</div>
<?php endif; ?>

<?php if ($tab === 'par'):
  $pl = db()->prepare("SELECT * FROM portal_parcels WHERE party_id = ? ORDER BY id DESC LIMIT 200"); $pl->execute([$P]); $parcels = $pl->fetchAll(PDO::FETCH_ASSOC);
  $editId = (int)($_GET['edit'] ?? 0); $edit = null; foreach ($parcels as $x) if ((int)$x['id'] === $editId) $edit = $x;
  $pfsel = array_filter($proformas, fn($r) => portal_block_reason('proforma', $r) === '');
?>
<div class="xcard" id="parcel-form">
  <h2><?= $edit ? 'Edit parcel #' . (int)$edit['id'] : 'Add a courier parcel' ?></h2>
  <?php if ($canEdit): ?>
  <datalist id="couriers"><?php foreach (['DHL', 'FedEx', 'UPS', 'TCS', 'Aramex', 'Leopards', 'TNT'] as $o): ?><option value="<?= $o ?>"><?php endforeach; ?></datalist>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="parcel_save"><input type="hidden" name="party" value="<?= $P ?>"><input type="hidden" name="tab" value="par">
    <input type="hidden" name="parcel_id" value="<?= (int)($edit['id'] ?? 0) ?>"><input type="hidden" name="anchor" value="parcel-form">
    <div class="xgrid">
      <label class="xlabel">What<select class="xin" name="kind"><?php foreach (PORTAL_PARCEL_KINDS as $k => $l): ?><option value="<?= $k ?>" <?= ($edit['kind'] ?? '') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
      <label class="xlabel xspan2">Contents<input class="xin" name="contents" maxlength="255" value="<?= e($edit['contents'] ?? '') ?>" placeholder="e.g. Original BL + CO for ZT-2026-118"></label>
      <label class="xlabel">Courier<input class="xin" name="courier" list="couriers" maxlength="60" value="<?= e($edit['courier'] ?? '') ?>"></label>
      <label class="xlabel">AWB / tracking no.<input class="xin" name="awb_no" maxlength="80" value="<?= e($edit['awb_no'] ?? '') ?>"></label>
      <label class="xlabel xspan2">Tracking link (optional)<input class="xin" name="tracking_url" maxlength="255" value="<?= e($edit['tracking_url'] ?? '') ?>" placeholder="https://…"></label>
      <label class="xlabel">Sent on<input class="xin" type="date" name="sent_on" value="<?= e($edit['sent_on'] ?? date('Y-m-d')) ?>"></label>
      <label class="xlabel">ETA<input class="xin" type="date" name="eta" value="<?= e($edit['eta'] ?? '') ?>"></label>
      <label class="xlabel">For invoice<select class="xin" name="shipment_id"><option value="">—</option><?php foreach ($invoices as $s): ?><option value="<?= (int)$s['id'] ?>" <?= (int)($edit['shipment_id'] ?? 0) === (int)$s['id'] ? 'selected' : '' ?>><?= e($s['invoice_no']) ?></option><?php endforeach; ?></select></label>
      <label class="xlabel">For proforma<select class="xin" name="proforma_id"><option value="">—</option><?php foreach ($pfsel as $pf): ?><option value="<?= (int)$pf['id'] ?>" <?= (int)($edit['proforma_id'] ?? 0) === (int)$pf['id'] ? 'selected' : '' ?>><?= e($pf['pi_no']) ?></option><?php endforeach; ?></select></label>
      <?php if (!$edit): ?><label class="xlabel" style="display:flex;gap:6px;align-items:center;align-self:end;height:28px"><input type="checkbox" name="share"> Share with the customer now</label><?php endif; ?>
    </div>
    <div style="margin-top:10px;display:flex;gap:8px"><button class="xbtn"><?= $edit ? 'Save parcel' : 'Add parcel' ?></button><?php if ($edit): ?><a class="xbtn sec" href="portal_share.php?party=<?= $P ?>&amp;tab=par">Cancel</a><?php endif; ?></div>
  </form>
  <?php else: ?><p class="muted">You can look but not add parcels.</p><?php endif; ?>
</div>
<div class="xcard">
  <h2>Parcels — <?= e($party['name']) ?></h2>
  <?php if (!$parcels): ?><div class="xnote">No parcels yet.</div><?php endif; ?>
  <?php foreach ($parcels as $p): $id = (int)$p['id']; $anc = 'parcel-' . $id;
        $ev = db()->prepare("SELECT * FROM portal_track_events WHERE subject_type = 'parcel' AND subject_id = ? ORDER BY event_at DESC, id DESC LIMIT 8"); $ev->execute([$id]); ?>
    <div id="<?= $anc ?>" style="border-top:1px solid #eef1f6;padding:10px 0">
      <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
        <b><?= e(PORTAL_PARCEL_KINDS[$p['kind']] ?? $p['kind']) ?></b>
        <span><?= e(trim(($p['courier'] ?? '') . ' ' . ($p['awb_no'] ?? ''))) ?></span>
        <span class="pill <?= $p['status'] === 'delivered' ? 'green' : ($p['status'] === 'exception' || $p['status'] === 'returned' ? 'amber' : 'blue') ?>"><?= e(PORTAL_PARCEL_STATUS[$p['status']] ?? $p['status']) ?></span>
        <span class="muted"><?= e($p['contents'] ?? '') ?></span>
        <span style="margin-left:auto;display:flex;gap:6px;align-items:center">
          <?php if ($canEdit): ?><a class="xbtn sm sec" href="portal_share.php?party=<?= $P ?>&amp;tab=par&amp;edit=<?= $id ?>#parcel-form">Edit</a>
          <form method="post" class="swf"><?= csrf_field() ?><input type="hidden" name="action" value="parcel_share"><input type="hidden" name="party" value="<?= $P ?>"><input type="hidden" name="tab" value="par">
            <input type="hidden" name="parcel_id" value="<?= $id ?>"><input type="hidden" name="on" value="<?= (int)$p['is_shared'] ? '0' : '1' ?>">
            <button class="sw <?= (int)$p['is_shared'] ? 'on' : '' ?>"><i></i><span><?= (int)$p['is_shared'] ? 'On' : 'Off' ?></span></button></form>
          <?php else: ?><span class="pill <?= (int)$p['is_shared'] ? 'green' : 'grey' ?>"><?= (int)$p['is_shared'] ? 'Shared' : 'Not shared' ?></span><?php endif; ?>
        </span>
      </div>
      <div class="muted"><?= $p['sent_on'] ? 'Sent ' . e(date('d M Y', strtotime($p['sent_on']))) : '' ?><?= $p['eta'] ? ' · ETA ' . e(date('d M Y', strtotime($p['eta']))) : '' ?><?= $p['delivered_on'] ? ' · delivered ' . e(date('d M Y', strtotime($p['delivered_on']))) : '' ?></div>
      <ul class="evlist">
        <?php foreach ($ev->fetchAll(PDO::FETCH_ASSOC) as $e2): ?>
          <li class="<?= (int)$e2['visible'] ? '' : 'hid' ?>"><?= e(date('d M Y H:i', strtotime($e2['event_at']))) ?> · <b><?= e(PORTAL_PARCEL_STATUS[$e2['status']] ?? $e2['status']) ?></b><?= $e2['location'] ? ' · ' . e($e2['location']) : '' ?><?= $e2['note'] ? ' — ' . e($e2['note']) : '' ?>
            <?php if ($canEdit): ?><form method="post" class="swf"><?= csrf_field() ?><input type="hidden" name="action" value="event_visible"><input type="hidden" name="party" value="<?= $P ?>"><input type="hidden" name="tab" value="par"><input type="hidden" name="event_id" value="<?= (int)$e2['id'] ?>"><input type="hidden" name="anchor" value="<?= $anc ?>"><button class="xbtn sm sec" style="padding:1px 7px"><?= (int)$e2['visible'] ? 'Hide' : 'Show' ?></button></form><?php endif; ?></li>
        <?php endforeach; ?>
      </ul>
      <?php if ($canEdit): ?>
      <form method="post" class="mini"><?= csrf_field() ?><input type="hidden" name="action" value="parcel_event"><input type="hidden" name="party" value="<?= $P ?>"><input type="hidden" name="tab" value="par">
        <input type="hidden" name="parcel_id" value="<?= $id ?>"><input type="hidden" name="anchor" value="<?= $anc ?>">
        <label>When<input class="xin" type="datetime-local" name="event_at" value="<?= date('Y-m-d\TH:i') ?>"></label>
        <label>Status<select class="xin" name="status"><?php foreach (PORTAL_PARCEL_STATUS as $k => $l): ?><option value="<?= $k ?>" <?= $p['status'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
        <label>Location<input class="xin" name="location" maxlength="190"></label>
        <label>Note<input class="xin" name="note" maxlength="255"></label>
        <label style="display:flex;gap:5px;align-items:center"><input type="checkbox" name="visible" checked> visible</label>
        <button class="xbtn sm">Update status</button>
      </form>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if ($tab === 'stm'):
  $ids = portal_statement_invoice_ids($P);           // the same rule as the website's statement
  $sum = [];
  if ($ids) {
      foreach (db()->query("SELECT currency, total_amount FROM shipments WHERE id IN (" . implode(',', $ids) . ")")->fetchAll(PDO::FETCH_ASSOC) as $s) {
          $c = strtoupper((string)($s['currency'] ?: 'USD')); $sum[$c]['d'] = ($sum[$c]['d'] ?? 0) + (float)$s['total_amount'];
      }
  }
  if ($ids) {
      try {
          $st = db()->query("SELECT p.amount, COALESCE(NULLIF(p.currency, ''), s.currency) cur FROM shipment_payments p JOIN shipments s ON s.id = p.shipment_id WHERE p.is_void = 0 AND p.shipment_id IN (" . implode(',', $ids) . ")");
          foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $c = strtoupper((string)($r['cur'] ?: 'USD')); $sum[$c]['c'] = ($sum[$c]['c'] ?? 0) + (float)$r['amount']; }
      } catch (Throwable $e) {}
  }
?>
<div class="xcard">
  <h2>Statement — <?= e($party['name']) ?></h2>
  <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:10px">
    <?= ps_switch('statement', $P, $S, $P, '', 'stm', $canEdit, (($S['statement'][$P]['is_shared'] ?? 0) ? 'Statement shared' : 'Statement not shared')) ?>
    <span class="muted">Locked invoices of this customer — and older unlinked ones shared with them — (debit) and their payments (credit), per currency, with a running balance. No bank or PKR details.</span>
  </div>
  <?php if (!$sum): ?><div class="xnote">No locked invoices yet.</div><?php else: ?>
  <div class="xwrap"><table class="xtable"><thead><tr><th>Currency</th><th class="num">Invoiced</th><th class="num">Received</th><th class="num">Balance</th></tr></thead><tbody>
    <?php foreach ($sum as $c => $v): ?><tr><td><b><?= e($c) ?></b></td><td class="num"><?= number_format($v['d'] ?? 0, 2) ?></td><td class="num"><?= number_format($v['c'] ?? 0, 2) ?></td><td class="num"><b><?= number_format(($v['d'] ?? 0) - ($v['c'] ?? 0), 2) ?></b></td></tr><?php endforeach; ?>
  </tbody></table></div>
  <p class="muted" style="margin-top:8px">The statement always uses the real invoice amounts — portal prices on an invoice do not change it.</p>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($tab === 'his'):
  $shipIds = array_map(fn($r) => (int)$r['id'], $invoices);
  $sql = "SELECT * FROM audit_logs WHERE section_changed = 'portal' AND (field_changed LIKE ?" . ($shipIds ? " OR shipment_id IN (" . implode(',', $shipIds) . ")" : '') . ") ORDER BY id DESC LIMIT 200";
  $st = db()->prepare($sql); $st->execute(['%party #' . $P . '%']); $hist = $st->fetchAll(PDO::FETCH_ASSOC);
  $lg = db()->prepare("SELECT route, status_code, created_at FROM portal_api_log WHERE party_id = ? ORDER BY id DESC LIMIT 15"); $lg->execute([$P]); $calls = $lg->fetchAll(PDO::FETCH_ASSOC);
?>
<div class="xcard">
  <h2>Website fetches</h2>
  <?php if (!$calls): ?><div class="xnote">The website has not fetched anything for this customer yet.</div><?php else: ?>
  <div class="xwrap"><table class="xtable"><thead><tr><th>When</th><th>What</th><th>Result</th></tr></thead><tbody>
    <?php foreach ($calls as $c): ?><tr><td><?= e(date('d M Y H:i', strtotime($c['created_at']))) ?></td><td><?= e($c['route']) ?></td><td><span class="pill <?= (int)$c['status_code'] === 200 ? 'green' : 'amber' ?>"><?= (int)$c['status_code'] ?></span></td></tr><?php endforeach; ?>
  </tbody></table></div><?php endif; ?>
</div>
<div class="xcard">
  <h2>Changes</h2>
  <?php if (!$hist): ?><div class="xnote">Nothing changed yet.</div><?php else: ?>
  <div class="xwrap"><table class="xtable"><thead><tr><th>When</th><th>Who</th><th>What</th><th>Before</th><th>After</th></tr></thead><tbody>
    <?php foreach ($hist as $h): ?><tr><td><?= e(date('d M Y H:i', strtotime($h['created_at']))) ?></td><td><?= e($h['user_name']) ?></td><td><?= e($h['field_changed']) ?></td>
      <td class="muted"><?= e(mb_strimwidth((string)$h['old_value'], 0, 80, '…')) ?></td><td><?= e(mb_strimwidth((string)$h['new_value'], 0, 80, '…')) ?></td></tr><?php endforeach; ?>
  </tbody></table></div><?php endif; ?>
</div>
<?php endif; ?>

<?php endif; /* a customer is picked */ ?>
</div><?php /* closes .zskin .psh */ ?>

<script>
/* the customer search filters the list in the browser — nothing is asked of the server while typing */
(function(){
  var q = document.getElementById('custQ'), s = document.getElementById('custSel');
  if (!q || !s) return;
  q.addEventListener('input', function(){
    var v = q.value.trim().toLowerCase(), first = null;
    Array.prototype.forEach.call(s.options, function(o, i){ if (!i) return; var hit = !v || o.text.toLowerCase().indexOf(v) >= 0; o.hidden = !hit; if (hit && !first) first = o; });
    if (v && first) s.size = Math.min(8, s.querySelectorAll('option:not([hidden])').length + 1); else s.size = 0;
  });
  q.addEventListener('keydown', function(e){ if (e.key === 'Enter') { e.preventDefault(); var o = s.querySelector('option:not([hidden]):not([value=""])'); if (o) { s.value = o.value; s.form.submit(); } } });
})();
/* portal qty: the same or less than the real one — marked red at once; the server refuses it anyway */
document.addEventListener('input', function(e){
  var t = e.target; if (!t || t.name !== 'pqty[]') return;
  var v = parseFloat(String(t.value).replace(/,/g, '')), mx = parseFloat(t.getAttribute('data-max'));
  t.classList.toggle('over', t.value.trim() !== '' && (!(v > 0) || v > mx + 1e-7));
});
</script>
<?php page_footer(); ?>
