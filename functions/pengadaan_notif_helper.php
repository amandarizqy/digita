<?php
// functions/pengadaan_notif_helper.php
use Dompdf\Dompdf;
use Dompdf\Options;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as MailException;

require_once __DIR__ . '/../vendor/autoload.php';

/**
 * Helper internal untuk membuat instance PHPMailer dengan konfigurasi SMTP aktif
 */
function createPengadaanSmtpMailer(array $mail_cfg): PHPMailer
{
    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host          = $mail_cfg['smtp_host'];
    $mail->SMTPAuth      = true;
    $mail->Username      = $mail_cfg['smtp_user'];
    $mail->Password      = $mail_cfg['smtp_pass'];
    $mail->SMTPSecure    = $mail_cfg['smtp_secure'];
    $mail->Port          = $mail_cfg['smtp_port'];
    $mail->CharSet       = 'UTF-8';
    $mail->SMTPKeepAlive = true;
    $mail->setFrom($mail_cfg['from_email'], $mail_cfg['from_name']);

    return $mail;
}

/**
 * 1. NOTIFIKASI PENGIRIMAN BARANG (SAAT EKSEKUSI / FINALISASI PENGIRIMAN)
 *    - Jika KodeUpTujuan terisi: kirim ke role TL.UP pada unit UP tujuan tersebut.
 *    - Jika KodeApTujuan terisi (baik KodeUpTujuan kosong ataupun terisi): kirim ke role TL.AP dan AM.AP pada unit AP tujuan tersebut.
 */
function kirimNotifPengirimanBarang(PDO $conn, string $no_form_kirim): array
{
    $mail_cfg = require __DIR__ . '/../config/mail.php';
    $mail = null;

    try {
        // 1. Ambil Header Pengiriman + Nama Unit Pembuat & Tujuan
        $st = $conn->prepare("
            SELECT f.*,
                   upi_asal.NamaUnit AS NamaUpiAsal,
                   ap_asal.NamaUnit  AS NamaApAsal,
                   up_asal.NamaUnit  AS NamaUpAsal,
                   upi_tuj.NamaUnit  AS NamaUpiTujuan,
                   ap_tuj.NamaUnit   AS NamaApTujuan,
                   up_tuj.NamaUnit   AS NamaUpTujuan
            FROM formulir_pengiriman f
            LEFT JOIN master_upi upi_asal ON f.UnitUpi = upi_asal.UnitUpi
            LEFT JOIN master_ap ap_asal   ON f.UnitAp = ap_asal.UnitAp
            LEFT JOIN master_up up_asal   ON f.UnitUp = up_asal.UnitUp
            LEFT JOIN master_upi upi_tuj  ON f.KodeUpiTujuan = upi_tuj.UnitUpi
            LEFT JOIN master_ap ap_tuj    ON f.KodeApTujuan = ap_tuj.UnitAp
            LEFT JOIN master_up up_tuj    ON f.KodeUpTujuan = up_tuj.UnitUp
            WHERE f.NoFormKirim = ?
            LIMIT 1
        ");
        $st->execute([$no_form_kirim]);
        $header = $st->fetch(PDO::FETCH_ASSOC);

        if (!$header) {
            return ['status' => false, 'message' => 'Data formulir pengiriman tidak ditemukan untuk notifikasi.'];
        }

        // 2. Ambil Detail Barang Pengiriman
        $st_det = $conn->prepare("
            SELECT d.NoRef, d.StikerQC, d.CacatFisik
            FROM formulir_pengiriman_detil d
            WHERE d.NoFormKirim = ?
            ORDER BY d.NoRef ASC
        ");
        $st_det->execute([$no_form_kirim]);
        $items = $st_det->fetchAll(PDO::FETCH_ASSOC);

        // 3. Kumpulkan Penerima Sesuai Aturan Role & Unit Tujuan
        $valid_recipients = [];
        $target_up = trim((string)($header['KodeUpTujuan'] ?? ''));
        $target_ap = trim((string)($header['KodeApTujuan'] ?? ''));

        // Jika tujuan pengiriman adalah UP (KodeUpTujuan terisi) -> kirim ke role TL.UP pada unit tujuan tersebut
        if ($target_up !== '') {
            $st_up_users = $conn->prepare("
                SELECT NamaPengguna, AlamatEmail
                FROM master_pengguna
                WHERE KodeHak = 'TL.UP'
                  AND UnitUp = ?
                  AND StatusData = 'AKTIF'
                  AND AlamatEmail IS NOT NULL
                  AND AlamatEmail != ''
            ");
            $st_up_users->execute([$target_up]);
            foreach ($st_up_users->fetchAll(PDO::FETCH_ASSOC) as $u) {
                $email = trim($u['AlamatEmail']);
                if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $valid_recipients[$email] = [
                        'email' => $email,
                        'nama'  => $u['NamaPengguna'] ?: 'Team Leader UP'
                    ];
                }
            }
        }

        // Jika tujuan pengiriman adalah AP (KodeApTujuan terisi, baik KodeUpTujuan kosong maupun terisi) -> kirim ke TL.AP & AM.AP
        if ($target_ap !== '') {
            $st_ap_users = $conn->prepare("
                SELECT NamaPengguna, AlamatEmail
                FROM master_pengguna
                WHERE KodeHak IN ('TL.AP', 'AM.AP')
                  AND UnitAp = ?
                  AND StatusData = 'AKTIF'
                  AND AlamatEmail IS NOT NULL
                  AND AlamatEmail != ''
            ");
            $st_ap_users->execute([$target_ap]);
            foreach ($st_ap_users->fetchAll(PDO::FETCH_ASSOC) as $u) {
                $email = trim($u['AlamatEmail']);
                if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $valid_recipients[$email] = [
                        'email' => $email,
                        'nama'  => $u['NamaPengguna'] ?: 'Pejabat AP'
                    ];
                }
            }
        }

        if (empty($valid_recipients)) {
            $info_target = $target_up !== '' ? "UP {$target_up}" : "AP {$target_ap}";
            return [
                'status'  => false,
                'message' => "Tidak ditemukan akun penerima aktif dengan email valid pada unit tujuan ({$info_target})."
            ];
        }

        // 4. Generate PDF Formulir Pengiriman & Penerimaan S41
        $html_pdf = buildHtmlPengirimanPenerimaanPdf($header, $items, false);

        $options = new Options();
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isHtml5ParserEnabled', true);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html_pdf, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        $pdf_binary = $dompdf->output();

        // 5. Susun Konten Email 1 (Aman Tanpa Lampiran) dan Email 2 (Dengan Lampiran PDF)
        $tgl_kirim_fmt = !empty($header['TglFormulir']) ? date('d-m-Y', strtotime($header['TglFormulir'])) : '-';
        $unit_asal_lbl = formatLabelUnitPengirim($header);
        $unit_tuj_lbl  = formatLabelUnitTujuan($header);
        $jml_barang    = count($items);

        $list_brg_html = '';
        $list_brg_text = '';
        foreach ($items as $idx => $r) {
            $no     = $idx + 1;
            $no_ref = $r['NoRef'] ?? '-';
            $qc     = $r['StikerQC'] ?? '-';
            $cacat  = $r['CacatFisik'] ?? '-';

            $list_brg_html .= "<tr>
                <td style='border:1px solid #ccc; padding:6px; text-align:center;'>{$no}</td>
                <td style='border:1px solid #ccc; padding:6px; font-family:monospace;'>" . htmlspecialchars($no_ref) . "</td>
                <td style='border:1px solid #ccc; padding:6px; text-align:center;'>" . htmlspecialchars($qc) . "</td>
                <td style='border:1px solid #ccc; padding:6px; text-align:center;'>" . htmlspecialchars($cacat) . "</td>
            </tr>";

            $list_brg_text .= "{$no}. IMEI/NoRef: {$no_ref} | Stiker QC: {$qc} | Cacat Fisik: {$cacat}\n";
        }

        // Email 1: Teks bersih tanpa lampiran (lolos filter korporat)
        $body_email_aman = "
        <div style='font-family:Arial,sans-serif; font-size:13px; color:#222; line-height:1.6;'>
            <p>Yth. Penerima Unit {$unit_tuj_lbl},</p>
            <p>Bersama ini kami informasikan bahwa telah dilakukan pengiriman perangkat S41 pada Aplikasi Digita S41 dengan rincian sebagai berikut:</p>
            <table style='border-collapse:collapse; margin:12px 0; font-size:13px;'>
                <tr><td style='padding:4px 12px 4px 0;'><strong>Nomor Formulir Kirim</strong></td><td>: " . htmlspecialchars($no_form_kirim) . "</td></tr>
                <tr><td style='padding:4px 12px 4px 0;'><strong>Unit Pengirim</strong></td><td>: " . htmlspecialchars($unit_asal_lbl) . "</td></tr>
                <tr><td style='padding:4px 12px 4px 0;'><strong>Unit Tujuan</strong></td><td>: " . htmlspecialchars($unit_tuj_lbl) . "</td></tr>
                <tr><td style='padding:4px 12px 4px 0;'><strong>Tanggal Kirim</strong></td><td>: {$tgl_kirim_fmt}</td></tr>
                <tr><td style='padding:4px 12px 4px 0;'><strong>Dibuat Oleh</strong></td><td>: " . htmlspecialchars($header['NamaAkun'] ?? '-') . "</td></tr>
                <tr><td style='padding:4px 12px 4px 0;'><strong>Jumlah Perangkat</strong></td><td>: {$jml_barang} Unit</td></tr>
            </table>
            <p><strong>Daftar Perangkat Dikirim:</strong></p>
            <table style='width:100%; border-collapse:collapse; font-size:12px;'>
                <thead>
                    <tr style='background:#f2f2f2;'>
                        <th style='border:1px solid #ccc; padding:6px;'>No</th>
                        <th style='border:1px solid #ccc; padding:6px;'>No Ref / IMEI</th>
                        <th style='border:1px solid #ccc; padding:6px;'>Stiker QC</th>
                        <th style='border:1px solid #ccc; padding:6px;'>Cacat Fisik</th>
                    </tr>
                </thead>
                <tbody>{$list_brg_html}</tbody>
            </table>
            <p style='margin-top:14px;'>Silakan membuka Aplikasi Digita S41 pada menu <strong>Pengadaan &amp; Stok - Barang - Penerimaan</strong> untuk melakukan pemeriksaan fisik dan konfirmasi penerimaan barang. Salinan formulir PDF juga dikirimkan pada email terpisah.</p>
            <p style='color:#555; font-size:12px; margin-top:16px;'>Hormat kami,<br>Sistem Manajemen Aset S41 - PT PLN (Persero)</p>
        </div>";

        $alt_body_aman = "Yth. Penerima Unit {$unit_tuj_lbl},\n\n"
            . "Telah dilakukan pengiriman perangkat S41 pada Aplikasi Digita S41:\n"
            . "- Nomor Formulir Kirim : {$no_form_kirim}\n"
            . "- Unit Pengirim        : {$unit_asal_lbl}\n"
            . "- Unit Tujuan          : {$unit_tuj_lbl}\n"
            . "- Tanggal Kirim        : {$tgl_kirim_fmt}\n"
            . "- Dibuat Oleh          : " . ($header['NamaAkun'] ?? '-') . "\n"
            . "- Jumlah Perangkat     : {$jml_barang} Unit\n\n"
            . "Daftar Perangkat Dikirim:\n{$list_brg_text}\n"
            . "Silakan membuka Aplikasi Digita S41 pada menu Pengadaan & Stok - Barang - Penerimaan untuk menindaklanjuti.\n\n"
            . "Hormat kami,\nSistem Manajemen Aset S41 - PT PLN (Persero)";

        // Email 2: Lengkap dengan Lampiran PDF
        $body_email_pdf = "
        <div style='font-family:Arial,sans-serif; color:#333; line-height:1.5; max-width:650px;'>
            <div style='background:#0d6efd; color:#fff; padding:15px 20px; border-radius:6px 6px 0 0;'>
                <h3 style='margin:0;'>Lampiran Formulir Pengiriman Barang S41</h3>
                <small>Sistem Manajemen Aset S41 - PT PLN (Persero)</small>
            </div>
            <div style='border:1px solid #ddd; border-top:none; padding:20px; border-radius:0 0 6px 6px;'>
                <p>Halo Tim Penerima (<strong>" . htmlspecialchars($unit_tuj_lbl) . "</strong>),</p>
                <p>Berikut terlampir dokumen <strong>Formulir Pengiriman dan Penerimaan Barang</strong> dalam format PDF untuk <strong>Nomor Formulir " . htmlspecialchars($no_form_kirim) . "</strong> dari <strong>" . htmlspecialchars($unit_asal_lbl) . "</strong> (Tanggal {$tgl_kirim_fmt}, Total {$jml_barang} Unit).</p>
                <table style='width:100%; border-collapse:collapse; font-size:12px; margin-top:12px;'>
                    <thead>
                        <tr style='background:#e9ecef;'>
                            <th style='border:1px solid #ddd; padding:6px;'>No</th>
                            <th style='border:1px solid #ddd; padding:6px;'>No Ref / IMEI</th>
                            <th style='border:1px solid #ddd; padding:6px;'>Stiker QC</th>
                            <th style='border:1px solid #ddd; padding:6px;'>Cacat Fisik</th>
                        </tr>
                    </thead>
                    <tbody>{$list_brg_html}</tbody>
                </table>
                <hr style='border:none; border-top:1px solid #eee; margin:20px 0;'>
                <small style='color:#777;'>Email ini dikirim otomatis oleh Aplikasi Digita S41. Mohon tidak membalas email ini.</small>
            </div>
        </div>";

        $mail = createPengadaanSmtpMailer($mail_cfg);

        // Kirim Email 1: Pemberitahuan Aman Tanpa Lampiran
        foreach ($valid_recipients as $rec) {
            $mail->addAddress($rec['email'], $rec['nama']);
        }
        $mail->isHTML(true);
        $mail->Subject = "Pemberitahuan Pengiriman Barang S41 - {$no_form_kirim}";
        $mail->Body    = $body_email_aman;
        $mail->AltBody = $alt_body_aman;
        $mail->send();

        $mail->clearAddresses();
        $mail->clearAttachments();
        $mail->AltBody = '';

        // Kirim Email 2: Dokumen PDF
        foreach ($valid_recipients as $rec) {
            $mail->addAddress($rec['email'], $rec['nama']);
        }
        $nama_file_pdf = 'Pengiriman_S41_' . preg_replace('/[^A-Za-z0-9\-]/', '_', $no_form_kirim) . '.pdf';
        $mail->addStringAttachment($pdf_binary, $nama_file_pdf, 'base64', 'application/pdf');
        $mail->isHTML(true);
        $mail->Subject = "[Dokumen PDF] Pengiriman Barang S41: {$no_form_kirim}";
        $mail->Body    = $body_email_pdf;
        $mail->send();

        $mail->smtpClose();

        $daftar_email = implode(', ', array_column($valid_recipients, 'email'));
        return [
            'status'  => true,
            'message' => "2 email notifikasi pengiriman berhasil dikirim ke ({$daftar_email})."
        ];
    } catch (MailException $e) {
        if ($mail instanceof PHPMailer) {
            $mail->smtpClose();
        }
        return ['status' => false, 'message' => 'Gagal mengirim email SMTP: ' . $e->getMessage()];
    } catch (\Throwable $e) {
        if ($mail instanceof PHPMailer) {
            $mail->smtpClose();
        }
        return ['status' => false, 'message' => 'Gagal memproses PDF/Notifikasi Pengiriman: ' . $e->getMessage()];
    }
}

/**
 * 2. NOTIFIKASI PENERIMAAN BARANG (SAAT KONFIRMASI PENERIMAAN)
 *    - Dikirim HANYA kepada pembuat formulir pengiriman (NamaAkun pada formulir_pengiriman).
 */
function kirimNotifPenerimaanBarang(PDO $conn, string $no_formulir_terima): array
{
    $mail_cfg = require __DIR__ . '/../config/mail.php';
    $mail = null;

    try {
        // 1. Ambil Header Penerimaan + Header Pengiriman Asal + Master Unit
        $st = $conn->prepare("
            SELECT p.NoFormulir AS NoFormTerima,
                   p.TglFormulir AS TglTerima,
                   p.NoFormKirim,
                   p.NamaAkun AS PenerimaAkun,
                   f.TglFormulir,
                   f.NamaAkun,
                   f.UnitUp,
                   f.UnitAp,
                   f.UnitUpi,
                   f.KodeUpTujuan,
                   f.KodeApTujuan,
                   f.KodeUpiTujuan,
                   upi_asal.NamaUnit AS NamaUpiAsal,
                   ap_asal.NamaUnit  AS NamaApAsal,
                   up_asal.NamaUnit  AS NamaUpAsal,
                   upi_tuj.NamaUnit  AS NamaUpiTujuan,
                   ap_tuj.NamaUnit   AS NamaApTujuan,
                   up_tuj.NamaUnit   AS NamaUpTujuan
            FROM formulir_penerimaan p
            JOIN formulir_pengiriman f ON p.NoFormKirim = f.NoFormKirim
            LEFT JOIN master_upi upi_asal ON f.UnitUpi = upi_asal.UnitUpi
            LEFT JOIN master_ap ap_asal   ON f.UnitAp = ap_asal.UnitAp
            LEFT JOIN master_up up_asal   ON f.UnitUp = up_asal.UnitUp
            LEFT JOIN master_upi upi_tuj  ON f.KodeUpiTujuan = upi_tuj.UnitUpi
            LEFT JOIN master_ap ap_tuj    ON f.KodeApTujuan = ap_tuj.UnitAp
            LEFT JOIN master_up up_tuj    ON f.KodeUpTujuan = up_tuj.UnitUp
            WHERE p.NoFormulir = ?
            LIMIT 1
        ");
        $st->execute([$no_formulir_terima]);
        $header = $st->fetch(PDO::FETCH_ASSOC);

        if (!$header) {
            return ['status' => false, 'message' => 'Data formulir penerimaan tidak ditemukan untuk notifikasi.'];
        }

        // 2. Ambil Detail Barang Penerimaan (beserta perbandingan dengan detil pengiriman)
        $st_det = $conn->prepare("
            SELECT pd.NoRef,
                   pd.StikerQC,
                   pd.CacatFisik,
                   kd.StikerQC   AS StikerQCKirim,
                   kd.CacatFisik AS CacatFisikKirim
            FROM formulir_penerimaan_detil pd
            LEFT JOIN formulir_pengiriman_detil kd
                   ON kd.NoFormKirim = ? AND kd.NoRef = pd.NoRef
            WHERE pd.NoFormulir = ?
            ORDER BY pd.NoRef ASC
        ");
        $st_det->execute([$header['NoFormKirim'], $no_formulir_terima]);
        $items = $st_det->fetchAll(PDO::FETCH_ASSOC);

        // 3. Cari Email Pembuat Formulir Pengiriman (NamaAkun pada formulir_pengiriman) SAJA
        $pembuat_akun = trim((string)($header['NamaAkun'] ?? ''));
        if ($pembuat_akun === '') {
            return ['status' => false, 'message' => 'NamaAkun pembuat formulir pengiriman kosong.'];
        }

        $st_creator = $conn->prepare("
            SELECT NamaPengguna, AlamatEmail
            FROM master_pengguna
            WHERE NamaAkun = ?
              AND StatusData = 'AKTIF'
              AND AlamatEmail IS NOT NULL
              AND AlamatEmail != ''
            LIMIT 1
        ");
        $st_creator->execute([$pembuat_akun]);
        $creator = $st_creator->fetch(PDO::FETCH_ASSOC);

        $valid_recipients = [];
        if ($creator) {
            $email = trim($creator['AlamatEmail']);
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $valid_recipients[$email] = [
                    'email' => $email,
                    'nama'  => $creator['NamaPengguna'] ?: $pembuat_akun
                ];
            }
        }

        if (empty($valid_recipients)) {
            return [
                'status'  => false,
                'message' => "Akun pembuat pengiriman ({$pembuat_akun}) tidak memiliki alamat email aktif yang valid."
            ];
        }

        // 4. Generate PDF Formulir Pengiriman & Penerimaan S41 (dengan Tanggal Terima & Centang Hasil Penerimaan)
        $html_pdf = buildHtmlPengirimanPenerimaanPdf($header, $items, true);

        $options = new Options();
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isHtml5ParserEnabled', true);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html_pdf, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        $pdf_binary = $dompdf->output();

        // 5. Susun Konten Email 1 (Aman Tanpa Lampiran) dan Email 2 (Dengan Lampiran PDF)
        $tgl_terima_fmt = !empty($header['TglTerima']) ? date('d-m-Y', strtotime($header['TglTerima'])) : '-';
        $unit_asal_lbl  = formatLabelUnitPengirim($header);
        $unit_tuj_lbl   = formatLabelUnitTujuan($header);
        $jml_barang     = count($items);
        $nama_pembuat   = $valid_recipients[array_key_first($valid_recipients)]['nama'];

        $list_brg_html = '';
        $list_brg_text = '';
        foreach ($items as $idx => $r) {
            $no     = $idx + 1;
            $no_ref = $r['NoRef'] ?? '-';
            $qc     = $r['StikerQC'] ?? '-';
            $cacat  = $r['CacatFisik'] ?? '-';

            $list_brg_html .= "<tr>
                <td style='border:1px solid #ccc; padding:6px; text-align:center;'>{$no}</td>
                <td style='border:1px solid #ccc; padding:6px; font-family:monospace;'>" . htmlspecialchars($no_ref) . "</td>
                <td style='border:1px solid #ccc; padding:6px; text-align:center;'>" . htmlspecialchars($qc) . "</td>
                <td style='border:1px solid #ccc; padding:6px; text-align:center;'>" . htmlspecialchars($cacat) . "</td>
                <td style='border:1px solid #ccc; padding:6px; text-align:center; color:#198754; font-weight:bold;'>DITERIMA</td>
            </tr>";

            $list_brg_text .= "{$no}. IMEI/NoRef: {$no_ref} | Stiker QC: {$qc} | Cacat Fisik: {$cacat} | Status: DITERIMA\n";
        }

        // Email 1: Teks bersih tanpa lampiran
        $body_email_aman = "
        <div style='font-family:Arial,sans-serif; font-size:13px; color:#222; line-height:1.6;'>
            <p>Yth. " . htmlspecialchars($nama_pembuat) . ",</p>
            <p>Bersama ini kami informasikan bahwa pengiriman barang S41 yang Anda buat telah diterima dan dikonfirmasi oleh unit tujuan dengan rincian sebagai berikut:</p>
            <table style='border-collapse:collapse; margin:12px 0; font-size:13px;'>
                <tr><td style='padding:4px 12px 4px 0;'><strong>Nomor Formulir Kirim</strong></td><td>: " . htmlspecialchars($header['NoFormKirim']) . "</td></tr>
                <tr><td style='padding:4px 12px 4px 0;'><strong>Nomor Formulir Terima</strong></td><td>: " . htmlspecialchars($no_formulir_terima) . "</td></tr>
                <tr><td style='padding:4px 12px 4px 0;'><strong>Unit Pengirim</strong></td><td>: " . htmlspecialchars($unit_asal_lbl) . "</td></tr>
                <tr><td style='padding:4px 12px 4px 0;'><strong>Unit Penerima</strong></td><td>: " . htmlspecialchars($unit_tuj_lbl) . "</td></tr>
                <tr><td style='padding:4px 12px 4px 0;'><strong>Tanggal Terima</strong></td><td>: {$tgl_terima_fmt}</td></tr>
                <tr><td style='padding:4px 12px 4px 0;'><strong>Diterima Oleh</strong></td><td>: " . htmlspecialchars($header['PenerimaAkun'] ?? '-') . "</td></tr>
                <tr><td style='padding:4px 12px 4px 0;'><strong>Jumlah Diterima</strong></td><td>: {$jml_barang} Unit</td></tr>
            </table>
            <p><strong>Rincian Hasil Pemeriksaan Penerimaan:</strong></p>
            <table style='width:100%; border-collapse:collapse; font-size:12px;'>
                <thead>
                    <tr style='background:#f2f2f2;'>
                        <th style='border:1px solid #ccc; padding:6px;'>No</th>
                        <th style='border:1px solid #ccc; padding:6px;'>No Ref / IMEI</th>
                        <th style='border:1px solid #ccc; padding:6px;'>Stiker QC</th>
                        <th style='border:1px solid #ccc; padding:6px;'>Cacat Fisik</th>
                        <th style='border:1px solid #ccc; padding:6px;'>Status</th>
                    </tr>
                </thead>
                <tbody>{$list_brg_html}</tbody>
            </table>
            <p style='margin-top:14px;'>Salinan lengkap <strong>Formulir Pengiriman dan Penerimaan Barang</strong> dalam format PDF juga telah dikirimkan pada email terpisah.</p>
            <p style='color:#555; font-size:12px; margin-top:16px;'>Hormat kami,<br>Sistem Manajemen Aset S41 - PT PLN (Persero)</p>
        </div>";

        $alt_body_aman = "Yth. {$nama_pembuat},\n\n"
            . "Pengiriman barang S41 yang Anda buat telah diterima oleh unit tujuan:\n"
            . "- Nomor Formulir Kirim  : {$header['NoFormKirim']}\n"
            . "- Nomor Formulir Terima : {$no_formulir_terima}\n"
            . "- Unit Pengirim         : {$unit_asal_lbl}\n"
            . "- Unit Penerima         : {$unit_tuj_lbl}\n"
            . "- Tanggal Terima        : {$tgl_terima_fmt}\n"
            . "- Diterima Oleh         : " . ($header['PenerimaAkun'] ?? '-') . "\n"
            . "- Jumlah Diterima       : {$jml_barang} Unit\n\n"
            . "Rincian Hasil Pemeriksaan:\n{$list_brg_text}\n"
            . "Hormat kami,\nSistem Manajemen Aset S41 - PT PLN (Persero)";

        // Email 2: Lengkap dengan Lampiran PDF
        $body_email_pdf = "
        <div style='font-family:Arial,sans-serif; color:#333; line-height:1.5; max-width:650px;'>
            <div style='background:#198754; color:#fff; padding:15px 20px; border-radius:6px 6px 0 0;'>
                <h3 style='margin:0;'>Lampiran Berita Acara Penerimaan Barang S41</h3>
                <small>Sistem Manajemen Aset S41 - PT PLN (Persero)</small>
            </div>
            <div style='border:1px solid #ddd; border-top:none; padding:20px; border-radius:0 0 6px 6px;'>
                <p>Halo <strong>" . htmlspecialchars($nama_pembuat) . "</strong>,</p>
                <p>Berikut terlampir dokumen lengkap <strong>Formulir Pengiriman dan Penerimaan Barang</strong> dalam format PDF untuk pengiriman <strong>" . htmlspecialchars($header['NoFormKirim']) . "</strong> (No Terima: <strong>" . htmlspecialchars($no_formulir_terima) . "</strong>, diterima pada {$tgl_terima_fmt} oleh <strong>" . htmlspecialchars($unit_tuj_lbl) . "</strong>).</p>
                <table style='width:100%; border-collapse:collapse; font-size:12px; margin-top:12px;'>
                    <thead>
                        <tr style='background:#e9ecef;'>
                            <th style='border:1px solid #ddd; padding:6px;'>No</th>
                            <th style='border:1px solid #ddd; padding:6px;'>No Ref / IMEI</th>
                            <th style='border:1px solid #ddd; padding:6px;'>Stiker QC</th>
                            <th style='border:1px solid #ddd; padding:6px;'>Cacat Fisik</th>
                            <th style='border:1px solid #ddd; padding:6px;'>Status</th>
                        </tr>
                    </thead>
                    <tbody>{$list_brg_html}</tbody>
                </table>
                <hr style='border:none; border-top:1px solid #eee; margin:20px 0;'>
                <small style='color:#777;'>Email ini dikirim otomatis oleh Aplikasi Digita S41. Mohon tidak membalas email ini.</small>
            </div>
        </div>";

        $mail = createPengadaanSmtpMailer($mail_cfg);

        // Kirim Email 1: Pemberitahuan Aman Tanpa Lampiran
        foreach ($valid_recipients as $rec) {
            $mail->addAddress($rec['email'], $rec['nama']);
        }
        $mail->isHTML(true);
        $mail->Subject = "Pemberitahuan Penerimaan Barang S41 - {$header['NoFormKirim']} ({$no_formulir_terima})";
        $mail->Body    = $body_email_aman;
        $mail->AltBody = $alt_body_aman;
        $mail->send();

        $mail->clearAddresses();
        $mail->clearAttachments();
        $mail->AltBody = '';

        // Kirim Email 2: Dokumen PDF
        foreach ($valid_recipients as $rec) {
            $mail->addAddress($rec['email'], $rec['nama']);
        }
        $nama_file_pdf = 'Penerimaan_S41_' . preg_replace('/[^A-Za-z0-9\-]/', '_', $header['NoFormKirim']) . '.pdf';
        $mail->addStringAttachment($pdf_binary, $nama_file_pdf, 'base64', 'application/pdf');
        $mail->isHTML(true);
        $mail->Subject = "[Dokumen PDF] Penerimaan Barang S41: {$header['NoFormKirim']} ({$no_formulir_terima})";
        $mail->Body    = $body_email_pdf;
        $mail->send();

        $mail->smtpClose();

        $daftar_email = implode(', ', array_column($valid_recipients, 'email'));
        return [
            'status'  => true,
            'message' => "2 email laporan penerimaan berhasil dikirim ke pembuat pengiriman ({$daftar_email})."
        ];
    } catch (MailException $e) {
        if ($mail instanceof PHPMailer) {
            $mail->smtpClose();
        }
        return ['status' => false, 'message' => 'Gagal mengirim email SMTP: ' . $e->getMessage()];
    } catch (\Throwable $e) {
        if ($mail instanceof PHPMailer) {
            $mail->smtpClose();
        }
        return ['status' => false, 'message' => 'Gagal memproses PDF/Notifikasi Penerimaan: ' . $e->getMessage()];
    }
}

/**
 * Helper format label unit pengirim (asal)
 */
function formatLabelUnitPengirim(array $header): string
{
    $upi = trim((string)($header['NamaUpiAsal'] ?? $header['UnitUpi'] ?? ''));
    $ap  = trim((string)($header['NamaApAsal'] ?? $header['UnitAp'] ?? ''));
    $up  = trim((string)($header['NamaUpAsal'] ?? $header['UnitUp'] ?? ''));

    if ($up !== '') return $up;
    if ($ap !== '') return $ap;
    if ($upi !== '') return $upi;
    return '-';
}

/**
 * Helper format label unit tujuan
 */
function formatLabelUnitTujuan(array $header): string
{
    $upi = trim((string)($header['NamaUpiTujuan'] ?? $header['KodeUpiTujuan'] ?? ''));
    $ap  = trim((string)($header['NamaApTujuan'] ?? $header['KodeApTujuan'] ?? ''));
    $up  = trim((string)($header['NamaUpTujuan'] ?? $header['KodeUpTujuan'] ?? ''));

    if ($up !== '') return $up;
    if ($ap !== '') return $ap;
    if ($upi !== '') return $upi;
    return '-';
}

/**
 * Builder HTML PDF Sesuai Template "FORMULIR PENGIRIMAN DAN PENERIMAAN BARANG"
 * - Header kiri:
 *   * Jika pembuat adalah UPI (UnitAp kosong): "PT PLN (PERSERO)" + Nama UnitUpi pembuat
 *   * Jika pembuat adalah UnitAp (UnitAp terisi): "PT PLN (PERSERO)" + Nama UnitUpi + Nama UnitAp pembuat
 * - Header kanan atas: diisi Nomor Formulir Kirim (NoFormKirim)
 */
function buildHtmlPengirimanPenerimaanPdf(array $header, array $items, bool $is_penerimaan = false): string
{
    $v = function ($val) {
        return htmlspecialchars(trim((string)$val) === '' ? '' : (string)$val, ENT_QUOTES, 'UTF-8');
    };
    $cb = function (bool $checked) {
        return $checked ? '&#9745;' : '&#9744;';
    };

    // Header kiri dinamis sesuai unit pembuat pengiriman
    $nama_upi_pembuat = trim((string)($header['NamaUpiAsal'] ?? ''));
    if ($nama_upi_pembuat === '' && !empty($header['UnitUpi'])) {
        $nama_upi_pembuat = 'UPI ' . $header['UnitUpi'];
    }

    $nama_ap_pembuat = trim((string)($header['NamaApAsal'] ?? ''));
    if ($nama_ap_pembuat === '' && !empty($header['UnitAp'])) {
        $nama_ap_pembuat = 'AP ' . $header['UnitAp'];
    }

    $header_kiri_lines = ['PT PLN (PERSERO)'];
    if ($nama_upi_pembuat !== '') {
        $header_kiri_lines[] = strtoupper($nama_upi_pembuat);
    }
    if (!empty($header['UnitAp']) && $nama_ap_pembuat !== '') {
        $header_kiri_lines[] = strtoupper($nama_ap_pembuat);
    }
    $header_kiri_html = implode('<br>', array_map($v, $header_kiri_lines));

    // Header kanan atas: Nomor Formulir Kirim
    $no_form_kirim = $header['NoFormKirim'] ?? '-';

    // Unit Tujuan & Tanggal Terima
    $unit_tujuan_str = formatLabelUnitTujuan($header);
    $tgl_terima_str  = ($is_penerimaan && !empty($header['TglTerima']))
        ? date('d-m-Y', strtotime($header['TglTerima']))
        : '';

    $total_baris = max(25, count($items));

    ob_start();
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
        <meta charset="UTF-8">
        <style>
            @page { size: A4 portrait; margin: 10mm; }
            * { box-sizing: border-box; }
            body { font-family: "DejaVu Sans", Arial, sans-serif; font-size: 9.5px; color: #000; margin: 0; padding: 0; }
            table { width: 100%; border-collapse: collapse; margin-bottom: 0; }
            td, th { border: 1px solid #000; padding: 3.5px 5px; vertical-align: middle; }
            .judul { text-align: center; font-weight: bold; }
            .info-lbl { width: 18%; border-right: none; }
            .info-val { border-left: none; }
            .daftar th { font-weight: bold; text-align: center; background-color: #f8f9fa; font-size: 9px; }
            .daftar td { height: 19px; font-size: 8.8px; text-align: center; }
            .mono { font-family: "DejaVu Sans Mono", monospace; }
            .ttd-box { width: 25%; vertical-align: top; height: 85px; padding-top: 6px; text-align: center; font-size: 8.5px; }
        </style>
    </head>
    <body>
        <!-- HEADER DOKUMEN -->
        <table>
            <tr class="judul">
                <td style="width:28%; text-align:left; font-size:9px; line-height:1.35;">
                    <?= $header_kiri_html ?>
                </td>
                <td style="width:44%; font-size:11px; line-height:1.35;">
                    FORMULIR<br>PENGIRIMAN DAN PENERIMAAN BARANG
                </td>
                <td style="width:28%; font-weight:normal; font-size:9px; line-height:1.35;">
                    <strong>NOMOR</strong><br>
                    <span class="mono" style="font-size:8.5px;"><?= $v($no_form_kirim) ?></span>
                </td>
            </tr>
        </table>

        <!-- INFO UNIT TUJUAN & TANGGAL TERIMA -->
        <table>
            <tr>
                <td class="info-lbl">Unit Tujuan</td>
                <td class="info-val">: <?= $v($unit_tujuan_str) ?></td>
            </tr>
            <tr>
                <td class="info-lbl">Tanggal Terima</td>
                <td class="info-val">: <?= $v($tgl_terima_str) ?></td>
            </tr>
        </table>

        <!-- TABEL DAFTAR BARANG (MINIMAL 25 BARIS) -->
        <table class="daftar">
            <thead>
                <tr>
                    <th style="width:5%;">No</th>
                    <th style="width:27%;">IMEI</th>
                    <th style="width:16%;">Id Cocok</th>
                    <th style="width:16%;">Cacat Fisik</th>
                    <th style="width:16%;">Stiker QC</th>
                    <th style="width:20%;">Status</th>
                </tr>
            </thead>
            <tbody>
            <?php for ($i = 0; $i < $total_baris; $i++): ?>
                <?php $r = $items[$i] ?? null; ?>
                <tr>
                    <td><?= $i + 1 ?></td>
                    <?php if ($r): ?>
                        <?php
                        $qc_val    = strtoupper(trim((string)($r['StikerQC'] ?? '')));
                        $cacat_val = strtoupper(trim((string)($r['CacatFisik'] ?? '')));

                        $id_cocok_ya    = $is_penerimaan;
                        $id_cocok_tidak = false;

                        $cacat_ya    = ($cacat_val === 'YA');
                        $cacat_tidak = ($cacat_val === 'TIDAK');

                        $qc_ya    = ($qc_val === 'ADA' || $qc_val === 'YA');
                        $qc_tidak = ($qc_val === 'TIDAK');

                        $status_diterima = $is_penerimaan;
                        $status_ditolak  = false;
                        ?>
                        <td class="mono"><?= $v($r['NoRef']) ?></td>
                        <td><?= $cb($id_cocok_ya) ?> Ya &nbsp; <?= $cb($id_cocok_tidak) ?> Tidak</td>
                        <td><?= $cb($cacat_ya) ?> Ya &nbsp; <?= $cb($cacat_tidak) ?> Tidak</td>
                        <td><?= $cb($qc_ya) ?> Ya &nbsp; <?= $cb($qc_tidak) ?> Tidak</td>
                        <td><?= $cb($status_diterima) ?> Diterima &nbsp; <?= $cb($status_ditolak) ?> Ditolak</td>
                    <?php else: ?>
                        <td></td>
                        <td>&#9744; Ya &nbsp; &#9744; Tidak</td>
                        <td>&#9744; Ya &nbsp; &#9744; Tidak</td>
                        <td>&#9744; Ya &nbsp; &#9744; Tidak</td>
                        <td>&#9744; Diterima &nbsp; &#9744; Ditolak</td>
                    <?php endif; ?>
                </tr>
            <?php endfor; ?>
            </tbody>
        </table>

        <!-- KOLOM TANDA TANGAN 4 PEJABAT -->
        <table>
            <tr>
                <td class="ttd-box">
                    Menyiapkan,<br>Asman<br><br><br><br>(____________________)
                </td>
                <td class="ttd-box">
                    Menyetujui,<br>MSB Pengamanan<br>Pendapatan<br><br><br>(____________________)
                </td>
                <td class="ttd-box">
                    Memeriksa,<br>Team Leader Pengendalian<br>Piutang<br><br><br>(____________________)
                </td>
                <td class="ttd-box">
                    Menerima,<br>Asman Niaga<br><br><br><br>(____________________)
                </td>
            </tr>
            <tr>
                <td colspan="4" style="height:55px; vertical-align:top; font-weight:bold;">
                    Catatan Penerima:<br>
                </td>
            </tr>
        </table>
    </body>
    </html>
    <?php
    return ob_get_clean();
}