# ALMS progress

## Phase 0 — design baseline committed
SRS, Mermaid ERD/workflow, posting and role matrices, OpenAPI and workflow/test backlog. Legal numbering and tax are explicit production gates.

## Phase 1 — foundation implemented and verified
- Frontend: Nuxt 4 SPA, Nuxt UI, strict TypeScript, Pinia setup, real API readiness screen. npm install locked; lint, formatting, TypeScript and static generation passed on Node 24.
- Backend: Laravel 13 and Sanctum, MySQL-first configuration, foundation migrations, health and request correlation, pagination envelope, Pest tests. PHP 8.4 Pint and Pest passed locally; 5 tests, 15 assertions using disposable SQLite only for the feature-test pass. All three foundation migrations ran on that test database.
- Infrastructure: MySQL 8.4, private network and persistent volume, Nginx same-origin SPA/API routing, Docker build files and GitHub Actions verification. Local MySQL 8.4 binary initialized InnoDB but could not open its server socket in this environment; Docker was unavailable. CI subsequently verified MySQL 8.4 migrations, all 5 Pest tests (15 assertions), and the same-origin gateway, readiness and Sanctum CSRF smoke checks in [run 50819108755](https://github.com/kamildstech-star/ALMS-Backend/actions/runs/50819108755).
- Not implemented yet: full application UI, login/logout flows, company permissions, journal and financial workflows. No production deployment.

## Phase 2 — dashboard shell verified; data screens pending
- [Frontend change](https://github.com/kamildstech-star/ALMS-Frontend/commit/bf49fb6a3b2c82c4ea4c6ff353c7e3688f45e64c) adds the dashboard, mobile drawer and collapsible desktop sidebar, section search, theme controls and date selection. No production mock balances or callable write actions.
- Frontend lint, formatting, type check and static generation passed locally. [Browser CI](https://github.com/kamildstech-star/ALMS-Frontend/actions/runs/50820422219) passed all four tests, including the 375, 768 and 1440 px layouts, keyboard skip, date validation, dark mode, search and drawer navigation. See the run’s alms-ui-review artifact for screenshots. Party details, invoice data, payment forms and real dashboard charts still require their respective phases.
- The prior reference chat described a light/dark emerald finance dashboard via image groups; no exact screenshot file was accessible. Implementation follows the written visual direction.

## Phase 3 — authentication and workspace access verified
Laravel session authentication, opt-in reset mail, company-scoped Spatie roles, audit events, first-owner command, settings/logo and team access UI. [Integration CI](https://github.com/kamildstech-star/ALMS-Backend/actions/runs/50823308933) passed on disposable MySQL 8.4: all five migrations, 10 Pest tests (64 assertions), and one real Nginx/Chromium test covering CSRF rejection, sign-in, settings, viewer creation and forbidden user access, and logout. [Frontend CI](https://github.com/kamildstech-star/ALMS-Frontend/actions/runs/50822799402) passed. Password-reset delivery is disabled by default; only the test notification flow was exercised. No real owner or data provisioned and no deployment.

## Phase 4 — accounting engine implemented
Canonical obligation and item tables, accounts, payment vouchers, allocations, credit notes, append-only journals, company sequence, idempotency, and audit metadata. The internal Laravel service handles AR/AP posting, separate advances, dated corrections, and as-of balances. No endpoint, UI, production data or deployment added. Local PHP 8.4 run: all six migrations, 16 tests and 149 assertions on disposable SQLite. [Integration CI](https://github.com/kamildstech-star/ALMS-Backend/actions/runs/51009454011) also passed: six migrations and 16 tests (149 assertions) on MySQL 8.4, one Chromium/Nginx authentication integration test, and the independent two-session allocation check, including replay, dated reversal and exact DECIMAL precision.

## Phase 5 — party and cash/bank management implemented
Customers/suppliers (including dual-role), contact fields, notes, terms, search, pagination, archive and restore; cash/bank accounts; atomic optional opening balances posted through the ledger; current summaries, dated running ledger, existing document/payment history and permission-controlled CSV export. Opening balances are aggregate carried-forward totals, not imported individual invoices. Normal openings are one-time; a dedicated opening replacement/correction workflow remains a later explicit task, and posted amounts are not editable. Full invoice/payment creation (Phases 6–7), date-window opening/closing, dashboard aggregation and PDF/Excel statements (Phase 8+) remain planned.
Frontend commit: [a666e02](https://github.com/kamildstech-star/ALMS-Frontend/commit/a666e02b5bb00990682dfa0da253b76ce2eb6eed). Integration workflow is pinned to that exact revision. Backend local verification includes all seven migrations and 21 feature tests (239 assertions) on disposable SQLite. Real MySQL and browser integration results are tracked separately.

## Resume
After Phase 5 verification, continue Phase 6 invoices, supplier bills, credit/reversal workflows and printable invoice PDF. Follow the attached brief and design contract. No real client data, production deployment or statutory numbering/tax assumptions.
