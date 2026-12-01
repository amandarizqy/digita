<?php
session_start();
require_once '../../config/database.php';
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$kode_hak = $_SESSION['KodeHak'] ?? '';
$allowed_roles = ['TL.AP', 'TL.UP', 'SA.KP']; 
if (!isset($_SESSION['NamaAkun']) || !in_array($kode_hak, $allowed_roles)) {
    $_SESSION['swal_alert'] = [
        'icon'  => 'error',
        'title' => 'Akses ditolak',
        'text'  => 'Anda tidak memiliki wewenang untuk memproses data kartu.'
    ];
    header("Location: ../../index.php?page=pengadaan");
    exit;
}

$action = $_GET['action'] ?? '';
$unit_upi         = $_SESSION['UnitUpi'] ?? '';
$unit_ap_session  = $_SESSION['UnitAp'] ?? '';
$unit_up_session  = $_SESSION['UnitUp'] ?? '';

$final_ap = null;
$final_up = null;

if ($kode_hak === 'TL.UP') {
    $final_up = !empty($unit_up_session) ? $unit_up_session : null;
    $final_ap = null; 
} elseif ($kode_hak === 'TL.AP') {
    $final_ap = !empty($unit_ap_session) ? $unit_ap_session : null;
    $final_up = null;
} elseif ($kode_hak === 'SA.KP') {
    $final_ap = !empty($unit_ap_session) ? $unit_ap_session : null;
    $final_up = !empty($unit_up_session) ? $unit_up_session : null;
}

/**
 * Normalisasi nomor telepon Indonesia menjadi format standar +628xxxx
 * - 08xxxx   -> +628xxxx
 * - 8xxxx    -> +628xxxx
 * - 628xxxx  -> +628xxxx
 * - +628xxxx -> +628xxxx
 */
function normalisasiNomorKontak(string $nomor): string {
    // Sisakan hanya angka dan tanda '+' di awal
    $bersih = preg_replace('/[^0-9+]/', '', trim($nomor));
    if ($bersih === '') {
        return '';
    }

    // Hilangkan semua tanda '+' di awal terlebih dahulu (antisipasi input ++628xxx)
    $angka = ltrim($bersih, '+');

    if (strpos($angka, '62') === 0) {
        return '+' . $angka;
    }
    if (strpos($angka, '0') === 0) {
        return '+62' . substr($angka, 1);
    }
    return '+62' . $angka;
}

/**
 * Helper generator NoTrx (char(12)) unik untuk tabel transaksi_pulsa
 * Format: P + YYMMDD (6 digit) + 5 digit urutan harian (Total 12 karakter)
 */
function generateNoTrxPulsa(PDO $conn, string $tgl_trx): string {
    $prefix = 'P' . date('ymd', strtotime($tgl_trx));
    $stmt = $conn->prepare("SELECT MAX(CAST(RIGHT(NoTrx, 5) AS UNSIGNED)) FROM transaksi_pulsa WHERE NoTrx LIKE :prefix");
    $stmt->execute([':prefix' => $prefix . '%']);
    $last_seq = (int) $stmt->fetchColumn();
    return $prefix . str_pad($last_seq + 1, 5, '0', STR_PAD_LEFT);
}

try {
    $conn->beginTransaction();

    // -----------------------------------------
    // PROSES AKTIVASI PERDANA
    // -----------------------------------------
    if ($action === 'aktivasi' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $metode = $_POST['metode'] ?? 'manual';
        
        $query_insert = "INSERT INTO master_nomor (SimId, KodeProduk, KodeProvider, NomorAkun, JenisProduk, TglAktifasi, KodeUp, KodeAp, KodeUpi, StatusData) 
                         VALUES (:simid, :produk, :provider, :akun, :jenis, :tgl, :up, :ap, :upi, 'AKTIF')
                         ON DUPLICATE KEY UPDATE NomorAkun = :akun, TglAktifasi = :tgl, StatusData = 'AKTIF'";
        $stmt = $conn->prepare($query_insert);
        $count = 0;

        if ($metode === 'excel' && isset($_FILES['file_excel']['tmp_name'])) {
            $file = $_FILES['file_excel']['tmp_name'];
            if (($handle = fopen($file, "r")) !== FALSE) {
                fgetcsv($handle, 1000, ";");
                while (($row = fgetcsv($handle, 1000, ";")) !== FALSE) {
                    $simid    = trim($row[0] ?? '');
                    $akun     = normalisasiNomorKontak($row[1] ?? '');
                    $provider = (int)($row[2] ?? 0);
                    $produk   = (int)($row[3] ?? 0);
                    $jenis    = strtoupper(trim($row[4] ?? 'PRABAYAR'));
                    $tgl      = trim($row[5] ?? date('Y-m-d'));

                    if (empty($simid)) continue;

                    $stmt->execute([
                        ':simid' => $simid, ':produk' => $produk, ':provider' => $provider, 
                        ':akun' => $akun, ':jenis' => $jenis, ':tgl' => $tgl,
                        ':up' => $final_up, ':ap' => $final_ap, ':upi' => $unit_upi
                    ]);
                    $count++;
                }
                fclose($handle);
            }
        } elseif ($metode === 'manual') {
            $akun_normal = normalisasiNomorKontak($_POST['nomor_akun'] ?? '');
            $stmt->execute([
                ':simid'    => trim($_POST['sim_id']),
                ':produk'   => $_POST['kode_produk'],
                ':provider' => $_POST['kode_provider'],
                ':akun'     => $akun_normal,
                ':jenis'    => $_POST['jenis_produk'],
                ':tgl'      => $_POST['tgl_aktifasi'],
                ':up'       => $final_up, 
                ':ap'       => $final_ap, 
                ':upi'      => $unit_upi
            ]);
            $count++;
        }
        
        $conn->commit();
        $_SESSION['swal_alert'] = [
            'icon'  => 'success',
            'title' => 'Aktivasi Berhasil',
            'text'  => "$count kartu perdana berhasil diaktivasi."
        ];
        header("Location: ../../index.php?page=pengadaan&menu=kartu&sub=aktivasi&view=daftar");
        exit;
    }

    // -----------------------------------------
    // PROSES ISI PULSA
    // -----------------------------------------
    if ($action === 'pulsa' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $metode = $_POST['metode'] ?? 'manual';
        
        $query_update = "UPDATE master_nomor SET JumlahKredit = :nominal, TglPulsaTerakhir = :tgl WHERE SimId = :simid";
        $stmt = $conn->prepare($query_update);

        $query_log = "INSERT INTO transaksi_pulsa (NoTrx, TglTrx, SimId, IsiKredit, JumlahKredit, NamaAkun, KodeUp, KodeAp, KodeUpi, StatusData) 
                      VALUES (:notrx, :tgl, :simid, :isikredit, :nominal, :akun, :up, :ap, :upi, 'AKTIF')";
        $stmt_log = $conn->prepare($query_log);

        $nama_akun = $_SESSION['NamaAkun'] ?? 'System';
        $unit_upi  = $_SESSION['UnitUpi'] ?? '56';
        $unit_ap   = !empty($_SESSION['UnitAp']) ? $_SESSION['UnitAp'] : null;
        $unit_up   = !empty($_SESSION['UnitUp']) ? $_SESSION['UnitUp'] : null;
        $count     = 0;

        if ($metode === 'excel' && isset($_FILES['file_excel']['tmp_name'])) {
            $file = $_FILES['file_excel']['tmp_name'];
            if (($handle = fopen($file, "r")) !== FALSE) {
                fgetcsv($handle, 1000, ";");
                while (($row = fgetcsv($handle, 1000, ";")) !== FALSE) {
                    $simid   = trim($row[0] ?? '');
                    $nominal = (int) preg_replace('/[^0-9]/', '', $row[1] ?? '0');
                    $tgl     = trim($row[2] ?? date('Y-m-d'));

                    if (empty($simid)) continue;

                    $no_trx = generateNoTrxPulsa($conn, $tgl);

                    $stmt->execute([':nominal' => $nominal, ':tgl' => $tgl, ':simid' => $simid]);
                    $stmt_log->execute([
                        ':notrx'     => $no_trx,
                        ':tgl'       => $tgl,
                        ':simid'     => $simid,
                        ':isikredit' => $nominal,
                        ':nominal'   => $nominal,
                        ':akun'      => $nama_akun,
                        ':up'        => $unit_up,
                        ':ap'        => $unit_ap,
                        ':upi'       => $unit_upi
                    ]);
                    $count++;
                }
                fclose($handle);
            }
        } elseif ($metode === 'manual') {
            $nominal = (int) preg_replace('/[^0-9]/', '', $_POST['nominal']);
            $tgl     = $_POST['tgl_isi'];
            $simid   = trim($_POST['sim_id']);
            $no_trx  = generateNoTrxPulsa($conn, $tgl);

            $stmt->execute([
                ':nominal' => $nominal,
                ':tgl'     => $tgl,
                ':simid'   => $simid
            ]);

            $stmt_log->execute([
                ':notrx'     => $no_trx,
                ':tgl'       => $tgl,
                ':simid'     => $simid,
                ':isikredit' => $nominal,
                ':nominal'   => $nominal,
                ':akun'      => $nama_akun,
                ':up'        => $unit_up,
                ':ap'        => $unit_ap,
                ':upi'       => $unit_upi
            ]);
            $count++;
        }
        
        $conn->commit();
        $_SESSION['swal_alert'] = [
            'icon'  => 'success',
            'title' => 'Isi Pulsa Berhasil',
            'text'  => "Transaksi pulsa untuk $count kartu berhasil dicatat."
        ];
        header("Location: ../../index.php?page=pengadaan&menu=kartu&sub=pulsa&view=daftar");
        exit;
    }

} catch (Exception $e) {
    if ($conn->inTransaction()) {
        $conn->rollBack();
    }
    $_SESSION['swal_alert'] = [
        'icon'  => 'error',
        'title' => 'Gagal Memproses Data Kartu',
        'text'  => $e->getMessage()
    ];
    $sub_redirect = ($action === 'pulsa') ? 'pulsa' : 'aktivasi';
    header("Location: ../../index.php?page=pengadaan&menu=kartu&sub=" . $sub_redirect . "&view=daftar");
    exit;
}
?>