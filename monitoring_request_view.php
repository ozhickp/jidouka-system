<?php
// Tampilan monitoring REQUEST dari form maintenance (gaya sama dengan history_maintenance.php).
// Dipakai halaman tujuan; variabel di-set oleh file pemanggil:
//   $TARGET      = 'picking_yard' | 'maintenance'
//   $PAGE_TITLE  = judul halaman
//   $ALARM_SOUND = (opsional) file suara alarm, default assets/beep2.mp3. '' = beep bawaan browser.
// Data diambil dari get_requests.php (tabel machine_request).
include "config.php";
$today = date('Y-m-d');
$alarm_src = isset($ALARM_SOUND) ? trim($ALARM_SOUND) : 'assets/beep2.mp3';
?>
<!DOCTYPE html>
<html>

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars($PAGE_TITLE) ?></title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">

    <style>
        /* Satu halaman penuh tanpa scroll halaman: hanya tabel yang bisa di-scroll */
        html,
        body {
            height: 100%;
            overflow: hidden;
        }

        body {
            background: #f4f6f9;
            font-size: 14px;
        }

        .page {
            height: 100vh;
            display: flex;
            flex-direction: column;
            padding: 12px 16px;
        }

        .page>* {
            flex-shrink: 0;
        }

        .card {
            border-radius: 12px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.05);
        }

        .filter-bar {
            padding: 8px 14px;
        }

        /* kartu tabel mengisi sisa tinggi layar */

        .table-card {
            flex: 1 1 auto;
            min-height: 0;
            display: flex;
            flex-direction: column;
            padding: 12px 16px;
        }

        .table-card .table-responsive {
            flex: 1 1 auto;
            min-height: 0;
            overflow: auto;
        }

        /* ALARM */

        .alarm-bar {
            display: none;
            font-weight: 700;
            text-align: center;
            border-radius: 10px;
            padding: 7px 12px;
            margin-bottom: 10px;
            color: #fff;
            animation: barBlink 1s infinite;
        }

        body.alarm .alarm-bar {
            display: block;
        }

        @keyframes barBlink {

            0%,
            100% {
                background: #b00020;
            }

            50% {
                background: #ff3b3b;
            }
        }

        .sound-notice {
            display: none;
            background: #fff3cd;
            color: #664d03;
            border: 1px solid #ffecb5;
            border-radius: 8px;
            font-size: 13px;
            text-align: center;
            padding: 4px 10px;
            margin-bottom: 10px;
        }

        /* TABLE */

        .table {
            font-size: 12.5px;
            width: 100%;
            text-align: center;
            margin-bottom: 0;
        }

        .table th,
        .table td {
            vertical-align: middle;
            text-align: center;
            padding: .4rem .35rem;
        }

        .table thead th {
            background: #198754;
            color: white;
            font-weight: 600;
        }

        /* sticky header & total */

        .table-responsive thead th {
            position: sticky;
            top: 0;
            z-index: 20;
        }

        .table-responsive tfoot td {
            position: sticky;
            bottom: 0;
            z-index: 20;
            background: #e8f5e9;
            font-size: 14px;
            font-weight: 700;
        }

        .table th:first-child,
        .table td:first-child {
            width: 34px;
        }

        .nowrap {
            white-space: nowrap;
        }

        .plant-col {
            text-transform: capitalize;
        }

        .time-main {
            font-weight: 600;
        }

        .time-sub {
            font-size: 11px;
            color: #6c757d;
        }

        .req-row td {
            background: #fff;
        }

        .req-row:hover td {
            background: #eef8f1;
        }

        .req-row.pending td {
            background: #fdecea;
            animation: rowBlink 1.2s infinite;
        }

        @keyframes rowBlink {

            0%,
            100% {
                background: #fdecea;
            }

            50% {
                background: #f7c6cc;
            }
        }

        .machine-col {
            font-weight: 600;
            color: #0d6efd;
        }

        .text-limit {
            min-width: 150px;
            text-align: left !important;
            word-break: break-word;
        }

        .cat-badge {
            display: inline-block;
            max-width: 120px;
            white-space: normal;
            font-weight: 500;
            line-height: 1.3;
            background: #0d6efd;
        }

        .duration-badge {
            background: #e8f5e9;
            color: #198754;
            padding: 4px 8px;
            border-radius: 6px;
            font-size: 12px;
            font-family: monospace;
        }

        .req-row.pending .duration-badge {
            background: #ffe3e6;
            color: #b00020;
            font-weight: 700;
        }

        /* filter kolom di header tabel (gaya Excel) */

        .hf-btn {
            background: rgba(255, 255, 255, .22);
            border: 0;
            color: #fff;
            border-radius: 3px;
            font-size: 10px;
            line-height: 1;
            padding: 3px 5px;
            margin-left: 4px;
            cursor: pointer;
        }

        .hf-btn:hover {
            background: rgba(255, 255, 255, .4);
        }

        .hf-btn.active {
            background: #ffc107;
            color: #000;
        }

        #hfPanel {
            display: none;
            position: fixed;
            z-index: 3000;
            width: 250px;
            background: #fff;
            border: 1px solid #ced4da;
            border-radius: 8px;
            box-shadow: 0 6px 20px rgba(0, 0, 0, .2);
            font-size: 13px;
        }

        .hf-list {
            max-height: 280px;
            overflow-y: auto;
            padding: 4px 0;
        }

        .hf-item {
            padding: 5px 12px 5px 26px;
            cursor: pointer;
            position: relative;
            text-align: left;
        }

        .hf-item:hover {
            background: #eef8f1;
        }

        .hf-item.sel {
            font-weight: 600;
            color: #198754;
        }

        .hf-item.sel::before {
            content: "\2713";
            position: absolute;
            left: 8px;
        }

        .sound-btn {
            width: 120px;
            text-align: right;
        }
    </style>
</head>

<body>
    <audio id="alarmSound" preload="auto">
        <?php if ($alarm_src !== ''): ?>
            <source src="<?= htmlspecialchars($alarm_src) ?>">
        <?php endif; ?>
    </audio>

    <div class="page">

        <!-- HEADER -->

        <div class="d-flex justify-content-between align-items-center mb-2">

            <a href="index.php" class="btn btn-outline-secondary">
                ← Back
            </a>

            <h3 class="m-0 text-center flex-grow-1">
                <?= htmlspecialchars($PAGE_TITLE) ?>
            </h3>

            <div class="sound-btn">
                <button type="button" id="soundBtn" class="btn btn-outline-secondary btn-sm" title="Suara alarm ON/OFF">🔊</button>
            </div>

        </div>

        <div class="alarm-bar" id="alarmBar"></div>
        <div class="sound-notice" id="soundNotice">🔇 Klik di mana saja pada halaman ini untuk mengaktifkan suara alarm</div>

        <!-- FILTER (ringkas) -->

        <div class="card shadow-sm filter-bar mb-2">

            <div class="d-flex flex-wrap align-items-center gap-3">

                <span class="text-success fw-semibold small">Tampilkan data:</span>

                <div class="d-flex align-items-center gap-2">
                    <label class="small text-muted mb-0" for="filterDate">Hari</label>
                    <input type="date" id="filterDate" class="form-control form-control-sm" style="width:150px;" value="<?= $today ?>">
                </div>

                <div class="d-flex align-items-center gap-2">
                    <label class="small text-muted mb-0" for="filterMonth">Bulan</label>
                    <input type="month" id="filterMonth" class="form-control form-control-sm" style="width:150px;">
                </div>

                <div class="d-flex align-items-center gap-2">
                    <label class="small text-muted mb-0" for="filterYear">Tahun</label>
                    <input type="number" id="filterYear" class="form-control form-control-sm" style="width:90px;" placeholder="<?= date('Y') ?>" min="2000" max="2100">
                </div>

                <div class="d-flex align-items-center gap-2">
                    <span class="badge text-bg-danger" id="cntPending">Menunggu: 0</span>
                    <span class="badge text-bg-success" id="cntDone">Terkirim: 0</span>
                    <span class="badge text-bg-secondary" id="cntTotal">Total: 0</span>
                </div>

                <div class="ms-auto d-flex align-items-center gap-2">
                    <span id="hfSummary" class="small text-muted"></span>
                    <button type="button" id="resetFilter" class="btn btn-outline-secondary btn-sm py-0" style="display:none;">
                        Reset filter kolom
                    </button>
                </div>

            </div>

        </div>

        <!-- TABLE (mengisi sisa layar, hanya tabel yang scroll) -->

        <div class="card shadow-sm table-card">

            <h5 class="mb-2">Data Request <?= htmlspecialchars($PAGE_TITLE) ?></h5>

            <div class="table-responsive">

                <table class="table table-bordered align-middle text-center">

                    <thead>

                        <tr>
                            <th>No</th>
                            <th>Plant <button type="button" class="hf-btn" data-filter="plant" title="Filter Plant">&#9662;</button></th>
                            <th>Process <button type="button" class="hf-btn" data-filter="machine" title="Filter Process">&#9662;</button></th>
                            <th>Engine Type <button type="button" class="hf-btn" data-filter="type" title="Filter Engine Type">&#9662;</button></th>
                            <th>Serial Number</th>
                            <th>Kategori Problem</th>
                            <th>Problem</th>
                            <th>Status <button type="button" class="hf-btn" data-filter="status" title="Filter Status">&#9662;</button></th>
                            <th>Request</th>
                            <th>Terkirim</th>
                            <th>Durasi</th>
                        </tr>

                    </thead>

                    <tbody id="reqBody"></tbody>

                    <tfoot>

                        <tr>
                            <td colspan="10" title="Jumlah durasi request yang sudah terkirim (sesuai filter)">TOTAL</td>
                            <td id="totalDur">00:00:00</td>
                        </tr>

                    </tfoot>

                </table>

                <div class="text-center text-muted py-4" id="empty" style="display:none;">
                    Belum ada request pada periode ini
                </div>

            </div>

        </div>

    </div>

    <!-- PANEL FILTER KOLOM (gaya Excel) -->

    <div id="hfPanel">
        <div class="p-2 border-bottom">
            <input type="text" id="hfSearch" class="form-control form-control-sm" placeholder="Cari...">
        </div>
        <div id="hfList" class="hf-list"></div>
    </div>

    <script>
        const TARGET = <?= json_encode($TARGET) ?>;
        let todayStr = <?= json_encode($today) ?>; // tanggal server, diperbarui tiap polling
        let followToday = true; // selama masih di "hari ini", tanggal ikut berganti saat lewat tengah malam

        const STATUS_LABEL = {
            requested: 'Menunggu',
            delivered: 'Terkirim'
        };
        const HF_NAME = {
            plant: 'Plant',
            machine: 'Process',
            type: 'Engine Type',
            status: 'Status'
        };

        let filterType = 'daily';
        let filterValue = todayStr;
        let deliveredItems = []; // request terkirim pada periode terpilih
        let pendingItems = []; // semua request menunggu (semua tanggal), terlama dulu
        let lastSig = '';
        const hf = {
            plant: '',
            machine: '',
            type: '',
            status: ''
        };
        let hfKey = null;

        const $ = id => document.getElementById(id);
        const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#39;'
        } [c]));

        // ── FORMAT ──
        const fmtDur = total => {
            total = Math.max(0, total | 0);
            const p = n => String(n).padStart(2, '0');
            return p(Math.floor(total / 3600)) + ':' + p(Math.floor(total % 3600 / 60)) + ':' + p(total % 60);
        };
        // 'YYYY-MM-DD HH:MM:SS' -> 'DD/MM/YY HH:MM:SS'
        const fmtTime = s => s ? (s.slice(8, 10) + '/' + s.slice(5, 7) + '/' + s.slice(2, 4) + ' ' + s.slice(11, 19)) : '-';

        // ── ALARM ──
        // Suara utama: file audio ($ALARM_SOUND). Kalau file tidak ada / tidak bisa diputar,
        // otomatis memakai bunyi beep buatan browser (Web Audio) supaya alarm tetap bunyi.
        const audio = $('alarmSound');
        let soundEnabled = true;
        let alarmTimer = null;
        let useBeep = !audio.querySelector('source');
        let actx = null;

        audio.querySelectorAll('source').forEach(s => s.addEventListener('error', () => {
            useBeep = true;
        }));

        function getCtx() {
            if (!actx) {
                const AC = window.AudioContext || window.webkitAudioContext;
                if (AC) actx = new AC();
            }
            return actx;
        }

        function beep() {
            const c = getCtx();
            if (!c) return false;
            if (c.state === 'suspended') c.resume();
            if (c.state !== 'running') return false; // belum ada klik pertama
            for (let i = 0; i < 3; i++) {
                const t = c.currentTime + i * 0.28;
                const o = c.createOscillator();
                const g = c.createGain();
                o.type = 'square';
                o.frequency.value = 880;
                g.gain.setValueAtTime(0.0001, t);
                g.gain.exponentialRampToValueAtTime(0.25, t + 0.02);
                g.gain.exponentialRampToValueAtTime(0.0001, t + 0.2);
                o.connect(g);
                g.connect(c.destination);
                o.start(t);
                o.stop(t + 0.22);
            }
            return true;
        }

        function noticeIfAlarm() {
            if (document.body.classList.contains('alarm')) $('soundNotice').style.display = 'block';
        }

        function playAlarm() {
            if (!soundEnabled) return;
            if (useBeep) {
                if (beep()) $('soundNotice').style.display = 'none';
                else noticeIfAlarm();
                return;
            }
            audio.currentTime = 0;
            audio.play().then(() => {
                $('soundNotice').style.display = 'none';
            }).catch(err => {
                if (err && err.name === 'NotSupportedError') { // file tidak ada / format tidak didukung
                    useBeep = true;
                    playAlarm();
                    return;
                }
                noticeIfAlarm(); // diblokir browser sampai ada klik pertama
            });
        }

        function syncAlarm(total) {
            const on = total > 0;
            document.body.classList.toggle('alarm', on);
            if (on) {
                let t = '⚠ ' + total + ' REQUEST MENUNGGU BARANG';
                $('alarmBar').textContent = t;
                if (!alarmTimer) {
                    playAlarm();
                    alarmTimer = setInterval(playAlarm, 4000);
                }
            } else {
                if (alarmTimer) {
                    clearInterval(alarmTimer);
                    alarmTimer = null;
                }
                audio.pause();
                $('soundNotice').style.display = 'none';
            }
        }

        // Buka blokir suara pada interaksi pertama (aturan browser)
        function unlockAudio() {
            const c = getCtx();
            if (c && c.state === 'suspended') c.resume();
            audio.muted = true;
            audio.play().then(() => {
                audio.pause();
                audio.currentTime = 0;
                audio.muted = false;
                $('soundNotice').style.display = 'none';
            }).catch(() => {
                audio.muted = false;
            });
        }
        document.addEventListener('pointerdown', unlockAudio, {
            once: true
        });
        document.addEventListener('keydown', unlockAudio, {
            once: true
        });

        $('soundBtn').addEventListener('click', () => {
            soundEnabled = !soundEnabled;
            $('soundBtn').textContent = soundEnabled ? '🔊' : '🔇';
            if (!soundEnabled) audio.pause();
            else if (alarmTimer) playAlarm();
        });

        // ── FILTER KOLOM (gaya Excel, dari data yang sedang dimuat) ──
        function valueOf(key, it) {
            if (key === 'plant') return it.plant || '';
            if (key === 'machine') return it.machine_name || '';
            if (key === 'type') return it.engine_type || '';
            return it.status || '';
        }

        function labelOf(key, v) {
            if (key === 'status') return STATUS_LABEL[v] || v;
            if (key === 'plant') return v.charAt(0).toUpperCase() + v.slice(1);
            return v;
        }

        function optionsFor(key) {
            if (key === 'status') return ['requested', 'delivered'];
            const set = new Set();
            deliveredItems.concat(pendingItems).forEach(it => {
                const v = valueOf(key, it);
                if (v !== '') set.add(v);
            });
            return [...set].sort((a, b) => a.localeCompare(b, undefined, {
                numeric: true
            }));
        }

        function applyFilters(items) {
            return items.filter(it => Object.keys(hf).every(k => hf[k] === '' || valueOf(k, it) === hf[k]));
        }

        function hfRefreshUI() {
            const parts = [];
            document.querySelectorAll('.hf-btn').forEach(b => {
                const k = b.dataset.filter;
                b.classList.toggle('active', hf[k] !== '');
                if (hf[k] !== '') parts.push(HF_NAME[k] + ': ' + labelOf(k, hf[k]));
            });
            $('hfSummary').textContent = parts.length ? 'Filter: ' + parts.join(' · ') : '';
            $('resetFilter').style.display = parts.length ? '' : 'none';
        }

        function hfClose() {
            $('hfPanel').style.display = 'none';
            hfKey = null;
        }

        function hfRender() {
            const q = $('hfSearch').value.toLowerCase();
            const list = $('hfList');
            list.innerHTML = '';
            const add = (v, text) => {
                const d = document.createElement('div');
                d.className = 'hf-item' + (hf[hfKey] === v ? ' sel' : '');
                d.dataset.id = v;
                d.textContent = text;
                list.appendChild(d);
            };
            add('', '(Semua)');
            optionsFor(hfKey).forEach(v => {
                const label = labelOf(hfKey, v);
                if (q && label.toLowerCase().indexOf(q) === -1) return;
                add(v, label);
            });
        }

        document.addEventListener('click', e => {
            const btn = e.target.closest('.hf-btn');
            if (btn) {
                e.stopPropagation();
                const key = btn.dataset.filter;
                if (hfKey === key && $('hfPanel').style.display === 'block') {
                    hfClose();
                    return;
                }
                hfKey = key;
                $('hfSearch').value = '';
                hfRender();
                const r = btn.getBoundingClientRect();
                const p = $('hfPanel');
                p.style.left = Math.max(8, Math.min(r.left, window.innerWidth - 262)) + 'px';
                p.style.top = (r.bottom + 4) + 'px';
                p.style.display = 'block';
                $('hfSearch').focus();
                return;
            }
            const item = e.target.closest('.hf-item');
            if (item && hfKey) {
                hf[hfKey] = item.dataset.id;
                hfClose();
                lastSig = '';
                hfRefreshUI();
                render();
                return;
            }
            if (!e.target.closest('#hfPanel')) hfClose();
        });
        $('hfSearch').addEventListener('input', hfRender);
        document.addEventListener('keydown', e => {
            if (e.key === 'Escape') hfClose();
        });
        document.querySelector('.table-responsive').addEventListener('scroll', hfClose);
        window.addEventListener('resize', hfClose);

        $('resetFilter').addEventListener('click', () => {
            Object.keys(hf).forEach(k => hf[k] = '');
            lastSig = '';
            hfRefreshUI();
            render();
        });

        // ── RENDER ──
        function rowHtml(it, no) {
            const pending = it.status === 'requested';
            const isEngine = it.section === 'engine';
            const dur = pending ?
                `<span class="duration-badge" data-base="${it.dur_sec}" data-t0="${Date.now()}">${fmtDur(it.dur_sec)}</span>` :
                `<span class="duration-badge">${fmtDur(it.dur_sec)}</span>`;
            const timeCell = (t, by) => `<div class="time-main">${esc(fmtTime(t))}</div><div class="time-sub">${esc(by || '-')}</div>`;
            return `
            <tr class="req-row ${pending ? 'pending' : 'delivered'}">
                <td>${no}</td>
                <td class="plant-col">${esc(it.plant)}</td>
                <td class="machine-col">${esc(it.machine_name)}</td>
                <td class="nowrap">${isEngine ? esc(it.engine_type || '-') : '-'}</td>
                <td class="nowrap">${isEngine ? esc(it.engine_serial || '-') : '-'}</td>
                <td>${it.category_name ? `<span class="badge cat-badge">${esc(it.category_name)}</span>` : '-'}</td>
                <td class="text-limit">${esc(it.problem)}</td>
                <td><span class="badge ${pending ? 'text-bg-danger' : 'text-bg-success'}">${pending ? '⚠ MENUNGGU' : '✔ TERKIRIM'}</span></td>
                <td class="nowrap">${timeCell(it.requested_at, it.requested_by)}</td>
                <td class="nowrap">${pending ? '-' : timeCell(it.confirmed_at, it.confirmed_by)}</td>
                <td class="nowrap">${dur}</td>
            </tr>`;
        }

        function render() {
            // Request menunggu SELALU tampil di atas (semua tanggal, terlama dulu) dan tidak terkena filter,
            // supaya tidak ada alarm tanpa baris yang terlihat. Di bawahnya: request terkirim pada
            // periode terpilih (terbaru dulu), sesuai filter kolom.
            const delivered = applyFilters(deliveredItems);
            const items = pendingItems.concat(delivered);

            syncAlarm(pendingItems.length);

            $('cntPending').textContent = 'Menunggu: ' + pendingItems.length;
            $('cntDone').textContent = 'Terkirim: ' + delivered.length;
            $('cntTotal').textContent = 'Total: ' + items.length;

            // Total durasi = jumlah durasi request yang sudah terkirim (yang masih menunggu belum selesai)
            $('totalDur').textContent = fmtDur(delivered.reduce((a, i) => a + i.dur_sec, 0));

            // Render ulang hanya kalau isi berubah (stopwatch menunggu berjalan sendiri di browser)
            const sig = JSON.stringify(items.map(i => [i.id, i.status, i.status === 'delivered' ? i.dur_sec : 0, i.confirmed_at]));
            if (sig === lastSig) return;
            lastSig = sig;

            $('reqBody').innerHTML = items.map((it, i) => rowHtml(it, i + 1)).join('');
            $('empty').style.display = items.length ? 'none' : 'block';
        }

        function tickTimers() {
            const now = Date.now();
            document.querySelectorAll('.duration-badge[data-base]').forEach(el => {
                el.textContent = fmtDur(parseInt(el.dataset.base) + Math.floor((now - parseInt(el.dataset.t0)) / 1000));
            });
        }
        setInterval(tickTimers, 1000);

        // ── LOAD ──
        async function load() {
            try {
                const q = new URLSearchParams({
                    target: TARGET,
                    filterType,
                    filterValue
                });
                const r = await fetch('get_requests.php?' + q.toString(), {
                    cache: 'no-store'
                });
                const data = await r.json();
                if (data.status !== 'success') throw new Error(data.message || 'error');
                // Ganti hari: kalau masih mengikuti "hari ini", pindah ke tanggal baru dan muat ulang
                if (data.today && data.today !== todayStr) {
                    todayStr = data.today;
                    if (followToday && filterType === 'daily') {
                        filterValue = todayStr;
                        $('filterDate').value = todayStr;
                        lastSig = '';
                        return load();
                    }
                }
                deliveredItems = (data.items || []).filter(i => i.status === 'delivered');
                pendingItems = data.pending_items || [];
                render();
            } catch (e) {
                /* pakai tampilan terakhir kalau gagal; alarm tetap berjalan */
            }
        }

        // ── FILTER TANGGAL (Hari / Bulan / Tahun, saling menggantikan) ──
        // followToday = true selama yang dilihat adalah "hari ini": tanggal ikut berganti otomatis
        // saat hari berganti. Kalau memilih tanggal / bulan / tahun lain secara manual, tidak diganti.
        $('filterDate').addEventListener('change', function() {
            $('filterMonth').value = '';
            $('filterYear').value = '';
            if (!this.value) this.value = todayStr;
            filterType = 'daily';
            filterValue = this.value;
            followToday = (filterValue === todayStr);
            lastSig = '';
            load();
        });

        $('filterMonth').addEventListener('change', function() {
            $('filterYear').value = '';
            if (!this.value) { // dikosongkan -> kembali ke per hari (hari ini)
                $('filterDate').value = todayStr;
                filterType = 'daily';
                filterValue = todayStr;
                followToday = true;
            } else {
                $('filterDate').value = '';
                filterType = 'monthly';
                filterValue = this.value;
                followToday = false;
            }
            lastSig = '';
            load();
        });

        function onYearInput() {
            const y = this.value.trim();
            if (y === '') { // dikosongkan -> kembali ke per hari (hari ini)
                $('filterDate').value = todayStr;
                $('filterMonth').value = '';
                filterType = 'daily';
                filterValue = todayStr;
                followToday = true;
            } else if (/^\d{4}$/.test(y)) { // tunggu sampai 4 digit
                $('filterDate').value = '';
                $('filterMonth').value = '';
                filterType = 'yearly';
                filterValue = y;
                followToday = false;
            } else {
                return;
            }
            lastSig = '';
            load();
        }
        $('filterYear').addEventListener('change', onYearInput);
        $('filterYear').addEventListener('keyup', onYearInput);

        load();
        setInterval(load, 3000);
    </script>
</body>

</html>