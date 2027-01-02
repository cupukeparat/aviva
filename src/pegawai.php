<?php
declare(strict_types=1);

const PTKP = ['TK/0', 'TK/1', 'TK/2', 'TK/3', 'K/0', 'K/1', 'K/2', 'K/3', 'K/I/0', 'K/I/1', 'K/I/2', 'K/I/3'];
const KAWIN = ['Belum kawin', 'Kawin', 'Cerai hidup', 'Cerai mati'];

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
    return ['pegawai' => semua("SELECT p.*,COALESCE(f.tanda,'') AS foto FROM pegawai p LEFT JOIN pegawai_foto f ON f.pegawai_id=p.id ORDER BY p.aktif DESC,p.nama"), 'tugas' => $tugas];
}

/** Foto dikirim browser sebagai JPEG yang sudah diperkecil. Kosong berarti fotonya dihapus. */
function baca_foto(string $s, int $maks = 500_000, int $sisi = 1200): string
{
    if ($s === '') return '';
    $isi = preg_match('#^data:image/jpeg;base64,([A-Za-z0-9+/=]+)$#', $s, $m) ? (string) base64_decode($m[1], true) : '';
    $u = $isi === '' ? false : @getimagesizefromstring($isi);
    if (!$u || $u[2] !== IMAGETYPE_JPEG) throw new Galat('Foto tidak terbaca. Pilih foto lain.');
    if (strlen($isi) > $maks || max($u[0], $u[1]) > $sisi) throw new Galat('Foto terlalu besar.');
    return $isi;
}

function simpan_pegawai(array $d): int
{
    return transaksi(function () use ($d) {
        $foto = isset($d['foto']) && is_string($d['foto']) ? baca_foto($d['foto']) : null;
        $id = tulis_pegawai($d);
        if ($foto === '') q('DELETE FROM pegawai_foto WHERE pegawai_id=?', [$id]);
        elseif ($foto !== null) {
            $s = db()->prepare('INSERT OR REPLACE INTO pegawai_foto(pegawai_id,isi,tanda) VALUES(?,?,?)');
            $s->bindValue(1, $id, PDO::PARAM_INT);
            $s->bindValue(2, $foto, PDO::PARAM_LOB);
            $s->bindValue(3, substr(hash('sha256', $foto), 0, 12));
            $s->execute();
        }
        return $id;
    });
}

function foto_pegawai(int $id): string { return (string) (nilai('SELECT isi FROM pegawai_foto WHERE pegawai_id=?', [$id]) ?: throw new Galat('Foto tidak ada.')); }

function tulis_pegawai(array $d): int
{
    $nama = teks($d, 'nama', 60);
    $jabatan = teks($d, 'jabatan', 40);
    if ($nama === '' || $jabatan === '') throw new Galat('Nama dan jabatan wajib diisi.');
    $id = (int) ($d['id'] ?? 0);
    if (nilai('SELECT 1 FROM pegawai WHERE nama=? AND id<>?', [$nama, $id])) throw new Galat('Nama pegawai itu sudah ada. Tambahkan pembeda, misalnya nama belakang.');
    // Tanpa nik di kiriman berarti nik tidak diubah.
    $nik = isset($d['nik']) ? preg_replace('/[\s.\-]/', '', teks($d, 'nik', 40)) : (string) nilai('SELECT nik FROM pegawai WHERE id=?', [$id]);
    if ($nik !== '' && !preg_match('/^\d{16}$/', $nik)) throw new Galat('NIK harus 16 angka.');
    if ($nik !== '' && nilai('SELECT 1 FROM pegawai WHERE nik=? AND id<>?', [$nik, $id])) throw new Galat('NIK itu sudah dipakai pegawai lain.');
    $ptkp = isset($d['ptkp']) ? teks($d, 'ptkp') : (string) nilai('SELECT ptkp FROM pegawai WHERE id=?', [$id]);
    if ($ptkp !== '' && !in_array($ptkp, PTKP, true)) throw new Galat('Status PTKP tidak dikenal.');
    // Tidak dipaksa sejalan dengan PTKP: karyawati yang kawin umumnya tetap memakai TK/0.
    $kawin = isset($d['kawin']) ? teks($d, 'kawin') : (string) nilai('SELECT kawin FROM pegawai WHERE id=?', [$id]);
    if ($kawin !== '' && !in_array($kawin, KAWIN, true)) throw new Galat('Status kawin tidak dikenal.');
    // Ejaan yang sama dengan sebelumnya, supaya "sopir" dan "Sopir" tetap satu jabatan.
    $jabatan = strcasecmp($jabatan, 'Sopir') === 0 ? 'Sopir' : (nilai('SELECT jabatan FROM pegawai WHERE jabatan=? COLLATE NOCASE AND id<>? LIMIT 1', [$jabatan, $id]) ?: $jabatan);
    $isi = [$nama, $jabatan, teks($d, 'hp', 60), mb_strtoupper(teks($d, 'kendaraan', 30)), teks($d, 'catatan'), empty($d['aktif']) ? 0 : 1, $nik, $ptkp, $kawin];
    if (!$id) return sisip('INSERT INTO pegawai(nama,jabatan,hp,kendaraan,catatan,aktif,nik,ptkp,kawin) VALUES(?,?,?,?,?,?,?,?,?)', $isi);
    if (!q('UPDATE pegawai SET nama=?,jabatan=?,hp=?,kendaraan=?,catatan=?,aktif=?,nik=?,ptkp=?,kawin=? WHERE id=?', [...$isi, $id])->rowCount()) throw new Galat('Pegawai tidak ditemukan.');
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
