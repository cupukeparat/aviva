'use strict';
/* Dimuat di <head> supaya warna terang atau gelap sudah benar sebelum halaman tampil. */
const Tema = (() => {
  const URUT = ['auto', 'terang', 'gelap'], NAMA = { auto: 'Otomatis', terang: 'Terang', gelap: 'Gelap' }, sistem = matchMedia('(prefers-color-scheme: dark)');
  let kini = 'auto';
  try { kini = URUT.find(x => x === localStorage.getItem('tema')) || 'auto'; } catch { /* penyimpanan diblokir: pakai otomatis */ }
  const pasang = () => { document.documentElement.dataset.theme = kini === 'gelap' || (kini === 'auto' && sistem.matches) ? 'gelap' : 'terang'; };
  sistem.addEventListener('change', pasang); pasang();
  return { nama: () => NAMA[kini], ganti() { kini = URUT[(URUT.indexOf(kini) + 1) % 3]; try { localStorage.setItem('tema', kini); } catch { /* tetap berlaku sampai halaman ditutup */ } pasang(); } };
})();
