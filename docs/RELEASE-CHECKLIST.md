# ALMS release checklist

## Reproducibility
- [ ] Exact paired frontend/backend SHAs checked out and assembled.
- [ ] Clean builds, lint, format, typecheck, migrations and dependency audit; review exceptions and licenses.
- [ ] MySQL tests and real browser tests pass; staging has independent data/config/credentials.
- [ ] Deployment and rollback instructions reviewed; prior images and verified encrypted backup retained.

## Functional acceptance
- [ ] Owner sign-in/logout over canonical trusted HTTPS; no exposed database/backend/plain API.
- [ ] Staff and Viewer restrictions; correct company scoping and CSRF.
- [ ] Customer/supplier including dual roles; opening balances and cash accounts.
- [ ] Invoice + partial receipt, supplier bill + partial payment, advances/reversals; dated balances and reconciliation.
- [ ] English/Urdu interface preference; separate English/Urdu document preference; invoice/voucher PDF and print.
- [ ] Actual XLSX/CSV/PDF downloads, protected/expired exports; pagination and mobile review.
- [ ] Restart persistence including MySQL balances, issuer logos and document settings.
- [ ] Scheduler registration, cleanup and encrypted backup + isolated recovery.

## Production sign-off (requires owner approval)
- [ ] Hosting account, private DNS/staging hostname, domain owner and TLS renewal confirmed.
- [ ] Strong secrets, backup key, offsite storage, restore drill, RPO and RTO owner.
- [ ] Production database initialized or migration reviewed against verified backup; no demo credentials or data.
- [ ] Monitoring, log rotation and alert destination approved; maintenance window and rollback owner.
- [ ] Tax/statutory numbering, chart and dependency license/security eligibility reviewed.
- [ ] Owner completed walkthrough, accepted outputs and approved real deployment and public access.

The CI staging environment is disposable, uses fictional records and a self-signed test certificate. It is **not** a publicly available staging URL or a deployed production instance.

## Disposable CI evidence (2026-12-23)
- [x] [Paired source CI](https://github.com/kamildstech-star/ALMS-Backend/actions/runs/51402986521): exact tested build, 12 migrations, 41 MySQL tests, 1221 assertions, six browser integration workflows, concurrency and encrypted restore.
- [x] [Private HTTPS staging CI](https://github.com/kamildstech-star/ALMS-Backend/actions/runs/51402986652): two actual browser workflows, gate/CSRF/secure session, deep links, exact balances, bilingual document output, PDF and XLSX, Viewer denial, restart with private logo and language persistence, scheduler/prune.
- [x] User manual, ERD, API specification, local setup, deployment and rollback documentation retained in the repo.
- [ ] Real host, trusted certificate, DNS, approved reviewer access, offsite storage, monitoring, measured recovery targets, capacity and legal/license checks. No live deployment performed.
