<?php
declare(strict_types=1);

/** Sopir adalah pegawai dengan jabatan "Sopir"; merekalah yang bisa dipilih di surat jalan. */
function daftar_sopir(): array
{
    return semua("SELECT id,nama,kendaraan FROM pegawai WHERE aktif=1 AND jabatan='Sopir' COLLATE NOCASE ORDER BY nama");
}

function daftar_pegawai(array $g): array
{
    $r = rentang($g);
    $tugas = semua("SELECT s.penjualan_id AS nota_id,s.nomor,s.waktu,s.penerima,s.alamat,s.sopir,s.sopir_id,s.kendaraan,j.nomor AS nota,
        (SELECT COALESCE(SUM(i.qty),0) FROM penjualan_item i WHERE i.penjualan_id=j.id AND UPPER(i.satuan) IN('SAK','ZAK')) AS zak,
        (SELECT COALESCE(SUM(i.qty*i.isi),0)/1000.0 FROM penjualan_item i JOIN produk p ON p.id=i.produk_id WHERE i.penjualan_id=j.id AND p.jasa=0 AND UPPER(p.satuan)='KG') AS ton
        FROM surat_jalan s JOIN penjualan j ON j.id=s.penjualan_id WHERE j.batal=0 AND s.waktu BETWEEN ? AND ? ORDER BY s.waktu DESC,s.id DESC", $r);
    return ['pegawai' => semua('SELECT * FROM pegawai ORDER BY aktif DESC,nama'), 'tugas' => $tugas];
}

function simpan_pegawai(array $d): int
{
    $nama = teks($d, 'nama', 60);
    $jabatan = teks($d, 'jabatan', 40);
    if ($nama === '' || $jabatan === '') throw new Galat('Nama dan jabatan wajib diisi.');
    $id = (int) ($d['id'] ?? 0);
    if (nilai('SELECT 1 FROM pegawai WHERE nama=? AND id<>?', [$nama, $id])) throw new Galat('Nama pegawai itu sudah ada. Tambahkan pembeda, misalnya nama belakang.');
    // Ejaan yang sama dengan sebelumnya, supaya "sopir" dan "Sopir" tetap satu jabatan.
    $jabatan = strcasecmp($jabatan, 'Sopir') === 0 ? 'Sopir' : (nilai('SELECT jabatan FROM pegawai WHERE jabatan=? COLLATE NOCASE AND id<>? LIMIT 1', [$jabatan, $id]) ?: $jabatan);
    $isi = [$nama, $jabatan, teks($d, 'hp', 60), mb_strtoupper(teks($d, 'kendaraan', 30)), teks($d, 'catatan'), empty($d['aktif']) ? 0 : 1];
    if (!$id) return sisip('INSERT INTO pegawai(nama,jabatan,hp,kendaraan,catatan,aktif) VALUES(?,?,?,?,?,?)', $isi);
    if (!q('UPDATE pegawai SET nama=?,jabatan=?,hp=?,kendaraan=?,catatan=?,aktif=? WHERE id=?', [...$isi, $id])->rowCount()) throw new Galat('Pegawai tidak ditemukan.');
    return $id;
}

/** @return array{0:?int,1:string} id pegawai (jika terdaftar) dan nama sopir yang dicetak */
function sopir_surat_jalan(array $d, int $nota): array
{
    $v = $d['sopir_id'] ?? 'lain';
    if ($v === '') return [null, ''];
    if ($v !== 'lain') {
        $p = satu("SELECT id,nama FROM pegawai WHERE id=? AND (aktif=1 AND jabatan='Sopir' COLLATE NOCASE OR id=(SELECT sopir_id FROM surat_jalan WHERE penjualan_id=?))", [(int) $v, $nota]);
        return $p ? [$p['id'], $p['nama']] : throw new Galat('Sopir itu tidak ada di daftar pegawai yang aktif.');
    }
    $nama = teks($d, 'sopir', 60);
    foreach (daftar_sopir() as $p) if (strcasecmp($p['nama'], $nama) === 0) return [$p['id'], $p['nama']];
    return [null, $nama];
}
