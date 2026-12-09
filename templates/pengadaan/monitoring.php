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
<div class="card shadow-sm border-0 mb-4">
    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
        <h6 class="m-0 fw-bold text-primary text-uppercase">
            <i class="bi bi-eye me-2"></i>MONITORING DATA: <?= htmlspecialchars($sub) ?>
        </h6>
        
        <div class="d-flex align-items-center gap-3 flex-wrap">
            <!-- Dropdown Tampilkan Baris -->
            <div class="d-flex align-items-center gap-2">
                <span class="small text-muted fw-medium">Tampilkan:</span>
                <select class="form-select form-select-sm" style="width: 75px;" onchange="changeLimit(this.value)">
                    <option value="5" <?= ($paging['limit'] == 5) ? 'selected' : '' ?>>5</option>
                    <option value="10" <?= ($paging['limit'] == 10) ? 'selected' : '' ?>>10</option>
                    <option value="20" <?= ($paging['limit'] == 20) ? 'selected' : '' ?>>20</option>
                    <option value="30" <?= ($paging['limit'] == 30) ? 'selected' : '' ?>>30</option>
                </select>
                <span class="small text-muted">data</span>
            </div>

            <!-- Form Pencarian -->
            <form action="index.php" method="GET" class="d-flex gap-2">
                <input type="hidden" name="page" value="pengadaan">
                <input type="hidden" name="menu" value="monitoring">
                <input type="hidden" name="sub" value="<?= htmlspecialchars($sub) ?>">
                <input type="hidden" name="limit" value="<?= htmlspecialchars($paging['limit']) ?>">
                <div class="input-group input-group-sm" style="width: 240px;">
                    <input type="text" class="form-control" name="q" placeholder="Cari data..." value="<?= htmlspecialchars($_GET['q'] ?? '') ?>">
                    <button class="btn btn-primary" type="submit"><i class="bi bi-search"></i></button>
                </div>
            </form>
        </div>
    </div>

    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <?php if ($sub === 'aset'): ?>
                        <tr>
                            <th class="ps-4">NO REF (BARCODE)</th>
                            <th>UNIT UPI</th>
                            <th>UNIT AP</th>
                            <th>UNIT UP</th>
                            <th>WAKTU DATA</th>
                        </tr>
                    <?php elseif ($sub === 'pembelian'): ?>
                        <tr>
                            <th class="ps-4">SIM ID (ICCID)</th>
                            <th>NOMOR KARTU</th>
                            <th>PROVIDER / PRODUK</th>
                            <th>JENIS</th>
                            <th>UNIT KERJA</th>
                            <th>TGL AKTIVASI</th>
                        </tr>
                    <?php elseif ($sub === 'pengiriman'): ?>
                        <tr>
                            <th class="ps-4">NO FORMULIR</th>
                            <th>TANGGAL</th>
                            <th>PENGIRIM</th>
                            <th>UNIT ASAL</th>
                            <th>UNIT TUJUAN</th>
                            <th>STATUS</th>
                        </tr>
                    <?php elseif ($sub === 'penerimaan'): ?>
                        <tr>
                            <th class="ps-4">NO FORMULIR TERIMA</th>
                            <th>NO FORMULIR KIRIM</th>
                            <th>TANGGAL TERIMA</th>
                            <th>UNIT ASAL</th>
                            <th>UNIT TUJUAN</th>
                            <th>PENERIMA</th>
                            <th>STATUS</th>
                        </tr>
                    <?php elseif ($sub === 'pulsa'): ?>
                        <tr>
                            <th class="ps-4">SIM ID</th>
                            <th>NOMOR KARTU</th>
                            <th>JUMLAH KREDIT</th>
                            <th>TGL ISI TERAKHIR</th>
                            <th>STATUS</th>
                        </tr>
                    <?php endif; ?>
                </thead>
                <tbody>
                    <?php if (!empty($list_monitoring)): ?>
                        <?php foreach ($list_monitoring as $row): ?>
                            <?php if ($sub === 'aset'): ?>
                                <tr>
                                    <td class="ps-4 fw-bold text-primary"><?= htmlspecialchars($row['NoRef']) ?></td>
                                    <td><?= htmlspecialchars($row['NamaUpi'] ?? '-') ?></td>
                                    <td><?= htmlspecialchars($row['NamaAp'] ?? '-') ?></td>
                                    <td><?= htmlspecialchars($row['NamaUp'] ?? '-') ?></td>
                                    <td class="small text-muted"><?= htmlspecialchars($row['WaktuData']) ?></td>
                                </tr>
                            <?php elseif ($sub === 'pembelian'): ?>
                                <tr>
                                    <td class="ps-4 fw-bold text-primary"><?= htmlspecialchars($row['SimId']) ?></td>
                                    <td class="fw-medium"><?= htmlspecialchars(formatTampilNomor($row['NomorAkun'] ?? '')) ?></td>
                                    <td><?= htmlspecialchars(($row['NamaProvider'] ?? '-') . ' - ' . ($row['NamaProduk'] ?? '-')) ?></td>
                                    <td><span class="badge bg-secondary"><?= htmlspecialchars($row['JenisProduk'] ?? '-') ?></span></td>
                                    <td>
                                        <?php 
                                        $unit_kerja = $row['NamaUp'] !== '-' ? $row['NamaUp'] : ($row['NamaAp'] !== '-' ? $row['NamaAp'] : $row['NamaUpi']);
                                        echo htmlspecialchars($unit_kerja);
                                        ?>
                                    </td>
                                    <td><?= htmlspecialchars($row['TglAktifasi'] ?? '-') ?></td>
                                </tr>
                            <?php elseif ($sub === 'pengiriman'): ?>
                                <tr>
                                    <td class="ps-4 fw-bold text-primary"><?= htmlspecialchars($row['NoFormulir']) ?></td>
                                    <td><?= htmlspecialchars($row['TglFormulir'] ?? '-') ?></td>
                                    <td><?= htmlspecialchars($row['NamaAkun'] ?? '-') ?></td>
                                    <td><?= htmlspecialchars($row['NamaUnitAsal'] ?? '-') ?></td>
                                    <td><?= htmlspecialchars($row['NamaUnitTujuan'] ?? '-') ?></td>
                                    <td>
                                        <?php $is_diterima = (($row['StatusPengiriman'] ?? '') === 'DITERIMA'); ?>
                                        <span class="badge bg-<?= $is_diterima ? 'primary' : 'success' ?>">
                                            <?= $is_diterima ? 'DITERIMA' : 'DIKIRIM' ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php elseif ($sub === 'penerimaan'): ?>
                                <tr>
                                    <td class="ps-4 fw-bold text-success"><?= htmlspecialchars($row['NoFormulir']) ?></td>
                                    <td class="fw-bold text-primary"><?= htmlspecialchars($row['NoFormKirim']) ?></td>
                                    <td><?= htmlspecialchars($row['TglFormulir']) ?></td>
                                    <td><?= htmlspecialchars($row['NamaUnitAsal'] ?? '-') ?></td>
                                    <td><?= htmlspecialchars($row['NamaUnitTujuan'] ?? '-') ?></td>
                                    <td><?= htmlspecialchars($row['NamaAkun'] ?? '-') ?></td>
                                    <td><span class="badge bg-success">DITERIMA</span></td>
                                </tr>
                            <?php elseif ($sub === 'pulsa'): ?>
                                <tr>
                                    <td class="ps-4 fw-bold text-primary"><?= htmlspecialchars($row['SimId']) ?></td>
                                    <td><?= htmlspecialchars(formatTampilNomor($row['NomorAkun'] ?? '')) ?></td>
                                    <td class="fw-bold text-success">Rp <?= number_format((float)$row['JumlahKredit'], 0, ',', '.') ?></td>
                                    <td><?= htmlspecialchars($row['TglPulsaTerakhir'] ?? '-') ?></td>
                                    <td><span class="badge bg-info text-dark">AKTIF</span></td>
                                </tr>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="7" class="text-center py-5 text-muted">Data monitoring tidak ditemukan untuk unit Anda.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Pagination Footer -->
    <div class="card-footer bg-white py-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div class="small text-muted">
            Menampilkan halaman <strong><?= $paging['current_page'] ?></strong> dari <strong><?= $paging['total_pages'] ?></strong> 
            (Total: <strong><?= $paging['total_data'] ?></strong> data)
        </div>
        
        <?php if ($paging['total_pages'] > 1): ?>
            <nav>
                <ul class="pagination pagination-sm mb-0">
                    <?php 
                    $curr = $paging['current_page'];
                    $tot  = $paging['total_pages'];
                    $q_str = "&page=pengadaan&menu=monitoring&sub=" . urlencode($sub) . "&limit=" . $paging['limit'] . (!empty($_GET['q']) ? "&q=" . urlencode($_GET['q']) : "");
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
function changeLimit(val) {
    const urlParams = new URLSearchParams(window.location.search);
    urlParams.set('limit', val);
    urlParams.set('p', 1);
    window.location.search = urlParams.toString();
}
</script>