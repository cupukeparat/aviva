<?php
// Jalankan: php tests/uji.php   (memakai basis data sementara dan data rekaan)
declare(strict_types=1);
date_default_timezone_set('Asia/Jakarta');
$tmp = sys_get_temp_dir() . '/aviva-uji-' . getmypid();
mkdir($tmp);
putenv("AVIVA_DATA=$tmp");
foreach (['db', 'toko', 'impor', 'coretax', 'fonnte', 'hak', 'pegawai', 'agen', 'struk', 'pesanan'] as $f) require __DIR__ . "/../src/$f.php";
register_shutdown_function(function () use ($tmp) { array_map('unlink', glob("$tmp/*")); rmdir($tmp); });
$ok = $gagal = 0;
function sama(mixed $a, mixed $b, string $ket): void
{
    global $ok, $gagal;
    if ($a == $b) { $ok++; return; }
    $gagal++;
    echo "GAGAL: $ket\n  dapat " . json_encode($a) . ', seharusnya ' . json_encode($b) . "\n";
}
function tolak(callable $f, string $pesan, string $ket): void
{
    try { $f(); sama('diterima', 'ditolak', $ket); } catch (Galat $e) { sama(str_contains($e->getMessage(), $pesan), true, "$ket: " . $e->getMessage()); }
}
/** Lembar Excel kecil; $r = [[kolom => isi], ...] */
function xlsx(string $nama, array $r): string
{
    global $tmp;
    $x = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
    foreach ($r as $i => $b) {
        $x .= '<row r="' . ($i + 1) . '">';
        foreach ($b as $k => $v) {
            $kol = ($k > 25 ? chr(64 + intdiv($k, 26)) : '') . chr(65 + $k % 26) . ($i + 1);
            $x .= is_string($v) ? "<c r=\"$kol\" t=\"inlineStr\"><is><r><t>" . htmlspecialchars($v) . '</t></r></is></c>' : "<c r=\"$kol\"><v>$v</v></c>";
        }
        $x .= '</row>';
    }
    $z = new ZipArchive();
    $z->open("$tmp/$nama.xlsx", ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFromString('xl/worksheets/sheet1.xml', $x . '</sheetData></worksheet>');
    $z->close();
    return "$tmp/$nama.xlsx";
}

$u = sisip("INSERT INTO pengguna(nama,username,sandi,peran) VALUES('Uji','uji','x','admin')");

/* ---- impor ---- */
$jb = ['Kategori Barang', 'Kode Barang', 'Nama Barang', 'Satuan', 'Satuan #2', 'Rasio Satuan #2', 'Def. Hrg. Jual Satuan #1', 'Def. Hrg. Jual Satuan #2', 'Satuan Beli', 'Harga Beli', 'Batas Minimum Stok', 'Kuantitas Saldo Awal', 'Satuan Saldo Awal', 'Nilai Satuan'];
$jo = fn($id) => [$id, 'Nama', 'Handphone', 'No. Telp. Bisnis', 'Alamat Penagihan', 'Saldo awal', 'Saldo awal per tanggal', 'No. Faktur Saldo'];
$rinci = fn($judul, $r) => [[1 => $judul], [3 => 'Nomor #', 5 => 'Tanggal', 7 => 'Keterangan', 9 => 'Nilai (Prime)'], ...$r, [9 => array_sum(array_map(fn($b) => isset($b[3]) ? $b[9] ?? 0 : 0, $r))]];
$berkas = [
    'barang' => xlsx('barang', [$jb,
        ['A', '1', 'PAKAN A', 'KG', 'SAK', '50', '0', '400000', 'SAK', '350000', '100', '1000', 'KG', '7000'],
        ['A', '2', 'PAKAN B', 'KG', 'SAK', '50', '8000', '390000', 'KG', '7000', '0', '100', 'KG', '500'],
        ['B', '3', 'ONGKIR', 'RIT', '', '', '0', '', 'RIT', '0', '0', '0', 'RIT', '0']]),
    'pelanggan' => xlsx('pelanggan', [$jo('ID Pelanggan'),
        ['C1', 'BUDI', '', '', 'DESA X', '300000', '05/01/2026', 'SI.1'], ['C1', 'BUDI', '', '', '', '50000', '01/12/2025', 'SI.0'], ['C2', 'SARI', '081', '', '', '', '', '']]),
    'pemasok' => xlsx('pemasok', [$jo('ID Pemasok'), ['V1', 'PABRIK', '', '', '', '900000', '02/01/2026', 'PI.1']]),
    'lama' => xlsx('lama', $rinci('Rincian Penjualan per Pelanggan', [[2 => 'BUDI'], [3 => 'SI.1', 5 => 46027, 9 => 300000], [3 => 'Nomor #', 5 => 'Tanggal'], [3 => 'SI.2', 5 => 46028, 9 => 200000], [2 => 'SARI'], [3 => 'SI.3', 5 => 46029, 9 => 70000]])),
    'baru' => xlsx('baru', $rinci('Rincian Penjualan per Pelanggan', [[2 => 'BUDI'], [3 => 'SI.1', 5 => 46027, 7 => 'Saldo Awal pelanggan BUDI', 9 => 0], [2 => 'SARI'], [3 => 'SI.2', 5 => 46029, 9 => 70000], [3 => 'SI.9', 5 => 46030, 9 => 10000]])),
    'beli' => xlsx('beli', $rinci('Rincian Pembelian per Pemasok', [[2 => 'PABRIK'], [3 => 'PI.1', 5 => 46024, 9 => 900000]])),
];
$r = impor_accurate($berkas, false, $u);
sama(nilai('SELECT COUNT(*) FROM produk'), 0, 'periksa tidak menyimpan apa pun');
$r = impor_accurate($berkas, true, $u);
$r = impor_accurate($berkas, true, $u);
sama([$r['penjualan']['faktur'], $r['penjualan']['nilai'], $r['penjualan']['dobel']['nilai']], [4, 580000, 70000], 'faktur digabung, yang dobel dilewati, impor ulang tidak menumpuk');
sama([$r['penjualan']['sisa'], $r['penjualan']['nilai_saldo_lama']], [300000, 50000], 'tagihan terbuka dipasang ke fakturnya');
sama(nilai("SELECT COUNT(*) FROM penjualan WHERE nomor='SI.2/2'"), 1, 'nomor sama dari dua buku dibedakan');
sama(array_column(daftar_pihak('piutang'), 'utang', 'nama'), ['BUDI' => 350000, 'SARI' => 0], 'utang per pelanggan');
sama(array_column(semua('SELECT nama,modal FROM produk'), 'modal', 'nama'), ['PAKAN A' => 7000, 'PAKAN B' => 7000, 'ONGKIR' => 0], 'modal tidak wajar diganti harga beli');
sama(nilai("SELECT waktu FROM penjualan WHERE nomor='SI.1'"), '2026-01-05 00:00:00', 'tanggal Excel');

/* ---- penjualan ---- */
$P = array_column(daftar_produk(true), null, 'nama');
$sak = $P['PAKAN A']['satuan_jual'][0]['id'];
$kg = $P['PAKAN A']['satuan_jual'][1]['id'];
$ong = $P['ONGKIR']['satuan_jual'][0]['id'];
$budi = nilai("SELECT id FROM pelanggan WHERE nama='BUDI'");
$stok = fn() => nilai("SELECT stok FROM produk WHERE nama='PAKAN A'");
$utang = fn() => detail_pihak(['arah' => 'piutang', 'id' => $budi])['utang'];
$d = ['klien_id' => 'a', 'item' => [['satuan_id' => $sak, 'qty' => 2, 'harga' => 395000], ['satuan_id' => $kg, 'qty' => 2.5, 'harga' => 8100], ['satuan_id' => $ong, 'qty' => 1, 'harga' => 20000]], 'diskon' => 250, 'uang' => 900000];
$id = buat_penjualan($d, $u);
$j = nota($id, true);
sama([$j['total'], $j['dibayar'], $j['sisa'], $stok()], [830000, 830000, 0, 897.5], 'total, pembayaran, dan stok');
sama(buat_penjualan($d, $u), $id, 'kiriman dobel mengembalikan nota yang sama');
sama($stok(), 897.5, 'kiriman dobel tidak memotong stok lagi');
sama(isset(nota($id, false)['item'][0]['modal']), false, 'kasir tidak melihat modal');
$satu = fn($x) => ['item' => [['satuan_id' => $sak, 'qty' => 1, 'harga' => 395000]]] + $x;
tolak(fn() => buat_penjualan($satu(['uang' => 1]), $u), 'Uang kurang', 'utang tanpa nama');
tolak(fn() => buat_penjualan(['item' => [['satuan_id' => $sak, 'qty' => 17, 'harga' => 1], ['satuan_id' => $kg, 'qty' => 60, 'harga' => 1]], 'uang' => 1e6], $u), 'tidak cukup', 'stok lintas satuan');
tolak(fn() => buat_penjualan(['item' => [['satuan_id' => $sak, 'qty' => -1, 'harga' => 1]], 'uang' => 1], $u), 'lebih dari nol', 'jumlah minus');
tolak(fn() => buat_penjualan(['item' => [['satuan_id' => $sak, 'qty' => 1, 'harga' => 0]]], $u), 'belum diisi', 'harga kosong');
$hutang = buat_penjualan($satu(['uang' => 95000, 'pelanggan_id' => $budi]), $u);
sama($utang(), 650000, 'sisa nota menjadi utang');
sama(harga_terakhir($budi)[0]['harga'], 395000, 'harga terakhir pelanggan');

/* ---- pembayaran ---- */
tolak(fn() => bayar_utang(['arah' => 'piutang', 'pihak_id' => $budi, 'jumlah' => 650001], $u), 'melebihi', 'bayar berlebih');
bayar_utang(['arah' => 'piutang', 'pihak_id' => $budi, 'jumlah' => 100000], $u);
sama(nilai("SELECT sisa FROM penjualan WHERE nomor='SI.0'") . '/' . nilai("SELECT sisa FROM penjualan WHERE nomor='SI.1'"), '0/250000', 'cicilan menutup nota terlama dulu');
bayar_utang(['arah' => 'piutang', 'pihak_id' => $budi, 'jumlah' => 50000, 'dok_id' => $hutang], $u);
sama([nota($hutang, true)['sisa'], $utang()], [250000, 500000], 'cicilan ke nota tertentu');
tolak(fn() => batalkan(['arah' => 'piutang', 'id' => $hutang, 'alasan' => 'x'], $u), 'cicilan', 'batal nota bercicilan');
hapus_bayar((int) nilai('SELECT MAX(id) FROM bayar'));
batalkan(['arah' => 'piutang', 'id' => $hutang, 'alasan' => 'salah'], $u);
sama([$utang(), $stok()], [250000, 897.5], 'batal mengembalikan stok dan utang');

/* ---- pembelian ---- */
$pms = nilai('SELECT id FROM pemasok');
$b = buat_pembelian(['pemasok_id' => $pms, 'dibayar' => 100000, 'item' => [['satuan_id' => $sak, 'qty' => 2.05, 'harga' => 400000]]], $u);
sama([$stok(), round(nilai("SELECT modal FROM produk WHERE nama='PAKAN A'"), 2)], [1000, 7102.5], 'pembelian menambah stok dan merata-rata modal');
sama(daftar_pihak('hutang')[0]['utang'], 1620000, 'hutang ke pemasok');
batalkan(['arah' => 'hutang', 'id' => $b, 'alasan' => 'salah'], $u);
sama([$stok(), round(nilai("SELECT modal FROM produk WHERE nama='PAKAN A'"), 2), daftar_pihak('hutang')[0]['utang']], [897.5, 7000, 900000], 'batal pembelian kembali seperti semula');
ubah_stok(['produk_id' => $P['PAKAN A']['id'], 'jenis' => 'opname', 'qty' => 10, 'isi' => 50], $u);
sama($stok(), 500, 'hitung fisik');
sama(nilai("SELECT SUM(qty) FROM mutasi WHERE produk_id=?", [$P['PAKAN A']['id']]), 500, 'jumlah mutasi sama dengan stok');

/* ---- laporan ---- */
$hari = date('Y-m-d');
$l = laporan(['dari' => $hari, 'sampai' => $hari]);
sama([$l['nota'], $l['omzet']], [1, 830000], 'omzet tidak memuat nota batal');
sama($l['laba'], (int) round(810250 * (830000 / 830250) - 102.5 * 7000), 'laba kotor setelah potongan');
sama(array_column($l['kas'], null, 'metode')['tunai'], ['metode' => 'tunai', 'jual' => 830000, 'piutang' => 100000, 'keluar' => 0, 'biaya' => 0], 'uang masuk');
sama(laporan(['dari' => '2025-01-01', 'sampai' => '2026-12-31'])['omzet'] - ($hari <= '2026-12-31' ? 830000 : 0), 580000, 'saldo lama tidak masuk omzet');

$lama = laporan(['dari' => '2025-01-01', 'sampai' => '2099-12-31']);
$beliLama = (int) nilai("SELECT SUM(total) FROM pembelian WHERE impor=1 AND jenis='beli'");
sama($beliLama > 0, true, 'data uji punya pembelian lama');
$akhir = $lama['buku_lama']['stok_akhir'];
sama($akhir > 0, true, 'stok akhir bawaan dari saldo Accurate');
sama([$lama['laba_tanpa_stok'], $lama['laba']], [580000 - $beliLama + $l['laba'], 580000 - ($beliLama - $akhir) + $l['laba']], 'laba buku lama dengan dan tanpa stok');
simpan_stok_lama(['stok_awal' => '300000', 'stok_akhir' => '100000']);
$lama = laporan(['dari' => '2025-01-01', 'sampai' => '2099-12-31']);
sama($lama['laba_lama'], 580000 - (300000 + $beliLama - 100000), 'nilai stok yang diisi admin dipakai');
sama(laporan(['dari' => '2099-01-01', 'sampai' => '2099-01-31'])['laba'], 0, 'rentang kosong tidak punya laba');
simpan_stok_lama(['stok_awal' => '', 'stok_akhir' => '']);
sama([buku_lama()['stok_awal'], buku_lama()['stok_akhir']], [null, $akhir], 'nilai stok bisa dikosongkan lagi');
tolak(fn() => simpan_stok_lama(['stok_awal' => '-5']), 'angka', 'nilai stok bukan angka');

sama([count($l['produk']), $l['produk'][0]['nota'], $l['produk'][0]['qty'] > 0], [count(array_unique(array_column($l['produk'], 'id'))), 1, true], 'produk terlaris satu baris per barang');
sama((int) array_sum(array_column($l['produk'], 'omzet')), (int) nilai("SELECT SUM(i.jumlah) FROM penjualan_item i JOIN penjualan j ON j.id=i.penjualan_id WHERE j.batal=0 AND j.impor=0"), 'nilai produk terlaris tanpa nota batal');

/* ---- biaya ---- */
$g = ['tanggal' => $hari, 'kategori' => 'Gaji', 'penerima' => 'Karyawan A', 'jumlah' => 1500000, 'metode' => 'transfer', 'klien_id' => 'b1'];
$b1 = simpan_biaya($g, $u);
sama(simpan_biaya($g, $u), $b1, 'biaya terkirim dua kali dicatat sekali');
simpan_biaya(['tanggal' => $hari, 'kategori' => 'Listrik', 'jumlah' => 200000], $u);
simpan_biaya(['tanggal' => $hari, 'kategori' => 'listrik', 'jumlah' => 50000], $u);
simpan_biaya(['tanggal' => '2026-01-10', 'kategori' => 'Listrik', 'jumlah' => 999], $u);
simpan_biaya(['id' => $b1, 'jumlah' => 1600000] + $g, $u);
$lb = laporan(['dari' => $hari, 'sampai' => $hari]);
sama([$lb['total_biaya'], array_column($lb['biaya'], 'jumlah', 'nama')], [1850000, ['Gaji' => 1600000, 'Listrik' => 250000]], 'biaya per jenis pada tanggalnya');
sama([$lb['laba'], $lb['omzet']], [$l['laba'], $l['omzet']], 'biaya tidak mengubah omzet dan laba kotor');
sama(array_column($lb['kas'], 'biaya', 'metode'), ['transfer' => 1600000, 'tunai' => 250000], 'biaya masuk uang keluar');
tolak(fn() => simpan_biaya(['penerima' => ''] + $g, $u), 'karyawan', 'gaji tanpa nama');
tolak(fn() => simpan_biaya(['jumlah' => 0] + $g, $u), 'Isi jumlah', 'biaya nol');
tolak(fn() => simpan_biaya(['tanggal' => '2099-01-01'] + $g, $u), 'belum terjadi', 'tanggal depan');

tolak(fn() => impor_accurate($berkas, true, $u), 'Sudah ada transaksi', 'impor tidak menimpa transaksi');

/* ---- stock opname ---- */
$pa = (int) nilai("SELECT id FROM produk WHERE nama='PAKAN A'");
$awal = $stok();
// Dihitung saat stok tercatat $awal, lalu terjual 10 sebelum disimpan.
catat_mutasi($pa, 'keluar', -10, 'terjual sementara menghitung', $u);
$op = ['klien_id' => 'o1', 'catatan' => 'gudang', 'item' => [['produk_id' => $pa, 'tercatat' => $awal, 'fisik' => $awal - 25]]];
$o = simpan_opname($op, $u);
sama($stok(), $awal - 35, 'opname menerapkan selisih tanpa menghapus penjualan');
sama([simpan_opname($op, $u), $stok()], [$o, $awal - 35], 'opname terkirim dua kali dicatat sekali');
sama([daftar_opname()[0]['barang'], daftar_opname()[0]['beda'], detail_opname($o)['item'][0]['selisih']], [1, 1, -25], 'riwayat opname');
simpan_opname(['klien_id' => 'o2', 'item' => [['produk_id' => $pa, 'tercatat' => $stok(), 'fisik' => $stok()]]], $u);
sama(nilai("SELECT COUNT(*) FROM mutasi WHERE jenis='opname' AND catatan LIKE 'SO-%'"), 1, 'hitungan cocok tidak membuat mutasi');
tolak(fn() => simpan_opname(['item' => []], $u), 'Belum ada barang', 'opname kosong');
tolak(fn() => simpan_opname(['item' => [['produk_id' => $pa, 'tercatat' => 1, 'fisik' => -1]]], $u), 'Hitungan', 'hitungan minus');
tolak(fn() => simpan_opname(['item' => [$op['item'][0], $op['item'][0]]], $u), 'dua kali', 'barang dobel');
sama(count(daftar_opname()), 2, 'opname yang ditolak tidak tersimpan');

/* ---- pajak masukan Coretax ---- */
sama(array_map('uang_coretax', ['1.234.567,00', '1,234,567.00', '1234567.4', '1234567', '', 'Rp 5.000', '12,5']), [1234567, 1234567, 1234567, 1234567, 0, 5000, 13], 'membaca rupiah Coretax');
sama([nama_mirip('SUMBER PAKAN JAYA', 'PT. SUMBER PAKAN JAYA'), nama_mirip('PT TIMUR PAKAN INDONESIA', 'PT. SUMBER PAKAN JAYA'), nama_mirip('PT OBATKU FARMA', 'OBATKU')], [true, false, true], 'kemiripan nama pemasok');
$jc = ['NPWP Penjual', 'Nama Penjual', 'Nomor Faktur Pajak', 'Tanggal Faktur Pajak', 'Masa Pajak', 'Tahun', 'Masa Pajak Pengkreditkan', 'Tahun Pajak Pengkreditan', 'Status Faktur', 'Harga Jual/Penggantian/DPP', 'DPP Nilai Lain/DPP', 'PPN', 'PPnBM', 'Perekam', 'Referensi'];
$fk = fn($no, $tgl, $st, $harga, $ppn, $nama = 'PT PABRIK', $ref = '') => ['0011223344556000', $nama, $no, $tgl, 'Januari', '2026', '', '', $st, $harga, (string) round((int) $harga * 11 / 12), $ppn, '0', 'X', $ref];
$ct = ['a' => xlsx('coretax', [$jc,
    $fk('08002600000000001', '2026-01-03T00:00:00', 'APPROVED', '900000', '99000', 'PT PABRIK', 'INV 1'),
    $fk('08002600000000004', '2026-02-28', 'APPROVED', '900000', '99000', 'PT PABRIK', 'INV 1'),
    $fk('04002600000000002', '05/01/2026', 'CREDITED', '900000', '99000'),
    $fk('04002600000000003', '05/01/2026', 'CANCELED', '900000', '99000'),
    $fk('4.00E+16', '05/01/2026', 'APPROVED', '1', '1')])];
$sblm = [nilai('SELECT COUNT(*)||SUM(total)||SUM(sisa) FROM pembelian'), $stok(), laporan(['dari' => '2025-01-01', 'sampai' => '2099-12-31'])['laba']];
$hc = impor_coretax($ct, false);
sama([(int) nilai('SELECT COUNT(*) FROM pajak_masukan'), $hc['baru'], count($hc['catatan'])], [0, 4, 1], 'periksa berkas tidak menyimpan');
$hc = impor_coretax($ct, true);
sama([$hc['baru'], $hc['batal'], $hc['ppn'], $hc['ppn_bebas'], $hc['cocok'], $hc['belum'], count($hc['dobel'])], [4, 1, 99000, 198000, 1, 2, 2], 'impor pajak masukan');
sama(nilai("SELECT b.nomor FROM pajak_masukan p JOIN pajak_beli x ON x.pajak_id=p.id JOIN pembelian b ON b.id=x.pembelian_id WHERE p.nomor='08002600000000001'"), 'PI.1', 'faktur dipasangkan dengan pembelian terdekat');
sama([nilai('SELECT COUNT(*)||SUM(total)||SUM(sisa) FROM pembelian'), $stok(), laporan(['dari' => '2025-01-01', 'sampai' => '2099-12-31'])['laba']], $sblm, 'pajak masukan tidak mengubah pembelian, utang, stok, dan laba');
$hc = impor_coretax($ct, true);
sama([$hc['baru'], $hc['ubah'], (int) nilai('SELECT COUNT(*) FROM pajak_masukan')], [0, 4, 4], 'impor ulang tidak dobel');
$dp = daftar_pajak(['dari' => '2026-01-01', 'sampai' => '2026-01-31']);
sama([count($dp['faktur']), $dp['faktur'][0]['masa'], $dp['faktur'][0]['masa_kredit'], $dp['banding'][0]['nilai_beli'], $dp['banding'][0]['nilai_faktur']], [3, '2026-01', '', 900000, 1899000], 'daftar pajak masukan');
$idp = (int) nilai("SELECT id FROM pajak_masukan WHERE nomor='08002600000000001'");
pasangkan_pajak(['id' => $idp, 'pembelian' => []]);
sama(nilai('SELECT COUNT(*) FROM pajak_beli WHERE pajak_id=?', [$idp]), 0, 'pasangan bisa dilepas');
pasangkan_pajak(['id' => $idp, 'pembelian' => [calon_pajak($idp)[0]['id']]]);
sama([calon_pajak($idp)[0]['nomor'], calon_pajak($idp)[0]['dipilih']], ['PI.1', 1], 'pembelian yang dipilih ada di atas');
$lain = (int) nilai("SELECT id FROM pajak_masukan WHERE nomor='04002600000000002'");
$tglpi = nilai("SELECT substr(waktu,1,10) FROM pembelian WHERE nomor='PI.1'");
$uji_hari = function (int $geser, string $n) use ($idp, $tglpi) {
    simpan_hari_pajak($n);
    q('DELETE FROM pajak_beli');
    q('UPDATE pajak_masukan SET tanggal=date(?,?) WHERE id=?', [$tglpi, "$geser days", $idp]);
    $ada = in_array('PI.1', array_column(calon_pajak($idp), 'nomor'), true);
    cocokkan_pajak();
    return [$ada, (bool) nilai('SELECT 1 FROM pajak_beli WHERE pajak_id=?', [$idp])];
};
$asli = nilai('SELECT tanggal FROM pajak_masukan WHERE id=?', [$idp]);
q('UPDATE pajak_masukan SET batal=1 WHERE id=?', [$lain]);
sama([$uji_hari(5, '5'), $uji_hari(6, '5'), $uji_hari(0, '0'), $uji_hari(-1, '30')], [[true, true], [false, false], [true, true], [false, false]], 'pencocokan hanya n hari sebelum tanggal faktur');
$uji_hari(5, '5');
simpan_hari_pajak('1');
cocokkan_pajak();
sama([calon_pajak($idp)[0]['dipilih'], setelan()['pajak_hari']], [1, '1'], 'pasangan tersimpan tidak lepas saat batas hari diubah');
foreach (['', '-1', '366', '1.5', 'x'] as $n) tolak(fn() => simpan_hari_pajak($n), '0 sampai 365', "batas hari '$n'");
simpan_hari_pajak('10');
q('UPDATE pajak_masukan SET batal=0 WHERE id=?', [$lain]);
q('UPDATE pajak_masukan SET tanggal=? WHERE id=?', [$asli, $idp]);
tolak(fn() => pasangkan_pajak(['id' => $lain, 'pembelian' => [calon_pajak($idp)[0]['id']]]), 'sudah dipakai', 'satu pembelian untuk dua faktur');
tolak(fn() => pasangkan_pajak(['id' => $idp, 'pembelian' => [9999]]), 'tidak ditemukan', 'pembelian tidak dikenal');

/* ---- asisten AI ---- */
$ag_pj = satu('SELECT * FROM pajak_masukan WHERE id=?', [$idp]);
$ag_bl = (int) nilai("SELECT id FROM pembelian WHERE nomor='PI.1'");
$pasangan_awal = semua('SELECT * FROM pajak_beli');
$ag_kn = atur_kunci_agen([])['kunci'];
sama([kunci_agen_sah("Bearer $ag_kn"), kunci_agen_sah("Bearer {$ag_kn}0"), kunci_agen_sah(''), kunci_agen_sah('Bearer ' . setelan()['agen_kunci'])], [true, false, false, false], 'kunci asisten');
sama(str_contains(json_encode(setelan()), $ag_kn), false, 'kunci tidak tersimpan apa adanya');
$ag_kb = atur_kunci_agen([])['kunci'];
sama([kunci_agen_sah("Bearer $ag_kn"), kunci_agen_sah("Bearer $ag_kb")], [false, true], 'kunci lama mati setelah diganti');
tolak(fn() => layani_agen('POST agen-lain', []), 'tidak ditemukan', 'alamat asisten terbatas');
$ag_sr = ['pajak_id' => $idp, 'pembelian' => [$ag_bl], 'alasan' => 'Nilainya sama.', 'yakin' => 'tinggi'];
tolak(fn() => layani_agen('POST agen-saran', $ag_sr), 'sudah punya pasangan', 'saran untuk faktur yang sudah cocok');
q('DELETE FROM pajak_beli WHERE pajak_id=?', [$idp]);
$ag_bh = fn() => array_column(layani_agen('GET agen-pajak', [])['faktur'], null, 'id');
sama([array_column($ag_bh()[$idp]['calon'], 'id'), $ag_bh()[$idp]['calon'][0]['dalam_batas']], [[$ag_bl], true], 'bahan untuk asisten');
foreach ([[['pembelian' => []], '1 sampai 20'], [['pembelian' => [9999]], 'tidak ada'], [['alasan' => ' '], 'alasannya'], [['yakin' => 'pasti'], 'yakin'], [['pajak_id' => 9999], 'tidak ditemukan']] as [$ag_x, $ag_psn]) tolak(fn() => layani_agen('POST agen-saran', $ag_x + $ag_sr), $ag_psn, 'saran salah: ' . $ag_psn);
q('UPDATE pajak_masukan SET tanggal=date(tanggal,?) WHERE id=?', ['+30 days', $idp]);
tolak(fn() => layani_agen('POST agen-saran', $ag_sr), 'di luar batas', 'saran di luar batas hari');
q('UPDATE pajak_masukan SET tanggal=? WHERE id=?', [$ag_pj['tanggal'], $idp]);
layani_agen('POST agen-saran', $ag_sr);
$ag_s1 = layani_agen('POST agen-saran', $ag_sr)['id'];
sama([count(daftar_saran()), daftar_saran()[0]['selisih'], $ag_bh()[$idp]['saran_menunggu'], nilai('SELECT COUNT(*) FROM pajak_beli WHERE pajak_id=?', [$idp])], [1, 0, ['pembelian' => [$ag_bl], 'yakin' => 'tinggi'], 0], 'saran menunggu, belum menjadi pasangan');
putus_saran(['id' => $ag_s1, 'terima' => false], $u);
sama([count(daftar_saran()), $ag_bh()[$idp]['saran_ditolak']], [0, [[$ag_bl]]], 'saran ditolak');
tolak(fn() => layani_agen('POST agen-saran', $ag_sr), 'sudah ditolak', 'saran yang ditolak tidak bisa diulang');
tolak(fn() => putus_saran(['id' => $ag_s1, 'terima' => true], $u), 'tidak berlaku', 'saran lama tidak bisa diterima');
q('DELETE FROM saran_pajak');
$ag_s2 = layani_agen('POST agen-saran', $ag_sr)['id'];
putus_saran(['id' => $ag_s2, 'terima' => true], $u);
sama([(int) nilai('SELECT pembelian_id FROM pajak_beli WHERE pajak_id=?', [$idp]), nilai('SELECT status FROM saran_pajak WHERE id=?', [$ag_s2])], [$ag_bl, 'terima'], 'saran diterima menjadi pasangan');
sama(semua('SELECT * FROM pajak_beli'), $pasangan_awal, 'pasangan lain tidak berubah');
tolak(fn() => minta_cek(), 'tidak tersambung', 'cek AI saat Hermes mati');
sama(layani_agen('POST agen-tugas', []), ['jalan' => false], 'belum ada permintaan');
sama([minta_cek()['status'], minta_cek()['status'], layani_agen('POST agen-tugas', [])['jalan'], layani_agen('POST agen-tugas', [])['jalan'], minta_cek()['status']], ['minta', 'minta', true, false, 'jalan'], 'permintaan cek diambil sekali');
layani_agen('POST agen-selesai', ['ok' => true, 'pesan' => 'Beres']);
sama([keadaan_cek()['status'], keadaan_cek()['pesan'], layani_agen('POST agen-selesai', ['ok' => false])['ok']], ['selesai', 'Beres', false], 'cek AI selesai');
simpan_tugas(['status' => 'jalan', 'waktu' => menit_lalu(16)]);
sama([keadaan_cek()['status'], minta_cek()['status']], ['gagal', 'minta'], 'cek AI macet bisa diulang');
$ag_ct = ['kunci' => 'kurang-2026-01', 'judul' => 'Nota belum lengkap', 'isi' => 'Periksa nota Januari.'];
$ag_c1 = layani_agen('POST agen-catatan', $ag_ct)['id'];
sama([layani_agen('POST agen-catatan', ['isi' => 'Baru'] + $ag_ct)['id'], kabar_agen()['catatan'][0]['isi'], count(kabar_agen()['catatan'])], [$ag_c1, 'Baru', 1], 'catatan berkunci sama diperbarui');
tolak(fn() => layani_agen('POST agen-catatan', ['kunci' => 'A B'] + $ag_ct), 'huruf kecil', 'kunci catatan salah');
layani_agen('POST agen-catatan', ['kunci' => $ag_ct['kunci'], 'tutup' => true]);
$ag_tutup = count(kabar_agen()['catatan']);
sama([$ag_tutup, layani_agen('POST agen-catatan', $ag_ct)['id'], count(kabar_agen()['catatan'])], [0, $ag_c1, 1], 'catatan yang ditutup asisten bisa dibuka lagi');
selesai_catatan_agen($ag_c1, $u);
tolak(fn() => layani_agen('POST agen-catatan', $ag_ct), 'ditandai selesai', 'catatan selesai tidak muncul lagi');
sama(count(kabar_agen()['catatan']), 0, 'catatan selesai hilang dari dashboard');
atur_kunci_agen(['hapus' => 1]);
sama([kunci_agen_sah("Bearer $ag_kb"), keadaan_agen()['ada']], [false, false], 'kunci dicabut');
$cd = catatan_dashboard();
sama([count($cd), count($cd[0]['faktur']), $cd[0]['referensi']], [1, 2, 'INV 1'], 'catatan faktur dobel');
tandai_catatan(['kunci' => $cd[0]['kunci']], $u);
impor_coretax($ct, true);
sama(count(catatan_dashboard()), 0, 'catatan yang selesai tidak muncul lagi setelah impor ulang');
tandai_catatan(['kunci' => $cd[0]['kunci'], 'buka' => 1], $u);
sama(count(catatan_dashboard()), 1, 'catatan bisa ditampilkan lagi');
tolak(fn() => tandai_catatan(['kunci' => 'lain'], $u), 'tidak ditemukan', 'catatan tidak dikenal');
file_put_contents("$tmp/c.csv", "\xEF\xBB\xBF" . implode(';', $jc) . "\n" . implode(';', $fk('04002600000000009', '07-02-2026', 'APPROVED', '1.000.000,00', '110.000,00')) . "\n");
sama(impor_coretax(['c' => "$tmp/c.csv"], false)['ppn'], 110000, 'impor csv');
tolak(fn() => impor_coretax(['k' => xlsx('keluaran', [['NPWP Pembeli', 'Nama Pembeli', 'Nomor Faktur Pajak', 'Tanggal Faktur Pajak', 'PPN'], ['1', 'X', '04002600000000009', '07/02/2026', '1']])], false), 'Pajak Keluaran', 'berkas pajak keluaran');
tolak(fn() => impor_coretax(['b' => $berkas['barang']], false), 'judul kolom', 'berkas lain');

/* ---- WhatsApp lewat Fonnte (server tiruan, tidak ada pesan yang benar-benar terkirim) ---- */
foreach (['081234567890' => '6281234567890', '+62 812-3456-7890' => '6281234567890', '81234567890 / 0822' => '6281234567890'] as $a => $b) sama(nomor_wa((string) $a), $b, "nomor $a");
foreach (['', '123', '0812'] as $a) tolak(fn() => nomor_wa($a), 'belum benar', "nomor salah '$a'");
putenv('AVIVA_FONNTE=http://127.0.0.1:8097');
putenv("CATAT_FONNTE=$tmp/fonnte.log");
$srv = proc_open([PHP_BINARY, '-S', '127.0.0.1:8097', __DIR__ . '/fonnte-tiruan.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipa);
register_shutdown_function(fn() => proc_terminate($srv));
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', 8097); $i++) usleep(100000);
$kiriman = fn() => array_map(fn($b) => json_decode($b, true), file("$tmp/fonnte.log", FILE_IGNORE_NEW_LINES) ?: []);
touch("$tmp/fonnte.log");
q("INSERT INTO pelanggan(id,nama) VALUES(901,'Bu Contoh'),(902,'Pak Contoh')");
foreach ([[901, 40, 150000], [901, 5, 20000], [902, 30, 70000]] as $i => [$g, $umur, $sisa])
    q("INSERT INTO penjualan(nomor,waktu,pelanggan_id,subtotal,total,uang,dibayar,sisa,metode) VALUES(?,?,?,?,?,0,0,?,'tunai')", ["WA.$i", date('Y-m-d 08:00:00', strtotime("-$umur days")), $g, $sisa, $sisa, $sisa]);
$jt = array_column(jatuh_tempo(), null, 'id');
sama([isset($jt[902]), $jt[901]['nota'], $jt[901]['tagihan'], $jt[901]['umur']], [false, 1, 150000, 40], 'hanya nota lewat 30 hari yang jatuh tempo');
sama([str_contains($jt[901]['isi'], 'Yth. Bu Contoh'), str_contains($jt[901]['isi'], 'Rp 150.000 dari 1 nota')], [true, true], 'isi pengingat');
tolak(fn() => kirim_wa(['jenis' => 'tagihan', 'id' => 901, 'nomor' => '081234567890'], $u, true), 'belum diisi', 'kirim tanpa token');
tolak(fn() => simpan_fonnte(['token' => 'salah-sekali']), 'tidak dikenal', 'token salah');
sama(token_fonnte(), '', 'token salah tidak disimpan');
tolak(fn() => simpan_fonnte(['token' => "token\r\nX: 1abc"]), 'tanpa spasi', 'token dengan baris baru');
sama(simpan_fonnte(['token' => 'token-benar'])['tersambung'], true, 'token benar disimpan');
sama([keadaan_fonnte()['ekor'], str_contains(json_encode(keadaan_fonnte()), 'token-benar')], ['enar', false], 'token tidak ditampilkan');
kirim_wa(['jenis' => 'tagihan', 'id' => 901, 'nomor' => '0812-3456-7890'], $u, true);
$kr = $kiriman();
sama([count($kr), $kr[0]['target'], $kr[0]['countryCode'], $kr[0]['message'] === $jt[901]['isi'], nilai('SELECT hp FROM pelanggan WHERE id=901')], [1, '6281234567890', '0', true, '0812-3456-7890'], 'pengingat terkirim dan nomor tersimpan');
tolak(fn() => kirim_wa(['jenis' => 'tagihan', 'id' => 901, 'nomor' => '081234567890'], $u, true), 'sudah diingatkan hari ini', 'pengingat kedua di hari yang sama');
tolak(fn() => kirim_wa(['jenis' => 'tagihan', 'id' => 902, 'nomor' => '081234567890'], $u, false), 'Hanya admin', 'kasir mengirim tagihan');
tolak(fn() => kirim_wa(['jenis' => 'tagihan', 'id' => 902, 'nomor' => '089900000001'], $u, true), 'Kuota', 'kuota habis');
sama(nilai("SELECT status FROM pesan_wa ORDER BY id DESC LIMIT 1"), 'gagal', 'kiriman gagal tercatat');
kirim_wa(['jenis' => 'tagihan', 'id' => 902, 'nomor' => '081234567891'], $u, true);
sama(str_contains($kiriman()[1]['message'], 'Rp 70.000 dari 1 nota') && !str_contains($kiriman()[1]['message'], 'jatuh tempo'), true, 'belum jatuh tempo, kalimatnya lain; gagal boleh diulang');
$nw = (int) nilai("SELECT MAX(id) FROM penjualan WHERE jenis='jual' AND batal=0 AND id IN (SELECT penjualan_id FROM penjualan_item)");
kirim_wa(['jenis' => 'nota', 'id' => $nw, 'nomor' => '081234567892'], $u, false);
sama(str_contains($kiriman()[2]['message'], 'Total: ' . rupiah((int) nilai('SELECT total FROM penjualan WHERE id=?', [$nw]))), true, 'kasir mengirim nota');
putenv('AVIVA_FONNTE=http://127.0.0.1:1');
tolak(fn() => kirim_wa(['jenis' => 'uji', 'nomor' => '081234567890'], $u, true), 'mungkin sudah terkirim', 'Fonnte tidak menjawab');
sama(nilai("SELECT status FROM pesan_wa ORDER BY id DESC LIMIT 1"), 'tidak pasti', 'hasil tidak pasti tercatat');
tolak(fn() => simpan_pengingat(['tempo_hari' => '400', 'pesan_tagih' => '']), '0 sampai 365', 'tempo terlalu besar');
tolak(fn() => simpan_pengingat(['tempo_hari' => '30', 'pesan_tagih' => 'Halo']), '{tagihan}', 'pesan tanpa jumlah');
simpan_pengingat(['tempo_hari' => '3', 'pesan_tagih' => '{nama}: {tagihan}']);
sama(array_column(jatuh_tempo(), 'isi', 'id')[901], 'Bu Contoh: Rp 170.000', 'batas hari dan kalimat bisa diubah');
simpan_fonnte(['hapus' => 1]);
sama(token_fonnte(), '', 'token dihapus');

/* ---- surat jalan ---- */
$jasa = (int) nilai('SELECT s.id FROM satuan_jual s JOIN produk p ON p.id=s.produk_id WHERE p.jasa=1 AND p.aktif=1 LIMIT 1');
if (!$jasa) { $pj = simpan_produk(['nama' => 'Ongkos kirim uji', 'satuan' => 'kali', 'kategori' => 'Jasa', 'jasa' => 1, 'satuan_jual' => [['nama' => 'kali', 'isi' => 1, 'harga' => 1000]]], $u); q('UPDATE produk SET jasa=1 WHERE id=?', [$pj]); $jasa = (int) nilai('SELECT id FROM satuan_jual WHERE produk_id=?', [$pj]); }
$brg = (int) nilai('SELECT s.id FROM satuan_jual s JOIN produk p ON p.id=s.produk_id WHERE p.jasa=0 AND p.aktif=1 AND p.stok>=s.isi LIMIT 1');
$jual = fn(array $item, ?array $sj) => buat_penjualan(['item' => $item, 'uang' => 1000 * count($item), 'metode' => 'tunai', 'surat_jalan' => $sj], $u);
$b1 = ['satuan_id' => $brg, 'qty' => 0.1, 'harga' => 10000];
$ns = nota($jual([$b1], ['penerima' => 'Pak Contoh', 'alamat' => 'Jl. Contoh 1', 'sopir' => 'Budi', 'kendaraan' => 'AE 1 X']), false);
sama([$ns['surat_jalan']['nomor'], $ns['surat_jalan']['penerima'], $ns['surat_jalan']['sopir']], ['SJ-' . date('ymd') . '-001', 'Pak Contoh', 'Budi'], 'surat jalan dibuat bersama nota');
transaksi(fn() => tulis_surat_jalan($ns['id'], ['penerima' => 'Bu Contoh'], $u));
sama([nota($ns['id'], false)['surat_jalan']['nomor'], nota($ns['id'], false)['surat_jalan']['penerima'], (int) nilai('SELECT COUNT(*) FROM surat_jalan')], [$ns['surat_jalan']['nomor'], 'Bu Contoh', 1], 'surat jalan diubah, nomornya tetap');
sama(nota($jual([$b1], null), false)['surat_jalan'], null, 'nota tanpa surat jalan');
$jn = nilai('SELECT COUNT(*) FROM penjualan');
tolak(fn() => $jual([$b1], ['penerima' => ' ']), 'nama penerima', 'surat jalan tanpa penerima');
tolak(fn() => $jual([['satuan_id' => $jasa, 'qty' => 1, 'harga' => 1000]], ['penerima' => 'X']), 'tidak memuat barang', 'surat jalan hanya jasa');
sama(nilai('SELECT COUNT(*) FROM penjualan'), $jn, 'nota batal tersimpan jika surat jalannya salah');
batalkan(['arah' => 'piutang', 'id' => $ns['id'], 'alasan' => 'uji'], $u);
tolak(fn() => tulis_surat_jalan($ns['id'], ['penerima' => 'X'], $u), 'sudah dibatalkan', 'surat jalan untuk nota batal');

/* ---- pegawai dan penugasan sopir ---- */
$sp = simpan_pegawai(['nama' => 'Joko', 'jabatan' => 'sopir', 'kendaraan' => 'ae 99 zz', 'aktif' => 1]);
$gd = simpan_pegawai(['nama' => 'Tono', 'jabatan' => 'Gudang', 'aktif' => 1]);
sama(daftar_sopir(), [['id' => $sp, 'nama' => 'Joko', 'kendaraan' => 'AE 99 ZZ']], 'hanya jabatan sopir yang bisa dipilih');
tolak(fn() => simpan_pegawai(['nama' => 'JOKO', 'jabatan' => 'Kernet']), 'sudah ada', 'nama pegawai dobel');
tolak(fn() => simpan_pegawai(['nama' => 'X', 'jabatan' => '']), 'wajib diisi', 'pegawai tanpa jabatan');
$sj = fn(array $x) => nota($jual([$b1], ['penerima' => 'Pak Contoh'] + $x), false);
$t1 = $sj(['sopir_id' => (string) $sp]);
sama([$t1['surat_jalan']['sopir_id'], $t1['surat_jalan']['sopir']], [$sp, 'Joko'], 'sopir dari daftar pegawai');
sama([$sj(['sopir_id' => 'lain', 'sopir' => 'joko'])['surat_jalan']['sopir_id'], $sj(['sopir_id' => 'lain', 'sopir' => 'Orang Ekspedisi'])['surat_jalan']['sopir_id'], $sj(['sopir_id' => '', 'sopir' => 'sisa'])['surat_jalan']['sopir']], [$sp, null, ''], 'nama ketikan dikenali, nama lain tetap boleh');
tolak(fn() => $sj(['sopir_id' => (string) $gd]), 'tidak ada di daftar', 'pegawai gudang bukan sopir');
$jpg = 'data:image/jpeg;base64,/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAAMCAgMCAgMDAwMEAwMEBQgFBQQEBQoHBwYIDAoMDAsKCwsNDhIQDQ4RDgsLEBYQERMUFRUVDA8XGBYUGBIUFRT/wAALCAABAAEBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AVN//2Q==';
$fp = fn() => array_column(daftar_pegawai(['dari' => date('Y-m-d'), 'sampai' => date('Y-m-d')])['pegawai'], null, 'id')[$gd];
simpan_pegawai(['id' => $gd, 'nama' => 'Tono', 'jabatan' => 'Gudang', 'aktif' => 1, 'nik' => '3500 0000 0000 0001', 'foto' => $jpg, 'ptkp' => 'K/2', 'kawin' => 'Kawin']);
sama([$fp()['nik'], strlen($fp()['foto']), foto_pegawai($gd)], ['3500000000000001', 12, base64_decode(explode(',', $jpg)[1])], 'NIK dan foto tersimpan');
simpan_pegawai(['id' => $gd, 'nama' => 'Tono', 'jabatan' => 'Gudang', 'aktif' => 1]);
tolak(fn() => simpan_pegawai(['nama' => 'Baru', 'jabatan' => 'Kasir', 'ptkp' => 'K/9']), 'PTKP', 'PTKP salah');
tolak(fn() => simpan_pegawai(['nama' => 'Baru', 'jabatan' => 'Kasir', 'kawin' => 'x']), 'Status kawin', 'status kawin salah');
sama([$fp()['nik'], strlen($fp()['foto']), $fp()['ptkp'], $fp()['kawin']], ['3500000000000001', 12, 'K/2', 'Kawin'], 'NIK, foto, dan PTKP tidak hilang saat tidak dikirim');
foreach ([['nik' => '123'], ['nik' => '35000000000000ab']] as $x) tolak(fn() => simpan_pegawai(['nama' => 'Baru', 'jabatan' => 'Kasir'] + $x), '16 angka', 'NIK salah');
tolak(fn() => simpan_pegawai(['nama' => 'Baru', 'jabatan' => 'Kasir', 'nik' => '3500000000000001']), 'sudah dipakai', 'NIK dobel');
$lg = simpan_logo($jpg);
sama([strlen($lg), setelan()['logo'], nilai("SELECT tipe FROM gambar WHERE kunci='logo'")], [12, $lg, 'image/jpeg'], 'logo tersimpan');
foreach (['data:image/svg+xml;base64,PHN2Zz4=', 'x', null] as $x) tolak(fn() => simpan_logo($x), 'tidak terbaca', 'logo salah');
sama(setelan()['logo'], $lg, 'logo lama tetap ada saat unggahan gagal');
simpan_logo('');
sama([isset(setelan()['logo']), (int) nilai('SELECT COUNT(*) FROM gambar')], [false, 0], 'logo dihapus');
foreach (['data:image/svg+xml;base64,PHN2Zz4=', 'data:image/jpeg;base64,PHN2Zz4=', 'x'] as $x) tolak(fn() => simpan_pegawai(['nama' => 'Baru', 'jabatan' => 'Kasir', 'foto' => $x]), 'tidak terbaca', 'foto salah');
sama(nilai("SELECT COUNT(*) FROM pegawai WHERE nama='Baru'"), 0, 'pegawai dengan foto salah tidak tersimpan');
sama(array_keys(daftar_sopir()[0]), ['id', 'nama', 'kendaraan'], 'NIK tidak ikut ke daftar sopir kasir');
simpan_pegawai(['id' => $gd, 'nama' => 'Tono', 'jabatan' => 'Gudang', 'aktif' => 1, 'nik' => '', 'foto' => '']);
sama([$fp()['nik'], $fp()['foto']], ['', ''], 'NIK dan foto dihapus');
simpan_pegawai(['id' => $sp, 'nama' => 'Joko S', 'jabatan' => 'Sopir', 'aktif' => 0]);
tolak(fn() => $sj(['sopir_id' => (string) $sp]), 'tidak ada di daftar', 'sopir nonaktif');
transaksi(fn() => tulis_surat_jalan($t1['id'], ['penerima' => 'Bu Contoh', 'sopir_id' => (string) $sp], $u));
sama(nota($t1['id'], false)['surat_jalan']['penerima'], 'Bu Contoh', 'surat jalan lama dengan sopir nonaktif masih bisa diubah');
$hr = ['dari' => date('Y-m-d'), 'sampai' => date('Y-m-d')];
$tg = daftar_pegawai($hr)['tugas'];
sama([count(array_filter($tg, fn($x) => $x['sopir_id'] === $sp)), count($tg)], [2, 4], 'daftar penugasan');
batalkan(['arah' => 'piutang', 'id' => $t1['id'], 'alasan' => 'uji'], $u);
sama(count(daftar_pegawai($hr)['tugas']), 3, 'nota batal tidak dihitung sebagai tugas');

/* ---- scan struk ---- */
$st_f = 'data:image/jpeg;base64,' . base64_encode(file_get_contents(__DIR__ . '/struk-contoh.jpg'));
$st_id = unggah_struk(['foto' => $st_f], $u);
tolak(fn() => unggah_struk(['foto' => $st_f], $u), 'sudah pernah', 'foto yang sama');
tolak(fn() => unggah_struk(['foto' => 'x'], $u), 'tidak terbaca', 'bukan foto');
tolak(fn() => unggah_struk([], $u), 'Pilih foto', 'tanpa foto');
$st_a = layani_agen('POST agen-struk', [])['struk'];
sama([$st_a['id'], strlen(base64_decode($st_a['foto'])), in_array('Gaji', $st_a['jenis'], true), layani_agen('POST agen-struk', [])['struk']], [$st_id, filesize(__DIR__ . '/struk-contoh.jpg'), false, null], 'struk diambil sekali, tanpa gaji');
$st_b = (int) nilai('SELECT COUNT(*) FROM biaya');
layani_agen('POST agen-struk-hasil', ['id' => $st_id, 'ok' => true, 'hasil' => ['tanggal' => '28/12/2026', 'toko' => 'SPBU Contoh', 'jumlah' => 250000, 'kategori' => 'BBM dan transportasi', 'metode' => 'tunai', 'catatan' => 'Solar', 'yakin' => 'tinggi']]);
$st_s = daftar_struk()['menunggu'][0];
sama([$st_s['status'], $st_s['jumlah'], $st_s['tanggal'], isset($st_s['foto']), (int) nilai('SELECT COUNT(*) FROM biaya')], ['siap', 250000, '2026-12-28', false, $st_b], 'hasil baca menunggu, belum menjadi biaya');
$st_ok = ['id' => $st_id, 'tanggal' => '2026-12-28', 'toko' => 'SPBU Contoh', 'jumlah' => 251000, 'kategori' => 'BBM dan transportasi', 'metode' => 'tunai'];
tolak(fn() => setujui_struk(['kategori' => 'Gaji'] + $st_ok, $u), 'jenis biaya', 'gaji lewat struk');
tolak(fn() => setujui_struk(['jumlah' => 0] + $st_ok, $u), 'Isi jumlah', 'jumlah kosong');
$st_by = setujui_struk($st_ok, $u);
sama([nilai('SELECT jumlah FROM biaya WHERE id=?', [$st_by]), daftar_struk()['menunggu'], daftar_struk()['selesai'][0]['jumlah']], [251000, [], 251000], 'nilai yang disetujui orang yang dipakai');
tolak(fn() => setujui_struk($st_ok, $u), 'sudah disetujui', 'disetujui dua kali');
tolak(fn() => tolak_struk(['id' => $st_id], $u), 'sudah disetujui', 'ditolak setelah disetujui');
$st_x = imagecreatetruecolor(40, 60); ob_start(); imagejpeg($st_x); $st_f2 = 'data:image/jpeg;base64,' . base64_encode(ob_get_clean());
$st_i2 = unggah_struk(['foto' => $st_f2], $u);
layani_agen('POST agen-struk', []);
layani_agen('POST agen-struk-hasil', ['id' => $st_i2, 'ok' => true, 'hasil' => ['tanggal' => '2099-01-01', 'toko' => ['x'], 'jumlah' => -5, 'kategori' => 'Gaji', 'yakin' => 'pasti']]);
$st_s = daftar_struk()['menunggu'][0];
sama([$st_s['tanggal'], $st_s['toko'], $st_s['jumlah'], $st_s['kategori'], $st_s['yakin']], ['', '', 0, '', 'rendah'], 'hasil baca yang aneh dikosongkan');
$st_jml = (int) nilai('SELECT COUNT(*) FROM biaya');
tolak(fn() => setujui_struk(['id' => $st_i2] + $st_ok, $u), 'Mungkin dobel', 'tanggal dan jumlah sama');
sama([(int) nilai('SELECT COUNT(*) FROM biaya'), nilai('SELECT status FROM struk WHERE id=?', [$st_i2])], [$st_jml, 'siap'], 'dugaan dobel tidak meninggalkan biaya');
q("UPDATE struk SET status='dibaca',ambil=? WHERE id=?", [menit_lalu(6), $st_i2]);
sama(daftar_struk()['menunggu'][0]['status'], 'gagal', 'struk macet dilepas');
ulang_struk($st_i2);
tolak(fn() => ulang_struk($st_i2), 'tidak perlu', 'baca ulang yang masih antri');
tolak_struk(['id' => $st_i2, 'alasan' => 'Buram'], $u);
sama([layani_agen('POST agen-struk', [])['struk'], layani_agen('POST agen-struk-hasil', ['id' => $st_i2, 'ok' => true, 'hasil' => []])['ok'], nilai('SELECT status FROM struk WHERE id=?', [$st_i2])], [null, false, 'tolak'], 'struk yang ditolak tidak dibaca lagi');
q('DELETE FROM biaya WHERE id=?', [$st_by]);
sama(nilai('SELECT biaya_id FROM struk WHERE id=?', [$st_id]), null, 'foto tetap ada setelah biaya dihapus');

/* ---- log AI ---- */
$lg_b = ['kunci' => str_repeat('a', 32), 'jenis' => 'struk', 'mulai' => time() - 60, 'lama' => 9, 'ok' => true, 'pesan' => 'Struk nomor 1 terbaca.', 'model' => 'x', 'masuk' => 2700, 'keluar' => 60, 'cache' => 40, 'panggilan' => 1];
$lg_r = ['dari' => date('Y-m-d', time() - 86400), 'sampai' => date('Y-m-d')];
layani_agen('POST agen-log', ['log' => [['susulan' => true, 'pesan' => 'Susulan'] + $lg_b]]);
layani_agen('POST agen-log', ['log' => [$lg_b]]);
sama(layani_agen('POST agen-log', ['log' => [['susulan' => true, 'pesan' => 'Susulan'] + $lg_b, ['kunci' => 'x'] + $lg_b, ['kunci' => str_repeat('b', 32), 'mulai' => 5] + $lg_b, 'x']])['baru'], 0, 'susulan dan kiriman rusak tidak menimpa log');
$lg_h = log_agen($lg_r);
sama([$lg_h['total']['kali'], $lg_h['total']['token'], $lg_h['baris'][0]['pesan']], [1, 2800, 'Struk nomor 1 terbaca.'], 'token dijumlahkan');
layani_agen('POST agen-log', ['jatah' => ['paket' => 'plus', 'jendela' => [['nama' => 'Session', 'persen' => 5, 'pulih' => '2027-01-02T06:26:00Z'], ['nama' => 'Weekly', 'persen' => 'x']]]]);
sama(log_agen($lg_r)['jatah']['jendela'], [['nama' => 'Session', 'persen' => 5.0, 'pulih' => '2027-01-02 13:26:00']], 'jatah langganan dalam WIB');

/* ---- pesanan WhatsApp ---- */
$ps_k = simpan_setelan_wa(['kunci' => 1])['kunci'];
sama([kunci_wa_sah($ps_k), kunci_wa_sah(strrev($ps_k) . 'x'), kunci_wa_sah(null), kunci_wa_sah(setelan()['wa_kunci'])], [true, false, false, false], 'kunci webhook');
$ps_b = (int) sisip("INSERT INTO produk(nama,satuan,stok,aktif) VALUES('PAKAN UJI WA','KG',100,1)", []);
$ps_s = (int) sisip("INSERT INTO satuan_jual(produk_id,nama,isi,harga) VALUES(?,'SAK',50,400000)", [$ps_b]);
$ps_g = (int) sisip("INSERT INTO pelanggan(nama) VALUES('Pemesan Uji')", []);
$ps_m = fn(string $isi, string $id, array $x = []) => terima_wa($x + ['device' => '6281200000000', 'sender' => '6281299990001', 'name' => 'Uji', 'message' => $isi, 'inboxid' => $id]);
sama([$ps_m('halo', '1', ['member' => '628']), $ps_m('halo', '2', ['sender' => '6281200000000']), $ps_m('halo', '3', ['sender' => 'x'])], [false, false, false], 'grup, nomor sendiri, dan pengirim aneh diabaikan');
sama([$ps_m('pesan pakan uji', '4'), $ps_m('pesan pakan uji', '4'), $ps_m('3 sak ya', '5')], [true, false, true], 'pesan ganda sekali saja');
$ps_id = (int) nilai('SELECT MAX(id) FROM pesanan');
sama([(int) nilai('SELECT COUNT(*) FROM pesanan'), ambil_pesanan()['pesanan']], [1, null], 'pesan beruntun satu pesanan, ditunggu dulu');
$ps_t = fn() => q('UPDATE pesanan SET terakhir=? WHERE id=?', [menit_lalu(1), $ps_id]);
$ps_t();
$ps_a = layani_agen('POST agen-pesanan', [])['pesanan'];
sama([$ps_a['pesan'], str_contains(json_encode($ps_a), '81299990001'), isset($ps_a['barang'][0]['stok']), isset($ps_a['barang'][0]['harga'])], [['pesan pakan uji', '3 sak ya'], false, false, false], 'nomor, stok, dan harga tidak dikirim ke AI');
$ps_h = fn(int $v, array $x = []) => layani_agen('POST agen-pesanan-hasil', ['id' => $ps_id, 'versi' => $v, 'ok' => true, 'hasil' => $x + ['jenis' => 'pesanan', 'item' => [['barang' => $ps_b, 'tulisan' => 'pakan uji', 'qty' => 3, 'satuan' => 'sak'], ['barang' => 99999, 'tulisan' => 'obat', 'qty' => -1, 'satuan' => 'x']], 'catatan' => 'kirim besok', 'yakin' => 'tinggi']])['ok'];
$ps_m('tambah 1', '6');
sama($ps_h($ps_a['versi']), false, 'hasil baca lama ditolak setelah ada pesan baru');
$ps_t();
$ps_v = layani_agen('POST agen-pesanan', [])['pesanan']['versi'];
$ps_n0 = count($kiriman());
$ps_h($ps_v);
$ps_d = daftar_pesanan()['menunggu'][0];
sama([$ps_d['item'][0], $ps_d['item'][1]['produk_id'], $ps_d['item'][1]['qty'], str_contains($ps_d['usul'], 'sudah kami terima'), count($kiriman())], [['produk_id' => $ps_b, 'satuan_id' => $ps_s, 'qty' => 3, 'tulisan' => 'pakan uji'], null, 0, true, $ps_n0], 'draf tersusun, tidak ada balasan selama otomatis mati');
q('UPDATE produk SET stok=0 WHERE id=?', [$ps_b]);
sama(str_contains(daftar_pesanan()['menunggu'][0]['usul'], 'sudah kami terima'), true, 'stok nol yang belum pernah dicatat bukan kosong');
catat_mutasi($ps_b, 'awal', 0, 'uji', $u);
$ps_u = daftar_pesanan()['menunggu'][0]['usul'];
sama([str_contains($ps_u, 'sedang kosong'), str_contains($ps_u, 'PAKAN UJI WA'), str_contains($ps_u, '{')], [true, true, false], 'balasan stok kosong');
tolak(fn() => simpan_setelan_wa(['kosong' => 'Habis']), '{barang}', 'balasan kosong tanpa nama barang');
tolak(fn() => simpan_setelan_wa(['otomatis' => 1]), 'token Fonnte', 'otomatis tanpa token');
putenv('AVIVA_FONNTE=http://127.0.0.1:8097');
simpan_fonnte(['token' => 'token-benar']);
simpan_setelan_wa(['otomatis' => 1]);
foreach ([1, 2] as $x) { q("UPDATE pesanan SET status='dibaca' WHERE id=?", [$ps_id]); $ps_h($ps_v); }
$ps_kr = $kiriman();
sama([count($ps_kr), end($ps_kr)['target'], end($ps_kr)['message']], [$ps_n0 + 1, '6281299990001', $ps_u], 'balasan otomatis sekali saja');
simpan_setelan_wa([]);
q('UPDATE produk SET stok=500 WHERE id=?', [$ps_b]);
$ps_j = ['pelanggan_id' => $ps_g, 'uang' => 0, 'item' => [['satuan_id' => $ps_s, 'qty' => 3, 'harga' => 400000]], 'pesanan' => ['id' => $ps_id, 'versi' => $ps_v]];
$ps_jn = (int) nilai('SELECT COUNT(*) FROM penjualan');
tolak(fn() => buat_penjualan(['pesanan' => ['id' => $ps_id, 'versi' => 1]] + $ps_j, $u), 'pesan baru', 'persetujuan memakai isi lama');
sama([(int) nilai('SELECT COUNT(*) FROM penjualan'), nilai('SELECT stok FROM produk WHERE id=?', [$ps_b])], [$ps_jn, 500], 'nota batal dibuat, stok tetap');
$ps_nota = buat_penjualan($ps_j, $u);
sama([nilai('SELECT penjualan_id FROM pesanan WHERE id=?', [$ps_id]), nilai('SELECT hp FROM pelanggan WHERE id=?', [$ps_g]), daftar_pesanan()['menunggu']], [$ps_nota, '081299990001', []], 'pesanan menjadi nota dan nomor tersimpan');
tolak(fn() => buat_penjualan($ps_j, $u), 'sudah menjadi nota', 'satu pesanan satu nota');
$ps_m('makasih', '7');
$ps_i2 = (int) nilai("SELECT MAX(id) FROM pesanan");
q("UPDATE pesanan SET terakhir=? WHERE id=?", [menit_lalu(1), $ps_i2]);
$ps_a = layani_agen("POST agen-pesanan", [])["pesanan"];
layani_agen("POST agen-pesanan-hasil", ["id" => $ps_i2, "versi" => $ps_a["versi"], "ok" => true, "hasil" => ["jenis" => "lain", "item" => []]]);
sama([$ps_a['id'], nilai('SELECT pelanggan_id FROM pesanan WHERE id=?', [$ps_i2]), nilai('SELECT status FROM pesanan WHERE id=?', [$ps_i2]), jumlah_pesanan()], [$ps_i2, $ps_g, 'bukan', 0], 'pelanggan dikenali, ucapan bukan pesanan');

/* ---- pertanyaan stok ---- */
simpan_setelan_wa(['otomatis' => 1]);
$tn = function (string $isi, string $id, array $hasil) use ($ps_m, $kiriman): array {
    $ps_m($isi, $id);
    q("UPDATE pesanan SET terakhir=? WHERE status='antri'", [menit_lalu(1)]);
    $a = layani_agen('POST agen-pesanan', [])['pesanan'];
    $n = count($kiriman());
    layani_agen('POST agen-pesanan-hasil', ['id' => $a['id'], 'versi' => $a['versi'], 'ok' => true, 'hasil' => $hasil + ['jenis' => 'lain', 'item' => [], 'tanya' => [], 'tanya_harga' => false, 'yakin' => 'tinggi']]);
    $k = $kiriman();
    return [count($k) - $n, count($k) > $n ? end($k)['message'] : '', nilai('SELECT status FROM pesanan WHERE id=?', [$a['id']]), $a['terjawab']];
};
$tn_b = fn(int $qty = 0) => [['barang' => $ps_b, 'tulisan' => 'pakan uji', 'qty' => $qty, 'satuan' => 'SAK']];
$x = $tn('pakan uji masih ada?', 't1', ['tanya' => $tn_b()]);
sama([$x[0], str_contains($x[1], 'PAKAN UJI WA: tersedia.'), str_contains($x[1], '350'), $x[2]], [1, true, false, 'bukan'], 'pertanyaan stok dijawab tanpa angka');
$x = $tn('ada 900 sak?', 't2', ['tanya' => $tn_b(900)]);
sama([str_contains($x[1], 'PAKAN UJI WA: tersedia, jumlahnya akan dipastikan admin.'), str_contains($x[1], '900'), $x[2], $x[3] > 0], [true, false, 'siap', true], 'melebihi stok tetap dijawab tersedia');
$ps_b2 = (int) sisip("INSERT INTO produk(nama,satuan,stok,aktif) VALUES('PAKAN UJI WA DUA','KG',0,1)", []);
catat_mutasi($ps_b2, 'awal', 0, 'uji', $u);
$x = $tn('pakan uji ada apa saja?', 't2b', ['tanya' => [['barang' => [$ps_b, $ps_b2, 99999, 'x', $ps_b], 'tulisan' => 'pakan uji']]]);
sama([str_contains($x[1], "PAKAN UJI WA: tersedia.\nPAKAN UJI WA DUA: mohon maaf, sedang kosong."), $x[2]], [true, 'bukan'], 'semua barang yang cocok dijawab');
q('UPDATE produk SET stok=0 WHERE id=?', [$ps_b]);
$x = $tn('sekarang?', 't3', ['tanya' => $tn_b(), 'tanya_harga' => true]);
sama([str_contains($x[1], 'PAKAN UJI WA: mohon maaf, sedang kosong.'), str_contains($x[1], 'Harga akan dijawab admin.'), $x[2]], [true, true, 'siap'], 'kosong dan harga');
$x = $tn('makasih', 't4', []);
sama([$x[0], $x[2]], [0, 'bukan'], 'ucapan terima kasih tidak dibalas');
q('UPDATE produk SET stok=500 WHERE id=?', [$ps_b]);
$x = $tn('ya sudah pesan 2 sak, kucing uji ada?', 't5', ['jenis' => 'pesanan', 'item' => $tn_b(2), 'tanya' => [['barang' => 0, 'tulisan' => 'kucing uji']]]);
sama([$x[0], str_contains($x[1], 'belum ada di daftar kami'), str_contains($x[1], 'sudah kami terima'), $x[2]], [1, true, true, 'siap'], 'pesanan sekaligus pertanyaan');
$x = $tn('oke', 't6', ['jenis' => 'pesanan', 'item' => $tn_b(2)]);
sama([$x[0], $x[2]], [0, 'siap'], 'pesanan tetap menunggu dan tidak dibalas dua kali');
tolak(fn() => selesai_pesanan((int) nilai('SELECT MAX(id) FROM pesanan')), 'sudah selesai', 'pesanan tidak bisa ditutup sebagai pertanyaan');
simpan_peruntukan(['isi' => [$ps_b => 'kelinci,  Marmut,KELINCI', $ps_b2 => 'Marmut']]);
sama([nilai('SELECT hewan FROM produk WHERE id=?', [$ps_b]), in_array('Marmut', kelompok_barang(), true)], ['Kelinci, Marmut', true], 'peruntukan dirapikan');
$tn_s = fn(array $t, string $jenis = 'lain') => teks_balasan(susun_balasan(['jenis' => $jenis, 'item' => '[]', 'tanya' => json_encode($t), 'tanya_harga' => 0, 'yakin' => 'tinggi', 'nomor' => '6281299990001']));
sama([str_contains($tn_s([['jenis' => 'kelompok', 'nama' => 'Marmut']]), "Marmut, yang tersedia:\n- PAKAN UJI WA\n\n"), str_contains($tn_s([['jenis' => 'daftar']]), 'PAKAN UJI WA'), str_contains($tn_s([['jenis' => 'daftar']]), 'PAKAN UJI WA DUA')], [true, true, false], 'kelompok dan daftar hanya menyebut nama yang tersedia');
sama(str_contains($tn_s([['jenis' => 'pesanan']]), 'nota ' . nilai('SELECT nomor FROM penjualan WHERE id=?', [$ps_nota])), true, 'kabar pesanan terakhir');
q("UPDATE pesanan SET status='tolak' WHERE status NOT IN('setuju','tolak')");
$x = $tn('ada pakan marmut?', 't7', ['tanya' => [['barang' => [], 'kelompok' => 'marmut'], ['kelompok' => 'naga']], 'tanya_pesanan' => 'ya']);
sama([$x[0], str_contains($x[1], '- PAKAN UJI WA'), str_contains($x[1], 'belum ada di daftar kami'), str_contains($x[1], 'nota'), $x[2]], [1, true, true, false, 'siap'], 'pertanyaan jenis hewan');
tolak(fn() => simpan_setelan_wa(['tanya' => 'Halo']), '{jawaban}', 'balasan pertanyaan tanpa jawaban');
simpan_setelan_wa([]);

/* ---- hak akses menu ---- */
$kr = fn(?string $m) => menu_pengguna(['peran' => 'kasir', 'menu' => $m]);
sama($kr(null), ['kasir', 'nota', 'barang', 'pelanggan'], 'karyawan lama tetap memakai menu bawaan');
sama([count(menu_pengguna(['peran' => 'admin', 'menu' => 'kasir'])), $kr('pajak,pengaturan,lain')], [16, ['pajak']], 'admin selalu penuh, karyawan tidak bisa mendapat pengaturan');
sama(susun_menu(['laporan', 'kasir', 'pengaturan', 'kasir']), 'kasir,laporan', 'menu disusun dari daftar resmi');
foreach ([[], ['pengaturan'], null, 'x'] as $m) tolak(fn() => susun_menu($m), 'paling sedikit', 'tanpa menu');
preg_match('/\$alamat = \[(.*?)\n    \];/s', file_get_contents(__DIR__ . '/../public/api.php'), $ap);
preg_match_all("/^        '((?:GET|POST) [a-z-]+)' =>/m", $ap[1], $al);
sama(array_values(array_diff(array_keys(HAK), $al[1])), [], 'semua alamat di HAK ada di api.php');
$hanya_admin = array_values(array_filter($al[1], fn($x) => !boleh($x, MENU, 'piutang') && !boleh($x, MENU, 'hutang')));
sort($hanya_admin);
sama($hanya_admin, ['GET cadangan', 'GET fonnte', 'GET jatuh-tempo', 'GET kunci-agen', 'GET log-agen', 'GET mutasi', 'GET pengguna', 'GET setelan-wa', 'POST batal', 'POST cek-fonnte', 'POST fonnte', 'POST hapus-bayar', 'POST hapus-biaya', 'POST hapus-pajak', 'POST hapus-pihak', 'POST hapus-produk', 'POST impor', 'POST kunci-agen', 'POST logo', 'POST pengguna', 'POST pengingat', 'POST peruntukan', 'POST produk', 'POST setelan', 'POST setelan-wa', 'POST stok', 'POST stok-lama'], 'alamat khusus admin');
sama(count(array_filter($al[1], fn($x) => !boleh($x, menu_pengguna(['peran' => 'admin', 'menu' => null])))), 0, 'admin membuka semua alamat');
sama([boleh('POST bayar', ['nota'], 'piutang'), boleh('POST bayar', ['nota'], 'hutang')], [true, false], 'bayar dari menu nota');
sama([boleh('POST bayar', ['pelanggan'], 'piutang'), boleh('POST bayar', ['pelanggan'], 'hutang'), boleh('GET pihak', ['pemasok'], 'piutang'), boleh('GET pihak', ['pelanggan', 'pemasok'], ''), boleh('GET laporan', MENU_BAWAAN), boleh('GET biaya', ['laporan'])], [true, false, false, false, false, false], 'batas antar menu');

echo "$ok lolos, $gagal gagal\n";
exit($gagal ? 1 : 0);
