#!/usr/bin/env bash
set -euo pipefail

ENV_FILE="${ENV_FILE:-.env.production}"
BACKUP_DIR="${BACKUP_DIR:-./backups/mysql}"
RETENTION_DAYS="${RETENTION_DAYS:-14}"

if [ ! -f "${ENV_FILE}" ]; then
    echo "ERROR: ${ENV_FILE} not found."
    exit 1
fi

# shellcheck disable=SC1090
set -a && source "${ENV_FILE}" && set +a
mkdir -p "${BACKUP_DIR}"

STAMP="$(date +%Y%m%d-%H%M%S)"
OUT_FILE="${BACKUP_DIR}/${DB_DATABASE}-${STAMP}.sql.gz"

echo "==> Dumping ${DB_DATABASE} to ${OUT_FILE}..."
docker compose -f docker-compose.prod.yml --env-file "${ENV_FILE}" exec -T mysql \
    mysqldump --single-transaction --quick --routines --triggers \
    -u"${DB_USERNAME}" -p"${DB_PASSWORD}" "${DB_DATABASE}" | gzip -9 > "${OUT_FILE}"

find "${BACKUP_DIR}" -type f -name "*.sql.gz" -mtime +"${RETENTION_DAYS}" -delete
echo "==> Backup completed ($(du -h "${OUT_FILE}" | cut -f1))."