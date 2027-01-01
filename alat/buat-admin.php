<?php
// Buat admin pertama, atau ganti kata sandi pengguna yang sudah ada:
//   php alat/buat-admin.php [nama-pengguna]
// Kata sandi acak ditampilkan sekali. Tanpa --ganti, tidak berbuat apa-apa jika sudah ada pengguna.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/../src/db.php';
$arg = array_values(array_filter(array_slice($argv, 1), fn($a) => $a !== '--ganti'));
$ganti = in_array('--ganti', $argv, true);
$nama = $arg[0] ?? 'admin';
if (!$ganti && nilai('SELECT 1 FROM pengguna LIMIT 1')) {
    echo "Sudah ada pengguna. Akun tidak diubah.\n";
    exit;
}
$sandi = substr(strtr(base64_encode(random_bytes(18)), '+/0OIl1', 'abcdefg'), 0, 14);
$hash = password_hash($sandi, PASSWORD_DEFAULT);
if ($id = nilai('SELECT id FROM pengguna WHERE username=?', [$nama])) q("UPDATE pengguna SET sandi=?,peran='admin',aktif=1 WHERE id=?", [$hash, $id]);
else q("INSERT INTO pengguna(nama,username,sandi,peran) VALUES('Admin',?,?,'admin')", [$nama, $hash]);
echo "Nama pengguna : $nama\nKata sandi    : $sandi\n";
