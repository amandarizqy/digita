<?php
// functions/order_notif_helper.php
use Dompdf\Dompdf;
use Dompdf\Options;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as MailException;

require_once __DIR__ . '/../vendor/autoload.php';

/**
 * Helper internal untuk membuat instance PHPMailer dengan konfigurasi SMTP aktif
 */
function createSmtpMailer(array $mail_cfg): PHPMailer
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
 * 1. NOTIFIKASI ORDER PASANG BARU -> MENGIRIM 2 EMAIL KE MASING-MASING SF.UP
 *    - Email 1: Pemberitahuan teks bersih tanpa lampiran (aman dari filter korporat)
 *    - Email 2: Email lengkap beserta lampiran PDF SPK & FPK
 */
function kirimNotifOrderPasang(PDO $conn, string $no_order): array
{
    $mail_cfg = require __DIR__ . '/../config/mail.php';
    $mail = null;

    try {
        // 1. Ambil Header Order & Nama Unit
        $st = $conn->prepare('SELECT o.NoFormOrder, o.TglOrder, o.KdPetugas, o.UnitUp, o.NamaAkun, u.NamaUnit
                              FROM frm_order o
                              LEFT JOIN master_up u ON u.UnitUp = o.UnitUp
                              WHERE o.NoFormOrder = ? LIMIT 1');
        $st->execute([$no_order]);
        $order = $st->fetch(PDO::FETCH_ASSOC);

        if (!$order) {
            return ['status' => false, 'message' => 'Data Order tidak ditemukan untuk notifikasi.'];
        }

        // 2. Ambil Detail FPK yang tergabung dalam Order
        $st_det = $conn->prepare("SELECT p.NoFpk, p.TglFpk, p.JenisPk, p.IdPel, p.LongDil, p.LatDil,
                                         pd.NoRef, pd.SimId, pd.ImeiModem, pd.NomorBarang,
                                         d.Nama, b.TglFba
                                  FROM frm_order_detil od
                                  JOIN frm_pk p ON p.NoFpk = od.NoFpk
                                  LEFT JOIN frm_pk_detil pd ON pd.NoFpk = p.NoFpk
                                  LEFT JOIN dil d ON d.IdPel = p.IdPel
                                  LEFT JOIN frm_ba b ON b.NoFpk = p.NoFpk AND b.JenisPekerjaan = 'PASANG'
                                  WHERE od.NoFormOrder = ?
                                  ORDER BY p.NoFpk ASC");
        $st_det->execute([$no_order]);
        $rows = $st_det->fetchAll(PDO::FETCH_ASSOC);

        // 3. Cari seluruh akun SF.UP aktif pada UnitUp yang sama
        $st_user = $conn->prepare("SELECT NamaPengguna, AlamatEmail 
                                   FROM master_pengguna 
                                   WHERE KodeHak = 'SF.UP' 
                                     AND UnitUp = ? 
                                     AND StatusData = 'AKTIF' 
                                     AND AlamatEmail IS NOT NULL 
                                     AND AlamatEmail != ''");
        $st_user->execute([$order['UnitUp']]);
        $penerima_list = $st_user->fetchAll(PDO::FETCH_ASSOC);

        $valid_recipients = [];
        foreach ($penerima_list as $u) {
            $email = trim($u['AlamatEmail']);
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $valid_recipients[$email] = [
                    'email' => $email,
                    'nama'  => $u['NamaPengguna'] ?: 'Petugas SF.UP'
                ];
            }
        }

        if (empty($valid_recipients)) {
            return [
                'status'  => false,
                'message' => "Tidak ditemukan akun SF.UP aktif dengan email valid pada UnitUp {$order['UnitUp']}."
            ];
        }

        // 4. Generate PDF Lengkap untuk Email ke-2
        $html_pdf = buildHtmlOrderPdf($order, $rows);

        $options = new Options();
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isHtml5ParserEnabled', true);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html_pdf, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        $pdf_binary = $dompdf->output();

        // 5. Susun Konten Email 1 (Aman Tanpa Lampiran) dan Email 2 (Dengan Lampiran PDF)
        $tgl_order_fmt = $order['TglOrder'] ? date('d-m-Y', strtotime($order['TglOrder'])) : '-';
        $unit_label    = trim((string)($order['NamaUnit'] ?? '')) !== '' ? $order['NamaUnit'] . " ({$order['UnitUp']})" : $order['UnitUp'];
        $jumlah_fpk    = count($rows);

        $list_fpk_html = '';
        $list_fpk_text = '';
        foreach ($rows as $idx => $r) {
            $no = $idx + 1;
            $no_fpk = $r['NoFpk'] ?? '-';
            $id_pel = $r['IdPel'] ?? '-';
            $nama_p = $r['Nama'] ?? '-';
            $no_ref = $r['NoRef'] ?? '-';

            $list_fpk_html .= "<tr>
                <td style='border:1px solid #ccc; padding:6px; text-align:center;'>{$no}</td>
                <td style='border:1px solid #ccc; padding:6px; font-family:monospace;'>" . htmlspecialchars($no_fpk) . "</td>
                <td style='border:1px solid #ccc; padding:6px; font-family:monospace;'>" . htmlspecialchars($id_pel) . "</td>
                <td style='border:1px solid #ccc; padding:6px;'>" . htmlspecialchars($nama_p) . "</td>
                <td style='border:1px solid #ccc; padding:6px; font-family:monospace;'>" . htmlspecialchars($no_ref) . "</td>
            </tr>";

            $list_fpk_text .= "{$no}. FPK: {$no_fpk} | IDPEL: {$id_pel} | Nama: {$nama_p} | NoRef: {$no_ref}\n";
        }

        // Body Email 1: Sangat sederhana, tanpa banner gambar/warna mencolok, tanpa tautan, tanpa lampiran
        $body_email_aman = "
        <div style='font-family:Arial,sans-serif; font-size:13px; color:#222; line-height:1.6;'>
            <p>Yth. Tim Lapangan SF.UP {$unit_label},</p>
            <p>Bersama ini kami informasikan bahwa telah diterbitkan Order Pemasangan Baru (SPK) pada Aplikasi Digita S41 dengan rincian sebagai berikut:</p>
            <table style='border-collapse:collapse; margin:12px 0; font-size:13px;'>
                <tr><td style='padding:4px 12px 4px 0;'><strong>Nomor Order</strong></td><td>: {$order['NoFormOrder']}</td></tr>
                <tr><td style='padding:4px 12px 4px 0;'><strong>Unit Pelaksana</strong></td><td>: {$unit_label}</td></tr>
                <tr><td style='padding:4px 12px 4px 0;'><strong>Tanggal Order</strong></td><td>: {$tgl_order_fmt}</td></tr>
                <tr><td style='padding:4px 12px 4px 0;'><strong>Dibuat Oleh</strong></td><td>: " . htmlspecialchars($order['NamaAkun']) . "</td></tr>
                <tr><td style='padding:4px 12px 4px 0;'><strong>Jumlah Target</strong></td><td>: {$jumlah_fpk} FPK Pemasangan</td></tr>
            </table>
            <p><strong>Daftar Target Pemasangan:</strong></p>
            <table style='width:100%; border-collapse:collapse; font-size:12px;'>
                <thead>
                    <tr style='background:#f2f2f2;'>
                        <th style='border:1px solid #ccc; padding:6px;'>No</th>
                        <th style='border:1px solid #ccc; padding:6px;'>No FPK</th>
                        <th style='border:1px solid #ccc; padding:6px;'>IDPEL</th>
                        <th style='border:1px solid #ccc; padding:6px;'>Nama Pelanggan</th>
                        <th style='border:1px solid #ccc; padding:6px;'>No Ref Alat</th>
                    </tr>
                </thead>
                <tbody>{$list_fpk_html}</tbody>
            </table>
            <p style='margin-top:14px;'>Silakan membuka Aplikasi Digita S41 pada menu Pemasangan - Mutasi Pasang untuk melihat detail dan menginput Berita Acara pemasangan. Salinan dokumen PDF juga dikirimkan pada email terpisah.</p>
            <p style='color:#555; font-size:12px; margin-top:16px;'>Hormat kami,<br>Sistem Manajemen Aset S41 - PT PLN (Persero)</p>
        </div>";

        $alt_body_aman = "Yth. Tim Lapangan SF.UP {$unit_label},\n\n"
            . "Telah diterbitkan Order Pemasangan Baru (SPK) pada Aplikasi Digita S41:\n"
            . "- Nomor Order    : {$order['NoFormOrder']}\n"
            . "- Unit Pelaksana : {$unit_label}\n"
            . "- Tanggal Order  : {$tgl_order_fmt}\n"
            . "- Dibuat Oleh    : {$order['NamaAkun']}\n"
            . "- Jumlah Target  : {$jumlah_fpk} FPK Pemasangan\n\n"
            . "Daftar Target Pemasangan:\n{$list_fpk_text}\n"
            . "Silakan membuka Aplikasi Digita S41 pada menu Pemasangan - Mutasi Pasang untuk menindaklanjuti.\n\n"
            . "Hormat kami,\nSistem Manajemen Aset S41 - PT PLN (Persero)";

        // Body Email 2: Lengkap dengan Lampiran PDF
        $body_email_pdf = "
        <div style='font-family:Arial,sans-serif; color:#333; line-height:1.5; max-width:650px;'>
            <div style='background:#0d6efd; color:#fff; padding:15px 20px; border-radius:6px 6px 0 0;'>
                <h3 style='margin:0;'>Lampiran Dokumen Order Pemasangan Baru (SPK)</h3>
                <small>Sistem Manajemen Aset S41 - PT PLN (Persero)</small>
            </div>
            <div style='border:1px solid #ddd; border-top:none; padding:20px; border-radius:0 0 6px 6px;'>
                <p>Halo Tim Lapangan (<strong>SF.UP</strong>),</p>
                <p>Berikut terlampir dokumen lengkap <strong>Formulir Order &amp; seluruh FPK</strong> dalam format PDF untuk <strong>Nomor Order {$order['NoFormOrder']}</strong> ({$unit_label}, Tanggal {$tgl_order_fmt}, Total {$jumlah_fpk} FPK).</p>
                <table style='width:100%; border-collapse:collapse; font-size:12px; margin-top:12px;'>
                    <thead>
                        <tr style='background:#e9ecef;'>
                            <th style='border:1px solid #ddd; padding:6px;'>No</th>
                            <th style='border:1px solid #ddd; padding:6px;'>No FPK</th>
                            <th style='border:1px solid #ddd; padding:6px;'>IDPEL</th>
                            <th style='border:1px solid #ddd; padding:6px;'>Nama Pelanggan</th>
                            <th style='border:1px solid #ddd; padding:6px;'>No Ref Alat</th>
                        </tr>
                    </thead>
                    <tbody>{$list_fpk_html}</tbody>
                </table>
                <hr style='border:none; border-top:1px solid #eee; margin:20px 0;'>
                <small style='color:#777;'>Email ini dikirim otomatis oleh Aplikasi Digita S41. Mohon tidak membalas email ini.</small>
            </div>
        </div>";

        $mail = createSmtpMailer($mail_cfg);

        // --- KIRIM EMAIL 1: PEMBERITAHUAN AMAN TANPA LAMPIRAN ---
        foreach ($valid_recipients as $rec) {
            $mail->addAddress($rec['email'], $rec['nama']);
        }
        $mail->isHTML(true);
        $mail->Subject = "Pemberitahuan Order Pemasangan S41 - {$no_order} Unit {$order['UnitUp']}";
        $mail->Body    = $body_email_aman;
        $mail->AltBody = $alt_body_aman;
        $mail->send();

        // Bersihkan penerima & body sebelum mengirim Email 2
        $mail->clearAddresses();
        $mail->clearAttachments();
        $mail->AltBody = '';

        // --- KIRIM EMAIL 2: DOKUMEN LENGKAP DENGAN LAMPIRAN PDF ---
        foreach ($valid_recipients as $rec) {
            $mail->addAddress($rec['email'], $rec['nama']);
        }
        $nama_file_pdf = 'Order_SPK_' . preg_replace('/[^A-Za-z0-9\-]/', '_', $no_order) . '.pdf';
        $mail->addStringAttachment($pdf_binary, $nama_file_pdf, 'base64', 'application/pdf');
        $mail->isHTML(true);
        $mail->Subject = "[Dokumen PDF] Order Pemasangan S41: {$no_order} (Unit {$order['UnitUp']})";
        $mail->Body    = $body_email_pdf;
        $mail->send();

        $mail->smtpClose();

        $daftar_email = implode(', ', array_column($valid_recipients, 'email'));
        return [
            'status'  => true,
            'message' => "2 email notifikasi (pemberitahuan & lampiran PDF) berhasil dikirim ke SF.UP ({$daftar_email})."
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
        return ['status' => false, 'message' => 'Gagal memproses PDF/Notifikasi: ' . $e->getMessage()];
    }
}

/**
 * 2. NOTIFIKASI FINALISASI MUTASI PASANG -> MENGIRIM 2 EMAIL KE PEMBUAT ORDER & TL.UP
 *    - Email 1: Pemberitahuan teks bersih tanpa lampiran (aman dari filter korporat)
 *    - Email 2: Laporan lengkap beserta lampiran PDF Rekap SPK & Berita Acara + Foto
 */
function kirimNotifFinalisasiMutasi(PDO $conn, string $no_order): array
{
    $mail_cfg = require __DIR__ . '/../config/mail.php';
    $mail = null;

    try {
        // 1. Ambil Header Order
        $st = $conn->prepare('SELECT o.NoFormOrder, o.TglOrder, o.KdPetugas, o.UnitUp, o.NamaAkun, u.NamaUnit
                              FROM frm_order o
                              LEFT JOIN master_up u ON u.UnitUp = o.UnitUp
                              WHERE o.NoFormOrder = ? LIMIT 1');
        $st->execute([$no_order]);
        $order = $st->fetch(PDO::FETCH_ASSOC);

        if (!$order) {
            return ['status' => false, 'message' => 'Data Order tidak ditemukan untuk notifikasi finalisasi.'];
        }

        // 2. Ambil Seluruh Data FPK + Berita Acara Lengkap
        $st_det = $conn->prepare("SELECT p.NoFpk, p.TglFpk, p.JenisPk, p.IdPel, p.LongDil, p.LatDil,
                                         pd.NoRef, pd.SimId, pd.ImeiModem, pd.NomorBarang,
                                         d.Nama,
                                         b.NoFba, b.TglFba, b.NamaAkun AS PetugasBa,
                                         bd.PosisiPasang, bd.LampuIndikator, bd.`Long` AS LongPasang, bd.`Lat` AS LatPasang,
                                         bd.FotoBarang, bd.FotoTerpasang
                                  FROM frm_order_detil od
                                  JOIN frm_pk p ON p.NoFpk = od.NoFpk
                                  LEFT JOIN frm_pk_detil pd ON pd.NoFpk = p.NoFpk
                                  LEFT JOIN dil d ON d.IdPel = p.IdPel
                                  LEFT JOIN frm_ba b ON b.NoFpk = p.NoFpk AND b.JenisPekerjaan = 'PASANG'
                                  LEFT JOIN frm_ba_detil bd ON bd.NoFba = b.NoFba AND bd.NoRef = pd.NoRef AND bd.StatusPekerjaan = 'PASANG'
                                  WHERE od.NoFormOrder = ?
                                  ORDER BY p.NoFpk ASC");
        $st_det->execute([$no_order]);
        $rows = $st_det->fetchAll(PDO::FETCH_ASSOC);

        // 3. Kumpulkan Penerima: Pembuat Order (NamaAkun) + TL.UP pada UnitUp yang sama
        $valid_recipients = [];

        if (!empty($order['NamaAkun'])) {
            $st_creator = $conn->prepare("SELECT NamaPengguna, AlamatEmail 
                                          FROM master_pengguna 
                                          WHERE NamaAkun = ? 
                                            AND StatusData = 'AKTIF' 
                                            AND AlamatEmail IS NOT NULL 
                                            AND AlamatEmail != '' LIMIT 1");
            $st_creator->execute([$order['NamaAkun']]);
            if ($creator = $st_creator->fetch(PDO::FETCH_ASSOC)) {
                $email = trim($creator['AlamatEmail']);
                if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $valid_recipients[$email] = [
                        'email' => $email,
                        'nama'  => $creator['NamaPengguna'] ?: $order['NamaAkun']
                    ];
                }
            }
        }

        $st_tl = $conn->prepare("SELECT NamaPengguna, AlamatEmail 
                                 FROM master_pengguna 
                                 WHERE KodeHak = 'TL.UP' 
                                   AND UnitUp = ? 
                                   AND StatusData = 'AKTIF' 
                                   AND AlamatEmail IS NOT NULL 
                                   AND AlamatEmail != ''");
        $st_tl->execute([$order['UnitUp']]);
        foreach ($st_tl->fetchAll(PDO::FETCH_ASSOC) as $tl) {
            $email = trim($tl['AlamatEmail']);
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $valid_recipients[$email] = [
                    'email' => $email,
                    'nama'  => $tl['NamaPengguna'] ?: 'Team Leader UP'
                ];
            }
        }

        if (empty($valid_recipients)) {
            return [
                'status'  => false,
                'message' => "Tidak ditemukan email valid untuk pembuat order maupun TL.UP pada UnitUp {$order['UnitUp']}."
            ];
        }

        // 4. Generate PDF Lengkap untuk Email ke-2
        $html_pdf = buildHtmlMutasiBaPdf($order, $rows);

        $options = new Options();
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isHtml5ParserEnabled', true);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html_pdf, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        $pdf_binary = $dompdf->output();

        // 5. Susun Konten Email 1 (Aman Tanpa Lampiran) dan Email 2 (Dengan Lampiran PDF)
        $tgl_order_fmt = $order['TglOrder'] ? date('d-m-Y', strtotime($order['TglOrder'])) : '-';
        $unit_label    = trim((string)($order['NamaUnit'] ?? '')) !== '' ? $order['NamaUnit'] . " ({$order['UnitUp']})" : $order['UnitUp'];
        $jumlah_ba     = count($rows);

        $list_ba_html = '';
        $list_ba_text = '';
        foreach ($rows as $idx => $r) {
            $no      = $idx + 1;
            $no_fba  = $r['NoFba'] ?? '-';
            $id_pel  = $r['IdPel'] ?? '-';
            $nama_p  = $r['Nama'] ?? '-';
            $no_ref  = $r['NoRef'] ?? '-';
            $tgl_psg = !empty($r['TglFba']) ? date('d-m-Y', strtotime($r['TglFba'])) : '-';

            $list_ba_html .= "<tr>
                <td style='border:1px solid #ccc; padding:6px; text-align:center;'>{$no}</td>
                <td style='border:1px solid #ccc; padding:6px; font-family:monospace;'>" . htmlspecialchars($no_fba) . "</td>
                <td style='border:1px solid #ccc; padding:6px; font-family:monospace;'>" . htmlspecialchars($id_pel) . "</td>
                <td style='border:1px solid #ccc; padding:6px;'>" . htmlspecialchars($nama_p) . "</td>
                <td style='border:1px solid #ccc; padding:6px; font-family:monospace;'>" . htmlspecialchars($no_ref) . "</td>
                <td style='border:1px solid #ccc; padding:6px; text-align:center;'>{$tgl_psg}</td>
            </tr>";

            $list_ba_text .= "{$no}. BA: {$no_fba} | IDPEL: {$id_pel} | Nama: {$nama_p} | NoRef: {$no_ref} | Tgl Pasang: {$tgl_psg}\n";
        }

        // Body Email 1: Sangat sederhana, tanpa lampiran, tanpa tautan
        $body_email_aman = "
        <div style='font-family:Arial,sans-serif; font-size:13px; color:#222; line-height:1.6;'>
            <p>Yth. Pembuat Order / Team Leader TL.UP {$unit_label},</p>
            <p>Bersama ini kami informasikan bahwa pelaksanaan Mutasi Pemasangan S41 telah selesai difinalisasi oleh tim lapangan dengan rincian sebagai berikut:</p>
            <table style='border-collapse:collapse; margin:12px 0; font-size:13px;'>
                <tr><td style='padding:4px 12px 4px 0;'><strong>Nomor Order</strong></td><td>: {$order['NoFormOrder']}</td></tr>
                <tr><td style='padding:4px 12px 4px 0;'><strong>Unit Pelaksana</strong></td><td>: {$unit_label}</td></tr>
                <tr><td style='padding:4px 12px 4px 0;'><strong>Tanggal Order</strong></td><td>: {$tgl_order_fmt}</td></tr>
                <tr><td style='padding:4px 12px 4px 0;'><strong>Total Terpasang</strong></td><td>: {$jumlah_ba} Unit Perangkat S41</td></tr>
            </table>
            <p><strong>Rincian Realisasi Berita Acara:</strong></p>
            <table style='width:100%; border-collapse:collapse; font-size:12px;'>
                <thead>
                    <tr style='background:#f2f2f2;'>
                        <th style='border:1px solid #ccc; padding:6px;'>No</th>
                        <th style='border:1px solid #ccc; padding:6px;'>No BA</th>
                        <th style='border:1px solid #ccc; padding:6px;'>IDPEL</th>
                        <th style='border:1px solid #ccc; padding:6px;'>Nama Pelanggan</th>
                        <th style='border:1px solid #ccc; padding:6px;'>No Ref Alat</th>
                        <th style='border:1px solid #ccc; padding:6px;'>Tgl Pasang</th>
                    </tr>
                </thead>
                <tbody>{$list_ba_html}</tbody>
            </table>
            <p style='margin-top:14px;'>Silakan membuka Aplikasi Digita S41 pada menu Pemasangan - Monitoring untuk memeriksa hasil mutasi dan perangkat terpasang. Salinan dokumen PDF Berita Acara beserta foto juga dikirimkan pada email terpisah.</p>
            <p style='color:#555; font-size:12px; margin-top:16px;'>Hormat kami,<br>Sistem Manajemen Aset S41 - PT PLN (Persero)</p>
        </div>";

        $alt_body_aman = "Yth. Pembuat Order / Team Leader TL.UP {$unit_label},\n\n"
            . "Pelaksanaan Mutasi Pemasangan S41 telah selesai difinalisasi:\n"
            . "- Nomor Order     : {$order['NoFormOrder']}\n"
            . "- Unit Pelaksana  : {$unit_label}\n"
            . "- Tanggal Order   : {$tgl_order_fmt}\n"
            . "- Total Terpasang : {$jumlah_ba} Unit Perangkat S41\n\n"
            . "Rincian Realisasi Berita Acara:\n{$list_ba_text}\n"
            . "Silakan membuka Aplikasi Digita S41 pada menu Pemasangan - Monitoring untuk memeriksa hasilnya.\n\n"
            . "Hormat kami,\nSistem Manajemen Aset S41 - PT PLN (Persero)";

        // Body Email 2: Lengkap dengan Lampiran PDF
        $body_email_pdf = "
        <div style='font-family:Arial,sans-serif; color:#333; line-height:1.5; max-width:680px;'>
            <div style='background:#198754; color:#fff; padding:15px 20px; border-radius:6px 6px 0 0;'>
                <h3 style='margin:0;'>Lampiran PDF Finalisasi Mutasi Pemasangan S41</h3>
                <small>Sistem Manajemen Aset S41 - PT PLN (Persero)</small>
            </div>
            <div style='border:1px solid #ddd; border-top:none; padding:20px; border-radius:0 0 6px 6px;'>
                <p>Halo <strong>Pembuat Order / Team Leader (TL.UP)</strong>,</p>
                <p>Berikut terlampir dokumen lengkap <strong>Rekapitulasi SPK &amp; Berita Acara Pemasangan beserta dokumentasi foto</strong> dalam format PDF untuk <strong>Nomor Order {$order['NoFormOrder']}</strong> ({$unit_label}, Total {$jumlah_ba} Unit).</p>
                <table style='width:100%; border-collapse:collapse; font-size:12px; margin-top:12px;'>
                    <thead>
                        <tr style='background:#e9ecef;'>
                            <th style='border:1px solid #ddd; padding:6px;'>No</th>
                            <th style='border:1px solid #ddd; padding:6px;'>No BA</th>
                            <th style='border:1px solid #ddd; padding:6px;'>IDPEL</th>
                            <th style='border:1px solid #ddd; padding:6px;'>Nama Pelanggan</th>
                            <th style='border:1px solid #ddd; padding:6px;'>No Ref Alat</th>
                            <th style='border:1px solid #ddd; padding:6px;'>Tgl Pasang</th>
                        </tr>
                    </thead>
                    <tbody>{$list_ba_html}</tbody>
                </table>
                <hr style='border:none; border-top:1px solid #eee; margin:20px 0;'>
                <small style='color:#777;'>Email ini dikirim otomatis oleh Aplikasi Digita S41. Mohon tidak membalas email ini.</small>
            </div>
        </div>";

        $mail = createSmtpMailer($mail_cfg);

        // --- KIRIM EMAIL 1: PEMBERITAHUAN AMAN TANPA LAMPIRAN ---
        foreach ($valid_recipients as $rec) {
            $mail->addAddress($rec['email'], $rec['nama']);
        }
        $mail->isHTML(true);
        $mail->Subject = "Pemberitahuan Finalisasi Mutasi Pasang S41 - {$no_order} Unit {$order['UnitUp']}";
        $mail->Body    = $body_email_aman;
        $mail->AltBody = $alt_body_aman;
        $mail->send();

        // Bersihkan penerima & body sebelum mengirim Email 2
        $mail->clearAddresses();
        $mail->clearAttachments();
        $mail->AltBody = '';

        // --- KIRIM EMAIL 2: DOKUMEN LENGKAP DENGAN LAMPIRAN PDF ---
        foreach ($valid_recipients as $rec) {
            $mail->addAddress($rec['email'], $rec['nama']);
        }
        $nama_file_pdf = 'BA_Mutasi_Pasang_' . preg_replace('/[^A-Za-z0-9\-]/', '_', $no_order) . '.pdf';
        $mail->addStringAttachment($pdf_binary, $nama_file_pdf, 'base64', 'application/pdf');
        $mail->isHTML(true);
        $mail->Subject = "[Dokumen PDF] Mutasi Pasang Selesai: {$no_order} (Unit {$order['UnitUp']})";
        $mail->Body    = $body_email_pdf;
        $mail->send();

        $mail->smtpClose();

        $daftar_email = implode(', ', array_column($valid_recipients, 'email'));
        return [
            'status'  => true,
            'message' => "2 email laporan (pemberitahuan & lampiran PDF BA) berhasil dikirim ke: {$daftar_email}."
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
        return ['status' => false, 'message' => 'Gagal memproses PDF/Notifikasi Finalisasi: ' . $e->getMessage()];
    }
}

function buildHtmlOrderPdf(array $order, array $rows): string
{
    $tgl         = $order['TglOrder'] ? date('d-m-Y', strtotime($order['TglOrder'])) : '-';
    $unit        = trim((string)($order['NamaUnit'] ?? '')) !== '' ? $order['NamaUnit'] : ($order['UnitUp'] ?? '-');
    $total_baris = max(25, count($rows));

    $v = function ($val) {
        return htmlspecialchars(trim((string)$val) === '' ? '' : (string)$val, ENT_QUOTES, 'UTF-8');
    };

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
            td, th { border: 1px solid #000; padding: 3px 5px; vertical-align: middle; }
            .judul { text-align: center; font-weight: bold; }
            .lbl { width: 18%; }
            .lbl-fpk { width: 22%; }
            .daftar th { font-weight: bold; text-align: center; background-color: #f8f9fa; }
            .daftar td { height: 18px; font-size: 9px; }
            .daftar .no { width: 4%; text-align: center; }
            .mono { font-family: "DejaVu Sans Mono", monospace; }
            .page-break { page-break-before: always; }
            .bg-light { background-color: #f8f9fa; }
        </style>
    </head>
    <body>
        <table>
            <tr class="judul">
                <td style="width:25%;text-align:left;">PT PLN (PERSERO)<br>UID BANTEN<br><?= $v($unit) ?></td>
                <td style="width:50%; font-size:12px;">FORMULIR<br>ORDER PERINTAH KERJA</td>
                <td style="width:25%; font-weight:normal;">NOMOR DOKUMEN<br>FM-2026-Z</td>
            </tr>
        </table>
        <table>
            <tr><td class="lbl">Nomor Order</td><td>: <?= $v($order['NoFormOrder']) ?></td></tr>
            <tr><td class="lbl">Unit</td><td>: <?= $v($unit) ?></td></tr>
            <tr><td class="lbl">Nama Petugas</td><td>: <?= $v($order['KdPetugas'] ?? '-') ?></td></tr>
            <tr><td class="lbl">Tanggal</td><td>: <?= $v($tgl) ?></td></tr>
        </table>

        <table class="daftar">
            <thead>
                <tr>
                    <th class="no">No</th>
                    <th style="width:27%;">No Perintah Kerja</th>
                    <th style="width:15%;">IdPel</th>
                    <th style="width:19%;">No Ref IMEI</th>
                    <th style="width:24%;">SIM Id &ndash; Nomor Kontak</th>
                    <th style="width:11%;">Tgl Pasang</th>
                </tr>
            </thead>
            <tbody>
            <?php for ($i = 0; $i < $total_baris; $i++): ?>
                <?php $r = $rows[$i] ?? null; ?>
                <tr>
                    <td class="no"><?= $i + 1 ?></td>
                    <?php if ($r): ?>
                        <?php
                        $sim = trim((string) ($r['SimId'] ?? ''));
                        $knt = trim((string) ($r['NomorBarang'] ?? ''));
                        $sim_kontak = ($sim === '' && $knt === '') ? '' : ($sim !== '' ? $sim : '-') . ' - ' . ($knt !== '' ? $knt : '-');
                        ?>
                        <td class="mono" style="text-align:center;"><?= $v($r['NoFpk']) ?></td>
                        <td style="text-align:center;"><?= $v($r['IdPel']) ?></td>
                        <td class="mono" style="text-align:center;"><?= $v($r['NoRef'] ?? '') ?></td>
                        <td class="mono" style="text-align:center;"><?= $v($sim_kontak) ?></td>
                        <td style="text-align:center;"><?= !empty($r['TglFba']) ? date('d-m-Y', strtotime($r['TglFba'])) : '' ?></td>
                    <?php else: ?>
                        <td></td><td></td><td></td><td></td><td></td>
                    <?php endif; ?>
                </tr>
            <?php endfor; ?>
            </tbody>
        </table>

        <table style="text-align:center;">
            <tr>
                <td style="width:33%; vertical-align:top; height:85px; padding-top:8px;">
                    Memeriksa,<br>Team Leader Pengendalian Piutang<br><br><br><br>(____________________)
                </td>
                <td style="width:34%; vertical-align:top; height:85px; padding-top:8px;">
                    Memeriksa,<br>Team Leader Pengendalian Piutang<br><br><br><br>(____________________)
                </td>
                <td style="width:33%; vertical-align:top; height:85px; padding-top:8px;">
                    Menerima,<br>Petugas<br><br><br><br>( <?= $v($order['KdPetugas'] ?? '____________________') ?> )
                </td>
            </tr>
        </table>

        <?php foreach ($rows as $d): ?>
            <?php
            $cb_pasang      = ($d['JenisPk'] === 'PASANG') ? '&#9745;' : '&#9744;';
            $cb_bongkar     = ($d['JenisPk'] === 'BONGKAR') ? '&#9745;' : '&#9744;';
            $cb_pelihara    = ($d['JenisPk'] === 'PEMELIHARAAN') ? '&#9745;' : '&#9744;';
            $tgl_pasang_fpk = !empty($d['TglFba']) ? date('d-m-Y', strtotime($d['TglFba'])) : '.......................';
            ?>
            <div class="page-break"></div>
            <table>
                <tr class="judul">
                    <td style="width:25%; text-align:left;">PT PLN (PERSERO)<br>UID BANTEN<br><?= $v($unit) ?></td>
                    <td style="width:50%; font-size:12px;">FORMULIR<br>PERINTAH KERJA</td>
                    <td style="width:25%; font-weight:normal;">NOMOR DOKUMEN<br>FM-2026-Z</td>
                </tr>
            </table>
            <table>
                <tr><td class="lbl-fpk">Unit</td><td colspan="2">: <?= $v($unit) ?></td></tr>
                <tr><td class="lbl-fpk">Tanggal</td><td colspan="2">: <?= date('d-m-Y', strtotime($d['TglFpk'])) ?></td></tr>
                <tr><td class="lbl-fpk">Jenis PK</td><td colspan="2">: <?= $cb_pasang ?> PASANG &nbsp;&nbsp;&nbsp;&nbsp; <?= $cb_bongkar ?> BONGKAR &nbsp;&nbsp;&nbsp;&nbsp; <?= $cb_pelihara ?> PEMELIHARAAN</td></tr>
                <tr><td class="lbl-fpk">Nomor Form</td><td colspan="2">: <?= $v($d['NoFpk']) ?></td></tr>
                <tr><td class="lbl-fpk">Id Pelanggan</td><td colspan="2">: <?= $v($d['IdPel']) ?></td></tr>
                <tr><td class="lbl-fpk">Nama</td><td colspan="2">: <?= $v($d['Nama']) ?></td></tr>
                <tr><td class="lbl-fpk">Tikor DIL</td><td colspan="2">: Long: <?= $v($d['LongDil']) ?> &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp; Lat: <?= $v($d['LatDil']) ?></td></tr>
                
                <tr class="judul bg-light"><td class="lbl-fpk"></td><td style="width:39%;">BONGKAR</td><td style="width:39%;">PASANG</td></tr>
                
                <tr><td class="judul" style="text-align:center;" colspan="3">MODEM</td></tr>
                <tr><td class="lbl-fpk">IMEI</td><td>: </td><td>: <?= $v($d['ImeiModem']) ?></td></tr>
                <tr><td class="lbl-fpk">Nomor SIM</td><td>: </td><td>: <?= $v($d['SimId']) ?></td></tr>
                <tr><td class="lbl-fpk">Nomor Kontak</td><td>: </td><td>: <?= $v($d['NomorBarang']) ?></td></tr>
                
                <tr><td class="judul" style="text-align:center;" colspan="3">S41</td></tr>
                <tr><td class="lbl-fpk">NoRef IMEI</td><td>: </td><td>: <?= $v($d['NoRef']) ?></td></tr>
                <tr><td class="lbl-fpk">Nomor SIM</td><td>: </td><td>: <?= $v($d['SimId']) ?></td></tr>
                <tr><td class="lbl-fpk">Nomor Kontak</td><td>: </td><td>: <?= $v($d['NomorBarang']) ?></td></tr>
                <tr><td class="lbl-fpk">Tanggal Pasang</td><td>: .......................</td><td>: <?= $tgl_pasang_fpk ?></td></tr>
                <tr><td class="lbl-fpk">Tikor</td><td>: Long: ....................... Lat: .......................</td><td>: Long: ....................... Lat: .......................</td></tr>
                <tr><td class="lbl-fpk">Posisi</td>
                    <td>&#9744; Pangkal &nbsp; &#9744; Tengah &nbsp; &#9744; Ujung</td>
                    <td>&#9744; Pangkal &nbsp; &#9744; Tengah &nbsp; &#9744; Ujung</td>
                </tr>
                <tr><td class="lbl-fpk">Lampu indikator</td>
                    <td>&#9744; Menyala &nbsp;&nbsp;&nbsp;&nbsp; &#9744; Tidak Menyala</td>
                    <td>&#9744; Menyala &nbsp;&nbsp;&nbsp;&nbsp; &#9744; Tidak Menyala</td>
                </tr>
                <tr><td class="lbl-fpk">Foto Barang</td>
                    <td>&#9744; Ada Dilampirkan &nbsp; &#9744; Tidak Dilampirkan</td>
                    <td>&#9744; Ada Dilampirkan &nbsp; &#9744; Tidak Dilampirkan</td>
                </tr>
                <tr><td class="lbl-fpk">Foto Terpasang</td>
                    <td>&#9744; Ada Dilampirkan &nbsp; &#9744; Tidak Dilampirkan</td>
                    <td>&#9744; Ada Dilampirkan &nbsp; &#9744; Tidak Dilampirkan</td>
                </tr>
            </table>

            <table style="text-align:center;">
                <tr>
                    <td style="width:33%; vertical-align:top; height:85px; padding-top:8px;">
                        Memasang,<br>Petugas<br><br><br><br>(____________________)
                    </td>
                    <td style="width:34%; vertical-align:top; height:85px; padding-top:8px;">
                        Memeriksa,<br>Staf Pengendalian Piutang<br><br><br><br>(____________________)
                    </td>
                    <td style="width:33%; vertical-align:top; height:85px; padding-top:8px;">
                        Menyetujui,<br>Team Leader Pengendalian Piutang<br><br><br><br>(____________________)
                    </td>
                </tr>
            </table>
            <table>
                <tr>
                    <td style="height:60px; vertical-align:top; font-weight:bold;">Catatan Pemasangan:<br></td>
                </tr>
            </table>
        <?php endforeach; ?>
    </body>
    </html>
    <?php
    return ob_get_clean();
}

function buildHtmlMutasiBaPdf(array $order, array $rows): string
{
    $tgl         = $order['TglOrder'] ? date('d-m-Y', strtotime($order['TglOrder'])) : '-';
    $unit        = trim((string)($order['NamaUnit'] ?? '')) !== '' ? $order['NamaUnit'] : ($order['UnitUp'] ?? '-');
    $total_baris = max(25, count($rows));

    $v = function ($val) {
        return htmlspecialchars(trim((string)$val) === '' ? '' : (string)$val, ENT_QUOTES, 'UTF-8');
    };
    $cb = function ($cond) {
        return $cond ? '&#9745;' : '&#9744;';
    };

    ob_start();
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
        <meta charset="UTF-8">
        <style>
            @page { size: A4 portrait; margin: 9mm; }
            * { box-sizing: border-box; }
            body { font-family: "DejaVu Sans", Arial, sans-serif; font-size: 9px; color: #000; margin: 0; padding: 0; }
            table { width: 100%; border-collapse: collapse; margin-bottom: 0; }
            td, th { border: 1px solid #000; padding: 2.5px 5px; vertical-align: middle; }
            .judul { text-align: center; font-weight: bold; }
            .lbl { width: 18%; }
            .lbl-fpk { width: 22%; }
            .daftar th { font-weight: bold; text-align: center; background-color: #f8f9fa; }
            .daftar td { height: 17px; font-size: 8.5px; }
            .daftar .no { width: 4%; text-align: center; }
            .mono { font-family: "DejaVu Sans Mono", monospace; }
            .foto-wrap { text-align: center; padding: 4px; height: 115px; }
            .foto-wrap img { max-width: 100%; max-height: 105px; }
            .page-break { page-break-before: always; }
            .bg-light { background-color: #f8f9fa; }
        </style>
    </head>
    <body>
        <!-- HALAMAN 1: REKAP HASIL MUTASI PEMASANGAN -->
        <table>
            <tr class="judul">
                <td style="width:25%;text-align:left;">PT PLN (PERSERO)<br>UID BANTEN<br><?= $v($unit) ?></td>
                <td style="width:50%; font-size:11.5px;">FORMULIR<br>HASIL MUTASI PEMASANGAN (SPK)</td>
                <td style="width:25%; font-weight:normal;">NOMOR DOKUMEN<br>FM-2026-Z</td>
            </tr>
        </table>
        <table>
            <tr><td class="lbl">Nomor Order</td><td>: <?= $v($order['NoFormOrder']) ?></td></tr>
            <tr><td class="lbl">Unit</td><td>: <?= $v($unit) ?></td></tr>
            <tr><td class="lbl">Nama Petugas</td><td>: <?= $v($order['KdPetugas'] ?? '-') ?></td></tr>
            <tr><td class="lbl">Tanggal</td><td>: <?= $v($tgl) ?></td></tr>
        </table>

        <table class="daftar">
            <thead>
                <tr>
                    <th class="no">No</th>
                    <th style="width:27%;">No Perintah Kerja</th>
                    <th style="width:15%;">IdPel</th>
                    <th style="width:19%;">No Ref IMEI</th>
                    <th style="width:24%;">SIM Id &ndash; Nomor Kontak</th>
                    <th style="width:11%;">Tgl Pasang</th>
                </tr>
            </thead>
            <tbody>
            <?php for ($i = 0; $i < $total_baris; $i++): ?>
                <?php $r = $rows[$i] ?? null; ?>
                <tr>
                    <td class="no"><?= $i + 1 ?></td>
                    <?php if ($r): ?>
                        <?php
                        $sim = trim((string) ($r['SimId'] ?? ''));
                        $knt = trim((string) ($r['NomorBarang'] ?? ''));
                        $sim_kontak = ($sim === '' && $knt === '') ? '' : ($sim !== '' ? $sim : '-') . ' - ' . ($knt !== '' ? $knt : '-');
                        ?>
                        <td class="mono" style="text-align:center;"><?= $v($r['NoFpk']) ?></td>
                        <td style="text-align:center;"><?= $v($r['IdPel']) ?></td>
                        <td class="mono" style="text-align:center;"><?= $v($r['NoRef'] ?? '') ?></td>
                        <td class="mono" style="text-align:center;"><?= $v($sim_kontak) ?></td>
                        <td style="text-align:center;"><?= !empty($r['TglFba']) ? date('d-m-Y', strtotime($r['TglFba'])) : '' ?></td>
                    <?php else: ?>
                        <td></td><td></td><td></td><td></td><td></td>
                    <?php endif; ?>
                </tr>
            <?php endfor; ?>
            </tbody>
        </table>

        <table style="text-align:center;">
            <tr>
                <td style="width:33%; vertical-align:top; height:80px; padding-top:8px;">
                    Memeriksa,<br>Team Leader Pengendalian Piutang<br><br><br><br>(____________________)
                </td>
                <td style="width:34%; vertical-align:top; height:80px; padding-top:8px;">
                    Memeriksa,<br>Team Leader Pengendalian Piutang<br><br><br><br>(____________________)
                </td>
                <td style="width:33%; vertical-align:top; height:80px; padding-top:8px;">
                    Menerima,<br>Petugas<br><br><br><br>( <?= $v($order['KdPetugas'] ?? '____________________') ?> )
                </td>
            </tr>
        </table>

        <!-- HALAMAN SELANJUTNYA: DETAIL BERITA ACARA + FOTO -->
        <?php foreach ($rows as $d): ?>
            <?php
            $cb_pasang   = ($d['JenisPk'] === 'PASANG') ? '&#9745;' : '&#9744;';
            $cb_bongkar  = ($d['JenisPk'] === 'BONGKAR') ? '&#9745;' : '&#9744;';
            $cb_pelihara = ($d['JenisPk'] === 'PEMELIHARAAN') ? '&#9745;' : '&#9744;';

            $posisi        = trim((string) ($d['PosisiPasang'] ?? ''));
            $lampu         = trim((string) ($d['LampuIndikator'] ?? ''));
            $ada_foto_brg  = !empty($d['FotoBarang']);
            $ada_foto_psg  = !empty($d['FotoTerpasang']);
            $tgl_fpk_fmt   = !empty($d['TglFpk']) ? date('d-m-Y', strtotime($d['TglFpk'])) : '-';
            $tgl_pasang_ba = !empty($d['TglFba']) ? date('d-m-Y', strtotime($d['TglFba'])) : '-';
            $long_pasang   = trim((string) ($d['LongPasang'] ?? '')) !== '' ? $d['LongPasang'] : ($d['LongDil'] ?? '-');
            $lat_pasang    = trim((string) ($d['LatPasang'] ?? '')) !== '' ? $d['LatPasang'] : ($d['LatDil'] ?? '-');
            ?>
            <div class="page-break"></div>
            <table>
                <tr class="judul">
                    <td style="width:25%; text-align:left;">PT PLN (PERSERO)<br>UID BANTEN<br><?= $v($unit) ?></td>
                    <td style="width:50%; font-size:11.5px;">BERITA ACARA<br>PERINTAH KERJA PEMASANGAN</td>
                    <td style="width:25%; font-weight:normal;">NOMOR BA<br><?= $v($d['NoFba'] ?: 'FM-2026-Z') ?></td>
                </tr>
            </table>
            <table>
                <tr><td class="lbl-fpk">Unit</td><td colspan="2">: <?= $v($unit) ?></td></tr>
                <tr><td class="lbl-fpk">Tanggal</td><td colspan="2">: <?= $tgl_fpk_fmt ?></td></tr>
                <tr><td class="lbl-fpk">Jenis PK</td><td colspan="2">: <?= $cb_pasang ?> PASANG &nbsp;&nbsp;&nbsp;&nbsp; <?= $cb_bongkar ?> BONGKAR &nbsp;&nbsp;&nbsp;&nbsp; <?= $cb_pelihara ?> PEMELIHARAAN</td></tr>
                <tr><td class="lbl-fpk">Nomor Form FPK</td><td colspan="2">: <?= $v($d['NoFpk']) ?></td></tr>
                <tr><td class="lbl-fpk">Id Pelanggan</td><td colspan="2">: <?= $v($d['IdPel']) ?></td></tr>
                <tr><td class="lbl-fpk">Nama</td><td colspan="2">: <?= $v($d['Nama']) ?></td></tr>
                <tr><td class="lbl-fpk">Tikor DIL</td><td colspan="2">: Long: <?= $v($d['LongDil'] ?: '-') ?> &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp; Lat: <?= $v($d['LatDil'] ?: '-') ?></td></tr>
                
                <tr class="judul bg-light"><td class="lbl-fpk"></td><td style="width:39%;">BONGKAR</td><td style="width:39%;">PASANG</td></tr>
                
                <tr><td class="judul" style="text-align:center;" colspan="3">MODEM</td></tr>
                <tr><td class="lbl-fpk">IMEI</td><td>: </td><td>: <?= $v($d['ImeiModem']) ?></td></tr>
                <tr><td class="lbl-fpk">Nomor SIM</td><td>: </td><td>: <?= $v($d['SimId']) ?></td></tr>
                <tr><td class="lbl-fpk">Nomor Kontak</td><td>: </td><td>: <?= $v($d['NomorBarang']) ?></td></tr>
                
                <tr><td class="judul" style="text-align:center;" colspan="3">S41</td></tr>
                <tr><td class="lbl-fpk">NoRef IMEI</td><td>: </td><td>: <?= $v($d['NoRef']) ?></td></tr>
                <tr><td class="lbl-fpk">Nomor SIM</td><td>: </td><td>: <?= $v($d['SimId']) ?></td></tr>
                <tr><td class="lbl-fpk">Nomor Kontak</td><td>: </td><td>: <?= $v($d['NomorBarang']) ?></td></tr>
                <tr><td class="lbl-fpk">Tanggal Pasang</td><td>: .......................</td><td>: <strong><?= $tgl_pasang_ba ?></strong></td></tr>
                <tr><td class="lbl-fpk">Tikor</td>
                    <td>: Long: ....................... Lat: .......................</td>
                    <td>: Long: <strong><?= $v($long_pasang) ?></strong> &nbsp; Lat: <strong><?= $v($lat_pasang) ?></strong></td>
                </tr>
                <tr><td class="lbl-fpk">Posisi</td>
                    <td>&#9744; Pangkal &nbsp; &#9744; Tengah &nbsp; &#9744; Ujung</td>
                    <td><?= $cb(strcasecmp($posisi, 'Pangkal') === 0) ?> Pangkal &nbsp; <?= $cb(strcasecmp($posisi, 'Tengah') === 0) ?> Tengah &nbsp; <?= $cb(strcasecmp($posisi, 'Ujung') === 0) ?> Ujung</td>
                </tr>
                <tr><td class="lbl-fpk">Lampu indikator</td>
                    <td>&#9744; Menyala &nbsp;&nbsp;&nbsp;&nbsp; &#9744; Tidak Menyala</td>
                    <td><?= $cb($lampu === 'MENYALA') ?> Menyala &nbsp;&nbsp;&nbsp;&nbsp; <?= $cb($lampu === 'TIDAK') ?> Tidak Menyala</td>
                </tr>
                <tr><td class="lbl-fpk">Foto Barang</td>
                    <td>&#9744; Ada Dilampirkan &nbsp; &#9744; Tidak Dilampirkan</td>
                    <td><?= $cb($ada_foto_brg) ?> Ada Dilampirkan &nbsp; <?= $cb(!$ada_foto_brg) ?> Tidak Dilampirkan</td>
                </tr>
                <tr><td class="lbl-fpk">Foto Terpasang</td>
                    <td>&#9744; Ada Dilampirkan &nbsp; &#9744; Tidak Dilampirkan</td>
                    <td><?= $cb($ada_foto_psg) ?> Ada Dilampirkan &nbsp; <?= $cb(!$ada_foto_psg) ?> Tidak Dilampirkan</td>
                </tr>
            </table>

            <table>
                <tr class="judul bg-light">
                    <td style="width:50%;">FOTO BARANG / PERANGKAT S41</td>
                    <td style="width:50%;">FOTO TERPASANG DI LAPANGAN</td>
                </tr>
                <tr>
                    <td class="foto-wrap">
                        <?php if ($ada_foto_brg): ?>
                            <img src="data:image/jpeg;base64,<?= base64_encode($d['FotoBarang']) ?>" alt="Foto Barang">
                        <?php else: ?>
                            <span style="color:#777; font-style:italic;">(Tidak ada foto barang)</span>
                        <?php endif; ?>
                    </td>
                    <td class="foto-wrap">
                        <?php if ($ada_foto_psg): ?>
                            <img src="data:image/jpeg;base64,<?= base64_encode($d['FotoTerpasang']) ?>" alt="Foto Terpasang">
                        <?php else: ?>
                            <span style="color:#777; font-style:italic;">(Tidak ada foto terpasang)</span>
                        <?php endif; ?>
                    </td>
                </tr>
            </table>

            <table style="text-align:center;">
                <tr>
                    <td style="width:33%; vertical-align:top; height:75px; padding-top:6px;">
                        Memasang,<br>Petugas<br><br><br>( <?= $v($d['PetugasBa'] ?: '____________________') ?> )
                    </td>
                    <td style="width:34%; vertical-align:top; height:75px; padding-top:6px;">
                        Memeriksa,<br>Staf Pengendalian Piutang<br><br><br>(____________________)
                    </td>
                    <td style="width:33%; vertical-align:top; height:75px; padding-top:6px;">
                        Menyetujui,<br>Team Leader Pengendalian Piutang<br><br><br>(____________________)
                    </td>
                </tr>
            </table>
            <table>
                <tr>
                    <td style="height:40px; vertical-align:top; font-weight:bold;">Catatan Pemasangan:<br></td>
                </tr>
            </table>
        <?php endforeach; ?>
    </body>
    </html>
    <?php
    return ob_get_clean();
}