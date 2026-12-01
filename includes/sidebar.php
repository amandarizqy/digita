<?php 
require_once __DIR__ . '/favicon.php';   // ikon tab untuk semua halaman
require_once __DIR__ . '/../config/database.php';

// Pengaman: kalau BASE_URL belum didefinisikan di tempat lain, pakai kosong (root server)
if (!defined('BASE_URL')) {
    define('BASE_URL', '');
}

$kode_hak = $_SESSION['KodeHak'] ?? $_SESSION['Role'] ?? '';
$menus = [];

// Ambil page aktif dari URL saat ini (default: dashboard)
$current_page = $_GET['page'] ?? 'dashboard';

// Ambil jalur URI saat ini untuk deteksi halaman di luar query parameter ?page=
$request_uri = $_SERVER['REQUEST_URI'] ?? '';

// ===== Menu Pengaturan (sumber data: includes/menu_pengaturan.php) =====
$menu_pengaturan = require __DIR__ . '/menu_pengaturan.php';
$sub_aktif = $_GET['sub'] ?? '';

// Grup yang tampil sebagai menu di sidebar (sisanya masuk ke dropdown nama pengguna)
$grup_sidebar = ['Bot'];
$icon_grup    = ['Bot' => 'bi-robot'];

$sidebar_grup      = [];  // grup yang tampil di sidebar
$pengaturan_tampil = [];  // grup yang tampil di dropdown
foreach ($menu_pengaturan as $grup => $items) {
    // Filter sesuai role yang sedang login; grup kosong tidak ditampilkan
    $boleh = array_filter($items, fn($i) => in_array($kode_hak, $i['roles'], true));
    if (!$boleh) continue;
    if (in_array($grup, $grup_sidebar, true)) {
        $sidebar_grup[$grup] = $boleh;
    } else {
        $pengaturan_tampil[$grup] = $boleh;
    }
}

if (!empty($kode_hak)) {
    try {
        $query_menu = "SELECT m.NamaMenu, m.UrlRoute, m.Icon 
                       FROM pengaturan_menu m 
                       JOIN pengaturan_hak_akses h ON m.IdMenu = h.IdMenu 
                       WHERE h.KodeHak = :kode_hak AND m.StatusData = 'AKTIF' 
                       ORDER BY m.Urutan ASC";
        $stmt_menu = $conn->prepare($query_menu);
        $stmt_menu->bindParam(':kode_hak', $kode_hak);
        $stmt_menu->execute();
        $menus = $stmt_menu->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        // Abaikan error di UI
    }
}
?>
<div class="sidebar d-flex flex-column flex-shrink-0 p-3 bg-dark text-white min-vh-100" style="width: 250px;">
    <div class="d-flex justify-content-center align-items-center mt-1 mb-2">
        <a href="<?= BASE_URL ?>/index.php" class="text-decoration-none d-inline-flex justify-content-center align-items-center">
            <span class="bg-white rounded-circle d-inline-flex align-items-center justify-content-center p-1 shadow" style="width: 95px; height: 95px;">
                <img src="<?= BASE_URL ?>/assets/img/LogoD.png" alt="Logo D'MASIP" class="img-fluid rounded-circle" style="width: 100%; height: 100%; object-fit: contain;">
            </span>
        </a>
    </div>
    <hr class="text-secondary">
    <div class="small text-uppercase text-muted fw-bold ps-2 mb-2" style="letter-spacing: 0.5px; font-size: 0.75rem;">Menu Utama</div>
    
    <ul class="nav nav-pills flex-column mb-auto" style="min-height: 0; overflow-y: auto;">
        <?php foreach ($menus as $menu): ?>
            <?php 
                // 1. Ekstrak nama modul dari UrlRoute database (misal: "/modules/master/index.php" -> "master")
                $path_parts = explode('/', trim($menu['UrlRoute'], '/'));
                $module_name = $path_parts[1] ?? 'dashboard'; 
                
                // Jika URL tidak mengandung kata 'modules' (misal cuma '/index.php'), anggap sebagai dashboard
                if (strpos($menu['UrlRoute'], 'modules') === false) {
                    $module_name = 'dashboard';
                }

                // 2. Tentukan apakah menu ini sedang aktif
                $is_active = false;
                if ($current_page === $module_name) {
                    $is_active = true;
                } elseif ($module_name === 'master' && strpos($request_uri, '/modules/master/') !== false) {
                    $is_active = true;
                }

                $active_class = $is_active ? 'active bg-primary' : '';

                // 3. Tautan URL (diawali "/" supaya aman dengan BASE_URL),
                //    disesuaikan dengan role agar SF.UI dan AM.UI masuk ke sub-modul yang berhak
                if ($module_name === 'master') {
                    if ($kode_hak === 'AM.UI') {
                        $target_url = "/index.php?page=master&sub=pesan";
                    } else {
                        $target_url = "/index.php?page=master&sub=unit";
                    }
                } else {
                    $target_url = "/index.php?page=" . urlencode($module_name);
                }
            ?>
            <li class="nav-item mb-1">
                <a href="<?= BASE_URL . $target_url; ?>" class="nav-link text-white <?= $active_class ?>">
                    <i class="bi <?= htmlspecialchars($menu['Icon']) ?> me-2"></i> <?= htmlspecialchars($menu['NamaMenu']) ?>
                </a>
            </li>
        <?php endforeach; ?>

        <?php /* ===== Menu dari Pengaturan yang ditampilkan di sidebar (Bot): link tunggal, tanpa dropdown ===== */ ?>
        <?php foreach ($sidebar_grup as $grup => $items): ?>
            <?php
                $pertama    = reset($items); // sub-menu pertama yang boleh diakses role ini
                $grup_aktif = ($current_page === 'pengaturan'
                               && in_array($sub_aktif, array_column($items, 'sub'), true));
                $icon_menu  = $icon_grup[$grup] ?? 'bi-gear';
            ?>
            <li class="nav-item mb-1">
                <a href="<?= BASE_URL ?>/index.php?page=pengaturan&sub=<?= urlencode($pertama['sub']) ?>"
                   class="nav-link text-white <?= $grup_aktif ? 'active bg-primary' : '' ?>">
                    <i class="bi <?= htmlspecialchars($icon_menu) ?> me-2"></i> <?= htmlspecialchars($grup) ?>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>
    
    <hr class="text-secondary">
    <div class="dropdown dropup">
        <a href="#" class="d-flex align-items-center text-white text-decoration-none dropdown-toggle p-2 rounded hover-bg"
           data-bs-toggle="dropdown" data-bs-boundary="viewport" aria-expanded="false">
            <i class="bi bi-person-circle fs-5 me-2"></i>
            <strong><?= htmlspecialchars($_SESSION['NamaPengguna'] ?? 'Administrator'); ?></strong>
        </a>
        <ul class="dropdown-menu dropdown-menu-dark text-small shadow" style="min-width: 230px; max-height: 70vh; overflow-y: auto;">
            <?php if (!empty($pengaturan_tampil)): ?>
                <li><h6 class="dropdown-header text-white"><i class="bi bi-gear-fill me-1"></i> Pengaturan</h6></li>
                <?php foreach ($pengaturan_tampil as $grup => $items): ?>
                    <li><span class="dropdown-header text-uppercase small text-white-50"><?= htmlspecialchars($grup) ?></span></li>
                    <?php foreach ($items as $item): ?>
                        <?php $aktif = ($current_page === 'pengaturan' && $sub_aktif === $item['sub']); ?>
                        <li>
                            <a class="dropdown-item ps-4 <?= $aktif ? 'active' : '' ?>"
                               href="<?= BASE_URL ?>/index.php?page=pengaturan&sub=<?= urlencode($item['sub']) ?>">
                                <?= htmlspecialchars($item['label']) ?>
                            </a>
                        </li>
                    <?php endforeach; ?>
                <?php endforeach; ?>
                <li><hr class="dropdown-divider"></li>
            <?php endif; ?>
            <li><a class="dropdown-item text-danger" href="<?= BASE_URL ?>/modules/auth/logout.php">Keluar (Logout)</a></li>
        </ul>
    </div>
</div>