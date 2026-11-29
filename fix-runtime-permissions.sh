#!/usr/bin/env bash
# @brief Create and chmod Symfony runtime directories for the PHP / Apache user.
# @date 2026-11-09
# @author Stephane H.
#
# Run this as the account that executes PHP (Debian/Apache: www-data).
#   sudo -u www-data ./fix-runtime-permissions.sh
#
# If directories are owned by the deploy user, fix ownership once as root:
#   sudo ./fix-runtime-permissions.sh --web-user www-data
#
# Deploy user who belongs to the www-data group (no root): group is set to
# www-data and mode 2775, which is what Apache actually needs.
#   ./fix-runtime-permissions.sh
#
# Check only (no mkdir/chmod):
#   ./fix-runtime-permissions.sh --check
set -euo pipefail

ROOT="$(cd "$(dirname "$0")" && pwd)"
CHECK_ONLY=0
WEB_USER=""
WEB_GROUP=""

# Runtime trees PHP must create/write (see docs/epics/EPIC-PERM-droits-runtime.md).
RUNTIME_DIRS=(
    "var"
    "var/cache"
    "var/log"
    "var/sessions"
    "var/shared"
    "var/chunk_upload"
    "var/tasks"
    "var/extract"
    "var/download_prepare"
    "var/bug-reports"
    "var/config"
)

DIR_MODE="2775"
FILE_MODE="0664"

# @brief Print usage and exit.
# @param int $1 Exit code.
# @return void
# @date 2026-11-09
# @author Stephane H.
usage() {
    local code="${1:-0}"
    cat <<EOF
Usage: $0 [--check] [--web-user USER] [--web-group GROUP]

  Ensure StuWebStorage runtime directories under var/ are writable by PHP.

Options:
  --check           Verify write access only (no mkdir, chmod, or chown)
  --web-user USER   Root only: chown directories to USER before chmod
  --web-group GROUP Root only: group for chown (default: same as --web-user)
  -h, --help        Show this help

Typical Debian / Apache + php-fpm:
  sudo -u www-data $0
  sudo $0 --web-user www-data

Do not chmod the application source. This script only touches var/ runtime trees.
EOF
    exit "$code"
}

# @brief Return 0 if the current user is root.
# @return int
# @date 2026-11-09
# @author Stephane H.
is_root() {
    [[ "$(id -u)" -eq 0 ]]
}

# @brief Probe that a directory is writable by the current user.
# @param string $1 Absolute directory path.
# @return int 0 on success.
# @date 2026-11-09
# @author Stephane H.
probe_write() {
    local dir="$1"
    local probe="${dir}/.perm_probe_$$"
    if ! touch "$probe" 2>/dev/null; then
        return 1
    fi
    rm -f "$probe"
    return 0
}

# @brief Whether USER can write DIR via owner, group, or other bits.
# @param string $1 Directory path.
# @param string $2 User name (the PHP/Apache account).
# @return int 0 when the mode and group grant write.
# @date 2026-11-27
# @author Stephane H.
web_user_can_write() {
    local dir="$1"
    local user="$2"
    local owner group perms
    owner="$(stat -c '%U' "$dir" 2>/dev/null || echo '?')"
    group="$(stat -c '%G' "$dir" 2>/dev/null || echo '?')"
    perms="$(stat -c '%A' "$dir" 2>/dev/null || echo '----------')"
    if [[ "$owner" == "$user" && "${perms:2:1}" == "w" ]]; then
        return 0
    fi
    if [[ "${perms:5:1}" == "w" ]] && id -nG "$user" 2>/dev/null | tr ' ' '\n' | grep -qx "$group"; then
        return 0
    fi
    if [[ "${perms:8:1}" == "w" ]]; then
        return 0
    fi
    return 1
}

# @brief chgrp a tree to the web group for paths owned by the current user.
# @param string $1 Absolute directory.
# @param string $2 Group name.
# @return int
# @date 2026-11-27
# @author Stephane H.
chgrp_owned_tree() {
    local abs="$1"
    local group="$2"
    local me
    me="$(id -un)"
    find "$abs" -user "$me" -exec chgrp "$group" {} + 
}

# @brief Apply directory and file modes on a tree the current user can chmod.
# @param string $1 Absolute directory.
# @return int
# @date 2026-11-27
# @author Stephane H.
chmod_owned_tree() {
    local abs="$1"
    if is_root; then
        find "$abs" -type d -exec chmod "$DIR_MODE" {} +
        find "$abs" -type f -exec chmod "$FILE_MODE" {} +
        return 0
    fi
    local me
    me="$(id -un)"
    find "$abs" -user "$me" -type d -exec chmod "$DIR_MODE" {} +
    find "$abs" -user "$me" -type f -exec chmod "$FILE_MODE" {} +
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --check)
            CHECK_ONLY=1
            shift
            ;;
        --web-user)
            WEB_USER="${2:-}"
            if [[ -z "$WEB_USER" ]]; then
                echo "ERROR: --web-user requires a user name." >&2
                usage 1
            fi
            shift 2
            ;;
        --web-group)
            WEB_GROUP="${2:-}"
            if [[ -z "$WEB_GROUP" ]]; then
                echo "ERROR: --web-group requires a group name." >&2
                usage 1
            fi
            shift 2
            ;;
        -h|--help)
            usage 0
            ;;
        *)
            echo "Unknown option: $1" >&2
            usage 1
            ;;
    esac
done

if [[ -n "$WEB_USER" ]] && ! is_root; then
    echo "ERROR: --web-user requires root (use sudo)." >&2
    exit 1
fi

if [[ -n "$WEB_USER" && -z "$WEB_GROUP" ]]; then
    WEB_GROUP="$WEB_USER"
fi

# Apache on Debian writes as www-data. A deploy user in that group can fix
# the tree without root: setgid 2775 + group www-data. Probing as the deploy
# user alone is a false success.
TARGET_WEB_USER="${WEB_USER}"
if [[ -z "$TARGET_WEB_USER" ]] && id www-data >/dev/null 2>&1; then
    TARGET_WEB_USER="www-data"
fi
if [[ -z "$WEB_GROUP" && -n "$TARGET_WEB_USER" ]]; then
    if is_root || id -nG | tr ' ' '\n' | grep -qx "$TARGET_WEB_USER"; then
        WEB_GROUP="$TARGET_WEB_USER"
    fi
fi

CURRENT_USER="$(id -un)"
echo "Project root : $ROOT"
echo "Running as   : $CURRENT_USER (uid=$(id -u))"
if [[ -n "$WEB_USER" || -n "$WEB_GROUP" ]]; then
    echo "Web owner    : ${WEB_USER:-$CURRENT_USER}:${WEB_GROUP:-?}"
fi
if [[ -n "$TARGET_WEB_USER" ]]; then
    echo "PHP user     : ${TARGET_WEB_USER} (write check uses this account, not only ${CURRENT_USER})"
fi
if [[ "$CHECK_ONLY" -eq 1 ]]; then
    echo "Mode         : check only"
else
    echo "Mode         : apply (mkdir + chmod ${DIR_MODE})"
fi
echo

FAILED=0

for rel in "${RUNTIME_DIRS[@]}"; do
    abs="${ROOT}/${rel}"
    if [[ "$CHECK_ONLY" -eq 0 ]]; then
        if [[ ! -d "$abs" ]]; then
            if ! mkdir -p "$abs"; then
                echo "FAIL  mkdir  ${rel}"
                FAILED=1
                continue
            fi
            echo "OK    mkdir  ${rel}"
        fi
        if [[ -n "$WEB_USER" ]] && is_root; then
            if ! chown -R "${WEB_USER}:${WEB_GROUP}" "$abs"; then
                echo "FAIL  chown  ${rel}"
                FAILED=1
                continue
            fi
            echo "OK    chown  ${rel} (recursive ${WEB_USER}:${WEB_GROUP})"
        elif [[ -n "$WEB_GROUP" ]] && id -nG | tr ' ' '\n' | grep -qx "$WEB_GROUP"; then
            if ! chgrp_owned_tree "$abs" "$WEB_GROUP"; then
                echo "FAIL  chgrp  ${rel}"
                FAILED=1
                continue
            fi
            echo "OK    chgrp  ${rel} (owned paths -> ${WEB_GROUP})"
        fi
        if ! chmod_owned_tree "$abs"; then
            echo "FAIL  chmod  ${rel}"
            FAILED=1
            continue
        fi
        if [[ -f "${abs}/.gitkeep" ]]; then
            chmod "$FILE_MODE" "${abs}/.gitkeep" 2>/dev/null || true
        fi
    else
        if [[ ! -d "$abs" ]]; then
            echo "FAIL  missing ${rel}"
            FAILED=1
            continue
        fi
    fi

    owner_info="$(stat -c '%U:%G %a' "$abs" 2>/dev/null || echo '?')"
    if ! probe_write "$abs"; then
        echo "FAIL  write  ${rel}  by ${CURRENT_USER}  (${owner_info})"
        FAILED=1
        continue
    fi
    if [[ -n "$TARGET_WEB_USER" && "$TARGET_WEB_USER" != "$CURRENT_USER" ]]; then
        if ! web_user_can_write "$abs" "$TARGET_WEB_USER"; then
            echo "FAIL  write  ${rel}  by ${TARGET_WEB_USER}  (${owner_info})"
            FAILED=1
            continue
        fi
        echo "OK    write  ${rel}  (${TARGET_WEB_USER}, ${owner_info})"
        continue
    fi
    echo "OK    write  ${rel}  (${owner_info})"
done

echo
if [[ "$FAILED" -ne 0 ]]; then
    cat >&2 <<EOF
ERROR: one or more runtime directories are not writable by ${TARGET_WEB_USER:-$CURRENT_USER}.
A successful probe as ${CURRENT_USER} does not mean Apache can write.

On Debian/Apache the PHP user is usually www-data.
If this user belongs to the www-data group:
  ${ROOT}/fix-runtime-permissions.sh

Ownership reset (root):
  sudo ${ROOT}/fix-runtime-permissions.sh --web-user www-data
  sudo -u www-data ${ROOT}/fix-runtime-permissions.sh --check
EOF
    exit 1
fi

if [[ -n "$TARGET_WEB_USER" && "$TARGET_WEB_USER" != "$CURRENT_USER" ]]; then
    echo "All runtime directories are writable by ${TARGET_WEB_USER}."
else
    echo "All runtime directories are writable by ${CURRENT_USER}."
fi
exit 0
