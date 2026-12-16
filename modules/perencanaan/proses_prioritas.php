<?php
// modules/perencanaan/proses_prioritas.php
// Halaman Skala Prioritas Khusus: pengguna memilih 1 Skala Prioritas (1-9), lalu seluruh
// pelanggan pada skala itu DI WILAYAH PENGGUNA diperingkat. Hasil disimpan ke tabel hasil_prioritas.
//
// WILAYAH PENGGUNA (hierarki UPI -> AP -> UP):
//   - Pengguna tingkat UP : terkunci ke UnitUp miliknya.
//   - Pengguna tingkat AP : memproses seluruh UP di AP-nya, atau memilih satu UP.
//   - Akun tanpa UnitAp/UnitUp tidak dapat memproses/melihat data.
// Seluruh query kategorisasi_risiko & hasil_prioritas dibatasi ke wilayah tersebut.

require_once __DIR__ . '/../../functions/prioritas_helper.php';

$pesan_sukses    = "";
$pesan_error     = "";
$tabel_belum_ada = false;

// Periode yang diproses = rentang bulan tagihan (YYYYMM s/d YYYYMM), sama dengan modul proses_risiko.
// Maksimal 12 bulan, boleh lintas tahun. Kolom Periode (CHAR 6, YYYYMM) = bulan TERAKHIR rentang (202407-202501 => '202501').
// PeriodeAwal / PeriodeAkhir (DATE) = tanggal 1 bulan awal s/d tanggal terakhir bulan akhir. Sama dengan kategorisasi_risiko.
$rentang        = pr_rentang();
$periode_filter = $rentang['periode'];      // YYYYMM (kunci Periode)
$tgl_awal       = $rentang['tgl_awal'];     // mis. 2025-01-01
$tgl_akhir      = $rentang['tgl_akhir'];    // mis. 2025-12-31
$bln_dari       = $rentang['dari'];
$bln_sampai     = $rentang['sampai'];
$pesan_info     = $rentang['pesan'];

// ------------------------------------------------------------------
// 1. Unit pengguna (session) + pemilih wilayah UPI -> AP -> UP
//    Sama persis dengan modul proses_risiko: UPI dari akun; AP lalu UP dipilih pengguna,
//    atau terkunci bila akun sudah terikat ke AP / UP tertentu.
// ------------------------------------------------------------------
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


$wilayah_valid = !empty($unitUpi);                       // dipakai template
$siap_proses   = $wilayah_valid && $sel_ap !== '';       // proses butuh Unit AP terpilih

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

// ------------------------------------------------------------------
// 2. Konfigurasi metode & bobot
// ------------------------------------------------------------------
$metode_tersedia = [
    'gabungan' => 'Skor Gabungan (bobot dapat diatur)',
    'nominal'  => 'Nominal Tagihan Terbesar',
    'telat'    => 'Frekuensi Keterlambatan Terbanyak',
    'tunggak'  => 'Tunggakan / Lewat Bulan Terbanyak',
];
$preset_bobot = [            // [nominal, telat, tunggak]
    'nominal' => [100, 0, 0],
    'telat'   => [0, 100, 0],
    'tunggak' => [0, 0, 100],
];

$metode_dipilih = 'gabungan';
$bobot_dipilih  = [50, 30, 20];
$skala_dipilih  = isset($_GET['skala']) ? (int) $_GET['skala'] : 0;

// ------------------------------------------------------------------
// 3. PROSES PEMERINGKATAN
// ------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['proses_prioritas'])) {

    $skala_dipilih  = (int) ($_POST['skala_prioritas'] ?? 0);
    $metode_post    = $_POST['metode'] ?? 'gabungan';
    $metode_dipilih = isset($metode_tersedia[$metode_post]) ? $metode_post : 'gabungan';

    if ($metode_dipilih === 'gabungan') {
        $bobot_dipilih = [
            (int) ($_POST['bobot_nominal'] ?? 0),
            (int) ($_POST['bobot_telat']   ?? 0),
            (int) ($_POST['bobot_tunggak'] ?? 0),
        ];
    } else {
        $bobot_dipilih = $preset_bobot[$metode_dipilih];
    }

    if (!$wilayah_valid) {
        $pesan_error = "Akun Anda belum memiliki Unit UPI, proses dibatalkan.";
    } elseif ($sel_ap === '') {
        $pesan_error = "Pilih <strong>Unit AP</strong> terlebih dahulu (UP boleh dikosongkan untuk memeringkat semua UP di AP tersebut).";
    } elseif (!$rentang['valid']) {
        $pesan_error = $rentang['pesan'];
    } elseif ($skala_dipilih < 1 || $skala_dipilih > 9) {
        $pesan_error = "Pilih salah satu Skala Prioritas (1-9) terlebih dahulu!";
    } elseif (min($bobot_dipilih) < 0 || array_sum($bobot_dipilih) !== 100) {
        $pesan_error = "Total bobot harus tepat 100% (saat ini " . array_sum($bobot_dipilih) . "%).";
    } else {
        // Alur per batch (agar tabel tidak terkunci lama):
        //   1. Ambil data + hitung peringkat di PHP: hanya baca, LUAR transaksi.
        //   2. Simpan (upsert) per batch 500, tiap batch = 1 transaksi pendek lalu COMMIT.
        //      Semua baris proses ini diberi cap waktu yang sama (DiprosesPada).
        //   3. Terakhir, hasil lama skala ini yang cap waktunya lebih lama (pelanggan yang sudah tidak
        //      di skala ini) dihapus per 1000 baris. Bila terhenti di tengah, jalankan ulang skala yang sama.
        $UKURAN_BATCH  = 500;
        $batch_total   = 0;
        $batch_selesai = 0;
        try {
            set_time_limit(300);
            ini_set('memory_limit', '512M');

            // Pelanggan pada skala terpilih di wilayah pengguna (unit pada kategorisasi_risiko) + 3 indikator
            // dari tagihan DI DALAM RENTANG bulan terpilih. Definisi indikator sama dengan modul proses_risiko.
            [$scope_k_sql, $scope_k_par] = $build_scope('k');
            $sql_grup = "
                SELECT 
                    k.IdPel,
                    MAX(k.UnitUp)  AS unit_up,
                    MAX(k.UnitAp)  AS unit_ap,
                    MAX(k.UnitUpi) AS unit_upi,
                    COALESCE(SUM(COALESCE(p.RpTag, 0) + COALESCE(p.RpBK, 0)), 0) AS total_amount,
                    COALESCE(SUM(CASE WHEN p.IdPel IS NOT NULL AND p.TglBayar IS NOT NULL AND DAY(p.TglBayar) > 20 THEN 1 ELSE 0 END), 0) AS late_count,
                    COALESCE(SUM(CASE WHEN p.IdPel IS NOT NULL AND (p.TglBayar IS NULL OR DATE_FORMAT(p.TglBayar, '%Y%m') > p.ThBlRek) THEN 1 ELSE 0 END), 0) AS lewat_bulan_count
                FROM kategorisasi_risiko k
                LEFT JOIN pelunasan_ap2t p ON p.IdPel = k.IdPel AND p.ThBlRek BETWEEN :bln_dari AND :bln_sampai
                WHERE k.Periode = :periode_k AND k.SkalaPrioritas = :skala
                  AND $scope_k_sql
                GROUP BY k.IdPel
            ";
            $stmt_grup = $conn->prepare($sql_grup);
            $stmt_grup->execute(array_merge([
                ':bln_dari'   => $bln_dari,
                ':bln_sampai' => $bln_sampai,
                ':periode_k'  => $periode_filter,
                ':skala'      => $skala_dipilih,
            ], $scope_k_par));
            $rows = $stmt_grup->fetchAll(PDO::FETCH_ASSOC);

            if (empty($rows)) {
                throw new PrPesanException("Tidak ada pelanggan pada Skala Prioritas $skala_dipilih untuk periode $periode_filter di wilayah " . htmlspecialchars($scope_label) . ". Jalankan 'Proses Risiko' terlebih dahulu.");
            }

            $ranked = hitungPeringkatPrioritas($rows, $bobot_dipilih[0], $bobot_dipilih[1], $bobot_dipilih[2]);
            unset($rows);

            // Cap waktu proses ini (jam DB). Harus LEBIH BARU dari cap hasil lama skala ini di wilayah yang sama,
            // karena hasil lama dikenali dari cap yang lebih kecil (resolusi detik).
            [$scope_h_sql, $scope_h_par] = $build_scope('hasil_prioritas');
            $cap_waktu = (string) $conn->query("SELECT NOW()")->fetchColumn();
            $stmt_lama = $conn->prepare("SELECT MAX(DiprosesPada) FROM hasil_prioritas WHERE Periode = :periode AND SkalaPrioritas = :skala AND $scope_h_sql");
            $stmt_lama->execute(array_merge([':periode' => $periode_filter, ':skala' => $skala_dipilih], $scope_h_par));
            $cap_lama = $stmt_lama->fetchColumn();
            if ($cap_lama !== false && $cap_lama !== null && $cap_lama >= $cap_waktu) {
                sleep(1);
                $cap_waktu = (string) $conn->query("SELECT NOW()")->fetchColumn();
            }

            $sql_awal = "
                INSERT INTO hasil_prioritas (
                    Periode, IdPel, PeriodeAwal, PeriodeAkhir, SkalaPrioritas, Peringkat,
                    TotalTagihan, JumlahTelat, JumlahLewatBulan, SkorPrioritas,
                    MetodePeringkat, BobotNominal, BobotTelat, BobotTunggak,
                    UnitUp, UnitAp, UnitUpi, DiprosesOleh, DiprosesPada
                ) VALUES ";
            $sql_akhir = "
                ON DUPLICATE KEY UPDATE
                    PeriodeAwal      = VALUES(PeriodeAwal),
                    PeriodeAkhir     = VALUES(PeriodeAkhir),
                    SkalaPrioritas   = VALUES(SkalaPrioritas),
                    Peringkat        = VALUES(Peringkat),
                    TotalTagihan     = VALUES(TotalTagihan),
                    JumlahTelat      = VALUES(JumlahTelat),
                    JumlahLewatBulan = VALUES(JumlahLewatBulan),
                    SkorPrioritas    = VALUES(SkorPrioritas),
                    MetodePeringkat  = VALUES(MetodePeringkat),
                    BobotNominal     = VALUES(BobotNominal),
                    BobotTelat       = VALUES(BobotTelat),
                    BobotTunggak     = VALUES(BobotTunggak),
                    UnitUp           = VALUES(UnitUp),
                    UnitAp           = VALUES(UnitAp),
                    UnitUpi          = VALUES(UnitUpi),
                    DiprosesOleh     = VALUES(DiprosesOleh),
                    DiprosesPada     = VALUES(DiprosesPada)
            ";
            $placeholder_row = '(' . implode(',', array_fill(0, 19, '?')) . ')';

            $batches     = array_chunk($ranked, $UKURAN_BATCH);
            $batch_total = count($batches);

            foreach ($batches as $chunk) {
                set_time_limit(120);   // jam batas waktu diulang tiap batch
                $ph   = [];
                $vals = [];
                foreach ($chunk as $r) {
                    $ph[] = $placeholder_row;
                    array_push(
                        $vals,
                        $periode_filter, $r['IdPel'], $tgl_awal, $tgl_akhir, $skala_dipilih, $r['peringkat'],
                        $r['total_amount'], $r['late_count'], $r['lewat_bulan_count'], $r['skor'],
                        $metode_dipilih, $bobot_dipilih[0], $bobot_dipilih[1], $bobot_dipilih[2],
                        // unit = unit pelanggan pada kategorisasi_risiko (fallback ke unit pengguna)
                        $r['unit_up']  ?: $unitUp,
                        $r['unit_ap']  ?: $unitAp,
                        $r['unit_upi'] ?: $unitUpi,
                        $namaAkun,
                        $cap_waktu
                    );
                }
                $sql_batch = $sql_awal . implode(',', $ph) . $sql_akhir;
                pr_transaksi_batch($conn, function () use ($conn, $sql_batch, $vals) {
                    $conn->prepare($sql_batch)->execute($vals);
                });
                $batch_selesai++;
            }

            // Bersihkan hasil lama skala ini di wilayah pengguna yang tidak ikut diproses kali ini (per 1000 baris)
            $sql_del = "DELETE FROM hasil_prioritas WHERE Periode = :periode AND SkalaPrioritas = :skala AND DiprosesPada < :t0 AND $scope_h_sql LIMIT 1000";
            $prm_del = array_merge([':periode' => $periode_filter, ':skala' => $skala_dipilih, ':t0' => $cap_waktu], $scope_h_par);
            do {
                $terhapus = pr_transaksi_batch($conn, function () use ($conn, $sql_del, $prm_del) {
                    $st = $conn->prepare($sql_del);
                    $st->execute($prm_del);
                    return $st->rowCount();
                });
            } while ($terhapus >= 1000);

            $jumlah = count($ranked);
            $pesan_sukses = "Pemeringkatan <strong>Skala Prioritas $skala_dipilih</strong> (periode " . htmlspecialchars($rentang['label']) . ", wilayah <strong>"
                          . htmlspecialchars($scope_label) . "</strong>, metode "
                          . htmlspecialchars(labelMetodePeringkat($metode_dipilih)) . ") berhasil: <strong>"
                          . number_format($jumlah) . " pelanggan</strong> diperingkat ($batch_total batch). "
                          . "<a href=\"" . pr_e(pr_url('hasil_prioritas', ['skala' => $skala_dipilih])) . "\" class=\"alert-link\">Lihat hasilnya &rarr;</a>";
        } catch (PrPesanException $e) {
            $pesan_error = $e->getMessage();
        } catch (PDOException $e) {
            if ($e->getCode() === '42S02') {
                $tabel_belum_ada = true;
                $pesan_error = "Tabel <code>hasil_prioritas</code> belum dibuat. Jalankan file <code>hasil_prioritas.sql</code> terlebih dahulu.";
            } else {
                $pesan_error = "Gagal memproses pemeringkatan";
                if ($batch_selesai > 0) {
                    $pesan_error .= ". $batch_selesai dari $batch_total batch sudah tersimpan sehingga peringkat skala ini belum konsisten; jalankan ulang skala yang sama.";
                }
            }
        } catch (Exception $e) {
            $pesan_error = "Gagal memproses pemeringkatan";
        }
    }
}

// ------------------------------------------------------------------
// 4. DATA UNTUK TAMPILAN (kartu 1-9, status, pratinjau) -- seluruhnya per wilayah
// ------------------------------------------------------------------
// Daftar rentang periode yang SUDAH punya hasil klasifikasi risiko (kandidat untuk diperingkat), per wilayah.
// Satu baris = satu Periode (YYYYMM) di kategorisasi_risiko; rentang = PeriodeAwal s/d PeriodeAkhir yang tersimpan.
$rentang_tersedia = [];
try {
    [$scope_r_sql, $scope_r_par] = $build_scope('k');
    $stmt_r = $conn->prepare("
        SELECT k.Periode, MIN(k.PeriodeAwal) AS awal, MAX(k.PeriodeAkhir) AS akhir,
               COUNT(*) AS total,
               COALESCE(SUM(k.SkalaPrioritas BETWEEN 1 AND 9), 0) AS terklasifikasi
        FROM kategorisasi_risiko k
        WHERE CHAR_LENGTH(k.Periode) = 6 AND $scope_r_sql
        GROUP BY k.Periode
        ORDER BY k.Periode DESC
        LIMIT 24
    ");
    $stmt_r->execute($scope_r_par);
    foreach ($stmt_r->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $r['dari']      = !empty($r['awal']) ? date('Ym', strtotime($r['awal'])) : null;   // null = data lama tanpa tanggal rentang
        $r['sampai']    = (string) $r['Periode'];
        $r['diperingkat'] = 0;
        $r['skala_ranked'] = 0;
        $rentang_tersedia[(string) $r['Periode']] = $r;
    }
    // Berapa yang sudah diperingkat di hasil_prioritas (tabel bisa belum ada)
    try {
        [$scope_hr_sql, $scope_hr_par] = $build_scope('hasil_prioritas');
        $stmt_hr = $conn->prepare("SELECT Periode, COUNT(*) AS jml, COUNT(DISTINCT SkalaPrioritas) AS skala FROM hasil_prioritas WHERE CHAR_LENGTH(Periode) = 6 AND $scope_hr_sql GROUP BY Periode");
        $stmt_hr->execute($scope_hr_par);
        foreach ($stmt_hr->fetchAll(PDO::FETCH_ASSOC) as $h) {
            if (isset($rentang_tersedia[(string) $h['Periode']])) {
                $rentang_tersedia[(string) $h['Periode']]['diperingkat']  = (int) $h['jml'];
                $rentang_tersedia[(string) $h['Periode']]['skala_ranked'] = (int) $h['skala'];
            }
        }
    } catch (PDOException $e) { /* hasil_prioritas belum dibuat: dianggap belum ada yang diperingkat */ }
} catch (PDOException $e) {
    $rentang_tersedia = [];
}

$kartu_skala = [];
for ($n = 1; $n <= 9; $n++) {
    $kartu_skala[$n] = ['jumlah' => 0, 'ranked' => 0, 'terakhir' => null, 'metode' => null, 'status' => 'kosong'];
}
$preview_top = [];

try {
    [$scope_k_sql, $scope_k_par] = $build_scope('k');
    $stmt_k = $conn->prepare("
        SELECT k.SkalaPrioritas, COUNT(*) AS jml 
        FROM kategorisasi_risiko k
        WHERE k.Periode = :periode AND k.SkalaPrioritas BETWEEN 1 AND 9 
          AND $scope_k_sql
        GROUP BY k.SkalaPrioritas
    ");
    $stmt_k->execute(array_merge([':periode' => $periode_filter], $scope_k_par));
    foreach ($stmt_k->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $kartu_skala[(int) $r['SkalaPrioritas']]['jumlah'] = (int) $r['jml'];
    }
} catch (PDOException $e) {
    if (empty($pesan_error)) $pesan_error = "Gagal memuat ringkasan skala";
}

try {
    [$scope_h_sql, $scope_h_par] = $build_scope('h');
    $stmt_h = $conn->prepare("
        SELECT h.SkalaPrioritas, COUNT(*) AS jml, MAX(h.DiprosesPada) AS terakhir, MAX(h.MetodePeringkat) AS metode
        FROM hasil_prioritas h
        WHERE h.Periode = :periode AND $scope_h_sql
        GROUP BY h.SkalaPrioritas
    ");
    $stmt_h->execute(array_merge([':periode' => $periode_filter], $scope_h_par));
    foreach ($stmt_h->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $n = (int) $r['SkalaPrioritas'];
        if ($n >= 1 && $n <= 9) {
            $kartu_skala[$n]['ranked']   = (int) $r['jml'];
            $kartu_skala[$n]['terakhir'] = $r['terakhir'];
            $kartu_skala[$n]['metode']   = $r['metode'];
        }
    }

    if ($skala_dipilih >= 1 && $skala_dipilih <= 9) {
        $stmt_pv = $conn->prepare("
            SELECT h.Peringkat, h.IdPel, d.Nama AS NamaPelanggan, h.TotalTagihan, h.JumlahTelat, h.JumlahLewatBulan, h.SkorPrioritas
            FROM hasil_prioritas h
            LEFT JOIN dil d ON d.Idpel = h.IdPel
            WHERE h.Periode = :periode AND h.SkalaPrioritas = :skala AND $scope_h_sql
            ORDER BY h.Peringkat ASC, h.IdPel ASC
            LIMIT 10
        ");
        $stmt_pv->execute(array_merge([':periode' => $periode_filter, ':skala' => $skala_dipilih], $scope_h_par));
        $preview_top = $stmt_pv->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (PDOException $e) {
    if ($e->getCode() === '42S02') {
        $tabel_belum_ada = true;
    } elseif (empty($pesan_error)) {
        $pesan_error = "Gagal memuat hasil pemeringkatan";
    }
}

// Tentukan status tiap kartu
foreach ($kartu_skala as $n => &$k) {
    if ($k['jumlah'] === 0)                 $k['status'] = 'kosong';   // tidak ada pelanggan
    elseif ($k['ranked'] === 0)             $k['status'] = 'belum';    // belum pernah diperingkat
    elseif ($k['ranked'] !== $k['jumlah'])  $k['status'] = 'usang';    // jumlah beda -> perlu proses ulang
    else                                    $k['status'] = 'sudah';
}
unset($k);

include __DIR__ . '/../../templates/perencanaan/proses_prioritas.php';
?>