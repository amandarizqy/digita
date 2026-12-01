<?php
session_start();
require_once '../../config/database.php';
require_once '../../functions/pengadaan_notif_helper.php';

$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$kode_hak = $_SESSION['KodeHak'] ?? '';
$allowed_roles = ['AM.UI', 'AM.AP', 'SA.KP']; 
if (!isset($_SESSION['NamaAkun']) || !in_array($kode_hak, $allowed_roles)) {
    $_SESSION['swal_alert'] = [
        'icon'  => 'error',
        'title' => 'Akses ditolak',
        'text'  => 'Anda tidak memiliki otoritas untuk memproses pengiriman.'
    ];
    header("Location: ../../index.php?page=pengadaan");
    exit;
}

$action = $_GET['action'] ?? '';
$nama_akun = !empty($_SESSION['NamaAkun']) ? $_SESSION['NamaAkun'] : NULL;
$unit_upi  = !empty($_SESSION['UnitUpi']) ? $_SESSION['UnitUpi'] : '56';

try {
    // AKSI 1: BUAT DRAFT PENGIRIMAN
    if ($action === 'create_draft' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $tgl_form   = date('Y-m-d');
        $tgl_format = date('Ymd', strtotime($tgl_form));
        
        $raw_ap_tujuan = trim($_POST['kode_ap'] ?? '');
        $raw_up_tujuan = trim($_POST['kode_up'] ?? '');

        $ap_tujuan = !empty($raw_ap_tujuan) ? $raw_ap_tujuan : null;
        $up_tujuan = !empty($raw_up_tujuan) ? $raw_up_tujuan : null;

        if (empty($ap_tujuan) && empty($up_tujuan)) {
            throw new Exception("Pilih salah satu tujuan unit pengiriman (AP atau UP).");
        }

        $pembuat_upi = $_SESSION['UnitUpi'] ?? $_SESSION['KodeUpi'] ?? '56';
        if (empty($pembuat_upi)) {
            throw new Exception("Sesi Unit UPI tidak ditemukan. Silakan login ulang.");
        }

        $pembuat_up = $_SESSION['UnitUp'] ?? null; 
        $pembuat_ap = $_SESSION['UnitAp'] ?? null; 

        $prefiks_no = !empty($pembuat_up) ? str_pad($pembuat_up, 5, '0', STR_PAD_RIGHT) : (!empty($pembuat_ap) ? str_pad($pembuat_ap, 5, '0', STR_PAD_RIGHT) : str_pad($pembuat_upi, 5, '0', STR_PAD_RIGHT));
        $no_formulir_awal = $prefiks_no . '001' . $tgl_format . '-F.B';

        $query_form = "INSERT INTO formulir_pengiriman (
                            NoFormKirim, TglFormulir, NamaAkun, 
                            UnitUp, UnitAp, UnitUpi, 
                            KodeUpTujuan, KodeApTujuan, KodeUpiTujuan, 
                            StatusData
                       ) VALUES (
                            :no_form, :tgl, :akun, 
                            :p_up, :p_ap, :p_upi, 
                            :t_up, :t_ap, :t_upi, 
                            'TIDAK'
                       )";
        
        $stmt_form = $conn->prepare($query_form);
        $stmt_form->execute([
            ':no_form' => $no_formulir_awal,
            ':tgl'     => $tgl_form,
            ':akun'    => $nama_akun,
            ':p_up'    => $pembuat_up,
            ':p_ap'    => $pembuat_ap,
            ':p_upi'   => $pembuat_upi,
            ':t_up'    => $up_tujuan,
            ':t_ap'    => $ap_tujuan,
            ':t_upi'   => $pembuat_upi
        ]);

        // Ambil nomor aktual yang dihasilkan trigger BEFORE INSERT
        $stmt_actual = $conn->prepare("SELECT NoFormKirim FROM formulir_pengiriman WHERE NamaAkun = :akun AND UnitUpi = :upi ORDER BY WaktuData DESC, NoFormKirim DESC LIMIT 1");
        $stmt_actual->execute([':akun' => $nama_akun, ':upi' => $pembuat_upi]);
        $no_formulir = $stmt_actual->fetchColumn() ?: $no_formulir_awal;

        $_SESSION['swal_alert'] = [
            'icon'  => 'success',
            'title' => 'Draft Pengiriman Dibuat',
            'text'  => "Formulir pengiriman $no_formulir siap diisi muatan perangkat."
        ];
        
        header("Location: ../../index.php?page=pengadaan&menu=pengiriman&view=detail&no_form=" . urlencode($no_formulir));
        exit;
    }

    // AKSI 2: TAMBAH ITEM KE KERANJANG
    if ($action === 'add_item' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $no_formulir = $_POST['no_formulir'] ?? '';
        $metode = $_POST['metode'] ?? 'manual';
        
        $user_ap = $_SESSION['UnitAp'] ?? '';
        $is_ap_role = ($kode_hak === 'AM.AP');

        if ($is_ap_role) {
            $stmt_check = $conn->prepare("SELECT NoRef FROM master_barang WHERE NoRef = :noref AND UnitAp = :ap AND (UnitUp IS NULL OR UnitUp = '')");
        } else {
            $stmt_check = $conn->prepare("SELECT NoRef FROM master_barang WHERE NoRef = :noref AND (UnitAp IS NULL OR UnitAp = '') AND (UnitUp IS NULL OR UnitUp = '')");
        }
        
        $stmt_check_cart = $conn->prepare("SELECT d.NoRef FROM formulir_pengiriman_detil d JOIN formulir_pengiriman f ON d.NoFormKirim = f.NoFormKirim WHERE d.NoRef = :noref AND f.NoFormKirim NOT IN (SELECT NoFormKirim FROM formulir_penerimaan)");

        $conn->beginTransaction();
        $query_detil = "INSERT INTO formulir_pengiriman_detil (NoFormKirim, NoRef, StikerQC, CacatFisik) 
                        VALUES (:no_form, :noref, :qc, :cacat)";
        $stmt_detil = $conn->prepare($query_detil);

        $error_msgs = [];
        $added_count = 0;

        if ($metode === 'excel' && isset($_FILES['file_excel']['tmp_name'])) {
            $file = $_FILES['file_excel']['tmp_name'];
            if (($handle = fopen($file, "r")) !== FALSE) {
                fgetcsv($handle, 1000, ";"); 
                while (($row = fgetcsv($handle, 1000, ";")) !== FALSE) {
                    $no_ref = trim($row[0] ?? '');
                    $qc     = strtoupper(trim($row[1] ?? 'ADA'));
                    $cacat  = strtoupper(trim($row[2] ?? 'TIDAK'));

                    if (empty($no_ref)) continue;

                    if ($is_ap_role) {
                        $stmt_check->execute([':noref' => $no_ref, ':ap' => $user_ap]);
                    } else {
                        $stmt_check->execute([':noref' => $no_ref]);
                    }

                    if ($stmt_check->rowCount() === 0) {
                        $error_msgs[] = "$no_ref (Tidak ada di stok unit Anda)";
                        continue;
                    }
                    
                    $stmt_check_cart->execute([':noref' => $no_ref]);
                    if ($stmt_check_cart->rowCount() > 0) {
                        $error_msgs[] = "$no_ref (Sedang dalam proses pengiriman lain)";
                        continue;
                    }

                    if (empty($no_formulir)) {
                        throw new Exception("Nomor Formulir pengiriman kosong.");
                    }

                    $stmt_detil->execute([
                        ':no_form' => $no_formulir,
                        ':noref'   => $no_ref,
                        ':qc'      => $qc,
                        ':cacat'   => $cacat
                    ]);
                    $added_count++;
                }
                fclose($handle);
            }
        } elseif ($metode === 'manual') {
            $no_ref = trim($_POST['no_ref'] ?? '');
            $qc     = strtoupper(trim($_POST['stiker_qc'] ?? 'ADA'));
            $cacat  = strtoupper(trim($_POST['cacat_fisik'] ?? 'TIDAK'));

            if (!empty($no_ref)) {
                if ($is_ap_role) {
                    $stmt_check->execute([':noref' => $no_ref, ':ap' => $user_ap]);
                } else {
                    $stmt_check->execute([':noref' => $no_ref]);
                }

                if ($stmt_check->rowCount() === 0) {
                    throw new Exception("Barang $no_ref tidak ditemukan di stok unit gudang Anda.");
                }
                
                $stmt_check_cart->execute([':noref' => $no_ref]);
                if ($stmt_check_cart->rowCount() > 0) {
                    throw new Exception("Barang $no_ref sedang dalam proses pengiriman lain.");
                }

                $stmt_detil->execute([
                    ':no_form' => $no_formulir,
                    ':noref'   => $no_ref,
                    ':qc'      => $qc,
                    ':cacat'   => $cacat
                ]);
                $added_count++;
            }
        }
        
        $conn->commit();
        
        if (!empty($error_msgs)) {
            $_SESSION['swal_alert'] = [
                'icon'  => 'warning',
                'title' => 'Sebagian Muatan Dilewati',
                'text'  => "$added_count perangkat berhasil ditambahkan. Gagal: " . implode(", ", $error_msgs)
            ];
        } else {
            $_SESSION['swal_alert'] = [
                'icon'  => 'success',
                'title' => 'Muatan Ditambahkan',
                'text'  => "$added_count perangkat berhasil masuk ke daftar pengiriman."
            ];
        }
        
        header("Location: ../../index.php?page=pengadaan&menu=pengiriman&view=detail&no_form=" . urlencode($no_formulir));
        exit;
    }

    else if ($action === 'delete_item') {
        $no_formulir = trim($_POST['no_formulir'] ?? '');
        $no_ref      = trim($_POST['no_ref'] ?? '');

        if (!empty($no_formulir) && !empty($no_ref)) {
            $stmt = $conn->prepare("DELETE FROM formulir_pengiriman_detil WHERE NoFormKirim = :no_form AND NoRef = :no_ref");
            $stmt->execute([':no_form' => $no_formulir, ':no_ref' => $no_ref]);
            $_SESSION['swal_alert'] = [
                'icon'  => 'success',
                'title' => 'Item Dihapus',
                'text'  => "Perangkat $no_ref dikeluarkan dari truk pengiriman."
            ];
        }
        header("Location: ../../index.php?page=pengadaan&menu=pengiriman&view=detail&no_form=" . urlencode($no_formulir));
        exit;
    }

    else if ($action === 'reset_list') {
        $no_formulir = trim($_POST['no_formulir'] ?? '');

        if (!empty($no_formulir)) {
            $stmt = $conn->prepare("DELETE FROM formulir_pengiriman_detil WHERE NoFormKirim = :no_form");
            $stmt->execute([':no_form' => $no_formulir]);
            $_SESSION['swal_alert'] = [
                'icon'  => 'success',
                'title' => 'Muatan Direset',
                'text'  => 'Seluruh daftar muatan pengiriman berhasil dikosongkan.'
            ];
        }
        header("Location: ../../index.php?page=pengadaan&menu=pengiriman&view=detail&no_form=" . urlencode($no_formulir));
        exit;
    }

    else if ($action === 'delete_draft') {
        $no_formulir = trim($_POST['no_formulir'] ?? '');

        if (!empty($no_formulir)) {
            $conn->beginTransaction();
            
            $stmt_detil = $conn->prepare("DELETE FROM formulir_pengiriman_detil WHERE NoFormKirim = :no_form");
            $stmt_detil->execute([':no_form' => $no_formulir]);

            $stmt_main = $conn->prepare("DELETE FROM formulir_pengiriman WHERE NoFormKirim = :no_form AND StatusData = 'TIDAK'");
            $stmt_main->execute([':no_form' => $no_formulir]);

            $conn->commit();
            $_SESSION['swal_alert'] = [
                'icon'  => 'success',
                'title' => 'Draft Dihapus',
                'text'  => "Draft pengiriman $no_formulir berhasil dihapus."
            ];
        }
        header("Location: ../../index.php?page=pengadaan&menu=pengiriman&view=daftar");
        exit;
    }

    else if ($action === 'execute_form' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $no_formulir = trim($_POST['no_formulir'] ?? '');
        if ($no_formulir === '') {
            throw new Exception("Nomor formulir pengiriman tidak ditemukan.");
        }

        // Pastikan minimal ada 1 item sebelum finalisasi
        $stmt_cek_item = $conn->prepare("SELECT COUNT(*) FROM formulir_pengiriman_detil WHERE NoFormKirim = :no_form");
        $stmt_cek_item->execute([':no_form' => $no_formulir]);
        if ((int)$stmt_cek_item->fetchColumn() === 0) {
            throw new Exception("Daftar muatan pengiriman masih kosong. Tambahkan minimal 1 perangkat sebelum finalisasi.");
        }
        
        $stmt_update = $conn->prepare("UPDATE formulir_pengiriman SET StatusData = 'AKTIF' WHERE NoFormKirim = :no_form");
        $stmt_update->execute([':no_form' => $no_formulir]);

        // Kirim 2 email notifikasi (teks pemberitahuan + PDF formulir pengiriman) ke unit tujuan
        $notif = kirimNotifPengirimanBarang($conn, $no_formulir);
        $info_notif = $notif['status']
            ? " {$notif['message']}"
            : " (Catatan notifikasi email: {$notif['message']})";

        $_SESSION['swal_alert'] = [
            'icon'  => $notif['status'] ? 'success' : 'warning',
            'title' => 'Pengiriman Dieksekusi',
            'text'  => "Formulir $no_formulir telah berstatus Final dan sedang dalam perjalanan ke unit tujuan." . $info_notif
        ];
        
        header("Location: ../../index.php?page=pengadaan&menu=pengiriman&view=daftar");
        exit;
    }

} catch (\Throwable $e) {
    if (isset($conn) && $conn->inTransaction()) {
        $conn->rollBack();
    }
    $_SESSION['swal_alert'] = [
        'icon'  => 'error',
        'title' => 'Gagal Memproses Pengiriman',
        'text'  => $e->getMessage()
    ];
    $redirect_url = !empty($_POST['no_formulir']) 
        ? "../../index.php?page=pengadaan&menu=pengiriman&view=detail&no_form=" . urlencode($_POST['no_formulir'])
        : "../../index.php?page=pengadaan&menu=pengiriman&view=daftar";
    header("Location: " . $redirect_url);
    exit;
}
?>