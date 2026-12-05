<?php
/*
  CUSTOMER PORTAL SHARING (owner, 5 Dec 2026).

  The ZAS B2B website (Cloudflare) shows each customer what we CHOOSE to share:
  proformas, invoices, packing lists, documents, container tracking, courier
  parcels and a statement. Staff choose on portal_share.php; the website pulls
  through portal_api.php (read-only, HMAC-signed, server to server) when a
  customer presses Refresh. Nothing is pushed, nothing polls.

  NOTHING HERE CHANGES THE APP'S OWN DATA. New tables only. The one write
  outside them: a container tracking event also copies its text into the
  existing shipment_logistics.last_event / last_location / tracking_updated_at
  (values only, as the Logistics screen would).

  PORTAL-ONLY NAMES, PRICES AND QUANTITIES. A buyer often knows an item by
  another name. portal_item_overrides keeps a portal name (and, if wanted, a
  portal price, and a portal quantity on the SAFE SIDE only: the same or less
  than the real one, never more) per invoice or proforma line. They are applied
  ONLY to what the portal sees — the API and the portal render of the print
  pages — and are never written back to shipment_items / proforma_items. The
  packing list keeps its real cartons and pieces.

  FAIL CLOSED. A row is shown only if a share row says so, for that customer,
  AND the record still passes the rules below at the moment it is read. A draft
  invoice, a superseded document or an internal document type is never shown,
  whatever the share row says.
*/

const PORTAL_SCHEMA_VERSION = '3';
const PORTAL_API_VERSION    = '1.0';
const PORTAL_ENTITY_TYPES   = ['proforma', 'invoice', 'packing', 'document', 'tracking', 'statement'];
const PORTAL_PARCEL_KINDS   = ['original_documents' => 'Original documents', 'samples' => 'Samples', 'lab_dips' => 'Lab dips',
                               'strike_offs' => 'Strike-offs', 'spares' => 'Spares', 'other' => 'Other'];
const PORTAL_PARCEL_STATUS  = ['booked' => 'Booked', 'picked_up' => 'Picked up', 'in_transit' => 'In transit', 'customs' => 'In customs',
                               'out_for_delivery' => 'Out for delivery', 'delivered' => 'Delivered', 'exception' => 'Exception', 'returned' => 'Returned'];

/* ------------------------------------------------------------------ schema */

function portal_ensure_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $v = db()->query("SELECT v FROM portal_meta WHERE k='schema_version'")->fetchColumn();
        if ($v !== false && (string)$v === PORTAL_SCHEMA_VERSION) return;
    } catch (Throwable $e) { /* first run */ }
    portal_build_schema();
}

function portal_build_schema(): void {
    $x = function (string $sql): void { try { db()->exec($sql); } catch (Throwable $e) {} };
    $x("CREATE TABLE IF NOT EXISTS portal_meta (k VARCHAR(40) NOT NULL PRIMARY KEY, v VARCHAR(190) NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $x("CREATE TABLE IF NOT EXISTS portal_shares (
        id INT AUTO_INCREMENT PRIMARY KEY,
        entity_type ENUM('proforma','invoice','packing','document','tracking','statement') NOT NULL,
        entity_id INT NOT NULL,
        party_id INT NOT NULL,
        is_shared TINYINT(1) NOT NULL DEFAULT 0,
        show_rates TINYINT(1) NOT NULL DEFAULT 0,
        shared_by INT NULL,
        shared_at DATETIME NULL,
        unshared_by INT NULL,
        unshared_at DATETIME NULL,
        note VARCHAR(255) NULL,
        updated_at DATETIME NULL,
        UNIQUE KEY uniq_entity (entity_type, entity_id),
        INDEX idx_party (party_id, entity_type, is_shared)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $x("CREATE TABLE IF NOT EXISTS portal_parcels (
        id INT AUTO_INCREMENT PRIMARY KEY,
        party_id INT NOT NULL,
        shipment_id INT NULL,
        proforma_id INT NULL,
        kind ENUM('original_documents','samples','lab_dips','strike_offs','spares','other') NOT NULL DEFAULT 'other',
        contents VARCHAR(255) NULL,
        courier VARCHAR(60) NULL,
        awb_no VARCHAR(80) NULL,
        tracking_url VARCHAR(255) NULL,
        sent_on DATE NULL,
        eta DATE NULL,
        status ENUM('booked','picked_up','in_transit','customs','out_for_delivery','delivered','exception','returned') NOT NULL DEFAULT 'booked',
        last_event VARCHAR(190) NULL,
        last_location VARCHAR(190) NULL,
        delivered_on DATE NULL,
        is_shared TINYINT(1) NOT NULL DEFAULT 0,
        created_by INT NULL,
        updated_by INT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NULL,
        INDEX(party_id), INDEX(shipment_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $x("CREATE TABLE IF NOT EXISTS portal_track_events (
        id INT AUTO_INCREMENT PRIMARY KEY,
        subject_type ENUM('container','parcel') NOT NULL,
        subject_id INT NOT NULL,
        shipment_id INT NULL,
        event_at DATETIME NOT NULL,
        status VARCHAR(40) NULL,
        location VARCHAR(190) NULL,
        note VARCHAR(255) NULL,
        visible TINYINT(1) NOT NULL DEFAULT 1,
        created_by INT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_subject (subject_type, subject_id, event_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $x("CREATE TABLE IF NOT EXISTS portal_api_nonces (
        key_id VARCHAR(40) NOT NULL,
        nonce CHAR(32) NOT NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY (key_id, nonce),
        INDEX(created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $x("CREATE TABLE IF NOT EXISTS portal_api_log (
        id INT AUTO_INCREMENT PRIMARY KEY,
        key_id VARCHAR(40) NULL,
        method VARCHAR(10) NULL,
        route VARCHAR(190) NULL,
        party_id INT NULL,
        status_code SMALLINT NULL,
        ms INT NULL,
        ip VARCHAR(45) NULL,
        created_at DATETIME NOT NULL,
        INDEX idx_key_time (key_id, created_at),
        INDEX idx_party_time (party_id, created_at),
        INDEX(created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    /* the portal's own name / price for a line; the app's line is never touched.
       line_no and orig_name let the override find its line again if a line is
       ever saved again with a new id (only possible while the record is unlocked). */
    $x("CREATE TABLE IF NOT EXISTS portal_item_overrides (
        id INT AUTO_INCREMENT PRIMARY KEY,
        entity_type ENUM('invoice','proforma') NOT NULL,
        parent_id INT NOT NULL,
        item_id INT NOT NULL,
        line_no INT NULL,
        orig_name VARCHAR(255) NULL,
        portal_name VARCHAR(255) NULL,
        portal_rate DECIMAL(16,4) NULL,
        portal_qty DECIMAL(14,3) NULL,
        updated_by INT NULL,
        updated_at DATETIME NULL,
        UNIQUE KEY uniq_item (entity_type, item_id),
        INDEX idx_parent (entity_type, parent_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    /* v3 (website v2, 5 Dec 2026): money hidden unless staff choose to show it. Only the
       default changes — rows already there keep the setting they have. */
    $x("ALTER TABLE portal_shares MODIFY show_rates TINYINT(1) NOT NULL DEFAULT 0");
    /* v2 (owner, 5 Dec 2026): a portal quantity, the same or less than the real one */
    $x("ALTER TABLE portal_item_overrides ADD COLUMN portal_qty DECIMAL(14,3) NULL AFTER portal_rate");

    try {
        db()->prepare("INSERT INTO portal_meta (k, v) VALUES ('schema_version', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")
            ->execute([PORTAL_SCHEMA_VERSION]);
    } catch (Throwable $e) {}
}

/* ONE CLOCK. The portal's own tables are written with PHP's time (Asia/Karachi,
   the factory's clock), never MySQL's NOW(): the database server may run on
   UTC, and "what changed since …" must compare like with like. */
function portal_now(): string { return date('Y-m-d H:i:s'); }
function portal_sqlnow(): string { return "'" . date('Y-m-d H:i:s') . "'"; }

/* -------------------------------------------------------------- who may share */

function portal_can_share(): bool {
    if (function_exists('is_admin') && is_admin()) return true;
    return function_exists('zu_can') && zu_can('portal', 'u');
}

function portal_can_view_page(): bool {
    if (function_exists('is_admin') && is_admin()) return true;
    return function_exists('zu_can') && zu_can('portal', 'v');
}

/* ------------------------------------------------------- internal doc types

   Never on the portal, whatever anybody ticks: customs and chamber papers
   (all of them), GD, bank papers, freight / clearing / transport bills and
   commission invoices. Matched on the type's label, so a type added later
   with "Customs" or "Chamber" in its name is blocked too. A document with no
   type is not shown (fail closed). */
function portal_doc_type_internal(?string $label): bool {
    $l = strtolower(trim((string)$label));
    if ($l === '') return true;
    if ($l === 'gd' || preg_match('/\bg\.?d\.?\b/', $l)) return true;
    if (preg_match('/\bcustoms?\b/', $l)) return true;         // "Customs Invoice" — but NOT "Customer Commercial Invoice"
    foreach (['chamber', 'commission', 'freight', 'clearing', 'transport', 'bank', 'swift', 'debit advice'] as $w)
        if (str_contains($l, $w)) return true;
    return false;
}

/* --------------------------------------------------------------- the rules */

function portal_invoice_ok(?array $s): bool {
    return $s && (string)($s['status'] ?? '') === 'approved_locked';
}

function portal_proforma_ok(?array $p): bool {
    if (!$p) return false;
    if (strtolower((string)($p['status'] ?? 'draft')) === 'draft') return false;
    return (int)($p['production_enabled'] ?? 0) === 1 || (int)($p['converted_shipment_id'] ?? 0) > 0;
}

/** A document row (with type_label) is final, current and for customers. */
function portal_document_ok(?array $d): bool {
    if (!$d) return false;
    if ((int)($d['is_archived'] ?? 0) === 1) return false;
    if (!empty($d['superseded_by'])) return false;
    $stage = $d['stage'] ?? null;
    if ($stage !== null && $stage !== '' && $stage !== 'final') return false;
    return !portal_doc_type_internal($d['type_label'] ?? null);
}

/** Why a record cannot be shared ('' = it can). Shown on the staff page. */
function portal_block_reason(string $type, ?array $row): string {
    if (!$row) return 'Not found';
    switch ($type) {
        case 'invoice': case 'packing': case 'tracking':
            return portal_invoice_ok($row) ? '' : (((string)($row['status'] ?? '')) === 'draft' ? 'Draft' : 'Not locked');
        case 'proforma':
            if (strtolower((string)($row['status'] ?? 'draft')) === 'draft') return 'Draft';
            return portal_proforma_ok($row) ? '' : 'Not in production or converted';
        case 'document':
            if (portal_doc_type_internal($row['type_label'] ?? null)) return 'Internal type';
            if ((int)($row['is_archived'] ?? 0) === 1) return 'Archived';
            if (!empty($row['superseded_by'])) return 'Old version';
            if (($row['stage'] ?? null) === 'draft') return 'Draft';
            return '';
    }
    return '';
}

/* ------------------------------------------------------------ record loaders */

function portal_shipment(int $id): ?array {
    $st = db()->prepare("SELECT * FROM shipments WHERE id = ?");
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function portal_proforma(int $id): ?array {
    $st = db()->prepare("SELECT * FROM proforma_invoices WHERE id = ?");
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function portal_document(int $id): ?array {
    try {
        $st = db()->prepare("SELECT d.*, m.label AS type_label, s.invoice_no, s.party_id AS shipment_party_id, s.status AS shipment_status
                               FROM shipment_documents d
                               LEFT JOIN exp_masters m ON m.id = d.doc_type_id
                               JOIN shipments s ON s.id = d.shipment_id
                              WHERE d.id = ?");
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) { return null; }
}

/** The record behind a share, already checked against the rules; null if it fails. */
function portal_entity_row(string $type, int $id): ?array {
    switch ($type) {
        case 'invoice': case 'packing': case 'tracking': $r = portal_shipment($id); return portal_invoice_ok($r) ? $r : null;
        case 'proforma': $r = portal_proforma($id); return portal_proforma_ok($r) ? $r : null;
        case 'document': $r = portal_document($id); return portal_document_ok($r) ? $r : null;
        case 'statement': return portal_party($id);
    }
    return null;
}

/** The customer a record belongs to by itself (null = an older record with only a buyer name). */
function portal_record_party(string $type, int $id): ?int {
    switch ($type) {
        case 'invoice': case 'packing': case 'tracking': $r = portal_shipment($id); $p = $r['party_id'] ?? null; break;
        case 'proforma': $r = portal_proforma($id); $p = $r['party_id'] ?? null; break;
        case 'document': $r = portal_document($id); $p = $r['shipment_party_id'] ?? null; break;
        case 'statement': return $id;
        default: return null;
    }
    return $p ? (int)$p : null;
}

function portal_party(int $id, bool $activeOnly = true): ?array {
    try {
        $st = db()->prepare("SELECT * FROM inv_parties WHERE id = ? AND party_type IN ('customer','both')" . ($activeOnly ? " AND is_active = 1" : ''));
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) { return null; }
}

/* ------------------------------------------------------------------- shares */

function portal_share_row(string $type, int $id): ?array {
    $st = db()->prepare("SELECT * FROM portal_shares WHERE entity_type = ? AND entity_id = ?");
    $st->execute([$type, $id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** The share row, only if it is ON for this customer and the record still passes. */
function portal_shared_for(string $type, int $id, int $partyId): ?array {
    $s = portal_share_row($type, $id);
    if (!$s || (int)$s['is_shared'] !== 1 || (int)$s['party_id'] !== $partyId) return null;
    if ($type !== 'statement' && !portal_entity_row($type, $id)) return null;
    return $s;
}

/** Ids of one type shared with this customer (the rules are checked per row by the caller). */
function portal_shared_ids(string $type, int $partyId): array {
    $st = db()->prepare("SELECT entity_id FROM portal_shares WHERE party_id = ? AND entity_type = ? AND is_shared = 1 ORDER BY entity_id DESC");
    $st->execute([$partyId, $type]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * The locked invoices that make up a customer's statement: those linked to
 * the customer (shipments.party_id) AND older ones without a party that staff
 * have shared with this customer — as invoice, packing list or tracking. An
 * unlinked invoice shared with another customer, or with nobody, is never in.
 */
function portal_statement_invoice_ids(int $partyId): array {
    $st = db()->prepare("SELECT s.id FROM shipments s
                          WHERE s.status = 'approved_locked'
                            AND (s.party_id = ?
                                 OR EXISTS (SELECT 1 FROM portal_shares ps
                                             WHERE ps.entity_id = s.id AND ps.entity_type IN ('invoice','packing','tracking')
                                               AND ps.party_id = ? AND ps.is_shared = 1
                                               AND (s.party_id IS NULL OR s.party_id = 0 OR s.party_id = ?)))
                          ORDER BY s.invoice_date, s.id");
    $st->execute([$partyId, $partyId, $partyId]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Turn a share on or off. Refuses (returns the reason) when the record breaks
 * a rule, or belongs to another customer. Every change goes to the audit log.
 */
function portal_set_share(string $type, int $id, int $partyId, bool $on, ?bool $showRates, int $userId, string $note = ''): string {
    if (!in_array($type, PORTAL_ENTITY_TYPES, true)) return 'Unknown type.';
    if (!portal_party($partyId)) return 'Pick an active customer first.';
    if ($type === 'statement' && $id !== $partyId) return 'A statement is shared with its own customer only.';
    if ($on) {
        $raw = $type === 'document' ? portal_document($id) : ($type === 'proforma' ? portal_proforma($id) : ($type === 'statement' ? portal_party($id) : portal_shipment($id)));
        $why = $type === 'statement' ? '' : portal_block_reason($type, $raw);
        if ($why !== '') return 'Cannot share: ' . $why . '.';
        $own = portal_record_party($type, $id);
        if ($own !== null && $own !== $partyId) return 'This record belongs to another customer.';
    }
    $old = portal_share_row($type, $id);
    if ($old && (int)$old['party_id'] !== $partyId && (int)$old['is_shared'] === 1 && $on)
        return 'Already shared with another customer — switch it off there first.';
    $now = date('Y-m-d H:i:s');
    $rates = $showRates === null ? (int)($old['show_rates'] ?? 0) : ($showRates ? 1 : 0);      // a new share starts with rates hidden
    if ($old && !$on && (int)$old['party_id'] !== $partyId) return 'Not shared with this customer.';
    if ($old) {
        /* MySQL applies SET left to right, so the who/when columns read is_shared BEFORE it changes */
        $wasOn = (int)$old['is_shared'] === 1;
        db()->prepare("UPDATE portal_shares SET shared_by = ?, shared_at = ?, unshared_by = ?, unshared_at = ?,
                              party_id = ?, is_shared = ?, show_rates = ?, note = ?, updated_at = ?
                        WHERE id = ?")
            ->execute([$on && !$wasOn ? $userId : $old['shared_by'], $on && !$wasOn ? $now : $old['shared_at'],
                       !$on && $wasOn ? $userId : $old['unshared_by'], !$on && $wasOn ? $now : $old['unshared_at'],
                       $on ? $partyId : (int)$old['party_id'], $on ? 1 : 0, $rates, $note !== '' ? $note : $old['note'], $now, (int)$old['id']]);
    } else {
        if (!$on) return '';
        db()->prepare("INSERT INTO portal_shares (entity_type, entity_id, party_id, is_shared, show_rates, shared_by, shared_at, note, updated_at)
                       VALUES (?, ?, ?, 1, ?, ?, ?, ?, ?)")
            ->execute([$type, $id, $partyId, $rates, $userId, $now, $note !== '' ? $note : null, $now]);
    }
    $was = $old ? ((int)$old['is_shared'] ? 'shared' : 'off') . ((int)$old['show_rates'] ? '' : ' · no rates') : 'off';
    $now2 = ($on ? 'shared' : 'off') . ($rates ? '' : ' · no rates');
    if ($was !== $now2)
        portal_audit(portal_audit_shipment($type, $id), "share.$type", "$type #$id → party #$partyId", $was, $now2, $note);
    return '';
}

/**
 * Rates on or off for every invoice, packing list and proforma shared with this
 * customer, in one go. Returns how many rows changed; one history line says so.
 */
function portal_set_rates_all(int $partyId, bool $on, int $userId): int {
    if (!portal_party($partyId)) return 0;
    $st = db()->prepare("UPDATE portal_shares SET show_rates = ?, updated_at = ?
                          WHERE party_id = ? AND entity_type IN ('invoice','packing','proforma') AND show_rates <> ?");
    $st->execute([$on ? 1 : 0, portal_now(), $partyId, $on ? 1 : 0]);
    $n = $st->rowCount();
    portal_audit(null, 'share.rates_all', "all records → party #$partyId", $on ? 'rates hidden' : 'rates shown',
                 ($on ? 'rates shown' : 'rates hidden') . " ($n changed)");
    return $n;
}

function portal_audit_shipment(string $type, int $id): ?int {
    if (in_array($type, ['invoice', 'packing', 'tracking'], true)) return $id;
    if ($type === 'document') { $d = portal_document($id); return $d ? (int)$d['shipment_id'] : null; }
    return null;
}

/** Into the app's existing audit_logs, section "portal" (shipment_id may be NULL). */
function portal_audit(?int $shipmentId, string $field, string $what, $old, $new, string $reason = ''): void {
    $u = function_exists('current_user') ? current_user() : null;
    try {
        db()->prepare("INSERT INTO audit_logs (shipment_id, user_id, user_name, user_role, section_changed, field_changed, old_value, new_value, change_reason, ip_address, created_at)
                       VALUES (?, ?, ?, ?, 'portal', ?, ?, ?, ?, ?, NOW())")
            ->execute([$shipmentId, $u['id'] ?? null, $u['name'] ?? 'System', $u['role'] ?? 'system', mb_substr($field . ' · ' . $what, 0, 120),
                       is_string($old) ? $old : json_encode($old, JSON_UNESCAPED_UNICODE), is_string($new) ? $new : json_encode($new, JSON_UNESCAPED_UNICODE),
                       $reason, $_SERVER['REMOTE_ADDR'] ?? '']);
    } catch (Throwable $e) {}
}

/* ------------------------------------------------- portal names and prices */

/** [item_id => override row] for one invoice or proforma. */
function portal_overrides(string $type, int $parentId): array {
    try {
        $st = db()->prepare("SELECT * FROM portal_item_overrides WHERE entity_type = ? AND parent_id = ?");
        $st->execute([$type, $parentId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $o) $out[(int)$o['item_id']] = $o;
        return $out;
    } catch (Throwable $e) { return []; }
}

/** The override for one line: by its id, else by line number with the same original name. */
function portal_override_for(array $ov, array $line, string $nameCol): ?array {
    $id = (int)($line['id'] ?? 0);
    if (isset($ov[$id])) return $ov[$id];
    $ln = $line['line_no'] ?? null;
    if ($ln === null) return null;
    foreach ($ov as $o)
        if ($o['line_no'] !== null && (int)$o['line_no'] === (int)$ln && (string)$o['orig_name'] === (string)($line[$nameCol] ?? '')) return $o;
    return null;
}

/**
 * Lines as the portal shows them: the portal name instead of the product name,
 * the portal price instead of the rate (amount = qty × that price). Quantity
 * is never changed. $kind: invoice (shipment_items), proforma (proforma_items)
 * or packing (packing_items, which follow their invoice line's portal name).
 */
function portal_apply_items(string $kind, int $parentId, array $items): array {
    $type = $kind === 'proforma' ? 'proforma' : 'invoice';
    $ov = portal_overrides($type, $parentId);
    if (!$ov) return $items;
    $rateCol = $kind === 'proforma' ? 'unit_price' : 'rate';
    if ($kind === 'packing') {
        /* the packing list keeps its real cartons and pieces: only the name follows */
        foreach ($items as &$p) {
            $o = isset($p['invoice_item_id']) ? ($ov[(int)$p['invoice_item_id']] ?? null) : null;
            if ($o && trim((string)$o['portal_name']) !== '') $p['product_name'] = $o['portal_name'];
        }
        unset($p);
        return $items;
    }
    foreach ($items as &$it) {
        $o = portal_override_for($ov, $it, 'product_name');
        if (!$o) continue;
        if (trim((string)$o['portal_name']) !== '') $it['product_name'] = $o['portal_name'];
        $changed = false;
        if ($o['portal_rate'] !== null && $o['portal_rate'] !== '') { $it[$rateCol] = (float)$o['portal_rate']; $changed = true; }
        /* the safe side only: a portal quantity is never above the real one (checked again here, in case the line changed since) */
        if (($o['portal_qty'] ?? null) !== null && $o['portal_qty'] !== '' && (float)$o['portal_qty'] > 0 && (float)$o['portal_qty'] <= (float)$it['qty']) {
            $it['qty'] = (float)$o['portal_qty']; $changed = true;
        }
        if ($changed) $it['amount'] = round((float)$it['qty'] * (float)$it[$rateCol], 2);
    }
    unset($it);
    return $items;
}

/**
 * Save one line's portal name / price / quantity (empty = use the app's own).
 * Never touches the line itself. The quantity may only stay on the safe side:
 * more than 0 and never above the real quantity.
 */
function portal_save_override(string $type, int $itemId, string $name, string $rate, int $userId, string $qty = ''): string {
    if (!in_array($type, ['invoice', 'proforma'], true)) return 'Unknown type.';
    $tbl = $type === 'invoice' ? 'shipment_items' : 'proforma_items';
    $par = $type === 'invoice' ? 'shipment_id' : 'proforma_id';
    $st = db()->prepare("SELECT * FROM $tbl WHERE id = ?");
    $st->execute([$itemId]);
    $line = $st->fetch(PDO::FETCH_ASSOC);
    if (!$line) return 'Line not found.';
    $name = trim($name);
    $rate = trim(str_replace(',', '', $rate));
    $qty  = trim(str_replace(',', '', $qty));
    if ($rate !== '' && (!is_numeric($rate) || (float)$rate < 0)) return 'The portal price must be a number.';
    if ($qty !== '') {
        if (!is_numeric($qty) || (float)$qty <= 0) return 'The portal quantity must be a number above 0.';
        if ((float)$qty > (float)$line['qty'] + 0.0000001)
            return 'Portal quantity for "' . $line['product_name'] . '" cannot be more than the real ' . rtrim(rtrim(number_format((float)$line['qty'], 3, '.', ''), '0'), '.') . ' — only the same or less.';
        if (abs((float)$qty - (float)$line['qty']) < 0.0000001) $qty = '';      // the same as the real one: nothing to keep
    }
    if (mb_strlen($name) > 255) return 'The portal name is too long.';
    $parentId = (int)$line[$par];
    $old = portal_overrides($type, $parentId)[$itemId] ?? null;
    $was = $old ? ['name' => $old['portal_name'], 'rate' => $old['portal_rate'], 'qty' => $old['portal_qty'] ?? null] : 'none';
    if ($name === '' && $rate === '' && $qty === '') {
        if ($old) {
            db()->prepare("DELETE FROM portal_item_overrides WHERE id = ?")->execute([(int)$old['id']]);
            portal_audit($type === 'invoice' ? $parentId : null, 'override.' . $type, "line #$itemId", $was, 'removed');
        }
        return '';
    }
    /* nothing changed on this line: no write, no history line */
    $same = fn($a, string $b) => ($a === null && $b === '') || ($a !== null && $b !== '' && abs((float)$a - (float)$b) < 0.00005);
    if ($old && (string)($old['portal_name'] ?? '') === $name && $same($old['portal_rate'], $rate) && $same($old['portal_qty'] ?? null, $qty)) return '';
    db()->prepare("INSERT INTO portal_item_overrides (entity_type, parent_id, item_id, line_no, orig_name, portal_name, portal_rate, portal_qty, updated_by, updated_at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, " . portal_sqlnow() . ")
                   ON DUPLICATE KEY UPDATE parent_id = VALUES(parent_id), line_no = VALUES(line_no), orig_name = VALUES(orig_name), portal_name = VALUES(portal_name),
                          portal_rate = VALUES(portal_rate), portal_qty = VALUES(portal_qty), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)")
        ->execute([$type, $parentId, $itemId, $line['line_no'] ?? ($line['sort_order'] ?? null), $line['product_name'], $name !== '' ? $name : null,
                   $rate !== '' ? $rate : null, $qty !== '' ? $qty : null, $userId]);
    portal_audit($type === 'invoice' ? $parentId : null, 'override.' . $type, "line #$itemId", $was,
        ['name' => $name ?: null, 'rate' => $rate !== '' ? $rate : null, 'qty' => $qty !== '' ? $qty : null]);
    return '';
}

/* -------------------------------------------------------------- the API keys

   ZAS_PORTAL_KEYS (env) = {"key_id":"hex_secret", ...}, or the file
   first file found of <app folder>/config/portal_keys.php and
   <app folder>/private_html/portal_keys.php (both BESIDE public_html, so never
   served and never in a zip; on Cloudways the app folder itself is locked, so
   private_html is the one to use — owner, 5 Dec 2026) returning the same array. A value may also
   be ["secret" => "...", "enabled" => false] to switch a key off. A secret
   shorter than 32 bytes (64 hex characters) is ignored. */
function portal_api_keys(): array {
    $raw = getenv('ZAS_PORTAL_KEYS');
    $keys = [];
    if (is_string($raw) && trim($raw) !== '') {
        $j = json_decode($raw, true);
        if (is_array($j)) $keys = $j;
    } else {
        foreach (['/config/portal_keys.php', '/private_html/portal_keys.php'] as $rel) {
            $f = dirname(__DIR__, 2) . $rel;
            if (is_file($f)) { $k = include $f; if (is_array($k)) { $keys = $k; break; } }
        }
    }
    $out = [];
    foreach ($keys as $id => $v) {
        $secret = is_array($v) ? (string)($v['secret'] ?? '') : (string)$v;
        $enabled = is_array($v) ? (($v['enabled'] ?? true) !== false) : true;
        if (!preg_match('/^[A-Za-z0-9_.-]{1,40}$/', (string)$id)) continue;
        if (!preg_match('/^[0-9a-fA-F]{64,}$/', $secret)) continue;
        $out[(string)$id] = ['secret' => strtolower($secret), 'enabled' => $enabled];
    }
    return $out;
}

/* ---------------------------------------------------- print, portal render

   The four print pages skip their login check ONLY inside a portal render:
   portal_api.php defines ZAS_PORTAL_RENDER as "kind:id" after the share check
   passed, and the page checks it names the very record it is drawing. A
   constant cannot be set from a request. */
function portal_render_ok(string $kind, int $id): bool {
    return defined('ZAS_PORTAL_RENDER') && ZAS_PORTAL_RENDER === $kind . ':' . $id;
}
