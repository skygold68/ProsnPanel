<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
session_start();
if (!empty($_SESSION['admin_logged']) && $_SESSION['admin_logged'] === true) {
    header('Location: index.php');
    exit;
}
$error = $_GET['error'] ?? '';
global $PANEL_TITLE;
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>ورود | <?= htmlspecialchars($PANEL_TITLE) ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.rtl.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/gh/rastikerdar/vazirmatn@v33.003/Vazirmatn-font-face.css" rel="stylesheet">
<style>
  body { font-family: Vazirmatn, Tahoma, sans-serif; background: linear-gradient(135deg, #0f2027, #203a43, #2c5364); min-height: 100vh; display: flex; align-items: center; }
  .login-card { background: rgba(255,255,255,.97); border-radius: 1.25rem; box-shadow: 0 1rem 3rem rgba(0,0,0,.35); }
  .brand-logo { width: 72px; height: 72px; border-radius: 20px; background: linear-gradient(135deg, #0d6efd, #0a58ca); color: #fff; display: flex; align-items: center; justify-content: center; font-size: 2rem; margin-inline: auto; }
</style>
</head>
<body>
<div class="container">
  <div class="row justify-content-center">
    <div class="col-11 col-md-6 col-lg-4">
      <div class="login-card p-4 p-md-5">
        <div class="brand-logo mb-3"><i class="bi bi-hdd-network"></i></div>
        <h4 class="text-center fw-bold mb-1"><?= htmlspecialchars($PANEL_TITLE) ?></h4>
        <p class="text-center text-muted small mb-4">ورود مدیر سیستم</p>
        <?php if ($error === '1'): ?>
          <div class="alert alert-danger py-2 small text-center">نام کاربری یا رمز عبور اشتباه است</div>
        <?php elseif ($error === '2'): ?>
          <div class="alert alert-danger py-2 small text-center">برای ورود ابتدا یک توکن امنیتی معتبر ارسال کنید (CSRF)</div>
        <?php elseif ($error === '3'): ?>
          <div class="alert alert-danger py-2 small text-center">تلاش ناموفق بیش از حد مجاز؛ چند دقیقه دیگر دوباره امتحان کنید (ضدهاکر)</div>
        <?php endif; ?>
        <form method="post" action="logincheck.php">
          <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
          <div class="mb-3">
            <label class="form-label small">نام کاربری</label>
            <div class="input-group">
              <span class="input-group-text"><i class="bi bi-person"></i></span>
              <input type="text" name="username" class="form-control" required autocomplete="username" autofocus>
            </div>
          </div>
          <div class="mb-4">
            <label class="form-label small">رمز عبور</label>
            <div class="input-group">
              <span class="input-group-text"><i class="bi bi-lock"></i></span>
              <input type="password" name="password" class="form-control" required autocomplete="current-password">
            </div>
          </div>
          <button type="submit" class="btn btn-primary w-100 py-2 fw-bold">
            <i class="bi bi-box-arrow-in-left me-1"></i> ورود به پنل
          </button>
        </form>
        <p class="text-center text-muted small mt-4 mb-0">ProSn Panel v<?= htmlspecialchars($PANEL_VERSION ?? '1.0.0') ?></p>
      </div>
    </div>
  </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
