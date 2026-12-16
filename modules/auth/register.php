<?php
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'httponly' => true,
    'samesite' => 'Lax',
    'secure'   => !empty($_SERVER['HTTPS']),
]);
session_start();

require_once '../../config/database.php';
require_once __DIR__ . '/../../functions/login_throttle.php';

function daftar_kembali(string $error = '', array $old = []): void
{
    if ($error !== '') {
        $_SESSION['daftar_error'] = $error;
        $_SESSION['daftar_old']   = $old;
    }
    header('Location: login.php#daftar');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    daftar_kembali();
}

// Ambil input (kata sandi tidak pernah dikembalikan ke form)
$f = [
    'NamaAkun'     => mb_substr(trim($_POST['NamaAkun'] ?? ''), 0, 20),
    'NamaPengguna' => mb_substr(trim($_POST['NamaPengguna'] ?? ''), 0, 50),
    'AlamatEmail'  => mb_substr(trim($_POST['AlamatEmail'] ?? ''), 0, 70),
    'NomorKontak'  => mb_substr(trim($_POST['NomorKontak'] ?? ''), 0, 20),
    'KodeHak'      => mb_substr(trim($_POST['KodeHak'] ?? ''), 0, 5),
    'UnitUpi'      => trim($_POST['UnitUpi'] ?? ''),
    'UnitAp'       => trim($_POST['UnitAp'] ?? ''),
    'UnitUp'       => trim($_POST['UnitUp'] ?? ''),
];
$password  = (string) ($_POST['KataKunci'] ?? '');
$konfirmasi = (string) ($_POST['KonfirmasiKataKunci'] ?? '');

// 1. CSRF
if (!hash_equals($_SESSION['csrf_daftar'] ?? '', (string) ($_POST['csrf'] ?? ''))) {
    daftar_kembali('Sesi formulir kedaluwarsa. Silakan coba lagi.', $f);
}

// 2. Pembatas pendaftaran per IP (memakai pembatas yang sama dengan login, kunci terpisah)
$ip       = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
$kunci_dm = 'daftar:' . $ip;
$sisa = lt_sisa_kunci([$kunci_dm]);
if ($sisa > 0) {
    daftar_kembali('Terlalu banyak percobaan pendaftaran. Coba lagi dalam ' . lt_format_sisa($sisa) . '.', $f);
}
lt_catat_gagal($kunci_dm, LT_BATAS_IP);   // setiap pengiriman dihitung, mencegah spam pendaftaran

// 3. Validasi format
if ($f['NamaAkun'] === '' || !preg_match('/^[A-Za-z0-9._-]{3,20}$/', $f['NamaAkun'])) {
    daftar_kembali('Username/NIP 3–20 karakter (huruf, angka, titik, garis bawah, atau strip).', $f);
}
if ($f['NamaPengguna'] === '') {
    daftar_kembali('Nama lengkap wajib diisi.', $f);
}
if (!filter_var($f['AlamatEmail'], FILTER_VALIDATE_EMAIL)) {
    daftar_kembali('Alamat email tidak valid.', $f);
}
if (!preg_match('/^\+?[0-9]{8,18}$/', $f['NomorKontak'])) {
    daftar_kembali('Nomor kontak harus berupa angka (8–18 digit).', $f);
}
if (strlen($password) < 8) {
    daftar_kembali('Kata sandi minimal 8 karakter.', $f);
}
if ($password !== $konfirmasi) {
    daftar_kembali('Konfirmasi kata sandi tidak sama.', $f);
}
if ($f['KodeHak'] === '' || $f['KodeHak'] === 'SA.KP') {
    daftar_kembali('Hak akses wajib dipilih.', $f);
}
if ($f['UnitUpi'] === '') {
    daftar_kembali('Unit UPI wajib dipilih.', $f);
}
if ($f['UnitUp'] !== '' && $f['UnitAp'] === '') {
    daftar_kembali('Pilih Unit AP terlebih dahulu sebelum memilih Unit UP.', $f);
}

try {
    // 3b. Hak akses harus terdaftar & AKTIF, dan SA.KP tidak boleh dipilih lewat pendaftaran
    $st = $conn->prepare("SELECT 1 FROM hak_akses WHERE KodeHak = ? AND KodeHak <> 'SA.KP' AND StatusData = 'AKTIF' LIMIT 1");
    $st->execute([$f['KodeHak']]);
    if (!$st->fetchColumn()) {
        daftar_kembali('Hak akses tidak valid.', $f);
    }

    // Tingkat hak (UI = UID, AP = UP3, UP = ULP, VD = Vendor) menentukan unit yang wajib/boleh diisi
    $tingkat = substr($f['KodeHak'], -2);
    if ($tingkat === 'UI') {                 // tingkat UID: hanya UPI
        $f['UnitAp'] = '';
        $f['UnitUp'] = '';
    } elseif ($tingkat === 'AP') {           // tingkat UP3: UPI + AP
        $f['UnitUp'] = '';
        if ($f['UnitAp'] === '') daftar_kembali('Unit AP wajib dipilih untuk hak akses ini.', $f);
    } elseif ($tingkat === 'UP') {           // tingkat ULP: UPI + AP + UP
        if ($f['UnitAp'] === '') daftar_kembali('Unit AP wajib dipilih untuk hak akses ini.', $f);
        if ($f['UnitUp'] === '') daftar_kembali('Unit UP wajib dipilih untuk hak akses ini.', $f);
    }                                        // VD (vendor): AP/UP opsional

    // 4. Validasi unit: harus ada, AKTIF, dan sesuai hierarki UPI -> AP -> UP
    //    (asumsi: master_ap punya kolom UnitUpi, master_up punya kolom UnitAp)
    $st = $conn->prepare("SELECT 1 FROM master_upi WHERE UnitUpi = ? AND StatusData = 'AKTIF' LIMIT 1");
    $st->execute([$f['UnitUpi']]);
    if (!$st->fetchColumn()) {
        daftar_kembali('Unit UPI tidak valid.', $f);
    }
    if ($f['UnitAp'] !== '') {
        $st = $conn->prepare("SELECT 1 FROM master_ap WHERE UnitAp = ? AND UnitUpi = ? AND StatusData = 'AKTIF' LIMIT 1");
        $st->execute([$f['UnitAp'], $f['UnitUpi']]);
        if (!$st->fetchColumn()) {
            daftar_kembali('Unit AP tidak valid untuk UPI yang dipilih.', $f);
        }
    }
    if ($f['UnitUp'] !== '') {
        $st = $conn->prepare("SELECT 1 FROM master_up WHERE UnitUp = ? AND UnitAp = ? AND StatusData = 'AKTIF' LIMIT 1");
        $st->execute([$f['UnitUp'], $f['UnitAp']]);
        if (!$st->fetchColumn()) {
            daftar_kembali('Unit UP tidak valid untuk AP yang dipilih.', $f);
        }
    }

    // 5. Cek duplikat
    $st = $conn->prepare("SELECT NamaAkun, AlamatEmail FROM master_pengguna WHERE NamaAkun = ? OR AlamatEmail = ? LIMIT 1");
    $st->execute([$f['NamaAkun'], $f['AlamatEmail']]);
    if ($row = $st->fetch(PDO::FETCH_ASSOC)) {
        daftar_kembali(
            strcasecmp($row['NamaAkun'], $f['NamaAkun']) === 0
                ? 'Username/NIP sudah terdaftar.'
                : 'Alamat email sudah terdaftar.',
            $f
        );
    }

    // 6. Simpan: StatusData = 'TIDAK' (menunggu persetujuan admin)
    $ins = $conn->prepare(
        "INSERT INTO master_pengguna
            (NamaAkun, AlamatEmail, NamaPengguna, NomorKontak, KataKunci, KodeHak, UnitUpi, UnitAp, UnitUp, StatusData)
         VALUES
            (:akun, :email, :nama, :kontak, :hash, :hak, :upi, :ap, :up, 'TIDAK')"
    );
    $ins->execute([
        ':akun'   => $f['NamaAkun'],
        ':email'  => $f['AlamatEmail'],
        ':nama'   => $f['NamaPengguna'],
        ':kontak' => $f['NomorKontak'],
        ':hash'   => password_hash($password, PASSWORD_DEFAULT),
        ':hak'    => $f['KodeHak'],
        ':upi'    => $f['UnitUpi'],
        ':ap'     => $f['UnitAp'] !== '' ? $f['UnitAp'] : null,
        ':up'     => $f['UnitUp'] !== '' ? $f['UnitUp'] : null,
    ]);

    unset($_SESSION['csrf_daftar']);
    $_SESSION['daftar_sukses'] = 'Pendaftaran berhasil. Akun Anda menunggu persetujuan administrator. '
                               . 'Anda baru dapat masuk setelah akun diaktifkan.';
    header('Location: login.php');
    exit;
} catch (PDOException $e) {
    error_log('register: ' . $e->getMessage());
    daftar_kembali(
        $e->getCode() === '23000' ? 'Username/NIP atau email sudah terdaftar.' : 'Terjadi kesalahan sistem. Silakan coba lagi.',
        $f
    );
}