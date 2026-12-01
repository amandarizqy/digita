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
        </div>
    </div>
</div>

</body>
</html>