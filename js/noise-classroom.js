(() => {
  'use strict';

  const API_URL = '/api/noise_api.php';
  const SESSION_KEY = 'nc_admin_session_v1';

  const state = {
    activeTab: 'classroom',
    selectedRoomId: null,
    range: '15m',
    refreshIntervalSec: 3,
    isPaused: false,
    pollTimer: null,
    serverClockOffsetMs: 0,
    hasServerClock: false,
    clockTimer: null,
    publicData: null,
    adminSession: loadStoredSession(),
    adminData: null,
    editingRoomId: null,
    chartHitPoints: [],
    modalCallback: null,
    modalTriggerEl: null,
  };

  const $ = (id) => document.getElementById(id);

  function loadStoredSession() {
    try {
      const raw = localStorage.getItem(SESSION_KEY);
      if (!raw) return null;
      const parsed = JSON.parse(raw);
      if (parsed && typeof parsed.token === 'string' && parsed.token.length >= 16) {
        return parsed;
      }
    } catch (_) {
      return null;
    }
    return null;
  }

  function saveStoredSession(sessionObj) {
    state.adminSession = sessionObj;
    try {
      if (sessionObj) {
        localStorage.setItem(SESSION_KEY, JSON.stringify(sessionObj));
      } else {
        localStorage.removeItem(SESSION_KEY);
      }
    } catch (_) {
    }
    syncNavLoginLabel();
  }

  function authHeaders() {
    const headers = { 'Content-Type': 'application/json' };
    if (state.adminSession && state.adminSession.token) {
      headers['X-IGTS-Session-Token'] = state.adminSession.token;
    }
    return headers;
  }

  async function apiGet(action, params = {}) {
    const query = new URLSearchParams({ action, ...params });
    const headers = {};
    if (state.adminSession && state.adminSession.token) {
      headers['X-IGTS-Session-Token'] = state.adminSession.token;
    }
    const res = await fetch(`${API_URL}?${query.toString()}`, {
      method: 'GET',
      headers,
      cache: 'no-store',
    });
    const data = await res.json().catch(() => ({ ok: false, message: 'Respons server tidak valid.' }));
    if (res.status === 401 && data.sessionInvalid) {
      saveStoredSession(null);
    }
    return { status: res.status, data };
  }

  async function apiPost(action, body = {}) {
    const res = await fetch(`${API_URL}?action=${encodeURIComponent(action)}`, {
      method: 'POST',
      headers: authHeaders(),
      body: JSON.stringify(body),
      cache: 'no-store',
    });
    const data = await res.json().catch(() => ({ ok: false, message: 'Respons server tidak valid.' }));
    if (res.status === 401 && data.sessionInvalid) {
      saveStoredSession(null);
    }
    return { status: res.status, data };
  }

  let toastTimer = null;
  function showToast(message, type = 'success') {
    const el = $('nc-toast');
    el.textContent = message;
    el.className = `nc-toast is-${type}`;
    el.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => {
      el.hidden = true;
    }, 4500);
  }

  function showInlineAlert(elId, message, type = 'error') {
    const el = $(elId);
    if (!message) {
      el.hidden = true;
      el.textContent = '';
      return;
    }
    el.textContent = message;
    el.className = `nc-alert nc-alert-${type}`;
    el.hidden = false;
  }

  function statusInfo(status) {
    switch (status) {
      case 'quiet':
        return { label: 'Tenang (Kondusif)', cls: 'is-quiet' };
      case 'moderate':
        return { label: 'Ramai (Peringatan)', cls: 'is-moderate' };
      case 'loud':
        return { label: 'Bising (Melebihi Batas)', cls: 'is-loud' };
      case 'waiting':
        return { label: 'Menunggu Sensor', cls: 'is-waiting' };
      default:
        return { label: 'Offline', cls: 'is-offline' };
    }
  }

  function formatDb(val) {
    return (typeof val === 'number' && Number.isFinite(val)) ? `${val.toFixed(1)} dB` : '--';
  }

  function formatAgo(secondsAgo, lastSeenAt) {
    if (secondsAgo === null || secondsAgo === undefined || !lastSeenAt) {
      return 'Belum pernah kirim';
    }
    if (secondsAgo < 5) return 'Baru saja';
    if (secondsAgo < 60) return `${secondsAgo} detik lalu`;
    const mins = Math.floor(secondsAgo / 60);
    if (mins < 60) return `${mins} menit lalu`;
    const hrs = Math.floor(mins / 60);
    if (hrs < 24) return `${hrs} jam lalu`;
    return lastSeenAt;
  }

  function formatShortTime(tsStr) {
    if (!tsStr) return '';
    const parts = tsStr.split(' ');
    return parts.length > 1 ? parts[1].slice(0, 5) : tsStr;
  }

  function escapeHtml(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function syncServerClock(data) {
    if (!data) return;
    if (typeof data.serverEpochMs === 'number' && Number.isFinite(data.serverEpochMs)) {
      state.serverClockOffsetMs = data.serverEpochMs - Date.now();
      state.hasServerClock = true;
      renderLiveServerClock();
      return;
    }
    if (typeof data.serverTime === 'string' && /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(data.serverTime)) {
      const isoWib = data.serverTime.replace(' ', 'T') + '+07:00';
      const parsedMs = Date.parse(isoWib);
      if (!Number.isNaN(parsedMs)) {
        state.serverClockOffsetMs = parsedMs - Date.now();
        state.hasServerClock = true;
        renderLiveServerClock();
      }
    }
  }

  function formatWibDateTime(epochMs) {
    try {
      const parts = new Intl.DateTimeFormat('en-CA', {
        timeZone: 'Asia/Jakarta',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
        hour12: false,
      }).formatToParts(new Date(epochMs));
      const map = {};
      for (const p of parts) {
        if (p.type !== 'literal') map[p.type] = p.value;
      }
      const hour = map.hour === '24' ? '00' : map.hour;
      return `${map.year}-${map.month}-${map.day} ${hour}:${map.minute}:${map.second} WIB`;
    } catch (_) {
      return new Date(epochMs).toLocaleTimeString('id-ID') + ' WIB';
    }
  }

  function renderLiveServerClock() {
    const el = $('footer-server-time');
    if (!el) return;
    const nowMs = Date.now() + (state.hasServerClock ? state.serverClockOffsetMs : 0);
    const label = state.hasServerClock ? 'Waktu server' : 'Waktu lokal';
    el.textContent = `${label}: ${formatWibDateTime(nowMs)} | Audio diproses lokal tanpa rekaman`;
  }

  function startServerClock() {
    if (state.clockTimer) clearInterval(state.clockTimer);
    renderLiveServerClock();
    state.clockTimer = setInterval(renderLiveServerClock, 1000);
  }

  function syncNavLoginLabel() {
    const navLogin = $('nav-login');
    navLogin.textContent = state.adminSession ? 'Admin Setting' : 'Login';
  }

  function switchTab(tab) {
    state.activeTab = tab;
    const isClassroom = tab === 'classroom';

    $('nav-classroom').classList.toggle('is-active', isClassroom);
    $('nav-classroom').setAttribute('aria-selected', String(isClassroom));
    $('nav-login').classList.toggle('is-active', !isClassroom);
    $('nav-login').setAttribute('aria-selected', String(!isClassroom));

    $('panel-classroom').hidden = !isClassroom;
    $('panel-admin').hidden = isClassroom;

    if (isClassroom) {
      fetchClassroomData(false);
      startPolling();
    } else {
      stopPolling();
      renderAdminEntry();
    }
  }

  function stopPolling() {
    if (state.pollTimer) {
      clearInterval(state.pollTimer);
      state.pollTimer = null;
    }
  }

  function startPolling() {
    stopPolling();
    if (state.isPaused || state.activeTab !== 'classroom') {
      return;
    }
    const ms = Math.max(2, state.refreshIntervalSec) * 1000;
    state.pollTimer = setInterval(() => {
      if (!document.hidden && state.activeTab === 'classroom' && !state.isPaused) {
        fetchClassroomData(true);
      }
    }, ms);
  }

  async function fetchClassroomData(silent = false) {
    if (!silent) {
      $('classroom-loading').hidden = false;
      $('classroom-error').hidden = true;
      $('classroom-locked').hidden = true;
      $('classroom-empty').hidden = true;
      $('classroom-content').hidden = true;
    }

    try {
      const params = { range: state.range };
      if (state.selectedRoomId) {
        params.room_id = String(state.selectedRoomId);
      }
      const { status, data } = await apiGet('public_status', params);
      if (status >= 400 || !data.ok) {
        throw new Error(data.message || `Server merespons status ${status}`);
      }

      state.publicData = data;
      if (data.refreshIntervalSec && data.refreshIntervalSec !== state.refreshIntervalSec) {
        state.refreshIntervalSec = data.refreshIntervalSec;
        startPolling();
      }
      if (data.selectedRoomId) {
        state.selectedRoomId = data.selectedRoomId;
      }

      $('classroom-loading').hidden = true;
      $('classroom-error').hidden = true;

      syncServerClock(data);

      if (data.accessLocked) {
        $('classroom-locked').hidden = false;
        $('classroom-empty').hidden = true;
        $('classroom-content').hidden = true;
        return;
      }

      if (!Array.isArray(data.rooms) || data.rooms.length === 0) {
        $('classroom-locked').hidden = true;
        $('classroom-empty').hidden = false;
        $('classroom-content').hidden = true;
        return;
      }

      $('classroom-locked').hidden = true;
      $('classroom-empty').hidden = true;
      $('classroom-content').hidden = false;
      renderClassroomView(data);
    } catch (err) {
      if (!silent || !state.publicData) {
        $('classroom-loading').hidden = true;
        $('classroom-content').hidden = true;
        $('classroom-locked').hidden = true;
        $('classroom-empty').hidden = true;
        $('classroom-error-msg').textContent = err.message || 'Tidak dapat terhubung ke server.';
        $('classroom-error').hidden = false;
      }
    }
  }

  function renderClassroomView(data) {
    const rooms = data.rooms;
    const activeRoom = rooms.find((r) => r.id === data.selectedRoomId) || rooms[0];

    // Show multi-room switcher ONLY when 2 or more active rooms exist.
    const switcherSection = $('room-switcher-section');
    if (rooms.length > 1) {
      switcherSection.hidden = false;
      $('room-switcher-count').textContent = `${rooms.length} ruang aktif`;
      const grid = $('room-switcher-grid');
      grid.innerHTML = rooms.map((r) => {
        const st = statusInfo(r.status);
        const selected = r.id === activeRoom.id;
        const dbText = r.hasReading ? `${r.dbAvg.toFixed(1)} dB` : '-- dB';
        return `
          <button
            type="button"
            class="nc-room-chip ${selected ? 'is-selected' : ''}"
            data-room-id="${r.id}"
            aria-pressed="${selected ? 'true' : 'false'}"
          >
            <span>
              <span class="nc-room-chip-name">${escapeHtml(r.roomName)}</span>
              <span class="nc-room-chip-code">${escapeHtml(r.roomCode)}${r.locationLabel ? ' | ' + escapeHtml(r.locationLabel) : ''}</span>
            </span>
            <span class="nc-room-chip-right">
              <span class="nc-room-chip-db">${dbText}</span>
              <span class="nc-status-pill ${st.cls}">${st.label.split(' ')[0]}</span>
            </span>
          </button>
        `;
      }).join('');
    } else {
      switcherSection.hidden = true;
    }

    const st = statusInfo(activeRoom.status);
    $('active-room-name').textContent = activeRoom.roomName;
    $('active-room-meta').textContent = activeRoom.locationLabel
      ? `Kode: ${activeRoom.roomCode} | ${activeRoom.locationLabel}`
      : `Kode Ruang: ${activeRoom.roomCode}`;

    const badge = $('active-status-badge');
    badge.textContent = st.label;
    badge.className = `nc-status-pill ${st.cls}`;

    $('active-db-value').textContent = activeRoom.hasReading ? activeRoom.dbAvg.toFixed(1) : '--.-';
    $('active-db-max').textContent = activeRoom.hasReading ? formatDb(activeRoom.dbMax) : 'Belum ada';
    $('active-db-min').textContent = activeRoom.hasReading ? formatDb(activeRoom.dbMin) : 'Belum ada';

    const pct = activeRoom.hasReading ? Math.max(0, Math.min(100, activeRoom.dbAvg)) : 0;
    const fill = $('scale-fill');
    fill.style.width = `${pct}%`;
    fill.className = `nc-scale-fill ${activeRoom.isOnline ? st.cls : 'is-offline'}`;

    const warnPct = Math.max(0, Math.min(100, activeRoom.thresholdWarn));
    const dangerPct = Math.max(0, Math.min(100, activeRoom.thresholdDanger));
    $('scale-marker-warn').style.left = `${warnPct}%`;
    $('scale-marker-danger').style.left = `${dangerPct}%`;
    $('scale-threshold-caption').textContent =
      `Ambang ruang ini: Tenang < ${activeRoom.thresholdWarn} dB, Ramai ${activeRoom.thresholdWarn} sampai ${activeRoom.thresholdDanger} dB, Bising >= ${activeRoom.thresholdDanger} dB.`;

    $('tel-connection').textContent = activeRoom.isOnline
      ? 'Online (Aktif)'
      : (activeRoom.hasReading ? 'Offline (Tidak mengirim)' : 'Menunggu data pertama');
    $('tel-last-seen').textContent = formatAgo(activeRoom.secondsAgo, activeRoom.lastSeenAt);
    $('tel-rssi').textContent = (activeRoom.rssi !== null && activeRoom.rssi !== undefined)
      ? `${activeRoom.rssi} dBm`
      : 'Belum tersedia';
    $('tel-refresh').textContent = state.isPaused
      ? 'Dijeda oleh pengguna'
      : `Setiap ${data.refreshIntervalSec} detik`;

    const sum = data.summary || {};
    $('sum-avg').textContent = sum.sampleCount > 0 ? formatDb(sum.avgDb) : 'Belum ada';
    $('sum-max').textContent = sum.sampleCount > 0 ? formatDb(sum.maxDb) : 'Belum ada';
    $('sum-min').textContent = sum.sampleCount > 0 ? formatDb(sum.minDb) : 'Belum ada';
    $('sum-loud').textContent = sum.sampleCount > 0 ? `${sum.loudCount} kali (${sum.sampleCount} sampel)` : '0 kali';

    const rangeLabelMap = { '15m': '15 Menit Terakhir', '1h': '1 Jam Terakhir', '6h': '6 Jam Terakhir', '24h': '24 Jam Terakhir' };
    $('chart-question-title').textContent = `Tren Kebisingan ${activeRoom.roomName} (${rangeLabelMap[state.range] || '15 Menit Terakhir'})`;

    drawNoiseChart(data.history || [], activeRoom.thresholdWarn, activeRoom.thresholdDanger);
  }

  function drawNoiseChart(points, warnVal, dangerVal) {
    const canvas = $('noise-chart');
    const emptyEl = $('chart-empty-overlay');
    const rect = canvas.parentElement.getBoundingClientRect();
    const width = Math.max(280, Math.floor(rect.width));
    const height = Math.max(220, Math.floor(rect.height));
    const dpr = Math.min(window.devicePixelRatio || 1, 2);

    canvas.width = Math.floor(width * dpr);
    canvas.height = Math.floor(height * dpr);
    const ctx = canvas.getContext('2d');
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    ctx.clearRect(0, 0, width, height);

    state.chartHitPoints = [];

    if (!points || points.length === 0) {
      emptyEl.hidden = false;
      $('chart-tooltip').hidden = true;
      return;
    }
    emptyEl.hidden = true;

    const pad = { top: 18, right: 18, bottom: 32, left: 46 };
    const plotW = width - pad.left - pad.right;
    const plotH = height - pad.top - pad.bottom;

    let maxY = Math.max(90, dangerVal + 15);
    for (const p of points) {
      if (p.max + 8 > maxY) maxY = Math.min(140, Math.ceil((p.max + 10) / 10) * 10);
    }
    const minY = 20;

    const xFor = (idx) => {
      if (points.length === 1) return pad.left + plotW / 2;
      return pad.left + (idx / (points.length - 1)) * plotW;
    };
    const yFor = (val) => {
      const clamped = Math.max(minY, Math.min(maxY, val));
      return pad.top + plotH - ((clamped - minY) / (maxY - minY)) * plotH;
    };

    // Horizontal Y grid and numeric axis
    ctx.font = '600 11px "Plus Jakarta Sans", sans-serif';
    ctx.textAlign = 'right';
    ctx.textBaseline = 'middle';
    const step = (maxY - minY) > 80 ? 20 : 15;
    for (let yv = minY; yv <= maxY; yv += step) {
      const y = yFor(yv);
      ctx.strokeStyle = '#e2e8f0';
      ctx.lineWidth = 1;
      ctx.beginPath();
      ctx.moveTo(pad.left, y);
      ctx.lineTo(width - pad.right, y);
      ctx.stroke();

      ctx.fillStyle = '#475569';
      ctx.fillText(`${yv}`, pad.left - 8, y);
    }

    // Threshold reference lines
    const drawThreshold = (val, color, label) => {
      if (val < minY || val > maxY) return;
      const y = yFor(val);
      ctx.save();
      ctx.strokeStyle = color;
      ctx.lineWidth = 1.5;
      ctx.setLineDash([6, 4]);
      ctx.beginPath();
      ctx.moveTo(pad.left, y);
      ctx.lineTo(width - pad.right, y);
      ctx.stroke();
      ctx.setLineDash([]);
      ctx.fillStyle = color;
      ctx.textAlign = 'right';
      ctx.textBaseline = 'bottom';
      ctx.fillText(`${label} (${val} dB)`, width - pad.right - 2, y - 3);
      ctx.restore();
    };
    drawThreshold(warnVal, '#b45309', 'Ramai');
    drawThreshold(dangerVal, '#dc2626', 'Bising');

    // Peak line (secondary slate)
    ctx.strokeStyle = '#64748b';
    ctx.lineWidth = 1.5;
    ctx.beginPath();
    points.forEach((p, idx) => {
      const x = xFor(idx);
      const y = yFor(p.max);
      if (idx === 0) ctx.moveTo(x, y);
      else ctx.lineTo(x, y);
    });
    ctx.stroke();

    // Average line (primary navy) with subtle area wash
    ctx.fillStyle = 'rgba(11, 36, 71, 0.08)';
    ctx.beginPath();
    points.forEach((p, idx) => {
      const x = xFor(idx);
      const y = yFor(p.avg);
      if (idx === 0) ctx.moveTo(x, y);
      else ctx.lineTo(x, y);
    });
    ctx.lineTo(xFor(points.length - 1), pad.top + plotH);
    ctx.lineTo(xFor(0), pad.top + plotH);
    ctx.closePath();
    ctx.fill();

    ctx.strokeStyle = '#0b2447';
    ctx.lineWidth = 2.4;
    ctx.beginPath();
    points.forEach((p, idx) => {
      const x = xFor(idx);
      const y = yFor(p.avg);
      if (idx === 0) ctx.moveTo(x, y);
      else ctx.lineTo(x, y);
      state.chartHitPoints.push({ x, y, point: p });
    });
    ctx.stroke();

    // Latest point emphasis marker
    const lastHit = state.chartHitPoints[state.chartHitPoints.length - 1];
    if (lastHit) {
      ctx.fillStyle = '#0b2447';
      ctx.beginPath();
      ctx.arc(lastHit.x, lastHit.y, 4, 0, Math.PI * 2);
      ctx.fill();
    }

    // X-axis time labels (max 5 evenly spaced)
    ctx.fillStyle = '#475569';
    ctx.textAlign = 'center';
    ctx.textBaseline = 'top';
    const labelCount = Math.min(5, points.length);
    for (let i = 0; i < labelCount; i++) {
      const idx = labelCount === 1 ? 0 : Math.round((i / (labelCount - 1)) * (points.length - 1));
      ctx.fillText(formatShortTime(points[idx].t), xFor(idx), pad.top + plotH + 9);
    }
  }

  function handleChartPointer(evt) {
    const tooltip = $('chart-tooltip');
    if (state.chartHitPoints.length === 0) {
      tooltip.hidden = true;
      return;
    }
    const canvas = $('noise-chart');
    const rect = canvas.getBoundingClientRect();
    const px = evt.clientX - rect.left;

    let nearest = state.chartHitPoints[0];
    let bestDist = Math.abs(px - nearest.x);
    for (let i = 1; i < state.chartHitPoints.length; i++) {
      const d = Math.abs(px - state.chartHitPoints[i].x);
      if (d < bestDist) {
        bestDist = d;
        nearest = state.chartHitPoints[i];
      }
    }

    if (bestDist > 36) {
      tooltip.hidden = true;
      return;
    }

    const p = nearest.point;
    tooltip.textContent = `${p.t.slice(11, 19)} WIB | Rata-rata ${p.avg.toFixed(1)} dB | Puncak ${p.max.toFixed(1)} dB`;
    tooltip.hidden = false;

    const tipW = tooltip.offsetWidth || 210;
    const left = Math.max(8, Math.min(rect.width - tipW - 8, nearest.x - tipW / 2));
    const top = Math.max(8, nearest.y - 38);
    tooltip.style.left = `${left}px`;
    tooltip.style.top = `${top}px`;
  }

  // Admin View & Setting Logic
  function renderAdminEntry() {
    if (state.adminSession) {
      $('admin-login-view').hidden = true;
      $('admin-settings-view').hidden = false;
      loadAdminState();
    } else {
      $('admin-login-view').hidden = false;
      $('admin-settings-view').hidden = true;
      $('login-identifier').focus();
    }
  }

  async function loadAdminState() {
    $('admin-loading').hidden = false;
    $('admin-error').hidden = true;
    $('admin-workspace').hidden = true;

    try {
      const { status, data } = await apiGet('admin_state');
      if (status === 401 || !data.ok) {
        if (status === 401) {
          saveStoredSession(null);
          renderAdminEntry();
          showInlineAlert('login-error-box', data.message || 'Sesi Admin telah berakhir. Silakan login kembali.');
          return;
        }
        throw new Error(data.message || 'Gagal memuat data admin.');
      }

      state.adminData = data;
      syncServerClock(data);
      $('admin-loading').hidden = true;
      $('admin-workspace').hidden = false;
      renderAdminWorkspace(data);
    } catch (err) {
      $('admin-loading').hidden = true;
      $('admin-error-msg').textContent = err.message || 'Gagal menghubungi server.';
      $('admin-error').hidden = false;
    }
  }

  function renderAdminWorkspace(data) {
    $('admin-identity').textContent = `Masuk sebagai ${data.admin.name} (${data.admin.username})`;
    $('adm-stat-total').textContent = String(data.stats.roomCount);
    $('adm-stat-active').textContent = String(data.stats.activeRoomCount);
    $('adm-stat-online').textContent = String(data.stats.onlineRoomCount);
    $('adm-stat-logs').textContent = String(data.stats.totalReadings);
    $('endpoint-url-display').value = data.ingestEndpoint || '';

    // Populate global settings form
    $('set-access-mode').value = data.settings.accessMode;
    $('set-refresh').value = String(data.settings.refreshIntervalSec);
    $('set-offline').value = String(data.settings.offlineTimeoutSec);
    $('set-retention').value = String(data.settings.retentionDays);

    // Populate export room selector
    const exportSelect = $('export-room');
    const prevVal = exportSelect.value;
    exportSelect.innerHTML = '<option value="0">Semua Ruangan</option>' + data.rooms
      .map((r) => `<option value="${r.id}">${escapeHtml(r.roomCode)} - ${escapeHtml(r.roomName)}</option>`)
      .join('');
    if ([...exportSelect.options].some((o) => o.value === prevVal)) {
      exportSelect.value = prevVal;
    }

    // Render room directory
    const list = $('admin-rooms-list');
    const emptyEl = $('admin-rooms-empty');
    if (data.rooms.length === 0) {
      emptyEl.hidden = false;
      list.innerHTML = '';
      return;
    }
    emptyEl.hidden = true;

    list.innerHTML = data.rooms.map((r) => {
      const st = statusInfo(r.status);
      const rawText = r.rawDbAvg !== null ? `${r.rawDbAvg.toFixed(1)} dB` : 'Belum ada';
      const finalText = r.hasReading ? `${r.dbAvg.toFixed(1)} dB` : 'Belum ada';
      const offsetSign = r.calibrationOffset >= 0 ? `+${r.calibrationOffset.toFixed(1)}` : r.calibrationOffset.toFixed(1);
      const visText = r.isActive ? 'Tampil' : 'Disembunyikan';
      return `
        <article class="nc-room-item" data-room-id="${r.id}">
          <div class="nc-room-item-top">
            <div>
              <h4 class="nc-room-item-title">${escapeHtml(r.roomName)} (${escapeHtml(r.roomCode)})</h4>
              <p class="nc-room-item-sub">${r.locationLabel ? escapeHtml(r.locationLabel) + ' | ' : ''}${visText} | Key: <code>${escapeHtml(r.deviceKeyPreview)}</code></p>
            </div>
            <span class="nc-status-pill ${st.cls}">${st.label.split(' ')[0]}</span>
          </div>
          <div class="nc-room-item-meta">
            <span>Raw sensor: <strong>${rawText}</strong></span>
            <span>Kalibrasi (${offsetSign} dB): <strong>${finalText}</strong></span>
            <span>Ambang: <strong>${r.thresholdWarn} / ${r.thresholdDanger} dB</strong></span>
            <span>Log: <strong>${r.totalReadings}</strong> (${formatAgo(r.secondsAgo, r.lastSeenAt)})</span>
          </div>
          <div class="nc-room-item-actions">
            <button type="button" class="nc-btn nc-btn-secondary nc-btn-sm" data-act="edit" data-id="${r.id}">Edit & Kalibrasi</button>
            <button type="button" class="nc-btn nc-btn-secondary nc-btn-sm" data-act="regen" data-id="${r.id}">Key Baru</button>
            <button type="button" class="nc-btn nc-btn-secondary nc-btn-sm" data-act="clear" data-id="${r.id}">Reset Log</button>
            <button type="button" class="nc-btn nc-btn-danger nc-btn-sm" data-act="delete" data-id="${r.id}">Hapus</button>
          </div>
        </article>
      `;
    }).join('');
  }

  function resetRoomForm() {
    state.editingRoomId = null;
    $('room-id').value = '';
    $('room-code').value = '';
    $('room-name').value = '';
    $('room-location').value = '';
    $('room-warn').value = '50.0';
    $('room-danger').value = '65.0';
    $('room-calibration').value = '0.0';
    $('room-active').checked = true;
    $('room-form-title').textContent = 'Tambah Ruang Kelas Baru';
    $('btn-save-room').textContent = 'Simpan Ruang & Buat API Key';
    $('btn-cancel-edit').hidden = true;
    $('calibration-preview').textContent = 'Gunakan selisih terhadap Sound Level Meter. Nilai akhir = Raw dB + Offset.';
    showInlineAlert('room-form-alert', '');
  }

  function startEditRoom(roomId) {
    if (!state.adminData) return;
    const room = state.adminData.rooms.find((r) => r.id === roomId);
    if (!room) return;

    state.editingRoomId = room.id;
    $('room-id').value = String(room.id);
    $('room-code').value = room.roomCode;
    $('room-name').value = room.roomName;
    $('room-location').value = room.locationLabel || '';
    $('room-warn').value = String(room.thresholdWarn);
    $('room-danger').value = String(room.thresholdDanger);
    $('room-calibration').value = String(room.calibrationOffset);
    $('room-active').checked = room.isActive;
    $('room-form-title').textContent = `Edit Ruang: ${room.roomName}`;
    $('btn-save-room').textContent = 'Simpan Perubahan Ruang';
    $('btn-cancel-edit').hidden = false;
    showInlineAlert('room-form-alert', '');
    updateCalibrationPreview();
    $('room-name').focus();
  }

  function updateCalibrationPreview() {
    const previewEl = $('calibration-preview');
    const offset = parseFloat($('room-calibration').value);
    if (!state.editingRoomId || !state.adminData) {
      previewEl.textContent = 'Gunakan selisih terhadap Sound Level Meter. Nilai akhir = Raw dB + Offset.';
      return;
    }
    const room = state.adminData.rooms.find((r) => r.id === state.editingRoomId);
    if (!room || room.rawDbAvg === null || Number.isNaN(offset)) {
      previewEl.textContent = 'Belum ada pembacaan raw dari ESP32-S3 untuk ruangan ini.';
      return;
    }
    const finalDb = Math.max(0, Math.min(140, room.rawDbAvg + offset));
    const sign = offset >= 0 ? `+${offset.toFixed(1)}` : offset.toFixed(1);
    previewEl.textContent = `Pratinjau live: Raw ${room.rawDbAvg.toFixed(1)} dB (${sign} dB) = ${finalDb.toFixed(1)} dB SPL.`;
  }

  function showGeneratedKey(rawKey) {
    $('generated-device-key').textContent = rawKey;
    $('device-key-banner').hidden = false;
    $('device-key-banner').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }

  async function copyText(text, successMsg) {
    try {
      await navigator.clipboard.writeText(text);
      showToast(successMsg, 'success');
    } catch (_) {
      showToast('Salin manual dari kotak teks yang tersedia.', 'error');
    }
  }

  // Accessible Modal Dialog (R-26, R-32)
  function openConfirmModal({ title, description, confirmLabel, onConfirm, triggerEl }) {
    state.modalCallback = onConfirm;
    state.modalTriggerEl = triggerEl || document.activeElement;
    $('nc-modal-title').textContent = title;
    $('nc-modal-desc').textContent = description;
    $('nc-modal-confirm').textContent = confirmLabel || 'Lanjutkan';
    $('nc-modal-backdrop').hidden = false;
    $('nc-modal-cancel').focus();
  }

  function closeConfirmModal() {
    $('nc-modal-backdrop').hidden = true;
    state.modalCallback = null;
    if (state.modalTriggerEl && typeof state.modalTriggerEl.focus === 'function') {
      state.modalTriggerEl.focus();
    }
    state.modalTriggerEl = null;
  }

  async function handleExportCsv() {
    if (!state.adminSession) return;
    const roomId = $('export-room').value;
    const days = $('export-days').value;
    const btn = $('btn-export-csv');
    btn.disabled = true;
    btn.textContent = 'Menyiapkan CSV...';
    try {
      const res = await fetch(`${API_URL}?action=export_csv&room_id=${encodeURIComponent(roomId)}&days=${encodeURIComponent(days)}`, {
        method: 'GET',
        headers: { 'X-IGTS-Session-Token': state.adminSession.token },
      });
      if (!res.ok) {
        const errData = await res.json().catch(() => ({}));
        throw new Error(errData.message || 'Gagal mengunduh CSV.');
      }
      const blob = await res.blob();
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = `noise-classroom-${new Date().toISOString().slice(0, 10)}.csv`;
      document.body.appendChild(a);
      a.click();
      a.remove();
      URL.revokeObjectURL(url);
      showToast('File laporan CSV berhasil diunduh.', 'success');
    } catch (err) {
      showToast(err.message || 'Gagal mengunduh laporan CSV.', 'error');
    } finally {
      btn.disabled = false;
      btn.textContent = 'Unduh Laporan CSV';
    }
  }

  function bindEvents() {
    $('nav-classroom').addEventListener('click', () => switchTab('classroom'));
    $('nav-login').addEventListener('click', () => switchTab('admin'));

    $('btn-go-login-locked').addEventListener('click', () => switchTab('admin'));
    $('btn-go-login-empty').addEventListener('click', () => switchTab('admin'));
    $('btn-retry-load').addEventListener('click', () => fetchClassroomData(false));
    $('btn-manual-refresh').addEventListener('click', () => fetchClassroomData(false));

    $('btn-toggle-poll').addEventListener('click', () => {
      state.isPaused = !state.isPaused;
      const btn = $('btn-toggle-poll');
      btn.setAttribute('aria-pressed', String(state.isPaused));
      btn.textContent = state.isPaused ? 'Lanjutkan Pembaruan' : 'Jeda Pembaruan';
      if (state.isPaused) {
        stopPolling();
        $('tel-refresh').textContent = 'Dijeda oleh pengguna';
      } else {
        fetchClassroomData(true);
        startPolling();
      }
    });

    $('room-switcher-grid').addEventListener('click', (evt) => {
      const btn = evt.target.closest('button[data-room-id]');
      if (!btn) return;
      state.selectedRoomId = Number(btn.dataset.roomId);
      fetchClassroomData(false);
    });

    document.querySelectorAll('.nc-range-btn').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.range = btn.dataset.range;
        document.querySelectorAll('.nc-range-btn').forEach((b) => b.classList.toggle('is-active', b === btn));
        fetchClassroomData(false);
      });
    });

    const chartCanvas = $('noise-chart');
    chartCanvas.addEventListener('mousemove', handleChartPointer);
    chartCanvas.addEventListener('click', handleChartPointer);
    chartCanvas.addEventListener('mouseleave', () => {
      $('chart-tooltip').hidden = true;
    });

    window.addEventListener('resize', () => {
      if (state.publicData && state.publicData.rooms && state.publicData.rooms.length > 0 && state.activeTab === 'classroom') {
        const activeRoom = state.publicData.rooms.find((r) => r.id === state.publicData.selectedRoomId) || state.publicData.rooms[0];
        drawNoiseChart(state.publicData.history || [], activeRoom.thresholdWarn, activeRoom.thresholdDanger);
      }
    });

    // Admin Login Form
    $('btn-toggle-pass').addEventListener('click', () => {
      const input = $('login-password');
      const btn = $('btn-toggle-pass');
      const show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      btn.textContent = show ? 'Sembunyikan' : 'Lihat';
      btn.setAttribute('aria-label', show ? 'Sembunyikan password' : 'Tampilkan password');
      btn.setAttribute('aria-pressed', String(show));
    });

    $('admin-login-form').addEventListener('submit', async (evt) => {
      evt.preventDefault();
      showInlineAlert('login-error-box', '');
      const identifier = $('login-identifier').value.trim();
      const password = $('login-password').value;
      if (!identifier || !password) {
        showInlineAlert('login-error-box', 'Username/Email dan Password wajib diisi.');
        return;
      }

      const btn = $('btn-login-submit');
      btn.disabled = true;
      btn.textContent = 'Memverifikasi...';
      try {
        const { status, data } = await apiPost('admin_login', { identifier, password });
        if (status >= 400 || !data.ok) {
          showInlineAlert('login-error-box', data.message || 'Login gagal.');
          return;
        }
        saveStoredSession({ token: data.sessionToken, admin: data.admin });
        $('login-password').value = '';
        showToast(`Selamat datang, ${data.admin.name}.`, 'success');
        renderAdminEntry();
      } catch (_) {
        showInlineAlert('login-error-box', 'Tidak dapat menghubungi server login.');
      } finally {
        btn.disabled = false;
        btn.textContent = 'Masuk sebagai Admin';
      }
    });

    $('btn-admin-refresh').addEventListener('click', () => loadAdminState());
    $('btn-admin-retry').addEventListener('click', () => loadAdminState());

    $('btn-admin-logout').addEventListener('click', async () => {
      await apiPost('admin_logout', {});
      saveStoredSession(null);
      state.adminData = null;
      $('device-key-banner').hidden = true;
      showToast('Anda telah keluar dari sesi Admin.', 'success');
      renderAdminEntry();
    });

    $('btn-close-key-banner').addEventListener('click', () => {
      $('device-key-banner').hidden = true;
      $('generated-device-key').textContent = '';
    });

    $('btn-copy-device-key').addEventListener('click', () => {
      copyText($('generated-device-key').textContent, 'Device API Key berhasil disalin.');
    });

    $('btn-copy-endpoint').addEventListener('click', () => {
      copyText($('endpoint-url-display').value, 'URL endpoint ingest berhasil disalin.');
    });

    $('btn-new-room').addEventListener('click', () => {
      resetRoomForm();
      $('room-code').focus();
    });

    $('btn-cancel-edit').addEventListener('click', () => resetRoomForm());
    $('room-calibration').addEventListener('input', updateCalibrationPreview);

    $('room-editor-form').addEventListener('submit', async (evt) => {
      evt.preventDefault();
      showInlineAlert('room-form-alert', '');

      const payload = {
        id: state.editingRoomId || undefined,
        roomCode: $('room-code').value.trim(),
        roomName: $('room-name').value.trim(),
        locationLabel: $('room-location').value.trim(),
        thresholdWarn: parseFloat($('room-warn').value),
        thresholdDanger: parseFloat($('room-danger').value),
        calibrationOffset: parseFloat($('room-calibration').value),
        isActive: $('room-active').checked,
      };

      const btn = $('btn-save-room');
      btn.disabled = true;
      try {
        const action = state.editingRoomId ? 'room_update' : 'room_create';
        const { status, data } = await apiPost(action, payload);
        if (status >= 400 || !data.ok) {
          showInlineAlert('room-form-alert', data.message || 'Gagal menyimpan ruang kelas.');
          return;
        }
        showToast(data.message || 'Ruang kelas tersimpan.', 'success');
        if (data.deviceKey) {
          showGeneratedKey(data.deviceKey);
        }
        resetRoomForm();
        await loadAdminState();
      } catch (_) {
        showInlineAlert('room-form-alert', 'Gagal menghubungi server.');
      } finally {
        btn.disabled = false;
      }
    });

    $('admin-rooms-list').addEventListener('click', (evt) => {
      const btn = evt.target.closest('button[data-act]');
      if (!btn || !state.adminData) return;
      const roomId = Number(btn.dataset.id);
      const act = btn.dataset.act;
      const room = state.adminData.rooms.find((r) => r.id === roomId);
      if (!room) return;

      if (act === 'edit') {
        startEditRoom(roomId);
        return;
      }

      if (act === 'regen') {
        openConfirmModal({
          title: 'Buat Device API Key Baru?',
          description: `API Key lama milik ${room.roomName} (${room.roomCode}) akan langsung tidak berlaku. Anda harus memperbarui token pada ESP32-S3 ruangan ini.`,
          confirmLabel: 'Buat Key Baru',
          triggerEl: btn,
          onConfirm: async () => {
            const { status, data } = await apiPost('room_regenerate_key', { id: roomId });
            if (status >= 400 || !data.ok) {
              showToast(data.message || 'Gagal membuat key baru.', 'error');
              return;
            }
            showToast(data.message, 'success');
            if (data.deviceKey) showGeneratedKey(data.deviceKey);
            await loadAdminState();
          },
        });
        return;
      }

      if (act === 'clear') {
        openConfirmModal({
          title: 'Reset Log Ruangan?',
          description: `Seluruh riwayat pengukuran dB untuk ${room.roomName} akan dihapus agar grafik mulai bersih kembali.`,
          confirmLabel: 'Reset Log',
          triggerEl: btn,
          onConfirm: async () => {
            const { status, data } = await apiPost('room_clear_logs', { roomId });
            if (status >= 400 || !data.ok) {
              showToast(data.message || 'Gagal mereset log.', 'error');
              return;
            }
            showToast(data.message, 'success');
            await loadAdminState();
          },
        });
        return;
      }

      if (act === 'delete') {
        openConfirmModal({
          title: 'Hapus Ruang Kelas?',
          description: `Ruang ${room.roomName} (${room.roomCode}) beserta seluruh riwayat pengukuran dan Device API Key akan dihapus permanen.`,
          confirmLabel: 'Hapus Permanen',
          triggerEl: btn,
          onConfirm: async () => {
            const { status, data } = await apiPost('room_delete', { id: roomId });
            if (status >= 400 || !data.ok) {
              showToast(data.message || 'Gagal menghapus ruang.', 'error');
              return;
            }
            if (state.editingRoomId === roomId) resetRoomForm();
            if (state.selectedRoomId === roomId) state.selectedRoomId = null;
            showToast(data.message, 'success');
            await loadAdminState();
          },
        });
      }
    });

    $('btn-export-csv').addEventListener('click', handleExportCsv);

    $('btn-clear-all-logs').addEventListener('click', (evt) => {
      openConfirmModal({
        title: 'Reset Semua Log Pengukuran?',
        description: 'Semua data riwayat kebisingan pada seluruh ruang kelas akan dihapus. Daftar ruangan dan API Key tetap aman.',
        confirmLabel: 'Reset Semua Log',
        triggerEl: evt.currentTarget,
        onConfirm: async () => {
          const { status, data } = await apiPost('room_clear_logs', { roomId: 0 });
          if (status >= 400 || !data.ok) {
            showToast(data.message || 'Gagal mereset log.', 'error');
            return;
          }
          showToast(data.message, 'success');
          await loadAdminState();
        },
      });
    });

    $('global-settings-form').addEventListener('submit', async (evt) => {
      evt.preventDefault();
      showInlineAlert('settings-form-alert', '');
      const btn = $('btn-save-settings');
      btn.disabled = true;
      try {
        const { status, data } = await apiPost('settings_save', {
          accessMode: $('set-access-mode').value,
          refreshIntervalSec: Number($('set-refresh').value),
          offlineTimeoutSec: Number($('set-offline').value),
          retentionDays: Number($('set-retention').value),
        });
        if (status >= 400 || !data.ok) {
          showInlineAlert('settings-form-alert', data.message || 'Gagal menyimpan pengaturan.');
          return;
        }
        state.refreshIntervalSec = data.settings.refreshIntervalSec;
        showToast(data.message, 'success');
        await loadAdminState();
      } catch (_) {
        showInlineAlert('settings-form-alert', 'Gagal menghubungi server.');
      } finally {
        btn.disabled = false;
      }
    });

    // Modal handlers + Escape key
    $('nc-modal-cancel').addEventListener('click', closeConfirmModal);
    $('nc-modal-backdrop').addEventListener('click', (evt) => {
      if (evt.target === $('nc-modal-backdrop')) closeConfirmModal();
    });
    $('nc-modal-confirm').addEventListener('click', async () => {
      const cb = state.modalCallback;
      closeConfirmModal();
      if (typeof cb === 'function') {
        await cb();
      }
    });
    document.addEventListener('keydown', (evt) => {
      if (evt.key === 'Escape' && !$('nc-modal-backdrop').hidden) {
        closeConfirmModal();
      }
    });
  }

  function initApp() {
    syncNavLoginLabel();
    bindEvents();
    startServerClock();
    fetchClassroomData(false);
    startPolling();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initApp);
  } else {
    initApp();
  }
})();
