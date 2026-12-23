# Phase 9: financial reporting and reconciliation

GET /api/v1/reports/{report} accepts contextual filters, page and per_page (1–100). All data is scoped. Point-in-time reports require to and omit from; activity endpoints inclusive. Audit company-local calendar dates convert to UTC.

| Report | Date basis | Filters |
|---|---|---|
| receivables, receivables-detail, payables, payables-detail | As of to | party_id; all/outstanding/overdue/not_due/brought_forward/settled |
| aging | As of to | party_id, same statuses, separate AR/AP totals |
| payments, cash-flow | From/to | party_id, account_id; receipt/payment/refunds/reversal; cash-flow additionally opening |
| party-statement | From/to | required party_id; all/ar/ap/customer_advance/supplier_advance |
| cash-ledger | From/to | required cash/bank account_id |
| journal | From/to | party_id/account_id; operation; complete journal legs for matching entry |
| reconciliation | As of to | independent obligation and advance rollups versus control totals, journal debit/credit check |
| audit | Local from/to | exact event or all; owner/admin only, allowlisted metadata, no unscoped auth events |

Effective posted obligations only. Draft/void/future and effectively reversed principals excluded. Advances separate; due today not overdue. Opening original age unknown. Effective principal/settlement reader shared with dashboard. Advance reconciliation uses effective original initial advance minus subsequent allocations/refunds, never double-counting initial direct allocations. Actual cash legs by business date; opening seeds and refunds separate, net receipt/payment figures subtract dated reversals. A journal party/account filter selects complete entries and all legs. Reconciliation is not independent bank reconciliation or regulatory certification. A deliberately corrupted rolled-back journal test produces discrepancies.

## Full exports
Preview full filtered totals and SHA-256 snapshot hash, only requested page kept; company/currency/timezone/generation timestamp and filters in reports. POST /exports accepts report, csv/xlsx/pdf, matching filters and optional snapshot_hash. UI sends hash; changed rows/settings return 409, refresh before generating. Rows spool under company lock, release before formatting and recheck permission before metadata insertion. GET /exports/{id} metadata and GET /exports/{id}/download only to original actor with current company membership and reports.export (audit also users.manage). Private files, no-store, no public URL, immutable snapshots. Expire after 24h; hourly alms:exports:prune scheduled, run scheduler in production Phase 11. Synchronous chunked export rate limited, no hard queue dependency. CSV/XLSX full spool; 500-row database chunks; summary retains per-party and settlement maps. OpenSpout 5.16 writes explicit string cells, exact DECIMAL beyond Excel native numeric precision and no formula/hyperlink execution. CSV formula-like text, tab/newline and Unicode prefix sanitization. PDF Dompdf landscape chunks of 50 rows and FPDI/FPDF merged pages with global numbering, totals and chunk ranges; max 1,000 rows per PDF, print HTML up to 3,000, explicit validation for larger ranges and full CSV/XLSX alternative, no truncation. Asynchronous larger PDF may be added if needed. Print GET /reports/{report}/print with hash and export permission; browser Print command. Private Docker volume, no real data or deployment.

## Verification
Disposable fixture: separate AR/AP/advances, dated cash/refund, status filter, actual mismatch, company/actor/role/expiry denial, audit timezone and metadata, 505-row full export (crosses chunk boundary, one-row preview), exact formula-safe XLSX, merged multipage PDF, CSV/print and stale snapshot conflict, cleanup. Real Chromium integration verifies UI filters and actual downloads.
