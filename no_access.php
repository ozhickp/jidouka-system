<?php
include 'config.php';
require_once 'auth.php';
require_page_access();

// Kalau ternyata sudah punya akses, langsung ke halaman utamanya
if (home_page() !== 'no_access.php') {
    header('Location: ' . home_page());
    exit;
}
?>
<!DOCTYPE html>
<html>

<head>
    <title>Tidak Ada Akses</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
</head>

<body class="bg-light d-flex align-items-center justify-content-center" style="min-height:100vh">
    <div class="card shadow-sm text-center p-4" style="max-width:420px">
        <h4 class="mb-3">Belum ada menu untuk akun Anda</h4>
        <p class="text-muted">
            Halo <?= e($_SESSION['user']['name'] ?? '') ?>, akun Anda belum diberi akses ke menu apa pun.
            Silakan hubungi Administrator/IT.
        </p>
        <a href="logout_user.php" class="btn btn-danger">Logout</a>
    </div>
</body>

</html>