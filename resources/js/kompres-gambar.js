/**
 * Kompres gambar di browser sebelum diunggah: setiap foto yang dipilih lewat <input type="file">
 * diperkecil (sisi terpanjang maks. 1920 px) dan diubah ke WebP (kualitas 0,8), lalu baru diserahkan
 * ke Livewire. Dokumen (PDF/Word/Excel), GIF, dan SVG tidak diubah. Bila browser gagal membaca atau
 * tidak bisa membuat WebP, berkas asli yang dipakai (server tetap memvalidasi).
 *
 * Cara kerja: pendengar "change" fase capture di window berjalan sebelum pendengar wire:model,
 * menghentikan event asli, mengganti input.files dengan hasil kompresi, lalu memicu "change" baru.
 * Lewati input tertentu dengan atribut data-tanpa-kompres.
 */
const SISI_MAKS = 1920;
const KUALITAS = 0.8;
const BISA_DIKOMPRES = /^image\/(jpeg|png|webp|bmp)$/i;

const tanda = new WeakSet();

function muatGambar(file) {
    if ('createImageBitmap' in window) {
        return createImageBitmap(file, { imageOrientation: 'from-image' }).catch(() => muatLewatImg(file));
    }

    return muatLewatImg(file);
}

function muatLewatImg(file) {
    return new Promise((resolve, reject) => {
        const url = URL.createObjectURL(file);
        const img = new Image();
        img.onload = () => {
            URL.revokeObjectURL(url);
            resolve(img);
        };
        img.onerror = () => {
            URL.revokeObjectURL(url);
            reject(new Error('Gambar tidak terbaca'));
        };
        img.src = url;
    });
}

async function keWebp(file) {
    if (!BISA_DIKOMPRES.test(file.type)) {
        return file;
    }
    try {
        const gbr = await muatGambar(file);
        const w0 = gbr.width || gbr.naturalWidth;
        const h0 = gbr.height || gbr.naturalHeight;
        const skala = Math.min(1, SISI_MAKS / Math.max(w0, h0));
        const w = Math.max(1, Math.round(w0 * skala));
        const h = Math.max(1, Math.round(h0 * skala));

        const kanvas = document.createElement('canvas');
        kanvas.width = w;
        kanvas.height = h;
        const ctx = kanvas.getContext('2d');
        ctx.fillStyle = '#fff'; // latar putih untuk PNG transparan (bila WebP tidak didukung, tetap rapi)
        ctx.fillRect(0, 0, w, h);
        ctx.drawImage(gbr, 0, 0, w, h);
        gbr.close?.();

        const blob = await new Promise((r) => kanvas.toBlob(r, 'image/webp', KUALITAS));
        if (!blob || blob.type !== 'image/webp') {
            return file; // browser lama tanpa encoder WebP
        }
        if (file.type === 'image/webp' && skala === 1 && blob.size >= file.size) {
            return file; // sudah WebP kecil: jangan diperbesar
        }
        const nama = (file.name.replace(/\.[^./\\]+$/, '') || 'foto') + '.webp';

        return new File([blob], nama, { type: 'image/webp', lastModified: Date.now() });
    } catch {
        return file;
    }
}

let pil = null;
function tampilkanProses(aktif) {
    if (aktif && !pil) {
        pil = document.createElement('div');
        pil.setAttribute('role', 'status');
        pil.className = 'fixed inset-x-0 bottom-20 z-[100] mx-auto w-fit rounded-full bg-navy-900 px-4 py-2 text-xs font-semibold text-white shadow-lg';
        pil.textContent = 'Memperkecil foto…';
        document.body.appendChild(pil);
    } else if (!aktif && pil) {
        pil.remove();
        pil = null;
    }
}

window.addEventListener(
    'change',
    async (e) => {
        const input = e.target;
        if (!(input instanceof HTMLInputElement) || input.type !== 'file' || input.hasAttribute('data-tanpa-kompres')) {
            return;
        }
        if (tanda.has(e)) {
            return; // event ulang hasil kompresi: biarkan Livewire memprosesnya
        }
        const files = Array.from(input.files || []);
        if (!files.some((f) => BISA_DIKOMPRES.test(f.type)) || typeof DataTransfer === 'undefined') {
            return;
        }

        e.stopImmediatePropagation();
        tampilkanProses(true);
        try {
            const hasil = await Promise.all(files.map(keWebp));
            const dt = new DataTransfer();
            hasil.forEach((f) => dt.items.add(f));
            input.files = dt.files;
        } finally {
            tampilkanProses(false);
            const ulang = new Event('change', { bubbles: true });
            tanda.add(ulang);
            input.dispatchEvent(ulang);
        }
    },
    true,
);
