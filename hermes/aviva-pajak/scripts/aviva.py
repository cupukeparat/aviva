#!/usr/bin/env python3
"""Penghubung Hermes ke aplikasi Aviva. Hanya membaca faktur pajak dan pembelian, lalu mengirim saran dan catatan."""
import argparse
import json
import os
import re
import sys
import urllib.error
import urllib.request
from itertools import combinations

TOLERANSI = 1000
TAMPIL = 40


class TanpaPindah(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a):  # kunci tidak boleh ikut terbawa ke alamat lain
        return None


def minta(alamat, isi=None):
    url, kunci = os.environ.get('AVIVA_URL', '').rstrip('/'), os.environ.get('AVIVA_KUNCI', '').strip()
    if not url or not kunci:
        sys.exit('AVIVA_URL dan AVIVA_KUNCI belum diisi di ~/.hermes/.env')
    if not url.startswith(('https://', 'http://127.0.0.1')):
        sys.exit('AVIVA_URL harus memakai https')
    data = None if isi is None else json.dumps(isi).encode()
    r = urllib.request.Request(f'{url}/api.php?r={alamat}', data, {'Authorization': f'Bearer {kunci}', 'Content-Type': 'application/json', 'User-Agent': 'aviva-pajak/1'})
    try:
        with urllib.request.build_opener(TanpaPindah).open(r, timeout=30) as j:
            return json.load(j)
    except urllib.error.HTTPError as e:
        try:
            pesan = json.load(e).get('galat')
        except ValueError:
            pesan = None
        sys.exit(f'Gagal ({e.code}): {pesan or "jawaban server tidak dikenal"}')
    except (urllib.error.URLError, TimeoutError, ValueError) as e:
        sys.exit(f'Gagal menghubungi server: {getattr(e, "reason", e)}')


def hitung(faktur):
    """Gabungan 1 sampai 5 pembelian dari satu pemasok yang jumlahnya sama dengan salah satu nilai faktur."""
    hasil, per = [], {}
    for c in faktur['calon']:
        if c['dalam_batas']:
            per.setdefault(c['pemasok'], []).append(c)
    for calon in per.values():
        calon = calon[:25]
        for k in range(1, min(5, len(calon)) + 1):
            for g in combinations(calon, k):
                jumlah = sum(c['total'] for c in g)
                selisih = min((jumlah - v for v in faktur['nilai']), key=abs)
                if abs(selisih) <= TOLERANSI:
                    hasil.append({'pembelian': [c['id'] for c in g], 'nomor': [c['nomor'] for c in g], 'pemasok': g[0]['pemasok'], 'jumlah': jumlah, 'selisih': selisih})
                    if len(hasil) >= 20:
                        return hasil
    return hasil


def rupiah(x):
    return f'Rp {x:,}'.replace(',', '.')


def siapkan(r):
    """Hitung gabungan nota yang pas untuk tiap faktur."""
    for f in r['faktur']:
        f['gabungan_pas'] = hitung(f)
    return r


def dekat(f):
    """Nota dalam batas hari yang nomor fakturnya disebut di referensi, atau totalnya beda paling banyak 0,5%."""
    hasil = []
    for c in f['calon']:
        if not c['dalam_batas']:
            continue
        nomor = re.sub(r'\W', '', c['faktur_pemasok'] or '').lower()
        sama = len(nomor) >= 4 and nomor in re.sub(r'\W', '', f['referensi'] or '').lower()
        selisih = min((c['total'] - v for v in f['nilai']), key=abs)
        if sama or abs(selisih) <= max(f['nilai']) * 0.005:
            hasil.append({k: c[k] for k in ('id', 'nomor', 'faktur_pemasok', 'tanggal', 'total', 'pemasok')} | {'selisih': selisih, 'nomor_faktur_sama': sama})
    return sorted(hasil, key=lambda x: (not x['nomor_faktur_sama'], abs(x['selisih'])))[:5]


def ringkas(r):
    """Hanya faktur yang punya petunjuk, supaya keluaran tetap pendek walaupun fakturnya ratusan."""
    ada, menunggu = [], 0
    for f in siapkan(r)['faktur']:
        d, g = dekat(f), f['gabungan_pas']
        m = f['saran_menunggu']
        if m and (m['yakin'] != 'rendah' or not g):
            menunggu += 1  # sudah ada saran dan tidak ada dasar yang lebih kuat
            continue
        if g or d:
            x = {k: f[k] for k in ('id', 'nomor', 'tanggal', 'penjual', 'referensi', 'nilai', 'mungkin_dobel', 'saran_menunggu', 'saran_ditolak')}
            ada.append(x | {'jumlah_gabungan': f'{len(g)} atau lebih' if len(g) >= 20 else len(g), 'gabungan_pas': g[:5], 'nota_dekat': d})
    # Petunjuk terkuat dulu: satu gabungan pas, nomor faktur sama, beberapa gabungan, lalu nilai yang hampir sama.
    def urut(x):
        d = x['nota_dekat']
        return (x['jumlah_gabungan'] != 1, not (d and d[0]['nomor_faktur_sama']), not x['gabungan_pas'], abs(d[0]['selisih']) if d else 0)
    ada.sort(key=urut)
    return {'batas_hari': r['batas_hari'], 'faktur_diperiksa': len(r['faktur']), 'saran_masih_menunggu': menunggu, 'tanpa_petunjuk': len(r['faktur']) - len(ada) - menunggu,
            'berpetunjuk': len(ada), 'belum_ditampilkan': max(0, len(ada) - TAMPIL), 'faktur': ada[:TAMPIL], 'catatan_aktif': r['catatan_aktif']}


def daftar_baris(faktur, nama):
    """Satu baris per faktur; yang tidak muat diringkas per bulan."""
    baris = [f"{f['tanggal']}, {(f['penjual'] + ', ') if nama else ''}{f['referensi'] or f['nomor']}, {rupiah(f['nilai'][0])}" for f in faktur]
    if len('\n'.join(baris)) <= 1500:
        return baris
    bulan = {}
    for f in faktur:
        b = bulan.setdefault(f['tanggal'][:7], [0, 0])
        b[0] += 1
        b[1] += f['nilai'][0]
    return [f'{k}: {a} faktur, {rupiah(t)}' for k, (a, t) in sorted(bulan.items(), reverse=True)][:40]


def catatan_kurang(r):
    """Catatan faktur tanpa nota yang pas, satu per pemasok. Dihitung di sini supaya lengkap dan angkanya benar."""
    per, lain = {}, []
    for f in siapkan(r)['faktur']:
        if f['gabungan_pas'] or f['saran_menunggu']:
            continue
        (per.setdefault(f['penjual'], []) if f['pemasok_dikenali'] else lain).append(f)
    kirim = []
    for penjual, x in per.items():
        slug = re.sub(r'[^a-z0-9]+', '-', penjual.lower()).strip('-')[:50]
        jumlah = sum(f['nilai'][0] for f in x)
        kirim.append((f"kurang-{slug}-{max(f['tanggal'] for f in x)[:7]}", f'{len(x)} faktur pajak {penjual} belum punya nota yang pas'[:120],
                      [f'Jumlahnya {rupiah(jumlah)}. Periksa apakah nota pembeliannya sudah dicatat lengkap.'] + daftar_baris(x, False)))
    if lain:
        kirim.append((f"kurang-penjual-lain-{max(f['tanggal'] for f in lain)[:7]}", f"{len(lain)} faktur pajak dari {len({f['penjual'] for f in lain})} penjual yang belum dikenali",
                      ['Penjual ini belum pernah dipasangkan dengan pemasok di aplikasi. Jika ada nota pembeliannya, cocokkan satu faktur lewat tombol Cocokkan.'] + daftar_baris(lain, True)))
    aktif, baru, hasil = {c['kunci']: c for c in r['catatan_aktif']}, set(), {'dikirim': [], 'tetap': 0, 'sudah_selesai': 0, 'ditutup': 0}
    for kunci, judul, isi in kirim:
        baru.add(kunci)
        isi = '\n'.join(isi)
        if kunci in aktif and (aktif[kunci]['judul'], aktif[kunci]['isi']) == (judul, isi):
            hasil['tetap'] += 1
            continue
        try:
            minta('agen-catatan', {'kunci': kunci, 'judul': judul, 'isi': isi})
            hasil['dikirim'].append(judul)
        except SystemExit as e:
            if 'ditandai selesai' not in str(e):
                raise
            hasil['sudah_selesai'] += 1
    for kunci in aktif:
        if kunci.startswith('kurang-') and kunci not in baru:
            minta('agen-catatan', {'kunci': kunci, 'tutup': True})
            hasil['ditutup'] += 1
    return hasil


def utama():
    p = argparse.ArgumentParser(description=__doc__)
    s = p.add_subparsers(dest='kerja', required=True)
    s.add_parser('ambil')
    s.add_parser('catatan-kurang')
    a = s.add_parser('saran')
    a.add_argument('faktur', type=int)
    a.add_argument('--pembelian', required=True, help='nomor id, dipisah koma')
    a.add_argument('--yakin', required=True, choices=['tinggi', 'sedang', 'rendah'])
    a.add_argument('--alasan', required=True)
    c = s.add_parser('catatan')
    for n in ('kunci', 'judul', 'isi'):
        c.add_argument(f'--{n}', required=True)
    o = p.parse_args()
    if o.kerja == 'ambil':
        r = ringkas(minta('agen-pajak'))
    elif o.kerja == 'catatan-kurang':
        r = catatan_kurang(minta('agen-pajak'))
    elif o.kerja == 'saran':
        try:
            beli = [int(x) for x in o.pembelian.split(',')]
        except ValueError:
            sys.exit('--pembelian berisi id angka dipisah koma.')
        r = minta('agen-saran', {'pajak_id': o.faktur, 'pembelian': beli, 'yakin': o.yakin, 'alasan': o.alasan})
    else:
        r = minta('agen-catatan', {'kunci': o.kunci, 'judul': o.judul, 'isi': o.isi})
    print(json.dumps(r, ensure_ascii=False, separators=(',', ':')))


if __name__ == '__main__':
    utama()
