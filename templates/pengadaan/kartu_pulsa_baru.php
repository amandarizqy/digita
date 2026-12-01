<?php
if (!function_exists('formatTampilNomor')) {
    function formatTampilNomor(?string $nomor): string {
        $bersih = preg_replace('/[^0-9+]/', '', trim((string)$nomor));
        if ($bersih === '') return '-';
        $angka = ltrim($bersih, '+');
        if (strpos($angka, '62') === 0) return '+' . $angka;
        if (strpos($angka, '0') === 0) return '+62' . substr($angka, 1);
        return '+62' . $angka;
    }
}
?>
<div class="d-flex justify-content-between align-items-center mb-4">
    <h5 class="fw-bold text-dark mb-0"><i class="bi bi-wallet2 me-2 text-primary"></i>Pengisian Pulsa Kartu</h5>
    <a href="index.php?page=pengadaan&menu=kartu&sub=pulsa&view=daftar" class="btn btn-secondary btn-sm">
        <i class="bi bi-arrow-left me-1"></i>Kembali
    </a>
</div>

<div class="card shadow-sm border-0 mb-4">
    <div class="card-header bg-white">
        <ul class="nav nav-tabs card-header-tabs" role="tablist">
            <li class="nav-item">
                <button class="nav-link active fw-bold" data-bs-toggle="tab" data-bs-target="#tab-pulsa-manual" type="button">
                    <i class="bi bi-keyboard me-1"></i>Input Manual
                </button>
            </li>
            <li class="nav-item">
                <button class="nav-link fw-bold text-success" data-bs-toggle="tab" data-bs-target="#tab-pulsa-csv" type="button">
                    <i class="bi bi-file-earmark-spreadsheet me-1"></i>Upload CSV Massal
                </button>
            </li>
        </ul>
    </div>
    <div class="card-body">
        <div class="tab-content">
            <!-- INPUT MANUAL -->
            <div class="tab-pane fade show active" id="tab-pulsa-manual">
                <form action="modules/pengadaan/proses_kartu.php?action=pulsa" method="POST">
                    <input type="hidden" name="metode" value="manual">
                    <div class="row g-3">
                        <div class="col-md-5">
                            <label class="form-label fw-bold">Pilih SIM ID / Nomor Kartu <span class="text-danger">*</span></label>
                            <select class="form-select select2-kartu" name="sim_id" required>
                                <option value="">-- Cari SIM ID atau Nomor Kartu --</option>
                                <?php foreach (($data['all_kartu'] ?? []) as $k): ?>
                                    <option value="<?= htmlspecialchars($k['SimId']) ?>">
                                        <?= htmlspecialchars($k['SimId']) ?> (<?= htmlspecialchars(formatTampilNomor($k['NomorAkun'] ?? '')) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Nominal Pulsa (Rp) <span class="text-danger">*</span></label>
                            <input type="number" class="form-control" name="nominal" placeholder="Contoh: 50000" min="1000" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold">Tanggal Pengisian <span class="text-danger">*</span></label>
                            <input type="date" class="form-control" name="tgl_isi" value="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="col-12 mt-4">
                            <button type="submit" class="btn btn-primary px-4 fw-bold">
                                <i class="bi bi-check-circle me-1"></i>Simpan Transaksi Pulsa
                            </button>
                        </div>
                    </div>
                </form>
            </div>

            <!-- UPLOAD CSV -->
            <div class="tab-pane fade" id="tab-pulsa-csv">
                <form action="modules/pengadaan/proses_kartu.php?action=pulsa" method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="metode" value="excel">
                    <div class="row align-items-end g-3">
                        <div class="col-md-9">
                            <label class="form-label fw-bold">Pilih File CSV Isi Pulsa (Pemisah ';')</label>
                            <input type="file" class="form-control" name="file_excel" accept=".csv" required>
                            <small class="form-text text-muted">Format header: <i>SimId;Nominal;TglIsi</i> (Contoh: 621007864233620700;50000;2026-11-25)</small>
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

<script>
document.addEventListener("DOMContentLoaded", function() {
    if (typeof jQuery !== 'undefined' && $.fn.select2) {
        $('.select2-kartu').select2({
            theme: 'bootstrap-5',
            placeholder: "-- Cari SIM ID atau Nomor Kartu --",
            allowClear: true,
            width: '100%'
        });
    }
});
</script>