# ALMS user manual

ALMS keeps a dated record of **who owes the business and whom the business owes**, what was received/paid, the remaining balance and issued invoices/vouchers. It does not initiate money transfers. Example screens below use fictional data.

## Sign in and language

Enter your workspace email and password. Use **EN / اردو** in the header to change the whole interface; Urdu moves navigation to the right and persists on refresh. Settings → Invoice & voucher language → English or اردو → Save settings separately controls the language of generated invoice/bill and receipt/payment/refund voucher PDFs and print. The two language choices are independent. Enter business names and details as they are; the software does not translate or alter them.

![Mobile Urdu dashboard](screenshots/dashboard-urdu-mobile.jpg)

## Dashboard

Select From and To, Apply dates. The four cards show remaining receivables, remaining payables, net receipts and net payments. Click View to see records. Cash and bank balance is a dated closing balance; cash flow counts actual cash legs, not later advance applications. Aging shows separately how long receivables/payables have been overdue. Advances are separate, never netted against due amounts.

![Dashboard with fictional balances](screenshots/dashboard-desktop.jpg)

## Set up parties and cash/bank accounts

1. Parties → New party. Enter name and select Customer, Supplier or both. Optional contact details and agreed due terms help the workflow. Dual-role balances remain separate.
2. For an existing business cutover, a posting-authorized user may enter brought-forward receivable/payable totals **once**, with effective dates, and confirm. This is aggregate opening information, not old invoice history. Do not enter the same balances again as new invoices.
3. Accounts → New account, select cash/bank and optionally add opening balance/date. Do not archive an account or direction with unsettled balances.

## Create sales invoices and supplier bills

1. Invoices → New sales invoice (or Supplier bills → New supplier bill). Select active party, document date, due date or agreed terms, optional reference and description.
2. Enter quantity, unit price and optional discount. Preview totals are checked by the backend. Save draft.
3. Review the draft. Drafts have **no ledger effect**. Authorized users select Post document and confirm. Issued records are immutable; corrections require a dated credit/reversal and reason, not editing the amount.
4. Open the posted invoice, select current as-of date for due history, then Download PDF or Print invoice. The issued total and identity stay frozen; dated remaining due reflects settlements.

![Urdu invoice with original total and partial payment](screenshots/invoice-urdu.jpg)

## Receive or make payments

Payments → Receive payment for customer receipts, Make payment for supplier payments. Select a party, cash/bank account, date, method and actual received/paid amount. Load open documents; allocate to one or multiple eligible documents or leave excess as an explicit advance. Confirm the allocations and post the voucher.

Example: PKR 100,000 invoice, 40,000 receipt applied = 60,000 still due. A later 20,000 receipt = 40,000 remaining. A 80,000 supplier bill less 30,000 payment = 50,000 payable. These scenarios are independent. ALMS records actual money movements; later advance allocation does **not** move new cash. Use Apply advance for unused advance, Refund advance for an actual return, and linked dated reversal for correction.

![Urdu receipt voucher](screenshots/receipt-urdu.jpg)

Download or print a posted voucher in the company document language. A voucher is evidence of the internal accounting entry, not confirmation of an external bank transfer.

## Ledgers and reports

Ledgers → Party ledgers or Cash & bank ledgers. Select a record, optional start and inclusive as-of end date. Opening is strictly before start, activity within that window, closing is opening plus signed activity. Select a row's journal details for debit and credit legs. Separate dual-role running balances; do not net AR and AP.

Reports offer 12 views, including receivables/payables detail, aging, payments, cash flow, party and cash ledgers, journal, reconciliation and restricted audit history. Choose dates, party/account and status, Run report. PDF, Excel, CSV and Print use the full filtered snapshot, not only the visible page; Excel/CSV remain the best option for large reports. If figures change before export, refresh the preview. Downloads are scoped to the original user/workspace and expire after 24 hours. Report templates remain English; the app report interactions are bilingual. Reconciliation compares effective subledgers and control balances; a zero difference is expected, but is not a bank reconciliation or statutory audit.

![Urdu financial reports](screenshots/financial-reports-urdu.jpg)

## Users and settings

- Owner/Admin: workspace setup, users/roles, drafts, post/reverse/export.
- Accountant: finance workflows and authorized exports.
- Staff: read and draft; no posting, reversals or exports.
- Viewer: read-only; no edits or exports.

Users and roles are scoped to the active company. Only Owner/Admin can change settings (administrators cannot grant administrative privileges without owner authority). Settings contains company identity/logo, invoice prefix, time zone, and document language. PNG/JPEG/WebP logo upload is bounded and canonicalized. Never share login credentials, exported customer details or backup archives publicly. Use active company selector if more than one membership is present.

## Recovery and support

If a request fails, verify the status/history before retrying. A matched idempotency key prevents duplicate posting; stale conflicts require reload and review. Sign out when finished on shared devices. A lost password can be reset only if the approved workspace has configured email. Backups and restores are administrator operations; see DEPLOYMENT.md and SECURITY-AND-RECOVERY.md for operations. Store important issued copies according to business policy. Before real deployment, confirm legal/tax/numbering and reporting requirements separately.

## Quick Urdu guide

**ڈیش بورڈ** میں قابل وصول اور واجب الادا رقم دیکھیں۔ **فریقین** میں گاہک یا سپلائر شامل کریں، **اکاؤنٹس** میں نقد یا بینک اکاؤنٹ بنائیں۔ **انوائسز** میں مسودہ بنا کر تصدیق کے بعد درج کریں۔ **ادائیگیاں** میں وصولی یا ادائیگی اور متعلقہ دستاویز کی رقم مختص کریں۔ **کھاتے** میں تاریخ وار حساب دیکھیں، **رپورٹس** میں فلٹرز لگا کر رپورٹ برآمد کریں۔ **ترتیبات** میں انوائس اور واؤچر کی زبان منتخب کر کے محفوظ کریں۔
