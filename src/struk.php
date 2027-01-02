<?php
declare(strict_types=1);

/* Scan struk: foto diunggah, dibaca asisten AI di server Hermes, lalu orang yang menyetujui. Baru saat disetujui menjadi biaya. */

/** Gaji tidak lewat struk, supaya menu ini aman dibagikan ke karyawan. */
const JENIS_STRUK = ['BBM dan transportasi', 'Bongkar muat', 'Listrik dan air', 'Internet dan pulsa', 'Sewa tempat', 'Servis kendaraan', 'Perlengkapan toko', 'Konsumsi', 'Pajak dan iuran', 'Lain-lain'];
const STRUK_BUKA = "status IN('antri','dibaca','siap','gagal')";

function unggah_struk(array $d, int $user): int
{
    $foto = is_string($d['foto'] ?? null) ? baca_foto($d['foto'], 1_500_000, 2000) : '';
    if ($foto === '') throw new Galat('Pilih foto struknya dulu.');
    $tanda = substr(hash('sha256', $foto), 0, 16);
    return transaksi(function () use ($foto, $tanda, $user) {
        if ($a = satu("SELECT waktu FROM struk WHERE tanda=? AND status<>'tolak'", [$tanda])) throw new Galat('Foto ini sudah pernah dikirim ' . date('d/m/Y H.i', strtotime($a['waktu'])) . '.');
        if (nilai('SELECT COUNT(*) FROM struk WHERE ' . STRUK_BUKA) >= 100) throw new Galat('Sudah ada 100 struk yang menunggu. Setujui atau tolak dulu sebagian.');
        $s = db()->prepare('INSERT INTO struk(foto,tanda,waktu,pengirim) VALUES(?,?,?,?)');
        $s->bindValue(1, $foto, PDO::PARAM_LOB);
        $s->bindValue(2, $tanda);
        $s->bindValue(3, sekarang());
        $s->bindValue(4, $user, PDO::PARAM_INT);
        $s->execute();
        return (int) db()->lastInsertId();
    });
}

function foto_struk(int $id): string { return (string) (nilai('SELECT foto FROM struk WHERE id=?', [$id]) ?: throw new Galat('Foto tidak ada.')); }

/** Hermes yang mati di tengah jalan tidak boleh membuat struk tertahan. */
function lepas_struk_macet(): void
{
    if (nilai("SELECT 1 FROM struk WHERE status='dibaca' AND ambil<?", [menit_lalu(5)]))
        q("UPDATE struk SET status='gagal',pesan='Hermes tidak memberi kabar selesai.' WHERE status='dibaca' AND ambil<?", [menit_lalu(5)]);
}

function jumlah_struk_menunggu(): int { return (int) nilai('SELECT COUNT(*) FROM struk WHERE ' . STRUK_BUKA); }

function daftar_struk(): array
{
    lepas_struk_macet();
    $kolom = 's.id,s.tanda,s.waktu,s.status,s.pesan,s.tanggal,s.toko,s.jumlah,s.kategori,s.metode,s.catatan,s.yakin,s.biaya_id,s.putus_waktu,u.nama AS pengirim,p.nama AS pemutus';
    $dari = 'FROM struk s LEFT JOIN pengguna u ON u.id=s.pengirim LEFT JOIN pengguna p ON p.id=s.putus_oleh';
    $k = keadaan_cek();
    return [
        'menunggu' => array_map(fn($s) => $s + ['mirip' => $s['status'] === 'siap' ? biaya_mirip($s['tanggal'], $s['jumlah']) : ''], semua("SELECT $kolom $dari WHERE s." . STRUK_BUKA . ' ORDER BY s.id')),
        'selesai' => semua("SELECT $kolom $dari WHERE s.status IN('setuju','tolak') ORDER BY s.putus_waktu DESC,s.id DESC LIMIT 100"),
        'jenis' => JENIS_STRUK, 'ada' => $k['ada'], 'hadir' => $k['hadir'],
    ];
}

/** Biaya lain di tanggal dan jumlah yang sama; gaji tidak disebut karena menu ini bisa dibuka karyawan. */
function biaya_mirip(string $tanggal, int $jumlah): string
{
    if ($tanggal === '' || !$jumlah) return '';
    $b = satu("SELECT kategori,penerima FROM biaya WHERE substr(waktu,1,10)=? AND jumlah=? AND kategori<>'Gaji'", [$tanggal, $jumlah]);
    return $b ? trim($b['kategori'] . ', ' . $b['penerima'], ', ') : '';
}

function struk_buka(int $id): array
{
    $s = satu('SELECT id,status FROM struk WHERE id=?', [$id]) ?: throw new Galat('Struk tidak ditemukan.');
    if (in_array($s['status'], ['setuju', 'tolak'], true)) throw new Galat('Struk ini sudah ' . ($s['status'] === 'setuju' ? 'disetujui' : 'ditolak') . '. Muat ulang halaman.');
    return $s;
}

function setujui_struk(array $d, int $user): int
{
    return transaksi(function () use ($d, $user) {
        $id = struk_buka((int) ($d['id'] ?? 0))['id'];
        if (!in_array($d['kategori'] ?? '', JENIS_STRUK, true)) throw new Galat('Pilih jenis biayanya.');
        $isi = ['tanggal' => teks($d, 'tanggal', 10), 'kategori' => $d['kategori'], 'penerima' => teks($d, 'toko', 100), 'jumlah' => $d['jumlah'] ?? 0, 'metode' => $d['metode'] ?? 'tunai', 'catatan' => teks($d, 'catatan')];
        $biaya = tulis_biaya($isi, $user);
        $b = satu('SELECT * FROM biaya WHERE id=?', [$biaya]);
        $mirip = satu("SELECT kategori FROM biaya WHERE id<>? AND waktu=? AND jumlah=? AND kategori<>'Gaji'", [$biaya, $b['waktu'], $b['jumlah']]);
        if ($mirip && empty($d['tetap'])) throw new Galat("Mungkin dobel: sudah ada biaya {$mirip['kategori']} dengan tanggal dan jumlah yang sama. Kalau memang struk lain, centang \"Bukan struk dobel\".");
        q("UPDATE struk SET status='setuju',pesan='',tanggal=?,toko=?,jumlah=?,kategori=?,metode=?,catatan=?,biaya_id=?,putus_oleh=?,putus_waktu=? WHERE id=?",
            [substr($b['waktu'], 0, 10), $b['penerima'], $b['jumlah'], $b['kategori'], $b['metode'], $b['catatan'], $biaya, $user, sekarang(), $id]);
        return $biaya;
    });
}

function tolak_struk(array $d, int $user): void
{
    transaksi(function () use ($d, $user) {
        $id = struk_buka((int) ($d['id'] ?? 0))['id'];
        q("UPDATE struk SET status='tolak',pesan=?,putus_oleh=?,putus_waktu=? WHERE id=?", [teks($d, 'alasan'), $user, sekarang(), $id]);
    });
}

function ulang_struk(int $id): void
{
    if (!q("UPDATE struk SET status='antri',pesan='' WHERE id=? AND status='gagal'", [$id])->rowCount()) throw new Galat('Struk ini tidak perlu dibaca ulang.');
}

/* ---- dipanggil dari server Hermes ---- */

function ambil_struk(): array
{
    lepas_struk_macet();
    // Dicek dulu tanpa mengunci: pertanyaan ini datang tiap beberapa detik.
    if (!nilai("SELECT 1 FROM struk WHERE status='antri'")) return ['struk' => null];
    return transaksi(function () {
        $s = satu("SELECT id,foto FROM struk WHERE status='antri' ORDER BY id LIMIT 1");
        if (!$s) return ['struk' => null];
        q("UPDATE struk SET status='dibaca',ambil=? WHERE id=?", [sekarang(), $s['id']]);
        return ['struk' => ['id' => $s['id'], 'foto' => base64_encode($s['foto']), 'jenis' => JENIS_STRUK]];
    });
}

/** Hasil baca hanya mengisi formulir. Yang meragukan dikosongkan supaya orang yang mengisinya. */
function terima_struk(array $d): bool
{
    $id = (int) ($d['id'] ?? 0);
    $h = is_array($d['hasil'] ?? null) ? $d['hasil'] : [];
    if (empty($d['ok'])) return (bool) q("UPDATE struk SET status='gagal',pesan=? WHERE id=? AND status='dibaca'", [teks($d, 'pesan', 300) ?: 'Foto tidak bisa dibaca.', $id])->rowCount();
    $tgl = teks($h, 'tanggal', 10);
    if (preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})$#', $tgl, $m)) $tgl = sprintf('%s-%02d-%02d', $m[3], $m[2], $m[1]); // AI kadang menyalin bentuk di struk
    $t = DateTime::createFromFormat('!Y-m-d', $tgl);
    if (!$t || $t->format('Y-m-d') !== $tgl || $tgl > date('Y-m-d')) $tgl = '';
    $jumlah = $h['jumlah'] ?? 0;
    $jumlah = is_numeric($jumlah) && $jumlah > 0 && $jumlah <= 1e9 ? (int) round((float) $jumlah) : 0;
    $pilih = fn(string $k, array $sah, string $lain) => in_array($h[$k] ?? null, $sah, true) ? $h[$k] : $lain;
    return (bool) q("UPDATE struk SET status='siap',pesan='',tanggal=?,toko=?,jumlah=?,kategori=?,metode=?,catatan=?,yakin=? WHERE id=? AND status='dibaca'",
        [$tgl, teks($h, 'toko', 100), $jumlah, $pilih('kategori', JENIS_STRUK, ''), $pilih('metode', METODE, ''), teks($h, 'catatan'), $pilih('yakin', ['tinggi', 'sedang', 'rendah'], 'rendah'), $id])->rowCount();
}
