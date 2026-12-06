# ProSn Panel | پنل مدیریت ProSn

A complete SSH user management panel for Ubuntu — Persian RTL web UI, traffic monitoring per user, cron automation and a **wire-compatible clone of the family-panel API** (`POST /apiV1/api.php`).

پنل کامل مدیریت کاربران SSH برای اوبونتو با رابط فارسی، مانیتورینگ ترافیک هر کاربر، اتوماسیون کرون و **API کاملاً سازگار با نسخه‌های خانواده**.

- Panel: `http://SERVER_IP/p`
- API: `POST http://SERVER_IP/apiV1/api.php`
- User panel: `http://SERVER_IP/user/`
- CLI menu: `prosn` (terminal, 40-item console like the family panels) — `prosn ssl` installs a free Let's Encrypt certificate

---

## ✨ Features | امکانات

**Admin dashboard | داشبورد مدیر**
- آمار کاربران: کل / آنلاین / فعال / غیرفعال
- وضعیت سرور: RAM, CPU, HDD, ترافیک سرور و کل مصرف کاربران
- لیست کامل کاربران با ترافیک مصرفی (نوار پیشرفت)، تاریخ شروع/پایان، تعداد اتصال آنلاین از سقف multiuser
- **لیست کاربران آنلاین** با IP و PID — تشخیص بر اساس اتصال‌های فعال SSH (`lsof`)، کاربران تونل بدون PTY هم نمایش داده می‌شوند و لیست هر ۵ ثانیه به‌روزرسانی می‌شود
- افزودن کاربر تکی و **ساخت گروهی** (تعداد + پیشوند + حالت رمز عبور)
- تمدید اشتراک (۱/۲/۳/۶/۱۲ ماه)، تعلیق/رفع تعلیق، بازنشانی ترافیک، حذف، **QR اتصال**
- جستجو و فیلتر وضعیت کاربران

**Settings | تنظیمات**
- تغییر نام کاربری/رمز مدیر
- تغییر پورت SSH (با ری‌استارت سرویس) و پورت UDP
- مدیریت **توکن API** (ساخت با IP مجاز + توضیحات، تمدید، حذف)
- پشتیبان‌گیری: لیست بکاپ‌ها، ساخت، دانلود، بازگردانی، **آپلود فایل .sql**، حذف
- **بازگردانی بکاپ نسخه‌های دیگر خانواده** — ساختار دیتابیس خودکار تشخیص و به ProSn تبدیل می‌شود (کاربران، ترافیک مصرفی، توکن‌های API و تنظیمات مدیر)
- حذف همه کاربران / وارد کردن کاربران سیستم به پنل
- ربات تلگرام (توکن + Admin ID + متن پیام‌های تمدید/ترافیک/انقضا + تست اتصال + پیام گروهی + وب‌هوک تعاملی)
- هدیه روزانه (روز + ترافیک به همه کاربران)
- حذف خودکار کاربران منقضی بعد از N روز
- پیام اتصال (Banner هنگام SSH)
- پشتیبان‌گیری خودکار (هر ۶/۱۲/۲۴ ساعت)

**Automation | اتوماسیون (cron)**
- `expire.php` هر دقیقه — فعال‌سازی اشتراک از اولین اتصال، منقضی‌سازی (`enable='expired'`)، حذف خودکار، پیام تلگرام
- `posttraffic.php` هر دقیقه — نمونه‌برداری ترافیک با nethogs و ذخیره مصرف هر کاربر (MB)
- `killusers.sh` هر دقیقه — قفل و قطع کاربران غیرفعال/منقضی/اتمام ترافیک
- `autobackup.php` هر ساعت — پشتیبان بر اساس تنظیم

---

## 🚀 Install | نصب

```bash
bash <(curl -Ls https://raw.githubusercontent.com/skygold68/ProsnPanel/main/install.sh --ipv4)
```

Requirements | پیش‌نیاز: Ubuntu 20.04 / 22.04 / 24.04 — اجرا با root.
During install enter admin username/password (default `admin` / `123456`). Do **not** use `root` as panel username.

Installed stack: Apache2 + PHP 8.1 (or distro PHP) + MariaDB + nethogs + vnstat + qrencode.

---

## 🔄 Migrate from the family panels | مهاجرت از بکاپ نسخه‌های دیگر

Settings → پشتیبان‌گیری → «آپلود فایل» — upload the `.sql` backup exported by the other
panel (manual backup, autobackup or console backup). The importer:

- detects the foreign schema automatically (all-varchar `users` with
  `info/userport/usersub/shadowport/guid/signbox` columns, usage in `Traffic`,
  tokens in `ApiToken`),
- maps users (username/password/dates/traffic-MB/days/multiuser/telegramid/referral,
  `enable` including the `expired` state), used traffic (MB), API tokens
  (`Token/Allowips/Description/enable`) and admin credentials
  (`setting`: adminuser/adminpassword/sshport/tgtoken/tgid),
- keeps every auxiliary table of the source dump,
- never runs the foreign `CREATE DATABASE` / `USE` lines — the import always
  lands in the ProSn database.

در تنظیمات → پشتیبان‌گیری، فایل بکاپ نسخه دیگر را آپلود کنید؛ ساختار به‌صورت خودکار
تشخیص داده شده و کاربران + ترافیک + توکن‌های API + اطلاعات ورود مدیر به ProSn منتقل می‌شوند.

---

## 🔌 API — wire-compatible with the family panels

**Endpoint:** `POST /apiV1/api.php` — token is read from the **query string first**
(`?token=...`), then form body, then JSON body.

- Create the token first in **Settings → توکن API**. The token *description* acts as an
  allowed **Host suffix** (a token described as `example.com` works from
  `panel.example.com` too; empty description = any Host). The *IP* field accepts an
  exact IP, an empty value (any IP) or a CIDR range like `0.0.0.0/0`.
- Traffic values are in **MB** (20000 = 20 GB); `0`/empty = unlimited.
- First-connection users: `finishdate="2100-01-01"` + `days` — subscription starts and
  expires `days` after the user's **first login**.
- `multiuser` = number of simultaneous connections.
- Response format (verified against the reference API):
  `{"data": ..., "response_code": 200, "response_desc": "..."}`
- Unknown method → **empty response body** (like the reference API).
- Missing/invalid token → `{"data":"Token is empty","response_code":200,"response_desc":"Token is empty"}`

| Method | Behaviour (verified) | Parameters |
|---|---|---|
| `adduser` | missing user/pass → code `300` `"user empty"`; duplicate → `300` `"user exists"`; success → `"true"` | `username*`, `password*`, `email`, `mobile`, `multiuser`, `finishdate`, `traffic` (MB), `days`, `referral`, `telegramid` |
| `edituser` | nonexistent user → empty body; success → `"true"` | `username*` + any adduser field |
| `deleteuser` | always success, `data: true` (boolean) — also deletes the system account | `username*` |
| `suspenduser` | always success (`data:null`) | `username` |
| `unsuspenduser` | missing username → empty body | `username*` |
| `userinfo` | raw row + `sshnapsternetv` (base64 app config), `sshnetmod` (`ssh://user:pass@host:port#user`) | `username` |
| `getusertraffic` | `{"0":{"id","user","download","upload","total"},"total":N}` — MB | `username` |
| `alluser` | all rows with the 20 family fields (`info`, `userport`, `usersub`, `shadowport`, `guid`, `signbox`, `signbox2` included) | — |
| `changepassword` | missing params → empty body; success → `"password changed"` | `username*`, `password*` |
| `online` | `[{username, ip, pid}]` | — |
| `newbackup` ⚡ | creates DB backup, returns `[{status, link, filename, type}]` | — |
| `serverinfo` ⚡ | `[{memory, cpu, disk}]` percents | — |
| `resettraffic` ⚡ | always success | `username` |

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

# user info (traffic in MB, includes sshnapsternetv / sshnetmod links)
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

---

## 🖥️ CLI | ترمینال

```bash
prosn          # 40-item console (install/update, SSL, ports, backup, check,
               #  install/remove options, utilities, xray — family-panel layout)
prosn ssl      # install free SSL certificate (Let's Encrypt / certbot)
prosncheck     # server/panel status checker (console item 8)
listen         # listening ports
```

---

## 📋 Database | دیتابیس

MySQL/MariaDB database `prosn` — tables: `users`, `setting`, `tokens`, `trafficlog`.
The panel admin credentials are also the MySQL user for the DB (same pattern as the
original panel).

`users.traffic` limit and `upload`/`download` usage are stored in **MB**.
`users.enable` is `true` / `false` / `expired` — the same states the family panels use,
so migrated and exported data stay consistent.

---

## 📄 License

MIT
