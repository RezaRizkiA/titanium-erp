#!/usr/bin/env bash
set -euo pipefail
umask 077

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="$(cd -- "${SCRIPT_DIR}/.." && pwd)"
ENV_FILE="${ENV_FILE:-${PROJECT_ROOT}/.env}"

read_env_value() {
    local file="$1"
    local target_key="$2"
    local line key value
    local found=0
    local result=""

    while IFS= read -r line || [[ -n "$line" ]]; do
        line="${line%$'\r'}"
        [[ "$line" =~ ^[[:space:]]*(#|$) ]] && continue
        [[ "$line" != *"="* ]] && continue

        key="${line%%=*}"
        key="${key#export }"
        key="${key#"${key%%[![:space:]]*}"}"
        key="${key%"${key##*[![:space:]]}"}"
        [[ "$key" != "$target_key" ]] && continue

        value="${line#*=}"
        value="${value#"${value%%[![:space:]]*}"}"
        if [[ "$value" =~ ^\"(.*)\"[[:space:]]*$ ]]; then
            value="${BASH_REMATCH[1]}"
        elif [[ "$value" =~ ^\'(.*)\'[[:space:]]*$ ]]; then
            value="${BASH_REMATCH[1]}"
        else
            value="${value%"${value##*[![:space:]]}"}"
        fi

        result="$value"
        found=1
    done < "$file"

    if [[ $found -eq 1 ]]; then
        printf '%s' "$result"
        return 0
    fi

    return 1
}

load_default() {
    local var_name="$1"
    local fallback="$2"
    local env_val=""

    if [[ -n "${!var_name:-}" ]]; then
        return 0
    fi

    if [[ -f "$ENV_FILE" ]] && env_val="$(read_env_value "$ENV_FILE" "$var_name")"; then
        if [[ -n "$env_val" ]]; then
            printf -v "$var_name" '%s' "$env_val"
            return 0
        fi
    fi

    printf -v "$var_name" '%s' "$fallback"
}

load_default COMPOSE_FILE "docker-compose.prod.yml"
load_default BACKUP_DIR "./backups/postgres"
load_default RETENTION_DAYS "14"
load_default DB_USERNAME "titanium_erp"
load_default DB_DATABASE "titanium_erp"

if [[ "$COMPOSE_FILE" != /* && ! -f "$COMPOSE_FILE" && -f "${PROJECT_ROOT}/${COMPOSE_FILE}" ]]; then
    COMPOSE_FILE="${PROJECT_ROOT}/${COMPOSE_FILE}"
fi

if [[ ! "$RETENTION_DAYS" =~ ^[1-9][0-9]*$ ]]; then
    echo "Error: RETENTION_DAYS must be a positive integer (got '${RETENTION_DAYS}')." >&2
    exit 1
fi

if [[ ! "$DB_DATABASE" =~ ^[a-zA-Z_][a-zA-Z0-9_]*$ ]]; then
    echo "Error: invalid DB_DATABASE identifier '${DB_DATABASE}'." >&2
    exit 1
fi

if [[ ! "$DB_USERNAME" =~ ^[a-zA-Z_][a-zA-Z0-9_]*$ ]]; then
    echo "Error: invalid DB_USERNAME identifier '${DB_USERNAME}'." >&2
    exit 1
fi

if [[ ! -f "$COMPOSE_FILE" ]]; then
    echo "Error: Compose file not found at '${COMPOSE_FILE}'." >&2
    exit 1
fi

mkdir -p -- "$BACKUP_DIR"

TIMESTAMP="$(date -u +%Y%m%dT%H%M%SZ)"
DUMP_FILE="${BACKUP_DIR}/${DB_DATABASE}_${TIMESTAMP}.dump"
DUMP_BASENAME="$(basename -- "$DUMP_FILE")"
CHECKSUM_FILE="${DUMP_FILE}.sha256"

TMP_DUMP="$(mktemp "${BACKUP_DIR}/.${DB_DATABASE}_${TIMESTAMP}.dump.tmp.XXXXXX")"
TMP_CHECKSUM=""
DUMP_MOVED=0
DUMP_COMMITTED=0

cleanup() {
    local exit_code=$?
    if [[ -n "$TMP_DUMP" && -e "$TMP_DUMP" ]]; then
        rm -f -- "$TMP_DUMP"
    fi
    if [[ -n "$TMP_CHECKSUM" && -e "$TMP_CHECKSUM" ]]; then
        rm -f -- "$TMP_CHECKSUM"
    fi
    if [[ $exit_code -ne 0 && $DUMP_MOVED -eq 1 && $DUMP_COMMITTED -eq 0 && -e "$DUMP_FILE" ]]; then
        rm -f -- "$DUMP_FILE"
    fi
    exit "$exit_code"
}
trap 'exit 130' INT
trap 'exit 143' TERM
trap cleanup EXIT

echo "Starting PostgreSQL backup for database '${DB_DATABASE}'..."
docker compose -f "$COMPOSE_FILE" exec -T db \
    pg_dump -U "$DB_USERNAME" -d "$DB_DATABASE" -Fc > "$TMP_DUMP"

if [[ ! -s "$TMP_DUMP" ]]; then
    echo "Error: pg_dump produced an empty backup file." >&2
    exit 1
fi

mv -f -- "$TMP_DUMP" "$DUMP_FILE"
TMP_DUMP=""
DUMP_MOVED=1

TMP_CHECKSUM="$(mktemp "${BACKUP_DIR}/.${DUMP_BASENAME}.sha256.tmp.XXXXXX")"
if command -v sha256sum >/dev/null 2>&1; then
    (cd -- "$BACKUP_DIR" && sha256sum -- "$DUMP_BASENAME") > "$TMP_CHECKSUM"
elif command -v shasum >/dev/null 2>&1; then
    (cd -- "$BACKUP_DIR" && shasum -a 256 -- "$DUMP_BASENAME") > "$TMP_CHECKSUM"
else
    echo "Error: neither sha256sum nor shasum is available." >&2
    exit 1
fi

mv -f -- "$TMP_CHECKSUM" "$CHECKSUM_FILE"
TMP_CHECKSUM=""
DUMP_COMMITTED=1

PRUNED_COUNT="$(find "$BACKUP_DIR" -maxdepth 1 -type f \( -name '*.dump' -o -name '*.dump.sha256' \) -mtime +"$RETENTION_DAYS" -print -delete | wc -l | tr -d '[:space:]')"
DUMP_SIZE="$(wc -c < "$DUMP_FILE" | tr -d '[:space:]')"

echo "Backup completed: ${DUMP_FILE} (${DUMP_SIZE} bytes)"
echo "Checksum written: ${CHECKSUM_FILE}"
echo "Pruned ${PRUNED_COUNT} file(s) older than ${RETENTION_DAYS} days."
