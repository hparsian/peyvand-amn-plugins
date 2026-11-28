(function () {
  'use strict';

  function toast(message, type) {
    if (window.PUI && typeof window.PUI.toast === 'function' && type !== 'error') {
      window.PUI.toast(message);
      return;
    }
    var host = document.querySelector('.pas-main');
    if (!host) return;
    var box = document.createElement('div');
    box.className = 'pas-notice pas-notice-' + (type || 'info');
    box.setAttribute('role', 'status');
    var p = document.createElement('p');
    p.textContent = message;
    box.appendChild(p);
    host.insertBefore(box, host.firstChild);
    window.setTimeout(function () {
      box.remove();
    }, 5000);
  }

  /* ── پرش سریع ماژول‌ها (Ctrl+K / /) ──────────────────────── */
  var cmdDialog = document.getElementById('pvn-cmd-dialog');
  var cmdInput = document.getElementById('pvn-cmd-input');
  var cmdList = document.getElementById('pvn-cmd-list');
  var cmdItems = [];

  function initCommandPalette() {
    if (!cmdDialog || !cmdInput || !cmdList) return;
    var links = Array.prototype.slice.call(document.querySelectorAll('.pvn-nav__link'));
    cmdItems = links.map(function (a) {
      var group = a.closest('.pvn-nav__group');
      var groupLabel = group ? (group.querySelector('.pvn-nav__label') || {}).textContent || '' : '';
      return {
        label: (a.querySelector('span') || a).textContent.trim(),
        group: groupLabel.trim(),
        href: a.getAttribute('href'),
        active: a.getAttribute('aria-current') === 'page',
      };
    });
    renderCmdItems('');
  }

  function renderCmdItems(query) {
    if (!cmdList) return;
    var norm = window.PUI && window.PUI.normalizeSearch
      ? window.PUI.normalizeSearch(query)
      : String(query || '').trim().toLowerCase();

    var filtered = cmdItems.filter(function (item) {
      if (!norm) return true;
      var hay = (item.label + ' ' + item.group).toLowerCase();
      var hayNorm = window.PUI && window.PUI.normalizeSearch ? window.PUI.normalizeSearch(hay) : hay;
      return hayNorm.indexOf(norm) !== -1;
    });

    cmdList.innerHTML = '';
    if (!filtered.length) {
      var empty = document.createElement('li');
      empty.className = 'pui-muted';
      empty.style.padding = '12px 14px';
      empty.textContent = 'بخشی با این نام یافت نشد.';
      cmdList.appendChild(empty);
      return;
    }

    filtered.forEach(function (item, idx) {
      var li = document.createElement('li');
      var a = document.createElement('a');
      a.className = 'pui-cmd__link' + (idx === 0 ? ' is-active' : '');
      a.href = item.href;

      var title = document.createElement('span');
      title.textContent = item.label;

      var hint = document.createElement('span');
      hint.className = 'pui-cmd__hint';
      hint.textContent = item.active ? 'بخش فعلی' : item.group;

      a.appendChild(title);
      a.appendChild(hint);
      li.appendChild(a);
      cmdList.appendChild(li);
    });
  }

  function openCmdPalette() {
    if (!cmdDialog) return;
    if (!cmdItems.length) initCommandPalette();
    cmdInput.value = '';
    renderCmdItems('');
    if (typeof cmdDialog.showModal === 'function' && !cmdDialog.open) {
      cmdDialog.showModal();
    }
    window.setTimeout(function () { cmdInput.focus(); }, 20);
  }

  if (cmdInput) {
    cmdInput.addEventListener('input', function () {
      renderCmdItems(cmdInput.value);
    });
    cmdInput.addEventListener('keydown', function (event) {
      if (!cmdList) return;
      var links = Array.prototype.slice.call(cmdList.querySelectorAll('.pui-cmd__link'));
      if (!links.length) return;
      var curIndex = links.findIndex(function (l) { return l.classList.contains('is-active'); });
      if (curIndex < 0) curIndex = 0;

      if (event.key === 'ArrowDown') {
        event.preventDefault();
        links[curIndex].classList.remove('is-active');
        var next = links[(curIndex + 1) % links.length];
        next.classList.add('is-active');
        next.scrollIntoView({ block: 'nearest' });
      } else if (event.key === 'ArrowUp') {
        event.preventDefault();
        links[curIndex].classList.remove('is-active');
        var prev = links[(curIndex - 1 + links.length) % links.length];
        prev.classList.add('is-active');
        prev.scrollIntoView({ block: 'nearest' });
      } else if (event.key === 'Enter') {
        event.preventDefault();
        window.location.href = links[curIndex].href;
      }
    });
  }

  /* ── منوی موبایل ────────────────────────────────────────── */
  function closeNav() {
    var sidebar = document.getElementById('pas-sidebar');
    if (sidebar) sidebar.classList.remove('is-open');
    document.querySelectorAll('.pas-nav-toggle').forEach(function (btn) {
      btn.setAttribute('aria-expanded', 'false');
    });
    document.body.classList.remove('pvn-nav-open');
  }

  document.addEventListener('click', function (event) {
    if (event.target.closest('[data-pvn-cmd-open]')) {
      openCmdPalette();
      return;
    }

    var toggle = event.target.closest('.pas-nav-toggle');
    if (toggle) {
      var sidebar = document.getElementById('pas-sidebar');
      if (sidebar) {
        var open = sidebar.classList.toggle('is-open');
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        document.body.classList.toggle('pvn-nav-open', open);
      }
      return;
    }

    if (event.target.closest('[data-pvn-close-nav]')) {
      closeNav();
      return;
    }

    var copyBtn = event.target.closest('[data-pas-copy]');
    if (copyBtn) {
      var text = copyBtn.getAttribute('data-pas-copy') || '';
      if (!text) return;
      var orig = copyBtn.textContent;
      var done = function () {
        copyBtn.textContent = 'کپی شد';
        copyBtn.setAttribute('data-copied', 'true');
        toast('در کلیپ‌بورد کپی شد.', 'success');
        window.setTimeout(function () {
          copyBtn.textContent = orig;
          copyBtn.removeAttribute('data-copied');
        }, 1800);
      };
      if (window.PUI && window.PUI.copyText) {
        window.PUI.copyText(text, copyBtn);
        copyBtn.textContent = 'کپی شد';
        window.setTimeout(function () { copyBtn.textContent = orig; }, 1800);
      } else if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(done).catch(function () {});
      }
      return;
    }

    var confirmBtn = event.target.closest('[data-pas-confirm]');
    if (confirmBtn) {
      var msg = confirmBtn.getAttribute('data-pas-confirm') || 'آیا مطمئن هستید؟';
      if (!window.confirm(msg)) {
        event.preventDefault();
      }
      return;
    }

    var tabBtn = event.target.closest('.pvn-case-tab');
    if (tabBtn) {
      activateCaseTab(String(tabBtn.getAttribute('data-pvn-case-tab')), false);
      return;
    }

    var editBtn = event.target.closest('[data-pas-edit-note]');
    if (editBtn) {
      var form = document.getElementById('pas-note-form');
      if (!form) return;
      form.querySelector('input[name="note_id"]').value = editBtn.getAttribute('data-note-id') || '0';
      form.querySelector('#pas-session-date').value = editBtn.getAttribute('data-session-date') || '';
      form.querySelector('#pas-session-number').value = editBtn.getAttribute('data-session-number') || '0';
      var article = editBtn.closest('.pas-note');
      var bodyEl = article ? article.querySelector('.pas-note-body') : null;
      var contentEl = form.querySelector('#pas-note-content');
      contentEl.value = bodyEl ? bodyEl.textContent.trim() : '';
      contentEl.dispatchEvent(new Event('input', { bubbles: true }));
      form.classList.add('is-editing');
      var titleEl = form.querySelector('.pas-note-form-title');
      if (titleEl) titleEl.textContent = 'ویرایش یادداشت';
      var submitEl = form.querySelector('button[type="submit"]');
      if (submitEl) submitEl.textContent = 'ذخیرهٔ تغییرات';
      var cancelBtn = form.querySelector('[data-pas-cancel-edit]');
      if (cancelBtn) cancelBtn.removeAttribute('hidden');
      if (form.scrollIntoView) form.scrollIntoView({ behavior: 'smooth', block: 'center' });
      contentEl.focus();
      return;
    }

    if (event.target.closest('[data-pas-cancel-edit]')) {
      event.preventDefault();
      resetNoteForm();
      return;
    }

    var deleteBtn = event.target.closest('[data-pas-delete-note]');
    if (deleteBtn) {
      if (!window.confirm('این یادداشت حذف شود؟')) return;
      deleteBtn.disabled = true;
      fetch('/api/notes/delete', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          case_id: deleteBtn.getAttribute('data-case-id'),
          note_id: deleteBtn.getAttribute('data-note-id'),
        }),
      })
        .then(function (r) { return r.json(); })
        .then(function (res) {
          if (res && res.success) {
            toast(res.data.message, 'success');
            window.setTimeout(function () { window.location.reload(); }, 450);
          } else {
            toast((res && res.data && res.data.message) || 'خطا در حذف یادداشت', 'error');
            deleteBtn.disabled = false;
          }
        })
        .catch(function () {
          toast('خطا در ارتباط با سرور', 'error');
          deleteBtn.disabled = false;
        });
      return;
    }

    var restoreBtn = event.target.closest('[data-pas-restore-note]');
    if (restoreBtn) {
      if (!window.confirm('این نسخه بازگردانی شود؟')) return;
      fetch('/api/notes/restore', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          case_id: restoreBtn.getAttribute('data-case-id'),
          history_id: restoreBtn.getAttribute('data-history-id'),
        }),
      })
        .then(function (r) { return r.json(); })
        .then(function (res) {
          if (res && res.success) {
            toast(res.data.message, 'success');
            window.setTimeout(function () { window.location.reload(); }, 450);
          } else {
            toast((res && res.data && res.data.message) || 'خطا در بازگردانی', 'error');
          }
        });
      return;
    }

    var readNotifBtn = event.target.closest('[data-pas-read-notification]');
    if (readNotifBtn) {
      fetch('/api/notifications/read', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          notification_id: readNotifBtn.getAttribute('data-pas-read-notification'),
        }),
      }).then(function () {
        window.location.reload();
      });
    }
  });

  document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape') {
      closeNav();
      return;
    }
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
      event.preventDefault();
      openCmdPalette();
      return;
    }
    if (
      event.key === '/' &&
      !event.ctrlKey && !event.metaKey && !event.altKey &&
      document.activeElement &&
      !/INPUT|TEXTAREA|SELECT/.test(document.activeElement.tagName)
    ) {
      var filterInput = document.querySelector('[data-pui-filter-target]');
      if (filterInput) {
        event.preventDefault();
        filterInput.focus();
      } else {
        event.preventDefault();
        openCmdPalette();
      }
    }
  });

  /* ناوبری کیبورد تب‌های پرونده */
  document.addEventListener('keydown', function (event) {
    var tab = event.target.closest('.pvn-case-tab');
    if (!tab) return;
    if (['ArrowLeft', 'ArrowRight', 'Home', 'End'].indexOf(event.key) === -1) return;
    event.preventDefault();
    var tabs = Array.prototype.slice.call(document.querySelectorAll('.pvn-case-tab'));
    var idx = tabs.indexOf(tab);
    var next = idx;
    if (event.key === 'ArrowLeft') next = (idx + 1) % tabs.length;
    if (event.key === 'ArrowRight') next = (idx - 1 + tabs.length) % tabs.length;
    if (event.key === 'Home') next = 0;
    if (event.key === 'End') next = tabs.length - 1;
    activateCaseTab(String(tabs[next].getAttribute('data-pvn-case-tab')), true);
  });

  /* شمارندهٔ زنده و Ctrl+Enter برای یادداشت بالینی */
  var noteContent = document.getElementById('pas-note-content');
  var noteCounter = document.getElementById('pas-note-counter');
  if (noteContent) {
    var updateCounter = function () {
      if (!noteCounter) return;
      var text = noteContent.value.trim();
      var chars = noteContent.value.length;
      var words = text ? text.split(/\s+/).length : 0;
      var toFa = function (n) {
        var d = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
        return String(n).replace(/\d/g, function (x) { return d[Number(x)]; });
      };
      noteCounter.textContent = toFa(words) + ' کلمه · ' + toFa(chars) + ' نویسه';
    };
    noteContent.addEventListener('input', updateCounter);
    noteContent.addEventListener('keydown', function (event) {
      if ((event.ctrlKey || event.metaKey) && event.key === 'Enter') {
        event.preventDefault();
        var form = document.getElementById('pas-note-form');
        if (form) form.requestSubmit();
      }
    });
    updateCounter();
  }

  function activateCaseTab(name, focus) {
    document.querySelectorAll('.pvn-case-tab').forEach(function (tab) {
      var on = String(tab.getAttribute('data-pvn-case-tab')) === name;
      tab.classList.toggle('is-active', on);
      tab.setAttribute('aria-selected', on ? 'true' : 'false');
      tab.setAttribute('tabindex', on ? '0' : '-1');
    });
    document.querySelectorAll('[data-pvn-case-panel]').forEach(function (panel) {
      if (String(panel.getAttribute('data-pvn-case-panel')) === name) {
        panel.removeAttribute('hidden');
      } else {
        panel.setAttribute('hidden', 'hidden');
      }
    });
    if (focus) {
      var target = document.getElementById('pvn-ctab-' + name);
      if (target) target.focus();
    }
    if (window.history && window.history.replaceState) {
      window.history.replaceState(null, '', '#' + name);
    }
  }

  (function initCaseTabHash() {
    var hash = String(window.location.hash || '').replace('#', '').replace(/[^a-z_]/g, '');
    if (hash && document.querySelector('.pvn-case-tab[data-pvn-case-tab="' + hash + '"]')) {
      activateCaseTab(hash, false);
    }
  })();

  function resetNoteForm() {
    var form = document.getElementById('pas-note-form');
    if (!form) return;
    form.querySelector('input[name="note_id"]').value = '0';
    var dateInput = form.querySelector('#pas-session-date');
    dateInput.value = dateInput.getAttribute('data-default') || '';
    form.querySelector('#pas-session-number').value = '0';
    var contentEl = form.querySelector('#pas-note-content');
    contentEl.value = '';
    contentEl.dispatchEvent(new Event('input', { bubbles: true }));
    form.classList.remove('is-editing');
    var titleEl = form.querySelector('.pas-note-form-title');
    if (titleEl) titleEl.textContent = 'افزودن یادداشت جدید';
    var submitEl = form.querySelector('button[type="submit"]');
    if (submitEl) submitEl.textContent = 'ثبت یادداشت';
    var cancelBtn = form.querySelector('[data-pas-cancel-edit]');
    if (cancelBtn) cancelBtn.setAttribute('hidden', 'hidden');
  }

  document.addEventListener('submit', function (event) {
    var form = event.target.closest('#pas-note-form');
    if (!form) return;
    event.preventDefault();
    var submit = form.querySelector('button[type="submit"]');
    if (submit) submit.disabled = true;

    var formData = new FormData(form);
    var payload = {};
    formData.forEach(function (value, key) {
      payload[key] = value;
    });

    fetch('/api/notes/save', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
    })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        if (res && res.success) {
          toast(res.data.message, 'success');
          window.setTimeout(function () {
            window.location.hash = 'notes';
            window.location.reload();
          }, 450);
        } else {
          toast((res && res.data && res.data.message) || 'خطا در ثبت یادداشت', 'error');
          if (submit) submit.disabled = false;
        }
      })
      .catch(function () {
        toast('خطا در ارتباط با سرور', 'error');
        if (submit) submit.disabled = false;
      });
  });

  /* ── کنسول زندهٔ ممیزی بالینی (WebSocket) ────────────────── */
  function initRealtimeAudit() {
    var rootEl = document.getElementById('pvn-audit-root');
    var tbody = document.getElementById('pvn-audit-tbody');
    if (!rootEl || !tbody) return;

    var connBadge = document.getElementById('pvn-audit-conn');
    var connText = document.getElementById('pvn-audit-conn-text');
    var observersNum = document.getElementById('pvn-audit-observers-num');
    var pauseBtn = document.getElementById('pvn-audit-pause');
    var searchInput = document.getElementById('pvn-audit-search');
    var pluginSelect = document.getElementById('pvn-audit-plugin-select');
    var statusSelect = document.getElementById('pvn-audit-status-select');
    var severitySelect = document.getElementById('pvn-audit-severity-select');
    var roleSelect = document.getElementById('pvn-audit-role-select');
    var resetBtn = document.getElementById('pvn-audit-reset');
    var countEl = document.getElementById('pvn-audit-count');
    var emptyEl = document.getElementById('pvn-audit-empty');
    var moreBtn = document.getElementById('pvn-audit-more');
    var moreStatusEl = document.getElementById('pvn-audit-more-status');
    var chainBadge = document.getElementById('pvn-audit-chain-badge');
    var chainText = document.getElementById('pvn-audit-chain-text');
    var verifyBtn = document.getElementById('pvn-audit-verify');

    var statTotal = document.getElementById('pvn-audit-stat-total');
    var statToday = document.getElementById('pvn-audit-stat-today');
    var statAlerts = document.getElementById('pvn-audit-stat-alerts');
    var statPlugins = document.getElementById('pvn-audit-stat-plugins');
    var countAllChip = document.getElementById('pvn-plugin-count-all');

    var exportPlugin = document.getElementById('pvn-export-plugin');
    var exportStatus = document.getElementById('pvn-export-status');
    var exportRole = document.getElementById('pvn-export-role');
    var exportSeverity = document.getElementById('pvn-export-severity');
    var exportQ = document.getElementById('pvn-export-q');

    var ROLE_LABELS = {
      therapist: 'درمانگر',
      client: 'مراجع',
      admin: 'مدیر کلینیک',
      system: 'سیستم',
    };
    var STATUS_LABELS = {
      ok: 'موفق',
      denied: 'رد شده',
      error: 'خطا',
    };
    var SEVERITY_LABELS = {
      info: 'اطلاع',
      notice: 'توجه',
      warning: 'هشدار',
      critical: 'بحرانی',
    };

    var seenIds = new Set();
    var latestId = Number(rootEl.getAttribute('data-latest-id') || 0);
    var oldestId = Number(rootEl.getAttribute('data-oldest-id') || 0);
    var pageSize = Math.max(1, Number(rootEl.getAttribute('data-page-size') || 150));
    var loadingOlder = false;
    Array.prototype.forEach.call(tbody.querySelectorAll('tr[data-audit-id]'), function (tr) {
      var idNum = Number(tr.getAttribute('data-audit-id') || 0);
      if (idNum > 0) {
        seenIds.add(idNum);
        if (idNum > latestId) latestId = idNum;
        if (!oldestId || idNum < oldestId) oldestId = idNum;
      }
    });

    var isPaused = false;
    var pauseBuffer = [];
    var ws = null;
    var reconnectDelay = 1500;
    var reconnectTimer = null;

    function toFa(val) {
      var d = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
      return String(val == null ? '' : val).replace(/\d/g, function (x) { return d[Number(x)]; });
    }

    // زمان‌ها همان‌طور که سرور ثبت کرده نمایش داده می‌شوند؛ بدون جابه‌جایی
    // منطقهٔ زمانی، تا ردیف تازه با ردیف رندرشدهٔ سرور یکسان بماند.
    function formatIsoToJalaliDisplay(isoDateTime) {
      var raw = String(isoDateTime || '').trim();
      if (!raw) return '—';
      var m = raw.match(/^(\d{4})-(\d{2})-(\d{2})(?:[T\s](\d{2}:\d{2}))?/);
      if (!m) return toFa(raw);
      var dt = new Date(Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3]), 12, 0, 0));
      if (isNaN(dt.getTime())) return toFa(raw);
      try {
        var dateFmt = new Intl.DateTimeFormat('fa-IR-u-ca-persian', {
          year: 'numeric',
          month: '2-digit',
          day: '2-digit',
          timeZone: 'UTC',
        }).format(dt);
        return m[4] ? dateFmt + ' — ' + toFa(m[4]) : dateFmt;
      } catch (e) {
        return toFa(raw);
      }
    }

    function entityHrefFor(entry) {
      if (entry.entity_type === 'case' && Number(entry.entity_id) > 0) {
        return '/dashboard?module=case_files&case_id=' + encodeURIComponent(String(entry.entity_id));
      }
      if (entry.entity_type === 'assessment') return '/dashboard?module=assessments';
      if (entry.entity_type === 'booking') return '/dashboard?module=appointments';
      if (entry.entity_type === 'patient') return '/dashboard?module=patients';
      return '';
    }

    function updateConnUI(state, label) {
      if (connBadge) connBadge.setAttribute('data-state', state);
      if (connText) connText.textContent = label;
    }

    function updateStatsUI(stats) {
      if (!stats) return;
      if (statTotal) statTotal.textContent = toFa(stats.total || 0);
      if (statToday) statToday.textContent = toFa(stats.todayCount || 0);
      if (statAlerts) statAlerts.textContent = toFa(stats.deniedOrErrorCount || 0);
      if (statPlugins) statPlugins.textContent = toFa(stats.activePluginsCount || 0);
      if (countAllChip) countAllChip.textContent = toFa(stats.total || 0);

      if (stats.byPlugin) {
        Object.keys(stats.byPlugin).forEach(function (pluginKey) {
          var badge = document.querySelector('[data-audit-plugin-count="' + pluginKey + '"]');
          if (badge) badge.textContent = toFa(stats.byPlugin[pluginKey] || 0);
        });
      }
    }

    function buildRow(entry, isLive) {
      var tr = document.createElement('tr');
      tr.setAttribute('data-audit-id', String(entry.id));
      tr.setAttribute('data-plugin', String(entry.plugin || ''));
      tr.setAttribute('data-status', String(entry.status || 'ok'));
      tr.setAttribute('data-severity', String(entry.severity || 'info'));
      tr.setAttribute('data-role', String(entry.actor_role || 'therapist'));
      tr.setAttribute(
        'data-filter-text',
        [
          entry.action,
          entry.entity_type,
          entry.entity_id,
          entry.actor,
          entry.plugin_label,
          entry.severity,
          SEVERITY_LABELS[entry.severity] || '',
          entry.detail,
          entry.correlation_id,
        ].join(' ')
      );
      if (isLive) tr.className = 'is-live-new';

      var tdTime = document.createElement('td');
      tdTime.setAttribute('data-label', 'زمان');
      tdTime.className = 'pui-num';
      tdTime.textContent = formatIsoToJalaliDisplay(entry.created_at);
      tr.appendChild(tdTime);

      var tdPlugin = document.createElement('td');
      tdPlugin.setAttribute('data-label', 'افزونه');
      var pluginTag = document.createElement('span');
      pluginTag.className = 'pas-badge pvn-audit-plugin-tag';
      pluginTag.textContent = entry.plugin_label || entry.plugin || '';
      tdPlugin.appendChild(pluginTag);
      tr.appendChild(tdPlugin);

      var tdAction = document.createElement('td');
      tdAction.setAttribute('data-label', 'رویداد');
      var codeEl = document.createElement('code');
      codeEl.textContent = entry.action || '';
      tdAction.appendChild(codeEl);
      tr.appendChild(tdAction);

      var tdEntity = document.createElement('td');
      tdEntity.setAttribute('data-label', 'موجودیت');
      tdEntity.className = 'pui-num';
      var href = entityHrefFor(entry);
      var entityText = String(entry.entity_type || '') + ' #' + toFa(entry.entity_id || 0);
      if (href) {
        var link = document.createElement('a');
        link.href = href;
        link.textContent = entityText;
        tdEntity.appendChild(link);
      } else {
        var spanEnt = document.createElement('span');
        spanEnt.textContent = entityText;
        tdEntity.appendChild(spanEnt);
      }
      tr.appendChild(tdEntity);

      var tdActor = document.createElement('td');
      tdActor.setAttribute('data-label', 'کاربر');
      var actorWrap = document.createElement('div');
      actorWrap.className = 'pvn-audit-actor';
      var actorName = document.createElement('span');
      actorName.textContent = entry.actor || '';
      var actorMeta = document.createElement('small');
      actorMeta.className = 'pas-muted';
      var roleText = ROLE_LABELS[entry.actor_role] || entry.actor_role || '';
      actorMeta.textContent = entry.ip && entry.ip !== 'local' ? roleText + ' · ' + entry.ip : roleText;
      actorWrap.appendChild(actorName);
      actorWrap.appendChild(actorMeta);
      tdActor.appendChild(actorWrap);
      tr.appendChild(tdActor);

      var tdStatus = document.createElement('td');
      tdStatus.setAttribute('data-label', 'نتیجه');
      var statusBadge = document.createElement('span');
      var st = String(entry.status || 'ok');
      statusBadge.className = 'pas-badge ' + (st === 'ok' ? 'pas-badge-good' : (st === 'denied' ? 'pas-badge-warn' : 'pas-badge-danger'));
      statusBadge.textContent = STATUS_LABELS[st] || st;
      tdStatus.appendChild(statusBadge);
      tr.appendChild(tdStatus);

      var tdSeverity = document.createElement('td');
      tdSeverity.setAttribute('data-label', 'شدت');
      var sevBadge = document.createElement('span');
      sevBadge.className = 'pvn-audit-sev';
      sevBadge.setAttribute('data-severity', String(entry.severity || 'info'));
      sevBadge.textContent = SEVERITY_LABELS[entry.severity] || entry.severity || '';
      tdSeverity.appendChild(sevBadge);
      tr.appendChild(tdSeverity);

      var tdDetail = document.createElement('td');
      tdDetail.setAttribute('data-label', 'توضیح');
      var detailWrap = document.createElement('div');
      detailWrap.className = 'pvn-audit-detail';
      var detailSpan = document.createElement('span');
      detailSpan.textContent = entry.detail || '';
      var hashCode = document.createElement('code');
      hashCode.className = 'pvn-audit-hash';
      var fullHash = String(entry.integrity_hash || '');
      hashCode.title = 'هش زنجیرهٔ ممیزی: ' + fullHash;
      hashCode.textContent = '#' + fullHash.slice(0, 8);
      detailWrap.appendChild(detailSpan);
      detailWrap.appendChild(hashCode);
      tdDetail.appendChild(detailWrap);
      tr.appendChild(tdDetail);

      return tr;
    }

    function prependEntry(entry, isLive) {
      if (!entry || typeof entry.id !== 'number') return false;
      if (seenIds.has(entry.id)) return false;
      seenIds.add(entry.id);
      if (entry.id > latestId) latestId = entry.id;

      var row = buildRow(entry, isLive);
      tbody.insertBefore(row, tbody.firstChild);

      while (tbody.children.length > 400) {
        tbody.removeChild(tbody.lastChild);
      }
      return true;
    }

    function appendEntry(entry) {
      if (!entry || typeof entry.id !== 'number') return false;
      if (seenIds.has(entry.id)) return false;
      seenIds.add(entry.id);
      if (!oldestId || entry.id < oldestId) oldestId = entry.id;
      tbody.appendChild(buildRow(entry, false));
      return true;
    }

    function applyFilters() {
      var queryRaw = searchInput ? searchInput.value : '';
      var normQuery = window.PUI && window.PUI.normalizeSearch
        ? window.PUI.normalizeSearch(queryRaw)
        : String(queryRaw || '').trim().toLowerCase();
      var plugin = pluginSelect ? pluginSelect.value : '';
      var status = statusSelect ? statusSelect.value : '';
      var severity = severitySelect ? severitySelect.value : '';
      var role = roleSelect ? roleSelect.value : '';

      if (exportPlugin) exportPlugin.value = plugin;
      if (exportStatus) exportStatus.value = status;
      if (exportSeverity) exportSeverity.value = severity;
      if (exportRole) exportRole.value = role;
      if (exportQ) exportQ.value = queryRaw.trim();

      document.querySelectorAll('[data-audit-plugin-chip]').forEach(function (chip) {
        var active = chip.getAttribute('data-audit-plugin-chip') === plugin;
        chip.classList.toggle('is-active', active);
        chip.setAttribute('aria-pressed', active ? 'true' : 'false');
      });

      var rows = Array.prototype.slice.call(tbody.querySelectorAll('tr'));
      var total = rows.length;
      var visible = 0;

      rows.forEach(function (tr) {
        var matchPlugin = !plugin || tr.getAttribute('data-plugin') === plugin;
        var matchStatus = !status || tr.getAttribute('data-status') === status;
        var matchSeverity = !severity || tr.getAttribute('data-severity') === severity;
        var matchRole = !role || tr.getAttribute('data-role') === role;
        var hay = window.PUI && window.PUI.normalizeSearch
          ? window.PUI.normalizeSearch(tr.getAttribute('data-filter-text') || tr.textContent || '')
          : String(tr.textContent || '').toLowerCase();
        var matchText = !normQuery || hay.indexOf(normQuery) !== -1;

        var show = matchPlugin && matchStatus && matchSeverity && matchRole && matchText;
        tr.hidden = !show;
        if (show) visible += 1;
      });

      var hasFilters = Boolean(normQuery || plugin || status || severity || role);
      if (resetBtn) resetBtn.hidden = !hasFilters;
      if (countEl) {
        countEl.textContent = hasFilters
          ? (toFa(visible) + ' از ' + toFa(total) + ' مورد')
          : (toFa(total) + ' مورد');
      }
      if (emptyEl) {
        emptyEl.hidden = visible > 0;
      }
    }

    function updatePauseButton() {
      if (!pauseBtn) return;
      pauseBtn.setAttribute('aria-pressed', isPaused ? 'true' : 'false');
      if (isPaused) {
        pauseBtn.textContent = pauseBuffer.length
          ? 'ادامه جریان (' + toFa(pauseBuffer.length) + ' جدید)'
          : 'ادامه جریان';
      } else {
        pauseBtn.textContent = 'توقف موقت جریان';
      }
    }

    if (pauseBtn) {
      pauseBtn.addEventListener('click', function () {
        isPaused = !isPaused;
        if (!isPaused && pauseBuffer.length) {
          for (var i = pauseBuffer.length - 1; i >= 0; i--) {
            prependEntry(pauseBuffer[i], true);
          }
          pauseBuffer = [];
          applyFilters();
        }
        updatePauseButton();
      });
    }

    document.addEventListener('click', function (event) {
      var chip = event.target.closest('[data-audit-plugin-chip]');
      if (!chip) return;
      if (pluginSelect) {
        pluginSelect.value = chip.getAttribute('data-audit-plugin-chip') || '';
        applyFilters();
      }
    });

    if (searchInput) searchInput.addEventListener('input', applyFilters);
    if (pluginSelect) pluginSelect.addEventListener('change', applyFilters);
    if (statusSelect) statusSelect.addEventListener('change', applyFilters);
    if (severitySelect) severitySelect.addEventListener('change', applyFilters);
    if (roleSelect) roleSelect.addEventListener('change', applyFilters);

    if (resetBtn) {
      resetBtn.addEventListener('click', function () {
        if (searchInput) searchInput.value = '';
        if (pluginSelect) pluginSelect.value = '';
        if (statusSelect) statusSelect.value = '';
        if (severitySelect) severitySelect.value = '';
        if (roleSelect) roleSelect.value = '';
        applyFilters();
      });
    }

    /* ── بازبینی زنجیرهٔ یکپارچگی ──────────────────────────── */
    function renderChainState(verification) {
      if (!verification) return;
      var valid = Boolean(verification.valid);
      if (chainBadge) {
        chainBadge.setAttribute('data-state', valid ? 'valid' : 'broken');
        chainBadge.className = 'pas-badge ' + (valid ? 'pas-badge-good' : 'pas-badge-danger');
        chainBadge.textContent = valid ? 'زنجیره سالم' : 'زنجیره نامعتبر';
      }
      if (chainText) {
        chainText.textContent = valid
          ? 'زنجیرهٔ هش ' + toFa(verification.checked || 0) + ' رکورد پیوسته تأیید شد؛ آخرین هش #' + String(verification.latestHash || '').slice(0, 8)
          : 'ناهم‌خوانی در رکورد #' + toFa(verification.brokenId || 0) + ' — احتمال دست‌کاری یا حذف رکورد.';
      }
    }

    if (verifyBtn) {
      verifyBtn.addEventListener('click', function () {
        verifyBtn.disabled = true;
        var original = verifyBtn.textContent;
        verifyBtn.textContent = 'در حال بازبینی...';
        fetch('/api/audit/verify', { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
          .then(function (r) { return r.json(); })
          .then(function (res) {
            renderChainState(res && res.verification);
            toast('بازبینی زنجیرهٔ ممیزی انجام شد.', 'success');
          })
          .catch(function () {
            toast('بازبینی زنجیرهٔ ممیزی ناموفق بود.', 'error');
          })
          .then(function () {
            verifyBtn.disabled = false;
            verifyBtn.textContent = original;
          });
      });
    }

    /* ── بارگذاری صفحه‌های قدیمی‌تر ─────────────────────────── */
    if (moreBtn) {
      moreBtn.addEventListener('click', function () {
        if (loadingOlder || !oldestId) return;
        loadingOlder = true;
        moreBtn.disabled = true;
        moreBtn.textContent = 'در حال بارگذاری...';

        fetch('/api/audit?before_id=' + encodeURIComponent(String(oldestId)) + '&limit=' + encodeURIComponent(String(pageSize)), {
          headers: { 'X-Requested-With': 'XMLHttpRequest' },
        })
          .then(function (r) { return r.json(); })
          .then(function (res) {
            var entries = res && Array.isArray(res.entries) ? res.entries : [];
            var added = 0;
            for (var i = entries.length - 1; i >= 0; i--) {
              if (appendEntry(entries[i])) added += 1;
            }
            if (res && res.stats) updateStatsUI(res.stats);
            applyFilters();
            if (moreStatusEl) {
              moreStatusEl.textContent = added
                ? toFa(added) + ' رویداد قدیمی‌تر بارگذاری شد.'
                : 'رویداد قدیمی‌تری باقی نمانده است.';
            }
            if (!entries.length && moreBtn) {
              moreBtn.hidden = true;
            }
          })
          .catch(function () {
            toast('بارگذاری رویدادهای قدیمی‌تر ناموفق بود.', 'error');
          })
          .then(function () {
            loadingOlder = false;
            moreBtn.disabled = false;
            moreBtn.textContent = 'بارگذاری رویدادهای قدیمی‌تر';
          });
      });
    }

    function connectWebSocket() {
      if (reconnectTimer) {
        window.clearTimeout(reconnectTimer);
        reconnectTimer = null;
      }
      var proto = window.location.protocol === 'https:' ? 'wss:' : 'ws:';
      var wsUrl = proto + '//' + window.location.host + '/ws/audit?since_id=' + encodeURIComponent(String(latestId));
      updateConnUI('connecting', 'در حال برقراری اتصال زنده...');

      try {
        ws = new WebSocket(wsUrl);
      } catch (err) {
        scheduleReconnect();
        return;
      }

      ws.addEventListener('open', function () {
        reconnectDelay = 1500;
        updateConnUI('connected', 'جریان زنده متصل');
      });

      ws.addEventListener('message', function (event) {
        var data;
        try {
          data = JSON.parse(event.data);
        } catch (e) {
          return;
        }
        if (!data || typeof data.type !== 'string') return;

        if (typeof data.activeObservers === 'number' && observersNum) {
          observersNum.textContent = toFa(data.activeObservers);
        }

        if (data.type === 'audit:init' || data.type === 'audit:sync') {
          if (data.stats) updateStatsUI(data.stats);
          if (Array.isArray(data.entries) && data.entries.length) {
            var added = false;
            for (var i = data.entries.length - 1; i >= 0; i--) {
              if (prependEntry(data.entries[i], data.type === 'audit:sync')) {
                added = true;
              }
            }
            if (added) applyFilters();
          }
          return;
        }

        if (data.type === 'audit:entry' && data.entry) {
          if (data.stats) updateStatsUI(data.stats);
          if (isPaused) {
            pauseBuffer.unshift(data.entry);
            updatePauseButton();
          } else {
            if (prependEntry(data.entry, true)) {
              applyFilters();
              if (data.entry.status === 'denied' || data.entry.status === 'error') {
                toast('هشدار ممیزی (' + (data.entry.plugin_label || data.entry.plugin) + '): ' + data.entry.detail, 'error');
              }
            }
          }
        }
      });

      ws.addEventListener('close', function () {
        scheduleReconnect();
      });

      ws.addEventListener('error', function () {
        if (ws && ws.readyState === WebSocket.OPEN) {
          ws.close();
        }
      });
    }

    function scheduleReconnect() {
      updateConnUI('reconnecting', 'در حال اتصال مجدد...');
      if (reconnectTimer) return;
      reconnectTimer = window.setTimeout(function () {
        reconnectTimer = null;
        connectWebSocket();
      }, reconnectDelay);
      reconnectDelay = Math.min(15000, reconnectDelay * 2);
    }

    document.addEventListener('visibilitychange', function () {
      if (document.visibilityState === 'visible') {
        if (ws && ws.readyState === WebSocket.OPEN) {
          try {
            ws.send(JSON.stringify({ type: 'sync', sinceId: latestId }));
          } catch (e) {}
        } else if (!ws || ws.readyState === WebSocket.CLOSED) {
          connectWebSocket();
        }
      }
    });

    applyFilters();
    connectWebSocket();
  }

  initCommandPalette();
  initRealtimeAudit();
})();
