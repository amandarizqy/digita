<?php
// modules/penggunaan/upload_tul.php
// Unggah XLSX "Daftar TUL VI-01 yang belum lunas" (laporan AP2T) -> tabel tul_601.
// Pola sama dengan perencanaan/upload_riwayat.php: file dibaca streaming, diproses di latar belakang dan
// disimpan bertahap (tiap paket langsung commit); bila NoTul sudah ada, hanya ThBlRekAwal, ThBlRekAkhir, Lembar, RpTag yang diperbarui (bukan dobel).
//
// Struktur tul_601:
//   NoTul VARCHAR(30) PK | WaktuCetak TINYTEXT | IdPel CHAR(12) | ThBlRekAwal CHAR(6) | ThBlRekAkhir CHAR(6)
//   Lembar INT | RpTag INT | StandBaca INT | TglBaca DATE | NomorPengirim VARCHAR(20) | NamaAkun VARCHAR(20)
//   UnitUp | UnitAp | UnitUpi | StatusData ENUM('AKTIF','TIDAK') | WaktuData TIMESTAMP
//
// CATATAN: IdPel TIDAK dicek ke master_barang; setiap baris valid langsung disimpan ke tul_601.
//   (Pastikan FK tul_601.IdPel -> master_barang.IdPel sudah dihapus di database.)
//
// WILAYAH TUJUAN: sama seperti upload riwayat — UPI dari akun, AP & UP dipilih pengguna sebelum mengunggah.
require_once __DIR__ . '/../../functions/xlsx_reader.php';


// ---- PETA KOLOM: field => alias judul kolom Excel (huruf kecil, tanpa spasi/titik/tanda baca). Ubah di sini bila perlu.
$tul_peta_wajib = [
    'notul'  => ['nomertulvi01', 'nomortulvi01', 'nomertul', 'nomortul', 'notul'],             // -> NoTul
    'cetak'  => ['tglpencetakantulvi01', 'tglpencetakan', 'waktucetak'],                       // -> WaktuCetak
    'idpel'  => ['idpelanggan', 'idpel'],                                                      // -> IdPel
    'awal'   => ['bulanrekeningawal', 'thblrekawal'],                                          // -> ThBlRekAwal
    'akhir'  => ['bulanrekeningakhir', 'thblrekakhir'],                                        // -> ThBlRekAkhir
    'lembar' => ['jumlahlembar', 'lembar'],                                                    // -> Lembar
    'rptag'  => ['rptagihan', 'rptag'],                                                        // -> RpTag
];
$tul_peta_opsi = [                                                                             // boleh tidak ada di file
    'nama'   => ['namapelanggan', 'nama'],                                                     // -> dil.NamaPelanggan (bila masih kosong)
    'stand'  => ['standpemutusan', 'standbaca'],                                               // -> StandBaca
    'tglput' => ['tglpelaksanaanputus', 'tglbaca'],                                            // -> TglBaca
];
$tul_nama = ['notul' => 'Nomer Tul VI-01', 'cetak' => 'Tgl Pencetakan Tul VI-01', 'idpel' => 'Id Pelanggan',
             'awal' => 'Bulan Rekening Awal', 'akhir' => 'Bulan Rekening Akhir', 'lembar' => 'Jumlah Lembar', 'rptag' => 'Rp. Tagihan'];
$tul_int_max = 2147483647;   // batas INT(11) bertanda; lebih dari ini membuat seluruh batch gagal di MySQL strict

// ---- Normalisasi nilai ------------------------------------------------------------
if (!function_exists('tul_header')) {
    function tul_header($v): string { return preg_replace('/[^a-z0-9]/', '', strtolower((string) $v)); }

    function tul_idpel($v): ?string
    {
        $v = trim((string) $v);
        if (preg_match('/^\d+(\.0+)?$/', $v))                  $v = preg_replace('/\.0+$/', '', $v);
        elseif (preg_match('/^\d+(\.\d+)?[eE]\+?\d+$/', $v))   $v = sprintf('%.0f', (float) $v);   // angka ilmiah dari Excel
        else return null;
        if (strlen($v) === 11) $v = '0' . $v;                  // nol di depan hilang oleh Excel
        return preg_match('/^\d{12}$/', $v) ? $v : null;
    }

    function tul_bulan($v): ?string
    {
        $v = preg_replace('/\.0+$/', '', trim((string) $v));
        return preg_match('/^(19|20)\d{2}(0[1-9]|1[0-2])$/', $v) ? $v : null;
    }

    /** null = kosong, false = tidak valid, string = 'Y-m-d H:i:s'. Terima 'Y-m-d H:i:s', 'd/m/Y H:i', YYYYMMDD, serial Excel. */
    function tul_waktu($v)
    {
        $v = trim((string) $v);
        if ($v === '') return null;
        $jam = '(?:[ T](\d{1,2}):(\d{2})(?::(\d{2}))?)?';
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})' . $jam . '/', $v, $m)) { $y = $m[1]; $b = $m[2]; $t = $m[3]; $h = $m[4] ?? 0; $i = $m[5] ?? 0; $s = $m[6] ?? 0; }
        elseif (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})' . $jam . '$#', $v, $m)) { $t = $m[1]; $b = $m[2]; $y = $m[3]; $h = $m[4] ?? 0; $i = $m[5] ?? 0; $s = $m[6] ?? 0; }
        elseif (preg_match('/^(\d{4})(\d{2})(\d{2})(\.0+)?$/', $v, $m)) { $y = $m[1]; $b = $m[2]; $t = $m[3]; $h = $i = $s = 0; }
        elseif (is_numeric($v) && $v > 20000 && $v < 80000) {            // tanggal serial Excel (pecahan = jam)
            $detik = (int) round(((float) $v - 25569) * 86400);
            return gmdate('Y-m-d H:i:s', $detik);
        } else return false;
        if (!checkdate((int) $b, (int) $t, (int) $y) || (int) $h > 23 || (int) $i > 59 || (int) $s > 59) return false;
        return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $y, $b, $t, $h, $i, $s);
    }

    /** Rapikan teks sel: buang spasi ganda/tepi lalu potong sesuai panjang kolom. */
    function tul_teks($v, int $maks): string
    {
        return mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $v)), 0, $maks);
    }

    /**
     * Baris footer/catatan kaki cetakan (mis. "Petugas Cetak : ...", "Page 1 of 1", "Dicetak oleh ...").
     * Footer bisa terdiri dari SATU sel (merge) atau BEBERAPA sel (mis. "Petugas Cetak" di satu kolom dan
     * "Page 1 of 1" di kolom lain). Sebuah baris dianggap footer bila:
     *   - TIDAK ada satu pun selnya yang berupa IdPel angka (12 digit, atau 11 digit yang nolnya hilang), DAN
     *   - (salah satu sel memuat pola footer cetakan, ATAU hanya satu sel terisi yang bukan IdPel alfanumerik 12 karakter).
     * Ini hanya cek per baris. Apakah baris itu benar-benar footer (tidak ada data lagi di bawahnya)
     * diputuskan oleh tul_xlsx_baris().
     */
    function tul_baris_footer(array $sel): bool
    {
        $isi = [];
        foreach ($sel as $v) {
            $v = trim((string) $v);
            if ($v !== '') $isi[] = $v;
        }
        if (!$isi) return false;                                          // baris kosong: urusan tul_xlsx_baris()
        foreach ($isi as $v) if (tul_idpel($v) !== null) return false;     // ada IdPel angka -> baris data, tetap diperiksa

        foreach ($isi as $v) {                                            // pola footer cetakan, berapa pun jumlah selnya
            if (preg_match('/petugas\s*cetak|dicetak|printed\s*(by|on)|\bpage\s*\d+\s*(of|dari|\/)\s*\d+|\bhalaman\s*\d+/iu', $v)) return true;
        }
        if (count($isi) !== 1) return false;
        return !preg_match('/^[A-Za-z0-9]{12}$/', $isi[0]);               // IdPel alfanumerik 12 karakter: tetap diperiksa
    }

    /**
     * Pembungkus xlsx_baris(): membuang footer di AKHIR file, yaitu baris-baris (tul_baris_footer) yang setelahnya
     * sudah tidak ada baris data lagi. Baris seperti ini tidak sampai ke handler, jadi tidak dihitung dibaca/gagal.
     * Baris satu-sel yang MASIH diikuti baris data tetap diteruskan apa adanya (mis. kop surat sebelum judul kolom,
     * atau data nyata yang kolom lainnya kosong), sehingga diperiksa dan bisa ditolak seperti baris biasa.
     * Nomor baris asli ($no) dipertahankan. Hanya baris kandidat footer & baris kosong di antaranya yang ditahan.
     */
    function tul_xlsx_baris(string $file): Generator
    {
        $tunda = [];   // no => sel: kandidat footer (dan baris kosong di sela-selanya) yang belum jelas nasibnya
        foreach (xlsx_baris($file) as $no => $sel) {
            if (tul_baris_footer($sel)) { $tunda[$no] = $sel; continue; }
            if ($tunda && trim(implode('', array_map('strval', $sel))) === '') { $tunda[$no] = $sel; continue; }
            foreach ($tunda as $n => $s) yield $n => $s;   // ternyata masih ada baris data di bawahnya -> bukan footer
            $tunda = [];
            yield $no => $sel;
        }
        // $tunda yang tersisa = footer di akhir file -> dibuang
    }

    /** Bilangan bulat >= 0. null = kosong / bukan angka. */
    function tul_int($v): ?int
    {
        $v = trim((string) $v);
        if ($v === '' || !is_numeric($v) || (float) $v < 0) return null;
        return (int) round((float) $v);
    }
}

// ---- 1. Unit akun yang login (UPI) + pilihan wilayah tujuan (AP -> UP) ------------------
$pesan_sukses = $pesan_error = '';
$hasil   = null;     // ringkasan setelah unggah
$ditolak = [];       // contoh baris ditolak (maks 50): [no, idpel, notul, alasan]

if (empty($_SESSION['pg_csrf'])) $_SESSION['pg_csrf'] = bin2hex(random_bytes(16));
$csrf = $_SESSION['pg_csrf'];

$u         = pg_unit_akun($conn);
$unitUpi   = $u['upi'];
$unit_siap = $unitUpi !== '';

$nama_upi   = $unitUpi;
$opsi_ap    = [];   // [kode => SingkatanNama]
$peta_unit  = [];   // untuk JS dropdown bertingkat
$opsi_up_ap = [];   // [kodeAp => [kodeUp => nama]] untuk validasi server
$sel_ap = trim((string) ($_POST['unit_ap'] ?? ''));
$sel_up = trim((string) ($_POST['unit_up'] ?? ''));

if ($unit_siap) {
    try {
        $w = pg_opsi_wilayah($conn, $u);
        $nama_upi = $w['nama_upi']; $opsi_ap = $w['opsi_ap']; $opsi_up_ap = $w['opsi_up_ap']; $peta_unit = $w['peta'];
    } catch (PDOException $e) {
        $pesan_error = 'Gagal memuat daftar unit: ' . $e->getMessage();
        $unit_siap = false;
    }
}

// ---- 2. Status proses latar belakang (satu per akun) ------------------------------------
$tul_paket   = 200;   // baris per paket; tiap paket langsung commit sehingga lock tabel cepat lepas
$namaAkunInput = mb_substr((string) ($_SESSION['NamaAkun'] ?? ''), 0, 20);
$dasar       = sys_get_temp_dir() . '/tul_' . md5(__DIR__ . '|' . $unitUpi . '|' . $namaAkunInput);
$file_status = $dasar . '.json';
$kunci       = fopen($dasar . '.lock', 'c');
$berjalan    = !flock($kunci, LOCK_EX | LOCK_NB);      // lock dipegang proses lain = masih berjalan

$tulis_status = function (array $s) use ($file_status) {
    file_put_contents($file_status . '.tmp', json_encode($s, JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
    rename($file_status . '.tmp', $file_status);
};

/** Jalankan 1 statement (autocommit). Deadlock / lock wait timeout diulang sampai 3 kali. */
$jalankan = function (string $sql, array $param) use ($conn) {
    for ($coba = 1; ; $coba++) {
        try {
            $st = $conn->prepare($sql);
            $st->execute($param);
            return $st;
        } catch (PDOException $e) {
            if ($coba >= 3 || !in_array((int) ($e->errorInfo[1] ?? 0), [1205, 1213], true)) throw $e;
            usleep(300000 * $coba);
        }
    }
};

// ---- 3. Pekerjaan di latar belakang: baca file lalu simpan bertahap ----------------------
$proses = function (string $path, array $status, string $tujuanUpi, string $tujuanAp, string $tujuanUp)
    use ($conn, $jalankan, $tulis_status, $tul_paket, $tul_peta_wajib, $tul_peta_opsi, $tul_nama, $tul_int_max, $namaAkunInput) {
    $t0 = microtime(true);
    $baris = []; $nama_dil = []; $ditolak = [];
    $dibaca = $tolak = $duplikat = $bentrok = $tersimpan = 0;
    $peta = null;

    try {
        foreach (tul_xlsx_baris($path) as $no => $sel) {
            // a. cari baris judul kolom (laporan AP2T punya kop surat + judul 2 tingkat; yang dipakai baris berisi "Id Pelanggan")
            if ($peta === null) {
                if ($no > 20) throw new RuntimeException('Baris judul kolom tidak ditemukan pada 20 baris pertama.');
                $kol = [];
                foreach ($sel as $huruf => $nilai) $kol[tul_header($nilai)] = $huruf;
                if (!isset($kol['idpelanggan']) && !isset($kol['idpel'])) continue;

                $peta = [];
                foreach ($tul_peta_wajib + $tul_peta_opsi as $field => $alias) {
                    foreach ($alias as $a) if (isset($kol[$a])) { $peta[$field] = $kol[$a]; break; }
                }
                $kurang = array_diff(array_keys($tul_peta_wajib), array_keys($peta));
                if ($kurang) throw new RuntimeException('Kolom wajib tidak ditemukan: ' . implode(', ', array_map(fn($k) => $tul_nama[$k], $kurang)) . '.');
                continue;
            }

            // b. baris data
            if (trim(implode('', $sel)) === '') continue;
            if (strtoupper(trim((string) reset($sel))) === 'TOTAL') continue;   // baris jumlah di akhir laporan
            $dibaca++;
            $g = fn($field) => isset($peta[$field]) ? ($sel[$peta[$field]] ?? '') : '';

            $notul = trim((string) $g('notul'));
            $id    = tul_idpel($g('idpel'));
            $cetak = tul_teks($g('cetak'), 50);             // WaktuCetak = TINYTEXT: simpan teks apa adanya (sama dengan bot)
            if (is_numeric($cetak) && $cetak > 20000 && $cetak < 80000) $cetak = gmdate('Y-m-d H:i:s', (int) round(((float) $cetak - 25569) * 86400));   // sel Excel yang terbaca angka serial
            $awal  = tul_bulan($g('awal'));
            $akhir = tul_bulan($g('akhir'));
            $lbr   = tul_int($g('lembar'));
            $tag   = tul_int($g('rptag'));
            $stand = tul_int($g('stand'));                  // opsional: tidak valid / kosong -> NULL
            $tglp  = tul_waktu($g('tglput'));               // opsional
            $tglp  = is_string($tglp) ? substr($tglp, 0, 10) : null;

            $alasan = ($notul === '' || mb_strlen($notul) > 30) ? 'Nomer Tul kosong atau lebih dari 30 karakter'
                    : ($id === null ? 'IdPel harus 12 digit angka'
                    : ($cetak === '' ? 'Tgl Pencetakan kosong'
                    : ($awal === null ? 'Bulan Rekening Awal harus format YYYYMM'
                    : ($akhir === null ? 'Bulan Rekening Akhir harus format YYYYMM'
                    : ($awal > $akhir ? 'Bulan Rekening Awal lebih besar dari Akhir'
                    : ($lbr === null || $lbr < 1 ? 'Jumlah Lembar kosong / bukan angka'
                    : ($tag === null ? 'Rp. Tagihan kosong / bukan angka'
                    : (max($lbr, $tag, (int) $stand) > $tul_int_max ? 'Angka melebihi batas kolom (INT)' : null))))))));
            if ($alasan !== null) {
                $tolak++;
                if (count($ditolak) < 50) $ditolak[] = [$no, (string) $g('idpel'), $notul, $alasan];
                continue;
            }

            if (isset($baris[$notul])) $duplikat++;          // baris terakhir yang dipakai
            $baris[$notul] = [$no, $notul, $cetak, $id, $awal, $akhir, $lbr, $tag, $stand, $tglp];
            $nm = trim(preg_replace('/\s+/', ' ', (string) $g('nama')));
            if ($nm !== '') $nama_dil[$id] = mb_substr($nm, 0, 50);
        }
        if ($peta === null) throw new RuntimeException('Baris judul kolom (Id Pelanggan, Nomer Tul VI-01, ...) tidak ditemukan.');

        // simpan bertahap, TANPA transaksi pembungkus. NoTul diurutkan untuk mengurangi deadlock.
        ksort($baris);
        $status['total'] = count($baris);
        $tulis_status($status);

        $head = "INSERT INTO tul_601 (NoTul, WaktuCetak, IdPel, ThBlRekAwal, ThBlRekAkhir, Lembar, RpTag, StandBaca, TglBaca, NamaAkun, UnitUp, UnitAp, UnitUpi, StatusData, WaktuData) VALUES ";
        $tail = " ON DUPLICATE KEY UPDATE ThBlRekAwal = VALUES(ThBlRekAwal), ThBlRekAkhir = VALUES(ThBlRekAkhir), Lembar = VALUES(Lembar), RpTag = VALUES(RpTag)";
        $satu = "(?,?,?,?,?,?,?,?,?,?,?,?,?,'AKTIF',NOW())";
        $isi  = fn($b) => [$b[1], $b[2], $b[3], $b[4], $b[5], $b[6], $b[7], $b[8], $b[9], $namaAkunInput, $tujuanUp, $tujuanAp, $tujuanUpi];

        foreach (array_chunk($baris, $tul_paket) as $paket) {
            // a. tolak NoTul milik wilayah LAIN (dicek tepat sebelum paket ini disimpan)
            $notul = array_map(fn($b) => $b[1], $paket);
            $st = $jalankan('SELECT NoTul, UnitUp, UnitAp, UnitUpi FROM tul_601 WHERE NoTul IN (' . implode(',', array_fill(0, count($notul), '?')) . ')', $notul);
            $lain = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $ada) {
                if ((string) $ada['UnitUp'] === $tujuanUp && (string) $ada['UnitAp'] === $tujuanAp && (string) $ada['UnitUpi'] === $tujuanUpi) continue;
                $lain[strtoupper((string) $ada['NoTul'])] = true;
            }
            $simpan = [];
            foreach ($paket as $b) {
                if (!isset($lain[strtoupper($b[1])])) { $simpan[] = $b; continue; }
                $bentrok++; $tolak++;
                if (count($ditolak) < 50) $ditolak[] = [$b[0], $b[3], $b[1], 'Nomer Tul sudah tercatat pada wilayah lain'];
            }

            // b. tul_601: satu paket = satu statement. Bila gagal, ulangi per baris agar baris bermasalah saja yang ditolak.
            $berhasil = [];
            if ($simpan) {
                try {
                    $jalankan($head . implode(',', array_fill(0, count($simpan), $satu)) . $tail, array_merge(...array_map($isi, $simpan)));
                    $berhasil = $simpan;
                } catch (PDOException $e) {
                    foreach ($simpan as $b) {
                        try {
                            $jalankan($head . $satu . $tail, $isi($b));
                            $berhasil[] = $b;
                        } catch (PDOException $e2) {
                            $tolak++;
                            if (count($ditolak) < 50) $ditolak[] = [$b[0], $b[3], $b[1], 'Gagal disimpan: ' . $e2->getMessage()];
                        }
                    }
                }
            }
            $tersimpan += count($berhasil);

            // c. lengkapi Nama di DIL yang masih kosong
            $nama = array_intersect_key($nama_dil, array_flip(array_map(fn($b) => $b[3], $berhasil)));
            if ($nama) {
                ksort($nama);
                $case = $param = [];
                foreach ($nama as $id => $nm) { $case[] = 'WHEN ? THEN ?'; array_push($param, (string) $id, $nm); }
                foreach (array_keys($nama) as $id) $param[] = (string) $id;
                $jalankan("UPDATE dil SET Nama = CASE IdPel " . implode(' ', $case) . " END WHERE IdPel IN (" . implode(',', array_fill(0, count($nama), '?')) . ") AND (Nama IS NULL OR Nama = '')", $param);
            }

            $status['diproses'] += count($paket);
            $status['tersimpan'] = $tersimpan;
            $tulis_status($status);
            usleep(50000);                                  // jeda singkat: beri giliran proses lain
        }
        $status['state'] = 'selesai';
    } catch (Throwable $e) {
        $status['state'] = 'gagal';
        $status['pesan'] = $e->getMessage();
    }

    $status['ditolak'] = $ditolak;
    $status['hasil'] = ['dibaca' => $dibaca, 'tersimpan' => $tersimpan, 'duplikat' => $duplikat, 'ditolak' => $tolak, 'bentrok' => $bentrok,
                        'durasi' => round(microtime(true) - $t0, 2), 'nama' => $status['nama'], 'wilayah' => $status['wilayah']];
    $tulis_status($status);
    @unlink($path);
};

// ---- 4. Terima unggahan ------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $f = $_FILES['file_xlsx'] ?? null;

    if (!hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) {
        $pesan_error = 'Sesi formulir tidak valid. Muat ulang halaman lalu coba lagi.';
    } elseif (!$unit_siap) {
        $pesan_error = $pesan_error ?: 'Akun Anda belum memiliki Unit UPI di master pengguna.';
    } elseif (!isset($opsi_ap[$sel_ap]) || !isset($opsi_up_ap[$sel_ap][$sel_up])) {
        $pesan_error = 'Pilih Unit AP dan Unit UP tujuan terlebih dahulu (UP harus berada di bawah AP yang dipilih).';
    } elseif ($f === null || in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
        $pesan_error = 'File melebihi batas server (upload_max_filesize ' . ini_get('upload_max_filesize') . ', post_max_size ' . ini_get('post_max_size') . ').';
    } elseif ($f['error'] !== UPLOAD_ERR_OK) {
        $pesan_error = 'Pilih file .xlsx terlebih dahulu.';
    } elseif (strtolower(pathinfo($f['name'], PATHINFO_EXTENSION)) !== 'xlsx' || file_get_contents($f['tmp_name'], false, null, 0, 2) !== 'PK') {
        $pesan_error = 'Format file harus .xlsx (Excel).';
    } elseif ($berjalan) {
        $pesan_error = 'Unggahan sebelumnya masih diproses. Tunggu sampai selesai.';
    } elseif (!move_uploaded_file($f['tmp_name'], $path = $dasar . '.xlsx')) {
        $pesan_error = 'Gagal menyimpan file sementara di server.';
    } else {
        $status = ['state' => 'proses', 'mulai' => time(), 'nama' => $f['name'], 'total' => 0, 'diproses' => 0, 'tersimpan' => 0,
                   'wilayah' => $nama_upi . ' › ' . $opsi_ap[$sel_ap] . ' › ' . $opsi_up_ap[$sel_ap][$sel_up]];
        $tulis_status($status);
        $berjalan = true;

        // Dijalankan setelah halaman selesai dikirim ke browser
        register_shutdown_function(function () use ($proses, $path, $status, $unitUpi, $sel_ap, $sel_up, $kunci) {
            ignore_user_abort(true);
            set_time_limit(0);
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // agar halaman lain tidak ikut menunggu
            if (function_exists('fastcgi_finish_request'))       fastcgi_finish_request();
            elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
            else { while (ob_get_level() > 0) http_response_code() === 303 ? ob_end_clean() : ob_end_flush(); flush(); }
            $proses($path, $status, $unitUpi, $sel_ap, $sel_up);
            flock($kunci, LOCK_UN);
        });

        // Alihkan supaya muat ulang (F5) tidak mengirim file lagi
        if (!headers_sent()) { header('Location: ' . $_SERVER['REQUEST_URI'], true, 303); header('Content-Length: 0'); header('Connection: close'); exit; }
    }
}

// ---- 5. Tampilkan status unggahan terakhir (24 jam) ---------------------------------------
$status = is_file($file_status) ? json_decode((string) file_get_contents($file_status), true) : null;
if ($pesan_error === '' && $status && time() - $status['mulai'] < 86400) {
    if ($status['state'] === 'proses' && $berjalan) {
        $pesan_sukses = 'File ' . $status['nama'] . ' sedang diproses di server'
            . ($status['total'] ? ': ' . number_format($status['diproses'], 0, ',', '.') . ' dari ' . number_format($status['total'], 0, ',', '.') . ' baris' : ' (membaca file)')
            . '. Halaman boleh ditinggalkan. Muat ulang untuk melihat perkembangan.';
    } elseif ($status['state'] === 'selesai') {
        $hasil = $status['hasil']; $ditolak = $status['ditolak'];
        if ($hasil['tersimpan']) $pesan_sukses = 'Berhasil memproses ' . number_format($hasil['tersimpan'], 0, ',', '.') . ' baris TUL VI-01 untuk wilayah ' . $hasil['wilayah'] . '.';
        else $pesan_error = 'Tidak ada baris valid yang bisa disimpan.';
    } else {
        $pesan_error = 'Proses file ' . $status['nama'] . ' berhenti: ' . ($status['pesan'] ?? 'dihentikan server')
            . ' (' . $status['tersimpan'] . ' baris sudah tersimpan). Unggah ulang file yang sama untuk melanjutkan.';
    }
}
if (!$berjalan) flock($kunci, LOCK_UN);

include __DIR__ . '/../../templates/penggunaan/upload_tul.php';