<?php
// Feed JSON untuk monitoring_request_view.php (halaman monitoring tujuan: Picking Yard / Maintenance).
// Read-only & tanpa login, sama seperti halaman monitoring lain yang dipasang di layar.
//
// GET:
//   target       picking_yard | maintenance                (wajib)
//   filterType   daily | monthly | yearly                  (default daily)
//   filterValue  YYYY-MM-DD | YYYY-MM | YYYY               (default hari ini / bulan ini / tahun ini)
//
// Balasan:
//   today         : tanggal server (YYYY-MM-DD)
//   pending_total : jumlah request berstatus "requested" untuk target ini (semua tanggal) -> dasar alarm
//   pending_items : daftar request yang masih menunggu (semua tanggal), terlama di atas
//   items         : request pada periode terpilih, urut terbaru di atas
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function out($arr)
{
    echo json_encode($arr, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

try {
    include 'config.php';
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

    $target = $_GET['target'] ?? '';
    if (!in_array($target, ['picking_yard', 'maintenance'], true)) {
        out(['status' => 'error', 'message' => 'Target tidak valid']);
    }

    $type  = $_GET['filterType'] ?? 'daily';
    if (!in_array($type, ['daily', 'monthly', 'yearly'], true)) $type = 'daily';
    $value = trim($_GET['filterValue'] ?? '');

    if ($type === 'daily') {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) $value = date('Y-m-d');
        $start = $value;
        $unit  = 'DAY';
    } elseif ($type === 'monthly') {
        if (!preg_match('/^\d{4}-\d{2}$/', $value)) $value = date('Y-m');
        $start = $value . '-01';
        $unit  = 'MONTH';
    } else {
        if (!preg_match('/^\d{4}$/', $value)) $value = date('Y');
        $start = $value . '-01-01';
        $unit  = 'YEAR';
    }

    // Total request menunggu (semua tanggal) -> alarm
    $stmt = $conn->prepare("SELECT COUNT(*) AS c FROM machine_request WHERE target = ? AND status = 'requested'");
    $stmt->bind_param('s', $target);
    $stmt->execute();
    $pending_total = (int)$stmt->get_result()->fetch_assoc()['c'];
    $stmt->close();

    $select = "
        SELECT r.id, r.section, r.engine_type, r.engine_serial, r.problem, r.status,
               r.requested_by, r.confirmed_by, r.requested_at, r.confirmed_at,
               m.machine_name, m.plant,
               pc.name AS category_name,
               TIMESTAMPDIFF(SECOND, r.requested_at, IFNULL(r.confirmed_at, NOW())) AS dur_sec
        FROM machine_request r
        JOIN machine m ON m.id = r.machine_id
        LEFT JOIN problem_category pc ON pc.id = r.category_id
    ";

    $fix = function (array $rows) {
        foreach ($rows as &$it) {
            $it['id']      = (int)$it['id'];
            $it['dur_sec'] = max(0, (int)$it['dur_sec']);
        }
        return $rows;
    };

    // Request pada periode terpilih (terbaru di atas)
    $stmt = $conn->prepare($select . "
        WHERE r.target = ?
          AND r.requested_at >= ?
          AND r.requested_at < DATE_ADD(?, INTERVAL 1 $unit)
        ORDER BY r.requested_at DESC, r.id DESC
    ");
    $stmt->bind_param('sss', $target, $start, $start);
    $stmt->execute();
    $items = $fix($stmt->get_result()->fetch_all(MYSQLI_ASSOC));
    $stmt->close();

    // Semua request yang masih menunggu, dari tanggal berapa pun (terlama di atas)
    $stmt = $conn->prepare($select . "
        WHERE r.target = ? AND r.status = 'requested'
        ORDER BY r.requested_at ASC, r.id ASC
    ");
    $stmt->bind_param('s', $target);
    $stmt->execute();
    $pending_items = $fix($stmt->get_result()->fetch_all(MYSQLI_ASSOC));
    $stmt->close();

    out([
        'status'        => 'success',
        'pending_total' => $pending_total,
        'today'         => date('Y-m-d'), // tanggal server, untuk pergantian hari otomatis di halaman monitoring
        'filterType'    => $type,
        'filterValue'   => $value,
        'pending_items' => $pending_items,
        'items'         => $items,
    ]);
} catch (Throwable $e) {
    out(['status' => 'error', 'message' => 'Error server: ' . $e->getMessage()]);
}