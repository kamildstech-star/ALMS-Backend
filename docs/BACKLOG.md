# Workflow-to-test map
| Phase | Workflow | Data and API | Acceptance test |
|---|---|---|---|
| 1 | Boot and readiness | MySQL migrations; GET /health and /api/v1/health | Same-origin response, DB down returns 503, request ID and structured errors |
| 2 | Shell | Responsive navigation and themes | 375/768/1440, reduced motion, keyboard, empty/loading/error |
| 3 | Login and settings | Membership + company; /login, /logout, /me, /settings, /users | CSRF, expiry, 401, 403, validation, cross-company denial |
| 4 | Post immutable journals | Journal, sequence, audit, duplicate-request receipt; document post/reverse | Balance invariant, rollback, locking and identical replay on MySQL |
| 5 | Parties and cash/bank | Party and accounts; /parties, /accounts, both /{id}/ledger and CSV; archive/restore | Dual role, archive retains history, opening posts exactly once |
| 6 | Billing and credits | Canonical obligation + lines; /invoices, /bills, /obligations, post/reverse/credit/pdf | Draft vs post, cents, numbering collision, protected A4 PDF |
| 7 | Receipt/pay/voucher | Payment/allocation; /payments, post/reverse/allocate/refund/pdf | 100000−40000−20000=40000 AR; 80000−30000=50000 AP; overpay, concurrent allocations, rollback |
| 8 | Ledgers and dashboard | Posted lines and effective allocations; /dashboard, extend party/account ledger date windows and export | Opening, deterministic order, aging sums, backdated corrections |
| 9 | Exports/reporting | Authorized reports, queued export metadata; /reports/{report}, /exports/{id} | Export parity, formula literals, access denial, zero reconciliation discrepancy |
| 10 | Quality and reliability | Backup/restore, security review, E2E | MySQL concurrency and restore on disposable DB; viewport and authorization regressions |
| 11 | Handover | Nginx/PHP-FPM/private DB/runbooks | Staging smoke and rollback; production only with approval |
