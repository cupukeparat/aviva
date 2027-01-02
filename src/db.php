<?php
declare(strict_types=1);

/** Kesalahan yang pesannya aman ditampilkan ke pengguna. */
class Galat extends Exception {}

function folder_data(): string
{
    return getenv('AVIVA_DATA') ?: dirname(__DIR__) . '/data';
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo) return $pdo;
    $dir = folder_data();
    if (!is_dir($dir)) mkdir($dir, 0770, true);
    $pdo = new PDO('sqlite:' . $dir . '/aviva.sqlite', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA busy_timeout=8000; PRAGMA foreign_keys=ON; PRAGMA journal_mode=WAL;');
    $versi = fn() => (int) $pdo->query('PRAGMA user_version')->fetchColumn();
    if ($versi() < count(SKEMA)) {
        $pdo->exec('BEGIN IMMEDIATE');
        for ($v = $versi(); $v < count(SKEMA); $v++) {
            $pdo->exec(SKEMA[$v]);
            $pdo->exec('PRAGMA user_version=' . ($v + 1));
        }
        $pdo->exec('COMMIT');
    }
    return $pdo;
}

/** Jalankan query dengan parameter bertipe (angka tetap angka). */
function q(string $sql, array $p = []): PDOStatement
{
    $s = db()->prepare($sql);
    foreach (array_values($p) as $i => $v) {
        $t = is_int($v) ? PDO::PARAM_INT : ($v === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $s->bindValue($i + 1, $v, $t);
    }
    $s->execute();
    return $s;
}

function semua(string $sql, array $p = []): array { return q($sql, $p)->fetchAll(); }
function satu(string $sql, array $p = []): ?array { return q($sql, $p)->fetch() ?: null; }
function nilai(string $sql, array $p = []): mixed { return q($sql, $p)->fetchColumn(); }
function sisip(string $sql, array $p = []): int { q($sql, $p); return (int) db()->lastInsertId(); }

/** Semua perubahan berhasil bersama atau batal bersama. */
function transaksi(callable $f, bool $simpan = true): mixed
{
    db()->exec('BEGIN IMMEDIATE');
    try {
        $r = $f();
        db()->exec($simpan ? 'COMMIT' : 'ROLLBACK');
        return $r;
    } catch (Throwable $e) {
        db()->exec('ROLLBACK');
        throw $e;
    }
}

/** Perubahan basis data berurutan. Jangan ubah yang lama, tambahkan di akhir. */
const SKEMA = [<<<'SQL'
CREATE TABLE pengguna(
  id INTEGER PRIMARY KEY, nama TEXT NOT NULL, username TEXT NOT NULL UNIQUE COLLATE NOCASE,
  sandi TEXT NOT NULL, peran TEXT NOT NULL CHECK(peran IN('admin','kasir')), aktif INTEGER NOT NULL DEFAULT 1);
CREATE TABLE login_gagal(kunci TEXT NOT NULL, waktu INTEGER NOT NULL);
CREATE TABLE produk(
  id INTEGER PRIMARY KEY, kode TEXT UNIQUE COLLATE NOCASE, nama TEXT NOT NULL COLLATE NOCASE,
  kategori TEXT NOT NULL DEFAULT '', satuan TEXT NOT NULL DEFAULT 'KG',
  jasa INTEGER NOT NULL DEFAULT 0, stok REAL NOT NULL DEFAULT 0, stok_min REAL NOT NULL DEFAULT 0,
  modal REAL NOT NULL DEFAULT 0, aktif INTEGER NOT NULL DEFAULT 1);
CREATE TABLE satuan_jual(
  id INTEGER PRIMARY KEY, produk_id INTEGER NOT NULL REFERENCES produk(id),
  nama TEXT NOT NULL, isi REAL NOT NULL CHECK(isi>0), harga INTEGER NOT NULL CHECK(harga>=0));
CREATE INDEX i_satuan ON satuan_jual(produk_id);
CREATE TABLE pelanggan(
  id INTEGER PRIMARY KEY, kode TEXT, nama TEXT NOT NULL COLLATE NOCASE, hp TEXT NOT NULL DEFAULT '',
  alamat TEXT NOT NULL DEFAULT '', aktif INTEGER NOT NULL DEFAULT 1);
CREATE TABLE pemasok(
  id INTEGER PRIMARY KEY, kode TEXT, nama TEXT NOT NULL COLLATE NOCASE, hp TEXT NOT NULL DEFAULT '',
  alamat TEXT NOT NULL DEFAULT '', aktif INTEGER NOT NULL DEFAULT 1);
-- jenis 'saldo' = tagihan lama tanpa transaksi; masuk utang, tidak masuk omzet/pembelian.
-- sisa = bagian yang belum dibayar, selalu diperbarui bersama tabel alokasi.
CREATE TABLE penjualan(
  id INTEGER PRIMARY KEY, nomor TEXT NOT NULL UNIQUE, waktu TEXT NOT NULL,
  jenis TEXT NOT NULL DEFAULT 'jual' CHECK(jenis IN('jual','saldo')), impor INTEGER NOT NULL DEFAULT 0,
  pengguna_id INTEGER REFERENCES pengguna(id), pelanggan_id INTEGER REFERENCES pelanggan(id),
  subtotal INTEGER NOT NULL, diskon INTEGER NOT NULL DEFAULT 0, total INTEGER NOT NULL,
  uang INTEGER NOT NULL, dibayar INTEGER NOT NULL, sisa INTEGER NOT NULL CHECK(sisa>=0),
  metode TEXT NOT NULL, catatan TEXT NOT NULL DEFAULT '', klien_id TEXT UNIQUE,
  batal INTEGER NOT NULL DEFAULT 0, batal_waktu TEXT, batal_oleh INTEGER, batal_alasan TEXT);
CREATE INDEX i_jual_waktu ON penjualan(waktu);
CREATE INDEX i_jual_plg ON penjualan(pelanggan_id);
CREATE TABLE penjualan_item(
  id INTEGER PRIMARY KEY, penjualan_id INTEGER NOT NULL REFERENCES penjualan(id),
  produk_id INTEGER NOT NULL REFERENCES produk(id), nama TEXT NOT NULL, satuan TEXT NOT NULL,
  isi REAL NOT NULL, qty REAL NOT NULL, harga INTEGER NOT NULL, jumlah INTEGER NOT NULL, modal INTEGER);
CREATE INDEX i_item ON penjualan_item(penjualan_id);
CREATE TABLE pembelian(
  id INTEGER PRIMARY KEY, nomor TEXT NOT NULL UNIQUE, faktur TEXT NOT NULL DEFAULT '', waktu TEXT NOT NULL,
  jenis TEXT NOT NULL DEFAULT 'beli' CHECK(jenis IN('beli','saldo')), impor INTEGER NOT NULL DEFAULT 0,
  pengguna_id INTEGER REFERENCES pengguna(id), pemasok_id INTEGER NOT NULL REFERENCES pemasok(id),
  total INTEGER NOT NULL, dibayar INTEGER NOT NULL, sisa INTEGER NOT NULL CHECK(sisa>=0),
  metode TEXT NOT NULL, catatan TEXT NOT NULL DEFAULT '', klien_id TEXT UNIQUE,
  batal INTEGER NOT NULL DEFAULT 0, batal_waktu TEXT, batal_oleh INTEGER, batal_alasan TEXT);
CREATE INDEX i_beli_waktu ON pembelian(waktu);
CREATE INDEX i_beli_pms ON pembelian(pemasok_id);
CREATE TABLE pembelian_item(
  id INTEGER PRIMARY KEY, pembelian_id INTEGER NOT NULL REFERENCES pembelian(id),
  produk_id INTEGER NOT NULL REFERENCES produk(id), nama TEXT NOT NULL, satuan TEXT NOT NULL,
  isi REAL NOT NULL, qty REAL NOT NULL, harga INTEGER NOT NULL, jumlah INTEGER NOT NULL);
CREATE INDEX i_bitem ON pembelian_item(pembelian_id);
-- arah 'piutang' = pelanggan membayar kita, 'hutang' = kita membayar pemasok
CREATE TABLE bayar(
  id INTEGER PRIMARY KEY, arah TEXT NOT NULL CHECK(arah IN('piutang','hutang')), pihak_id INTEGER NOT NULL,
  waktu TEXT NOT NULL, jumlah INTEGER NOT NULL CHECK(jumlah>0), metode TEXT NOT NULL,
  catatan TEXT NOT NULL DEFAULT '', pengguna_id INTEGER REFERENCES pengguna(id), klien_id TEXT UNIQUE);
CREATE INDEX i_bayar ON bayar(arah,pihak_id);
CREATE TABLE alokasi(
  bayar_id INTEGER NOT NULL REFERENCES bayar(id) ON DELETE CASCADE, arah TEXT NOT NULL,
  dok_id INTEGER NOT NULL, jumlah INTEGER NOT NULL CHECK(jumlah>0), PRIMARY KEY(bayar_id,dok_id));
CREATE INDEX i_alokasi ON alokasi(arah,dok_id);
CREATE TABLE mutasi(
  id INTEGER PRIMARY KEY, produk_id INTEGER NOT NULL REFERENCES produk(id), waktu TEXT NOT NULL,
  jenis TEXT NOT NULL, qty REAL NOT NULL, sisa REAL NOT NULL,
  catatan TEXT NOT NULL DEFAULT '', pengguna_id INTEGER, klien_id TEXT UNIQUE);
CREATE INDEX i_mutasi ON mutasi(produk_id);
CREATE TABLE setelan(kunci TEXT PRIMARY KEY, nilai TEXT NOT NULL);
INSERT INTO setelan VALUES('toko','Aviva Putra Ndeso'),('alamat',''),('hp',''),
  ('kaki','Terima kasih, semoga ternaknya sehat.'),('stok_minus','0'),('kertas','80');
SQL, <<<'SQL'
CREATE TABLE biaya(
  id INTEGER PRIMARY KEY, waktu TEXT NOT NULL, kategori TEXT NOT NULL COLLATE NOCASE, penerima TEXT NOT NULL DEFAULT '',
  jumlah INTEGER NOT NULL CHECK(jumlah>0), metode TEXT NOT NULL, catatan TEXT NOT NULL DEFAULT '',
  pengguna_id INTEGER REFERENCES pengguna(id), klien_id TEXT UNIQUE);
CREATE INDEX i_biaya_waktu ON biaya(waktu);
SQL, <<<'SQL'
CREATE TABLE opname(
  id INTEGER PRIMARY KEY, nomor TEXT NOT NULL UNIQUE, waktu TEXT NOT NULL, catatan TEXT NOT NULL DEFAULT '',
  pengguna_id INTEGER REFERENCES pengguna(id), klien_id TEXT UNIQUE);
CREATE TABLE opname_item(
  id INTEGER PRIMARY KEY, opname_id INTEGER NOT NULL REFERENCES opname(id), produk_id INTEGER NOT NULL REFERENCES produk(id),
  nama TEXT NOT NULL, satuan TEXT NOT NULL, tercatat REAL NOT NULL, fisik REAL NOT NULL, selisih REAL NOT NULL, modal REAL NOT NULL);
CREATE INDEX i_opname_item ON opname_item(opname_id);
SQL, <<<'SQL'
CREATE TABLE pajak_masukan(
  id INTEGER PRIMARY KEY, nomor TEXT NOT NULL UNIQUE, tanggal TEXT NOT NULL, npwp TEXT NOT NULL DEFAULT '', penjual TEXT NOT NULL,
  masa TEXT NOT NULL DEFAULT '', masa_kredit TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT '', batal INTEGER NOT NULL DEFAULT 0,
  harga INTEGER NOT NULL, dpp INTEGER NOT NULL, ppn INTEGER NOT NULL, ppnbm INTEGER NOT NULL DEFAULT 0,
  pembelian_id INTEGER REFERENCES pembelian(id) ON DELETE SET NULL, waktu_impor TEXT NOT NULL);
CREATE INDEX i_pajak_tanggal ON pajak_masukan(tanggal);
CREATE INDEX i_pajak_beli ON pajak_masukan(pembelian_id);
SQL, <<<'SQL'
-- satu faktur pajak bisa mencakup beberapa pembelian, jadi pasangannya pindah ke tabel sendiri
CREATE TABLE pajak_baru(
  id INTEGER PRIMARY KEY, nomor TEXT NOT NULL UNIQUE, tanggal TEXT NOT NULL, npwp TEXT NOT NULL DEFAULT '', penjual TEXT NOT NULL,
  masa TEXT NOT NULL DEFAULT '', masa_kredit TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT '', batal INTEGER NOT NULL DEFAULT 0,
  harga INTEGER NOT NULL, dpp INTEGER NOT NULL, ppn INTEGER NOT NULL, ppnbm INTEGER NOT NULL DEFAULT 0,
  referensi TEXT NOT NULL DEFAULT '', waktu_impor TEXT NOT NULL);
INSERT INTO pajak_baru(id,nomor,tanggal,npwp,penjual,masa,masa_kredit,status,batal,harga,dpp,ppn,ppnbm,waktu_impor)
  SELECT id,nomor,tanggal,npwp,penjual,masa,masa_kredit,status,batal,harga,dpp,ppn,ppnbm,waktu_impor FROM pajak_masukan;
CREATE TEMP TABLE pasangan_lama AS SELECT id,pembelian_id FROM pajak_masukan WHERE pembelian_id IS NOT NULL GROUP BY pembelian_id;
DROP TABLE pajak_masukan;
ALTER TABLE pajak_baru RENAME TO pajak_masukan;
CREATE INDEX i_pajak_tanggal ON pajak_masukan(tanggal);
CREATE TABLE pajak_beli(
  pembelian_id INTEGER PRIMARY KEY REFERENCES pembelian(id) ON DELETE CASCADE,
  pajak_id INTEGER NOT NULL REFERENCES pajak_masukan(id) ON DELETE CASCADE);
CREATE INDEX i_pajak_beli ON pajak_beli(pajak_id);
INSERT INTO pajak_beli SELECT pembelian_id,id FROM pasangan_lama;
DROP TABLE pasangan_lama;
-- catatan dashboard dibuat dari data; yang disimpan hanya yang sudah ditandai selesai
CREATE TABLE catatan_selesai(kunci TEXT PRIMARY KEY, waktu TEXT NOT NULL, pengguna_id INTEGER REFERENCES pengguna(id));
SQL, <<<'SQL'
-- catatan pengiriman WhatsApp; tanpa isi pesan dan tanpa token
CREATE TABLE pesan_wa(
  id INTEGER PRIMARY KEY, waktu TEXT NOT NULL, jenis TEXT NOT NULL, pelanggan_id INTEGER, dok_id INTEGER NOT NULL DEFAULT 0,
  nomor TEXT NOT NULL, status TEXT NOT NULL, keterangan TEXT NOT NULL DEFAULT '', pengguna_id INTEGER);
CREATE INDEX i_pesan_plg ON pesan_wa(pelanggan_id,jenis);
SQL, <<<'SQL'
-- NULL: menu bawaan karyawan
ALTER TABLE pengguna ADD COLUMN menu TEXT;
SQL, <<<'SQL'
CREATE TABLE surat_jalan(
  id INTEGER PRIMARY KEY, penjualan_id INTEGER NOT NULL UNIQUE REFERENCES penjualan(id) ON DELETE CASCADE, nomor TEXT NOT NULL UNIQUE,
  waktu TEXT NOT NULL, penerima TEXT NOT NULL, alamat TEXT NOT NULL DEFAULT '', hp TEXT NOT NULL DEFAULT '',
  sopir TEXT NOT NULL DEFAULT '', kendaraan TEXT NOT NULL DEFAULT '', pengguna_id INTEGER REFERENCES pengguna(id));
SQL, <<<'SQL'
CREATE TABLE pegawai(
  id INTEGER PRIMARY KEY, nama TEXT NOT NULL UNIQUE COLLATE NOCASE, jabatan TEXT NOT NULL, hp TEXT NOT NULL DEFAULT '',
  kendaraan TEXT NOT NULL DEFAULT '', catatan TEXT NOT NULL DEFAULT '', aktif INTEGER NOT NULL DEFAULT 1);
-- nama sopir tetap disalin ke surat jalan, jadi cetakan lama tidak berubah saat data pegawai diubah
ALTER TABLE surat_jalan ADD COLUMN sopir_id INTEGER REFERENCES pegawai(id);
CREATE INDEX i_sj_waktu ON surat_jalan(waktu);
SQL, <<<'SQL'
-- kiriman asisten AI: saran pasangan menunggu keputusan orang, catatan tampil di dashboard
CREATE TABLE saran_pajak(
  id INTEGER PRIMARY KEY, pajak_id INTEGER NOT NULL REFERENCES pajak_masukan(id) ON DELETE CASCADE, pembelian TEXT NOT NULL,
  alasan TEXT NOT NULL, yakin TEXT NOT NULL, waktu TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'baru' CHECK(status IN('baru','terima','tolak')),
  putus_waktu TEXT, putus_oleh INTEGER REFERENCES pengguna(id));
CREATE INDEX i_saran ON saran_pajak(pajak_id,status);
CREATE TABLE catatan_agen(
  id INTEGER PRIMARY KEY, kunci TEXT NOT NULL UNIQUE, judul TEXT NOT NULL, isi TEXT NOT NULL, waktu TEXT NOT NULL,
  selesai_waktu TEXT, selesai_oleh INTEGER REFERENCES pengguna(id));
SQL, <<<'SQL'
ALTER TABLE pegawai ADD COLUMN nik TEXT NOT NULL DEFAULT '';
-- di tabel sendiri, supaya daftar pegawai tidak ikut memuat isi fotonya
CREATE TABLE pegawai_foto(pegawai_id INTEGER PRIMARY KEY REFERENCES pegawai(id) ON DELETE CASCADE, isi BLOB NOT NULL, tanda TEXT NOT NULL);
SQL, <<<'SQL'
ALTER TABLE pegawai ADD COLUMN ptkp TEXT NOT NULL DEFAULT '';
SQL, <<<'SQL'
ALTER TABLE pegawai ADD COLUMN kawin TEXT NOT NULL DEFAULT '';
UPDATE pegawai SET kawin='Kawin' WHERE ptkp LIKE 'K/%';
SQL, <<<'SQL'
-- tandanya ada di setelan.logo; isinya di sini supaya setelan tetap ringan
CREATE TABLE gambar(kunci TEXT PRIMARY KEY, isi BLOB NOT NULL, tipe TEXT NOT NULL);
SQL, <<<'SQL'
-- foto struk sebagai bukti; kolom isian diisi hasil baca AI, lalu diganti nilai yang disetujui
CREATE TABLE struk(
  id INTEGER PRIMARY KEY, foto BLOB NOT NULL, tanda TEXT NOT NULL, waktu TEXT NOT NULL, pengirim INTEGER REFERENCES pengguna(id),
  status TEXT NOT NULL DEFAULT 'antri' CHECK(status IN('antri','dibaca','siap','gagal','setuju','tolak')), ambil TEXT, pesan TEXT NOT NULL DEFAULT '',
  tanggal TEXT NOT NULL DEFAULT '', toko TEXT NOT NULL DEFAULT '', jumlah INTEGER NOT NULL DEFAULT 0, kategori TEXT NOT NULL DEFAULT '',
  metode TEXT NOT NULL DEFAULT '', catatan TEXT NOT NULL DEFAULT '', yakin TEXT NOT NULL DEFAULT '',
  biaya_id INTEGER REFERENCES biaya(id) ON DELETE SET NULL, putus_oleh INTEGER REFERENCES pengguna(id), putus_waktu TEXT);
CREATE INDEX i_struk_status ON struk(status);
CREATE INDEX i_struk_biaya ON struk(biaya_id);
SQL, <<<'SQL'
-- satu baris per pekerjaan AI di server Hermes, dikirim penjaga; kunci = sidik sesi Hermes
CREATE TABLE agen_log(
  id INTEGER PRIMARY KEY, kunci TEXT NOT NULL UNIQUE, jenis TEXT NOT NULL, waktu TEXT NOT NULL, lama INTEGER NOT NULL DEFAULT 0,
  ok INTEGER NOT NULL, pesan TEXT NOT NULL DEFAULT '', rincian TEXT NOT NULL DEFAULT '', model TEXT NOT NULL DEFAULT '',
  masuk INTEGER NOT NULL DEFAULT 0, keluar INTEGER NOT NULL DEFAULT 0, cache INTEGER NOT NULL DEFAULT 0, panggilan INTEGER NOT NULL DEFAULT 0);
CREATE INDEX i_agen_log ON agen_log(waktu);
SQL, <<<'SQL'
-- pesanan dari WhatsApp; versi naik tiap ada pesan baru, supaya hasil baca dan persetujuan tidak memakai isi lama
CREATE TABLE pesanan(
  id INTEGER PRIMARY KEY, waktu TEXT NOT NULL, terakhir TEXT NOT NULL, nomor TEXT NOT NULL, nama TEXT NOT NULL DEFAULT '', versi INTEGER NOT NULL DEFAULT 1,
  pelanggan_id INTEGER REFERENCES pelanggan(id) ON DELETE SET NULL,
  status TEXT NOT NULL DEFAULT 'antri' CHECK(status IN('antri','dibaca','siap','gagal','bukan','setuju','tolak')), ambil TEXT, pesan TEXT NOT NULL DEFAULT '',
  item TEXT NOT NULL DEFAULT '[]', catatan TEXT NOT NULL DEFAULT '', yakin TEXT NOT NULL DEFAULT '', balasan TEXT NOT NULL DEFAULT '',
  penjualan_id INTEGER REFERENCES penjualan(id) ON DELETE SET NULL, putus_oleh INTEGER REFERENCES pengguna(id), putus_waktu TEXT);
CREATE INDEX i_pesanan_nomor ON pesanan(nomor,status);
CREATE INDEX i_pesanan_status ON pesanan(status);
CREATE TABLE wa_masuk(
  id INTEGER PRIMARY KEY, pesanan_id INTEGER NOT NULL REFERENCES pesanan(id) ON DELETE CASCADE, kunci TEXT NOT NULL UNIQUE, waktu TEXT NOT NULL, isi TEXT NOT NULL);
CREATE INDEX i_wa_masuk ON wa_masuk(pesanan_id);
SQL, <<<'SQL'
-- pertanyaan stok dan harga; dijawab = versi terakhir yang sudah dibalas, balasan = bagian pesanan yang terakhir dikirim
ALTER TABLE pesanan ADD COLUMN jenis TEXT NOT NULL DEFAULT 'pesanan';
ALTER TABLE pesanan ADD COLUMN tanya TEXT NOT NULL DEFAULT '[]';
ALTER TABLE pesanan ADD COLUMN tanya_harga INTEGER NOT NULL DEFAULT 0;
ALTER TABLE pesanan ADD COLUMN dijawab INTEGER NOT NULL DEFAULT 0;
UPDATE pesanan SET dijawab=versi WHERE balasan<>'';
UPDATE pesanan SET jenis='lain' WHERE status='bukan';
SQL, <<<'SQL'
-- hewan yang cocok, dipisah koma. Awalnya hanya diisi dari nama yang menyebut hewannya; sisanya diisi admin
ALTER TABLE produk ADD COLUMN hewan TEXT NOT NULL DEFAULT '';
UPDATE produk SET hewan=CASE WHEN nama LIKE '%TREI%' THEN '' WHEN nama LIKE '%AYAM%' OR nama LIKE '%BROILER%' OR nama LIKE '%CHICK%' THEN 'Ayam' WHEN nama LIKE '%BEBEK%' THEN 'Bebek'
  WHEN nama LIKE '%PUYUH%' THEN 'Puyuh' WHEN nama LIKE '%BABI%' OR nama LIKE '% PIG %' THEN 'Babi' WHEN nama LIKE '%LELE%' THEN 'Lele' WHEN nama LIKE '%MERPATI%' THEN 'Merpati' WHEN nama LIKE '%KITTEN%' THEN 'Kucing' ELSE '' END;
SQL];
