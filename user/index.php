<?php
require_once __DIR__ . '/../p/db.php';
require_once __DIR__ . '/../p/functions.php';

session_start();
if (empty($_SESSION['vpn_user'])) {
    header('Location: login.php');
    exit;
}
$username = (string)$_SESSION['vpn_user'];
$user = check_user_exists($username);
if (!$user) {
    header('Location: logout.php');
    exit;
}

global $PANEL_TITLE, $PANEL_VERSION;
$s = get_setting();
$sshPort = (int)($s['sshport'] ?? 22);
$ip = server_ip();
$sshLink = 'ssh://' . $username . '@' . $ip . ':' . $sshPort;

$statusTxt = user_status($user);
$statusBadge = $statusTxt === 'Active' ? 'success' : ($statusTxt === 'Expired' ? 'danger' : 'secondary');
$userCls = $statusTxt === 'Active' ? 'text-success' : ($statusTxt === 'Expired' ? 'text-danger' : '');

$usedMB  = (int)$user['upload'] + (int)$user['download'];
$limitMB = (int)$user['traffic'];
$pct = $limitMB > 0 ? min(100, round($usedMB / $limitMB * 100)) : 0;

$onlineMap = online_count_map();
$onlineNow = (int)($onlineMap[$username] ?? 0);
$multi = (int)$user['multiuser'];

/* QR image via qrencode */
$qrData = null;
$qrOut = shell_exec('qrencode -t PNG -s 6 -o - ' . escapeshellarg($sshLink) . ' 2>/dev/null');
if ($qrOut) $qrData = 'data:image/png;base64,' . base64_encode($qrOut);

/* remaining time: days + hours (negative + red when expired) */
$remTxt = '—'; $remCls = '';
$fd = (string)($user['finishdate'] ?? '');
if ($fd === '2100-01-01') {
    $remTxt = 'شروع نشده (اولین اتصال)';
} elseif ($fd === '' || $fd === null) {
    $remTxt = 'بدون انقضا';
    $remCls = 'text-success';
} else {
    $diff = (int)strtotime($fd . ' 23:59:59') - time();
    if ($diff >= 0) {
        $d = intdiv($diff, 86400);
        $h = intdiv($diff % 86400, 3600);
        $remTxt = $d . ' روز و ' . $h . ' ساعت باقی مانده';
        $remCls = 'text-success fw-bold';
    } else {
        $a = abs($diff);
        $d = intdiv($a, 86400);
        $h = intdiv($a % 86400, 3600);
        $remTxt = '-' . $d . ' روز و -' . $h . ' ساعت';
        $remCls = 'text-danger fw-bold';
    }
}

$ovpnReady = (int)($s['openvpnport'] ?? 0) > 0 && is_file('/var/www/html/p/openvpn/client.ovpn');
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>حساب من | <?= htmlspecialchars($PANEL_TITLE) ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.rtl.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/gh/rastikerdar/vazirmatn@v33.003/Vazirmatn-font-face.css" rel="stylesheet">
<style>
  body { font-family: Vazirmatn, Tahoma, sans-serif; background: #f1f5f9; }
  code { direction: ltr; display: inline-block; }
</style>
</head>
<body>
<nav class="navbar navbar-dark bg-dark">
  <div class="container-fluid px-3 px-md-4">
    <span class="navbar-brand fw-bold"><i class="bi bi-person-circle text-primary"></i> <?= htmlspecialchars($PANEL_TITLE) ?></span>
    <a href="logout.php" class="btn btn-outline-light btn-sm"><i class="bi bi-box-arrow-right"></i> خروج</a>
  </div>
</nav>

<div class="container py-4" style="max-width:820px">
  <div class="d-flex align-items-center justify-content-between mb-3">
    <h4 class="fw-bold mb-0 <?= $userCls ?>"><i class="bi bi-person-badge me-2"></i><?= htmlspecialchars($username) ?></h4>
    <span class="badge bg-<?= $statusBadge ?> fs-6"><?= $statusTxt === 'Active' ? 'فعال' : ($statusTxt === 'Expired' ? 'منقضی' : 'غیرفعال') ?></span>
  </div>

  <div class="card border-0 shadow-sm mb-3">
    <div class="card-body">
      <div class="row g-3 text-center">
        <div class="col-4">
          <div class="text-muted small">ترافیک مصرفی</div>
          <div class="fw-bold"><?= number_format($usedMB / 1024, 2) ?> GB</div>
        </div>
        <div class="col-4">
          <div class="text-muted small">سقف ترافیک</div>
          <div class="fw-bold"><?= $limitMB > 0 ? number_format($limitMB / 1024, 2) . ' GB' : 'نامحدود' ?></div>
        </div>
        <div class="col-4">
          <div class="text-muted small">اتصال آنلاین</div>
          <div class="fw-bold"><?= $onlineNow ?> / <?= $multi ?></div>
        </div>
      </div>
      <div class="progress mt-3" style="height:8px">
        <div class="progress-bar <?= $pct > 90 ? 'bg-danger' : ($pct > 70 ? 'bg-warning' : 'bg-primary') ?>" style="width:<?= $pct ?>%"></div>
      </div>
    </div>
  </div>

  <div class="card border-0 shadow-sm mb-3">
    <ul class="list-group list-group-flush">
      <li class="list-group-item d-flex justify-content-between"><span class="text-muted">زمان باقی‌مانده</span><span class="<?= $remCls ?>"><?= htmlspecialchars($remTxt) ?></span></li>
      <li class="list-group-item d-flex justify-content-between"><span class="text-muted">سرور</span><span><code><?= htmlspecialchars($ip) ?></code></span></li>
      <li class="list-group-item d-flex justify-content-between"><span class="text-muted">پورت</span><span><code><?= $sshPort ?></code></span></li>
      <li class="list-group-item d-flex justify-content-between"><span class="text-muted">لینک اتصال</span><span><code><?= htmlspecialchars($sshLink) ?></code></span></li>
    </ul>
  </div>

  <?php if ($ovpnReady): ?>
  <div class="card border-0 shadow-sm text-center mb-3">
    <div class="card-body">
      <h6 class="fw-bold mb-2"><i class="bi bi-shield-lock"></i> اتصال OpenVPN</h6>
      <p class="small text-muted mb-3">همه کاربران با یک فایل کانفیگ مشترک وصل می‌شوند؛ فقط نام کاربری و رمز پنل خود را وارد کنید. DNS سرور داخل کانفیگ تنظیم شده است.</p>
      <a href="/p/ovpn.php" class="btn btn-success"><i class="bi bi-download"></i> دانلود کانفیگ OpenVPN</a>
    </div>
  </div>
  <?php endif; ?>

  <?php if ($qrData): ?>
  <div class="card border-0 shadow-sm text-center">
    <div class="card-body">
      <h6 class="fw-bold mb-3"><i class="bi bi-qr-code"></i> QR اتصال</h6>
      <img src="<?= $qrData ?>" class="img-fluid border rounded p-2" style="max-width:240px" alt="QR">
      <p class="small text-muted mt-2 mb-0">این کد را در کلاینت خود اسکن کنید</p>
    </div>
  </div>
  <?php endif; ?>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
