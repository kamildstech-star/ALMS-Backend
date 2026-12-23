#!/usr/bin/env bash
# Run from the assembled Compose workspace. Requires Docker Compose, GnuPG and Python 3.
set -Eeuo pipefail
umask 077
: "${ALMS_BACKUP_KEY_FILE:?Set to a private, separately stored GPG passphrase file}"
[[ -f "$ALMS_BACKUP_KEY_FILE" && ! -L "$ALMS_BACKUP_KEY_FILE" && -s "$ALMS_BACKUP_KEY_FILE" && "$(stat -c %a "$ALMS_BACKUP_KEY_FILE")" == 600 ]] || { echo 'Key file must be a nonempty regular file with mode 600.' >&2; exit 1; }
tmp=$(mktemp -d)
project=${ALMS_BACKUP_PROJECT:-alms}
compose=(docker compose -p "$project")
resume=()
cleanup() {
    result=$?
    rm -rf -- "$tmp"
    if (("${#resume[@]}")); then
        "${compose[@]}" start "${resume[@]}" >/dev/null || result=1
    fi
    exit "$result"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
gpg_cmd=(gpg --batch --yes --no-tty --pinentry-mode loopback --passphrase-file "$ALMS_BACKUP_KEY_FILE" --no-symkey-cache)
case "${1:-}" in
  backup)
    : "${ALMS_BACKUP_DIR:?Set a dedicated private backup directory outside the repo}"
    days=${ALMS_BACKUP_RETENTION_DAYS:-30}
    [[ "$days" =~ ^[1-9][0-9]{0,2}$ ]] || exit 1
    mkdir -p -- "$ALMS_BACKUP_DIR"
    chmod 700 -- "$ALMS_BACKUP_DIR"
    # Do not overwrite or prune a backup while another operation is running.
    exec 9>"$ALMS_BACKUP_DIR/.backup.lock"
    flock -n 9
    while IFS= read -r service; do
        if [[ "$service" != database ]]; then resume+=("$service"); fi
    done < <("${compose[@]}" ps --services --status running)
    if (("${#resume[@]}")); then "${compose[@]}" stop "${resume[@]}" >&2; fi
    "${compose[@]}" exec -T database sh -ec 'MYSQL_PWD="$MYSQL_PASSWORD" mysqldump --single-transaction --no-tablespaces --set-gtid-purged=OFF --skip-lock-tables --hex-blob -u "$MYSQL_USER" "$MYSQL_DATABASE"' > "$tmp/database.sql"
    test -s "$tmp/database.sql"
    "${compose[@]}" run --rm --no-deps -T backend tar -C /srv/backend/storage/app/private --exclude='./report-exports' -cf - . > "$tmp/private.tar"
    (cd "$tmp"; sha256sum database.sql private.tar > SHA256SUMS)
    name="alms-$(date -u +%Y%m%dT%H%M%SZ)-$(openssl rand -hex 5).tar.gz.gpg"
    tar -C "$tmp" -czf - database.sql private.tar SHA256SUMS | "${gpg_cmd[@]}" --symmetric --cipher-algo AES256 --output "$tmp/encrypted"
    # Verify decryption before publishing or pruning old backups.
    "${gpg_cmd[@]}" --decrypt "$tmp/encrypted" | tar -tzf - >/dev/null
    pending="$ALMS_BACKUP_DIR/.$name.partial"
    install -m 600 "$tmp/encrypted" "$pending"
    mv -- "$pending" "$ALMS_BACKUP_DIR/$name"
    find "$ALMS_BACKUP_DIR" -maxdepth 1 -type f -name 'alms-*.tar.gz.gpg' -mtime "+$days" -delete
    printf '%s\n' "$ALMS_BACKUP_DIR/$name"
    ;;
  restore-test)
    archive=${2:?Supply an encrypted ALMS backup}
    target=${3:?Supply a fresh alms-restore-* project}
    [[ "$target" =~ ^alms-restore-[a-z0-9]+(-[a-z0-9]+)*$ && "$target" != "$project" ]] || { echo 'Restore is allowed only into a fresh isolated alms-restore-* project.' >&2; exit 1; }
    [[ -z "$(docker ps -aq --filter "label=com.docker.compose.project=$target")" && -z "$(docker volume ls -q --filter "label=com.docker.compose.project=$target")" && -z "$(docker network ls -q --filter "label=com.docker.compose.project=$target")" ]] || { echo 'Target already exists; no changes made.' >&2; exit 1; }
    "${gpg_cmd[@]}" --decrypt "$archive" > "$tmp/archive.tar.gz"
    for file in database.sql private.tar SHA256SUMS; do tar -xOzf "$tmp/archive.tar.gz" "$file" > "$tmp/$file"; done
    (cd "$tmp"; sha256sum database.sql private.tar > actual; cmp SHA256SUMS actual)
    python3 - "$tmp/private.tar" <<'PY'
import sys, tarfile
from pathlib import PurePosixPath
with tarfile.open(sys.argv[1]) as archive:
    for entry in archive:
        path = PurePosixPath(entry.name)
        if path.is_absolute() or '..' in path.parts or not (entry.isfile() or entry.isdir()) or 'report-exports' in path.parts:
            raise SystemExit('Unsafe private archive member')
PY
    restore=(docker compose -p "$target")
    "${restore[@]}" build backend >&2
    "${restore[@]}" up -d --wait database >&2
    "${restore[@]}" exec -T database sh -ec 'test "$(MYSQL_PWD="$MYSQL_PASSWORD" mysql -N -u "$MYSQL_USER" "$MYSQL_DATABASE" -e "SHOW TABLES")" = ""'
    "${restore[@]}" exec -T database sh -ec 'MYSQL_PWD="$MYSQL_PASSWORD" mysql -u "$MYSQL_USER" "$MYSQL_DATABASE"' < "$tmp/database.sql"
    "${restore[@]}" run --rm --no-deps -T backend tar -C /srv/backend/storage/app/private --no-same-owner -xf - < "$tmp/private.tar"
    # Never revive old sessions, reset links, or export downloads on recovery.
    "${restore[@]}" exec -T database sh -ec 'MYSQL_PWD="$MYSQL_PASSWORD" mysql -u "$MYSQL_USER" "$MYSQL_DATABASE" -e "DELETE FROM sessions; DELETE FROM password_reset_tokens; DELETE FROM report_exports; DELETE FROM cache; DELETE FROM cache_locks;"'
    echo "Restored isolated project $target (database and private files); gateway not started."
    ;;
  *) echo 'Usage: alms-backup.sh backup | restore-test ARCHIVE alms-restore-UNIQUE' >&2; exit 2 ;;
esac
