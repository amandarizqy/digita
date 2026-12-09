<?php
require_once __DIR__ . '/../../config/database.php';

$kode_hak = $_SESSION['KodeHak'] ?? '';
$allowed_roles = ['MB.UI', 'AM.UI', 'AM.AP', 'ML.UP', 'TL.AP', 'TL.UP', 'SF.UI', 'SF.AP', 'SF.UP', 'SA.KP']; 

if (!in_array($kode_hak, $allowed_roles)) {
    $_SESSION['swal_alert'] = [
        'icon'  => 'error',
        'title' => 'Akses ditolak',
        'text'  => 'Anda tidak memiliki wewenang untuk membuka menu ini.'
    ];
    header("Location: index.php");
    exit;
}

if (!isset($_GET['menu'])) {
    if (in_array($kode_hak, ['TL.AP', 'TL.UP'])) {
        header("Location: index.php?page=pengadaan&menu=penerimaan&view=daftar");
        exit;
    } elseif ($kode_hak === 'AM.AP') {
        header("Location: index.php?page=pengadaan&menu=pengiriman&view=daftar");
        exit;
    } elseif (in_array($kode_hak, ['AM.UI', 'SA.KP'])) {
        header("Location: index.php?page=pengadaan&menu=pembelian&view=daftar");
        exit;
    } else {
        header("Location: index.php?page=pengadaan&menu=monitoring&sub=aset");
        exit;
    }
}

$menu = $_GET['menu'] ?? 'monitoring'; 
$sub  = $_GET['sub'] ?? ($menu === 'monitoring' ? 'aset' : $menu);
$view = $_GET['view'] ?? 'daftar'; 

if (in_array($menu, ['pembelian']) && !in_array($kode_hak, ['AM.UI', 'SA.KP'])) {
    header("Location: index.php?page=pengadaan&menu=pengiriman&view=daftar");
    exit;
}

if (in_array($menu, ['pengiriman']) && !in_array($kode_hak, ['AM.UI', 'AM.AP', 'SA.KP'])) {
    header("Location: index.php?page=pengadaan&menu=monitoring&sub=aset");
    exit;
}

if ($menu === 'kartu' && !in_array($kode_hak, ['TL.AP', 'TL.UP', 'SA.KP'])) {
    header("Location: index.php?page=pengadaan&menu=monitoring&sub=aset");
    exit;
}

$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$page_title = "Pengadaan & Stok - Digitas";

if ($menu === 'kartu') {
    $sub = $_GET['sub'] ?? 'aktivasi';
    require_once __DIR__ . '/kartu.php';
} 
elseif ($menu === 'monitoring') {
    $sub = $_GET['sub'] ?? 'aset';
    require_once __DIR__ . '/monitoring.php';
}
elseif (in_array($menu, ['barang', 'pembelian', 'pengiriman', 'penerimaan'])) {
    
    // --- 1. PEMBELIAN ---
    if ($sub === 'pembelian') {
        if (!in_array($kode_hak, ['AM.UI', 'SA.KP'])) {
            header("Location: index.php?page=pengadaan&menu=pengiriman&view=daftar");
            exit;
        }

        if ($view === 'daftar') {
            $keyword  = '%' . trim($_GET['q'] ?? '') . '%';
            $unit_upi = $_SESSION['UnitUpi'] ?? '';
            
            $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 10;
            if (!in_array($limit, [5, 10, 20, 30])) { $limit = 10; }
            $page = isset($_GET['p']) ? (int)$_GET['p'] : 1;
            if ($page < 1) { $page = 1; }
            $offset = ($page - 1) * $limit;

            $filter_beli = "f.NoFormulir LIKE :keyword";
            if ($kode_hak !== 'SA.KP' && !empty($unit_upi)) {
                $filter_beli .= " AND f.KodeUpi = :upi";
            }

            $stmt_count = $conn->prepare("SELECT COUNT(*) FROM formulir_pembelian f WHERE $filter_beli");
            $stmt_count->bindValue(':keyword', $keyword, PDO::PARAM_STR);
            if ($kode_hak !== 'SA.KP' && !empty($unit_upi)) {
                $stmt_count->bindValue(':upi', $unit_upi, PDO::PARAM_STR);
            }
            $stmt_count->execute();
            $total_data = (int) $stmt_count->fetchColumn();
            $total_pages = ceil($total_data / $limit);
            if ($total_pages < 1) { $total_pages = 1; }
            if ($page > $total_pages) { $page = $total_pages; $offset = ($page - 1) * $limit; }

            $query = "SELECT 
                        f.NoFormulir, f.TglBeli, f.StatusData, f.WaktuData,
                        (SELECT COALESCE(SUM(HargaBeli), 0) FROM formulir_pembelian_detil d WHERE d.NoFormulir = f.NoFormulir) as TotalBiaya, 
                        (SELECT COUNT(NoRef) FROM formulir_pembelian_detil d WHERE d.NoFormulir = f.NoFormulir) as TotalItem 
                    FROM formulir_pembelian f 
                    WHERE $filter_beli
                    ORDER BY f.WaktuData DESC
                    LIMIT :limit OFFSET :offset";
            try {
                $stmt = $conn->prepare($query); 
                $stmt->bindValue(':keyword', $keyword, PDO::PARAM_STR);
                if ($kode_hak !== 'SA.KP' && !empty($unit_upi)) {
                    $stmt->bindValue(':upi', $unit_upi, PDO::PARAM_STR);
                }
                $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
                $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
                $stmt->execute();
                $list_pembelian = $stmt->fetchAll(PDO::FETCH_ASSOC); 
                
                $paging = [
                    'total_data'   => $total_data,
                    'total_pages'  => $total_pages,
                    'current_page' => $page,
                    'limit'        => $limit
                ];
            } catch (PDOException $e) {
                $list_pembelian = [];
                $_SESSION['swal_alert'] = [
                    'icon'  => 'error',
                    'title' => 'Gagal Memuat Data',
                    'text'  => $e->getMessage()
                ];
            }
        } elseif ($view === 'baru') {
            header("Location: modules/pengadaan/proses_pembelian.php?action=create_draft");
            exit;
        } elseif ($view === 'detail' && isset($_GET['no_form'])) {
            $no_formulir = $_GET['no_form'];
            $stmt = $conn->prepare("SELECT * FROM formulir_pembelian WHERE NoFormulir = :no_form");
            $stmt->execute([':no_form' => $no_formulir]);
            $formulir = $stmt->fetch(PDO::FETCH_ASSOC);
            
            $stmt_items = $conn->prepare("SELECT * FROM formulir_pembelian_detil WHERE NoFormulir = :no_form");
            $stmt_items->execute([':no_form' => $no_formulir]);
            $items = $stmt_items->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    // --- 2. PENGIRIMAN ---
    elseif ($sub === 'pengiriman') {
        if (!in_array($kode_hak, ['AM.UI', 'AM.AP', 'SA.KP'])) {
            header("Location: index.php?page=pengadaan&menu=monitoring&sub=aset");
            exit;
        }

        if ($view === 'daftar') {
            $keyword  = '%' . trim($_GET['q'] ?? '') . '%';
            $unit_upi = $_SESSION['UnitUpi'] ?? '';
            $unit_ap  = $_SESSION['UnitAp'] ?? '';
            
            $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 10;
            if (!in_array($limit, [5, 10, 20, 30])) { $limit = 10; }
            $page = isset($_GET['p']) ? (int)$_GET['p'] : 1;
            if ($page < 1) { $page = 1; }
            $offset = ($page - 1) * $limit;

            $filter_kirim = "f.NoFormKirim LIKE :keyword";
            if ($kode_hak === 'AM.AP') {
                $filter_kirim .= " AND f.UnitAp = :unit_ap";
            } elseif ($kode_hak === 'AM.UI' && !empty($unit_upi)) {
                $filter_kirim .= " AND f.UnitUpi = :unit_upi";
            }

            $stmt_count = $conn->prepare("SELECT COUNT(*) FROM formulir_pengiriman f WHERE $filter_kirim");
            $stmt_count->bindValue(':keyword', $keyword, PDO::PARAM_STR);
            if ($kode_hak === 'AM.AP') {
                $stmt_count->bindValue(':unit_ap', $unit_ap, PDO::PARAM_STR);
            } elseif ($kode_hak === 'AM.UI' && !empty($unit_upi)) {
                $stmt_count->bindValue(':unit_upi', $unit_upi, PDO::PARAM_STR);
            }
            $stmt_count->execute();
            $total_data = (int) $stmt_count->fetchColumn();
            $total_pages = ceil($total_data / $limit);
            if ($total_pages < 1) { $total_pages = 1; }
            if ($page > $total_pages) { $page = $total_pages; $offset = ($page - 1) * $limit; }

            $query = "SELECT 
                        f.NoFormKirim as NoFormulir, f.TglFormulir, f.NamaAkun, f.StatusData, f.WaktuData,
                        CASE WHEN p.NoFormKirim IS NOT NULL THEN 'DITERIMA' ELSE 'DIKIRIM' END as StatusPengiriman,
                        (SELECT COUNT(NoRef) FROM formulir_pengiriman_detil d WHERE d.NoFormKirim = f.NoFormKirim) as TotalItem 
                    FROM formulir_pengiriman f 
                    LEFT JOIN formulir_penerimaan p ON f.NoFormKirim = p.NoFormKirim
                    WHERE $filter_kirim
                    ORDER BY f.WaktuData DESC
                    LIMIT :limit OFFSET :offset";
            try {
                $stmt = $conn->prepare($query); 
                $stmt->bindValue(':keyword', $keyword, PDO::PARAM_STR);
                if ($kode_hak === 'AM.AP') {
                    $stmt->bindValue(':unit_ap', $unit_ap, PDO::PARAM_STR);
                } elseif ($kode_hak === 'AM.UI' && !empty($unit_upi)) {
                    $stmt->bindValue(':unit_upi', $unit_upi, PDO::PARAM_STR);
                }
                $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
                $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
                $stmt->execute();
                $list_pengiriman = $stmt->fetchAll(PDO::FETCH_ASSOC); 
                
                $paging = [
                    'total_data'   => $total_data,
                    'total_pages'  => $total_pages,
                    'current_page' => $page,
                    'limit'        => $limit
                ];
            } catch (PDOException $e) {
                $list_pengiriman = [];
                $_SESSION['swal_alert'] = [
                    'icon'  => 'error',
                    'title' => 'Gagal Memuat Data',
                    'text'  => $e->getMessage()
                ];
            }
        } elseif ($view === 'baru') {
            $user_upi = $_SESSION['UnitUpi'] ?? '56';
            $user_ap  = $_SESSION['UnitAp'] ?? '';
            $is_ap    = ($kode_hak === 'AM.AP');

            $stmt_ap = $conn->prepare("SELECT UnitAp, NamaUnit FROM master_ap WHERE UnitUpi = :upi AND StatusData = 'AKTIF'");
            $stmt_ap->execute([':upi' => $user_upi]);
            $list_ap = $stmt_ap->fetchAll(PDO::FETCH_ASSOC);

            if ($is_ap) {
                $stmt_up = $conn->prepare("SELECT UnitUp, NamaUnit FROM master_up WHERE UnitAp = :ap AND StatusData = 'AKTIF'");
                $stmt_up->execute([':ap' => $user_ap]);
            } else {
                $stmt_up = $conn->prepare("SELECT UnitUp, NamaUnit FROM master_up WHERE UnitUpi = :upi AND StatusData = 'AKTIF'");
                $stmt_up->execute([':upi' => $user_upi]);
            }
            $list_up = $stmt_up->fetchAll(PDO::FETCH_ASSOC);
        } elseif ($view === 'detail' && isset($_GET['no_form'])) {
            $no_pengiriman = $_GET['no_form'];
            
            $stmt = $conn->prepare("SELECT f.*, f.NoFormKirim as NoFormulir,
                                    COALESCE(u.NamaUnit, f.UnitUp, '-') as NamaUP_Pembuat, 
                                    COALESCE(a.NamaUnit, f.UnitAp, '-') as NamaAP_Pembuat,
                                    COALESCE(ut.NamaUnit, f.KodeUpTujuan, '-') as NamaUP_Tujuan,
                                    COALESCE(at.NamaUnit, f.KodeApTujuan, '-') as NamaAP_Tujuan
                                    FROM formulir_pengiriman f 
                                    LEFT JOIN master_up u ON f.UnitUp = u.UnitUp
                                    LEFT JOIN master_ap a ON f.UnitAp = a.UnitAp 
                                    LEFT JOIN master_up ut ON f.KodeUpTujuan = ut.UnitUp
                                    LEFT JOIN master_ap at ON f.KodeApTujuan = at.UnitAp
                                    WHERE f.NoFormKirim = :no_form");
            $stmt->execute([':no_form' => $no_pengiriman]);
            $formulir = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($formulir && $kode_hak === 'AM.AP' && ($formulir['UnitAp'] ?? '') !== ($_SESSION['UnitAp'] ?? '')) {
                $_SESSION['swal_alert'] = [
                    'icon'  => 'error',
                    'title' => 'Akses ditolak',
                    'text'  => 'Anda tidak memiliki wewenang untuk melihat detail pengiriman unit lain.'
                ];
                header("Location: index.php?page=pengadaan&menu=pengiriman&view=daftar");
                exit;
            }
            
            if (!$formulir) {
                $formulir = [
                    'NoFormulir'    => $no_pengiriman,
                    'TglFormulir'   => date('Y-m-d'),
                    'StatusData'    => 'TIDAK',
                    'NamaAP_Tujuan' => '-',
                    'NamaUP_Tujuan' => '-',
                    'KodeUpiTujuan' => '-',
                    'NamaAkun'      => ''
                ];
            }

            $nama_tujuan = "-";
            if (!empty($formulir['NamaUP_Tujuan']) && $formulir['NamaUP_Tujuan'] !== '-') {
                $nama_tujuan = $formulir['NamaUP_Tujuan'];
            } elseif (!empty($formulir['NamaAP_Tujuan']) && $formulir['NamaAP_Tujuan'] !== '-') {
                $nama_tujuan = $formulir['NamaAP_Tujuan'];
            } elseif (!empty($formulir['KodeUpiTujuan'])) {
                $nama_tujuan = "UPI " . $formulir['KodeUpiTujuan'];
            }
            $formulir['NamaTujuanStr'] = $nama_tujuan;

            $stmt_items = $conn->prepare("SELECT * FROM formulir_pengiriman_detil WHERE NoFormKirim = :no_form");
            $stmt_items->execute([':no_form' => $no_pengiriman]);
            $items = $stmt_items->fetchAll(PDO::FETCH_ASSOC);

            $user_upi = $_SESSION['UnitUpi'] ?? '56';
            $user_ap  = $_SESSION['UnitAp'] ?? '';
            $is_ap_role = ($kode_hak === 'AM.AP');

            if ($is_ap_role) {
                $stmt_stok = $conn->prepare("
                    SELECT b.NoRef 
                    FROM master_barang b
                    WHERE b.UnitAp = :ap 
                      AND b.StatusData = 'AKTIF'
                      AND (b.UnitUp IS NULL OR b.UnitUp = '')
                      AND b.NoRef NOT IN (
                          SELECT d.NoRef 
                          FROM formulir_pengiriman_detil d 
                          JOIN formulir_pengiriman p ON d.NoFormKirim = p.NoFormKirim 
                          WHERE p.NoFormKirim NOT IN (SELECT NoFormKirim FROM formulir_penerimaan)
                      )
                ");
                $stmt_stok->execute([':ap' => $user_ap]);
            } else {
                $stmt_stok = $conn->prepare("
                    SELECT b.NoRef 
                    FROM master_barang b
                    WHERE b.UnitUpi = :upi 
                      AND b.StatusData = 'AKTIF'
                      AND (b.UnitAp IS NULL OR b.UnitAp = '') 
                      AND (b.UnitUp IS NULL OR b.UnitUp = '')
                      AND b.NoRef NOT IN (
                          SELECT d.NoRef 
                          FROM formulir_pengiriman_detil d 
                          JOIN formulir_pengiriman p ON d.NoFormKirim = p.NoFormKirim 
                          WHERE p.NoFormKirim NOT IN (SELECT NoFormKirim FROM formulir_penerimaan)
                      )
                ");
                $stmt_stok->execute([':upi' => $user_upi]);
            }
            $stok_tersedia = $stmt_stok->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    // --- 3. PENERIMAAN ---
    elseif ($sub === 'penerimaan') {
        if (!in_array($kode_hak, ['TL.AP', 'TL.UP', 'SA.KP'])) {
            header("Location: index.php?page=pengadaan&menu=monitoring&sub=aset");
            exit;
        }

        if ($view === 'daftar') {
            $unit_ap = $_SESSION['UnitAp'] ?? '';
            $unit_up = $_SESSION['UnitUp'] ?? '';

            if ($kode_hak === 'TL.UP') {
                $filter_query = "f.KodeUpTujuan = :lokasi";
                $lokasi = $unit_up;
            } else {
                $filter_query = "f.KodeApTujuan = :lokasi AND (f.KodeUpTujuan IS NULL OR f.KodeUpTujuan = '')";
                $lokasi = $unit_ap;
            }
            if ($kode_hak === 'SA.KP') { $filter_query = "1=1"; $lokasi = 1; }

            $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 10;
            if (!in_array($limit, [5, 10, 20, 30])) { $limit = 10; }
            $page = isset($_GET['p']) ? (int)$_GET['p'] : 1;
            if ($page < 1) { $page = 1; }
            $offset = ($page - 1) * $limit;

            $stmt_count = $conn->prepare("SELECT COUNT(*) FROM formulir_pengiriman f WHERE f.StatusData = 'AKTIF' AND $filter_query");
            if ($kode_hak !== 'SA.KP') { $stmt_count->bindParam(':lokasi', $lokasi); }
            $stmt_count->execute();
            $total_data = (int) $stmt_count->fetchColumn();
            $total_pages = ceil($total_data / $limit);
            if ($total_pages < 1) { $total_pages = 1; }
            if ($page > $total_pages) { $page = $total_pages; $offset = ($page - 1) * $limit; }

            $query = "SELECT 
                        f.NoFormKirim as NoFormulir, f.TglFormulir, f.NamaAkun, f.WaktuData,
                        COALESCE(up_asal.NamaUnit, ap_asal.NamaUnit, upi_asal.NamaUnit, f.UnitUp, f.UnitAp, f.UnitUpi, '-') AS NamaUnitAsal,
                        COALESCE(up_tuj.NamaUnit, ap_tuj.NamaUnit, upi_tuj.NamaUnit, f.KodeUpTujuan, f.KodeApTujuan, f.KodeUpiTujuan, '-') AS NamaUnitTujuan,
                        CASE WHEN p.NoFormKirim IS NOT NULL THEN 'DITERIMA' ELSE 'DIKIRIM' END as StatusPengiriman,
                        p.TglFormulir as TglTerima,
                        (SELECT COUNT(NoRef) FROM formulir_pengiriman_detil d WHERE d.NoFormKirim = f.NoFormKirim) as TotalItem 
                      FROM formulir_pengiriman f 
                      LEFT JOIN master_up up_asal ON f.UnitUp = up_asal.UnitUp
                      LEFT JOIN master_ap ap_asal ON f.UnitAp = ap_asal.UnitAp
                      LEFT JOIN master_upi upi_asal ON f.UnitUpi = upi_asal.UnitUpi
                      LEFT JOIN master_up up_tuj ON f.KodeUpTujuan = up_tuj.UnitUp
                      LEFT JOIN master_ap ap_tuj ON f.KodeApTujuan = ap_tuj.UnitAp
                      LEFT JOIN master_upi upi_tuj ON f.KodeUpiTujuan = upi_tuj.UnitUpi
                      LEFT JOIN formulir_penerimaan p ON f.NoFormKirim = p.NoFormKirim
                      WHERE f.StatusData = 'AKTIF' AND $filter_query
                      ORDER BY (CASE WHEN p.NoFormKirim IS NULL THEN 1 ELSE 2 END), f.WaktuData DESC
                      LIMIT :limit OFFSET :offset";
                      
            try {
                $stmt = $conn->prepare($query);
                if ($kode_hak !== 'SA.KP') { $stmt->bindParam(':lokasi', $lokasi); }
                $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
                $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
                $stmt->execute();
                $list_inbound = $stmt->fetchAll(PDO::FETCH_ASSOC); 
                
                $paging = [
                    'total_data'   => $total_data,
                    'total_pages'  => $total_pages,
                    'current_page' => $page,
                    'limit'        => $limit
                ];
            } catch (PDOException $e) {
                $list_inbound = [];
                $_SESSION['swal_alert'] = [
                    'icon'  => 'error',
                    'title' => 'Gagal Memuat Data',
                    'text'  => $e->getMessage()
                ];
            }
        } elseif ($view === 'detail' && isset($_GET['no_form'])) {
            $no_pengiriman = $_GET['no_form'];
            
            $stmt = $conn->prepare("SELECT f.*, f.NoFormKirim as NoFormulir, 
                                    u.NamaUnit as NamaUP, a.NamaUnit as NamaAP,
                                    CASE WHEN p.NoFormKirim IS NOT NULL THEN 'DITERIMA' ELSE 'DIKIRIM' END as StatusPengiriman
                                    FROM formulir_pengiriman f 
                                    LEFT JOIN master_up u ON f.UnitUp = u.UnitUp
                                    LEFT JOIN master_ap a ON f.UnitAp = a.UnitAp 
                                    LEFT JOIN formulir_penerimaan p ON f.NoFormKirim = p.NoFormKirim
                                    WHERE f.NoFormKirim = :no_form");
            $stmt->execute([':no_form' => $no_pengiriman]);
            $formulir = $stmt->fetch(PDO::FETCH_ASSOC);

            $akses_valid = true;
            if ($formulir && $kode_hak === 'TL.UP' && ($formulir['KodeUpTujuan'] ?? '') !== ($_SESSION['UnitUp'] ?? '')) {
                $akses_valid = false;
            } elseif ($formulir && $kode_hak === 'TL.AP' && (($formulir['KodeApTujuan'] ?? '') !== ($_SESSION['UnitAp'] ?? '') || !empty($formulir['KodeUpTujuan']))) {
                $akses_valid = false;
            }

            if (!$akses_valid) {
                $_SESSION['swal_alert'] = [
                    'icon'  => 'error',
                    'title' => 'Akses ditolak',
                    'text'  => 'Formulir pengiriman ini bukan ditujukan untuk unit kerja Anda.'
                ];
                header("Location: index.php?page=pengadaan&menu=penerimaan&view=daftar");
                exit;
            }
            
            $stmt_items = $conn->prepare("SELECT * FROM formulir_pengiriman_detil WHERE NoFormKirim = :no_form");
            $stmt_items->execute([':no_form' => $no_pengiriman]);
            $items = $stmt_items->fetchAll(PDO::FETCH_ASSOC);
        }
    }
}

require_once __DIR__ . '/../../templates/pengadaan/index.php'; 
?>