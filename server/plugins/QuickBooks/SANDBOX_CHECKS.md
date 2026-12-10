# QuickBooks plugin: what the sandbox must still confirm

The plugin is built to Intuit's published documentation (`docs/design.md` section 21) and tested against a
recorded company (`Tests/RecordedQuickBooks.php`). Six claims rest on sources that are not Intuit's API
reference, so they are checked in a QuickBooks sandbox company before the plugin posts to real books. Each
has a test named `test_sandbox_pending_...` in `Tests/QuickBooksPluginTest.php` and a case in
`Tests/QuickBooksSandboxTest.php`, run with `mh test sandbox` once `MH_SANDBOX_QUICKBOOKS` holds the app's
development keys and a connected sandbox company (that test's header says how).

Where a claim decides a shape, the plugin is built to hold either way: a payout is a Transfer, never a
deposit with a line below nothing, and the short key is in DocNumber and in the private note both.

Every request below goes to `https://sandbox-quickbooks.api.intuit.com/v3/company/<realmId>/<path>?minorversion=75`
with `Authorization: Bearer <access token>`, `Accept: application/json` and, on a POST,
`Content-Type: application/json`. `<clearing>`, `<bank>`, `<item>`, `<customer>` are ids from the
sandbox company's own lists.

## 1. A negative Deposit line through the API

Not used by the plugin. Checked so the treasurer knows whether a hand-made deposit can carry a fee line.

```
POST deposit?requestid=check1-<random>
{"TxnDate":"2026-11-02","DepositToAccountRef":{"value":"<bank>"},
 "Line":[{"Amount":100.00,"DetailType":"DepositLineDetail","DepositLineDetail":{"AccountRef":{"value":"<clearing>"}}},
         {"Amount":-3.20,"DetailType":"DepositLineDetail","DepositLineDetail":{"AccountRef":{"value":"<fee account>"}}}]}
```
Holds if the answer is 200 with `TotalAmt` 96.80. Either answer leaves the plugin as it is.

## 2. DepositToAccountRef honoured

```
POST salesreceipt?requestid=check2-<random>
{"TxnDate":"2026-11-02","DocNumber":"MHCHECK2","CustomerRef":{"value":"<customer>"},
 "DepositToAccountRef":{"value":"<clearing>"},
 "Line":[{"Amount":25.00,"DetailType":"SalesItemLineDetail","SalesItemLineDetail":{"ItemRef":{"value":"<item>"},"Qty":1,"UnitPrice":25.00}}]}
```
Holds if the answer's `DepositToAccountRef.value` is `<clearing>` (not Undeposited Funds), and
`GET account/<clearing>` shows `CurrentBalance` up by 25.00.

## 3. DocNumber's length and queryability

```
POST salesreceipt?requestid=check3-<random>   (as check 2, with "DocNumber":"MHP0123456789ABCDEFG")
GET  query?query=SELECT * FROM SalesReceipt WHERE DocNumber = 'MHP0123456789ABCDEFG'
POST salesreceipt?requestid=check3b-<random>  (as check 2, with a DocNumber of 22 characters)
```
Holds if the first is kept whole, the query finds it, and the third is refused or cut: the plugin's key is
20 characters (`QuickBooksPostings::DOC_NUMBER_LENGTH` is 21). Also note whether the company needs custom
transaction numbers on for an app's DocNumber to be kept.

## 4. How long a request id is remembered

```
POST salesreceipt?requestid=check4-<fixed>    (as check 2, DocNumber "MHCHECK4A")
POST salesreceipt?requestid=check4-<fixed>    (the same, again at once)
POST salesreceipt?requestid=check4-<fixed>    (the same, a day later)
```
Holds if the second answers the first object (same `Id`) and nothing new is made; the third tells how long
the id is kept. The plugin does not rely on it past one run: it looks up DocNumber first.

## 5. Automated sales tax on API-made receipts

```
GET  preferences                                 (note SalesFormsPrefs and TaxPrefs)
POST salesreceipt?requestid=check5-<random>
{... as check 2, "Line":[{the item line, 10.00},
 {"Amount":0.70,"DetailType":"SalesItemLineDetail","SalesItemLineDetail":{"ItemRef":{"value":"<tax item>"},"Qty":1,"UnitPrice":0.70}}]}
```
Holds if `TotalAmt` is 10.70 and no `TxnTaxDetail.TotalTax` is added by QuickBooks. With automated sales tax
on, also note whether QuickBooks adds its own tax: if it does, the treasurer turns it off for these items.

## 6. A Transfer carrying a queryable key

```
POST transfer?requestid=check6-<random>
{"TxnDate":"2026-11-02","FromAccountRef":{"value":"<clearing>"},"ToAccountRef":{"value":"<bank>"},
 "Amount":96.80,"PrivateNote":"MHO0123456789ABCDEFG payout:<id> po_123"}
GET  query?query=SELECT * FROM Transfer WHERE TxnDate = '2026-11-02'
GET  query?query=SELECT * FROM Transfer WHERE PrivateNote = 'MHO0123456789ABCDEFG payout:<id> po_123'
```
Holds if the second query finds it with its `PrivateNote` whole (the plugin reads the day's transfers and
looks for the key in the note). The third tells whether PrivateNote is queryable at all (expected not).

## Also seen in the same session

- The fault codes the plugin reads (610 deleted, 2500 a reference gone, 5010 a stale sync token, 6240 a name
  in use, 3200 a token refused, 3001 throttled): make each happen once and note its code and status.
- A Customer's DisplayName with this system's id, `Ada Lovelace (MH <id>)`, is found by
  `SELECT * FROM Customer WHERE DisplayName LIKE '%(MH <id>)'`.
- A Vendor made with `"Vendor1099": true` shows "Track payments for 1099" on.
- `POST upload` with `Category` Receipt attaches a JPEG, a PNG and a WebP picture to a Purchase.
- The entries Intuit's own Square connection writes in a clearing account: their type, and where they carry
  Square's payment id (QBO-9 reads `PaymentRefNum`, else an id in `PrivateNote`).
