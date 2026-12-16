<?php
// modules/perencanaan/proses_risiko.php

// Mencegah error path helper
$helper_path = __DIR__ . '/../../functions/risiko_helper.php';
if (file_exists($helper_path)) {
    require_once $helper_path;
}

$pesan_sukses = "";
$pesan_error  = "";

// ==========================================
// PERIODE YANG DIPROSES (RENTANG BULAN)
// ==========================================
// Periode kini berupa rentang tagihan YYYYMM s/d YYYYMM (default: Jan-Des tahun berjalan),
// dipilih di header lewat pr_rentang(). Tagihan yang dihitung = ThBlRek di dalam rentang itu.
// Kolom `Periode` di kategorisasi_risiko = CHAR(6) YYYYMM (Primary Key bersama IdPel) berisi bulan TERAKHIR
// rentang (mis. 202407 s/d 202501 => Periode '202501'). Rentang maksimal 12 bulan, boleh lintas tahun.
// PeriodeAwal / PeriodeAkhir (DATE) mencatat batas rentang: tanggal 1 bulan awal s/d tanggal terakhir bulan akhir.
$rentang        = pr_rentang();
$periode_filter = $rentang['periode'];      // YYYYMM (kunci Periode)
$tgl_awal       = $rentang['tgl_awal'];     // mis. 2025-01-01
$tgl_akhir      = $rentang['tgl_akhir'];    // mis. 2025-12-31
$bln_dari       = $rentang['dari'];
$bln_sampai     = $rentang['sampai'];
$pesan_info     = $rentang['pesan'];          // terisi bila rentang > 12 bulan (proses diblokir)

// Daftar pelanggan HANYA dimuat setelah tombol "Tampilkan" ditekan (?tampil=1), agar halaman cepat terbuka.
$tampil = ($_GET['tampil'] ?? '') === '1';

// ==========================================
// 1. UNIT PENGGUNA (SESSION) + HIERARKI WILAYAH
// Sumber: UPI = master_upi (dari session), AP = master_ap, UP = master_up.
// ==========================================
// Hierarki: UPI (tertinggi) -> AP -> UP (terendah).
// - UnitUpi pengguna WAJIB ada; semua data dibatasi ke UPI ini.
// - Pengguna memilih UnitAp dahulu, lalu UnitUp yang datanya ingin diproses.
// - Jika akun pengguna sudah terikat ke AP / UP tertentu, pilihan dikunci ke nilai itu.
$namaAkun = $_SESSION['NamaAkun'] ?? '';
$unitUp   = NULL;
$unitAp   = NULL;
$unitUpi  = NULL;

if (!empty($namaAkun)) {
    try {
        $stmt_user = $conn->prepare("SELECT UnitUp, UnitAp, UnitUpi FROM master_pengguna WHERE NamaAkun = ?");
        $stmt_user->execute([$namaAkun]);
        $user_data = $stmt_user->fetch(PDO::FETCH_ASSOC);

        if ($user_data) {
            $unitUp  = $user_data['UnitUp']  ?: NULL;
            $unitAp  = $user_data['UnitAp']  ?: NULL;
            $unitUpi = $user_data['UnitUpi'] ?: NULL;
        }
    } catch (PDOException $e) {
        $pesan_error = "Gagal memuat unit session";
    }
}

if (empty($unitUpi)) {
    $pesan_error = trim($pesan_error . " Akun Anda belum memiliki Unit UPI, sehingga data tidak dapat ditampilkan/diproses.");
}

// Pilihan wilayah dari form (POST didahulukan, lalu GET)
$sel_ap = trim((string) ($_POST['unit_ap'] ?? $_GET['unit_ap'] ?? ''));
$sel_up = trim((string) ($_POST['unit_up'] ?? $_GET['unit_up'] ?? ''));

$ap_terkunci = !empty($unitAp);
$up_terkunci = !empty($unitUp);
if ($ap_terkunci) $sel_ap = $unitAp;
if ($up_terkunci) $sel_up = $unitUp;

// Daftar pilihan AP & UP (dari master_ap & master_up, dibatasi UPI pengguna).
// Bentuk: [kode => SingkatanNama]. Kode tetap dipakai untuk filter/nilai form,
// sedangkan SingkatanNama hanya untuk tampilan.
$opsi_ap  = [];
$opsi_up  = [];
$nama_upi = $unitUpi;
if (!empty($unitUpi)) {
    try {
        // Nama singkat UPI (master_upi)
        $stmt_nu = $conn->prepare("SELECT COALESCE(NULLIF(SingkatanNama, ''), UnitUpi) FROM master_upi WHERE UnitUpi = ?");
        $stmt_nu->execute([$unitUpi]);
        $nama_upi = $stmt_nu->fetchColumn() ?: $unitUpi;

        // AP: dari master_ap (AKTIF), hanya yang berada di bawah UPI pengguna
        $sql_ap = "SELECT UnitAp, COALESCE(NULLIF(SingkatanNama, ''), UnitAp) AS Nama
                   FROM master_ap WHERE UnitUpi = :upi AND StatusData = 'AKTIF'";
        $prm_ap = [':upi' => $unitUpi];
        if ($ap_terkunci) { $sql_ap .= " AND UnitAp = :ap"; $prm_ap[':ap'] = $unitAp; }
        $stmt_ap = $conn->prepare($sql_ap . " ORDER BY UnitAp");
        $stmt_ap->execute($prm_ap);
        $opsi_ap = $stmt_ap->fetchAll(PDO::FETCH_KEY_PAIR);

        // AP yang dipilih harus valid di bawah UPI ini
        if ($sel_ap !== '' && !isset($opsi_ap[$sel_ap])) {
            $sel_ap = '';
            $sel_up = '';
        }

        if ($sel_ap !== '') {
            // UP: dari master_up (AKTIF), hanya yang berada di bawah AP terpilih
            $sql_up = "SELECT UnitUp, COALESCE(NULLIF(SingkatanNama, ''), UnitUp) AS Nama
                       FROM master_up WHERE UnitAp = :ap AND StatusData = 'AKTIF'";
            $prm_up = [':ap' => $sel_ap];
            if ($up_terkunci) { $sql_up .= " AND UnitUp = :up"; $prm_up[':up'] = $unitUp; }
            $stmt_up = $conn->prepare($sql_up . " ORDER BY UnitUp");
            $stmt_up->execute($prm_up);
            $opsi_up = $stmt_up->fetchAll(PDO::FETCH_KEY_PAIR);
        }

        // UP yang dipilih harus valid di bawah AP ini
        if ($sel_up !== '' && !isset($opsi_up[$sel_up])) {
            $sel_up = '';
        }
    } catch (PDOException $e) {
        $pesan_error = trim($pesan_error . " Gagal memuat daftar unit");
    }
}

// Label wilayah untuk pesan/konfirmasi (memakai SingkatanNama)
$nama_ap = $sel_ap !== '' ? ($opsi_ap[$sel_ap] ?? $sel_ap) : '';
$nama_up = $sel_up !== '' ? ($opsi_up[$sel_up] ?? $sel_up) : '';
$scope_label = ($nama_upi ?: '-')
             . ($nama_ap !== '' ? ' › ' . $nama_ap : '')
             . ($nama_up !== '' ? ' › ' . $nama_up : '');

// Sumber unit per pelanggan: tetap diambil dari pelunasan_ap2t (bukan dil.UnitUp/UnitAp/UnitUpi,
// karena unit di DIL bisa berbeda/kosong untuk data hasil import Excel). SENGAJA tanpa filter periode, supaya daftar
// pelanggan tetap muncul di wilayahnya walau periode yang dipilih belum punya tagihan
// (pemrosesan tetap hanya memakai tagihan periode terpilih).
$unit_map = "(SELECT IdPel, MAX(UnitUp) AS UnitUp, MAX(UnitAp) AS UnitAp, MAX(UnitUpi) AS UnitUpi
              FROM pelunasan_ap2t GROUP BY IdPel)";

// Pembangun kondisi SQL wilayah (alias tabel yang memuat kolom UnitUpi/UnitAp/UnitUp
// disesuaikan pemanggil)
$build_scope = function (string $a) use ($unitUpi, $sel_ap, $sel_up) {
    if (empty($unitUpi)) return ['1 = 0', []];
    $c = ["$a.UnitUpi = :s_upi"];
    $p = [':s_upi' => $unitUpi];
    if ($sel_ap !== '') { $c[] = "$a.UnitAp = :s_ap"; $p[':s_ap'] = $sel_ap; }
    if ($sel_up !== '') { $c[] = "$a.UnitUp = :s_up"; $p[':s_up'] = $sel_up; }
    return [implode(' AND ', $c), $p];
};

// Ambil unit pelanggan jika ia berada di dalam UPI pengguna (guard aksi per-baris).
// Sumber murni pelunasan_ap2t: pelanggan cukup punya tagihan (periode mana pun) di UPI ini.
// TIDAK lagi mensyaratkan pelanggan sudah ada di DIL (DIL diisi otomatis saat proses risiko).
$ambil_pelanggan_dalam_upi = function (string $idpel) use ($conn, $unitUpi) {
    if (empty($unitUpi) || $idpel === '') return false;
    $st = $conn->prepare("
        SELECT p.IdPel AS Idpel, p.UnitUp, p.UnitAp, p.UnitUpi
        FROM pelunasan_ap2t p
        WHERE p.IdPel = ? AND p.UnitUpi = ?
        LIMIT 1
    ");
    $st->execute([$idpel, $unitUpi]);
    return $st->fetch(PDO::FETCH_ASSOC);
};

// ==========================================
// LOGIKA CRUD: UPDATE POSISI SR (UPDATE)
// ==========================================
// CATATAN PENTING: PosisiSR HANYA berarti "apakah lokasi pelanggan ini saling
// tergantung/paralel dengan pelanggan lain" (0 = mandiri, 1 = tergantung).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_type']) && $_POST['action_type'] === 'update_sr') {
    $idpel_target = trim($_POST['idpel_target'] ?? '');
    $posisi_sr    = trim($_POST['posisi_sr'] ?? '0');

    if (!empty($idpel_target)) {
        try {
            $dil_row = $ambil_pelanggan_dalam_upi($idpel_target);
            if (!$dil_row) {
                throw new Exception("ID Pelanggan $idpel_target tidak ditemukan di wilayah UPI Anda.");
            }

            // Unit yang disimpan = unit pelanggan di DIL (bukan unit akun login)
            $sql_update_sr = "
                INSERT INTO kategorisasi_risiko (IdPel, Periode, PeriodeAwal, PeriodeAkhir, PosisiSR, UnitUp, UnitAp, UnitUpi)
                VALUES (:idpel, :periode, :tgl_awal, :tgl_akhir, :sr, :up, :ap, :upi)
                ON DUPLICATE KEY UPDATE PosisiSR = VALUES(PosisiSR)
            ";
            $stmt_sr = $conn->prepare($sql_update_sr);
            $stmt_sr->execute([
                ':idpel'   => $idpel_target,
                ':periode' => $periode_filter,
                ':tgl_awal'  => $tgl_awal,
                ':tgl_akhir' => $tgl_akhir,
                ':sr'      => $posisi_sr,
                ':up'      => $dil_row['UnitUp']  ?: NULL,
                ':ap'      => $dil_row['UnitAp']  ?: NULL,
                ':upi'     => $dil_row['UnitUpi'] ?: NULL
            ]);

            $status_txt   = ($posisi_sr === '1') ? 'Tergantung dengan Pelanggan Lain' : 'Tidak Tergantung (Mandiri)';
            $pesan_sukses = "Posisi SR untuk ID Pelanggan <strong>" . htmlspecialchars($idpel_target) . "</strong> (Periode $periode_filter) berhasil diperbaharui menjadi: <strong>$status_txt</strong>.";
        } catch (Exception $e) {
            $pesan_error = "Gagal merubah Posisi SR";
        }
    }
}

// ==========================================
// LOGIKA CRUD: HAPUS / RESET RISIKO (DELETE)
// ==========================================
if (isset($_GET['action_crud']) && $_GET['action_crud'] === 'hapus') {
    $idpel_hapus = trim($_GET['idpel'] ?? '');
    if (!empty($idpel_hapus)) {
        try {
            if (!$ambil_pelanggan_dalam_upi($idpel_hapus)) {
                throw new Exception("ID Pelanggan $idpel_hapus tidak ditemukan di wilayah UPI Anda.");
            }

            $conn->beginTransaction();

            // Hapus dari kategorisasi_risiko HANYA untuk periode yang sedang aktif diproses
            // (IdPel + Periode adalah composite primary key)
            $stmt_del = $conn->prepare("DELETE FROM kategorisasi_risiko WHERE IdPel = ? AND Periode = ?");
            $stmt_del->execute([$idpel_hapus, $periode_filter]);

            $conn->commit();
            $pesan_sukses = "Data kategorisasi risiko IDPel <strong>" . htmlspecialchars($idpel_hapus) . "</strong> (Periode $periode_filter) berhasil di-reset!";
        } catch (Exception $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            $pesan_error = "Gagal menghapus data";
        }
    }
}

// ==========================================
// SUMBER DATA INPUT "TAHUN SAMA"
// ==========================================
// Posisi SR & Level Kepentingan dianggap SUDAH ADA bila pelanggan punya baris kategorisasi_risiko dengan tahun yang sama
// (4 karakter pertama Periode = tahun bulan akhir rentang), apa pun bulannya: '2026', '202601', '202606', ...
// Bila ada beberapa, dipakai baris dengan Periode TERBARU yang Posisi SR & Kepentingan-nya lengkap.
// Mengembalikan [SQL tabel turunan alias ky (IdPel, PosisiSR, LevelKepentingan, UnitUp, UnitAp, UnitUpi), parameter].
// $scoped=true: hanya baris di wilayah terpilih (dipakai langkah penyalinan saat proses).
$sumber_tahun = function (bool $scoped = true) use ($build_scope, $rentang) {
    [$sc_sql, $sc_par] = $scoped ? $build_scope('z') : ['1=1', []];
    $sql = "(SELECT yy.IdPel, yy.PosisiSR, yy.LevelKepentingan, yy.UnitUp, yy.UnitAp, yy.UnitUpi
             FROM kategorisasi_risiko yy
             INNER JOIN (SELECT z.IdPel, MAX(z.Periode) AS pm
                         FROM kategorisasi_risiko z
                         WHERE z.Periode >= :th1 AND z.Periode < :th2
                           AND z.PosisiSR IS NOT NULL AND z.PosisiSR <> ''
                           AND z.LevelKepentingan IN ('RENDAH','MODERAT','TINGGI')
                           AND $sc_sql
                         GROUP BY z.IdPel) m ON m.IdPel = yy.IdPel AND m.pm = yy.Periode)";
    return [$sql, array_merge([':th1' => $rentang['tahun'], ':th2' => (string) ((int) $rentang['tahun'] + 1)], $sc_par)];
};

// ==========================================
// LOGIKA CRUD: KALKULASI PROSES RISIKO (CREATE / UPSERT) -- PER BATCH
// ==========================================
// Alur (agar tabel tidak terkunci lama):
//   1. Ambang P10/P70 + daftar IdPel yang memenuhi syarat dihitung LUAR transaksi (hanya baca).
//   2. IdPel dibagi per batch (500). Tiap batch = 1 transaksi pendek (DIL + upsert risiko) lalu langsung COMMIT,
//      jadi kunci baris dilepas tiap batch dan pengguna lain tidak menunggu seluruh proses.
//   3. Proses bersifat idempoten (upsert): bila terhenti di tengah, jalankan ulang untuk melanjutkan.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['proses_risiko']) || isset($_POST['proses_semua']))) {

    $is_proses_semua = isset($_POST['proses_semua']);
    $selected_idpel  = array_values(array_filter((array) ($_POST['idpel_list'] ?? []), 'is_scalar'));

    if (empty($unitUpi)) {
        $pesan_error = "Akun Anda belum memiliki Unit UPI, proses dibatalkan.";
    } elseif ($sel_ap === '') {
        $pesan_error = "Pilih <strong>Unit AP</strong> terlebih dahulu (UP boleh dikosongkan untuk memproses semua UP di AP tersebut).";
    } elseif (!$rentang['valid']) {
        $pesan_error = $rentang['pesan'];
    } elseif ($is_proses_semua || !empty($selected_idpel)) {
        $UKURAN_BATCH  = 500;
        $batch_total   = 0;
        $batch_selesai = 0;
        try {
            set_time_limit(300);
            ini_set('memory_limit', '512M');

            // 1. Threshold P10 & P70 dari populasi tagihan DI DALAM RENTANG (seluruh unit, agar ambang konsisten antar unit)
            $prm_rentang = [':bln_dari' => $bln_dari, ':bln_sampai' => $bln_sampai];

            $stmt_total = $conn->prepare("SELECT COUNT(DISTINCT IdPel) FROM pelunasan_ap2t WHERE ThBlRek BETWEEN :bln_dari AND :bln_sampai");
            $stmt_total->execute($prm_rentang);
            $total_populasi = (int) $stmt_total->fetchColumn();

            if ($total_populasi === 0) {
                throw new PrPesanException("Tidak ada data pelunasan_ap2t untuk rentang " . htmlspecialchars($rentang['label']) . "!");
            }

            $off_p10 = max(0, (int)floor($total_populasi * 0.10) - 1);
            $off_p70 = max(0, (int)floor($total_populasi * 0.70) - 1);

            $sql_pct = "
                SELECT SUM(COALESCE(RpTag, 0) + COALESCE(RpBK, 0)) AS total
                FROM pelunasan_ap2t
                WHERE ThBlRek BETWEEN :bln_dari AND :bln_sampai
                GROUP BY IdPel ORDER BY total ASC LIMIT 1 OFFSET %d
            ";
            $stmt_p10 = $conn->prepare(sprintf($sql_pct, $off_p10));
            $stmt_p10->execute($prm_rentang);
            $p10 = (float) $stmt_p10->fetchColumn();

            $stmt_p70 = $conn->prepare(sprintf($sql_pct, $off_p70));
            $stmt_p70->execute($prm_rentang);
            $p70 = (float) $stmt_p70->fetchColumn();

            // 2. Scope & daftar IdPel yang siap diproses
            //    - Tagihan wajib di dalam rentang (ThBlRek BETWEEN dari AND sampai)
            //    - TIDAK ada pengecekan DIL: sumber langsung pelunasan_ap2t; pelanggan baru didaftarkan otomatis ke DIL
            //    - Wajib di wilayah terpilih: UPI (session) -> AP -> UP (opsional)
            //    - Wajib PosisiSR terisi (input_survey.php) dan LevelKepentingan valid (input_kepentingan.php)
            [$scope_sql, $scope_params] = $build_scope('p');

            $params_dasar = array_merge([
                ':periode'    => $periode_filter,
                ':bln_dari'   => $bln_dari,
                ':bln_sampai' => $bln_sampai,
            ], $scope_params);

            $where_dasar = "
                WHERE p.ThBlRek BETWEEN :bln_dari AND :bln_sampai
                  AND $scope_sql
                  AND k_ext.PosisiSR IS NOT NULL AND k_ext.PosisiSR <> ''
                  AND k_ext.LevelKepentingan IS NOT NULL AND k_ext.LevelKepentingan <> ''
                  AND k_ext.LevelKepentingan IN ('RENDAH', 'MODERAT', 'TINGGI')
            ";

            // 2a. Data input lama berformat TAHUN (Periode 4 karakter 'YYYY' = tahun bulan akhir rentang):
            //     bila pelanggan belum punya baris Periode YYYYMM (atau barisnya belum lengkap Posisi SR / Kepentingan),
            //     buat/lengkapi dengan menyalin LevelKepentingan, PosisiSR, dan unit dari baris tahun yang sama
            //     (periode terbaru di tahun itu, lihat $sumber_tahun).
            //     Nilai yang SUDAH terisi di baris YYYYMM tidak ditimpa.
            //     Dikerjakan per batch (transaksi pendek) seperti proses utama.
            [$ky_sql, $ky_par] = $sumber_tahun();
            $sql_lama = "SELECT ky.IdPel FROM $ky_sql ky
                         WHERE NOT EXISTS (SELECT 1 FROM kategorisasi_risiko n WHERE n.IdPel = ky.IdPel AND n.Periode = :periode
                                           AND n.PosisiSR IS NOT NULL AND n.PosisiSR <> ''
                                           AND n.LevelKepentingan IS NOT NULL AND n.LevelKepentingan <> '')";
            $prm_lama = array_merge($ky_par, [':periode' => $periode_filter]);
            if (!$is_proses_semua) {
                $ph_l = [];
                foreach ($selected_idpel as $idx => $id) {
                    $ph_l[] = ":l_$idx";
                    $prm_lama[":l_$idx"] = (string) $id;
                }
                $sql_lama .= " AND ky.IdPel IN (" . implode(',', $ph_l) . ")";
            }
            $stmt_lama = $conn->prepare($sql_lama);
            $stmt_lama->execute($prm_lama);
            $id_salin = $stmt_lama->fetchAll(PDO::FETCH_COLUMN);

            foreach (array_chunk($id_salin, $UKURAN_BATCH) as $paket_l) {
                set_time_limit(120);
                $ph_b = [];
                $prm_b = array_merge($ky_par, [':periode' => $periode_filter, ':tgl_awal' => $tgl_awal, ':tgl_akhir' => $tgl_akhir]);
                foreach ($paket_l as $i => $id) {
                    $ph_b[] = ":c$i";
                    $prm_b[":c$i"] = (string) $id;
                }
                $sql_salin = "
                    INSERT INTO kategorisasi_risiko (Periode, IdPel, PeriodeAwal, PeriodeAkhir, LevelKepentingan, PosisiSR, UnitUp, UnitAp, UnitUpi)
                    SELECT :periode, ky.IdPel, :tgl_awal, :tgl_akhir, ky.LevelKepentingan, ky.PosisiSR, ky.UnitUp, ky.UnitAp, ky.UnitUpi
                    FROM $ky_sql ky
                    WHERE ky.IdPel IN (" . implode(',', $ph_b) . ")
                    ON DUPLICATE KEY UPDATE
                        LevelKepentingan = COALESCE(NULLIF(kategorisasi_risiko.LevelKepentingan, ''), VALUES(LevelKepentingan)),
                        PosisiSR         = COALESCE(NULLIF(kategorisasi_risiko.PosisiSR, ''), VALUES(PosisiSR)),
                        PeriodeAwal      = COALESCE(kategorisasi_risiko.PeriodeAwal, VALUES(PeriodeAwal)),
                        PeriodeAkhir     = COALESCE(kategorisasi_risiko.PeriodeAkhir, VALUES(PeriodeAkhir)),
                        UnitUp           = COALESCE(NULLIF(kategorisasi_risiko.UnitUp, ''), VALUES(UnitUp)),
                        UnitAp           = COALESCE(NULLIF(kategorisasi_risiko.UnitAp, ''), VALUES(UnitAp)),
                        UnitUpi          = COALESCE(NULLIF(kategorisasi_risiko.UnitUpi, ''), VALUES(UnitUpi))
                ";
                pr_transaksi_batch($conn, function () use ($conn, $sql_salin, $prm_b) {
                    $conn->prepare($sql_salin)->execute($prm_b);
                });
            }
            $jumlah_salin = count($id_salin);

            $sql_ids    = "SELECT DISTINCT p.IdPel FROM pelunasan_ap2t p
                           INNER JOIN kategorisasi_risiko k_ext ON p.IdPel = k_ext.IdPel AND k_ext.Periode = :periode
                           $where_dasar";
            $params_ids = $params_dasar;
            if (!$is_proses_semua) {
                $ph_sel = [];
                foreach ($selected_idpel as $idx => $id) {
                    $ph_sel[] = ":sel_$idx";
                    $params_ids[":sel_$idx"] = (string) $id;
                }
                $sql_ids .= " AND p.IdPel IN (" . implode(',', $ph_sel) . ")";
            }
            $stmt_ids = $conn->prepare($sql_ids);
            $stmt_ids->execute($params_ids);
            $daftar_idpel = $stmt_ids->fetchAll(PDO::FETCH_COLUMN);

            if (empty($daftar_idpel)) {
                throw new PrPesanException("Tidak ada pelanggan yang siap diproses pada rentang <strong>" . htmlspecialchars($rentang['label'])
                    . "</strong> di wilayah <strong>" . htmlspecialchars($scope_label) . "</strong>. Pastikan <strong>Posisi SR</strong> dan <strong>Level Kepentingan</strong> sudah diisi dan tagihan pada rentang tersebut ada.");
            }

            $batches     = array_chunk($daftar_idpel, $UKURAN_BATCH);
            $batch_total = count($batches);
            $dil_baru    = 0;

            // 3. Proses per batch: 1 batch = 1 transaksi pendek lalu COMMIT
            foreach ($batches as $paket) {
                set_time_limit(120);   // jam batas waktu diulang tiap batch

                $ph_b = [];
                $prm_b = [];
                foreach ($paket as $i => $id) {
                    $ph_b[] = ":b$i";
                    $prm_b[":b$i"] = (string) $id;
                }
                $where_clause = $where_dasar . " AND p.IdPel IN (" . implode(',', $ph_b) . ")";

                // 3a. Daftarkan pelanggan batch ini ke DIL (StatusData 'AKTIF'; yang sudah ada tidak diubah).
                //     Nama tidak ada di pelunasan_ap2t -> kosong; lengkapi lewat Input DIL / import Excel DIL.
                $params_dil = array_merge($params_dasar, $prm_b, [
                    ':dil_akun' => mb_substr((string) ($_SESSION['NamaAkun'] ?? ''), 0, 20),
                ]);
                $sql_dil = "
                    INSERT INTO dil (IdPel, Nama, NamaAkun, UnitUp, UnitAp, UnitUpi, StatusData, WaktuData)
                    SELECT p.IdPel, '', :dil_akun, MAX(p.UnitUp), MAX(p.UnitAp), MAX(p.UnitUpi), 'AKTIF', NOW()
                    FROM pelunasan_ap2t p
                    INNER JOIN kategorisasi_risiko k_ext ON p.IdPel = k_ext.IdPel AND k_ext.Periode = :periode
                    $where_clause
                    GROUP BY p.IdPel
                    ON DUPLICATE KEY UPDATE StatusData = StatusData
                ";

                // 3b. Bulk UPSERT risiko untuk batch ini.
                //     Struktur berlapis (raw -> ket -> kd -> final), identik dengan helper hitungKeterlambatan/hitungKemungkinan/hitungDampak.
                //     Unit (Up/Ap/Upi) yang disimpan = unit pada tagihan pelunasan_ap2t pelanggan.
                $sql_bulk_upsert = "
                    INSERT INTO kategorisasi_risiko (
                        Periode, IdPel, PeriodeAwal, PeriodeAkhir, LevelKeterlambatan, LevelKepentingan, 
                        LevelKemungkinan, LevelDampak, KuadranKemungkinan, PosisiSR, 
                        SkalaPrioritas, UnitUp, UnitAp, UnitUpi
                    )
                    SELECT 
                        kd.periode_val,
                        kd.IdPel,
                        :tgl_awal,
                        :tgl_akhir,
                        kd.lvKeterlambatan,
                        kd.lvKepentingan,
                        CASE 
                            WHEN kd.kuadranKemungkinan IN (1, 2) THEN 'SANGAT JARANG TERJADI'
                            WHEN kd.kuadranKemungkinan IN (3, 4, 5) THEN 'BISA TERJADI'
                            ELSE 'SANGAT MUNGKIN TERJADI'
                        END AS lvKemungkinan,
                        CASE 
                            WHEN kd.total_amount <= :p10 THEN 'SANGAT RENDAH'
                            WHEN kd.total_amount > :p70 THEN 'SANGAT TINGGI'
                            ELSE 'MODERAT'
                        END AS lvDampak,
                        kd.kuadranKemungkinan,
                        kd.posisi_sr,
                        CASE 
                            WHEN kd.kuadranKemungkinan IN (1,2) AND kd.total_amount <= :p10 THEN 1
                            WHEN kd.kuadranKemungkinan IN (1,2) AND (kd.total_amount > :p10 AND kd.total_amount <= :p70) THEN 2
                            WHEN kd.kuadranKemungkinan IN (1,2) AND kd.total_amount > :p70 THEN 3
                            WHEN kd.kuadranKemungkinan IN (3,4,5) AND kd.total_amount <= :p10 THEN 4
                            WHEN kd.kuadranKemungkinan IN (3,4,5) AND (kd.total_amount > :p10 AND kd.total_amount <= :p70) THEN 5
                            WHEN kd.kuadranKemungkinan IN (3,4,5) AND kd.total_amount > :p70 THEN 6
                            WHEN kd.kuadranKemungkinan IN (6,7,8,9) AND kd.total_amount <= :p10 THEN 7
                            WHEN kd.kuadranKemungkinan IN (6,7,8,9) AND (kd.total_amount > :p10 AND kd.total_amount <= :p70) THEN 8
                            WHEN kd.kuadranKemungkinan IN (6,7,8,9) AND kd.total_amount > :p70 THEN 9
                            ELSE 0
                        END AS skalaPrioritas,
                        kd.unit_up, kd.unit_ap, kd.unit_upi
                    FROM (
                        -- LEVEL C: KuadranKemungkinan = matriks penuh 3x3 (LevelKepentingan x LevelKeterlambatan)
                        SELECT
                            ket.IdPel,
                            ket.periode_val,
                            ket.posisi_sr,
                            ket.lvKepentingan,
                            ket.lvKeterlambatan,
                            ket.total_amount,
                            ket.unit_up,
                            ket.unit_ap,
                            ket.unit_upi,
                            CASE 
                                WHEN ket.lvKepentingan = 'RENDAH'  AND ket.lvKeterlambatan = 'RENDAH'  THEN 1
                                WHEN ket.lvKepentingan = 'RENDAH'  AND ket.lvKeterlambatan = 'MODERAT' THEN 2
                                WHEN ket.lvKepentingan = 'RENDAH'  AND ket.lvKeterlambatan = 'TINGGI'  THEN 3
                                WHEN ket.lvKepentingan = 'MODERAT' AND ket.lvKeterlambatan = 'RENDAH'  THEN 4
                                WHEN ket.lvKepentingan = 'MODERAT' AND ket.lvKeterlambatan = 'MODERAT' THEN 5
                                WHEN ket.lvKepentingan = 'MODERAT' AND ket.lvKeterlambatan = 'TINGGI'  THEN 6
                                WHEN ket.lvKepentingan = 'TINGGI'  AND ket.lvKeterlambatan = 'RENDAH'  THEN 7
                                WHEN ket.lvKepentingan = 'TINGGI'  AND ket.lvKeterlambatan = 'MODERAT' THEN 8
                                WHEN ket.lvKepentingan = 'TINGGI'  AND ket.lvKeterlambatan = 'TINGGI'  THEN 9
                                ELSE 0
                            END AS kuadranKemungkinan
                        FROM (
                            -- LEVEL B: LevelKeterlambatan dari counter mentah (sama seperti helper::hitungKeterlambatan)
                            SELECT
                                raw.IdPel,
                                raw.periode_val,
                                raw.posisi_sr,
                                raw.LevelKepentingan AS lvKepentingan,
                                raw.total_amount,
                                raw.unit_up,
                                raw.unit_ap,
                                raw.unit_upi,
                                CASE 
                                    WHEN raw.late_count <= 1 AND raw.lewat_bulan_count = 0 THEN 'RENDAH'
                                    WHEN raw.late_count <= 1 AND raw.lewat_bulan_count > 0 THEN 'MODERAT'
                                    WHEN raw.late_count >= 2 AND raw.lewat_bulan_count > 0 THEN 'TINGGI'
                                    ELSE 'MODERAT'
                                END AS lvKeterlambatan
                            FROM (
                                -- LEVEL A: agregasi mentah per pelanggan.
                                -- LevelKepentingan diambil APA ADANYA dari kategorisasi_risiko
                                -- (hasil input_kepentingan.php) -- TIDAK diturunkan dari PosisiSR.
                                SELECT
                                    p.IdPel,
                                    :periode AS periode_val,
                                    k_ext.PosisiSR AS posisi_sr,
                                    k_ext.LevelKepentingan AS LevelKepentingan,
                                    MAX(p.UnitUp)  AS unit_up,
                                    MAX(p.UnitAp)  AS unit_ap,
                                    MAX(p.UnitUpi) AS unit_upi,
                                    SUM(COALESCE(p.RpTag, 0) + COALESCE(p.RpBK, 0)) AS total_amount,
                                    SUM(CASE WHEN p.TglBayar IS NOT NULL AND DAY(p.TglBayar) > 20 THEN 1 ELSE 0 END) AS late_count,
                                    SUM(CASE WHEN p.TglBayar IS NULL OR DATE_FORMAT(p.TglBayar, '%Y%m') > p.ThBlRek THEN 1 ELSE 0 END) AS lewat_bulan_count
                                FROM pelunasan_ap2t p
                                INNER JOIN kategorisasi_risiko k_ext ON p.IdPel = k_ext.IdPel AND k_ext.Periode = :periode
                                $where_clause
                                GROUP BY p.IdPel, k_ext.PosisiSR, k_ext.LevelKepentingan
                            ) raw
                        ) ket
                    ) kd
                    ON DUPLICATE KEY UPDATE
                        Periode            = VALUES(Periode),
                        PeriodeAwal        = VALUES(PeriodeAwal),
                        PeriodeAkhir       = VALUES(PeriodeAkhir),
                        LevelKeterlambatan = VALUES(LevelKeterlambatan),
                        LevelKepentingan   = VALUES(LevelKepentingan),
                        LevelKemungkinan   = VALUES(LevelKemungkinan),
                        LevelDampak        = VALUES(LevelDampak),
                        KuadranKemungkinan = VALUES(KuadranKemungkinan),
                        PosisiSR           = VALUES(PosisiSR),
                        SkalaPrioritas     = VALUES(SkalaPrioritas),
                        UnitUp             = VALUES(UnitUp),
                        UnitAp             = VALUES(UnitAp),
                        UnitUpi            = VALUES(UnitUpi)
                ";


                $params_upsert = array_merge($params_dasar, $prm_b, [':p10' => $p10, ':p70' => $p70, ':tgl_awal' => $tgl_awal, ':tgl_akhir' => $tgl_akhir]);

                $dil_baru += pr_transaksi_batch($conn, function () use ($conn, $sql_dil, $params_dil, $sql_bulk_upsert, $params_upsert) {
                    $st_dil = $conn->prepare($sql_dil);
                    $st_dil->execute($params_dil);
                    $baru = $st_dil->rowCount();

                    $conn->prepare($sql_bulk_upsert)->execute($params_upsert);
                    return $baru;
                });
                $batch_selesai++;
            }

            $jumlah_diproses = count($daftar_idpel);
            $target_label = $is_proses_semua ? "seluruh pelanggan" : "data terpilih";
            $pesan_sukses = "Kalkulasi risiko periode <strong>" . htmlspecialchars($rentang['label']) . "</strong> untuk <strong>$target_label</strong> di wilayah <strong>" . htmlspecialchars($scope_label) . "</strong> berhasil diproses ("
                          . number_format($jumlah_diproses, 0, ',', '.') . " pelanggan, $batch_total batch). "
                          . ($jumlah_salin > 0 ? "<strong>" . number_format($jumlah_salin, 0, ',', '.') . "</strong> baris periode <strong>$periode_filter</strong> dibuat/dilengkapi dari data input tahun {$rentang['tahun']} (baris periode lain di tahun yang sama; Kepentingan &amp; Posisi SR disalin). " : "")
                          . ($dil_baru > 0 ? "<strong>$dil_baru</strong> pelanggan baru otomatis ditambahkan ke DIL (status AKTIF). " : "")
                          . "Data yang belum memiliki <strong>Posisi SR</strong> dan/atau <strong>Level Kepentingan</strong> (dari modul Input Kepentingan) otomatis dilewati.";
        } catch (PrPesanException $e) {
            $pesan_error = $e->getMessage();
        } catch (Exception $e) {
            $pesan_error = "Gagal memproses data";
            if ($batch_selesai > 0) {
                $pesan_error .= ". $batch_selesai dari $batch_total batch sudah tersimpan; klik proses lagi untuk melanjutkan (hasil lama ditimpa, aman diulang).";
            }
        }
    } else {
        $pesan_error = "Pilih minimal satu ID Pelanggan atau klik tombol 'Proses Semua Data'!";
    }
}

// ==========================================
// LOGIKA READ & FILTER
// ==========================================
$keyword      = isset($_GET['keyword']) ? trim($_GET['keyword']) : '';
$status_filter= isset($_GET['status_filter']) ? trim($_GET['status_filter']) : 'semua';

// Nilai awal (dipakai bila daftar belum ditampilkan atau query gagal)
$list_preview = [];
$total_rows   = 0;
$total_dil = $total_sudah = $total_belum = 0;
$total_siap_sr = $total_belum_sr = $total_siap_kepentingan = $total_belum_kepentingan = 0;
$limit  = 25;
$hal    = 1;
$offset = 0;

// Query berat (ringkasan + daftar) hanya dijalankan setelah tombol "Tampilkan" ditekan
if ($tampil) try {
    // Kondisi wilayah untuk seluruh query baca (alias unit pelanggan = u; dil = d hanya untuk nama)
    // Wilayah difilter DI DALAM subquery pelunasan (memakai index unit), bukan GROUP BY seluruh tabel
    // lalu disaring. Placeholder wilayah hanya muncul sekali per query, jadi kondisi luar dibuat netral.
    [$scope_map_sql, $scope_view_params] = $build_scope('pp');
    $scope_view_sql = '1 = 1';
    $unit_map = "(SELECT pp.IdPel, MAX(pp.UnitUp) AS UnitUp, MAX(pp.UnitAp) AS UnitAp, MAX(pp.UnitUpi) AS UnitUpi
                  FROM pelunasan_ap2t pp WHERE $scope_map_sql GROUP BY pp.IdPel)";

    // Tampilan hanya membaca baris kategorisasi_risiko dengan Periode = bulan akhir rentang terpilih (tanpa mengambil dari periode lain).
    $join_k    = "LEFT JOIN kategorisasi_risiko k ON k.IdPel = u.IdPel AND k.Periode = :periode";
    $prm_stat  = array_merge([':periode' => $periode_filter], $scope_view_params);
    $ef_sr     = "NULLIF(k.PosisiSR, '')";
    $ef_kep    = "NULLIF(k.LevelKepentingan, '')";
    $ef_skala  = "NULLIF(k.SkalaPrioritas, 0)";
    $ef_ket    = "k.LevelKeterlambatan";
    $ef_dampak = "k.LevelDampak";

    // Ringkasan Statistik (seluruhnya mengikuti wilayah terpilih), satu kali baca.
    // Populasi = pelanggan di pelunasan_ap2t pada wilayah terpilih (bukan tabel dil)
    $stmt_stat = $conn->prepare("
        SELECT COUNT(*) AS total,
               COALESCE(SUM($ef_skala IS NOT NULL AND $ef_skala <> 0), 0) AS sudah,
               COALESCE(SUM($ef_sr IS NOT NULL AND $ef_sr <> ''), 0) AS siap_sr,
               COALESCE(SUM($ef_kep IN ('RENDAH','MODERAT','TINGGI')), 0) AS siap_kep
        FROM $unit_map u
        $join_k
    ");
    $stmt_stat->execute($prm_stat);
    $stat = $stmt_stat->fetch(PDO::FETCH_ASSOC);

    $total_dil               = (int) $stat['total'];
    $total_sudah             = (int) $stat['sudah'];
    $total_belum             = max(0, $total_dil - $total_sudah);
    $total_siap_sr           = (int) $stat['siap_sr'];
    $total_belum_sr          = max(0, $total_dil - $total_siap_sr);
    $total_siap_kepentingan  = (int) $stat['siap_kep'];
    $total_belum_kepentingan = max(0, $total_dil - $total_siap_kepentingan);

    // Query Data List
    $where_conditions = [$scope_view_sql];
    $params_view      = $prm_stat;

    if (!empty($keyword)) {
        $where_conditions[] = "(u.IdPel LIKE :kw OR d.Nama LIKE :kw)";
        $params_view[':kw'] = '%' . $keyword . '%';
    }

    if ($status_filter === 'belum') {
        $where_conditions[] = "($ef_skala IS NULL OR $ef_skala = 0)";
    } elseif ($status_filter === 'sudah') {
        $where_conditions[] = "($ef_skala IS NOT NULL AND $ef_skala <> 0)";
    } elseif ($status_filter === 'belum_sr') {
        $where_conditions[] = "($ef_sr IS NULL OR $ef_sr = '')";
    } elseif ($status_filter === 'belum_kepentingan') {
        $where_conditions[] = "($ef_kep IS NULL OR $ef_kep NOT IN ('RENDAH','MODERAT','TINGGI'))";
    }

    $where_sql = " WHERE " . implode(' AND ', $where_conditions);

    // Paginasi (parameter `hal`; `page` dipakai router utama untuk nama modul)
    $limit = 25;
    $hal   = max(1, (int) ($_GET['hal'] ?? 1));

    $stmt_cnt = $conn->prepare("SELECT COUNT(*) FROM $unit_map u LEFT JOIN dil d ON d.IdPel = u.IdPel $join_k $where_sql");
    $stmt_cnt->execute($params_view);
    $total_rows = (int) $stmt_cnt->fetchColumn();
    $hal        = min($hal, max(1, (int) ceil($total_rows / $limit)));
    $offset     = ($hal - 1) * $limit;

    // LEFT JOIN dibatasi ke Periode aktif via kondisi ON
    $sql_list = "
        SELECT 
            u.IdPel AS Idpel, 
            NULLIF(d.Nama, '') AS NamaPelanggan, 
            k.Periode,
            k.PeriodeAwal,
            k.PeriodeAkhir,
            $ef_sr  AS PosisiSR, 
            $ef_ket    AS LevelKeterlambatan, 
            $ef_kep AS LevelKepentingan,
            k.LevelKemungkinan, 
            $ef_dampak AS LevelDampak, 
            k.KuadranKemungkinan, 
            $ef_skala  AS SkalaPrioritas
        FROM $unit_map u
        LEFT JOIN dil d ON d.IdPel = u.IdPel
        $join_k
        $where_sql
        ORDER BY 
            CASE WHEN $ef_skala IS NULL OR $ef_skala = 0 THEN 0 ELSE 1 END ASC,
            $ef_skala DESC, 
            u.IdPel ASC 
        LIMIT :lim OFFSET :off
    ";

    $stmt_list = $conn->prepare($sql_list);
    foreach ($params_view as $key => $val) {
        $stmt_list->bindValue($key, $val);
    }
    $stmt_list->bindValue(':lim', $limit,  PDO::PARAM_INT);
    $stmt_list->bindValue(':off', $offset, PDO::PARAM_INT);
    $stmt_list->execute();
    $list_preview = $stmt_list->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    $pesan_error = "Gagal mengambil data preview";
    $list_preview = [];
    $total_rows   = 0;
    $total_dil = $total_sudah = $total_belum = 0;
    $total_belum_sr = $total_belum_kepentingan = 0;
    $hal          = 1;
    $offset       = 0;
}

include __DIR__ . '/../../templates/perencanaan/proses_risiko.php';
?>