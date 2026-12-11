# پنل مدیریت ProSn | ProSn Panel

پنل کامل مدیریت کاربران SSH برای اوبونتو — رابط وب فارسی راست‌به‌چپ، مانیتورینگ ترافیک هر کاربر، اتوماسیون کرون و **API کاملاً سازگار با پنل مرجع**.

- لینک پنل: `http://SERVER_IP/p`
- API: `POST http://SERVER_IP/apiV1/api.php`
- پنل کاربر: `http://SERVER_IP/user/`
- منوی ترمینال: دستور `prosn`

## ✨ ویژگی‌ها

### داشبورد
- **آمار کاربران:** تعداد کل، آنلاین، فعال، غیرفعال/منقضی
- **وضعیت سرور:** RAM / CPU / HDD / ترافیک سرور / کل مصرف کاربران
- **رنگ وضعیت کاربران:** کاربر دارای اعتبار = سبز، کاربر منقضی = قرمز (ردیف + نام کاربری + بج وضعیت)
- **ستون «زمان باقی‌مانده»** به‌جای تاریخ شروع و پایان — فقط «X روز و Y ساعت»؛ برای کاربر منقضی با علامت منفی و رنگ قرمز
- **لیست کاربران:** نام کاربری، رمز (کلیک برای نمایش)، موبایل/ایمیل، ترافیک مصرفی با نوار پیشرفت، تعداد اتصال آنلاین از سقف مجاز (multiuser)، وضعیت حساب
- **دکمه «کانفیگ OpenVPN»** — دانلود کانفیگ واحد برای همه کاربران
- **عملیات هر کاربر:** ویرایش، تمدید (۱/۲/۳/۶/۱۲ ماه)، تعلیق/رفع تعلیق، بازنشانی ترافیک، QR اتصال، حذف
- **افزودن کاربر** تکی و **ساخت گروهی** (تعداد، پیشوند، حالت رمز عبور تصادفی/ثابت/مثل یوزرنیم)
- جستجو و فیلتر بر اساس وضعیت

### تنظیمات
- 🔑 تغییر نام کاربری و رمز مدیر
- 🔌 تغییر پورت SSH و UDP، پورت DropBear، پورت TUIC
- 🔌 **پورت OpenVPN + DNS کانفیگ OpenVPN** (خالی = DNS خود سرور) — بعد از ذخیره، سرور OpenVPN و فایل کانفیگ کلاینت خودکار به‌روز می‌شوند
- 🔑 مدیریت توکن API (ساخت با IP مجاز و توضیحات، تمدید، حذف)
- 💾 پشتیبان‌گیری: لیست، ساخت، دانلود، بازگردانی، حذف + حذف همه کاربران + وارد کردن کاربران سیستم
- 📤 **بازگردانی با آپلود فایل** — بکاپ پنل‌های هم‌خانواده به‌صورت خودکار تشخیص داده شده، به ساختار ProSn تبدیل می‌شود (کاربران + ترافیک مصرفی + توکن‌ها + تنظیمات) و حساب سیستمی کاربران دوباره ساخته می‌شود
- 🤖 ربات تلگرام: توکن ربات، Admin ID، متن پیام‌های تمدید/اتمام ترافیک/انقضا، تست اتصال، ارسال پیام گروهی
- 🎁 هدیه روزانه: افزودن روز و ترافیک به همه کاربران
- ⏳ حذف خودکار کاربران منقضی (بعد از N روز)
- 💬 پیام اتصال (Banner هنگام اتصال SSH)
- 🕐 پشتیبان‌گیری خودکار (۶/۱۲/۲۴ ساعت)

### اتوماسیون (کرون‌جاب)
| فایل | زمان | وظیفه |
|---|---|---|
| `expire.php` | هر دقیقه | فعال‌سازی اشتراک از اولین اتصال، منقضی‌سازی، حذف خودکار منقضی‌ها، پیام تلگرام |
| `posttraffic.php` | هر دقیقه | نمونه‌برداری ترافیک با nethogs و ذخیره مصرف هر کاربر (MB) + **محاسبه ترافیک سشن‌های OpenVPN از هوک client-disconnect** |
| `killusers.sh` | هر دقیقه | قفل و قطع کاربران غیرفعال/منقضی/اتمام ترافیک + **اعمال واقعی محدودیت اتصال همزمان (multiuser)** — سشن‌های بالای سقف قطع می‌شوند + قطع سشن OpenVPN کاربران غیرمعتبر (روی همه سرورهای OpenVPN) + **خودترمیمی OpenVPN** (status/management/redirect-gateway/DNS/NAT/ip_forward) + پاکسازی حساب‌های یتیم |
| `autobackup.php` | هر ساعت | پشتیبان‌گیری بر اساس تنظیم |

### امنیت کاربران تونل
- هر کاربر پنل در گروه `jailed` قرار می‌گیرد و در sshd قانون `Match group jailed → ForceCommand /bin/false` دارد؛ تونل SSH (مثل npvtunnel) کاملاً کار می‌کند ولی اجرای هر دستوری روی سرور برای کاربر غیرممکن است.
- حساب کاربران بدون دایرکتوری خانگی ساخته می‌شود (`useradd -M`).
- حذف کاربر: اول همه سشن‌ها قطع می‌شود، بعد `userdel -f -r` با چند بار تلاش؛ کرون دقیقه‌ای هم حساب‌های یتیم را حذف می‌کند — کاربر حذف‌شده دیگر نمی‌تواند متصل بماند.
- فایل `config.php` (اعتبارنامه دیتابیس) با دسترسی 640 از دسترس سایر کاربران سیستم خارج است.

### OpenVPN — کانفیگ واحد
- همه کاربران با **یک فایل کانفیگ مشترک** وصل می‌شوند؛ هر کاربر با نام کاربری و رمز خود پنل وارد می‌شود (PAM) — دانلود از دکمه داشبورد یا `/p/ovpn.php` و در پنل کاربر هم دکمه دانلود هست.
- **DNS سرور** داخل فایل کانفیگ قرار می‌گیرد و از سمت سرور هم به کلاینت‌ها push می‌شود.
- نصب از کنسول: گزینه **13) Install OpenVPN (unified config)** — حذف: گزینه **25**.
- **محدودیت اتصال همزمان در OpenVPN هم واقعاً اعمال می‌شود:** هوک client-connect در لحظه اتصال + کرون دقیقه‌ای از طریق management socket سشن‌های بالای سقف را رد یا قطع می‌کند — این اعمال روی **همه سرورهای OpenVPN دارای management socket** کار می‌کند، نه فقط کانفیگ یکپارچه.
- ورود فقط برای کاربران گروه `jailed` (کاربران مدیریت‌شده پنل) مجاز است؛ root و حساب‌های سیستمی اجازه ورود ندارند.
- **عبور ترافیک از تونل (رفع مشکل myip):** `redirect-gateway` + DNS به کلاینت push می‌شود و سرور هم `ip_forward` + قوانین NAT/MASQUERADE برای **شبکه واقعی هر کانفیگ** را خودکار برقرار و ماندگار می‌کند — ترافیک کلاینت واقعاً از تونل عبور می‌کند. این خودترمیمی برای کانفیگ‌های دستی هم (مثلا OpenVPN دستی روی پورت 443) اعمال می‌شود.
- **کاربر OpenVPN در پنل آنلاین دیده می‌شود:** پنل فایل status همه سرورهای OpenVPN این سرور را خودکار پیدا می‌کند (کانفیگ یکپارچه پنل + هر سرور OpenVPN جداگانه‌ای که خودتان نصب کرده باشید، مثلا روی پورت 443) و سشن‌های زنده را نمایش می‌دهد.
- **حساب ترافیک OpenVPN:** هوک client-disconnect بایت‌های هر سشن را ثبت می‌کند و کرون دقیقه‌ای مصرف واقعی (upload/download) را به کاربر اضافه می‌کند — ترافیک OpenVPN هم مثل SSH دقیق حساب می‌شود.

## 🚀 نصب

```
bash <(curl -Ls https://raw.githubusercontent.com/skygold68/ProsnPanel/main/install.sh --ipv4)
```

- سیستم‌عامل: اوبونتو (20.04 / 22.04 / 24.04) — با root اجرا کنید.
- هنگام نصب نام کاربری و رمز ادمین را وارد کنید (پیش‌فرض `admin` / `123456`).
- ⚠️ به هیچ وجه برای نام کاربری پنل از root استفاده نکنید.
- اگر در تنظیمات، پورت OpenVPN را از قبل ذخیره کرده باشید و سرور OpenVPN دیگری روی سرور نباشد، نصب‌کننده خودش OpenVPN یکپارچه را نصب می‌کند.

استک نصب‌شده: Apache2 + PHP 8.1 (یا PHP مخزن توزیع) + MariaDB + nethogs + vnstat + qrencode.

## 🔌 API — دقیقاً مطابق پنل مرجع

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

خطاها (سازگار با پنل مرجع — طبق کد):
- توکن ناموجود/غیرفعال یا IP مجاز نبودن ⇒ `{"data":"Token is empty","response_code":200,"response_desc":"Token is empty"}`
- پارامترهای نامعتبر `adduser` ⇒ `{"data":null,"response_code":300,"response_desc":"user empty"}` (یا `user exists` / `invalid username` / `system create failed`)
- متد ناشناخته ⇒ بدنه‌ی خالی

نکات:
- نام کاربری: حرف یا **عدد** اول (حداکثر ۳۲ کاراکتر؛ فقط عدد مجاز نیست).
- «توضیحات» توکن فقط وقتی **دامنه‌ی واقعی** باشد (مثل `example.com`) به‌عنوان دامنه‌ی مجاز چک می‌شود؛ متن آزاد فقط برچسب است و رد نمی‌کند.
- عیب‌یابی: `&debug=1` به درخواست اضافه کنید تا دلیل دقیق رد شدن در `response_desc` بیاید، یا لاگ را ببینید: `tail -n 20 /var/www/html/p/log/api.log`

## 🖥️ ترمینال

```
prosn     # منوی تعاملی: لیست/افزودن/حذف کاربر، آنلاین‌ها، تمدید، بازنشانی ترافیک، اطلاعات پنل
listen    # پورت‌های در حال Listen (مثل پنل اصلی)
```

## 📋 دیتابیس

دیتابیس MariaDB با نام `prosn` — جداول: `users`، `setting`، `tokens`. اطلاعات مدیر پنل همان کاربر MySQL دیتابیس است (مثل پنل اصلی). سقف ترافیک (`traffic`) و مصرف (`upload`/`download`) بر حسب **مگابایت** ذخیره می‌شوند.

## لایسنس

MIT
