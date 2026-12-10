# QuickBooks Online

Posts each record of money to the treasurer's QuickBooks Online company once it is recorded
(`docs/design.md` PAY-15 and section 8.12, QBO-1 to QBO-10).

## Install

1. In Intuit's developer portal, make an app for this system alone, with the accounting scope.
2. Add the redirect URI the plugin's page shows: the frontend's `/admin/plugins/<id>/connection` page.
3. Enter the app's Client ID and Client Secret on the plugin's page, then press Connect and pick the company.
4. Map each setting from QuickBooks' own lists (`docs/workflows.md` W-149).
5. Name the plugin and the first day posted in the money settings (W-148).

For each payment company, turn "Post its sales and refunds" on only once that company's own QuickBooks
connection is off, or every sale counts twice. Off, the company's own entries are matched to the ledger.

## By hand in QuickBooks

The W-9 invite, the 1099 box mapping (the pay account alone), filing, the Match on each payout's bank line,
and each clearing account proved at month end (QBO-7).

## Still to confirm

`SANDBOX_CHECKS.md`: six claims to check in a sandbox company, with the exact requests.
