#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="$(cd -- "${SCRIPT_DIR}/.." && pwd)"
ENV_FILE="${ENV_FILE:-${PROJECT_ROOT}/.env}"

usage() {
    cat <<'EOF'
Usage: restore-db.sh <dump-file> (--verify-only | --confirm) [--skip-checksum]

Options:
  --verify-only    Restore into a temporary database, verify core tables
                   (users, company_profiles), and drop the temporary database.
                   Does not modify the live database.
  --confirm        Restore into the live database specified by DB_DATABASE
                   using pg_restore --clean --if-exists --single-transaction
                   --exit-on-error. Requires a matching <dump-file>.sha256
                   unless --skip-checksum is passed.
  --skip-checksum  Skip SHA-256 checksum verification (use only when the
                   .sha256 sidecar file is intentionally unavailable).
  -h, --help       Show this help message.
EOF
}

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

verify_checksum_file() {
    local checksum_file="$1"
    local expected_name="$2"
    local line checksum_target
    local entry_count=0
    local entry_pattern='^[0-9a-fA-F]{64} [ *](.+)$'

    while IFS= read -r line || [[ -n "$line" ]]; do
        line="${line%$'\r'}"
        [[ -z "$line" ]] && continue

        if [[ ! "$line" =~ $entry_pattern ]]; then
            echo "Error: checksum file '${checksum_file}' contains an invalid SHA-256 entry." >&2
            return 1
        fi

        checksum_target="${BASH_REMATCH[1]}"
        entry_count=$((entry_count + 1))

        if [[ $entry_count -gt 1 ]]; then
            echo "Error: checksum file '${checksum_file}' must contain exactly one entry." >&2
            return 1
        fi

        if [[ "$checksum_target" != "$expected_name" ]]; then
            echo "Error: checksum target '${checksum_target}' in '${checksum_file}' does not match dump filename '${expected_name}'." >&2
            return 1
        fi
    done < "$checksum_file"

    if [[ $entry_count -ne 1 ]]; then
        echo "Error: checksum file '${checksum_file}' must contain exactly one valid SHA-256 entry." >&2
        return 1
    fi

    return 0
}

MODE=""
DUMP_FILE=""
SKIP_CHECKSUM=0

while [[ $# -gt 0 ]]; do
    case "$1" in
        --confirm)
            if [[ -n "$MODE" && "$MODE" != "confirm" ]]; then
                echo "Error: --confirm and --verify-only are mutually exclusive." >&2
                usage >&2
                exit 1
            fi
            MODE="confirm"
            shift
            ;;
        --verify-only)
            if [[ -n "$MODE" && "$MODE" != "verify" ]]; then
                echo "Error: --confirm and --verify-only are mutually exclusive." >&2
                usage >&2
                exit 1
            fi
            MODE="verify"
            shift
            ;;
        --skip-checksum)
            SKIP_CHECKSUM=1
            shift
            ;;
        -h|--help)
            usage
            exit 0
            ;;
        --)
            shift
            if [[ $# -gt 0 ]]; then
                if [[ -n "$DUMP_FILE" || $# -gt 1 ]]; then
                    echo "Error: expected exactly one <dump-file> argument." >&2
                    usage >&2
                    exit 1
                fi
                DUMP_FILE="$1"
                shift
            fi
            ;;
        -*)
            echo "Error: unknown option '$1'." >&2
            usage >&2
            exit 1
            ;;
        *)
            if [[ -n "$DUMP_FILE" ]]; then
                echo "Error: unexpected extra argument '$1'." >&2
                usage >&2
                exit 1
            fi
            DUMP_FILE="$1"
            shift
            ;;
    esac
done

if [[ -z "$DUMP_FILE" ]]; then
    echo "Error: missing required <dump-file> argument." >&2
    usage >&2
    exit 1
fi

if [[ -z "$MODE" ]]; then
    echo "Error: refusing live restore without --confirm (or use --verify-only for a safe drill)." >&2
    usage >&2
    exit 1
fi

if [[ ! -f "$DUMP_FILE" ]]; then
    echo "Error: dump file not found at '${DUMP_FILE}'." >&2
    exit 1
fi

if [[ ! -s "$DUMP_FILE" ]]; then
    echo "Error: dump file '${DUMP_FILE}' is empty." >&2
    exit 1
fi

load_default COMPOSE_FILE "docker-compose.prod.yml"
load_default DB_USERNAME "titanium_erp"
load_default DB_DATABASE "titanium_erp"

if [[ "$COMPOSE_FILE" != /* && ! -f "$COMPOSE_FILE" && -f "${PROJECT_ROOT}/${COMPOSE_FILE}" ]]; then
    COMPOSE_FILE="${PROJECT_ROOT}/${COMPOSE_FILE}"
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

DUMP_DIR="$(cd -- "$(dirname -- "$DUMP_FILE")" && pwd)"
DUMP_BASENAME="$(basename -- "$DUMP_FILE")"
CHECKSUM_FILE="${DUMP_FILE}.sha256"

if [[ $SKIP_CHECKSUM -eq 1 ]]; then
    echo "Warning: skipping SHA-256 checksum verification due to --skip-checksum." >&2
elif [[ -f "$CHECKSUM_FILE" ]]; then
    CHECKSUM_BASENAME="$(basename -- "$CHECKSUM_FILE")"
    echo "Verifying SHA-256 checksum from '${CHECKSUM_FILE}'..."
    verify_checksum_file "$CHECKSUM_FILE" "$DUMP_BASENAME"
    if command -v sha256sum >/dev/null 2>&1; then
        (cd -- "$DUMP_DIR" && sha256sum -c -- "$CHECKSUM_BASENAME")
    elif command -v shasum >/dev/null 2>&1; then
        (cd -- "$DUMP_DIR" && shasum -a 256 -c -- "$CHECKSUM_BASENAME")
    else
        echo "Error: checksum file found, but neither sha256sum nor shasum is available." >&2
        exit 1
    fi
elif [[ "$MODE" == "confirm" ]]; then
    echo "Error: checksum file '${CHECKSUM_FILE}' not found. Refusing live restore without checksum verification (pass --skip-checksum to override)." >&2
    exit 1
else
    echo "Warning: checksum file '${CHECKSUM_FILE}' not found; skipping checksum verification." >&2
fi

if [[ "$MODE" == "verify" ]]; then
    TIMESTAMP="$(date -u +%Y%m%d%H%M%S)"
    SUFFIX="_verify_${TIMESTAMP}_$$"
    PREFIX_MAX=$((63 - ${#SUFFIX}))
    DB_PREFIX="${DB_DATABASE:0:$PREFIX_MAX}"
    VERIFY_DB="${DB_PREFIX}${SUFFIX}"
    VERIFY_DB_CREATED=0

    if [[ ! "$VERIFY_DB" =~ ^[a-zA-Z_][a-zA-Z0-9_]*$ ]]; then
        echo "Error: invalid temporary database identifier '${VERIFY_DB}'." >&2
        exit 1
    fi

    cleanup() {
        local exit_code=$?
        if [[ $VERIFY_DB_CREATED -eq 1 ]]; then
            docker compose -f "$COMPOSE_FILE" exec -T db \
                psql -v ON_ERROR_STOP=1 -U "$DB_USERNAME" -d postgres \
                -c "DROP DATABASE IF EXISTS \"${VERIFY_DB}\" WITH (FORCE);" >/dev/null 2>&1 || \
                echo "Warning: failed to drop temporary database '${VERIFY_DB}'." >&2
        fi
        exit "$exit_code"
    }
    trap 'exit 130' INT
    trap 'exit 143' TERM
    trap cleanup EXIT

    echo "Creating temporary verification database '${VERIFY_DB}'..."
    docker compose -f "$COMPOSE_FILE" exec -T db \
        psql -v ON_ERROR_STOP=1 -U "$DB_USERNAME" -d postgres \
        -c "CREATE DATABASE \"${VERIFY_DB}\";" >/dev/null
    VERIFY_DB_CREATED=1

    echo "Restoring dump into temporary database '${VERIFY_DB}'..."
    docker compose -f "$COMPOSE_FILE" exec -T db \
        pg_restore --exit-on-error --no-owner --no-privileges -U "$DB_USERNAME" -d "$VERIFY_DB" < "$DUMP_FILE"

    for table in users company_profiles; do
        EXISTS="$(docker compose -f "$COMPOSE_FILE" exec -T db \
            psql -v ON_ERROR_STOP=1 -U "$DB_USERNAME" -d "$VERIFY_DB" \
            -tAc "SELECT to_regclass('public.${table}') IS NOT NULL;")"
        EXISTS="${EXISTS//$'\r'/}"
        EXISTS="${EXISTS//[[:space:]]/}"
        if [[ "$EXISTS" != "t" ]]; then
            echo "Error: required table 'public.${table}' is missing in temporary database '${VERIFY_DB}'." >&2
            exit 1
        fi
    done

    echo "Restore verification passed: core tables (users, company_profiles) exist in '${DUMP_FILE}'."
    exit 0
fi

echo "Restoring dump '${DUMP_FILE}' into live database '${DB_DATABASE}'..."
docker compose -f "$COMPOSE_FILE" exec -T db \
    pg_restore --clean --if-exists --single-transaction --exit-on-error --no-owner --no-privileges -U "$DB_USERNAME" -d "$DB_DATABASE" < "$DUMP_FILE"

echo "Live restore completed for database '${DB_DATABASE}'."
echo "Next steps: start app/scheduler if stopped and verify http://127.0.0.1:\${APP_PORT:-8090}/up."
