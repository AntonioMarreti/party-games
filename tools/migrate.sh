#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="$(cd "$SCRIPT_DIR/.." && pwd)"

MODE="dry-run"
TARGET=""
MIGRATION_ID=""

for arg in "$@"; do
    case "$arg" in
        --apply) MODE="apply" ;;
        --dry-run) MODE="dry-run" ;;
        --target=legacy) TARGET="legacy" ;;
        --target=moodon-dev) TARGET="moodon-dev" ;;
        --target=moodon-prod) TARGET="moodon-prod" ;;
        --target=*)
            echo "Error: Unknown deployment target $arg"
            exit 1
            ;;
        -*)
            echo "Error: Unknown flag $arg"
            exit 1
            ;;
        *)
            MIGRATION_ID="$arg"
            ;;
    esac
done

if [ -z "$TARGET" ]; then
    echo "Select an explicit target: --target=moodon-dev or --target=moodon-prod (legacy is retired)." >&2
    exit 1
fi

CONFIG_FILE=".env.deploy.local"
DEPLOY_CONFIRM_TEXT="DEPLOY"
HOST_KEY_POLICY="accept-new"
if [ "$TARGET" = "moodon-dev" ]; then
    CONFIG_FILE=".env.deploy.moodon-dev.local"
    DEPLOY_CONFIRM_TEXT="DEPLOY moodon-dev"
    HOST_KEY_POLICY="yes"
elif [ "$TARGET" = "moodon-prod" ]; then
    CONFIG_FILE=".env.deploy.moodon-prod.local"
    DEPLOY_CONFIRM_TEXT="DEPLOY moodon-prod"
    HOST_KEY_POLICY="yes"
fi

if [ -z "$MIGRATION_ID" ]; then
    echo "Error: No migration ID specified."
    exit 1
fi

# Allowlist definition
MIGRATION_FILE=""
case "$MIGRATION_ID" in
    "016") MIGRATION_FILE="server/migrations/016_wordclash_blacklist_to_db.php" ;;
    "017") MIGRATION_FILE="server/migrations/017_add_qr_auth_sessions.php" ;;
    "018") MIGRATION_FILE="server/migrations/018_add_scheduled_game_manual_reminders.php" ;;
    "019") MIGRATION_FILE="server/migrations/019_fix_users_auth_schema.php" ;;
    "020") MIGRATION_FILE="server/migrations/020_phase2_lobby_and_invite_cards.php" ;;
    "021") MIGRATION_FILE="server/migrations/021_phase4_user_last_seen.php" ;;
    *)
        echo "Error: Migration ID '$MIGRATION_ID' is not in the allowlist."
        exit 1
        ;;
esac

echo "Mode: $MODE"
echo "Target: $TARGET"
echo "Target config: $CONFIG_FILE"
echo "Migration: $MIGRATION_ID -> $MIGRATION_FILE"

if [ "$MODE" == "dry-run" ]; then
    echo "Dry run complete. The following command would be executed remotely:"
    echo "php <DEPLOY_PATH>/$MIGRATION_FILE"
    exit 0
fi

if [ ! -f "$PROJECT_ROOT/$CONFIG_FILE" ]; then
    echo "Error: Missing $CONFIG_FILE."
    exit 1
fi

set -o allexport
source "$PROJECT_ROOT/$CONFIG_FILE"
set +o allexport

: "${DEPLOY_HOST:?Set DEPLOY_HOST}"
: "${DEPLOY_USER:?Set DEPLOY_USER}"
: "${DEPLOY_PATH:?Set DEPLOY_PATH}"
: "${DEPLOY_KEY:?Set DEPLOY_KEY}"

if [ "$TARGET" = "moodon-dev" ] || [ "$TARGET" = "moodon-prod" ]; then
    if [ "$TARGET" = "moodon-dev" ]; then
        EXPECTED_PATH="/srv/party-games-test/mpg"
    else
        EXPECTED_PATH="/srv/moodon-prod/app"
    fi
    if [ "${DEPLOY_TARGET:-}" != "$TARGET" ] ||
        [ "${DEPLOY_PATH%/}" != "$EXPECTED_PATH" ] ||
        [ "$DEPLOY_USER" = "root" ]; then
        echo "Error: $TARGET requires a matching DEPLOY_TARGET, isolated webroot $EXPECTED_PATH, and a non-root deploy user."
        exit 1
    fi
    DEPLOY_PATH="${DEPLOY_PATH%/}"
fi

read -r -p "Type MIGRATE $MIGRATION_ID to confirm: " confirm
if [ "$confirm" != "MIGRATE $MIGRATION_ID" ]; then
    echo "Migration cancelled."
    exit 1
fi

echo "Deploying migration file via existing transport..."
printf '%s\n' "$DEPLOY_CONFIRM_TEXT" | "$SCRIPT_DIR/deploy.sh" --target="$TARGET" --apply --allow-migrations "$MIGRATION_FILE"

if [ $? -ne 0 ]; then
    echo "Error: Failed to deploy migration file."
    exit 1
fi

echo "Running migration on remote server..."
ssh -o StrictHostKeyChecking="${HOST_KEY_POLICY}" -i "${DEPLOY_KEY}" "${DEPLOY_USER}@${DEPLOY_HOST}" "if command -v sudo >/dev/null 2>&1 && sudo -n -u www-data true 2>/dev/null; then sudo -n -u www-data php \"${DEPLOY_PATH}/${MIGRATION_FILE}\"; else php \"${DEPLOY_PATH}/${MIGRATION_FILE}\"; fi"

if [ $? -ne 0 ]; then
    echo "Error: Migration script failed on remote server."
    exit 1
fi

echo "Migration $MIGRATION_ID applied successfully."
