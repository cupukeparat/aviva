#!/usr/bin/env python3
"""Penghubung Hermes ke aplikasi Aviva. Hanya membaca faktur pajak dan pembelian, lalu mengirim saran dan catatan."""
import argparse
import json
import os
import sys
import urllib.error
import urllib.request
from itertools import combinations

TOLERANSI = 1000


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


def ringkas(r):
    """Padatkan agar muat dibaca sekaligus, dan sertakan gabungan yang sudah dihitung."""
    tanpa = {}
    for f in r['faktur']:
        luar = [c for c in f['calon'] if not c['dalam_batas']]
        f['gabungan_pas'] = hitung(f)
        f['di_luar_batas'] = {'nota': len(luar), 'jumlah': sum(c['total'] for c in luar)}
        f['calon'] = [{k: v for k, v in c.items() if k != 'dalam_batas'} for c in f['calon'] if c['dalam_batas']]
        if not f['gabungan_pas']:
            t = tanpa.setdefault((f['penjual'], f['tanggal'][:7]), {'penjual': f['penjual'], 'bulan': f['tanggal'][:7], 'jumlah_faktur': 0, 'faktur': []})
            t['jumlah_faktur'] += 1
            t['faktur'].append(f"{f['tanggal']} {f['referensi'] or f['nomor']} Rp {f['nilai'][0]:,}".replace(',', '.'))
    r['tanpa_gabungan_pas'] = list(tanpa.values())
    return r


def utama():
    p = argparse.ArgumentParser(description=__doc__)
    s = p.add_subparsers(dest='kerja', required=True)
    s.add_parser('ambil')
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
