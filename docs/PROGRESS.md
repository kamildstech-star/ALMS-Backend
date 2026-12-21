# ALMS progress

## Phase 0 — design baseline committed
SRS, Mermaid ERD/workflow, posting and role matrices, OpenAPI and workflow/test backlog. Legal numbering and tax are explicit production gates.

## Phase 1 — foundation implemented; acceptance pending
- Frontend: Nuxt 4 SPA, Nuxt UI, strict TypeScript, Pinia setup, real API readiness screen. npm install locked; lint, formatting, TypeScript and static generation passed on Node 24.
- Backend: Laravel 13 and Sanctum, MySQL-first configuration, foundation migrations, health and request correlation, pagination envelope, Pest tests. PHP 8.4 Pint and Pest passed locally; 5 tests, 15 assertions using disposable SQLite only for the feature-test pass. All three foundation migrations ran on that test database.
- Infrastructure: MySQL 8.4, private network and persistent volume, Nginx same-origin SPA/API routing, Docker build files and GitHub Actions verification. Local MySQL 8.4 binary initialized InnoDB but could not open its server socket in this environment; Docker was unavailable. Remote MySQL/Compose CI verification remains required.
- Not implemented yet: full application UI, login/logout flows, company permissions, journal and financial workflows. No production deployment.

## Resume
Verify the split-repo Compose CI first. Continue with Phase 2 dashboard/shell when the Phase 1 acceptance checks pass; do not show mock financial totals. Follow BACKLOG and the design contract. Never run tests or migrations on production as part of this check.
