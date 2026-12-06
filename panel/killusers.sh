#!/bin/bash
# ============================================================
#  ProSn Panel | killusers (cron, every minute, root)
#  1. Locks + kills sessions of disabled / expired / over-traffic users
#  2. Re-unlocks users that are valid again
#  3. Orphan sweep: removes panel-managed accounts (members of the
#     "jailed" group) that no longer exist in the panel DB — e.g. an
#     account a tunnel client kept alive while it was being deleted.
# ============================================================

MYSQL="mysql -N prosn"
BACKUP_DIR="/var/www/html/p/backup"

# 1. lock & kill: disabled OR expired OR over-limit users
BAD="$($MYSQL -e "
    SELECT username FROM users
    WHERE enable = 'false'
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

# 2. unlock valid users (enable=true, not expired, not over-limit)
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

# 3. orphan sweep — only when the "jailed" group exists (panel-managed
#    accounts) and a backup restore is NOT currently running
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
