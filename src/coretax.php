<?php
declare(strict_types=1);

/*
 * Pajak Masukan dari ekspor Coretax (.xlsx atau .csv). Kolom dikenali dari judulnya, urutannya bebas.
 *
 * Faktur pajak hanya disimpan sebagai catatan pajak dan dicocokkan dengan pembelian yang sudah ada.
 * Tidak pernah menambah pembelian, utang pemasok, stok, atau laba.
 */

const KOLOM_CORETAX = [
    'nomor' => '~^(nomor|no) (seri )?faktur( pajak)?$|^tax invoice number$~',
    'tanggal' => '~^(tanggal|tgl) faktur( pajak)?$|^tax invoice date$~',
    'npwp' => '~^(npwp|nik npwp|npwp nik) penjual$|^seller (tin|npwp)$~',
    'penjual' => '~^nama penjual( .*)?$|^seller name$|^seller taxpayer name$~',
    'masa' => '~^masa( pajak)?$|^tax period$~',
    'tahun' => '~^tahun( pajak)?$|^tax year$~',
    'masa_kredit' => '~^masa( pajak)? pengkredit(an|kan)$~',
    'tahun_kredit' => '~^tahun( pajak)? pengkredit(an|kan)$~',
    'status' => '~^status( faktur)?( pajak)?$|^(tax )?invoice status$~',
    'harga' => '~^harga jual~',
    'dpp' => '~^dpp( .*)?$|^dasar pengenaan pajak~',
    'ppn' => '~^ppn( rupiah| rp)?$|^vat$~',
    'ppnbm' => '~^ppnbm( .*)?$|^stlg$~',
    'referensi' => '~^referensi$|^reference$~',
];

function impor_coretax_unggahan(array $f, bool $simpan): array
{
    $berkas = [];
    foreach ((array) ($f['tmp_name'] ?? []) as $i => $tmp) {
        $nama = (string) ($f['name'][$i] ?? 'berkas');
        if (($f['error'][$i] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) throw new Galat("$nama gagal diunggah. Mungkin terlalu besar.");
        $berkas["$nama#$i"] = $tmp;
    }
    return impor_coretax($berkas, $simpan);
}

/** @param array<string,string> $berkas nama berkas => jalur */
function impor_coretax(array $berkas, bool $simpan): array
{
    if (!$berkas) throw new Galat('Pilih berkas Coretax dulu.');
    $faktur = $catatan = [];
    foreach ($berkas as $nama => $jalur) {
        $nama = preg_replace('/#\d+$/', '', (string) $nama);
        try { [$f, $c] = baca_coretax(baca_tabel($jalur)); } catch (Galat $e) { throw new Galat("$nama: " . $e->getMessage() . '.'); }
        $faktur = $f + $faktur;
        foreach ($c as $x) $catatan[] = "$nama, $x";
    }
    return transaksi(function () use ($faktur, $catatan) {
        $baru = $ubah = 0;
        foreach ($faktur as $f) {
            $id = nilai('SELECT id FROM pajak_masukan WHERE nomor=?', [$f['nomor']]);
            if ($id) {
                $ubah++;
                q('UPDATE pajak_masukan SET ' . implode(',', array_map(fn($k) => "$k=?", array_keys($f))) . ',waktu_impor=? WHERE id=?', [...array_values($f), sekarang(), $id]);
            } else {
                $baru++;
                q('INSERT INTO pajak_masukan(' . implode(',', array_keys($f)) . ',waktu_impor) VALUES(' . str_repeat('?,', count($f)) . '?)', [...array_values($f), sekarang()]);
            }
        }
        q('DELETE FROM pajak_beli WHERE pajak_id IN (SELECT id FROM pajak_masukan WHERE batal=1)');
        cocokkan_pajak();
        $sah = array_filter($faktur, fn($f) => !$f['batal']);
        $cocok = 0;
        foreach ($sah as $f) if (nilai('SELECT 1 FROM pajak_beli b JOIN pajak_masukan p ON p.id=b.pajak_id WHERE p.nomor=?', [$f['nomor']])) $cocok++;
        return ['baru' => $baru, 'ubah' => $ubah, 'batal' => count($faktur) - count($sah), 'harga' => array_sum(array_column($sah, 'harga')), 'ppn' => array_sum(array_map(fn($f) => tanpa_ppn($f['nomor']) ? 0 : $f['ppn'], $sah)),
            'ppn_bebas' => array_sum(array_map(fn($f) => tanpa_ppn($f['nomor']) ? $f['ppn'] : 0, $sah)), 'dobel' => faktur_dobel(array_column($sah, 'nomor')),
            'cocok' => $cocok, 'belum' => count($sah) - $cocok, 'catatan' => $catatan];
    }, $simpan);
}

/** Kode transaksi 07 (tidak dipungut) dan 08 (dibebaskan): PPN tercantum, tetapi tidak dibayar dan tidak dikreditkan. */
function tanpa_ppn(string $nomor): bool { return in_array(substr($nomor, 0, 2), ['07', '08'], true); }

/** Kelompok faktur berlaku yang penjual, referensi, dan nilainya sama. Kuncinya berubah jika ada faktur baru di kelompok itu. */
function kelompok_dobel(): array
{
    $r = [];
    foreach (semua("SELECT p.id,p.nomor,p.tanggal,p.npwp,p.penjual,p.referensi,p.harga,p.ppn FROM pajak_masukan p WHERE p.batal=0 AND p.referensi<>'' AND EXISTS(SELECT 1 FROM pajak_masukan x
        WHERE x.id<>p.id AND x.batal=0 AND x.npwp=p.npwp AND x.referensi=p.referensi AND x.harga=p.harga) ORDER BY p.tanggal,p.nomor") as $f) {
        $k = "{$f['npwp']}|{$f['referensi']}|{$f['harga']}";
        $r[$k] ??= ['penjual' => $f['penjual'], 'referensi' => $f['referensi'], 'harga' => $f['harga'], 'faktur' => []];
        $r[$k]['faktur'][] = ['id' => $f['id'], 'nomor' => $f['nomor'], 'tanggal' => $f['tanggal']];
    }
    $selesai = array_column(semua('SELECT c.kunci,c.waktu,u.nama AS oleh FROM catatan_selesai c LEFT JOIN pengguna u ON u.id=c.pengguna_id'), null, 'kunci');
    return array_values(array_map(function ($g) use ($selesai) {
        $kunci = 'dobel:' . implode(',', array_column($g['faktur'], 'nomor'));
        return $g + ['kunci' => $kunci, 'selesai' => $selesai[$kunci] ?? null];
    }, $r));
}

/** Catatan untuk dashboard yang belum ditandai selesai. */
function catatan_dashboard(): array { return array_values(array_filter(kelompok_dobel(), fn($g) => !$g['selesai'])); }

function tandai_catatan(array $d, int $user): void
{
    $kunci = teks($d, 'kunci', 1000);
    if (!in_array($kunci, array_column(kelompok_dobel(), 'kunci'), true)) throw new Galat('Catatan tidak ditemukan. Muat ulang halaman.');
    if (!empty($d['buka'])) q('DELETE FROM catatan_selesai WHERE kunci=?', [$kunci]);
    else q('INSERT OR REPLACE INTO catatan_selesai VALUES(?,?,?)', [$kunci, sekarang(), $user]);
}

/** Nomor faktur yang mungkin dobel. */
function faktur_dobel(?array $hanya = null): array
{
    $r = array_merge([], ...array_map(fn($g) => array_column($g['faktur'], 'nomor'), kelompok_dobel()));
    return $hanya === null ? $r : array_values(array_intersect($r, $hanya));
}

/** .xlsx atau .csv menjadi daftar baris. */
function baca_tabel(string $jalur): array
{
    if (file_get_contents($jalur, false, null, 0, 2) === 'PK') return array_values(baca_xlsx($jalur));
    $isi = (string) file_get_contents($jalur, false, null, 0, 30_000_000);
    if (str_starts_with($isi, "\xEF\xBB\xBF")) $isi = substr($isi, 3);
    if (!mb_check_encoding($isi, 'UTF-8') || str_contains($isi, "\0")) throw new Galat('bukan berkas .xlsx atau .csv');
    $awal = strtok($isi, "\n") ?: '';
    $pisah = array_reduce([',', ';', "\t"], fn($a, $b) => substr_count($awal, $b) > substr_count($awal, $a) ? $b : $a, ',');
    $a = fopen('php://memory', 'r+');
    fwrite($a, $isi);
    rewind($a);
    $r = [];
    while (($b = fgetcsv($a, null, $pisah, '"', '')) !== false) $r[] = array_filter(array_map(fn($x) => trim((string) $x), $b), fn($x) => $x !== '');
    return $r;
}

/** @return array{0: array<string,array>, 1: list<string>} faktur menurut nomor, dan catatan baris yang dilewati */
function baca_coretax(array $baris): array
{
    $kol = [];
    foreach (array_slice($baris, 0, 15, true) as $n => $b) {
        $ini = [];
        foreach ($b as $k => $v) {
            $v = trim(preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($v)));
            foreach (KOLOM_CORETAX as $nama => $pola) if (!isset($ini[$nama]) && preg_match($pola, $v)) { $ini[$nama] = $k; break; }
            if (str_contains($v, 'pembeli')) $pembeli = true;
        }
        if (isset($ini['nomor'], $ini['tanggal'])) { $kol = $ini; $mulai = $n + 1; break; }
    }
    if (!$kol) throw new Galat('judul kolom Nomor Faktur Pajak dan Tanggal Faktur Pajak tidak ditemukan');
    if (!isset($kol['penjual'])) throw new Galat(isset($pembeli) ? 'ini tampaknya Pajak Keluaran. Ekspor dari menu Pajak Masukan' : 'kolom Nama Penjual tidak ditemukan');
    if (!isset($kol['ppn']) || !isset($kol['harga']) && !isset($kol['dpp'])) throw new Galat('kolom DPP atau PPN tidak ditemukan');
    $r = $catatan = [];
    foreach (array_slice($baris, $mulai, null, true) as $n => $b) {
        $x = fn($k) => isset($kol[$k]) ? (string) ($b[$kol[$k]] ?? '') : '';
        if ($x('nomor') === '' && $x('penjual') === '') continue; // baris kosong atau total
        $label = 'baris ' . ($n + 1);
        $nomor = preg_replace('/[.\-\s\']/', '', $x('nomor'));
        if (!preg_match('/^\d{13,20}$/', $nomor)) { $catatan[] = "$label: nomor faktur \"{$x('nomor')}\" tidak lengkap, dilewati."; continue; }
        try {
            $tgl = substr(tanggal_accurate(preg_replace('~^(\d{1,2})-(\d{1,2})-(\d{4})~', '$1/$2/$3', $x('tanggal'))), 0, 10);
            $harga = uang_coretax($x('harga') !== '' ? $x('harga') : $x('dpp'));
            $dpp = uang_coretax($x('dpp') !== '' ? $x('dpp') : $x('harga'));
            $ppn = uang_coretax($x('ppn'));
            $ppnbm = uang_coretax($x('ppnbm'));
        } catch (Galat $e) { $catatan[] = "$label: " . $e->getMessage() . ', dilewati.'; continue; }
        $status = mb_substr($x('status'), 0, 60);
        $r["f$nomor"] = ['nomor' => $nomor, 'tanggal' => $tgl, 'npwp' => mb_substr(preg_replace('/\D/', '', $x('npwp')), 0, 30), 'penjual' => mb_substr($x('penjual'), 0, 200),
            'masa' => masa_coretax($x('masa'), $x('tahun')), 'masa_kredit' => masa_coretax($x('masa_kredit'), $x('tahun_kredit')), 'status' => $status,
            // AMENDED = sudah diganti faktur lain, jadi nilainya tidak dihitung lagi.
            'batal' => preg_match('/cancel|batal|delete|reject|invalid|amended|diganti/i', $status) ? 1 : 0,
            'harga' => $harga, 'dpp' => $dpp, 'ppn' => $ppn, 'ppnbm' => $ppnbm, 'referensi' => mb_substr($x('referensi'), 0, 100)];
    }
    if (!$r) throw new Galat('tidak ada faktur yang terbaca' . ($catatan ? " ({$catatan[0]})" : ''));
    return [$r, $catatan];
}

/** "1.234.567,00", "1,234,567.00", "1234567.5", atau "1234567" menjadi rupiah bulat. */
function uang_coretax(string $v): int
{
    $v = preg_replace('/^Rp\.?|\s/i', '', $v);
    if ($v === '' || $v === '-') return 0;
    if (preg_match('/^-?\d{1,3}(\.\d{3})+(,\d+)?$/', $v) || preg_match('/^-?\d+,\d{1,2}$/', $v)) $v = str_replace(['.', ','], ['', '.'], $v);
    elseif (preg_match('/^-?\d{1,3}(,\d{3})+(\.\d+)?$/', $v)) $v = str_replace(',', '', $v);
    if (!is_numeric($v)) throw new Galat("nilai \"$v\" tidak terbaca");
    return (int) round((float) $v);
}

/** Masa "Januari", "1", atau "01" dan tahun menjadi "2026-01"; kosong jika tidak ada. */
function masa_coretax(string $masa, string $tahun): string
{
    $b = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'mei' => 5, 'may' => 5, 'jun' => 6, 'jul' => 7, 'agu' => 8, 'aug' => 8, 'sep' => 9, 'okt' => 10, 'oct' => 10, 'nov' => 11, 'des' => 12, 'dec' => 12];
    $m = is_numeric($masa) ? (int) $masa : ($b[mb_strtolower(mb_substr($masa, 0, 3))] ?? 0);
    return $m >= 1 && $m <= 12 && preg_match('/^20\d\d/', $tahun) ? sprintf('%s-%02d', substr($tahun, 0, 4), $m) : '';
}

/** Nama perusahaan dianggap sama jika dua kata pentingnya sama (satu, jika namanya hanya satu kata). */
function nama_mirip(string $a, string $b): bool
{
    $kata = fn($s) => array_values(array_unique(array_diff(preg_split('/[^A-Z0-9]+/', mb_strtoupper($s), -1, PREG_SPLIT_NO_EMPTY), ['PT', 'CV', 'UD', 'PD', 'TB', 'TBK', 'PERSERO', 'INDONESIA'])));
    [$a, $b] = [$kata($a), $kata($b)];
    return $a && $b && count(array_intersect($a, $b)) >= min(2, count($a), count($b));
}

/**
 * Pasangkan faktur dengan satu pembelian: pemasok sama, dan nomor fakturnya sama dengan referensi, atau
 * selisih nilai paling banyak Rp 1.000. Hanya pembelian bertanggal sama dengan faktur sampai n hari sebelumnya
 * (setelan pajak_hari) yang dipakai. Tanggal terdekat didahulukan. Pasangan yang sudah tersimpan tidak dilepas.
 * Faktur gabungan beberapa pembelian dipasangkan oleh pengguna.
 */
function cocokkan_pajak(): int
{
    q('DELETE FROM pajak_beli WHERE pembelian_id IN (SELECT id FROM pembelian WHERE batal=1)');
    $beli = semua("SELECT b.id,b.total,b.faktur,substr(b.waktu,1,10) AS tgl,b.pemasok_id,g.nama FROM pembelian b JOIN pemasok g ON g.id=b.pemasok_id
        WHERE b.batal=0 AND b.jenis='beli' AND b.id NOT IN (SELECT pembelian_id FROM pajak_beli)");
    $pemasok = pemasok_penjual();
    $batas = (int) setelan()['pajak_hari'];
    $calon = [];
    foreach (semua('SELECT * FROM pajak_masukan WHERE batal=0 AND id NOT IN (SELECT pajak_id FROM pajak_beli)') as $f) foreach ($beli as $b) {
        if (($pemasok[$f['npwp'] . '|' . $f['penjual']] ?? 0) !== $b['pemasok_id']) continue;
        $a = preg_replace('/\D/', '', $b['faktur']);
        $hari = (int) round((strtotime($f['tanggal']) - strtotime($b['tgl'])) / 86400);
        if ($hari < 0 || $hari > $batas) continue;
        if (strlen($a) >= 6 && $a === preg_replace('/\D/', '', $f['referensi'])) $calon[] = [-1, $f['id'], $b['id']];
        elseif (min(array_map(fn($n) => abs($b['total'] - $n), nilai_faktur($f))) <= 1000) $calon[] = [$hari, $f['id'], $b['id']];
    }
    sort($calon);
    $pf = $pb = [];
    foreach ($calon as [, $f, $b]) {
        if (isset($pf[$f]) || isset($pb[$b])) continue;
        $pf[$f] = $pb[$b] = true;
        q('INSERT INTO pajak_beli VALUES(?,?)', [$b, $f]);
    }
    return count($pf);
}

function hari_pajak_sah(mixed $n): int
{
    if (!preg_match('/^\d{1,3}$/', trim((string) $n)) || (int) $n > 365) throw new Galat('Batas hari pencocokan pajak harus angka 0 sampai 365.');
    return (int) $n;
}

function simpan_hari_pajak(mixed $n): void
{
    q("INSERT OR REPLACE INTO setelan VALUES('pajak_hari',?)", [(string) hari_pajak_sah($n)]);
}

/** Nilai pembelian yang mungkin dicatat toko: tanpa PPN, atau dengan PPN jika PPN-nya memang dibayar. */
function nilai_faktur(array $f): array
{
    return tanpa_ppn($f['nomor']) ? [$f['harga']] : [$f['harga'] + $f['ppn'] + $f['ppnbm'], $f['harga']];
}

/** @return array<string,int> "npwp|penjual" => id pemasok, dari pasangan yang sudah ada lalu dari kemiripan nama */
function pemasok_penjual(): array
{
    $kenal = array_column(semua("SELECT p.npwp,MIN(b.pemasok_id) AS id FROM pajak_masukan p JOIN pajak_beli x ON x.pajak_id=p.id JOIN pembelian b ON b.id=x.pembelian_id WHERE p.npwp<>'' GROUP BY p.npwp"), 'id', 'npwp');
    $pemasok = semua('SELECT id,nama FROM pemasok WHERE aktif=1');
    $r = [];
    foreach (semua('SELECT DISTINCT npwp,penjual FROM pajak_masukan') as $f) {
        $id = $kenal[$f['npwp']] ?? 0;
        if (!$id) foreach ($pemasok as $p) if (nama_mirip($f['penjual'], $p['nama'])) { $id = $p['id']; break; }
        if ($id) $r[$f['npwp'] . '|' . $f['penjual']] = (int) $id;
    }
    return $r;
}

function daftar_pajak(array $g): array
{
    $r = rentang($g);
    $faktur = semua('SELECT * FROM pajak_masukan WHERE tanggal BETWEEN ? AND ? ORDER BY tanggal DESC,id DESC', [$g['dari'], $g['sampai']]);
    $pasangan = [];
    foreach (semua('SELECT x.pajak_id,b.id,b.nomor,b.total,substr(b.waktu,1,10) AS tanggal,g.nama AS pemasok FROM pajak_beli x JOIN pembelian b ON b.id=x.pembelian_id
        JOIN pemasok g ON g.id=b.pemasok_id WHERE b.batal=0 ORDER BY b.waktu') as $b) $pasangan[$b['pajak_id']][] = $b;
    $dobel = [];
    foreach (kelompok_dobel() as $k) foreach ($k['faktur'] as $x) $dobel[$x['nomor']] = ['kunci' => $k['kunci'], 'selesai' => $k['selesai']];
    // Bandingkan per pemasok: nilai faktur pajak dan nilai pembelian pada tanggal yang sama.
    $banding = [];
    foreach (semua("SELECT b.pemasok_id AS id,g.nama,COUNT(*) AS beli,SUM(b.total) AS nilai_beli FROM pembelian b JOIN pemasok g ON g.id=b.pemasok_id
        WHERE b.batal=0 AND b.jenis='beli' AND b.waktu BETWEEN ? AND ? GROUP BY b.pemasok_id", $r) as $b) $banding[$b['id']] = $b + ['faktur' => 0, 'nilai_faktur' => 0];
    $pemasok = pemasok_penjual();
    $nama = array_column(semua('SELECT id,nama FROM pemasok'), 'nama', 'id');
    foreach ($faktur as &$f) {
        $f['beli'] = $pasangan[$f['id']] ?? [];
        $f['bebas'] = tanpa_ppn($f['nomor']);
        $f['dobel'] = $dobel[$f['nomor']] ?? null;
        if ($f['batal']) continue;
        $k = $pemasok[$f['npwp'] . '|' . $f['penjual']] ?? 'x' . $f['penjual'];
        $banding[$k] ??= ['nama' => $nama[$k] ?? $f['penjual'], 'beli' => 0, 'nilai_beli' => 0, 'faktur' => 0, 'nilai_faktur' => 0];
        $banding[$k]['faktur']++;
        $banding[$k]['nilai_faktur'] += nilai_faktur($f)[0];
    }
    unset($f);
    usort($banding, fn($a, $b) => max($b['nilai_beli'], $b['nilai_faktur']) <=> max($a['nilai_beli'], $a['nilai_faktur']));
    return [
        'faktur' => $faktur, 'banding' => $banding,
        'beli' => satu("SELECT COUNT(*) AS jumlah,COALESCE(SUM(total),0) AS nilai FROM pembelian WHERE batal=0 AND jenis='beli' AND waktu BETWEEN ? AND ?
            AND id NOT IN (SELECT pembelian_id FROM pajak_beli)", $r),
        'semua' => (int) nilai('SELECT COUNT(*) FROM pajak_masukan'),
    ];
}

/** Pembelian yang mungkin menjadi pasangan: yang sudah dipilih, lalu pemasok yang sama, lalu tanggal terdekat. */
function calon_pajak(int $id): array
{
    $f = satu('SELECT * FROM pajak_masukan WHERE id=?', [$id]) ?? throw new Galat('Faktur pajak tidak ditemukan.');
    $pms = pemasok_penjual()[$f['npwp'] . '|' . $f['penjual']] ?? 0;
    return semua("SELECT b.id,b.nomor,b.total,substr(b.waktu,1,10) AS tanggal,g.nama AS pemasok,x.pajak_id IS NOT NULL AS dipilih,b.pemasok_id=? AS sama FROM pembelian b
        JOIN pemasok g ON g.id=b.pemasok_id LEFT JOIN pajak_beli x ON x.pembelian_id=b.id
        WHERE b.batal=0 AND b.jenis='beli' AND (x.pajak_id=? OR x.pajak_id IS NULL AND substr(b.waktu,1,10) BETWEEN date(?,?) AND ?)
        ORDER BY dipilih DESC,b.pemasok_id=? DESC,ABS(julianday(substr(b.waktu,1,10))-julianday(?)),b.id LIMIT 80",
        [$pms, $id, $f['tanggal'], '-' . (int) setelan()['pajak_hari'] . ' days', $f['tanggal'], $pms, $f['tanggal']]);
}

function pasangkan_pajak(array $d): void { transaksi(fn() => tulis_pasangan_pajak($d)); }

/** Dipanggil di dalam transaksi. */
function tulis_pasangan_pajak(array $d): void
{
    $id = (int) ($d['id'] ?? 0);
    if (!nilai('SELECT 1 FROM pajak_masukan WHERE id=? AND batal=0', [$id])) throw new Galat('Faktur pajak tidak ditemukan atau sudah batal.');
    q('DELETE FROM pajak_beli WHERE pajak_id=?', [$id]);
    foreach (array_unique(array_map('intval', (array) ($d['pembelian'] ?? []))) as $b) {
        if (!nilai("SELECT 1 FROM pembelian WHERE id=? AND batal=0 AND jenis='beli'", [$b])) throw new Galat('Pembelian tidak ditemukan.');
        if (nilai('SELECT 1 FROM pajak_beli WHERE pembelian_id=?', [$b])) throw new Galat('Pembelian itu sudah dipakai faktur pajak lain.');
        q('INSERT INTO pajak_beli VALUES(?,?)', [$b, $id]);
    }
}
