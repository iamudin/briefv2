
import L from 'leaflet';
import QRCode from 'qrcode';
import './kompres-gambar';
window.L = L;
window.QRCode = QRCode; // QR pairing WhatsApp gateway (Admin → WhatsApp)

/**
 * Ambil lokasi sekali (saat SIAP / melapor). Tidak ada pelacakan terus-menerus.
 * Catatan: browser hanya memberi lokasi di HTTPS atau localhost.
 */
window.briefLokasi = () => ({
    status: 'idle', // idle | mencari | ok | gagal
    lat: null,
    lng: null,
    akurasi: null,
    pesan: '',
    ambil() {
        return new Promise((resolve) => {
            if (!('geolocation' in navigator) || !window.isSecureContext) {
                this.status = 'gagal';
                this.pesan = 'Lokasi tidak tersedia di koneksi ini (butuh HTTPS).';
                return resolve(null);
            }
            this.status = 'mencari';
            navigator.geolocation.getCurrentPosition(
                (p) => {
                    this.lat = p.coords.latitude;
                    this.lng = p.coords.longitude;
                    this.akurasi = Math.round(p.coords.accuracy);
                    this.status = 'ok';
                    resolve({ lat: this.lat, lng: this.lng, akurasi: this.akurasi });
                },
                (e) => {
                    this.status = 'gagal';
                    this.pesan = e.code === 1 ? 'Izin lokasi ditolak. Aktifkan izin lokasi untuk BRIEF.' : 'Lokasi belum terbaca. Coba lagi di area terbuka.';
                    resolve(null);
                },
                { enableHighAccuracy: true, timeout: 12000, maximumAge: 0 },
            );
        });
    },
});

/** Status laci menu (HP). Disimpan di store global agar tetap berfungsi setelah wire:navigate. */
document.addEventListener('alpine:init', () => {
    window.Alpine.store('nav', { open: false });
});
document.addEventListener('livewire:navigated', () => {
    if (window.Alpine?.store('nav')) window.Alpine.store('nav').open = false;
});
