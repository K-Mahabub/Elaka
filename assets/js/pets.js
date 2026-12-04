/* Elaka lost pet board: gallery, share link, QR codes, photo previews, report form helpers. */
(function () {
    'use strict';

    /* ---------- photo gallery ---------- */
    document.querySelectorAll('[data-gallery]').forEach((g) => {
        const main = g.querySelector('[data-gallery-main]');
        g.querySelectorAll('[data-gallery-src]').forEach((btn) => {
            btn.addEventListener('click', () => {
                main.src = btn.dataset.gallerySrc;
                g.querySelectorAll('[data-gallery-src]').forEach((b) => b.classList.toggle('on', b === btn));
            });
        });
    });

    /* ---------- share link ---------- */
    document.querySelectorAll('[data-copy]').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const input = document.querySelector(btn.dataset.copy);
            if (!input) return;
            try {
                await navigator.clipboard.writeText(input.value);
            } catch (e) {
                input.select();
                document.execCommand('copy');
            }
            const label = btn.textContent;
            btn.textContent = 'Copied ✓';
            setTimeout(() => { btn.textContent = label; }, 1800);
        });
    });

    document.querySelectorAll('[data-native-share]').forEach((btn) => {
        if (!navigator.share) return;
        btn.hidden = false;
        btn.addEventListener('click', () => {
            navigator.share({ title: btn.dataset.title, url: btn.dataset.url }).catch(() => {});
        });
    });

    /* ---------- QR codes (qrcode-generator from unpkg) ---------- */
    let qrDataUrl = null;
    document.querySelectorAll('[data-qr]').forEach((box) => {
        if (typeof window.qrcode !== 'function') {
            box.innerHTML = '<p class="small muted">QR code unavailable offline. Use the link above.</p>';
            return;
        }
        const qr = window.qrcode(0, 'M');
        qr.addData(box.dataset.qr);
        qr.make();
        const print = box.classList.contains('pet-qr-print');
        box.innerHTML = qr.createSvgTag({ cellSize: print ? 6 : 4, margin: 2, scalable: true });
        if (!qrDataUrl) qrDataUrl = qr.createDataURL(8, 4);
    });
    document.querySelectorAll('[data-qr-download]').forEach((btn) => {
        if (!qrDataUrl) { btn.hidden = true; return; }
        btn.addEventListener('click', () => {
            const a = document.createElement('a');
            a.href = qrDataUrl;
            a.download = btn.dataset.qrDownload || 'qr.gif';
            document.body.appendChild(a);
            a.click();
            a.remove();
        });
    });

    /* ---------- report form ---------- */
    const form = document.getElementById('petForm');
    if (form) {
        const name = form.querySelector('[name="pet_name"]');
        const update = () => {
            const kind = form.querySelector('input[name="kind"]:checked')?.value || 'lost';
            form.querySelectorAll('[data-pet-kind]').forEach((n) => { n.hidden = n.dataset.petKind !== kind; });
            if (name) name.required = kind === 'lost';
        };
        form.querySelectorAll('input[name="kind"]').forEach((r) => r.addEventListener('change', update));
        update();
    }

    // Image previews + max-files check for multi-photo inputs.
    document.querySelectorAll('input[type=file][data-max-files]').forEach((input) => {
        const max = parseInt(input.dataset.maxFiles, 10) || 5;
        const box = document.querySelector('[data-previews-for="' + input.name + '"]');
        input.addEventListener('change', () => {
            if (input.files.length > max) {
                alert('You can upload at most ' + max + ' photos.');
                input.value = '';
            }
            if (!box) return;
            box.innerHTML = '';
            Array.from(input.files).slice(0, max).forEach((file) => {
                if (!file.type.startsWith('image/')) return;
                const img = document.createElement('img');
                img.alt = '';
                img.src = URL.createObjectURL(file);
                img.onload = () => URL.revokeObjectURL(img.src);
                box.appendChild(img);
            });
        });
    });
})();
