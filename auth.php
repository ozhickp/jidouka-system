<?php
/**
 * auth.php — Hak akses berbasis role
 *
 * Role:
 *   superadmin : semua menu + monitor.php + User Control
 *   admin      : semua menu + monitor.php (tanpa User Control)
 *   user       : TIDAK bisa monitor.php; menu yang boleh dibuka dipilih
 *                superadmin per user (History Stop Time / History Rework /
 *                Production Dashboard — boleh 1, 2, atau semuanya)
 *
 * Cara pakai di SETIAP halaman (paling atas, SETELAH include config.php):
 *     include 'config.php';
 *     require_once 'auth.php';
 *     require_page_access();          // halaman biasa → redirect kalau tidak boleh
 *
 * Untuk endpoint AJAX:
 *     include 'config.php';
 *     require_once 'auth.php';
 *     require_page_access(true);      // balas JSON 401/403, bukan redirect
 *
 * Role & menu dibaca ulang dari database di setiap request (kalau $conn ada),
 * jadi perubahan dari User Control langsung berlaku tanpa login ulang.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/* ─────────────────────────────────────────────
   MENU YANG BISA DIPILIH SUPERADMIN UNTUK ROLE "user"
   key    = kode menu (disimpan di kolom allowed_menus di tabel user)
   label  = teks di sidebar & checkbox
   icon   = emoji sidebar
   pages  = file yang ikut diizinkan kalau menu ini dicentang
            (halaman utamanya + endpoint AJAX / export yang dipakai halaman itu)
   Halaman pertama di 'pages' = halaman yang dibuka dari sidebar.
   ───────────────────────────────────────────── */
const MENUS = [
    'history_maintenance' => [
        'label' => 'History Stop Time',
        'icon'  => '📋',
        'pages' => [
            'history_maintenance.php',
            'get_maintenance_data.php',   // AJAX tabel
            'export_daily.php',           // Export Daily Report
            'export_monthly.php',         // Export Monthly Report
        ],
    ],
    'history_rework' => [
        'label' => 'History Rework',
        'icon'  => '🔄',
        'pages' => [
            'history_rework.php',
        ],
    ],
    'maintenance_dashboard' => [
        'label' => 'Production Dashboard',
        'icon'  => '📊',
        'pages' => [
            'maintenance_dashboard.php',
        ],
    ],
];

/* Nama tabel akun login di database */
const USER_TABLE = 'user';

/* Halaman yang boleh dibuka SEMUA user yang sudah login */
const COMMON_PAGES = [
    'no_access.php',
    'logout_user.php',
];

/* Halaman khusus admin & superadmin (role "user" tidak pernah boleh) */
const ADMIN_PAGES = [
    'monitor.php',
    'form_rework.php',
    // endpoint AJAX yang dipakai monitor.php
    'dashboard_data.php',
    'plant_indicator.php',
    'get_machine_data.php',
    'get_line_mode.php',
    'set_line_mode.php',
    'check_rework_status.php',
    'get_conveyor_status.php',
    'set_conveyor.php',
];

/* Halaman khusus superadmin */
const SUPERADMIN_PAGES = [
    'user_control.php',
];

const ROLE_LABEL = [
    'superadmin' => 'Super Admin',
    'admin'      => 'Admin',
    'user'       => 'User',
];

/* ─────────────────────────────────────────────
   Ambil role & menu terbaru dari database
   ───────────────────────────────────────────── */
function refresh_user_from_db(): void
{
    static $done = false;
    if ($done || !isset($_SESSION['user']['id'])) return;
    $done = true;

    $conn = $GLOBALS['conn'] ?? null;
    if (!($conn instanceof mysqli)) return;   // tidak ada koneksi → pakai data session

    $id = (int)$_SESSION['user']['id'];
    $st = $conn->prepare("SELECT role, allowed_menus FROM `" . USER_TABLE . "` WHERE id = ?");
    if (!$st) return;
    $st->bind_param('i', $id);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();

    if (!$row) {
        // akun sudah dihapus superadmin → paksa logout
        $_SESSION = [];
        session_destroy();
        return;
    }
    $_SESSION['user']['role']          = $row['role'];
    $_SESSION['user']['allowed_menus'] = $row['allowed_menus'];
}

function current_role(): string
{
    refresh_user_from_db();
    $role = $_SESSION['user']['role'] ?? 'user';
    return array_key_exists($role, ROLE_LABEL) ? $role : 'user';
}

function is_superadmin(): bool
{
    return current_role() === 'superadmin';
}

function is_admin_or_above(): bool
{
    return in_array(current_role(), ['admin', 'superadmin'], true);
}

/** Ubah string "a,b,c" dari database menjadi array kode menu yang valid */
function parse_menus(?string $csv): array
{
    $list = array_filter(array_map('trim', explode(',', (string)$csv)));
    return array_values(array_intersect(array_keys(MENUS), $list));
}

/** Kode menu yang boleh dibuka user saat ini */
function user_menus(): array
{
    if (is_admin_or_above()) return array_keys(MENUS);   // admin & superadmin: semua
    return parse_menus($_SESSION['user']['allowed_menus'] ?? '');
}

function has_menu(string $menuKey): bool
{
    return in_array($menuKey, user_menus(), true);
}

/** Apakah user saat ini boleh membuka $page (nama file, mis. 'monitor.php') */
function can_access(string $page): bool
{
    $page = basename($page);
    $role = current_role();

    if (in_array($page, COMMON_PAGES, true)) return true;
    if ($role === 'superadmin') return true;
    if (in_array($page, SUPERADMIN_PAGES, true)) return false;
    if ($role === 'admin') return true;

    // role "user": hanya halaman dari menu yang dicentang superadmin
    foreach (user_menus() as $key) {
        if (in_array($page, MENUS[$key]['pages'], true)) return true;
    }
    return false;
}

/** Halaman pertama setelah login */
function home_page(): string
{
    if (is_admin_or_above()) return 'monitor.php';
    $menus = user_menus();
    return $menus ? MENUS[$menus[0]]['pages'][0] : 'no_access.php';
}

/**
 * Cek login + hak akses halaman yang sedang dibuka.
 * @param bool $isAjax true untuk endpoint AJAX (balas JSON, tidak redirect)
 */
function require_page_access(bool $isAjax = false): void
{
    refresh_user_from_db();
    $page = basename($_SERVER['SCRIPT_NAME']);

    if (!isset($_SESSION['user'])) {
        if ($isAjax) {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode(['status' => 'error', 'message' => 'Belum login']);
        } else {
            header('Location: index.php');
        }
        exit;
    }

    if (!can_access($page)) {
        if ($isAjax) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['status' => 'error', 'message' => 'Akses ditolak']);
        } else {
            header('Location: ' . home_page());
        }
        exit;
    }
}

/** Khusus halaman yang hanya untuk superadmin */
function require_superadmin(): void
{
    require_page_access();   // user_control.php ada di SUPERADMIN_PAGES
}

/**
 * Cetak link menu sidebar (History Stop Time, History Rework,
 * Production Dashboard, garis, User Control) sesuai hak akses.
 * Pakai di semua halaman: <?php render_sidebar_menu(); ?>
 */
function render_sidebar_menu(): void
{
    $current = basename($_SERVER['SCRIPT_NAME']);

    foreach (MENUS as $key => $m) {
        if (!has_menu($key)) continue;
        $href   = $m['pages'][0];
        $active = in_array($current, $m['pages'], true) ? ' class="active"' : '';
        echo "<a href=\"{$href}\"{$active}>{$m['icon']} <span class=\"text-label\">" . e($m['label']) . "</span></a>\n";
    }

    echo "<hr>\n";

    if (is_superadmin()) {
        $active = $current === 'user_control.php' ? ' class="active"' : '';
        echo "<a href=\"user_control.php\"{$active}>👥 <span class=\"text-label\">User Control</span></a>\n";
    }
}

/* ─────────────────────────────────────────────
   BAR USER (navigasi + info login + Logout)

   Navigasi:
     admin / superadmin → tombol "← Monitoring" (kembali ke monitor.php)
     user               → TIDAK ada Back; kalau punya >1 menu, muncul tab
                          untuk pindah antar menu yang dicentang superadmin
   Kanan: 👤 nama + badge role + tombol Logout (ke logout_user.php)

   Pemakaian:
     <?php render_user_bar(); ?>               bar gelap penuh, taruh setelah <body>
     <?php render_user_nav('light'); ?>        hanya tombol navigasi (untuk topbar sendiri)
     <?php render_user_account('light'); ?>    hanya nama + role + Logout
   Tema: 'dark' (latar gelap) atau 'light' (latar putih)
   ───────────────────────────────────────────── */
function user_bar_styles(): void
{
    static $printed = false;
    if ($printed) return;
    $printed = true;
    ?>
    <style>
        .ub-bar { display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap;
                  background:#212529; padding:8px 16px; width:100%; }
        .ub-group { display:inline-flex; align-items:center; gap:8px; flex-wrap:wrap;
                    font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif; font-size:13px; line-height:1.4; }
        .ub-group, .ub-group * { box-sizing:border-box; }
        .ub-btn { display:inline-flex; align-items:center; gap:6px; padding:5px 12px; border-radius:6px; border:1px solid;
                  text-decoration:none !important; font-size:12px; font-weight:600; white-space:nowrap; transition:background .15s, color .15s; }
        .ub-title { font-weight:700; font-size:15px; margin-right:6px; }
        .ub-user { display:inline-flex; align-items:center; gap:6px; font-weight:600; white-space:nowrap; }
        .ub-badge { color:#fff; font-size:10px; font-weight:700; padding:2px 8px; border-radius:10px; }
        .ub-logout { background:#dc3545; border-color:#dc3545; color:#fff !important; }
        .ub-logout:hover { background:#bb2d3b; border-color:#bb2d3b; }

        /* tema gelap */
        .ub-dark { color:#fff; }
        .ub-dark .ub-nav { color:#fff !important; border-color:#6c757d; }
        .ub-dark .ub-nav:hover { background:#343a40; }
        .ub-dark .ub-nav.ub-active { background:#495057; border-color:#495057; }

        /* tema terang */
        .ub-light { color:#1a202c; }
        .ub-light .ub-nav { color:#4a5568 !important; background:#f8fafc; border-color:#cbd5e0; }
        .ub-light .ub-nav:hover { background:#3b82f6; border-color:#3b82f6; color:#fff !important; }
        .ub-light .ub-nav.ub-active { background:#3b82f6; border-color:#3b82f6; color:#fff !important; }
    </style>
    <?php
}

function render_user_nav(string $theme = 'dark', bool $showTitle = true): void
{
    if (!isset($_SESSION['user'])) return;
    user_bar_styles();
    $current = basename($_SERVER['SCRIPT_NAME']);

    echo '<div class="ub-group ub-' . e($theme) . '">';
    if (is_admin_or_above()) {
        echo '<a href="monitor.php" class="ub-btn ub-nav">← 🖥 Monitoring</a>';
    } else {
        if ($showTitle) echo '<span class="ub-title">Machine Monitoring System</span>';
        $menus = user_menus();
        if (count($menus) > 1) {
            foreach ($menus as $k) {
                $m   = MENUS[$k];
                $act = in_array($current, $m['pages'], true) ? ' ub-active' : '';
                echo '<a href="' . e($m['pages'][0]) . '" class="ub-btn ub-nav' . $act . '">'
                   . $m['icon'] . ' ' . e($m['label']) . '</a>';
            }
        }
    }
    echo '</div>';
}

function render_user_account(string $theme = 'dark'): void
{
    if (!isset($_SESSION['user'])) return;
    user_bar_styles();
    $role    = current_role();
    $name    = e($_SESSION['user']['name'] ?? $_SESSION['user']['username'] ?? '');
    $badgeBg = ['superadmin' => '#dc3545', 'admin' => '#0d6efd', 'user' => '#6c757d'][$role];

    echo '<div class="ub-group ub-' . e($theme) . '">'
       . '<span class="ub-user">👤 ' . $name
       . ' <span class="ub-badge" style="background:' . $badgeBg . '">' . e(ROLE_LABEL[$role]) . '</span></span>'
       . '<a href="logout_user.php" class="ub-btn ub-logout" onclick="return confirm(\'Yakin ingin logout?\')">⎋ Logout</a>'
       . '</div>';
}

function render_user_bar(): void
{
    if (!isset($_SESSION['user'])) return;
    user_bar_styles();
    echo '<div class="ub-bar">';
    render_user_nav('dark');
    render_user_account('dark');
    echo '</div>';
}

if (!function_exists('e')) {
    function e($str): string
    {
        return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
    }
}