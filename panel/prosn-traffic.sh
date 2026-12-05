#!/bin/bash
# ============================================================
#  ProSn Panel | per-user traffic sampler (nethogs based)
#  Runs ~10s, then writes per-user total KB to /var/www/prosn-traffic.dat
#  Called by posttraffic.php (cron, root)
#
#  nethogs trace line format (see nethogs cui.cpp Line::log):
#     <name>/<pid>/<uid>\t<sent>\t<recv>
#  with -v 1 (VIEWMODE_TOTAL_KB) values are cumulative KB since
#  process start, so the LAST refresh block = traffic of the whole
#  sampling window.
# ============================================================

IFACE=$(ip route get 1.1.1.1 2>/dev/null | awk '{print $5; exit}')
if [ -z "$IFACE" ]; then
    IFACE=$(ls /sys/class/net 2>/dev/null | grep -Ev '^(lo|docker0|veth|br-|tun|wg)' | head -n1)
fi
DAT=/var/www/prosn-traffic.dat
TMP=/var/www/.prosn-traffic.tmp

command -v nethogs >/dev/null 2>&1 || exit 0
[ -z "$IFACE" ] && exit 0

# 10 refreshes x 1s = ~10 seconds sampling window
timeout 18 nethogs -t -v 1 -d 1 -c 10 "$IFACE" 2>/dev/null | awk -F'\t' '
  /^Refreshing:/ { split("", S); split("", R); next }
  NF >= 3 {
    n = split($1, parts, "/");
    if (n < 3) next;
    uid = parts[n] + 0;
    if (uid <= 0) next;                  # unknown connections (uid 0)
    S[uid] += $2 + 0;                    # TOTAL KB, summed per uid
    R[uid] += $3 + 0;
  }
  END {
    for (u in S) printf "%d\t%.3f\t%.3f\n", u, S[u], R[u];
  }' > "$TMP" 2>/dev/null

# map uid -> username
: > "$DAT.map.tmp"
while IFS="$(printf '\t')" read -r uid sent recv; do
    [ -z "$uid" ] && continue
    user=$(getent passwd "$uid" 2>/dev/null | cut -d: -f1)
    [ -z "$user" ] && continue
    printf '%s\t%s\t%s\n' "$user" "$sent" "$recv" >> "$DAT.map.tmp"
done < "$TMP"

[ -s "$DAT.map.tmp" ] && mv "$DAT.map.tmp" "$DAT"
rm -f "$TMP" "$DAT.map.tmp"
exit 0
