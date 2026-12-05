#!/bin/bash
# ============================================================
#  ProSn Panel | killusers (cron, every minute, root)
#  Locks + kills sessions of disabled / expired / over-traffic users,
#  and re-unlocks users that are valid again.
# ============================================================

MYSQL="mysql -N prosn"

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

exit 0
