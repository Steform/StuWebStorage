#!/usr/bin/env bash
# Limit Apache download throughput on /dl/* for local dev (storage.loc:90).
# Dev download cap (Mbit/s); bytes/s and KiB/s for mod_ratelimit (rate-limit env).
readonly RATE_MBIT=40
# No sudo: --limit / --unlimit re-exec as root via su when needed.
set -euo pipefail

export PATH="/usr/sbin:/usr/bin:/sbin:/bin:${PATH}"

readonly PROJECT_ROOT="${STUWEB_PROJECT_ROOT:-/var/www/StuWebStorage}"
readonly ACTIVE_CONF="${PROJECT_ROOT}/tools/runtime/apache-dl-ratelimit.conf"
readonly VHOST_CONF="${STUWEB_APACHE_VHOST:-/etc/apache2/sites-available/stuwebstorage.conf}"
readonly VHOST_MARKER='# STUWEB_DL_RATELIMIT_INCLUDE'
readonly INCLUDE_LINE="IncludeOptional ${ACTIVE_CONF}"
readonly RATE_BPS=$(( RATE_MBIT * 1000000 / 8 ))
readonly RATE_KIBS=$(( (RATE_BPS + 1023) / 1024 ))
readonly APACHE_CTL="${APACHE_CTL:-/usr/sbin/apache2ctl}"
readonly A2ENMOD="${A2ENMOD:-/usr/sbin/a2enmod}"
readonly A2QUERY="${A2QUERY:-/usr/sbin/a2query}"
readonly SU_USER="${STUWEB_DL_THROTTLE_SU_USER:-root}"

usage() {
    cat <<EOF
Usage: tools/apache-download-throttle.sh --limit | --unlimit | --status

  --limit    Enable ${RATE_MBIT} Mbit/s (${RATE_BPS} B/s) cap on /dl/* for storage.loc:90
  --unlimit  Remove the throttle and reload Apache
  --status   Show whether the throttle is active (no root)

Uses SetEnvIf + mod_ratelimit (best effort) and DOWNLOAD_DEV_RATE_BYTES_PER_SEC
  on PHP streams (/dl/* Symfony) which mod_ratelimit often misses after rewrite.
--limit and --unlimit need root (no sudo): if you are not root, the script runs
  su -c '...' (password root). Set STUWEB_DL_THROTTLE_NO_SU=1 to only print help.

Debian 13: mod_ratelimit is in apache2-bin; a2enmod is /usr/sbin/a2enmod.

Environment:
  STUWEB_PROJECT_ROOT          Project root (default: ${PROJECT_ROOT})
  STUWEB_APACHE_VHOST          Vhost file (default: ${VHOST_CONF})
  STUWEB_DL_THROTTLE_SU_USER   su target user (default: root)
  STUWEB_DL_THROTTLE_NO_SU     Set to 1 to disable automatic su re-exec
EOF
}

is_root() {
    [[ "${EUID:-$(id -u)}" -eq 0 ]]
}

# @brief Re-run this script as root via su (no sudo).
# @return never when su succeeds
ensure_root_via_su() {
    if is_root; then
        return 0
    fi
    if [[ "${STUWEB_DL_THROTTLE_NO_SU:-}" == "1" ]]; then
        echo "Root required (sudo not used). Run for example:" >&2
        echo "  su -c '$(readlink -f "$0" 2>/dev/null || echo "$0")' ${SU_USER} -- $*" >&2
        exit 1
    fi
    if ! command -v su >/dev/null 2>&1; then
        echo "su not found; become root and re-run." >&2
        exit 1
    fi
    local self
    self="$(readlink -f "$0" 2>/dev/null || realpath "$0" 2>/dev/null || echo "$0")"
    local cmd=("${self}")
    local arg
    for arg in "$@"; do
        cmd+=("$(printf '%q' "$arg")")
    done
    echo "Root needed (a2enmod, vhost, apache reload). su as ${SU_USER}…" >&2
    exec su - "${SU_USER}" -c "${cmd[*]}"
}

apache_ctl_path() {
    if [[ -x "${APACHE_CTL}" ]]; then
        printf '%s' "${APACHE_CTL}"
        return 0
    fi
    if command -v apache2ctl >/dev/null 2>&1; then
        command -v apache2ctl
        return 0
    fi
    return 1
}

# @brief Run apache2ctl configtest then reload Apache (required after every --limit / --unlimit).
# @return {void} Exits non-zero when test or reload fails.
apache_apply_config() {
    local ctl
    if ! ctl="$(apache_ctl_path)"; then
        echo "apache2ctl not found — cannot validate or reload Apache." >&2
        exit 1
    fi
    echo "Testing Apache configuration (${ctl} configtest)…"
    if ! "${ctl}" configtest; then
        echo "Apache configtest failed — aborting without reload." >&2
        exit 1
    fi
    echo "Reloading Apache…"
    if command -v systemctl >/dev/null 2>&1; then
        if ! systemctl reload apache2; then
            echo "systemctl reload apache2 failed — trying ${ctl} graceful…" >&2
            "${ctl}" graceful
        fi
    elif command -v service >/dev/null 2>&1; then
        if ! service apache2 reload; then
            "${ctl}" graceful
        fi
    else
        "${ctl}" graceful
    fi
    echo "Apache configuration reloaded (apache2)."
}

a2en_path() {
    local a2en="${A2ENMOD}"
    if [[ ! -x "${a2en}" ]] && command -v a2enmod >/dev/null 2>&1; then
        a2en="$(command -v a2enmod)"
    fi
    if [[ ! -x "${a2en}" ]]; then
        echo "a2enmod not found (install apache2 / apache2-bin)." >&2
        exit 1
    fi
    printf '%s' "${a2en}"
}

module_enabled() {
    local mod="$1"
    if [[ -x "${A2QUERY}" ]] && "${A2QUERY}" -m "${mod}" >/dev/null 2>&1; then
        return 0
    fi
    if command -v a2query >/dev/null 2>&1 && a2query -m "${mod}" >/dev/null 2>&1; then
        return 0
    fi
    return 1
}

ensure_mod_ratelimit() {
    local a2en
    local changed=0
    a2en="$(a2en_path)"
    if ! module_enabled env; then
        echo "Enabling mod_env (dependency)…"
        "${a2en}" env
        changed=1
    fi
    if ! module_enabled setenvif; then
        echo "Enabling mod_setenvif…"
        "${a2en}" setenvif
        changed=1
    fi
    if ! module_enabled ratelimit; then
        echo "Enabling mod_ratelimit…"
        if ! "${a2en}" ratelimit; then
            echo "Failed: ${a2en} ratelimit" >&2
            exit 1
        fi
        changed=1
    fi
    if [[ "${changed}" -eq 1 ]]; then
        echo "New Apache modules enabled — applying configuration…"
        apache_apply_config
    fi
}

ensure_vhost_include() {
    if [[ ! -f "${VHOST_CONF}" ]]; then
        echo "Vhost not found: ${VHOST_CONF}" >&2
        exit 1
    fi
    if grep -qF "${VHOST_MARKER}" "${VHOST_CONF}"; then
        return 0
    fi
    local tmp
    tmp="$(mktemp)"
    awk -v marker="${VHOST_MARKER}" -v inc="${INCLUDE_LINE}" '
        /^<\/VirtualHost>/ && !done {
            print marker
            print inc
            done = 1
        }
        { print }
    ' "${VHOST_CONF}" > "${tmp}"
    cp "${tmp}" "${VHOST_CONF}"
    rm -f "${tmp}"
    echo "Added one-time IncludeOptional to ${VHOST_CONF}"
}

write_active_conf() {
    mkdir -p "$(dirname "${ACTIVE_CONF}")"
    cat > "${ACTIVE_CONF}" <<EOF
# Managed by ${PROJECT_ROOT}/tools/apache-download-throttle.sh — do not edit.
# ${RATE_MBIT} Mbit/s (~${RATE_BPS} B/s) on /dl/* (http://storage.loc:90/).
# PHP throttle: SetEnvIf + RangeStreamResponder (reads REDIRECT_* after rewrite to index.php).
<IfModule mod_setenvif.c>
    SetEnvIf Request_URI "^/dl/" DOWNLOAD_DEV_RATE_BYTES_PER_SEC=${RATE_BPS}
    SetEnvIf Request_URI "^/dl/" rate-limit=${RATE_KIBS}
    SetEnvIf Request_URI "^/dl/" rate-initial-burst=0
</IfModule>
<IfModule mod_ratelimit.c>
    <LocationMatch "^/dl/">
        SetOutputFilter RATE_LIMIT
    </LocationMatch>
</IfModule>
EOF
}

cmd_limit() {
    ensure_root_via_su "$@"
    ensure_mod_ratelimit
    ensure_vhost_include
    write_active_conf
    apache_apply_config
    echo "Download throttle ON: ~${RATE_MBIT} Mbit/s (${RATE_BPS} B/s) on /dl/* (PHP + mod_ratelimit)"
}

cmd_unlimit() {
    ensure_root_via_su "$@"
    if [[ -f "${ACTIVE_CONF}" ]]; then
        rm -f "${ACTIVE_CONF}"
    fi
    apache_apply_config
    echo "Download throttle OFF (removed ${ACTIVE_CONF})"
}

cmd_status() {
    if [[ -f "${ACTIVE_CONF}" ]]; then
        echo "status: LIMITED"
        echo "file:   ${ACTIVE_CONF}"
        echo "rate:   ${RATE_BPS} B/s (~${RATE_MBIT} Mbit/s on /dl/*)"
        if grep -qF "${VHOST_MARKER}" "${VHOST_CONF}" 2>/dev/null; then
            echo "vhost:  IncludeOptional present in ${VHOST_CONF}"
        else
            echo "vhost:  WARNING — IncludeOptional missing; run --limit as root"
        fi
    else
        echo "status: UNLIMITED"
        echo "file:   ${ACTIVE_CONF} (absent)"
    fi
    if module_enabled ratelimit; then
        echo "mod:    ratelimit enabled"
    else
        echo "mod:    ratelimit not enabled"
    fi
    if ! is_root; then
        echo "note:   --limit / --unlimit will ask for root password via su"
    fi
}

main() {
    case "${1:-}" in
        --limit)
            cmd_limit "$@"
            ;;
        --unlimit)
            cmd_unlimit "$@"
            ;;
        --status)
            cmd_status
            ;;
        -h|--help)
            usage
            ;;
        *)
            usage
            exit 1
            ;;
    esac
}

main "$@"