# ZAS Customer Portal API

A **read-only** JSON API inside the Cloudways app (`public_html/portal_api.php`) that lets the **ZAS B2B website (Cloudflare)** show each customer what staff have shared with them.

- Staff choose what is shared on **Sales & Export › Customer portal** (`portal_share.php`).
- The website's **server** (a Cloudflare Worker) calls this API **only when a customer presses Refresh**. Nothing is pushed and nothing polls.
- Browsers never call this API. There is no user login: every request is signed with a shared secret (HMAC-SHA256).

---

## 1. Create a key

On any computer with PHP:

```bash
php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
```

This prints 64 hex characters, which is the **secret**. Choose a short **key id**, for example `web1`.

## 2. Store it on Cloudways (never in git, never in a zip)

Create the file **beside `public_html`, never inside it**. On Cloudways, the app folder itself is locked (`mkdir config` gives "Permission denied"), so use `private_html`. It is Cloudways' folder for private files and is not served on the web:

```
/home/master/applications/eqjpvvvmyz/private_html/portal_keys.php
```

```php
<?php
return [
    'web1' => 'PASTE_THE_64_HEX_SECRET_HERE',
    // to switch a key off without deleting it:
    // 'web0' => ['secret' => '…', 'enabled' => false],
];
```

The app reads the first file it finds: `<app folder>/config/portal_keys.php`, then `<app folder>/private_html/portal_keys.php`.

Alternatively, set the environment variable `ZAS_PORTAL_KEYS` to `{"web1":"<secret>"}`. If it is set, it wins over the file.

A secret shorter than 64 hex characters (32 bytes) is ignored.

**To rotate a key:** add `web2` with a new secret, switch the website to it, then remove `web1`.

## 3. Store the same secret in Cloudflare

```bash
wrangler secret put CLOUDWAYS_PORTAL_KEY_ID     # web1
wrangler secret put CLOUDWAYS_PORTAL_SECRET     # the same 64 hex characters
```

The base URL is `https://invoice.thqlinen.com/portal_api.php`.

---

## 4. Signing every request

Headers:

| Header | Value |
|---|---|
| `X-ZAS-Key` | key id, e.g. `web1` |
| `X-ZAS-Timestamp` | unix seconds; must be within ±300 s of the server |
| `X-ZAS-Nonce` | 32 random hex characters, never reused |
| `X-ZAS-Signature` | hex HMAC-SHA256, see below |

```
string_to_sign = "GET" + "\n" + REQUEST_URI + "\n" + timestamp + "\n" + nonce + "\n" + hex(sha256(body))
signature      = hex(hmac_sha256(secret, string_to_sign))
```

- `REQUEST_URI` is the path **and** query exactly as sent, e.g. `/portal_api.php?r=%2Fparty%2F142%2Finvoices&page=1`.
- The body is empty for GET, so `hex(sha256(""))` = `e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855`.

Cloudflare Worker example:

```js
async function zas(env, route, params = {}) {
  const qs = new URLSearchParams({ r: route, ...params }).toString();
  const uri = '/portal_api.php?' + qs;
  const ts = Math.floor(Date.now() / 1000).toString();
  const nonce = [...crypto.getRandomValues(new Uint8Array(16))].map(b => b.toString(16).padStart(2, '0')).join('');
  const bodyHash = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';
  const toSign = `GET\n${uri}\n${ts}\n${nonce}\n${bodyHash}`;
  const key = await crypto.subtle.importKey('raw', new TextEncoder().encode(env.CLOUDWAYS_PORTAL_SECRET), { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);
  const sig = [...new Uint8Array(await crypto.subtle.sign('HMAC', key, new TextEncoder().encode(toSign)))].map(b => b.toString(16).padStart(2, '0')).join('');
  return fetch('https://invoice.thqlinen.com' + uri, { headers: {
    'X-ZAS-Key': env.CLOUDWAYS_PORTAL_KEY_ID, 'X-ZAS-Timestamp': ts, 'X-ZAS-Nonce': nonce, 'X-ZAS-Signature': sig } });
}
```

The **secret is the hex string itself**, used as the HMAC key bytes in UTF-8, exactly as PHP's `hash_hmac('sha256', $s, $secret)` does.

**The website decides which customer is signed in.** It must map its own logged-in user to a party id on its server and never take the party id from the browser.

---

## 5. Rules the API never bends

- **Methods and transport:** GET only (other methods get 405) and HTTPS only.
- **Rejected requests:**
  - unknown or disabled key → **403** `forbidden`
  - timestamp outside ±300 s → **401** `expired`
  - nonce already used → **401** `replay`
  - signature wrong → **401** `bad_signature`
  - more than 120 requests a minute per key → **429** `rate_limited`
- **Rates are hidden by default (v2):** a new share starts with `show_rates = 0`. Staff switch rates on per record, or use "Show / Hide rates for all records of this customer" on the Customer portal page (logged in the history). Records shared before v2 keep their setting.
- **Every record is checked twice:**
  1. A share row must be ON for **that customer**.
  2. The record must still pass the rules: locked invoice; non-draft proforma that is in production or converted; final, latest, non-internal document.
- **One answer for "no":** "not shared", "another customer's" and "does not exist" all return the same **404** `not_found`.
- **Never returned:**
  - costing, final costing and rate history
  - shipment costs, `freight_agreed_*`, `freight_provider_id` and freight quotes
  - `pkr_credited`, `pkr_rate`, and bank or supplier data
  - staff names and audit logs
  - draft or unlocked invoices, draft proformas, and archived or superseded documents
  - **internal document types:** every Customs or Chamber document, GD, Commission Invoice, Freight Invoice, Clearing Agent Bill, Transport Bill, Bank Documents and TT / SWIFT Proof. A type added later with "Customs" or "Chamber" in its name is blocked too.
- **Response headers:** `Content-Type: application/json; charset=utf-8`, `Cache-Control: private, no-store`, `X-Content-Type-Options: nosniff`.
- **Logging:** every call is logged in `portal_api_log` (kept 90 days).
- **Time:** all times are ISO-8601 with an offset (factory time, `+05:00`).

**Portal lines (name, price, quantity).** On the Customer portal page, staff may give an invoice or proforma line a portal-only name, price and quantity:
- The quantity stays on the **safe side**: more than 0, and the same as or **less than** the real quantity, never more. A higher value is refused.
- `qty`, `amount`, `total` and `total_qty` in the API (and the `/print` pages) follow these portal values.
- The app's invoice is **never** changed.
- The **packing list** keeps its real cartons and pieces.
- The **statement** always uses the real invoice amounts.

**Line ids.**
- Every invoice item, proforma line and packing line carries its database id as `line_id`, plus `product_code` from the Product Master (null if the line is not linked).
- Invoice and proforma line ids are stable: lines are updated in place, and MySQL never reuses an id.
- **Packing lines are different.** Packing rows that come from the phone packing screen are written again whenever that packing changes, so a packing `line_id` can change.
- To save anything against packing, key it to **`invoice_line_id`**, the stable invoice line the packing row belongs to.

---

## 6. Endpoints

Every route is passed as `?r=…`. List routes accept `page` (from 1) and `per_page` (max 50, default 25).

**Routes that don't start with `/party/{id}`** (`/invoice`, `/packing`, `/document`, `/parcel`, `/print`) **also need `&party={id}`**. That is the customer the website is asking for.

Success: `{"ok":true,"data":…,"page":1,"per_page":25,"total":N,"generated_at":"…"}` (paging fields only on lists).
Error: `{"ok":false,"error":"code","message":"short text"}`.

### `/health`
```json
{"ok":true,"data":{"ok":true,"version":"1.0","time":"2026-12-05T17:09:26+05:00"},"generated_at":"…"}
```

### `/parties?q=nor&page=1`
Active customers, for the website admin to link an account to a customer.
```json
{"ok":true,"data":[{"id":11,"code":"C-NOR","name":"Nordic Home AB","country":"Sweden","city":null,"email":"buyer@nordic.test"}],"page":1,"per_page":25,"total":1,…}
```

### `/party/{id}`
```json
{"ok":true,"data":{"id":11,"code":"C-NOR","name":"Nordic Home AB","country":"Sweden","currency":"USD","payment_terms":null,"incoterm":null,
 "destination_port":null,"contact_person":null,"email":"buyer@nordic.test",
 "counts":{"proformas":1,"invoices":2,"documents":3,"parcels":1},"statement_shared":true}}
```

### `/party/{id}/invoices?page=`
```json
[{"id":1,"invoice_no":"ZT-118","invoice_date":"2026-11-14","po_no":"PO-77","currency":"USD","total":17550,"total_qty":2100,"cartons":105,
  "logistics_status":null,"show_rates":true,"packing_shared":true,"tracking_shared":true,
  "pi_nos":["PI-977"],"etd":null,"eta":"2026-12-20","arrived_on":null,"vessel_name":"MSC ALINA"}]
```
- `total` is null when the invoice is shared without rates.
- **v2:** `pi_nos` (the proformas converted into this invoice), `etd`, `eta`, `arrived_on` and `vessel_name` are filled **only when the invoice's tracking is shared**; otherwise all five are null.

### `/invoice/{id}?party={id}`
```json
{"id":1,"invoice_no":"ZT-118","invoice_date":"2026-11-14","po_no":"PO-77","currency":"USD","total":17550,"total_qty":2100,"cartons":105,"show_rates":true,
 "buyer_name":"Nordic Home AB","buyer_country":null,"destination_port":null,"payment_terms":null,"option_title":"Style",
 "items":[{"line_id":1,"line_no":1,"product_code":"DCS-S-135","product":"Nordic Duvet Set (Single)","description":"Single 135x200","option":"NH-01",
           "qty":1200,"unit":"set","rate":9,"amount":10800}],
 "charges":[{"name":"Discount","amount":0}],
 "packing_shared":true,"tracking_shared":true,
 "logistics":{"vessel_name":"MSC ALINA","voyage_no":"612W","etd":null,"eta":"2026-12-20","actual_arrival_date":null,"bl_no":"MSCU123","bl_date":null,
              "last_event":"Transshipment","last_location":"Colombo","tracking_updated_at":"2026-12-05T17:08:58+05:00"},
 "containers":[{"id":1,"container_no":"MSCU7654321","size_type":"40' HC","seal_no":"SL-55","cartons":105}]}
```
- Without rates: `rate`, `amount`, `charges` and `total` are null.
- `logistics` and `containers` are null unless tracking is shared.

### `/party/{id}/packing?page=` and `/packing/{invoice_id}?party={id}`
The list returns, per invoice: `invoice_id`, `invoice_no`, `invoice_date`, `cartons`, `qty`, `net_kg`, `gross_kg`. The detail returns:
```json
{"invoice_id":1,"invoice_no":"ZT-118","invoice_date":"2026-11-14",
 "lines":[{"line_id":7,"invoice_line_id":1,"packing_group_id":null,"product_code":"DCS-S-135","carton_from":1,"carton_to":60,"packages":60,"unit":"Carton",
           "product":"Nordic Duvet Set (Single)","description":"Single 135x200","option":"NH-01","pcs_per_carton":20,"qty":1200,"net_kg":540,"gross_kg":582}],
 "totals":{"cartons":105,"qty":2100,"net_kg":1035,"gross_kg":1113}}
```

### `/party/{id}/proformas?page=`
One PI with two lines (from the test run, rates shown):
```json
[
  {
    "id": 1,
    "pi_no": "PI-977",
    "date": "2026-10-01",
    "currency": "USD",
    "total": 17375,
    "status": "confirmed",
    "production_status": "not_started",
    "po_no": null,
    "show_rates": true,
    "items": [
      {
        "line_id": 1,
        "product_code": "DCS-D-200",
        "description": "Nordic Duvet — Percale (Double)",
        "product": "Nordic Duvet",
        "size": "Double",
        "qty": 2250,
        "unit": "set",
        "rate": 7.5,
        "amount": 16875,
        "progress": {
          "cut": 2000,
          "stitched": 1200,
          "packed": 500,
          "ready": 500,
          "dispatched": null
        }
      },
      {
        "line_id": 4,
        "product_code": "PC-STD",
        "description": "Pillow Case — Oxford (Standard)",
        "product": "Pillow Case",
        "size": "Standard",
        "qty": 500,
        "unit": "pc",
        "rate": 1,
        "amount": 500,
        "progress": null
      }
    ],
    "progress": {
      "ordered": 2750,
      "cut": 2000,
      "stitched": 1200,
      "packed": 500,
      "ready": 500,
      "dispatched": 0
    }
  }
]
```
- **`po_no`:** the buyer's PO stored on the PI. The app keeps no PO field on a proforma today, so it is `null`.
- **Each line:**
  - `line_id`: the stable `proforma_items.id`, never reused;
  - `product_code`, `product`, `size`, `qty`, `unit`;
  - `rate` and `amount`: only when the PI is shared with rates;
  - `progress`: in pieces of the ordered product (a duvet set counts once, not once per part).
- **Where line progress comes from:** the Daily Production records, the same figures as Production Reports › Finished products.
  - `cut`: the first stage;
  - `stitched`: the stage named Stitching / Singer / Sewing, else the last stage before packing;
  - `packed`: a stage named Packing; null if there is none;
  - `ready`: complete products;
  - `dispatched`: always null per line, because invoice lines carry no link back to a PI line.
- **Line `progress` is null** for a line the production system does not follow.
- **The whole PI's `progress`:**
  - `ordered`: the quantities the portal shows;
  - `cut` / `stitched` / `packed` / `ready`: the sum over the lines (null if no line tracks that stage);
  - `dispatched`: the quantity on the locked invoice this PI was converted into (0 if none yet). It is null when that invoice was made from several PIs together, because the quantity cannot be split.
  - It is null when the PI is not in production.
- **Capping:** no stage ever reads more than the line's quantity as the portal shows it.
- **Without rates:** `rate`, `amount` and `total` are null, and `/print/proforma` returns 409 `rates_hidden`.

### `/party/{id}/documents?page=`
```json
[{"id":5,"invoice_no":"ZT-118","doc_type":"Certificate of Origin","version":2,"stage":"final","uploaded_at":"…","shared_at":"…",
  "file_name":"CO-ZT118.pdf","size_bytes":81234,"mime":"application/pdf"}]
```

### `/document/{id}/file?party={id}`
This streams the file itself with `Content-Disposition: attachment`. It never returns a public or signed URL.

### `/party/{id}/tracking?since=ISO`
`since` is optional: when given, only the containers and parcels updated since then are returned.
```json
{"containers":[{"invoice_id":1,"invoice_no":"ZT-118","container_no":"MSCU7654321","size_type":"40' HC","status":"Transshipment","last_event":"Transshipment",
                "last_location":"Colombo","eta":"2026-12-20","vessel_name":"MSC ALINA","updated_at":"…",
                "events":[{"event_at":"2026-12-05T17:08:00+05:00","status":"Transshipment","location":"Colombo","note":null}]}],
 "parcels":[{"id":1,"kind":"original_documents","contents":"Original BL","courier":"DHL","awb_no":"1234567890","tracking_url":null,"sent_on":null,"eta":null,
             "status":"in_transit","last_event":null,"last_location":null,"delivered_on":null,"updated_at":"…",
             "events":[{"event_at":"…","status":"in_transit","location":"Leipzig","note":null}]}]}
```
Only events marked "visible to customer" are sent.

### `/parcel/{id}?party={id}`
Returns one shared parcel with all its visible events.

### `/party/{id}/statement`
This route only works when the statement is shared. It returns lines per currency, oldest first, with a running balance:
- invoices: the real total, on the debit side
- non-void payments: on the credit side

Which invoices are included:
- every locked invoice linked to the customer (`shipments.party_id`);
- **plus** every older locked invoice with no customer on it that staff have shared with this customer, whether shared as invoice, packing list or tracking.

An unlinked invoice that is not shared, is shared with another customer, or was switched off is never included.

No bank or PKR fields are included.
```json
{"party_id":11,"currencies":{"USD":{"debit_total":17250,"credit_total":5000,"balance":12250,
  "lines":[{"date":"2025-06-01","type":"invoice","invoice_no":"ZT-090","reference":"ZT-090","currency":"USD","debit":3000,"credit":0,"balance":3000}, …]}}}
```

### `/print/{invoice|packing|proforma}/{id}?party={id}`
Returns the app's **own print page** (HTML) for that record, only after the share check passes.
- An invoice shared without rates prints with `invoice_print_norate.php`.
- A proforma shared without rates returns 409 `rates_hidden`.
- Portal names and prices are applied.
- The app's toolbar is hidden.
- A `<base>` tag lets the page's images (for example the signature) load from the app.

### `/party/{id}/changes?since=ISO`
`since` is required. The website can refresh just what changed:
```json
[{"type":"invoice","id":1,"changed_at":"…"},{"type":"parcel","id":3,"changed_at":"…"},{"type":"tracking","id":1,"changed_at":"…"}]
```

---

## 7. Testing

```bash
php tools/portal_api_test.php
```

The test:
- needs a scratch MySQL database whose name contains "test" (it is wiped);
- refuses to run if `public_html/config/config.php` exists;
- builds two customers with invoices, proformas, documents, tracking and parcels;
- signs real requests and checks every rule above.
