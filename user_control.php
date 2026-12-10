<?php
include 'config.php';        // asumsi: menyediakan $conn (mysqli)
require_once 'auth.php';
require_superadmin();

/* ─────────────────────────────────────────────
   Samakan dengan cara login Anda menyimpan password.
   - Kalau login pakai password_verify()  → biarkan seperti ini
   - Kalau login pakai md5()              → ganti jadi: return md5($plain);
   ───────────────────────────────────────────── */
function hash_password(string $plain): string
{
    return password_hash($plain, PASSWORD_DEFAULT);
}

/** Ambil menu yang dicentang dari form → string "a,b" (kosong untuk admin/superadmin) */
function menus_from_post(string $role): string
{
    if ($role !== 'user') return '';
    $picked = array_intersect(array_keys(MENUS), (array)($_POST['menus'] ?? []));
    if (!$picked) {
        throw new Exception('Role User wajib diberi minimal 1 menu.');
    }
    return implode(',', $picked);
}

$myId    = (int)($_SESSION['user']['id'] ?? 0);
$roles   = array_keys(ROLE_LABEL);
$message = '';
$msgType = 'success';

/* ── PROSES AKSI ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $id     = (int)($_POST['id'] ?? 0);

    try {
        if ($action === 'add') {
            $username = trim($_POST['username'] ?? '');
            $name     = trim($_POST['name'] ?? '');
            $password = $_POST['password'] ?? '';
            $role     = $_POST['role'] ?? 'user';

            if ($username === '' || $name === '' || $password === '' || !in_array($role, $roles, true)) {
                throw new Exception('Semua field wajib diisi.');
            }
            $menus = menus_from_post($role);

            $cek = $conn->prepare("SELECT id FROM `" . USER_TABLE . "` WHERE username = ?");
            $cek->bind_param('s', $username);
            $cek->execute();
            if ($cek->get_result()->num_rows > 0) {
                throw new Exception("Username '$username' sudah dipakai.");
            }

            $hash = hash_password($password);
            $st = $conn->prepare("INSERT INTO `" . USER_TABLE . "` (username, name, password, role, allowed_menus) VALUES (?, ?, ?, ?, ?)");
            $st->bind_param('sssss', $username, $name, $hash, $role, $menus);
            $st->execute();
            $message = "User '$username' berhasil ditambahkan.";
        }

        elseif ($action === 'update') {
            $name = trim($_POST['name'] ?? '');
            $role = $_POST['role'] ?? 'user';

            if ($name === '' || !in_array($role, $roles, true)) {
                throw new Exception('Data tidak valid.');
            }
            if ($id === $myId && $role !== 'superadmin') {
                throw new Exception('Anda tidak bisa menurunkan role akun Anda sendiri.');
            }
            $menus = menus_from_post($role);

            $st = $conn->prepare("UPDATE `" . USER_TABLE . "` SET name = ?, role = ?, allowed_menus = ? WHERE id = ?");
            $st->bind_param('sssi', $name, $role, $menus, $id);
            $st->execute();

            if ($id === $myId) {
                $_SESSION['user']['name'] = $name;
            }
            $message = 'Data user berhasil diperbarui.';
        }

        elseif ($action === 'reset_password') {
            $password = $_POST['password'] ?? '';
            if (strlen($password) < 4) {
                throw new Exception('Password minimal 4 karakter.');
            }
            $hash = hash_password($password);
            $st = $conn->prepare("UPDATE `" . USER_TABLE . "` SET password = ? WHERE id = ?");
            $st->bind_param('si', $hash, $id);
            $st->execute();
            $message = 'Password berhasil direset.';
        }

        elseif ($action === 'delete') {
            if ($id === $myId) {
                throw new Exception('Anda tidak bisa menghapus akun Anda sendiri.');
            }
            $st = $conn->prepare("DELETE FROM `" . USER_TABLE . "` WHERE id = ?");
            $st->bind_param('i', $id);
            $st->execute();
            $message = 'User berhasil dihapus.';
        }
    } catch (Exception $ex) {
        $message = $ex->getMessage();
        $msgType = 'danger';
    }
}

/* ── DATA USER ── */
$users = $conn->query("SELECT id, name, role, allowed_menus FROM `" . USER_TABLE . "`
                       ORDER BY FIELD(role,'superadmin','admin','user'), name")
              ->fetch_all(MYSQLI_ASSOC);

$roleBadge = ['superadmin' => 'danger', 'admin' => 'primary', 'user' => 'secondary'];
$roleDesc  = [
    'superadmin' => 'Monitoring + semua menu + User Control',
    'admin'      => 'Monitoring + semua menu',
    'user'       => 'Hanya menu yang dicentang (tanpa Monitoring)',
];

/** Checkbox menu untuk modal tambah/edit */
function render_menu_checkboxes(string $prefix): void
{
    foreach (MENUS as $key => $m) {
        $id = $prefix . '_' . $key;
        echo '<div class="form-check">'
           . '<input class="form-check-input menu-check" type="checkbox" name="menus[]" value="' . e($key) . '" id="' . $id . '">'
           . '<label class="form-check-label" for="' . $id . '">' . $m['icon'] . ' ' . e($m['label']) . '</label>'
           . '</div>';
    }
}
?>
<!DOCTYPE html>
<html>

<head>
    <title>User Control</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        body { background: #f4f6f9; }
        .wrapper { display: flex; }
        .sidebar { width: 250px; min-height: 100vh; background: #2f3542; color: white; transition: 0.3s; }
        .sidebar.collapsed { width: 70px; }
        .sidebar.collapsed .text-label { display: none; }
        .sidebar a { color: #ddd; text-decoration: none; display: flex; align-items: center; gap: 6px; padding: 10px; border-radius: 6px; }
        .sidebar a:hover, .sidebar a.active { background: #57606f; color: white; }
        .content-area { flex: 1; padding: 20px; }
        .menu-box { background: #f8f9fa; border: 1px solid #dee2e6; border-radius: 6px; padding: 10px 12px; }
    </style>
</head>

<body>

    <?php if ($message): ?>
        <!-- Pop-up notifikasi: melayang di pojok kanan atas, tidak menggeser layout -->
        <div class="toast-container position-fixed top-0 end-0 p-3" style="z-index: 1100; margin-top: 60px;">
            <div id="notifToast" class="toast align-items-center text-bg-<?= $msgType ?> border-0 shadow" role="alert" aria-live="assertive" aria-atomic="true">
                <div class="d-flex">
                    <div class="toast-body">
                        <i class="fas <?= $msgType === 'success' ? 'fa-check-circle' : 'fa-exclamation-circle' ?> me-1"></i>
                        <?= e($message) ?>
                    </div>
                    <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <nav class="navbar navbar-dark bg-dark">
        <div class="container-fluid">
            <button class="btn btn-outline-light" onclick="toggleSidebar()">☰</button>
            <span class="navbar-brand">Machine Monitoring System</span>
            <div class="d-flex align-items-center">
                <span class="text-white me-3">
                    <?= e($_SESSION['user']['name']) ?>
                    <span class="badge bg-danger ms-1"><?= e(ROLE_LABEL[current_role()]) ?></span>
                </span>
                <a href="logout_user.php" class="btn btn-danger btn-sm">Logout</a>
            </div>
        </div>
    </nav>

    <div class="wrapper">

        <div id="sidebar" class="sidebar p-3">
            <a href="monitor.php">🖥 <span class="text-label">Monitoring</span></a>
            <hr>
            <?php render_sidebar_menu(); ?>
        </div>

        <div class="content-area">

            <div class="d-flex justify-content-between align-items-center mb-3">
                <h3 class="mb-0">User Control</h3>
                <button class="btn btn-success" onclick="openAdd()">
                    <i class="fas fa-user-plus"></i> Tambah User
                </button>
            </div>


            <!-- Keterangan role -->
            <div class="row g-2 mb-3">
                <?php foreach ($roleDesc as $r => $d): ?>
                    <div class="col-md-4">
                        <div class="card card-body py-2">
                            <div>
                                <span class="badge bg-<?= $roleBadge[$r] ?>"><?= ROLE_LABEL[$r] ?></span>
                                <small class="text-muted ms-1"><?= $d ?></small>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="card">
                <div class="card-body p-0">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-dark">
                            <tr>
                                <th style="width:50px">#</th>
                                <th>Username</th>
                                <th>Nama</th>
                                <th>Role</th>
                                <th>Akses Menu</th>
                                <th class="text-end" style="width:240px">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($users as $i => $u):
                                $isMe  = ((int)$u['id'] === $myId);
                                $menus = parse_menus($u['allowed_menus']);
                                $u['menus'] = $menus;   // untuk modal edit
                            ?>
                                <tr>
                                    <td><?= $i + 1 ?></td>
                                    <td>
                                        <?= e($u['name']) ?>
                                        <?php if ($isMe): ?><span class="badge bg-info ms-1">Anda</span><?php endif; ?>
                                    </td>
                                    <td><?= e($u['name']) ?></td>
                                    <td><span class="badge bg-<?= $roleBadge[$u['role']] ?? 'secondary' ?>"><?= e(ROLE_LABEL[$u['role']] ?? $u['role']) ?></span></td>
                                    <td>
                                        <?php if ($u['role'] !== 'user'): ?>
                                            <small class="text-muted">Semua menu + Monitoring</small>
                                        <?php elseif (!$menus): ?>
                                            <span class="badge bg-warning text-dark">Belum ada menu</span>
                                        <?php else: foreach ($menus as $k): ?>
                                            <span class="badge bg-light text-dark border"><?= MENUS[$k]['icon'] ?> <?= e(MENUS[$k]['label']) ?></span>
                                        <?php endforeach; endif; ?>
                                    </td>
                                    <td class="text-end">
                                        <button class="btn btn-sm btn-primary"
                                            onclick='openEdit(<?= json_encode($u, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>)'>
                                            <i class="fas fa-pen"></i> Edit
                                        </button>
                                        <button class="btn btn-sm btn-warning"
                                            onclick='openReset(<?= (int)$u['id'] ?>, <?= json_encode($u['username'], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>)'>
                                            <i class="fas fa-key"></i> Reset
                                        </button>
                                        <?php if (!$isMe): ?>
                                            <form method="post" class="d-inline"
                                                onsubmit="return confirm('Hapus user <?= e($u['name']) ?>?')">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                                <button class="btn btn-sm btn-danger"><i class="fas fa-trash"></i></button>
                                            </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- MODAL TAMBAH -->
    <div class="modal fade" id="addModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <form method="post" class="modal-content" onsubmit="return validateMenus(this)">
                <input type="hidden" name="action" value="add">
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title">Tambah User</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-2">
                        <label class="form-label">Username</label>
                        <input name="username" class="form-control" required>
                    </div>
                    <div class="mb-2">
                        <label class="form-label">Nama</label>
                        <input name="name" class="form-control" required>
                    </div>
                    <div class="mb-2">
                        <label class="form-label">Password</label>
                        <input name="password" type="password" class="form-control" required minlength="4">
                    </div>
                    <div class="mb-2">
                        <label class="form-label">Role</label>
                        <select name="role" class="form-select role-select">
                            <?php foreach ($roles as $r): ?>
                                <option value="<?= $r ?>"><?= ROLE_LABEL[$r] ?> — <?= $roleDesc[$r] ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-2 menu-section">
                        <label class="form-label">Menu yang boleh dibuka</label>
                        <div class="menu-box"><?php render_menu_checkboxes('add'); ?></div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button class="btn btn-success">Simpan</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL EDIT -->
    <div class="modal fade" id="editModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <form method="post" class="modal-content" onsubmit="return validateMenus(this)">
                <input type="hidden" name="action" value="update">
                <input type="hidden" name="id" id="editId">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title">Edit User: <span id="editUsername"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-2">
                        <label class="form-label">Nama</label>
                        <input name="name" id="editName" class="form-control" required>
                    </div>
                    <div class="mb-2">
                        <label class="form-label">Role</label>
                        <select name="role" id="editRole" class="form-select role-select">
                            <?php foreach ($roles as $r): ?>
                                <option value="<?= $r ?>"><?= ROLE_LABEL[$r] ?> — <?= $roleDesc[$r] ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-2 menu-section">
                        <label class="form-label">Menu yang boleh dibuka</label>
                        <div class="menu-box"><?php render_menu_checkboxes('edit'); ?></div>
                    </div>
                    <small class="text-muted">Perubahan langsung berlaku, user tidak perlu login ulang.</small>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button class="btn btn-primary">Simpan</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL RESET PASSWORD -->
    <div class="modal fade" id="resetModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <form method="post" class="modal-content">
                <input type="hidden" name="action" value="reset_password">
                <input type="hidden" name="id" id="resetId">
                <div class="modal-header bg-warning">
                    <h5 class="modal-title">Reset Password: <span id="resetUsername"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <label class="form-label">Password baru</label>
                    <input name="password" type="password" class="form-control" required minlength="4">
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button class="btn btn-warning">Reset</button>
                </div>
            </form>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function toggleSidebar() {
            const sb = document.getElementById("sidebar");
            sb.classList.toggle("collapsed");
            localStorage.setItem("sidebarCollapsed", sb.classList.contains("collapsed") ? "1" : "0");
        }
        if (localStorage.getItem("sidebarCollapsed") === "1") {
            document.getElementById("sidebar").classList.add("collapsed");
        }

        // Checkbox menu hanya tampil kalau role = user
        function syncMenuSection(form) {
            const role = form.querySelector(".role-select").value;
            form.querySelector(".menu-section").style.display = role === "user" ? "block" : "none";
        }
        document.querySelectorAll(".role-select").forEach(sel => {
            sel.addEventListener("change", () => syncMenuSection(sel.form));
        });

        function validateMenus(form) {
            if (form.querySelector(".role-select").value !== "user") return true;
            if (form.querySelectorAll(".menu-check:checked").length === 0) {
                alert("Role User wajib diberi minimal 1 menu.");
                return false;
            }
            return true;
        }

        function openAdd() {
            const form = document.querySelector("#addModal form");
            form.reset();
            form.querySelector(".role-select").value = "user";
            // default: centang History Stop Time
            const first = form.querySelector(".menu-check");
            if (first) first.checked = true;
            syncMenuSection(form);
            new bootstrap.Modal(document.getElementById("addModal")).show();
        }

        function openEdit(u) {
            const form = document.querySelector("#editModal form");
            document.getElementById("editId").value = u.id;
            document.getElementById("editUsername").textContent = u.username;
            document.getElementById("editName").value = u.name;
            document.getElementById("editRole").value = u.role;
            form.querySelectorAll(".menu-check").forEach(cb => {
                cb.checked = (u.menus || []).includes(cb.value);
            });
            syncMenuSection(form);
            new bootstrap.Modal(document.getElementById("editModal")).show();
        }

        function openReset(id, username) {
            document.getElementById("resetId").value = id;
            document.getElementById("resetUsername").textContent = username;
            new bootstrap.Modal(document.getElementById("resetModal")).show();
        }

        // Notifikasi pop-up (toast) — hilang sendiri setelah 3 detik
        const toastEl = document.getElementById("notifToast");
        if (toastEl) {
            bootstrap.Toast.getOrCreateInstance(toastEl, { delay: 3000 }).show();
        }

        // Cegah form terkirim ulang kalau halaman di-refresh (F5) setelah simpan
        if (window.history.replaceState) {
            window.history.replaceState(null, "", window.location.href);
        }
    </script>
</body>

</html>