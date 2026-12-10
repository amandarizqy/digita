<?php
// modules/pengaturan/manual.php -> LOGIKA (controller) halaman Buku Manual Aplikasi
// Dipanggil oleh modules/pengaturan/index.php (?page=pengaturan&sub=manual)

$nama_pdf = 'buku_manual_aplikasi.pdf';   // letakkan di assets/pdf/

$base     = defined('BASE_URL') ? BASE_URL : '';
$path_pdf = __DIR__ . '/../../assets/pdf/' . $nama_pdf;
$pdf_ada  = is_file($path_pdf);
// ?v=waktu-ubah-file supaya browser memuat ulang jika file diganti
$url_pdf  = $base . '/assets/pdf/' . rawurlencode($nama_pdf) . ($pdf_ada ? '?v=' . filemtime($path_pdf) : '');
$judul    = 'Buku Manual Aplikasi';

require __DIR__ . '/../../templates/pengaturan/manual.php';