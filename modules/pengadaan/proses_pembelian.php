<?php
session_start();
require_once '../../config/database.php';

$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$kode_hak = $_SESSION['KodeHak'] ?? '';
$allowed_roles = ['AM.UI', 'SA.KP']; 
if (!isset($_SESSION['NamaAkun']) || !in_array($kode_hak, $allowed_roles)) {
    $_SESSION['swal_alert'] = [
        'icon'  => 'error',
        'title' => 'Akses ditolak',
        'text'  => 'Anda tidak memiliki otoritas untuk memproses pembelian.'
    ];
    header("Location: ../../index.php?page=pengadaan");
    exit;
}

$action = $_GET['action'] ?? '';

$nama_akun = !empty($_SESSION['NamaAkun']) ? $_SESSION['NamaAkun'] : NULL;
$unit_upi  = !empty($_SESSION['UnitUpi']) ? $_SESSION['UnitUpi'] : '56';
$unit_ap   = !empty($_SESSION['UnitAp']) ? $_SESSION['UnitAp'] : NULL;
$unit_up   = !empty($_SESSION['UnitUp']) ? $_SESSION['UnitUp'] : NULL;

try {
    // AKSI 1: BUAT DRAFT FORMULIR SECARA OTOMATIS (ONE-CLICK)
    if ($action === 'create_draft') {
        $tgl_beli   = date('Y-m-d');
        $tgl_format = date('Ymd');
        
        $upi_tujuan = NULL;
        $ap_tujuan  = NULL;
        $up_tujuan  = NULL;

        $kode_unit = !empty($unit_upi) ? $unit_upi : '56'; 
        $no_formulir_awal = $kode_unit . '001' . $tgl_format . '-F.A';

        $query_form = "INSERT INTO formulir_pembelian (NoFormulir, TglBeli, NamaAkun, KodeUp, KodeAp, KodeUpi, KodeUpTujuan, KodeApTujuan, KodeUpiTujuan, StatusData) 
                       VALUES (:no_form, :tgl, :akun, :up, :ap, :upi, :up_tuj, :ap_tuj, :upi_tuj, 'TIDAK')";
        $stmt_form = $conn->prepare($query_form);
        
        $stmt_form->execute([
            ':no_form' => $no_formulir_awal,
            ':tgl'     => $tgl_beli,
            ':akun'    => $nama_akun,
            ':up'      => $unit_up,
            ':ap'      => $unit_ap,
            ':upi'     => $unit_upi,
            ':up_tuj'  => $up_tujuan,
            ':ap_tuj'  => $ap_tujuan,
            ':upi_tuj' => $upi_tujuan
        ]);

        // Ambil NoFormulir aktual yang baru saja di-generate oleh trigger BEFORE INSERT
        $stmt_actual = $conn->prepare("SELECT NoFormulir FROM formulir_pembelian WHERE NamaAkun = :akun AND KodeUpi = :upi ORDER BY WaktuData DESC, NoFormulir DESC LIMIT 1");
        $stmt_actual->execute([':akun' => $nama_akun, ':upi' => $unit_upi]);
        $no_formulir = $stmt_actual->fetchColumn() ?: $no_formulir_awal;
        
        header("Location: ../../index.php?page=pengadaan&menu=pembelian&view=detail&no_form=" . urlencode($no_formulir));
        exit;
    }

    // AKSI 2: TAMBAH ITEM KE KERANJANG PEMBELIAN
    if ($action === 'add_item' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $no_formulir = trim($_POST['no_formulir'] ?? '');
        $metode = $_POST['metode'] ?? 'manual';
        
        $stmt_check_master = $conn->prepare("SELECT NoRef FROM master_barang WHERE NoRef = :noref");
        $stmt_check_cart = $conn->prepare("SELECT NoRef FROM formulir_pembelian_detil WHERE NoRef = :noref");

        $conn->beginTransaction();
        
        $query_detil = "INSERT INTO formulir_pembelian_detil (NoFormulir, NoRef, StikerQC, CacatFisik, HargaBeli) 
                        VALUES (:no_form, :noref, :qc, :cacat, :harga)";
        $stmt_detil = $conn->prepare($query_detil);

        $error_msgs = [];
        $added_count = 0;

        if ($metode === 'excel' && isset($_FILES['file_excel']['tmp_name'])) {
            $file = $_FILES['file_excel']['tmp_name'];
            if (($handle = fopen($file, "r")) !== FALSE) {
                fgetcsv($handle, 1000, ";"); // Skip header: NoRef;HargaBeli;StikerQC;CacatFisik
                while (($row = fgetcsv($handle, 1000, ";")) !== FALSE) {
                    $no_ref = trim($row[0] ?? '');
                    $harga  = (float) preg_replace('/[^\d]/', '', $row[1] ?? '0');
                    $qc     = strtoupper(trim($row[2] ?? 'ADA'));
                    $cacat  = strtoupper(trim($row[3] ?? 'TIDAK'));

                    if (empty($no_ref)) continue;

                    // Sesuaikan nilai enum database formulir_pembelian_detil ('YA','TIDAK')
                    if ($cacat === 'ADA') { $cacat = 'YA'; }
                    if (!in_array($cacat, ['YA', 'TIDAK'])) { $cacat = 'TIDAK'; }
                    if (!in_array($qc, ['ADA', 'TIDAK'])) { $qc = 'ADA'; }

                    $stmt_check_master->execute([':noref' => $no_ref]);
                    if ($stmt_check_master->rowCount() > 0) {
                        $error_msgs[] = "$no_ref (Sudah terdaftar di Master Barang)";
                        continue;
                    }
                    
                    $stmt_check_cart->execute([':noref' => $no_ref]);
                    if ($stmt_check_cart->rowCount() > 0) {
                        $error_msgs[] = "$no_ref (Sudah diinput di formulir pembelian lain)";
                        continue;
                    }

                    $stmt_detil->execute([
                        ':no_form' => $no_formulir,
                        ':noref'   => $no_ref,
                        ':qc'      => $qc,
                        ':cacat'   => $cacat,
                        ':harga'   => $harga
                    ]);
                    $added_count++;
                }
                fclose($handle);
            }
        } elseif ($metode === 'manual') {
            $no_ref = trim($_POST['no_ref'] ?? '');
            $qc     = strtoupper(trim($_POST['stiker_qc'] ?? 'ADA'));
            $cacat  = strtoupper(trim($_POST['cacat_fisik'] ?? 'TIDAK'));
            $harga  = (float) preg_replace('/[^\d]/', '', $_POST['harga_beli'] ?? '0');

            if ($cacat === 'ADA') { $cacat = 'YA'; }
            if (!in_array($cacat, ['YA', 'TIDAK'])) { $cacat = 'TIDAK'; }

            if (!empty($no_ref)) {
                $stmt_check_master->execute([':noref' => $no_ref]);
                if ($stmt_check_master->rowCount() > 0) {
                    throw new Exception("Nomor Ref Alat $no_ref sudah terdaftar di sistem (Master Barang). Tidak dapat diinput ulang.");
                }
                
                $stmt_check_cart->execute([':noref' => $no_ref]);
                if ($stmt_check_cart->rowCount() > 0) {
                    throw new Exception("Nomor Ref Alat $no_ref sedang diinput dalam keranjang/formulir pembelian lain.");
                }

                $stmt_detil->execute([
                    ':no_form' => $no_formulir,
                    ':noref'   => $no_ref,
                    ':qc'      => $qc,
                    ':cacat'   => $cacat,
                    ':harga'   => $harga
                ]);
                $added_count++;
            }
        }
        
        $conn->commit();
        
        if (!empty($error_msgs)) {
            $_SESSION['swal_alert'] = [
                'icon'  => 'warning',
                'title' => 'Sebagian Item Dilewati',
                'text'  => "$added_count item berhasil ditambahkan. Gagal: " . implode(", ", $error_msgs)
            ];
        } else {
            $_SESSION['swal_alert'] = [
                'icon'  => 'success',
                'title' => 'Berhasil',
                'text'  => "$added_count item berhasil ditambahkan ke keranjang."
            ];
        }
        
        header("Location: ../../index.php?page=pengadaan&menu=pembelian&view=detail&no_form=" . urlencode($no_formulir));
        exit;
    }

    // HAPUS SATU ITEM SPESIFIK
    else if ($action === 'delete_item') {
        $no_formulir = trim($_POST['no_formulir'] ?? '');
        $no_ref      = trim($_POST['no_ref'] ?? '');

        if (!empty($no_formulir) && !empty($no_ref)) {
            $stmt_check = $conn->prepare("SELECT StatusData FROM formulir_pembelian WHERE NoFormulir = :no_form");
            $stmt_check->execute([':no_form' => $no_formulir]);
            $status = $stmt_check->fetchColumn();

            if ($status === 'TIDAK') {
                $stmt = $conn->prepare("DELETE FROM formulir_pembelian_detil WHERE NoFormulir = :no_form AND NoRef = :no_ref");
                $stmt->execute([':no_form' => $no_formulir, ':no_ref' => $no_ref]);
                $_SESSION['swal_alert'] = [
                    'icon'  => 'success',
                    'title' => 'Item Dihapus',
                    'text'  => "Perangkat $no_ref telah dihapus dari keranjang."
                ];
            }
        }
        header("Location: ../../index.php?page=pengadaan&menu=pembelian&view=detail&no_form=" . urlencode($no_formulir));
        exit;
    }

    // RESET SEMUA LIST
    else if ($action === 'reset_list') {
        $no_formulir = trim($_POST['no_formulir'] ?? '');

        if (!empty($no_formulir)) {
            $stmt_check = $conn->prepare("SELECT StatusData FROM formulir_pembelian WHERE NoFormulir = :no_form");
            $stmt_check->execute([':no_form' => $no_formulir]);
            $status = $stmt_check->fetchColumn();

            if ($status === 'TIDAK') {
                $stmt = $conn->prepare("DELETE FROM formulir_pembelian_detil WHERE NoFormulir = :no_form");
                $stmt->execute([':no_form' => $no_formulir]);
                $_SESSION['swal_alert'] = [
                    'icon'  => 'success',
                    'title' => 'Keranjang Direset',
                    'text'  => 'Seluruh daftar item pada keranjang telah dikosongkan.'
                ];
            }
        }
        header("Location: ../../index.php?page=pengadaan&menu=pembelian&view=detail&no_form=" . urlencode($no_formulir));
        exit;
    }

    // HAPUS DRAFT UTAMA
    else if ($action === 'delete_draft') {
        $no_formulir = trim($_POST['no_formulir'] ?? '');

        if (!empty($no_formulir)) {
            $stmt_check = $conn->prepare("SELECT StatusData FROM formulir_pembelian WHERE NoFormulir = :no_form");
            $stmt_check->execute([':no_form' => $no_formulir]);
            $status = $stmt_check->fetchColumn();

            if ($status === 'TIDAK') {
                $conn->beginTransaction();
                $stmt_detil = $conn->prepare("DELETE FROM formulir_pembelian_detil WHERE NoFormulir = :no_form");
                $stmt_detil->execute([':no_form' => $no_formulir]);

                $stmt_main = $conn->prepare("DELETE FROM formulir_pembelian WHERE NoFormulir = :no_form AND StatusData = 'TIDAK'");
                $stmt_main->execute([':no_form' => $no_formulir]);
                $conn->commit();
                $_SESSION['swal_alert'] = [
                    'icon'  => 'success',
                    'title' => 'Draft Dihapus',
                    'text'  => "Formulir draft $no_formulir berhasil dihapus."
                ];
            }
        }
        header("Location: ../../index.php?page=pengadaan&menu=pembelian&view=daftar");
        exit;
    }

    // AKSI 3: EKSEKUSI FINAL FORMULIR
    if ($action === 'execute_form' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $no_formulir = $_POST['no_formulir'];
        
        $conn->beginTransaction();
        
        $stmt_update = $conn->prepare("UPDATE formulir_pembelian SET StatusData = 'AKTIF' WHERE NoFormulir = :no_form");
        $stmt_update->execute([':no_form' => $no_formulir]);
        
        $stmt_get = $conn->prepare("SELECT NoRef FROM formulir_pembelian_detil WHERE NoFormulir = :no_form");
        $stmt_get->execute([':no_form' => $no_formulir]);
        $items = $stmt_get->fetchAll(PDO::FETCH_ASSOC);
        
        $query_barang = "INSERT INTO master_barang (NoRef, UnitUpi, StatusData) VALUES (:noref, :upi, 'AKTIF')
                         ON DUPLICATE KEY UPDATE StatusData = 'AKTIF'";
        $stmt_barang = $conn->prepare($query_barang);
        
        foreach ($items as $item) {
            $stmt_barang->execute([
                ':noref' => $item['NoRef'],
                ':upi'   => $unit_upi
            ]);
        }
        
        $conn->commit();
        $_SESSION['swal_alert'] = [
            'icon'  => 'success',
            'title' => 'Pembelian Difinalisasi',
            'text'  => "Formulir $no_formulir berhasil dieksekusi dan masuk ke stok gudang UPI."
        ];
        header("Location: ../../index.php?page=pengadaan&menu=pembelian&view=daftar");
        exit;
    }

} catch (Exception $e) {
    if (isset($conn) && $conn->inTransaction()) {
        $conn->rollBack();
    }
    $_SESSION['swal_alert'] = [
        'icon'  => 'error',
        'title' => 'Gagal Memproses Data',
        'text'  => $e->getMessage()
    ];
    $redirect_form = !empty($_POST['no_formulir']) ? "&view=detail&no_form=" . urlencode($_POST['no_formulir']) : "&view=daftar";
    header("Location: ../../index.php?page=pengadaan&menu=pembelian" . $redirect_form);
    exit;
}
?>