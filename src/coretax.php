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
        q('UPDATE pajak_masukan SET pembelian_id=NULL WHERE batal=1');
        cocokkan_pajak();
        $sah = array_filter($faktur, fn($f) => !$f['batal']);
        $cocok = 0;
        foreach ($sah as $f) if (nilai('SELECT pembelian_id FROM pajak_masukan WHERE nomor=?', [$f['nomor']])) $cocok++;
        return ['baru' => $baru, 'ubah' => $ubah, 'batal' => count($faktur) - count($sah), 'harga' => array_sum(array_column($sah, 'harga')), 'ppn' => array_sum(array_column($sah, 'ppn')),
            'cocok' => $cocok, 'belum' => count($sah) - $cocok, 'catatan' => $catatan];
    }, $simpan);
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
            'harga' => $harga, 'dpp' => $dpp, 'ppn' => $ppn, 'ppnbm' => $ppnbm];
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
 * Pasangkan faktur dengan pembelian: pemasok sama, selisih nilai paling banyak Rp 1.000, jarak paling jauh 31 hari.
 * Nilai pembelian bisa tanpa atau dengan PPN. Tanggal terdekat didahulukan dan satu pembelian dipakai sekali.
 */
function cocokkan_pajak(): int
{
    q('UPDATE pajak_masukan SET pembelian_id=NULL WHERE pembelian_id IN (SELECT id FROM pembelian WHERE batal=1)');
    $beli = semua("SELECT b.id,b.total,substr(b.waktu,1,10) AS tgl,b.pemasok_id,g.nama FROM pembelian b JOIN pemasok g ON g.id=b.pemasok_id
        WHERE b.batal=0 AND b.jenis='beli' AND b.id NOT IN (SELECT pembelian_id FROM pajak_masukan WHERE pembelian_id IS NOT NULL)");
    // Pasangan yang pernah dipilih mengajarkan nama: NPWP penjual => pemasok.
    $kenal = [];
    foreach (semua("SELECT DISTINCT p.npwp,b.pemasok_id FROM pajak_masukan p JOIN pembelian b ON b.id=p.pembelian_id WHERE p.npwp<>''") as $k) $kenal[$k['npwp']][$k['pemasok_id']] = true;
    $mirip = $calon = [];
    foreach (semua('SELECT id,tanggal,npwp,penjual,harga,ppn,ppnbm FROM pajak_masukan WHERE batal=0 AND pembelian_id IS NULL') as $f) foreach ($beli as $b) {
        if (min(abs($b['total'] - $f['harga']), abs($b['total'] - $f['harga'] - $f['ppn'] - $f['ppnbm'])) > 1000) continue;
        $hari = abs(strtotime($b['tgl']) - strtotime($f['tanggal'])) / 86400;
        if ($hari > 31) continue;
        if (isset($kenal[$f['npwp']][$b['pemasok_id']]) || ($mirip[$f['penjual']][$b['nama']] ??= nama_mirip($f['penjual'], $b['nama']))) $calon[] = [$hari, $f['id'], $b['id']];
    }
    sort($calon);
    $pf = $pb = [];
    foreach ($calon as [, $f, $b]) {
        if (isset($pf[$f]) || isset($pb[$b])) continue;
        $pf[$f] = $pb[$b] = true;
        q('UPDATE pajak_masukan SET pembelian_id=? WHERE id=?', [$b, $f]);
    }
    return count($pf);
}

function daftar_pajak(array $g): array
{
    $r = rentang($g);
    $t = [$g['dari'], $g['sampai']];
    return [
        'faktur' => semua('SELECT p.*,b.nomor AS beli_nomor,b.total AS beli_total,substr(b.waktu,1,10) AS beli_tanggal,g.nama AS pemasok FROM pajak_masukan p
            LEFT JOIN pembelian b ON b.id=p.pembelian_id LEFT JOIN pemasok g ON g.id=b.pemasok_id WHERE p.tanggal BETWEEN ? AND ? ORDER BY p.tanggal DESC,p.id DESC', $t),
        'beli' => satu("SELECT COUNT(*) AS jumlah,COALESCE(SUM(total),0) AS nilai FROM pembelian WHERE batal=0 AND jenis='beli' AND waktu BETWEEN ? AND ?
            AND id NOT IN (SELECT pembelian_id FROM pajak_masukan WHERE pembelian_id IS NOT NULL)", $r),
        'semua' => (int) nilai('SELECT COUNT(*) FROM pajak_masukan'),
    ];
}

/** Pembelian yang mungkin menjadi pasangan, paling dekat nilainya di atas. */
function calon_pajak(int $id): array
{
    $f = satu('SELECT * FROM pajak_masukan WHERE id=?', [$id]) ?? throw new Galat('Faktur pajak tidak ditemukan.');
    return semua("SELECT b.id,b.nomor,b.total,substr(b.waktu,1,10) AS tanggal,g.nama AS pemasok FROM pembelian b JOIN pemasok g ON g.id=b.pemasok_id
        WHERE b.batal=0 AND b.jenis='beli' AND substr(b.waktu,1,10) BETWEEN date(?,'-60 days') AND date(?,'+60 days')
        ORDER BY MIN(ABS(b.total-?),ABS(b.total-?)),b.waktu LIMIT 60", [$f['tanggal'], $f['tanggal'], $f['harga'], $f['harga'] + $f['ppn'] + $f['ppnbm']]);
}

function pasangkan_pajak(array $d): void
{
    $beli = (int) ($d['pembelian_id'] ?? 0) ?: null;
    if ($beli && !nilai("SELECT 1 FROM pembelian WHERE id=? AND batal=0 AND jenis='beli'", [$beli])) throw new Galat('Pembelian tidak ditemukan.');
    if (!q('UPDATE pajak_masukan SET pembelian_id=? WHERE id=? AND batal=0', [$beli, (int) ($d['id'] ?? 0)])->rowCount()) throw new Galat('Faktur pajak tidak ditemukan atau sudah batal.');
}
