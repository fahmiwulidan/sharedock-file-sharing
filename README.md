<div align="center">

  <h1>ShareDock - Instant File Sharing</h1>
  <p><b>Aplikasi Berbagi File Real-Time Antar Perangkat &amp; Tautan/QR Code Sementara</b></p>

  [![PHP](https://img.shields.io/badge/PHP-777BB4?style=for-the-badge&logo=php&logoColor=white)](https://www.php.net/)
  [![HTML5](https://img.shields.io/badge/HTML5-E34F26?style=for-the-badge&logo=html5&logoColor=white)](https://developer.mozilla.org/en-US/docs/Web/HTML)
  [![CSS3](https://img.shields.io/badge/CSS3-1572B6?style=for-the-badge&logo=css3&logoColor=white)](https://developer.mozilla.org/en-US/docs/Web/CSS)
  [![JavaScript](https://img.shields.io/badge/JavaScript-F7DF1E?style=for-the-badge&logo=javascript&logoColor=black)](https://developer.mozilla.org/en-US/docs/Web/JavaScript)
  [![Apache](https://img.shields.io/badge/Apache-D22128?style=for-the-badge&logo=apache&logoColor=white)](https://httpd.apache.org/)
  [![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg?style=for-the-badge)](./LICENSE)

  <br />

  [Cara Menjalankan](https://github.com/fahmiwulidan/sharedock-file-sharing#cara-menjalankan-di-lokal) •
  [Laporkan Bug](https://github.com/fahmiwulidan/sharedock-file-sharing/issues) •
  [Minta Fitur](https://github.com/fahmiwulidan/sharedock-file-sharing/issues)

</div>

---

## Ringkasan Proyek

**ShareDock** adalah aplikasi web berbagi file instan yang memudahkan pengiriman berkas secara langsung antar perangkat (*Nearby Devices / Live Radar*) maupun melalui tautan unduhan dan QR Code yang aktif selama 24 jam. Sistem dirancang ringan tanpa ketergantungan database eksternal karena menggunakan penyimpanan *flat-file* JSON yang dilengkapi proteksi `.htaccess`, *rate limiting*, serta pembersihan file kedaluwarsa secara otomatis.

> [!NOTE]
> Proyek ini dibangun dengan **Native PHP** dan **Vanilla Frontend Stack** (HTML, CSS, JS), serta mendukung 3 bahasa sekaligus: **Inggris (`en`)**, **Indonesia (`id`)**, dan **Mandarin (`zh`)**.

---

## Teknologi Utama

| Layer | Teknologi | Deskripsi |
| :--- | :--- | :--- |
| **Backend** | PHP (Native) | API unggah/unduh, registrasi perangkat, signaling, relay, & pembersihan otomatis |
| **Real-Time** | SSE & Polling | Pembaruan status perangkat *online* secara langsung (`sse.php` & `poll.php`) |
| **Storage** | Flat-File JSON | Penyimpanan metadata perangkat, sinyal, relay, tautan, dan *rate limit* tanpa database SQL |
| **Structure & Styling** | HTML5 & CSS3 | Antarmuka modern dengan radar perangkat, *drag-and-drop*, & tata letak responsif |
| **Interactivity** | JavaScript (ES6+) | Logika interaksi UI, deteksi perangkat, dan pengelolaan tautan aktif |
| **Web Server** | Apache (`.htaccess`) | Proteksi akses langsung ke folder `data/`, `relay/`, dan `uploads/` |

---

## Fitur Unggulan

- **Live Radar (Nearby Devices)** — Deteksi perangkat aktif secara real-time lengkap dengan indikator status *Live*, jumlah perangkat *online*, dan opsi ubah nama perangkat.
- **Kirim via Link & QR Code** — Unggah file dengan antarmuka *drag-and-drop* (maksimal 200 MB per file) untuk membuat tautan berbagi dan QR Code instan.
- **Kedaluwarsa & Pembersihan Otomatis** — File dan tautan aktif berlaku selama 24 jam dan dibersihkan secara berkala melalui skrip `cleanup.php`.
- **Manajemen Tautan Aktif & Multi-Unduhan** — Daftar tautan yang dibuat di perangkat (*Your Active Links*), halaman pratinjau (`view.php`), unduh satuan/semua (`download.php` & `download_all.php`), serta hapus tautan (`delete.php`).
- **Dukungan Multi-Bahasa (i18n)** — Beralih bahasa dengan cepat antara English (`EN`), Bahasa Indonesia (`ID`), dan 中文 (`ZH`).
- **Keamanan & Stabilitas Dasar** — Dilengkapi pembatasan permintaan (`ratelimits.json`), proteksi direktori dengan `.htaccess`, serta mekanisme `relay.php` untuk jalur transfer alternatif.

---

## Struktur Direktori

```text
sharedock-file-sharing/
├── assets/
│   ├── css/              # Styling antarmuka & tata letak responsif
│   └── js/               # Logika interaktif UI, radar, & unggahan
├── data/
│   ├── .htaccess         # Proteksi akses langsung ke file JSON
│   ├── .last_cleanup     # Penanda waktu cleanup otomatis terakhir
│   ├── peers.json        # Daftar perangkat aktif
│   ├── ratelimits.json   # Catatan rate limiting
│   ├── relay.json        # Antrean & status transfer relay
│   ├── shares.json       # Metadata file & tautan berbagi
│   └── signals.json      # Pertukaran sinyal antar perangkat
├── lang/
│   ├── en.php            # Terjemahan bahasa Inggris
│   ├── id.php            # Terjemahan bahasa Indonesia
│   └── zh.php            # Terjemahan bahasa Mandarin
├── relay/
│   └── .htaccess         # Proteksi direktori relay
├── uploads/
│   └── .htaccess         # Proteksi direktori unggahan
├── cleanup.php           # Pembersihan otomatis file kedaluwarsa (24 jam)
├── config.php            # Konfigurasi utama aplikasi
├── delete.php            # Penghapusan file & tautan
├── download.php          # Unduh file satuan
├── download_all.php      # Unduh seluruh file sekaligus
├── helpers.php           # Fungsi pembantu backend
├── index.php             # Halaman utama aplikasi ShareDock
├── poll.php              # Endpoint polling status real-time
├── register.php          # Registrasi & heartbeat perangkat
├── relay.php             # Endpoint fallback transfer via relay
├── signal.php            # Endpoint signaling antar perangkat
├── sse.php               # Endpoint Server-Sent Events (SSE)
├── upload.php            # Endpoint unggah file (Link & QR)
├── view.php              # Halaman akses tautan berbagi
└── README.md             # Dokumentasi utama repositori
```

---

<div align="center">
  <sub>Dikembangkan dengan ❤️ oleh <a href="https://github.com/fahmiwulidan">Fahmi Wulidan</a></sub>
</div>
