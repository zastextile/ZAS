<?php
/*
  Navigation — declared as data, rendered as a folder tree.

  WHY THIS FILE EXISTS
  The sidebar had grown to ~20 flat links with the role rules written
  inline in the markup, which made it hard to read and risky to change.
  Here the whole menu is one array: every group, sub-group and page with
  the exact condition that shows it. The renderer below is the only place
  that writes markup.

  A LINK SHOWS IF ITS PAGE OPENS, AND ONLY THEN. Every 'show' condition
  below asks the same question the page itself asks at the top before it
  answers 403 — the function named beside it. Before this, the menu went by
  role alone, so a colleague without the Proforma permission saw the link
  and got "no permission"; and the opposite, colleagues could open every
  Production page but never saw the folder. If a page's guard changes, its
  line here changes with it; tests/zmenu_test.php opens every link the menu
  offers, as each kind of user, and fails on any refusal.
  A folder with nothing visible inside is dropped by the renderer, so a
  person with little access gets a short menu, not empty headings.

  STRUCTURE
    group  ->  items                     (two levels)
    group  ->  sub-group  ->  items      (three levels, used by Store)
*/

/* WORKER PAY (OLD SCREEN) LEAVES THE MENU BY ITSELF. People Finance pays
   production (contract) workers now, and carries in what was paid on the old
   screen. The old screen is only still needed for an active production worker
   who has production wages and no contractor under the same code in People
   Finance — the same rule as
   FinanceService::unlinkedWorkers(). Once there is none, the link goes. The
   page itself stays on the server (its history is still readable by its
   address). Worked out at most every five minutes per session; if the tables
   are not there, the link stays — never hide a screen somebody may need.
   The two tables were made with different text collations, so both sides of
   the code comparison are given the same one. */
function zas_menu_old_pay_needed(): bool {
    $now = time();
    if (isset($_SESSION['zas_oldpay']) && is_array($_SESSION['zas_oldpay']) && $now - (int) $_SESSION['zas_oldpay'][0] < 300) {
        return (bool) $_SESSION['zas_oldpay'][1];
    }
    try {
        $n = (int) db()->query("SELECT COUNT(*) FROM zp_workers w WHERE w.is_active = 1
              AND EXISTS (SELECT 1 FROM zp_entries en WHERE en.worker_id = w.id AND en.status = 'active') AND NOT EXISTS (
                SELECT 1 FROM att_fin_profiles f JOIN att_employees e ON e.id = f.employee_id
                 WHERE f.pay_type = 'contract'
                   AND CONVERT(LOWER(TRIM(COALESCE(NULLIF(TRIM(e.worker_code), ''), e.code))) USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(LOWER(TRIM(w.worker_code)) USING utf8mb4) COLLATE utf8mb4_unicode_ci)")->fetchColumn();
        $need = $n > 0;
    } catch (Throwable $e) {
        $need = true;
    }
    if (session_status() === PHP_SESSION_ACTIVE) $_SESSION['zas_oldpay'] = [$now, $need];
    return $need;
}

function zas_menu(): array {
    $admin      = is_admin();
    $colleague  = is_colleague();
    $staff      = is_staff();
    $prod       = is_production_staff();

    // office = everyone except the shop-floor-only and production-only roles
    $office     = !$staff && !$prod;
    $notProd    = !$prod;

    $inv = function (string $what) { return function_exists('inv_perm') ? inv_perm($what) : false; };
    $invAny = function_exists('inv_can_see') ? inv_can_see() : false;

    /* The pages' own checks, for the ones whose helper file is not loaded
       on every page (costing.php, export.php, imports.php, packing.php).
       Each is the same rule as the function named, written against the
       same columns, so the menu never pulls those files in. */
    $u    = current_user() ?: [];
    $zu   = function (string $m, string $a = 'v') use ($admin) { return function_exists('zu_can') ? zu_can($m, $a) : $admin; };
    // costing_perm(): admin, or a colleague holding that cost_ flag
    $cost = function (string $w) use ($admin, $colleague, $u) { return $admin || ($colleague && (int)($u['cost_' . $w] ?? 0) === 1); };
    // imp_can(): never staff or production, then the Imports tick box
    $imp  = function (string $m, string $a = 'v') use ($office, $zu) { return $office && $zu($m, $a); };
    // shipment_board.php: exp_can() for logistics, payments or costs
    $board = $office && ($zu('shiplog') || $zu('shippay') || $zu('shipcost'));
    // wt_may_use() -> pack_may_use(): admin, colleague, or staff with a shipment assigned.
    // Shipments, Packing List and Packing on Mobile use it too: they open for any
    // staff login, but with nothing assigned the list is empty, so no link.
    $packer = !$prod && ($admin || $colleague || (function_exists('assigned_shipment_ids') && assigned_shipment_ids() !== []));
    // the production pages: admin, colleague, production staff
    $prodAny = $admin || $colleague || $prod;
    // the Store pages: each by its own tick box, inv_can_open() in includes/inventory.php
    $st = function (string $m) use ($zu) { return function_exists('inv_can_open') ? inv_can_open($m) : $zu($m, 'v'); };

    return [
        [
            'label' => 'Dashboard', 'icon' => 'home', 'href' => 'dashboard.php',
            'show'  => $notProd,
        ],
        [
            'label' => 'Sales &amp; Export', 'icon' => 'ship',
            'show'  => $notProd,
            'items' => [
                ['label' => 'New Shipment',      'href' => 'shipment_form.php', 'show' => $office],
                ['label' => 'Shipments',         'href' => 'shipments.php',     'show' => $packer],
                ['label' => 'Packing List',      'href' => 'packing_list.php',  'show' => $packer],
                /* The phone version. Same shipments, same permission — it
                   asks the questions in the order the packing team meets
                   them, starting at the serial. */
                ['label' => 'Packing on Mobile', 'href' => 'm_pack.php',        'show' => $packer],
                /* Weight on its own: profiles per finished unit, linked to
                   each invoice line, the quantity taken from the packing. */
                ['label' => 'Weight',            'href' => 'weight.php',        'show' => $packer],
                ['label' => 'Proforma Invoices', 'href' => 'proforma.php',      'show' => $office && $cost('proforma')],
                /* what the B2B website shows each customer (owner, 5 Dec 2026) */
                ['label' => 'Customer portal',   'href' => 'portal_share.php',  'show' => $office && $zu('portal')],
                ['label' => 'CSV Import',        'href' => 'import_excel.php',  'show' => $office],
                /* The four per-shipment tabs are not listed here — they are
                   reached from the tab strip on the shipment, the same way
                   shipment_view.php always has been. Only the two screens that
                   stand on their own get a menu entry. */
                ['label' => 'Logistics Board',   'href' => 'shipment_board.php', 'show' => $board],
                ['label' => 'Service Providers', 'href' => 'exp_providers.php',  'show' => $office],
            ],
        ],
        /* IMPORTS — each link on its own tick box (Admin always). Someone
           with EFS but not Imports sees the two EFS links and no register. */
        [
            'label' => 'Imports', 'icon' => 'import',
            'show'  => $office,
            'items' => [
                ['label' => 'Import Register',  'href' => 'imp_register.php', 'show' => $imp('imp')],
                ['label' => 'New Import',       'href' => 'imp_new.php',      'show' => $imp('imp', 'c')],
                ['label' => 'EFS Reconciliation', 'href' => 'imp_efs_recon.php', 'show' => $imp('impefs')],
                ['label' => 'Opening Balances', 'href' => 'imp_opening.php',  'show' => $imp('impefs')],
            ],
        ],
        [
            'label' => 'Costing &amp; Products', 'icon' => 'tag',
            'show'  => $office || $admin || $colleague,
            'items' => [
                ['label' => 'Product Costing', 'href' => 'product_costing.php', 'show' => $office && $cost('view')],
                ['label' => 'Product Master',  'href' => 'product_master.php',  'show' => $admin || $colleague],
                ['label' => 'Part Library',    'href' => 'part_library.php',    'show' => $admin || $colleague],
                /* Every invoice and proforma line typed without a link, with a
                   suggestion each — link them in one sitting (line_links.php). */
                ['label' => 'Link Lines to Products', 'href' => 'line_links.php', 'show' => $admin || $colleague],
                /* The product list itself, out and back. The safety net before
                   a reset: whatever else is cleared, the products can return. */
                ['label' => 'Products CSV',       'href' => 'products_csv.php',  'show' => $admin || $colleague],
                /* Named for what it now does. It used to carry an operations
                   CSV as well, removed because that file had no Size column:
                   a product priced per size exported as identical-looking rows
                   and re-imported as "All sizes" whatever you meant. Operations
                   come from the Part Library or the Product Master grid. */
                ['label' => 'Set Quantities CSV', 'href' => 'set_quantities_csv.php', 'show' => $admin || $colleague],
                ['label' => 'Cost Audit',      'href' => 'cost_audit.php',      'show' => $admin],
                ['label' => 'Link Costing Items', 'href' => 'costing_items_link.php', 'show' => $admin],
            ],
        ],
        [
            'label' => 'Production', 'icon' => 'gear',
            'show'  => $prodAny,
            'items' => [
                ['label' => 'Production Dashboard',  'href' => 'production_dashboard.php', 'show' => $prodAny],
                /* every order in production, stage by stage, and each one in detail */
                ['label' => 'Order Status',          'href' => 'production_reports.php?r=fin&g=ord', 'show' => $prodAny],
                ['label' => 'Daily Production Entry','href' => 'production_entry.php',     'show' => $prodAny],
                ['label' => 'Production Reports',    'href' => 'production_reports.php',   'show' => $prodAny],
                ['label' => 'Production Workers',    'href' => 'production_workers.php',   'show' => $admin || $colleague],
                ['label' => 'Assembly — Make Sets', 'href' => 'production_assembly.php',  'show' => $admin || $colleague],
                ['label' => 'Worker Pay (old screen)', 'href' => 'production_pay.php',       'show' => ($admin || $colleague) && zas_menu_old_pay_needed()],
                /* One order pays more for one operation — a tighter hem, a
                   quality parameter in the contract. Amended there, not on the
                   product, so no other order moves. A colleague may read it;
                   only an admin may change a rate, which the page enforces. */
                ['label' => 'Order Rate Amendments', 'href' => 'production_order_rates.php', 'show' => $admin || $colleague],
                /* edit or cancel booked work with a reason; colleagues too (owner, 22 Nov 2026) */
                ['label' => 'Correct Entries',       'href' => 'production_amend.php',     'show' => $admin || $colleague],
                /* For one moment only: sweeping away the rough dummy data
                   before the real data-entry team starts. Admin, and it makes
                   you type the word. */
                /* THE OLD RESET TOOL IS OFF THE MENU.
                   It clears the OLD production_* tables. The rebuilt module
                   keeps its data in zp_* tables, so that tool would now report
                   success while clearing nothing anyone can see — the most
                   confusing possible outcome. The file is left on disk rather
                   than deleted, because it is still the only way to clear the
                   old tables if that is ever wanted. */
            ],
        ],
        [
            'label' => 'Store &amp; Inventory', 'icon' => 'box',
            'show'  => $invAny || $admin,
            'groups' => [
                [
                    'label' => 'Masters',
                    'items' => [
                        ['label' => 'Item Master',        'href' => 'inv_items.php',    'show' => $st('invmast')],
                        ['label' => 'Parties',            'href' => 'inv_parties.php',  'show' => $st('invmast')],
                    ],
                ],
                [
                    'label' => 'Transactions',
                    'items' => [
                        /* Each by its own tick box: Gate shows the gate
                           screens, not the whole store. */
                        ['label' => 'Gate Inward',      'href' => 'inv_gate.php?dir=in',      'show' => $st('gate')],
                        ['label' => 'Gate Outward',     'href' => 'inv_gate.php?dir=out',     'show' => $st('gate')],
                        ['label' => 'Store Issue',      'href' => 'inv_store.php?type=issue', 'show' => $st('store')],
                        ['label' => 'Store Return',     'href' => 'inv_store.php?type=return','show' => $st('store')],
                        ['label' => 'Consumption',      'href' => 'inv_consume.php',          'show' => $st('consume')],
                        /* The phone version of the two screens above. Same
                           tables, same permission; it only ever writes a
                           draft and cannot post. Shown to anyone who can
                           raise a gate pass, so a gatekeeper can find it
                           once and then add it to their home screen. */
                        ['label' => 'Gate on Mobile',   'href' => 'm_gate.php?dir=in',        'show' => $inv('gate')],
                    ],
                ],
                [
                    'label' => 'Stock',
                    'items' => [
                        /* Opening stock sits under Stock, not Transactions.
                           It is not something that happens during the week —
                           it is how a balance starts, and it belongs beside
                           the screens that show balances. */
                        ['label' => 'Opening Stock',  'href' => 'inv_opening.php',          'show' => $st('opening')],
                        ['label' => 'Current Stock',  'href' => 'inv_stock.php',            'show' => $st('stockrep')],
                        ['label' => 'Stock Ledger',   'href' => 'inv_ledger.php',           'show' => $st('stockrep')],
                        ['label' => 'Floor Balance',  'href' => 'inv_store.php?tab=bal',    'show' => $st('stockrep') || $st('store')],
                        ['label' => 'Stock Health',   'href' => 'inv_verify.php',           'show' => $st('stockrep')],
                    ],
                ],
                [
                    'label' => 'Contracts',
                    'items' => [
                        ['label' => 'All Contracts',      'href' => 'inv_contracts.php',                    'show' => $st('contract')],
                        ['label' => 'Purchase',           'href' => 'inv_contracts.php?type=purchase',      'show' => $st('contract')],
                        ['label' => 'Sales',              'href' => 'inv_contracts.php?type=sales',         'show' => $st('contract')],
                        ['label' => 'Job Work — we send', 'href' => 'inv_contracts.php?type=jobwork_out',   'show' => $st('contract')],
                        ['label' => 'Job Work — we do',   'href' => 'inv_contracts.php?type=jobwork_in',    'show' => $st('contract')],
                    ],
                ],
                [
                    'label' => 'Costing &amp; Charges',
                    'items' => [
                        ['label' => 'Order Costing Control', 'href' => 'inv_ordercost.php',              'show' => $st('contract')],
                        ['label' => 'Job Work — we charge',  'href' => 'inv_jobwork.php?dir=receivable', 'show' => $st('jobwork')],
                        ['label' => 'Job Work — we are charged', 'href' => 'inv_jobwork.php?dir=payable','show' => $st('jobwork')],
                        ['label' => 'Production Exceptions',  'href' => 'inv_exceptions.php',            'show' => $st('stockrep')],
                    ],
                ],
            ],
        ],
        /* ATTENDANCE & OVERTIME. Shown only to somebody holding one of the
           Attendance permissions (User Access); nobody has them until an
           admin ticks the boxes, so on the day this is uploaded the menu is
           unchanged for everyone but admins. The phone app is a separate
           installable app under att/ — the link is here so a gatekeeper or
           HOD can find it once and add it to their home screen. */
        [
            'label' => 'Attendance', 'icon' => 'shield',
            'show'  => $zu('atthr') || $zu('attadm') || $zu('attgate', 'c') || $zu('atthod', 'c')
                       || $zu('attot') || $zu('attotap') || $zu('attotvf') || $zu('attpay') || $zu('attrep') || zfin_can_open(),
            'items' => [
                ['label' => 'Setup',                'href' => 'att_setup.php',             'show' => $zu('attadm')],
                ['label' => 'Overtime',             'href' => 'att_overtime.php',
                 'show' => $zu('attot') || $zu('attotap') || $zu('attotvf') || $zu('attpay')],
                ['label' => 'Reports',              'href' => 'att_reports.php',           'show' => $zu('attrep')],
                ['label' => 'People Finance (Pay)', 'href' => 'att_finance.php',           'show' => zfin_can_open()],
                ['label' => 'Reconciliation (HR)',  'href' => 'att_hr_reconciliation.php', 'show' => $zu('atthr')],
                ['label' => 'Gate / HOD phone app', 'href' => 'att/',                      'show' => $zu('attgate', 'c') || $zu('atthod', 'c')],
            ],
        ],
        [
            'label' => 'Tools', 'icon' => 'search',
            'show'  => $office,
            'items' => [
                ['label' => 'AI Search', 'href' => 'search.php', 'show' => $office],
            ],
        ],
        [
            'label' => 'Administration', 'icon' => 'shield',
            'show'  => $admin,
            'items' => [
                ['label' => 'Users',            'href' => 'users.php',     'show' => $admin],
                /* Directly under Users, because it is the other half of
                   setting a person up: the role goes on Users, everything
                   they may do goes here. */
                ['label' => 'User Access',      'href' => 'user_access.php','show' => $admin],
                ['label' => 'Settings',         'href' => 'settings.php',  'show' => $admin],
                ['label' => 'Inventory Setup',  'href' => 'inv_setup.php', 'show' => $admin],
                ['label' => 'Export Masters',   'href' => 'exp_settings.php', 'show' => $admin],
                ['label' => 'Start Again (clear trial data)', 'href' => 'inv_reset.php', 'show' => $admin],
            ],
        ],
    ];
}

/* Tiny inline icons — no icon library, no web font, nothing to load. */
function zas_menu_icon(string $name): string {
    $p = [
        'home'   => '<path d="M3 10.5 10 4l7 6.5V17a1 1 0 0 1-1 1h-4v-5H8v5H4a1 1 0 0 1-1-1z"/>',
        'ship'   => '<path d="M3 13l1.5 4h11L17 13M5 13V7l5-3 5 3v6M8 9h4"/>',
        'tag'    => '<path d="M3 3h6l8 8-6 6-8-8V3z"/><circle cx="6.5" cy="6.5" r="1.2"/>',
        'gear'   => '<circle cx="10" cy="10" r="3"/><path d="M10 2v2m0 12v2M2 10h2m12 0h2M4.6 4.6l1.4 1.4m8 8 1.4 1.4m0-10.8-1.4 1.4m-8 8-1.4 1.4"/>',
        'box'    => '<path d="M3 6.5 10 3l7 3.5v7L10 17l-7-3.5z"/><path d="M3 6.5 10 10l7-3.5M10 10v7"/>',
        'import' => '<path d="M10 3v9m0 0-3.5-3.5M10 12l3.5-3.5"/><path d="M3.5 13.5V16a1 1 0 0 0 1 1h11a1 1 0 0 0 1-1v-2.5"/>',
        'search' => '<circle cx="8.5" cy="8.5" r="5"/><path d="m12.5 12.5 4 4"/>',
        'shield' => '<path d="M10 2.5 16 5v5c0 4-2.6 6.6-6 7.5-3.4-.9-6-3.5-6-7.5V5z"/>',
    ];
    $d = $p[$name] ?? $p['box'];
    return '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">' . $d . '</svg>';
}

/* Is this href the page we are on? Compares file names only, so a link
   carrying a query string still highlights its own page. */
function zas_menu_active(string $href): bool {
    static $self = null;
    if ($self === null) $self = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    return basename(explode('?', $href)[0]) === $self;
}

function zas_render_menu(): void {
    $menu = zas_menu();
    $self = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    ?>
    <div class="zm-find">
      <input type="text" id="zmFind" placeholder="Find a page…  press /" autocomplete="off" spellcheck="false">
    </div>
    <nav class="zm" id="zmNav">
    <?php foreach ($menu as $gi => $g):
        if (empty($g['show'])) continue;

        /* A group with a direct href is a single link, not a folder. */
        if (!empty($g['href'])) {
            $on = zas_menu_active($g['href']); ?>
            <a class="zm-solo<?= $on ? ' on' : '' ?>" href="<?= e($g['href']) ?>">
              <i class="zm-ico"><?= zas_menu_icon($g['icon'] ?? 'box') ?></i><span><?= $g['label'] ?></span>
            </a>
        <?php continue; }

        /* Collect visible children, and work out whether this group holds
           the current page (so it opens itself). */
        $rows = []; $groupActive = false;
        if (!empty($g['groups'])) {
            foreach ($g['groups'] as $sg) {
                $sub = [];
                foreach ($sg['items'] as $it) {
                    if (empty($it['show'])) continue;
                    $on = zas_menu_active($it['href']);
                    if ($on) $groupActive = true;
                    $sub[] = $it + ['on' => $on];
                }
                if ($sub) $rows[] = ['label' => $sg['label'], 'items' => $sub];
            }
        } else {
            $sub = [];
            foreach ($g['items'] ?? [] as $it) {
                if (empty($it['show'])) continue;
                $on = zas_menu_active($it['href']);
                if ($on) $groupActive = true;
                $sub[] = $it + ['on' => $on];
            }
            if ($sub) $rows[] = ['label' => '', 'items' => $sub];
        }
        if (!$rows) continue;
        $gid = 'zmg' . $gi;
    ?>
      <div class="zm-grp<?= $groupActive ? ' open' : '' ?>" data-g="<?= e($gid) ?>">
        <button class="zm-head" type="button" aria-expanded="<?= $groupActive ? 'true' : 'false' ?>">
          <i class="zm-ico"><?= zas_menu_icon($g['icon'] ?? 'box') ?></i>
          <span><?= $g['label'] ?></span>
          <i class="zm-caret"></i>
        </button>
        <div class="zm-body">
          <?php foreach ($rows as $r): ?>
            <?php if ($r['label'] !== ''): ?><div class="zm-sub"><?= e($r['label']) ?></div><?php endif; ?>
            <?php foreach ($r['items'] as $it): ?>
              <a class="zm-item<?= $it['on'] ? ' on' : '' ?>" href="<?= e($it['href']) ?>"><?= $it['label'] ?></a>
            <?php endforeach; ?>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endforeach; ?>
      <p class="zm-empty" id="zmEmpty">No page matches that.</p>
    </nav>

    <style>
    .zm-find{padding:0 4px 10px}
    .zm-find input{width:100%;padding:8px 11px;border-radius:9px;border:1px solid rgba(255,255,255,.16);
      background:rgba(255,255,255,.07);color:#eaf1ff;font-size:12px;font-family:inherit}
    .zm-find input::placeholder{color:#7f9ab9}
    .zm-find input:focus{outline:none;border-color:#0ea8c9;background:rgba(255,255,255,.12)}
    .zm{display:flex;flex-direction:column;gap:2px}
    /* Every rule below is written with two classes on purpose. The theme
       already styles `.nav a`, which is more specific than a single class
       and would otherwise override this menu — including a decorative dot
       via `.nav a:before` that has no place in a folder tree. */
    .zm .zm-ico{flex:0 0 auto;width:17px;height:17px;display:inline-flex;opacity:.85}
    .zm .zm-ico svg{width:17px;height:17px}
    .zm .zm-solo::before,.zm .zm-item::before,.zm .zm-head::before{content:none;display:none}
    .zm .zm-solo,.zm .zm-head{display:flex;align-items:center;gap:10px;width:100%;padding:9px 10px;border-radius:9px;
      border:1px solid transparent;background:transparent;color:#cfe0f5;font-size:12.5px;font-weight:600;
      font-family:inherit;text-align:left;cursor:pointer;text-decoration:none}
    .zm .zm-solo:hover,.zm .zm-head:hover{background:rgba(255,255,255,.07);color:#fff}
    .zm .zm-solo.on{background:rgba(14,168,201,.20);color:#fff;border-color:rgba(14,168,201,.45)}
    .zm .zm-head span{flex:1}
    .zm .zm-caret{width:0;height:0;border-left:4px solid currentColor;border-top:3.5px solid transparent;
      border-bottom:3.5px solid transparent;opacity:.6;transition:transform .18s ease}
    .zm .zm-grp.open .zm-caret{transform:rotate(90deg)}
    .zm .zm-body{display:none;padding:2px 0 6px 27px;margin-left:5px;border-left:1px solid rgba(255,255,255,.12)}
    .zm .zm-grp.open .zm-body{display:block}
    .zm .zm-sub{font-size:9.5px;text-transform:uppercase;letter-spacing:.08em;color:#7793b5;font-weight:800;padding:9px 8px 4px}
    .zm .zm-item{display:block;padding:7px 9px;border-radius:7px;color:#a9c1dc;font-size:12px;font-weight:600;
      text-decoration:none;gap:0}
    .zm .zm-item:hover{background:rgba(255,255,255,.07);color:#fff}
    .zm .zm-item.on{background:rgba(14,168,201,.22);color:#fff}
    .zm-empty{display:none;color:#7f9ab9;font-size:11.5px;padding:10px;margin:0}
    .zm.filtering .zm-body{display:block}
    .zm.filtering .zm-caret{opacity:.25}
    .zm-hide{display:none !important}
    @media (prefers-reduced-motion:reduce){.zm-caret{transition:none}}
    </style>

    <script>
    (function(){
      var nav=document.getElementById('zmNav'), find=document.getElementById('zmFind');
      if(!nav) return;
      var KEY='zasMenuOpen';

      /* Remember which folders the user left open. The folder holding the
         current page always opens regardless of what was saved. */
      var saved={};
      try{ saved=JSON.parse(localStorage.getItem(KEY)||'{}'); }catch(e){ saved={}; }
      nav.querySelectorAll('.zm-grp').forEach(function(g){
        var id=g.dataset.g;
        if(g.classList.contains('open')) return;           // holds current page
        if(saved[id]) g.classList.add('open');
      });

      nav.addEventListener('click',function(ev){
        var head=ev.target.closest('.zm-head');
        if(!head||!nav.contains(head)) return;
        var g=head.parentNode, open=g.classList.toggle('open');
        head.setAttribute('aria-expanded',open?'true':'false');
        saved[g.dataset.g]=open;
        try{ localStorage.setItem(KEY,JSON.stringify(saved)); }catch(e){}
      });

      /* Type to filter. Shows every matching page across all folders at
         once, so a page three levels down is one keystroke away. */
      function filter(){
        var q=(find.value||'').trim().toLowerCase();
        var any=false;
        nav.classList.toggle('filtering',q.length>0);
        nav.querySelectorAll('.zm-grp').forEach(function(g){
          var hits=0;
          g.querySelectorAll('.zm-item').forEach(function(a){
            var m=!q||a.textContent.toLowerCase().indexOf(q)>-1;
            a.classList.toggle('zm-hide',!m);
            if(m) hits++;
          });
          g.querySelectorAll('.zm-sub').forEach(function(s){
            var n=s.nextElementSibling,shown=false;
            while(n&&!n.classList.contains('zm-sub')){
              if(n.classList.contains('zm-item')&&!n.classList.contains('zm-hide')) shown=true;
              n=n.nextElementSibling;
            }
            s.classList.toggle('zm-hide',!shown);
          });
          var headMatch=!q||g.querySelector('.zm-head span').textContent.toLowerCase().indexOf(q)>-1;
          if(headMatch&&q){ g.querySelectorAll('.zm-item').forEach(function(a){a.classList.remove('zm-hide');}); hits=1; }
          g.classList.toggle('zm-hide',q.length>0&&hits===0);
          if(hits) any=true;
        });
        nav.querySelectorAll('.zm-solo').forEach(function(a){
          var m=!q||a.textContent.toLowerCase().indexOf(q)>-1;
          a.classList.toggle('zm-hide',!m);
          if(m) any=true;
        });
        document.getElementById('zmEmpty').style.display=(q&&!any)?'block':'none';
      }
      find.addEventListener('input',filter);
      find.addEventListener('keydown',function(e){
        if(e.key==='Escape'){ find.value=''; filter(); find.blur(); }
        if(e.key==='Enter'){
          var first=nav.querySelector('.zm-item:not(.zm-hide), .zm-solo:not(.zm-hide)');
          if(first) window.location.href=first.getAttribute('href');
        }
      });

      /* "/" from anywhere jumps to the finder — the fastest way to reach
         any screen without lifting a hand off the keyboard. */
      document.addEventListener('keydown',function(e){
        if(e.key==='/'&&!/^(INPUT|TEXTAREA|SELECT)$/.test((e.target.tagName||''))&&!e.target.isContentEditable){
          e.preventDefault(); find.focus(); find.select();
        }
      });
    })();
    </script>
    <?php
}
