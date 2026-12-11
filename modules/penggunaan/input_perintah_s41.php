<?php
// modules/penggunaan/input_perintah.php  -  Input Perintah (kirim ke perangkat lewat SMS Gateway)
// Sumber (tab) : 'putus' = VIEW vw_tiket_putus_s41_open  (tiket putus yang masih open  -> perintah PLNOFF),
//                'nyala' = VIEW vw_tiket_nyala_s41_open  (tiket nyala yang masih open  -> perintah PLNON),
//                'padam' = VIEW vw_tiket_putus_s41_padam  (tiket padam -> perintah PLNON / PLNSTATUS),
//                'barang' = VIEW vw_terpasang_s41 (perangkat manual, tanpa tiket). Semua dibatasi wilayah akun (kode unit session, pg_scope()).
//                Kedua view tiket sudah terurut, jadi dibaca apa adanya (tanpa ORDER BY / GROUP BY tambahan) dan dikirim sesuai urutan itu.
//                Nomor tujuan = NomorBarang. View HANYA DIBACA.
// Perintah  : pilihan tetap di bawah (PLNOFF, PLNON, PLNSTATUS); TIDAK lagi dari tabel baku_outbox.
// Pengiriman: INSERT ke tabel `sms_outbox` ($tabel_outbox) dengan Status = 'Reserved'; service Python (smsd/gateway_sms.py)
//             mengambil Status 'Reserved', mengirim lewat modem, lalu mengubah Status menjadi 'SendingOK' / 'SendingError'.
//             Balasan perangkat masuk ke `inbox` (Processed = 'false').
// CreatorID : 'digita:<NamaAkun>:<NoRef>' atau 'digita:<NamaAkun>:<NoRef>:<Tiket>' (bila dikirim dari tiket) -> dipakai Monitoring Perintah
//             dan juga untuk menandai tiket yang SUDAH diantrekan (CreatorID berakhiran ':<Tiket>' + TextDecoded = perintah).
// Tombol "Kirim Semua": mengantrekan perintah saran (PLNOFF / PLNON) untuk seluruh tiket open yang belum diantrekan (maks. $maks_kirim, urut view).
// Tab 'proses' (Tiket Proses): tiket yang SUDAH dikirimi perintah (ada di sms_outbox) tetapi BELUM ada tindakannya:
//                - Tiket Putus : sudah dikirim PLNOFF, tetapi belum muncul di vw_tiket_putus_s41_padam
//                - Tiket Nyala : sudah dikirim PLNON,  tetapi masih ada di vw_tiket_nyala_s41_open (belum ada tindakan nyala)
//                Bila sejak perintah dikirim sudah >= $batas_gagal_menit menit dan tindakan belum ada -> "Gagal Di Proses".
//                Kolom WaktuData (view tiket) ditampilkan & dipakai untuk memperjelas keterangan gagal. Tombol "Kirim Ulang Semua Gagal" tersedia.

$pesan_sukses = '';
$pesan_error  = '';
$maks_kirim   = 50;      // batas perangkat/tiket per sekali kirim
$batas_gagal_menit = 5;  // Tiket Proses: perintah sudah dikirim selama ini (menit) tetapi belum ada tindakan -> "Gagal Di Proses"
$batas_detik  = $batas_gagal_menit * 60;
$waktudata_kol = ['putus' => 'WaktuData', 'nyala' => 'WaktuData'];   // nama kolom WaktuData di view tiket open (putus / nyala); isi '' bila view tidak memilikinya

$sumber_barang = 'vw_terpasang_s41';
$tabel_outbox  = 'sms_outbox';   // tabel antrean SMS; bila di database lain tulis 'namadb.sms_outbox'
$tiket_cfg = [   // sumber tiket: view open, kolom kunci, label, perintah yang disarankan
    'putus' => ['tabel' => 'vw_tiket_putus_s41_open', 'pk' => 'TiketPutusS41', 'label' => 'Tiket Putus', 'saran' => 'PLNOFF'],
    'nyala' => ['tabel' => 'vw_tiket_nyala_s41_open', 'pk' => 'TiketNyala',    'label' => 'Tiket Nyala', 'saran' => 'PLNON'],
    'padam' => ['tabel' => 'vw_tiket_putus_s41_padam', 'pk' => 'TiketPutusS41', 'label' => 'Tiket Padam', 'saran' => 'PLNON'],
];
$sumber = (string) ($_POST['sumber'] ?? $_GET['sumber'] ?? 'putus');
if (!isset($tiket_cfg[$sumber]) && !in_array($sumber, ['barang', 'proses'], true)) $sumber = 'putus';
$saran_cmd = $tiket_cfg[$sumber]['saran'] ?? '';
if ($sumber === 'proses') $saran_cmd = 'AUTO';   // kirim ulang sesuai jenis tiket (Putus -> PLNOFF, Nyala -> PLNON)
foreach (array_merge([$sumber_barang], array_column($tiket_cfg, 'tabel')) as $id) if (!preg_match('/^\w+$/', $id)) throw new RuntimeException('Nama view tidak valid.');
if (!preg_match('/^\w+(\.\w+)?$/', $tabel_outbox)) throw new RuntimeException('Nama tabel outbox tidak valid.');
$tb_out = '`' . str_replace('.', '`.`', $tabel_outbox) . '`';

/** Kolom tampil per tab tiket (urut kiri-kanan). Ubah nama kolom view di sini bila berbeda. 'sql' = ekspresi SELECT (v = view tiket);
 *  NomorModem & ImeiModem diambil dari view terpasang lewat IdPel + NomorBarang (subquery, agar urutan view tidak berubah). */
$kolom_tampil = []; $kolom_def = [];
if (isset($tiket_cfg[$sumber])) {
    $pk_t = $tiket_cfg[$sumber]['pk'];
    $sub_brg = fn(string $f) => "(SELECT MIN(tb.$f) FROM `$sumber_barang` tb WHERE tb.IdPel = v.IdPel AND tb.NomorBarang = v.NomorBarang)";
    $kolom_def = [
        'Kode'          => ['label' => $tiket_cfg[$sumber]['label'], 'sql' => "v.$pk_t",              'cls' => 'font-monospace fw-semibold small'],
        'TiketPutus'    => ['label' => 'Tiket Putus',  'sql' => 'v.TiketPutusS41',                    'cls' => 'font-monospace small'],
        'JenisTiket'    => ['label' => 'Jenis Tiket',  'sql' => 'v.JenisTiket',                       'cls' => ''],
        'NoTUL'         => ['label' => 'No TUL',       'sql' => 'v.NoTUL',                            'cls' => 'font-monospace small'],
        'IdPel'         => ['label' => 'IdPel',        'sql' => 'v.IdPel',                            'cls' => 'font-monospace'],
        'NamaPelanggan' => ['label' => 'Nama',         'sql' => "NULLIF(v.Nama,'')",                  'cls' => ''],
        'ThBlRek'       => ['label' => 'ThBlRek (Periode)', 'sql' => 'v.ThblRek',                     'cls' => 'font-monospace'],
        'GolTar'        => ['label' => 'GolTar',       'sql' => 'v.GolTar',                           'cls' => 'font-monospace'],
        'Daya'          => ['label' => 'Daya',         'sql' => 'v.Daya',                             'cls' => 'font-monospace text-end'],
        'NomorBarang'   => ['label' => 'Nomor Barang', 'sql' => 'v.NomorBarang',                      'cls' => 'font-monospace'],
        'NomorModem'    => ['label' => 'Nomor Modem',  'sql' => $sub_brg('NomorModem'),               'cls' => 'font-monospace'],
        'ImeiModem'     => ['label' => 'IMEI Modem',   'sql' => $sub_brg('ImeiModem'),                'cls' => 'font-monospace small'],
    ];
    $kolom_tampil = ['Kode', 'JenisTiket', 'NoTUL', 'IdPel', 'NamaPelanggan', 'ThBlRek', 'GolTar', 'Daya', 'NomorBarang', 'NomorModem', 'ImeiModem'];   // putus & padam
    if ($sumber === 'nyala') {   // view nyala tidak punya NoTUL & ImeiModem -> tidak ditampilkan; ditambah Tiket Putus setelah Tiket Nyala
        $kolom_tampil = array_values(array_diff($kolom_tampil, ['NoTUL', 'ImeiModem']));
        array_splice($kolom_tampil, 1, 0, ['TiketPutus']);
    }                                                                       // nyala: + Tiket Putus setelah Tiket Nyala
}

/** Kondisi SQL status relay: nilai bisa 'ON'/'OFF' atau teks hasil balasan perangkat (mis. 'LISTRIK MENYALA - BERHASIL (RELAY NC)'). */
$sql_relay_on  = "(b.StatusRelay = 'ON'  OR b.StatusRelay LIKE '%MENYALA%' OR b.StatusRelay LIKE '%RELAY NC%')";
$sql_relay_off = "(b.StatusRelay = 'OFF' OR b.StatusRelay LIKE '%PADAM%' OR b.StatusRelay LIKE '%MATI%' OR b.StatusRelay LIKE '%RELAY NO%')";

/** SQL "tiket ini sudah diantrekan di sms_outbox untuk perintah tsb" ($kolom = kolom kunci tiket, mis. v.TiketPutusS41). */
$sql_antre = function (string $kolom, string $cmd) use ($conn, $tb_out): string {
    return "EXISTS (SELECT 1 FROM $tb_out o WHERE o.TextDecoded = " . $conn->quote($cmd)
         . " AND RIGHT(o.CreatorID, CHAR_LENGTH(CONCAT(':', $kolom))) = CONCAT(':', $kolom))";
};

/** Pilihan perintah. 'bahaya' = berdampak langsung ke pelanggan (butuh konfirmasi tegas). */
$daftar_perintah = [
    'PLNOFF'    => ['label' => 'Matikan listrik',  'bahaya' => true],
    'PLNON'     => ['label' => 'Nyalakan listrik', 'bahaya' => true],
    'PLNSTATUS' => ['label' => 'Cek status',       'bahaya' => false],
];

// Pembatasan per tab: Tiket Putus tidak boleh PLNON, Tiket Nyala & Tiket Padam tidak boleh PLNOFF (tab Perangkat manual: semua perintah).
// Dibuang dari daftar yang sama sehingga berlaku di dropdown sekaligus validasi saat POST.
if ($sumber === 'putus') unset($daftar_perintah['PLNON']);
elseif ($sumber === 'nyala' || $sumber === 'padam') unset($daftar_perintah['PLNOFF']);
elseif ($sumber === 'proses') $daftar_perintah = [   // Tiket Proses: kirim ulang otomatis sesuai jenis tiket, atau cek status
    'AUTO'      => ['label' => 'Kirim ulang sesuai jenis tiket (Putus → PLNOFF, Nyala → PLNON)', 'bahaya' => true],
    'PLNSTATUS' => $daftar_perintah['PLNSTATUS'],
];

if (empty($_SESSION['pg_csrf'])) $_SESSION['pg_csrf'] = bin2hex(random_bytes(16));
$csrf = $_SESSION['pg_csrf'];

$u         = pg_unit_akun($conn);
$unit_siap = $u['upi'] !== '';

/** Nomor telepon -> format +62xxxxxxxxxx; null bila tidak valid. */
if (!function_exists('pr_nomor')) {
    function pr_nomor($v): ?string
    {
        $v = preg_replace('/[\s\-().]/', '', trim((string) $v));
        if ($v === '') return null;
        if ($v[0] === '+')               $n = substr($v, 1);
        elseif (strpos($v, '62') === 0)  $n = $v;
        elseif ($v[0] === '0')           $n = '62' . substr($v, 1);
        else                             $n = '62' . $v;
        return preg_match('/^62[1-9]\d{7,12}$/', $n) ? '+' . $n : null;
    }

    /** Status relay -> true (menyala/ON), false (padam/OFF), null (belum diketahui). */
    function pr_relay_on($v): ?bool
    {
        $v = strtoupper(trim((string) $v));
        if ($v === '') return null;
        if ($v === 'OFF' || preg_match('/PADAM|MATI|RELAY NO\b/', $v)) return false;
        if ($v === 'ON'  || preg_match('/MENYALA|RELAY NC\b/', $v))    return true;
        return null;
    }

    /** Antrekan satu SMS ke tabel sms_outbox dengan Status 'Reserved' (diambil service Python). $tb = nama tabel ber-backtick. SenderID = IMEI modem perangkat. */
    function pr_antrekan_sms(PDO $conn, string $tb, string $tujuan, string $teks, ?string $imei, string $pembuat): void
    {
        $st = $conn->prepare("INSERT INTO $tb (DestinationNumber, TextDecoded, SenderID, CreatorID, Status) VALUES (?, ?, ?, ?, 'Reserved')");
        $st->execute([$tujuan, $teks, $imei, $pembuat]);
    }

    /** Detik -> teks singkat ("7 mnt 12 dtk", "2 jam 5 mnt", ...). */
    function pr_durasi(int $d): string
    {
        $d = max(0, $d);
        if ($d < 60)    return $d . ' dtk';
        if ($d < 3600)  return intdiv($d, 60) . ' mnt' . ($d % 60 ? ' ' . ($d % 60) . ' dtk' : '');
        if ($d < 86400) return intdiv($d, 3600) . ' jam' . (intdiv($d % 3600, 60) ? ' ' . intdiv($d % 3600, 60) . ' mnt' : '');
        return intdiv($d, 86400) . ' hari' . (intdiv($d % 86400, 3600) ? ' ' . intdiv($d % 86400, 3600) . ' jam' : '');
    }

    /** Tiket Proses: tentukan [gagal?, keterangan] dari satu baris (Jenis, Detik, StatusSms, WaktuKirim, WaktuData). */
    function pr_proses_info(array $r, int $batas): array
    {
        $detik = max(0, (int) ($r['Detik'] ?? 0));
        $putus = ($r['Jenis'] ?? '') === 'putus';
        $kata  = $putus ? 'padam' : 'nyala';
        $st    = trim((string) ($r['StatusSms'] ?? ''));
        $err   = (bool) preg_match('/error|failed/i', $st);
        $wk    = !empty($r['WaktuKirim']) ? strtotime((string) $r['WaktuKirim']) : false;
        $wd    = !empty($r['WaktuData'])  ? strtotime((string) $r['WaktuData'])  : false;

        if ($detik < $batas) {
            if ($err)                                                    $sms = "SMS gagal dikirim modem ($st)";
            elseif ($st === '' || strcasecmp($st, 'Reserved') === 0)     $sms = 'SMS menunggu diambil gateway';
            else                                                         $sms = 'SMS terkirim, menunggu respon perangkat';
            return [false, "$sms. Menunggu tindakan $kata, sisa waktu tunggu " . pr_durasi($batas - $detik) . '.'];
        }

        $awal = "Belum ada tindakan $kata " . pr_durasi($detik) . ' sejak perintah dikirim. ';
        if ($err)                                                    return [true, $awal . "SMS gagal dikirim oleh modem/gateway (status $st)."];
        if ($st === '' || strcasecmp($st, 'Reserved') === 0)         return [true, $awal . 'SMS belum diambil gateway SMS (status Reserved), periksa service gateway.'];
        if ($wd !== false && $wk !== false && $wd >= $wk)            return [true, $awal . 'SMS terkirim dan perangkat sudah mengirim data (' . $r['WaktuData'] . '), tetapi tindakan ' . $kata . ' belum tercatat'
                                                                              . ($putus ? ' di Tiket Padam.' : ' (tiket masih open).')];
        if ($wd !== false)                                           return [true, $awal . 'SMS terkirim, tetapi perangkat belum mengirim data baru sejak perintah (data terakhir ' . $r['WaktuData'] . ').'];
        return [true, $awal . 'SMS terkirim, perangkat tidak merespon / belum ada data baru.'];
    }
}

// ---- filter daftar ----
$keyword = trim($_GET['keyword'] ?? '');
$relay   = in_array($_GET['relay'] ?? '', ['ON', 'OFF'], true) ? $_GET['relay'] : '';
// status antrean SMS tiket open: SEMUA = semua tiket open (default; yang sudah dikirim tetap tampil selama masih ada di view), BELUM = belum diantrekan, SUDAH = sudah diantrekan
$antrean = in_array($_GET['antrean'] ?? 'SEMUA', ['BELUM', 'SUDAH', 'SEMUA'], true) ? ($_GET['antrean'] ?? 'SEMUA') : 'SEMUA';
$limit   = (int) ($_GET['limit'] ?? 25);
if (!in_array($limit, [10, 25, 50, 100], true)) $limit = 25;
$hal     = max(1, (int) ($_GET['hal'] ?? 1));
// Tiket Proses: filter status (SEMUA / PROSES = sedang diproses / GAGAL = gagal di proses) dan jenis tiket
$status_p = in_array($_GET['status'] ?? 'SEMUA', ['SEMUA', 'PROSES', 'GAGAL'], true) ? ($_GET['status'] ?? 'SEMUA') : 'SEMUA';
$jenis_p  = in_array($_GET['jenis'] ?? '', ['putus', 'nyala'], true) ? $_GET['jenis'] : '';

/** Tiket Proses: ambil tiket yang SUDAH dikirimi perintah (INNER JOIN SMS terakhir di sms_outbox untuk perintah utamanya: PLNOFF / PLNON)
 *  tetapi BELUM ada tindakan: putus -> belum ada di vw_tiket_putus_s41_padam; nyala -> masih ada di vw_tiket_nyala_s41_open.
 *  Hasil: baris gabungan putus + nyala (wilayah akun), dengan WaktuKirim, StatusSms, Detik (selisih detik sejak dikirim, jam database). */
$ambil_proses = function (string $kw) use ($conn, $u, $tiket_cfg, $tb_out, $sumber_barang, $waktudata_kol): array {
    $hasil = [];
    foreach (['putus', 'nyala'] as $j) {
        $c = $tiket_cfg[$j]; $pk = $c['pk']; $vw = $c['tabel']; $cmdq = $conn->quote($c['saran']);
        $p = []; $scope = pg_scope($u, 'v', 'Unit', $p);
        $wd = (string) ($waktudata_kol[$j] ?? '');
        $wd_sql = ($wd !== '' && preg_match('/^\w+$/', $wd)) ? "v.$wd" : 'NULL';
        $w = [$scope];
        if ($j === 'putus') $w[] = "NOT EXISTS (SELECT 1 FROM `{$tiket_cfg['padam']['tabel']}` pd WHERE pd.$pk = v.$pk)";   // sudah masuk Tiket Padam = sudah ada tindakan
        if ($kw !== '') {
            $w[] = "(v.$pk LIKE :k1 OR v.IdPel LIKE :k2 OR v.NomorBarang LIKE :k3 OR v.Nama LIKE :k4)";
            foreach (['k1', 'k2', 'k3', 'k4'] as $k) $p[":$k"] = '%' . $kw . '%';
        }
        $st = $conn->prepare("SELECT '$j' AS Jenis, v.$pk AS Kode, v.JenisTiket, v.IdPel, NULLIF(v.Nama,'') AS Nama, v.ThblRek, v.GolTar, v.Daya, v.NomorBarang,
                                     (SELECT MIN(tb.NomorModem) FROM `$sumber_barang` tb WHERE tb.IdPel = v.IdPel AND tb.NomorBarang = v.NomorBarang) AS NomorModem,
                                     $wd_sql AS WaktuData, o.InsertIntoDB AS WaktuKirim, o.Status AS StatusSms,
                                     TIMESTAMPDIFF(SECOND, o.InsertIntoDB, NOW()) AS Detik
                              FROM `$vw` v
                              JOIN $tb_out o ON o.ID = (SELECT MAX(o2.ID) FROM $tb_out o2 WHERE o2.TextDecoded = $cmdq
                                                        AND RIGHT(o2.CreatorID, CHAR_LENGTH(CONCAT(':', v.$pk))) = CONCAT(':', v.$pk))
                              WHERE " . implode(' AND ', $w));
        $st->execute($p);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $hasil[] = $r;
    }
    return $hasil;
};

if (!empty($_SESSION['pg_flash'])) {
    $fl = $_SESSION['pg_flash']; unset($_SESSION['pg_flash']);
    $pesan_sukses = $fl['sukses'] ?? ''; $pesan_error = $fl['error'] ?? '';
}

// ---------------------------------------------------------
// KIRIM PERINTAH (POST)
// ---------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $cmd     = (string) ($_POST['cmd'] ?? '');
    $targets = array_values(array_unique(array_map('strval', (array) ($_POST['pilih'] ?? []))));
    $akun    = (string) ($_SESSION['NamaAkun'] ?? '');
    $semua   = $sumber !== 'barang' && ($_POST['semua'] ?? '') === '1';   // tombol "Kirim Semua": seluruh tiket open yang belum diantrekan
    if ($semua) $cmd = $saran_cmd;
    $csrf_ok = hash_equals($csrf, (string) ($_POST['csrf'] ?? ''));

    if ($csrf_ok && $semua && $unit_siap && isset($daftar_perintah[$cmd])) {
        try {
            // urutan view dipertahankan (view sudah terurut); hanya yang belum diantrekan, maks. $maks_kirim
            if ($sumber === 'proses') {   // kirim ulang semua tiket "Gagal Di Proses" (yang paling lama menunggu lebih dulu)
                $gagal_p = array_values(array_filter($ambil_proses(''), fn($r) => (int) $r['Detik'] >= $batas_detik));
                usort($gagal_p, fn($x, $y) => (int) $y['Detik'] <=> (int) $x['Detik']);
                $targets = array_map(fn($r) => $r['Jenis'] . ':' . $r['Kode'], array_slice($gagal_p, 0, $maks_kirim));
            } else {
            $c = $tiket_cfg[$sumber]; $pk = $c['pk']; $p = [];
            $scope = pg_scope($u, 'v', 'Unit', $p);
            $st = $conn->prepare("SELECT v.$pk FROM `{$c['tabel']}` v WHERE $scope AND NOT " . $sql_antre("v.$pk", $cmd) . ' LIMIT ' . (int) $maks_kirim);
            $st->execute($p);
            $targets = array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
            }
        } catch (PDOException $e) {
            $targets = [];
            $pesan_error = 'Gagal membaca tiket open: ' . pg_e($e->getMessage());
        }
    }

    if (!$csrf_ok) {
        $pesan_error = 'Sesi formulir tidak valid. Muat ulang halaman lalu coba lagi.';
    } elseif (!$unit_siap || $akun === '') {
        $pesan_error = 'Akun Anda belum memiliki Unit UPI / sesi tidak valid, sehingga perintah tidak dapat dikirim.';
    } elseif (!isset($daftar_perintah[$cmd])) {
        $pesan_error = 'Pilih perintah yang akan dikirim.';
    } elseif ($semua && !$targets) {
        $pesan_error = $pesan_error ?: ($sumber === 'proses' ? 'Tidak ada tiket berstatus Gagal Di Proses.' : 'Tidak ada tiket open yang belum diantrekan.');
    } elseif (!$targets) {
        $pesan_error = 'Pilih minimal satu perangkat.';
    } elseif (count($targets) > $maks_kirim) {
        $pesan_error = "Maksimal $maks_kirim perangkat per pengiriman.";
    } else {
        try {
            // target dibaca ulang dari database (bukan dari form) dan harus berada di wilayah akun
            $p = []; $ph = [];
            foreach ($targets as $i => $no) { $ph[] = ":n$i"; $p[":n$i"] = $no; }
            $daftar = [];   // kode => [label, nomor, creatorID, sudah, imei, perintah]
            if ($sumber === 'proses') {
                // target berbentuk 'putus:<TiketPutusS41>' / 'nyala:<TiketNyala>'; dibaca ulang dari view open (wilayah akun). Selalu kirim ulang (sudah=1)
                $per = [];
                foreach ($targets as $t) {
                    [$jj, $kk] = array_pad(explode(':', $t, 2), 2, '');
                    if (in_array($jj, ['putus', 'nyala'], true) && $kk !== '') $per[$jj][] = $kk;
                }
                foreach ($per as $jj => $kodes) {
                    $c = $tiket_cfg[$jj]; $pk = $c['pk']; $cmd_j = $cmd === 'AUTO' ? $c['saran'] : $cmd;
                    $pp = []; $pph = [];
                    foreach ($kodes as $i => $no) { $pph[] = ":n$i"; $pp[":n$i"] = $no; }
                    $scope = pg_scope($u, 't', 'Unit', $pp);
                    $st = $conn->prepare("SELECT t.$pk AS kode, t.NomorBarang AS nomor, MIN(b.NoRef) AS NoRef, MIN(b.ImeiModem) AS imei
                                          FROM `{$c['tabel']}` t LEFT JOIN `$sumber_barang` b ON b.IdPel = t.IdPel AND b.NomorBarang = t.NomorBarang
                                          WHERE t.$pk IN (" . implode(',', $pph) . ") AND $scope GROUP BY t.$pk, t.NomorBarang");
                    $st->execute($pp);
                    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        $daftar["$jj:" . $r['kode']] = ["$jj:" . $r['kode'], $r['nomor'], $r['NoRef'] === null ? null : "digita:$akun:" . $r['NoRef'] . ':' . $r['kode'], 1, $r['imei'], $cmd_j];
                    }
                }
            } elseif ($sumber === 'barang') {
                $scope = pg_scope($u, 'b', 'Unit', $p);
                $st = $conn->prepare("SELECT b.NoRef AS kode, MIN(b.NomorBarang) AS nomor, MIN(b.ImeiModem) AS imei FROM `$sumber_barang` b
                                      WHERE b.NoRef IN (" . implode(',', $ph) . ") AND $scope GROUP BY b.NoRef");
                $st->execute($p);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $daftar[(string) $r['kode']] = [(string) $r['kode'], $r['nomor'], "digita:$akun:" . $r['kode'], 0, $r['imei'], $cmd];
            } else {
                $c = $tiket_cfg[$sumber]; $pk = $c['pk'];
                $scope = pg_scope($u, 't', 'Unit', $p);
                // NoRef perangkat dicari dari view terpasang lewat IdPel + NomorBarang tiket (untuk penelusuran di monitoring);
                // sudah = perintah yang sama untuk tiket ini sudah ada di sms_outbox
                $st = $conn->prepare("SELECT t.$pk AS kode, t.NomorBarang AS nomor, MIN(b.NoRef) AS NoRef, MIN(b.ImeiModem) AS imei, " . $sql_antre("t.$pk", $cmd) . " AS sudah
                                      FROM `{$c['tabel']}` t LEFT JOIN `$sumber_barang` b ON b.IdPel = t.IdPel AND b.NomorBarang = t.NomorBarang
                                      WHERE t.$pk IN (" . implode(',', $ph) . ") AND $scope GROUP BY t.$pk, t.NomorBarang");
                $st->execute($p);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $daftar[(string) $r['kode']] = [(string) $r['kode'], $r['nomor'], $r['NoRef'] === null ? null : "digita:$akun:" . $r['NoRef'] . ':' . $r['kode'], (int) $r['sudah'], $r['imei'], $cmd];
                }
            }

            $ok = 0; $ulang = 0; $lewat = [];
            $hilang = array_diff($targets, array_keys($daftar));
            if ($hilang) $lewat[] = pg_n(count($hilang)) . ' data di luar wilayah Anda';

            $conn->beginTransaction();
            foreach ($targets as $kode) {            // urutan sesuai tampilan / view
                if (!isset($daftar[$kode])) continue;
                [$label, $nomor, $creator, $sudah, $imei, $cmd_k] = $daftar[$kode];
                $hp = pr_nomor($nomor ?? '');
                if ($hp === null)      { $lewat[] = "$label tanpa nomor barang valid"; continue; }
                if ($creator === null) { $lewat[] = "$label perangkatnya tidak ditemukan di data terpasang"; continue; }
                pr_antrekan_sms($conn, $tb_out, $hp, $cmd_k, ($imei === null || $imei === '') ? null : (string) $imei, mb_substr($creator, 0, 100));
                $ok++;
                if ($sudah) $ulang++;
            }
            $conn->commit();

            if ($ok > 0) $pesan_sukses = 'Perintah <strong>' . pg_e($cmd === 'AUTO' ? 'PLNOFF / PLNON' : $cmd) . '</strong> (' . pg_e($daftar_perintah[$cmd]['label']) . ') diantrekan untuk <strong>' . pg_n($ok) . '</strong> ' . ($sumber === 'barang' ? 'perangkat' : 'tiket') . '. ' . ($ulang > 0 ? pg_n($ulang) . ' di antaranya <em>sudah pernah diantrekan</em> (dikirim ulang). ' : '') . 'Status pengiriman dapat dipantau di Monitoring Perintah.';
            if ($lewat)  $pesan_error  = 'Dilewati: ' . pg_e(implode('; ', array_slice($lewat, 0, 5))) . (count($lewat) > 5 ? '; …' : '') . '.';
            if ($ok === 0 && !$pesan_error) $pesan_error = 'Tidak ada perintah yang diantrekan.';
        } catch (PDOException $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            $pesan_error = 'Gagal mengantrekan perintah, tidak ada yang terkirim: ' . pg_e($e->getMessage());
        }
    }

    if (!headers_sent()) {
        $_SESSION['pg_flash'] = ['sukses' => $pesan_sukses, 'error' => $pesan_error];
        header('Location: ' . pg_url('input_perintah_s41', [
            'sumber' => $sumber === 'putus' ? '' : $sumber,
            'antrean' => ($_POST['f_antrean'] ?? 'SEMUA') === 'SEMUA' ? '' : ($_POST['f_antrean'] ?? ''),
            'status' => ($_POST['f_status'] ?? 'SEMUA') === 'SEMUA' ? '' : ($_POST['f_status'] ?? ''), 'jenis' => $_POST['f_jenis'] ?? '',
            'keyword' => $_POST['f_keyword'] ?? '', 'relay' => $_POST['f_relay'] ?? '',
            'limit' => ($_POST['f_limit'] ?? '') == 25 ? '' : ($_POST['f_limit'] ?? ''), 'hal' => ($_POST['f_hal'] ?? 1) > 1 ? $_POST['f_hal'] : '',
        ]));
        exit;
    }
}

// ---------------------------------------------------------
// DATA (wilayah akun): tiket putus open / tiket nyala open / perangkat
// ---------------------------------------------------------
$data = []; $total_data = 0; $ringkas = ['total' => 0, 'a' => 0, 'b' => 0];   // a/b: tiket = belum/sudah diantrekan; barang = relay ON/OFF
if ($unit_siap && $sumber === 'proses') {
    try {
        $semua_p = $ambil_proses('');                                   // ringkasan = seluruh tiket proses di wilayah (tanpa filter)
        $rows    = $keyword === '' ? $semua_p : $ambil_proses($keyword);
        $ringkas = ['total' => count($semua_p), 'a' => 0, 'b' => 0, 'putus' => 0, 'nyala' => 0];   // a = sedang diproses, b = gagal di proses
        foreach ($semua_p as $r) {
            if ((int) $r['Detik'] >= $batas_detik) $ringkas['b']++; else $ringkas['a']++;
            $ringkas[$r['Jenis']]++;
        }
        $rows = array_values(array_filter($rows, function ($r) use ($status_p, $jenis_p, $batas_detik) {
            if ($jenis_p !== '' && $r['Jenis'] !== $jenis_p) return false;
            $g = (int) $r['Detik'] >= $batas_detik;
            return $status_p === 'SEMUA' || ($status_p === 'GAGAL' ? $g : !$g);
        }));
        usort($rows, fn($x, $y) => (int) $y['Detik'] <=> (int) $x['Detik']);   // paling lama menunggu (gagal) di atas
        $total_data = count($rows);
        $hal  = min($hal, max(1, (int) ceil($total_data / $limit)));
        $data = array_slice($rows, ($hal - 1) * $limit, $limit);
        foreach ($data as &$r) { [$r['Gagal'], $r['Ket']] = pr_proses_info($r, $batas_detik); }
        unset($r);
    } catch (PDOException $e) {
        $pesan_error = trim($pesan_error . ' Gagal memuat data: ' . pg_e($e->getMessage()));
    }
} elseif ($unit_siap) {
    try {
        if ($sumber === 'barang') {
            $p = []; $scope = pg_scope($u, 'b', 'Unit', $p);
            $st = $conn->prepare("SELECT COUNT(DISTINCT b.NoRef), COUNT(DISTINCT CASE WHEN $sql_relay_on THEN b.NoRef END), COUNT(DISTINCT CASE WHEN $sql_relay_off THEN b.NoRef END)
                                  FROM `$sumber_barang` b WHERE $scope");
            $st->execute($p);
            [$ringkas['total'], $ringkas['a'], $ringkas['b']] = array_map('intval', $st->fetch(PDO::FETCH_NUM));

            $w = [$scope];
            if ($keyword !== '') {
                $w[] = '(b.NoRef LIKE :k1 OR b.IdPel LIKE :k2 OR b.NomorBarang LIKE :k3 OR b.ImeiModem LIKE :k4 OR l.Nama LIKE :k5)';
                foreach (['k1', 'k2', 'k3', 'k4', 'k5'] as $k) $p[":$k"] = '%' . $keyword . '%';
            }
            if ($relay !== '') $w[] = $relay === 'ON' ? $sql_relay_on : $sql_relay_off;
            $from = "FROM `$sumber_barang` b LEFT JOIN dil l ON l.IdPel = b.IdPel WHERE " . implode(' AND ', $w);

            $st = $conn->prepare("SELECT COUNT(DISTINCT b.NoRef) $from");
            $st->execute($p);
            $total_data = (int) $st->fetchColumn();
            $hal = min($hal, max(1, (int) ceil($total_data / $limit)));

            $st = $conn->prepare("SELECT b.NoRef, MIN(b.NomorBarang) AS NomorBarang, MIN(b.ImeiModem) AS ImeiModem, MIN(b.StatusRelay) AS StatusRelay,
                                         MIN(b.IdPel) AS IdPel, MIN(NULLIF(l.Nama,'')) AS NamaPelanggan, MIN(b.UnitUp) AS UnitUp
                                  $from GROUP BY b.NoRef ORDER BY b.NoRef LIMIT :lim OFFSET :off");
        } else {
            $c = $tiket_cfg[$sumber]; $pk = $c['pk']; $vw = $c['tabel'];
            $ant = $sql_antre("v.$pk", $c['saran']);          // tiket sudah diantrekan di sms_outbox untuk perintah sarannya
            $p = []; $scope = pg_scope($u, 'v', 'Unit', $p);

            // ringkasan: total tiket open di wilayah, a = belum diantrekan, b = sudah diantrekan
            $st = $conn->prepare("SELECT COUNT(*), SUM(CASE WHEN $ant THEN 0 ELSE 1 END), SUM(CASE WHEN $ant THEN 1 ELSE 0 END) FROM `$vw` v WHERE $scope");
            $st->execute($p);
            [$ringkas['total'], $ringkas['a'], $ringkas['b']] = array_map('intval', $st->fetch(PDO::FETCH_NUM));

            $w = [$scope];
            if ($antrean === 'BELUM')     $w[] = "NOT $ant";
            elseif ($antrean === 'SUDAH') $w[] = $ant;
            if ($keyword !== '') {
                $w[] = "(v.$pk LIKE :k1 OR v.IdPel LIKE :k2 OR v.NomorBarang LIKE :k3 OR v.Nama LIKE :k4)";
                foreach (['k1', 'k2', 'k3', 'k4'] as $k) $p[":$k"] = '%' . $keyword . '%';
            }
            $from = "FROM `$vw` v WHERE " . implode(' AND ', $w);

            $st = $conn->prepare("SELECT COUNT(*) $from");
            $st->execute($p);
            $total_data = (int) $st->fetchColumn();
            $hal = min($hal, max(1, (int) ceil($total_data / $limit)));

            // tanpa GROUP BY / ORDER BY: urutan mengikuti view. StatusSms/WaktuSms = SMS terakhir untuk tiket + perintah sarannya
            $cmdq = $conn->quote($c['saran']);
            $sub  = "FROM $tb_out o WHERE o.TextDecoded = $cmdq AND RIGHT(o.CreatorID, CHAR_LENGTH(CONCAT(':', v.$pk))) = CONCAT(':', v.$pk) ORDER BY o.ID DESC LIMIT 1";
            $sel  = implode(', ', array_map(fn($k) => $kolom_def[$k]['sql'] . " AS $k", $kolom_tampil));
            $st = $conn->prepare("SELECT $sel,
                                         (SELECT o.Status $sub) AS StatusSms, (SELECT o.InsertIntoDB $sub) AS WaktuSms
                                  $from LIMIT :lim OFFSET :off");
        }
        foreach ($p as $k => $v) $st->bindValue($k, $v);
        $st->bindValue(':lim', $limit, PDO::PARAM_INT);
        $st->bindValue(':off', ($hal - 1) * $limit, PDO::PARAM_INT);
        $st->execute();
        $data = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $pesan_error = trim($pesan_error . ' Gagal memuat data: ' . pg_e($e->getMessage()));
    }
}

$boleh_monitor = pga_boleh('monitor_perintah_s41');

include __DIR__ . '/../../templates/penggunaan/input_perintah_s41.php';