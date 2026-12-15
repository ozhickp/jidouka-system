<?php
include 'config.php';
require_once 'auth.php';   // sudah memanggil session_start()
require_page_access();     // cek login + hak akses menu

function formatDuration($minutes)
{
    $hours = floor($minutes / 60);
    $mins  = $minutes % 60;
    $result = '';
    if ($hours > 0) $result .= $hours . 'j ';
    $result .= $mins . 'm';
    return $result;
}

$plant_result = mysqli_query($conn, "SELECT DISTINCT plant FROM machine ORDER BY plant ASC");
$plants = [];
while ($p = mysqli_fetch_assoc($plant_result)) $plants[] = $p['plant'];

$selectedPlant = isset($_GET['plant']) ? $_GET['plant'] : 'all';
$wherePlant    = $selectedPlant !== 'all'
    ? "WHERE m.plant = '" . mysqli_real_escape_string($conn, $selectedPlant) . "'"
    : "";

// ── Filter bulan & tahun ──
$monthNames = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

$selectedMonth = isset($_GET['month']) ? (int)$_GET['month'] : 0;
$selectedYear  = isset($_GET['year'])  ? (int)$_GET['year']  : 0;
if ($selectedMonth < 1 || $selectedMonth > 12) $selectedMonth = 0;
if ($selectedMonth > 0 && $selectedYear === 0) $selectedYear = (int)date('Y'); // pilih bulan tanpa tahun -> tahun ini

// Daftar tahun yang tersedia dari data downtime
$years = [];
$yr = mysqli_query($conn, "SELECT DISTINCT YEAR(downtime_start) AS y FROM downtime_logs WHERE downtime_start IS NOT NULL ORDER BY y DESC");
while ($y = mysqli_fetch_assoc($yr)) $years[] = (int)$y['y'];
if ($selectedYear > 0 && !in_array($selectedYear, $years)) {
    $years[] = $selectedYear;
    rsort($years);
}

// Rentang tanggal [start, end) — nilai sudah int, aman dari injection
$dlRange = '';   // untuk downtime_logs
$mlRange = '';   // untuk maintenance_logs
$periodHours = 720; // default lama (30 hari) saat tidak ada filter periode
if ($selectedYear > 0) {
    $start = $selectedMonth > 0
        ? new DateTime(sprintf('%04d-%02d-01', $selectedYear, $selectedMonth))
        : new DateTime(sprintf('%04d-01-01', $selectedYear));
    $end = (clone $start)->modify($selectedMonth > 0 ? '+1 month' : '+1 year');
    $s = $start->format('Y-m-d');
    $e = $end->format('Y-m-d');
    $dlRange = "AND dl.downtime_start >= '$s' AND dl.downtime_start < '$e'";
    $mlRange = "AND ml.waktu_mulai >= '$s' AND ml.waktu_mulai < '$e'";
    $periodHours = (int)$start->diff($end)->days * 24; // jam operasional periode (untuk MTBF)
}
$whereHist = $wherePlant !== ''
    ? $wherePlant . " " . $dlRange
    : ($dlRange !== '' ? "WHERE 1=1 " . $dlRange : "");

// 1. Downtime per machine
$downtime = mysqli_query($conn, "
    SELECT m.machine_name as machine,
           SUM(TIMESTAMPDIFF(MINUTE, dl.downtime_start, dl.downtime_end)) as total_downtime,
           COUNT(dl.id) as breakdown
    FROM machine m
    LEFT JOIN maintenance_logs ml ON ml.machine_id = m.id
    LEFT JOIN downtime_logs dl ON dl.maintenance_logs_id = ml.id $dlRange
    $wherePlant
    GROUP BY m.machine_name
    ORDER BY total_downtime DESC
");
$dtRows = [];
while ($r = mysqli_fetch_assoc($downtime)) $dtRows[] = $r;

// 2. Top 5
$top = mysqli_query($conn, "
    SELECT m.machine_name as machine, COUNT(dl.id) as total
    FROM machine m
    LEFT JOIN maintenance_logs ml ON ml.machine_id = m.id
    LEFT JOIN downtime_logs dl ON dl.maintenance_logs_id = ml.id $dlRange
    $wherePlant
    GROUP BY m.machine_name
    HAVING total > 0
    ORDER BY total DESC
    LIMIT 5
");
$topRows = [];
while ($r = mysqli_fetch_assoc($top)) $topRows[] = $r;

// 3. MTTR/MTBF/Availability
$mttr = mysqli_query($conn, "
    SELECT m.machine_name as machine,
           SUM(TIMESTAMPDIFF(MINUTE, ml.waktu_mulai, ml.waktu_selesai)) as total_repair,
           COUNT(ml.id) as repair_count
    FROM machine m
    LEFT JOIN maintenance_logs ml ON ml.machine_id = m.id $mlRange
    $wherePlant
    GROUP BY m.machine_name
");
$mttrRows = [];
while ($r = mysqli_fetch_assoc($mttr)) {
    $mv = $r['repair_count'] > 0 ? $r['total_repair'] / $r['repair_count'] : 0;
    $mb = $r['repair_count'] > 0 ? ($periodHours / $r['repair_count']) : $periodHours;
    $av = round(($mb / ($mb + ($mv / 60))) * 100, 2);
    $mttrRows[] = [
        'machine'      => $r['machine'],
        'mttr'         => round($mv, 2),
        'mtbf'         => round($mb, 2),
        'availability' => $av,
    ];
}

// 4. History
$history = mysqli_query($conn, "
    SELECT m.machine_name as machine,
           dl.downtime_start,
           dl.downtime_end,
           TIMESTAMPDIFF(MINUTE, dl.downtime_start, dl.downtime_end) as duration
    FROM downtime_logs dl
    LEFT JOIN maintenance_logs ml ON ml.id = dl.maintenance_logs_id
    LEFT JOIN machine m ON m.id = ml.machine_id
    $whereHist
    ORDER BY dl.downtime_start DESC
    LIMIT 8
");
$histRows = [];
while ($r = mysqli_fetch_assoc($history)) $histRows[] = $r;

// 5. Detail penyebab breakdown untuk Top 5 (dipakai popup saat pie chart diklik).
//    Filter bulan/tahun/plant sama dengan card lain, jadi jumlahnya selalu cocok.
$t5Detail = [];
if ($topRows) {
    $t5Names = implode(',', array_map(fn($r) => "'" . mysqli_real_escape_string($conn, $r['machine']) . "'", $topRows));
    $t5Plant = $selectedPlant !== 'all' ? "AND m.plant = '" . mysqli_real_escape_string($conn, $selectedPlant) . "'" : "";
    try {
        $dq = mysqli_query($conn, "
            SELECT m.machine_name AS machine,
                   dl.downtime_start,
                   TIMESTAMPDIFF(MINUTE, dl.downtime_start, dl.downtime_end) AS duration,
                   ml.kerusakan_machine, ml.perbaikan_machine,
                   ml.kerusakan_engine,  ml.perbaikan_engine,
                   pcm.name AS cat_machine, pce.name AS cat_engine
            FROM downtime_logs dl
            JOIN maintenance_logs ml ON ml.id = dl.maintenance_logs_id
            JOIN machine m ON m.id = ml.machine_id
            LEFT JOIN problem_category pcm ON pcm.id = ml.category_machine_id
            LEFT JOIN problem_category pce ON pce.id = ml.category_engine_id
            WHERE m.machine_name IN ($t5Names) $t5Plant $dlRange
            ORDER BY dl.downtime_start DESC
            LIMIT 1000
        ");
        while ($dq && ($d = mysqli_fetch_assoc($dq))) {
            $t5Detail[$d['machine']][] = [
                'start' => date('d/m/Y H:i', strtotime($d['downtime_start'])),
                'dur'   => $d['duration'] === null ? null : (int)$d['duration'],
                'cats'  => array_values(array_unique(array_filter([$d['cat_machine'], $d['cat_engine']]))),
                'pm'    => trim((string)$d['kerusakan_machine']),
                'am'    => trim((string)$d['perbaikan_machine']),
                'pe'    => trim((string)$d['kerusakan_engine']),
                'ae'    => trim((string)$d['perbaikan_engine']),
            ];
        }
    } catch (Throwable $ex) {
        // struktur tabel berbeda: popup tampil tanpa rincian, dashboard tetap jalan
    }
}
// Warna kategori problem: sama dengan form_maintenance.php (dicocokkan lewat nama).
// Kategori baru yang belum terdaftar dapat warna dari palet cadangan.
$kategoriWarna = [
    'picking yard' => '#0d6efd', 'ms1' => '#6f42c1', 'ms2' => '#d63384',
    'painting shop' => '#e8590c', 'assembly problem' => '#198754', 'koperasi' => '#0c8f7a',
    'ppic' => '#0b7285', 'purchase part/delivery part from vendor' => '#795548',
    'stop by management' => '#dc3545', 'quality' => '#a67c00', 'maintenance' => '#495057',
];
$kategoriCadangan = ['#6610f2', '#fd7e14', '#20c997', '#6c757d', '#e83e8c'];
$catColors = [];
try {
    $cq = mysqli_query($conn, "SELECT name FROM problem_category ORDER BY sort_order, id");
    $ci = 0;
    while ($cq && ($c = mysqli_fetch_assoc($cq))) {
        $catColors[$c['name']] = $kategoriWarna[strtolower(trim($c['name']))] ?? $kategoriCadangan[$ci % count($kategoriCadangan)];
        $ci++;
    }
} catch (Throwable $ex) {
}
$periodLabel = $selectedYear > 0
    ? ($selectedMonth > 0 ? $monthNames[$selectedMonth] . ' ' . $selectedYear : 'Tahun ' . $selectedYear)
    : 'Semua periode';
if ($selectedPlant !== 'all') $periodLabel .= ' · ' . ucwords($selectedPlant);

// Summary stats
$totalMachines   = count($dtRows);
$totalBreakdown  = array_sum(array_column($dtRows, 'breakdown'));
$totalDowntime   = array_sum(array_map(fn($r) => (int)($r['total_downtime'] ?? 0), $dtRows));
$avgAvailability = count($mttrRows) > 0 ? round(array_sum(array_column($mttrRows, 'availability')) / count($mttrRows), 1) : 0;

// JSON
$jDtMach  = json_encode(array_column($dtRows, 'machine'));
$jDtMin   = json_encode(array_map(fn($r) => (int)($r['total_downtime'] ?? 0), $dtRows));
$jDtBd    = json_encode(array_map(fn($r) => (int)$r['breakdown'], $dtRows));
$jT5Mach  = json_encode(array_column($topRows, 'machine'));
$jT5Tot   = json_encode(array_column($topRows, 'total'));
$jAvMach  = json_encode(array_column($mttrRows, 'machine'));
$jAvVal   = json_encode(array_column($mttrRows, 'availability'));
$jMttrVal = json_encode(array_column($mttrRows, 'mttr'));
$jMtbfVal = json_encode(array_column($mttrRows, 'mtbf'));
$jHiLabel = json_encode(array_map(fn($r) => ($r['machine'] ?? '-'), $histRows));
$jHiDur   = json_encode(array_column($histRows, 'duration'));
$jHiStart = json_encode(array_map(fn($r) => date('d/m H:i', strtotime($r['downtime_start'])), $histRows));
$jsFlags  = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;
$jT5Detail = json_encode($t5Detail ?: new stdClass(), $jsFlags);
$jPeriod   = json_encode($periodLabel, $jsFlags);
$jCatColors = json_encode($catColors ?: new stdClass(), $jsFlags);
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Maintenance Dashboard</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.2/dist/chart.umd.min.js"></script>
    <style>
        *,
        *::before,
        *::after {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        html,
        body {
            height: 100%;
            background: #f0f2f5;
            color: #1a202c;
            font-family: -apple-system, 'Segoe UI', Arial, sans-serif;
            font-size: 12px;
            overflow: hidden;
            /* NO SCROLL */
        }

        /* ── Topbar ── */
        .topbar {
            background: #ffffff;
            border-bottom: 1px solid #e2e8f0;
            height: 46px;
            padding: 0 18px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            box-shadow: 0 1px 3px rgba(0, 0, 0, .06);
        }

        .brand {
            font-size: 14px;
            font-weight: 800;
            color: #1a202c;
            letter-spacing: .01em;
        }

        .brand em {
            color: #3b82f6;
            font-style: normal;
        }

        .topbar-left,
        .topbar-right {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .topbar-left {
            gap: 14px;
        }

        .topbar-sep {
            width: 1px;
            height: 22px;
            background: #e2e8f0;
            margin: 0 4px;
        }

        .plant-sel {
            background: #f8fafc;
            border: 1px solid #cbd5e0;
            color: #1a202c;
            border-radius: 6px;
            padding: 4px 10px;
            font-size: 12px;
            cursor: pointer;
            outline: none;
            font-weight: 600;
        }

        .plant-sel:focus {
            border-color: #3b82f6;
        }

        .btn-back {
            background: #f8fafc;
            border: 1px solid #cbd5e0;
            color: #4a5568;
            border-radius: 6px;
            padding: 4px 12px;
            font-size: 12px;
            text-decoration: none;
            font-weight: 600;
            transition: .15s;
        }

        .btn-back:hover {
            background: #3b82f6;
            color: #fff;
            border-color: #3b82f6;
        }

        /* ── Main grid: fills remaining viewport ── */
        .main {
            height: calc(100vh - 46px);
            padding: 10px 14px;
            display: grid;
            grid-template-columns: 200px 1fr 1fr 1fr;
            grid-template-rows: 1fr 1fr 1fr;
            gap: 10px;
        }

        /* ── Cards ── */
        .card {
            background: #ffffff;
            border-radius: 10px;
            border: 1px solid #e2e8f0;
            padding: 12px 14px;
            display: flex;
            flex-direction: column;
            box-shadow: 0 1px 4px rgba(0, 0, 0, .05);
            overflow: hidden;
        }

        .card-label {
            font-size: 10px;
            font-weight: 700;
            letter-spacing: .08em;
            text-transform: uppercase;
            color: #718096;
            margin-bottom: 8px;
            flex-shrink: 0;
        }

        .ch {
            flex: 1;
            position: relative;
            min-height: 0;
            overflow: hidden;
        }

        /* ── KPI column (left) ── */
        .kpi-col {
            grid-column: 1;
            grid-row: 1 / 4;
            display: flex;
            flex-direction: column;
            gap: 10px;
        }

        .kpi-card {
            flex: 1;
            background: #ffffff;
            border-radius: 10px;
            border: 1px solid #e2e8f0;
            padding: 14px;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            box-shadow: 0 1px 4px rgba(0, 0, 0, .05);
        }

        .kpi-icon {
            width: 32px;
            height: 32px;
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 16px;
            margin-bottom: 10px;
        }

        .kpi-val {
            font-size: 26px;
            font-weight: 800;
            line-height: 1;
            color: #1a202c;
        }

        .kpi-unit {
            font-size: 11px;
            font-weight: 600;
            color: #718096;
            margin-top: 2px;
        }

        .kpi-title {
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: .07em;
            color: #a0aec0;
        }

        /* ── Availability progress items ── */
        .av-list {
            display: flex;
            flex-direction: column;
            gap: 6px;
            flex: 1;
            min-height: 0;
            overflow-y: auto;
            overflow-x: hidden;
            padding-right: 4px;
        }

        .av-row {
            display: flex;
            align-items: center;
            gap: 6px;
            min-width: 0;
            flex-shrink: 0;
        }

        .av-name {
            font-size: 10px;
            color: #2d3748;
            font-weight: 600;
            flex: 0 0 42%;
            line-height: 1.25;
            white-space: normal;
            word-break: break-word;
        }

        .av-bg {
            flex: 1;
            height: 7px;
            background: #edf2f7;
            border-radius: 4px;
            overflow: hidden;
        }

        .av-fill {
            height: 100%;
            border-radius: 4px;
            transition: width .6s ease;
        }

        .av-pct {
            font-size: 10px;
            font-weight: 800;
            width: 46px;
            text-align: right;
            white-space: nowrap;
            flex-shrink: 0;
        }

        /* ── History list items ── */
        .hist-list {
            display: flex;
            flex-direction: column;
            gap: 5px;
            flex: 1;
            min-height: 0;
            overflow-y: auto;
            overflow-x: hidden;
            padding-right: 4px;
        }

        .av-list::-webkit-scrollbar,
        .hist-list::-webkit-scrollbar {
            width: 6px;
        }

        .av-list::-webkit-scrollbar-thumb,
        .hist-list::-webkit-scrollbar-thumb {
            background: #cbd5e0;
            border-radius: 3px;
        }

        .hist-item {
            flex-shrink: 0;
            display: flex;
            align-items: center;
            gap: 8px;
            background: #f8fafc;
            border-radius: 6px;
            padding: 6px 8px;
        }

        .hist-dot {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            flex-shrink: 0;
        }

        .hist-mach {
            font-size: 11px;
            font-weight: 700;
            color: #2d3748;
            flex: 1;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .hist-time {
            font-size: 10px;
            color: #718096;
            flex-shrink: 0;
        }

        .hist-dur {
            font-size: 10px;
            font-weight: 800;
            padding: 2px 7px;
            border-radius: 10px;
            flex-shrink: 0;
        }

        /* ── Top 5 donut + legend (nama process tampil penuh) ── */
        .donut-wrap {
            flex: 1;
            min-height: 0;
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .donut-wrap .ch {
            flex: 0 0 46%;
            height: 100%;
        }

        .donut-legend {
            flex: 1;
            min-width: 0;
            max-height: 100%;
            overflow-y: auto;
            display: flex;
            flex-direction: column;
            gap: 7px;
            padding-right: 4px;
        }

        .dl-item {
            display: flex;
            align-items: flex-start;
            gap: 6px;
            flex-shrink: 0;
        }

        .dl-sw {
            width: 10px;
            height: 10px;
            border-radius: 2px;
            margin-top: 2px;
            flex-shrink: 0;
        }

        .dl-name {
            font-size: 10px;
            font-weight: 600;
            color: #2d3748;
            line-height: 1.3;
            white-space: normal;
            word-break: break-word;
        }

        .dl-name small {
            display: block;
            font-size: 9px;
            font-weight: 600;
            color: #718096;
        }

        /* Tooltip donat: elemen HTML di luar card agar tidak terpotong */
        #chartTip {
            position: fixed;
            top: 0;
            left: 0;
            z-index: 9999;
            pointer-events: none;
            opacity: 0;
            transition: opacity .1s;
            background: #1a202c;
            color: #e2e8f0;
            border: 1px solid #4a5568;
            border-radius: 6px;
            padding: 8px 10px;
            font-size: 11px;
            line-height: 1.35;
            max-width: 260px;
            white-space: normal;
        }

        #chartTip .ct-title {
            font-weight: 700;
            color: #fff;
            margin-bottom: 4px;
        }

        #chartTip .ct-sw {
            display: inline-block;
            width: 9px;
            height: 9px;
            border-radius: 2px;
            margin-right: 6px;
        }

        /* ── Header card + tombol sortir ── */
        .card-head {
            display: flex;
            flex-wrap: wrap;
            /* judul panjang turun baris, tombol tidak pernah terpotong */
            align-items: center;
            justify-content: space-between;
            gap: 4px 8px;
            margin-bottom: 8px;
            flex-shrink: 0;
        }

        .card-head .card-label {
            flex: 1 1 170px;
            min-width: 0;
            margin-bottom: 0;
            white-space: normal;
            overflow: visible;
            text-overflow: clip;
            line-height: 1.3;
        }

        .card-label .hint {
            font-weight: 600;
            letter-spacing: 0;
            text-transform: none;
            color: #a0aec0;
        }

        .seg {
            display: inline-flex;
            flex-shrink: 0;
            border: 1px solid #cbd5e0;
            border-radius: 6px;
            overflow: hidden;
        }

        .seg button {
            border: 0;
            background: #f8fafc;
            color: #4a5568;
            font: inherit;
            font-size: 10px;
            font-weight: 700;
            padding: 3px 9px;
            cursor: pointer;
            white-space: nowrap;
        }

        .seg button+button {
            border-left: 1px solid #cbd5e0;
        }

        .seg button:hover {
            background: #edf2f7;
        }

        .seg button.on {
            background: #3b82f6;
            color: #fff;
        }

        /* ── Daftar batang: nama utuh | batang + angka di ujungnya ── */
        .bl-list {
            flex: 1;
            min-height: 0;
            overflow-y: auto;
            overflow-x: hidden;
            display: flex;
            flex-direction: column;
            gap: 1px;
            padding-right: 4px;
        }

        .bl-list::-webkit-scrollbar {
            width: 6px;
        }

        .bl-list::-webkit-scrollbar-thumb {
            background: #cbd5e0;
            border-radius: 3px;
        }

        /* baris membagi tinggi card secara rata, jadi 13 process selalu muat tanpa scroll */
        .bl-row {
            /* tinggi minimal 15px: kalau process banyak (Semua Plant / Semua Bulan)
               baris tidak saling menumpuk, daftar tinggal di-scroll */
            flex: 1 0 15px;
            max-height: 26px;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .bl-name {
            flex: 0 0 46%;
            font-size: 11px;
            font-weight: 600;
            color: #2d3748;
            line-height: 1.1;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .bl-bar {
            flex: 1;
            min-width: 0;
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .bl-fill {
            height: 10px;
            border-radius: 3px;
            flex-shrink: 0;
            transition: width .4s ease;
        }

        .bl-val {
            line-height: 1;
            font-size: 11px;
            font-weight: 800;
            white-space: nowrap;
        }

        /* layar lebih kecil: nama & angka sedikit lebih kecil supaya tetap muat satu layar */
        @media (max-width: 1700px) {
            .bl-name {
                flex-basis: 52%;
                font-size: 10px;
            }

            .bl-val {
                font-size: 10px;
            }

            .bl-fill {
                height: 8px;
            }
        }

        .bl-empty {
            color: #a0aec0;
            text-align: center;
            padding: 20px 0;
        }

        /* ── Pie Top 5: bisa diklik ── */
        .dl-item[data-idx] {
            cursor: pointer;
            border-radius: 4px;
            padding: 2px 4px;
            margin: -2px -4px;
        }

        .dl-item[data-idx]:hover {
            background: #f0f5ff;
        }

        /* ── Popup penyebab breakdown ── */
        .dm-overlay {
            display: none;
            position: fixed;
            inset: 0;
            z-index: 10000;
            background: rgba(15, 23, 42, .55);
            align-items: center;
            justify-content: center;
            padding: 16px;
        }

        .dm-overlay.show {
            display: flex;
        }

        .dm-box {
            width: min(980px, 100%);
            max-height: 88vh;
            display: flex;
            flex-direction: column;
            background: #fff;
            border-radius: 12px;
            box-shadow: 0 20px 50px rgba(0, 0, 0, .35);
            overflow: hidden;
        }

        .dm-head {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 14px 18px;
            border-bottom: 1px solid #e2e8f0;
        }

        .dm-sw {
            width: 14px;
            height: 14px;
            border-radius: 4px;
            flex-shrink: 0;
        }

        .dm-title {
            font-size: 15px;
            font-weight: 800;
        }

        .dm-sub {
            font-size: 12px;
            color: #718096;
            margin-top: 2px;
        }

        .dm-x {
            margin-left: auto;
            border: 0;
            background: #f1f5f9;
            width: 30px;
            height: 30px;
            border-radius: 8px;
            font-size: 20px;
            line-height: 1;
            cursor: pointer;
            color: #4a5568;
        }

        .dm-x:hover {
            background: #e2e8f0;
        }

        .dm-body {
            overflow: auto;
            padding: 14px 18px 18px;
        }

        .dm-cats {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            margin-bottom: 12px;
        }

        .dm-filter-label {
            font-size: 11px;
            font-weight: 700;
            color: #718096;
            margin-bottom: 6px;
        }

        .dm-chip {
            font: inherit;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: #fff;
            border: 1.5px solid var(--c, #cbd5e0);
            border-radius: 14px;
            padding: 3px 11px;
            font-size: 12px;
            color: #2d3748;
            cursor: pointer;
            transition: background .12s, color .12s;
        }

        .dm-chip:hover {
            background: #f8fafc;
        }

        .dm-chip.on {
            background: var(--c, #3b82f6);
            color: #fff;
        }

        .dm-chip b {
            font-weight: 800;
        }

        .dm-chip.all {
            --c: #475569;
        }

        .dm-chip .dot {
            width: 9px;
            height: 9px;
            border-radius: 50%;
            background: var(--c);
        }

        .dm-chip.on .dot {
            background: #fff;
        }

        .dm-cat {
            display: inline-block;
            color: #fff;
            font-size: 11px;
            font-weight: 600;
            line-height: 1.3;
            border-radius: 5px;
            padding: 2px 8px;
            margin: 0 4px 3px 0;
            white-space: normal;
        }

        .dm-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 12px;
        }

        .dm-table th {
            position: sticky;
            top: -14px;
            background: #f8fafc;
            text-align: left;
            font-size: 10px;
            letter-spacing: .06em;
            text-transform: uppercase;
            color: #718096;
            padding: 8px 10px;
            border-bottom: 1px solid #e2e8f0;
        }

        .dm-table td {
            padding: 8px 10px;
            border-bottom: 1px solid #edf2f7;
            vertical-align: top;
            white-space: pre-line;
            line-height: 1.4;
        }

        .dm-table td.nw {
            white-space: nowrap;
        }

        .dm-tag {
            display: inline-block;
            font-size: 9px;
            font-weight: 800;
            text-transform: uppercase;
            background: #e0ecff;
            color: #2b6cb0;
            border-radius: 4px;
            padding: 1px 5px;
            margin-right: 4px;
        }

        .dm-tag.e {
            background: #ffe8d6;
            color: #c05621;
        }

        .dm-none,
        .dm-msg {
            color: #a0aec0;
        }

        .dm-msg {
            text-align: center;
            padding: 24px 0;
        }

        /* span helpers */
        .span2c {
            grid-column: span 2;
        }

        .span3c {
            grid-column: span 3;
        }
    </style>
</head>

<body>

    <!-- Topbar -->
    <div class="topbar">
        <div class="topbar-left">
            <?php render_user_nav('light', false); /* ← Monitoring (admin) / tab menu (user) */ ?>
            <div class="brand">Maintenance <em>Performance</em> Dashboard</div>
        </div>
        <div class="topbar-right">
            <form method="get" style="margin:0; display:flex; gap:8px">
                <select name="month" class="plant-sel" onchange="this.form.submit()">
                    <option value="0" <?= $selectedMonth === 0 ? 'selected' : '' ?>>Semua Bulan</option>
                    <?php foreach ($monthNames as $num => $name): ?>
                        <option value="<?= $num ?>" <?= $selectedMonth === $num ? 'selected' : '' ?>><?= $name ?></option>
                    <?php endforeach; ?>
                </select>
                <select name="year" class="plant-sel" onchange="this.form.submit()">
                    <option value="0" <?= $selectedYear === 0 ? 'selected' : '' ?>>Semua Tahun</option>
                    <?php foreach ($years as $yv): ?>
                        <option value="<?= $yv ?>" <?= $selectedYear === $yv ? 'selected' : '' ?>><?= $yv ?></option>
                    <?php endforeach; ?>
                </select>
                <select name="plant" class="plant-sel" onchange="this.form.submit()">
                    <option value="all" <?= $selectedPlant == 'all' ? 'selected' : '' ?>>All Plants</option>
                    <?php foreach ($plants as $p): ?>
                        <option value="<?= htmlspecialchars($p) ?>" <?= $selectedPlant == $p ? 'selected' : '' ?>><?= htmlspecialchars($p) ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
            <span class="topbar-sep"></span>
            <?php render_user_account('light'); /* nama + role + Logout */ ?>
        </div>
    </div>

    <!-- Main dashboard grid -->
    <div class="main">

        <!-- ── KPI COLUMN (col 1, rows 1-3) ── -->
        <div class="kpi-col">

            <div class="kpi-card">
                <div>
                    <div class="kpi-icon" style="background:#ebf5ff">🏭</div>
                    <div class="kpi-val" style="color:#3b82f6"><?= $totalMachines ?></div>
                    <div class="kpi-unit">Total Process</div>
                </div>
                <div class="kpi-title">Terdaftar</div>
            </div>

            <div class="kpi-card">
                <div>
                    <div class="kpi-icon" style="background:#fff5f5">⚡</div>
                    <div class="kpi-val" style="color:#e53e3e"><?= $totalBreakdown ?></div>
                    <div class="kpi-unit">Total Breakdown</div>
                </div>
                <div class="kpi-title">Kejadian</div>
            </div>

            <div class="kpi-card">
                <div>
                    <div class="kpi-icon" style="background:#fffbeb">⏱</div>
                    <div class="kpi-val" style="color:#d97706; font-size:20px"><?= formatDuration($totalDowntime) ?></div>
                    <div class="kpi-unit">Total Downtime</div>
                </div>
                <div class="kpi-title">Akumulasi</div>
            </div>

            <div class="kpi-card">
                <div>
                    <div class="kpi-icon" style="background:#f0fff4">✅</div>
                    <div class="kpi-val" style="color:<?= $avgAvailability >= 98 ? '#38a169' : ($avgAvailability >= 95 ? '#d97706' : '#e53e3e') ?>"><?= $avgAvailability ?>%</div>
                    <div class="kpi-unit">Avg Availability</div>
                </div>
                <div class="kpi-title">Semua Process</div>
            </div>

        </div>

        <!-- ── ROW 1 ── -->

        <!-- Downtime bar (col 2, row 1) -->
        <div class="card">
            <div class="card-head">
                <div class="card-label">Total Downtime per Process (menit)</div>
                <div class="seg" data-list="dt"><button type="button" data-mode="proc">Proses</button><button type="button" data-mode="val">Terbanyak</button></div>
            </div>
            <div class="bl-list" id="blDt"></div>
        </div>

        <!-- Breakdown count bar (col 3, row 1) -->
        <div class="card">
            <div class="card-head">
                <div class="card-label">Jumlah Breakdown per Process</div>
                <div class="seg" data-list="bd"><button type="button" data-mode="proc">Proses</button><button type="button" data-mode="val">Terbanyak</button></div>
            </div>
            <div class="bl-list" id="blBd"></div>
        </div>

        <!-- Top 5 doughnut (col 4, row 1) -->
        <div class="card">
            <div class="card-label">Top 5 — Frekuensi Breakdown 
                <!-- <span class="hint">· klik untuk lihat penyebab</span> -->
            </div>
            <div class="donut-wrap">
                <div class="ch"><canvas id="cTop5"></canvas></div>
                <div class="donut-legend" id="t5Legend"></div>
            </div>
        </div>

        <!-- ── ROW 2 ── -->

        <!-- MTTR bar (col 2, row 2) -->
        <div class="card">
            <div class="card-head">
                <div class="card-label">MTTR — Mean Time to Repair (menit)</div>
                <div class="seg" data-list="mttr"><button type="button" data-mode="proc">Proses</button><button type="button" data-mode="val">Terlama</button></div>
            </div>
            <div class="bl-list" id="blMttr"></div>
        </div>

        <!-- MTBF bar (col 3, row 2) -->
        <div class="card">
            <div class="card-head">
                <div class="card-label">MTBF — Mean Time Between Failures (jam)</div>
                <div class="seg" data-list="mtbf"><button type="button" data-mode="proc">Proses</button><button type="button" data-mode="val">Terbesar</button></div>
            </div>
            <div class="bl-list" id="blMtbf"></div>
        </div>

        <!-- Availability progress list (col 4, row 2) -->
        <div class="card">
            <div class="card-head">
                <div class="card-label">Availability per Process (%)</div>
                <div class="seg" data-list="av"><button type="button" data-mode="proc">Proses</button><button type="button" data-mode="val">Tertinggi</button></div>
            </div>
            <div class="bl-list" id="blAv"></div>
        </div>

        <!-- ── ROW 3 ── -->

        <!-- History bar chart (col 2-3, row 3) -->
        <div class="card span2c">
            <div class="card-label">Durasi Downtime Terbaru (menit)</div>
            <div class="ch"><canvas id="cHist"></canvas></div>
        </div>

        <!-- History list (col 4, row 3) -->
        <div class="card">
            <div class="card-label">Riwayat Downtime Terbaru</div>
            <div class="hist-list" id="histList"></div>
        </div>

    </div>

    <!-- Popup: penyebab breakdown dari potongan pie Top 5 -->
    <div class="dm-overlay" id="t5Modal">
        <div class="dm-box" role="dialog" aria-modal="true" aria-labelledby="t5Title">
            <div class="dm-head">
                <span class="dm-sw" id="t5Sw"></span>
                <div>
                    <div class="dm-title" id="t5Title"></div>
                    <div class="dm-sub" id="t5Sub"></div>
                </div>
                <button type="button" class="dm-x" id="t5Close" aria-label="Tutup">×</button>
            </div>
            <div class="dm-body">
                <div class="dm-filter-label">Filter kategori</div>
                <div class="dm-cats" id="t5Cats"></div>
                <table class="dm-table">
                    <thead>
                        <tr>
                            <th>Waktu</th>
                            <th>Durasi</th>
                            <th>Kategori</th>
                            <th>Penyebab / Problem</th>
                            <th>Tindakan Perbaikan</th>
                        </tr>
                    </thead>
                    <tbody id="t5Rows"></tbody>
                </table>
                <div class="dm-msg" id="t5Empty" style="display:none">Rincian penyebab tidak tersedia untuk periode ini.</div>
            </div>
        </div>
    </div>

    <script>
        Chart.defaults.color = '#4a5568';
        Chart.defaults.borderColor = '#e2e8f0';
        Chart.defaults.font.family = "-apple-system,'Segoe UI',Arial,sans-serif";
        Chart.defaults.font.size = 10;

        const dtMach = <?= $jDtMach ?>;
        const dtMin = <?= $jDtMin ?>;
        const dtBd = <?= $jDtBd ?>;
        const t5Mach = <?= $jT5Mach ?>;
        const t5Tot = <?= $jT5Tot ?>;
        const avMach = <?= $jAvMach ?>;
        const avVal = <?= $jAvVal ?>;
        const mttrVal = <?= $jMttrVal ?>;
        const mtbfVal = <?= $jMtbfVal ?>;
        const hiLabel = <?= $jHiLabel ?>;
        const hiDur = <?= $jHiDur ?>;
        const hiStart = <?= $jHiStart ?>;
        const t5Detail = <?= $jT5Detail ?>;
        const periodLabel = <?= $jPeriod ?>;
        const catColors = <?= $jCatColors ?>;

        const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#39;'
        } [c]));

        const pie5 = ['#3b82f6', '#ef4444', '#f59e0b', '#10b981', '#8b5cf6'];
        const avColors = avVal.map(v => v >= 98 ? '#38a169' : v >= 95 ? '#d97706' : '#e53e3e');
        const hiColors = hiDur.slice().reverse().map(v => v > 30 ? '#ef4444' : v > 15 ? '#f59e0b' : '#10b981');

        const tt = (extra = {}) => ({
            backgroundColor: '#1a202c',
            titleColor: '#ffffff',
            bodyColor: '#e2e8f0',
            borderColor: '#4a5568',
            borderWidth: 1,
            padding: 8,
            ...extra
        });

        // =========================
        // DAFTAR BATANG (HTML) untuk Downtime, Breakdown, MTTR, MTBF, Availability
        //  - urutan default: Process 1 → Process N (angka di nama process)
        //  - tombol kedua mengurutkan dari nilai terbesar
        //  - angka ditulis tepat di ujung batang, nama process tampil utuh
        // =========================
        const procNum = n => {
            const m = /(\d+)/.exec(n);
            return m ? parseInt(m[1], 10) : 1e6;
        };
        const byProc = (a, b) => procNum(a.name) - procNum(b.name) ||
            a.name.localeCompare(b.name, 'id', {
                numeric: true
            });

        const procMap = {};
        dtMach.forEach((m, i) => {
            procMap[m] = {
                name: m,
                down: Number(dtMin[i]) || 0,
                bd: Number(dtBd[i]) || 0,
                mttr: 0,
                mtbf: 0,
                av: 0
            };
        });
        avMach.forEach((m, i) => {
            const p = procMap[m] || (procMap[m] = {
                name: m,
                down: 0,
                bd: 0
            });
            p.mttr = Number(mttrVal[i]) || 0;
            p.mtbf = Number(mtbfVal[i]) || 0;
            p.av = Number(avVal[i]) || 0;
        });
        const procs = Object.values(procMap).sort(byProc);

        const avColor = v => v >= 98 ? '#38a169' : v >= 95 ? '#d97706' : '#e53e3e';
        const LISTS = {
            dt: {
                el: 'blDt',
                key: 'down',
                color: () => '#3b82f6',
                fmt: v => v.toLocaleString('id-ID')
            },
            bd: {
                el: 'blBd',
                key: 'bd',
                color: () => '#ef4444',
                fmt: v => v + 'x'
            },
            mttr: {
                el: 'blMttr',
                key: 'mttr',
                color: () => '#f59e0b',
                fmt: v => v
            },
            mtbf: {
                el: 'blMtbf',
                key: 'mtbf',
                color: () => '#8b5cf6',
                fmt: v => v
            },
            av: {
                el: 'blAv',
                key: 'av',
                color: avColor,
                fmt: v => v + '%',
                scale: v => Math.max(0, v - 80) / 20 // skala 80–100% (sama seperti sebelumnya)
            }
        };

        // Pilihan sortir diingat per card (hanya kenyamanan; aman kalau storage diblokir)
        const sortMode = {};
        Object.keys(LISTS).forEach(id => {
            let v = 'proc';
            try {
                v = localStorage.getItem('dashSort_' + id) === 'val' ? 'val' : 'proc';
            } catch (e) {}
            sortMode[id] = v;
        });

        function renderList(id) {
            const cfg = LISTS[id];
            const box = document.getElementById(cfg.el);
            if (!procs.length) {
                box.innerHTML = '<div class="bl-empty">Belum ada data</div>';
                return;
            }
            const rows = procs.slice();
            if (sortMode[id] === 'val') rows.sort((a, b) => b[cfg.key] - a[cfg.key] || byProc(a, b));
            const max = Math.max(0, ...rows.map(r => r[cfg.key]));
            const scale = cfg.scale || (v => max > 0 ? v / max : 0);
            box.innerHTML = rows.map(r => {
                const v = r[cfg.key];
                const w = Math.max(0, Math.min(1, scale(v))) * 70; // maks 70% lebar, sisanya untuk angka
                const col = cfg.color(v);
                return `<div class="bl-row" title="${esc(r.name)}: ${esc(cfg.fmt(v))}">
                    <div class="bl-name">${esc(r.name)}</div>
                    <div class="bl-bar">
                        <div class="bl-fill" style="width:${w.toFixed(1)}%;background:${col}"></div>
                        <span class="bl-val" style="color:${col}">${esc(cfg.fmt(v))}</span>
                    </div>
                </div>`;
            }).join('');
        }

        document.querySelectorAll('.seg').forEach(seg => {
            const id = seg.dataset.list;
            const sync = () => seg.querySelectorAll('button').forEach(b =>
                b.classList.toggle('on', b.dataset.mode === sortMode[id]));
            seg.addEventListener('click', e => {
                const b = e.target.closest('button');
                if (!b) return;
                sortMode[id] = b.dataset.mode;
                try {
                    localStorage.setItem('dashSort_' + id, b.dataset.mode);
                } catch (err) {}
                sync();
                renderList(id);
            });
            sync();
            renderList(id);
        });

        // Plugin: persentase horizontal (tegak) di tengah tiap potongan cincin donat
        const donutPct = {
            id: 'donutPct',
            afterDatasetsDraw(chart) {
                const {
                    ctx
                } = chart;
                const data = chart.data.datasets[0].data.map(Number);
                const total = data.reduce((a, b) => a + b, 0);
                if (!total) return;
                chart.getDatasetMeta(0).data.forEach((arc, i) => {
                    if (!data[i]) return;
                    const pos = arc.getCenterPoint();
                    const arcLen = (arc.endAngle - arc.startAngle) * (arc.innerRadius + arc.outerRadius) / 2;
                    if (arcLen < 14) return; // potongan terlalu sempit, lihat tooltip
                    const txt = Math.round(data[i] / total * 100) + '%';
                    const thick = arc.outerRadius - arc.innerRadius;
                    const font = sz => `700 ${sz}px -apple-system,"Segoe UI",Arial,sans-serif`;
                    ctx.save();
                    // ukuran font menyesuaikan ketebalan cincin agar tulisan selalu di dalam grafik
                    let size = 11;
                    ctx.font = font(size);
                    const w = ctx.measureText(txt).width;
                    if (w > thick * 0.8) size = Math.floor(size * thick * 0.8 / w);
                    if (size < 7) {
                        ctx.restore();
                        return;
                    }
                    ctx.font = font(size);
                    ctx.textAlign = 'center';
                    ctx.textBaseline = 'middle';
                    ctx.lineJoin = 'round';
                    ctx.lineWidth = 2.5;
                    ctx.strokeStyle = 'rgba(0,0,0,.35)';
                    ctx.fillStyle = '#ffffff';
                    ctx.strokeText(txt, pos.x, pos.y);
                    ctx.fillText(txt, pos.x, pos.y);
                    ctx.restore();
                });
            }
        };

        // Tooltip donat (HTML, menempel di body supaya tidak terpotong card/canvas)
        function donutTooltip(context) {
            const {
                chart,
                tooltip
            } = context;
            let el = document.getElementById('chartTip');
            if (!el) {
                el = document.createElement('div');
                el.id = 'chartTip';
                document.body.appendChild(el);
            }
            if (tooltip.opacity === 0 || !tooltip.dataPoints || !tooltip.dataPoints.length) {
                el.style.opacity = 0;
                return;
            }
            const dp = tooltip.dataPoints[0];
            const tot = dp.dataset.data.reduce((a, b) => a + Number(b), 0);
            const pct = tot ? (dp.raw / tot * 100).toFixed(1) : 0;
            el.innerHTML = `<div class="ct-title">${dp.label}</div>
                <div><span class="ct-sw" style="background:${pie5[dp.dataIndex]}"></span>${dp.raw}x breakdown (${pct}%)</div>
                <div style="margin-top:4px;color:#a0aec0;font-size:10px">Klik untuk lihat penyebab</div>`;
            const rect = chart.canvas.getBoundingClientRect();
            const x = rect.left + tooltip.caretX;
            const y = rect.top + tooltip.caretY;
            const w = el.offsetWidth,
                h = el.offsetHeight;
            let left = x + 14;
            if (left + w > window.innerWidth - 8) left = x - w - 14;
            left = Math.max(8, left);
            let top = y - h / 2;
            top = Math.max(8, Math.min(top, window.innerHeight - h - 8));
            el.style.left = left + 'px';
            el.style.top = top + 'px';
            el.style.opacity = 1;
        }

        // 3. Top 5 doughnut
        new Chart('cTop5', {
            type: 'doughnut',
            plugins: [donutPct],
            data: {
                labels: t5Mach,
                datasets: [{
                    data: t5Tot,
                    backgroundColor: pie5,
                    borderColor: '#ffffff',
                    borderWidth: 3,
                    hoverOffset: 6
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '40%',
                onClick: (evt, els) => {
                    if (els.length) openT5(els[0].index);
                },
                onHover: (evt, els) => {
                    evt.native.target.style.cursor = els.length ? 'pointer' : 'default';
                },
                plugins: {
                    legend: {
                        display: false
                    },
                    tooltip: {
                        enabled: false,
                        external: donutTooltip
                    }
                }
            }
        });

        // Legend HTML Top 5 (nama process penuh, wrap, scrollable bila panjang)
        const t5Legend = document.getElementById('t5Legend');
        const t5Sum = t5Tot.reduce((a, b) => a + Number(b), 0);
        t5Mach.forEach((m, i) => {
            const pct = t5Sum ? (t5Tot[i] / t5Sum * 100).toFixed(1) : 0;
            t5Legend.innerHTML += `
    <div class="dl-item" data-idx="${i}" title="Klik untuk lihat penyebab">
      <div class="dl-sw" style="background:${pie5[i]}"></div>
      <div class="dl-name">${m}<small>${t5Tot[i]}x · ${pct}%</small></div>
    </div>`;
        });

        // 7. History bar
        new Chart('cHist', {
            type: 'bar',
            data: {
                labels: hiLabel.slice().reverse(),
                datasets: [{
                    data: hiDur.slice().reverse(),
                    backgroundColor: hiColors,
                    borderRadius: 5,
                    borderSkipped: false
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        display: false
                    },
                    tooltip: {
                        ...tt(),
                        callbacks: {
                            title: items => items[0].label + ' — ' + hiStart.slice().reverse()[items[0].dataIndex],
                            label: c => ` ${c.raw} menit`
                        }
                    }
                },
                scales: {
                    x: {
                        grid: {
                            display: false
                        },
                        ticks: {
                            color: '#2d3748',
                            font: {
                                size: 10,
                                weight: '600'
                            },
                            maxRotation: 25
                        }
                    },
                    y: {
                        grid: {
                            color: '#f0f2f5'
                        },
                        ticks: {
                            color: '#718096'
                        }
                    }
                }
            }
        });

        // =========================
        // POPUP: penyebab breakdown dari potongan pie Top 5
        // =========================
        const t5Modal = document.getElementById('t5Modal');
        const fmtDur = min => {
            min = Number(min) || 0;
            const h = Math.floor(min / 60),
                m = min % 60;
            return h > 0 ? h + 'j ' + m + 'm' : m + 'm';
        };
        const textPair = (m, e) => {
            const out = [];
            if (m) out.push(`<div><span class="dm-tag">Machine</span>${esc(m)}</div>`);
            if (e) out.push(`<div><span class="dm-tag e">Engine</span>${esc(e)}</div>`);
            return out.join('') || '<span class="dm-none">—</span>';
        };

        const FALLBACK = ['#6610f2', '#fd7e14', '#20c997', '#6c757d', '#e83e8c'];
        const catColor = n => {
            if (catColors[n]) return catColors[n];
            let h = 0;
            for (const ch of String(n)) h = (h * 31 + ch.charCodeAt(0)) >>> 0;
            return n === 'Tanpa kategori' ? '#94a3b8' : FALLBACK[h % FALLBACK.length];
        };
        let t5Cur = null,
            t5Sel = new Set();

        function renderT5() {
            const {
                rows,
                idx
            } = t5Cur;
            const catsOf = r => r.cats.length ? r.cats : ['Tanpa kategori'];

            // chip kategori: jumlah selalu dihitung dari semua data mesin ini
            const cnt = {};
            rows.forEach(r => catsOf(r).forEach(c => cnt[c] = (cnt[c] || 0) + 1));
            const names = Object.keys(cnt).sort((a, b) => cnt[b] - cnt[a] || a.localeCompare(b));
            document.getElementById('t5Cats').innerHTML =
                `<button type="button" class="dm-chip all${t5Sel.size ? '' : ' on'}" data-cat=""><b>${rows.length}x</b> Semua</button>` +
                names.map(n => `<button type="button" class="dm-chip${t5Sel.has(n) ? ' on' : ''}" style="--c:${esc(catColor(n))}" data-cat="${esc(n)}"><span class="dot"></span><b>${cnt[n]}x</b> ${esc(n)}</button>`).join('');

            const shown = t5Sel.size ? rows.filter(r => catsOf(r).some(c => t5Sel.has(c))) : rows;
            const totalMin = shown.reduce((a, r) => a + (Number(r.dur) || 0), 0);
            document.getElementById('t5Sub').textContent = t5Sel.size ?
                `Menampilkan ${shown.length} dari ${t5Tot[idx]}x breakdown · downtime ${fmtDur(totalMin)} · ${periodLabel}` :
                `${t5Tot[idx]}x breakdown · total downtime ${fmtDur(totalMin)} · ${periodLabel}`;

            document.getElementById('t5Rows').innerHTML = shown.map(r => `<tr>
                <td class="nw">${esc(r.start)}</td>
                <td class="nw">${r.dur === null ? 'berlangsung' : esc(fmtDur(r.dur))}</td>
                <td>${catsOf(r).map(c => `<span class="dm-cat" style="background:${esc(catColor(c))}">${esc(c)}</span>`).join('')}</td>
                <td>${textPair(r.pm, r.pe)}</td>
                <td>${textPair(r.am, r.ae)}</td>
            </tr>`).join('');
            document.getElementById('t5Empty').style.display = shown.length ? 'none' : 'block';
        }

        function openT5(i) {
            const name = t5Mach[i];
            t5Cur = {
                rows: (t5Detail && t5Detail[name]) || [],
                idx: i
            };
            t5Sel = new Set();
            document.getElementById('t5Sw').style.background = pie5[i];
            document.getElementById('t5Title').textContent = name;
            renderT5();
            t5Modal.classList.add('show');
            document.getElementById('t5Close').focus();
        }
        document.getElementById('t5Cats').addEventListener('click', e => {
            const b = e.target.closest('.dm-chip');
            if (!b || !t5Cur) return;
            const c = b.dataset.cat;
            if (!c) t5Sel.clear();
            else if (t5Sel.has(c)) t5Sel.delete(c);
            else t5Sel.add(c);
            renderT5();
        });

        function closeT5() {
            t5Modal.classList.remove('show');
        }
        document.getElementById('t5Close').addEventListener('click', closeT5);
        t5Modal.addEventListener('click', e => {
            if (e.target === t5Modal) closeT5();
        });
        document.addEventListener('keydown', e => {
            if (e.key === 'Escape') closeT5();
        });
        document.getElementById('t5Legend').addEventListener('click', e => {
            const it = e.target.closest('.dl-item[data-idx]');
            if (it) openT5(parseInt(it.dataset.idx, 10));
        });

        // 8. History list (HTML)
        const histList = document.getElementById('histList');
        hiLabel.forEach((m, i) => {
            const dur = hiDur[i];
            const col = dur > 30 ? '#e53e3e' : dur > 15 ? '#d97706' : '#38a169';
            const bg = dur > 30 ? '#fff5f5' : dur > 15 ? '#fffbeb' : '#f0fff4';
            histList.innerHTML += `
    <div class="hist-item">
      <div class="hist-dot" style="background:${col}"></div>
      <div class="hist-mach">${m}</div>
      <div class="hist-time">${hiStart[i]}</div>
      <div class="hist-dur" style="background:${bg};color:${col}">${dur}m</div>
    </div>`;
        });
    </script>
</body>

</html>