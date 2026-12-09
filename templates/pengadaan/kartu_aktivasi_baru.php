<div class="d-flex justify-content-between align-items-center mb-4">
    <h5 class="fw-bold text-dark mb-0"><i class="bi bi-sim me-2 text-primary"></i>Aktivasi Kartu Perdana Baru</h5>
    <a href="index.php?page=pengadaan&menu=kartu&sub=aktivasi&view=daftar" class="btn btn-secondary btn-sm">
        <i class="bi bi-arrow-left me-1"></i>Kembali
    </a>
</div>

<div class="card shadow-sm border-0 mb-4">
    <div class="card-header bg-white">
        <ul class="nav nav-tabs card-header-tabs" role="tablist">
            <li class="nav-item">
                <button class="nav-link active fw-bold" data-bs-toggle="tab" data-bs-target="#tab-manual" type="button">
                    <i class="bi bi-keyboard me-1"></i>Input Manual
                </button>
            </li>
            <li class="nav-item">
                <button class="nav-link fw-bold text-success" data-bs-toggle="tab" data-bs-target="#tab-csv" type="button">
                    <i class="bi bi-file-earmark-spreadsheet me-1"></i>Upload CSV Massal
                </button>
            </li>
        </ul>
    </div>
    <div class="card-body">
        <div class="tab-content">
            <!-- INPUT MANUAL -->
            <div class="tab-pane fade show active" id="tab-manual">
                <form action="modules/pengadaan/proses_kartu.php?action=aktivasi" method="POST">
                    <input type="hidden" name="metode" value="manual">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label fw-bold">SIM ID (ICCID) <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="sim_id" placeholder="Contoh: 621007864233620700" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Nomor Kartu / Kontak <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text fw-bold bg-light">+62</span>
                                <input type="text" class="form-control" name="nomor_akun" placeholder="81234567890 atau 081234567890" required>
                            </div>
                            <small class="text-muted">Otomatis tersimpan ke database dengan awalan <strong>+62</strong>.</small>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Provider <span class="text-danger">*</span></label>
                            <select class="form-select" name="kode_provider" required>
                                <option value="">-- Pilih Provider --</option>
                                <?php foreach (($data['providers'] ?? []) as $prov): ?>
                                    <option value="<?= htmlspecialchars($prov['KodeProvider']) ?>"><?= htmlspecialchars($prov['NamaProvider']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Produk Kartu <span class="text-danger">*</span></label>
                            <select class="form-select" name="kode_produk" required>
                                <option value="">-- Pilih Produk --</option>
                                <?php foreach (($data['products'] ?? []) as $prod): ?>
                                    <option value="<?= htmlspecialchars($prod['KodeProduk']) ?>"><?= htmlspecialchars($prod['NamaProduk']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Jenis Produk <span class="text-danger">*</span></label>
                            <select class="form-select" name="jenis_produk" required>
                                <option value="PRABAYAR">PRABAYAR</option>
                                <option value="PASKABAYAR">PASKABAYAR</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Tanggal Aktivasi <span class="text-danger">*</span></label>
                            <input type="date" class="form-control" name="tgl_aktifasi" value="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="col-12 mt-4">
                            <button type="submit" class="btn btn-primary px-4 fw-bold">
                                <i class="bi bi-check-circle me-1"></i>Simpan Aktivasi Kartu
                            </button>
                        </div>
                    </div>
                </form>
            </div>

            <!-- UPLOAD CSV -->
            <div class="tab-pane fade" id="tab-csv">
                <form action="modules/pengadaan/proses_kartu.php?action=aktivasi" method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="metode" value="excel">
                    <div class="row align-items-end g-3">
                        <div class="col-md-9">
                            <label class="form-label fw-bold">Pilih File CSV Aktivasi Kartu (Pemisah ';')</label>
                            <input type="file" class="form-control" name="file_excel" accept=".csv" required>
                            <small class="form-text text-muted">
                                Format header: <i>SimId;NomorAkun;KodeProvider;KodeProduk;JenisProduk;TglAktifasi</i> (Nomor otomatis diformat menjadi <strong>+628xxx</strong>)
                            </small>
                        </div>
                        <div class="col-md-3">
                            <button type="submit" class="btn btn-success w-100 fw-bold">
                                <i class="bi bi-cloud-upload me-1"></i>Upload CSV
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>