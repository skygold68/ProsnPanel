<?php
require_once __DIR__ . '/auth.php';

global $PANEL_TITLE, $PANEL_VERSION, $DB_USER, $DB_PASS, $DB_NAME, $PROSN_BACKUP_DIR, $PROSN_BANNER;
$s = get_setting();
$msg = '';
$err = '';
$activeTab = 'security';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!csrf_check($_POST['csrf'] ?? null)) {
        $err = 'خطای امنیتی CSRF';
    } else {
        $act = (string)($_POST['act'] ?? '');
        switch ($act) {

            case 'changepass': {
                $user = trim((string)($_POST['adminuser'] ?? ''));
                $pass = (string)($_POST['newpass'] ?? '');
                $sub  = trim((string)($_POST['subdomain'] ?? ''));
                if ($user === '' || $pass === '') {
                    $err = 'نام کاربری و رمز جدید الزامی است';
                } else {
                    db_exec("UPDATE setting SET adminuser = ?, adminpassword = ?, subdomain = ? WHERE id = 1", 'sss', [$user, $pass, $sub]);
                    $s = get_setting();
                    $msg = 'اطلاعات مدیر با موفقیت تغییر کرد';
                    $activeTab = 'security';
                }
                break;
            }

            case 'changeport': {
                $ssh  = (int)($_POST['sshport'] ?? 22);
                $udp  = (int)($_POST['udpport'] ?? 7300);
                $dropbear = (int)($_POST['dropbearport'] ?? 0);
                $tuic = (int)($_POST['tuicport'] ?? 0);
                $ovpn = (int)($_POST['openvpnport'] ?? 0);
                $ovpndns = trim((string)($_POST['ovpndns'] ?? ''));
                if ($ssh > 0 && $ssh < 65536 && $udp > 0 && $udp < 65536 && $dropbear >= 0 && $dropbear < 65536 && $tuic >= 0 && $tuic < 65536 && $ovpn >= 0 && $ovpn < 65536
                    && ($ovpndns === '' || preg_match('/^[a-zA-Z0-9.\-:]+$/', $ovpndns))) {
                    db_exec("UPDATE setting SET sshport = ?, udpport = ?, dropbearport = ?, tuicport = ?, openvpnport = ? WHERE id = 1", 'iiiii', [$ssh, $udp, $dropbear, $tuic, $ovpn]);
                    db_exec("UPDATE setting SET ovpndns = ? WHERE id = 1", 's', [$ovpndns]);
                    /* update sshd_config via sudo sed (www-data can't write the file directly) */
                    sx('/usr/bin/sed -i "s/^Port [0-9]\\+/Port ' . $ssh . '/" /etc/ssh/sshd_config');
                    $portCount = (int)trim((string)shell_exec('grep -c "^Port" /etc/ssh/sshd_config 2>/dev/null'));
                    if ($portCount === 0) {
                        /* no Port line: append one (single-quoted $a so shell won't expand) */
                        sx("/usr/bin/sed -i '\$a Port " . $ssh . "' /etc/ssh/sshd_config");
                    }
                    shell_exec('sudo /bin/systemctl restart sshd 2>/dev/null');
                    /* dropbear: apply only when it is installed */
                    if ($dropbear > 0 && trim((string)shell_exec('command -v dropbear 2>/dev/null')) !== '') {
                        sx("/usr/bin/sed -i 's/^DROPBEAR_PORT=.*/DROPBEAR_PORT=" . $dropbear . "/' /etc/default/dropbear");
                        shell_exec('sudo /bin/systemctl restart dropbear 2>/dev/null');
                        $msg = 'پورت‌ها تغییر کرد (SSH و DropBear ری‌استارت شدند)';
                    } else {
                        $msg = 'پورت‌ها تغییر کرد و سرویس SSH ری‌استارت شد';
                    }
                    /* OpenVPN: apply the new port/DNS to the live server + rebuild client.ovpn */
                    if ($ovpn > 0 && is_file('/etc/openvpn/server/prosn.conf') && is_file('/usr/local/bin/prosn-ovpn')) {
                        sx('/usr/local/bin/prosn-ovpn sync');
                        $msg .= ' و کانفیگ OpenVPN به‌روزرسانی شد';
                    } else if ($ovpn === 0 && is_file('/usr/local/bin/prosn-ovpn')) {
                        sx('/usr/local/bin/prosn-ovpn rebuild');
                    }
                } else {
                    $err = 'پورت نامعتبر است';
                }
                $activeTab = 'ports';
                break;
            }

            case 'createtoken': {
                $ip   = trim((string)($_POST['tip'] ?? ''));
                $desc = trim((string)($_POST['tdesc'] ?? ''));
                if ($ip !== '' && !filter_var($ip, FILTER_VALIDATE_IP)) {
                    $err = 'IP نامعتبر است';
                } else {
                    $token = bin2hex(random_bytes(24));
                    db_exec("INSERT INTO tokens (token, ip, description) VALUES (?,?,?)", 'sss', [$token, $ip, $desc]);
                    $msg = 'توکن جدید ساخته شد';
                }
                $activeTab = 'tokens';
                break;
            }

            case 'renewtoken': {
                $id = (int)($_POST['tid'] ?? 0);
                $newToken = bin2hex(random_bytes(24));
                db_exec("UPDATE tokens SET token = ?, createdate = NOW() WHERE id = ?", 'si', [$newToken, $id]);
                $msg = 'توکن تمدید شد';
                $activeTab = 'tokens';
                break;
            }

            case 'deltoken': {
                $id = (int)($_POST['tid'] ?? 0);
                db_exec("DELETE FROM tokens WHERE id = ?", 'i', [$id]);
                $msg = 'توکن حذف شد';
                $activeTab = 'tokens';
                break;
            }

            case 'uploadrestore': {
                if (!empty($_FILES['sqlfile']['tmp_name']) && is_uploaded_file($_FILES['sqlfile']['tmp_name'])) {
                    $name = basename((string)$_FILES['sqlfile']['name']);
                    if (!preg_match('/\.sql$/i', $name)) {
                        $err = 'فقط فایل .sql مجاز است';
                    } else {
                        $dest = $PROSN_BACKUP_DIR . '/uploaded-' . date('Y-m-d-H-i-s') . '.sql';
                        if (move_uploaded_file($_FILES['sqlfile']['tmp_name'], $dest)) {
                            /* cross-panel aware importer (handles foreign dumps safely) */
                            require_once __DIR__ . '/import.php';
                            $r = prosn_restore_backup_file($dest);
                            if ($r['ok']) {
                                $msg = 'پشتیبان آپلود و بازگردانی شد — ' . (int)$r['users'] . ' کاربر، '
                                     . (int)$r['tokens'] . ' توکن وارد شد و '
                                     . (int)($r['system'] ?? 0) . ' حساب سیستم ساخته شد'
                                     . ($r['mode'] === 'family' ? ' (ساختار نسخه دیگر تشخیص و به ProSn تبدیل شد)' : '');
                                if (!empty($r['errors'])) $msg .= ' — هشدارها: ' . htmlspecialchars(implode(' | ', (array)$r['errors']));
                            } else {
                                $err = 'بازگردانی ناموفق بود' . ($r['error'] !== '' ? ': ' . $r['error'] : '');
                            }
                        } else {
                            $err = 'ذخیره فایل آپلودی ناموفق بود';
                        }
                    }
                } else {
                    $err = 'فایلی انتخاب نشده است';
                }
                $activeTab = 'backup';
                break;
            }

            case 'togglebackup': {
                $file = basename((string)($_POST['bfile'] ?? ''));
                $path = $PROSN_BACKUP_DIR . '/' . $file;
                if (is_file($path)) {
                    /* cross-panel aware importer (handles foreign dumps safely) */
                    require_once __DIR__ . '/import.php';
                    $r = prosn_restore_backup_file($path);
                    if ($r['ok']) {
                        $msg = 'پشتیبان با موفقیت بازگردانی شد — ' . (int)$r['users'] . ' کاربر، '
                             . (int)$r['tokens'] . ' توکن وارد شد و '
                             . (int)($r['system'] ?? 0) . ' حساب سیستم ساخته شد'
                             . ($r['mode'] === 'family' ? ' (ساختار نسخه دیگر تشخیص و به ProSn تبدیل شد)' : '');
                        if (!empty($r['errors'])) $msg .= ' — هشدارها: ' . htmlspecialchars(implode(' | ', (array)$r['errors']));
                    } else {
                        $err = 'بازگردانی ناموفق بود' . ($r['error'] !== '' ? ': ' . $r['error'] : '');
                    }
                } else {
                    $err = 'فایل پشتیبان یافت نشد';
                }
                $activeTab = 'backup';
                break;
            }

            case 'delbackup': {
                $file = basename((string)($_POST['bfile'] ?? ''));
                $path = $PROSN_BACKUP_DIR . '/' . $file;
                if (is_file($path)) { @unlink($path); $msg = 'پشتیبان حذف شد'; }
                $activeTab = 'backup';
                break;
            }

            case 'delallbackup': {
                foreach (glob($PROSN_BACKUP_DIR . '/*.sql') ?: [] as $f) @unlink($f);
                $msg = 'همه پشتیبان‌ها حذف شدند';
                $activeTab = 'backup';
                break;
            }

            case 'delallusers': {
                $rows = db_fetch_all("SELECT username FROM users");
                foreach ($rows as $r) prosn_delete_user((string)$r['username']);
                $msg = 'همه کاربران حذف شدند';
                $activeTab = 'backup';
                break;
            }

            case 'importserver': {
                /* import existing system users (uid >= 1000, not already in panel) */
                $passwd = @file('/etc/passwd', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
                $cnt = 0;
                foreach ($passwd as $line) {
                    $f = explode(':', $line);
                    $username = $f[0] ?? '';
                    $uid = (int)($f[2] ?? 0);
                    if ($uid < 1000 || $username === '' || $username === 'nobody') continue;
                    if (check_user_exists($username)) continue;
                    db_exec(
                        "INSERT IGNORE INTO users (username, password, multiuser, enable, traffic, days, uid, startdate, finishdate)
                         VALUES (?, ?, 1, 'true', 0, 0, ?, CURDATE(), DATE_ADD(CURDATE(), INTERVAL 30 DAY))",
                        'si', [$username, $uid]
                    );
                    $cnt++;
                }
                $msg = $cnt . ' کاربر سیستمی به پنل اضافه شد';
                $activeTab = 'backup';
                break;
            }

            case 'telegram': {
                db_exec("UPDATE setting SET botToken = ?, adminId = ? WHERE id = 1", 'ss',
                    [trim((string)($_POST['botToken'] ?? '')), trim((string)($_POST['adminId'] ?? ''))]);
                $msg = 'تنظیمات ربات ذخیره شد';
                $activeTab = 'telegram';
                break;
            }

            case 'tgmessages': {
                db_exec("UPDATE setting SET renewmsg = ?, trafficmsg = ?, expiremsg = ? WHERE id = 1", 'sss',
                    [(string)($_POST['renewmsg'] ?? ''), (string)($_POST['trafficmsg'] ?? ''), (string)($_POST['expiremsg'] ?? '')]);
                $msg = 'متن پیام‌های ربات ذخیره شد';
                $activeTab = 'telegram';
                break;
            }

            case 'tgtest': {
                $s = get_setting();
                $okSend = tg_send_admin('🔧 پیام تست از ' . $PANEL_TITLE);
                $msg = $okSend ? 'پیام تست ارسال شد' : '';
                $err = $okSend ? '' : 'ارسال ناموفق — توکن ربات یا Admin ID را بررسی کنید';
                $activeTab = 'telegram';
                break;
            }

            case 'tgsendall': {
                $text = trim((string)($_POST['msgall'] ?? ''));
                if ($text === '') { $err = 'متن پیام خالی است'; }
                else {
                    $ok = tg_send_all_users($text);
                    $msg = $ok . ' پیام برای کاربران ارسال شد';
                }
                $activeTab = 'telegram';
                break;
            }

            case 'gift': {
                $gdays   = (int)($_POST['gift_days'] ?? 0);
                $gtraffic = (int)($_POST['gift_traffic'] ?? 0);
                if ($gdays > 0) {
                    db_exec("UPDATE users SET finishdate = DATE_ADD(GREATEST(COALESCE(finishdate, CURDATE()), CURDATE()), INTERVAL ? DAY) WHERE startdate IS NOT NULL", 'i', [$gdays]);
                }
                if ($gtraffic > 0) {
                    db_exec("UPDATE users SET traffic = traffic + ?", 'i', [$gtraffic]);
                }
                $msg = 'هدیه اعمال شد';
                $activeTab = 'gift';
                break;
            }

            case 'expiredconfig': {
                $delDays = max(0, (int)($_POST['expireddays'] ?? 0));
                db_exec("UPDATE setting SET expireddays = ? WHERE id = 1", 'i', [$delDays]);
                $msg = 'تنظیم حذف خودکار ذخیره شد';
                $activeTab = 'expired';
                break;
            }

            case 'connmessage': {
                $text = (string)($_POST['connectionmessage'] ?? '');
                db_exec("UPDATE setting SET connectionmessage = ? WHERE id = 1", 's', [$text]);
                @file_put_contents($PROSN_BANNER, $text);
                $msg = 'پیام اتصال ذخیره شد و Banner فایل به‌روزرسانی شد';
                $activeTab = 'banner';
                break;
            }

            case 'autobackup': {
                db_exec("UPDATE setting SET autobackup = ? WHERE id = 1", 's', [(string)($_POST['autobackup'] ?? 'off')]);
                $msg = 'تنظیم پشتیبان‌گیری خودکار ذخیره شد';
                $activeTab = 'autobackup';
                break;
            }

            case 'antihacker': {
                $ahMax  = max(1, (int)($_POST['ahmax'] ?? 5));
                $ahLock = max(1, (int)($_POST['ahlock'] ?? 10));
                db_exec("UPDATE setting SET antihackermax = ?, antihackerlock = ? WHERE id = 1", 'ii', [$ahMax, $ahLock]);
                $msg = 'تنظیمات ضدهاکر ذخیره شد';
                $activeTab = 'antihacker';
                break;
            }

            case 'tgwebhook': {
                $mode = (string)($_POST['mode'] ?? '');
                $okW  = $mode === 'set' ? tg_set_webhook() : tg_delete_webhook();
                if ($okW) {
                    $msg = $mode === 'set' ? 'وب‌هوک ربات تنظیم شد' : 'وب‌هوک ربات حذف شد';
                } else {
                    $err = 'عملیات وب‌هوک ناموفق بود — توکن ربات را بررسی کنید';
                }
                $activeTab = 'telegram';
                break;
            }
        }
    }
}

/* ---------------- data for tabs ---------------- */
$tokens = db_fetch_all("SELECT * FROM tokens ORDER BY id DESC");
if (!is_dir($PROSN_BACKUP_DIR)) @mkdir($PROSN_BACKUP_DIR, 0755, true);
$backups = array_reverse(glob($PROSN_BACKUP_DIR . '/*.sql') ?: []);
$csrf = csrf_token();
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>تنظیمات | <?= htmlspecialchars($PANEL_TITLE) ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.rtl.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/gh/rastikerdar/vazirmatn@v33.003/Vazirmatn-font-face.css" rel="stylesheet">
<link href="assets/style.css" rel="stylesheet">
</head>
<body class="bg-body-tertiary">
<nav class="navbar navbar-dark bg-dark sticky-top shadow-sm">
  <div class="container-fluid px-3 px-md-4">
    <a class="navbar-brand fw-bold d-flex align-items-center gap-2" href="index.php">
      <i class="bi bi-hdd-network-fill text-primary"></i> <?= htmlspecialchars($PANEL_TITLE) ?>
    </a>
    <div class="d-flex align-items-center gap-2">
      <a href="index.php" class="btn btn-outline-light btn-sm"><i class="bi bi-speedometer2"></i> داشبورد</a>
      <a href="logout.php" class="btn btn-outline-danger btn-sm"><i class="bi bi-box-arrow-right"></i> خروج</a>
    </div>
  </div>
</nav>

<div class="container-fluid px-3 px-md-4 py-4">
  <?php if ($msg): ?><div class="alert alert-success"><?= htmlspecialchars($msg) ?></div><?php endif; ?>
  <?php if ($err): ?><div class="alert alert-danger"><?= htmlspecialchars($err) ?></div><?php endif; ?>

  <div class="card border-0 shadow-sm">
    <div class="card-header bg-white border-bottom-0 pt-3">
      <ul class="nav nav-pills flex-wrap gap-1" role="tablist">
        <?php
        $tabs = [
          'security'   => ['bi-shield-lock', 'امنیت'],
          'ports'      => ['bi-plug', 'پورت‌ها'],
          'tokens'     => ['bi-key', 'توکن API'],
          'backup'     => ['bi-database', 'پشتیبان‌گیری'],
          'telegram'   => ['bi-telegram', 'ربات تلگرام'],
          'gift'       => ['bi-gift', 'هدیه روزانه'],
          'expired'    => ['bi-hourglass-split', 'کاربران منقضی'],
          'banner'     => ['bi-chat-square-text', 'پیام اتصال'],
          'autobackup' => ['bi-clock-history', 'پشتیبان خودکار'],
          'antihacker' => ['bi-shield-check', 'ضدهاکر'],
        ];
        foreach ($tabs as $id => $t): ?>
          <li class="nav-item">
            <button class="nav-link <?= $activeTab === $id ? 'active' : '' ?>" data-bs-toggle="pill" data-bs-target="#tab-<?= $id ?>" type="button">
              <i class="bi <?= $t[0] ?>"></i> <?= $t[1] ?>
            </button>
          </li>
        <?php endforeach; ?>
      </ul>
    </div>

    <div class="card-body tab-content">

      <!-- security -->
      <div class="tab-pane fade <?= $activeTab === 'security' ? 'show active' : '' ?>" id="tab-security">
        <h6 class="fw-bold mb-3">تغییر رمز عبور مدیر</h6>
        <form method="post" class="row g-3" style="max-width:560px">
          <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="changepass">
          <div class="col-12 col-md-6"><label class="form-label small">نام کاربری مدیر</label>
            <input name="adminuser" class="form-control" value="<?= htmlspecialchars((string)$s['adminuser']) ?>" required></div>
          <div class="col-12 col-md-6"><label class="form-label small">رمز عبور جدید</label>
            <input name="newpass" type="text" class="form-control" value="<?= htmlspecialchars((string)$s['adminpassword']) ?>" required></div>
          <div class="col-12"><button class="btn btn-primary"><i class="bi bi-check-lg"></i> ذخیره</button></div>
        </form>
        <form method="post" class="row g-3 mt-1" style="max-width:560px">
          <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="changepass">
          <div class="col-12"><label class="form-label small">زیر دامنه سرور (اختیاری، مثلا panel.example.com)</label>
            <input name="subdomain" class="form-control" value="<?= htmlspecialchars((string)($s['subdomain'] ?? '')) ?>" placeholder="panel.example.com"></div>
          <div class="col-12"><button class="btn btn-outline-primary"><i class="bi bi-globe2"></i> ذخیره زیر دامنه</button></div>
        </form>
        <p class="text-muted small mt-3 mb-0">به هیچ وجه از نام کاربری root استفاده نکنید.</p>
      </div>

      <!-- ports -->
      <div class="tab-pane fade <?= $activeTab === 'ports' ? 'show active' : '' ?>" id="tab-ports">
        <h6 class="fw-bold mb-3">تغییر پورت‌ها</h6>
        <form method="post" class="row g-3" style="max-width:560px">
          <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="changeport">
          <div class="col-12 col-md-6"><label class="form-label small">پورت SSH</label>
            <input name="sshport" type="number" class="form-control" min="1" max="65535" value="<?= (int)$s['sshport'] ?>"></div>
          <div class="col-12 col-md-6"><label class="form-label small">پورت UDP (محفوظ)</label>
            <input name="udpport" type="number" class="form-control" min="1" max="65535" value="<?= (int)$s['udpport'] ?>"></div>
          <div class="col-12 col-md-6"><label class="form-label small">پورت DropBear (۰ = نصب نشده/غیرفعال)</label>
            <input name="dropbearport" type="number" class="form-control" min="0" max="65535" value="<?= (int)($s['dropbearport'] ?? 0) ?>"></div>
          <div class="col-12 col-md-6"><label class="form-label small">پورت TUIC (۰ = غیرفعال)</label>
            <input name="tuicport" type="number" class="form-control" min="0" max="65535" value="<?= (int)($s['tuicport'] ?? 0) ?>"></div>
          <div class="col-12 col-md-6"><label class="form-label small">پورت OpenVPN (۰ = غیرفعال)</label>
            <input name="openvpnport" type="number" class="form-control" min="0" max="65535" value="<?= (int)($s['openvpnport'] ?? 0) ?>"></div>
          <div class="col-12 col-md-6"><label class="form-label small">DNS کانفیگ OpenVPN (خالی = DNS سرور)</label>
            <input name="ovpndns" type="text" class="form-control" dir="ltr" placeholder="178.22.122.100" value="<?= htmlspecialchars((string)($s['ovpndns'] ?? '')) ?>"></div>
          <div class="col-12"><button class="btn btn-primary"><i class="bi bi-arrow-repeat"></i> ذخیره و ری‌استارت SSH</button></div>
        </form>
      </div>

      <!-- tokens -->
      <div class="tab-pane fade <?= $activeTab === 'tokens' ? 'show active' : '' ?>" id="tab-tokens">
        <h6 class="fw-bold mb-3">توکن‌های API</h6>
        <form method="post" class="row g-2 align-items-end mb-4" style="max-width:760px">
          <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="createtoken">
          <div class="col-12 col-md-3"><label class="form-label small">IP مجاز (خالی = همه)</label><input name="tip" class="form-control" placeholder="1.2.3.4"></div>
          <div class="col-12 col-md-5"><label class="form-label small">توضیحات (برچسب آزاد)</label><input name="tdesc" class="form-control" placeholder="فروشگاه یا app.example.com"></div>
          <div class="col-12 col-md-2"><button class="btn btn-success w-100"><i class="bi bi-plus-lg"></i> ساخت توکن</button></div>
        </form>
        <p class="small text-muted mb-4" style="max-width:760px">
          اگر در «توضیحات» یک دامنه‌ی واقعی بنویسید (مثل <code>example.com</code>)، درخواست‌های API فقط از همان دامنه پذیرفته می‌شوند؛
          هر متن دیگری فقط برچسب است و محدودیتی ایجاد نمی‌کند.
          در صورت مشکل، لاگ را ببینید: <code>tail -n 20 /var/www/html/p/log/api.log</code> — یا <code>&debug=1</code> به درخواست اضافه کنید تا دلیل دقیق رد شدن در پاسخ بیاید.
        </p>
        <div class="table-responsive">
          <table class="table table-sm table-hover align-middle">
            <thead class="table-light"><tr><th>#</th><th>Token</th><th>IP مجاز</th><th>توضیحات</th><th>آخرین استفاده</th><th>عملیات</th></tr></thead>
            <tbody>
            <?php foreach ($tokens as $t): ?>
              <tr>
                <td><?= (int)$t['id'] ?></td>
                <td><code class="user-pass" data-pass="<?= htmlspecialchars($t['token']) ?>"><?= htmlspecialchars(substr($t['token'], 0, 12)) ?>...</code></td>
                <td><?= htmlspecialchars($t['ip']) ?: '<span class="text-muted">همه</span>' ?></td>
                <td><?= htmlspecialchars($t['description']) ?></td>
                <td class="small"><?= htmlspecialchars((string)($t['lastuse'] ?? '—')) ?></td>
                <td class="d-flex gap-1">
                  <form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>">
                    <input type="hidden" name="act" value="renewtoken"><input type="hidden" name="tid" value="<?= (int)$t['id'] ?>">
                    <button class="btn btn-sm btn-outline-warning" title="تمدید"><i class="bi bi-arrow-clockwise"></i></button></form>
                  <form method="post" onsubmit="return confirm('این توکن حذف شود؟')"><input type="hidden" name="csrf" value="<?= $csrf ?>">
                    <input type="hidden" name="act" value="deltoken"><input type="hidden" name="tid" value="<?= (int)$t['id'] ?>">
                    <button class="btn btn-sm btn-outline-danger" title="حذف"><i class="bi bi-trash3"></i></button></form>
                </td>
              </tr>
            <?php endforeach; if (!$tokens): ?>
              <tr><td colspan="6" class="text-center text-muted py-4">توکنی وجود ندارد</td></tr>
            <?php endif; ?>
            </tbody>
          </table>
        </div>
        <p class="small text-muted mb-0">API Endpoint: <code>http://<?= htmlspecialchars(server_ip()) ?>/apiV1/api.php</code> (POST با پارامتر token)</p>
      </div>

      <!-- backup -->
      <div class="tab-pane fade <?= $activeTab === 'backup' ? 'show active' : '' ?>" id="tab-backup">
        <div class="d-flex flex-wrap gap-2 mb-3">
          <a href="backup.php?act=new" class="btn btn-success"><i class="bi bi-cloud-arrow-down"></i> پشتیبان جدید</a>
          <a href="backup.php?act=download&file=<?= count($backups) ? basename($backups[0]) : '' ?>" class="btn btn-outline-primary"><i class="bi bi-download"></i> دانلود آخرین پشتیبان</a>
          <form method="post" onsubmit="return confirm('همه پشتیبان‌ها حذف شوند؟')" class="d-inline"><input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="act" value="delallbackup"><button class="btn btn-outline-danger"><i class="bi bi-x-circle"></i> حذف همه پشتیبان‌ها</button></form>
          <form method="post" onsubmit="return confirm('همه کاربران پنل و سیستم حذف شوند؟')" class="d-inline"><input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="act" value="delallusers"><button class="btn btn-danger"><i class="bi bi-person-x"></i> حذف همه کاربران</button></form>
          <form method="post" class="d-inline"><input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="act" value="importserver"><button class="btn btn-outline-dark"><i class="bi bi-person-down"></i> وارد کردن کاربران سرور</button></form>
        </div>
        <form method="post" enctype="multipart/form-data" class="row g-2 align-items-end border rounded p-3 mb-3" style="max-width:640px">
          <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="uploadrestore">
          <div class="col-12"><div class="alert alert-secondary py-2 small mb-2">
            <i class="bi bi-arrow-repeat"></i> فایل .sql نسخه‌های دیگر هم پشتیبانی می‌شود — ساختار دیتابیس خودکار تشخیص داده شده و کاربران، ترافیک، توکن‌های API و اطلاعات مدیر به ProSn منتقل می‌شود.
          </div></div>
          <div class="col-12 col-md-8"><label class="form-label small">بازیابی از فایل پشتیبان آپلودی (.sql)</label>
            <input type="file" name="sqlfile" accept=".sql" class="form-control" required></div>
          <div class="col-12 col-md-4"><button class="btn btn-primary w-100"><i class="bi bi-upload"></i> آپلود و بازگردانی</button></div>
        </form>
        <div class="table-responsive">
          <table class="table table-sm table-hover align-middle">
            <thead class="table-light"><tr><th>فایل</th><th>حجم</th><th>تاریخ</th><th>عملیات</th></tr></thead>
            <tbody>
            <?php foreach ($backups as $b): $f = basename($b); ?>
              <tr>
                <td><code><?= htmlspecialchars($f) ?></code></td>
                <td><?= number_format(filesize($b) / 1024, 1) ?> KB</td>
                <td class="small"><?= date('Y-m-d H:i', filemtime($b)) ?></td>
                <td class="d-flex gap-1">
                  <a href="backup.php?act=download&file=<?= urlencode($f) ?>" class="btn btn-sm btn-outline-primary"><i class="bi bi-download"></i></a>
                  <form method="post" onsubmit="return confirm('این پشتیبان بازگردانی شود؟')"><input type="hidden" name="csrf" value="<?= $csrf ?>">
                    <input type="hidden" name="act" value="togglebackup"><input type="hidden" name="bfile" value="<?= htmlspecialchars($f) ?>">
                    <button class="btn btn-sm btn-outline-success" title="بازگردانی"><i class="bi bi-arrow-counterclockwise"></i></button></form>
                  <form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>">
                    <input type="hidden" name="act" value="delbackup"><input type="hidden" name="bfile" value="<?= htmlspecialchars($f) ?>">
                    <button class="btn btn-sm btn-outline-danger" title="حذف"><i class="bi bi-trash3"></i></button></form>
                </td>
              </tr>
            <?php endforeach; if (!$backups): ?>
              <tr><td colspan="4" class="text-center text-muted py-4">پشتیبانی وجود ندارد</td></tr>
            <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>

      <!-- telegram -->
      <div class="tab-pane fade <?= $activeTab === 'telegram' ? 'show active' : '' ?>" id="tab-telegram">
        <form method="post" class="row g-3 mb-4" style="max-width:640px">
          <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="telegram">
          <div class="col-12 col-md-7"><label class="form-label small">Bot Token</label><input name="botToken" class="form-control" value="<?= htmlspecialchars((string)$s['botToken']) ?>"></div>
          <div class="col-12 col-md-5"><label class="form-label small">Admin ID</label><input name="adminId" class="form-control" value="<?= htmlspecialchars((string)$s['adminId']) ?>"></div>
          <div class="col-12 d-flex gap-2">
            <button class="btn btn-primary"><i class="bi bi-check-lg"></i> ذخیره</button>
            <button type="submit" name="act" value="tgtest" class="btn btn-outline-secondary"><i class="bi bi-send"></i> تست اتصال</button>
          </div>
        </form>
        <form method="post" class="row g-3 mb-4" style="max-width:640px">
          <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="tgmessages">
          <div class="col-12"><label class="form-label small">متن پیام تمدید ({finishdate} پشتیبانی می‌شود)</label>
            <textarea name="renewmsg" class="form-control" rows="2"><?= htmlspecialchars((string)($s['renewmsg'] ?? 'اشتراک شما تا {finishdate} تمدید شد ✅')) ?></textarea></div>
          <div class="col-12"><label class="form-label small">متن پیام اتمام ترافیک</label>
            <textarea name="trafficmsg" class="form-control" rows="2"><?= htmlspecialchars((string)($s['trafficmsg'] ?? 'ترافیک اشتراک شما به پایان رسید ❌')) ?></textarea></div>
          <div class="col-12"><label class="form-label small">متن پیام انقضا</label>
            <textarea name="expiremsg" class="form-control" rows="2"><?= htmlspecialchars((string)($s['expiremsg'] ?? 'اشتراک شما منقضی شد ⏳')) ?></textarea></div>
          <div class="col-12"><button class="btn btn-primary"><i class="bi bi-check-lg"></i> ذخیره متن‌ها</button></div>
        </form>
        <form method="post" class="row g-3" style="max-width:640px">
          <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="tgsendall">
          <div class="col-12"><label class="form-label small">ارسال پیام به همه کاربران تلگرام‌دار</label>
            <textarea name="msgall" class="form-control" rows="2" placeholder="متن پیام..."></textarea></div>
          <div class="col-12"><button class="btn btn-outline-dark"><i class="bi bi-send-fill"></i> ارسال به همه</button></div>
        </form>
        <form method="post" class="row g-2 border rounded p-3" style="max-width:640px">
          <input type="hidden" name="csrf" value="<?= $csrf ?>">
          <input type="hidden" name="act" value="tgwebhook">
          <input type="hidden" name="mode" value="">
          <div class="col-12"><label class="form-label small">وب‌هوک ربات (تعاملی): تنظیم یا حذف — برای دستورهای /status و /link کاربران</label></div>
          <div class="col-12 col-md-6"><button type="submit" class="btn btn-outline-success w-100" onclick="this.form.mode.value='set'"><i class="bi bi-link-45deg"></i> تنظیم وب‌هوک</button></div>
          <div class="col-12 col-md-6"><button type="submit" class="btn btn-outline-danger w-100" onclick="this.form.mode.value='delete'"><i class="bi bi-link-slash"></i> حذف وب‌هوک</button></div>
        </form>
      </div>

      <!-- gift -->
      <div class="tab-pane fade <?= $activeTab === 'gift' ? 'show active' : '' ?>" id="tab-gift">
        <h6 class="fw-bold mb-3">هدیه روزانه</h6>
        <form method="post" class="row g-3" style="max-width:640px">
          <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="gift">
          <div class="col-12 col-md-6"><label class="form-label small">افزودن روز هدیه (به همه)</label>
            <input name="gift_days" type="number" min="0" class="form-control" placeholder="مثلا 7"></div>
          <div class="col-12 col-md-6"><label class="form-label small">افزودن ترافیک هدیه (MB به همه)</label>
            <input name="gift_traffic" type="number" min="0" class="form-control" placeholder="مثلا 2048"></div>
          <div class="col-12"><button class="btn btn-primary"><i class="bi bi-gift"></i> اعمال هدیه</button></div>
        </form>
      </div>

      <!-- expired -->
      <div class="tab-pane fade <?= $activeTab === 'expired' ? 'show active' : '' ?>" id="tab-expired">
        <h6 class="fw-bold mb-3">حذف خودکار کاربران منقضی</h6>
        <form method="post" class="row g-3" style="max-width:520px">
          <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="expiredconfig">
          <div class="col-12"><label class="form-label small">حذف کاربر بعد از چند روز از انقضا؟ (0 = غیرفعال)</label>
            <input name="expireddays" type="number" min="0" class="form-control" value="<?= (int)$s['expireddays'] ?>"></div>
          <div class="col-12"><button class="btn btn-primary"><i class="bi bi-check-lg"></i> ذخیره</button></div>
        </form>
      </div>

      <!-- banner -->
      <div class="tab-pane fade <?= $activeTab === 'banner' ? 'show active' : '' ?>" id="tab-banner">
        <h6 class="fw-bold mb-3">پیام اتصال (Banner هنگام SSH)</h6>
        <form method="post" style="max-width:640px">
          <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="connmessage">
          <textarea name="connectionmessage" class="form-control" rows="4"><?= htmlspecialchars((string)($s['connectionmessage'] ?? '')) ?></textarea>
          <button class="btn btn-primary mt-3"><i class="bi bi-check-lg"></i> ذخیره پیام</button>
        </form>
      </div>

      <!-- autobackup -->
      <div class="tab-pane fade <?= $activeTab === 'autobackup' ? 'show active' : '' ?>" id="tab-autobackup">
        <h6 class="fw-bold mb-3">پشتیبان‌گیری خودکار</h6>
        <form method="post" class="row g-3" style="max-width:520px">
          <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="autobackup">
          <div class="col-12"><label class="form-label small">بازه پشتیبان‌گیری</label>
            <select name="autobackup" class="form-select">
              <?php foreach (['off' => 'غیرفعال', '6' => 'هر ۶ ساعت', '12' => 'هر ۱۲ ساعت', '24' => 'روزانه'] as $v => $l): ?>
                <option value="<?= $v ?>" <?= $s['autobackup'] === $v ? 'selected' : '' ?>><?= $l ?></option>
              <?php endforeach; ?>
            </select></div>
          <div class="col-12"><button class="btn btn-primary"><i class="bi bi-check-lg"></i> ذخیره</button></div>
        </form>
      </div>

      <!-- antihacker -->
      <div class="tab-pane fade <?= $activeTab === 'antihacker' ? 'show active' : '' ?>" id="tab-antihacker">
        <h6 class="fw-bold mb-3">ضدهاکر — قفل خودکار ورود مدیر</h6>
        <form method="post" class="row g-3" style="max-width:520px">
          <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="antihacker">
          <div class="col-12 col-md-6"><label class="form-label small">حداکثر تلاش ناموفق</label>
            <input name="ahmax" type="number" min="1" max="50" class="form-control" value="<?= (int)($s['antihackermax'] ?? 5) ?>"></div>
          <div class="col-12 col-md-6"><label class="form-label small">مدت قفل (دقیقه)</label>
            <input name="ahlock" type="number" min="1" max="1440" class="form-control" value="<?= (int)($s['antihackerlock'] ?? 10) ?>"></div>
          <div class="col-12"><button class="btn btn-primary"><i class="bi bi-check-lg"></i> ذخیره</button></div>
        </form>
        <p class="text-muted small mt-3 mb-0">پس از رسیدن به حد تلاش ناموفق، ورود تا پایان مدت قفل مسدود می‌شود.</p>
      </div>

    </div>
  </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
/* show full token on click */
document.querySelectorAll('.user-pass').forEach(el => {
  el.addEventListener('click', () => {
    const shown = el.dataset.shown === '1';
    el.textContent = shown ? el.textContent : el.dataset.pass;
    el.dataset.shown = shown ? '0' : '1';
  });
});
</script>
</body>
</html>
