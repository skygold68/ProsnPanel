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

  /* ---------- online users modal (auto-refresh every 5s while open,
   * connection duration ticks locally every second) ---------- */
  let onlineTimer = null;
  let durTimer = null;
  const durFmt = s => {
    s = Math.max(0, Math.floor(s));
    const h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), sec = s % 60;
    return (h ? h + ':' + String(m).padStart(2, '0') : String(m)) + ':' + String(sec).padStart(2, '0');
  };
  const tickDurations = () => {
    document.querySelectorAll('#onlineBody .dur-cell[data-since]').forEach(td => {
      const since = Number(td.dataset.since);
      if (since > 0) td.textContent = durFmt(Date.now() / 1000 - since);
    });
  };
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
      if (!r.ok) { body.innerHTML = '<tr><td colspan="5" class="text-center text-danger py-3">' + (r.error || 'خطا') + '</td></tr>'; if (diagEl) diagEl.innerHTML = ''; return; }
      body.innerHTML = r.users.length ? r.users.map((o, i) =>
        '<tr><td>' + (i + 1) + '</td><td class="fw-bold">' + o.username +
          (o.proto === 'openvpn'
            ? ' <span class="badge bg-primary">OpenVPN</span>'
            : ' <span class="badge bg-secondary">SSH</span>') +
          '</td><td dir="ltr">' + (o.ip || '—') + '</td><td class="d-none d-md-table-cell">' + (o.pid || '—') + '</td>' +
          '<td class="dur-cell text-nowrap" data-since="' + (Number(o.since) > 0 ? Number(o.since) : '') + '">' +
            (Number(o.since) > 0 ? durFmt(Date.now() / 1000 - Number(o.since)) : '—') + '</td></tr>'
      ).join('') : '<tr><td colspan="5" class="text-center text-muted py-3">هیچ کاربری آنلاین نیست</td></tr>';
      /* OpenVPN diagnostics: per-file + per-socket detail, matched panel
       * usernames vs foreign certificate CNs, port-mismatch warning */
      if (!diagEl) return;
      const d = r.diag || {};
      /* unified online file (root collector) — the source of truth:
       * present -> show its freshness + per-protocol counts;
       * missing -> tell the admin to run the installer once */
      const col = d.collector || null;
      const colLine = col && col.present
        ? '<div class="mt-1">منبع آنلاین: فایل یکپارچه <code dir="ltr">' + (col.path || '/var/lib/prosn/online.json') + '</code> — ' +
          'به‌روزرسانی <b>' + (col.age != null ? col.age : '؟') + '</b> ثانیه پیش' +
          (col.generated ? ' (' + col.generated + ')' : '') +
          ' | SSH: <b>' + (col.ssh || 0) + '</b> | OpenVPN: <b>' + (col.openvpn || 0) + '</b></div>'
        : '<div class="text-warning mt-1">فایل یکپارچه آنلاین (<code dir="ltr">/var/lib/prosn/online.json</code>) هنوز ساخته نشده — پنل به روش قدیمی (sudo) می‌خواند. نصب‌کننده را یک بار اجرا کنید تا کولکتور root نصب شود:<br><code dir="ltr">bash <(curl -Ls https://raw.githubusercontent.com/skygold68/ProsnPanel/main/install.sh --ipv4)</code></div>';
      const portWarn = (() => {
        if (!d.client_remote || !d.server_port) return '';
        const rp = (String(d.client_remote).match(/:(\d+)$/) || [])[1];
        if (rp && rp !== String(d.server_port))
          return '<div class="text-danger mt-1">ناسازگاری پورت: کانفیگ دانلودشده به ' + d.client_remote + ' اشاره می‌کند اما سرور یکپارچه روی پورت ' + d.server_port + ' اجرا می‌شود — دکمه OpenVPN Config را بزنید، کانفیگ جدید را دانلود و با آن وصل شوید.</div>';
        return '';
      })();
      if (d.sessions || 0) {
        let h = colLine + '<div>OpenVPN: <b>' + d.sessions + '</b> نشست فعال';
        if (d.matched && d.matched.length) h += ' | کاربر پنل آنلاین: <b class="text-success">' + d.matched.join(', ') + '</b>';
        if (d.unmatched && d.unmatched.length) h += ' | نام گواهی خارجی (کاربر پنل نیست): <b class="text-danger">' + d.unmatched.join(', ') + '</b>';
        h += '</div>' + portWarn;
        if (d.unmatched && d.unmatched.length) {
          h += '<div class="text-muted mt-1">این نشست‌ها با گواهی (certificate) به یک سرور OpenVPN خارجی وصل شده‌اند و نامشان با کاربران پنل تطبیق داده نمی‌شود؛ برای نمایش آنلاین + محدودیت اتصال هر کاربر، کاربران باید با کانفیگ یکپارچه پنل (OpenVPN Config) وصل شوند و با نام کاربری/رمز پنل لاگین کنند.' + (d.client_ovpn === false ? ' فایل client.ovpn موجود نیست — با نصب‌کننده جدید یا دستور «prosn-ovpn sync» بازسازی کنید.' : '') + '</div>';
        }
        diagEl.innerHTML = h;
        return;
      }
      if (!d.status_files || !d.status_files.length) {
        let h0 = colLine + '<div class="text-danger">OpenVPN: هیچ فایل status یا سوکت مدیریت پیدا نشد — سرور OpenVPN در حال اجرا نیست. اگر OpenVPN جداگانه نصب کرده‌اید از منوی prosn گزینه 13 (Install OpenVPN) را اجرا کنید؛ پنل هر سرور موجودی را خودکار متصل می‌کند.</div>' + portWarn;
        diagEl.innerHTML = h0;
        return;
      }
      {
        let h = colLine + '<div class="text-muted">OpenVPN: هیچ نشست فعالی پیدا نشد.</div>';
        const fd = d.file_details || [];
        if (fd.length) {
          h += '<div class="mt-1">';
          fd.forEach(f => {
            const state = f.exists ? (f.readable ? ('فرمت ' + (f.format || '?') + '، بدون نشست فعال') : 'وجود دارد اما خوانده نشد') : 'یافت نشد';
            h += '<div>• فایل status: <code dir="ltr">' + f.path + '</code> — ' + state + '</div>';
          });
          h += '</div>';
        }
        const md = d.mgmt_details || [];
        md.forEach(m => {
          h += '<div>• سوکت مدیریت پورت <code dir="ltr">' + m.port + '</code>: ' + (m.responded ? (m.sessions + ' نشست') : 'پاسخ نداد') + '</div>';
        });
        if (d.client_remote) h += '<div>• کانفیگ یکپارچه به <code dir="ltr">' + d.client_remote + '</code> اشاره می‌کند' + (d.server_port ? ' (سرور روی پورت ' + d.server_port + ')' : '') + '</div>';
        h += '<div class="text-muted mt-1">اگر همین حالا وصل هستید: ۱) با کانفیگ یکپارچه پنل (OpenVPN Config) و نام کاربری/رمز پنل وصل شوید و چند لحظه صبر کنید؛ ۲) اگر با کانفیگ دیگری وصل شده‌اید، اسکریپت خودترمیمی پنل حداکثر تا یک دقیقه بعد آن سرور را به پنل متصل می‌کند (status نسخه ۳ + سوکت مدیریت) و نشست‌ها نمایش داده می‌شوند.</div>' + portWarn;
        diagEl.innerHTML = h;
      }
    });
  };
  document.getElementById('modalOnline').addEventListener('show.bs.modal', () => {
    loadOnline();
    clearInterval(onlineTimer);
    onlineTimer = setInterval(loadOnline, 5000);
    clearInterval(durTimer);
    durTimer = setInterval(tickDurations, 1000);
  });
  document.getElementById('modalOnline').addEventListener('hidden.bs.modal', () => {
    clearInterval(onlineTimer);
    clearInterval(durTimer);
  });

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

  /* ---------- dashboard live update (every 10 seconds) ----------
   * وصل شدن / قطع شدن / شروع شدن اشتراک — بدون رفرش صفحه.
   * The `online` ajax returns per-user states; the users table is
   * updated IN PLACE: online badge, remaining-time cell, traffic
   * bar and the status badge — connect / disconnect become visible
   * without a page reload.                                         */
  const faNum = n => Number(n || 0).toLocaleString('en-US');
  const applyStates = (states, onlineCount) => {
    document.querySelectorAll('tr[data-username]').forEach(tr => {
      const s = states[tr.dataset.username];
      if (!s) return;
      /* online badge: "N / multi", red when over the limit,
       * pulsing green badge when the user is online */
      const ob = tr.querySelector('.online-badge');
      if (ob) {
        ob.textContent = s.online + ' / ' + s.multi;
        ob.className = 'badge online-badge ' + (s.over ? 'bg-danger' : (s.online > 0 ? 'badge-live bg-success' : 'bg-light text-dark border'));
      }
      /* remaining-time cell (subscription start / days left) */
      const rc = tr.querySelector('.rem-cell');
      if (rc) {
        rc.textContent = s.rem;
        rc.className = 'small rem-cell ' + s.remCls;
        rc.title = s.remTitle || '';
      }
      /* traffic cell: used GB / limit + progress bar */
      const tc = tr.querySelector('.td-traffic');
      if (tc) {
        const limTxt = s.limitGB ? '/ ' + s.limitGB + ' GB' : '/ <span class="badge bg-info text-dark">نامحدود</span>';
        tc.innerHTML = '<div class="small mb-1">' + s.usedGB + ' GB ' + limTxt + '</div>' +
          '<div class="progress" style="height:6px"><div class="progress-bar ' + s.barCls + '" style="width:' + s.pct + '%"></div></div>';
      }
      /* status badge (فعال / منقضی / غیرفعال) */
      const sb = tr.querySelector('.status-badge');
      if (sb) {
        sb.textContent = s.status;
        sb.className = 'badge status-badge ' + s.statusCls;
      }
    });
  };
  /* ---------- live server stats (cards / health bars / traffic) ----------
   * everything on the dashboard refreshes IN PLACE every 10 seconds:
   * stat cards, RAM/CPU/HDD bars, server RX/TX, users traffic — no
   * page reload, no flicker. */
  const fmtInt = n => Number(n || 0).toLocaleString('en-US');
  const setText = (id, v) => {
    const el = document.getElementById(id);
    if (el && el.textContent !== String(v)) el.textContent = v;
  };
  const setBar = (id, pct) => {
    const el = document.getElementById(id);
    if (el) el.style.width = Math.max(0, Math.min(100, Number(pct) || 0)) + '%';
  };
  const applyStats = (st, onlineCount) => {
    if (!st) return;
    setText('statTotal', fmtInt(st.totalUsers));
    setText('statOnline', fmtInt(onlineCount));
    setText('statActive', fmtInt(st.activeUsers));
    if (st.totalUsers != null) setText('statDeactive', fmtInt(Math.max(0, Number(st.totalUsers) - Number(st.activeUsers || 0))));
    setText('healthMem', st.memPct); setBar('barMem', st.memPct);
    setText('healthCpu', st.cpuPct); setBar('barCpu', st.cpuPct);
    setText('healthHdd', st.hddPct); setBar('barHdd', st.hddPct);
    const rt = document.getElementById('srvTraffic');
    if (rt && st.serverRxGB != null) rt.innerHTML = '<span>' + st.serverRxGB + '</span> / <span>' + st.serverTxGB + '</span> GB';
    setText('usersTraffic', st.usersTrafficGB);
  };
  const updateLiveStamp = () => {
    const el = document.getElementById('liveStatus');
    if (el) el.textContent = 'زنده — آخرین به‌روزرسانی ' + new Date().toLocaleTimeString('fa-IR');
  };
  const liveTick = () => {
    post({ action: 'online' }).then(r => {
      if (!r.ok || !r.states) return;
      applyStates(r.states, r.onlineCount);
      applyStats(r.stats, r.onlineCount);
      updateLiveStamp();
    }).catch(() => {});
  };
  liveTick();
  setInterval(liveTick, 10000);
})();
