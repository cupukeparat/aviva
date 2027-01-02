<?php
declare(strict_types=1);

/*
 * Impor dari ekspor Excel Accurate: Daftar Barang, Daftar Pelanggan, Daftar Pemasok,
 * Rincian Penjualan per Pelanggan, Rincian Pembelian per Pemasok. Beberapa berkas rincian
 * boleh diunggah sekaligus (misalnya buku lama dan buku baru).
 *
 * Impor selalu mengganti seluruh data impor sebelumnya, dan hanya boleh selama belum ada
 * transaksi yang dibuat di aplikasi ini.
 */

/** Baca lembar pertama .xlsx menjadi [nomor baris => [nomor kolom => isi]]. */
function baca_xlsx(string $jalur): array
{
    $zip = new ZipArchive();
    if ($zip->open($jalur, ZipArchive::RDONLY) !== true) throw new Galat('bukan berkas Excel .xlsx');
    $ambil = function (string $n) use ($zip): ?string {
        $st = $zip->statName($n);
        if (!$st) return null;
        if ($st['size'] > 60_000_000) throw new Galat('berkas terlalu besar');
        return $zip->getFromName($n) ?: null;
    };
    $muat = function (string $xml): SimpleXMLElement {
        $x = simplexml_load_string($xml, options: LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
        return $x ?: throw new Galat('isi berkas Excel rusak');
    };
    // Teks bisa polos (<t>) atau terpotong per gaya huruf (<r><t>).
    $gabung = function (SimpleXMLElement $x): string {
        $t = (string) $x->t;
        foreach ($x->r as $r) $t .= (string) $r->t;
        return $t;
    };
    $teks = [];
    if ($s = $ambil('xl/sharedStrings.xml')) foreach ($muat($s)->si as $si) {
        $teks[] = $gabung($si);
    }
    $lembar = $ambil('xl/worksheets/sheet1.xml');
    for ($i = 0; !$lembar && $i < $zip->numFiles; $i++) {
        if (preg_match('~^xl/worksheets/[^/]+\.xml$~', (string) $zip->getNameIndex($i))) $lembar = $ambil($zip->getNameIndex($i));
    }
    if (!$lembar) throw new Galat('lembar kerja tidak ditemukan');
    $r = [];
    foreach ($muat($lembar)->sheetData->row as $b) {
        foreach ($b->c as $c) {
            preg_match('/^([A-Z]+)(\d+)$/', (string) $c['r'], $m);
            if (!$m) continue;
            $k = 0;
            foreach (str_split($m[1]) as $h) $k = $k * 26 + ord($h) - 64;
            $v = match ((string) $c['t']) { 's' => $teks[(int) $c->v] ?? '', 'inlineStr' => isset($c->is) ? $gabung($c->is) : '', default => (string) $c->v };
            if (trim($v) !== '') $r[(int) $m[2]][$k - 1] = trim($v);
        }
    }
    return $r;
}

function tanggal_accurate(string $v): string
{
    if (is_numeric($v)) return gmdate('Y-m-d H:i:s', (int) round(((float) $v - 25569) * 86400)); // nomor seri Excel
    if (preg_match('~^(\d{1,2})/(\d{1,2})/(\d{4})~', $v, $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) return sprintf('%04d-%02d-%02d 00:00:00', $m[3], $m[2], $m[1]);
    if (preg_match('~^\d{4}-\d{2}-\d{2}~', $v, $m)) return $m[0] . ' 00:00:00';
    throw new Galat("tanggal \"$v\" tidak terbaca");
}

/** Lembar daftar: baris pertama judul kolom. */
function baca_daftar(array $baris): array
{
    $judul = array_shift($baris);
    return array_map(function ($b) use ($judul) {
        $r = [];
        foreach ($judul as $k => $j) $r[$j] ??= $b[$k] ?? '';
        return $r;
    }, $baris);
}

/** Laporan rincian: nama pihak, lalu baris faktur, lalu subtotal. Total akhir dicocokkan. */
function baca_rincian(array $baris, string $pihak): array
{
    $kol = null;
    $nama = '';
    $faktur = [];
    $akhir = null;
    foreach ($baris as $no => $b) {
        if (!$kol) {
            if (!in_array('Nomor #', $b, true)) continue;
            foreach ($b as $k => $j) {
                if ($j === 'Nomor #') $kol['no'] = $k;
                elseif ($j === 'Tanggal') $kol['tgl'] = $k;
                elseif ($j === 'Keterangan') $kol['ket'] = $k;
                elseif (preg_match('/\(prime\)/i', $j)) $kol['nilai'] = $k;
            }
            if (count($kol) !== 4) throw new Galat('kolom laporan tidak lengkap');
            continue;
        }
        if (($b[$kol['no']] ?? '') === 'Nomor #') continue; // judul berulang di tiap halaman
        if (isset($b[$kol['no']], $b[$kol['tgl']])) {
            $faktur[] = ['nama' => $nama, 'nomor' => $b[$kol['no']], 'waktu' => tanggal_accurate($b[$kol['tgl']]),
                'ket' => $b[$kol['ket']] ?? '', 'nilai' => (float) ($b[$kol['nilai']] ?? 0)];
        } elseif (isset($b[$kol['no'] - 1])) $nama = $b[$kol['no'] - 1];
        elseif (isset($b[$kol['nilai']])) $akhir = (float) $b[$kol['nilai']];
    }
    $jumlah = array_sum(array_column($faktur, 'nilai'));
    if ($akhir === null || abs($jumlah - $akhir) > 1) throw new Galat("jumlah faktur tidak sama dengan total akhir laporan $pihak");
    return $faktur;
}

function impor_unggahan(array $f, bool $simpan, int $user): array
{
    $berkas = [];
    foreach ((array) ($f['tmp_name'] ?? []) as $i => $tmp) {
        $nama = (string) ($f['name'][$i] ?? 'berkas');
        if (($f['error'][$i] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) throw new Galat("$nama gagal diunggah. Mungkin terlalu besar.");
        $berkas[$nama] = $tmp;
    }
    return impor_accurate($berkas, $simpan, $user);
}

/** @param array<string,string> $berkas nama berkas => jalur */
function impor_accurate(array $berkas, bool $simpan, ?int $user): array
{
    $barang = $orang = [];
    $buku = ['piutang' => [], 'hutang' => []];
    foreach ($berkas as $nama => $jalur) {
        try {
            $b = baca_xlsx($jalur);
            $awal = implode('|', array_map(fn($x) => implode('|', $x), array_slice($b, 0, 6)));
            if (str_contains($awal, 'Kode Barang')) $barang = baca_daftar($b);
            elseif (str_contains($awal, 'ID Pelanggan')) $orang['piutang'] = baca_daftar($b);
            elseif (str_contains($awal, 'ID Pemasok')) $orang['hutang'] = baca_daftar($b);
            elseif (str_contains($awal, 'Rincian Penjualan per Pelanggan')) $buku['piutang'][] = baca_rincian($b, 'penjualan');
            elseif (str_contains($awal, 'Rincian Pembelian per Pemasok')) $buku['hutang'][] = baca_rincian($b, 'pembelian');
            else throw new Galat('jenis laporan tidak dikenal');
        } catch (Galat $e) { throw new Galat("$nama: " . $e->getMessage() . '.'); }
    }
    if (!$barang || count($orang) < 2) throw new Galat('Unggah Daftar Barang, Daftar Pelanggan, dan Daftar Pemasok bersama-sama.');
    return transaksi(function () use ($barang, $orang, $buku, $user) {
        if (nilai('SELECT (SELECT COUNT(*) FROM penjualan WHERE impor=0)+(SELECT COUNT(*) FROM pembelian WHERE impor=0)+(SELECT COUNT(*) FROM bayar)+(SELECT COUNT(*) FROM opname)')) {
            throw new Galat('Sudah ada transaksi di aplikasi ini. Impor akan menimpanya, jadi tidak dijalankan.');
        }
        q('UPDATE pesan_wa SET pelanggan_id=NULL');
        q("UPDATE pesanan SET pelanggan_id=NULL,item='[]'"); // memuat id barang lama
        q('DELETE FROM saran_pajak'); // memuat id pembelian lama
        foreach (['mutasi', 'penjualan_item', 'pembelian_item', 'penjualan', 'pembelian', 'satuan_jual', 'produk', 'pelanggan', 'pemasok'] as $t) q("DELETE FROM $t");
        $catatan = [];
        $h = ['barang' => impor_barang($barang, $user, $catatan)];
        foreach (BUKU as $arah => [$dok, $pihak]) $h[$dok] = impor_buku($arah, $orang[$arah], $buku[$arah], $catatan);
        return $h + ['catatan' => $catatan];
    }, $simpan);
}

function impor_barang(array $baris, ?int $user, array &$catatan): array
{
    $n = 0;
    foreach ($baris as $b) {
        if ($b['Kode Barang'] === '' || $b['Nama Barang'] === '') continue;
        $nama = $b['Nama Barang'];
        if (nilai('SELECT 1 FROM produk WHERE nama=?', [$nama])) $nama .= " ({$b['Kode Barang']})";
        $satuan = [];
        for ($i = 1; $i <= 5; $i++) {
            $s = $i === 1 ? $b['Satuan'] : ($b["Satuan #$i"] ?? '');
            $isi = $i === 1 ? 1.0 : (float) ($b["Rasio Satuan #$i"] ?? 0);
            if ($s !== '' && $isi > 0) $satuan[$s] = [$isi, (int) round((float) ($b["Def. Hrg. Jual Satuan #$i"] ?? 0))];
        }
        // Harga beli dijadikan per satuan dasar.
        $beli = (float) $b['Harga Beli'] / ($satuan[$b['Satuan Beli']][0] ?? 1);
        $modal = (float) $b['Nilai Satuan'];
        if ($modal <= 0) $modal = $beli;
        elseif ($beli > 0 && $modal < $beli * 0.6) {
            $catatan[] = "$nama: modal di Accurate Rp " . angka(round($modal)) . ' jauh di bawah harga beli Rp ' . angka(round($beli)) . '. Dipakai harga beli.';
            $modal = $beli;
        }
        $besar = max(array_column($satuan, 0));
        $jualBesar = max(array_map(fn($s) => $s[1] / $s[0], $satuan));
        if ($besar > 1 && $modal > 50000 && $b['Satuan'] === 'KG') {
            $catatan[] = "$nama: harga beli Rp " . angka(round($modal)) . ' per KG tampaknya harga per sak. Dibagi ' . angka($besar) . '.';
            $modal /= $besar;
        } elseif ($jualBesar > 0 && $modal > 0) {
            foreach ($satuan as $s => [$isi, $harga]) if ($harga > 0 && $harga < $modal * $isi) {
                $catatan[] = "$nama: harga jual per $s Rp " . angka($harga) . ' di bawah modal Rp ' . angka(round($modal * $isi)) . '.';
            }
        }
        $jasa = preg_match('/^(ongkir|ongkos|jasa)\b/i', $nama) ? 1 : 0;
        $id = sisip('INSERT INTO produk(kode,nama,kategori,satuan,jasa,stok_min,modal) VALUES(?,?,?,?,?,?,?)',
            [$b['Kode Barang'], $nama, $b['Kategori Barang'], $b['Satuan'], $jasa, (float) $b['Batas Minimum Stok'], round($modal, 4)]);
        foreach ($satuan as $s => [$isi, $harga]) q('INSERT INTO satuan_jual(produk_id,nama,isi,harga) VALUES(?,?,?,?)', [$id, $s, $isi, $harga]);
        $stok = (float) $b['Kuantitas Saldo Awal'] * ($satuan[$b['Satuan Saldo Awal']][0] ?? 1);
        if ($stok > 0 && !$jasa) catat_mutasi($id, 'awal', round($stok, 3), 'Saldo dari Accurate', $user);
        $n++;
    }
    return ['jumlah' => $n, 'nilai_stok' => (int) round((float) nilai('SELECT SUM(stok*modal) FROM produk'))];
}

/**
 * Gabungkan satu atau lebih buku (berkas rincian) dengan daftar pelanggan/pemasok beserta tagihan terbukanya.
 * Buku yang memuat baris "Saldo Awal" adalah buku baru. Baris itu bernilai nol dan hanya menunjuk faktur di buku lama.
 */
function impor_buku(string $arah, array $orang, array $buku, array &$catatan): array
{
    [$dok, $pihak] = BUKU[$arah];
    $jenis = $arah === 'piutang' ? 'jual' : 'beli';
    $ID = $arah === 'piutang' ? 'ID Pelanggan' : 'ID Pemasok';
    $id = $perNama = $saldo = [];
    foreach ($orang as $o) {
        $k = $o[$ID];
        if ($k === '') continue;
        if (!isset($id[$k])) {
            $nama = $o['Nama'];
            if (isset($perNama[$nama])) {
                $catatan[] = "Dua $pihak bernama $nama. Yang kedua diberi nama \"$nama ($k)\", dan faktur lunasnya masuk ke yang pertama.";
                $nama .= " ($k)";
            }
            $alamat = $o['Alamat Penagihan'] ?? $o['Alamat Pembayaran'] ?? '';
            $id[$k] = sisip("INSERT INTO $pihak(kode,nama,hp,alamat) VALUES(?,?,?,?)", [$k, $nama, $o['Handphone'] ?: $o['No. Telp. Bisnis'], $alamat]);
            $perNama[$o['Nama']] ??= $id[$k];
        }
        // Kolom saldo bernama sedikit berbeda di kedua daftar.
        $nomor = $tgl = $nilai = '';
        foreach ($o as $j => $v) {
            $j = mb_strtolower($j);
            if (preg_match('/^saldo awal( piutang)?$/', $j)) $nilai = $v;
            elseif (str_contains($j, 'per tanggal')) $tgl = $v;
            elseif (preg_match('/^no\. faktur saldo/', $j)) $nomor = $v;
        }
        if ((float) $nilai > 0) $saldo[] = ['pihak' => $id[$k], 'nama' => $o['Nama'], 'nomor' => $nomor, 'waktu' => tanggal_accurate($tgl), 'nilai' => (int) round((float) $nilai)];
    }
    $baru = fn($b) => (bool) array_filter($b, fn($f) => $f['nilai'] == 0 && str_starts_with($f['ket'], 'Saldo Awal'));
    usort($buku, fn($a, $b) => $baru($b) <=> $baru($a));

    $faktur = [];
    $kunciBaru = [];
    foreach ($buku as $i => $isi) foreach ($isi as $f) {
        if ($f['nilai'] == 0) continue;
        $p = $perNama[$f['nama']] ?? throw new Galat("$pihak \"{$f['nama']}\" ada di rincian tetapi tidak ada di daftar.");
        $faktur[] = ['buku' => $i, 'pihak' => $p, 'nama' => $f['nama'], 'nomor' => $f['nomor'], 'waktu' => $f['waktu'], 'ket' => $f['ket'], 'total' => (int) round($f['nilai']), 'sisa' => 0];
    }
    // Pasang tagihan terbuka ke fakturnya; yang tidak ada fakturnya dicatat sebagai saldo lama.
    $tanpa = [];
    foreach ($saldo as $s) {
        foreach ($faktur as &$f) {
            if ($f['nomor'] === $s['nomor'] && $f['nama'] === $s['nama'] && $f['sisa'] === 0 && $s['nilai'] <= $f['total']) {
                $f['sisa'] = $s['nilai'];
                $f['pihak'] = $s['pihak']; // rincian hanya memuat nama; daftar memuat ID yang pasti
                continue 2;
            }
        }
        unset($f);
        $tanpa[] = $s;
    }
    unset($f);
    // Faktur yang dicatat di dua buku (pihak, tanggal, nilai sama) cukup sekali. Yang masih terutang tidak dibuang.
    $sidik = fn($f) => "{$f['pihak']}|{$f['waktu']}|{$f['total']}";
    foreach ($faktur as $f) if ($f['buku'] === 0) $kunciBaru[$sidik($f)] = ($kunciBaru[$sidik($f)] ?? 0) + 1;
    $dobel = ['jumlah' => 0, 'nilai' => 0];
    $h = ['orang' => count($id), 'faktur' => 0, 'nilai' => 0, 'terbuka' => 0, 'sisa' => 0, 'saldo_lama' => count($tanpa), 'nilai_saldo_lama' => array_sum(array_column($tanpa, 'nilai'))];
    $tulis = function (array $f, string $jns) use ($dok, $pihak, $arah) {
        $nomor = $f['nomor'];
        for ($x = 2; nilai("SELECT 1 FROM $dok WHERE nomor=?", [$nomor]); $x++) $nomor = "{$f['nomor']}/$x";
        $lunas = $f['total'] - $f['sisa'];
        $sub = $arah === 'piutang' ? ['subtotal,uang,', '?,?,', [$f['total'], $lunas]] : ['', '', []];
        q("INSERT INTO $dok(nomor,waktu,jenis,impor,{$pihak}_id,total,dibayar,sisa,{$sub[0]}metode,catatan) VALUES(?,?,?,1,?,?,?,?,{$sub[1]}'tunai',?)",
            [$nomor, $f['waktu'], $jns, $f['pihak'], $f['total'], $lunas, $f['sisa'], ...$sub[2], mb_substr($f['ket'], 0, 200)]);
    };
    foreach ($faktur as $f) {
        if ($f['buku'] > 0 && ($kunciBaru[$sidik($f)] ?? 0) > 0) {
            $nama = nilai("SELECT nama FROM $pihak WHERE id=?", [$f['pihak']]);
            if ($f['sisa'] === 0) {
                $kunciBaru[$sidik($f)]--;
                $dobel['jumlah']++;
                $dobel['nilai'] += $f['total'];
                continue;
            }
            $catatan[] = "$nama: {$f['nomor']} Rp " . angka($f['total']) . ' ada di dua buku dan masih terutang, jadi keduanya tetap dimasukkan.';
        }
        $tulis($f, $jenis);
        $h['faktur']++;
        $h['nilai'] += $f['total'];
        if ($f['sisa']) { $h['terbuka']++; $h['sisa'] += $f['sisa']; }
    }
    foreach ($tanpa as $s) $tulis(['total' => $s['nilai'], 'sisa' => $s['nilai'], 'ket' => 'Saldo lama dari Accurate'] + $s, 'saldo');
    return $h + ['dobel' => $dobel];
}
