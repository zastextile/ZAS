<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/portal.php';   /* customer portal: drawn for portal_api.php only after its share check (owner, 5 Dec 2026) */
$zasPortal = portal_render_ok('packing', (int)($_GET['id'] ?? 0));
if (!$zasPortal) require_login();

$id = (int)($_GET['id'] ?? 0);

$stmt = db()->prepare("SELECT * FROM shipments WHERE id=?");
$stmt->execute([$id]);
$shipment = $stmt->fetch();

if (!$shipment || (!$zasPortal && !can_view_shipment($id))) {
    http_response_code(404);
    exit('Shipment not found or not assigned.');
}

if (!$zasPortal && is_staff()) {
    http_response_code(403);
    exit('Staff cannot access print reports.');
}

/* THE PRINT MATCHES THE PHONE. If the phone's ranges changed after Finish
   packing (a range deleted or edited after reopening), the copy this print
   reads is put right first, and the weight follows (includes/packing.php,
   pack_sync_if_stale). Optional: without the files the print is as before. */
if (is_file(__DIR__ . '/includes/packing.php')) {
    try {
        require_once __DIR__ . '/includes/packing.php';
        if (is_file(__DIR__ . '/includes/weight.php')) require_once __DIR__ . '/includes/weight.php';
        $mended = function_exists('pack_sync_if_stale') && pack_sync_if_stale($id);
        if (function_exists('wt_refresh_if_stale') && wt_refresh_if_stale($id)) $mended = true;
        if ($mended) {
            $stmt->execute([$id]);
            $shipment = $stmt->fetch();
        }
    } catch (Throwable $e) { error_log('packing_print sync: ' . $e->getMessage()); }
}

function rpt_v($arr, $key, $default = '') {
    $v = trim((string)($arr[$key] ?? ''));
    return $v === '' ? $default : $v;
}
function rpt_num($v, int $dec = 2): string {
    return number_format((float)$v, $dec);
}
function rpt_qty($v): string {
    $n = (float)$v;
    return rtrim(rtrim(number_format($n, 3, '.', ','), '0'), '.');
}
function rpt_has_value($v): bool {
    return trim((string)$v) !== '';
}
function rpt_watermark(): void {
    $positions = [
        [70,30],[70,310],[70,590],
        [210,-70],[210,210],[210,490],
        [350,40],[350,320],[350,600],
        [490,-90],[490,190],[490,470],
        [630,30],[630,310],[630,590],
        [770,-80],[770,200],[770,480],
        [910,40],[910,320],[910,600],
    ];
    echo '<div class="watermark-grid">';
    foreach ($positions as $p) {
        echo '<span style="top:' . (int)$p[0] . 'px;left:' . (int)$p[1] . 'px">ZAS TEXTILE</span>';
    }
    echo '</div>';
}
function rpt_company_header(string $title, array $shipment, string $statusText = ''): void {
    $statusText = $statusText ?: ucfirst(str_replace('_', ' ', (string)($shipment['status'] ?? '')));
    ?>
    <div class="header">
      <div class="company">
        <h1>ZAS TEXTILE</h1>
        <div class="addr">
          Faisalabad, Pakistan | Manufacturer & Exporter of Home Textile, Hotel Linen, Towels & Apparel<br>
          WhatsApp: +92 300 8663721 | info@zastextiles.com | www.zastextiles.com
        </div>
      </div>
      <div class="title-box">
        <div class="doc-title"><?= e($title) ?></div>
        <div class="doc-meta">
          <div class="meta-pill"><b>Invoice No</b><?= e(rpt_v($shipment, 'invoice_no', '-')) ?></div>
          <div class="meta-pill"><b>Date</b><?= e(rpt_v($shipment, 'invoice_date', date('Y-m-d'))) ?></div>
          <div class="meta-pill"><b>Currency</b><?= e(rpt_v($shipment, 'currency', '-')) ?></div>
          <div class="meta-pill"><b>Status</b><span class="badge"><?= e($statusText) ?></span></div>
        </div>
      </div>
    </div>
    <?php
}
function rpt_party_boxes(array $shipment, bool $packing = false): void {
    ?>
    <div class="section-grid">
      <div class="box">
        <div class="box-title">Buyer / Consignee</div>
        <div class="box-body">
          <b><?= e(rpt_v($shipment, 'buyer_name', '-')) ?></b><br>
          <?= nl2br(e(rpt_v($shipment, 'buyer_address', '-'))) ?><br>
          <?php if(rpt_has_value($shipment['buyer_country'] ?? '')): ?>Country: <?= e($shipment['buyer_country']) ?><?php endif; ?>
        </div>
      </div>
      <div class="box">
        <div class="box-title"><?= $packing ? 'Shipment Details' : 'Exporter / Shipper' ?></div>
        <div class="box-body">
          <?php if($packing): ?>
            PO No: <?= e(rpt_v($shipment, 'po_no', '-')) ?><br>
            BL / Container: <?= e(rpt_v($shipment, 'bl_container_no', '-')) ?><br>
            Destination: <?= e(rpt_v($shipment, 'destination_port', '-')) ?><br>
            Incoterm: <?= e(rpt_v($shipment, 'incoterm', 'FOB Pakistan')) ?>
          <?php else: ?>
            <b>ZAS TEXTILE</b><br>
            Faisalabad, Pakistan<br>
            Manufacturer & Exporter<br>
            WhatsApp: +92 300 8663721<br>
            info@zastextiles.com
          <?php endif; ?>
        </div>
      </div>
    </div>
    <?php
}
function rpt_info_grid(array $shipment): void {
    ?>
    <div class="info-grid">
      <div class="info"><b>PO No</b><?= e(rpt_v($shipment, 'po_no', '-')) ?></div>
      <div class="info"><b>Payment Terms</b><?= e(rpt_v($shipment, 'payment_terms', '-')) ?></div>
      <div class="info"><b>Port of Loading</b>Karachi</div>
      <div class="info"><b>Destination</b><?= e(rpt_v($shipment, 'destination_port', '-')) ?></div>
      <div class="info"><b>BL / Container</b><?= e(rpt_v($shipment, 'bl_container_no', '-')) ?></div>
      <div class="info"><b>Country of Origin</b>Pakistan</div>
      <div class="info"><b>Incoterm</b><?= e(rpt_v($shipment, 'incoterm', 'FOB Pakistan')) ?></div>
      <div class="info"><b>Shipment Type</b>Sea Freight</div>
    </div>
    <?php
}
?>
<?php
$packsStmt = db()->prepare("SELECT * FROM packing_items WHERE shipment_id=? ORDER BY line_no,id");
$packsStmt->execute([$id]);
$packs = $packsStmt->fetchAll();
if ($zasPortal) $packs = portal_apply_items('packing', $id, $packs);   // portal names, for the portal only

$optionalTitle = trim((string)($shipment['optional_column_title'] ?? ''));
$showOptional = false;
foreach ($packs as $p) {
    if (rpt_has_value($p['optional_value'] ?? '')) {
        $showOptional = true;
        break;
    }
}
if ($showOptional && $optionalTitle === '') $optionalTitle = 'Design / Color';

$totalPackages = 0;
$totalQty = 0;
$totalNet = 0;
$totalGross = 0;
foreach ($packs as $p) {
    $totalPackages += (float)($p['packages'] ?? 0);
    $totalQty += (float)($p['total_qty'] ?? 0);
    $totalNet += (float)($p['net_weight'] ?? 0);
    $totalGross += (float)($p['gross_weight'] ?? 0);
}

/* ONE ROW PER INVOICE LINE AND PACKAGE TYPE. "If the package type is the
   same it must sum" — ranges of one line in cartons are one row, listing
   their serials; a new row only where the package type changes. */
$rpt_line_key = static fn(array $p): string => (int)($p['invoice_item_id'] ?? 0) > 0
    ? 'i' . (int)$p['invoice_item_id']
    : 'n' . mb_strtolower(trim((string)($p['product_name'] ?? '') . '|' . (string)($p['des_col'] ?? '') . '|' . (string)($p['optional_value'] ?? '')));
$rpt_rows = [];
foreach ($packs as $p) {
    $kind = trim((string)($p['pack_unit_title'] ?? '')) ?: 'Carton';
    $k = $rpt_line_key($p) . '|' . mb_strtolower($kind);
    if (!isset($rpt_rows[$k])) $rpt_rows[$k] = ['p' => $p, 'kind' => $kind, 'ranges' => [], 'serials' => [], 'packages' => 0, 'qty' => 0, 'per' => []];
    $rpt_rows[$k]['ranges'][] = [(int)($p['carton_from'] ?? 0), (int)($p['carton_to'] ?? 0)];
    $rpt_rows[$k]['packages'] += (float)($p['packages'] ?? 0);
    $rpt_rows[$k]['qty'] += (float)($p['total_qty'] ?? 0);
    $rpt_rows[$k]['per'][rpt_qty($p['qty_per_carton'] ?? 0)] = true;
}
/* ranges that touch read as one: 1–36, 37, 38–49 is 1–49 */
foreach ($rpt_rows as $k => $g) {
    $r = $g['ranges'];
    usort($r, static fn($a, $b) => $a[0] <=> $b[0]);
    $m = [];
    foreach ($r as $x) {
        if ($m && $x[0] <= $m[count($m) - 1][1] + 1) $m[count($m) - 1][1] = max($m[count($m) - 1][1], $x[1]);
        else $m[] = $x;
    }
    $rpt_rows[$k]['serials'] = array_map(static fn($x) => $x[0] . ($x[1] !== $x[0] ? '–' . $x[1] : ''), $m);
}

/* THE WEIGHT SUMMARY, one row per invoice line, at the end. The figures
   are the weight module's (spread onto the rows when it applies them); a
   packed line with no applied weight says so instead of printing 0. */
$rpt_wt = [];
$wtApplied = null;
if (is_file(__DIR__ . '/includes/weight.php')) {
    require_once __DIR__ . '/includes/weight.php';
    try { $wtApplied = wt_summary($id); } catch (Throwable $e) { $wtApplied = null; }
}
foreach ($packs as $p) {
    $k = $rpt_line_key($p);
    if (!isset($rpt_wt[$k])) $rpt_wt[$k] = ['p' => $p, 'packages' => 0, 'qty' => 0, 'net' => 0, 'gross' => 0];
    $rpt_wt[$k]['packages'] += (float)($p['packages'] ?? 0);
    $rpt_wt[$k]['qty'] += (float)($p['total_qty'] ?? 0);
    $rpt_wt[$k]['net'] += (float)($p['net_weight'] ?? 0);
    $rpt_wt[$k]['gross'] += (float)($p['gross_weight'] ?? 0);
}
$rpt_pending = 0;
foreach ($rpt_wt as $k => $w) {
    $item = (int)($w['p']['invoice_item_id'] ?? 0);
    $rpt_wt[$k]['pending'] = $wtApplied !== null ? !isset($wtApplied['lines'][$item]) : ($w['net'] <= 0);
    if ($rpt_wt[$k]['pending']) $rpt_pending++;
}
$totalColspan = $showOptional ? 5 : 4;
$statusText = rpt_v($shipment, 'packing_status', '') === 'completed' ? 'Packing Completed' : ucfirst(str_replace('_', ' ', (string)($shipment['status'] ?? '')));
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Packing List - <?= e(rpt_v($shipment, 'invoice_no', $id)) ?></title>

<style>
:root{
  --ink:#172033;
  --muted:#667085;
  --line:#d8e0ea;
  --soft:#f5f7fb;
  --brand:#0f2742;
  --brand2:#0f766e;
  --gold:#b88900;
}
*{box-sizing:border-box}
body{
  margin:0;
  background:#eaf0f7;
  color:var(--ink);
  font-family:Arial,Helvetica,sans-serif;
  padding:18px;
}
.toolbar{
  max-width:210mm;
  margin:0 auto 12px;
  display:flex;
  justify-content:space-between;
  gap:10px;
  align-items:center;
  background:#fff;
  border:1px solid var(--line);
  border-radius:14px;
  padding:10px 12px;
  box-shadow:0 8px 24px rgba(15,39,66,.08);
}
.toolbar .title{font-weight:900;color:var(--brand)}
.toolbar .actions{display:flex;gap:8px;flex-wrap:wrap}
.btn{
  border:0;
  background:var(--brand);
  color:#fff;
  border-radius:10px;
  padding:9px 12px;
  font-weight:900;
  text-decoration:none;
  cursor:pointer;
  font-size:13px;
}
.btn.secondary{background:#e9f2fc;color:var(--brand)}
.report-page{
  width:210mm;
  min-height:297mm;
  background:#fff;
  margin:0 auto 18px;
  padding:12mm 12mm 14mm;
  box-shadow:0 12px 34px rgba(15,39,66,.18);
  position:relative;
  overflow:hidden;
}
.report-page:before{
  content:"";
  position:absolute;
  top:0;left:0;right:0;
  height:8px;
  background:linear-gradient(90deg,var(--brand),var(--brand2),var(--gold));
}
.watermark-grid{
  position:absolute;
  inset:0;
  z-index:0;
  pointer-events:none;
  opacity:.045;
}
.watermark-grid span{
  position:absolute;
  color:#0f2742;
  font-weight:900;
  font-style:italic;
  font-size:26px;
  letter-spacing:3px;
  transform:rotate(-32deg);
  white-space:nowrap;
}
.report-content{position:relative;z-index:1}
.header{
  display:grid;
  grid-template-columns:1.18fr .82fr;
  gap:18px;
  border-bottom:2px solid var(--brand);
  padding-bottom:14px;
  margin-bottom:14px;
}
.company h1{
  margin:0;
  font-family:Georgia,'Times New Roman',serif;
  font-size:30px;
  letter-spacing:1.3px;
  color:var(--brand);
}
.company .addr{
  margin-top:6px;
  color:#4f5f73;
  line-height:1.38;
  font-size:11.7px;
  font-style:italic;
  max-width:470px;
}
.title-box{text-align:right}
.title-box .doc-title{
  display:inline-block;
  background:var(--brand);
  color:#fff;
  padding:12px 16px;
  border-radius:14px;
  font-size:22px;
  font-weight:900;
  letter-spacing:.5px;
}
.title-box .doc-meta{
  margin-top:10px;
  display:grid;
  grid-template-columns:1fr 1fr;
  gap:6px;
  font-size:12px;
}
.meta-pill{
  border:1px solid var(--line);
  border-radius:10px;
  padding:7px 8px;
  background:rgba(245,247,251,.92);
}
.meta-pill b{
  display:block;
  color:var(--muted);
  font-size:10px;
  text-transform:uppercase;
  margin-bottom:3px;
}
.section-grid{
  display:grid;
  grid-template-columns:1fr 1fr;
  gap:12px;
  margin:12px 0;
}
.box{
  border:1px solid var(--line);
  border-radius:14px;
  overflow:hidden;
  background:rgba(255,255,255,.96);
}
.box .box-title{
  background:var(--soft);
  color:var(--brand);
  padding:9px 11px;
  font-weight:900;
  font-size:12px;
  text-transform:uppercase;
  border-bottom:1px solid var(--line);
}
.box .box-body{
  padding:10px 11px;
  font-size:12px;
  line-height:1.55;
}
.info-grid{
  display:grid;
  grid-template-columns:repeat(4,1fr);
  gap:8px;
  margin:12px 0;
}
.info{
  border:1px solid var(--line);
  background:rgba(251,252,255,.95);
  border-radius:12px;
  padding:9px;
  font-size:12px;
  min-height:50px;
}
.info b{
  display:block;
  color:var(--muted);
  font-size:10px;
  text-transform:uppercase;
  margin-bottom:5px;
}
table.report-table{
  width:100%;
  border-collapse:separate;
  border-spacing:0;
  margin-top:10px;
  font-size:10.7px;
  overflow:hidden;
  border:1px solid var(--line);
  border-radius:14px;
  background:rgba(255,255,255,.98);
}
.report-table thead th{
  background:var(--brand);
  color:#fff;
  padding:8px 6px;
  text-align:left;
  font-size:9.8px;
  text-transform:uppercase;
  letter-spacing:.02em;
}
.report-table tbody td{
  padding:8px 6px;
  border-bottom:1px solid #edf1f5;
  vertical-align:top;
}
.report-table tbody tr:nth-child(even) td{background:#fbfcff}
.report-table tbody tr:last-child td{border-bottom:0}
.num{text-align:right;white-space:nowrap}
.total-row td{
  background:#f3f7fb!important;
  font-weight:900;
  border-top:2px solid var(--brand);
}
.summary{
  display:grid;
  grid-template-columns:1.08fr .92fr;
  gap:12px;
  margin-top:12px;
}
.amount-box{
  border:2px solid var(--brand);
  border-radius:16px;
  overflow:hidden;
  background:#fff;
}
.amount-box .amount-title{
  background:var(--brand);
  color:#fff;
  padding:10px 12px;
  font-weight:900;
}
.amount-box .amount-line{
  display:flex;
  justify-content:space-between;
  gap:10px;
  padding:8px 12px;
  border-bottom:1px solid var(--line);
  font-size:12px;
}
.amount-box .amount-line:last-child{
  border-bottom:0;
  font-size:15px;
  font-weight:900;
  color:var(--brand);
}
.sign-row{
  display:grid;
  grid-template-columns:1fr 1fr;
  gap:30px;
  margin-top:34px;
  font-size:12px;
}
.sign{
  border-top:1px solid var(--ink);
  padding-top:8px;
}
.footer{
  position:absolute;
  bottom:7mm;
  left:12mm;
  right:12mm;
  display:flex;
  justify-content:space-between;
  color:var(--muted);
  font-size:10.5px;
  border-top:1px solid var(--line);
  padding-top:7px;
  z-index:2;
}
.badge{
  display:inline-block;
  border-radius:999px;
  padding:4px 8px;
  background:#ecfdf3;
  color:#067647;
  font-weight:900;
}
@media print{
  body{background:#fff;padding:0}
  .toolbar{display:none}
  .report-page{
    box-shadow:none;
    margin:0;
    width:210mm;
    min-height:297mm;
    page-break-after:always;
  }
}
@page{size:A4;margin:0}
</style>

</head>
<body>
<div class="toolbar">
  <div class="title">Packing List Preview</div>
  <div class="actions">
    <a class="btn secondary" href="shipment_view.php?id=<?= e($id) ?>">Back</a>
    <button class="btn" onclick="window.print()">Print / Save PDF</button>
  </div>
</div>

<section class="report-page">
  <?php rpt_watermark(); ?>
  <div class="report-content">
    <?php rpt_company_header('PACKING LIST', $shipment, $statusText); ?>
    <?php rpt_party_boxes($shipment, true); ?>

    <table class="report-table">
      <thead>
        <tr>
          <th>Sr</th>
          <th>Item Description</th>
          <?php if($showOptional): ?><th><?= e($optionalTitle) ?></th><?php endif; ?>
          <th>Unit Type</th>
          <th>Serial Nos</th>
          <th class="num">Units</th>
          <th class="num">Qty / Unit</th>
          <th class="num">Total Qty</th>
        </tr>
      </thead>
      <tbody>
        <?php $sr = 0; foreach($rpt_rows as $g): $p = $g['p']; $sr++; ?>
        <tr>
          <td><?= $sr ?></td>
          <td>
            <b><?= e($p['product_name'] ?? '') ?></b>
            <?php if(rpt_has_value($p['des_col'] ?? '')): ?><br><?= e($p['des_col']) ?><?php endif; ?>
          </td>
          <?php if($showOptional): ?><td><?= e($p['optional_value'] ?? '') ?></td><?php endif; ?>
          <td><?= e($g['kind']) ?></td>
          <td><?= e(implode(', ', $g['serials'])) ?></td>
          <td class="num"><?= e(rpt_qty($g['packages'])) ?></td>
          <td class="num"><?= count($g['per']) === 1 ? e((string)array_key_first($g['per'])) : 'mixed' ?></td>
          <td class="num"><?= e(rpt_qty($g['qty'])) ?></td>
        </tr>
        <?php endforeach; ?>
        <tr class="total-row">
          <td colspan="<?= e($totalColspan) ?>">Total</td>
          <td class="num"><?= e(rpt_qty($totalPackages)) ?></td>
          <td></td>
          <td class="num"><?= e(rpt_qty($totalQty)) ?></td>
        </tr>
      </tbody>
    </table>

    <table class="report-table" style="margin-top:14px">
      <thead>
        <tr>
          <th>Weight Summary</th>
          <th class="num">Packed Qty</th>
          <th class="num">Units</th>
          <th class="num">Net Wt (Kg)</th>
          <th class="num">Gross Wt (Kg)</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach($rpt_wt as $w): $p = $w['p']; ?>
        <tr>
          <td><b><?= e($p['product_name'] ?? '') ?></b><?php if(rpt_has_value($p['des_col'] ?? '')): ?> · <?= e($p['des_col']) ?><?php endif; ?></td>
          <td class="num"><?= e(rpt_qty($w['qty'])) ?></td>
          <td class="num"><?= e(rpt_qty($w['packages'])) ?></td>
          <?php if($w['pending']): ?>
          <td class="num" colspan="2">weight pending</td>
          <?php else: ?>
          <td class="num"><?= e(rpt_num($w['net'], 3)) ?></td>
          <td class="num"><?= e(rpt_num($w['gross'], 3)) ?></td>
          <?php endif; ?>
        </tr>
        <?php endforeach; ?>
        <tr class="total-row">
          <td>Total<?= $rpt_pending ? ' (weight pending for ' . $rpt_pending . ' line' . ($rpt_pending === 1 ? '' : 's') . ')' : '' ?></td>
          <td class="num"><?= e(rpt_qty($totalQty)) ?></td>
          <td class="num"><?= e(rpt_qty($totalPackages)) ?></td>
          <td class="num"><?= e(rpt_num($totalNet, 3)) ?></td>
          <td class="num"><?= e(rpt_num($totalGross, 3)) ?></td>
        </tr>
      </tbody>
    </table>

    <div class="summary">
      <div class="box">
        <div class="box-title">Packing Note</div>
        <div class="box-body">All packages are marked according to invoice number and serial range. The above packing details are generated from the approved packing entry.</div>
      </div>
      <div class="amount-box">
        <div class="amount-title">Packing Summary</div>
        <div class="amount-line"><span>Total Packages</span><b><?= e(rpt_qty($totalPackages)) ?></b></div>
        <div class="amount-line"><span>Total Quantity</span><b><?= e(rpt_qty($totalQty)) ?></b></div>
        <div class="amount-line"><span>Net Weight</span><b><?= e(rpt_num($totalNet, 3)) ?> Kg</b></div>
        <div class="amount-line"><span>Gross Weight</span><b><?= e(rpt_num($totalGross, 3)) ?> Kg</b></div>
      </div>
    </div>

    <div class="sign-row">
      <div class="sign">Prepared By</div>
      <div class="sign">Authorized Signature & Stamp</div>
    </div>
  </div>
  <div class="footer"><span>Generated by ZAS Export Documentation System</span><span>Packing List | Page 1 of 1</span></div>
</section>
</body>
</html>
