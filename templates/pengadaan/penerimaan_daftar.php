<div class="card shadow-sm border-0 mb-4">
    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
        <h6 class="m-0 fw-bold text-primary"><i class="bi bi-box-arrow-in-down me-2"></i>Daftar Pengiriman Masuk (Penerimaan Barang)</h6>
        
        <div class="d-flex align-items-center gap-2">
            <span class="small text-muted fw-medium">Tampilkan:</span>
            <select class="form-select form-select-sm" style="width: 75px;" onchange="changeLimitTerima(this.value)">
                <option value="5" <?= (($paging['limit'] ?? 10) == 5) ? 'selected' : '' ?>>5</option>
                <option value="10" <?= (($paging['limit'] ?? 10) == 10) ? 'selected' : '' ?>>10</option>
                <option value="20" <?= (($paging['limit'] ?? 10) == 20) ? 'selected' : '' ?>>20</option>
                <option value="30" <?= (($paging['limit'] ?? 10) == 30) ? 'selected' : '' ?>>30</option>
            </select>
            <span class="small text-muted">data</span>
        </div>
    </div>

    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th class="ps-4">NO FORMULIR KIRIM</th>
                        <th>TANGGAL KIRIM</th>
                        <th>UNIT ASAL</th>
                        <th>UNIT TUJUAN</th>
                        <th>PENGIRIM</th>
                        <th>JML BARANG</th>
                        <th>STATUS</th>
                        <th class="text-end pe-4">AKSI</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($list_inbound)): ?>
                        <?php foreach ($list_inbound as $row): ?>
                            <tr>
                                <td class="ps-4 fw-bold text-primary"><?= htmlspecialchars($row['NoFormulir']) ?></td>
                                <td><?= htmlspecialchars($row['TglFormulir']) ?></td>
                                <td><?= htmlspecialchars($row['NamaUnitAsal'] ?? '-') ?></td>
                                <td><?= htmlspecialchars($row['NamaUnitTujuan'] ?? '-') ?></td>
                                <td><?= htmlspecialchars($row['NamaAkun'] ?? '-') ?></td>
                                <td><?= (int)$row['TotalItem'] ?> Unit</td>
                                <td>
                                    <?php if (($row['StatusPengiriman'] ?? '') === 'DITERIMA'): ?>
                                        <span class="badge bg-success">DITERIMA (<?= htmlspecialchars($row['TglTerima'] ?? '-') ?>)</span>
                                    <?php else: ?>
                                        <span class="badge bg-warning text-dark">DIKIRIM</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end pe-4">
                                    <a href="index.php?page=pengadaan&menu=penerimaan&view=detail&no_form=<?= urlencode($row['NoFormulir']) ?>" class="btn btn-sm btn-outline-primary">
                                        <i class="bi bi-eye"></i> Detail
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="8" class="text-center py-5 text-muted">Belum ada pengiriman masuk untuk unit Anda.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card-footer bg-white py-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div class="small text-muted">
            Menampilkan halaman <strong><?= $paging['current_page'] ?? 1 ?></strong> dari <strong><?= $paging['total_pages'] ?? 1 ?></strong> 
            (Total: <strong><?= $paging['total_data'] ?? 0 ?></strong> data)
        </div>
        <?php if (($paging['total_pages'] ?? 1) > 1): ?>
            <nav>
                <ul class="pagination pagination-sm mb-0">
                    <?php 
                    $curr = $paging['current_page'];
                    $tot  = $paging['total_pages'];
                    $q_str = "&page=pengadaan&menu=penerimaan&view=daftar&limit=" . $paging['limit'];
                    ?>
                    <li class="page-item <?= ($curr <= 1) ? 'disabled' : '' ?>">
                        <a class="page-link" href="index.php?p=<?= $curr - 1 ?><?= $q_str ?>">Sebelumnya</a>
                    </li>
                    <?php for ($i = max(1, $curr - 2); $i <= min($tot, $curr + 2); $i++): ?>
                        <li class="page-item <?= ($i == $curr) ? 'active' : '' ?>">
                            <a class="page-link" href="index.php?p=<?= $i ?><?= $q_str ?>"><?= $i ?></a>
                        </li>
                    <?php endfor; ?>
                    <li class="page-item <?= ($curr >= $tot) ? 'disabled' : '' ?>">
                        <a class="page-link" href="index.php?p=<?= $curr + 1 ?><?= $q_str ?>">Selanjutnya</a>
                    </li>
                </ul>
            </nav>
        <?php endif; ?>
    </div>
</div>

<script>
function changeLimitTerima(val) {
    const urlParams = new URLSearchParams(window.location.search);
    urlParams.set('limit', val);
    urlParams.set('p', 1);
    window.location.search = urlParams.toString();
}
</script>