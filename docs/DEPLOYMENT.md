# ALMS deployment and handover

ALMS is a same-origin application: Nuxt 4 static SPA, Nginx gateway, Laravel 13 PHP 8.4 FPM, private MySQL 8.4 and durable private storage. The production-shaped Compose configuration adds a TLS Nginx edge, secure cookies, a scheduler and bounded container logs. No public host, domain, paid plan, credentials or real customer records have been configured by this repository.

## 1. Select and prepare a host

Use a maintained Ubuntu LTS VPS with Docker Engine and the Docker Compose v2 plugin ([official installation guide](https://docs.docker.com/engine/install/ubuntu/)). Start on a private staging VPS or localhost/SSH tunnel; size CPU, RAM and disk from measured staging exports and projected records. A frontend-only static host is insufficient for Laravel authentication, MySQL, private PDFs, snapshots and backups. Do not expose MySQL, PHP-FPM or the plain gateway ports. Restrict SSH to authorized administrators and use key-based access; patch the host and images regularly.

Create a dedicated application directory, e.g. `/opt/alms/current`, with two sibling Git checkouts. See [PROGRESS.md](PROGRESS.md) for exact validated frontend/backend SHAs. Checkout those tested releases, not arbitrary branch heads.

```bash
mkdir -p /opt/alms/current
cd /opt/alms/current
git clone https://github.com/kamildstech-star/ALMS-Backend.git backend
git clone https://github.com/kamildstech-star/ALMS-Frontend.git frontend
# Replace with exact verified commit SHAs recorded in PROGRESS.md.
git -C backend checkout --detach BACKEND_SHA
git -C frontend checkout --detach FRONTEND_SHA
bash backend/infrastructure/deploy/assemble.sh
umask 077
cp infrastructure/deploy/production.env.example .env
chmod 600 .env
```

The assembly copies only infrastructure files; it does not combine source repositories or overwrite source checkouts. Keep runtime secrets, certificate files and backups outside the Git repositories and Docker build context.

## 2. Configure the private HTTPS origin

`.env` is a private file, not a file to commit. The following settings are required:

- `ALMS_RELEASE_TAG`: unique immutable tag for the paired builds, e.g. `release-20261223-1`; do not reuse a tag with different source.
- `ALMS_HOST`: canonical hostname; `ALMS_PUBLIC_URL`: exact HTTPS origin, no trailing slash; `ALMS_STATEFUL_HOST`: same hostname and nondefault port only. For local staging these default to localhost, https://localhost:8443 and localhost:8443.
- `ALMS_LISTEN_IP=127.0.0.1`, `ALMS_HTTPS_PORT=8443`: loopback only by default. Use approved private connectivity or SSH port forwarding for review. For an approved external host, use a real DNS name and port 443 instead, in a separate staging project or production deployment after sign-off.
- `ALMS_TLS_DIR`: absolute private directory containing `fullchain.pem` and `privkey.pem`. `ALMS_AUTH_FILE`: absolute path to the hashed htpasswd for named reviewers. The TLS edge always enforces basic auth in this release; it also requires Laravel login.
- `APP_KEY`: generate once and safeguard separately: `printf 'base64:%s\n' "$(openssl rand -base64 32)"`. Never regenerate during ordinary deploys. Generate independent strong `DB_PASSWORD` and `MYSQL_ROOT_PASSWORD` (e.g. openssl rand -hex 32); do not paste them into tickets, chat or command history.
- `DB_DATABASE`, `DB_USERNAME`: application schema and user, not root. `SESSION_LIFETIME`: minutes (default 120). Secure, HttpOnly, SameSite=Lax database session configuration and APP_DEBUG=false are fixed in Compose.
- Password reset is off by default. Mail delivery must be deliberately configured with a company-controlled SMTP sender, protected credentials, controlled egress, and tested before enabling resets. No real mail is sent in staging. A queue worker is unnecessary for current synchronous workflows; if later used, add one with a tested retry and shutdown policy.
- Private MySQL and logo files are separate named volumes. Never use a public filesystem or expose the database port. Log rotation uses the container driver; review host free space and configure alerting.

For a localhost-only disposable review, generate a short-lived self-signed certificate with localhost SAN and use only a trusted test browser. Never recommend bypassing TLS warnings in production. For a real hostname, verify ownership and DNS `A`/appropriate `AAAA` first, obtain a trusted TLS certificate with an ACME client (e.g. [Certbot instructions](https://certbot.eff.org/)) and renew automatically. Do not expose the site until TLS, reviewer access and approval are in place. Copy the cert/key into the dedicated TLS directory through a controlled renew hook (don't bind only Certbot symlinks without their targets); reload the edge after successful renewal. Create a separate strong review password with htpasswd or openssl passwd, keep the hashed auth file inside its protected parent directory; the Nginx worker needs read access inside the bind mount. Never use CI/demo credentials in a persistent environment.

```bash
bash infrastructure/deploy/preflight.sh  # validates config, host, certificate, key; does not start services
docker compose -f compose.production.yaml -p alms-production config --quiet
```

## 3. Stage first, migrate deliberately

Use a separate project name, database, private volume, app key, reviewers and test data for staging. CI automatically creates a disposable private HTTPS staging origin with test-only certificates and generated passwords; it cannot publish your domain. Do not migrate an existing database before securing a verified backup. Build both images from the paired revisions:

```bash
docker compose -f compose.production.yaml -p alms-production build backend gateway
docker compose -f compose.production.yaml -p alms-production up -d --wait database
# For an existing environment: stop incoming writes and workers, verify backup before migration.
docker compose -f compose.production.yaml -p alms-production run --rm --no-deps backend php artisan migrate --force
docker compose -f compose.production.yaml -p alms-production up -d --wait backend gateway edge scheduler
docker compose -f compose.production.yaml -p alms-production exec backend php artisan migrate:status
docker compose -f compose.production.yaml -p alms-production exec gateway nginx -t
docker compose -f compose.production.yaml -p alms-production exec edge nginx -t
docker compose -f compose.production.yaml -p alms-production exec scheduler php artisan schedule:list
```

Create the real first workspace and owner only when authorized, using an interactive terminal:

```bash
docker compose -f compose.production.yaml -p alms-production exec backend php artisan alms:workspace:create
```

Use strong owner credentials and do not seed fictional CI credentials in a production database. Inspect the organization's legal name/invoice numbering/tax policies before any real invoices are issued. PKR, no configured tax or statutory numbering is the MVP baseline.

The readiness endpoint returns JSON 503 if the database or expected release migrations are missing. Do not treat a successful HTML homepage as readiness. Test authenticated HTTPS login with CSRF; ensure Secure/HttpOnly cookies, deep-link reports, protected invoice/receipt PDF and Excel, role denial, logout, dated ledger and zero reconciliation. Test restart of app and DB volumes and the hourly export-prune command. `phase11-staging.yml` exercises these checks using synthetic data; certificate trust and live DNS require real-host testing.

## 4. Backup, scheduling and operations

Read [SECURITY-AND-RECOVERY.md](SECURITY-AND-RECOVERY.md). Set `ALMS_BACKUP_KEY_FILE` to a separately protected mode-600 GPG passphrase, `ALMS_BACKUP_DIR` to a dedicated protected host directory outside the repo, `COMPOSE_FILE` to the production compose file and `ALMS_BACKUP_PROJECT=alms-production`. Run the backup during a maintenance window; the script quiesces backend, scheduler and gateway/edge, dumps MySQL and archives private files, verifies encryption, and resumes previously active services. Never assume a database-only dump preserves current issuer logos. Keep encrypted copies at a controlled offsite destination and test restoration to a fresh isolated project. Keep the original app key separately.

Install the supplied systemd service/timer **only on an approved host** after adapting absolute paths, project name, maintenance window and retention. Review `systemctl cat alms-backup.service`, then `systemctl enable --now alms-backup.timer`; verify `systemctl list-timers` and `journalctl -u alms-backup.service`. Daily timer default 02:00 UTC; choose a quiet window. The Laravel scheduler service runs the registered hourly export-prune routine, with a shared cache lock. Do not run a second scheduler elsewhere.

Monitor HTTPS readiness, DB disk space, backups and restore age, container restarts, failed requests, unexpected audit activity, cert expiry, and resource utilization. Docker log rotation (10 MB × 5 files/service) is configured; no external monitoring provider or alert destination is established yet. A nightly local backup is not disaster recovery until encrypted offsite copies and a timed restore drill are verified.

## 5. Rollback

Retain previous paired Git SHAs/image tags and environment, an encrypted pre-release backup and proof of restore. On a code-only regression with compatible schema, stop edge/scheduler/app, restore the previous immutable tag/config and restart; smoke test before reopening. Do not blindly run migrate:rollback on posted financial data. If an incompatible migration or corruption requires recovery, stop all writes, preserve the failed database/volumes for investigation, restore a verified encrypted backup to a new isolated project with the original app key, compare ledger/issuer identity, reconcile, assess data since the backup and obtain explicit approval before promotion. This script never overwrites or destroys a live database; only an authorized operator coordinates cutover.

## 6. Final release gate

- Tested paired SHAs, green CI; real staging smoke under canonical trusted HTTPS and separate reviewer identities.
- Strong independent keys, secure cookies, private DB, private backup/restore drill, scheduler and log/alert review.
- Verify chart licensing eligibility, production dependency security (including documented Urdu renderer advisory in LOCALIZATION.md), legal invoice numbering/tax requirements and operator sign-off.
- Confirm RPO/RTO, offsite location, DNS and hosting ownership and production access plan.
- Obtain explicit user approval before binding externally, changing DNS, purchasing hosting or moving real records. Do not promote the CI staging environment.

### HTTPS deep-link regression
The first staging checks caught Nginx's internal port redirect: generated Nuxt route directories caused an absolute redirect from the external HTTPS URL to the plain gateway port 8080. The production gateway disables absolute redirects and serves the pre-rendered route index or SPA fallback without appending a directory slash. CI explicitly checks that /sign-in and /reports return HTTP 200 at the HTTPS edge without a redirect, then runs the actual browser workflow with real MySQL. An independent HTTPS API smoke test is retained in backend/tests/staging-api.spec.ts for transport diagnosis. Real-host certificate trust, DNS and browser walkthrough remain separate release gates.

## Verified paired release (2026-12-23)
- Backend implementation: `009b0f815489b1d9652147bd23ea7385bd983f31`; frontend: `e38546668d8f03ee4be14a281f0ba753868eba6a`. Later documentation-only commits do not modify the tested implementation.
- [Private HTTPS staging run](https://github.com/kamildstech-star/ALMS-Backend/actions/runs/51402986652): both Chromium workflows passed, including secure login, protected HTML/PDF/XLSX on HTTPS, persistent database and private logo after restart, scheduler registration and direct prune check. No production secrets, external binding or domain.
- [Full MySQL integration run](https://github.com/kamildstech-star/ALMS-Backend/actions/runs/51402986521): 41 tests/1221 assertions, six browser integration tests, exact ledger/overlap, encrypted backup and restore. Frontend build and audit, Composer audit pass; Python audit passes with one documented moderate exception.
- Real-host staging with trusted SSL, approved access, offsite backup and operations checks must precede approval of a live deployment.
