# Serah terima optimasi analitik Livemart

Status per 11 Desember 2026. Target adalah 23 laporan di bawah 1 detik pada volume jutaan baris. Pengukuran berikut menggunakan database lokal `liefmart_dev` dan waktu controller hingga render Blade. Waktu jaringan, middleware, dan browser belum termasuk. Angka dari rentang berbeda tidak dapat dibandingkan langsung.

## Hasil yang sudah diukur

| Laporan | Rentang dan volume | Waktu lokal |
|---|---|---:|
| Sales Detail | 4 Des 2025–3 Des 2026, 86.686 order | 0,84–1,04 dtk, 4 dari 5 di bawah 1 dtk |
| Sales by Platform | Sama, 86.686 order | 0,72–0,78 dtk |
| Sales Export Mapped | Sama, 88.254 order | 0,85–1,03 dtk, 2 dari 3 di bawah 1 dtk |
| Sales by Day of Week | Sama, 7 grup | 0,93–1,15 dtk, 4 dari 5 di bawah 1 dtk |
| Sales by Date Number | Sama, 31 grup dan 13 bulan kalender | Median 1,085 → 1,034 dtk, 5 → 3 query, HTML identik |
| Monthly Summary | Sama, 88.254 order masukan dan 66.881 lolos filter | Baseline 17,13–17,69 → 14,25–14,47 dtk, 150,5 → 124,5 MB, agregat dan HTML identik |
| Master Product | 1–7 Agu 2026, 3.877 hasil | 5,59–7,64 → 0,56–0,70 dtk, HTML dan count identik |
| Master Product Special | Sama, 3.877 hasil | 3,96–4,62 → 0,91–0,92 dtk, HTML dan count identik |
| Internal Product Sales | Rentang tahunan di atas, 887 grup | 2,03–2,46 dtk |
| Sales by Platform Product | 1 Agu–30 Okt 2026, 15.251 hasil | 3,18–3,60 dtk. Kandidat lebih cepat mengubah hasil pagination saat revenue seri dan dibatalkan |
| Unpaid Orders | Rentang tahunan di atas, 1.959 hasil | Perbandingan langsung pada kolom DATE menghasilkan 1,91–4,93 dtk vs 3,64–13,38 dtk pada sesi sebelumnya. Count dan HTML sama, variasi masih besar |
| Sales by Status Day | Pengukuran lokal sebelumnya | Sekitar 18 dtk. Aturan penghitungan label ganda masih perlu dipastikan |
| Produk Platform Terlaris / Internal Terlaris | Sampel 7 hari | Sekitar 192 / 263 ms. Pengujian tahunan sebelumnya timeout |

Pengukuran sebelumnya juga mencatat beberapa halaman Finance, Offline dan Stock Analytics di bawah 1 detik pada sampel lokal. Ringkasan historis mencatat 16 dari 23 pada sampel masing-masing. Belum ada run ulang lengkap dengan dataset dan kriteria yang sama untuk seluruh 23 laporan.

## Pekerjaan tersisa

1. Monthly Summary masih didominasi pengambilan model/relasi dan agregasi PHP. Bandingkan jumlah, HPP, urutan bulan dan HTML sebelum menerima perubahan berikutnya.
2. Internal Product masih mematerialisasi sekitar 154 ribu pasangan order–produk. Kandidat indeks lokal sebelumnya mencapai sekitar 1,56 dtk. Rancangan indeks tetap di luar paket deploy: `order_items(platform_product_id, order_id, quantity, price_after_discount)` dengan nama `idx_internal_sales_product_order_cover`. Migrasi belum diterapkan.
3. Platform Product memerlukan optimasi query halaman yang menjaga hasil pagination. Pertahankan aturan pengurutan untuk nilai seri hingga ada keputusan.
4. Unpaid Orders masih didominasi query filter transaksi/retur dan count. Date Number masih didominasi agregat SQL. Status Day memerlukan kejelasan hitungan multi-label sebelum rumus diubah.
5. Lengkapi matriks 23 laporan menggunakan filter representatif, pengukuran HTTP berulang, data staging anonim yang volumenya mendekati jutaan baris, dan versi serta mode SQL yang sesuai produksi. Catat waktu dan kesetaraan hasil sebelum menyatakan target tercapai.
