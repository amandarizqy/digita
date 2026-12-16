<?php
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'httponly' => true,                       // JavaScript tidak bisa membaca cookie session
    'samesite' => 'Lax',                      // menahan sebagian besar serangan CSRF
    'secure'   => !empty($_SERVER['HTTPS']),  // di HTTPS cookie hanya dikirim lewat HTTPS
]);
session_start();

// Panggil konfigurasi database & pembatas percobaan login (berbasis file, tanpa tabel tambahan)
require_once '../../config/database.php';
require_once __DIR__ . '/../../functions/login_throttle.php';
require_once __DIR__ . '/../../includes/pg_lepas_sesi.php';   // lepas tiket sesi halaman Pemutusan & Penyalaan (sama seperti logout.php)

// Jika pengguna sudah login, arahkan langsung ke dashboard
if (isset($_SESSION['NamaAkun'])) {
    header("Location: ../../index.php");
    exit;
}

/**
 * Cek status unit akun (bukan SA.KP) di master_upi, master_ap, dan master_up.
 * Hanya level yang terisi pada akun yang diperiksa (akun tingkat UPI tidak punya AP/UP).
 * Unit yang tidak terdaftar dianggap tidak aktif. Mengembalikan nama level yang bermasalah, atau null bila semua aktif.
 */
function login_unit_nonaktif(PDO $conn, array $user): ?string
{
    $cek = [
        'UPI' => ['master_upi', 'UnitUpi', trim((string) ($user['UnitUpi'] ?? ''))],
        'AP'  => ['master_ap',  'UnitAp',  trim((string) ($user['UnitAp']  ?? ''))],
        'UP'  => ['master_up',  'UnitUp',  trim((string) ($user['UnitUp']  ?? ''))],
    ];
    foreach ($cek as $level => [$tabel, $kolom, $kode]) {
        if ($kode === '') continue;
        $st = $conn->prepare("SELECT StatusData FROM $tabel WHERE $kolom = ? LIMIT 1");
        $st->execute([$kode]);
        if ($st->fetchColumn() !== 'AKTIF') return $level;
    }
    return null;
}

$error_message = '';
$error_field   = '';   // 'username' | 'password' | '' -> dapat dipakai template untuk menandai kolom yang salah

// Proses form jika metode request adalah POST
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $username = mb_substr(trim($_POST['username'] ?? ''), 0, 100);
    $password = trim($_POST['password'] ?? '');

    if ($username === '') {
        $error_message = "Username wajib diisi.";
        $error_field   = 'username';
    } elseif ($password === '') {
        $error_message = "Kata sandi wajib diisi.";
        $error_field   = 'password';
    } else {
        try {
            $ip       = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';   // sengaja bukan X-Forwarded-For (mudah dipalsukan)
            $kunci_ua = 'ua:' . mb_strtolower($username) . '|' . $ip;
            $kunci_ip = 'ip:' . $ip;

            // 1. Sedang dikunci? Tolak sebelum memeriksa sandi.
            $sisa = lt_sisa_kunci([$kunci_ua, $kunci_ip]);
            if ($sisa > 0) {
                $error_message = "Terlalu banyak percobaan login yang gagal. Coba lagi dalam " . lt_format_sisa($sisa) . ".";
            } else {
                // 2. Cari akun berdasarkan username saja
                $stmt = $conn->prepare("SELECT * FROM master_pengguna WHERE NamaAkun = :username LIMIT 1");
                $stmt->bindParam(':username', $username);
                $stmt->execute();
                $user = $stmt->fetch(PDO::FETCH_ASSOC);

                $gagal = false;
                $unit_ditolak = false;   // kata sandi benar tetapi unit akun tidak aktif (bukan percobaan gagal)
                if (!$user) {
                    $error_message = "Username tidak ditemukan.";
                    $error_field   = 'username';
                    $gagal = true;
                } elseif (($user['StatusData'] ?? '') !== 'AKTIF') {
                    $error_message = "Akun tidak aktif. Hubungi administrator.";
                    $error_field   = 'username';
                    $gagal = true;
                } else {
                    $tersimpan = (string) $user['KataKunci'];
                    if (!password_verify($password, $tersimpan)) {
                        $error_message = "Kata sandi salah.";
                        $error_field   = 'password';
                        $gagal = true;
                    } elseif (($user['KodeHak'] ?? '') !== 'SA.KP') {
                        // Selain SA.KP: UPI, AP, dan UP akun harus berstatus AKTIF di tabel master masing-masing.
                        // Dicek setelah kata sandi benar agar status unit tidak bisa diintip tanpa kredensial.
                        $level_nonaktif = login_unit_nonaktif($conn, $user);
                        if ($level_nonaktif !== null) {
                            $error_message = "Unit $level_nonaktif akun Anda tidak aktif atau tidak terdaftar. Hubungi administrator.";
                            $error_field   = '';
                            $unit_ditolak  = true;
                        }
                    }
                }

                if ($gagal) {
                    lt_catat_gagal($kunci_ua, LT_BATAS_AKUN);
                    lt_catat_gagal($kunci_ip, LT_BATAS_IP);

                    $sisa_percobaan = LT_BATAS_AKUN - lt_jumlah_gagal($kunci_ua);
                    if ($sisa_percobaan > 0) {
                        $error_message .= " Sisa percobaan: $sisa_percobaan.";
                    } else {
                        $error_message = "Terlalu banyak percobaan login yang gagal. Coba lagi dalam " . LT_KUNCI_MENIT . " menit.";
                        $error_field   = '';
                    }
                } elseif ($unit_ditolak) {
                    // Kata sandi benar tetapi unit tidak aktif: tolak login tanpa menambah hitungan gagal dan tanpa membuat session.
                } else {
                    // 3. Berhasil: bersihkan hitungan gagal, perbarui hash bila perlu, buat session baru
                    lt_reset($kunci_ua);

                    if (password_needs_rehash($tersimpan, PASSWORD_DEFAULT)) {
                        $up = $conn->prepare("UPDATE master_pengguna SET KataKunci = :h WHERE NamaAkun = :u");
                        $up->execute([':h' => password_hash($password, PASSWORD_DEFAULT), ':u' => $user['NamaAkun']]);
                    }

                    // Bersihkan sisa sesi lama, sama seperti logout.php
                    // 1) Lepas tiket DULU, selagi SessionID halaman masih ada di $_SESSION
                    try {
                        pg_lepas_sesi_tiket($conn);
                    } catch (Throwable $e) {
                        error_log('login: gagal melepas tiket sesi lama: ' . $e->getMessage());
                        // jangan gagalkan login hanya karena pembersihan tiket bermasalah
                    }

                    // 2) Kosongkan variabel sesi lama, lalu buat ID sesi baru
                    $_SESSION = [];
                    session_regenerate_id(true);   // cegah session fixation

                    // Inisialisasi Session RBAC S41
                    $_SESSION['NamaAkun'] = $user['NamaAkun'];
                    $_SESSION['NamaPengguna'] = $user['NamaPengguna'];
                    $_SESSION['KodeHak'] = $user['KodeHak']; 
                    $_SESSION['UnitUpi'] = $user['UnitUpi'];
                    $_SESSION['UnitAp'] = $user['UnitAp'];
                    $_SESSION['UnitUp'] = $user['UnitUp'];

                    // Redirect ke dashboard utama
                    header("Location: ../../index.php");
                    exit;
                }
            }
        } catch (PDOException $e) {
            error_log('login: ' . $e->getMessage());   // detail hanya di log server
            $error_message = "Terjadi kesalahan sistem. Silakan coba lagi.";
        }
    }
}

// ---- Data untuk form SignUp ----
$csrf_daftar = $_SESSION['csrf_daftar'] ??= bin2hex(random_bytes(32));

$daftar_error  = $_SESSION['daftar_error']  ?? '';
$daftar_old    = $_SESSION['daftar_old']    ?? [];
$daftar_sukses = $_SESSION['daftar_sukses'] ?? '';
unset($_SESSION['daftar_error'], $_SESSION['daftar_old'], $_SESSION['daftar_sukses']);   // tampil sekali saja

$daftar_upi = $daftar_ap = $daftar_up = $daftar_hak = [];
$label_peran   = ['AM' => 'Asisten Manajer', 'MB' => 'Manajer Bidang', 'SF' => 'Staff', 'ML' => 'Manajer Layanan'];
$label_tingkat = ['UI' => 'UID', 'AP' => 'UP3', 'UP' => 'ULP', 'VD' => 'Vendor'];
try {
    // Hak akses yang boleh dipilih saat daftar: semua yang AKTIF kecuali SA.KP (tabel: hak_akses)
    foreach ($conn->query("SELECT KodeHak, NamaHak FROM hak_akses WHERE StatusData = 'AKTIF' AND KodeHak <> 'SA.KP' ORDER BY KodeHak")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        [$aw, $ak] = array_pad(explode('.', $r['KodeHak'], 2), 2, '');
        $nama = trim((string) ($r['NamaHak'] ?? ''));
        if ($nama === '') {
            $nama = ($label_peran[$aw] ?? $aw) . ' - ' . ($label_tingkat[$ak] ?? $ak);
        }
        $daftar_hak[] = ['kode' => $r['KodeHak'], 'label' => $nama, 'tingkat' => $ak];
    }
    // asumsi: master_ap punya kolom UnitUpi, master_up punya kolom UnitAp
    $daftar_upi = $conn->query("SELECT UnitUpi, SingkatanNama FROM master_upi WHERE StatusData = 'AKTIF' ORDER BY SingkatanNama")->fetchAll(PDO::FETCH_ASSOC);
    $daftar_ap  = $conn->query("SELECT UnitAp, UnitUpi, SingkatanNama FROM master_ap WHERE StatusData = 'AKTIF' ORDER BY SingkatanNama")->fetchAll(PDO::FETCH_ASSOC);
    $daftar_up  = $conn->query("SELECT UnitUp, UnitAp, SingkatanNama FROM master_up WHERE StatusData = 'AKTIF' ORDER BY SingkatanNama")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('login: gagal memuat unit untuk signup: ' . $e->getMessage());
}

// Muat tampilan UI (View)
require_once '../../templates/auth/login.php';
?>