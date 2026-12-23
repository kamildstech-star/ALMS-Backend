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
