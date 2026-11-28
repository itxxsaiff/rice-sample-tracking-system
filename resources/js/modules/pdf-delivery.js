import { Modal } from 'bootstrap';

/**
 * Handing a PDF to the user. In the home-screen app (iPhone bookmark, Android
 * app) a PDF opened by navigation shows full-screen with no way to save it,
 * so on phones the PDF is fetched first and offered in a small sheet:
 * Save / Share (the phone's share menu: Files, WhatsApp, Drive …), Open, or
 * Download. On computers it simply downloads.
 */

const onPhone = () => /iPhone|iPad|iPod|Android/i.test(navigator.userAgent)
    || (navigator.maxTouchPoints > 1 && /Macintosh/.test(navigator.userAgent))
    || window.matchMedia?.('(display-mode: standalone)').matches;

function download(blob, filename) {
    const url = URL.createObjectURL(blob);
    const a = Object.assign(document.createElement('a'), { href: url, download: filename });
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 60_000);
}

const size = (bytes) => (bytes > 1024 * 1024 ? `${(bytes / 1024 / 1024).toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`);

/**
 * Open the sheet straight away (shows "Preparing…" while the PDF is made).
 * Returns { ready(blob, filename), fail(message) }. On computers there is no
 * sheet: ready() downloads and fail() is left to the caller.
 */
export function pdfSheet(title = 'PDF') {
    if (!onPhone()) {
        return { ready: download, fail: () => {}, sheet: false };
    }

    const el = document.createElement('div');
    el.className = 'modal fade pdf-sheet';
    el.tabIndex = -1;
    el.innerHTML = `<div class="modal-dialog modal-dialog-centered"><div class="modal-content border-0 rounded-4">
        <div class="modal-header"><h5 class="modal-title fw-semibold"></h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body" data-body>
            <div class="text-center py-3 text-muted"><span class="spinner-border spinner-border-sm me-2"></span>Preparing the PDF…</div>
        </div></div></div>`;
    el.querySelector('.modal-title').textContent = title;
    document.body.appendChild(el);
    const modal = new Modal(el);
    const urls = [];
    el.addEventListener('hidden.bs.modal', () => { urls.forEach((u) => URL.revokeObjectURL(u)); el.remove(); });
    modal.show();
    const body = el.querySelector('[data-body]');

    return {
        sheet: true,
        ready(blob, filename) {
            const file = typeof File === 'function' ? new File([blob], filename, { type: 'application/pdf' }) : null;
            const canShare = !!(file && navigator.canShare?.({ files: [file] }));
            const url = URL.createObjectURL(blob);
            urls.push(url);
            body.innerHTML = `<div class="d-flex align-items-center gap-3 mb-3">
                    <span class="stat-icon tone-red flex-shrink-0"><i class="bi bi-file-earmark-pdf"></i></span>
                    <div class="min-w-0"><div class="fw-semibold text-truncate" data-name></div><div class="small text-muted">PDF · ${size(blob.size)}</div></div>
                </div>
                <div class="d-grid gap-2">
                    ${canShare ? '<button type="button" class="btn btn-primary btn-lg" data-share><i class="bi bi-box-arrow-up me-1"></i> Save / Share</button>' : ''}
                    <a class="btn ${canShare ? 'btn-light' : 'btn-primary btn-lg'}" data-open target="_blank" rel="noopener"><i class="bi bi-eye me-1"></i> Open PDF</a>
                    <a class="btn btn-light" data-download><i class="bi bi-download me-1"></i> Download</a>
                </div>
                ${canShare ? '<p class="small text-muted mt-3 mb-0">In the share menu choose <strong>Save to Files</strong>, WhatsApp, Drive or Print.</p>' : ''}`;
            body.querySelector('[data-name]').textContent = filename;
            body.querySelector('[data-open]').href = url;
            Object.assign(body.querySelector('[data-download]'), { href: url, download: filename });
            body.querySelector('[data-share]')?.addEventListener('click', async () => {
                try {
                    await navigator.share({ files: [file], title: filename });
                    modal.hide();
                } catch (error) {
                    if (error?.name !== 'AbortError') download(blob, filename);
                }
            });
        },
        fail(message) {
            body.innerHTML = '<div class="alert alert-danger mb-0 d-flex gap-2"><i class="bi bi-exclamation-octagon"></i><span></span></div>';
            body.querySelector('span').textContent = message;
        },
        close() {
            modal.hide();
        },
    };
}

/** File name from a Content-Disposition header. */
export function filenameFrom(disposition, fallback = 'report.pdf') {
    const m = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(disposition || '');
    return m ? decodeURIComponent(m[1]) : fallback;
}
