<?php
declare(strict_types=1);

/* Kirim WhatsApp lewat Fonnte (docs.fonnte.com). Token hanya ada di basis data, tidak pernah dikirim ke browser atau ikut cadangan unduhan. */

const PESAN_TAGIH = "Yth. {nama},\n\nKami dari {toko}. Sisa pembayaran pakan yang sudah lewat jatuh tempo tercatat {tagihan} dari {jumlah_nota} nota.\n\nMohon konfirmasinya. Kalau sudah dibayar, pesan ini boleh diabaikan. Terima kasih.";

function rupiah(int $n): string { return 'Rp ' . number_format($n, 0, ',', '.'); }

function token_fonnte(): string { return (string) nilai("SELECT nilai FROM setelan WHERE kunci='fonnte_token'"); }

/** Nomor lengkap dengan kode negara. Jika ada beberapa nomor dalam satu isian, yang pertama dipakai. */
function nomor_wa(string $s): string
{
    $a = preg_replace('/\D/', '', preg_split('~[/,;]~', $s)[0]);
    if (str_starts_with($a, '0')) $a = '62' . substr($a, 1);
    elseif (str_starts_with($a, '8')) $a = '62' . $a;
    if (!preg_match('/^(62[2-9]\d{7,11}|(?!62)[1-9]\d{9,14})$/', $a)) throw new Galat('Nomor WhatsApp belum benar. Contoh: 081234567890.');
    return $a;
}

/** @return ?array jawaban Fonnte, atau null jika tidak ada jawaban yang terbaca */
function minta_fonnte(string $alamat, string $token, array $isi = []): ?array
{
    $r = @file_get_contents((getenv('AVIVA_FONNTE') ?: 'https://api.fonnte.com') . $alamat, false, stream_context_create(['http' => [
        'method' => 'POST', 'timeout' => 20, 'ignore_errors' => true, 'follow_location' => 0,
        'header' => "Authorization: $token\r\nContent-Type: application/x-www-form-urlencoded\r\n", 'content' => http_build_query($isi)]]));
    $j = json_decode((string) $r, true);
    return is_array($j) && isset($j['status']) ? $j : null;
}

function sebab_fonnte(array $j): string
{
    $s = is_scalar($j['reason'] ?? null) ? mb_substr((string) $j['reason'], 0, 150) : 'tanpa keterangan';
    return match (true) {
        str_contains($s, 'token') => 'Token Fonnte tidak dikenal. Salin ulang token perangkat dari fonnte.com.',
        str_contains($s, 'quota') => 'Kuota pesan Fonnte habis.',
        str_contains($s, 'disconnect') => 'WhatsApp di Fonnte sedang terputus. Sambungkan lagi perangkatnya di fonnte.com.',
        str_contains($s, 'target') => 'Nomor tujuan ditolak Fonnte.',
        default => "Fonnte menolak: $s.",
    };
}

function cek_fonnte(string $token): array
{
    $j = minta_fonnte('/device', $token) ?? throw new Galat('Fonnte tidak menjawab. Coba lagi sebentar lagi.');
    if (!$j['status']) throw new Galat(sebab_fonnte($j));
    $t = fn($k) => is_scalar($j[$k] ?? null) ? (string) $j[$k] : '';
    return ['nama' => $t('name'), 'nomor' => $t('device'), 'tersambung' => $t('device_status') === 'connect', 'kuota' => $t('quota'), 'paket' => $t('package'), 'sampai' => $t('expired')];
}

function simpan_fonnte(array $d): ?array
{
    if (!empty($d['hapus'])) { q("DELETE FROM setelan WHERE kunci='fonnte_token'"); return null; }
    $t = teks($d, 'token');
    if (!preg_match('/^[\x21-\x7e]{8,200}$/', $t)) throw new Galat('Tempel token dari fonnte.com, tanpa spasi.');
    $r = cek_fonnte($t);
    q("INSERT OR REPLACE INTO setelan VALUES('fonnte_token',?)", [$t]);
    return $r;
}

function keadaan_fonnte(): array
{
    $t = token_fonnte();
    return ['ada' => $t !== '', 'ekor' => $t === '' ? '' : substr($t, -4), 'pesan' => semua('SELECT p.waktu,p.jenis,p.nomor,p.status,p.keterangan,g.nama FROM pesan_wa p LEFT JOIN pelanggan g ON g.id=p.pelanggan_id ORDER BY p.id DESC LIMIT 20')];
}

function simpan_pengingat(array $d): void
{
    $h = teks($d, 'tempo_hari');
    if (!preg_match('/^\d{1,3}$/', $h) || (int) $h > 365) throw new Galat('Jatuh tempo harus angka 0 sampai 365 hari.');
    $p = teks($d, 'pesan_tagih', 2000);
    if ($p === '') $p = PESAN_TAGIH;
    if (!str_contains($p, '{tagihan}')) throw new Galat('Isi pesan harus memuat {tagihan} supaya jumlahnya tercantum.');
    foreach (['tempo_hari' => $h, 'pesan_tagih' => $p] as $k => $v) q('INSERT OR REPLACE INTO setelan VALUES(?,?)', [$k, $v]);
}

/** Pelanggan dengan nota yang umurnya lewat batas jatuh tempo, yang paling lama dulu. */
function jatuh_tempo(int $pelanggan = 0): array
{
    $s = setelan();
    $r = semua("SELECT g.id,g.nama,g.hp,COUNT(*) AS nota,SUM(j.sisa) AS tagihan,
        CAST(julianday(?)-julianday(MIN(substr(j.waktu,1,10))) AS INTEGER) AS umur,
        (SELECT MAX(waktu) FROM pesan_wa w WHERE w.pelanggan_id=g.id AND w.jenis='tagihan' AND w.status<>'gagal') AS terakhir
        FROM penjualan j JOIN pelanggan g ON g.id=j.pelanggan_id WHERE j.batal=0 AND j.sisa>0 AND g.aktif=1 AND substr(j.waktu,1,10)<date(?,?)
        AND (?=0 OR g.id=?) GROUP BY g.id ORDER BY umur DESC,g.nama", [date('Y-m-d'), date('Y-m-d'), '-' . (int) $s['tempo_hari'] . ' days', $pelanggan, $pelanggan]);
    foreach ($r as &$g) $g['isi'] = strtr($s['pesan_tagih'], ['{nama}' => $g['nama'], '{toko}' => $s['toko'], '{tagihan}' => rupiah((int) $g['tagihan']), '{jumlah_nota}' => (string) $g['nota']]);
    return $r;
}

/** Isi pesan selalu disusun server, jadi token tidak bisa dipakai mengirim pesan bebas. */
function pesan_wa(array $d, bool $admin): array
{
    $id = (int) ($d['id'] ?? 0);
    $toko = setelan()['toko'];
    switch ($d['jenis'] ?? '') {
        case 'nota':
            $j = nota($id, false);
            if ($j['batal']) throw new Galat('Nota ini sudah dibatalkan.');
            $q = fn($x) => rtrim(rtrim(number_format((float) $x, 3, ',', '.'), '0'), ',');
            $b = [$toko, "Nota {$j['nomor']}, " . date('d/m/Y', strtotime($j['waktu'])), ''];
            foreach ($j['item'] as $i) $b[] = "{$i['nama']}: " . $q($i['qty']) . " {$i['satuan']} x " . $q($i['harga']) . ' = ' . $q($i['jumlah']);
            if ($j['item']) $b[] = '';
            if ($j['diskon']) $b[] = 'Potongan: ' . rupiah($j['diskon']);
            $b[] = 'Total: ' . rupiah($j['total']);
            if ($j['sisa']) $b[] = 'Belum dibayar: ' . rupiah($j['sisa']);
            return ['pelanggan_id' => $j['pelanggan_id'], 'nama' => $j['pelanggan'] ?? '', 'hp' => $j['pelanggan_hp'] ?? '', 'isi' => trim(implode("\n", $b) . "\n\n" . setelan()['kaki'])];
        case 'tagihan':
            if (!$admin) throw new Galat('Hanya admin yang bisa mengirim tagihan.');
            if ($g = jatuh_tempo($id)[0] ?? null) return ['pelanggan_id' => $id, 'nama' => $g['nama'], 'hp' => $g['hp'], 'isi' => $g['isi']];
            $g = satu('SELECT g.nama,g.hp,COUNT(j.id) AS nota,COALESCE(SUM(j.sisa),0) AS utang FROM pelanggan g LEFT JOIN penjualan j ON j.pelanggan_id=g.id AND j.batal=0 AND j.sisa>0 WHERE g.id=?', [$id]);
            if (!$g || !$g['utang']) throw new Galat('Pelanggan ini tidak punya utang.');
            return ['pelanggan_id' => $id, 'nama' => $g['nama'], 'hp' => $g['hp'], 'isi' => "Yth. {$g['nama']},\n\nKami dari $toko. Sisa pembayaran pakan yang tercatat sebesar " . rupiah((int) $g['utang']) . " dari {$g['nota']} nota.\n\nMohon konfirmasinya. Terima kasih."];
        case 'uji':
            if (!$admin) throw new Galat('Hanya admin yang bisa mengirim pesan uji.');
            return ['pelanggan_id' => null, 'nama' => '', 'hp' => '', 'isi' => "Pesan uji dari aplikasi $toko. Pengiriman WhatsApp lewat Fonnte sudah berfungsi."];
    }
    throw new Galat('Jenis pesan tidak dikenal.');
}

function kirim_wa(array $d, int $user, bool $admin): array
{
    if (token_fonnte() === '') throw new Galat('Token Fonnte belum diisi di Pengaturan.');
    $p = pesan_wa($d, $admin);
    $nomor = nomor_wa(teks($d, 'nomor'));
    $cek = function () use ($d, $p): void {
        if ($d['jenis'] === 'tagihan' && nilai("SELECT 1 FROM pesan_wa WHERE jenis='tagihan' AND pelanggan_id=? AND status<>'gagal' AND waktu>=?", [$p['pelanggan_id'], date('Y-m-d 00:00:00')]))
            throw new Galat("{$p['nama']} sudah diingatkan hari ini.");
        if ($p['pelanggan_id'] && trim($p['hp']) === '') q('UPDATE pelanggan SET hp=? WHERE id=?', [teks($d, 'nomor'), $p['pelanggan_id']]);
    };
    return kirim_pesan($d['jenis'], $p['pelanggan_id'], (int) ($d['id'] ?? 0), $nomor, $p['isi'], $user, $cek);
}

/** Kode galat 1 berarti pasti tidak terkirim; tanpa jawaban dari Fonnte tidak bisa dipastikan. */
function kirim_pesan(string $jenis, ?int $pelanggan, int $dok, string $nomor, string $isi, ?int $user, ?callable $cek = null): array
{
    $token = token_fonnte();
    if ($token === '') throw new Galat('Token Fonnte belum diisi di Pengaturan.', 1);
    // Dicatat sebelum dikirim: dua tekanan tombol tidak menghasilkan dua tagihan.
    $id = transaksi(function () use ($jenis, $pelanggan, $dok, $nomor, $user, $cek) {
        if ($cek) $cek();
        return sisip('INSERT INTO pesan_wa(waktu,jenis,pelanggan_id,dok_id,nomor,status,pengguna_id) VALUES(?,?,?,?,?,?,?)', [sekarang(), $jenis, $pelanggan, $dok, $nomor, 'proses', $user]);
    });
    $j = minta_fonnte('/send', $token, ['target' => $nomor, 'message' => $isi, 'countryCode' => '0', 'connectOnly' => 'true', 'preview' => 'false']);
    [$status, $ket] = $j === null ? ['tidak pasti', 'Fonnte tidak menjawab. Pesan mungkin sudah terkirim, periksa dulu di WhatsApp.'] : ($j['status'] ? ['terkirim', ''] : ['gagal', sebab_fonnte($j)]);
    q('UPDATE pesan_wa SET status=?,keterangan=? WHERE id=?', [$status, $ket, $id]);
    if ($status !== 'terkirim') throw new Galat($ket, $status === 'gagal' ? 1 : 0);
    return ['nomor' => $nomor];
}
