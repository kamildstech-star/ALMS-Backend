FROM node:24-bookworm-slim AS frontend
WORKDIR /src
COPY frontend/package*.json ./
RUN npm ci
COPY frontend/ ./
RUN npm run build
FROM nginx:stable-alpine
COPY infrastructure/deploy/nginx-gateway-https.conf /etc/nginx/conf.d/default.conf
COPY --from=frontend /src/.output/public/ /usr/share/nginx/html/
