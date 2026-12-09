<?php
require_once __DIR__ . '/auth.php';

global $PANEL_TITLE, $PANEL_VERSION;

/* ---------------- stats ---------------- */
$totalUsers    = (int)db_fetch_value("SELECT COUNT(*) FROM users");
$onlineList    = online_users();
$onlineCount   = count($onlineList);
$activeUsers   = (int)db_fetch_value("SELECT COUNT(*) FROM users WHERE enable = 'true' AND (finishdate IS NULL OR finishdate >= CURDATE() OR finishdate = '2100-01-01')");
$deactiveUsers = max(0, $totalUsers - $activeUsers);
$memPct = server_memory_percent();
$cpuPct = server_cpu_percent();
$hddPct = server_disk_percent();
$st = server_traffic_bytes();
$serverRxGB = number_format($st['rx'] / 1073741824, 2);
$serverTxGB = number_format($st['tx'] / 1073741824, 2);
$usersTrafficMB = (int)db_fetch_value("SELECT COALESCE(SUM(upload + download), 0) FROM users");
$usersTrafficGB = number_format($usersTrafficMB / 1024, 2);

/* ---------------- filters ---------------- */
$q      = trim((string)($_GET['q'] ?? ''));
$status = trim((string)($_GET['status'] ?? ''));
$users  = db_fetch_all("SELECT * FROM users ORDER BY id DESC");
$onlineMap = online_count_map();

/* most used users (top 5 by consumed traffic) */
$topUsers = db_fetch_all("SELECT username, upload, download FROM users ORDER BY (upload + download) DESC LIMIT 5");

/* daily traffic log (last 14 days) for the chart */
$trafficRows = db_fetch_all(
    "SELECT d, upload, download FROM trafficlog
     WHERE d >= DATE_SUB(CURDATE(), INTERVAL 13 DAY) ORDER BY d"
);

function status_filter(array $u): string {
    return user_status($u);
}
$users = array_values(array_filter($users, function ($u) use ($q, $status) {
    if ($q !== '' && mb_stripos((string)$u['username'], $q) === false && mb_stripos((string)$u['mobile'], $q) === false) return false;
    if ($status !== '' && status_filter($u) !== $status) return false;
    return true;
}));

$csrf = csrf_token();
$sshPort = (int)(get_setting()['sshport'] ?? 22);
$serverIp = server_ip();
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>داشبورد | <?= htmlspecialchars($PANEL_TITLE) ?></title>
<script>document.documentElement.setAttribute('data-bs-theme', localStorage.getItem('prosn-theme') || 'light');</script>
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
      <span class="badge bg-secondary small ms-1">v<?= htmlspecialchars($PANEL_VERSION) ?></span>
    </a>
    <div class="d-flex align-items-center gap-2">
      <a href="setting.php" class="btn btn-outline-light btn-sm"><i class="bi bi-gear"></i> تنظیمات</a>
      <a href="/user/" target="_blank" class="btn btn-outline-light btn-sm d-none d-md-inline-block"><i class="bi bi-person-badge"></i> پنل کاربر</a>
      <button id="btnTheme" class="btn btn-outline-light btn-sm" title="حالت شب/روز"><i class="bi bi-moon-stars"></i></button>
      <a href="logout.php" class="btn btn-outline-danger btn-sm"><i class="bi bi-box-arrow-right"></i> خروج</a>
    </div>
  </div>
</nav>

<div class="container-fluid px-3 px-md-4 py-4">

  <!-- stat cards -->
  <div class="row g-3 mb-4">
    <?php
    $cards = [
      ['کل کاربران', $totalUsers, 'bi-people-fill', 'primary'],
      ['کاربران آنلاین', $onlineCount, 'bi-broadcast-pin', 'success'],
      ['کاربران فعال', $activeUsers, 'bi-person-check-fill', 'info'],
      ['غیرفعال / منقضی', $deactiveUsers, 'bi-person-x-fill', 'danger'],
    ];
    foreach ($cards as $c): ?>
    <div class="col-6 col-md-3">
      <div class="card stat-card shadow-sm h-100 border-0">
        <div class="card-body d-flex align-items-center justify-content-between">
          <div>
            <div class="text-muted small"><?= $c[0] ?></div>
            <div class="fs-2 fw-bold"><?= number_format($c[1]) ?></div>
          </div>
          <i class="bi <?= $c[2] ?> text-<?= $c[3] ?> stat-icon"></i>
        </div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>

  <!-- server health -->
  <div class="row g-3 mb-4">
    <div class="col-12 col-md-6 col-lg-2">
      <div class="card border-0 shadow-sm h-100"><div class="card-body">
        <div class="d-flex justify-content-between small mb-1"><span>RAM</span><span class="fw-bold"><?= $memPct ?>%</span></div>
        <div class="progress" style="height:8px"><div class="progress-bar bg-success" style="width:<?= $memPct ?>%"></div></div>
      </div></div>
    </div>
    <div class="col-12 col-md-6 col-lg-2">
      <div class="card border-0 shadow-sm h-100"><div class="card-body">
        <div class="d-flex justify-content-between small mb-1"><span>CPU</span><span class="fw-bold"><?= $cpuPct ?>%</span></div>
        <div class="progress" style="height:8px"><div class="progress-bar bg-warning" style="width:<?= $cpuPct ?>%"></div></div>
      </div></div>
    </div>
    <div class="col-12 col-md-6 col-lg-2">
      <div class="card border-0 shadow-sm h-100"><div class="card-body">
        <div class="d-flex justify-content-between small mb-1"><span>HDD</span><span class="fw-bold"><?= $hddPct ?>%</span></div>
        <div class="progress" style="height:8px"><div class="progress-bar bg-danger" style="width:<?= $hddPct ?>%"></div></div>
      </div></div>
    </div>
    <div class="col-12 col-md-6 col-lg-3">
      <div class="card border-0 shadow-sm h-100"><div class="card-body">
        <div class="text-muted small">ترافیک سرور (RX / TX)</div>
        <div class="fw-bold"><?= $serverRxGB ?> / <?= $serverTxGB ?> GB</div>
      </div></div>
    </div>
    <div class="col-12 col-md-6 col-lg-3">
      <div class="card border-0 shadow-sm h-100"><div class="card-body">
        <div class="text-muted small">مصرف کل کاربران</div>
        <div class="fw-bold"><?= $usersTrafficGB ?> GB</div>
      </div></div>
    </div>
  </div>

  <!-- daily traffic chart + most used users -->
  <div class="row g-3 mb-4">
    <div class="col-12 col-lg-8">
      <div class="card border-0 shadow-sm h-100"><div class="card-body">
        <div class="text-muted small mb-2"><i class="bi bi-graph-up"></i> ترافیک روزانه کاربران (۱۴ روز اخیر)</div>
        <canvas id="trafficChart" height="90"></canvas>
      </div></div>
    </div>
    <div class="col-12 col-lg-4">
      <div class="card border-0 shadow-sm h-100"><div class="card-body">
        <div class="text-muted small mb-2"><i class="bi bi-trophy"></i> پر مصرف‌ترین کاربران</div>
        <?php if (!$topUsers): ?>
          <div class="text-muted small py-3">هنوز کاربری ثبت نشده</div>
        <?php else: $maxUsed = max(1, max(array_map(fn ($t) => (int)$t['upload'] + (int)$t['download'], $topUsers))); ?>
        <?php foreach ($topUsers as $t): $used = (int)$t['upload'] + (int)$t['download']; $wpct = round($used / $maxUsed * 100); ?>
          <div class="mb-2">
            <div class="d-flex justify-content-between small">
              <span class="fw-bold"><?= htmlspecialchars((string)$t['username']) ?></span>
              <span><?= number_format($used / 1024, 2) ?> GB</span>
            </div>
            <div class="progress" style="height:5px"><div class="progress-bar bg-info" style="width:<?= $wpct ?>%"></div></div>
          </div>
        <?php endforeach; ?>
        <?php endif; ?>
      </div></div>
    </div>
  </div>

  <!-- toolbar -->
  <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <button class="btn btn-success" data-bs-toggle="modal" data-bs-target="#modalAddUser"><i class="bi bi-plus-lg"></i> افزودن کاربر</button>
    <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#modalBulk"><i class="bi bi-people-fill"></i> ساخت گروهی</button>
    <button class="btn btn-outline-info" id="btnOnline" data-bs-toggle="modal" data-bs-target="#modalOnline"><i class="bi bi-broadcast-pin"></i> کاربران آنلاین</button>
    <button class="btn btn-outline-secondary" id="btnExport"><i class="bi bi-file-earmark-arrow-down"></i> خروجی اکسل (CSV)</button>
    <a href="ovpn.php" class="btn btn-outline-success" title="کانفیگ واحد OpenVPN - همه کاربران با همین فایل وصل می‌شوند"><i class="bi bi-shield-lock"></i> کانفیگ OpenVPN</a>
    <button class="btn btn-outline-warning" id="btnResetAll" title="بازنشانی ترافیک همه کاربران"><i class="bi bi-arrow-counterclockwise"></i> صفر کردن ترافیک همه</button>
    <form class="d-flex gap-2 ms-auto" method="get">
      <input type="search" name="q" class="form-control form-control-sm" style="width:180px" placeholder="جستجوی کاربر..." value="<?= htmlspecialchars($q) ?>">
      <select name="status" class="form-select form-select-sm" style="width:140px">
        <option value="">همه وضعیت‌ها</option>
        <option value="Active"   <?= $status === 'Active'   ? 'selected' : '' ?>>فعال</option>
        <option value="Expired"  <?= $status === 'Expired'  ? 'selected' : '' ?>>منقضی</option>
        <option value="Deactive" <?= $status === 'Deactive' ? 'selected' : '' ?>>غیرفعال</option>
      </select>
      <button class="btn btn-sm btn-outline-secondary"><i class="bi bi-funnel"></i></button>
    </form>
  </div>

  <!-- users table -->
  <div class="card border-0 shadow-sm">
    <div class="table-responsive">
      <table class="table table-hover align-middle mb-0 users-table">
        <thead class="table-light">
          <tr>
            <th>#</th><th>نام کاربری</th><th>رمز عبور</th><th>موبایل / ایمیل</th>
            <th>زمان باقی‌مانده</th><th style="min-width:160px">ترافیک</th>
            <th>آنلاین</th><th>وضعیت</th><th>عملیات</th>
          </tr>
        </thead>
        <tbody>
        <?php if (!$users): ?>
          <tr><td colspan="9" class="text-center text-muted py-5">هیچ کاربری یافت نشد — از دکمه «افزودن کاربر» اولین کاربر را بسازید</td></tr>
        <?php endif; ?>
        <?php foreach ($users as $u):
          $statusTxt = status_filter($u);
          $badge = $statusTxt === 'Active' ? 'success' : ($statusTxt === 'Expired' ? 'danger' : 'secondary');
          $rowCls = $statusTxt === 'Active' ? 'row-active' : ($statusTxt === 'Expired' ? 'row-expired' : '');
          $userCls = $statusTxt === 'Active' ? 'text-success' : ($statusTxt === 'Expired' ? 'text-danger' : '');
          $usedMB = (int)$u['upload'] + (int)$u['download'];
          $limitMB = (int)$u['traffic'];
          $pct = $limitMB > 0 ? min(100, round($usedMB / $limitMB * 100)) : 0;
          $onlineNow = (int)($onlineMap[$u['username']] ?? 0);
          $multi = (int)$u['multiuser'];
          $overOnline = $onlineNow > $multi;

          /* remaining time instead of raw dates: days + hours, negative (red) when expired */
          $fd = (string)($u['finishdate'] ?? '');
          if ($fd === '2100-01-01') {
              $remTxt = 'شروع نشده (اولین اتصال)';
              $remCls = '';
              $remTitle = 'finishdate: 2100-01-01 — از اولین اتصال محاسبه می‌شود';
          } elseif ($fd === '' || $fd === null) {
              $remTxt = 'بدون انقضا';
              $remCls = 'text-success';
              $remTitle = 'تاریخ پایانی تعیین نشده است';
          } else {
              $diff = (int)strtotime($fd . ' 23:59:59') - time();
              if ($diff >= 0) {
                  $d = intdiv($diff, 86400);
                  $h = intdiv($diff % 86400, 3600);
                  $remTxt = $d . ' روز و ' . $h . ' ساعت';
                  $remCls = 'text-success fw-bold';
              } else {
                  $a = abs($diff);
                  $d = intdiv($a, 86400);
                  $h = intdiv($a % 86400, 3600);
                  $remTxt = '-' . $d . ' روز و -' . $h . ' ساعت';
                  $remCls = 'text-danger fw-bold';
              }
              $remTitle = 'تاریخ پایان: ' . $fd;
          }
        ?>
          <tr class="<?= $rowCls ?>" data-username="<?= htmlspecialchars($u['username']) ?>">
            <td><?= (int)$u['id'] ?></td>
            <td class="fw-bold username-cell <?= $userCls ?>"><?= htmlspecialchars($u['username']) ?></td>
            <td><code class="user-pass" data-pass="<?= htmlspecialchars($u['password']) ?>">••••••</code></td>
            <td class="small"><?= htmlspecialchars($u['mobile']) ?><br><span class="text-muted"><?= htmlspecialchars($u['email']) ?></span><br><span class="badge bg-light text-dark border">معرف: <?= htmlspecialchars((string)($u['referral'] ?? '') ?: '—') ?></span></td>
            <td class="small rem-cell <?= $remCls ?>" title="<?= htmlspecialchars($remTitle) ?>"><?= htmlspecialchars($remTxt) ?></td>
            <td class="td-traffic">
              <div class="small mb-1">
                <?= number_format($usedMB / 1024, 2) ?> GB
                <?= $limitMB > 0 ? '/ ' . number_format($limitMB / 1024, 2) . ' GB' : '/ <span class="badge bg-info text-dark">نامحدود</span>' ?>
              </div>
              <div class="progress" style="height:6px">
                <div class="progress-bar <?= $pct > 90 ? 'bg-danger' : ($pct > 70 ? 'bg-warning' : 'bg-primary') ?>" style="width:<?= $pct ?>%"></div>
              </div>
            </td>
            <td><span class="badge online-badge <?= $overOnline ? 'bg-danger' : 'bg-light text-dark border' ?>"><?= $onlineNow ?> / <?= $multi ?></span></td>
            <td><span class="badge status-badge bg-<?= $badge ?>"><?= $statusTxt === 'Active' ? 'فعال' : ($statusTxt === 'Expired' ? 'منقضی' : 'غیرفعال') ?></span></td>
            <td>
              <div class="d-flex gap-1 op-buttons">
                <button class="btn btn-sm btn-outline-primary op-edit"    title="ویرایش"><i class="bi bi-pencil-square"></i></button>
                <button class="btn btn-sm btn-outline-warning op-renew"   title="تمدید"><i class="bi bi-lightning-charge-fill"></i></button>
                <button class="btn btn-sm btn-outline-secondary op-suspend <?= $u['enable'] === 'true' ? '' : 'op-unsuspend' ?>"
                        title="<?= $u['enable'] === 'true' ? 'معلق کردن' : 'رفع تعلیق' ?>">
                  <i class="bi <?= $u['enable'] === 'true' ? 'bi-pause-circle' : 'bi-play-circle' ?>"></i>
                </button>
                <button class="btn btn-sm btn-outline-info op-reset"      title="بازنشانی ترافیک"><i class="bi bi-arrow-repeat"></i></button>
                <button class="btn btn-sm btn-outline-secondary op-log"   title="لاگ ورود/خروج"><i class="bi bi-journal-text"></i></button>
                <button class="btn btn-sm btn-outline-dark op-qr"         title="QR اتصال"><i class="bi bi-qr-code"></i></button>
                <button class="btn btn-sm btn-outline-danger op-del"      title="حذف"><i class="bi bi-trash3"></i></button>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<!-- ============ Add User Modal ============ -->
<div class="modal fade" id="modalAddUser" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header bg-success text-white"><h6 class="modal-title"><i class="bi bi-plus-lg"></i> افزودن کاربر جدید</h6>
        <button class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div>
      <form id="formAddUser" class="modal-body">
        <div class="row g-3">
          <div class="col-6"><label class="form-label small">نام کاربری *</label><input name="username" class="form-control" required pattern="[a-zA-Z][a-zA-Z0-9._-]{1,31}" title="حرف اول، بعد حروف/عدد/نقطه/خط تیره (حداکثر ۳۲)"></div>
          <div class="col-6"><label class="form-label small">رمز عبور *</label><input name="password" class="form-control" required></div>
          <div class="col-6"><label class="form-label small">موبایل</label><input name="mobile" class="form-control"></div>
          <div class="col-6"><label class="form-label small">ایمیل</label><input name="email" type="email" class="form-control"></div>
          <div class="col-6"><label class="form-label small">اتصال همزمان (multiuser)</label><input name="multiuser" type="number" min="1" value="1" class="form-control"></div>
          <div class="col-6"><label class="form-label small">ترافیک (GB، خالی = نامحدود)</label><input name="traffic_gb" type="number" min="0" step="0.1" class="form-control"></div>
          <div class="col-6"><label class="form-label small">مدت اشتراک (روز)</label><input name="days" type="number" min="0" value="30" class="form-control"></div>
          <div class="col-6"><label class="form-label small">تاریخ پایان دستی (اختیاری)</label><input name="finishdate" type="date" class="form-control"></div>
          <div class="col-12 form-check form-switch">
            <input class="form-check-input" type="checkbox" name="firstconn" id="firstconn" checked>
            <label class="form-check-label small" for="firstconn">شروع اشتراک از اولین اتصال (finishdate = 2100-01-01)</label>
          </div>
        </div>
      </form>
      <div class="modal-footer">
        <button class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
        <button class="btn btn-success" id="btnAddUser">ثبت کاربر</button>
      </div>
    </div>
  </div>
</div>

<!-- ============ Bulk Users Modal ============ -->
<div class="modal fade" id="modalBulk" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header bg-primary text-white"><h6 class="modal-title"><i class="bi bi-people-fill"></i> افزودن کاربران به صورت گروهی</h6>
        <button class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div>
      <form id="formBulk" class="modal-body">
        <div class="row g-3">
          <div class="col-6"><label class="form-label small">تعداد کاربر *</label><input name="count" type="number" min="1" max="100" value="1" class="form-control" required></div>
          <div class="col-6"><label class="form-label small">پیشوند نام کاربری *</label><input name="prefix" class="form-control" required pattern="[a-zA-Z][a-zA-Z0-9._-]{0,20}" placeholder="user"></div>
          <div class="col-6"><label class="form-label small">شماره شروع</label><input name="startnum" type="number" min="1" value="1" class="form-control"></div>
          <div class="col-6"><label class="form-label small">حالت رمز عبور</label>
            <select name="passmode" class="form-select">
              <option value="random">تصادفی</option>
              <option value="same">مثل نام کاربری</option>
              <option value="fixed">ثابت</option>
            </select></div>
          <div class="col-6"><label class="form-label small">نوع رمز تصادفی</label>
            <select name="passtype" class="form-select">
              <option value="alnum">حروف + عدد</option>
              <option value="num">فقط عدد</option>
              <option value="alpha">فقط حروف</option>
            </select></div>
          <div class="col-6"><label class="form-label small">طول رمز تصادفی</label><input name="passlen" type="number" min="4" max="32" value="8" class="form-control"></div>
          <div class="col-6"><label class="form-label small">رمز ثابت (در حالت fixed)</label><input name="fixedpass" class="form-control"></div>
          <div class="col-6"><label class="form-label small">ترافیک هر کاربر (GB، خالی=نامحدود)</label><input name="traffic_gb" type="number" min="0" step="0.1" class="form-control"></div>
          <div class="col-6"><label class="form-label small">مدت اشتراک (روز)</label><input name="days" type="number" min="0" value="30" class="form-control"></div>
          <div class="col-6"><label class="form-label small">اتصال همزمان</label><input name="multiuser" type="number" min="1" value="1" class="form-control"></div>
        </div>
      </form>
      <div class="modal-footer">
        <button class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
        <button class="btn btn-primary" id="btnBulk">ساخت کاربران</button>
      </div>
    </div>
  </div>
</div>

<!-- ============ Edit User Modal ============ -->
<div class="modal fade" id="modalEdit" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header bg-primary text-white"><h6 class="modal-title"><i class="bi bi-pencil-square"></i> ویرایش کاربر <span id="editTitle"></span></h6>
        <button class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div>
      <form id="formEdit" class="modal-body">
        <input type="hidden" name="username">
        <div class="row g-3">
          <div class="col-6"><label class="form-label small">رمز عبور جدید</label><input name="password" class="form-control"></div>
          <div class="col-6"><label class="form-label small">موبایل</label><input name="mobile" class="form-control"></div>
          <div class="col-6"><label class="form-label small">ایمیل</label><input name="email" type="email" class="form-control"></div>
          <div class="col-6"><label class="form-label small">اتصال همزمان</label><input name="multiuser" type="number" min="1" class="form-control"></div>
          <div class="col-6"><label class="form-label small">ترافیک (GB، خالی = بدون تغییر)</label><input name="traffic_gb" type="number" min="0" step="0.1" class="form-control"></div>
          <div class="col-6"><label class="form-label small">تاریخ پایان</label><input name="finishdate" type="date" class="form-control"></div>
        </div>
      </form>
      <div class="modal-footer">
        <button class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
        <button class="btn btn-primary" id="btnEditSave">ذخیره تغییرات</button>
      </div>
    </div>
  </div>
</div>

<!-- ============ Renew Modal ============ -->
<div class="modal fade" id="modalRenew" tabindex="-1">
  <div class="modal-dialog modal-sm">
    <div class="modal-content">
      <div class="modal-header bg-warning"><h6 class="modal-title"><i class="bi bi-lightning-charge-fill"></i> تمدید اشتراک <span id="renewTitle"></span></h6>
        <button class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body d-grid gap-2">
        <input type="hidden" id="renewUser">
        <button class="btn btn-outline-dark renew-opt" data-months="1">یک ماه</button>
        <button class="btn btn-outline-dark renew-opt" data-months="2">دو ماه</button>
        <button class="btn btn-outline-dark renew-opt" data-months="3">سه ماه</button>
        <button class="btn btn-outline-dark renew-opt" data-months="6">شش ماه</button>
        <button class="btn btn-outline-dark renew-opt" data-months="12">یک سال</button>
      </div>
    </div>
  </div>
</div>

<!-- ============ QR Modal ============ -->
<div class="modal fade" id="modalQr" tabindex="-1">
  <div class="modal-dialog modal-sm">
    <div class="modal-content">
      <div class="modal-header"><h6 class="modal-title"><i class="bi bi-qr-code"></i> QR اتصال <span id="qrTitle"></span></h6>
        <button class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body text-center">
        <img id="qrImg" class="img-fluid border rounded p-2" alt="QR">
        <p class="small text-muted mt-2 mb-0" id="qrLink"></p>
      </div>
    </div>
  </div>
</div>

<!-- ============ Online Users Modal ============ -->
<div class="modal fade" id="modalOnline" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header bg-info text-dark"><h6 class="modal-title"><i class="bi bi-broadcast-pin"></i> کاربران آنلاین</h6>
        <button class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <table class="table table-sm align-middle mb-0">
          <thead class="table-light"><tr><th>#</th><th>نام کاربری</th><th>IP</th><th>PID</th><th>مدت اتصال</th></tr></thead>
          <tbody id="onlineBody"><tr><td colspan="5" class="text-center text-muted py-3">در حال دریافت...</td></tr></tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<!-- ============ User Log Modal ============ -->
<div class="modal fade" id="modalLog" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header"><h6 class="modal-title"><i class="bi bi-journal-text"></i> لاگ ورود/خروج <span id="logTitle"></span></h6>
        <button class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <pre id="logBody" class="border rounded bg-body-tertiary p-2 mb-0" style="max-height:340px;overflow:auto;font-size:.75rem;direction:ltr;text-align:left">در حال دریافت...</pre>
      </div>
    </div>
  </div>
</div>

<div id="toastBox" class="toast-container position-fixed bottom-0 start-0 p-3"></div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js"></script>
<script>
window.CSRF = <?= json_encode($csrf) ?>;
window.SSH_LINK = <?= json_encode('ssh://') ?>;
window.TRAFFIC_LOG = <?= json_encode(array_map(fn ($r) => [
    'd'        => (string)$r['d'],
    'upload'   => round((float)$r['upload'] / 1024, 2),      // GB
    'download' => round((float)$r['download'] / 1024, 2),
], $trafficRows)) ?>;

/* ---------- dark / light mode ---------- */
(function () {
  const btn = document.getElementById('btnTheme');
  const setIcon = () => {
    btn.innerHTML = document.documentElement.getAttribute('data-bs-theme') === 'dark'
      ? '<i class="bi bi-sun"></i>' : '<i class="bi bi-moon-stars"></i>';
  };
  setIcon();
  btn.addEventListener('click', () => {
    const next = document.documentElement.getAttribute('data-bs-theme') === 'dark' ? 'light' : 'dark';
    document.documentElement.setAttribute('data-bs-theme', next);
    localStorage.setItem('prosn-theme', next);
    setIcon();
  });
})();

/* ---------- daily traffic chart ---------- */
(function () {
  const el = document.getElementById('trafficChart');
  if (!el || typeof Chart === 'undefined' || !window.TRAFFIC_LOG.length) {
    if (el) el.replaceWith('داده‌ای برای نمایش نیست — بعد از فعال شدن کرون ترافیک، نمودار ساخته می‌شود.');
    return;
  }
  new Chart(el, {
    type: 'bar',
    data: {
      labels: window.TRAFFIC_LOG.map(r => r.d.slice(5)),
      datasets: [
        { label: 'دانلود (GB)', data: window.TRAFFIC_LOG.map(r => r.download), backgroundColor: 'rgba(13,110,253,.75)' },
        { label: 'آپلود (GB)',  data: window.TRAFFIC_LOG.map(r => r.upload),   backgroundColor: 'rgba(25,135,84,.75)' },
      ]
    },
    options: {
      responsive: true, maintainAspectRatio: true,
      scales: { x: { stacked: true }, y: { stacked: true, beginAtZero: true } },
      plugins: { legend: { position: 'bottom' } }
    }
  });
})();
</script>
<script src="assets/app.js"></script>
</body>
</html>
