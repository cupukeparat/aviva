# Kasir Aviva Putra Ndeso

Aplikasi penjualan toko pakan ternak: kasir, stok, stock opname, utang pelanggan, pembelian, utang ke pemasok, biaya dan gaji, pajak masukan dari Coretax, kirim nota dan pengingat utang lewat WhatsApp (Fonnte), serta laporan. Berjalan di browser komputer maupun HP.

Dibuat dengan PHP dan SQLite tanpa pustaka tambahan, jadi bisa dipasang di hosting biasa atau di satu komputer toko.

## Kebutuhan

PHP 8.1 atau lebih baru dengan ekstensi `pdo_sqlite`, `mbstring`, `zip`, dan `simplexml`.

## Mencoba di komputer sendiri

```sh
php -S 0.0.0.0:8080 -t public
```

Buka `http://localhost:8080`. Perangkat lain di jaringan yang sama bisa membuka `http://<alamat-IP-komputer>:8080`.

## Memasang di VPS Ubuntu

Arahkan A record domain ke IP VPS, lalu sebagai root:

```sh
curl -fsSL https://raw.githubusercontent.com/cupukeparat/aviva/HEAD/alat/pasang.sh -o pasang.sh
bash pasang.sh pos.namadomain.com
```

Skrip ini memasang Nginx, PHP, HTTPS, akun admin, dan cadangan harian di `/var/backups/aviva`. Data toko disimpan di `/var/lib/aviva`. Jalankan lagi perintah yang sama untuk memperbarui aplikasi.

Lupa kata sandi admin:

```sh
runuser -u www-data -- env AVIVA_DATA=/var/lib/aviva php /opt/aviva/alat/buat-admin.php admin --ganti
```

## Memasang di hosting

1. Unggah seluruh isi repo ke hosting.
2. Arahkan document root domain ke folder `public`. Di Apache/cPanel, `.htaccess` sudah mengarahkannya jika document root tidak bisa diubah. Di Nginx, document root **wajib** ke `public`, karena folder `data` tidak boleh bisa diunduh.
3. Pastikan folder `data` bisa ditulis oleh PHP.
4. Pakai HTTPS.
5. Segera buka alamatnya dan buat akun admin. Orang pertama yang membuka aplikasi baru akan menjadi admin.

## Mengimpor dari Accurate

Di **Pengaturan > Impor dari Accurate**, pilih sekaligus berkas `.xlsx` ini:

- Daftar Barang, Daftar Pelanggan, Daftar Pemasok (wajib)
- Rincian Penjualan per Pelanggan dan Rincian Pembelian per Pemasok (boleh lebih dari satu)

Tekan **Periksa berkas** untuk melihat hasilnya dulu, lalu **Simpan data ini**. Impor bisa diulang selama belum ada transaksi di aplikasi, dan selalu mengganti impor sebelumnya.

- Laporan rincian Accurate hanya memuat total per faktur, jadi barang terlaris baru dihitung untuk nota yang dibuat di aplikasi ini.
- Laba kotor: untuk data Accurate memakai margin seluruh buku lama, dengan modal terjual = stok awal + pembelian - stok akhir (nilai stok diisi di Laporan, tombol Ubah nilai stok); untuk nota baru = penjualan dikurangi modal barang yang terjual.
- Faktur yang tercatat di dua buku (pelanggan, tanggal, dan nilai sama) dihitung sekali. Yang masih terutang tetap dimasukkan dan ditandai untuk diperiksa.
- Tagihan terbuka tanpa faktur di rincian dicatat sebagai saldo lama: masuk utang, tidak masuk omzet.

## Asisten AI (Hermes)

Folder `hermes/aviva-pajak` berisi petunjuk kerja untuk Hermes Agent: membaca faktur pajak yang belum cocok, lalu mengirim saran pasangan dan catatan. Orang di toko yang menyetujui saran di menu Pajak masukan. Pasang Hermes di server lain, jangan di server kasir.

1. Di aplikasi, buka Pengaturan > Asisten AI (Hermes), lalu Buat kunci. Kunci hanya tampil sekali.
2. Di server Hermes, isi `AVIVA_URL` dan `AVIVA_KUNCI` di `~/.hermes/.env`.
3. Salin folder `aviva-pajak` ke `~/.hermes/skills/`.
4. Cek sekali jalan: pasang `hermes/cek-pajak` di `/usr/local/bin`, lalu ketik `cek-pajak`.
5. Supaya tombol Cek dengan AI di Pajak masukan berfungsi: pasang `hermes/penjaga.py` di `/usr/local/lib/aviva/` dan `hermes/aviva-penjaga.service` di `/etc/systemd/system/`, lalu `systemctl enable --now aviva-penjaga`.
6. Jadwalkan: `hermes cron create "0 7 * * *" "Jalankan pencocokan faktur pajak Aviva" --skill aviva-pajak --timezone Asia/Jakarta --deliver local`. Gateway Hermes harus menyala.

### Scan struk

Menu Scan struk menerima foto struk, lalu penjaga yang sama meminta Hermes membacanya (tanpa terminal, berkas, atau web). Hasilnya hanya mengisi formulir; baru menjadi biaya setelah disetujui pengguna yang diberi menu itu. Fotonya disimpan di basis data sebagai dokumen pendukung biaya. Gaji tidak bisa dicatat lewat struk. Foto dikirim ke penyedia AI yang dipakai Hermes.

### Pesanan WA

Pesan yang masuk ke nomor toko diteruskan Fonnte ke `api.php?r=wa-masuk` (alamat lengkap dengan kuncinya dibuat di Pengaturan). Hermes membacanya menjadi draf; operator memeriksa di menu Pesanan WA, lalu menyimpan notanya di Kasir. Yang dikirim ke AI hanya isi pesan dan daftar nama barang. Kalimat balasan diambil dari Pengaturan, status kosong dari stok aplikasi, dan balasan otomatis mati sampai admin menyalakannya. Barang dengan stok nol yang belum pernah dicatat tidak dijawab kosong.

### Log AI

Menu Log AI (khusus admin) menampilkan tiap pekerjaan Hermes, jumlah tokennya, dan sisa jatah langganan. Penjaga membacanya dari `~/.hermes/state.db` dan `hermes usage --json`. Yang dikirim hanya waktu, hasil, ringkasan, dan angka token; kunci serta deretan acak panjang disamarkan.

## Data toko

Semua data ada di `data/aviva.sqlite` dan **tidak pernah ikut ke GitHub**. Unduh cadangan rutin lewat **Pengaturan > Cadangan data**. Untuk memulihkan, matikan aplikasi, pindahkan semua berkas `data/aviva.sqlite*` ke tempat lain, lalu salin berkas cadangan menjadi `data/aviva.sqlite`.

## Uji

```sh
php tests/uji.php
```
