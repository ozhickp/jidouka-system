<?php
// Dipanggil dari form_maintenance.php (user login) lewat fetch POST.
//   action=request  -> buat request baru (engine / machine) ke halaman tujuan sesuai kategori
//   action=confirm  -> konfirmasi barang sudah diterima (alarm di tujuan mati, status jadi "terkirim")
// Selalu membalas JSON; semua error ditangkap dan alasannya dikirim ke form.
header('Content-Type: application/json; charset=utf-8');

function out($arr, $code = 200)
{
    http_response_code($code);
    echo json_encode($arr);
    exit;
}

const TARGET_LABEL = [
    'picking_yard' => 'Picking Yard',
    'maintenance'  => 'Maintenance',
];

try {
    session_start();
    include 'config.php';

    // Error database dilempar sebagai exception (ditangkap di bawah)
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

    if (!isset($_SESSION['user'])) {
        out(['status' => 'error', 'message' => 'Belum login, silakan login ulang'], 401);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        out(['status' => 'error', 'message' => 'Method tidak diizinkan'], 405);
    }

    $action     = $_POST['action'] ?? '';
    $machine_id = (int)($_POST['machine_id'] ?? 0);
    $section    = $_POST['section'] ?? '';
    $user       = $_SESSION['user']['name'] ?? 'Unknown';
    if (!is_string($user)) $user = 'Unknown';

    if (!in_array($action, ['request', 'confirm'], true) || $machine_id <= 0 || !in_array($section, ['engine', 'machine'], true)) {
        out(['status' => 'error', 'message' => 'Data tidak lengkap']);
    }

    // Sesi maintenance yang sedang berjalan untuk mesin ini
    $stmt = $conn->prepare("SELECT id FROM maintenance_logs WHERE machine_id = ? AND waktu_selesai IS NULL ORDER BY id DESC LIMIT 1");
    $stmt->bind_param('i', $machine_id);
    $stmt->execute();
    $log = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$log) {
        out(['status' => 'error', 'message' => 'Maintenance untuk mesin ini tidak sedang berjalan']);
    }
    $log_id = (int)$log['id'];

    /* =========================
       REQUEST
    =========================*/
    if ($action === 'request') {

        $category_id   = (int)($_POST['category_id'] ?? 0);
        $problem       = trim($_POST['problem'] ?? '');
        $engine_type   = trim($_POST['engine_type'] ?? '');
        $engine_serial = trim($_POST['engine_serial'] ?? '');

        if ($category_id <= 0 || $problem === '') {
            out(['status' => 'error', 'message' => 'Kategori dan problem wajib diisi']);
        }
        if (strlen($problem) > 2000) {
            out(['status' => 'error', 'message' => 'Problem terlalu panjang (maks. 2000 karakter)']);
        }

        // Kategori harus valid & punya tujuan request
        $stmt = $conn->prepare("SELECT id, request_target FROM problem_category WHERE id = ? AND is_active = 1 LIMIT 1");
        $stmt->bind_param('i', $category_id);
        $stmt->execute();
        $cat = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$cat) {
            out(['status' => 'error', 'message' => 'Kategori tidak valid']);
        }
        $target = (string)($cat['request_target'] ?? '');
        if (!array_key_exists($target, TARGET_LABEL)) {
            out(['status' => 'error', 'message' => 'Kategori ini tidak memiliki tujuan request']);
        }

        if ($section === 'engine') {
            if ($engine_type === '' || $engine_serial === '') {
                out(['status' => 'error', 'message' => 'Tipe mesin dan serial number wajib diisi']);
            }
            if (strlen($engine_serial) > 100) {
                out(['status' => 'error', 'message' => 'Serial number terlalu panjang']);
            }
            // Tipe mesin harus ada di master engine (sama seperti validasi submit)
            $stmt = $conn->prepare("SELECT engine_name FROM engine WHERE engine_name = ? LIMIT 1");
            $stmt->bind_param('s', $engine_type);
            $stmt->execute();
            $eng = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$eng) {
                out(['status' => 'error', 'message' => 'Tipe mesin tidak ditemukan. Pilih dari daftar pencarian.']);
            }
            $engine_type = $eng['engine_name'];
        } else {
            // Machine/Tools tidak punya tipe mesin & serial number
            $engine_type   = null;
            $engine_serial = null;
        }

        // Sudah pernah direquest di sesi ini? (1 request per bagian)
        $stmt = $conn->prepare("SELECT id FROM machine_request WHERE maintenance_log_id = ? AND section = ? LIMIT 1");
        $stmt->bind_param('is', $log_id, $section);
        $stmt->execute();
        $dup = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($dup) {
            out(['status' => 'error', 'message' => 'Bagian ini sudah direquest. Muat ulang halaman.']);
        }

        try {
            $stmt = $conn->prepare("INSERT INTO machine_request
                (maintenance_log_id, machine_id, section, target, category_id, engine_type, engine_serial, problem, requested_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->bind_param('iississss', $log_id, $machine_id, $section, $target, $category_id, $engine_type, $engine_serial, $problem, $user);
            $stmt->execute();
            $new_id = $conn->insert_id;
            $stmt->close();
        } catch (mysqli_sql_exception $e) {
            if ((int)$e->getCode() === 1062) { // klik ganda / balapan
                out(['status' => 'error', 'message' => 'Bagian ini sudah direquest. Muat ulang halaman.']);
            }
            throw $e;
        }

        out([
            'status'  => 'success',
            'request' => [
                'id'           => (int)$new_id,
                'status'       => 'requested',
                'target'       => $target,
                'target_label' => TARGET_LABEL[$target],
            ],
        ]);
    }

    /* =========================
       KONFIRMASI
    =========================*/
    $stmt = $conn->prepare("UPDATE machine_request
                            SET status = 'delivered', confirmed_by = ?, confirmed_at = NOW()
                            WHERE maintenance_log_id = ? AND section = ? AND status = 'requested'");
    $stmt->bind_param('sis', $user, $log_id, $section);
    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();

    if ($affected < 1) {
        out(['status' => 'error', 'message' => 'Tidak ada request aktif untuk dikonfirmasi. Muat ulang halaman.']);
    }

    // Jam konfirmasi (dari waktu server) untuk ditampilkan di form
    $stmt = $conn->prepare("SELECT DATE_FORMAT(confirmed_at, '%H:%i') AS hm FROM machine_request WHERE maintenance_log_id = ? AND section = ? LIMIT 1");
    $stmt->bind_param('is', $log_id, $section);
    $stmt->execute();
    $hm = $stmt->get_result()->fetch_assoc()['hm'] ?? '';
    $stmt->close();

    out(['status' => 'success', 'request' => ['status' => 'delivered', 'confirmed_hm' => $hm]]);
} catch (Throwable $e) {
    out(['status' => 'error', 'message' => 'Error server: ' . $e->getMessage()], 200);
}