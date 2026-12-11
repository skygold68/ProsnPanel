# ProSn Panel | پنل مدیریت ProSn

A complete SSH user management panel for Ubuntu — Persian RTL web UI, traffic monitoring per user, cron automation and an **API wire-compatible with the reference family panel** (`POST /apiV1/api.php`).

پنل کامل مدیریت کاربران SSH برای اوبونتو با رابط فارسی، مانیتورینگ ترافیک هر کاربر، اتوماسیون کرون و **API کاملاً سازگار با پنل مرجع**.

- Panel: `http://SERVER_IP/p`
- API: `POST http://SERVER_IP/apiV1/api.php`
- User panel: `http://SERVER_IP/user/`
- CLI menu: `prosn` (terminal)

---

## ✨ Features | امکانات

**Admin dashboard | داشبورد مدیر**
- آمار کاربران: کل / آنلاین / فعال / غیرفعال
- وضعیت سرور: RAM, CPU, HDD, ترافیک سرور و کل مصرف کاربران
- لیست کامل کاربران با ترافیک مصرفی (نوار پیشرفت) و تعداد اتصال آنلاین از سقف multiuser
- **رنگ وضعیت کاربران:** کاربران دارای اعتبار سبز و کاربران منقضی قرمز (کل ردیف + نام + بج وضعیت)
- **ستون «زمان باقی‌مانده»** به‌جای تاریخ شروع/پایان — فقط روز و ساعت باقی‌مانده؛ برای کاربر منقضی با علامت منفی و رنگ قرمز نمایش داده می‌شود
- افزودن کاربر تکی و **ساخت گروهی** (تعداد + پیشوند + حالت رمز عبور)
- تمدید اشتراک (۱/۲/۳/۶/۱۲ ماه)، تعلیق/رفع تعلیق، بازنشانی ترافیک، حذف، **QR اتصال**
- **دکمه «کانفیگ OpenVPN»** — دانلود کانفیگ واحد برای همه کاربران
- جستجو و فیلتر وضعیت کاربران

**Settings | تنظیمات**
- تغییر نام کاربری/رمز مدیر
- تغییر پورت SSH (با ری‌استارت سرویس)، پورت UDP، پورت DropBear، پورت TUIC
- **پورت OpenVPN + DNS کانفیگ OpenVPN** (خالی = DNS خود سرور) — بعد از ذخیره، سرور OpenVPN و کانفیگ کلاینت به‌صورت خودکار به‌روزرسانی می‌شوند
- مدیریت **توکن API** (ساخت با IP مجاز + توضیحات، تمدید، حذف)
- پشتیبان‌گیری: لیست بکاپ‌ها، ساخت، دانلود، بازگردانی، حذف
- **بازگردانی با آپلود فایل** — بکاپ پنل‌های هم‌خانواده (مثل نسخه دیگر) به‌صورت خودکار تشخیص و به ساختار ProSn تبدیل می‌شود (کاربران، ترافیک مصرفی، توکن‌ها و تنظیمات) و حساب سیستمی کاربران دوباره ساخته می‌شود
- حذف همه کاربران / وارد کردن کاربران سیستم به پنل
- ربات تلگرام (توکن + Admin ID + متن پیام‌های تمدید/ترافیک/انقضا + تست اتصال + پیام گروهی)
- هدیه روزانه (روز + ترافیک به همه کاربران)
- حذف خودکار کاربران منقضی بعد از N روز
- پیام اتصال (Banner هنگام SSH)
- پشتیبان‌گیری خودکار (هر ۶/۱۲/۲۴ ساعت)

**Automation | اتوماسیون (cron)**
- `expire.php` هر دقیقه — فعال‌سازی اشتراک از اولین اتصال، منقضی‌سازی، حذف خودکار، پیام تلگرام
- `posttraffic.php` هر دقیقه — نمونه‌برداری ترافیک با nethogs (۱۰ ثانیه × ۶) و ذخیره مصرف هر کاربر + ترافیک سشن‌های OpenVPN از هوک client-disconnect
- `killusers.sh` هر دقیقه — قفل و قطع کاربران غیرفعال/منقضی/اتمام ترافیک + **اعمال واقعی محدودیت اتصال همزمان (multiuser):** سشن‌های بالای سقف هر کاربر قطع می‌شوند (سشن‌های قدیمی می‌مانند) + قطع سشن OpenVPN کاربران غیرمعتبر روی همه سرورهای OpenVPN + خودترمیمی OpenVPN + حذف حساب‌های یتیم
- `autobackup.php` هر ساعت — پشتیبان بر اساس تنظیم

**Security | امنیت کاربران تونل**
- هر کاربر پنل در گروه `jailed` قرار می‌گیرد و در sshd قانون `Match group jailed → ForceCommand /bin/false` دارد؛ تونل SSH (مثل npvtunnel) کاملاً کار می‌کند ولی اجرای هر دستوری روی سرور برای کاربر غیرممکن است
- حساب کاربران بدون دایرکتوری خانگی ساخته می‌شود (`useradd -M`)
- حذف کاربر ابتدا همه سشن‌های او را می‌کشد و سپس `userdel -f -r` با چند بار تلاش انجام می‌دهد؛ کرون دقیقه‌ای هم حساب‌های یتیم را پاکسازی می‌کند — کاربر حذف‌شده دیگر نمی‌تواند وصل بماند
- `config.php` (اعتبارنامه دیتابیس) با دسترسی 640 از دسترس سایر کاربران سیستم خارج است

**OpenVPN | کانفیگ واحد**
- همه کاربران با **یک فایل کانفیگ مشترک** وصل می‌شوند (`/p/ovpn.php` یا دکمه داشبورد) — ورود با نام کاربری/رمز خود پنل (PAM)
- **DNS سرور** داخل کانفیگ قرار می‌گیرد و همچنین از سمت سرور به کلاینت‌ها push می‌شود
- نصب از کنسول: گزینه **13) Install OpenVPN (unified config)**، حذف: گزینه **25**
- **محدودیت اتصال همزمان در OpenVPN هم واقعاً اعمال می‌شود:** هوک client-connect در لحظه اتصال و کرون دقیقه‌ای (management socket) سشن‌های بالای سقف را رد/قطع می‌کنند — روی همه سرورهای OpenVPN دارای management socket
- احراز هویت فقط برای کاربران گروه `jailed` (کاربران مدیریت‌شده پنل) — root و حساب‌های سیستمی اجازه ورود ندارند
- **عبور ترافیک از تونل (رفع مشکل myip):** `redirect-gateway` + DNS به کلاینت push می‌شود و سرور `ip_forward` + NAT/MASQUERADE را برای **شبکه واقعی هر کانفیگ** خودکار و ماندگار برقرار می‌کند — ترافیک کلاینت واقعاً از تونل می‌گذرد
- **کاربر OpenVPN در پنل آنلاین دیده می‌شود:** پنل فایل status همه سرورهای OpenVPN (کانفیگ یکپارچه + هر سرور جداگانه‌ای که خودتان نصب کرده باشید، مثلا پورت 443) را خودکار پیدا و سشن‌های زنده را نمایش می‌دهد
- **حساب ترافیک OpenVPN:** هوک client-disconnect بایت‌های هر سشن را ثبت و کرون دقیقه‌ای مصرف واقعی را به کاربر اضافه می‌کند

---

## 🚀 Install | نصب

```bash
bash <(curl -Ls https://raw.githubusercontent.com/skygold68/ProsnPanel/main/install.sh --ipv4)
```

Requirements | پیش‌نیاز: Ubuntu 20.04 / 22.04 / 24.04 — اجرا با root.
During install enter admin username/password (default `admin` / `123456`). Do **not** use `root` as panel username.

اگر پورت OpenVPN را از قبل در تنظیمات ذخیره کرده باشید و سرور OpenVPN دیگری وجود نداشته باشد، نصب‌کننده خودش OpenVPN یکپارچه را نصب می‌کند.

Installed stack: Apache2 + PHP 8.1 (or distro PHP) + MariaDB + nethogs + vnstat + qrencode.

---

## 🔌 API — compatible with the reference panel

**Endpoint:** `POST /apiV1/api.php` — token in body (form-urlencoded or JSON) or query string (`?token=...`).

- Create the token first in **Settings → توکن API** (optionally whitelist an IP + description).
- Traffic values are in **MB** (20000 = 20 GB).
- First-connection users: `finishdate="2100-01-01"` + `days` — subscription starts and expires `days` after the user's **first login**.
- `multiuser` = number of simultaneous connections.
- Success (legacy methods): `{"data": ..., "response_code": 200, "response_desc": "..."}`
- Success (newer methods): `{"status": 200, "data": ..., "message": "..."}`

| Method | Description | Parameters |
|---|---|---|
| `adduser` | Create user | `username*`, `password*`, `email`, `mobile`, `multiuser`, `finishdate`, `traffic` (MB), `days`, `referral`, `telegramid` |
| `edituser` | Edit user | `username*` + any adduser field (`password`, `traffic`, `finishdate`, ...) |
| `deleteuser` | Delete user (system account too) | `username*` |
| `suspenduser` | Suspend + lock + kill sessions | `username*` |
| `unsuspenduser` | Unsuspend | `username*` |
| `userinfo` | Full user info + ssh link | `username*` |
| `getusertraffic` | Used traffic (MB) | `username*` |
| `alluser` | List all users | — |
| `changepassword` | Change user password | `username*`, `password*` |
| `online` | Online users (username, ip, pid) | — |
| `newbackup` ⚡ | Create DB backup | — |
| `serverinfo` ⚡ | memory / cpu / disk % | — |
| `resettraffic` ⚡ | Reset traffic counters | `username*` |

### Examples | مثال‌ها

```bash
TOKEN=xxxx     # from Settings > API Token
BASE=http://SERVER_IP/apiV1/api.php

# add user (20 GB, 30 days)
curl -s -X POST "$BASE" -d "token=$TOKEN&method=adduser&username=newuser&password=pass123&traffic=20000&days=30&multiuser=2"
# {"data":"true","response_code":200,"response_desc":"User Created Success"}

# add first-connection user
curl -s -X POST "$BASE" -H 'Content-Type: application/json' \
  -d '{"token":"'$TOKEN'","method":"adduser","username":"user2","password":"pass2","finishdate":"2100-01-01","days":30}'

# edit user
curl -s -X POST "$BASE" -d "token=$TOKEN&method=edituser&username=newuser&traffic=50000"

# delete / suspend / unsuspend
curl -s -X POST "$BASE" -d "token=$TOKEN&method=deleteuser&username=newuser"
curl -s -X POST "$BASE" -d "token=$TOKEN&method=suspenduser&username=newuser"
curl -s -X POST "$BASE" -d "token=$TOKEN&method=unsuspenduser&username=newuser"

# user info (traffic in MB, includes sshlink)
curl -s -X POST "$BASE" -d "token=$TOKEN&method=userinfo&username=newuser"

# user traffic / all users / online users
curl -s -X POST "$BASE" -d "token=$TOKEN&method=getusertraffic&username=newuser"
curl -s -X POST "$BASE?token=$TOKEN" -d "method=alluser"
curl -s -X POST "$BASE?token=$TOKEN" -d "method=online"

# change user password
curl -s -X POST "$BASE" -d "token=$TOKEN&method=changepassword&username=newuser&password=NewPass1"

# extras
curl -s -X POST "$BASE?token=$TOKEN" -d "method=serverinfo"
curl -s -X POST "$BASE?token=$TOKEN" -d "method=newbackup"
curl -s -X POST "$BASE?token=$TOKEN" -d "method=resettraffic&username=newuser"
```

Error responses (wire-compatible with the reference panel — per the actual code):
- Unknown/disabled token or IP not allowed ⇒ `{"data":"Token is empty","response_code":200,"response_desc":"Token is empty"}`
- Invalid `adduser` params ⇒ `{"data":null,"response_code":300,"response_desc":"user empty"}` (or `user exists` / `invalid username` / `system create failed`)
- Unknown method ⇒ empty body

Notes:
- Username: starts with a letter **or digit** (max 32 chars; all-digit names are rejected).
- The token description is enforced as an allowed-Host suffix **only when it is a real domain** (e.g. `example.com`); any other text is just a label and never rejects a request.
- Troubleshooting: append `&debug=1` to get the exact rejection reason in `response_desc`, or check the log: `tail -n 20 /var/www/html/p/log/api.log`

---

## 🖥️ CLI | ترمینال

```bash
prosn          # interactive menu: list/add/delete users, online, renew, reset traffic, info
listen         # listening ports (like original panel)
```

---

## 📋 Database | دیتابیس

MySQL/MariaDB database `prosn` — tables: `users`, `setting`, `tokens`. The panel admin credentials are also the MySQL user for the DB (same pattern as the original panel).

`users.traffic` limit and `upload`/`download` usage are stored in **MB**.

---

## 📄 License

MIT
