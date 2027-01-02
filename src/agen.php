<?php
declare(strict_types=1);

/* Jalur untuk asisten AI (Hermes). Dengan kuncinya, asisten hanya bisa membaca faktur pajak yang belum cocok beserta
   calon pembeliannya, lalu mengirim saran dan catatan. Pasangan baru tersimpan setelah disetujui orang di aplikasi. */

const YAKIN = ['tinggi', 'sedang', 'rendah'];
const HARI_LUAS = 45;

function kunci_agen_sah(string $kepala): bool
{
    $h = (string) nilai("SELECT nilai FROM setelan WHERE kunci='agen_kunci'");
    return $h !== '' && preg_match('/^Bearer (avh_[0-9a-f]{48})$/', $kepala, $m) && hash_equals($h, hash('sha256', $m[1]));
}

/** Kunci hanya terlihat sekali; yang disimpan sidik jarinya. Membuat kunci baru mematikan yang lama. */
function atur_kunci_agen(array $d): array
{
    q("DELETE FROM setelan WHERE kunci IN('agen_kunci','agen_terakhir','agen_hadir','agen_tugas','agen_jatah')");
    if (!empty($d['hapus'])) return ['kunci' => ''];
    $k = 'avh_' . bin2hex(random_bytes(24));
    q("INSERT INTO setelan VALUES('agen_kunci',?)", [hash('sha256', $k)]);
    return ['kunci' => $k];
}

function keadaan_agen(): array
{
    $s = setelan();
    return ['ada' => isset($s['agen_kunci']), 'terakhir' => $s['agen_terakhir'] ?? ''];
}

function layani_agen(string $alamat, array $d): array
{
    if ($alamat === 'POST agen-tugas') return ['jalan' => transaksi(fn() => ambil_tugas_agen())];
    if ($alamat === 'POST agen-struk') return ambil_struk();
    if ($alamat === 'POST agen-pesanan') return ambil_pesanan();
    if ($alamat === 'POST agen-log') return ['baru' => transaksi(fn() => terima_log($d))];
    q("INSERT OR REPLACE INTO setelan VALUES('agen_terakhir',?)", [sekarang()]);
    return match ($alamat) {
        'GET agen-pajak' => bahan_agen(),
        'POST agen-saran' => ['id' => transaksi(fn() => terima_saran($d))],
        'POST agen-selesai' => ['ok' => transaksi(fn() => tutup_tugas_agen($d))],
        'POST agen-pesanan-hasil' => ['ok' => terima_hasil_pesanan($d)],
        'POST agen-struk-hasil' => ['ok' => terima_struk($d)],
        'POST agen-catatan' => ['id' => transaksi(fn() => terima_catatan($d))],
        default => throw new Galat('Alamat tidak ditemukan.'),
    };
}

/* Tombol "Cek dengan AI": permintaan dicatat di sini, lalu diambil oleh penjaga di server Hermes yang bertanya tiap beberapa detik. */
function tugas_agen(): array { return json_decode(setelan()['agen_tugas'] ?? '', true) ?: ['status' => '']; }
function simpan_tugas(array $t): void { q("INSERT OR REPLACE INTO setelan VALUES('agen_tugas',?)", [json_encode($t, JSON_UNESCAPED_UNICODE)]); }
function menit_lalu(int $n): string { return date('Y-m-d H:i:s', time() - 60 * $n); }

function keadaan_cek(): array
{
    $s = setelan();
    $t = tugas_agen();
    // Permintaan yang tidak diambil atau tidak pernah dilaporkan selesai tidak boleh mengunci tombol.
    if ($t['status'] === 'minta' && $t['waktu'] < menit_lalu(3)) $t = ['status' => 'gagal', 'pesan' => 'Hermes tidak mengambil permintaan ini. Periksa server Hermes.'] + $t;
    if ($t['status'] === 'jalan' && $t['waktu'] < menit_lalu(15)) $t = ['status' => 'gagal', 'pesan' => 'Hermes tidak memberi kabar selesai.'] + $t;
    return ['ada' => isset($s['agen_kunci']), 'hadir' => ($s['agen_hadir'] ?? '') >= menit_lalu(2)] + $t;
}

function minta_cek(): array
{
    return transaksi(function () {
        $k = keadaan_cek();
        if (!$k['ada']) throw new Galat('Hermes belum disambungkan. Buat kuncinya di Pengaturan.');
        if (!$k['hadir']) throw new Galat('Hermes sedang tidak tersambung. Periksa server Hermes.');
        if (!in_array($k['status'], ['minta', 'jalan'], true)) simpan_tugas(['status' => 'minta', 'waktu' => sekarang()]);
        return keadaan_cek();
    });
}

function ambil_tugas_agen(): bool
{
    if ((setelan()['agen_hadir'] ?? '') < menit_lalu(1)) q("INSERT OR REPLACE INTO setelan VALUES('agen_hadir',?)", [sekarang()]);
    if (keadaan_cek()['status'] !== 'minta') return false;
    simpan_tugas(['status' => 'jalan', 'waktu' => sekarang()]);
    return true;
}

function tutup_tugas_agen(array $d): bool
{
    if (tugas_agen()['status'] !== 'jalan') return false;
    simpan_tugas(['status' => !empty($d['ok']) ? 'selesai' : 'gagal', 'waktu' => sekarang(), 'pesan' => teks($d, 'pesan', 1500)]);
    return true;
}

/** Log kerja dari server Hermes. Kiriman susulan tidak menimpa catatan yang sudah ada, karena catatan langsung lebih lengkap. */
function terima_log(array $d): int
{
    $baru = 0;
    foreach (array_slice(is_array($d['log'] ?? null) ? $d['log'] : [], 0, 100) as $b) {
        if (!is_array($b) || !preg_match('/^[0-9a-f]{32}$/', teks($b, 'kunci', 64))) continue;
        $angka = fn(string $k) => is_numeric($b[$k] ?? null) ? (int) max(0, min(1e12, $b[$k])) : 0;
        if ($angka('mulai') < 1_700_000_000 || $angka('mulai') > time() + 600) continue;
        $jenis = in_array($b['jenis'] ?? '', ['pajak', 'struk', 'pesanan'], true) ? $b['jenis'] : 'lain';
        $baru += q('INSERT OR ' . (empty($b['susulan']) ? 'REPLACE' : 'IGNORE') . ' INTO agen_log(kunci,jenis,waktu,lama,ok,pesan,rincian,model,masuk,keluar,cache,panggilan) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',
            [$b['kunci'], $jenis, date('Y-m-d H:i:s', $angka('mulai')), $angka('lama'), empty($b['ok']) ? 0 : 1, teks($b, 'pesan', 1500), teks($b, 'rincian', 600), teks($b, 'model', 60), $angka('masuk'), $angka('keluar'), $angka('cache'), $angka('panggilan')])->rowCount();
    }
    if (is_array($j = $d['jatah'] ?? null)) {
        $jendela = [];
        foreach (array_slice(is_array($j['jendela'] ?? null) ? $j['jendela'] : [], 0, 5) as $w) {
            if (!is_array($w) || !is_numeric($w['persen'] ?? null)) continue;
            $p = teks($w, 'pulih', 40);
            $p = is_numeric($p) ? (int) $p : strtotime($p);
            $jendela[] = ['nama' => teks($w, 'nama', 30), 'persen' => round(max(0, min(100, (float) $w['persen'])), 1), 'pulih' => $p ? date('Y-m-d H:i:s', $p) : ''];
        }
        if ($jendela) q("INSERT OR REPLACE INTO setelan VALUES('agen_jatah',?)", [json_encode(['waktu' => sekarang(), 'paket' => teks($j, 'paket', 40), 'jendela' => $jendela], JSON_UNESCAPED_UNICODE)]);
    }
    return $baru;
}

function log_agen(array $g): array
{
    $r = rentang($g);
    $jml = 'COUNT(*) AS kali,COALESCE(SUM(masuk+keluar+cache),0) AS token';
    $k = keadaan_cek();
    return [
        'ada' => $k['ada'], 'hadir' => $k['hadir'], 'jatah' => json_decode(setelan()['agen_jatah'] ?? '', true),
        'sibuk' => $k['status'] === 'jalan' || (bool) nilai("SELECT 1 FROM struk WHERE status='dibaca' UNION SELECT 1 FROM pesanan WHERE status='dibaca'"),
        'hari' => satu("SELECT $jml FROM agen_log WHERE waktu>=?", [date('Y-m-d 00:00:00')]),
        'total' => satu("SELECT $jml,COALESCE(SUM(masuk),0) AS masuk,COALESCE(SUM(keluar),0) AS keluar,COALESCE(SUM(cache),0) AS cache,COALESCE(SUM(ok=0),0) AS gagal FROM agen_log WHERE waktu BETWEEN ? AND ?", $r),
        'jenis' => semua("SELECT jenis,$jml FROM agen_log WHERE waktu BETWEEN ? AND ? GROUP BY jenis ORDER BY token DESC", $r),
        'baris' => semua('SELECT id,jenis,waktu,lama,ok,pesan,rincian,model,masuk,keluar,cache,panggilan FROM agen_log WHERE waktu BETWEEN ? AND ? ORDER BY waktu DESC,id DESC LIMIT 300', $r),
    ];
}

function selisih_hari(string $faktur, string $beli): int { return (int) round((strtotime($faktur) - strtotime($beli)) / 86400); }

function bahan_agen(): array
{
    $batas = (int) setelan()['pajak_hari'];
    $pemasok = pemasok_penjual();
    $beli = semua("SELECT b.id,b.nomor,b.faktur,substr(b.waktu,1,10) AS tanggal,b.total,b.pemasok_id,g.nama AS pemasok FROM pembelian b JOIN pemasok g ON g.id=b.pemasok_id
        WHERE b.batal=0 AND b.jenis='beli' AND b.id NOT IN(SELECT pembelian_id FROM pajak_beli)");
    $dobel = array_flip(faktur_dobel());
    $r = [];
    foreach (semua("SELECT * FROM pajak_masukan WHERE batal=0 AND id NOT IN(SELECT pajak_id FROM pajak_beli) ORDER BY tanggal DESC,id LIMIT 5000") as $f) {
        $sama = $pemasok[$f['npwp'] . '|' . $f['penjual']] ?? 0;
        $calon = [];
        foreach ($beli as $b) {
            $h = selisih_hari($f['tanggal'], $b['tanggal']);
            if ($h < 0 || $h > max($batas, HARI_LUAS) || ($sama && $b['pemasok_id'] !== $sama)) continue;
            $calon[] = ['id' => $b['id'], 'nomor' => $b['nomor'], 'faktur_pemasok' => $b['faktur'], 'tanggal' => $b['tanggal'], 'hari_sebelum_faktur' => $h, 'dalam_batas' => $h <= $batas, 'total' => $b['total'], 'pemasok' => $b['pemasok']];
        }
        usort($calon, fn($a, $b) => $a['hari_sebelum_faktur'] <=> $b['hari_sebelum_faktur']);
        $r[] = ['id' => $f['id'], 'nomor' => $f['nomor'], 'tanggal' => $f['tanggal'], 'penjual' => $f['penjual'], 'referensi' => $f['referensi'],
            'nilai' => nilai_faktur($f), 'pemasok_dikenali' => $sama > 0, 'mungkin_dobel' => isset($dobel[$f['nomor']]), 'calon' => array_slice($calon, 0, 60),
            'saran_menunggu' => ($m = satu("SELECT pembelian,yakin FROM saran_pajak WHERE pajak_id=? AND status='baru'", [$f['id']])) ? ['pembelian' => array_map('intval', explode(',', $m['pembelian'])), 'yakin' => $m['yakin']] : null,
            'saran_ditolak' => array_map(fn($x) => array_map('intval', explode(',', $x['pembelian'])), semua("SELECT pembelian FROM saran_pajak WHERE pajak_id=? AND status='tolak'", [$f['id']]))];
    }
    $rekap = semua("SELECT bulan,pemasok,SUM(nota) AS nota,SUM(nilai) AS nilai_pembelian FROM (SELECT substr(b.waktu,1,7) AS bulan,g.nama AS pemasok,1 AS nota,b.total AS nilai FROM pembelian b
        JOIN pemasok g ON g.id=b.pemasok_id WHERE b.batal=0 AND b.jenis='beli' AND b.waktu>=?) GROUP BY bulan,pemasok ORDER BY bulan,pemasok", [date('Y-m-01', strtotime('-3 months', strtotime(date('Y-m-01'))))]);
    $rekapPajak = semua("SELECT substr(tanggal,1,7) AS bulan,penjual,COUNT(*) AS faktur,SUM(harga) AS nilai_faktur,SUM(id NOT IN(SELECT pajak_id FROM pajak_beli)) AS belum_cocok
        FROM pajak_masukan WHERE batal=0 AND tanggal>=? GROUP BY 1,2 ORDER BY 1,2", [date('Y-m-01', strtotime('-3 months', strtotime(date('Y-m-01'))))]);
    return ['batas_hari' => $batas, 'faktur' => $r, 'rekap_pembelian' => $rekap, 'rekap_faktur' => $rekapPajak,
        'catatan_aktif' => semua('SELECT kunci,judul,isi FROM catatan_agen WHERE selesai_waktu IS NULL')];
}

function terima_saran(array $d): int
{
    $f = satu('SELECT * FROM pajak_masukan WHERE id=? AND batal=0', [(int) ($d['pajak_id'] ?? 0)]) ?? throw new Galat('Faktur pajak tidak ditemukan atau sudah batal.');
    if (nilai('SELECT 1 FROM pajak_beli WHERE pajak_id=?', [$f['id']])) throw new Galat('Faktur ini sudah punya pasangan.');
    $id = array_values(array_unique(array_filter(array_map(fn($x) => is_int($x) || is_string($x) ? (int) $x : 0, (array) ($d['pembelian'] ?? [])))));
    sort($id);
    if (!$id || count($id) > 20) throw new Galat('Isi 1 sampai 20 pembelian.');
    $alasan = teks($d, 'alasan', 500);
    if ($alasan === '') throw new Galat('Tulis alasannya.');
    if (!in_array($d['yakin'] ?? '', YAKIN, true)) throw new Galat('Isi yakin: tinggi, sedang, atau rendah.');
    $batas = (int) setelan()['pajak_hari'];
    $sama = pemasok_penjual()[$f['npwp'] . '|' . $f['penjual']] ?? 0;
    foreach ($id as $x) {
        $b = satu("SELECT pemasok_id,substr(waktu,1,10) AS tanggal FROM pembelian WHERE id=? AND batal=0 AND jenis='beli' AND id NOT IN(SELECT pembelian_id FROM pajak_beli)", [$x]) ?? throw new Galat("Pembelian $x tidak ada atau sudah dipakai faktur lain.");
        $h = selisih_hari($f['tanggal'], $b['tanggal']);
        if ($h < 0 || $h > $batas) throw new Galat("Pembelian $x di luar batas $batas hari sebelum tanggal faktur.");
        if ($sama && $b['pemasok_id'] !== $sama) throw new Galat("Pembelian $x dari pemasok lain.");
    }
    $isi = implode(',', $id);
    if (nilai("SELECT 1 FROM saran_pajak WHERE pajak_id=? AND pembelian=? AND status='tolak'", [$f['id'], $isi])) throw new Galat('Saran yang sama sudah ditolak.');
    q("DELETE FROM saran_pajak WHERE pajak_id=? AND status='baru'", [$f['id']]);
    return sisip('INSERT INTO saran_pajak(pajak_id,pembelian,alasan,yakin,waktu) VALUES(?,?,?,?,?)', [$f['id'], $isi, $alasan, $d['yakin'], sekarang()]);
}

function terima_catatan(array $d): int
{
    $kunci = teks($d, 'kunci', 80);
    if (!empty($d['tutup'])) {
        q('UPDATE catatan_agen SET selesai_waktu=? WHERE kunci=? AND selesai_waktu IS NULL', [sekarang(), $kunci]);
        return (int) nilai('SELECT id FROM catatan_agen WHERE kunci=?', [$kunci]);
    }
    $judul = teks($d, 'judul', 120);
    $isi = teks($d, 'isi', 2000);
    if (!preg_match('/^[a-z0-9-]{3,80}$/', $kunci)) throw new Galat('Kunci catatan: huruf kecil, angka, dan tanda minus.');
    if ($judul === '' || $isi === '') throw new Galat('Judul dan isi catatan wajib diisi.');
    $ada = satu('SELECT * FROM catatan_agen WHERE kunci=?', [$kunci]);
    // Yang ditandai selesai oleh orang tidak muncul lagi. Yang ditutup asisten sendiri boleh dibuka kembali.
    if ($ada && $ada['selesai_waktu'] && $ada['selesai_oleh']) throw new Galat('Catatan ini sudah ditandai selesai.');
    if ($ada) { q('UPDATE catatan_agen SET judul=?,isi=?,waktu=?,selesai_waktu=NULL WHERE id=?', [$judul, $isi, sekarang(), $ada['id']]); return $ada['id']; }
    if (nilai('SELECT COUNT(*) FROM catatan_agen WHERE selesai_waktu IS NULL') >= 20) throw new Galat('Sudah ada 20 catatan yang belum selesai.');
    return sisip('INSERT INTO catatan_agen(kunci,judul,isi,waktu) VALUES(?,?,?,?)', [$kunci, $judul, $isi, sekarang()]);
}

/** Saran yang masih berlaku: fakturnya belum cocok dan semua pembeliannya belum dipakai. */
function daftar_saran(): array
{
    $r = [];
    foreach (semua("SELECT s.id,s.pembelian,s.alasan,s.yakin,s.waktu,p.nomor,p.tanggal,p.penjual,p.referensi,p.harga,p.ppn,p.ppnbm FROM saran_pajak s JOIN pajak_masukan p ON p.id=s.pajak_id
        WHERE s.status='baru' AND p.batal=0 AND p.id NOT IN(SELECT pajak_id FROM pajak_beli) ORDER BY p.tanggal DESC,s.id") as $s) {
        $id = array_map('intval', explode(',', $s['pembelian']));
        $b = semua('SELECT b.id,b.nomor,b.total,substr(b.waktu,1,10) AS tanggal,g.nama AS pemasok FROM pembelian b JOIN pemasok g ON g.id=b.pemasok_id
            WHERE b.batal=0 AND b.id IN(' . implode(',', $id) . ') AND b.id NOT IN(SELECT pembelian_id FROM pajak_beli) ORDER BY b.waktu', []);
        if (count($b) !== count($id)) continue;
        $jumlah = array_sum(array_column($b, 'total'));
        // Selisih dihitung di sini, bukan diambil dari tulisan AI.
        $beda = array_map(fn($n) => $jumlah - $n, nilai_faktur($s));
        usort($beda, fn($x, $y) => abs($x) <=> abs($y));
        $r[] = ['pembelian' => $b, 'jumlah' => $jumlah, 'nilai' => $jumlah - $beda[0], 'selisih' => $beda[0]] + $s;
    }
    return $r;
}

function kabar_agen(): array
{
    return ['saran' => count(daftar_saran()), 'catatan' => semua('SELECT id,judul,isi,waktu FROM catatan_agen WHERE selesai_waktu IS NULL ORDER BY waktu DESC')];
}

function selesai_catatan_agen(int $id, int $user): void
{
    if (!q('UPDATE catatan_agen SET selesai_waktu=?,selesai_oleh=? WHERE id=? AND selesai_waktu IS NULL', [sekarang(), $user, $id])->rowCount()) throw new Galat('Catatan tidak ditemukan. Muat ulang halaman.');
}

function putus_saran(array $d, int $user): void
{
    transaksi(function () use ($d, $user) {
        $id = (int) ($d['id'] ?? 0);
        $s = array_column(daftar_saran(), null, 'id')[$id] ?? throw new Galat('Saran ini sudah tidak berlaku. Muat ulang halaman.');
        $terima = !empty($d['terima']);
        if ($terima) tulis_pasangan_pajak(['id' => nilai('SELECT pajak_id FROM saran_pajak WHERE id=?', [$id]), 'pembelian' => array_column($s['pembelian'], 'id')]);
        q('UPDATE saran_pajak SET status=?,putus_waktu=?,putus_oleh=? WHERE id=?', [$terima ? 'terima' : 'tolak', sekarang(), $user, $id]);
    });
}
