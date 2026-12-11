#!/bin/bash
# ============================================================
#  ProSn Panel Installer  |  نصب‌کننده پنل مدیریت ProSn
#  Compatible install flow with the family panels
#  Usage:  bash <(curl -Ls https://raw.githubusercontent.com/skygold68/ProsnPanel/main/install.sh --ipv4)
#  Tested on: Ubuntu 20.04 / 22.04 / 24.04
# ============================================================

REPO="skygold68/ProsnPanel"
BRANCH="main"
DBNAME="prosn"

red='\033[0;31m'; green='\033[0;32m'; yellow='\033[0;33m'; plain='\033[0m'

info() { echo -e "${green}$1${plain}"; }
warn() { echo -e "${yellow}$1${plain}"; }
err()  { echo -e "${red}$1${plain}"; }

export DEBIAN_FRONTEND=noninteractive

# ---------- root check ----------
if [ "$EUID" -ne 0 ]; then
    err "Sorry, you need to run this as root"
    exit 1
fi

if ! command -v apt-get >/dev/null; then
    err "Only Ubuntu/Debian Supported"
    exit 1
fi

# ---------- read existing admin creds (upgrade-safe, like original) ----------
olduser=$(mysql -N -e "use ${DBNAME}; select adminuser from setting where id='1';" 2>/dev/null)
oldpass=$(mysql -N -e "use ${DBNAME}; select adminpassword from setting where id='1';" 2>/dev/null)

echo ""
echo "=========================================="
echo "   ProSn Panel Installation | نصب پنل ProSn"
echo "=========================================="
echo ""

if [ -n "$olduser" ]; then
    adminusername="$olduser"
    adminpassword="$oldpass"
    warn "Existing installation detected - admin credentials preserved."
else
    adminusername="admin"
    echo -e "\nPlease input Panel admin user."
    printf "Default user name is \e[33m%s\e[0m, let it blank to use this user name: " "${adminusername}"
    read -r usernametmp
    [ -n "${usernametmp}" ] && adminusername="${usernametmp}"

    adminpassword="123456"
    echo -e "\nPlease input Panel admin password."
    printf "Default password is \e[33m%s\e[0m, let it blank to use this password : " "${adminpassword}"
    read -r passwordtmp
    [ -n "${passwordtmp}" ] && adminpassword="${passwordtmp}"

    if [ "${adminusername}" = "root" ]; then
        err "Do not use 'root' as panel username!"
        exit 1
    fi
    if ! printf '%s' "${adminusername}" | grep -qE '^[a-zA-Z][a-zA-Z0-9._-]{0,31}$'; then
        err "Admin username must start with a letter and contain only letters, digits, . _ - (max 32 chars)"
        exit 1
    fi
fi

# ---------- current ssh port ----------
sed -i 's/#Port 22/Port 22/' /etc/ssh/sshd_config 2>/dev/null
po=$(grep "^Port" /etc/ssh/sshd_config | head -n1)
sshport=$(echo "$po" | sed 's/Port //g' | tr -dc '0-9')
[ -z "$sshport" ] && sshport=22

# ---------- packages ----------
info "[1/9] Updating packages..."
apt-get update -y -qq

info "[2/9] Installing Apache / MariaDB / PHP / tools..."
apt-get install -y -qq apache2 mariadb-server curl wget unzip zip net-tools lsof \
    nethogs vnstat qrencode jq cron iptables-persistent >/dev/null 2>&1

# PHP: try 8.1 (like original), fallback to distro PHP
phpver="php8.1"
if ! apt-get install -y -qq php8.1 libapache2-mod-php8.1 php8.1-mysql php8.1-curl php8.1-xml php8.1-mbstring php8.1-zip php8.1-sqlite3 php8.1-cgi >/dev/null 2>&1; then
    add-apt-repository -y ppa:ondrej/php >/dev/null 2>&1
    apt-get update -y -qq
    if ! apt-get install -y -qq php8.1 libapache2-mod-php8.1 php8.1-mysql php8.1-curl php8.1-xml php8.1-mbstring php8.1-zip php8.1-sqlite3 php8.1-cgi >/dev/null 2>&1; then
        phpver="php"
        apt-get install -y -qq php libapache2-mod-php php-mysql php-curl php-xml php-mbstring php-zip php-sqlite3 php-cgi >/dev/null 2>&1
    fi
fi
a2enmod php8.1 >/dev/null 2>&1
a2enmod php >/dev/null 2>&1
phpbin=$(command -v php)
[ -z "$phpbin" ] && { err "PHP installation failed"; exit 1; }
info "PHP installed: $($phpbin -v | head -n1 | awk '{print $1, $2}')"

# ---------- download source ----------
info "[3/9] Downloading panel source from github.com/${REPO} ..."
rm -rf /tmp/prosn-src /tmp/prosn.zip
wget -q -4 -O /tmp/prosn.zip "https://github.com/${REPO}/archive/refs/heads/${BRANCH}.zip"
if [ ! -s /tmp/prosn.zip ]; then
    err "Download failed - check repository name/branch"
    exit 1
fi
unzip -q -o /tmp/prosn.zip -d /tmp/prosn-src
SRC=$(find /tmp/prosn-src -maxdepth 1 -type d | tail -n1)
[ -z "$SRC" ] && { err "Unzip failed"; exit 1; }

# ---------- deploy files ----------
info "[4/9] Deploying files..."
rm -rf /var/www/html/p /var/www/html/user /var/www/html/apiV1
mkdir -p /var/www/html/p/backup /var/www/html/p/log /var/www/html/apiV1
cp -r "${SRC}/panel/." /var/www/html/p/
cp -r "${SRC}/user/."  /var/www/html/user/
cp "${SRC}/api/api.php" /var/www/html/apiV1/api.php
cp "${SRC}/bin/prosn"   /usr/local/bin/prosn
cp "${SRC}/bin/prosncheck" /usr/local/bin/prosncheck
cp "${SRC}/bin/prosn-ovpn" /usr/local/bin/prosn-ovpn
cp "${SRC}/bin/prosn-online" /usr/local/bin/prosn-online
cp "${SRC}/bin/prosn-limit-check" /usr/local/bin/prosn-limit-check
chmod a+rx /usr/local/bin/prosn /usr/local/bin/prosncheck /usr/local/bin/prosn-ovpn /usr/local/bin/prosn-online /usr/local/bin/prosn-limit-check /var/www/html/p/prosn-traffic.sh /var/www/html/p/killusers.sh

# panel version file (read by prosn / prosncheck)
cp "${SRC}/version.txt" /var/www/html/p/versionp.txt 2>/dev/null || echo "2.0.1" > /var/www/html/p/versionp.txt
chown www-data:www-data /var/www/html/p/versionp.txt

cat > /usr/local/bin/listen << 'EOF'
sudo lsof -i -P -n | grep -E '(LISTEN|UDP.*:)'
EOF
chmod a+rx /usr/local/bin/listen

# default page -> panel
cat > /var/www/html/index.html << 'EOF'
<meta http-equiv="refresh" content="0;url=/p/" />
EOF

# ---------- config.php placeholders (escape sed specials first) ----------
info "[5/9] Writing configuration..."
safe_sed() {
    printf '%s' "$1" | sed -e 's/[\\/&]/\\&/g'
}
sed -i "s/__MYSQLUSER__/$(safe_sed "${adminusername}")/g" /var/www/html/p/config.php
sed -i "s/__MYSQLPASS__/$(safe_sed "${adminpassword}")/g" /var/www/html/p/config.php
sed -i "s/__SSHPORT__/${sshport}/g"                 /var/www/html/p/config.php

# ---------- database ----------
info "[6/9] Creating database..."
systemctl enable mariadb >/dev/null 2>&1
systemctl restart mariadb
mysql -e "CREATE DATABASE IF NOT EXISTS ${DBNAME} DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql -e "DROP USER IF EXISTS '${adminusername}'@'localhost';"
mysql -e "CREATE USER '${adminusername}'@'localhost' IDENTIFIED BY '${adminpassword}';"
mysql -e "GRANT ALL PRIVILEGES ON ${DBNAME}.* TO '${adminusername}'@'localhost';"
mysql -e "FLUSH PRIVILEGES;"
mysql "${DBNAME}" < "${SRC}/schema.sql"
mysql -e "use ${DBNAME}; UPDATE setting SET adminuser='${adminusername}', adminpassword='${adminpassword}' WHERE id=1;"
info "Database created."

# ---------- permissions ----------
info "[7/9] Granting permissions..."
cat > /etc/sudoers.d/prosn << 'EOF'
# ProSn Panel - allowed commands for web server user
www-data ALL=(ALL:ALL) NOPASSWD:/usr/sbin/useradd
www-data ALL=(ALL:ALL) NOPASSWD:/usr/sbin/adduser
www-data ALL=(ALL:ALL) NOPASSWD:/usr/sbin/userdel
www-data ALL=(ALL:ALL) NOPASSWD:/usr/sbin/chpasswd
www-data ALL=(ALL:ALL) NOPASSWD:/usr/bin/passwd
www-data ALL=(ALL:ALL) NOPASSWD:/usr/bin/pkill
www-data ALL=(ALL:ALL) NOPASSWD:/usr/bin/kill
www-data ALL=(ALL:ALL) NOPASSWD:/usr/bin/killall
www-data ALL=(ALL:ALL) NOPASSWD:/usr/bin/pgrep
www-data ALL=(ALL:ALL) NOPASSWD:/usr/bin/who
www-data ALL=(ALL:ALL) NOPASSWD:/usr/bin/cat
www-data ALL=(ALL:ALL) NOPASSWD:/usr/bin/sed
www-data ALL=(ALL:ALL) NOPASSWD:/usr/bin/lsof
www-data ALL=(ALL:ALL) NOPASSWD:/usr/sbin/lsof
www-data ALL=(ALL:ALL) NOPASSWD:/usr/bin/netstat
www-data ALL=(ALL:ALL) NOPASSWD:/usr/bin/vnstat
www-data ALL=(ALL:ALL) NOPASSWD:/usr/bin/nethogs
www-data ALL=(ALL:ALL) NOPASSWD:/usr/sbin/nethogs
www-data ALL=(ALL:ALL) NOPASSWD:/usr/local/sbin/nethogs
www-data ALL=(ALL:ALL) NOPASSWD:/usr/bin/mysqldump
www-data ALL=(ALL:ALL) NOPASSWD:/usr/bin/qrencode
www-data ALL=(ALL:ALL) NOPASSWD:/usr/local/bin/prosn-useradd
www-data ALL=(ALL:ALL) NOPASSWD:/usr/local/bin/prosn-userdel
www-data ALL=(ALL:ALL) NOPASSWD:/usr/local/bin/prosn-ovpn
www-data ALL=(ALL:ALL) NOPASSWD:/usr/local/bin/prosn-online
www-data ALL=(ALL:ALL) NOPASSWD:/bin/systemctl restart sshd
www-data ALL=(ALL:ALL) NOPASSWD:/bin/systemctl restart apache2
EOF
chmod 440 /etc/sudoers.d/prosn
visudo -c >/dev/null 2>&1 || { err "Sudoers syntax error!"; rm -f /etc/sudoers.d/prosn; exit 1; }

chown -R www-data:www-data /var/www/html/p /var/www/html/user /var/www/html/apiV1
chmod -R 775 /var/www/html/p/backup /var/www/html/p/log
touch /var/www/html/p/banner.txt
chown www-data:www-data /var/www/html/p/banner.txt

# unified online-status directory: the ROOT collector
# (/usr/local/bin/prosn-online) writes online.json here every
# minute; the panel (www-data) only reads it
mkdir -p /var/lib/prosn
chown root:www-data /var/lib/prosn
chmod 750 /var/lib/prosn

# per-user limit state (grants of allowed-but-not-yet-materialized
# connections + deny-log timestamps) — root-only, used by the PAM
# hook /usr/local/bin/prosn-limit-check
mkdir -p /var/lib/prosn/limits
chown root:root /var/lib/prosn/limits
chmod 700 /var/lib/prosn/limits

# DB credentials must not be readable by other system users (tunnel users)
chmod 640 /var/www/html/p/config.php

# ---------- tunnel-only account helpers (root) ----------
cat > /usr/local/bin/prosn-useradd << 'EOF'
#!/bin/bash
# ProSn Panel | create a tunnel-only system account (called via sudo by the panel)
u="$1"; p="$2"
if [ -z "$u" ] || [ -z "$p" ]; then exit 1; fi
G=""
getent group jailed >/dev/null 2>&1 && G="-G jailed"
/usr/sbin/useradd -M -s /bin/sh $G "$u" >/dev/null 2>&1
id -u "$u" >/dev/null 2>&1 || exit 2
printf '%s:%s' "$u" "$p" | /usr/sbin/chpasswd >/dev/null 2>&1
exit 0
EOF
cat > /usr/local/bin/prosn-userdel << 'EOF'
#!/bin/bash
# ProSn Panel | remove a system account (called via sudo by the panel)
# kills every session FIRST - userdel fails on accounts with live
# SSH-tunnel processes ("currently used by process N")
u="$1"
if [ -z "$u" ]; then exit 1; fi
rm -f "/var/lib/prosn/limits/$u" "/var/lib/prosn/limits/.lock.$u" "/var/lib/prosn/limits/.deny.$u" 2>/dev/null
pkill -KILL -u "$u" >/dev/null 2>&1
sleep 1
/usr/sbin/userdel -f -r "$u" >/dev/null 2>&1
for i in 1 2 3 4 5; do
    id -u "$u" >/dev/null 2>&1 || exit 0
    pkill -KILL -u "$u" >/dev/null 2>&1
    sleep 1
    /usr/sbin/userdel -f -r "$u" >/dev/null 2>&1
done
id -u "$u" >/dev/null 2>&1 && exit 3
exit 0
EOF
chmod 755 /usr/local/bin/prosn-useradd /usr/local/bin/prosn-userdel

# memory limit like original
phpdir=$(php -i 2>/dev/null | grep -oP '/etc/php/\d+\.\d+/apache2/php\.ini' | head -n1)
if [ -n "$phpdir" ] && [ -f "$phpdir" ]; then
    sed -i 's/^memory_limit = .*/memory_limit = 512M/' "$phpdir"
    sed -i 's/^session.gc_maxlifetime = .*/session.gc_maxlifetime = 86400/' "$phpdir"
fi

# ---------- sshd banner + tunnel-only jail ----------
info "[8/9] Configuring SSH..."
if ! grep -q "^Banner /var/www/html/p/banner.txt" /etc/ssh/sshd_config; then
    echo "Banner /var/www/html/p/banner.txt" >> /etc/ssh/sshd_config
fi

# tunnel users (npvtunnel etc.) must not get a shell on the server:
# members of the "jailed" group get ForceCommand /bin/false - SSH port
# forwarding/tunneling keeps working, command execution is impossible
getent group jailed >/dev/null 2>&1 || groupadd jailed
if ! grep -q "^Match group jailed" /etc/ssh/sshd_config; then
    printf "\n# ProSn Panel: tunnel-only accounts\nMatch group jailed\n    ForceCommand /bin/false\n" >> /etc/ssh/sshd_config
fi

# migrate existing panel users into the jailed group (upgrade-safe)
mysql -N -e "use ${DBNAME}; select username from users;" 2>/dev/null | while read -r mu; do
    [ -z "$mu" ] && continue
    id -u "$mu" >/dev/null 2>&1 && gpasswd -a "$mu" jailed >/dev/null 2>&1
done

# ---------- shared per-user connection limit (SSH + OpenVPN) ----------
# The prosn-limit-check PAM hook denies authentication when the
# user's multiuser limit («اتصال همزمان») is already reached by his
# LIVE sessions on ANY service (SSH / DropBear / OpenVPN combined).
# The line is appended to the END of the auth stack — it runs AFTER
# the password check, so only correct passwords reach the limit
# check.  OpenVPN gets the same line via 'prosn-ovpn install/sync'
# (/etc/pam.d/prosnvpn).  killusers.sh self-heals these lines too.
LIMIT_HOOK=/usr/local/bin/prosn-limit-check
if [ -x "$LIMIT_HOOK" ]; then
    for PAMFILE in /etc/pam.d/sshd /etc/pam.d/dropbear; do
        [ -f "$PAMFILE" ] || continue
        if ! grep -q 'prosn-limit-check' "$PAMFILE" 2>/dev/null; then
            printf '\n# ProSn Panel: shared per-user connection limit (SSH + OpenVPN)\nauth required pam_exec.so quiet %s\n' "$LIMIT_HOOK" >> "$PAMFILE"
        fi
    done
fi

sshd -t >/dev/null 2>&1 && systemctl restart sshd 2>/dev/null || systemctl restart ssh 2>/dev/null

# ---------- cron ----------
info "[9/9] Setting cronjobs..."
(crontab -l 2>/dev/null | grep -v '/p/expire.php' | grep -v '/p/posttraffic.php' | grep -v '/p/killusers.sh' | grep -v '/p/autobackup.php' | grep -v 'prosn-online' ;
cat << 'CRONEOF'
* * * * * php /var/www/html/p/expire.php >/dev/null 2>&1
* * * * * php /var/www/html/p/posttraffic.php >/dev/null 2>&1
* * * * * bash /var/www/html/p/killusers.sh >/dev/null 2>&1
* * * * * /usr/local/bin/prosn-online >/dev/null 2>&1
0 * * * * php /var/www/html/p/autobackup.php >/dev/null 2>&1
CRONEOF
) | crontab -

# unified online collector at a 10-SECOND cadence: the dashboard
# shows connect / disconnect live (<= 10 s) and a disconnected user
# disappears from the online list fast enough to never block a
# reconnect.  systemd loop service is the primary runner; the minute
# cron line above stays as a fallback (atomic writes, double runs
# are harmless).
if command -v systemctl >/dev/null 2>&1 && [ -d /run/systemd/system ]; then
    cat > /etc/systemd/system/prosn-online.service << 'UNITEOF'
[Unit]
Description=ProSn unified online-status collector (10 s loop)
After=network.target mariadb.service mysql.service

[Service]
Type=simple
ExecStart=/usr/local/bin/prosn-online --loop
Restart=always
RestartSec=5
Nice=5

[Install]
WantedBy=multi-user.target
UNITEOF
    systemctl daemon-reload >/dev/null 2>&1
    systemctl restart prosn-online.service >/dev/null 2>&1
    systemctl enable prosn-online.service >/dev/null 2>&1
fi

# first online-file generation (so the panel shows online users
# immediately, without waiting for the first run)
/usr/local/bin/prosn-online >/dev/null 2>&1

timedatectl set-timezone Asia/Tehran 2>/dev/null
a2enmod rewrite >/dev/null 2>&1
phpver_mod=$($phpbin -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')
a2enmod "php${phpver_mod}" >/dev/null 2>&1 || a2enmod php >/dev/null 2>&1 || true
systemctl restart apache2

# ---------- OpenVPN (unified server) ----------
# Fresh installs: openvpnport = 0 -> nothing happens (install later via
# the prosn menu, option 13).  Reinstalls keep the unified server alive:
# /var/www/html/p is wiped on every install, so the unified client.ovpn
# is rebuilt with 'prosn-ovpn sync'.  A foreign OpenVPN (self-installed,
# e.g. on port 443) is never touched — the panel self-heal (killusers.sh,
# minute cron) attaches to it: status log, management socket, NAT,
# redirect-gateway push.  When the admin saved a port in Settings and
# that UDP port is FREE, the unified server is installed next to it; if
# the port is already owned by another service, the install is skipped.
mkdir -p /var/log/openvpn 2>/dev/null
if [ -x /usr/local/bin/prosn-ovpn ]; then
    ovp_port=$(mysql -N -e "use ${DBNAME}; select openvpnport from setting where id='1';" 2>/dev/null | tr -dc '0-9')
    if [ -f /etc/openvpn/server/prosn.conf ]; then
        info "[extra] Re-syncing unified OpenVPN (client.ovpn + NAT + hooks)..."
        /usr/local/bin/prosn-ovpn sync >/dev/null 2>&1 \
            || warn "OpenVPN re-sync failed - run: prosn-ovpn sync"
    elif [ -n "$ovp_port" ] && [ "$ovp_port" != "0" ]; then
        if command -v ss >/dev/null 2>&1 && ss -uln 2>/dev/null | awk '{print $4}' | grep -qE ":${ovp_port}$"; then
            warn "UDP port ${ovp_port} is owned by another service - unified install skipped;"
            warn "the existing OpenVPN will be attached by the panel self-heal (status + NAT + limits)"
        else
            info "[extra] Installing unified OpenVPN (port ${ovp_port})..."
            /usr/local/bin/prosn-ovpn install "$ovp_port" "" || warn "OpenVPN auto-install failed - run 'prosn' menu option 13"
        fi
    fi
fi

# first backup
nowdate=$(date +"%Y-%m-%d-%H-%M-%S")
mysqldump -u root "${DBNAME}" > "/var/www/html/p/backup/${nowdate}-install.sql" 2>/dev/null
chown www-data:www-data "/var/www/html/p/backup/${nowdate}-install.sql"

rm -rf /tmp/prosn-src /tmp/prosn.zip

ipv4=$(curl -4 -s --max-time 5 ipv4.icanhazip.com)
echo ""
info "============================================"
info "  ProSn Panel Installed Successfully! :)"
info "============================================"
echo ""
printf "Panel Link    : http://%s/p\n" "$ipv4"
printf "API Endpoint  : http://%s/apiV1/api.php\n" "$ipv4"
printf "User Panel    : http://%s/user/\n" "$ipv4"
printf "UserName      : \e[31m%s\e[0m\n" "${adminusername}"
printf "Password      : \e[31m%s\e[0m\n" "${adminpassword}"
printf "SSH Port      : \e[31m%s\e[0m\n" "$sshport"
echo ""
echo -e "Now you can use the ${green}prosn${plain}, ${green}prosncheck${plain} and ${green}listen${plain} commands in terminal."
echo -e "API: create a token in Settings > توکن API, then POST methods to /apiV1/api.php (debug: add &debug=1, log: /var/www/html/p/log/api.log)"
echo ""
