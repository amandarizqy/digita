<?php
session_start();
require_once '../../config/database.php';
require_once '../../functions/pengadaan_notif_helper.php';

$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$kode_hak = $_SESSION['KodeHak'] ?? '';
$allowed_roles = ['TL.AP', 'TL.UP', 'SA.KP']; 
if (!isset($_SESSION['NamaAkun']) || !in_array($kode_hak, $allowed_roles)) {
    $_SESSION['swal_alert'] = [
        'icon'  => 'error',
        'title' => 'Akses ditolak',
        'text'  => 'Anda tidak memiliki otoritas untuk memproses penerimaan barang.'
    ];
    header("Location: ../../index.php?page=pengadaan");
    exit;
}

$action = $_GET['action'] ?? '';
$nama_akun = $_SESSION['NamaAkun'] ?? 'System';
$unit_upi  = $_SESSION['UnitUpi'] ?? '56';
$unit_ap   = $_SESSION['UnitAp'] ?? '';
$unit_up   = $_SESSION['UnitUp'] ?? '';

try {
    if ($action === 'terima_barang' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $no_form_kirim = trim($_POST['no_pengiriman'] ?? ($_POST['no_form'] ?? ''));
        
        if (empty($no_form_kirim)) {
            throw new Exception("Nomor pengiriman (NoFormKirim) kosong.");
        }

        $item_refs = $_POST['item_ref'] ?? [];
        if (empty($item_refs)) {
            throw new Exception("Tidak ada item barang yang dipilih.");
        }

        $tgl_terima = date('Y-m-d'); 
        $tgl_format = date('Ymd'); 

        // 1. Ambil informasi tujuan dari formulir pengiriman
        $stmt_cek = $conn->prepare("SELECT KodeApTujuan, KodeUpTujuan, KodeUpiTujuan FROM formulir_pengiriman WHERE NoFormKirim = ?");
        $stmt_cek->execute([$no_form_kirim]);
        $tujuan = $stmt_cek->fetch(PDO::FETCH_ASSOC);

        $target_ap  = !empty($tujuan['KodeApTujuan']) ? $tujuan['KodeApTujuan'] : null;
        $target_up  = !empty($tujuan['KodeUpTujuan']) ? $tujuan['KodeUpTujuan'] : null;
        $target_upi = !empty($tujuan['KodeUpiTujuan']) ? $tujuan['KodeUpiTujuan'] : $unit_upi;

        $kode_unit = !empty($target_up) ? str_pad($target_up, 5, '0', STR_PAD_RIGHT) : (!empty($target_ap) ? str_pad($target_ap, 5, '0', STR_PAD_RIGHT) : str_pad($target_upi, 5, '0', STR_PAD_RIGHT));
        $no_penerimaan_awal = $kode_unit . '001' . $tgl_format . '-F.C';

        $conn->beginTransaction();

        // 2. Insert Header Penerimaan (NoFormulir akan diset oleh trigger BEFORE INSERT di database)
        $stmt_form = $conn->prepare("INSERT INTO formulir_penerimaan (NoFormulir, TglFormulir, NoFormKirim, NamaAkun, UnitUp, UnitAp, UnitUpi, StatusData) 
                                     VALUES (?, ?, ?, ?, ?, ?, ?, 'AKTIF')");
        $stmt_form->execute([
            $no_penerimaan_awal,
            $tgl_terima,
            $no_form_kirim,
            $nama_akun,
            $target_up,
            $target_ap,
            $target_upi
        ]);

        // Ambil NoFormulir aktual hasil trigger berdasarkan NoFormKirim
        $stmt_actual = $conn->prepare("SELECT NoFormulir FROM formulir_penerimaan WHERE NoFormKirim = ? ORDER BY WaktuData DESC LIMIT 1");
        $stmt_actual->execute([$no_form_kirim]);
        $no_penerimaan = $stmt_actual->fetchColumn() ?: $no_penerimaan_awal;

        // 3. Insert Detail Penerimaan & Update Lokasi Master Barang
        $qc_states    = $_POST['qc'] ?? [];
        $cacat_states = $_POST['cacat'] ?? [];

        $stmt_detil = $conn->prepare("INSERT INTO formulir_penerimaan_detil (NoFormulir, NoRef, StikerQC, CacatFisik) VALUES (?, ?, ?, ?)");
        
        $stmt_update_barang = $conn->prepare("
            UPDATE master_barang b 
            SET 
                b.UnitAp = COALESCE(:target_ap, (SELECT u.UnitAp FROM master_up u WHERE u.UnitUp = :target_up), b.UnitAp), 
                b.UnitUp = :target_up, 
                b.UnitUpi = :target_upi 
            WHERE b.NoRef = :noref
        ");

        foreach ($item_refs as $no_ref) {
            $no_ref = trim($no_ref);
            if (empty($no_ref)) continue;

            $qc_final    = $qc_states[$no_ref] ?? 'ADA';
            $cacat_final = $cacat_states[$no_ref] ?? 'TIDAK';

            $stmt_detil->execute([
                $no_penerimaan,
                $no_ref,
                $qc_final,
                $cacat_final
            ]);

            $stmt_update_barang->execute([
                ':target_ap'  => $target_ap,
                ':target_up'  => $target_up,
                ':target_upi' => $target_upi,
                ':noref'      => $no_ref
            ]);
        }

        $conn->commit();

        // Kirim 2 email laporan penerimaan barang beserta PDF ke pembuat formulir pengiriman
        $notif = kirimNotifPenerimaanBarang($conn, $no_penerimaan);
        $info_notif = $notif['status']
            ? " {$notif['message']}"
            : " (Catatan notifikasi email: {$notif['message']})";

        $_SESSION['swal_alert'] = [
            'icon'  => $notif['status'] ? 'success' : 'warning',
            'title' => 'Barang Diterima',
            'text'  => "Berita acara penerimaan ($no_penerimaan) berhasil disimpan dan stok unit diperbarui." . $info_notif
        ];
        header("Location: ../../index.php?page=pengadaan&menu=penerimaan&view=daftar");
        exit;
    }

} catch (\Throwable $e) {
    if (isset($conn) && $conn->inTransaction()) { $conn->rollBack(); }
    $_SESSION['swal_alert'] = [
        'icon'  => 'error',
        'title' => 'Gagal Memproses Penerimaan',
        'text'  => $e->getMessage()
    ];
    header("Location: ../../index.php?page=pengadaan&menu=penerimaan&view=daftar");
    exit;
}
?>