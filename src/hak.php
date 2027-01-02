<?php
declare(strict_types=1);

/* Hak akses menu. Admin selalu membuka semua menu; karyawan hanya yang dicentang admin. */

/** Log AI dan Pengaturan tidak bisa dibagikan: di situ ada catatan kerja AI, pengguna, token, dan cadangan data. */
const MENU = ['dashboard', 'kasir', 'pesanan', 'nota', 'barang', 'opname', 'pelanggan', 'pembelian', 'pajak', 'pemasok', 'pegawai', 'biaya', 'struk', 'laporan'];
const MENU_BAWAAN = ['kasir', 'nota', 'barang', 'pelanggan'];

/** Salah satu menu ini cukup untuk memakai alamatnya. Yang tidak tercantum hanya untuk admin. */
const HAK = [
    'GET awal' => null,
    'GET pesanan' => ['pesanan'],
    'POST tolak-pesanan' => ['pesanan'],
    'POST ulang-pesanan' => ['pesanan'],
    'POST selesai-pesanan' => ['pesanan'],
    'POST balas-pesanan' => ['pesanan'],
    'GET cacah' => ['pesanan', 'struk'],
    'GET nota' => ['dashboard', 'kasir', 'nota', 'pelanggan', 'pesanan'],
    'GET pesan-wa' => ['dashboard', 'kasir', 'nota', 'pelanggan'],
    'POST kirim-wa' => ['dashboard', 'kasir', 'nota', 'pelanggan'],
    'GET daftar-nota' => ['dashboard', 'nota'],
    'GET harga-terakhir' => ['kasir'],
    'POST jual' => ['kasir'],
    'POST surat-jalan' => ['kasir', 'nota'],
    'GET pihak' => ['piutang' => ['pelanggan'], 'hutang' => ['pemasok']],
    'POST pihak' => ['piutang' => ['pelanggan', 'kasir'], 'hutang' => ['pemasok']],
    'POST bayar' => ['piutang' => ['pelanggan', 'nota'], 'hutang' => ['pemasok']],
    'GET daftar-beli' => ['pembelian'],
    'GET beli' => ['pembelian', 'pemasok'],
    'POST beli' => ['pembelian'],
    'GET daftar-opname' => ['opname'],
    'GET opname' => ['opname'],
    'POST opname' => ['opname'],
    'GET pegawai' => ['pegawai'],
    'POST pegawai' => ['pegawai'],
    'GET foto-pegawai' => ['pegawai'],
    'GET biaya' => ['biaya'],
    'POST biaya' => ['biaya'],
    'GET struk' => ['struk'],
    'POST struk' => ['struk'],
    'GET foto-struk' => ['struk', 'biaya'],
    'POST setujui-struk' => ['struk'],
    'POST tolak-struk' => ['struk'],
    'POST ulang-struk' => ['struk'],
    'GET laporan' => ['dashboard', 'laporan'],
    'GET ekspor' => ['laporan'],
    'GET catatan' => ['dashboard'],
    'POST catatan' => ['dashboard', 'pajak'],
    'GET pajak' => ['pajak'],
    'GET calon-pajak' => ['pajak'],
    'POST pasang-pajak' => ['pajak'],
    'POST cocokkan-pajak' => ['pajak'],
    'POST impor-pajak' => ['pajak'],
    'GET saran-pajak' => ['pajak'],
    'POST putus-saran' => ['pajak'],
    'GET cek-agen' => ['pajak'],
    'POST cek-agen' => ['pajak'],
    'GET kabar-agen' => ['dashboard'],
    'POST selesai-agen' => ['dashboard'],
];

/** @return string[] menu yang boleh dibuka; menu kosong (NULL) berarti belum diatur, jadi memakai bawaan */
function menu_pengguna(array $p): array
{
    if ($p['peran'] === 'admin') return [...MENU, 'log', 'pengaturan'];
    return $p['menu'] === null ? MENU_BAWAAN : array_values(array_intersect(MENU, explode(',', $p['menu'])));
}

/** @param string $arah piutang atau hutang, hanya untuk alamat yang dipakai pelanggan dan pemasok */
function boleh(string $alamat, array $menu, string $arah = ''): bool
{
    if (in_array('pengaturan', $menu, true)) return true;
    if (!array_key_exists($alamat, HAK)) return false;
    $h = HAK[$alamat];
    if ($h === null) return true;
    if (isset($h['piutang'])) $h = $h[$arah] ?? [];
    return (bool) array_intersect($h, $menu);
}

/** Dari centang di formulir menjadi isi kolom menu. */
function susun_menu(mixed $m): string
{
    $m = array_intersect(MENU, array_filter((array) $m, 'is_string'));
    if (!$m) throw new Galat('Pilih paling sedikit satu menu.');
    return implode(',', $m);
}
