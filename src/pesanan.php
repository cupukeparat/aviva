<?php
declare(strict_types=1);

/* Pesanan lewat WhatsApp: pesan masuk dari webhook Fonnte, dibaca asisten AI menjadi draf, lalu operator membuat notanya di Kasir.
   Isi pesan ditulis orang luar. Hasil bacanya hanya mengisi draf; harga, stok, dan balasan selalu dari aplikasi. */

const BALAS_TERIMA = "Terima kasih, pesanan Bapak/Ibu sudah kami terima dan sedang dicek admin.\n\n{toko}";
const BALAS_KOSONG = "Mohon maaf, {barang} sedang kosong. Pesanan Bapak/Ibu sudah kami catat, dan admin akan mengabari kalau barangnya sudah ada.\n\n{toko}";
const BALAS_TANYA = "Terima kasih sudah menghubungi kami.\n\n{jawaban}\n\nKalau mau memesan, tulis nama barang dan jumlahnya di sini.\n\n{toko}";
const PESANAN_BUKA = "status IN('antri','dibaca','siap','gagal','bukan')";
const GABUNG_JAM = 6;
const JEDA_BACA = 20;
const MAKS_OTOMATIS = 10;
const MAKS_PESAN_HARI = 60;

/* ---- pesan masuk ---- */

function kunci_wa_sah(mixed $k): bool
{
    $h = (string) nilai("SELECT nilai FROM setelan WHERE kunci='wa_kunci'");
    return $h !== '' && is_string($k) && preg_match('/^[0-9a-f]{48}$/', $k) && hash_equals($h, hash('sha256', $k));
}

/** Satu rangkaian pesan dari nomor yang sama menjadi satu pesanan, karena orang sering memesan dalam beberapa pesan pendek. */
function terima_wa(array $d): bool
{
    try { $nomor = nomor_wa(teks($d, 'sender', 60)); } catch (Galat) { return false; }
    if (teks($d, 'member') !== '' || str_contains(teks($d, 'sender', 60), '@g')) return false; // grup
    if (preg_replace('/\D/', '', teks($d, 'device', 60)) === $nomor) return false;
    $isi = teks($d, 'message', 2000);
    if (teks($d, 'url') !== '' || teks($d, 'extension') !== '' || $isi === '' || $isi === 'non-text message') $isi = trim(($isi === 'non-text message' ? '' : $isi) . "\n[mengirim foto atau berkas, lihat di WhatsApp]");
    $kunci = hash('sha256', $nomor . '|' . (teks($d, 'inboxid', 60) ?: teks($d, 'timestamp', 60) . '|' . $isi));
    return transaksi(function () use ($nomor, $isi, $kunci, $d) {
        if (nilai('SELECT 1 FROM wa_masuk WHERE kunci=?', [$kunci])) return false;
        if (nilai('SELECT COUNT(*) FROM wa_masuk m JOIN pesanan p ON p.id=m.pesanan_id WHERE p.nomor=? AND m.waktu>=?', [$nomor, menit_lalu(1440)]) >= MAKS_PESAN_HARI) return false;
        $id = nilai('SELECT id FROM pesanan WHERE nomor=? AND ' . PESANAN_BUKA . ' AND terakhir>=? ORDER BY id DESC LIMIT 1', [$nomor, menit_lalu(60 * GABUNG_JAM)]);
        if ($id) q("UPDATE pesanan SET status='antri',pesan='',terakhir=?,versi=versi+1,nama=? WHERE id=?", [sekarang(), teks($d, 'name', 80), $id]);
        else $id = sisip('INSERT INTO pesanan(waktu,terakhir,nomor,nama,pelanggan_id) VALUES(?,?,?,?,?)', [sekarang(), sekarang(), $nomor, teks($d, 'name', 80), pelanggan_wa($nomor)]);
        q('INSERT INTO wa_masuk(pesanan_id,kunci,waktu,isi) VALUES(?,?,?,?)', [$id, $kunci, sekarang(), $isi]);
        return true;
    });
}

/** Pelanggan dengan nomor ini; kosong kalau tidak ada atau nomornya dipakai lebih dari satu pelanggan. */
function pelanggan_wa(string $nomor): ?int
{
    $ada = [];
    foreach (semua("SELECT id,hp FROM pelanggan WHERE aktif=1 AND hp<>''") as $g) {
        foreach (preg_split('~[/,;]~', $g['hp']) as $x) {
            try { if (nomor_wa($x) === $nomor) $ada[$g['id']] = 1; } catch (Galat) { }
        }
    }
    return count($ada) === 1 ? array_key_first($ada) : null;
}

/* ---- dibaca asisten AI ---- */

function lepas_pesanan_macet(): void
{
    if (nilai("SELECT 1 FROM pesanan WHERE status='dibaca' AND ambil<?", [menit_lalu(5)]))
        q("UPDATE pesanan SET status='gagal',pesan='Hermes tidak memberi kabar selesai.' WHERE status='dibaca' AND ambil<?", [menit_lalu(5)]);
}

/** Yang dikirim ke AI hanya isi pesan dan daftar nama barang. Nomor, nama pelanggan, harga, dan stok tidak ikut. */
function ambil_pesanan(): array
{
    lepas_pesanan_macet();
    $tunggu = date('Y-m-d H:i:s', time() - JEDA_BACA); // beri waktu pelanggan menyelesaikan pesannya
    if (!nilai("SELECT 1 FROM pesanan WHERE status='antri' AND terakhir<=?", [$tunggu])) return ['pesanan' => null];
    return transaksi(function () use ($tunggu) {
        $p = satu("SELECT id,versi,dijawab FROM pesanan WHERE status='antri' AND terakhir<=? ORDER BY terakhir LIMIT 1", [$tunggu]);
        if (!$p) return ['pesanan' => null];
        q("UPDATE pesanan SET status='dibaca',ambil=? WHERE id=?", [sekarang(), $p['id']]);
        $pesan = array_reverse(array_column(semua('SELECT isi FROM wa_masuk WHERE pesanan_id=? ORDER BY id DESC LIMIT 20', [$p['id']]), 'isi'));
        return ['pesanan' => ['id' => $p['id'], 'versi' => $p['versi'],
            'pesan' => $pesan,
            'terjawab' => max(0, $p['dijawab'] - ($p['versi'] - count($pesan))), // pesan pertama yang sudah dibalas, hanya sebagai konteks
            'kelompok' => kelompok_barang(),
            'barang' => array_map(fn($b) => ['id' => $b['id'], 'kode' => $b['kode'] ?? '', 'nama' => $b['nama'], 'untuk' => $b['hewan'], 'satuan' => array_column($b['satuan_jual'], 'nama')], daftar_produk(false)),
        ]];
    });
}

function terima_hasil_pesanan(array $d): bool
{
    $id = (int) ($d['id'] ?? 0);
    $versi = (int) ($d['versi'] ?? 0);
    if (empty($d['ok'])) return (bool) q("UPDATE pesanan SET status='gagal',pesan=? WHERE id=? AND versi=? AND status='dibaca'", [teks($d, 'pesan', 300) ?: 'Pesan tidak bisa dibaca.', $id, $versi])->rowCount();
    $h = is_array($d['hasil'] ?? null) ? $d['hasil'] : [];
    $item = baca_barang($h['item'] ?? null);
    $tanya = [];
    foreach (array_slice(is_array($h['tanya'] ?? null) ? $h['tanya'] : [], 0, 10) as $i) { // satu pertanyaan bisa cocok dengan beberapa barang
        if (!is_array($i)) continue;
        $kel = array_values(array_filter(kelompok_barang(), fn($k) => strcasecmp($k, teks($i, 'kelompok', 60)) === 0))[0] ?? null;
        if ($kel !== null) { $tanya[] = ['jenis' => 'kelompok', 'nama' => $kel]; continue; }
        $cocok = baca_barang(array_map(fn($b) => ['barang' => $b] + $i, array_slice(array_values(array_unique(array_filter((array) ($i['barang'] ?? 0), 'is_numeric'))) ?: [0], 0, 10)));
        array_push($tanya, ...(array_filter($cocok, fn($x) => $x['produk_id']) ?: array_slice($cocok, 0, 1)));
    }
    foreach (['tanya_daftar' => 'daftar', 'tanya_pesanan' => 'pesanan'] as $k => $v) if (($h[$k] ?? false) === true) $tanya[] = ['jenis' => $v];
    $harga = ($h['tanya_harga'] ?? false) === true ? 1 : 0;
    $yakin = in_array($h['yakin'] ?? null, YAKIN, true) ? $h['yakin'] : 'rendah';
    $jenis = $item || ($h['jenis'] ?? '') === 'pesanan' ? 'pesanan' : 'lain';
    $status = $jenis === 'pesanan' || $tanya || $harga ? 'siap' : 'bukan';
    $ok = (bool) q("UPDATE pesanan SET status=?,pesan='',jenis=?,item=?,tanya=?,tanya_harga=?,catatan=?,yakin=? WHERE id=? AND versi=? AND status='dibaca'",
        [$status, $jenis, json_encode($item, JSON_UNESCAPED_UNICODE), json_encode($tanya, JSON_UNESCAPED_UNICODE), $harga, teks($h, 'catatan', 300), $yakin, $id, $versi])->rowCount();
    if ($ok && $status === 'siap') balas_otomatis($id);
    return $ok;
}

/** Hanya barang dan satuan yang memang ada di aplikasi yang diterima; sisanya tetap disimpan sebagai tulisan pelanggan. */
function baca_barang(mixed $daftar): array
{
    $barang = array_column(daftar_produk(false), null, 'id');
    $r = [];
    foreach (array_slice(is_array($daftar) ? $daftar : [], 0, 40) as $i) {
        if (!is_array($i)) continue;
        $b = $barang[is_numeric($i['barang'] ?? null) ? (int) $i['barang'] : 0] ?? null;
        $s = null;
        foreach ($b['satuan_jual'] ?? [] as $x) if (strcasecmp($x['nama'], teks($i, 'satuan', 30)) === 0) $s = $x['id'];
        $qty = is_numeric($i['qty'] ?? null) && $i['qty'] > 0 && $i['qty'] <= 100000 ? round((float) $i['qty'], 3) : 0;
        $r[] = ['produk_id' => $b['id'] ?? null, 'satuan_id' => $s, 'qty' => $qty, 'tulisan' => teks($i, 'tulisan', 120)];
    }
    return $r;
}

/* ---- balasan ---- */

function setelan_wa(): array
{
    $s = setelan();
    return ['otomatis' => ($s['wa_otomatis'] ?? '') === '1', 'terima' => $s['wa_terima'] ?? BALAS_TERIMA, 'kosong' => $s['wa_kosong'] ?? BALAS_KOSONG, 'tanya' => $s['wa_tanya'] ?? BALAS_TANYA, 'webhook' => isset($s['wa_kunci'])];
}

/** Barang yang dipesan dan benar-benar kosong. Stok nol yang belum pernah dicatat tidak dianggap kosong. @return string[] */
function barang_kosong(array $item): array
{
    $r = [];
    foreach ($item as $i) {
        $b = $i['produk_id'] ? satu('SELECT nama FROM produk p WHERE id=? AND aktif=1 AND jasa=0 AND stok<=0 AND EXISTS(SELECT 1 FROM mutasi m WHERE m.produk_id=p.id)', [$i['produk_id']]) : null;
        if ($b) $r[$i['produk_id']] = $b['nama'];
    }
    return array_values($r);
}

/** Dijawab langsung tanpa menyebut angka stok. Yang diserahkan ke admin hanya barang yang stoknya belum pernah dicatat. */
function jawab_stok(array $i, bool $yakin): array
{
    $b = $i['produk_id'] ? satu('SELECT id,nama,stok,jasa,EXISTS(SELECT 1 FROM mutasi m WHERE m.produk_id=p.id) AS dicatat FROM produk p WHERE id=? AND aktif=1', [$i['produk_id']]) : null;
    if (!$b) return ['', true];
    if ($b['jasa']) return ["{$b['nama']}: tersedia.", false];
    if (!$b['dicatat'] || !$yakin) return ["{$b['nama']}: sedang dicek admin.", true];
    if ($b['stok'] <= 0) return ["{$b['nama']}: mohon maaf, sedang kosong.", false];
    $isi = (float) ($i['satuan_id'] ? nilai('SELECT isi FROM satuan_jual WHERE id=?', [$i['satuan_id']]) : nilai('SELECT MAX(isi) FROM satuan_jual WHERE produk_id=?', [$b['id']]));
    return $i['qty'] * max($isi, 0.001) <= $b['stok'] ? ["{$b['nama']}: tersedia.", false] : ["{$b['nama']}: tersedia, jumlahnya akan dipastikan admin.", true];
}

/** Yang bisa ditanyakan sebagai kelompok: hewan dan kategori (kebanyakan merek). @return string[] */
function kelompok_barang(): array
{
    $r = [];
    foreach (semua("SELECT DISTINCT hewan FROM produk WHERE aktif=1 AND hewan<>''") as $x) foreach (explode(', ', $x['hewan']) as $h) $r[$h] = $h;
    foreach (semua("SELECT DISTINCT kategori FROM produk WHERE aktif=1 AND kategori NOT IN('','Umum')") as $x) $r[$x['kategori']] = $x['kategori'];
    return array_values($r);
}

function jawab_kelompok(string $nama): array
{
    $ada = [];
    $ragu = false;
    foreach (semua('SELECT p.nama,p.kategori,p.hewan,p.stok,EXISTS(SELECT 1 FROM mutasi m WHERE m.produk_id=p.id) AS dicatat FROM produk p WHERE aktif=1 AND jasa=0 ORDER BY p.nama') as $b) {
        $hewan = in_array($nama, explode(', ', $b['hewan']), true) && stripos($b['kategori'], 'obat') === false;
        if (!$hewan && strcasecmp($b['kategori'], $nama) !== 0) continue;
        if ($b['dicatat'] && $b['stok'] > 0) $ada[] = $b['nama'];
        elseif (!$b['dicatat']) $ragu = true;
    }
    if (!$ada) return $ragu ? ["$nama: sedang dicek admin.", true] : ["$nama: mohon maaf, sedang kosong.", false];
    return ["$nama, yang tersedia:\n- " . implode("\n- ", array_slice($ada, 0, 40)) . (count($ada) > 40 ? "\n- dan lainnya" : ''), false];
}

/** Semua nama barang yang ada stoknya, dikelompokkan per kategori. */
function jawab_daftar(): array
{
    $r = [];
    foreach (semua('SELECT p.nama,p.kategori FROM produk p WHERE aktif=1 AND jasa=0 AND stok>0 AND EXISTS(SELECT 1 FROM mutasi m WHERE m.produk_id=p.id) ORDER BY p.kategori,p.nama LIMIT 150') as $b) $r[in_array($b['kategori'], ['', 'Umum'], true) ? 'Lainnya' : $b['kategori']][] = $b['nama'];
    if (!$r) return ['Daftar barang sedang dicek admin.', true];
    if (isset($r['Lainnya'])) { $x = $r['Lainnya']; unset($r['Lainnya']); $r['Lainnya'] = $x; }
    return ["Barang yang tersedia:\n\n" . implode("\n\n", array_map(fn($k, $v) => "*$k*\n" . implode(', ', $v), array_keys($r), $r)), false];
}

function jawab_pesanan(array $p): array
{
    if ($p['jenis'] === 'pesanan') return ['Pesanan Bapak/Ibu sudah kami catat dan sedang diproses admin.', true];
    $n = nilai("SELECT j.nomor FROM pesanan p JOIN penjualan j ON j.id=p.penjualan_id WHERE p.nomor=? AND p.status='setuju' AND j.batal=0 AND p.putus_waktu>=? ORDER BY p.putus_waktu DESC LIMIT 1", [$p['nomor'], menit_lalu(1440 * 14)]);
    return [$n ? "Pesanan terakhir Bapak/Ibu sudah dibuatkan nota $n. Kelanjutannya akan dikabari admin." : 'Pesanan Bapak/Ibu sedang dicek admin.', true];
}

/** Kalimatnya dari Pengaturan, nama barang dan stoknya dari aplikasi, tidak pernah dari AI. */
function susun_balasan(array $p): array
{
    $s = setelan_wa();
    $toko = setelan()['toko'];
    $yakin = $p['yakin'] !== 'rendah';
    $pesanan = '';
    if ($p['jenis'] === 'pesanan') {
        $kosong = $yakin ? barang_kosong(json_decode($p['item'], true) ?: []) : [];
        $pesanan = strtr($s[$kosong ? 'kosong' : 'terima'], ['{barang}' => implode(', ', $kosong), '{toko}' => $toko]);
    }
    $baris = [];
    $admin = false; // masih ada yang dijanjikan dijawab admin
    foreach (json_decode($p['tanya'], true) ?: [] as $i) {
        [$t, $a] = match ($i['jenis'] ?? '') { 'kelompok' => jawab_kelompok($i['nama']), 'daftar' => jawab_daftar(), 'pesanan' => jawab_pesanan($p), default => jawab_stok($i, $yakin) };
        $baris[] = $t ?: 'Barang yang ditanyakan belum ada di daftar kami, admin akan memastikannya.';
        $admin = $admin || $a;
    }
    if ($p['tanya_harga']) { $baris[] = 'Harga akan dijawab admin.'; $admin = true; }
    return ['pesanan' => $pesanan, 'kosong' => !empty($kosong), 'jawaban' => implode("\n", array_unique($baris)), 'admin' => $admin, 'pembungkus' => strtr($s['tanya'], ['{toko}' => $toko])];
}

function teks_balasan(array $b): string
{
    if ($b['jawaban'] === '') return $b['pesanan'];
    return $b['pesanan'] === '' ? strtr($b['pembungkus'], ['{jawaban}' => $b['jawaban']]) : $b['jawaban'] . "\n\n" . $b['pesanan'];
}

function balas_otomatis(int $id): void
{
    if (!setelan_wa()['otomatis'] || token_fonnte() === '') return;
    $p = satu('SELECT * FROM pesanan WHERE id=?', [$id]);
    // Batas harian mencegah balas-membalas tanpa henti dengan nomor yang juga memakai balasan otomatis.
    if (nilai("SELECT COUNT(*) FROM pesan_wa WHERE jenis='balasan' AND nomor=? AND waktu>=?", [$p['nomor'], date('Y-m-d 00:00:00')]) >= MAKS_OTOMATIS) return;
    try { kirim_balasan($p, null); } catch (Galat) { /* sebabnya tercatat di pesan_wa dan terlihat operator */ }
}

function kirim_balasan(array $p, ?int $user): array
{
    $b = susun_balasan($p);
    if ($user === null) { // otomatis: jangan mengulang yang sudah dikirim
        if ($p['balasan'] === $b['pesanan'] || (!$b['kosong'] && $p['balasan'] !== '')) $b['pesanan'] = '';
        if ($p['dijawab'] >= $p['versi']) $b['jawaban'] = '';
    }
    $isi = teks_balasan($b);
    if ($isi === '') { if ($user === null) return ['nomor' => $p['nomor']]; throw new Galat('Tidak ada yang perlu dibalas dari pesan ini.'); }
    if (!q('UPDATE pesanan SET balasan=?,dijawab=versi WHERE id=? AND versi=? AND dijawab=? AND balasan=?', [$b['pesanan'] ?: $p['balasan'], $p['id'], $p['versi'], $p['dijawab'], $p['balasan']])->rowCount())
        throw new Galat('Ada pesan baru, atau balasan sedang dikirim. Muat ulang halaman.');
    try {
        $r = kirim_pesan('balasan', $p['pelanggan_id'], $p['id'], $p['nomor'], $isi, $user);
    } catch (Galat $e) {
        if ($e->getCode() === 1) q('UPDATE pesanan SET balasan=?,dijawab=? WHERE id=?', [$p['balasan'], $p['dijawab'], $p['id']]); // pasti tidak terkirim
        throw $e;
    }
    // Pertanyaan yang sudah terjawab penuh tidak perlu menunggu operator.
    if ($p['jenis'] === 'lain' && !$b['admin']) q("UPDATE pesanan SET status='bukan' WHERE id=? AND versi=? AND status='siap'", [$p['id'], $p['versi']]);
    return $r;
}

function balas_pesanan(array $d, int $user): array { return kirim_balasan(pesanan_buka((int) ($d['id'] ?? 0)), $user); }

/* ---- operator ---- */

function jumlah_pesanan(): int { return (int) nilai("SELECT COUNT(*) FROM pesanan WHERE status IN('antri','dibaca','siap','gagal')"); }

function daftar_pesanan(): array
{
    lepas_pesanan_macet();
    $dari = 'SELECT p.*,g.nama AS pelanggan,u.nama AS pemutus,j.nomor AS nota,j.batal FROM pesanan p LEFT JOIN pelanggan g ON g.id=p.pelanggan_id LEFT JOIN pengguna u ON u.id=p.putus_oleh LEFT JOIN penjualan j ON j.id=p.penjualan_id';
    $lengkap = function (array $p): array {
        $p['masuk'] = semua('SELECT waktu,isi FROM wa_masuk WHERE pesanan_id=? ORDER BY id', [$p['id']]);
        $b = susun_balasan($p);
        $p['usul'] = teks_balasan($b);
        $p['terjawab'] = $p['dijawab'] >= $p['versi'];
        foreach (['item', 'tanya'] as $x) $p[$x] = json_decode($p[$x], true) ?: [];
        $p['kirim'] = satu("SELECT status,keterangan,waktu FROM pesan_wa WHERE jenis='balasan' AND dok_id=? ORDER BY id DESC LIMIT 1", [$p['id']]);
        unset($p['ambil']);
        return $p;
    };
    $k = keadaan_cek();
    return [
        'menunggu' => array_map($lengkap, semua("$dari WHERE p.status IN('antri','dibaca','siap','gagal') ORDER BY p.id LIMIT 200")),
        'bukan' => array_map($lengkap, semua("$dari WHERE p.status='bukan' AND p.terakhir>=? ORDER BY p.id DESC LIMIT 50", [menit_lalu(1440 * 3)])),
        'selesai' => array_map(fn($p) => array_intersect_key($p, array_flip(['id', 'waktu', 'nomor', 'nama', 'pelanggan', 'status', 'pesan', 'nota', 'batal', 'penjualan_id', 'pemutus', 'putus_waktu'])), semua("$dari WHERE p.status IN('setuju','tolak') ORDER BY p.putus_waktu DESC LIMIT 100")),
        'hadir' => $k['hadir'], 'otomatis' => setelan_wa()['otomatis'], 'webhook' => setelan_wa()['webhook'], 'fonnte' => token_fonnte() !== '',
    ];
}

function pesanan_buka(int $id): array
{
    $p = satu('SELECT * FROM pesanan WHERE id=?', [$id]) ?: throw new Galat('Pesanan tidak ditemukan.');
    if (in_array($p['status'], ['setuju', 'tolak'], true)) throw new Galat('Pesanan ini sudah ' . ($p['status'] === 'setuju' ? 'menjadi nota' : 'ditolak') . '. Muat ulang Pesanan WA.');
    return $p;
}

/** Dipanggil di dalam transaksi pembuatan nota, jadi satu pesanan tidak bisa menjadi dua nota. */
function tutup_pesanan(array $d, int $nota, ?int $pelanggan, int $user): void
{
    $p = pesanan_buka((int) ($d['id'] ?? 0));
    if ($p['versi'] !== (int) ($d['versi'] ?? 0)) throw new Galat('Pelanggan mengirim pesan baru untuk pesanan ini. Buka lagi dari menu Pesanan WA supaya tidak ada yang terlewat.');
    q("UPDATE pesanan SET status='setuju',pesan='',pelanggan_id=?,penjualan_id=?,putus_oleh=?,putus_waktu=? WHERE id=?", [$pelanggan, $nota, $user, sekarang(), $p['id']]);
    // Nomornya sudah pasti dari pengirim, jadi pesanan berikutnya langsung dikenali.
    if ($pelanggan) q("UPDATE pelanggan SET hp=? WHERE id=? AND TRIM(hp)=''", [preg_replace('/^62/', '0', $p['nomor']), $pelanggan]);
}

function tolak_pesanan(array $d, int $user): void
{
    transaksi(function () use ($d, $user) {
        $p = pesanan_buka((int) ($d['id'] ?? 0));
        q("UPDATE pesanan SET status='tolak',pesan=?,putus_oleh=?,putus_waktu=? WHERE id=?", [teks($d, 'alasan'), $user, sekarang(), $p['id']]);
    });
}

/** Pertanyaan yang sudah ditangani operator, misalnya dijawab langsung di WhatsApp. */
function selesai_pesanan(int $id): void
{
    if (!q("UPDATE pesanan SET status='bukan' WHERE id=? AND jenis='lain' AND status='siap'", [$id])->rowCount()) throw new Galat('Pertanyaan ini sudah selesai. Muat ulang halaman.');
}

function ulang_pesanan(int $id): void
{
    if (!q("UPDATE pesanan SET status='antri',pesan='' WHERE id=? AND status IN('gagal','bukan')", [$id])->rowCount()) throw new Galat('Pesanan ini tidak perlu dibaca ulang.');
}

/* ---- pengaturan, khusus admin ---- */

function simpan_setelan_wa(array $d): array
{
    $tulis = fn(string $k, string $v) => q('INSERT OR REPLACE INTO setelan VALUES(?,?)', [$k, $v]);
    if (!empty($d['kunci'])) {
        $k = bin2hex(random_bytes(24));
        $tulis('wa_kunci', hash('sha256', $k));
        return setelan_wa() + ['kunci' => $k];
    }
    if (!empty($d['cabut'])) { q("DELETE FROM setelan WHERE kunci='wa_kunci'"); return setelan_wa(); }
    $terima = teks($d, 'terima', 1000) ?: BALAS_TERIMA;
    $kosong = teks($d, 'kosong', 1000) ?: BALAS_KOSONG;
    if (!str_contains($kosong, '{barang}')) throw new Galat('Balasan stok kosong harus memuat {barang}.');
    $tanya = teks($d, 'tanya', 1000) ?: BALAS_TANYA;
    if (!str_contains($tanya, '{jawaban}')) throw new Galat('Balasan pertanyaan harus memuat {jawaban}.');
    if (!empty($d['otomatis']) && token_fonnte() === '') throw new Galat('Isi token Fonnte dulu sebelum menyalakan balasan otomatis.');
    $tulis('wa_terima', $terima);
    $tulis('wa_kosong', $kosong);
    $tulis('wa_tanya', $tanya);
    $tulis('wa_otomatis', empty($d['otomatis']) ? '0' : '1');
    return setelan_wa();
}
