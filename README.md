# ProSn Panel | پنل مدیریت ProSn

A complete SSH user management panel for Ubuntu — Persian RTL web UI, traffic monitoring per user, cron automation and a **token-based REST API** (`POST /apiV1/api.php`).

پنل کامل مدیریت کاربران SSH برای اوبونتو با رابط فارسی، مانیتورینگ ترافیک هر کاربر، اتوماسیون کرون و **REST API توکن‌محور**.

- Panel: `http://SERVER_IP/p`
- API: `POST http://SERVER_IP/apiV1/api.php`
- User panel: `http://SERVER_IP/user/`
- CLI menu: `prosn` (terminal) — `prosn ssl` installs a free Let's Encrypt certificate

---

## ✨ Features | امکانات

**Admin dashboard | داشبورد مدیر**
- آمار کاربران: کل / آنلاین / فعال / غیرفعال
- وضعیت سرور: RAM, CPU, HDD, ترافیک سرور و کل مصرف کاربران
- **نمودار ترافیک روزانه** کاربران (۱۴ روز اخیر، از جدول `trafficlog`)
- **پر مصرف‌ترین کاربران** (۵ کاربر برتر)
- لیست کامل کاربران با ترافیک مصرفی (نوار پیشرفت)، معرف، تاریخ شروع/پایان، تعداد اتصال آنلاین از سقف multiuser
- افزودن کاربر تکی و **ساخت گروهی** (تعداد + پیشوند + شماره شروع + نوع و طول رمز تصادفی)
- تمدید اشتراک (۱/۲/۳/۶/۱۲ ماه)، تعلیق/رفع تعلیق، بازنشانی ترافیک، حذف، **QR اتصال**
- **لاگ ورود/خروج هر کاربر** (از `last`)
- **لیست کاربران آنلاین** با IP و PID (تشخیص بر اساس اتصال‌های فعال SSH — کاربران تونل بدون PTY هم نمایش داده می‌شوند)
- خروجی **اکسل (CSV)** لیست کاربران
- جستجو و فیلتر وضعیت کاربران
- **صفر کردن ترافیک همه کاربران** با یک کلیک
- **حالت شب/روز** (Dark / Light Mode)

**Settings | تنظیمات**
- تغییر نام کاربری/رمز مدیر
- تغییر پورت SSH (با ری‌استارت سرویس)، پورت UDP و **پورت DropBear** و **پورت TUIC** (در صورت نصب)
- **زیر دامنه سرور** (Subdomain)
- مدیریت **توکن API** (ساخت با IP مجاز + توضیحات، تمدید، حذف)
- پشتیبان‌گیری: لیست بکاپ‌ها، ساخت، دانلود، بازگردانی، **آپلود فایل پشتیبان (.sql) و بازگردانی**، حذف
- حذف همه کاربران / وارد کردن کاربران سیستم به پنل
- ربات تلگرام (توکن + Admin ID + متن پیام‌های تمدید/ترافیک/انقضا + تست اتصال + پیام گروهی + **وب‌هوک تعاملی با دستورهای /status و /link**)
- **ضدهاکر:** قفل خودکار ورود مدیر بعد از N تلاش ناموفق (قابل تنظیم)
- هدیه روزانه (روز + ترافیک به همه کاربران)
- حذف خودکار کاربران منقضی بعد از N روز
- پیام اتصال (Banner هنگام SSH)
- پشتیبان‌گیری خودکار (هر ۶/۱۲/۲۴ ساعت)

**Automation | اتوماسیون (cron)**
- `expire.php` هر دقیقه — فعال‌سازی اشتراک از اولین اتصال، منقضی‌سازی، حذف خودکار، پیام تلگرام
- `posttraffic.php` هر دقیقه — نمونه‌برداری ترافیک با nethogs (۱۰ ثانیه × ۶) و ذخیره مصرف هر کاربر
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

## 🔌 API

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

Error responses: `400 Missing/Invalid params`, `401 Token Required`, `403 Invalid Token / IP Not Allowed`, e.g.
`{"data":null,"response_code":403,"response_desc":"Invalid Token"}`

---

## 🖥️ CLI | ترمینال

```bash
prosn          # interactive menu: list/add/delete users, online, renew, reset traffic, info, SSL
prosn ssl      # install free SSL certificate (Let's Encrypt / certbot)
listen         # listening ports
```

---

## 📋 Database | دیتابیس

MySQL/MariaDB database `prosn` — tables: `users`, `setting`, `tokens`, `trafficlog`. The panel admin credentials are also the MySQL user for the DB.

`users.traffic` limit and `upload`/`download` usage are stored in **MB**. `trafficlog` accumulates daily MB for the dashboard chart.

---

## 📄 License

MIT
