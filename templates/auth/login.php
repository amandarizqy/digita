<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - D'MASIP</title>
    <link rel="icon" type="image/png" href="../../assets/img/LogoD.png">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Memanggil file CSS eksternal dari folder assets -->
    <link rel="stylesheet" href="../../assets/css/style.css">
    <style>
        html, body {
            height: 100%;
            margin: 0;
            overflow-x: hidden;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }

        .login-wrapper {
            display: flex;
            min-height: 100vh;
            width: 100%;
        }

        /* Bagian Kiri: 65% Banner */
        .login-banner-section {
            flex: 0 0 65%;
            max-width: 65%;
            background: linear-gradient(135deg, #ffffff 0%, #f4f9ff 65%, #e6f2ff 100%);
            display: flex;
            flex-direction: column;
            justify-content: center;
            align-items: center;
            padding: 2.5rem;
            position: relative;
        }

        .banner-image-container {
            width: 100%;
            max-width: 820px;
            display: flex;
            justify-content: center;
            align-items: center;
            animation: fadeInScale 0.6s ease-out;
        }

        .banner-image-container img {
            width: 100%;
            height: auto;
            max-height: 80vh;
            object-fit: contain;
            filter: drop-shadow(0 12px 24px rgba(13, 71, 161, 0.08));
        }

        .banner-footer-note {
            position: absolute;
            bottom: 1.25rem;
            font-size: 0.85rem;
            color: #475569;
            text-align: center;
        }

        /* Bagian Kanan: 35% Form Login (Tema Gelap) */
        .login-form-section {
            flex: 0 0 35%;
            max-width: 35%;
            background: linear-gradient(160deg, #0b192c 0%, #0f243e 55%, #091524 100%);
            color: #f8fafc;
            display: flex;
            flex-direction: column;
            justify-content: center;
            padding: 2.5rem 2.25rem;
            box-shadow: -10px 0 30px rgba(0, 0, 0, 0.25);
            border-left: 1px solid rgba(255, 255, 255, 0.08);
            z-index: 2;
            overflow-y: auto;
        }

        .login-form-box {
            width: 100%;
            max-width: 380px;
            margin: 0 auto;
        }

        .logo-badge {
            width: 136px;
            height: 136px;
            object-fit: contain;
            border-radius: 50%;
            background-color: #ffffff;
            padding: 5px;
            box-shadow: 0 10px 24px rgba(0, 0, 0, 0.4);
        }

        .login-subtitle {
            color: #93c5fd;
            font-size: 0.85rem;
            letter-spacing: 0.2px;
        }

        .login-form-section .form-label {
            color: #e2e8f0;
        }

        .login-form-section .form-control {
            background-color: rgba(255, 255, 255, 0.07);
            border: 1px solid rgba(148, 163, 184, 0.3);
            color: #ffffff;
            padding: 0.7rem 0.95rem;
            border-radius: 8px;
            font-size: 0.95rem;
        }

        .login-form-section .form-control::placeholder {
            color: #94a3b8;
        }

        .login-form-section .form-control:focus {
            background-color: rgba(255, 255, 255, 0.11);
            border-color: #38bdf8;
            color: #ffffff;
            box-shadow: 0 0 0 0.2rem rgba(56, 189, 248, 0.2);
        }

        .btn-pln {
            border-radius: 8px;
            font-weight: 600;
            letter-spacing: 0.3px;
            transition: all 0.2s ease;
        }

        .btn-pln:hover {
            transform: translateY(-1px);
            box-shadow: 0 6px 16px rgba(0, 0, 0, 0.3);
        }


        .login-form-section .form-select {
            background-color: rgba(255, 255, 255, 0.07);
            border: 1px solid rgba(148, 163, 184, 0.3);
            color: #ffffff;
            padding: 0.6rem 0.95rem;
            border-radius: 8px;
            font-size: 0.9rem;
        }
        .login-form-section .form-select:focus {
            border-color: #38bdf8;
            box-shadow: 0 0 0 0.2rem rgba(56, 189, 248, 0.2);
        }
        .login-form-section .form-select option { color: #0f172a; }
        .login-form-section .form-select:disabled { opacity: 0.5; }
        .signup-divider {
            display: flex; align-items: center; gap: .75rem;
            color: #94a3b8; font-size: .8rem; margin: 1.5rem 0 1rem;
        }
        .signup-divider::before, .signup-divider::after {
            content: ""; flex: 1; height: 1px; background: rgba(148,163,184,.25);
        }
        .signup-toggle { color: #7dd3fc; text-decoration: none; font-weight: 600; cursor: pointer; background: none; border: 0; padding: 0; }
        .signup-toggle:hover { text-decoration: underline; color: #bae6fd; }
        .signup-modal {
            display: none; position: fixed; inset: 0; z-index: 1050;
            background: rgba(2, 8, 20, 0.7); backdrop-filter: blur(3px);
            align-items: center; justify-content: center; padding: 1rem;
        }
        .signup-modal.open { display: flex; }
        .signup-card {
            width: 100%; max-width: 460px; max-height: 92vh; overflow-y: auto;
            background: linear-gradient(160deg, #0f243e 0%, #0b192c 100%);
            border: 1px solid rgba(148, 163, 184, 0.25); border-radius: 14px;
            padding: 1.5rem 1.5rem 1.25rem; color: #f8fafc;
            box-shadow: 0 24px 60px rgba(0, 0, 0, 0.55);
            animation: popIn 0.22s ease-out;
        }
        .signup-card h5 { font-weight: 700; margin: 0; font-size: 1.1rem; }
        .signup-close {
            background: none; border: 0; color: #94a3b8; font-size: 1.75rem; line-height: 1; cursor: pointer; padding: 0 .25rem;
        }
        .signup-close:hover { color: #ffffff; }
        body.modal-open-daftar { overflow: hidden; }
        @keyframes popIn {
            from { opacity: 0; transform: translateY(12px) scale(0.97); }
            to   { opacity: 1; transform: translateY(0) scale(1); }
        }

        @keyframes fadeInScale {
            from {
                opacity: 0;
                transform: scale(0.97);
            }
            to {
                opacity: 1;
                transform: scale(1);
            }
        }

        /* Responsif untuk layar Tablet & Mobile */
        @media (max-width: 991.98px) {
            .login-wrapper {
                flex-direction: column;
            }
            .login-banner-section {
                flex: none;
                max-width: 100%;
                padding: 2rem 1.5rem 1.5rem;
            }
            .banner-image-container img {
                max-height: 230px;
            }
            .banner-footer-note {
                display: none;
            }
            .login-form-section {
                flex: 1;
                max-width: 100%;
                padding: 2.25rem 1.5rem;
                box-shadow: none;
                border-left: none;
                border-top: 1px solid rgba(255, 255, 255, 0.1);
            }
            .logo-badge {
                width: 112px;
                height: 112px;
            }
        }
    </style>
</head>
<body>

<div class="login-wrapper">
    <!-- KIRI: 65% Area Banner -->
    <div class="login-banner-section">
        <div class="banner-image-container">
            <img src="../../assets/img/Banner.png" alt="Banner D'MASIP - Digitalisasi Manajemen Shuntrip Pemutusan">
        </div>
        <div class="banner-footer-note">
            &copy; <?= date('Y'); ?> PT PLN (Persero) &mdash; D'MASIP (Digitalisasi Manajemen Shuntrip Pemutusan)
        </div>
    </div>

    <!-- KANAN: 35% Area Form Login Gelap -->
    <div class="login-form-section">
        <div class="login-form-box">
            <div class="text-center mb-4">
                <img src="../../assets/img/LogoD.png" alt="Logo D'MASIP" class="logo-badge mb-3">
                <div class="fw-semibold text-white fs-6 mb-1">Digitalisasi Manajemen Shuntrip Pemutusan</div>
                <span class="login-subtitle d-block">Monitoring &amp; Manajemen Perangkat SDU, S41, AMI &amp; AMR</span>
            </div>

            <?php if (!empty($daftar_sukses)): ?>
                <div class="alert alert-success py-2 small text-center" role="alert">
                    <?= htmlspecialchars($daftar_sukses, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>

            <!-- Menampilkan pesan error dari file logic login.php -->
            <?php if (!empty($error_message)): ?>
                <div class="alert alert-danger py-2 small text-center" role="alert">
                    <?= $error_message; ?>
                </div>
            <?php endif; ?>

            <!-- Form diarahkan ke file logic PHP itu sendiri -->
            <form action="../../modules/auth/login.php" method="POST">
                <div class="mb-3">
                    <label class="form-label fw-semibold small">Username / NIP</label>
                    <input type="text" name="username" class="form-control" placeholder="Masukkan username atau NIP" required autofocus>
                </div>
                <div class="mb-4">
                    <label class="form-label fw-semibold small">Password</label>
                    <input type="password" name="password" class="form-control" placeholder="******" required>
                </div>
                <button type="submit" class="btn btn-pln w-100 py-2">Masuk ke Sistem</button>
            </form>

            <!-- ================= SIGN UP ================= -->
            <?php $buka_daftar = !empty($daftar_error); ?>
            <div class="signup-divider"><span>Belum punya akun?</span></div>
            <div class="text-center mb-3">
                <button type="button" class="signup-toggle" id="toggleDaftar" aria-expanded="<?= $buka_daftar ? 'true' : 'false'; ?>" aria-controls="formDaftar">
                    Daftar akun baru
                </button>
            </div>

            <div id="formDaftar" class="signup-modal <?= $buka_daftar ? 'open' : ''; ?>" role="dialog" aria-modal="true" aria-labelledby="judulDaftar">
            <div class="signup-card">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h5 id="judulDaftar">Daftar Akun Baru</h5>
                    <button type="button" class="signup-close" id="tutupDaftar" aria-label="Tutup">&times;</button>
                </div>
                <?php if (!empty($daftar_error)): ?>
                    <div class="alert alert-danger py-2 small text-center" role="alert">
                        <?= htmlspecialchars($daftar_error, ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                <?php endif; ?>

                <form action="../../modules/auth/register.php" method="POST" autocomplete="off">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf_daftar, ENT_QUOTES, 'UTF-8'); ?>">

                    <div class="mb-3">
                        <label class="form-label fw-semibold small">Username / NIP</label>
                        <input type="text" name="NamaAkun" class="form-control" maxlength="20" pattern="[A-Za-z0-9._\-]{3,20}" placeholder="3–20 karakter" value="<?= htmlspecialchars($daftar_old['NamaAkun'] ?? '', ENT_QUOTES, 'UTF-8') ?>" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold small">Nama Lengkap</label>
                        <input type="text" name="NamaPengguna" class="form-control" maxlength="50" value="<?= htmlspecialchars($daftar_old['NamaPengguna'] ?? '', ENT_QUOTES, 'UTF-8') ?>" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold small">Alamat Email</label>
                        <input type="email" name="AlamatEmail" class="form-control" maxlength="70" value="<?= htmlspecialchars($daftar_old['AlamatEmail'] ?? '', ENT_QUOTES, 'UTF-8') ?>" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold small">Nomor Kontak</label>
                        <input type="tel" name="NomorKontak" class="form-control" maxlength="20" inputmode="tel" pattern="\+?[0-9]{8,18}" placeholder="08xxxxxxxxxx" value="<?= htmlspecialchars($daftar_old['NomorKontak'] ?? '', ENT_QUOTES, 'UTF-8') ?>" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold small">Hak Akses</label>
                        <select name="KodeHak" id="selHak" class="form-select" required>
                            <option value="" data-level="">-- Pilih Hak Akses --</option>
                            <?php foreach ($daftar_hak as $r): ?>
                                <option value="<?= htmlspecialchars($r['kode'], ENT_QUOTES, 'UTF-8'); ?>" data-level="<?= htmlspecialchars($r['tingkat'], ENT_QUOTES, 'UTF-8'); ?>" <?= (($daftar_old['KodeHak'] ?? '') === $r['kode']) ? 'selected' : ''; ?>>
                                    <?= htmlspecialchars($r['label'], ENT_QUOTES, 'UTF-8'); ?> (<?= htmlspecialchars($r['kode'], ENT_QUOTES, 'UTF-8'); ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold small">Unit UPI</label>
                        <select name="UnitUpi" id="selUpi" class="form-select" required>
                            <option value="">-- Pilih UPI --</option>
                            <?php foreach ($daftar_upi as $r): ?>
                                <option value="<?= htmlspecialchars($r['UnitUpi'], ENT_QUOTES, 'UTF-8'); ?>" <?= (($daftar_old['UnitUpi'] ?? '') === $r['UnitUpi']) ? 'selected' : ''; ?>>
                                    <?= htmlspecialchars($r['SingkatanNama'], ENT_QUOTES, 'UTF-8'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3" id="wrapAp">
                        <label class="form-label fw-semibold small">Unit AP <span class="text-secondary fw-normal" id="optAp">(opsional)</span></label>
                        <select name="UnitAp" id="selAp" class="form-select" disabled>
                            <option value="">-- Pilih AP --</option>
                        </select>
                    </div>
                    <div class="mb-3" id="wrapUp">
                        <label class="form-label fw-semibold small">Unit UP <span class="text-secondary fw-normal" id="optUp">(opsional)</span></label>
                        <select name="UnitUp" id="selUp" class="form-select" disabled>
                            <option value="">-- Pilih UP --</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold small">Password</label>
                        <input type="password" name="KataKunci" class="form-control" minlength="8" placeholder="Minimal 8 karakter" autocomplete="new-password" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold small">Konfirmasi Password</label>
                        <input type="password" name="KonfirmasiKataKunci" class="form-control" minlength="8" autocomplete="new-password" required>
                    </div>

                    <div class="small text-info-emphasis mb-3" style="color:#93c5fd;">
                        Setelah mendaftar, akun Anda harus disetujui administrator sebelum dapat digunakan.
                    </div>
                    <button type="submit" class="btn btn-pln btn-outline-info w-100 py-2">Daftar</button>
                </form>
            </div>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    // Popup form daftar
    var box = document.getElementById('formDaftar');
    var tgl = document.getElementById('toggleDaftar');
    var tutup = document.getElementById('tutupDaftar');
    function bukaDaftar() {
        box.classList.add('open');
        document.body.classList.add('modal-open-daftar');
        tgl.setAttribute('aria-expanded', 'true');
        var f = box.querySelector('input[name="NamaAkun"]'); if (f) f.focus();
    }
    function tutupDaftar() {
        box.classList.remove('open');
        document.body.classList.remove('modal-open-daftar');
        tgl.setAttribute('aria-expanded', 'false');
        tgl.focus();
    }
    tgl.addEventListener('click', bukaDaftar);
    tutup.addEventListener('click', tutupDaftar);
    box.addEventListener('mousedown', function (e) { if (e.target === box) tutupDaftar(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && box.classList.contains('open')) tutupDaftar(); });
    if (box.classList.contains('open')) document.body.classList.add('modal-open-daftar');

    // Dropdown berjenjang UPI -> AP -> UP
    var AP = <?= json_encode(array_map(fn($r) => ['v' => $r['UnitAp'], 'p' => $r['UnitUpi'], 't' => $r['SingkatanNama']], $daftar_ap), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
    var UP = <?= json_encode(array_map(fn($r) => ['v' => $r['UnitUp'], 'p' => $r['UnitAp'], 't' => $r['SingkatanNama']], $daftar_up), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
    var OLD = <?= json_encode(['ap' => $daftar_old['UnitAp'] ?? '', 'up' => $daftar_old['UnitUp'] ?? ''], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;

    var selUpi = document.getElementById('selUpi');
    var selAp  = document.getElementById('selAp');
    var selUp  = document.getElementById('selUp');

    function isi(sel, data, parent, label, pilih) {
        sel.innerHTML = '';
        var o = document.createElement('option');
        o.value = ''; o.textContent = label;
        sel.appendChild(o);
        data.filter(function (d) { return parent && d.p === parent; }).forEach(function (d) {
            var op = document.createElement('option');
            op.value = d.v; op.textContent = d.t;
            if (pilih && pilih === d.v) op.selected = true;
            sel.appendChild(op);
        });
        sel.disabled = sel.options.length <= 1;
    }
    function updAp(pilih) { isi(selAp, AP, selUpi.value, '-- Pilih AP --', pilih); updUp(pilih ? OLD.up : ''); }
    function updUp(pilih) { isi(selUp, UP, selAp.value, '-- Pilih UP --', pilih); }

    // Hak akses menentukan unit yang tampil/wajib: UI=UPI saja, AP=+AP, UP=+AP+UP, VD=AP/UP opsional
    var selHak = document.getElementById('selHak');
    var wrapAp = document.getElementById('wrapAp'), wrapUp = document.getElementById('wrapUp');
    var optAp = document.getElementById('optAp'), optUp = document.getElementById('optUp');
    function aturHak() {
        var lv = selHak.options[selHak.selectedIndex].getAttribute('data-level') || '';
        var showAp = lv !== 'UI';
        var showUp = lv === 'UP' || lv === 'VD' || lv === '';
        wrapAp.style.display = showAp ? '' : 'none';
        wrapUp.style.display = showUp ? '' : 'none';
        if (!showAp) { selAp.value = ''; updUp(''); }
        if (!showUp) { selUp.value = ''; }
        var wajibAp = lv === 'AP' || lv === 'UP', wajibUp = lv === 'UP';
        selAp.required = wajibAp; selUp.required = wajibUp;
        optAp.textContent = wajibAp ? '' : '(opsional)';
        optUp.textContent = wajibUp ? '' : '(opsional)';
    }
    selHak.addEventListener('change', aturHak);

    selUpi.addEventListener('change', function () { updAp(''); });
    selAp.addEventListener('change', function () { updUp(''); });
    updAp(OLD.ap);
    aturHak();
})();
</script>

</body>
</html>