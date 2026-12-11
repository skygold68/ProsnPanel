#!/bin/bash
# ============================================================
#  ProSn Panel | killusers (cron, every minute, root)
#  0. Refreshes the unified online file + self-heals the PAM limit
#     hook (prosn-limit-check = PRIMARY, PRE-CONNECT enforcement of
#     the per-user limit: the login itself is DENIED when the user's
#     multiuser limit is already reached on SSH / DropBear / OpenVPN
#     COMBINED — the count is per CONNECTION, not per IP)
#  1. Locks + kills sessions of disabled / expired / over-traffic users
#  2. SSH limit BACKSTOP: connections above multiuser are killed
#     (newest-wins: the oldest ones are cut)
#  3. Re-unlocks users that are valid again
#  4. OpenVPN: cuts sessions of invalid users + multiuser BACKSTOP
#     (via the management socket, on EVERY OpenVPN server that has
#     one — unified ProSn server and self-installed servers alike;
#     only sessions whose common name is a panel user are touched)
#  5. Orphan sweep: removes panel-managed accounts (members of the
#     "jailed" group) that no longer exist in the panel DB — e.g. an
#     account a tunnel client kept alive while it was being deleted.
#  6. OpenVPN self-heal: makes EVERY OpenVPN server on this machine
#     panel-visible and tunnel-correct — status log (panel online
#     list), management socket (enforcement), redirect-gateway + DNS
#     push, NAT and ip_forward (client traffic actually goes THROUGH
#     the tunnel) — for the unified ProSn server AND for servers
#     installed outside the panel (e.g. a manual setup on port 443).
# ============================================================

MYSQL="mysql -N prosn"
BACKUP_DIR="/var/www/html/p/backup"
LSOF=$(command -v lsof 2>/dev/null)

# numeric filter for cron-silent output
num() { printf '%s' "$1" | tr -dc '0-9'; }

# ------------------------------------------------------------
# 0. unified online-status file refresh (root collector).
#    Writes /var/lib/prosn/online.json (SSH + OpenVPN sessions,
#    www-data readable) which the panel reads instead of running
#    privileged commands itself.  Every killusers.sh run refreshes
#    it, so the file stays fresh even on installs whose dedicated
#    cron line for prosn-online is missing.
# ------------------------------------------------------------
[ -x /usr/local/bin/prosn-online ] && /usr/local/bin/prosn-online >/dev/null 2>&1

# ------------------------------------------------------------
# 0b. self-heal the PAM limit hook: /usr/local/bin/prosn-limit-check
#     is the PRIMARY enforcement — it DENIES authentication (SSH,
#     DropBear, OpenVPN) when the user's multiuser limit is already
#     reached by his live sessions on ANY service.  Every auth stack
#     that authenticates panel users gets the pam_exec line appended
#     (idempotent) — a manual PAM edit or an old install is repaired
#     within one minute, without reinstalling the panel.
# ------------------------------------------------------------
LIMIT_HOOK=/usr/local/bin/prosn-limit-check
if [ -x "$LIMIT_HOOK" ]; then
    for PAMFILE in /etc/pam.d/sshd /etc/pam.d/dropbear /etc/pam.d/prosnvpn; do
        [ -f "$PAMFILE" ] || continue
        grep -q 'prosn-limit-check' "$PAMFILE" 2>/dev/null || \
            printf '\n# ProSn Panel: shared per-user connection limit (SSH + OpenVPN)\nauth required pam_exec.so quiet %s\n' "$LIMIT_HOOK" >> "$PAMFILE"
    done
fi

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
#    (BACKSTOP: the PRIMARY enforcement is the prosn-limit-check
#    PAM hook which DENIES the login itself; this section cuts
#    whatever slipped through — races, sessions created before the
#    limit was lowered.)
#    Every authenticated tunnel session is an sshd (or dropbear)
#    process owned by the user, so the user's ESTABLISHED sockets
#    = the user's live connections — ONE PER CONNECTION, counted
#    individually (N connections from the same public IP are N
#    sessions, NOT one).
#    NEWEST-WINS policy: when the count exceeds the limit the
#    OLDEST sessions are cut and the newest lim survive — a
#    reconnecting client (whose ghost may still linger in the TCP
#    table) always keeps its new session.
# ------------------------------------------------------------
if [ -n "$LSOF" ]; then

    while IFS="$(printf '\t')" read -r u lim; do
        [ -z "$u" ] && continue
        case "$lim" in ''|*[!0-9]*) lim=1 ;; esac
        [ "$lim" -lt 1 ] && lim=1

        # (pid <TAB> peer-ip) pairs of the user's established sshd /
        # dropbear sessions — PORT-AGNOSTIC: ALL established sockets of
        # the user, filtered by process name (sshd port may have been
        # changed manually, dropbear may run on its own port)
        PAIRS=""
        CURPID=""
        IS_TUNNEL=0
        while IFS= read -r REC; do
            case "$REC" in
                p[0-9]*) CURPID="${REC#p}" ;;
                c*)      case "$REC" in
                             csshd*|cdropbear*) IS_TUNNEL=1 ;;
                             *) IS_TUNNEL=0; CURPID="" ;;
                         esac ;;
                n*)      [ -n "$CURPID" ] || continue
                         [ "$IS_TUNNEL" = "1" ] || continue
                         NAME="${REC#n}"
                         case "$NAME" in
                             *"->"*) IP="${NAME#*->}"; IP="${IP%:*}"; IP="${IP#'['}"; IP="${IP%\]}" ;;
                             *)    continue ;;
                         esac
                         PAIRS+="${CURPID}$(printf '\t')${IP}
" ;;
            esac
        done < <($LSOF -nP -a -u "$u" -iTCP -sTCP:ESTABLISHED -Fpcn 2>/dev/null)
        [ -n "$PAIRS" ] || continue

        KILLPIDS=$(printf '%s' "$PAIRS" | awk -v lim="$lim" '
            { if (!($1 in seen)) { seen[$1] = 1; pids[++n] = $1 + 0 } }
            END {
                # one pid = one live connection (deduped).  When the
                # count exceeds the limit the OLDEST pids are cut and
                # the newest lim survive — NEWEST-WINS: a reconnecting
                # client always keeps its new session, its ghost (the
                # older pid) is the one that gets cut
                for (j = 1; j <= n; j++) {
                    c = 0
                    for (k = 1; k <= n; k++)
                        if (pids[k] > pids[j] || (pids[k] == pids[j] && k < j)) c++
                    if (n > lim && c >= lim) print pids[j]
                }
            }' | sort -un)
        [ -n "$KILLPIDS" ] && printf '%s\n' "$KILLPIDS" | xargs -r kill -9 2>/dev/null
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
#      4c. ghost sessions of users deleted from the panel
#    Every OpenVPN server WITH a management socket is covered
#    (ProSn unified + self-installed).  Only sessions whose common
#    name matches a PANEL user are ever killed — cert-auth clients
#    of foreign servers are never touched.  4c (CN not in DB) runs
#    only on userpass servers, so cert common names are safe.
# ------------------------------------------------------------
if command -v openvpn >/dev/null 2>&1; then
    ovpn_kill() {
        timeout 3 bash -c "exec 3<>/dev/tcp/127.0.0.1/$1 && printf 'kill $2\nquit\n' >&3 && cat <&3 >/dev/null" >/dev/null 2>&1
    }

    # enumerate every OpenVPN server that has BOTH a status file and
    # a management socket:  <mgmt_port>\t<status_file>\t<userpass>
    SRVLIST=/tmp/.prosn-ovpn-servers
    : > "$SRVLIST"
    for conf in /etc/openvpn/server/*.conf /etc/openvpn/*.conf; do
        [ -f "$conf" ] || continue
        cname=$(basename "$conf"); cname="${cname%.conf}"
        st=$(awk '$1=="status"{gsub(/\"/,"",$2); print $2; exit}' "$conf" 2>/dev/null)
        [ -z "$st" ] && st="/var/log/openvpn/status-${cname}.log"
        [ -f "$st" ] || continue
        mg=$(awk '$1=="management"{print $3; exit}' "$conf" 2>/dev/null)
        case "$mg" in ''|*[!0-9]*) continue ;; esac
        up=0
        grep -qE '^[[:space:]]*(plugin|auth-user-pass-verify|username-as-common-name)' "$conf" 2>/dev/null && up=1
        printf '%s\t%s\t%s\n' "$mg" "$st" "$up" >> "$SRVLIST"
    done

    # 4a. invalid users that still hold OpenVPN sessions
    #     (status-version 3 files are TAB-separated: tr '\t' ','
    #     normalizes both v3 and legacy v1 files for awk)
    if [ -n "$BAD" ]; then
        echo "$BAD" | while read -r u; do
            [ -z "$u" ] && continue
            while IFS="$(printf '\t')" read -r mg st up; do
                [ -n "$mg" ] || continue
                tr '\t' ',' < "$st" 2>/dev/null | awk -F',' -v cn="$u" '$1=="CLIENT_LIST" && $2==cn {f=1} END{exit !f}' && \
                    ovpn_kill "$mg" "$u"
            done < "$SRVLIST"
        done
    fi

    # 4b. over-limit OpenVPN sessions (BACKSTOP for the
    #     prosn-limit-check PAM hook — cuts what slipped through:
    #     races, sessions created before the limit was lowered).
    #     Every CLIENT_LIST row of the user is ONE connection,
    #     counted individually (N rows from the same public IP are
    #     N sessions, NOT one).  NEWEST-WINS policy: when the count
    #     exceeds users.multiuser the OLDEST sessions (Connected
    #     Since) are cut through the management socket and the
    #     newest lim survive — a reconnecting client always keeps
    #     its new session.
    #     (status-version 3 files are TAB-separated: tr '\t' ','
    #     normalizes both v3 and legacy v1 files for awk; the epoch is
    #     field 8 in v3 files)
    $MYSQL -e "SELECT username, multiuser FROM users WHERE enable='true';" 2>/dev/null | \
    while IFS="$(printf '\t')" read -r u lim; do
        [ -z "$u" ] && continue
        case "$lim" in ''|*[!0-9]*) lim=1 ;; esac
        [ "$lim" -lt 1 ] && lim=1
        while IFS="$(printf '\t')" read -r mg st up; do
            [ -n "$mg" ] || continue
            KILLADDRS=$(tr '\t' ',' < "$st" 2>/dev/null | awk -F',' -v cn="$u" -v lim="$lim" '
                $1=="CLIENT_LIST" && $2==cn {
                    addr = $3
                    sc = ($8 ~ /^[0-9]+$/) ? $8 + 0 : 0
                    c++; rows[c] = addr; scs[c] = sc
                }
                END {
                    # one row = one live connection.  Over the limit:
                    # the OLDEST sessions (Connected Since) are cut,
                    # the newest lim survive — NEWEST-WINS, so a
                    # reconnecting client always keeps its new session
                    for (j = 1; j <= c; j++) {
                        cc = 0
                        for (k = 1; k <= c; k++)
                            if (scs[k] > scs[j] || (scs[k] == scs[j] && k < j)) cc++
                        if (c > lim && cc >= lim) print rows[j]
                    }
                }')
            [ -n "$KILLADDRS" ] || continue
            printf '%s\n' "$KILLADDRS" | while read -r addr; do
                [ -n "$addr" ] && ovpn_kill "$mg" "$addr"
            done
        done < "$SRVLIST"
    done

    # 4c. ghost sessions: OpenVPN sessions of users that no longer exist
    #     in the panel DB (deleted while connected).  Only on userpass
    #     servers — cert-auth common names are NOT panel users by design.
    while IFS="$(printf '\t')" read -r mg st up; do
        [ "$up" = "1" ] || continue
        tr '\t' ',' < "$st" 2>/dev/null | awk -F',' '$1=="CLIENT_LIST" && $2 != "" {print $2}' | sort -u | \
        while read -r gu; do
            [ -z "$gu" ] && continue
            inDB="$($MYSQL -e "SELECT 1 FROM users WHERE username = '$gu' LIMIT 1;" 2>/dev/null)"
            [ -z "$inDB" ] && ovpn_kill "$mg" "$gu"
        done
    done < "$SRVLIST"
    rm -f "$SRVLIST"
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

# ------------------------------------------------------------
# 6. OpenVPN self-heal — EVERY OpenVPN server config on this machine
#    (unified ProSn server AND servers installed outside the panel,
#    e.g. a manual setup on port 443) gets, idempotently:
#      status + status-version 3   -> sessions visible in the panel
#      management 127.0.0.1 <port> -> minute-cron enforcement works
#      push redirect-gateway       -> client traffic goes THROUGH the
#      push dhcp-option DNS           tunnel (the "myip still shows my
#                                     real IP" bug = missing NAT/push)
#      NAT for the config's REAL tunnel subnet + ip_forward
#    The client-connect limit hook is injected ONLY into the ProSn
#    unified server (PAM userpass): foreign cert-auth servers must
#    not get it or their clients would all be denied.  After the
#    first heal the greps match and nothing is restarted again.
# ------------------------------------------------------------
shopt -s nullglob
OVPN_CONFS=(/etc/openvpn/server/*.conf /etc/openvpn/*.conf)
shopt -u nullglob

if [ ${#OVPN_CONFS[@]} -gt 0 ]; then
mkdir -p /var/log/openvpn /etc/iptables 2>/dev/null
grep -q '^net\.ipv4\.ip_forward=1' /etc/sysctl.conf 2>/dev/null || echo 'net.ipv4.ip_forward=1' >> /etc/sysctl.conf
sysctl -w net.ipv4.ip_forward=1 >/dev/null 2>&1

# real-time limit hook used by the ProSn unified server.
# Re-written when the deployed copy is OLDER than v3 (old servers
# keep the connect-time DENY that blocked reconnects for a minute).
if [ ! -f /etc/openvpn/prosn/connect.sh ] || ! grep -q 'RECONNECT ALWAYS ALLOWED' /etc/openvpn/prosn/connect.sh 2>/dev/null; then
    mkdir -p /etc/openvpn/prosn 2>/dev/null
    cat > /etc/openvpn/prosn/connect.sh << 'CEOF'
#!/bin/bash
# ProSn Panel | OpenVPN client-connect hook (v3)
# v3: RECONNECT ALWAYS ALLOWED
#   A client that drops without BYE (app killed, airplane mode,
#   network switch) keeps its CLIENT_LIST row in the status log for
#   the keepalive timeout (~60 s).  Counting those rows and denying
#   the connect BLOCKED immediate reconnects for a whole minute.
#   v3 therefore NEVER enforces the limit at connect time: the
#   connection is always accepted, and the per-user limit is
#   enforced AFTER connect by killusers.sh (minute cron) which cuts
#   the extra sessions — the newest session per client IP survives,
#   so the reconnecting client keeps its connection.
#   The hook only does:
#     * sanitize the common name (client-supplied input!) and check
#       the panel user is valid
#     * first-connection activation: the subscription of a "start on
#       first connect" user starts EXACTLY at connect time
#     * lastonline update
[ -n "$common_name" ] || exit 0
CN=$(printf '%s' "$common_name" | tr -cd 'A-Za-z0-9._-')
[ -n "$CN" ] || exit 0
VALID=$(/usr/bin/mysql -N prosn -e "SELECT 1 FROM users WHERE username='$CN' AND enable='true';" 2>/dev/null | tr -dc '0-9')
if [ "$VALID" != "1" ]; then
    echo "$(date '+%F %T') DENY cn=$CN reason=no-valid-user" >> /var/log/openvpn/limit.log 2>/dev/null
    exit 1
fi
# first-connection activation (same as the prosn-online collector +
# expire.php): finishdate=2100-01-01 + days>0 -> startdate=today,
# finishdate=today+days; days=0 -> unlimited after the first connect
/usr/bin/mysql prosn -e "UPDATE users SET startdate=CURDATE(), finishdate=DATE_ADD(CURDATE(), INTERVAL days DAY) WHERE enable='true' AND startdate IS NULL AND finishdate='2100-01-01' AND days>0 AND username='$CN';" >/dev/null 2>&1
/usr/bin/mysql prosn -e "UPDATE users SET startdate=CURDATE(), finishdate=NULL WHERE enable='true' AND startdate IS NULL AND finishdate='2100-01-01' AND IFNULL(days,0)=0 AND username='$CN';" >/dev/null 2>&1
/usr/bin/mysql prosn -e "UPDATE users SET lastonline=NOW() WHERE username='$CN';" >/dev/null 2>&1
exit 0
CEOF
    chmod 755 /etc/openvpn/prosn/connect.sh
fi

OVIFACE=$(ip -4 route show default 2>/dev/null | awk '{print $5; exit}')
[ -z "$OVIFACE" ] && OVIFACE=eth0
OVDNS=$(awk '/^nameserver /{print $2; exit}' /run/systemd/resolve/resolv.conf 2>/dev/null)
[ -z "$OVDNS" ] && OVDNS=$(awk '/^nameserver /{print $2; exit}' /etc/resolv.conf 2>/dev/null)
case "$OVDNS" in 127.*|""|::1) OVDNS="8.8.8.8" ;; esac

MGMT_PORT=7506          # prosn.conf uses 7505; other configs get 7506+
for OVPN_CONF in /etc/openvpn/server/*.conf /etc/openvpn/*.conf; do
    [ -f "$OVPN_CONF" ] || continue
    NAME=$(basename "$OVPN_CONF"); NAME="${NAME%.conf}"
    IS_PROSN=0
    [ "$OVPN_CONF" = "/etc/openvpn/server/prosn.conf" ] && IS_PROSN=1
    CHANGED=0

    # status file: per-config unique path when the config has none.
    # EXISTING directives are NORMALIZED too: update interval forced to
    # 1s and status-version FORCED to 3 — a v1 status file (the default
    # on self-installed servers, "Common Name" rows instead of
    # CLIENT_LIST) or a slow update interval leaves the panel's online
    # list EMPTY even while users ARE connected.
    if ! grep -qE '^[[:space:]]*status[[:space:]]' "$OVPN_CONF" 2>/dev/null; then
        printf 'status /var/log/openvpn/status-%s.log 1\n' "$NAME" >> "$OVPN_CONF"
        CHANGED=1
    elif ! grep -qE '^[[:space:]]*status[[:space:]]+"?[^"[:space:]#]+"?[[:space:]]+1[[:space:]]*$' "$OVPN_CONF" 2>/dev/null; then
        sed -i -E \
            -e 's|^([[:space:]]*status[[:space:]]+"[^"]+")[[:space:]]+[0-9]+[[:space:]]*$|\1 1|' \
            -e 's|^([[:space:]]*status[[:space:]]+[^[:space:]#"][^[:space:]#]*)[[:space:]]+[0-9]+[[:space:]]*$|\1 1|' \
            -e 's|^([[:space:]]*status[[:space:]]+"[^"]+")[[:space:]]*$|\1 1|' \
            -e 's|^([[:space:]]*status[[:space:]]+[^[:space:]#"][^[:space:]#]*)[[:space:]]*$|\1 1|' \
            "$OVPN_CONF" 2>/dev/null
        CHANGED=1
    fi
    if grep -qE '^[[:space:]]*status-version[[:space:]]' "$OVPN_CONF" 2>/dev/null; then
        if ! grep -qE '^[[:space:]]*status-version[[:space:]]+3[[:space:]]*$' "$OVPN_CONF" 2>/dev/null; then
            sed -i -E 's|^[[:space:]]*status-version[[:space:]]+[0-9]+[[:space:]]*$|status-version 3|' "$OVPN_CONF" 2>/dev/null
            CHANGED=1
        fi
    else
        echo 'status-version 3' >> "$OVPN_CONF"
        CHANGED=1
    fi

    # management socket (panel enforcement) — unique port per config
    if ! grep -qE '^[[:space:]]*management[[:space:]]' "$OVPN_CONF" 2>/dev/null; then
        echo "management 127.0.0.1 $MGMT_PORT" >> "$OVPN_CONF"
        CHANGED=1
    fi
    MGMT_PORT=$((MGMT_PORT + 1))

    grep -qE '^[[:space:]]*script-security[[:space:]]' "$OVPN_CONF" 2>/dev/null || \
        { echo 'script-security 2' >> "$OVPN_CONF"; CHANGED=1; }

    # tunnel routing: client traffic must go through the VPN
    grep -q 'redirect-gateway' "$OVPN_CONF" 2>/dev/null || \
        { printf 'push "redirect-gateway def1 bypass-dhcp"\npush "block-ipv6"\n' >> "$OVPN_CONF"; CHANGED=1; }
    if ! grep -q 'dhcp-option DNS' "$OVPN_CONF" 2>/dev/null; then
        printf 'push "dhcp-option DNS %s"\n' "$OVDNS" >> "$OVPN_CONF"
        CHANGED=1
    fi

    # limit hook ONLY on the ProSn unified server (PAM userpass auth)
    if [ "$IS_PROSN" = "1" ] && [ -f /etc/openvpn/prosn/connect.sh ]; then
        grep -qE '^[[:space:]]*client-connect[[:space:]]' "$OVPN_CONF" 2>/dev/null || \
            { echo 'client-connect /etc/openvpn/prosn/connect.sh' >> "$OVPN_CONF"; CHANGED=1; }
        if [ -f /etc/openvpn/prosn/disconnect.sh ] && ! grep -qE '^[[:space:]]*client-disconnect[[:space:]]' "$OVPN_CONF" 2>/dev/null; then
            echo 'client-disconnect /etc/openvpn/prosn/disconnect.sh' >> "$OVPN_CONF"
            CHANGED=1
        fi
    fi

    # NAT for the ACTUAL tunnel subnet of this config (not just 10.8.0.0/24)
    SUBNET=$(awk 'function mask2cidr(m){split(m,o,".");n=0;for(i=1;i<=4;i++){v=o[i]+0;while(v){n+=v%2;v=int(v/2)}}return n} $1=="server"&&NF>=3{print $2"/"mask2cidr($3);exit}' "$OVPN_CONF" 2>/dev/null)
    case "$SUBNET" in */*) : ;; *) SUBNET="10.8.0.0/24" ;; esac
    iptables -t nat -C POSTROUTING -s "$SUBNET" -o "$OVIFACE" -j MASQUERADE 2>/dev/null || \
        { iptables -t nat -A POSTROUTING -s "$SUBNET" -o "$OVIFACE" -j MASQUERADE; CHANGED=1; }
    iptables -C FORWARD -s "$SUBNET" -j ACCEPT 2>/dev/null || \
        { iptables -I FORWARD 1 -s "$SUBNET" -j ACCEPT; CHANGED=1; }
    iptables -C FORWARD -d "$SUBNET" -j ACCEPT 2>/dev/null || \
        { iptables -I FORWARD 1 -d "$SUBNET" -j ACCEPT; CHANGED=1; }

    # restart the owning service when something was appended
    if [ "$CHANGED" = "1" ]; then
        case "$OVPN_CONF" in
            /etc/openvpn/server/*) SVC="openvpn-server@${NAME}" ;;
            *)                     SVC="openvpn@${NAME}" ;;
        esac
        systemctl is-active --quiet "$SVC" 2>/dev/null && systemctl restart "$SVC" >/dev/null 2>&1
    fi
done
iptables-save > /etc/iptables/rules.v4 2>/dev/null
fi

exit 0
