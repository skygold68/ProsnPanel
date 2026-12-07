#!/bin/bash
# ============================================================
#  ProSn Panel | killusers (cron, every minute, root)
#  1. Locks + kills sessions of disabled / expired / over-traffic users
#  2. Enforces the per-user simultaneous-connection limit (multiuser):
#     SSH sessions above the limit are killed (oldest sessions stay)
#  3. Re-unlocks users that are valid again
#  4. OpenVPN: cuts sessions of invalid users + enforces multiuser
#     (via the OpenVPN management socket, when OpenVPN is installed)
#  5. Orphan sweep: removes panel-managed accounts (members of the
#     "jailed" group) that no longer exist in the panel DB — e.g. an
#     account a tunnel client kept alive while it was being deleted.
# ============================================================

MYSQL="mysql -N prosn"
BACKUP_DIR="/var/www/html/p/backup"
LSOF=$(command -v lsof 2>/dev/null)

# numeric filter for cron-silent output
num() { printf '%s' "$1" | tr -dc '0-9'; }

# ------------------------------------------------------------
# 1. lock & kill: disabled OR expired OR over-limit users
#    (enable='expired' is set by expire.php for finished accounts)
# ------------------------------------------------------------
BAD="$($MYSQL -e "
    SELECT username FROM users
    WHERE enable IN ('false','expired')
       OR (finishdate IS NOT NULL AND finishdate <> '2100-01-01' AND finishdate < CURDATE())
       OR (traffic > 0 AND (upload + download) >= traffic)
" 2>/dev/null)"

if [ -n "$BAD" ]; then
    echo "$BAD" | while read -r u; do
        [ -z "$u" ] && continue
        passwd -l "$u" >/dev/null 2>&1
        pkill -KILL -u "$u" >/dev/null 2>&1
    done
fi

# ------------------------------------------------------------
# 2. per-user simultaneous-connection limit (multiuser) — SSH
#    Every authenticated tunnel session is an sshd (or dropbear)
#    process owned by the user, so the user's ESTABLISHED sockets
#    on the SSH port = the user's live connections.  Sessions above
#    the configured limit are killed; the OLDEST sessions stay.
# ------------------------------------------------------------
if [ -n "$LSOF" ]; then
    SSH_PORT=$(num "$($MYSQL -e "SELECT sshport FROM setting WHERE id=1;" 2>/dev/null)")
    DROP_PORT=$(num "$($MYSQL -e "SELECT dropbearport FROM setting WHERE id=1;" 2>/dev/null)")
    [ -z "$SSH_PORT" ] && SSH_PORT=22

    while IFS="$(printf '\t')" read -r u lim; do
        [ -z "$u" ] && continue
        case "$lim" in ''|*[!0-9]*) lim=1 ;; esac
        [ "$lim" -lt 1 ] && lim=1

        PIDS="$($LSOF -nP -a -t -u "$u" -iTCP:$SSH_PORT -sTCP:ESTABLISHED 2>/dev/null)"
        if [ -n "$DROP_PORT" ] && [ "$DROP_PORT" != "0" ] && [ "$DROP_PORT" != "$SSH_PORT" ]; then
            DROP_PIDS="$($LSOF -nP -a -t -u "$u" -iTCP:$DROP_PORT -sTCP:ESTABLISHED 2>/dev/null)"
            [ -n "$DROP_PIDS" ] && PIDS="$PIDS
$DROP_PIDS"
        fi

        TOTAL=$(printf '%s\n' "$PIDS" | sed '/^$/d' | sort -un | wc -l)
        if [ "$TOTAL" -gt "$lim" ]; then
            printf '%s\n' "$PIDS" | sed '/^$/d' | sort -un | tail -n +$((lim + 1)) | \
                xargs -r kill -9 2>/dev/null
        fi
    done <<LIMEOF
$($MYSQL -e "SELECT username, multiuser FROM users WHERE enable='true';" 2>/dev/null)
LIMEOF
fi

# ------------------------------------------------------------
# 3. unlock valid users (enable=true, not expired, not over-limit)
# ------------------------------------------------------------
GOOD="$($MYSQL -e "
    SELECT username FROM users
    WHERE enable = 'true'
      AND (finishdate IS NULL OR finishdate = '2100-01-01' OR finishdate >= CURDATE())
      AND NOT (traffic > 0 AND (upload + download) >= traffic)
" 2>/dev/null)"

if [ -n "$GOOD" ]; then
    echo "$GOOD" | while read -r u; do
        [ -z "$u" ] && continue
        passwd -u "$u" >/dev/null 2>&1
    done
fi

# ------------------------------------------------------------
# 4. OpenVPN enforcement (only when the ProSn OpenVPN server runs)
#    OpenVPN sessions are owned by the daemon, not the user, so
#    they are cut through the management socket:
#      4a. sessions of disabled/expired/over-traffic users
#      4b. sessions above the user's multiuser limit
# ------------------------------------------------------------
OVPN_ST="/var/log/openvpn/status.log"
OVPN_MGMT=7505

if [ -f "$OVPN_ST" ] && command -v openvpn >/dev/null 2>&1; then
    ovpn_kill() {
        timeout 3 bash -c "exec 3<>/dev/tcp/127.0.0.1/$OVPN_MGMT && printf 'kill $1\nquit\n' >&3 && cat <&3 >/dev/null" >/dev/null 2>&1
    }
    # 4a. invalid users that still hold OpenVPN sessions
    if [ -n "$BAD" ]; then
        echo "$BAD" | while read -r u; do
            [ -z "$u" ] && continue
            awk -F',' -v cn="$u" '$1=="CLIENT_LIST" && $2==cn {f=1} END{exit !f}' "$OVPN_ST" 2>/dev/null && \
                ovpn_kill "$u"
        done
    fi
    # 4b. over-limit OpenVPN sessions (newest sessions are killed)
    $MYSQL -e "SELECT username, multiuser FROM users WHERE enable='true';" 2>/dev/null | \
    while IFS="$(printf '\t')" read -r u lim; do
        [ -z "$u" ] && continue
        case "$lim" in ''|*[!0-9]*) lim=1 ;; esac
        [ "$lim" -lt 1 ] && lim=1
        CNT=$(awk -F',' -v cn="$u" '$1=="CLIENT_LIST" && $2==cn {c++} END{print c+0}' "$OVPN_ST" 2>/dev/null)
        if [ "${CNT:-0}" -gt "$lim" ]; then
            awk -F',' -v cn="$u" -v keep="$lim" \
                '$1=="CLIENT_LIST" && $2==cn {c++; if (c>keep) print $3}' "$OVPN_ST" 2>/dev/null | \
                while read -r addr; do
                    [ -n "$addr" ] && ovpn_kill "$addr"
                done
        fi
    done
fi

# ------------------------------------------------------------
# 5. orphan sweep — only when the "jailed" group exists (panel-managed
#    accounts) and a backup restore is NOT currently running
# ------------------------------------------------------------
if [ ! -f "$BACKUP_DIR/.restoring" ] && getent group jailed >/dev/null 2>&1; then
    getent group jailed | awk -F: '{print $4}' | tr ',' '\n' | while read -r u; do
        [ -z "$u" ] && continue
        uid=$(id -u "$u" 2>/dev/null) || continue
        [ "$uid" -lt 1000 ] && continue
        inDB="$($MYSQL -e "SELECT 1 FROM users WHERE username = '$u' LIMIT 1;" 2>/dev/null)"
        if [ -z "$inDB" ]; then
            pkill -KILL -u "$u" >/dev/null 2>&1
            userdel -f -r "$u" >/dev/null 2>&1
        fi
    done
fi

exit 0
