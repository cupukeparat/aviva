<?php
declare(strict_types=1);

const METODE = ['tunai', 'transfer', 'qris'];

function sekarang(): string { return date('Y-m-d H:i:s'); }
function teks(array $d, string $k, int $maks = 200): string
{
    $v = $d[$k] ?? '';
    return is_scalar($v) ? mb_substr(trim((string) $v), 0, $maks) : '';
}
function rupiah_masuk(array $d, string $k, string $label): int
{
    $v = $d[$k] ?? 0;
    if ($v === '' || $v === null) $v = 0;
    if (!is_numeric($v) || $v < 0 || $v > 1e12) throw new Galat("$label tidak valid.");
    return (int) round((float) $v);
}
function jumlah_masuk(array $d, string $k, string $label, bool $bolehNol = false): float
{
    $v = $d[$k] ?? 0;
    if ($v === '' || $v === null) $v = 0;
    if (!is_numeric($v) || $v > 1e9) throw new Galat("$label tidak valid.");
    $v = round((float) $v, 3);
    if ($v < 0 || (!$bolehNol && $v == 0)) throw new Galat("$label harus lebih dari nol.");
    return $v;
}
function metode(array $d): string
{
    $m = $d['metode'] ?? 'tunai';
    if (!in_array($m, METODE, true)) throw new Galat('Cara bayar tidak dikenal.');
    return $m;
}
function kunci_klien(array $d): ?string { return teks($d, 'klien_id', 64) ?: null; }
function setelan(): array { return array_column(semua('SELECT * FROM setelan'), 'nilai', 'kunci') + ['pajak_hari' => '10', 'tempo_hari' => '30', 'pesan_tagih' => PESAN_TAGIH]; }

/** Logo dikirim browser sudah diperkecil, PNG atau JPEG. Kosong berarti kembali ke logo bawaan. */
function simpan_logo(mixed $s): string
{
    if (!is_string($s)) throw new Galat('Logo tidak terbaca. Pilih gambar lain.');
    return transaksi(function () use ($s) {
        q("DELETE FROM gambar WHERE kunci='logo'");
        q("DELETE FROM setelan WHERE kunci='logo'");
        if ($s === '') return '';
        $isi = preg_match('#^data:image/(?:png|jpeg);base64,([A-Za-z0-9+/=]+)$#', $s, $m) ? (string) base64_decode($m[1], true) : '';
        $u = $isi === '' ? false : @getimagesizefromstring($isi);
        if (!$u || !in_array($u[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) throw new Galat('Logo tidak terbaca. Pilih gambar lain.');
        if (strlen($isi) > 1_000_000 || max($u[0], $u[1]) > 1200) throw new Galat('Logo terlalu besar.');
        $t = substr(hash('sha256', $isi), 0, 12);
        $p = db()->prepare("INSERT INTO gambar(kunci,isi,tipe) VALUES('logo',?,?)");
        $p->bindValue(1, $isi, PDO::PARAM_LOB);
        $p->bindValue(2, $u[2] === IMAGETYPE_PNG ? 'image/png' : 'image/jpeg');
        $p->execute();
        q("INSERT INTO setelan VALUES('logo',?)", [$t]);
        return $t;
    });
}

/* ---------- Produk & stok ---------- */

function daftar_produk(bool $admin): array
{
    $sat = [];
    foreach (semua('SELECT * FROM satuan_jual ORDER BY isi DESC,id') as $s) $sat[$s['produk_id']][] = $s;
    $r = semua('SELECT * FROM produk WHERE aktif=1 ORDER BY nama');
    foreach ($r as &$p) {
        $p['satuan_jual'] = $sat[$p['id']] ?? [];
        if (!$admin) unset($p['modal']);
    }
    return $r;
}

function catat_mutasi(int $produk, string $jenis, float $qty, string $catatan, ?int $user, ?string $klien = null): void
{
    q('UPDATE produk SET stok=ROUND(stok+?,3) WHERE id=?', [$qty, $produk]);
    q('INSERT INTO mutasi(produk_id,waktu,jenis,qty,sisa,catatan,pengguna_id,klien_id)
       VALUES(?,?,?,?,(SELECT stok FROM produk WHERE id=?),?,?,?)',
        [$produk, sekarang(), $jenis, $qty, $produk, $catatan, $user, $klien]);
}

function simpan_produk(array $d, int $user): int
{
    $nama = teks($d, 'nama');
    if ($nama === '') throw new Galat('Nama produk wajib diisi.');
    $kode = teks($d, 'kode', 50) ?: null;
    $satuan = teks($d, 'satuan', 20) ?: 'KG';
    $id = (int) ($d['id'] ?? 0);
    $jual = [];
    foreach ((array) ($d['satuan_jual'] ?? []) as $s) {
        $n = teks((array) $s, 'nama', 20);
        if ($n === '') throw new Galat('Nama satuan jual wajib diisi.');
        if (isset($jual[mb_strtolower($n)])) throw new Galat("Satuan \"$n\" tertulis dua kali.");
        $jual[mb_strtolower($n)] = [$n, jumlah_masuk($s, 'isi', "Isi satuan $n"), rupiah_masuk($s, 'harga', "Harga $n")];
    }
    if (!$jual) throw new Galat('Isi minimal satu satuan jual dan harganya.');
    return transaksi(function () use ($d, $nama, $kode, $satuan, $id, $jual, $user) {
        if ($kode && nilai('SELECT 1 FROM produk WHERE kode=? AND id<>?', [$kode, $id])) throw new Galat('Kode produk sudah dipakai.');
        if (nilai('SELECT 1 FROM produk WHERE nama=? AND id<>? AND aktif=1', [$nama, $id])) throw new Galat('Nama produk sudah ada.');
        $isi = [$kode, $nama, teks($d, 'kategori', 60), $satuan, empty($d['jasa']) ? 0 : 1, jumlah_masuk($d, 'stok_min', 'Stok minimum', true)];
        if ($id) {
            if (!nilai('SELECT 1 FROM produk WHERE id=?', [$id])) throw new Galat('Produk tidak ditemukan.');
            q('UPDATE produk SET kode=?,nama=?,kategori=?,satuan=?,jasa=?,stok_min=? WHERE id=?', [...$isi, $id]);
            if (isset($d['modal'])) q('UPDATE produk SET modal=? WHERE id=?', [(float) rupiah_masuk($d, 'modal', 'Harga modal'), $id]);
        } else {
            $modal = rupiah_masuk($d, 'modal', 'Harga modal');
            $id = sisip('INSERT INTO produk(kode,nama,kategori,satuan,jasa,stok_min,modal) VALUES(?,?,?,?,?,?,?)', [...$isi, $modal]);
            $stok = jumlah_masuk($d, 'stok', 'Stok awal', true);
            if ($stok > 0 && empty($d['jasa'])) catat_mutasi($id, 'awal', $stok, 'Stok awal', $user);
        }
        if (isset($d['hewan'])) q('UPDATE produk SET hewan=? WHERE id=?', [rapikan_hewan(teks($d, 'hewan', 100)), $id]);
        q('DELETE FROM satuan_jual WHERE produk_id=?', [$id]);
        foreach ($jual as $j) q('INSERT INTO satuan_jual(produk_id,nama,isi,harga) VALUES(?,?,?,?)', [$id, ...$j]);
        return $id;
    });
}

/** "ayam, Bebek,ayam" menjadi "Ayam, Bebek". */
function rapikan_hewan(string $s): string
{
    $r = [];
    foreach (explode(',', $s) as $x) if (($x = trim(preg_replace('/\s+/', ' ', $x))) !== '') $r[mb_strtolower($x)] = mb_strtoupper(mb_substr($x, 0, 1)) . mb_strtolower(mb_substr($x, 1));
    return implode(', ', $r);
}

/** Peruntukan banyak barang sekaligus; isi = [id produk => hewan]. */
function simpan_peruntukan(array $d): int
{
    return transaksi(function () use ($d) {
        $n = 0;
        foreach (array_slice(is_array($d['isi'] ?? null) ? $d['isi'] : [], 0, 2000, true) as $id => $v) $n += q('UPDATE produk SET hewan=? WHERE id=? AND hewan<>?', [$h = rapikan_hewan(is_string($v) ? mb_substr($v, 0, 100) : ''), (int) $id, $h])->rowCount();
        return $n;
    });
}

/** jenis: keluar (rusak/pakai sendiri), opname (samakan dengan hitungan fisik). Barang masuk lewat pembelian. */
function ubah_stok(array $d, int $user): void
{
    transaksi(function () use ($d, $user) {
        $klien = kunci_klien($d);
        if ($klien && nilai('SELECT 1 FROM mutasi WHERE klien_id=?', [$klien])) return;
        $p = satu('SELECT * FROM produk WHERE id=? AND aktif=1 AND jasa=0', [(int) ($d['produk_id'] ?? 0)]);
        if (!$p) throw new Galat('Produk tidak ditemukan.');
        $jenis = $d['jenis'] ?? '';
        $isi = jumlah_masuk(['isi' => $d['isi'] ?? 1], 'isi', 'Isi satuan');
        $qty = round(jumlah_masuk($d, 'qty', 'Jumlah', $jenis === 'opname') * $isi, 3);
        if ($jenis === 'keluar') {
            if ($qty > $p['stok']) throw new Galat('Jumlah melebihi stok yang ada.');
            $ubah = -$qty;
        } elseif ($jenis === 'opname') $ubah = round($qty - $p['stok'], 3);
        else throw new Galat('Jenis perubahan stok tidak dikenal.');
        catat_mutasi($p['id'], $jenis, $ubah, teks($d, 'catatan'), $user, $klien);
    });
}

/**
 * Simpan stock opname. Tiap baris membawa stok tercatat saat barang dihitung. Yang diterapkan adalah selisihnya,
 * sehingga penjualan antara waktu menghitung dan menyimpan tidak ikut terhapus.
 */
function simpan_opname(array $d, int $user): int
{
    return transaksi(function () use ($d, $user) {
        $klien = kunci_klien($d);
        if ($klien && ($ada = nilai('SELECT id FROM opname WHERE klien_id=?', [$klien]))) return (int) $ada;
        $baris = array_values((array) ($d['item'] ?? []));
        if (!$baris) throw new Galat('Belum ada barang yang dihitung.');
        $nomor = nomor_baru('opname', 'SO');
        $id = sisip('INSERT INTO opname(nomor,waktu,catatan,pengguna_id,klien_id) VALUES(?,?,?,?,?)', [$nomor, sekarang(), teks($d, 'catatan'), $user, $klien]);
        $sudah = [];
        foreach ($baris as $b) {
            $b = (array) $b;
            $p = satu('SELECT * FROM produk WHERE id=? AND aktif=1 AND jasa=0', [(int) ($b['produk_id'] ?? 0)]);
            if (!$p) throw new Galat('Ada barang yang sudah dihapus. Muat ulang halaman lalu periksa lagi.');
            if (isset($sudah[$p['id']])) throw new Galat("{$p['nama']} tercatat dua kali.");
            $sudah[$p['id']] = true;
            $fisik = round(jumlah_masuk($b, 'fisik', "Hitungan {$p['nama']}", true), 3);
            if (!is_numeric($b['tercatat'] ?? null)) throw new Galat("Stok tercatat {$p['nama']} tidak terbaca.");
            $tercatat = round((float) $b['tercatat'], 3);
            $selisih = round($fisik - $tercatat, 3);
            q('INSERT INTO opname_item(opname_id,produk_id,nama,satuan,tercatat,fisik,selisih,modal) VALUES(?,?,?,?,?,?,?,?)',
                [$id, $p['id'], $p['nama'], $p['satuan'], $tercatat, $fisik, $selisih, $p['modal']]);
            if ($selisih != 0) catat_mutasi($p['id'], 'opname', $selisih, $nomor, $user);
        }
        return $id;
    });
}
function daftar_opname(): array
{
    return semua('SELECT o.id,o.nomor,o.waktu,o.catatan,u.nama AS oleh,COUNT(i.id) AS barang,SUM(i.selisih<>0) AS beda,ROUND(SUM(i.selisih*i.modal)) AS nilai
        FROM opname o JOIN opname_item i ON i.opname_id=o.id LEFT JOIN pengguna u ON u.id=o.pengguna_id GROUP BY o.id ORDER BY o.id DESC LIMIT 50');
}
function detail_opname(int $id): array
{
    $o = satu('SELECT o.*,u.nama AS oleh FROM opname o LEFT JOIN pengguna u ON u.id=o.pengguna_id WHERE o.id=?', [$id]);
    if (!$o) throw new Galat('Stock opname tidak ditemukan.');
    return $o + ['item' => semua('SELECT * FROM opname_item WHERE opname_id=? ORDER BY ABS(selisih*modal) DESC,nama', [$id])];
}

/** Nomor berurut per hari, misalnya AP-270101-001. */
function nomor_baru(string $tabel, string $awalan): string
{
    $awalan .= '-' . date('ymd') . '-';
    $n = (int) nilai("SELECT COUNT(*) FROM $tabel WHERE nomor LIKE ?", [$awalan . '%']);
    do { $nomor = $awalan . str_pad((string) ++$n, 3, '0', STR_PAD_LEFT); } while (nilai("SELECT 1 FROM $tabel WHERE nomor=?", [$nomor]));
    return $nomor;
}

function satuan_aktif(array $b): array
{
    $s = satu('SELECT s.*,p.nama AS produk,p.modal,p.stok,p.jasa,p.satuan AS dasar FROM satuan_jual s
               JOIN produk p ON p.id=s.produk_id WHERE s.id=? AND p.aktif=1', [(int) ($b['satuan_id'] ?? 0)]);
    if (!$s) throw new Galat('Ada barang yang baru diubah. Muat ulang halaman lalu ulangi.');
    return $s;
}

/* ---------- Penjualan ---------- */

function buat_penjualan(array $d, int $user): int
{
    return transaksi(function () use ($d, $user) {
        $klien = kunci_klien($d);
        // Tombol tertekan dua kali / koneksi diulang: kembalikan nota yang sama.
        if ($klien && ($ada = nilai('SELECT id FROM penjualan WHERE klien_id=?', [$klien]))) return (int) $ada;
        $baris = (array) ($d['item'] ?? []);
        if (!$baris) throw new Galat('Keranjang masih kosong.');
        $minus = nilai("SELECT nilai FROM setelan WHERE kunci='stok_minus'") === '1';
        $pakai = $item = [];
        $subtotal = 0;
        foreach ($baris as $b) {
            $s = satuan_aktif($b);
            // Harga bisa berbeda tiap pelanggan, jadi harga di nota mengikuti yang diketik kasir.
            $harga = rupiah_masuk($b, 'harga', "Harga {$s['produk']}");
            if ($harga <= 0) throw new Galat("Harga {$s['produk']} belum diisi.");
            $qty = jumlah_masuk($b, 'qty', "Jumlah {$s['produk']}");
            $pid = $s['produk_id'];
            $pakai[$pid] = round(($pakai[$pid] ?? 0) + $qty * $s['isi'], 3);
            if (!$s['jasa'] && !$minus && $pakai[$pid] > $s['stok']) {
                throw new Galat("Stok {$s['produk']} tidak cukup. Sisa " . angka($s['stok']) . " {$s['dasar']}.");
            }
            $jumlah = (int) round($qty * $harga);
            $subtotal += $jumlah;
            $modal = $s['modal'] > 0 ? (int) round($qty * $s['isi'] * $s['modal']) : null;
            $item[] = [$pid, $s['produk'], $s['nama'], $s['isi'], $qty, $harga, $jumlah, $modal];
        }
        $diskon = rupiah_masuk($d, 'diskon', 'Diskon');
        if ($diskon > $subtotal) throw new Galat('Diskon melebihi total belanja.');
        $total = $subtotal - $diskon;
        $uang = rupiah_masuk($d, 'uang', 'Uang dibayar');
        $metode = metode($d);
        $plg = (int) ($d['pelanggan_id'] ?? 0) ?: null;
        if ($plg && !nilai('SELECT 1 FROM pelanggan WHERE id=? AND aktif=1', [$plg])) throw new Galat('Pelanggan tidak ditemukan.');
        if ($uang < $total && !$plg) throw new Galat('Uang kurang. Pilih pelanggan dulu jika sisanya dicatat sebagai utang.');
        if ($uang > $total && $metode !== 'tunai') throw new Galat('Pembayaran non-tunai tidak boleh melebihi total.');

        $nomor = nomor_baru('penjualan', 'AP');
        $dibayar = min($uang, $total);
        $id = sisip('INSERT INTO penjualan(nomor,waktu,pengguna_id,pelanggan_id,subtotal,diskon,total,uang,dibayar,sisa,metode,catatan,klien_id)
                     VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$nomor, sekarang(), $user, $plg, $subtotal, $diskon, $total, $uang, $dibayar, $total - $dibayar, $metode, teks($d, 'catatan'), $klien]);
        foreach ($item as $i) {
            q('INSERT INTO penjualan_item(penjualan_id,produk_id,nama,satuan,isi,qty,harga,jumlah,modal) VALUES(?,?,?,?,?,?,?,?,?)', [$id, ...$i]);
        }
        foreach ($pakai as $pid => $qty) gerak_barang($pid, 'jual', -$qty, $nomor, $user);
        if (!empty($d['surat_jalan'])) tulis_surat_jalan($id, (array) $d['surat_jalan'], $user);
        if (!empty($d['pesanan'])) tutup_pesanan((array) $d['pesanan'], $id, $plg, $user);
        return $id;
    });
}

/** Satu nota paling banyak punya satu surat jalan. Jika sudah ada, isinya diperbarui dan nomornya tetap. */
function tulis_surat_jalan(int $nota, array $d, int $user): void
{
    $j = satu('SELECT batal FROM penjualan WHERE id=?', [$nota]) ?? throw new Galat('Nota tidak ditemukan.');
    if ($j['batal']) throw new Galat('Nota ini sudah dibatalkan.');
    if (!nilai('SELECT 1 FROM penjualan_item i JOIN produk p ON p.id=i.produk_id WHERE i.penjualan_id=? AND p.jasa=0', [$nota])) throw new Galat('Nota ini tidak memuat barang untuk dikirim.');
    [$sid, $sopir] = sopir_surat_jalan($d, $nota);
    $isi = [teks($d, 'penerima'), teks($d, 'alamat', 300), teks($d, 'hp', 60), $sopir, $sid, mb_strtoupper(teks($d, 'kendaraan', 30))];
    if ($isi[0] === '') throw new Galat('Isi nama penerima di surat jalan.');
    if ($id = nilai('SELECT id FROM surat_jalan WHERE penjualan_id=?', [$nota])) q('UPDATE surat_jalan SET penerima=?,alamat=?,hp=?,sopir=?,sopir_id=?,kendaraan=? WHERE id=?', [...$isi, $id]);
    else q('INSERT INTO surat_jalan(penerima,alamat,hp,sopir,sopir_id,kendaraan,penjualan_id,nomor,waktu,pengguna_id) VALUES(?,?,?,?,?,?,?,?,?,?)', [...$isi, $nota, nomor_baru('surat_jalan', 'SJ'), sekarang(), $user]);
}

function angka(float $n): string { return rtrim(rtrim(number_format($n, 3, ',', '.'), '0'), ','); }

function nota(int $id, bool $admin): array
{
    $n = satu('SELECT j.*,g.nama AS pelanggan,g.hp AS pelanggan_hp,g.alamat AS pelanggan_alamat,u.nama AS kasir FROM penjualan j
        LEFT JOIN pelanggan g ON g.id=j.pelanggan_id LEFT JOIN pengguna u ON u.id=j.pengguna_id WHERE j.id=?', [$id]);
    if (!$n) throw new Galat('Nota tidak ditemukan.');
    $n['item'] = semua('SELECT i.*,p.jasa,p.kode,p.satuan AS dasar FROM penjualan_item i JOIN produk p ON p.id=i.produk_id WHERE i.penjualan_id=? ORDER BY i.id', [$id]);
    $n['surat_jalan'] = satu('SELECT nomor,waktu,penerima,alamat,hp,sopir,sopir_id,kendaraan FROM surat_jalan WHERE penjualan_id=?', [$id]);
    if (!$admin) foreach ($n['item'] as &$i) unset($i['modal']);
    return $n;
}

/** Seperti catat_mutasi, tetapi jasa (ongkir, vaksin) tidak punya stok. */
function gerak_barang(int $produk, string $jenis, float $qty, string $ket, int $user): void
{
    if (!nilai('SELECT jasa FROM produk WHERE id=?', [$produk])) catat_mutasi($produk, $jenis, $qty, $ket, $user);
}

/** Harga terakhir yang diberikan ke pelanggan ini, per barang dan satuan. */
function harga_terakhir(int $pelanggan): array
{
    return semua('SELECT i.produk_id,i.satuan,i.harga,MAX(j.id) AS nota FROM penjualan_item i JOIN penjualan j ON j.id=i.penjualan_id
        WHERE j.pelanggan_id=? AND j.batal=0 GROUP BY i.produk_id,i.satuan', [$pelanggan]);
}

/* ---------- Pembelian ---------- */

/** Modal rata-rata tertimbang. Stok kosong/minus atau belum bermodal memakai harga beli terbaru. */
function modal_setelah_beli(array $p, float $qty, int $biaya): float
{
    $lama = $p['modal'] > 0 ? max(0, $p['stok']) : 0;
    return round(($lama * $p['modal'] + $biaya) / ($lama + $qty), 4);
}

function buat_pembelian(array $d, int $user): int
{
    return transaksi(function () use ($d, $user) {
        $klien = kunci_klien($d);
        if ($klien && ($ada = nilai('SELECT id FROM pembelian WHERE klien_id=?', [$klien]))) return (int) $ada;
        $pms = (int) ($d['pemasok_id'] ?? 0);
        if (!nilai('SELECT 1 FROM pemasok WHERE id=? AND aktif=1', [$pms])) throw new Galat('Pilih pemasok dulu.');
        $baris = (array) ($d['item'] ?? []);
        if (!$baris) throw new Galat('Belum ada barang yang dibeli.');
        $nomor = nomor_baru('pembelian', 'PB');
        $total = 0;
        $item = [];
        foreach ($baris as $b) {
            $s = satuan_aktif((array) $b);
            $qty = jumlah_masuk($b, 'qty', "Jumlah {$s['produk']}");
            $harga = rupiah_masuk($b, 'harga', "Harga beli {$s['produk']}");
            if ($harga <= 0) throw new Galat("Harga beli {$s['produk']} belum diisi.");
            $jumlah = (int) round($qty * $harga);
            $total += $jumlah;
            $item[] = [$s['produk_id'], $s['produk'], $s['nama'], $s['isi'], $qty, $harga, $jumlah];
        }
        $dibayar = rupiah_masuk($d, 'dibayar', 'Uang dibayar');
        if ($dibayar > $total) throw new Galat('Uang dibayar melebihi total pembelian.');
        $id = sisip('INSERT INTO pembelian(nomor,faktur,waktu,pengguna_id,pemasok_id,total,dibayar,sisa,metode,catatan,klien_id) VALUES(?,?,?,?,?,?,?,?,?,?,?)',
            [$nomor, teks($d, 'faktur', 60), sekarang(), $user, $pms, $total, $dibayar, $total - $dibayar, metode($d), teks($d, 'catatan'), $klien]);
        foreach ($item as $i) {
            q('INSERT INTO pembelian_item(pembelian_id,produk_id,nama,satuan,isi,qty,harga,jumlah) VALUES(?,?,?,?,?,?,?,?)', [$id, ...$i]);
            $p = satu('SELECT * FROM produk WHERE id=?', [$i[0]]);
            $qty = round($i[3] * $i[4], 3);
            q('UPDATE produk SET modal=? WHERE id=?', [modal_setelah_beli($p, $qty, $i[6]), $i[0]]);
            gerak_barang($i[0], 'beli', $qty, $nomor, $user);
        }
        return $id;
    });
}

function faktur_beli(int $id): array
{
    $n = satu('SELECT b.*,g.nama AS pemasok,u.nama AS petugas FROM pembelian b JOIN pemasok g ON g.id=b.pemasok_id
        LEFT JOIN pengguna u ON u.id=b.pengguna_id WHERE b.id=?', [$id]);
    if (!$n) throw new Galat('Pembelian tidak ditemukan.');
    $n['item'] = semua('SELECT * FROM pembelian_item WHERE pembelian_id=? ORDER BY id', [$id]);
    return $n;
}

/* ---------- Utang dua arah: piutang pelanggan dan hutang ke pemasok ---------- */

const BUKU = ['piutang' => ['penjualan', 'pelanggan'], 'hutang' => ['pembelian', 'pemasok']];

function buku(array $d): array
{
    $a = $d['arah'] ?? '';
    if (!is_string($a) || !isset(BUKU[$a])) throw new Galat('Jenis buku utang tidak dikenal.');
    return [$a, ...BUKU[$a]];
}

function batalkan(array $d, int $user): void
{
    transaksi(function () use ($d, $user) {
        [$arah, $dok] = buku($d);
        $n = satu("SELECT * FROM $dok WHERE id=?", [(int) ($d['id'] ?? 0)]);
        if (!$n) throw new Galat('Nota tidak ditemukan.');
        if ($n['batal']) throw new Galat('Nota ini sudah dibatalkan.');
        $alasan = teks($d, 'alasan');
        if ($alasan === '') throw new Galat('Tulis alasan pembatalan.');
        if (nilai('SELECT 1 FROM alokasi WHERE arah=? AND dok_id=?', [$arah, $n['id']])) throw new Galat('Nota ini sudah menerima cicilan. Hapus pembayarannya dulu.');
        q("UPDATE $dok SET batal=1,sisa=0,batal_waktu=?,batal_oleh=?,batal_alasan=? WHERE id=?", [sekarang(), $user, $alasan, $n['id']]);
        foreach (semua("SELECT produk_id,SUM(qty*isi) AS q,SUM(jumlah) AS nilai FROM {$dok}_item WHERE {$dok}_id=? GROUP BY produk_id", [$n['id']]) as $i) {
            $qty = round((float) $i['q'], 3);
            if ($arah === 'hutang') {
                $p = satu('SELECT * FROM produk WHERE id=?', [$i['produk_id']]);
                if (!$p['jasa'] && $p['stok'] < $qty) throw new Galat("Stok {$p['nama']} dari pembelian ini sudah terpakai, jadi tidak bisa dibatalkan.");
                // Keluarkan lagi nilai pembelian ini dari modal rata-rata.
                $sisa = $p['stok'] - $qty;
                $modal = $sisa > 0 ? ($p['stok'] * $p['modal'] - $i['nilai']) / $sisa : 0;
                if ($modal > 0) q('UPDATE produk SET modal=? WHERE id=?', [round($modal, 4), $p['id']]);
                $qty = -$qty;
            }
            gerak_barang($i['produk_id'], 'batal', $qty, $n['nomor'], $user);
        }
    });
}

function daftar_pihak(string $arah): array
{
    [$dok, $pihak] = BUKU[$arah];
    return semua("SELECT g.id,g.kode,g.nama,g.hp,g.alamat,COALESCE(SUM(d.sisa),0) AS utang,
        MIN(CASE WHEN d.sisa>0 THEN d.waktu END) AS tertua FROM $pihak g
        LEFT JOIN $dok d ON d.{$pihak}_id=g.id AND d.batal=0 WHERE g.aktif=1 GROUP BY g.id ORDER BY g.nama");
}

function simpan_pihak(array $d): int
{
    [$arah, , $pihak] = buku($d);
    $nama = teks($d, 'nama');
    if ($nama === '') throw new Galat("Nama $pihak wajib diisi.");
    $id = (int) ($d['id'] ?? 0);
    if (nilai("SELECT 1 FROM $pihak WHERE nama=? AND id<>? AND aktif=1", [$nama, $id])) throw new Galat("Nama $pihak sudah ada. Tambahkan pembeda, misalnya nama desa.");
    $isi = [$nama, teks($d, 'hp', 30), teks($d, 'alamat')];
    if ($id) q("UPDATE $pihak SET nama=?,hp=?,alamat=? WHERE id=?", [...$isi, $id]);
    else $id = sisip("INSERT INTO $pihak(nama,hp,alamat) VALUES(?,?,?)", $isi);
    return $id;
}

function hapus_pihak(array $d): void
{
    [, $dok, $pihak] = buku($d);
    $id = (int) ($d['id'] ?? 0);
    if (nilai("SELECT SUM(sisa) FROM $dok WHERE {$pihak}_id=? AND batal=0", [$id]) > 0) throw new Galat('Masih ada sisa utang, jadi belum bisa dihapus.');
    q("UPDATE $pihak SET aktif=0 WHERE id=?", [$id]);
}

function detail_pihak(array $d): array
{
    [$arah, $dok, $pihak] = buku($d);
    $id = (int) ($d['id'] ?? 0);
    $g = satu("SELECT * FROM $pihak WHERE id=?", [$id]);
    if (!$g) throw new Galat('Data tidak ditemukan.');
    $g['utang'] = (int) nilai("SELECT COALESCE(SUM(sisa),0) FROM $dok WHERE {$pihak}_id=? AND batal=0", [$id]);
    $g['tagihan'] = semua("SELECT id,nomor,waktu,total,sisa,jenis,catatan FROM $dok WHERE {$pihak}_id=? AND batal=0 AND sisa>0 ORDER BY waktu,id", [$id]);
    $g['lunas'] = semua("SELECT id,nomor,waktu,total,sisa,jenis,catatan FROM $dok WHERE {$pihak}_id=? AND batal=0 AND sisa=0 ORDER BY waktu DESC,id DESC LIMIT 50", [$id]);
    $g['bayar'] = semua('SELECT b.*,u.nama AS oleh FROM bayar b LEFT JOIN pengguna u ON u.id=b.pengguna_id WHERE arah=? AND pihak_id=? ORDER BY b.id DESC LIMIT 50', [$arah, $id]);
    return $g;
}

/** Tanpa dok_id: cicilan menutup nota paling lama lebih dulu. */
function bayar_utang(array $d, int $user): void
{
    transaksi(function () use ($d, $user) {
        [$arah, $dok, $pihak] = buku($d);
        $klien = kunci_klien($d);
        if ($klien && nilai('SELECT 1 FROM bayar WHERE klien_id=?', [$klien])) return;
        $id = (int) ($d['pihak_id'] ?? 0);
        $satu = (int) ($d['dok_id'] ?? 0);
        $nota = semua("SELECT id,sisa FROM $dok WHERE {$pihak}_id=? AND batal=0 AND sisa>0 " . ($satu ? 'AND id=?' : '') . ' ORDER BY waktu,id', $satu ? [$id, $satu] : [$id]);
        $jml = rupiah_masuk($d, 'jumlah', 'Jumlah bayar');
        $utang = array_sum(array_column($nota, 'sisa'));
        if ($jml <= 0) throw new Galat('Isi jumlah yang dibayar.');
        if ($jml > $utang) throw new Galat('Jumlah melebihi sisa utang Rp ' . number_format($utang, 0, ',', '.') . '.');
        $bid = sisip('INSERT INTO bayar(arah,pihak_id,waktu,jumlah,metode,catatan,pengguna_id,klien_id) VALUES(?,?,?,?,?,?,?,?)',
            [$arah, $id, sekarang(), $jml, metode($d), teks($d, 'catatan'), $user, $klien]);
        foreach ($nota as $n) {
            if ($jml <= 0) break;
            $x = min($jml, $n['sisa']);
            q('INSERT INTO alokasi(bayar_id,arah,dok_id,jumlah) VALUES(?,?,?,?)', [$bid, $arah, $n['id'], $x]);
            q("UPDATE $dok SET sisa=sisa-? WHERE id=?", [$x, $n['id']]);
            $jml -= $x;
        }
    });
}

function hapus_bayar(int $id): void
{
    transaksi(function () use ($id) {
        $b = satu('SELECT * FROM bayar WHERE id=?', [$id]);
        if (!$b) throw new Galat('Pembayaran tidak ditemukan.');
        $dok = BUKU[$b['arah']][0];
        foreach (semua('SELECT * FROM alokasi WHERE bayar_id=?', [$id]) as $a) q("UPDATE $dok SET sisa=sisa+? WHERE id=?", [$a['jumlah'], $a['dok_id']]);
        q('DELETE FROM bayar WHERE id=?', [$id]);
    });
}

/* ---------- Biaya ---------- */

function simpan_biaya(array $d, int $user): int { return transaksi(fn() => tulis_biaya($d, $user)); }

function tulis_biaya(array $d, int $user): int
{
    $tgl = teks($d, 'tanggal', 10);
    [$waktu] = rentang(['dari' => $tgl, 'sampai' => $tgl]);
    if ($tgl > date('Y-m-d')) throw new Galat('Tanggal biaya belum terjadi.');
    $kategori = teks($d, 'kategori', 60);
    if ($kategori === '') throw new Galat('Jenis biaya wajib diisi.');
    $jumlah = rupiah_masuk($d, 'jumlah', 'Jumlah biaya');
    if ($jumlah <= 0) throw new Galat('Isi jumlah biaya.');
    $penerima = teks($d, 'penerima', 100);
    if (strcasecmp($kategori, 'Gaji') === 0 && $penerima === '') throw new Galat('Isi nama karyawan yang digaji.');
    // Ejaan yang sama dengan sebelumnya, supaya "listrik" dan "Listrik" terkumpul di laporan.
    $kategori = nilai('SELECT kategori FROM biaya WHERE kategori=? LIMIT 1', [$kategori]) ?: $kategori;
    $isi = [$waktu, $kategori, $penerima, $jumlah, metode($d), teks($d, 'catatan')];
    $id = (int) ($d['id'] ?? 0);
    if ($id) {
        if (!q('UPDATE biaya SET waktu=?,kategori=?,penerima=?,jumlah=?,metode=?,catatan=? WHERE id=?', [...$isi, $id])->rowCount()) throw new Galat('Biaya tidak ditemukan.');
        return $id;
    }
    $klien = kunci_klien($d);
    if ($klien && ($ada = nilai('SELECT id FROM biaya WHERE klien_id=?', [$klien]))) return (int) $ada;
    return sisip('INSERT INTO biaya(waktu,kategori,penerima,jumlah,metode,catatan,pengguna_id,klien_id) VALUES(?,?,?,?,?,?,?,?)', [...$isi, $user, $klien]);
}

function daftar_biaya(array $g): array
{
    return [
        'baris' => semua('SELECT b.*,u.nama AS oleh,(SELECT s.id FROM struk s WHERE s.biaya_id=b.id) AS struk FROM biaya b LEFT JOIN pengguna u ON u.id=b.pengguna_id WHERE b.waktu BETWEEN ? AND ? ORDER BY b.waktu DESC,b.id DESC', rentang($g)),
        'kategori' => array_column(semua('SELECT DISTINCT kategori FROM biaya ORDER BY kategori'), 'kategori'),
        // Nama yang pernah dipakai beserta jumlah terakhirnya, untuk mengisi gaji berikutnya.
        'penerima' => semua("SELECT kategori,penerima,jumlah,MAX(id) AS akhir FROM biaya WHERE penerima<>'' GROUP BY kategori,penerima ORDER BY penerima"),
    ];
}

/* ---------- Laporan ---------- */

function rentang(array $g): array
{
    foreach (['dari', 'sampai'] as $k) {
        $v = is_string($g[$k] ?? null) ? $g[$k] : '';
        $t = DateTime::createFromFormat('!Y-m-d', $v);
        if (!$t || $t->format('Y-m-d') !== $v) throw new Galat('Tanggal tidak valid.');
    }
    if ($g['dari'] > $g['sampai']) throw new Galat('Tanggal awal melewati tanggal akhir.');
    return [$g['dari'] . ' 00:00:00', $g['sampai'] . ' 23:59:59'];
}

/**
 * Margin buku lama Accurate: modal terjual = stok awal + pembelian - stok akhir.
 * Nilai stok per tanggal tidak diketahui, jadi margin seluruh buku dipakai untuk setiap rentang tanggal.
 */
function buku_lama(): array
{
    $s = setelan();
    $b = satu("SELECT COALESCE(SUM(total),0) AS omzet,substr(MIN(waktu),1,10) AS dari,substr(MAX(waktu),1,10) AS sampai FROM penjualan WHERE impor=1 AND batal=0 AND jenis='jual'");
    $b['beli'] = (int) nilai("SELECT COALESCE(SUM(total),0) FROM pembelian WHERE impor=1 AND batal=0 AND jenis='beli'");
    $b['stok_awal'] = isset($s['lama_stok_awal']) ? (int) $s['lama_stok_awal'] : null;
    $b['stok_akhir_diisi'] = isset($s['lama_stok_akhir']);
    $b['stok_akhir'] = $b['stok_akhir_diisi'] ? (int) $s['lama_stok_akhir']
        : (int) round((float) nilai("SELECT SUM(m.qty*p.modal) FROM mutasi m JOIN produk p ON p.id=m.produk_id WHERE m.jenis='awal' AND m.catatan='Saldo dari Accurate'"));
    $b['modal'] = (int) $b['stok_awal'] + $b['beli'] - $b['stok_akhir'];
    $b['margin'] = $b['omzet'] > 0 ? ($b['omzet'] - $b['modal']) / $b['omzet'] : 0;
    return $b;
}

/** Nilai stok awal dan akhir buku lama. Kosong berarti belum diketahui. */
function simpan_stok_lama(array $d): void
{
    transaksi(function () use ($d) {
        foreach (['stok_awal', 'stok_akhir'] as $k) {
            $v = teks($d, $k);
            if ($v !== '' && !preg_match('/^\d{1,15}$/', $v)) throw new Galat('Nilai stok harus berupa angka.');
            q('DELETE FROM setelan WHERE kunci=?', ["lama_$k"]);
            if ($v !== '') q('INSERT INTO setelan VALUES(?,?)', ["lama_$k", $v]);
        }
    });
}

function laporan(array $g): array
{
    $r = rentang($g);
    $w = "j.batal=0 AND j.jenis='jual' AND j.waktu BETWEEN ? AND ?";
    $bulanan = (strtotime($g['sampai']) - strtotime($g['dari'])) / 86400 > 62;
    $len = $bulanan ? 7 : 10;
    $ringkas = satu("SELECT COUNT(*) AS nota,COALESCE(SUM(total),0) AS omzet,COALESCE(SUM(diskon),0) AS diskon,
        COALESCE(SUM(sisa),0) AS belum_lunas FROM penjualan j WHERE $w", $r);
    // Diskon nota dibagi rata ke barang. Laba hanya dihitung dari barang yang modalnya diketahui.
    $laba = satu("SELECT COALESCE(SUM(i.jumlah*(1.0*j.total/MAX(j.subtotal,1))-i.modal),0) AS laba,
        COALESCE(SUM(i.jumlah*(1.0*j.total/MAX(j.subtotal,1))),0) AS dasar
        FROM penjualan_item i JOIN penjualan j ON j.id=i.penjualan_id WHERE i.modal IS NOT NULL AND $w", $r);
    // Nota dari Accurate tidak punya rincian barang. Laba kotornya dihitung dari margin seluruh buku lama (lihat buku_lama).
    $lama = satu("SELECT COALESCE(SUM(total),0) AS omzet,
        (SELECT COALESCE(SUM(total),0) FROM pembelian WHERE impor=1 AND batal=0 AND jenis='beli' AND waktu BETWEEN ? AND ?) AS beli
        FROM penjualan j WHERE j.impor=1 AND $w", [...$r, ...$r]);
    $buku = buku_lama();
    $labaLama = (int) round($lama['omzet'] * $buku['margin']);
    $labaBaru = (int) round((float) $laba['laba']);
    // Nota dari Accurate tidak dihitung di kas karena tanggal bayarnya tidak diketahui.
    $kas = semua("SELECT metode,SUM(jual) AS jual,SUM(piutang) AS piutang,SUM(keluar) AS keluar,SUM(biaya) AS biaya FROM (
        SELECT metode,dibayar AS jual,0 AS piutang,0 AS keluar,0 AS biaya FROM penjualan j WHERE j.impor=0 AND $w
        UNION ALL SELECT metode,0,CASE WHEN arah='piutang' THEN jumlah ELSE 0 END,CASE WHEN arah='hutang' THEN jumlah ELSE 0 END,0 FROM bayar WHERE waktu BETWEEN ? AND ?
        UNION ALL SELECT metode,0,0,dibayar,0 FROM pembelian WHERE impor=0 AND batal=0 AND waktu BETWEEN ? AND ?
        UNION ALL SELECT metode,0,0,0,jumlah FROM biaya WHERE waktu BETWEEN ? AND ?)
        GROUP BY metode HAVING jual+piutang+keluar+biaya>0 ORDER BY metode", [...$r, ...$r, ...$r, ...$r]);
    $biaya = semua('SELECT kategori AS nama,COUNT(*) AS kali,SUM(jumlah) AS jumlah FROM biaya WHERE waktu BETWEEN ? AND ? GROUP BY kategori ORDER BY jumlah DESC', $r);
    return $ringkas + [
        'laba' => $labaBaru + $labaLama, 'laba_baru' => $labaBaru, 'laba_lama' => $labaLama, 'laba_tanpa_stok' => $labaBaru + $lama['omzet'] - $lama['beli'], 'buku_lama' => $buku, 'laba_dasar' => (int) round((float) $laba['dasar']),
        'omzet_lama' => $lama['omzet'], 'beli_lama' => $lama['beli'], 'kas' => $kas, 'biaya' => $biaya, 'total_biaya' => array_sum(array_column($biaya, 'jumlah')), 'bulanan' => $bulanan,
        'pembelian' => (int) nilai("SELECT COALESCE(SUM(total),0) FROM pembelian WHERE batal=0 AND jenis='beli' AND waktu BETWEEN ? AND ?", $r),
        'deret' => semua("SELECT substr(waktu,1,$len) AS tgl,COUNT(*) AS nota,SUM(total) AS omzet FROM penjualan j WHERE $w GROUP BY 1 ORDER BY 1", $r),
        'produk' => semua("SELECT p.id,p.nama,p.satuan,ROUND(SUM(i.qty*i.isi),3) AS qty,SUM(i.jumlah) AS omzet,COUNT(DISTINCT j.id) AS nota FROM penjualan_item i
            JOIN penjualan j ON j.id=i.penjualan_id JOIN produk p ON p.id=i.produk_id WHERE $w GROUP BY p.id ORDER BY omzet DESC LIMIT 20", $r),
        'pelanggan' => semua("SELECT COALESCE(g.nama,'Umum (tanpa nama)') AS nama,COUNT(*) AS nota,SUM(j.total) AS omzet FROM penjualan j
            LEFT JOIN pelanggan g ON g.id=j.pelanggan_id WHERE $w GROUP BY j.pelanggan_id ORDER BY omzet DESC LIMIT 20", $r),
        'total_piutang' => (int) nilai('SELECT COALESCE(SUM(sisa),0) FROM penjualan WHERE batal=0'),
        'total_hutang' => (int) nilai('SELECT COALESCE(SUM(sisa),0) FROM pembelian WHERE batal=0'),
        'nilai_stok' => (int) round((float) nilai('SELECT COALESCE(SUM(MAX(stok,0)*modal),0) FROM produk WHERE aktif=1')),
    ];
}
