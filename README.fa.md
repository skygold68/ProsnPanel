# پنل مدیریت ProSn | ProSn Panel

پنل کامل مدیریت کاربران SSH برای اوبونتو — رابط وب فارسی راست‌به‌چپ، مانیتورینگ ترافیک هر کاربر، اتوماسیون کرون و **API کاملاً سازگار با نسخه‌های خانواده**.

- لینک پنل: `http://SERVER_IP/p`
- API: `POST http://SERVER_IP/apiV1/api.php`
- پنل کاربر: `http://SERVER_IP/user/`
- منوی ترمینال: دستور `prosn` (کنسول ۴۰ آیتمی هم‌طرح با نسخه‌های خانواده) — با `prosn ssl` گواهی SSL رایگان نصب می‌شود

## ✨ ویژگی‌ها

### داشبورد
- **آمار کاربران:** تعداد کل، آنلاین، فعال، غیرفعال/منقضی
- **وضعیت سرور:** RAM / CPU / HDD / ترافیک سرور / کل مصرف کاربران
- **لیست کاربران:** نام کاربری، رمز (کلیک برای نمایش)، موبایل/ایمیل، تاریخ شروع و پایان، ترافیک مصرفی با نوار پیشرفت، تعداد اتصال آنلاین از سقف مجاز (multiuser)، وضعیت حساب
- **عملیات هر کاربر:** ویرایش، تمدید (۱/۲/۳/۶/۱۲ ماه)، تعلیق/رفع تعلیق، بازنشانی ترافیک، QR اتصال، حذف
- **افزودن کاربر** تکی و **ساخت گروهی** (تعداد، پیشوند، حالت رمز عبور تصادفی/ثابت/مثل یوزرنیم)
- جستجو و فیلتر بر اساس وضعیت

### تنظیمات
- 🔑 تغییر نام کاربری و رمز مدیر
- 🔌 تغییر پورت SSH و UDP
- 🔑 مدیریت توکن API (ساخت با IP مجاز و توضیحات، تمدید، حذف)
- 💾 پشتیبان‌گیری: لیست، ساخت، دانلود، بازگردانی، **آپلود فایل .sql**، حذف + حذف همه کاربران + وارد کردن کاربران سیستم
- 🔄 **بازگردانی بکاپ نسخه‌های دیگر خانواده:** فایل .sql را آپلود کنید؛ ساختار دیتابیس خودکار تشخیص داده شده و کاربران، ترافیک مصرفی، توکن‌های API و اطلاعات ورود مدیر به ProSn منتقل می‌شود
- 🤖 ربات تلگرام: توکن ربات، Admin ID، متن پیام‌های تمدید/اتمام ترافیک/انقضا، تست اتصال، ارسال پیام گروهی، **وب‌هوک تعاملی (دستورهای /status و /link برای کاربران)**
- 🎁 هدیه روزانه: افزودن روز و ترافیک به همه کاربران
- ⏳ حذف خودکار کاربران منقضی (بعد از N روز)
- 💬 پیام اتصال (Banner هنگام اتصال SSH)
- 🕐 پشتیبان‌گیری خودکار (۶/۱۲/۲۴ ساعت)

### اتوماسیون (کرون‌جاب)
| فایل | زمان | وظیفه |
|---|---|---|
| `expire.php` | هر دقیقه | فعال‌سازی اشتراک از اولین اتصال، منقضی‌سازی، حذف خودکار منقضی‌ها، پیام تلگرام |
| `posttraffic.php` | هر دقیقه | نمونه‌برداری ترافیک با nethogs و ذخیره مصرف هر کاربر (MB) |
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

## 🔌 API — دقیقاً مطابق نسخه‌های خانواده

**Endpoint:** `POST /apiV1/api.php` — توکن ابتدا از **query string** (`?token=...`) خوانده می‌شود، سپس body (form-urlencoded یا JSON).

- اول از **تنظیمات → توکن API** یک توکن بسازید. «توضیحات» توکن نقش پسوند دامنه مجاز را دارد (توکنی با توضیح `example.com` از `panel.example.com` هم پذیرفته می‌شود؛ خالی = هر دامنه‌ای). فیلد IP دقیق، خالی (همه IPها) یا CIDR مثل `0.0.0.0/0` می‌پذیرد.
- مقادیر ترافیک به **مگابایت** هستند (20000 = 20 گیگابایت)؛ `0`/خالی = نامحدود.
- کاربر «اولین اتصال»: `finishdate="2100-01-01"` + `days` — اشتراک از اولین لاگین کاربر شروع می‌شود.
- `multiuser` = تعداد اتصال همزمان مجاز.
- فرمت پاسخ (مطابق API مرجع): `{"data": ..., "response_code": 200, "response_desc": "..."}`
- متد ناشناخته → **بدنه پاسخ خالی** (مثل API مرجع).
- توکن نامعتبر/خالی → `{"data":"Token is empty","response_code":200,"response_desc":"Token is empty"}`

| متد | رفتار (بررسی‌شده روی API مرجع) | پارامترها |
|---|---|---|
| `adduser` | نبودن user/pass → کد `300` و `"user empty"`؛ تکراری بودن → `300` و `"user exists"`؛ موفق → `"true"` | `username*`، `password*` + بقیه فیلدها |
| `edituser` | کاربر ناموجود → پاسخ خالی؛ موفق → `"true"` | `username*` + هر فیلد adduser |
| `deleteuser` | همیشه موفق، `data: true` (بولین) — حساب سیستمی هم حذف می‌شود | `username*` |
| `suspenduser` | همیشه موفق (`data:null`) | `username` |
| `unsuspenduser` | نبودن username → پاسخ خالی | `username*` |
| `userinfo` | ردیف کامل + `sshnapsternetv` (کانفیگ base64 اپلیکیشن) و `sshnetmod` (`ssh://user:pass@host:port#user`) | `username` |
| `getusertraffic` | `{"0":{"id","user","download","upload","total"},"total":N}` — مگابایت | `username` |
| `alluser` | همه ردیف‌ها با ۲۰ فیلد خانواده (شامل `info`، `userport`، `usersub`، `shadowport`، `guid`، `signbox`، `signbox2`) | — |
| `changepassword` | پارامتر ناقص → پاسخ خالی؛ موفق → `"password changed"` | `username*`، `password*` |
| `online` | `[{username, ip, pid}]` | — |
| `newbackup` ⚡ | ساخت پشتیبان + `[{status, link, filename, type}]` | — |
| `serverinfo` ⚡ | `[{memory, cpu, disk}]` درصد | — |
| `resettraffic` ⚡ | همیشه موفق | `username*` |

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

# اطلاعات کاربر (ترافیک بر حسب MB، شامل sshnapsternetv / sshnetmod)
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

خطاها: نبودن/نامعتبر بودن توکن → `{"data":"Token is empty","response_code":200,"response_desc":"Token is empty"}` — پارامترهای ناقص `adduser` → کد `300`؛ متد ناشناخته → پاسخ خالی.

## 🖥️ ترمینال

```
prosn        # کنسول ۴۰ آیتمی: نصب/به‌روزرسانی، SSL، پورت‌ها، بکاپ، Check Status،
             # گزینه‌های نصب/حذف سرویس‌ها، ابزارها، Xray — هم‌طرح نسخه‌های خانواده
prosn ssl    # نصب گواهی SSL رایگان (Let's Encrypt / certbot)
prosncheck   # بررسی وضعیت سرور و پنل (آیتم ۸ کنسول)
listen       # پورت‌های در حال Listen
```

## 🔄 مهاجرت از بکاپ نسخه‌های دیگر

تنظیمات → پشتیبان‌گیری → «آپلود فایل»: فایل .sql خروجی نسخه دیگر را آپلود کنید. تشخیص خودکار ساختار، انتقال کاربران (با وضعیت‌های true/false/expired)، ترافیک مصرفی، توکن‌های API و اطلاعات ورود مدیر، و حفظ جداول جانبی dump — بدون اجرای خطوط CREATE DATABASE / USE فایل.

## 📋 دیتابیس

دیتابیس MariaDB با نام `prosn` — جداول: `users`، `setting`، `tokens`، `trafficlog`. اطلاعات مدیر پنل همان کاربر MySQL دیتابیس است. سقف ترافیک (`traffic`) و مصرف (`upload`/`download`) بر حسب **مگابایت** ذخیره می‌شوند. `users.enable` می‌تواند `true` / `false` / `expired` باشد (مثل نسخه‌های خانواده).

## لایسنس

MIT
