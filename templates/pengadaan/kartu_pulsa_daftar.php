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
        <h6 class="m-0 fw-bold text-primary"><i class="bi bi-wallet2 me-2"></i>Daftar Saldo & Masa Aktif Pulsa Kartu</h6>
        
        <div class="d-flex align-items-center gap-3 flex-wrap">
            <div class="d-flex align-items-center gap-2">
                <span class="small text-muted fw-medium">Tampilkan:</span>
                <select class="form-select form-select-sm" style="width: 75px;" onchange="changeLimitPulsa(this.value)">
                    <option value="5" <?= (($data['paging']['limit'] ?? 10) == 5) ? 'selected' : '' ?>>5</option>
                    <option value="10" <?= (($data['paging']['limit'] ?? 10) == 10) ? 'selected' : '' ?>>10</option>
                    <option value="20" <?= (($data['paging']['limit'] ?? 10) == 20) ? 'selected' : '' ?>>20</option>
                    <option value="30" <?= (($data['paging']['limit'] ?? 10) == 30) ? 'selected' : '' ?>>30</option>
                </select>
                <span class="small text-muted">data</span>
            </div>

            <form action="index.php" method="GET" class="d-flex gap-2">
                <input type="hidden" name="page" value="pengadaan">
                <input type="hidden" name="menu" value="kartu">
                <input type="hidden" name="sub" value="pulsa">
                <input type="hidden" name="view" value="daftar">
                <input type="hidden" name="limit" value="<?= htmlspecialchars($data['paging']['limit'] ?? 10) ?>">
                <div class="input-group input-group-sm" style="width: 240px;">
                    <input type="text" class="form-control" name="q" placeholder="Cari SIM ID / Nomor..." value="<?= htmlspecialchars($_GET['q'] ?? '') ?>">
                    <button class="btn btn-primary" type="submit"><i class="bi bi-search"></i></button>
                </div>
            </form>
        </div>
    </div>

    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th class="ps-4">SIM ID (ICCID)</th>
                        <th>NOMOR KARTU</th>
                        <th>KREDIT TERAKHIR</th>
                        <th>TGL ISI TERAKHIR</th>
                        <th>ESTIMASI MASA AKTIF</th>
                        <th>SISA HARI</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($data['list_pulsa'])): ?>
                        <?php foreach ($data['list_pulsa'] as $row): ?>
                            <?php 
                            $sisa = $row['SisaHari'];
                            $badge_sisa = 'secondary';
                            $label_sisa = 'Belum Diisi';
                            if ($sisa !== null) {
                                if ($sisa < 0) {
                                    $badge_sisa = 'danger';
                                    $label_sisa = 'Kedaluwarsa';
                                } elseif ($sisa <= 7) {
                                    $badge_sisa = 'warning text-dark';
                                    $label_sisa = $sisa . ' Hari';
                                } else {
                                    $badge_sisa = 'success';
                                    $label_sisa = $sisa . ' Hari';
                                }
                            }
                            ?>
                            <tr>
                                <td class="ps-4 fw-bold text-primary"><?= htmlspecialchars($row['SimId']) ?></td>
                                <td class="fw-medium"><?= htmlspecialchars(formatTampilNomor($row['NomorAkun'] ?? '')) ?></td>
                                <td class="fw-bold text-success">
                                    <?= ($row['JumlahKredit'] !== null) ? 'Rp ' . number_format((float)$row['JumlahKredit'], 0, ',', '.') : '-' ?>
                                </td>
                                <td><?= htmlspecialchars($row['TglPulsaTerakhir'] ?? '-') ?></td>
                                <td><?= htmlspecialchars($row['MasaAktif'] ?? '-') ?></td>
                                <td><span class="badge bg-<?= $badge_sisa ?>"><?= $label_sisa ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="6" class="text-center py-5 text-muted">Belum ada data kartu pada unit Anda.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php $paging = $data['paging'] ?? ['total_data' => 0, 'total_pages' => 1, 'current_page' => 1, 'limit' => 10]; ?>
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
                    $q_str = "&page=pengadaan&menu=kartu&sub=pulsa&view=daftar&limit=" . $paging['limit'] . (!empty($_GET['q']) ? "&q=" . urlencode($_GET['q']) : "");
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
function changeLimitPulsa(val) {
    const urlParams = new URLSearchParams(window.location.search);
    urlParams.set('limit', val);
    urlParams.set('p', 1);
    window.location.search = urlParams.toString();
}
</script>