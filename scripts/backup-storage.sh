#!/usr/bin/env bash
# Backs up the app's private storage volume (storage/app): property logos, encrypted guest ID
# documents and any other uploaded file. The database is backed up separately by backup-mysql.sh.
#
# Files are copied as they are stored: guest documents stay encrypted with APP_KEY, so a restore
# only works on an installation that keeps the same APP_KEY.
set -euo pipefail

ENV_FILE="${ENV_FILE:-.env.production}"
BACKUP_DIR="${BACKUP_DIR:-./backups/storage}"
RETENTION_DAYS="${RETENTION_DAYS:-14}"

if [ ! -f "${ENV_FILE}" ]; then
    echo "ERROR: ${ENV_FILE} not found."
    exit 1
fi

mkdir -p "${BACKUP_DIR}"
chmod 700 "${BACKUP_DIR}"

STAMP="$(date +%Y%m%d-%H%M%S)"
OUT_FILE="${BACKUP_DIR}/kala-storage-${STAMP}.tar.gz"
TMP_FILE="${OUT_FILE}.partial"

echo "==> Archiving storage/app from the app container to ${OUT_FILE}..."
# Streamed out of the running app container, which mounts the storage volume; nothing is written
# inside the container. A failed archive never replaces a good one.
docker compose -f docker-compose.prod.yml --env-file "${ENV_FILE}" exec -T app \
    tar -czf - -C /var/www/html/storage/app . > "${TMP_FILE}"

if ! gzip -t "${TMP_FILE}"; then
    rm -f "${TMP_FILE}"
    echo "ERROR: archive is corrupt; previous backups were kept."
    exit 1
fi

mv "${TMP_FILE}" "${OUT_FILE}"
chmod 600 "${OUT_FILE}"

find "${BACKUP_DIR}" -type f -name "kala-storage-*.tar.gz" -mtime +"${RETENTION_DAYS}" -delete
find "${BACKUP_DIR}" -type f -name "*.partial" -mmin +60 -delete

echo "==> Storage backup completed ($(du -h "${OUT_FILE}" | cut -f1), $(tar -tzf "${OUT_FILE}" | grep -cv '/$') files)."
