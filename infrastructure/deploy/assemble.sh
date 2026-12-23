#!/usr/bin/env bash
# Run from the root containing backend/ and frontend/ checkouts.
set -euo pipefail
test -d backend/.git -a -d frontend/.git || { echo "Assemble two separate repository checkouts first." >&2; exit 1; }
mkdir -p infrastructure/deploy
cp backend/infrastructure/backend.Dockerfile backend/infrastructure/gateway.Dockerfile backend/infrastructure/nginx.conf backend/infrastructure/gateway-production.Dockerfile infrastructure/
cp -a backend/infrastructure/deploy/. infrastructure/deploy/
cp backend/compose.yaml backend/compose.production.yaml .
cp backend/infrastructure/dockerignore .dockerignore
cp backend/infrastructure/compose.env.example .env.example
printf 'Backend: '; git -C backend rev-parse HEAD
printf 'Frontend: '; git -C frontend rev-parse HEAD
printf 'Assembled. Create a private .env using infrastructure/deploy/production.env.example.\n'
