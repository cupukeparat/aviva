#!/usr/bin/env python3
"""Menunggu tombol "Cek dengan AI" di aplikasi Aviva, lalu menjalankan cek-pajak. Model AI hanya dipakai saat tombol ditekan."""
import os
import subprocess
import sys
import time
from pathlib import Path

RUMAH = Path.home() / '.hermes'
sys.path.insert(0, str(RUMAH / 'skills/aviva-pajak/scripts'))
import aviva  # noqa: E402

JEDA = 10
BATAS = 600


def muat_kunci():
    for baris in (RUMAH / '.env').read_text().splitlines():
        k, _, v = baris.partition('=')
        if k.strip() in ('AVIVA_URL', 'AVIVA_KUNCI'):
            os.environ[k.strip()] = v.strip().strip('\'"')


def minta(alamat, isi):
    try:
        return aviva.minta(alamat, isi)
    except SystemExit as e:  # aviva.py berhenti dengan pesan; penjaga harus terus hidup
        print(e, flush=True)
        return None


def jalankan():
    try:
        h = subprocess.run([os.environ.get('CEK_PAJAK', '/usr/local/bin/cek-pajak')], stdin=subprocess.DEVNULL, capture_output=True, text=True, timeout=BATAS)
    except subprocess.TimeoutExpired:
        return False, 'Hermes belum selesai setelah 10 menit, jadi dihentikan.'
    except OSError as e:
        return False, f'Hermes tidak bisa dijalankan: {e.strerror}.'
    if h.returncode or not h.stdout.strip():
        print(h.stderr[-2000:], flush=True)
        return False, 'Hermes berhenti dengan galat. Rinciannya ada di log server Hermes.'
    return True, h.stdout.strip()[:1500]


def utama():
    galat = 0
    while True:
        muat_kunci()
        r = minta('agen-tugas', {})
        galat = 0 if r else min(galat + 1, 30)
        if r and r.get('jalan'):
            print('Mulai pencocokan', flush=True)
            ok, pesan = jalankan()
            print('Selesai' if ok else pesan, flush=True)
            for _ in range(5):
                if minta('agen-selesai', {'ok': ok, 'pesan': pesan}):
                    break
                time.sleep(JEDA)
        time.sleep(JEDA * max(1, galat))


if __name__ == '__main__':
    utama()
