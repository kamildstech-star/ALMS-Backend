# ALMS design contract
MVP: single PKR company, English, Gregorian dates, Asia/Karachi presentation, UTC timestamps and explicit business dates. Access is nevertheless membership scoped. This is an operational accrual subledger, not certified accounting, tax filing, inventory, payroll, bank sync, subscription billing, or a general-purpose ERP. All fixtures are fictional. Tax is disabled until configuration and legal invoice numbering are confirmed before production. Do not infer a business's chart, fiscal periods or carry-forward policy from these defaults.

## Model and lifecycle
A canonical obligation has direction AR/AP and kind invoice/bill/manual/opening; invoices are not also cloned as obligations. Lines apply to invoices/bills, including explicit discounts. Draft has no effect; posting creates one immutable journal entry at a distinct unique company posting sequence and document number; paid status is derived from effective applications/credits (zero, partial or full), never set manually. Void an unposted draft without an entry. Correct a posted document with an authorized linked reversal (exact inverse) or credit note (partial correction); require a reason, operator, and effective date. A posted document with active allocations cannot be fully reversed until the allocations are reversed; no implicit cash change. Closed periods, statutory numbers, and tax policy require owner review before production.

Money is DECIMAL(18,2), transported as strings. Quantity and unit price may use higher precision; evaluate discounts then round half-up to cents per line, sum rounded lines, and calculate configured tax by the documented rule when enabled. Dates and date filters are ISO YYYY-MM-DD, inclusive. Store entry timestamps in UTC separately. Default due date = document date plus agreed party terms; editable in draft. Positive normal balance is AR debit minus credit, AP credit minus debit. Treat dual-role balances independently.

## Security and transaction rules
Scope reads, writes, FK-like lookups, jobs, PDFs and exports to the active membership. Validate ownership server-side, don't accept a client-supplied company as authorization, and use composite constraints where practical. Never store session tokens in browser storage. Transactions acquire affected document/payment locks in consistent sorted order and serialize sequence allocation; confirm remaining balances after locking. Persist idempotency key, operation, actor, scope and request hash in the financial transaction; matching replay returns original result, mismatching hash is 409. No editable posted journals or generic staff journal endpoint. Log operation metadata, never credentials, cookies, customer form bodies or auth headers.

| Role | Read permitted records | Prepare drafts | Post / reverse | Export | Users / settings |
|---|---|---|---|---|---|
| Owner/Admin | Yes | Yes | Yes | Yes | Yes |
| Accountant | Yes | Yes | Yes | Yes | No |
| Staff | Yes | Yes | No | No | No |
| Viewer | Yes | No | No | No | No |

## Posting matrix
| Action | Debit | Credit |
|---|---|---|
| Sales invoice / manual receivable | AR | Revenue or approved offset |
| Supplier bill / manual payable | Expense or approved asset | AP |
| Opening AR | AR | Opening equity |
| Opening AP | Opening equity | AP |
| Opening cash/bank | Cash/bank | Opening equity |
| Customer receipt, applied portion | Cash/bank | AR |
| Customer receipt, unapplied portion | Cash/bank | Customer advances |
| Supplier payment, applied portion | AP | Cash/bank |
| Supplier payment, unapplied portion | Supplier advances | Cash/bank |
| Allocate customer advance | Customer advances | AR |
| Allocate supplier advance | AP | Supplier advances |
| Refund unused customer advance | Customer advances | Cash/bank |
| Receive unused supplier advance refund | Cash/bank | Supplier advances |
| Sales credit against open AR | Revenue/approved contra account | AR |
| Supplier credit against open AP | AP | Expense/approved contra account |
| Reversal | Original credits | Original debits |

Cash payments can split across documents and advances automatically keep excess separate. No allocation across company, party or direction; effective date cannot precede either source. A credit cannot exceed remaining eligible open amount: for an already paid document, unwind affected settlement into the appropriate advance balance before issuing a credit and, if required, refund that advance separately; do not create negative due. Reverse late allocation separately, returning its source amount to advances without moving cash. Cash/book-date choices are explicit. No direct changes to posted vouchers. Opening amount uses one idempotent opening document, not a mutable party field. Backdating must not create negative balances or exceed eligible amounts at any later effective posting; reject conflicting applications within the same transaction.

## Reporting
Opening = effective posted lines strictly before start date; activity inclusive of start/end, sorted by business date and posting sequence; closing = opening + signed activity. Prior snapshots retain original entries until linked correction effective date. Aging as of date reconstructs effective allocations and credits to that cutoff; not due (due date >= cutoff), 1–30, 31–60, 61–90, 91+. Exclude unapplied advances from aging. Cash flow counts real cash legs effective within period (including refunds/reversals), classified by event; advances allocated later do not move cash. Totals and exports use same service and consistent snapshot. Export complete authorized result, sanitize spreadsheet cells, authorize queued downloads, record parameters and generation timestamp.
