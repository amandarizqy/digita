<?php
// templates/pengaturan/manual.php -> TAMPILAN (view)
// Variabel dari controller: $judul, $pdf_ada, $url_pdf, $nama_pdf, $docx_ada, $url_docx
?>
<div class="container-fluid" style="max-width: 1100px;">
    <h4 class="fw-bold mb-1"><i class="bi bi-journal-text me-2"></i><?= htmlspecialchars($judul) ?></h4>
    <p class="text-muted mb-4">Buku panduan penggunaan aplikasi D'MASIP.</p>

    <?php if ($docx_ada): ?>
        <div class="mb-3">
            <a href="<?= htmlspecialchars($url_docx) ?>" download="Buku_Panduan_DMASIP.docx"
               class="btn btn-primary">
                <i class="bi bi-file-earmark-word-fill me-1"></i> Unduh Word
            </a>
        </div>
    <?php endif; ?>

    <div class="card shadow-sm mb-4">
        <div class="card-header bg-white d-flex flex-wrap gap-2 justify-content-between align-items-center">
            <span class="fw-semibold"><i class="bi bi-file-earmark-pdf-fill text-danger me-1"></i> Dokumen PDF</span>
            <?php if ($pdf_ada): ?>
                <span>
                    <a href="<?= htmlspecialchars($url_pdf) ?>" target="_blank" rel="noopener"
                       class="btn btn-sm btn-outline-primary">
                        <i class="bi bi-box-arrow-up-right me-1"></i> Buka di tab baru
                    </a>
                    <a href="<?= htmlspecialchars($url_pdf) ?>" download="Buku_Panduan_DMASIP.pdf"
                       class="btn btn-sm btn-outline-secondary">
                        <i class="bi bi-download me-1"></i> Unduh PDF
                    </a>
                </span>
            <?php endif; ?>
        </div>
        <div class="card-body p-0">
            <?php if ($pdf_ada): ?>
                <iframe src="<?= htmlspecialchars($url_pdf) ?>#toolbar=1&navpanes=0"
                        title="<?= htmlspecialchars($judul) ?>"
                        style="width: 100%; height: 80vh; border: 0;"></iframe>
            <?php else: ?>
                <div class="alert alert-warning m-3">
                    File PDF belum tersedia. Letakkan di <code>assets/pdf/<?= htmlspecialchars($nama_pdf) ?></code>.
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>