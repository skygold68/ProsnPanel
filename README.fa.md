# پنل مدیریت ProSn | ProSn Panel

پنل کامل مدیریت کاربران SSH برای اوبونتو — رابط وب فارسی راست‌به‌چپ، مانیتورینگ ترافیک هر کاربر، اتوماسیون کرون و **REST API توکن‌محور** (`POST /apiV1/api.php`).

- لینک پنل: `http://SERVER_IP/p`
- API: `POST http://SERVER_IP/apiV1/api.php`
- پنل کاربر: `http://SERVER_IP/user/`
- منوی ترمینال: دستور `prosn` — با `prosn ssl` گواهی SSL رایگان (Let's Encrypt) نصب می‌شود

## ✨ ویژگی‌ها

### داشبورد
- **آمار کاربران:** تعداد کل، آنلاین، فعال، غیرفعال/منقضی
- **وضعیت سرور:** RAM / CPU / HDD / ترافیک سرور / کل مصرف کاربران
- **نمودار ترافیک روزانه** کاربران (۱۴ روز اخیر، از جدول `trafficlog`)
- **پر مصرف‌ترین کاربران** (۵ کاربر برتر)
- **لیست کاربران:** نام کاربری، رمز (کلیک برای نمایش)، موبایل/ایمیل، معرف، تاریخ شروع و پایان، ترافیک مصرفی با نوار پیشرفت، تعداد اتصال آنلاین از سقف مجاز (multiuser)، وضعیت حساب
- **عملیات هر کاربر:** ویرایش، تمدید (۱/۲/۳/۶/۱۲ ماه)، تعلیق/رفع تعلیق، بازنشانی ترافیک، لاگ ورود/خروج، QR اتصال، حذف
- **افزودن کاربر** تکی و **ساخت گروهی** (تعداد، پیشوند، شماره شروع، حالت رمز تصادفی/ثابت/مثل یوزرنیم، نوع و طول رمز)
- **لیست کاربران آنلاین** با IP و PID (تشخیص بر اساس اتصال‌های فعال SSH — کاربران تونل بدون PTY هم نمایش داده می‌شوند و لیست هر ۵ ثانیه به‌روزرسانی می‌شود)
- خروجی **اکسل (CSV)** لیست کاربران
- **صفر کردن ترافیک همه کاربران** با یک کلیک
- جستجو و فیلتر بر اساس وضعیت
- **حالت شب/روز** (Dark / Light Mode)

### تنظیمات
- 🔑 تغییر نام کاربری و رمز مدیر
- 🌐 تعیین **زیر دامنه سرور**
- 🔌 تغییر پورت SSH و UDP و **پورت DropBear** و **پورت TUIC** (در صورت نصب)
- 🔑 مدیریت توکن API (ساخت با IP مجاز و توضیحات، تمدید، حذف)
- 💾 پشتیبان‌گیری: لیست، ساخت، دانلود، بازگردانی، **آپلود فایل پشتیبان (.sql) و بازگردانی**، حذف + حذف همه کاربران + وارد کردن کاربران سیستم
- 🤖 ربات تلگرام: توکن ربات، Admin ID، متن پیام‌های تمدید/اتمام ترافیک/انقضا، تست اتصال، ارسال پیام گروهی، **وب‌هوک تعاملی (دستورهای /status و /link برای کاربران)**
- 🛡️ **ضدهاکر:** قفل خودکار ورود مدیر بعد از N تلاش ناموفق (تعداد تلاش و مدت قفل قابل تنظیم)
- 🎁 هدیه روزانه: افزودن روز و ترافیک به همه کاربران
- ⏳ حذف خودکار کاربران منقضی (بعد از N روز)
- 💬 پیام اتصال (Banner هنگام اتصال SSH)
- 🕐 پشتیبان‌گیری خودکار (۶/۱۲/۲۴ ساعت)

### اتوماسیون (کرون‌جاب)
| فایل | زمان | وظیفه |
|---|---|---|
| `expire.php` | هر دقیقه | فعال‌سازی اشتراک از اولین اتصال، منقضی‌سازی، حذف خودکار منقضی‌ها، پیام تلگرام |
| `posttraffic.php` | هر دقیقه | نمونه‌برداری ترافیک با nethogs و ذخیره مصرف هر کاربر (MB) + ثبت روزانه در `trafficlog` |
| `killusers.sh` | هر دقیقه | قفل و قطع کاربران غیرفعال/منقضی/اتمام ترافیک |
| `autobackup.php` | هر ساعت | پشتیبان‌گیری بر اساس تنظیم |

## 🚀 نصب

```
bash <(curl -Ls https://raw.githubusercontent.com/skygold68/ProsnPanel/main/install.sh --ipv4)
```

- سیستم‌عامل: اوبونتو (20.04 / 22.04 / 24.04) — با root اجرا کنید.
- هنگام نصب نام کاربری و رمز ادمین را وارد کنید (پیش‌فرض `admin` / `123456`).
- ⚠️ به هیچ وجه برای نام کاربری پنل از root استفاده نکنید.

استک نصب‌شده: Apache2 + PHP 8.1 (یا PHP مخزن توزیع) + MariaDB + nethogs + vnstat + qrencode.

## 🔌 API

**Endpoint:** `POST /apiV1/api.php` — توکن در body (form-urlencoded یا JSON) یا query string (`?token=...`)

- اول از **تنظیمات → توکن API** یک توکن بسازید (می‌توانید IP مجاز تعیین کنید).
- مقادیر ترافیک به **مگابایت** هستند (20000 = 20 گیگابایت).
- کاربر «اولین اتصال»: `finishdate="2100-01-01"` + `days` — اشتراک از اولین لاگین کاربر شروع می‌شود.
- `multiuser` = تعداد اتصال همزمان مجاز.
- پاسخ متدهای اصلی: `{"data": ..., "response_code": 200, "response_desc": "..."}`
- پاسخ متدهای جدیدتر: `{"status": 200, "data": ..., "message": "..."}`

| متد | توضیح | پارامترها |
|---|---|---|
| `adduser` | ساخت کاربر | `username*`، `password*`، `email`، `mobile`، `multiuser`، `finishdate`، `traffic` (MB)، `days`، `referral`، `telegramid` |
| `edituser` | ویرایش کاربر | `username*` + هر فیلد adduser |
| `deleteuser` | حذف کاربر (+ حساب سیستم) | `username*` |
| `suspenduser` | تعلیق + قفل + قطع سشن‌ها | `username*` |
| `unsuspenduser` | رفع تعلیق | `username*` |
| `userinfo` | اطلاعات کامل + لینک اتصال | `username*` |
| `getusertraffic` | ترافیک مصرفی (MB) | `username*` |
| `alluser` | لیست همه کاربران | — |
| `changepassword` | تغییر رمز کاربر | `username*`، `password*` |
| `online` | کاربران آنلاین (username, ip, pid) | — |
| `newbackup` ⚡ | ساخت پشتیبان دیتابیس | — |
| `serverinfo` ⚡ | درصد memory / cpu / disk | — |
| `resettraffic` ⚡ | بازنشانی ترافیک | `username*` |

### مثال‌ها

```bash
TOKEN=xxxx     # از تنظیمات پنل
BASE=http://SERVER_IP/apiV1/api.php

# ساخت کاربر (۲۰ گیگ ترافیک، ۳۰ روز)
curl -s -X POST "$BASE" -d "token=$TOKEN&method=adduser&username=newuser&password=pass123&traffic=20000&days=30&multiuser=2"

# ساخت کاربر با شروع از اولین اتصال
curl -s -X POST "$BASE" -H 'Content-Type: application/json' \
  -d '{"token":"'$TOKEN'","method":"adduser","username":"user2","password":"pass2","finishdate":"2100-01-01","days":30}'

# ویرایش / حذف / تعلیق / رفع تعلیق
curl -s -X POST "$BASE" -d "token=$TOKEN&method=edituser&username=newuser&traffic=50000"
curl -s -X POST "$BASE" -d "token=$TOKEN&method=deleteuser&username=newuser"
curl -s -X POST "$BASE" -d "token=$TOKEN&method=suspenduser&username=newuser"
curl -s -X POST "$BASE" -d "token=$TOKEN&method=unsuspenduser&username=newuser"

# اطلاعات کاربر (ترافیک بر حسب MB، شامل sshlink)
curl -s -X POST "$BASE" -d "token=$TOKEN&method=userinfo&username=newuser"

# ترافیک کاربر / همه کاربران / آنلاین‌ها
curl -s -X POST "$BASE" -d "token=$TOKEN&method=getusertraffic&username=newuser"
curl -s -X POST "$BASE?token=$TOKEN" -d "method=alluser"
curl -s -X POST "$BASE?token=$TOKEN" -d "method=online"

# تغییر رمز کاربر
curl -s -X POST "$BASE" -d "token=$TOKEN&method=changepassword&username=newuser&password=NewPass1"

# متدهای اضافه
curl -s -X POST "$BASE?token=$TOKEN" -d "method=serverinfo"
curl -s -X POST "$BASE?token=$TOKEN" -d "method=newbackup"
curl -s -X POST "$BASE?token=$TOKEN" -d "method=resettraffic&username=newuser"
```

خطاها: `400` پارامتر نامعتبر، `401` توکن لازم است، `403` توکن نامعتبر / IP مجاز نیست:
`{"data":null,"response_code":403,"response_desc":"Invalid Token"}`

## 🖥️ ترمینال

```
prosn     # منوی تعاملی: لیست/افزودن/حذف کاربر، آنلاین‌ها، تمدید، بازنشانی ترافیک، اطلاعات پنل، نصب SSL
prosn ssl # نصب گواهی SSL رایگان (Let's Encrypt / certbot)
listen    # پورت‌های در حال Listen
```

## 📋 دیتابیس

دیتابیس MariaDB با نام `prosn` — جداول: `users`، `setting`، `tokens`، `trafficlog`. اطلاعات مدیر پنل همان کاربر MySQL دیتابیس است. سقف ترافیک (`traffic`) و مصرف (`upload`/`download`) بر حسب **مگابایت** ذخیره می‌شوند و `trafficlog` مصرف روزانه را برای نمودار داشبورد نگه می‌دارد.

## لایسنس

MIT
