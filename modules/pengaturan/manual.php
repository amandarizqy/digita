<?php
// modules/pengaturan/manual.php -> LOGIKA (controller) halaman Buku Manual Aplikasi
// Dipanggil oleh modules/pengaturan/index.php (?page=pengaturan&sub=manual)

$nama_pdf  = 'buku_manual_aplikasi.pdf';    // letakkan di assets/pdf/
$nama_docx = 'buku_manual_aplikasi.docx';   // letakkan di assets/docx/

$base = defined('BASE_URL') ? BASE_URL : '';

// Versi PDF
$path_pdf = __DIR__ . '/../../assets/pdf/' . $nama_pdf;
$pdf_ada  = is_file($path_pdf);
// ?v=waktu-ubah-file supaya browser memuat ulang jika file diganti
$url_pdf  = $base . '/assets/pdf/' . rawurlencode($nama_pdf) . ($pdf_ada ? '?v=' . filemtime($path_pdf) : '');

// Versi Word
$path_docx = __DIR__ . '/../../assets/docx/' . $nama_docx;
$docx_ada  = is_file($path_docx);
$url_docx  = $base . '/assets/docx/' . rawurlencode($nama_docx) . ($docx_ada ? '?v=' . filemtime($path_docx) : '');

$judul = 'Buku Manual Aplikasi';

require __DIR__ . '/../../templates/pengaturan/manual.php';