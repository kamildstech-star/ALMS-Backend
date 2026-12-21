# ALMS | Accounts & Ledger Management System

Nuxt SPA and Laravel API, served on one origin. The local foundation is not a finished accounting system. See [status](docs/PROGRESS.md), [design](docs/SRS.md), [ERD](docs/ERD.md), [API contract](docs/openapi.json) and [backlog](docs/BACKLOG.md).

## Local setup
Requirements: Docker Engine/Desktop with Compose v2. Run from this directory in Bash (Git Bash or WSL works on Windows).
```sh
cp .env.example .env
```
In the root `.env`, set separate local-only values for `DB_PASSWORD` and `MYSQL_ROOT_PASSWORD`. Do not commit this file. Then:
```sh
docker compose build backend
docker compose run --rm --no-deps -T backend php artisan key:generate --show
```
Paste the printed key into `APP_KEY` in the root `.env`, then:
```sh
docker compose up --build -d --wait
docker compose exec -T backend php artisan migrate
curl -fsS http://localhost:8080/api/v1/health
```
Open http://localhost:8080. MySQL has no published host port. Use `docker compose down` to stop while retaining the MySQL volume. Do not remove the volume if it contains data. No demo user/password or financial records are installed.

## Checks
```sh
docker compose exec -T backend vendor/bin/pint --test
docker compose exec -T backend php artisan test
cd frontend
npm ci
npm exec nuxt prepare
npm run lint
npm run format:check
npm run typecheck
npm run build
```
The workflow provisions disposable infrastructure and verifies the gateway and MySQL migration. Future phases add login, accounting transactions, fixtures, concurrency checks and deployment runbooks.

### Starting from the two GitHub repositories
```sh
mkdir alms && cd alms
git clone https://github.com/kamildstech-star/ALMS-Backend.git backend
git clone https://github.com/kamildstech-star/ALMS-Frontend.git frontend
mkdir infrastructure
cp backend/infrastructure/{backend.Dockerfile,gateway.Dockerfile,nginx.conf} infrastructure/
cp backend/compose.yaml .
cp backend/infrastructure/compose.env.example .env.example
cp backend/infrastructure/dockerignore .dockerignore
```
Then run the setup steps above from the parent directory.

## First workspace and owner
After running migrations, bootstrap the company and owner from the trusted terminal:
```sh
docker compose exec backend php artisan alms:workspace:create
```
The command prompts for company name, owner name, email and a confirmed hidden password. There is no default account. Open http://localhost:8080/sign-in. Admins can add members with an initial strong password through the Users page; only owners may add or change an Admin. Use a secure channel for initial credentials. Password reset email is off unless explicitly enabled with a real configured mail transport; log/array/failover mailers are not eligible. The correct allowlisted same-origin URL, HTTPS and a secure cookie are required before production deployment. Use `composer install` for the lock; never commit credential files. MySQL data and private company logos are stored in separate named volumes.
