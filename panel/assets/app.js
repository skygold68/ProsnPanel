/* ProSn Panel | داشبورد - جاوااسکریپت اپلیکیشن */
(function () {
  'use strict';

  const CSRF = window.CSRF;
  const modalAdd  = new bootstrap.Modal('#modalAddUser');
  const modalBulk = new bootstrap.Modal('#modalBulk');
  const modalEdit = new bootstrap.Modal('#modalEdit');
  const modalRenew = new bootstrap.Modal('#modalRenew');
  const modalQr   = new bootstrap.Modal('#modalQr');
  const modalOnline = new bootstrap.Modal('#modalOnline');
  const modalLog  = new bootstrap.Modal('#modalLog');

  /* ---------- toast ---------- */
  function toast(msg, ok = true) {
    const el = document.createElement('div');
    el.className = 'toast align-items-center border-0 ' + (ok ? 'bg-success' : 'bg-danger') + ' text-white';
    el.innerHTML = '<div class="d-flex"><div class="toast-body">' + msg + '</div>' +
      '<button type="button" class="btn-close btn-close-white me-auto m-auto" data-bs-dismiss="toast"></button></div>';
    document.getElementById('toastBox').appendChild(el);
    const t = new bootstrap.Toast(el, { delay: 4000 });
    t.show();
    el.addEventListener('hidden.bs.toast', () => el.remove());
  }

  /* ---------- post helper ---------- */
  function post(data) {
    data.csrf = CSRF;
    const body = new URLSearchParams();
    for (const k in data) body.append(k, data[k]);
    return fetch('ajax.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
      body: body.toString()
    }).then(r => r.json()).catch(() => ({ ok: false, error: 'خطای شبکه' }));
  }

  /* ---------- show/hide password on click ---------- */
  document.querySelectorAll('.user-pass').forEach(el => {
    el.addEventListener('click', () => {
      const shown = el.dataset.shown === '1';
      el.textContent = shown ? '••••••' : el.dataset.pass;
      el.dataset.shown = shown ? '0' : '1';
    });
  });

  /* ---------- add user ---------- */
  document.getElementById('btnAddUser').addEventListener('click', () => {
    const f = document.getElementById('formAddUser');
    const fd = new FormData(f);
    post({
      action: 'adduser',
      username: fd.get('username'),
      password: fd.get('password'),
      email: fd.get('email') || '',
      mobile: fd.get('mobile') || '',
      multiuser: fd.get('multiuser') || 1,
      traffic_gb: fd.get('traffic_gb') || 0,
      days: fd.get('days') || 0,
      finishdate: fd.get('finishdate') || '',
      firstconn: fd.get('firstconn') === 'on' ? 1 : 0
    }).then(r => {
      if (r.ok) { toast(r.message); modalAdd.hide(); setTimeout(() => location.reload(), 900); }
      else toast(r.error, false);
    });
  });

  /* ---------- bulk users ---------- */
  document.getElementById('btnBulk').addEventListener('click', () => {
    const f = document.getElementById('formBulk');
    const fd = new FormData(f);
    post({
      action: 'addbulk',
      count: fd.get('count'),
      prefix: fd.get('prefix'),
      startnum: fd.get('startnum') || 1,
      passmode: fd.get('passmode'),
      passtype: fd.get('passtype') || 'alnum',
      passlen: fd.get('passlen') || 8,
      fixedpass: fd.get('fixedpass') || '',
      traffic_gb: fd.get('traffic_gb') || 0,
      days: fd.get('days') || 0,
      multiuser: fd.get('multiuser') || 1
    }).then(r => {
      if (r.ok) {
        toast(r.message);
        if (r.failed && r.failed.length) toast('ناموفق: ' + r.failed.join(', '), false);
        modalBulk.hide();
        setTimeout(() => location.reload(), 1200);
      } else toast(r.error, false);
    });
  });

  /* ---------- row buttons ---------- */
  document.querySelectorAll('tr[data-username]').forEach(tr => {
    const u = tr.dataset.username;

    tr.querySelector('.op-edit')?.addEventListener('click', () => {
      const form = document.getElementById('formEdit');
      form.querySelector('[name=username]').value = u;
      form.querySelector('[name=password]').value = '';
      form.querySelector('[name=mobile]').value = tr.children[3].textContent.trim().split('\n')[0];
      form.querySelector('[name=email]').value = '';
      document.getElementById('editTitle').textContent = '(' + u + ')';
      modalEdit.show();
    });

    tr.querySelector('.op-renew')?.addEventListener('click', () => {
      document.getElementById('renewUser').value = u;
      document.getElementById('renewTitle').textContent = '(' + u + ')';
      modalRenew.show();
    });

    tr.querySelector('.op-suspend')?.addEventListener('click', () => {
      const suspended = tr.querySelector('.op-suspend').classList.contains('op-unsuspend');
      post({ action: suspended ? 'unsuspenduser' : 'suspenduser', username: u }).then(r => {
        toast(r.message || r.error, !!r.ok);
        if (r.ok) setTimeout(() => location.reload(), 800);
      });
    });

    tr.querySelector('.op-reset')?.addEventListener('click', () => {
      post({ action: 'resettraffic', username: u }).then(r => {
        toast(r.message || r.error, !!r.ok);
        if (r.ok) setTimeout(() => location.reload(), 800);
      });
    });

    tr.querySelector('.op-log')?.addEventListener('click', () => {
      document.getElementById('logTitle').textContent = '(' + u + ')';
      post({ action: 'userlog', username: u }).then(r => {
        const body = document.getElementById('logBody');
        if (r.ok && r.lines.length) {
          body.textContent = r.lines.join('\n');
        } else if (r.ok) {
          body.textContent = 'هیچ رکورد ورود/خروجی برای این کاربر یافت نشد.';
        } else {
          body.textContent = r.error || 'خطا';
        }
        modalLog.show();
      });
    });

    tr.querySelector('.op-qr')?.addEventListener('click', () => {
      post({ action: 'qr', username: u }).then(r => {
        if (r.ok) {
          document.getElementById('qrTitle').textContent = '(' + u + ')';
          document.getElementById('qrImg').src = r.img;
          document.getElementById('qrLink').textContent = r.link;
          modalQr.show();
        } else toast(r.error, false);
      });
    });

    tr.querySelector('.op-del')?.addEventListener('click', () => {
      if (!confirm('کاربر «' + u + '» و حساب سیستمش کامل حذف شود؟')) return;
      post({ action: 'deleteuser', username: u }).then(r => {
        toast(r.message || r.error, !!r.ok);
        if (r.ok) setTimeout(() => location.reload(), 800);
      });
    });
  });

  /* ---------- edit save ---------- */
  document.getElementById('btnEditSave').addEventListener('click', () => {
    const f = document.getElementById('formEdit');
    const fd = new FormData(f);
    post({
      action: 'edituser',
      username: fd.get('username'),
      password: fd.get('password') || '',
      email: fd.get('email') || '',
      mobile: fd.get('mobile') || '',
      multiuser: fd.get('multiuser') || '',
      traffic_gb: fd.get('traffic_gb') || '',
      finishdate: fd.get('finishdate') || ''
    }).then(r => {
      toast(r.message || r.error, !!r.ok);
      if (r.ok) { modalEdit.hide(); setTimeout(() => location.reload(), 800); }
    });
  });

  /* ---------- renew options ---------- */
  document.querySelectorAll('.renew-opt').forEach(btn => {
    btn.addEventListener('click', () => {
      post({
        action: 'renewuser',
        username: document.getElementById('renewUser').value,
        months: btn.dataset.months
      }).then(r => {
        toast(r.message || r.error, !!r.ok);
        if (r.ok) { modalRenew.hide(); setTimeout(() => location.reload(), 900); }
      });
    });
  });

  /* ---------- online users modal (auto-refresh every 5s while open) ---------- */
  let onlineTimer = null;
  const loadOnline = () => {
    const body = document.getElementById('onlineBody');
    /* diagnostics element: created on first use inside the modal body
     * (no template change needed for older installs) */
    let diagEl = document.getElementById('onlineDiag');
    if (!diagEl) {
      diagEl = document.createElement('div');
      diagEl.id = 'onlineDiag';
      diagEl.className = 'small border-top mt-2 pt-2';
      const table = body.closest('table');
      (table && table.parentElement ? table.parentElement : body).appendChild(diagEl);
    }
    post({ action: 'online' }).then(r => {
      if (!r.ok) { body.innerHTML = '<tr><td colspan="4" class="text-center text-danger py-3">' + (r.error || 'خطا') + '</td></tr>'; if (diagEl) diagEl.innerHTML = ''; return; }
      body.innerHTML = r.users.length ? r.users.map((o, i) =>
        '<tr><td>' + (i + 1) + '</td><td class="fw-bold">' + o.username + '</td><td>' + (o.ip || '—') + '</td><td>' + (o.pid || '—') + '</td></tr>'
      ).join('') : '<tr><td colspan="4" class="text-center text-muted py-3">هیچ کاربری آنلاین نیست</td></tr>';
      /* OpenVPN diagnostics: status files seen, matched panel usernames
       * vs foreign certificate CNs, with a fix hint per situation */
      if (!diagEl) return;
      const d = r.diag || {};
      if (!d.status_files || !d.status_files.length) {
        diagEl.innerHTML = '<div class="text-danger">OpenVPN: هیچ فایل status پیدا نشد — سرور OpenVPN در حال اجرا نیست. اگر OpenVPN جداگانه نصب کرده‌اید از منوی prosn گزینه 13 (Install OpenVPN) را اجرا کنید؛ پنل هر سرور موجودی را خودکار متصل می‌کند.</div>';
        return;
      }
      if (!(d.sessions || 0)) {
        diagEl.innerHTML = '<div class="text-muted">OpenVPN: فایل status موجود است اما هیچ نشست فعالی در آن نیست (اگر همین حالا وصل هستید، چند لحظه صبر کنید).</div>';
        return;
      }
      let h = '<div>OpenVPN: <b>' + d.sessions + '</b> نشست فعال';
      if (d.matched && d.matched.length) h += ' | کاربر پنل آنلاین: <b class="text-success">' + d.matched.join(', ') + '</b>';
      if (d.unmatched && d.unmatched.length) h += ' | نام گواهی خارجی (کاربر پنل نیست): <b class="text-danger">' + d.unmatched.join(', ') + '</b>';
      h += '</div>';
      if (d.unmatched && d.unmatched.length) {
        h += '<div class="text-muted mt-1">این نشست‌ها با گواهی (certificate) به یک سرور OpenVPN خارجی وصل شده‌اند و نامشان با کاربران پنل تطبیق داده نمی‌شود؛ برای نمایش آنلاین + محدودیت اتصال هر کاربر، کاربران باید با کانفیگ یکپارچه پنل (OpenVPN Config) وصل شوند و با نام کاربری/رمز پنل لاگین کنند.' + (d.client_ovpn === false ? ' فایل client.ovpn موجود نیست — با نصب‌کننده جدید یا دستور «prosn-ovpn sync» بازسازی کنید.' : '') + '</div>';
      }
      diagEl.innerHTML = h;
    });
  };
  document.getElementById('modalOnline').addEventListener('show.bs.modal', () => {
    loadOnline();
    clearInterval(onlineTimer);
    onlineTimer = setInterval(loadOnline, 5000);
  });
  document.getElementById('modalOnline').addEventListener('hidden.bs.modal', () => clearInterval(onlineTimer));

  /* ---------- export users CSV ---------- */
  document.getElementById('btnExport').addEventListener('click', () => {
    post({ action: 'exportusers' }).then(r => {
      if (!r.ok) { toast(r.error || 'خطا', false); return; }
      const blob = new Blob(["\uFEFF" + r.csv], { type: 'text/csv;charset=utf-8' });
      const a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = r.filename;
      a.click();
      URL.revokeObjectURL(a.href);
      toast('فایل خروجی ساخته شد');
    });
  });

  /* ---------- reset all traffic ---------- */
  document.getElementById('btnResetAll').addEventListener('click', () => {
    if (!confirm('ترافیک مصرفی «همه» کاربران صفر شود؟')) return;
    post({ action: 'resetalltraffic' }).then(r => {
      toast(r.message || r.error, !!r.ok);
      if (r.ok) setTimeout(() => location.reload(), 800);
    });
  });
})();
