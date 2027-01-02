<?php
declare(strict_types=1);
date_default_timezone_set('Asia/Jakarta');
ini_set('display_errors', '0');
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/toko.php';
require __DIR__ . '/../src/impor.php';
require __DIR__ . '/../src/coretax.php';
require __DIR__ . '/../src/fonnte.php';
require __DIR__ . '/../src/hak.php';
require __DIR__ . '/../src/pegawai.php';
require __DIR__ . '/../src/agen.php';
require __DIR__ . '/../src/struk.php';
require __DIR__ . '/../src/pesanan.php';

function kirim(mixed $d, int $kode = 200): never
{
    http_response_code($kode);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

function mulai_sesi(): void
{
    $dir = folder_data() . '/sesi';
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    session_save_path($dir);
    ini_set('session.gc_maxlifetime', '43200');
    ini_set('session.gc_probability', '1');
    ini_set('session.use_strict_mode', '1');
    session_name('aviva');
    $https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Lax', 'cookie_secure' => $https]);
}

function masuk(array $d): array
{
    $u = teks($d, 'username', 60);
    $kunci = mb_strtolower($u) . '|' . ($_SERVER['REMOTE_ADDR'] ?? '');
    q('DELETE FROM login_gagal WHERE waktu<?', [time() - 900]);
    if (nilai('SELECT COUNT(*) FROM login_gagal WHERE kunci=?', [$kunci]) >= 8) throw new Galat('Terlalu banyak percobaan. Coba lagi 15 menit lagi.');
    $p = satu('SELECT * FROM pengguna WHERE username=? AND aktif=1', [$u]);
    $sandi = is_string($d['sandi'] ?? null) ? $d['sandi'] : '';
    if (!$p || !password_verify($sandi, $p['sandi'])) {
        q('INSERT INTO login_gagal VALUES(?,?)', [$kunci, time()]);
        throw new Galat('Nama pengguna atau kata sandi salah.');
    }
    q('DELETE FROM login_gagal WHERE kunci=?', [$kunci]);
    session_regenerate_id(true);
    $_SESSION['id'] = $p['id'];
    $_SESSION['cap'] = md5($p['sandi']);
    return ['ok' => true];
}

function simpan_pengguna(array $d, int $saya): int
{
    $id = (int) ($d['id'] ?? 0);
    $nama = teks($d, 'nama', 60);
    $u = teks($d, 'username', 60);
    $sandi = is_string($d['sandi'] ?? null) ? $d['sandi'] : '';
    $peran = ($d['peran'] ?? '') === 'admin' ? 'admin' : 'kasir';
    $aktif = empty($d['aktif']) ? 0 : 1;
    if ($nama === '' || $u === '') throw new Galat('Nama dan nama pengguna wajib diisi.');
    if ((!$id || $sandi !== '') && mb_strlen($sandi) < 8) throw new Galat('Kata sandi minimal 8 huruf atau angka.');
    if (nilai('SELECT 1 FROM pengguna WHERE username=? AND id<>?', [$u, $id])) throw new Galat('Nama pengguna sudah dipakai.');
    if ($id && $id === $saya && ($peran !== 'admin' || !$aktif)) throw new Galat('Anda tidak bisa menonaktifkan akun admin Anda sendiri.');
    // Tanpa kiriman menu (halaman lama yang belum dimuat ulang), pilihan yang sudah ada dipertahankan.
    $menu = $peran === 'admin' ? null : (array_key_exists('menu', $d) ? susun_menu($d['menu']) : ($id ? nilai('SELECT menu FROM pengguna WHERE id=?', [$id]) : null));
    if (!$id) return sisip('INSERT INTO pengguna(nama,username,sandi,peran,menu) VALUES(?,?,?,?,?)', [$nama, $u, password_hash($sandi, PASSWORD_DEFAULT), $peran, $menu]);
    q('UPDATE pengguna SET nama=?,username=?,peran=?,aktif=?,menu=? WHERE id=?', [$nama, $u, $peran, $aktif, $menu, $id]);
    if ($sandi !== '') {
        $hash = password_hash($sandi, PASSWORD_DEFAULT);
        q('UPDATE pengguna SET sandi=? WHERE id=?', [$hash, $id]);
        if ($id === $saya) $_SESSION['cap'] = md5($hash);
    }
    return $id;
}

function ekspor(array $g): never
{
    $r = rentang($g);
    header('Content-Type: text/csv; charset=utf-8');
    header("Content-Disposition: attachment; filename=\"penjualan-{$g['dari']}-sd-{$g['sampai']}.csv\"");
    $f = fopen('php://output', 'w');
    fwrite($f, "\xEF\xBB\xBF");
    fputcsv($f, ['Tanggal', 'Nomor', 'Pelanggan', 'Produk', 'Satuan', 'Qty', 'Harga', 'Jumlah', 'Modal', 'Diskon nota', 'Total nota', 'Dibayar nota', 'Metode', 'Status'], ';', '"', '');
    // Awali teks berbahaya dengan tanda petik supaya tidak dijalankan Excel sebagai rumus.
    $aman = fn($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) && $v !== '-' ? "'" . $v : $v;
    $sebelum = null;
    foreach (q('SELECT j.waktu,j.nomor,g.nama AS plg,i.nama,i.satuan,i.qty,i.harga,i.jumlah,i.modal,j.diskon,j.total,j.dibayar,j.metode,j.batal
        FROM penjualan j LEFT JOIN penjualan_item i ON i.penjualan_id=j.id LEFT JOIN pelanggan g ON g.id=j.pelanggan_id
        WHERE j.jenis=\'jual\' AND j.waktu BETWEEN ? AND ? ORDER BY j.waktu,j.id,i.id', $r) as $b) {
        $b['qty'] = str_replace('.', ',', (string) $b['qty']);
        $b['batal'] = $b['batal'] ? 'BATAL' : '';
        // Angka tingkat nota hanya di baris pertama, supaya bisa langsung dijumlah.
        if ($b['nomor'] === $sebelum) $b['diskon'] = $b['total'] = $b['dibayar'] = '';
        $sebelum = $b['nomor'];
        fputcsv($f, array_map($aman, array_values($b)), ';', '"', '');
    }
    exit;
}

/** Hanya lewat sini, setelah hak menu diperiksa; foto tidak punya alamat yang bisa dibuka umum. */
function kirim_foto(string $isi, string $tipe = 'image/jpeg', string $simpan = 'private, no-store'): never
{
    header('Content-Type: ' . $tipe);
    header('Cache-Control: ' . $simpan);
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . strlen($isi));
    echo $isi;
    exit;
}

function cadangan(): never
{
    $t = folder_data() . '/cadangan-' . bin2hex(random_bytes(6)) . '.sqlite';
    db()->exec('VACUUM INTO ' . db()->quote($t));
    // Token Fonnte tidak ikut: berkas unduhan sering disimpan atau dikirim ke tempat lain.
    $c = new PDO('sqlite:' . $t);
    $c->exec("DELETE FROM setelan WHERE kunci IN('fonnte_token','agen_kunci','wa_kunci')");
    $c->exec('VACUUM');
    $c = null;
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="cadangan-aviva-' . date('Y-m-d-Hi') . '.sqlite"');
    header('Content-Length: ' . filesize($t));
    readfile($t);
    unlink($t);
    exit;
}

try {
    // Asisten AI memakai kunci, bukan sesi, dan hanya sampai ke alamat agen-*.
    if (str_starts_with((string) ($_GET['r'] ?? ''), 'agen-') && isset($_SERVER['HTTP_AUTHORIZATION'])) {
        if (!kunci_agen_sah($_SERVER['HTTP_AUTHORIZATION'])) kirim(['galat' => 'Kunci tidak dikenal atau sudah dicabut.'], 401);
        $d = $_SERVER['REQUEST_METHOD'] === 'POST' ? json_decode((string) file_get_contents('php://input', false, null, 0, 100_000), true) : [];
        if (!is_array($d)) throw new Galat('Kirim isi dalam bentuk JSON.');
        kirim(layani_agen($_SERVER['REQUEST_METHOD'] . ' ' . $_GET['r'], $d));
    }
    // Pesan WhatsApp dari Fonnte. Fonnte tidak menandatangani kirimannya, jadi alamatnya sendiri memuat kunci rahasia.
    if (($_GET['r'] ?? '') === 'wa-masuk') {
        if (!kunci_wa_sah($_GET['k'] ?? '')) kirim(['galat' => 'Alamat webhook tidak dikenal.'], 403);
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $d = json_decode((string) file_get_contents('php://input', false, null, 0, 200_000), true);
            terima_wa(is_array($d) ? $d : $_POST);
        }
        kirim(['ok' => true]);
    }
    mulai_sesi();
    $r = is_string($_GET['r'] ?? null) ? $_GET['r'] : '';
    $post = $_SERVER['REQUEST_METHOD'] === 'POST';
    $d = [];
    if ($post) {
        // Header khusus tidak bisa dikirim situs lain: penangkal CSRF.
        if (($_SERVER['HTTP_X_AVIVA'] ?? '') !== '1') kirim(['galat' => 'Permintaan ditolak.'], 403);
        $d = in_array($r, ['impor', 'impor-pajak'], true) ? $_POST : json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($d)) throw new Galat('Data tidak terbaca. Jika sedang mengunggah, mungkin berkasnya terlalu besar.');
    }
    $baru = !nilai('SELECT 1 FROM pengguna LIMIT 1');
    if ($post && $r === 'pasang') {
        transaksi(function () use ($d) {
            if (nilai('SELECT 1 FROM pengguna LIMIT 1')) throw new Galat('Aplikasi sudah dipasang. Silakan masuk.');
            simpan_pengguna(['peran' => 'admin', 'aktif' => 1, 'id' => 0] + $d, 0);
        });
        kirim(masuk($d));
    }
    if ($post && $r === 'masuk') kirim(masuk($d));
    if ($post && $r === 'keluar') { $_SESSION = []; session_destroy(); kirim(['ok' => true]); }

    if (!$post && $r === 'logo') { // tampil juga di halaman masuk
        session_write_close();
        $g = satu("SELECT isi,tipe FROM gambar WHERE kunci='logo'");
        $g ? kirim_foto($g['isi'], $g['tipe'], 'private, max-age=604800') : kirim(['galat' => 'Belum ada logo.'], 404);
    }

    $saya = satu('SELECT * FROM pengguna WHERE id=? AND aktif=1', [(int) ($_SESSION['id'] ?? 0)]);
    if ($saya && ($_SESSION['cap'] ?? '') !== md5($saya['sandi'])) $saya = null;
    session_write_close();
    if (!$saya) kirim(['galat' => 'Silakan masuk.', 'baru' => $baru, 'logo' => setelan()['logo'] ?? ''], 401);
    $uid = $saya['id'];
    $admin = $saya['peran'] === 'admin';
    $menu = menu_pengguna($saya);
    $punya = fn(string ...$m) => (bool) array_intersect($m, $menu);
    $modal = $punya('dashboard', 'opname', 'pembelian', 'laporan'); // menu-menu ini memang menampilkan harga modal
    $id = (int) ($_GET['id'] ?? 0);

    $alamat = [
        'GET awal' => fn() => ['saya' => ['id' => $uid, 'nama' => $saya['nama'], 'peran' => $saya['peran'], 'menu' => $menu],
            'setelan' => array_filter(setelan(), fn($k) => !str_starts_with($k, 'lama_') && !str_starts_with($k, 'agen_') && !str_starts_with($k, 'wa_') && $k !== 'fonnte_token', ARRAY_FILTER_USE_KEY) + ['fonnte' => token_fonnte() !== ''], 
            'produk' => $punya('dashboard', 'kasir', 'pesanan', 'barang', 'opname', 'pembelian', 'laporan') ? daftar_produk($modal) : [],
            'pelanggan' => $punya('dashboard', 'kasir', 'pesanan', 'pelanggan') ? daftar_pihak('piutang') : [],
            'pemasok' => $punya('dashboard', 'pembelian', 'pemasok') ? daftar_pihak('hutang') : [],
            'sopir' => $punya('kasir', 'nota') ? daftar_sopir() : [],
            'cacah' => ['struk' => $punya('struk') ? jumlah_struk_menunggu() : 0, 'pesanan' => $punya('pesanan') ? jumlah_pesanan() : 0]],
        'GET cacah' => fn() => ['struk' => $punya('struk') ? jumlah_struk_menunggu() : 0, 'pesanan' => $punya('pesanan') ? jumlah_pesanan() : 0],
        'GET nota' => fn() => nota($id, $admin),
        'GET daftar-nota' => function () {
            $cari = '%' . addcslashes(teks($_GET, 'cari', 60), '%_\\') . '%';
            return semua("SELECT j.id,j.nomor,j.waktu,j.total,j.sisa,j.metode,j.batal,j.impor,g.nama AS pelanggan FROM penjualan j
                LEFT JOIN pelanggan g ON g.id=j.pelanggan_id WHERE j.jenis='jual' AND j.waktu BETWEEN ? AND ?
                AND (j.nomor LIKE ? ESCAPE '\\' OR COALESCE(g.nama,'') LIKE ? ESCAPE '\\') ORDER BY j.waktu DESC,j.id DESC LIMIT 300", [...rentang($_GET), $cari, $cari]);
        },
        'GET pihak' => fn() => detail_pihak($_GET),
        'GET harga-terakhir' => fn() => harga_terakhir($id),
        'GET pesan-wa' => fn() => pesan_wa($_GET, $admin),
        'POST kirim-wa' => fn() => kirim_wa($d, $uid, $admin),
        'POST jual' => function () use ($d, $uid, $admin, $punya) {
            if (!empty($d['pesanan']) && !$punya('pesanan')) throw new Galat('Akun Anda tidak punya akses ke Pesanan WA.');
            return nota(buat_penjualan($d, $uid), $admin);
        },
        'GET pesanan' => fn() => daftar_pesanan(),
        'POST tolak-pesanan' => fn() => tolak_pesanan($d, $uid),
        'POST ulang-pesanan' => fn() => ulang_pesanan((int) ($d['id'] ?? 0)),
        'POST selesai-pesanan' => fn() => selesai_pesanan((int) ($d['id'] ?? 0)),
        'POST balas-pesanan' => fn() => balas_pesanan($d, $uid),
        'GET setelan-wa' => fn() => setelan_wa(),
        'POST setelan-wa' => fn() => simpan_setelan_wa($d),
        'POST surat-jalan' => function () use ($d, $uid, $admin) {
            $nota = (int) ($d['id'] ?? 0);
            transaksi(fn() => tulis_surat_jalan($nota, $d, $uid));
            return nota($nota, $admin);
        },
        'POST pihak' => fn() => ['id' => simpan_pihak($d)],
        'POST bayar' => fn() => bayar_utang($d, $uid),
        'GET fonnte' => fn() => keadaan_fonnte(),
        'POST fonnte' => fn() => simpan_fonnte($d),
        'POST cek-fonnte' => fn() => cek_fonnte(token_fonnte()),
        'POST pengingat' => fn() => simpan_pengingat($d),
        'GET jatuh-tempo' => fn() => jatuh_tempo(),
        'GET laporan' => fn() => laporan($_GET),
        'GET ekspor' => fn() => ekspor($_GET),
        'GET cadangan' => fn() => cadangan(),
        'GET pengguna' => fn() => array_map(fn($p) => ['menu' => menu_pengguna($p)] + $p, semua('SELECT id,nama,username,peran,aktif,menu FROM pengguna ORDER BY nama')),
        'GET daftar-beli' => fn() => semua("SELECT b.id,b.nomor,b.faktur,b.waktu,b.total,b.sisa,b.batal,b.impor,g.nama AS pemasok FROM pembelian b
            JOIN pemasok g ON g.id=b.pemasok_id WHERE b.jenis='beli' AND b.waktu BETWEEN ? AND ? ORDER BY b.waktu DESC,b.id DESC LIMIT 300", rentang($_GET)),
        'GET pegawai' => fn() => daftar_pegawai($_GET),
        'GET foto-pegawai' => fn() => kirim_foto(foto_pegawai((int) ($_GET['id'] ?? 0))),
        'POST pegawai' => fn() => ['id' => simpan_pegawai($d)],
        'GET biaya' => fn() => daftar_biaya($_GET),
        'POST biaya' => fn() => ['id' => simpan_biaya($d, $uid)],
        'POST hapus-biaya' => fn() => q('DELETE FROM biaya WHERE id=?', [(int) ($d['id'] ?? 0)]) && null,
        'GET struk' => fn() => daftar_struk(),
        'POST struk' => fn() => ['id' => unggah_struk($d, $uid)],
        'GET foto-struk' => fn() => kirim_foto(foto_struk($id)),
        'POST setujui-struk' => fn() => ['biaya' => setujui_struk($d, $uid)],
        'POST tolak-struk' => fn() => tolak_struk($d, $uid),
        'POST ulang-struk' => fn() => ulang_struk((int) ($d['id'] ?? 0)),
        'GET beli' => fn() => faktur_beli($id),
        'GET mutasi' => fn() => semua('SELECT m.*,u.nama AS oleh FROM mutasi m LEFT JOIN pengguna u ON u.id=m.pengguna_id WHERE produk_id=? ORDER BY m.id DESC LIMIT 100', [$id]),
        'POST produk' => fn() => ['id' => simpan_produk($d, $uid)],
        'POST peruntukan' => fn() => ['ubah' => simpan_peruntukan($d)],
        'POST hapus-produk' => fn() => q('UPDATE produk SET aktif=0,kode=NULL WHERE id=?', [(int) ($d['id'] ?? 0)]) && null,
        'POST hapus-pihak' => fn() => hapus_pihak($d),
        'POST hapus-bayar' => fn() => hapus_bayar((int) ($d['id'] ?? 0)),
        'POST beli' => fn() => faktur_beli(buat_pembelian($d, $uid)),
        'GET daftar-opname' => fn() => daftar_opname(),
        'GET opname' => fn() => detail_opname((int) ($_GET['id'] ?? 0)),
        'POST opname' => fn() => detail_opname(simpan_opname($d, $uid)),
        'POST stok' => fn() => ubah_stok($d, $uid),
        'POST batal' => fn() => batalkan($d, $uid),
        'POST pengguna' => fn() => ['id' => simpan_pengguna($d, $uid)],
        'POST setelan' => function () use ($d) {
            if (teks($d, 'toko') === '') throw new Galat('Nama toko wajib diisi.');
            if (isset($d['pajak_hari'])) hari_pajak_sah($d['pajak_hari']);
            foreach (['toko', 'alamat', 'hp', 'kaki', 'stok_minus', 'kertas'] as $k) q('UPDATE setelan SET nilai=? WHERE kunci=?', [teks($d, $k), $k]);
            if (isset($d['pajak_hari'])) simpan_hari_pajak($d['pajak_hari']);
        },
        'POST logo' => fn() => ['logo' => simpan_logo($d['logo'] ?? null)],
        'POST stok-lama' => fn() => simpan_stok_lama($d),
        'GET saran-pajak' => fn() => daftar_saran(),
        'GET log-agen' => fn() => log_agen($_GET),
        'GET cek-agen' => fn() => keadaan_cek(),
        'POST cek-agen' => fn() => minta_cek(),
        'POST putus-saran' => fn() => putus_saran($d, $uid),
        'GET kabar-agen' => fn() => kabar_agen(),
        'POST selesai-agen' => fn() => selesai_catatan_agen((int) ($d['id'] ?? 0), $uid),
        'GET kunci-agen' => fn() => keadaan_agen(),
        'POST kunci-agen' => fn() => atur_kunci_agen($d),
        'GET pajak' => fn() => daftar_pajak($_GET),
        'GET catatan' => fn() => catatan_dashboard(),
        'POST catatan' => fn() => tandai_catatan($d, $uid),
        'GET calon-pajak' => fn() => calon_pajak((int) ($_GET['id'] ?? 0)),
        'POST pasang-pajak' => fn() => pasangkan_pajak($d),
        'POST cocokkan-pajak' => fn() => ['cocok' => transaksi(fn() => cocokkan_pajak())],
        'POST hapus-pajak' => fn() => q('DELETE FROM pajak_masukan WHERE id=?', [(int) ($d['id'] ?? 0)]) && null,
        'POST impor-pajak' => fn() => impor_coretax_unggahan($_FILES['berkas'] ?? [], !empty($d['simpan'])),
        'POST impor' => fn() => impor_unggahan($_FILES['berkas'] ?? [], !empty($d['simpan']), $uid),
    ];
    $k = ($post ? 'POST ' : 'GET ') . $r;
    $f = $alamat[$k] ?? kirim(['galat' => 'Alamat tidak ditemukan.'], 404);
    $arah = ($post ? $d : $_GET)['arah'] ?? '';
    if (!boleh($k, $menu, is_string($arah) ? $arah : '')) kirim(['galat' => 'Akun Anda tidak punya akses ke bagian ini. Minta admin membukanya.'], 403);
    kirim($f() ?? ['ok' => true]);
} catch (Galat $e) {
    kirim(['galat' => $e->getMessage()], 422);
} catch (Throwable $e) {
    error_log((string) $e);
    kirim(['galat' => 'Terjadi kesalahan di server. Data belum tersimpan, silakan coba lagi.'], 500);
}
