<?php
// templates/penggunaan/input_perintah.php  -  Input Perintah: pilih tiket / perangkat + perintah, lalu kirim lewat SMS Gateway
// Variabel dari modules/penggunaan/input_perintah.php:
//   $sumber, $tiket_cfg, $saran_cmd, $daftar_perintah, $data, $total_data, $ringkas, $keyword, $relay, $antrean, $limit, $hal,
//   $csrf, $u, $unit_siap, $maks_kirim, $boleh_monitor, $pesan_sukses, $pesan_error
// Tab Tiket Putus / Tiket Nyala / Tiket Padam bersumber dari view vw_tiket_putus_s41_open / vw_tiket_nyala_s41_open / vw_tiket_putus_s41_padam (sudah terurut).
// Tab Tiket Proses: tiket yang sudah dikirim perintah tetapi belum ada tindakannya; tambahan variabel: $status_p, $jenis_p, $batas_gagal_menit, $batas_detik
//   (tiap baris $data punya: Jenis, Kode, WaktuKirim, WaktuData, StatusSms, Detik, Gagal, Ket).

$tiket_mode  = isset($tiket_cfg[$sumber]);      // tab Tiket Putus / Nyala / Padam
$proses_mode = $sumber === 'proses';             // tab Tiket Proses
$url_pr = fn(array $ubah = []) => pg_url('input_perintah_s41', array_merge(
    ['sumber' => $sumber === 'putus' ? '' : $sumber, 'keyword' => $keyword, 'relay' => $relay,
     'antrean' => $antrean === 'SEMUA' ? '' : $antrean, 'status' => $status_p === 'SEMUA' ? '' : $status_p, 'jenis' => $jenis_p,
     'limit' => $limit == 25 ? '' : $limit], $ubah));

echo pg_header([
    'title'    => 'Input Perintah',
    'subtitle' => 'Kirim perintah ke perangkat lewat SMS Gateway, dari tiket atau langsung dari perangkat. Wilayah: ' . $u['label'] . '.',
    'action'   => 'input_perintah_s41',
    'buttons'  => $boleh_monitor ? [['label' => 'Monitoring Perintah', 'icon' => 'bi-display', 'href' => pg_url('monitor_perintah_s41'),
                                     'class' => 'btn btn-outline-primary btn-sm px-3 shadow-sm rounded-2 bg-white']] : [],
]);

if (!empty($pesan_sukses)) echo pg_alert('success', $pesan_sukses);
if (!empty($pesan_error))  echo pg_alert('danger', $pesan_error);

if (!$unit_siap) {
    echo pg_alert('danger', 'Akun Anda belum memiliki <strong>Unit UPI</strong>, sehingga halaman ini tidak dapat dipakai. Hubungi administrator.');
    return;
}

$tab = ['putus' => ['Tiket Putus', 'bi-plug'], 'nyala' => ['Tiket Nyala', 'bi-lightning-charge'], 'padam' => ['Tiket Padam', 'bi-lightbulb-off'], 'proses' => ['Tiket Proses', 'bi-hourglass-split'], 'barang' => ['Perangkat (manual)', 'bi-cpu']];
?>

<!-- SUMBER -->
<ul class="nav nav-tabs mb-3">
    <?php foreach ($tab as $k => [$lbl, $ic]): ?>
    <li class="nav-item"><a class="nav-link <?= $sumber === $k ? 'active fw-semibold' : 'text-secondary' ?>"
        href="<?= pg_e(pg_url('input_perintah_s41', ['sumber' => $k === 'putus' ? '' : $k])) ?>"><i class="bi <?= $ic ?> me-1"></i><?= $lbl ?></a></li>
    <?php endforeach; ?>
</ul>

<!-- RINGKASAN -->
<div class="row g-3 mb-4">
    <?php $kartu = $proses_mode
        ? [['Tiket Proses', $ringkas['total'], 'text-dark', 'Putus: ' . pg_n($ringkas['putus'] ?? 0) . ' · Nyala: ' . pg_n($ringkas['nyala'] ?? 0)],
           ['Sedang Diproses', $ringkas['a'], 'text-warning', 'Kurang dari ' . (int) $batas_gagal_menit . ' menit sejak perintah dikirim'],
           ['Gagal Di Proses', $ringkas['b'], 'text-danger', 'Belum ada tindakan setelah ' . (int) $batas_gagal_menit . ' menit']]
        : ($tiket_mode
            ? [[$tiket_cfg[$sumber]['label'] . ' Open', $ringkas['total'], 'text-dark'], ['Belum Diantrekan', $ringkas['a'], 'text-danger'], ['Sudah Diantrekan', $ringkas['b'], 'text-success']]
            : [['Perangkat Terpasang', $ringkas['total'], 'text-dark'], ['Relay ON', $ringkas['a'], 'text-success'], ['Relay OFF', $ringkas['b'], 'text-danger']]);
    foreach ($kartu as $kt): [$lbl, $val, $cls] = $kt; $cap = $kt[3] ?? ''; ?>
    <div class="col-md-4">
        <div class="card border-0 shadow-sm rounded-4 py-3 px-4 bg-white h-100">
            <span class="text-muted fw-bold text-uppercase" style="font-size:.75rem;letter-spacing:.5px;"><?= pg_e($lbl) ?></span>
            <h3 class="fw-bold mt-1 mb-0 fs-4 <?= $cls ?>"><?= pg_n($val) ?></h3>
            <?php if ($cap !== ''): ?><span class="text-muted" style="font-size:.72rem"><?= pg_e($cap) ?></span><?php endif; ?>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<div class="card border-0 shadow-sm rounded-4 mb-4">
    <div class="card-body p-4 pb-2">
        <!-- FILTER -->
        <form method="GET" action="" class="row g-2 align-items-center mb-3">
            <?= pg_hidden('input_perintah_s41', ['sumber' => $sumber === 'putus' ? '' : $sumber]) ?>
            <div class="col-md-3">
                <input type="text" name="keyword" value="<?= pg_e($keyword) ?>" class="form-control form-control-sm"
                       placeholder="<?= ($tiket_mode || $proses_mode) ? 'Cari nomor tiket, IdPel, nomor barang, atau nama...' : 'Cari NoRef, nomor barang, IMEI, IdPel, atau nama...' ?>">
            </div>
            <div class="col-md-2">
                <?php if ($proses_mode): ?>
                <select name="status" class="form-select form-select-sm" onchange="this.form.submit()" aria-label="Status proses">
                    <option value="SEMUA" <?= $status_p === 'SEMUA' ? 'selected' : '' ?>>Semua status</option>
                    <option value="PROSES" <?= $status_p === 'PROSES' ? 'selected' : '' ?>>Sedang diproses</option>
                    <option value="GAGAL" <?= $status_p === 'GAGAL' ? 'selected' : '' ?>>Gagal Di Proses</option>
                </select>
                <?php elseif ($tiket_mode): ?>
                <select name="antrean" class="form-select form-select-sm" onchange="this.form.submit()" aria-label="Status antrean SMS">
                    <option value="SEMUA" <?= $antrean === 'SEMUA' ? 'selected' : '' ?>>Semua tiket open</option>
                    <option value="BELUM" <?= $antrean === 'BELUM' ? 'selected' : '' ?>>Belum diantrekan</option>
                    <option value="SUDAH" <?= $antrean === 'SUDAH' ? 'selected' : '' ?>>Sudah diantrekan</option>
                </select>
                <?php else: ?>
                <select name="relay" class="form-select form-select-sm" onchange="this.form.submit()" aria-label="Relay">
                    <option value="">Semua relay</option>
                    <option value="ON" <?= $relay === 'ON' ? 'selected' : '' ?>>Relay ON</option>
                    <option value="OFF" <?= $relay === 'OFF' ? 'selected' : '' ?>>Relay OFF</option>
                </select>
                <?php endif; ?>
            </div>
            <?php if ($proses_mode): ?>
            <div class="col-md-2">
                <select name="jenis" class="form-select form-select-sm" onchange="this.form.submit()" aria-label="Jenis tiket">
                    <option value="">Putus &amp; Nyala</option>
                    <option value="putus" <?= $jenis_p === 'putus' ? 'selected' : '' ?>>Tiket Putus</option>
                    <option value="nyala" <?= $jenis_p === 'nyala' ? 'selected' : '' ?>>Tiket Nyala</option>
                </select>
            </div>
            <?php endif; ?>
            <div class="col-md-2">
                <select name="limit" class="form-select form-select-sm" onchange="this.form.submit()">
                    <?php foreach ([10, 25, 50, 100] as $l): ?>
                    <option value="<?= $l ?>" <?= $limit === $l ? 'selected' : '' ?>><?= $l ?> / halaman</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md d-flex gap-2">
                <button class="btn btn-sm btn-outline-primary px-3"><i class="bi bi-search me-1"></i>Cari</button>
                <?php if ($keyword !== '' || $relay !== '' || ($tiket_mode && $antrean !== 'SEMUA') || ($proses_mode && ($status_p !== 'SEMUA' || $jenis_p !== ''))): ?><a href="<?= pg_e(pg_url('input_perintah_s41', ['sumber' => $sumber === 'putus' ? '' : $sumber])) ?>" class="btn btn-sm btn-outline-secondary px-3">Reset</a><?php endif; ?>
            </div>
        </form>
    </div>

    <form method="POST" action="<?= pg_e($url_pr(['hal' => $hal > 1 ? $hal : ''])) ?>" id="formPerintah">
        <input type="hidden" name="csrf" value="<?= pg_e($csrf) ?>">
        <input type="hidden" name="sumber" value="<?= pg_e($sumber) ?>">
        <input type="hidden" name="f_keyword" value="<?= pg_e($keyword) ?>">
        <input type="hidden" name="f_relay" value="<?= pg_e($relay) ?>">
        <input type="hidden" name="f_antrean" value="<?= pg_e($antrean) ?>">
        <input type="hidden" name="f_status" value="<?= pg_e($status_p) ?>">
        <input type="hidden" name="f_jenis" value="<?= pg_e($jenis_p) ?>">
        <input type="hidden" name="semua" id="inpSemua" value="0">
        <input type="hidden" name="f_limit" value="<?= (int) $limit ?>">
        <input type="hidden" name="f_hal" value="<?= (int) $hal ?>">

        <!-- PILIH PERINTAH -->
        <div class="px-4 pb-3">
            <div class="border rounded-3 bg-light p-3">
                <div class="row g-3 align-items-end">
                    <div class="col-lg-5">
                        <label for="cmd" class="form-label small fw-bold text-secondary text-uppercase">Perintah</label>
                        <select class="form-select" id="cmd" name="cmd" required>
                            <option value="">Pilih perintah...</option>
                            <?php foreach ($daftar_perintah as $kode => $c): ?>
                            <option value="<?= pg_e($kode) ?>" <?= $kode === $saran_cmd ? 'selected' : '' ?> data-bahaya="<?= $c['bahaya'] ? '1' : '0' ?>" data-ket="<?= pg_e($c['label']) ?>"><?= pg_e($kode) ?> — <?= pg_e($c['label']) ?><?= $kode === $saran_cmd ? ' (disarankan)' : '' ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-lg d-flex align-items-center justify-content-lg-end gap-3 flex-wrap">
                        <span class="small text-muted" id="infoPilih">0 dipilih</span>
                        <?php if ($proses_mode): ?>
                        <button type="submit" class="btn btn-outline-danger px-3 shadow-sm" id="btnSemua" formnovalidate <?= $ringkas['b'] > 0 ? '' : 'disabled' ?>
                                title="Kirim ulang perintah (Putus: PLNOFF, Nyala: PLNON) untuk semua tiket berstatus Gagal Di Proses (maks. <?= (int) $maks_kirim ?>, yang paling lama menunggu lebih dulu)"><i class="bi bi-arrow-repeat me-1"></i>Kirim Ulang Semua Gagal</button>
                        <?php elseif ($tiket_mode && isset($daftar_perintah[$saran_cmd])): ?>
                        <button type="submit" class="btn btn-outline-danger px-3 shadow-sm" id="btnSemua" formnovalidate <?= $ringkas['a'] > 0 ? '' : 'disabled' ?>
                                title="Antrekan <?= pg_e($saran_cmd) ?> untuk semua tiket open yang belum diantrekan (maks. <?= (int) $maks_kirim ?>, urut sesuai view)"><i class="bi bi-send-check me-1"></i>Kirim Semua (<?= pg_e($saran_cmd) ?>)</button>
                        <?php endif; ?>
                        <button type="submit" class="btn btn-primary px-4 shadow-sm" id="btnKirim" disabled><i class="bi bi-send me-1"></i>Kirim Perintah</button>
                    </div>
                </div>
                
            </div>
        </div>

        <!-- DAFTAR -->
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr class="text-secondary text-uppercase" style="font-size:.75rem;letter-spacing:.3px;white-space:nowrap;">
                        <th class="ps-4" style="width:40px"><input type="checkbox" class="form-check-input" id="cekSemua" aria-label="Pilih semua di halaman"></th>
                        <?php if ($proses_mode): ?>
                        <th>Jenis</th><th>No Tiket</th><th>Jenis Tiket</th><th>IdPel</th><th>Nama</th><th>ThBlRek (Periode)</th><th>GolTar</th><th class="text-end">Daya</th>
                        <th>Nomor Barang</th><th>Nomor Modem</th><th>Waktu Kirim</th><th>Waktu Data</th><th>Status</th><th class="pe-4">Keterangan</th>
                        <?php elseif ($tiket_mode): ?>
                        <?php foreach ($kolom_tampil as $kk): ?><th><?= pg_e($kolom_def[$kk]['label']) ?></th><?php endforeach; ?>
                        <th class="pe-4">Antrean SMS (<?= pg_e($saran_cmd) ?>)</th>
                        <?php else: ?>
                        <th>NoRef</th><th>Nomor Barang</th><th>IMEI Modem</th><th>IdPel</th><th>Nama Pelanggan</th><th>Unit UP</th><th class="pe-4 text-center">Relay</th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                <?php $kolom = $proses_mode ? 15 : ($tiket_mode ? count($kolom_tampil) + 2 : 8); ?>
                <?php if (!$data): ?>
                    <tr><td colspan="<?= $kolom ?>" class="text-center text-muted py-5"><i class="bi bi-inbox fs-1 d-block mb-2 text-secondary"></i>
                        <?= ($keyword !== '' || $relay !== '' || ($tiket_mode && $antrean !== 'SEMUA') || ($proses_mode && ($status_p !== 'SEMUA' || $jenis_p !== ''))) ? 'Tidak ada data yang cocok dengan filter.' : ($proses_mode ? 'Tidak ada tiket yang sedang dalam proses (semua perintah sudah ada tindakannya).' : ($tiket_mode ? 'Tidak ada tiket open di wilayah Anda.' : 'Belum ada perangkat terpasang di wilayah Anda.')) ?></td></tr>
                <?php elseif ($proses_mode): foreach ($data as $r):
                    $bisa = pr_nomor($r['NomorBarang'] ?? '') !== null; $gagal = !empty($r['Gagal']);
                    $tv = fn(string $k) => (($r[$k] ?? null) === null || $r[$k] === '') ? '-' : pg_e((string) $r[$k]);
                    $kj = $r['Jenis'] === 'putus' ? ['Putus', 'warning'] : ['Nyala', 'success'];
                    $wj = ($r['JenisTiket'] ?? '') === 'KOREKTIF' ? 'danger' : 'info'; ?>
                    <tr class="<?= $bisa ? '' : 'text-muted' ?>">
                        <td class="ps-4"><input type="checkbox" class="form-check-input cek-baris" name="pilih[]" value="<?= pg_e($r['Jenis'] . ':' . $r['Kode']) ?>" data-sudah="1" <?= $bisa ? '' : 'disabled' ?> aria-label="Pilih <?= pg_e($r['Kode']) ?>"></td>
                        <td><span class="badge bg-<?= $kj[1] ?> bg-opacity-10 text-<?= $kj[1] ?>-emphasis border border-<?= $kj[1] ?> border-opacity-50"><?= $kj[0] ?></span></td>
                        <td class="font-monospace fw-semibold small"><?= $tv('Kode') ?></td>
                        <td><?php if (($r['JenisTiket'] ?? '') !== ''): ?><span class="badge bg-<?= $wj ?> bg-opacity-10 text-<?= $wj ?> border border-<?= $wj ?> border-opacity-50"><?= pg_e((string) $r['JenisTiket']) ?></span><?php else: ?>-<?php endif; ?></td>
                        <td class="font-monospace"><?= $tv('IdPel') ?></td>
                        <td><?= $tv('Nama') ?></td>
                        <td class="font-monospace"><?= $tv('ThblRek') ?></td>
                        <td class="font-monospace"><?= $tv('GolTar') ?></td>
                        <td class="font-monospace text-end"><?= $tv('Daya') ?></td>
                        <td class="font-monospace"><?= $bisa ? pg_e((string) $r['NomorBarang']) : '<span class="badge bg-warning bg-opacity-10 text-warning-emphasis border border-warning border-opacity-50">Tidak valid</span>' ?></td>
                        <td class="font-monospace"><?= $tv('NomorModem') ?></td>
                        <td class="small text-nowrap"><?= $tv('WaktuKirim') ?><div class="text-muted" style="font-size:.7rem"><?= pg_e(pr_durasi((int) $r['Detik'])) ?> lalu</div></td>
                        <td class="small text-nowrap"><?= $tv('WaktuData') ?></td>
                        <td class="small text-nowrap">
                            <?php if ($gagal): ?>
                            <span class="badge bg-danger bg-opacity-10 text-danger border border-danger border-opacity-50"><i class="bi bi-x-circle me-1"></i>Gagal Di Proses</span>
                            <?php else: ?>
                            <span class="badge bg-warning bg-opacity-10 text-warning-emphasis border border-warning border-opacity-50"><i class="bi bi-hourglass-split me-1"></i>Sedang Diproses</span>
                            <?php endif; ?>
                            <div class="text-muted" style="font-size:.7rem">SMS: <?= ($r['StatusSms'] ?? '') === '' ? '-' : pg_e((string) $r['StatusSms']) ?></div>
                        </td>
                        <td class="pe-4 small <?= $gagal ? 'text-danger' : 'text-muted' ?>" style="min-width:280px"><?= pg_e((string) $r['Ket']) ?></td>
                    </tr>
                <?php endforeach; elseif ($tiket_mode): foreach ($data as $r):
                    $bisa = pr_nomor($r['NomorBarang'] ?? '') !== null; ?>
                    <tr class="<?= $bisa ? '' : 'text-muted' ?>">
                        <td class="ps-4"><input type="checkbox" class="form-check-input cek-baris" name="pilih[]" value="<?= pg_e($r['Kode']) ?>" data-sudah="<?= $r['StatusSms'] === null ? '0' : '1' ?>" <?= $bisa ? '' : 'disabled' ?> aria-label="Pilih <?= pg_e($r['Kode']) ?>"></td>
                        <?php foreach ($kolom_tampil as $kk): $d = $kolom_def[$kk]; $v = $r[$kk] ?? null; ?>
                        <td class="<?= $d['cls'] ?>">
                            <?php if ($kk === 'JenisTiket' && $v !== null && $v !== ''): $wj = $v === 'KOREKTIF' ? 'danger' : 'info'; ?>
                            <span class="badge bg-<?= $wj ?> bg-opacity-10 text-<?= $wj ?> border border-<?= $wj ?> border-opacity-50"><?= pg_e((string) $v) ?></span>
                            <?php elseif ($kk === 'NomorBarang' && !$bisa): ?>
                            <span class="badge bg-warning bg-opacity-10 text-warning-emphasis border border-warning border-opacity-50">Tidak valid</span>
                            <?php else: ?><?= ($v === null || $v === '') ? '-' : pg_e((string) $v) ?><?php endif; ?>
                        </td>
                        <?php endforeach; ?>
                        <td class="pe-4 small text-nowrap">
                            <?php if ($r['StatusSms'] === null): ?>
                            <span class="badge bg-danger bg-opacity-10 text-danger border border-danger border-opacity-50">Belum diantrekan</span>
                            <?php else: ?>
                            <span class="badge bg-success bg-opacity-10 text-success border border-success border-opacity-50">Diantrekan</span>
                            <div class="text-muted" style="font-size:.7rem"><?= pg_e((string) $r['StatusSms']) ?> · <?= pg_e((string) $r['WaktuSms']) ?></div>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; else: foreach ($data as $r):
                    $bisa = pr_nomor($r['NomorBarang'] ?? '') !== null; $on = pr_relay_on($r['StatusRelay'] ?? ''); $wr = $on === null ? 'secondary' : ($on ? 'success' : 'danger'); ?>
                    <tr class="<?= $bisa ? '' : 'text-muted' ?>">
                        <td class="ps-4"><input type="checkbox" class="form-check-input cek-baris" name="pilih[]" value="<?= pg_e($r['NoRef']) ?>" <?= $bisa ? '' : 'disabled' ?> aria-label="Pilih <?= pg_e($r['NoRef']) ?>"></td>
                        <td class="font-monospace fw-semibold"><?= pg_e($r['NoRef']) ?></td>
                        <td class="font-monospace"><?= $bisa ? pg_e($r['NomorBarang']) : '<span class="badge bg-warning bg-opacity-10 text-warning-emphasis border border-warning border-opacity-50">Tidak valid</span>' ?></td>
                        <td class="font-monospace small"><?= $r['ImeiModem'] === null ? '-' : pg_e($r['ImeiModem']) ?></td>
                        <td class="font-monospace"><?= $r['IdPel'] === null ? '-' : pg_e($r['IdPel']) ?></td>
                        <td><?= $r['NamaPelanggan'] === null ? '-' : pg_e($r['NamaPelanggan']) ?></td>
                        <td class="font-monospace"><?= $r['UnitUp'] === null ? '-' : pg_e($r['UnitUp']) ?></td>
                        <td class="pe-4 text-center"><?php if (($r['StatusRelay'] ?? '') === ''): ?>-<?php else: ?><span class="badge bg-<?= $wr ?> bg-opacity-10 text-<?= $wr ?> border border-<?= $wr ?> border-opacity-50"><?= pg_e($r['StatusRelay']) ?></span><?php endif; ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </form>
    <?= pg_footer_tabel($hal, $limit, $total_data, fn($h) => $url_pr(['hal' => $h > 1 ? $h : ''])) ?>
</div>

<script>
(function () {
    var form = document.getElementById('formPerintah'), cmd = document.getElementById('cmd'),
        info = document.getElementById('infoPilih'), btn = document.getElementById('btnKirim'),
        semua = document.getElementById('cekSemua'), maks = <?= (int) $maks_kirim ?>,
        btnSemua = document.getElementById('btnSemua'), inpSemua = document.getElementById('inpSemua'),
        belum = <?= (int) ($proses_mode ? $ringkas['b'] : $ringkas['a']) ?>, modeProses = <?= $proses_mode ? 'true' : 'false' ?>, cmdSaran = <?= json_encode($saran_cmd) ?>,
        ketSaran = <?= json_encode($daftar_perintah[$saran_cmd]['label'] ?? '') ?>, bahayaSaran = <?= !empty($daftar_perintah[$saran_cmd]['bahaya']) ? 'true' : 'false' ?>;
    function pilih() { return document.querySelectorAll('.cek-baris:checked').length; }
    function segarkan() {
        var n = pilih();
        info.textContent = n + ' dipilih' + (n > maks ? ' — melebihi batas ' + maks : '');
        btn.disabled = !(n > 0 && n <= maks && cmd.value);
    }
    cmd.addEventListener('change', segarkan);
    document.querySelectorAll('.cek-baris').forEach(function (c) { c.addEventListener('change', segarkan); });
    if (semua) semua.addEventListener('change', function () {
        document.querySelectorAll('.cek-baris:not(:disabled)').forEach(function (c) { c.checked = semua.checked; });
        segarkan();
    });
    function esc(t) { var d = document.createElement('div'); d.textContent = t; return d.innerHTML; }
    form.addEventListener('submit', function (e) {
        var mode = !!(btnSemua && e.submitter === btnSemua);          // tombol "Kirim Semua"
        inpSemua.value = mode ? '1' : '0';
        var o = cmd.options[cmd.selectedIndex], bahaya = mode ? bahayaSaran : o.dataset.bahaya === '1', n = pilih(),
            ulang = mode ? 0 : document.querySelectorAll('.cek-baris:checked[data-sudah="1"]').length;
        var html = mode
            ? (modeProses
                ? 'Kirim ulang perintah (Putus: <strong>PLNOFF</strong>, Nyala: <strong>PLNON</strong>) untuk <strong>' + Math.min(belum, maks) + '</strong> tiket berstatus <strong>Gagal Di Proses</strong> (yang paling lama menunggu lebih dulu)?'
                : 'Kirim perintah <strong>' + esc(cmdSaran) + '</strong> (' + esc(ketSaran) + ') untuk <strong>' + Math.min(belum, maks) + '</strong> tiket open yang belum diantrekan (urut sesuai view)?')
            : 'Kirim perintah <strong>' + esc(cmd.value) + '</strong> (' + esc(o.dataset.ket) + ') untuk <strong>' + n + '</strong> data terpilih?';
        if (ulang > 0 && !modeProses) html += '<br><br>' + ulang + ' di antaranya <strong>sudah pernah diantrekan</strong>; perintah akan dikirim <strong>ulang</strong>.';
        if (bahaya) html += '<br><br><span class="text-danger fw-semibold">PERHATIAN: perintah ini langsung memengaruhi aliran listrik pelanggan dan tidak dapat dibatalkan.</span>';

        if (typeof Swal === 'undefined') {            // cadangan bila SweetAlert2 tidak termuat
            if (!confirm(html.replace(/<br>/g, '\n').replace(/<[^>]+>/g, ''))) e.preventDefault();
            return;
        }
        e.preventDefault();
        Swal.fire({
            icon: 'warning',
            title: 'Kirim perintah?',
            html: html,
            showCancelButton: true,
            confirmButtonText: 'Ya, Kirim',
            cancelButtonText: 'Batal',
            confirmButtonColor: bahaya ? '#dc3545' : '#0d6efd',
            cancelButtonColor: '#6c757d',
            reverseButtons: true,
            focusCancel: bahaya
        }).then(function (r) { if (r.isConfirmed) form.submit(); });   // submit() tidak memicu event submit lagi
    });
    segarkan();
})();
</script>