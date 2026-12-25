#!/usr/bin/env bash
# =============================================================================
# FAMO Production Migration Deploy Script (scripts/deploy_migrate.sh)
#
# DO NOT run blindly — review status output before confirming!
#
# Steps performed:
#   1. Create a timestamped gzipped mysqldump backup and verify exit code,
#      gzip integrity, and non-empty file size. ABORTS immediately on failure.
#   2. Show `php scripts/migrate.php --status` (read-only preview).
#   3. Require explicit manual confirmation (`APPLY`).
#   4. Run `php scripts/migrate.php`.
#   5. Re-run `php scripts/migrate.php --status` to confirm `Pending: 0`.
#
# Optional environment overrides (defaults match standard Docker layout):
#   DB_CONTAINER   (default: db)
#   API_CONTAINER  (default: famo-api)
#   DB_NAME        (default: read from API container env DB_NAME)
#   BACKUP_DIR     (default: ./backups)
#   MYSQL_ROOT_PWD (optional; if unset, uses DB_USER/DB_PASS from API container)
#   RUN_BASELINE   (default: 0; set RUN_BASELINE=1 ONLY for the first baseline sync)
#
# Rollback procedure (if anything goes wrong after migrate):
#   1. Put API / app in maintenance mode (stop traffic or stop famo-api).
#   2. Restore the backup created in Step 1:
#        gunzip -c "<BACKUP_FILE>" | docker exec -i -e MYSQL_PWD="<PWD>" db mysql -uroot --default-character-set=utf8mb4 "<DB_NAME>"
#   3. Confirm schema & `php scripts/migrate.php --status`.
#   4. Bring services back up and check logs & /api/v1/health.
# =============================================================================

set -euo pipefail

DB_CONTAINER="${DB_CONTAINER:-db}"
API_CONTAINER="${API_CONTAINER:-famo-api}"
BACKUP_DIR="${BACKUP_DIR:-./backups}"
RUN_BASELINE="${RUN_BASELINE:-0}"

if ! command -v docker >/dev/null 2>&1; then
    echo "ERROR: docker command not found." >&2
    exit 1
fi
if ! command -v gzip >/dev/null 2>&1; then
    echo "ERROR: gzip command not found." >&2
    exit 1
fi

# Read non-secret DB config from API container if not overridden
DB_NAME="${DB_NAME:-$(docker exec "$API_CONTAINER" php -r 'echo getenv("DB_NAME") ?: "";')}"
DB_USER="${DB_USER:-$(docker exec "$API_CONTAINER" php -r 'echo getenv("DB_USER") ?: "";')}"
if [[ -z "$DB_NAME" ]]; then
    echo "ERROR: Could not determine DB_NAME from container '${API_CONTAINER}'." >&2
    exit 1
fi

if [[ -n "${MYSQL_ROOT_PWD:-}" ]]; then
    DUMP_USER="root"
    DUMP_PWD="$MYSQL_ROOT_PWD"
else
    DUMP_USER="$DB_USER"
    DUMP_PWD="$(docker exec "$API_CONTAINER" php -r 'echo getenv("DB_PASS") ?: "";')"
fi

if [[ -z "$DUMP_USER" || -z "$DUMP_PWD" ]]; then
    echo "ERROR: Database credentials missing for backup." >&2
    exit 1
fi

mkdir -p "$BACKUP_DIR"
TIMESTAMP="$(date -u +%Y%m%d-%H%M%S)"
BACKUP_FILE="${BACKUP_DIR}/famo-pre-migrate-${TIMESTAMP}.sql.gz"

echo "================================================================"
echo "[1/5] Backing up database '${DB_NAME}' -> ${BACKUP_FILE}"
echo "================================================================"
if ! docker exec -e "MYSQL_PWD=${DUMP_PWD}" "$DB_CONTAINER" \
    mysqldump -u"$DUMP_USER" \
    --single-transaction \
    --routines \
    --triggers \
    --hex-blob \
    --no-tablespaces \
    --default-character-set=utf8mb4 \
    "$DB_NAME" | gzip -c > "$BACKUP_FILE"; then
    echo "FATAL: mysqldump failed. Removing incomplete file and aborting." >&2
    rm -f "$BACKUP_FILE"
    exit 1
fi

if ! gzip -t "$BACKUP_FILE"; then
    echo "FATAL: Backup gzip integrity check failed. Aborting." >&2
    rm -f "$BACKUP_FILE"
    exit 1
fi

BACKUP_BYTES="$(wc -c < "$BACKUP_FILE" | tr -d ' ')"
if [[ "$BACKUP_BYTES" -lt 1024 ]]; then
    echo "FATAL: Backup file is suspiciously small (${BACKUP_BYTES} bytes). Aborting." >&2
    exit 1
fi
echo "Backup verified OK (${BACKUP_BYTES} bytes)."
echo

if [[ "$RUN_BASELINE" == "1" ]]; then
    echo "================================================================"
    echo "[1b] Checking one-time baseline (dry-run first)..."
    echo "================================================================"
    docker exec "$API_CONTAINER" php scripts/baseline_migrations.php --dry-run
    echo
    read -r -p "Type BASELINE to record verified 023..033 baseline rows (anything else aborts): " BASELINE_CONFIRM
    if [[ "$BASELINE_CONFIRM" != "BASELINE" ]]; then
        echo "Aborted by operator before baseline."
        exit 0
    fi
    docker exec "$API_CONTAINER" php scripts/baseline_migrations.php
    echo
fi

echo "================================================================"
echo "[2/5] Current migration status (read-only preview):"
echo "================================================================"
docker exec "$API_CONTAINER" php scripts/migrate.php --status
echo

echo "================================================================"
echo "[3/5] Manual confirmation required"
echo "================================================================"
echo "Backup file ready at: ${BACKUP_FILE}"
read -r -p "Type APPLY to execute pending migrations on '${DB_NAME}' (anything else aborts): " CONFIRM
if [[ "$CONFIRM" != "APPLY" ]]; then
    echo "Aborted by operator. No migrations were executed."
    exit 0
fi

echo
echo "================================================================"
echo "[4/5] Running migrations..."
echo "================================================================"
docker exec "$API_CONTAINER" php scripts/migrate.php

echo
echo "================================================================"
echo "[5/5] Verifying final migration status..."
echo "================================================================"
docker exec "$API_CONTAINER" php scripts/migrate.php --status

echo
echo "Done. If you ever need to roll back:"
echo "  gunzip -c \"${BACKUP_FILE}\" | docker exec -i -e MYSQL_PWD=\"<DB_PASSWORD>\" ${DB_CONTAINER} mysql -u${DUMP_USER} --default-character-set=utf8mb4 \"${DB_NAME}\""
