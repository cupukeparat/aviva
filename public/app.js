'use strict';
/* ---------- alat bantu ---------- */
const $ = (s, a = document) => a.querySelector(s), $$ = (s, a = document) => [...a.querySelectorAll(s)];
class Aman { constructor(s) { this.s = s; } toString() { return this.s; } }
const lolos = v => v instanceof Aman ? v.s : Array.isArray(v) ? v.map(lolos).join('') : v == null || v === false ? '' :
  String(v).replace(/[&<>"']/g, c => `&#${c.charCodeAt(0)};`);
/** Semua nilai yang disisipkan otomatis di-escape. */
const h = (s, ...v) => new Aman(s.reduce((a, b, i) => a + lolos(v[i - 1]) + b));
const isi = (el, x) => { el.innerHTML = lolos(x); return el; };
const fmt = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 3 });
const n = v => fmt.format(v || 0), rp = v => (v < 0 ? '-' : '') + 'Rp ' + n(Math.abs(Math.round(v || 0)));
const uang = s => parseInt(String(s).replace(/\D/g, ''), 10) || 0;
/** "2,5" atau "2.5" = dua setengah; "1.000" = seribu. */
const qty = s => { s = String(s).trim(); if (/^\d{1,3}(\.\d{3})+(,\d+)?$/.test(s)) s = s.replace(/\./g, ''); return parseFloat(s.replace(',', '.')) || 0; };
const tgl = s => s ? new Date(s.replace(' ', 'T')).toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }) : '';
const jam = s => s.endsWith('00:00:00') ? '' : s.slice(11, 16);
const iso = d => d.toLocaleDateString('sv');
const acak = () => [...crypto.getRandomValues(new Uint8Array(16))].map(b => b.toString(16).padStart(2, '0')).join('');
const METODE = { tunai: 'Tunai', transfer: 'Transfer', qris: 'QRIS' };

const SAMBUNG = ['Tersambung ke server', 'Tidak tersambung'];
const tandai = putus => { S.putus = putus; document.body.classList.toggle('putus', putus); const e = $('.sambung'); if (e) e.textContent = SAMBUNG[+putus]; };
async function api(r, data, q = {}) {
  const opsi = data === undefined ? {} : { method: 'POST', headers: { 'X-Aviva': '1' }, body: data instanceof FormData ? data : JSON.stringify(data) };
  let res, j;
  try { res = await fetch('api.php?' + new URLSearchParams({ r, ...q }), opsi); tandai(false); } catch { tandai(true); throw new Error('Tidak tersambung ke server. Periksa jaringan lalu coba lagi.'); }
  try { j = await res.json(); } catch { throw new Error('Server memberi jawaban yang tidak terbaca.'); }
  if (res.status === 401) { pakaiLogo(j.logo); if (S.saya) { S.saya = null; } gerbang(j.baru); throw new Error(j.galat); }
  if (!res.ok) throw new Error(j.galat);
  return j;
}
let tKabar;
const kabar = s => { const k = $('#kabar'); k.textContent = s; clearTimeout(tKabar); tKabar = setTimeout(() => k.textContent = '', 3500); };
/** Jalankan aksi dengan tombol terkunci dan kesalahan tampil di tempatnya. */
async function aksi(btn, f, tempat) {
  if (btn?.disabled) return;
  if (btn) btn.disabled = true;
  if (tempat) tempat.textContent = '';
  try { await f(); } catch (e) { if (tempat?.isConnected) { tempat.textContent = e.message; tempat.scrollIntoView({ block: 'nearest' }); } else kabar(e.message); }
  finally { if (btn) btn.disabled = false; }
}
function dialog(judul, badan, lebar) {
  const d = $('#dialog');
  d.className = lebar ? 'lebar' : '';
  isi(d, h`<header><h2>${judul}</h2><button type="button" class="silang" data-tutup aria-label="Tutup" title="Tutup"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button></header><div class="salah" role="alert"></div>${badan}`);
  if (!d.open) {
    d.showModal();
    $('header ~ * :is(input:not([type=hidden],[type=file]),select,textarea,button:not(.bahaya,.tautan)):not(:disabled)', d)?.focus({ preventScroll: true }); // bukan tombol silang atau tombol batal
  }
  d.scrollTop = 0;
  $$('[data-tutup]', d).forEach(b => b.onclick = () => d.close());
  return d;
}
function formDialog(judul, badan, kirim, tombol = 'Simpan', lebar) {
  const d = dialog(judul, h`<form>${badan}<div class="aksi"><button type="button" class="t" data-tutup>Kembali</button><button class="t utama">${tombol}</button></div></form>`, lebar);
  const f = $('form', d);
  f.onsubmit = e => { e.preventDefault(); aksi($('.utama', f), async () => { await kirim(Object.fromEntries(new FormData(f)), f); }, $('.salah', d)); };
  formatUang(d);
  return d;
}
function formatUang(a) {
  $$('[data-uang]', a).forEach(i => {
    const x = () => { const v = i.value.replace(/\D/g, ''); i.value = v ? n(+v) : ''; };
    x(); i.addEventListener('input', x); i.inputMode = 'numeric'; i.autocomplete = 'off';
  });
}
const pilihMetode = (nama = 'metode') => h`<label>Cara bayar<select name="${nama}">${Object.entries(METODE).map(([k, v]) => h`<option value="${k}">${v}</option>`)}</select></label>`;
const kosong = s => h`<div class="kosong">${s}</div>`;

/* ---------- keadaan ---------- */
const S = { saya: null, produk: [], pelanggan: [], pemasok: [], sopir: [], cacah: {}, setelan: {}, putus: false };
const notaBaru = () => ({ item: [], pelanggan: null, harga: {}, diskon: 0, uang: '', metode: 'tunai', catatan: '', sj: null, pesanan: null, klien: acak() });
let K = notaBaru();
const admin = () => S.saya?.peran === 'admin', bisa = k => !!S.saya?.menu?.includes(k);
const tulisCacah = c => { S.cacah = c; $$('[data-cacah]').forEach(e => e.textContent = c[e.dataset.cacah] || ''); };
/** Pesanan baru bisa masuk kapan saja, jadi angkanya dicek terus selama aplikasi terbuka. */
setInterval(async () => {
  if (!S.saya || document.hidden || !(bisa('pesanan') || bisa('struk'))) return;
  const lama = S.cacah.pesanan || 0;
  try { const c = await api('cacah'); if (!S.saya) return; tulisCacah(c); if (c.pesanan > lama) kabar('Ada pesanan WA baru.'); } catch { }
}, 30000);
async function segarkan() { Object.assign(S, await api('awal')); tulisCacah(S.cacah); pakaiLogo(S.setelan.logo); document.title = 'Kasir ' + S.setelan.toko; }

/* ---------- ikon & tema ---------- */
const IKON = {
  dashboard: '<rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/>',
  pesanan: '<path d="M4 4h16v12H10l-4 4v-4H4z"/><path d="M8 8.500h8M8 12h5"/>',
  kasir: '<rect x="3" y="10" width="18" height="11" rx="2"/><path d="M7 10V5h10v5M7 15h2M11 15h2M15 15h2"/>',
  nota: '<path d="M5 2h14v20l-3-2-2 2-2-2-2 2-2-2-3 2z"/><path d="M9 7h6M9 11h6M9 15h3"/>',
  barang: '<path d="M21 8l-9-5-9 5 9 5 9-5z"/><path d="M3 8v8l9 5 9-5V8"/><path d="M12 13v8"/>',
  pelanggan: '<rect x="4" y="3" width="16" height="18" rx="2"/><circle cx="12" cy="10" r="3"/><path d="M7.5 17.5c.8-2 2.5-3 4.5-3s3.7 1 4.5 3"/>',
  pembelian: '<path d="M2 6h12v10H2zM14 9h4l4 4v3h-8z"/><circle cx="6.5" cy="18" r="2"/><circle cx="17.5" cy="18" r="2"/>',
  pemasok: '<path d="M3 9l1.5-5h15L21 9"/><path d="M3 9h18v2a3 3 0 0 1-6 0 3 3 0 0 1-6 0 3 3 0 0 1-6 0z"/><path d="M5 13v8h14v-8"/>',
  log: '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M7 9l3 3-3 3M12.500 15H17"/>',
  struk: '<path d="M4 8V4h4M20 8V4h-4M4 16v4h4M20 16v4h-4"/><path d="M8 7h8v10l-2-1.300-2 1.300-2-1.300L8 17z"/><path d="M10.500 10h3M10.500 12.500h3"/>',
  biaya: '<rect x="2" y="6" width="20" height="14" rx="2"/><path d="M16 13h2M2 10h20M6 6V4h12v2"/>',
  laporan: '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
  pengaturan: '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
  opname: '<rect x="5" y="4" width="14" height="17" rx="2"/><path d="M9 4V2.5h6V4M8.5 10l1.5 1.5 2.5-3M8.5 16l1.5 1.5 2.5-3M15 10.5h1M15 16.5h1"/>',
  pajak: '<path d="M6 2h9l5 5v15H6z"/><path d="M14 2v6h6M10 18l6-6"/><circle cx="10.5" cy="12.5" r="1"/><circle cx="15.5" cy="17.5" r="1"/>',
  pegawai: '<circle cx="9" cy="8" r="3.5"/><path d="M2.500 20c.5-3.800 3-6 6.500-6s6 2.200 6.500 6M15.500 4.800a3.500 3.500 0 0 1 0 6.400M18 14.500c2 .9 3.200 2.800 3.500 5.500"/>',
  tema: '<circle cx="12" cy="12" r="9"/><path d="M12 3v18a9 9 0 0 0 0-18z" fill="currentColor"/>',
  karung: '<path d="M6 9h12l2 12H4zM8 9L7 3h10l-1 6"/><path d="M12 18v-5M12 15.5c-1.800 0-2.600-.9-2.600-2.300M12 15.5c1.800 0 2.600-.9 2.600-2.300"/>',
};
const ikon = k => new Aman(`<svg class="i" viewBox="0 0 24 24" aria-hidden="true">${IKON[k]}</svg>`);
let tandaLogo = ''; // kosong: pakai logo bawaan
const logo = () => tandaLogo ? h`<span class="logo unggah"><img src="api.php?r=logo&t=${tandaLogo}" alt=""></span>` : h`<span class="logo">${ikon('karung')}</span>`;
const IKON_TAB = $('link[rel=icon]').href;
function pakaiLogo(t) { tandaLogo = t || ''; $('link[rel=icon]').href = tandaLogo ? 'api.php?r=logo&t=' + tandaLogo : IKON_TAB; }
const tombolTema = () => h`<button type="button" class="t sm temabtn" data-tema aria-label="Ganti tampilan, sekarang ${Tema.nama()}">${ikon('tema')}<span>Tampilan: ${Tema.nama()}</span></button>`;
const pasangTema = a => $('[data-tema]', a).onclick = e => { Tema.ganti(); const b = e.currentTarget; $('span', b).textContent = 'Tampilan: ' + Tema.nama(); b.setAttribute('aria-label', 'Ganti tampilan, sekarang ' + Tema.nama()); };

/* ---------- masuk ---------- */
function gerbang(baru) {
  if ($('#dialog').open) $('#dialog').close();
  const a = $('#app'); a.className = '';
  isi(a, h`<div class="gerbang">${logo()}<h1>Aviva Putra Ndeso</h1><p class="redup">${baru ? 'Buat akun admin pertama untuk pemilik toko.' : 'Toko pakan ternak · masuk untuk mulai bertugas'}</p>${tombolTema()}
    <form class="kotak"><div class="salah" role="alert"></div>
    ${baru && h`<label>Nama<input name="nama" required autocomplete="name"></label>`}
    <label>Nama pengguna<input name="username" required autocapitalize="none" autocomplete="username"></label>
    <label>Kata sandi<input name="sandi" type="password" required ${baru ? h`minlength="8"` : ''} autocomplete="${baru ? 'new-password' : 'current-password'}"></label>
    <button class="t utama" style="width:100%">${baru ? 'Buat akun dan masuk' : 'Masuk'}</button></form></div>`);
  pasangTema(a);
  const f = $('form', a);
  f.onsubmit = e => { e.preventDefault(); aksi($('button', f), async () => { await api(baru ? 'pasang' : 'masuk', Object.fromEntries(new FormData(f))); await mulai(); }, $('.salah', f)); };
}

/* ---------- kerangka ---------- */
const HAL = {
  dashboard: ['Dashboard', halDashboard],
  kasir: ['Kasir', halKasir], pesanan: ['Pesanan WA', halPesanan], nota: ['Nota penjualan', halNota], barang: ['Barang & stok', halBarang], opname: ['Stock opname', halOpname], pelanggan: ['Pelanggan', () => halPihak('piutang')],
  pembelian: ['Pembelian', halBeli], pajak: ['Pajak masukan', halPajak], pemasok: ['Pemasok', () => halPihak('hutang')], pegawai: ['Pegawai', halPegawai], biaya: ['Biaya', halBiaya], struk: ['Scan struk', halStruk], laporan: ['Laporan', halLaporan], log: ['Log AI', halLog], pengaturan: ['Pengaturan', halAtur],
};
async function mulai() { await segarkan(); buka(); }
function buka() {
  if (!S.saya) return;
  let k = location.hash.slice(2);
  if (!HAL[k] || !bisa(k)) k = Object.keys(HAL).find(bisa);
  const a = $('#app'); a.className = 'masuk';
  const nama = S.saya.nama;
  isi(a, h`<div class="menu"><div class="merek"><span class="tempatlogo">${logo()}</span><div><b>${S.setelan.toko}</b><small>Toko pakan ternak</small></div></div><nav aria-label="Menu">${Object.entries(HAL).filter(x => bisa(x[0])).map(([id, [nm]]) =>
    h`<a href="#/${id}" ${id === 'struk' && bisa('biaya') && h`class="anak"`} ${id === k ? h`aria-current="page"` : ''}>${ikon(id)}<span>${nm}</span>${['struk', 'pesanan'].includes(id) && h`<b class="cacah" data-cacah="${id}" title="Menunggu persetujuan">${S.cacah[id] || ''}</b>`}</a>`)}</nav><div class="bawah">${tombolTema()}<div class="sambung">${SAMBUNG[+S.putus]}</div><div class="siapa"><span class="inisial" aria-hidden="true">${nama.split(/\s+/).slice(0, 2).map(x => x[0]).join('').toUpperCase()}</span><span><b>${nama}</b><small>${admin() ? 'Admin' : 'Karyawan'}</small></span><button class="t sm" id="keluar">Keluar</button></div></div></div><main></main>`);
  pasangTema(a);
  const kini = $('[aria-current]', a); kini.parentNode.scrollLeft = kini.offsetLeft - 40;
  $('#keluar', a).onclick = () => aksi(null, async () => { await api('keluar', {}); S.saya = null; K = notaBaru(); gerbang(false); });
  const m = $('main', a);
  Promise.resolve().then(() => HAL[k][1](m)).catch(e => { if (S.saya) isi(m, h`<div class="salah">${e.message}</div>`); });
}
addEventListener('hashchange', buka);
// Halaman daftar menerima <main> lewat sini supaya jawaban yang telat tidak menimpa halaman lain.
const utama = () => $('main');

/* ---------- kasir ---------- */
let cariKasir = '', katKasir = '';
function halKasir() {
  const m = utama(), kat = [...new Set(S.produk.map(p => p.kategori).filter(Boolean))].sort();
  isi(m, h`<div class="kasir"><section aria-label="Pilih barang"><input type="search" id="cari" placeholder="Cari nama atau kode barang" aria-label="Cari barang" value="${cariKasir}">
    <div class="pilih" style="margin:12px 0">${['', ...kat].map(x => h`<button data-kat="${x}" aria-pressed="${x === katKasir}">${x || 'Semua'}</button>`)}</div>
    <div class="rak" id="daftar"></div></section><section class="nota" id="nota" aria-label="Nota"></section></div>
    <button class="t utama lompat" id="lompat"></button>`);
  $('#cari').oninput = e => { cariKasir = e.target.value; daftarKasir(); };
  $('#cari').onkeydown = e => {
    if (e.key !== 'Enter') return;
    const p = saring(); // pemindai barcode mengetik kode lalu Enter
    const pas = p.find(x => x.kode?.toLowerCase() === cariKasir.trim().toLowerCase()) || (p.length === 1 && p[0]);
    if (pas) { tambah(pas, pas.satuan_jual[0]); cariKasir = e.target.value = ''; daftarKasir(); }
  };
  $$('[data-kat]', m).forEach(b => b.onclick = () => { katKasir = b.dataset.kat; $$('[data-kat]', m).forEach(x => x.setAttribute('aria-pressed', x === b)); daftarKasir(); });
  $('#daftar').onclick = e => { const b = e.target.closest('[data-s]'); if (b) { const p = S.produk.find(x => x.id == b.dataset.p); tambah(p, p.satuan_jual.find(x => x.id == b.dataset.s)); } };
  $('#lompat').onclick = () => $('#nota').scrollIntoView();
  daftarKasir(); gambarNota();
}
const saring = () => { const c = cariKasir.toLowerCase().split(/\s+/); return S.produk.filter(p => (!katKasir || p.kategori === katKasir) && c.every(x => (p.nama + ' ' + (p.kode || '')).toLowerCase().includes(x))).sort((a, b) => (b.stok > 0 || b.jasa) - (a.stok > 0 || a.jasa)); };
const hargaUntuk = (p, s) => K.harga[p.id + '|' + s.nama] || s.harga;
function daftarKasir() {
  const p = saring();
  isi($('#daftar'), p.length ? p.map(p => h`<div class="barang ${p.stok > 0 || p.jasa ? '' : 'habis'}"><div class="nama">${p.nama}</div><div class="stok">${p.jasa ? 'Jasa' : p.stok > 0 ? h`Stok ${stokTeks(p)}` : 'Stok habis'}</div>
    <div class="satuan">${p.satuan_jual.map(s => h`<button data-p="${p.id}" data-s="${s.id}" aria-label="Tambah ${p.nama} per ${s.nama}"><small>${s.nama}</small>${hargaUntuk(p, s) ? h`<span class="angka">${n(hargaUntuk(p, s))}</span>` : h`<span class="belum">isi harga</span>`}</button>`)}</div></div>`)
    : kosong(S.produk.length ? 'Tidak ada barang yang cocok.' : admin() ? 'Belum ada barang. Impor dari Accurate di Pengaturan, atau tambah di Barang & stok.' : 'Belum ada barang. Minta admin menambahkannya.'));
}
function stokTeks(p) {
  const b = p.satuan_jual[0];
  return b && b.isi > 1 ? `${n(Math.floor(p.stok / b.isi * 100) / 100)} ${b.nama} (${n(p.stok)} ${p.satuan})` : `${n(p.stok)} ${p.satuan}`;
}
function tambah(p, s) {
  const ada = K.item.find(i => i.s.id === s.id);
  if (ada) ada.qty = Math.round((ada.qty + 1) * 1000) / 1000;
  else K.item.push({ p, s, qty: 1, harga: hargaUntuk(p, s), ubah: false });
  gambarNota();
  const i = K.item.findIndex(x => x.s.id === s.id);
  if (!K.item[i].harga) $(`[data-i="${i}"] [data-h]`)?.focus();
}
const hitung = () => { const sub = K.item.reduce((a, i) => a + Math.round(i.qty * i.harga), 0), total = Math.max(0, sub - K.diskon); return { sub, total, bayar: K.uang === '' ? total : uang(K.uang) }; };
function gambarNota() {
  const el = $('#nota');
  isi(el, h`${K.pesanan && h`<div class="catatan ai kecil"><b>Dari pesanan WA ${K.pesanan.nama}</b><div class="lograpi">${K.pesanan.teks}</div>${K.pesanan.kurang && h`<div class="merah">Belum dikenali: ${K.pesanan.kurang}. Tambahkan sendiri kalau ada barangnya.</div>`}</div>`}<div class="jumlah"><h1>Nota</h1>${K.item.length > 0 && h`<button class="tautan" id="kosongkan">Kosongkan</button>`}</div>
    <label>Pelanggan<input id="plg" list="dplg" placeholder="Umum, atau ketik nama" autocomplete="off" value="${K.pelanggan?.nama}"></label>
    <datalist id="dplg">${S.pelanggan.map(g => h`<option value="${g.nama}">${g.alamat}</option>`)}</datalist>
    <div id="ketplg" class="kecil"></div>
    ${K.item.length ? K.item.map((i, x) => h`<div class="baris" data-i="${x}"><div class="atas"><span>${i.p.nama}</span><button class="silang" aria-label="Hapus ${i.p.nama}">×</button></div>
      <div class="isi"><input data-q inputmode="decimal" aria-label="Jumlah" value="${String(i.qty).replace('.', ',')}"><span class="kecil">${i.s.nama} ×</span><input data-h data-uang aria-label="Harga per ${i.s.nama}" placeholder="Harga" value="${i.harga || ''}"><span class="angka tebal" data-j></span></div><div class="kecil merah" data-w></div></div>`)
      : kosong('Pilih barang untuk mulai membuat nota.')}
    ${K.item.length > 0 && h`<div style="margin-top:.7rem"><div class="jumlah"><span>Subtotal</span><span class="angka" id="sub"></span></div>
    <div class="jumlah"><label for="diskon" style="margin:0">Potongan</label><input id="diskon" data-uang placeholder="0" value="${K.diskon || ''}"></div>
    <div class="jumlah besar"><span>Total</span><span class="angka" id="total"></span></div>
    <div class="pilih" role="group" aria-label="Cara bayar">${Object.entries(METODE).map(([k, v]) => h`<button data-m="${k}" aria-pressed="${K.metode === k}">${v}</button>`)}</div>
    <div class="jumlah" style="margin-top:.6rem"><label for="uang" style="margin:0">Uang diterima</label><input id="uang" data-uang value="${K.uang === '' ? '' : uang(K.uang) || '0'}"></div>
    <div class="pilih"><button id="pas">Uang pas</button><button id="utang">Utang semua</button></div>
    <div class="jumlah tebal" style="margin:.6rem 0"><span id="lk"></span><span class="angka" id="nk"></span></div>
    <label>Catatan<input id="cat" value="${K.catatan}" placeholder="Misalnya titipan atau janji bayar"></label>
    <label class="cek"><input type="checkbox" id="pakaisj" ${K.sj ? h`checked` : ''}>Pakai surat jalan</label>${K.sj && h`<div id="sj">${isianSj(sjKini())}</div>`}</div>`}
    <div class="salah" role="alert"></div>${K.item.length > 0 && h`<button class="t bayar" id="simpan">Simpan nota</button>`}`);
  formatUang(el);
  $('#plg').onchange = e => aksi(null, () => gantiPelanggan(e.target.value), $('.salah', el));
  ketPelanggan();
  if (!K.item.length) return segarTotal();
  $('#kosongkan').onclick = () => { K = notaBaru(); gambarNota(); daftarKasir(); };
  $$('.baris', el).forEach(b => {
    const i = K.item[b.dataset.i];
    $('[data-q]', b).oninput = e => { i.qty = qty(e.target.value); segarTotal(); };
    $('[data-h]', b).addEventListener('input', e => { i.harga = uang(e.target.value); i.ubah = true; segarTotal(); });
    $('.silang', b).onclick = () => { K.item.splice(b.dataset.i, 1); gambarNota(); };
  });
  $('#diskon').addEventListener('input', e => { K.diskon = uang(e.target.value); segarTotal(); });
  $('#uang').addEventListener('input', e => { K.uang = e.target.value; segarTotal(); });
  $('#pas').onclick = () => { K.uang = ''; $('#uang').value = ''; segarTotal(); };
  $('#utang').onclick = () => { K.uang = '0'; $('#uang').value = '0'; segarTotal(); if (!K.pelanggan) $('#plg').focus(); };
  $('#cat').oninput = e => K.catatan = e.target.value;
  $('#pakaisj').onchange = e => { K.sj = e.target.checked ? {} : null; gambarNota(); $(K.sj ? '#sj input' : '#pakaisj').focus(); };
  if (K.sj) pasangSj($('#sj'), (k, v) => K.sj[k] = v);
  $$('[data-m]', el).forEach(b => b.onclick = () => { K.metode = b.dataset.m; $$('[data-m]', el).forEach(x => x.setAttribute('aria-pressed', x === b)); });
  $('#simpan').onclick = e => aksi(e.target, simpanNota, $('.salah', el));
  segarTotal();
}
/** Isian surat jalan mengikuti data pelanggan sampai diketik sendiri. */
const sjKini = () => ({ penerima: K.pelanggan?.nama, alamat: K.pelanggan?.alamat, hp: K.pelanggan?.hp, ...K.sj });
const sopirSj = s => s.sopir_id > 0 && !S.sopir.some(x => x.id == s.sopir_id) ? [...S.sopir, { id: s.sopir_id, nama: s.sopir, kendaraan: '' }] : S.sopir;
/** Memilih sopir mengisi kendaraannya, kecuali nomor lain sudah diketik sendiri. */
function pasangSj(a, ubah = () => {}) {
  const p = $('[name=sopir_id]', a), k = $('[name=kendaraan]', a), lihat = () => $('[data-lain]', a).hidden = p.value !== 'lain';
  $$('input', a).forEach(i => i.addEventListener('input', () => ubah(i.name, i.value)));
  p.onchange = () => {
    ubah('sopir_id', p.value); lihat();
    const punya = S.sopir.find(x => x.id == p.value)?.kendaraan || '';
    if (!k.value.trim() || S.sopir.some(x => x.kendaraan && x.kendaraan === k.value)) { k.value = punya; ubah('kendaraan', punya); }
    if (p.value === 'lain') $('[name=sopir]', a).focus();
  };
  lihat();
}
const isianSj = s => h`<label>Penerima<input name="penerima" required value="${s.penerima}"></label><label>Alamat kirim<input name="alamat" value="${s.alamat}"></label><label>Nomor HP penerima<input name="hp" inputmode="tel" value="${s.hp}"></label><div class="dua"><label>Sopir<select name="sopir_id"><option value="">Belum ditentukan</option>${sopirSj(s).map(x => h`<option value="${x.id}" ${x.id == s.sopir_id ? h`selected` : ''}>${x.nama}</option>`)}<option value="lain" ${s.sopir_id === 'lain' || (!s.sopir_id && s.sopir) ? h`selected` : ''}>Nama lain, ketik sendiri</option></select></label><label data-lain>Nama sopir<input name="sopir" value="${s.sopir_id > 0 ? '' : s.sopir}"></label><label>Nomor kendaraan<input name="kendaraan" autocapitalize="characters" value="${s.kendaraan}"></label></div>`;
function segarTotal() {
  const { sub, total, bayar } = hitung(), l = $('#lompat');
  l.hidden = !K.item.length; l.style.display = K.item.length ? '' : 'none';
  isi(l, h`<span>${K.item.length} barang</span><span>Lihat nota, ${rp(total)}</span>`);
  if (!K.item.length) return;
  const pakai = {};
  K.item.forEach(i => pakai[i.p.id] = (pakai[i.p.id] || 0) + i.qty * i.s.isi);
  $$('.baris').forEach(b => {
    const i = K.item[b.dataset.i], w = [];
    $('[data-j]', b).textContent = n(Math.round(i.qty * i.harga));
    if (!i.p.jasa && pakai[i.p.id] > i.p.stok + 1e-6) w.push(`Stok hanya ${stokTeks(i.p)}.`);
    if (i.harga && i.p.modal && i.harga < i.p.modal * i.s.isi) w.push(`Di bawah modal ${rp(i.p.modal * i.s.isi)}.`);
    $('[data-w]', b).textContent = w.join(' ');
  });
  $('#sub').textContent = rp(sub); $('#total').textContent = rp(total); $('#uang').placeholder = n(total);
  const kurang = total - bayar;
  $('#lk').textContent = kurang > 0 ? 'Sisa jadi utang' : 'Kembalian'; $('#nk').textContent = rp(Math.abs(kurang));
}
function ketPelanggan() {
  const g = K.pelanggan;
  isi($('#ketplg'), g ? h`<div class="${g.utang > 0 ? 'awas' : 'redup'}">${g.utang > 0 ? h`Utang berjalan <b>${rp(g.utang)}</b>, tertua ${tgl(g.tertua)}.` : 'Tidak punya utang.'}${Object.keys(K.harga).length ? ' Harga memakai harga terakhir pelanggan ini.' : ''}</div>` : '');
}
async function gantiPelanggan(nama) {
  nama = nama.trim();
  const g = S.pelanggan.find(x => x.nama.toLowerCase() === nama.toLowerCase());
  if (nama && !g) { K.pelanggan = null; K.harga = {}; ketPelanggan(); return formPihak('piutang', { nama }, async id => { await gantiPelanggan(S.pelanggan.find(x => x.id === id).nama); }); }
  K.pelanggan = g || null; K.harga = {};
  if (g) { const r = await api('harga-terakhir', undefined, { id: g.id }); if (K.pelanggan !== g) return; r.forEach(x => K.harga[x.produk_id + '|' + x.satuan] = x.harga); }
  K.item.forEach(i => { if (!i.ubah) i.harga = hargaUntuk(i.p, i.s); });
  if ($('#nota')) { gambarNota(); daftarKasir(); }
}
async function simpanNota() {
  const { bayar, sub } = hitung();
  if (K.diskon > sub) throw new Error('Potongan melebihi total belanja.');
  if ($('#plg').value.trim() && !K.pelanggan) throw new Error('Pelanggan belum terdaftar. Pilih dari daftar atau simpan dulu.');
  if (K.sj && !sjKini().penerima?.trim()) { $('#sj [name=penerima]').focus(); throw new Error('Isi nama penerima di surat jalan.'); }
  const r = await api('jual', { pesanan: K.pesanan && { id: K.pesanan.id, versi: K.pesanan.versi }, surat_jalan: K.sj && sjKini(), klien_id: K.klien, pelanggan_id: K.pelanggan?.id, diskon: K.diskon, uang: bayar, metode: K.metode, catatan: K.catatan, item: K.item.map(i => ({ satuan_id: i.s.id, qty: i.qty, harga: i.harga })) });
  K = notaBaru();
  lihatNota(r);
  await segarkan();
  if ($('#nota')) { gambarNota(); daftarKasir(); }
}

/* ---------- pesanan WA ---------- */
const CAP_PESANAN = { antri: ['', 'Menunggu dibaca'], dibaca: ['', 'Sedang dibaca AI'], siap: ['utang', 'Perlu diperiksa'], gagal: ['batal', 'Baca sendiri'], bukan: ['', 'Tidak perlu tindakan'], setuju: ['ok', 'Jadi nota'], tolak: ['batal', 'Ditolak'] };
const barangPesanan = i => { const p = S.produk.find(x => x.id === i.produk_id); return { p, s: p && (p.satuan_jual.find(x => x.id === i.satuan_id) || p.satuan_jual[0]) }; };
/** Draf dibuka di Kasir: harga pelanggan, stok, potongan, pembayaran, dan surat jalan diperiksa di sana seperti nota biasa. */
async function keKasir(x) {
  await segarkan();
  const baru = notaBaru(); baru.uang = '0'; baru.catatan = x.catatan.slice(0, 200);
  baru.pesanan = { id: x.id, versi: x.versi, nama: x.pelanggan || x.nama || nomorHp(x.nomor), teks: x.masuk.map(m => m.isi).join('\n'), kurang: x.item.filter(i => !barangPesanan(i).s).map(i => i.tulisan || 'barang tanpa nama').join(', ') };
  for (const i of x.item) { const { p, s } = barangPesanan(i); if (!s) continue; const ada = baru.item.find(y => y.s.id === s.id); if (ada) ada.qty += i.qty; else baru.item.push({ p, s, qty: i.qty, harga: s.harga, ubah: false }); }
  K = baru;
  const g = S.pelanggan.find(y => y.id === x.pelanggan_id); if (g) await gantiPelanggan(g.nama);
  location.hash = '#/kasir';
}
const nomorHp = s => s.replace(/^62/, '0');
async function halPesanan() {
  const m = utama(); let r;
  const cap = s => h`<span class="cap ${CAP_PESANAN[s][0]}">${CAP_PESANAN[s][1]}</span>`, siapa = x => x.pelanggan || x.nama || nomorHp(x.nomor);
  const baris = x => (x.daftar || x.item).map(i => { const { p, s } = barangPesanan(i); return p ? h`<div>${i.qty ? n(i.qty) : '?'} ${s?.nama} <b>${p.nama}</b>${!p.jasa && (i.qty * (s?.isi || 1) > p.stok) && h` <span class="merah kecil">stok ${p.stok > 0 ? stokTeks(p) : 'kosong'}</span>`}</div>` : h`<div class="merah">Belum dikenali: ${i.tulisan || 'tanpa nama'}</div>`; });
  const kartu = x => h`<button type="button" class="kartustruk" data-id="${x.id}"><span>${x.jenis === 'lain' && x.status === 'siap' ? h`<span class="cap utang">Pertanyaan</span>` : cap(x.status)}<b>${siapa(x)}</b>${x.status === 'siap' && x.item.length ? baris(x) : x.status === 'siap' && x.jenis === 'lain' ? h`<div>${x.masuk.at(-1)?.isi.slice(0, 160)}</div>` : h`<div>${x.masuk.at(-1)?.isi.slice(0, 160)}</div>`}<div class="kecil redup">${nomorHp(x.nomor)}, ${tgl(x.terakhir)} ${jam(x.terakhir)}</div></span></button>`;
  const g = () => {
    tulisCacah({ ...S.cacah, pesanan: r.menunggu.length });
    isi($('#isi', m), h`${!r.webhook ? h`<p class="awas">Pesan WA belum tersambung. ${admin() ? h`Buat alamat webhook di <a href="#/pengaturan">Pengaturan</a>, lalu tempel di fonnte.com.` : 'Minta admin menyambungkannya di Pengaturan.'}</p>` : !r.hadir && h`<p class="awas">Hermes sedang tidak tersambung. Pesan tetap masuk, tetapi harus dibaca sendiri.</p>`}
      ${r.webhook && !r.otomatis && h`<p class="awas">Balasan otomatis mati, jadi pelanggan belum dijawab sampai operator menekan Kirim balasan ini. ${admin() && h`<a href="#/pengaturan">Nyalakan di Pengaturan</a>`}</p>`}
      <h2>Perlu diperiksa</h2>${r.menunggu.length ? h`<div class="struks">${r.menunggu.map(kartu)}</div>` : kosong('Tidak ada pesanan yang menunggu.')}
      ${r.bukan.length > 0 && h`<details style="margin-top:1.2rem"><summary>Pesan lain dan pertanyaan yang sudah dijawab (${n(r.bukan.length)})</summary><div class="struks" style="margin-top:10px">${r.bukan.map(kartu)}</div></details>`}
      ${r.selesai.length > 0 && h`<h2 style="margin-top:1.4rem">Sudah diputuskan</h2><div class="tabel"><table><thead><tr><th>Waktu</th><th>Pemesan</th><th>Hasil</th></tr></thead><tbody>${r.selesai.map(x => h`<tr><td>${tgl(x.waktu)}<div class="kecil redup">${jam(x.waktu)}</div></td><td><b>${siapa(x)}</b><div class="kecil redup">${nomorHp(x.nomor)}</div></td><td>${x.nota ? h`<button class="tautan" data-nota="${x.penjualan_id}">${x.nota}</button>${x.batal ? h` <span class="cap batal">Batal</span>` : ''}` : cap(x.status)}<div class="kecil redup">${x.pemutus}, ${tgl(x.putus_waktu)} ${jam(x.putus_waktu)}</div>${x.pesan && h`<div class="kecil">${x.pesan}</div>`}</td></tr>`)}</tbody></table></div>`}`);
  };
  const periksa = x => {
    const plg = S.pelanggan.find(y => y.id === x.pelanggan_id), tanya = x.jenis === 'lain' && x.status === 'siap';
    const d = dialog(`Pesanan ${siapa(x)}`, h`<p class="redup">${nomorHp(x.nomor)}${x.nama && `, nama WA ${x.nama}`}. ${plg ? h`Pelanggan <b>${plg.nama}</b>, ${plg.utang > 0 ? h`<span class="merah">utang ${rp(plg.utang)}</span>` : 'tidak punya utang'}.` : 'Nomor ini belum ada di data pelanggan. Pilih pelanggannya di Kasir, nomornya ikut tersimpan.'}</p>
      <h3>Isi pesan</h3>${x.masuk.map(p => h`<div class="pesan">${p.isi}<div class="kecil redup">${tgl(p.waktu)} ${jam(p.waktu)}</div></div>`)}
      ${x.status === 'siap' ? h`<h3>Yang dibaca AI</h3>${x.yakin !== 'tinggi' && h`<p class="awas">AI kurang yakin. Cocokkan dengan isi pesannya.</p>`}${x.item.length ? baris(x) : !tanya && 'Tidak ada barang yang disebut.'}${x.tanya.length > 0 && h`<div><b>Menanyakan:</b></div>${x.tanya.map(i => i.jenis ? h`<div>${{ kelompok: `barang ${i.nama}`, daftar: 'ada barang apa saja', pesanan: 'kabar pesanannya' }[i.jenis]}</div>` : baris({ daftar: [{ ...i, qty: i.qty || 1 }] }))}`}${x.tanya_harga > 0 && h`<p><b>Menanyakan harga.</b></p>`}${x.catatan && h`<p>Catatan: ${x.catatan}</p>`}` : h`<p class="awas">${x.status === 'gagal' ? `AI tidak berhasil membaca. ${x.pesan}` : x.status === 'bukan' ? 'Menurut AI ini bukan pesanan.' : 'AI belum selesai membaca pesan ini.'}</p>`}
      ${x.usul && h`<h3>Balasan ke pelanggan</h3><div class="pesan">${x.usul}</div>`}${x.kirim && h`<p class="kecil ${x.kirim.status === 'gagal' ? 'merah' : 'redup'}">${x.kirim.status === 'terkirim' ? 'Balasan terakhir diterima Fonnte' : `Balasan terakhir ${x.kirim.status}. ${x.kirim.keterangan}`} ${tgl(x.kirim.waktu)} ${jam(x.kirim.waktu)}</p>`}
      <div class="baris-aksi">${r.fonnte ? x.usul && h`<button class="tautan" id="balas">${x.terjawab ? 'Kirim lagi balasan ini' : 'Kirim balasan ini'}</button>` : h`<span class="kecil redup">Token Fonnte belum diisi, jadi balasan belum bisa dikirim.</span>`}${['gagal', 'bukan'].includes(x.status) && h`<button class="tautan" id="ulang">Baca ulang dengan AI</button>`}${tanya ? h`<button class="tautan" id="beres">Sudah dijawab, tandai selesai</button>` : h`<button class="tautan merah" id="tolak">Tolak pesanan</button>`}</div>
      <div class="aksi"><button class="t" data-tutup>Kembali</button>${bisa('kasir') ? h`<button class="t utama" id="setuju">${tanya ? 'Buat nota di Kasir' : 'Setujui, buka di Kasir'}</button>` : h`<span class="kecil redup">Perlu menu Kasir untuk membuat notanya.</span>`}</div>`);
    const salah = $('.salah', d), selesai = async t => { d.close(); kabar(t); await muat(); };
    if ($('#setuju', d)) $('#setuju', d).onclick = e => { const buka = async () => { await keKasir(x); d.close(); }; if (!K.item.length) return aksi(e.target, buka, salah); formDialog('Ganti isi Kasir?', h`<p>Di Kasir masih ada nota yang belum disimpan. Kalau dilanjutkan, isinya diganti pesanan ini.</p>`, buka, 'Ganti'); };
    if ($('#balas', d)) $('#balas', d).onclick = e => aksi(e.target, async () => { await api('balas-pesanan', { id: x.id }); await selesai('Balasan diterima Fonnte untuk dikirim.'); }, salah);
    if ($('#ulang', d)) $('#ulang', d).onclick = e => aksi(e.target, async () => { await api('ulang-pesanan', { id: x.id }); await selesai('Pesan dibaca ulang.'); }, salah);
    if ($('#beres', d)) $('#beres', d).onclick = e => aksi(e.target, async () => { await api('selesai-pesanan', { id: x.id }); await selesai('Pertanyaan ditandai selesai.'); }, salah);
    if ($('#tolak', d)) $('#tolak', d).onclick = () => formDialog('Tolak pesanan ini?', h`<p>Nota tidak dibuat, dan pelanggan tidak dikirimi pesan apa pun.</p><label>Alasan (boleh kosong)<input name="alasan" maxlength="200"></label>`, async f => { await api('tolak-pesanan', { ...f, id: x.id }); await selesai('Pesanan ditolak.'); }, 'Tolak');
  };
  const muat = async () => { const b = await api('pesanan'); if (!$('#hpesan', m)?.isConnected) return; if (JSON.stringify(b) !== JSON.stringify(r)) { r = b; g(); } };
  isi(m, h`<div class="kepala" id="hpesan"><h1>Pesanan WA</h1></div><p class="redup">Pesan pelanggan dibaca AI (ChatGPT) menjadi draf. Nota baru dibuat setelah diperiksa dan disimpan di Kasir.</p><div id="isi"><p class="muat">Memuat…</p></div>`);
  $('#isi', m).onclick = e => { const b = e.target.closest('[data-id]'), t = e.target.closest('[data-nota]'); if (b) periksa([...r.menunggu, ...r.bukan].find(x => x.id == b.dataset.id)); else if (t) aksi(t, async () => lihatNota(await api('nota', undefined, { id: t.dataset.nota }))); };
  await muat();
  const ulang = async () => { if (!$('#hpesan', m)?.isConnected || !S.saya) return; if (!document.hidden) await muat().catch(() => {}); setTimeout(ulang, 8000); };
  setTimeout(ulang, 8000);
}

/* ---------- nota & struk ---------- */
const struk = j => h`<div class="struk"><div class="tengah"><b>${S.setelan.toko}</b><br>${S.setelan.alamat}${S.setelan.alamat && h`<br>`}${S.setelan.hp}</div><hr>
  <div class="jumlah"><span>${j.nomor}</span><span>${tgl(j.waktu)} ${jam(j.waktu)}</span></div>${j.pelanggan && h`<div>Pelanggan: ${j.pelanggan}</div>`}${j.kasir && h`<div>Kasir: ${j.kasir}</div>`}${j.batal ? h`<b>DIBATALKAN</b>` : ''}<hr>
  ${j.item.length ? j.item.map(i => h`<div>${i.nama}</div><div class="jumlah"><span>${n(i.qty)} ${i.satuan} x ${n(i.harga)}</span><span>${n(i.jumlah)}</span></div>`) : 'Rincian barang tidak ada di data Accurate.'}<hr>
  ${j.diskon > 0 && h`<div class="jumlah"><span>Subtotal</span><span>${n(j.subtotal)}</span></div><div class="jumlah"><span>Potongan</span><span>-${n(j.diskon)}</span></div>`}
  <div class="jumlah"><b>TOTAL</b><b>${rp(j.total)}</b></div>${!j.impor && h`<div class="jumlah"><span>${METODE[j.metode]}</span><span>${n(j.uang)}</span></div>`}
  ${j.uang > j.total && h`<div class="jumlah"><span>Kembali</span><span>${n(j.uang - j.total)}</span></div>`}${j.sisa > 0 && h`<div class="jumlah"><b>Belum dibayar</b><b>${n(j.sisa)}</b></div>`}
  ${j.catatan && h`<div>Catatan: ${j.catatan}</div>`}<hr><div class="tengah">${S.setelan.kaki}</div></div>`;
/** Zak dan ton hanya untuk barang yang satuan dasarnya jelas; selain itu jumlahnya ditulis di Keterangan. */
function barisSj(i) {
  const kg = i.dasar.toUpperCase() === 'KG', zak = /^(SAK|ZAK)$/i.test(i.satuan);
  return { kode: i.kode, nama: i.nama, isi: kg && zak ? i.isi : null, zak: zak ? i.qty : null, ton: kg ? i.qty * i.isi / 1000 : null, ket: zak ? '' : `${n(i.qty)} ${i.satuan}` };
}
const BARIS_SJ = 8;
function suratJalan(j) {
  const s = j.surat_jalan, x = j.item.filter(i => !i.jasa).map(barisSj), jml = k => x.reduce((a, b) => a + (b[k] || 0), 0);
  const koma = v => v === null ? '' : new Intl.NumberFormat('id-ID', { maximumFractionDigits: 4 }).format(v), hal = Math.ceil(x.length / BARIS_SJ), ket = (a, b) => h`<div class="sjket"><span>${a}</span><span>: ${b}</span></div>`;
  return h`${Array.from({ length: hal }, (_, p) => h`<div class="sj">
    <div class="sjkepala"><div>${logo()}</div><b class="sjjudul">SURAT JALAN</b><div class="k kecil">${hal > 1 && `Halaman ${p + 1} dari ${hal}`}</div>
      <div><b>${S.setelan.toko}</b><div>${S.setelan.alamat}</div>${S.setelan.hp && h`<div>Telp: ${S.setelan.hp}</div>`}</div>
      <div>${ket('Tanggal', `${tgl(s.waktu)} ${jam(s.waktu)}`)}${ket('Kepada Yth', h`<b>${s.penerima}</b>`)}${ket('No. Kendaraan', s.kendaraan)}${ket('Alamat', s.alamat)}</div>
      <div>${ket('No', s.nomor)}${ket('Nota', j.nomor)}${ket('Pengemudi', s.sopir)}${ket('HP', s.hp)}</div></div>
    <table><thead><tr><th>NO</th><th>Kode Pakan</th><th>Jenis Pakan</th><th>KG/bag</th><th>Zak</th><th>Ton</th><th>Keterangan</th></tr></thead>
      <tbody>${Array.from({ length: BARIS_SJ }, (_, b) => { const i = x[p * BARIS_SJ + b]; return i ? h`<tr><td>${p * BARIS_SJ + b + 1}</td><td>${i.kode}</td><td>${i.nama}</td><td>${koma(i.isi)}</td><td>${koma(i.zak)}</td><td>${koma(i.ton)}</td><td>${i.ket}</td></tr>` : h`<tr><td></td><td></td><td></td><td></td><td></td><td></td><td></td></tr>`; })}
      ${p === hal - 1 ? h`<tr class="tebal"><td colspan="4">TOTAL ZAK</td><td>${koma(jml('zak'))}</td><td colspan="2">TOTAL TON: ${koma(Math.round(jml('ton') * 1e4) / 1e4)}</td></tr>` : h`<tr><td colspan="7">Bersambung ke halaman ${p + 2}</td></tr>`}</tbody></table>
    ${p === hal - 1 && h`${j.catatan && h`<div class="sjcat">Catatan: ${j.catatan}</div>`}<div class="ttd">${['Accounting', 'Marketing', 'Pengemudi', 'Bag Timbangan', 'Bag Gudang', 'Penerima'].map(t => h`<div>${t}<i></i></div>`)}</div>`}
    <div class="lembar"><span>Putih: Accounting</span><span>Merah: Customer</span><span>Hijau: Ekspedisi</span><span>Biru: DO</span><span>Kuning: Gudang</span></div></div>`)}`;
}
/** Ukuran kertas dipasang tepat sebelum mencetak: struk mengikuti printer kasir, surat jalan setengah A4. */
function cetak(isinya, kelas, kertas = '') {
  const s = isi($('#struk'), isinya); s.className = kelas;
  let g = $('#kertas'); if (!g) { g = document.createElement('style'); g.id = 'kertas'; document.head.append(g); }
  g.textContent = kertas;
  const gb = $$('img', s); if (!gb.length) return print();
  Promise.all(gb.map(i => i.decode().catch(() => {}))).then(() => print()); // logo harus sudah termuat
}
const cetakSj = j => cetak(suratJalan(j), 'a5', '@page{size:210mm 148mm;margin:6mm 9mm}');
const formSj = j => pasangSj(formDialog(j.surat_jalan ? 'Ubah surat jalan' : 'Buat surat jalan', h`<p>Untuk nota ${j.nomor}. Dicetak setengah A4, tanpa harga.</p>${isianSj(j.surat_jalan || { penerima: j.pelanggan, alamat: j.pelanggan_alamat, hp: j.pelanggan_hp })}`,
  async f => { const r = await api('surat-jalan', { ...f, id: j.id }); lihatNota(r); cetakSj(r); }, 'Simpan dan cetak'));
const nomorWa = s => (s || '').replace(/\D/g, '').replace(/^0/, '62');
const wa = (hp, teks) => open(`https://wa.me/${nomorWa(hp)}?text=${encodeURIComponent(teks)}`, '_blank', 'noopener');
/** Kirim lewat Fonnte: nomor dan isi pesan selalu terlihat dulu sebelum tombol Kirim ditekan. */
async function kirimWa(jenis, id, lalu) {
  const p = await api('pesan-wa', undefined, { jenis, id });
  const d = formDialog('Kirim WhatsApp', h`<label>Nomor WhatsApp${p.nama && ` ${p.nama}`}<input name="nomor" inputmode="tel" required placeholder="0812..." value="${p.hp}">${p.pelanggan_id && !p.hp && h`<span class="kecil redup">Nomor ini akan disimpan di data pelanggan.</span>`}</label><div class="pesan">${p.isi}</div>`,
    async f => { const r = await api('kirim-wa', { jenis, id, nomor: f.nomor }); d.close(); kabar(`Pesan ke ${r.nomor} diterima Fonnte untuk dikirim.`); await segarkan(); await lalu?.(); }, 'Kirim');
}
const bolehBayar = j => !j.batal && j.sisa > 0 && (bisa('nota') || bisa('pelanggan'));
/** Bayar satu nota yang masih utang. lalu = memperbarui daftar di belakang jendela. */
function bayarNota(j, lalu = buka) {
  const klien = acak();
  formDialog(`Bayar nota ${j.nomor}`, h`<p>${j.pelanggan}<br>Sisa nota ini <b>${rp(j.sisa)}</b> dari total ${rp(j.total)}</p><label>Jumlah dibayar<input name="jumlah" data-uang required value="${j.sisa}"><span class="kecil redup">Ubah kalau baru dicicil sebagian.</span></label>${pilihMetode()}<label>Catatan<input name="catatan"></label>`,
    async f => {
      await api('bayar', { ...f, jumlah: uang(f.jumlah), arah: 'piutang', pihak_id: j.pelanggan_id, dok_id: j.id, klien_id: klien });
      const b = await api('nota', undefined, { id: j.id }); await segarkan(); await lalu(); lihatNota(b, lalu); kabar(b.sisa ? `Pembayaran dicatat, sisa ${rp(b.sisa)}.` : 'Nota lunas.');
    }, 'Simpan pembayaran');
}
function lihatNota(j, lalu) {
  const bolehSj = (bisa('kasir') || bisa('nota')) && j.item.some(i => !i.jasa);
  const d = dialog('Nota ' + j.nomor, h`${struk(j)}<div class="aksi">${admin() && !j.batal && h`<button class="t bahaya" id="batal">Batalkan nota</button>`}<button class="t" id="wa">Kirim WA</button>${!j.batal && (j.surat_jalan ? h`<button class="t" id="sjcetak">Cetak surat jalan</button>` : bolehSj && h`<button class="t" id="sjubah">Buat surat jalan</button>`)}<button class="t" id="cetak">Cetak nota</button>${bolehBayar(j) && h`<button class="t utama" id="bayarnota">Bayar</button>`}<button class="t ${bolehBayar(j) ? '' : 'utama'}" data-tutup>Selesai</button></div>${!j.batal && j.surat_jalan && h`<p class="kecil redup" style="margin-top:10px">Surat jalan ${j.surat_jalan.nomor} untuk ${j.surat_jalan.penerima}. ${bolehSj && h`<button class="tautan" id="sjubah">Ubah</button>`}</p>`}${j.batal_alasan && h`<p class="merah">Alasan batal: ${j.batal_alasan}</p>`}`);
  if ($('#bayarnota', d)) $('#bayarnota', d).onclick = () => bayarNota(j, lalu);
  $('#cetak').onclick = () => cetak(struk(j), 'k' + (S.setelan.kertas === '58' ? 58 : 80));
  if ($('#sjcetak', d)) $('#sjcetak', d).onclick = () => cetakSj(j);
  if ($('#sjubah', d)) $('#sjubah', d).onclick = () => formSj(j);
  $('#wa').onclick = e => S.setelan.fonnte && !j.batal ? aksi(e.target, () => kirimWa('nota', j.id), $('.salah', d)) : wa(j.pelanggan_hp, [S.setelan.toko, `Nota ${j.nomor}, ${tgl(j.waktu)}`, '', ...j.item.map(i => `${i.nama}: ${n(i.qty)} ${i.satuan} x ${n(i.harga)} = ${n(i.jumlah)}`), '', ...(j.diskon ? [`Potongan: ${rp(j.diskon)}`] : []), `Total: ${rp(j.total)}`, ...(j.sisa ? [`Belum dibayar: ${rp(j.sisa)}`] : []), '', S.setelan.kaki].join('\n'));
  if ($('#batal', d)) $('#batal', d).onclick = () => formBatal('piutang', j);
}
const formBatal = (arah, j) => formDialog(`Batalkan ${j.nomor}?`, h`<p>${j.item.length ? 'Stok barang akan disesuaikan kembali. ' : ''}Nota tetap tersimpan dengan tanda batal.</p><label>Alasan<input name="alasan" required></label>`,
  async f => { await api('batal', { arah, id: j.id, ...f }); $('#dialog').close(); kabar(`${j.nomor} dibatalkan.`); await segarkan(); buka(); }, 'Batalkan');

const R = {}; // rentang tanggal per halaman
function rentang(k, hari, tukar) {
  R[k] ??= { dari: iso(new Date(Date.now() - hari * 864e5)), sampai: iso(new Date()) };
  return [h`<input type="date" data-r="dari" aria-label="Dari tanggal" style="width:auto" value="${R[k].dari}"><span class="redup">sampai</span><input type="date" data-r="sampai" aria-label="Sampai tanggal" style="width:auto" value="${R[k].sampai}">`,
    m => $$('[data-r]', m).forEach(i => i.onchange = () => { if (i.value) { R[k][i.dataset.r] = i.value; aksi(null, tukar); } })];
}
const status = j => j.batal ? h`<span class="cap batal">Batal</span>` : j.sisa > 0 ? h`<span class="cap utang">Sisa ${n(j.sisa)}</span>` : h`<span class="cap ok">Lunas</span>`;
async function halNota() {
  const m = utama(), isiTabel = async () => {
    const r = await api('daftar-nota', undefined, { ...R.nota, cari: $('#cari', m)?.value || '' });
    isi($('#daftar', m), r.length ? h`<table class="np"><thead><tr><th>Tanggal</th><th>Nomor</th><th>Pelanggan</th><th class="k">Total</th><th>Status</th><th></th></tr></thead><tbody>${r.map(j => h`<tr class="klik ${j.batal ? 'coret' : ''}" data-id="${j.id}"><td>${tgl(j.waktu)} <span class="redup">${jam(j.waktu)}</span></td><td><button class="tautan">${j.nomor}</button></td><td>${j.pelanggan || 'Umum'}</td><td class="k">${n(j.total)}</td><td>${status(j)}</td><td class="k">${bolehBayar(j) && h`<button class="t sm" data-bayar aria-label="Bayar nota ${j.nomor}">Bayar</button>`}</td></tr>`)}</tbody></table>${r.length === 300 && h`<p class="kosong">Menampilkan 300 nota terbaru. Persempit tanggal untuk melihat yang lain.</p>`}` : kosong('Tidak ada nota pada tanggal ini.'));
  };
  const [rt, pasang] = rentang('nota', 7, isiTabel);
  isi(m, h`<div class="kepala"><h1>Nota penjualan</h1><input type="search" id="cari" placeholder="Nomor atau pelanggan" aria-label="Cari nota" style="width:220px">${rt}</div><div class="tabel" id="daftar"></div>`);
  pasang(m);
  let t; $('#cari', m).oninput = () => { clearTimeout(t); t = setTimeout(() => aksi(null, isiTabel), 250); };
  $('#daftar', m).onclick = e => { const b = e.target.closest('[data-id]'); if (b) aksi(null, async () => (e.target.closest('[data-bayar]') ? bayarNota : lihatNota)(await api('nota', undefined, { id: b.dataset.id }), isiTabel)); };
  await isiTabel();
}

/* ---------- barang ---------- */
let cariBarang = '', filterBarang = '';
function halBarang() {
  const m = utama();
  isi(m, h`<div class="kepala"><h1>Barang & stok</h1><input type="search" id="cari" placeholder="Cari barang" aria-label="Cari barang" style="width:220px" value="${cariBarang}"><select id="saring" aria-label="Saring" style="width:auto">${[['', 'Semua barang'], ['ada', 'Ada stok'], ['tipis', 'Habis atau di bawah minimum'], ['harga', 'Harga belum lengkap']].map(([v, t]) => h`<option value="${v}" ${v === filterBarang ? h`selected` : ''}>${t}</option>`)}</select>${admin() && h`<button class="t" id="untuk">Atur untuk hewan</button><button class="t utama" id="baru">Tambah barang</button>`}</div><div class="tabel" id="daftar"></div>`);
  const g = () => {
    const c = cariBarang.toLowerCase(), r = S.produk.filter(p => (p.nama + ' ' + (p.kode || '') + ' ' + p.kategori).toLowerCase().includes(c) && ({ ada: p.stok > 0, tipis: !p.jasa && p.stok <= p.stok_min, harga: p.satuan_jual.some(s => !s.harga) }[filterBarang] ?? true));
    isi($('#daftar', m), r.length ? h`<table><thead><tr><th>Barang</th><th class="k">Stok</th><th class="k">Harga jual</th>${admin() && h`<th class="k sembunyi-hp">Modal</th><th></th>`}</tr></thead><tbody>${r.map(p => h`<tr><td><b>${p.nama}</b><div class="kecil redup">${p.kode} ${p.kategori}${p.hewan && `, untuk ${p.hewan}`}</div></td><td class="k">${p.jasa ? 'Jasa' : h`${stokTeks(p)}${p.stok <= p.stok_min && h`<div><span class="cap utang">${p.stok > 0 ? 'Menipis' : 'Habis'}</span></div>`}`}</td><td class="k">${p.satuan_jual.map(s => h`<div>${s.harga ? n(s.harga) : h`<span class="merah">belum ada</span>`} <span class="redup">/ ${s.nama}</span></div>`)}</td>${admin() && h`<td class="k sembunyi-hp">${n(Math.round(p.modal))} <span class="redup">/ ${p.satuan}</span></td><td class="k"><button class="tautan" data-u="${p.id}">Ubah</button>${!p.jasa && h` · <button class="tautan" data-k="${p.id}">Stok</button>`}</td>`}</tr>`)}</tbody></table>` : kosong('Tidak ada barang yang cocok.'));
  };
  $('#cari', m).oninput = e => { cariBarang = e.target.value; g(); };
  $('#saring', m).onchange = e => { filterBarang = e.target.value; g(); };
  if (admin()) { $('#baru', m).onclick = () => formBarang(); $('#untuk', m).onclick = formHewan; }
  $('#daftar', m).onclick = e => { const u = e.target.dataset.u, k = e.target.dataset.k; if (u) formBarang(S.produk.find(p => p.id == u)); if (k) aksi(null, () => formStok(S.produk.find(p => p.id == k))); };
  g();
}
const daftarHewan = () => h`<datalist id="dhewan">${[...new Set(['Ayam', 'Bebek', 'Puyuh', 'Babi', 'Lele', 'Sapi', 'Kambing', 'Kucing', 'Merpati', ...S.produk.flatMap(p => (p.hewan || '').split(', '))])].filter(Boolean).map(x => h`<option value="${x}">`)}</datalist>`;
/** Dipakai untuk menjawab pertanyaan WA seperti "ada pakan ayam?". Diisi sekaligus supaya cepat. */
function formHewan() {
  const x = S.produk.filter(p => !p.jasa).sort((a, b) => a.kategori.localeCompare(b.kategori) || a.nama.localeCompare(b.nama));
  const d = formDialog('Barang untuk hewan apa', h`<p>Dipakai untuk menjawab pertanyaan WA seperti "ada pakan ayam?". Kalau cocok untuk beberapa hewan, pisahkan dengan koma. Kosongkan kalau bukan untuk hewan tertentu.</p>${daftarHewan()}<div class="tabel"><table><tbody>${x.map(p => h`<tr><td><b>${p.nama}</b><div class="kecil redup">${p.kategori}</div></td><td><input data-hw="${p.id}" list="dhewan" autocomplete="off" aria-label="${p.nama} untuk hewan" value="${p.hewan}"></td></tr>`)}</tbody></table></div>`,
    async () => { const r = await api('peruntukan', { isi: Object.fromEntries($$('[data-hw]', d).map(i => [i.dataset.hw, i.value])) }); d.close(); await segarkan(); halBarang(); kabar(`${n(r.ubah)} barang diperbarui.`); }, 'Simpan');
  d.onkeydown = e => { if (e.key !== 'Enter' || !e.target.dataset.hw) return; e.preventDefault(); const l = $$('[data-hw]', d); l[l.indexOf(e.target) + 1]?.focus(); };
}
function formBarang(p) {
  const brs = s => h`<div class="sj" style="display:grid;grid-template-columns:1fr 1fr 1.3fr auto;gap:.5rem;margin-bottom:.5rem"><input data-n placeholder="SAK" aria-label="Nama satuan" value="${s?.nama}"><input data-i placeholder="Isi" inputmode="decimal" aria-label="Isi dalam satuan dasar" value="${s ? String(s.isi).replace('.', ',') : ''}"><input data-h data-uang placeholder="Harga" aria-label="Harga jual" value="${s?.harga || ''}"><button type="button" class="silang" aria-label="Hapus satuan">×</button></div>`;
  const d = formDialog(p ? 'Ubah barang' : 'Tambah barang', h`<label>Nama barang<input name="nama" required value="${p?.nama}"></label><div class="dua"><label>Kode atau barcode<input name="kode" value="${p?.kode}"></label><label>Kategori<input name="kategori" list="dkat" value="${p?.kategori}"></label>
    <label>Satuan dasar stok<input name="satuan" required value="${p?.satuan || 'KG'}"></label><label>Stok minimum (satuan dasar)<input name="stok_min" inputmode="decimal" value="${p ? String(p.stok_min).replace('.', ',') : ''}"></label>
    <label>Modal per satuan dasar<input name="modal" data-uang value="${p ? Math.round(p.modal) : ''}"></label>${!p && h`<label>Stok awal (satuan dasar)<input name="stok" inputmode="decimal"></label>`}</div>
    <label>Untuk hewan (pisahkan dengan koma)<input name="hewan" list="dhewan" autocomplete="off" placeholder="Misalnya Ayam, Bebek" value="${p?.hewan}"></label>${daftarHewan()}
    <datalist id="dkat">${[...new Set(S.produk.map(x => x.kategori))].map(k => h`<option value="${k}">`)}</datalist>
    <label class="cek"><input type="checkbox" name="jasa" value="1" ${p?.jasa ? h`checked` : ''}>Ini jasa, tidak punya stok</label>
    <h2>Satuan dan harga jual</h2><p class="kecil redup">Contoh: SAK isi 50, KG isi 1.</p><div id="sj">${(p?.satuan_jual || [null]).map(brs)}</div><button type="button" class="t" id="plus">Tambah satuan</button>
    ${p && h`<p style="margin-top:1rem"><button type="button" class="tautan merah" id="hapus">Hapus barang ini dari daftar</button></p>`}`,
  async f => {
    const sj = $$('.sj', d).map(x => ({ nama: $('[data-n]', x).value, isi: qty($('[data-i]', x).value), harga: uang($('[data-h]', x).value) })).filter(s => s.nama || s.isi || s.harga);
    const kirim = { ...f, id: p?.id, stok: qty(f.stok || ''), stok_min: qty(f.stok_min), modal: uang(f.modal), satuan_jual: sj };
    if (p && uang(f.modal) === Math.round(p.modal)) delete kirim.modal; // jaga pecahan modal rata-rata
    await api('produk', kirim); d.close(); await segarkan(); halBarang(); kabar('Barang disimpan.');
  }, 'Simpan');
  $('#plus', d).onclick = () => { const t = document.createElement('div'); isi(t, brs()); formatUang(t); $('#sj', d).append(t.firstElementChild); };
  $('#sj', d).onclick = e => { if (e.target.closest('.silang')) e.target.closest('.sj').remove(); };
  if (p) $('#hapus', d).onclick = () => formDialog(`Hapus ${p.nama}?`, h`<p>Barang hilang dari kasir. Nota lama tidak berubah.</p>`, async () => { await api('hapus-produk', { id: p.id }); d.close(); await segarkan(); halBarang(); }, 'Hapus');
}
async function formStok(p) {
  const r = await api('mutasi', undefined, { id: p.id }), NM = { awal: 'Stok awal', jual: 'Terjual', beli: 'Dibeli', batal: 'Nota batal', keluar: 'Keluar', opname: 'Hitung fisik' }, klien = acak();
  const d = formDialog(`Stok ${p.nama}`, h`<p>Stok sekarang <b>${stokTeks(p)}</b>. Barang yang datang dari pemasok dicatat di Pembelian.</p>
    <label>Perubahan<select name="jenis"><option value="opname">Samakan dengan hitungan fisik</option><option value="keluar">Kurangi (rusak atau dipakai sendiri)</option></select></label>
    <div class="dua"><label>Jumlah<input name="qty" inputmode="decimal" required></label><label>Satuan<select name="isi">${[...p.satuan_jual.map(s => [s.isi, s.nama]), ...(p.satuan_jual.some(s => s.isi === 1) ? [] : [[1, p.satuan]])].map(([v, t]) => h`<option value="${v}">${t}</option>`)}</select></label></div>
    <label>Catatan<input name="catatan"></label>
    <h2>Riwayat</h2><div class="tabel"><table><tbody>${r.map(x => h`<tr><td>${tgl(x.waktu)} <span class="redup">${jam(x.waktu)}</span><div class="kecil redup">${NM[x.jenis]} ${x.catatan}</div></td><td class="k">${x.qty > 0 ? '+' : ''}${n(x.qty)}</td><td class="k redup">sisa ${n(x.sisa)}</td></tr>`)}</tbody></table></div>`,
  async f => { await api('stok', { ...f, produk_id: p.id, qty: qty(f.qty), klien_id: klien }); d.close(); await segarkan(); halBarang(); kabar('Stok disimpan.'); }, 'Simpan');
}

/* ---------- stock opname ---------- */
// Hitungan yang belum disimpan dijaga di perangkat ini, supaya tidak hilang kalau halaman tertutup.
const opBaru = () => ({ klien: acak(), isi: {} });
let OP = opBaru();
try { const x = JSON.parse(localStorage.getItem('opname')); if (x?.klien && x.isi) OP = x; } catch { /* mulai dari kosong */ }
const jagaOpname = () => { try { localStorage.setItem('opname', JSON.stringify(OP)); } catch { /* tetap ada selama halaman terbuka */ } };
/** Kolom hitung: satuan terbesar dan satuan dasar. */
const satuanHitung = p => { const b = p.satuan_jual.reduce((a, s) => s.isi > (a?.isi || 1) ? s : a, null); return b ? [[b.nama, b.isi], [p.satuan, 1]] : [[p.satuan, 1]]; };
const fisikOpname = (p, x) => Math.round(satuanHitung(p).reduce((a, [, isi], i) => a + qty(x.v[i] || '') * isi, 0) * 1000) / 1000;
const bertanda = (v, f = n) => (v > 0 ? '+' : '') + f(v);
const warnaSelisih = v => v < 0 ? 'merah' : v > 0 ? 'hijau' : 'redup';
let cariOp = '', katOp = '', tampilOp = '';
async function halOpname() {
  const m = utama();
  await segarkan();
  const riwayat = await api('daftar-opname'), fisik = S.produk.filter(p => !p.jasa), kat = [...new Set(fisik.map(p => p.kategori).filter(Boolean))].sort();
  for (const id of Object.keys(OP.isi)) if (!fisik.some(p => p.id == id)) delete OP.isi[id];
  isi(m, h`<div class="kepala"><h1>Stock opname</h1><input type="search" id="cari" placeholder="Cari nama atau kode" aria-label="Cari barang" style="width:220px" value="${cariOp}"><select id="kat" aria-label="Kategori" style="width:auto"><option value="">Semua kategori</option>${kat.map(k => h`<option ${k === katOp ? h`selected` : ''}>${k}</option>`)}</select><select id="tampil" aria-label="Tampilkan" style="width:auto">${[['', 'Semua barang'], ['ada', 'Ada stok di catatan'], ['belum', 'Belum dihitung'], ['beda', 'Ada selisih']].map(([v, t]) => h`<option value="${v}" ${v === tampilOp ? h`selected` : ''}>${t}</option>`)}</select></div>
    <p class="redup">Isi jumlah yang benar-benar ada di gudang. Barang yang kolomnya kosong tidak berubah; isi 0 kalau barangnya habis.</p>
    <div class="tabel" id="daftar"></div>
    <div class="opbawah kotak"><div id="opring"></div><button class="t" id="opulang">Kosongkan</button><button class="t utama" id="opsimpan">Simpan opname</button></div>
    <section class="kotak"><h2>Riwayat</h2>${riwayat.length ? h`<div class="tabel" id="opriwayat"><table><thead><tr><th>Tanggal</th><th>Nomor</th><th class="k">Barang</th><th class="k">Selisih nilai</th></tr></thead><tbody>${riwayat.map(o => h`<tr class="klik" data-id="${o.id}"><td>${tgl(o.waktu)} <span class="redup">${jam(o.waktu)}</span><div class="kecil redup">${o.oleh}</div></td><td><button class="tautan">${o.nomor}</button><div class="kecil redup">${o.catatan}</div></td><td class="k">${n(o.barang)}<div class="redup kecil">${n(o.beda)} selisih</div></td><td class="k"><span class="${warnaSelisih(o.nilai)}">${bertanda(o.nilai, rp)}</span></td></tr>`)}</tbody></table></div>` : h`<p class="redup">Belum ada stock opname yang disimpan.</p>`}</section>`);
  const hasil = p => { const x = OP.isi[p.id]; if (!x) return null; const f = fisikOpname(p, x), s = Math.round((f - x.stok) * 1000) / 1000; return { f, s, nilai: s * p.modal }; };
  const selisih = p => { const r = hasil(p); return !r ? '' : r.s === 0 ? h`<span class="cap ok">Cocok</span>` : h`<span class="${warnaSelisih(r.s)}">${bertanda(r.s)} ${p.satuan}</span><div class="kecil redup">${bertanda(Math.round(r.nilai), rp)}</div>`; };
  const ringkas = () => {
    const x = fisik.map(hasil).filter(Boolean), beda = x.filter(r => r.s !== 0);
    isi($('#opring', m), h`<b>${n(x.length)} dari ${n(fisik.length)} barang dihitung</b><div class="kecil redup">${n(beda.length)} selisih, nilainya ${bertanda(Math.round(beda.reduce((a, r) => a + r.nilai, 0)), rp)}</div>`);
    $('#opsimpan', m).disabled = $('#opulang', m).disabled = !x.length;
  };
  const gambar = () => {
    const r = fisik.filter(p => (!katOp || p.kategori === katOp) && (p.nama + ' ' + (p.kode || '')).toLowerCase().includes(cariOp.toLowerCase()) && ({ ada: p.stok !== 0, belum: !OP.isi[p.id], beda: !!hasil(p)?.s }[tampilOp] ?? true));
    isi($('#daftar', m), r.length ? h`<table class="op"><thead><tr><th>Barang</th><th class="k">Stok tercatat</th><th>Hitungan fisik</th><th class="k">Selisih</th></tr></thead><tbody>${r.map(p => h`<tr data-p="${p.id}"><td><b>${p.nama}</b><div class="kecil redup">${p.kategori}</div></td><td class="k" data-t>${stokTeks(p)}</td><td><div class="ophit">${satuanHitung(p).map(([nm], i) => h`<label><input data-v="${i}" inputmode="decimal" autocomplete="off" aria-label="${p.nama}, jumlah ${nm}" value="${OP.isi[p.id]?.v[i]}"><span>${nm}</span></label>`)}</div></td><td class="k" data-s>${selisih(p)}</td></tr>`)}</tbody></table>` : kosong('Tidak ada barang yang cocok.'));
  };
  $('#daftar', m).oninput = e => {
    const tr = e.target.closest('[data-p]'), p = fisik.find(x => x.id == tr.dataset.p), v = $$('[data-v]', tr).map(i => i.value.trim());
    if (v.some(Boolean)) OP.isi[p.id] = { v, stok: p.stok }; else delete OP.isi[p.id];
    jagaOpname(); isi($('[data-s]', tr), selisih(p)); ringkas();
  };
  $('#daftar', m).onkeydown = e => { if (e.key !== 'Enter') return; const x = $$('[data-v]', m), i = x.indexOf(e.target); x[i + 1]?.focus(); };
  $('#cari', m).oninput = e => { cariOp = e.target.value; gambar(); };
  $('#kat', m).onchange = e => { katOp = e.target.value; gambar(); };
  $('#tampil', m).onchange = e => { tampilOp = e.target.value; gambar(); };
  $('#opulang', m).onclick = () => formDialog('Kosongkan hitungan?', h`<p>Semua hitungan yang belum disimpan akan dihapus. Stok tidak berubah.</p>`, async () => { OP = opBaru(); jagaOpname(); $('#dialog').close(); await halOpname(); }, 'Kosongkan');
  $('#opsimpan', m).onclick = () => {
    const x = fisik.map(p => [p, hasil(p)]).filter(y => y[1]), salah = x.find(([p]) => OP.isi[p.id].v.some(v => v && !/^[\d.,]+$/.test(v)));
    if (salah) return kabar(`Hitungan ${salah[0].nama} harus berupa angka.`);
    const beda = x.filter(y => y[1].s !== 0), belum = fisik.length - x.length;
    formDialog('Simpan stock opname?', h`<label>Catatan<input name="catatan" placeholder="Misalnya nama penghitung"></label><p><b>${n(x.length)} barang dihitung, ${n(beda.length)} selisih.</b> Stok barang yang selisih disesuaikan dengan hitungan fisik.${belum > 0 && ` ${n(belum)} barang yang belum dihitung tidak berubah.`}</p>${beda.length > 0 && h`<div class="tabel gulung"><table><tbody>${beda.map(([p, r]) => h`<tr><td>${p.nama}<div class="kecil redup">tercatat ${n(OP.isi[p.id].stok)}, fisik ${n(r.f)} ${p.satuan}</div></td><td class="k"><span class="${warnaSelisih(r.s)}">${bertanda(r.s)}</span></td></tr>`)}</tbody></table></div>`}`,
      async f => {
        const o = await api('opname', { klien_id: OP.klien, catatan: f.catatan, item: x.map(([p, r]) => ({ produk_id: p.id, tercatat: OP.isi[p.id].stok, fisik: r.f })) });
        OP = opBaru(); jagaOpname(); await halOpname(); lihatOpname(o); kabar('Stock opname disimpan.');
      });
  };
  if ($('#opriwayat', m)) $('#opriwayat', m).onclick = e => { const b = e.target.closest('[data-id]'); if (b) aksi(null, async () => lihatOpname(await api('opname', undefined, { id: b.dataset.id }))); };
  gambar(); ringkas();
  // Stok bisa berubah selama menghitung karena kasir tetap berjualan. Barang yang belum dihitung ikut diperbarui.
  const daftar = $('#daftar', m), jamTik = setInterval(async () => {
    if (!daftar.isConnected) return clearInterval(jamTik);
    try { await segarkan(); } catch { return; }
    for (const q of S.produk) { const p = fisik.find(x => x.id === q.id); if (p) p.stok = q.stok; }
    $$('[data-p]', daftar).forEach(tr => { const p = fisik.find(x => x.id == tr.dataset.p); $('[data-t]', tr).textContent = stokTeks(p); });
  }, 20000);
}
function lihatOpname(o) {
  const nilai = o.item.reduce((a, i) => a + i.selisih * i.modal, 0);
  dialog('Stock opname ' + o.nomor, h`<p>${tgl(o.waktu)} ${jam(o.waktu)}, oleh ${o.oleh}${o.catatan && h`<br><span class="redup">${o.catatan}</span>`}</p><div class="jumlah tebal"><span>${n(o.item.length)} barang, ${n(o.item.filter(i => i.selisih).length)} selisih</span><span class="angka ${warnaSelisih(nilai)}">${bertanda(Math.round(nilai), rp)}</span></div>
    <div class="tabel"><table><thead><tr><th>Barang</th><th class="k">Tercatat</th><th class="k">Fisik</th><th class="k">Selisih</th></tr></thead><tbody>${o.item.map(i => h`<tr><td>${i.nama}<div class="kecil redup">${i.satuan}</div></td><td class="k">${n(i.tercatat)}</td><td class="k">${n(i.fisik)}</td><td class="k">${i.selisih ? h`<span class="${warnaSelisih(i.selisih)}">${bertanda(i.selisih)}</span><div class="kecil redup">${bertanda(Math.round(i.selisih * i.modal), rp)}</div>` : h`<span class="cap ok">Cocok</span>`}</td></tr>`)}</tbody></table></div>`, true);
}

/* ---------- pelanggan & pemasok ---------- */
const cariPihak = { piutang: '', hutang: '' }, soalPihak = { piutang: ['Pelanggan', 'pelanggan'], hutang: ['Pemasok', 'pemasok'] };
let urutUtang = true;
function halPihak(arah) {
  const m = utama(), [judul, kunci] = soalPihak[arah];
  isi(m, h`<div class="kepala"><h1>${judul}</h1><input type="search" id="cari" placeholder="Cari nama atau alamat" aria-label="Cari" style="width:220px" value="${cariPihak[arah]}"><label class="cek" style="margin:0"><input type="checkbox" id="urut" ${urutUtang ? h`checked` : ''}>Utang terbesar dulu</label>${arah === 'piutang' && admin() && h`<button class="t" id="ingat">Ingatkan jatuh tempo</button>`}<button class="t utama" id="baru">Tambah ${kunci}</button></div><p id="total"></p><div class="tabel" id="daftar"></div>`);
  const g = () => {
    const r = S[kunci].filter(x => (x.nama + ' ' + x.alamat).toLowerCase().includes(cariPihak[arah].toLowerCase()));
    if (urutUtang) r.sort((a, b) => b.utang - a.utang);
    const u = S[kunci].filter(x => x.utang > 0);
    isi($('#total', m), h`${arah === 'piutang' ? 'Utang pelanggan ke toko' : 'Utang toko ke pemasok'}: <b>${rp(u.reduce((a, x) => a + x.utang, 0))}</b> dari ${u.length} ${kunci}.`);
    isi($('#daftar', m), r.length ? h`<table><thead><tr><th>Nama</th><th class="sembunyi-hp">HP</th><th class="k">Sisa utang</th><th class="k">Tertua</th></tr></thead><tbody>${r.map(x => h`<tr class="klik" data-id="${x.id}"><td><button class="tautan tebal">${x.nama}</button><div class="kecil redup">${x.alamat}</div></td><td class="sembunyi-hp">${x.hp}</td><td class="k">${x.utang ? n(x.utang) : h`<span class="redup">0</span>`}</td><td class="k">${x.tertua && h`${n(Math.max(0, Math.floor((Date.now() - new Date(x.tertua.replace(' ', 'T'))) / 864e5)))} hari`}</td></tr>`)}</tbody></table>` : kosong(`Belum ada ${kunci} yang cocok.`));
  };
  $('#cari', m).oninput = e => { cariPihak[arah] = e.target.value; g(); };
  $('#urut', m).onchange = e => { urutUtang = e.target.checked; g(); };
  $('#baru', m).onclick = () => formPihak(arah, {}, () => halPihak(arah));
  if ($('#ingat', m)) $('#ingat', m).onclick = e => aksi(e.target, () => lihatJatuhTempo());
  $('#daftar', m).onclick = e => { const b = e.target.closest('[data-id]'); if (b) aksi(null, () => lihatPihak(arah, b.dataset.id)); };
  g();
}
async function lihatJatuhTempo() {
  const r = await api('jatuh-tempo'), ada = S.setelan.fonnte, hari = +S.setelan.tempo_hari, kini = new Date().toLocaleDateString('sv');
  const d = dialog('Ingatkan jatuh tempo', h`<p>Nota yang belum lunas lebih dari ${n(hari)} hari. <b>${n(r.length)} pelanggan, ${rp(r.reduce((a, g) => a + g.tagihan, 0))}</b>.</p>
    ${!ada && h`<p class="awas">Token Fonnte belum diisi. <a href="#/pengaturan" id="keatur">Buka Pengaturan</a></p>`}<p class="kecil redup">Centang yang mau diingatkan dan periksa pesannya. Nomor yang diisi di sini ikut disimpan di data pelanggan. Utang dari Accurate sebaiknya dicek dulu sebelum ditagih.</p>
    ${r.length ? h`<div class="tabel gulung" style="max-height:46vh"><table class="ingat"><tbody>${r.map(g => { const sudah = (g.terakhir || '').startsWith(kini); return h`<tr data-id="${g.id}"><td><label class="cek" style="margin:0"><input type="checkbox" ${sudah || !ada ? h`disabled` : ''}><span><b>${g.nama}</b><br><span class="kecil redup">${n(g.nota)} nota, tertua ${n(g.umur)} hari${g.terakhir && `, diingatkan ${tgl(g.terakhir)}`}</span></span></label><details><summary class="kecil">Lihat pesan</summary><div class="pesan">${g.isi}</div></details><div class="kecil" data-hasil role="status"></div></td><td class="k"><span class="angka">${n(g.tagihan)}</span><input type="tel" inputmode="tel" placeholder="Nomor WA" aria-label="Nomor WhatsApp ${g.nama}" value="${g.hp}"></td></tr>`; })}</tbody></table></div>` : kosong('Tidak ada nota yang lewat jatuh tempo.')}
    <div class="aksi"><button class="t utama" id="kirimingat" disabled>Kirim</button></div>`, true);
  let jalan = true; d.addEventListener('close', () => jalan = false, { once: true });
  const pilih = () => $$('tr[data-id]', d).filter(t => $('[type=checkbox]', t).checked), b = $('#kirimingat', d), hitung = () => { const x = pilih().length; b.disabled = !x; b.textContent = x ? `Kirim ke ${x} pelanggan` : 'Kirim'; };
  $$('[type=checkbox]', d).forEach(c => c.onchange = hitung);
  if ($('#keatur', d)) $('#keatur', d).onclick = () => d.close();
  b.onclick = async () => {
    const t = pilih(), s = $('.salah', d); s.textContent = '';
    const tanpa = t.filter(x => $('[type=tel]', x).value.replace(/\D/g, '').length < 9);
    if (tanpa.length) { s.textContent = `Isi nomor WhatsApp dulu untuk ${tanpa.length} pelanggan yang dicentang.`; $('[type=tel]', tanpa[0]).focus(); return; }
    $$('input', d).forEach(i => i.disabled = true); b.disabled = true;
    let ok = 0;
    for (const [i, x] of t.entries()) {
      if (!jalan) break;
      b.textContent = `Mengirim ${i + 1} dari ${t.length}`;
      const hs = $('[data-hasil]', x);
      try { await api('kirim-wa', { jenis: 'tagihan', id: +x.dataset.id, nomor: $('[type=tel]', x).value }); ok++; hs.className = 'kecil hijau'; hs.textContent = 'Diterima Fonnte untuk dikirim.'; }
      catch (e) { hs.className = 'kecil merah'; hs.textContent = e.message; }
      if (i < t.length - 1) await new Promise(z => setTimeout(z, 3000)); // jeda supaya WhatsApp tidak menganggapnya spam
    }
    await segarkan();
    if (jalan) { b.textContent = `${ok} dari ${t.length} terkirim`; } else kabar(`Pengiriman dihentikan. ${ok} dari ${t.length} terkirim.`);
  };
}
function formPihak(arah, x, lalu) {
  const d = formDialog(`${x.id ? 'Ubah' : 'Tambah'} ${soalPihak[arah][1]}`, h`<label>Nama<input name="nama" required value="${x.nama}"></label><label>Nomor HP atau WA<input name="hp" inputmode="tel" value="${x.hp}"></label><label>Alamat<input name="alamat" value="${x.alamat}"></label>`,
    async f => { const r = await api('pihak', { ...f, id: x.id, arah }); await segarkan(); d.close(); await lalu(r.id); });
}
async function lihatPihak(arah, id) {
  const g = await api('pihak', undefined, { arah, id }), ulang = async () => { await segarkan(); halPihak(arah); await lihatPihak(arah, id); };
  const baris = j => h`<tr><td>${tgl(j.waktu)}</td><td>${j.jenis === 'saldo' ? j.nomor : h`<button class="tautan" data-n="${j.id}">${j.nomor}</button>`}<div class="kecil redup">${j.catatan}</div></td><td class="k">${n(j.total)}</td><td class="k">${j.sisa ? h`<b>${n(j.sisa)}</b>` : h`<span class="cap ok">Lunas</span>`}</td></tr>`;
  const d = dialog(g.nama, h`<p class="redup">${[g.alamat, g.hp].filter(Boolean).join(' · ') || 'Alamat dan HP belum diisi.'}</p><div class="jumlah besar"><span>Sisa utang</span><span class="angka">${rp(g.utang)}</span></div>
    <div class="aksi" style="justify-content:flex-start;margin:0 0 1rem">${g.utang > 0 && h`<button class="t utama" id="bayar">Catat pembayaran</button>${arah === 'piutang' && h`<button class="t" id="tagih">Tagih lewat WA</button>`}`}<button class="t" id="ubah">Ubah data</button>${admin() && !g.utang && h`<button class="t bahaya" id="hapus">Hapus</button>`}</div>
    ${g.tagihan.length > 0 && h`<h2>Belum lunas (${g.tagihan.length})</h2><div class="tabel"><table><thead><tr><th>Tanggal</th><th>Nota</th><th class="k">Total</th><th class="k">Sisa</th></tr></thead><tbody>${g.tagihan.map(baris)}</tbody></table></div><br>`}
    ${g.bayar.length > 0 && h`<h2>Pembayaran</h2><div class="tabel"><table><tbody>${g.bayar.map(b => h`<tr><td>${tgl(b.waktu)} <span class="redup">${jam(b.waktu)}</span><div class="kecil redup">${METODE[b.metode]} ${b.catatan}</div></td><td class="k"><b>${n(b.jumlah)}</b></td>${admin() && h`<td class="k"><button class="tautan merah" data-hb="${b.id}">Hapus</button></td>`}</tr>`)}</tbody></table></div><br>`}
    ${g.lunas.length > 0 && h`<h2>Sudah lunas (terbaru)</h2><div class="tabel"><table><tbody>${g.lunas.map(baris)}</tbody></table></div>`}`, true);
  $('#ubah', d).onclick = () => formPihak(arah, g, ulang);
  if ($('#hapus', d)) $('#hapus', d).onclick = () => formDialog(`Hapus ${g.nama}?`, h`<p>Nama hilang dari daftar. Nota lama tidak berubah.</p>`, async () => { await api('hapus-pihak', { arah, id: g.id }); d.close(); await segarkan(); halPihak(arah); }, 'Hapus');
  if ($('#tagih', d)) $('#tagih', d).onclick = e => S.setelan.fonnte && admin() ? aksi(e.target, () => kirimWa('tagihan', g.id), $('.salah', d)) : wa(g.hp, `Yth. ${g.nama},\n\nKami dari ${S.setelan.toko}. Sisa pembayaran pakan yang tercatat sebesar ${rp(g.utang)} dari ${g.tagihan.length} nota.\n\nMohon konfirmasinya. Terima kasih.`);
  if ($('#bayar', d)) $('#bayar', d).onclick = () => { const klien = acak();
    formDialog(`Pembayaran ${g.nama}`, h`<p>Sisa utang <b>${rp(g.utang)}</b></p><label>Untuk nota<select name="dok_id"><option value="">Mulai dari nota paling lama</option>${g.tagihan.map(j => h`<option value="${j.id}">${j.nomor}, ${tgl(j.waktu)}, sisa ${n(j.sisa)}</option>`)}</select></label><label>Jumlah<input name="jumlah" data-uang required></label>${pilihMetode()}<label>Catatan<input name="catatan"></label>`,
      async f => { await api('bayar', { ...f, jumlah: uang(f.jumlah), arah, pihak_id: g.id, klien_id: klien }); kabar('Pembayaran dicatat.'); await ulang(); }, 'Simpan pembayaran'); };
  d.onclick = e => {
    const b = e.target.dataset;
    if (b.n && $('.besar', d)) aksi(null, async () => arah === 'piutang' ? lihatNota(await api('nota', undefined, { id: b.n })) : lihatBeli(await api('beli', undefined, { id: b.n })));
    if (b.hb) formDialog('Hapus pembayaran ini?', h`<p>Sisa utang akan bertambah kembali.</p>`, async () => { await api('hapus-bayar', { id: b.hb }); await ulang(); }, 'Hapus');
  };
}

/* ---------- pembelian ---------- */
async function halBeli() {
  const m = utama(), isiTabel = async () => {
    const r = await api('daftar-beli', undefined, R.beli);
    isi($('#daftar', m), r.length ? h`<table><thead><tr><th>Tanggal</th><th>Nomor</th><th>Pemasok</th><th class="k">Total</th><th>Status</th></tr></thead><tbody>${r.map(j => h`<tr class="klik ${j.batal ? 'coret' : ''}" data-id="${j.id}"><td>${tgl(j.waktu)}</td><td><button class="tautan">${j.nomor}</button><div class="kecil redup">${j.faktur}</div></td><td>${j.pemasok}</td><td class="k">${n(j.total)}</td><td>${status(j)}</td></tr>`)}</tbody></table>` : kosong('Tidak ada pembelian pada tanggal ini.'));
  };
  const [rt, pasang] = rentang('beli', 30, isiTabel);
  isi(m, h`<div class="kepala"><h1>Pembelian</h1>${rt}<button class="t utama" id="baru">Catat pembelian</button></div><div class="tabel" id="daftar"></div>`);
  pasang(m); $('#baru', m).onclick = formBeli;
  $('#daftar', m).onclick = e => { const b = e.target.closest('[data-id]'); if (b) aksi(null, async () => lihatBeli(await api('beli', undefined, { id: b.dataset.id }))); };
  await isiTabel();
}
function lihatBeli(j) {
  const d = dialog('Pembelian ' + j.nomor, h`<p>${tgl(j.waktu)} dari <b>${j.pemasok}</b>${j.faktur && `, faktur ${j.faktur}`}<br><span class="redup">${j.catatan}</span></p>${j.batal_alasan && h`<p class="merah">Dibatalkan: ${j.batal_alasan}</p>`}
    ${j.item.length ? h`<div class="tabel"><table><tbody>${j.item.map(i => h`<tr><td>${i.nama}<div class="kecil redup">${n(i.qty)} ${i.satuan} × ${n(i.harga)}</div></td><td class="k">${n(i.jumlah)}</td></tr>`)}</tbody></table></div>` : h`<p class="redup">Rincian barang tidak ada di data Accurate.</p>`}
    <div class="jumlah besar"><span>Total</span><span class="angka">${rp(j.total)}</span></div><div class="jumlah"><span>Belum dibayar</span><span>${rp(j.sisa)}</span></div>
    <div class="aksi">${admin() && !j.batal && h`<button class="t bahaya" id="batal">Batalkan</button>`}</div>`);
  if ($('#batal', d)) $('#batal', d).onclick = () => formBatal('hutang', j);
}
function formBeli() {
  const klien = acak(), item = [], satuan = S.produk.flatMap(p => p.satuan_jual.map(s => ({ p, s, t: `${p.nama} / ${s.nama}` })));
  const d = formDialog('Catat pembelian', h`<div class="dua"><label>Pemasok<select name="pemasok_id" required><option value="">Pilih pemasok</option>${S.pemasok.map(x => h`<option value="${x.id}">${x.nama}</option>`)}</select></label><label>Nomor faktur pemasok<input name="faktur"></label></div>
    <label>Tambah barang<input id="tb" list="dsat" placeholder="Ketik nama barang lalu pilih satuannya" autocomplete="off"></label><datalist id="dsat">${satuan.map(x => h`<option value="${x.t}">`)}</datalist>
    <div id="isi"></div><div class="jumlah besar"><span>Total</span><span class="angka" id="tt"></span></div>
    <div class="dua"><label>Dibayar sekarang<input name="dibayar" data-uang placeholder="0, sisanya jadi utang"></label>${pilihMetode()}</div><label>Catatan<input name="catatan" placeholder="Misalnya nomor polisi truk"></label>`,
  async f => { const r = await api('beli', { ...f, dibayar: uang(f.dibayar), klien_id: klien, item: item.map(i => ({ satuan_id: i.s.id, qty: i.qty, harga: i.harga })) }); await segarkan(); await halBeli(); lihatBeli(r); kabar('Pembelian disimpan, stok bertambah.'); }, 'Simpan pembelian', true);
  const tot = () => { $('#tt', d).textContent = rp(item.reduce((a, i) => a + Math.round(i.qty * i.harga), 0)); $$('[data-i]', d).forEach(b => $('[data-j]', b).textContent = n(Math.round(item[b.dataset.i].qty * item[b.dataset.i].harga))); };
  const g = () => {
    isi($('#isi', d), item.map((i, x) => h`<div class="baris" data-i="${x}"><div class="atas"><span>${i.p.nama}</span><button type="button" class="silang" aria-label="Hapus">×</button></div><div class="isi"><input data-q inputmode="decimal" aria-label="Jumlah" value="${String(i.qty).replace('.', ',')}"><span class="kecil">${i.s.nama} ×</span><input data-h data-uang aria-label="Harga beli per ${i.s.nama}" value="${i.harga || ''}"><span class="angka tebal" data-j></span></div></div>`));
    formatUang($('#isi', d));
    $$('.baris', d).forEach(b => { const i = item[b.dataset.i]; $('[data-q]', b).oninput = e => { i.qty = qty(e.target.value); tot(); }; $('[data-h]', b).addEventListener('input', e => { i.harga = uang(e.target.value); tot(); }); $('.silang', b).onclick = () => { item.splice(b.dataset.i, 1); g(); }; });
    tot();
  };
  $('#tb', d).oninput = e => { const x = satuan.find(x => x.t === e.target.value); if (x) { item.push({ ...x, qty: 1, harga: Math.round(x.p.modal * x.s.isi) }); e.target.value = ''; g(); $$('[data-q]', d).at(-1).select(); } };
  $('#tb', d).onkeydown = e => { if (e.key === 'Enter') e.preventDefault(); };
  g();
}

/* ---------- biaya ---------- */
/** Pindah antara Biaya dan submenunya; tidak tampil kalau penggunanya hanya punya salah satu. */
const tabBiaya = k => bisa('biaya') && bisa('struk') && h`<nav class="pilih tabhal" aria-label="Bagian Biaya"><a href="#/biaya" ${k === 'biaya' && h`aria-current="page"`}>Daftar biaya</a><a href="#/struk" ${k === 'struk' && h`aria-current="page"`}>Scan struk <b class="cacah" data-cacah="struk">${S.cacah.struk || ''}</b></a></nav>`;
const JENIS_BIAYA = ['Gaji', 'Bongkar muat', 'BBM dan transportasi', 'Listrik dan air', 'Internet dan pulsa', 'Sewa tempat', 'Servis kendaraan', 'Perlengkapan toko', 'Konsumsi', 'Pajak dan iuran', 'Lain-lain'];
let katBiaya = '';
async function halBiaya() {
  const m = utama();
  let r;
  const g = () => {
    const kel = {};
    r.baris.forEach(b => kel[b.kategori] = (kel[b.kategori] || 0) + b.jumlah);
    if (!kel[katBiaya]) katBiaya = '';
    const x = r.baris.filter(b => !katBiaya || b.kategori === katBiaya);
    isi($('#isi', m), h`<p>Total biaya: <b>${rp(x.reduce((a, b) => a + b.jumlah, 0))}</b></p>
      ${r.baris.length > 0 && h`<div class="pilih" style="margin-bottom:.8rem">${[['', 'Semua'], ...Object.entries(kel).sort((a, b) => b[1] - a[1]).map(([k, v]) => [k, `${k} ${n(v)}`])].map(([k, t]) => h`<button data-kat="${k}" aria-pressed="${k === katBiaya}">${t}</button>`)}</div>`}
      <div class="tabel">${x.length ? h`<table><thead><tr><th>Tanggal</th><th>Biaya</th><th class="sembunyi-hp">Cara bayar</th><th class="k">Jumlah</th><th></th></tr></thead><tbody>${x.map(b => h`<tr><td>${tgl(b.waktu)}</td><td><b>${b.kategori}</b>${b.penerima && `, ${b.penerima}`}<div class="kecil redup">${b.catatan}${b.struk && h` <a href="api.php?r=foto-struk&id=${b.struk}" target="_blank" rel="noopener">Foto struk</a>`}</div></td><td class="sembunyi-hp">${METODE[b.metode]}</td><td class="k">${n(b.jumlah)}</td><td class="k"><button class="tautan" data-u="${b.id}">Ubah</button></td></tr>`)}</tbody></table>` : kosong('Belum ada biaya pada tanggal ini.')}</div>`);
  };
  const muat = async () => { r = await api('biaya', undefined, R.biaya); g(); };
  const [rt, pasang] = rentang('biaya', new Date().getDate() - 1, muat);
  isi(m, h`<div class="kepala"><h1>Biaya</h1>${rt}<button class="t" id="gaji">Catat gaji</button><button class="t utama" id="baru">Catat biaya</button></div>${tabBiaya('biaya')}<div id="isi"><p class="muat">Memuat…</p></div>`);
  pasang(m);
  const form = (b = {}) => {
    const klien = acak(), d = formDialog(b.id ? 'Ubah biaya' : b.kategori === 'Gaji' ? 'Catat gaji' : 'Catat biaya', h`<div class="dua"><label>Jenis biaya<input name="kategori" list="djb" required autocomplete="off" placeholder="Pilih atau ketik sendiri" value="${b.kategori}"></label><label>Tanggal<input type="date" name="tanggal" required max="${iso(new Date())}" value="${b.waktu?.slice(0, 10) || iso(new Date())}"></label></div>
      <datalist id="djb">${[...new Set([...JENIS_BIAYA, ...r.kategori])].map(k => h`<option value="${k}">`)}</datalist>
      <label><span id="lp"></span><input name="penerima" list="dpn" autocomplete="off" value="${b.penerima}"></label><datalist id="dpn"></datalist>
      <div class="dua"><label>Jumlah<input name="jumlah" data-uang required value="${b.jumlah}"></label>${pilihMetode()}</div><label>Catatan<input name="catatan" value="${b.catatan}" placeholder="Misalnya gaji bulan Januari"></label>${b.struk && h`<div class="dokumen"><b>Dokumen pendukung</b><a href="api.php?r=foto-struk&id=${b.struk}" target="_blank" rel="noopener"><img src="api.php?r=foto-struk&id=${b.struk}" alt="Foto struk, ketuk untuk memperbesar"></a></div>`}
      ${b.id && admin() && h`<button type="button" class="tautan merah" id="hapus">Hapus biaya ini</button>`}`,
    async f => { await api('biaya', { ...f, id: b.id, jumlah: uang(f.jumlah), klien_id: klien }); d.close(); kabar('Biaya disimpan.'); await muat(); });
    const f = $('form', d).elements;
    if (b.metode) f.metode.value = b.metode;
    const ganti = () => {
      const gaji = f.kategori.value.trim().toLowerCase() === 'gaji';
      $('#lp', d).textContent = gaji ? 'Nama karyawan' : 'Dibayarkan ke (boleh kosong)'; f.penerima.required = gaji;
      isi($('#dpn', d), r.penerima.filter(p => p.kategori.toLowerCase() === f.kategori.value.trim().toLowerCase()).map(p => h`<option value="${p.penerima}">${n(p.jumlah)}</option>`));
    };
    f.kategori.addEventListener('input', ganti); ganti();
    // Nama yang pernah dibayar: isi jumlah terakhirnya, tetap bisa diubah.
    f.penerima.addEventListener('change', () => { const p = r.penerima.find(p => p.penerima === f.penerima.value && p.kategori.toLowerCase() === f.kategori.value.trim().toLowerCase()); if (p && !f.jumlah.value) f.jumlah.value = n(p.jumlah); });
    if (b.kategori === 'Gaji' && !b.id) f.penerima.focus();
    if ($('#hapus', d)) $('#hapus', d).onclick = () => formDialog('Hapus biaya ini?', h`<p>${b.kategori} ${b.penerima} sebesar ${rp(b.jumlah)}, ${tgl(b.waktu)}.</p>`, async () => { await api('hapus-biaya', { id: b.id }); d.close(); kabar('Biaya dihapus.'); await muat(); }, 'Hapus');
  };
  $('#baru', m).onclick = () => r && form();
  $('#gaji', m).onclick = () => r && form({ kategori: 'Gaji' });
  $('#isi', m).onclick = e => { const { u, kat } = e.target.dataset; if (u) form(r.baris.find(b => b.id == u)); else if (kat !== undefined) { katBiaya = kat; g(); } };
  await muat();
}

/* ---------- log AI ---------- */
const KERJA_AI = { pajak: 'Cek faktur pajak', struk: 'Baca struk', pesanan: 'Baca pesanan WA', lain: 'Lainnya' }, JENDELA = { Session: 'Jatah per 5 jam', Weekly: 'Jatah mingguan' };
const lamanya = d => d < 60 ? `${d} detik` : `${Math.floor(d / 60)} menit ${d % 60} detik`;
async function halLog() {
  const m = utama(); let r; const buka = new Set();
  const g = () => {
    const t = r.total, j = r.jatah;
    isi($('#isi', m), h`<p role="status">${!r.ada ? 'Hermes belum disambungkan. Buat kuncinya di Pengaturan.' : !r.hadir ? h`<span class="cap batal">Tidak tersambung</span> Periksa server Hermes.` : r.sibuk ? h`<span class="cap utang">Sedang bekerja</span>` : h`<span class="cap ok">Tersambung</span> Menunggu pekerjaan.`}</p>
      <div class="angka4"><div>Token di rentang tanggal<b class="angka">${n(t.token)}</b><span class="kecil">${n(t.kali)} pekerjaan${t.gagal > 0 && `, ${n(t.gagal)} gagal`}</span></div><div>Token hari ini<b class="angka">${n(r.hari.token)}</b><span class="kecil">${n(r.hari.kali)} pekerjaan</span></div>
      ${(j?.jendela || []).map(w => { const lewat = w.pulih && new Date(w.pulih.replace(' ', 'T')) < new Date(); return h`<div>${JENDELA[w.nama] || w.nama} ChatGPT<b>${lewat ? 'Sudah penuh lagi' : `${n(w.persen)}% terpakai`}</b><meter min="0" max="100" high="80" value="${lewat ? 0 : w.persen}" aria-label="${JENDELA[w.nama] || w.nama}"></meter><span class="kecil">${w.pulih && !lewat ? `Penuh lagi ${tgl(w.pulih)} ${jam(w.pulih)}` : ''}</span></div>`; })}</div>
      ${j && h`<p class="kecil redup">Jatah langganan ChatGPT dicek ${tgl(j.waktu)} ${jam(j.waktu)}, diperbarui tiap jam dan setelah ada pekerjaan.</p>`}
      ${t.token > 0 && h`<section class="kotak"><h2>Rincian token</h2>${r.jenis.map(x => h`<div class="jumlah"><span>${KERJA_AI[x.jenis]} <span class="redup">${n(x.kali)} kali</span></span><span class="angka">${n(x.token)}</span></div>`)}<p class="kecil redup">Dibaca baru ${n(t.masuk)}, dibaca ulang dari cache ${n(t.cache)}, ditulis AI ${n(t.keluar)}. Pemakaian ini termasuk langganan ChatGPT, jadi tidak ditagih per token.</p></section>`}
      <h2>Log pekerjaan</h2><div class="tabel">${r.baris.length ? h`<table><thead><tr><th>Waktu</th><th>Pekerjaan</th><th class="k">Token</th></tr></thead><tbody>${r.baris.map(b => h`<tr><td>${tgl(b.waktu)}<div class="kecil redup">${jam(b.waktu)}</div></td><td><b>${KERJA_AI[b.jenis]}</b> <span class="cap ${b.ok ? 'ok' : 'batal'}">${b.ok ? 'Selesai' : 'Gagal'}</span><div class="kecil redup">${lamanya(b.lama)}${b.model && `, ${b.model}`}</div><details class="kecil" data-d="${b.id}" ${buka.has(b.id) ? h`open` : ''}><summary>Rincian</summary><p class="lograpi">${b.pesan}</p>${b.rincian && h`<pre class="lograpi">${b.rincian}</pre>`}<p>Dibaca ${n(b.masuk)}, dari cache ${n(b.cache)}, ditulis ${n(b.keluar)} token dalam ${n(b.panggilan)} panggilan AI.</p></details></td><td class="k">${b.masuk + b.cache + b.keluar > 0 ? n(b.masuk + b.cache + b.keluar) : h`<span class="redup">tidak tercatat</span>`}</td></tr>`)}</tbody></table>` : kosong('Belum ada pekerjaan AI pada tanggal ini.')}</div>${r.baris.length >= 300 && h`<p class="kecil redup">Hanya 300 pekerjaan terbaru yang ditampilkan. Persempit tanggalnya untuk melihat yang lain.</p>`}`);
    $$('details[data-d]', m).forEach(d => d.ontoggle = () => buka[d.open ? 'add' : 'delete'](+d.dataset.d));
  };
  const muat = async () => { const b = await api('log-agen', undefined, R.log); if (!$('#loghal', m)?.isConnected) return; if (JSON.stringify(b) !== JSON.stringify(r)) { r = b; g(); } };
  const [rt, pasang] = rentang('log', 29, muat);
  isi(m, h`<div class="kepala" id="loghal"><h1>Log AI</h1>${rt}</div><div id="isi"><p class="muat">Memuat…</p></div>`);
  pasang(m); await muat();
  const ulang = async () => { if (!$('#loghal', m)?.isConnected || !S.saya) return; if (!document.hidden) await muat().catch(() => {}); setTimeout(ulang, 15000); };
  setTimeout(ulang, 15000);
}

/* ---------- scan struk ---------- */
/** Diperkecil di HP supaya cepat terkirim; bentuk asli dipertahankan karena struk sering panjang. */
async function kecilkanStruk(berkas) {
  let g; try { g = await createImageBitmap(berkas, { imageOrientation: 'from-image' }); } catch { throw new Error(`${berkas.name || 'Foto'} tidak terbaca. Pakai foto JPG atau PNG.`); }
  const s = Math.min(1, 1800 / Math.max(g.width, g.height)), c = document.createElement('canvas'), k = c.getContext('2d');
  c.width = Math.max(1, Math.round(g.width * s)); c.height = Math.max(1, Math.round(g.height * s));
  k.fillStyle = '#fff'; k.fillRect(0, 0, c.width, c.height); k.drawImage(g, 0, 0, c.width, c.height); g.close();
  for (const q of [.72, .5, .3]) { const d = c.toDataURL('image/jpeg', q); if (d.length < 1.9e6) return d; }
  throw new Error('Foto terlalu besar.');
}
const fotoStruk = s => `api.php?r=foto-struk&id=${s.id}&t=${s.tanda}`;
const CAP_STRUK = { antri: ['', 'Menunggu dibaca'], dibaca: ['', 'Sedang dibaca AI'], siap: ['utang', 'Perlu persetujuan'], gagal: ['batal', 'Isi sendiri'], setuju: ['ok', 'Disetujui'], tolak: ['batal', 'Ditolak'] };
async function halStruk() {
  const m = utama(); let r, menunggu = false;
  const sibuk = () => r.menunggu.some(s => ['antri', 'dibaca'].includes(s.status));
  const cap = s => h`<span class="cap ${CAP_STRUK[s.status][0]}">${CAP_STRUK[s.status][1]}</span>`;
  const ringkas = s => s.jumlah || s.toko ? h`<b>${s.jumlah ? rp(s.jumlah) : 'Jumlah belum terbaca'}</b><div>${[s.toko, s.kategori].filter(Boolean).join(', ')}</div><div class="kecil redup">${s.tanggal ? tgl(s.tanggal) : 'Tanggal belum terbaca'}</div>` : '';
  const g = () => {
    tulisCacah({ ...S.cacah, struk: r.menunggu.length });
    isi($('#isi', m), h`${!r.hadir && h`<p class="awas">${r.ada ? 'Hermes sedang tidak tersambung. Foto tetap tersimpan dan dibaca setelah tersambung.' : 'Hermes belum disambungkan, jadi foto belum bisa dibaca otomatis.'} Struk tetap bisa diisi sendiri.</p>`}
      <h2>Menunggu persetujuan</h2>${r.menunggu.length ? h`<div class="struks">${r.menunggu.map(s => h`<button type="button" class="kartustruk" data-id="${s.id}"><img src="${fotoStruk(s)}" alt="" loading="lazy"><span>${cap(s)}${ringkas(s)}${s.mirip && h`<div class="kecil merah">Mungkin dobel dengan ${s.mirip}</div>`}${s.status === 'gagal' && h`<div class="kecil">${s.pesan}</div>`}<div class="kecil redup">Dikirim ${s.pengirim}, ${tgl(s.waktu)} ${jam(s.waktu)}</div></span></button>`)}</div>` : kosong('Tidak ada struk yang menunggu.')}
      ${r.selesai.length > 0 && h`<h2 style="margin-top:1.4rem">Sudah diputuskan</h2><div class="tabel"><table><thead><tr><th>Struk</th><th>Keputusan</th><th class="k">Jumlah</th></tr></thead><tbody>${r.selesai.map(s => h`<tr><td><b>${s.toko || s.kategori || 'Struk'}</b><div class="kecil redup">${[s.tanggal && tgl(s.tanggal), s.toko && s.kategori].filter(Boolean).join(', ')}</div><a class="kecil" href="${fotoStruk(s)}" target="_blank" rel="noopener">Lihat foto</a></td><td>${cap(s)}<div class="kecil redup">${s.pemutus}, ${tgl(s.putus_waktu)} ${jam(s.putus_waktu)}</div>${s.status === 'tolak' && s.pesan && h`<div class="kecil">${s.pesan}</div>`}${s.status === 'setuju' && !s.biaya_id && h`<div class="kecil merah">Biayanya sudah dihapus</div>`}</td><td class="k">${s.jumlah ? n(s.jumlah) : ''}</td></tr>`)}</tbody></table></div>`}`);
  };
  const muat = async () => { r = await api('struk'); if (!$('#berkasstruk', m)?.isConnected) return; g(); pantau(); };
  const pantau = async () => {
    if (menunggu) return; menunggu = true;
    try { while (sibuk()) { await new Promise(s => setTimeout(s, 4000)); if (!$('#berkasstruk', m)?.isConnected || !S.saya) return; try { const b = await api('struk'); if (JSON.stringify(b) !== JSON.stringify(r)) { r = b; g(); } } catch { } } } finally { menunggu = false; }
  };
  const periksa = s => {
    const baca = ['antri', 'dibaca'].includes(s.status), d = formDialog('Periksa struk', h`<div class="periksa"><a href="${fotoStruk(s)}" target="_blank" rel="noopener" title="Buka ukuran penuh"><img src="${fotoStruk(s)}" alt="Foto struk, ketuk untuk memperbesar"></a><div>
      <p class="${s.status === 'siap' && s.yakin === 'tinggi' ? 'redup' : 'awas'}">${baca ? 'AI belum selesai membaca struk ini. Tunggu sebentar, atau isi sendiri.' : s.status === 'gagal' ? `AI tidak berhasil membaca. ${s.pesan} Isi sendiri dari fotonya.` : s.yakin === 'tinggi' ? 'Diisi AI dari foto. Cocokkan dulu sebelum menyetujui.' : 'AI kurang yakin dengan hasil bacanya. Cocokkan tiap isian dengan fotonya.'}</p>
      <label>Jenis biaya<select name="kategori" required><option value="">Pilih jenis biaya</option>${r.jenis.map(k => h`<option value="${k}" ${k === s.kategori ? h`selected` : ''}>${k}</option>`)}</select></label>
      <div class="dua"><label>Tanggal struk<input type="date" name="tanggal" required max="${iso(new Date())}" value="${s.tanggal}"></label><label>Jumlah<input name="jumlah" data-uang required value="${s.jumlah || ''}"></label></div>
      <label>Dibayarkan ke<input name="toko" maxlength="100" autocomplete="off" value="${s.toko}"></label>${pilihMetode()}<label>Catatan<input name="catatan" maxlength="200" value="${s.catatan}"></label>
      <label class="cek" id="bukandobel" ${!s.mirip && h`hidden`}><input type="checkbox" name="tetap" value="1">Bukan struk dobel</label>${s.mirip && h`<p class="kecil merah">Sudah ada biaya ${s.mirip} dengan tanggal dan jumlah yang sama.</p>`}
      <div class="baris-aksi">${s.status === 'gagal' && r.hadir && h`<button type="button" class="tautan" id="ulang">Baca ulang dengan AI</button>`}<button type="button" class="tautan merah" id="tolak">Tolak struk ini</button></div></div></div>`,
    async f => {
      try { await api('setujui-struk', { ...f, id: s.id, jumlah: uang(f.jumlah) }); } catch (e) { if (e.message.startsWith('Mungkin dobel')) $('#bukandobel', d).hidden = false; throw e; }
      d.close(); kabar('Struk disetujui dan masuk ke Biaya.'); await muat();
    }, 'Setujui', true);
    if (s.metode) $('[name=metode]', d).value = s.metode;
    if ($('#ulang', d)) $('#ulang', d).onclick = e => aksi(e.target, async () => { await api('ulang-struk', { id: s.id }); d.close(); await muat(); }, $('.salah', d));
    $('#tolak', d).onclick = () => formDialog('Tolak struk ini?', h`<p>Struk tidak dicatat sebagai biaya. Fotonya tetap tersimpan di daftar Sudah diputuskan.</p><label>Alasan (boleh kosong)<input name="alasan" maxlength="200"></label>`, async f => { await api('tolak-struk', { ...f, id: s.id }); $('#dialog').close(); kabar('Struk ditolak.'); await muat(); }, 'Tolak');
  };
  isi(m, h`<div class="kepala"><h1>Scan struk</h1><label class="t utama" for="berkasstruk" id="labelstruk">Foto struk</label><input type="file" id="berkasstruk" accept="image/*" multiple class="samar"></div>${tabBiaya('struk')}<p class="redup">Foto struk dibaca AI (ChatGPT), lalu diperiksa di sini. Baru masuk ke Biaya setelah disetujui.</p><div class="salah" role="alert"></div><div id="isi"><p class="muat">Memuat…</p></div>`);
  $('#berkasstruk', m).onchange = async e => {
    const berkas = [...e.target.files], lb = $('#labelstruk', m), salah = $('.salah', m), gagal = []; let jadi = 0; if (!berkas.length) return;
    e.target.disabled = true; salah.textContent = '';
    for (const [i, x] of berkas.entries()) { lb.textContent = berkas.length > 1 ? `Mengirim ${i + 1} dari ${berkas.length}…` : 'Mengirim…'; try { await api('struk', { foto: await kecilkanStruk(x) }); jadi++; } catch (y) { gagal.push(y.message); } }
    e.target.value = ''; e.target.disabled = false; lb.textContent = 'Foto struk';
    salah.textContent = gagal.join(' '); if (jadi) kabar(`${jadi} struk terkirim.`); aksi(null, muat);
  };
  $('#isi', m).onclick = e => { const b = e.target.closest('[data-id]'); if (b) periksa(r.menunggu.find(s => s.id == b.dataset.id)); };
  await muat();
}

/* ---------- dashboard ---------- */
/** Batang omzet per hari atau bulan; tanggal tanpa nota tetap tampil sebagai nol. */
function grafikOmzet(r, rg) {
  const nmT = t => r.bulanan ? new Date(t + '-01T00:00').toLocaleDateString('id-ID', { month: 'short', year: '2-digit' }) : new Date(t + 'T00:00').toLocaleDateString('id-ID', { day: 'numeric', month: 'short' });
  const peta = Object.fromEntries(r.deret.map(x => [x.tgl, x])), deret = [];
  for (let d = new Date(rg.dari + 'T00:00'); iso(d) <= rg.sampai; d.setDate(d.getDate() + 1)) { const t = iso(d).slice(0, r.bulanan ? 7 : 10); if (deret.at(-1)?.tgl !== t) deret.push(peta[t] || { tgl: t, nota: 0, omzet: 0 }); }
  const mx = Math.max(1, ...deret.map(x => x.omzet)), lompat = Math.ceil(deret.length / 7);
  return { deret, html: h`<div class="petunjuk redup" id="tip">Sentuh batang untuk melihat angkanya. Tertinggi ${rp(mx === 1 ? 0 : mx)}.</div><div class="grafik">${deret.map((x, i) => h`<button class="btg" data-x="${i}" aria-label="${nmT(x.tgl)}: ${rp(x.omzet)}"><i style="height:${x.omzet / mx * 100}%"></i></button>`)}</div><div class="sumbu" aria-hidden="true">${deret.map((x, i) => h`<span>${i % lompat ? '' : nmT(x.tgl)}</span>`)}</div>
    <details style="margin-top:12px"><summary>Lihat sebagai tabel</summary><table><tbody>${deret.filter(x => x.nota).map(x => h`<tr><td>${nmT(x.tgl)}</td><td class="k">${n(x.nota)} <span class="redup">nota</span></td><td class="k">${n(x.omzet)}</td></tr>`)}</tbody></table></details>`,
  pasang: m => $$('.btg', m).forEach(b => { b.onmouseenter = b.onfocus = b.onclick = () => { const x = deret[b.dataset.x]; isi($('#tip', m), h`<b>${nmT(x.tgl)}</b>: ${rp(x.omzet)} dari ${n(x.nota)} nota`); }; }) };
}
/** Laba kotor: data Accurate memakai margin buku lama (dengan stok); nota baru = penjualan - modal barang yang terjual. */
function ketLaba(r) {
  const lama = r.omzet_lama > 0 || r.beli_lama > 0, baru = r.laba_dasar > 0, tanpaModal = r.omzet - r.omzet_lama - r.laba_dasar > 1, b = r.buku_lama, sementara = lama && (b.stok_awal === null || !b.stok_akhir_diisi);
  return { ada: lama || baru, lama, baru, tanpaModal, sementara, teks: !lama && !baru ? 'Belum ada penjualan atau pembelian' : lama ? `${sementara ? 'Sementara, stok' : 'Stok'} ikut dihitung. Tanpa stok: ${rp(r.laba_tanpa_stok)}` : `${persen(r.laba_baru / r.laba_dasar)} dari omzet${tanpaModal ? ' yang modalnya tercatat' : ''}` };
}
const persen = v => new Intl.NumberFormat('id-ID', { style: 'percent', maximumFractionDigits: 1 }).format(v);
function rincianLaba(r) {
  const k = ketLaba(r), b = r.buku_lama, brs = (t, v, c) => h`<div class="jumlah ${c}"><span>${t}</span><span class="angka ${v < 0 && c ? 'merah' : ''}">${typeof v === 'number' ? rp(v) : v}</span></div>`;
  return h`<section class="kotak"><h2>Hitungan laba kotor</h2>${!k.ada ? h`<p class="redup">${k.teks}.</p>` : h`
    ${k.sementara && h`<p class="awas">Angka ini sementara. ${b.stok_awal === null ? 'Nilai stok awal belum diisi, jadi dihitung nol dan laba terlihat terlalu besar. ' : ''}${b.stok_akhir_diisi ? '' : 'Stok akhir masih memakai catatan Accurate.'}</p>`}
    ${k.lama && h`<p class="kecil redup">Seluruh data Accurate, ${tgl(b.dari)} sampai ${tgl(b.sampai)}</p>${brs('Penjualan', b.omzet)}${brs('Stok awal', b.stok_awal === null ? 'belum diisi' : b.stok_awal)}${brs('Ditambah pembelian', b.beli)}${brs('Dikurangi stok akhir', b.stok_akhir)}${brs('Modal barang yang terjual', b.modal)}${brs('Margin', persen(b.margin))}
      ${admin() && h`<p style="margin:10px 0"><button class="t sm" id="stoklama">Ubah nilai stok</button></p>`}<p class="kecil redup">Pada tanggal yang dipilih</p>${brs(`Laba data Accurate, ${persen(b.margin)} dari ${rp(r.omzet_lama)}`, r.laba_lama)}`}
    ${k.baru && h`${brs('Penjualan di aplikasi ini', r.laba_dasar)}${brs('Modal barang yang terjual', r.laba_dasar - r.laba_baru)}`}
    ${brs('Laba kotor', r.laba, 'tebal')}${k.lama && brs('Tanpa menghitung stok', r.laba_tanpa_stok)}
    ${k.tanpaModal && h`<p class="kecil redup">Penjualan barang yang modalnya belum diisi tidak ikut dihitung.</p>`}`}</section>`;
}
function formStokLama(b, nilaiKini, lalu) {
  const d = formDialog('Nilai stok data Accurate', h`<p>Dipakai untuk menghitung laba kotor data lama. Stok barang di kasir tidak berubah.</p><label>Nilai stok awal, sebelum ${tgl(b.dari)}<input name="stok_awal" data-uang value="${b.stok_awal === null ? '' : b.stok_awal || '0'}" placeholder="Belum diisi"></label><label>Nilai stok akhir, per ${tgl(b.sampai)} (nilai stok di aplikasi sekarang ${rp(nilaiKini)})<input name="stok_akhir" data-uang value="${b.stok_akhir_diisi ? b.stok_akhir || '0' : ''}" placeholder="Catatan Accurate: ${n(b.stok_akhir)}"></label><p class="kecil redup">Isi dalam rupiah. Kosongkan stok akhir untuk memakai catatan Accurate.</p>`,
    async f => { const a = s => s.replace(/\D/g, ''); await api('stok-lama', { stok_awal: a(f.stok_awal), stok_akhir: a(f.stok_akhir) }); d.close(); kabar('Nilai stok disimpan.'); await lalu(); });
}
const singkat = v => { const a = Math.abs(v), [b, s] = a >= 1e9 ? [1e9, ' M'] : a >= 1e6 ? [1e6, ' jt'] : [1, '']; return 'Rp ' + new Intl.NumberFormat('id-ID', { maximumFractionDigits: a >= 1e6 ? 1 : 0 }).format(v / b) + s; };
function donat(r) {
  const atas = r.pelanggan.slice(0, 4).map((x, i) => ({ nama: x.nama, v: x.omzet, w: `var(--s${i + 1})` })), sisa = r.omzet - atas.reduce((a, x) => a + x.v, 0);
  if (sisa > 0) atas.push({ nama: 'Pelanggan lain', v: sisa, w: 'var(--s0)' });
  if (!r.omzet) return h`<p class="redup">Belum ada penjualan pada tanggal ini.</p>`;
  const K2 = 2 * Math.PI * 50, sela = atas.length > 1 ? 2 : 0; let dari = 0;
  return h`<svg class="donat" viewBox="0 0 120 120" role="img" aria-label="Pembagian omzet menurut pelanggan">${atas.map(x => { const p = x.v / r.omzet * K2, o = dari; dari += p; return h`<circle cx="60" cy="60" r="50" style="stroke:${x.w}" stroke-dasharray="${Math.max(.6, p - sela)} ${K2}" stroke-dashoffset="${-o}" transform="rotate(-90 60 60)"><title>${x.nama}: ${rp(x.v)}</title></circle>`; })}<text x="60" y="62">${singkat(r.omzet)}</text><text class="kt" x="60" y="75">total omzet</text></svg>
    <div class="legenda">${atas.map(x => h`<div title="${x.nama}: ${rp(x.v)}"><i style="background:${x.w}"></i><span>${x.nama}</span><b class="angka">${persen(x.v / r.omzet)}</b></div>`)}</div>`;
}
let cariStok = '', saringStok = '';
/** Jumlah terjual dalam satuan terbesar dan satuan dasar, misalnya "12 SAK (600 KG)". */
const terjual = x => { const p = S.produk.find(p => p.id === x.id); return p ? stokTeks({ ...p, stok: x.qty }) : `${n(x.qty)} ${x.satuan}`; };
const peringkat = (judul, x, ket, kosongnya) => { const mx = Math.max(1, ...x.map(y => y.omzet)); return h`<section class="kotak"><h2>${judul}</h2>${x.length ? h`<ol class="urut">${x.map(y => h`<li><span class="nm">${y.nama}</span><b class="angka">${rp(y.omzet)}</b><small>${ket(y)}</small><i style="width:${Math.max(0, y.omzet / mx * 100)}%"></i></li>`)}</ol>` : h`<p class="redup">${kosongnya}</p>`}</section>`; };
async function gambarCatatan(el) {
  const [r, a] = await Promise.all([api('catatan'), api('kabar-agen')]);
  isi(el, h`${(a.saran > 0 || a.catatan.length > 0) && h`<section class="kotak catatan ai"><h2>Dari asisten AI</h2>${a.saran > 0 && h`<article><p><b>${n(a.saran)} saran pasangan faktur pajak</b> menunggu keputusan. ${bisa('pajak') ? h`<a href="#/pajak">Periksa di Pajak masukan</a>` : ''}</p></article>`}${a.catatan.map(c => h`<article><p><b>${c.judul}</b> <span class="kecil redup">${tgl(c.waktu)} ${jam(c.waktu)}</span></p><p style="white-space:pre-line">${c.isi}</p><button class="t sm" data-a="${c.id}">Tandai selesai</button></article>`)}</section>`}${r.length ? h`<section class="kotak catatan"><h2>Catatan (${n(r.length)})</h2>${r.map((c, i) => h`<article><p><b>${n(c.faktur.length)} faktur pajak mungkin dobel</b> dari ${c.penjual}. Referensinya sama, ${c.referensi}, dan nilainya sama, ${rp(c.harga)}:</p><ul>${c.faktur.map(f => h`<li><span class="angka">${f.nomor}</span>, ${tgl(f.tanggal + ' 00:00')}</li>`)}</ul><p class="kecil redup">Pastikan ke penjual: faktur dobel, atau dua pengiriman dengan nomor invoice yang keliru.</p><button class="t sm" data-c="${i}">Tandai selesai</button></article>`)}</section>` : ''}`);
  $$('[data-a]', el).forEach(b => b.onclick = () => aksi(b, async () => { await api('selesai-agen', { id: +b.dataset.a }); await gambarCatatan(el); }));
  $$('[data-c]', el).forEach(b => b.onclick = () => formDialog('Tandai selesai?', h`<p>Catatan ini hilang dari dashboard. Fakturnya tidak berubah, dan catatannya bisa ditampilkan lagi dari menu Pajak masukan.</p>`, async () => { await api('catatan', { kunci: r[b.dataset.c].kunci }); $('#dialog').close(); await gambarCatatan(el); }, 'Tandai selesai'));
}
async function halDashboard() {
  const m = utama(), t = new Date(), mundur = (d, x) => new Date(d.getFullYear(), d.getMonth(), d.getDate() - x), j = t.getHours();
  const cepat = { 'Hari ini': [t, t], '7 hari': [mundur(t, 6), t], '30 hari': [mundur(t, 29), t], 'Bulan ini': [new Date(t.getFullYear(), t.getMonth(), 1), t] };
  let urutan = 0;
  const muat = async () => {
    const ke = ++urutan, rg = { ...R.dash }, a = new Date(rg.dari + 'T00:00'), z = new Date(rg.sampai + 'T00:00'), hari = Math.round((z - a) / 864e5) + 1;
    $$('.kepala [data-c]', m).forEach(b => b.setAttribute('aria-pressed', cepat[b.dataset.c].map(iso).join() === rg.dari + ',' + rg.sampai));
    const [r, lalu, nota] = await Promise.all([api('laporan', undefined, rg), api('laporan', undefined, { dari: iso(mundur(a, hari)), sampai: iso(mundur(a, 1)) }), api('daftar-nota', undefined, { ...rg, cari: '' })]);
    if (ke !== urutan) return; // jawaban lama untuk tanggal yang sudah diganti
    const gr = grafikOmzet(r, rg), kl = ketLaba(r), ada = kl.ada;
    const banding = (x, y) => y > 0 ? `${x >= y ? '▲' : '▼'} ${n(Math.round(Math.abs(x - y) / y * 1000) / 10)}% dari ${hari === 1 ? 'hari' : hari + ' hari'} sebelumnya` : 'Belum ada pembanding';
    const mini = k => { const x = gr.deret.slice(-30), mx = Math.max(1, ...x.map(y => y[k])); return h`<div class="mini" aria-hidden="true">${x.map(y => h`<i style="height:${y[k] / mx * 100}%"></i>`)}</div>`; };
    const fisik = S.produk.filter(p => !p.jasa), habis = fisik.filter(p => p.stok <= 0), tipis = fisik.filter(p => p.stok > 0 && p.stok <= p.stok_min), aman = fisik.filter(p => p.stok > 0 && p.stok > p.stok_min);
    const ikonKartu = (ke, ik, w, l, v, s) => h`<a ${bisa(ke) ? h`href="#/${ke}"` : ''}><i style="background:${w}">${ikon(ik)}</i><span><small>${l}</small><b>${v}</b><small>${s}</small></span></a>`, berutang = k => S[k].filter(x => x.utang > 0).length;
    isi($('#isi', m), h`<div class="atas2"><section class="kotak"><h2>Ringkasan penjualan</h2><div class="pokok"><div><span class="redup">Omzet</span><b>${rp(r.omzet)}</b></div><div><span class="redup">Laba kotor${kl.sementara && ' (sementara)'}</span><b class="${r.laba < 0 ? 'merah' : ''}">${ada ? rp(r.laba) : 'Belum ada'}</b></div></div>${gr.html}
        <div class="tiga"><div><span class="redup kecil">Rata-rata per nota</span><b>${rp(r.nota ? r.omzet / r.nota : 0)}</b></div><div><span class="redup kecil">Pembelian</span><b>${rp(r.pembelian)}</b></div><div><span class="redup kecil">Belum lunas</span><b>${rp(r.belum_lunas)}</b></div></div></section>
      <section class="kotak"><h2>Omzet menurut pelanggan</h2>${donat(r)}</section></div>
      <div class="ikon4">${ikonKartu('pelanggan', 'pelanggan', '#2a66b8', 'Utang pelanggan', rp(r.total_piutang), berutang('pelanggan') + ' pelanggan')}${ikonKartu('pemasok', 'pemasok', '#b3471b', 'Utang ke pemasok', rp(r.total_hutang), berutang('pemasok') + ' pemasok')}${ikonKartu('barang', 'barang', '#14794f', 'Nilai stok', rp(r.nilai_stok), 'menurut catatan')}${ikonKartu('biaya', 'biaya', '#6250d6', 'Biaya', rp(r.total_biaya), 'operasional dan gaji')}</div>
      <div class="warna4"><div class="w1"><span class="l">Omzet</span><b>${rp(r.omzet)}</b><small>${banding(r.omzet, lalu.omzet)}</small>${mini('omzet')}</div>
        <div class="w2"><span class="l">Laba kotor</span><b>${ada ? rp(r.laba) : 'Belum ada'}</b><small>${kl.teks}</small></div>
        <div class="w3"><span class="l">Laba setelah biaya</span><b>${ada ? rp(r.laba - r.total_biaya) : 'Belum ada'}</b><small>${kl.tanpaModal ? 'Belum lengkap, sebagian modal tidak tercatat' : kl.sementara ? 'Sementara, mengikuti laba kotor' : 'Laba kotor dikurangi biaya toko'}</small></div>
        <div class="w4"><span class="l">Transaksi</span><b>${n(r.nota)} nota</b><small>${banding(r.nota, lalu.nota)}</small>${mini('nota')}</div></div>
      <div class="atas2 rata">${peringkat('Produk paling laku', r.produk.slice(0, 10), x => `${terjual(x)}, ${n(x.nota)} nota`, r.omzet_lama > 0 ? 'Nota dari Accurate tidak memuat rincian barang. Daftar ini terisi dari penjualan yang dicatat di aplikasi ini.' : 'Belum ada penjualan pada tanggal ini.')}
        ${peringkat('Pelanggan paling banyak pembeliannya', r.pelanggan.filter(x => x.nama !== 'Umum (tanpa nama)').slice(0, 10), x => `${n(x.nota)} nota, ${persen(x.omzet / r.omzet)} dari omzet`, 'Belum ada pembelian pelanggan pada tanggal ini.')}</div>
      <section class="kotak"><div class="kepala" style="margin-bottom:10px"><h2 style="margin:0 auto 0 0">Stok barang <span class="redup">· nilai ${rp(r.nilai_stok)}</span></h2><div class="pilih">${[['', 'Semua', fisik], ['ok', 'Aman', aman], ['utang', 'Menipis', tipis], ['batal', 'Habis', habis]].map(([k, t, x]) => h`<button data-st="${k}">${t} ${n(x.length)}</button>`)}</div><input type="search" id="caristok" placeholder="Cari barang" aria-label="Cari stok barang" style="width:200px" value="${cariStok}"></div><div class="tabel gulung" id="stok"></div></section>
      <section class="kotak"><h2>Penjualan terakhir</h2>${nota.length ? h`<div class="tabel" id="akhir"><table><tbody>${nota.slice(0, 8).map(x => h`<tr class="klik ${x.batal ? 'coret' : ''}" data-id="${x.id}"><td><button class="tautan">${x.pelanggan || 'Umum'}</button><div class="kecil redup">${x.nomor} · ${tgl(x.waktu)} ${jam(x.waktu)}</div></td><td class="k">${n(x.total)}<div>${status(x)}</div></td></tr>`)}</tbody></table></div>` : h`<p class="redup">Belum ada penjualan pada tanggal ini.</p>`}</section>`);
    const gambarStok = () => {
      const jenis = p => p.stok <= 0 ? 'batal' : p.stok <= p.stok_min ? 'utang' : 'ok', nilai = p => Math.max(0, p.stok) * p.modal;
      const x = fisik.filter(p => (!saringStok || jenis(p) === saringStok) && (p.nama + ' ' + (p.kode || '')).toLowerCase().includes(cariStok.toLowerCase())).sort((a, b) => nilai(b) - nilai(a) || a.nama.localeCompare(b.nama));
      $$('[data-st]', m).forEach(b => b.setAttribute('aria-pressed', b.dataset.st === saringStok));
      isi($('#stok', m), x.length ? h`<table><thead><tr><th>Barang</th><th class="k">Stok</th><th class="k">Nilai</th><th class="sembunyi-hp">Status</th></tr></thead><tbody>${x.map(p => h`<tr><td><b>${p.nama}</b><div class="kecil redup">${p.kategori}</div></td><td class="k">${stokTeks(p)}</td><td class="k">${n(Math.round(nilai(p)))}</td><td class="sembunyi-hp"><span class="cap ${jenis(p)}">${{ ok: 'Aman', utang: 'Menipis', batal: 'Habis' }[jenis(p)]}</span></td></tr>`)}</tbody></table>` : kosong('Tidak ada barang yang cocok.'));
    };
    $$('[data-st]', m).forEach(b => b.onclick = () => { saringStok = b.dataset.st; gambarStok(); });
    $('#caristok', m).oninput = e => { cariStok = e.target.value; gambarStok(); };
    gambarStok();
    gr.pasang(m);
    if ($('#akhir', m)) $('#akhir', m).onclick = e => { const b = e.target.closest('[data-id]'); if (b) aksi(null, async () => lihatNota(await api('nota', undefined, { id: b.dataset.id }))); };
  };
  const [rt, pasang] = rentang('dash', 29, muat);
  isi(m, h`<p class="sapa">Selamat ${j < 4 ? 'malam' : j < 11 ? 'pagi' : j < 15 ? 'siang' : j < 18 ? 'sore' : 'malam'}, <b>${S.saya.nama}</b></p><div class="kepala"><h1>Dashboard</h1><div class="pilih">${Object.keys(cepat).map(k => h`<button data-c="${k}">${k}</button>`)}</div>${rt}</div><div id="catatan"></div><div id="isi"><p class="muat">Memuat…</p></div>`);
  pasang(m);
  aksi(null, () => gambarCatatan($('#catatan', m)));
  $$('.kepala [data-c]', m).forEach(b => b.onclick = () => { const [a, z] = cepat[b.dataset.c]; R.dash = { dari: iso(a), sampai: iso(z) }; $$('[data-r]', m).forEach(i => i.value = R.dash[i.dataset.r]); aksi(null, muat); });
  await muat();
}

/* ---------- pajak masukan ---------- */
let saringPajak = '', cariPajak = '';
const noFaktur = s => s.length === 17 ? s.replace(/^(\d{3})(\d{2})(\d{4})(\d{8})$/, '$1.$2.$3.$4') : s;
async function halPajak() {
  const m = utama(); let r;
  const jenis = f => f.batal ? 'batal' : f.beli.length ? 'cocok' : 'belum', CAP = { batal: ['batal', 'Tidak berlaku'], cocok: ['ok', 'Cocok'], belum: ['utang', 'Belum cocok'] };
  const g = () => {
    const sah = r.faktur.filter(f => !f.batal), jml = (k, s = () => true) => sah.filter(s).reduce((a, f) => a + f[k], 0), dobel = sah.filter(f => f.dobel && !f.dobel.selesai), x = r.faktur.filter(f => (!saringPajak || jenis(f) === saringPajak) && (f.nomor + ' ' + f.penjual + ' ' + f.npwp + ' ' + f.referensi).toLowerCase().includes(cariPajak.toLowerCase().replace(/^([\d.\- ]+)$/, y => y.replace(/\D/g, ''))));
    isi($('#isi', m), !r.semua ? h`<section class="kotak"><h2>Belum ada data</h2><p>Di Coretax, buka daftar Pajak Masukan, ekspor ke Excel, lalu masukkan lewat tombol Impor dari Coretax.</p></section>` : h`${dobel.length > 0 && h`<p class="awas"><b>${n(dobel.length)} faktur mungkin dobel</b> dari penjualnya, karena nomor referensi dan nilainya sama: ${dobel.map(f => noFaktur(f.nomor)).join(', ')}. Tanyakan ke penjual sebelum dipakai.</p>`}<div class="angka4"><div>Harga jual / DPP<b class="angka">${rp(jml('harga'))}</b><span class="kecil">${n(sah.length)} faktur berlaku</span></div><div>PPN yang dibayar<b class="angka">${rp(jml('ppn', f => !f.bebas))}</b><span class="kecil">faktur selain kode 07 dan 08</span></div><div>PPN dibebaskan<b class="angka">${rp(jml('ppn', f => f.bebas))}</b><span class="kecil">kode 07 dan 08, tidak dikreditkan</span></div><div>Faktur belum cocok<b class="angka">${n(sah.filter(f => !f.beli.length).length)}</b><span class="kecil">belum punya pasangan pembelian</span></div><div>Pembelian tanpa faktur<b class="angka">${n(r.beli.jumlah)}</b><span class="kecil">${rp(r.beli.nilai)}</span></div></div>
      <section class="kotak"><h2>Faktur pajak dibanding pembelian tercatat</h2><div class="tabel"><table><thead><tr><th>Pemasok</th><th class="k">Faktur pajak</th><th class="k">Pembelian</th><th class="k">Selisih</th></tr></thead><tbody>${r.banding.map(b => h`<tr><td>${b.nama}</td><td class="k">${n(b.nilai_faktur)}<div class="kecil redup">${n(b.faktur)} faktur</div></td><td class="k">${n(b.nilai_beli)}<div class="kecil redup">${n(b.beli)} nota</div></td><td class="k"><span class="${warnaSelisih(b.nilai_beli - b.nilai_faktur)}">${n(b.nilai_faktur - b.nilai_beli)}</span></td></tr>`)}</tbody></table></div></section>
      <div class="kepala"><div class="pilih" style="margin-right:auto">${[['', 'Semua'], ['cocok', 'Cocok'], ['belum', 'Belum cocok'], ['batal', 'Tidak berlaku']].map(([k, t]) => h`<button data-j="${k}" aria-pressed="${k === saringPajak}">${t} ${n(k ? r.faktur.filter(f => jenis(f) === k).length : r.faktur.length)}</button>`)}</div><input type="search" id="cari" placeholder="Nomor faktur atau penjual" aria-label="Cari faktur" style="width:240px" value="${cariPajak}"></div>
      <div class="tabel">${x.length ? h`<table class="fp"><thead><tr><th>Tanggal</th><th>Faktur pajak</th><th class="k">DPP</th><th class="k">PPN</th><th>Pembelian</th><th></th></tr></thead><tbody>${x.map(f => h`<tr class="klik" data-id="${f.id}"><td>${tgl(f.tanggal + ' 00:00')}</td><td><button class="tautan">${f.penjual}</button><div class="kecil redup">${noFaktur(f.nomor)}${f.referensi && ` · ${f.referensi}`}</div></td><td class="k">${n(f.harga)}</td><td class="k">${n(f.ppn)}</td><td><span class="cap ${CAP[jenis(f)][0]}">${CAP[jenis(f)][1]}</span>${f.dobel && h` <span class="cap batal">Mungkin dobel</span>`}${f.beli.length > 0 && h`<div class="kecil redup">${f.beli.map(b => b.nomor).join(', ')}</div>`}</td><td class="k">${!f.batal && h`<button class="t sm ${f.beli.length ? '' : 'utama'}" data-cocok aria-label="${f.beli.length ? 'Ubah pasangan' : 'Cocokkan'} faktur ${f.nomor}">${f.beli.length ? 'Ubah' : 'Cocokkan'}</button>`}</td></tr>`)}</tbody></table>` : kosong('Tidak ada faktur yang cocok dengan pilihan ini.')}</div>`);
    $$('[data-j]', m).forEach(b => b.onclick = () => { saringPajak = b.dataset.j; g(); });
    if ($('#cari', m)) $('#cari', m).oninput = e => { cariPajak = e.target.value; const p = e.target.selectionStart; g(); const c = $('#cari', m); c.focus(); c.setSelectionRange(p, p); };
  };
  const gambarSaran = async () => {
    const s = await api('saran-pajak'), a = $('#saran', m); if (!a) return;
    isi(a, s.length ? h`<section class="kotak catatan ai"><h2>Saran asisten AI (${n(s.length)})</h2><p class="kecil redup">Jumlah dan selisih dihitung aplikasi. Pasangan baru tersimpan setelah Anda menyetujuinya.</p>${s.map(x => h`<article><p><b>${x.penjual}</b>, ${noFaktur(x.nomor)}${x.referensi && `, ${x.referensi}`}<br>${tgl(x.tanggal + ' 00:00')}, nilai <b>${rp(x.nilai)}</b></p><ul>${x.pembelian.map(b => h`<li>${b.nomor}, ${tgl(b.tanggal + ' 00:00')}, ${b.pemasok}, ${rp(b.total)}</li>`)}</ul><p>Jumlah ${rp(x.jumlah)} <span class="cap ${Math.abs(x.selisih) <= 1000 ? 'ok' : 'batal'}">${Math.abs(x.selisih) <= 1000 ? 'Pas' : `Selisih ${n(Math.abs(x.selisih))}`}</span> <span class="cap">Keyakinan ${x.yakin}</span></p><p class="kecil">Alasan: ${x.alasan}</p><div class="aksi" style="justify-content:flex-start"><button class="t sm utama" data-y="${x.id}">Setujui</button><button class="t sm" data-t="${x.id}">Tolak</button></div></article>`)}</section>` : '');
    $$('[data-y],[data-t]', a).forEach(b => b.onclick = () => aksi(b, async () => { const ya = !!b.dataset.y; await api('putus-saran', { id: +(b.dataset.y || b.dataset.t), terima: ya }); kabar(ya ? 'Pasangan disimpan.' : 'Saran ditolak.'); await muat(); }));
  };
  const muat = async () => { r = await api('pajak', undefined, R.pajak); g(); await gambarSaran(); };
  let menunggu = false;
  const gambarCek = k => {
    const b = $('#cekai', m), a = $('#ketcek', m); if (!b) return;
    const sibuk = ['minta', 'jalan'].includes(k.status);
    b.hidden = !k.ada; b.disabled = sibuk; b.textContent = sibuk ? 'Sedang dicek AI…' : 'Cek dengan AI';
    isi(a, !k.ada || !k.status ? '' : sibuk ? h`<p class="kecil" role="status">Hermes sedang memeriksa faktur. Biasanya sekitar satu menit, halaman ini memperbarui sendiri.</p>`
      : k.status === 'gagal' ? h`<p class="awas" role="status"><b>Pengecekan AI gagal</b> ${tgl(k.waktu)} ${jam(k.waktu)}. ${k.pesan}</p>`
      : h`<details class="kecil"><summary>Terakhir dicek AI ${tgl(k.waktu)} ${jam(k.waktu)}</summary><p style="white-space:pre-line">${k.pesan}</p></details>`);
  };
  const tunggu = async k => {
    gambarCek(k); if (menunggu) return; menunggu = true;
    try {
      while (['minta', 'jalan'].includes(k.status)) {
        await new Promise(s => setTimeout(s, 4000));
        if (!$('#cekai', m)?.isConnected || !S.saya) return;
        try { k = await api('cek-agen'); } catch { continue; }
        if (['minta', 'jalan'].includes(k.status)) continue;
        gambarCek(k); await muat(); kabar(k.status === 'selesai' ? 'Pengecekan AI selesai.' : 'Pengecekan AI gagal.');
      }
    } finally { menunggu = false; }
  };
  const [rt, pasang] = rentang('pajak', 365, muat);
  isi(m, h`<div class="kepala"><h1>Pajak masukan</h1>${rt}<button class="t" id="cekai" hidden>Cek dengan AI</button><button class="t" id="cocokkan">Cocokkan otomatis</button><button class="t utama" id="impor">Impor dari Coretax</button></div><p class="redup">Faktur pajak hanya dicatat dan dicocokkan dengan pembelian. Pembelian, utang pemasok, stok, dan laba tidak berubah.</p><div id="ketcek"></div><div id="saran"></div><div id="isi"><p class="muat">Memuat…</p></div>`);
  pasang(m);
  $('#cekai', m).onclick = e => aksi(null, async () => { const b = e.target; b.disabled = true; try { tunggu(await api('cek-agen', {})); } catch (x) { b.disabled = false; throw x; } });
  api('cek-agen').then(tunggu).catch(() => {});
  $('#impor', m).onclick = () => formImporPajak(muat);
  $('#cocokkan', m).onclick = e => aksi(e.target, async () => { const x = await api('cocokkan-pajak', {}); await muat(); kabar(x.cocok ? `${n(x.cocok)} faktur baru dicocokkan.` : 'Tidak ada pasangan baru yang pasti. Cocokkan sisanya lewat tombol di tiap faktur.'); });
  $('#isi', m).onclick = e => { const b = e.target.closest('tr[data-id]'); if (b) aksi(null, () => lihatPajak(r.faktur.find(f => f.id == b.dataset.id), muat, !!e.target.closest('[data-cocok]'))); };
  await muat();
}
function formImporPajak(lalu) {
  const d = dialog('Impor Pajak Masukan', h`<p>Pilih hasil ekspor Pajak Masukan dari Coretax (.xlsx atau .csv), boleh beberapa masa pajak sekaligus. Faktur yang sudah ada diperbarui, tidak dobel.</p><label>Berkas<input type="file" id="bpajak" multiple accept=".xlsx,.csv"></label><div id="hpajak"></div><div class="aksi"><button class="t" data-tutup>Kembali</button><button class="t utama" id="kpajak">Periksa berkas</button></div>`);
  const b = $('#kpajak', d), salah = $('.salah', d); let siap = false;
  const ulang = () => { siap = false; isi($('#hpajak', d), ''); b.textContent = 'Periksa berkas'; salah.textContent = ''; };
  $('#bpajak', d).onchange = ulang;
  b.onclick = () => aksi(b, async () => {
    const berkas = $('#bpajak', d).files;
    if (!berkas.length) throw new Error('Pilih berkasnya dulu.');
    const f = new FormData(); for (const x of berkas) f.append('berkas[]', x); if (siap) f.append('simpan', '1');
    const r = await api('impor-pajak', f);
    if (siap) { d.close(); kabar(`${n(r.baru + r.ubah)} faktur pajak disimpan.`); return lalu(); }
    const brs = (t, v) => h`<div class="jumlah"><span>${t}</span><span class="angka">${v}</span></div>`;
    isi($('#hpajak', d), h`${brs('Faktur baru', n(r.baru))}${r.ubah > 0 && brs('Sudah ada, diperbarui', n(r.ubah))}${r.batal > 0 && brs('Batal atau diganti, tidak dihitung', n(r.batal))}${brs('Harga jual / DPP', rp(r.harga))}${brs('PPN yang dibayar', rp(r.ppn))}${r.ppn_bebas > 0 && brs('PPN dibebaskan (kode 07 dan 08)', rp(r.ppn_bebas))}${r.dobel.length > 0 && brs('Mungkin dobel dari penjual', n(r.dobel.length))}${brs('Cocok dengan pembelian', n(r.cocok))}${brs('Belum cocok', n(r.belum))}${r.catatan.length > 0 && h`<details><summary>${n(r.catatan.length)} baris dilewati</summary><ul class="kecil">${r.catatan.slice(0, 50).map(c => h`<li>${c}</li>`)}</ul></details>`}`);
    siap = true; b.textContent = 'Simpan data ini';
  }, salah);
}
/** Gabungan pembelian pemasok yang sama, paling banyak 5 nota, yang jumlahnya pas dengan nilai faktur. Yang tanggalnya terdekat didahulukan. */
function saranPasangan(calon, target) {
  const c = calon.filter(x => x.sama && !x.dipilih).slice(0, 14); let hasil = null;
  const cari = (i, pilih, jml) => {
    if (pilih.length && Math.abs(jml - target) <= 1000) { const jauh = pilih.reduce((a, x) => a + c.indexOf(x), 0); if (!hasil || jauh < hasil.jauh) hasil = { pilih: [...pilih], jauh }; return; }
    if (pilih.length === 5 || jml > target + 1000) return;
    for (let k = i; k < c.length; k++) cari(k + 1, [...pilih, c[k]], jml + c[k].total);
  };
  cari(0, [], 0);
  return hasil?.pilih || [];
}
async function lihatPajak(f, lalu, cocok) {
  const hr = +S.setelan.pajak_hari, awalCari = new Date(Date.parse(f.tanggal) - hr * 864e5).toISOString().slice(0, 10);
  const calon = f.batal ? [] : await api('calon-pajak', undefined, { id: f.id }), target = f.bebas ? f.harga : f.harga + f.ppn + f.ppnbm, saran = f.beli.length || f.batal ? [] : saranPasangan(calon, target), masa = s => s ? new Date(s + '-01T00:00').toLocaleDateString('id-ID', { month: 'long', year: 'numeric' }) : 'belum ada';
  const brs = (t, v) => h`<div class="jumlah"><span class="redup">${t}</span><span>${v}</span></div>`;
  const d = formDialog((cocok ? 'Cocokkan faktur ' : 'Faktur ') + noFaktur(f.nomor), h`<p><b>${f.penjual}</b>${cocok ? h`<br><span class="redup">${tgl(f.tanggal + ' 00:00')}${f.referensi && `, ${f.referensi}`}</span>` : f.npwp && h`<br><span class="redup">NPWP ${f.npwp}</span>`}</p>${cocok && brs('Nilai faktur', h`<b>${rp(target)}</b>`)}<div ${cocok ? h`hidden` : ''}>${brs('Tanggal', tgl(f.tanggal + ' 00:00'))}${brs('Masa pajak', masa(f.masa))}${brs('Dikreditkan', masa(f.masa_kredit))}${brs('Status Coretax', f.status || 'tidak ada')}${f.referensi && brs('Referensi', f.referensi)}${f.dobel && h`<p class="awas">Ada faktur lain dengan referensi dan nilai yang sama.${f.dobel.selesai && h` Sudah ditandai selesai oleh ${f.dobel.selesai.oleh}, ${tgl(f.dobel.selesai.waktu)}. <button type="button" class="tautan" id="bukacatatan">Tampilkan lagi di dashboard</button>`}</p>`}${brs('Harga jual / DPP', rp(f.harga))}${f.dpp !== f.harga && brs('DPP nilai lain', rp(f.dpp))}${brs(f.bebas ? 'PPN dibebaskan, tidak dibayar' : 'PPN', rp(f.ppn))}${f.ppnbm > 0 && brs('PPnBM', rp(f.ppnbm))}</div>
    ${f.batal ? h`<p class="awas">Faktur ini batal atau sudah diganti, jadi tidak dihitung.</p>` : h`<h2 style="margin-top:14px">Pembelian yang sesuai</h2><p class="kecil redup">Centang pembelian yang termasuk faktur ini. Boleh lebih dari satu. Yang ditampilkan ${hr ? `pembelian ${tgl(awalCari + ' 00:00')} sampai ${tgl(f.tanggal + ' 00:00')} (${n(hr)} hari sebelum faktur)` : `hanya pembelian di tanggal faktur`}. Batas harinya diatur di Pengaturan.</p>${!calon.length && h`<p class="awas">Tidak ada pembelian yang belum dicocokkan pada rentang itu.</p>`}${saran.length > 0 && h`<p class="awas">Jumlahnya pas dengan ${n(saran.length)} pembelian: ${saran.map(s => s.nomor).join(', ')}. <button type="button" class="tautan" id="pakaisaran">Pilih ini</button></p>`}<div class="tabel gulung" style="max-height:240px"><table><tbody>${calon.map(c => h`<tr><td><label class="cek" style="margin:0"><input type="checkbox" data-b="${c.id}" data-nilai="${c.total}" ${c.dipilih ? h`checked` : ''}><span>${c.nomor}<br><span class="kecil redup">${tgl(c.tanggal + ' 00:00')}, ${c.pemasok}</span></span></label></td><td class="k">${n(c.total)}</td></tr>`)}</tbody></table></div><div class="jumlah tebal"><span>Dipilih</span><span class="angka" id="jpilih"></span></div>`}<button type="button" class="tautan merah" id="hpj">Hapus faktur ini</button>`,
    async () => { if (!f.batal) await api('pasang-pajak', { id: f.id, pembelian: $$('[data-b]:checked', d).map(c => +c.dataset.b) }); d.close(); await lalu(); }, f.batal ? 'Tutup' : 'Simpan');
  if (cocok || !admin()) $('#hpj', d).hidden = true;
  if ($('#bukacatatan', d)) $('#bukacatatan', d).onclick = e => aksi(e.target, async () => { await api('catatan', { kunci: f.dobel.kunci, buka: 1 }); d.close(); kabar('Catatan tampil lagi di dashboard.'); await lalu(); }, $('.salah', d));
  const hitungPilih = () => { const x = $$('[data-b]:checked', d).reduce((a, c) => a + +c.dataset.nilai, 0), s = target - x; if ($('#jpilih', d)) isi($('#jpilih', d), h`${n(x)} dari ${n(target)}${x > 0 && h` <span class="cap ${Math.abs(s) <= 1000 ? 'ok' : 'utang'}">${Math.abs(s) <= 1000 ? 'Pas' : `Selisih ${n(s)}`}</span>`}`); };
  if (saran.length) $('#pakaisaran', d).onclick = () => { $$('[data-b]', d).forEach(c => c.checked = saran.some(s => s.id == c.dataset.b)); hitungPilih(); };
  $$('[data-b]', d).forEach(c => c.onchange = hitungPilih); hitungPilih();
  $('#hpj', d).onclick = () => formDialog('Hapus faktur pajak ini?', h`<p>${noFaktur(f.nomor)} dari ${f.penjual}. Pembeliannya tidak berubah.</p>`, async () => { await api('hapus-pajak', { id: f.id }); $('#dialog').close(); await lalu(); }, 'Hapus');
}

/* ---------- laporan ---------- */
async function halLaporan() {
  const m = utama();
  const muat = async () => {
    const r = await api('laporan', undefined, R.lap), gr = grafikOmzet(r, R.lap), kl = ketLaba(r);
    const daftar = (judul, x, kol) => h`<section class="kotak"><h2>${judul}</h2>${x.length ? h`<div class="tabel"><table><tbody>${x.map(kol)}</tbody></table></div>` : h`<p class="redup">Belum ada data pada tanggal ini.</p>`}</section>`;
    isi($('#isi', m), h`<div class="angka4"><div>Omzet<b class="angka">${rp(r.omzet)}</b><span class="kecil redup">${n(r.nota)} nota</span></div><div>Laba kotor<b class="angka ${r.laba < 0 ? 'merah' : ''}">${kl.ada ? rp(r.laba) : 'Belum ada'}</b><span class="kecil redup">${kl.teks}</span></div><div>Biaya<b class="angka">${rp(r.total_biaya)}</b><span class="kecil redup">operasional dan gaji</span></div><div>Laba setelah biaya<b class="angka ${r.laba - r.total_biaya < 0 ? 'merah' : ''}">${kl.ada ? rp(r.laba - r.total_biaya) : 'Belum ada'}</b>${kl.tanpaModal && h`<span class="kecil redup">belum lengkap, sebagian modal tidak tercatat</span>`}</div><div>Pembelian<b class="angka">${rp(r.pembelian)}</b></div><div>Belum lunas<b class="angka">${rp(r.belum_lunas)}</b><span class="kecil redup">dari nota pada tanggal ini</span></div></div>
      <section class="kotak"><h2>Omzet per ${r.bulanan ? 'bulan' : 'hari'}</h2>${gr.html}</section>
      <div class="kolom2">${rincianLaba(r)}<section class="kotak"><h2>Uang masuk dan keluar</h2>${r.kas.length ? h`<div class="tabel"><table><thead><tr><th></th><th class="k">Penjualan</th><th class="k">Cicilan</th><th class="k">Ke pemasok</th><th class="k">Biaya</th></tr></thead><tbody>${r.kas.map(k => h`<tr><td>${METODE[k.metode]}</td><td class="k">${n(k.jual)}</td><td class="k">${n(k.piutang)}</td><td class="k">${n(k.keluar)}</td><td class="k">${n(k.biaya)}</td></tr>`)}</tbody></table></div>` : h`<p class="redup">Hanya menghitung transaksi yang dicatat di aplikasi ini.</p>`}</section>
      <section class="kotak"><h2>Posisi sekarang</h2><div class="jumlah"><span>Utang pelanggan ke toko</span><b class="angka">${rp(r.total_piutang)}</b></div><div class="jumlah"><span>Utang toko ke pemasok</span><b class="angka">${rp(r.total_hutang)}</b></div><div class="jumlah"><span>Nilai stok menurut catatan</span><b class="angka">${rp(r.nilai_stok)}</b></div></section>
      ${daftar('Biaya per jenis', r.biaya, x => h`<tr><td>${x.nama}<div class="kecil redup">${n(x.kali)} kali</div></td><td class="k">${n(x.jumlah)}</td></tr>`)}
      ${daftar('Produk paling laku', r.produk, x => h`<tr><td>${x.nama}<div class="kecil redup">${terjual(x)}, ${n(x.nota)} nota</div></td><td class="k">${n(x.omzet)}</td></tr>`)}
      ${daftar('Pelanggan paling banyak pembeliannya', r.pelanggan, x => h`<tr><td>${x.nama}<div class="kecil redup">${n(x.nota)} nota</div></td><td class="k">${n(x.omzet)}</td></tr>`)}</div>`);
    gr.pasang(m);
    if ($('#stoklama', m)) $('#stoklama', m).onclick = () => formStokLama(r.buku_lama, r.nilai_stok, muat);
    $('#ekspor', m).href = 'api.php?' + new URLSearchParams({ r: 'ekspor', ...R.lap });
  };
  const [rt, pasang] = rentang('lap', 29, muat);
  const t = new Date(), cepat = { 'Hari ini': [t, t], 'Bulan ini': [new Date(t.getFullYear(), t.getMonth(), 1), t], 'Bulan lalu': [new Date(t.getFullYear(), t.getMonth() - 1, 1), new Date(t.getFullYear(), t.getMonth(), 0)], '12 bulan': [new Date(t.getFullYear(), t.getMonth() - 11, 1), t] };
  isi(m, h`<div class="kepala"><h1>Laporan</h1><div class="pilih">${Object.keys(cepat).map(k => h`<button data-c="${k}">${k}</button>`)}</div>${rt}<a class="t" id="ekspor" style="text-decoration:none;color:inherit">Unduh Excel (CSV)</a></div><div id="isi"><p class="muat">Memuat…</p></div>`);
  pasang(m);
  $$('[data-c]', m).forEach(b => b.onclick = () => { const [a, z] = cepat[b.dataset.c]; R.lap = { dari: iso(a), sampai: iso(z) }; $$('[data-r]', m).forEach(i => i.value = R.lap[i.dataset.r]); aksi(b, muat); });
  await muat();
}

/* ---------- pegawai ---------- */
const PTKP = [['Tidak kawin', 'TK/'], ['Kawin', 'K/'], ['Kawin, penghasilan istri digabung', 'K/I/']];
const KAWIN = ['Belum kawin', 'Kawin', 'Cerai hidup', 'Cerai mati'];
const JABATAN = ['Sopir', 'Kernet', 'Kasir', 'Gudang', 'Sales', 'Admin'];
let sopirPilih = '';
const fotoPg = (p, besar) => p.foto ? h`<img class="foto ${besar}" src="api.php?r=foto-pegawai&id=${p.id}&t=${p.foto}" alt="Foto ${p.nama}">` : h`<span class="foto ${besar}" aria-hidden="true">${(p.nama || '').split(/\s+/).slice(0, 2).map(x => x[0]).join('').toUpperCase() || ikon('pegawai')}</span>`;
/** Foto dari HP bisa belasan MB: dipotong persegi dan diperkecil di browser sebelum dikirim. */
async function kecilkanFoto(berkas) {
  let g; try { g = await createImageBitmap(berkas, { imageOrientation: 'from-image' }); } catch { throw new Error('Foto tidak terbaca. Pakai foto JPG atau PNG.'); }
  const s = Math.min(g.width, g.height), u = Math.min(s, 600), c = document.createElement('canvas'), k = c.getContext('2d');
  c.width = c.height = u; k.fillStyle = '#fff'; k.fillRect(0, 0, u, u);
  k.drawImage(g, (g.width - s) / 2, (g.height - s) / 2, s, s, 0, 0, u, u); g.close();
  return c.toDataURL('image/jpeg', .85);
}
let cariPegawai = '';
async function halPegawai() {
  const m = utama(); let r;
  const form = (p = { aktif: 1, jabatan: '' }) => {
    let foto; // undefined: tidak diubah, '': dihapus
    const pilihan = [...new Set([...JABATAN, ...r.pegawai.map(x => x.jabatan)])];
    const d = formDialog(p.id ? 'Ubah pegawai' : 'Tambah pegawai', h`<div class="isifoto"><span id="fotokini">${fotoPg(p, 'besar')}</span><div><label class="t sm" for="berkasfoto">${p.foto ? 'Ganti foto' : 'Pilih foto'}</label><input type="file" id="berkasfoto" accept="image/*" class="samar"><button type="button" class="tautan merah" id="hapusfoto" ${!p.foto && h`hidden`}>Hapus foto</button></div></div><label>Nama<input name="nama" required value="${p.nama}"></label><label>NIK<input name="nik" inputmode="numeric" autocomplete="off" maxlength="24" placeholder="16 angka sesuai KTP" value="${p.nik}"></label><div class="dua"><label>Status kawin<select name="kawin"><option value="">Belum diisi</option>${KAWIN.map(x => h`<option value="${x}" ${x === p.kawin ? h`selected` : ''}>${x}</option>`)}</select></label><label>Status PTKP<select name="ptkp"><option value="">Belum diisi</option>${PTKP.map(([t, k]) => h`<optgroup label="${t}">${[0, 1, 2, 3].map(x => h`<option value="${k + x}" ${k + x === p.ptkp ? h`selected` : ''}>${k + x}, ${x ? `${x} tanggungan` : 'tanpa tanggungan'}</option>`)}</optgroup>`)}</select></label></div><p class="kecil redup">PTKP terisi mengikuti status kawin, lalu pilih jumlah tanggungannya. Karyawati yang kawin umumnya TK/0, kecuali suaminya tidak berpenghasilan.</p><label>Jabatan<select name="jabatan" required><option value="">Pilih jabatan</option>${pilihan.map(x => h`<option value="${x}" ${x === p.jabatan ? h`selected` : ''}>${x}</option>`)}<option value="+">Jabatan lain…</option></select></label><label data-lain hidden>Tulis jabatannya<input name="jabatan_lain" maxlength="40"></label><p class="kecil redup">Hanya jabatan Sopir yang muncul di pilihan surat jalan.</p>
      <div class="dua"><label>Nomor HP<input name="hp" inputmode="tel" value="${p.hp}"></label><label data-sopir>Nomor kendaraan<input name="kendaraan" autocapitalize="characters" value="${p.kendaraan}"></label></div><label>Catatan<input name="catatan" value="${p.catatan}"></label><label class="cek"><input type="checkbox" name="aktif" value="1" ${p.aktif ? h`checked` : ''}>Masih bekerja</label>`,
      async f => { await api('pegawai', { ...f, foto, jabatan: f.jabatan === '+' ? f.jabatan_lain : f.jabatan, id: p.id }); d.close(); kabar('Pegawai disimpan.'); await segarkan(); await muat(); });
    $('#berkasfoto', d).onchange = e => aksi(null, async () => {
      if (!e.target.files[0]) return;
      foto = await kecilkanFoto(e.target.files[0]); e.target.value = '';
      isi($('#fotokini', d), h`<img class="foto besar" src="${foto}" alt="Foto yang dipilih">`); $('#hapusfoto', d).hidden = false;
    }, $('.salah', d));
    $('#hapusfoto', d).onclick = e => { foto = ''; isi($('#fotokini', d), fotoPg({ nama: p.nama }, 'besar')); e.target.hidden = true; };
    const j = $('[name=jabatan]', d), lain = $('[name=jabatan_lain]', d);
    const atur = () => { const x = j.value === '+'; lain.parentNode.hidden = !x; lain.required = x; $('[data-sopir]', d).hidden = j.value !== 'Sopir' && !p.kendaraan; };
    $('[name=kawin]', d).onchange = e => {
      const t = $('[name=ptkp]', d), k = e.target.value, n = t.value.slice(-1) || '0';
      if (k && (k === 'Kawin') !== t.value.startsWith('K/')) t.value = (k === 'Kawin' ? 'K/' : 'TK/') + n;
      else if (k && !t.value) t.value = (k === 'Kawin' ? 'K/' : 'TK/') + n;
    };
    j.onchange = () => { atur(); if (j.value === '+') lain.focus(); }; atur();
  };
  const ton = v => new Intl.NumberFormat('id-ID', { maximumFractionDigits: 3 }).format(v), kunci = t => t.sopir_id ? 'p' + t.sopir_id : t.sopir ? 'n' + t.sopir.toLowerCase() : '-';
  const g = () => {
    const jml = {}; r.tugas.forEach(t => jml[kunci(t)] = (jml[kunci(t)] || 0) + 1);
    const c = cariPegawai.toLowerCase(), kata = p => [p.nama, p.nik, p.jabatan, p.hp, p.kendaraan, p.kawin, p.ptkp, p.catatan].join(' ').toLowerCase(), x = r.pegawai.filter(p => kata(p).includes(c)), sel = (t, v) => h`<td data-l="${t}">${v || h`<span class="redup">Belum diisi</span>`}</td>`;
    $('#jmlpg', m).textContent = r.pegawai.length ? `${n(r.pegawai.filter(p => p.aktif).length)} masih bekerja` : '';
    isi($('#pegawai', m), x.length ? h`<table class="pg"><thead><tr><th>Nama</th><th>Jabatan</th><th>NIK</th><th>Status kawin</th><th>PTKP</th><th>HP</th><th>Kendaraan</th><th class="k">Surat jalan</th></tr></thead><tbody>${x.map(p => h`<tr class="klik" data-p="${p.id}"><td><div class="orang">${fotoPg(p, '')}<div><button class="tautan tebal">${p.nama}</button>${p.catatan && h`<div class="kecil redup">${p.catatan}</div>`}</div></div></td><td data-l="Jabatan">${p.jabatan} ${!p.aktif && h`<span class="cap batal">Nonaktif</span>`}</td>${sel('NIK', p.nik)}${sel('Status kawin', p.kawin)}${sel('PTKP', p.ptkp)}${sel('HP', p.hp)}<td data-l="Kendaraan">${p.kendaraan || h`<span class="redup">-</span>`}</td><td class="k" data-l="Surat jalan">${n(jml['p' + p.id] || 0)}</td></tr>`)}</tbody></table>` : kosong(r.pegawai.length ? 'Tidak ada pegawai yang cocok.' : 'Belum ada pegawai. Tambahkan semua pegawai toko di sini, dari kasir sampai sopir.'));
    const nama = {}; r.tugas.forEach(t => nama[kunci(t)] = t.sopir || 'Belum ada sopir');
    if (!nama[sopirPilih]) sopirPilih = '';
    isi($('#saring', m), Object.keys(nama).length ? [['', 'Semua', r.tugas.length], ...Object.entries(nama).map(([k, v]) => [k, v, jml[k]])].map(([k, v, x]) => h`<button data-s="${k}" aria-pressed="${k === sopirPilih}">${v} ${n(x)}</button>`) : '');
    const t = r.tugas.filter(x => !sopirPilih || kunci(x) === sopirPilih), buka = bisa('kasir') || bisa('nota');
    isi($('#tugas', m), t.length ? h`<table><thead><tr><th>Tanggal</th><th>Sopir</th><th>Dikirim ke</th><th class="k">Zak</th><th class="k">Ton</th></tr></thead><tbody>${t.map(x => h`<tr ${buka ? h`class="klik"` : ''} data-n="${x.nota_id}"><td>${tgl(x.waktu)} <span class="redup">${jam(x.waktu)}</span><div class="kecil redup">${x.nomor}</div></td><td>${x.sopir || h`<span class="cap utang">Belum ada sopir</span>`}<div class="kecil redup">${x.kendaraan}</div></td><td>${x.penerima}<div class="kecil redup">${x.alamat}</div></td><td class="k">${n(x.zak)}</td><td class="k">${ton(x.ton)}</td></tr>`)}</tbody><tfoot><tr class="tebal"><td colspan="3">Jumlah</td><td class="k">${n(t.reduce((a, x) => a + x.zak, 0))}</td><td class="k">${ton(t.reduce((a, x) => a + x.ton, 0))}</td></tr></tfoot></table>` : kosong('Belum ada surat jalan pada tanggal ini.'));
  };
  const muat = async () => { r = await api('pegawai', undefined, R.pegawai); g(); };
  const [rt, pasang] = rentang('pegawai', 29, muat);
  isi(m, h`<div class="kepala"><h1 style="margin-right:0">Pegawai</h1><span class="redup" id="jmlpg" style="margin-right:auto"></span><input type="search" id="cari" placeholder="Cari pegawai" aria-label="Cari pegawai" style="width:220px" value="${cariPegawai}"><button class="t utama" id="baru">Tambah pegawai</button></div><div class="tabel" id="pegawai"><p class="muat">Memuat…</p></div><div class="kepala" style="margin-top:22px"><h2 style="margin:0 auto 0 0">Penugasan sopir</h2>${rt}</div><div class="pilih" id="saring" style="margin-bottom:10px"></div><div class="tabel" id="tugas"></div>`);
  pasang(m);
  $('#baru', m).onclick = () => r && form();
  $('#cari', m).oninput = e => { cariPegawai = e.target.value; if (r) g(); };
  $('#pegawai', m).onclick = e => { const b = e.target.closest('[data-p]'); if (b) form(r.pegawai.find(p => p.id == b.dataset.p)); };
  $('#saring', m).onclick = e => { const b = e.target.closest('[data-s]'); if (b) { sopirPilih = b.dataset.s; g(); } };
  $('#tugas', m).onclick = e => { const b = e.target.closest('.klik[data-n]'); if (b) aksi(null, async () => { lihatNota(await api('nota', undefined, { id: b.dataset.n })); $('#dialog').addEventListener('close', () => { if ($('#tugas')) aksi(null, muat); }, { once: true }); }); };
  await muat();
}

/* ---------- pengaturan ---------- */
const BAWAAN = ['kasir', 'nota', 'barang', 'pelanggan'];
/** Gambar apa pun yang bisa dibuka browser, diperkecil ke 600 px. Latar tembus pandang dipertahankan selama ukurannya wajar. */
async function kecilkanLogo(berkas) {
  const u = URL.createObjectURL(berkas), g = new Image(); g.src = u;
  try { await g.decode(); } catch { throw new Error('Gambar tidak terbaca. Pakai PNG, JPG, atau SVG.'); } finally { URL.revokeObjectURL(u); }
  const w = g.naturalWidth || 600, t = g.naturalHeight || 600, k = Math.min(1, 600 / Math.max(w, t)), c = document.createElement('canvas'), x = c.getContext('2d');
  c.width = Math.max(1, Math.round(w * k)); c.height = Math.max(1, Math.round(t * k)); x.drawImage(g, 0, 0, c.width, c.height);
  const png = c.toDataURL('image/png'); if (png.length < 900000) return png;
  x.globalCompositeOperation = 'destination-over'; x.fillStyle = '#fff'; x.fillRect(0, 0, c.width, c.height); return c.toDataURL('image/jpeg', .9);
}
function gambarLogo(a) {
  isi(a, h`<h2>Logo toko</h2><div class="salah" role="alert"></div><div class="isifoto"><span class="pratinjau">${logo()}</span><div><label class="t sm" for="berkaslogo">${tandaLogo ? 'Ganti logo' : 'Unggah logo'}</label><input type="file" id="berkaslogo" accept="image/png,image/jpeg,image/webp,image/svg+xml" class="samar">${tandaLogo && h`<button type="button" class="tautan merah" id="hapuslogo">Pakai logo bawaan</button>`}</div></div><p class="kecil redup">Tampil di menu, halaman masuk, dan surat jalan. Paling bagus PNG dengan latar tembus pandang.</p>`);
  const simpan = async isinya => { await api('logo', { logo: isinya }); await segarkan(); isi($('.merek .tempatlogo'), logo()); gambarLogo(a); kabar(isinya ? 'Logo disimpan.' : 'Kembali ke logo bawaan.'); };
  $('#berkaslogo', a).onchange = e => aksi(null, async () => { const f = e.target.files[0]; if (f) await simpan(await kecilkanLogo(f)); }, $('.salah', a));
  if ($('#hapuslogo', a)) $('#hapuslogo', a).onclick = e => aksi(e.target, () => simpan(''), $('.salah', a));
}
async function gambarAgen(a, kunci) {
  const s = await api('kunci-agen');
  isi(a, h`<h2>Asisten AI (Hermes)</h2><div class="salah" role="alert"></div><p>Dengan kunci ini, Hermes bisa membaca faktur pajak yang belum cocok dan pembelian, lalu mengirim saran pasangan dan catatan. Hermes tidak bisa menyimpan pasangan, mengubah data, atau melihat penjualan dan pelanggan.</p>
    ${kunci ? h`<label>Kunci baru, hanya tampil sekali<input id="kunciagen" readonly value="${kunci}"></label><p class="awas">Salin sekarang ke pengaturan Hermes sebagai AVIVA_KUNCI. Jangan kirim lewat chat.</p><button class="t" id="salinagen">Salin kunci</button>`
      : s.ada ? h`<p><span class="cap ok">Kunci aktif</span> ${s.terakhir ? `Terakhir dipakai ${tgl(s.terakhir)} ${jam(s.terakhir)}.` : 'Belum pernah dipakai.'}</p>` : h`<p class="redup">Belum ada kunci.</p>`}
    <div class="aksi" style="justify-content:flex-start;margin-top:10px"><button class="t" id="buatagen">${s.ada ? 'Ganti kunci' : 'Buat kunci'}</button>${s.ada && h`<button class="tautan merah" id="cabutagen">Cabut kunci</button>`}</div>`);
  const buat = async () => { const r = await api('kunci-agen', {}); await gambarAgen(a, r.kunci); };
  $('#buatagen', a).onclick = e => s.ada ? formDialog('Ganti kunci?', h`<p>Kunci yang lama langsung tidak berlaku.</p>`, async () => { await buat(); $('#dialog').close(); }, 'Ganti') : aksi(e.target, buat, $('.salah', a));
  if ($('#cabutagen', a)) $('#cabutagen', a).onclick = () => formDialog('Cabut kunci?', h`<p>Hermes langsung tidak bisa membaca data lagi. Saran dan catatan yang sudah masuk tetap ada.</p>`, async () => { await api('kunci-agen', { hapus: 1 }); $('#dialog').close(); await gambarAgen(a); }, 'Cabut');
  if ($('#salinagen', a)) $('#salinagen', a).onclick = async () => { const i = $('#kunciagen', a); i.select(); try { await navigator.clipboard.writeText(i.value); kabar('Kunci disalin.'); } catch { kabar('Tekan Ctrl+C untuk menyalin.'); } };
}
async function gambarSetWa(a, kunci) {
  const s = await api('setelan-wa');
  isi(a, h`<h2>Pesanan lewat WhatsApp</h2><div class="salah" role="alert"></div><p>Pesan yang masuk ke nomor toko dibaca AI menjadi draf di menu Pesanan WA. Nota tetap dibuat operator.</p><p class="awas">Pakai nomor khusus toko. Semua pesan pribadi yang masuk ke nomor ini ikut tampil di aplikasi dan dibaca AI (ChatGPT).</p>
    ${kunci ? h`<label>Alamat webhook, hanya tampil sekali<input id="alamatwa" readonly value="${new URL('api.php?r=wa-masuk&k=' + kunci, location.href).href}"></label><p class="awas">Tempel di fonnte.com, menu Device, Edit, kolom Webhook, dan nyalakan Autoread. Jangan dibagikan: siapa pun yang punya alamat ini bisa mengirim pesanan palsu.</p><button class="t" id="salinwa">Salin alamat</button>`
      : h`<p>${s.webhook ? h`Alamat webhook sudah dibuat. <span class="cap ok">Aktif</span>` : 'Buat alamat webhook, lalu tempel di fonnte.com.'}</p>`}
    <div class="aksi" style="justify-content:flex-start;margin:10px 0 1rem"><button class="t ${s.webhook ? '' : 'utama'}" id="buatwa">${s.webhook ? 'Ganti alamat' : 'Buat alamat webhook'}</button>${s.webhook && h`<button class="tautan merah" id="cabutwa">Matikan</button>`}</div>
    <form id="fbalas"><label class="cek"><input type="checkbox" name="otomatis" value="1" ${s.otomatis ? h`checked` : ''}>Balas pelanggan otomatis</label><p class="kecil redup">Selama tidak dicentang, balasan hanya terkirim saat operator menekan tombolnya. Nyalakan setelah stock opname, supaya barang yang ada tidak dijawab kosong.</p>
    <label>Balasan pesanan diterima<textarea name="terima" rows="4" maxlength="1000">${s.terima}</textarea></label><label>Balasan stok kosong<textarea name="kosong" rows="5" maxlength="1000">${s.kosong}</textarea><span class="kecil redup">{barang} dan {toko} diganti otomatis. Kosongkan untuk memakai kalimat bawaan.</span></label><label>Balasan pertanyaan stok<textarea name="tanya" rows="6" maxlength="1000">${s.tanya}</textarea><span class="kecil redup">{jawaban} diganti daftar barang dengan keterangan tersedia, sedang kosong, atau sedang dicek admin. Jumlah stok dan harga tidak pernah disebut.</span></label><button class="t">Simpan balasan</button></form>`);
  const salah = $('.salah', a), buat = async () => gambarSetWa(a, (await api('setelan-wa', { kunci: 1 })).kunci);
  $('#buatwa', a).onclick = e => s.webhook ? formDialog('Ganti alamat webhook?', h`<p>Alamat yang lama langsung tidak berlaku, jadi yang baru harus ditempel lagi di fonnte.com.</p>`, async () => { await buat(); $('#dialog').close(); }, 'Ganti') : aksi(e.target, buat, salah);
  if ($('#cabutwa', a)) $('#cabutwa', a).onclick = () => formDialog('Matikan pesanan WA?', h`<p>Pesan baru tidak lagi masuk ke aplikasi. Pesanan yang sudah masuk tetap ada.</p>`, async () => { await api('setelan-wa', { cabut: 1 }); $('#dialog').close(); await gambarSetWa(a); }, 'Matikan');
  if ($('#salinwa', a)) $('#salinwa', a).onclick = async () => { const i = $('#alamatwa', a); i.select(); try { await navigator.clipboard.writeText(i.value); kabar('Alamat disalin.'); } catch { kabar('Tekan Ctrl+C untuk menyalin.'); } };
  $('#fbalas', a).onsubmit = e => { e.preventDefault(); aksi($('button', e.target), async () => { await api('setelan-wa', Object.fromEntries(new FormData(e.target))); await gambarSetWa(a); kabar('Balasan disimpan.'); }, salah); };
}
async function gambarFonnte(a, info) {
  const f = await api('fonnte'), s = S.setelan, WARNA = { terkirim: 'ok', gagal: 'batal' };
  isi(a, h`<h2>WhatsApp lewat Fonnte</h2><div class="salah" role="alert"></div>
    ${f.ada ? h`<p>Token tersimpan, berakhiran <b>${f.ekor}</b>. <span class="cap ok">Aktif</span></p>` : h`<p>Salin token perangkat dari menu Device di <a href="https://md.fonnte.com" target="_blank" rel="noopener">fonnte.com</a>, lalu tempel di sini. Selama kosong, tombol WA membuka aplikasi WhatsApp seperti biasa.</p>`}
    ${info && h`<p class="${info.tersambung ? 'catatan' : 'awas'}">${info.tersambung ? 'WhatsApp tersambung' : 'Token benar, tetapi WhatsApp sedang terputus. Sambungkan perangkatnya di fonnte.com'}${info.nomor && `, nomor ${info.nomor}`}${info.kuota && `, sisa kuota ${info.kuota}`}${info.sampai && `, aktif sampai ${info.sampai}`}.</p>`}
    <form id="ftoken"><label>${f.ada ? 'Ganti token' : 'Token Fonnte'}<input name="token" type="password" autocomplete="off" required></label><div class="aksi" style="justify-content:flex-start;margin:0 0 1rem"><button class="t ${f.ada ? '' : 'utama'}">Simpan token</button>${f.ada && h`<button type="button" class="t" id="cekf">Cek sambungan</button><button type="button" class="t" id="ujif">Kirim pesan uji</button><button type="button" class="tautan merah" id="hapusf">Hapus token</button>`}</div></form>
    <form id="fingat"><h2>Pengingat utang</h2><label>Nota dianggap jatuh tempo setelah berapa hari<input name="tempo_hari" type="number" min="0" max="365" step="1" required value="${s.tempo_hari}"></label><label>Isi pesan<textarea name="pesan_tagih" rows="7" maxlength="2000">${s.pesan_tagih}</textarea><span class="kecil redup">{nama}, {toko}, {tagihan}, dan {jumlah_nota} diganti otomatis. Kosongkan untuk memakai kalimat bawaan.</span></label><button class="t">Simpan pengingat</button><p class="kecil redup" style="margin-top:.7rem">Pengingat dikirim dari menu Pelanggan, tombol Ingatkan jatuh tempo. Tidak ada yang terkirim sendiri.</p></form>
    ${f.pesan.length > 0 && h`<details><summary>Pesan terakhir</summary><div class="tabel gulung" style="max-height:260px"><table><tbody>${f.pesan.map(p => h`<tr><td>${tgl(p.waktu)} ${jam(p.waktu)}<div class="kecil redup">${{ nota: 'Nota', tagihan: 'Pengingat', uji: 'Uji', balasan: 'Balasan pesanan' }[p.jenis]} ke ${p.nama || p.nomor}</div>${p.keterangan && h`<div class="kecil">${p.keterangan}</div>`}</td><td class="k"><span class="cap ${WARNA[p.status] || 'utang'}">${p.status === 'terkirim' ? 'Diterima Fonnte' : p.status === 'gagal' ? 'Gagal' : 'Tidak pasti'}</span></td></tr>`)}</tbody></table></div></details>`}`);
  const salah = $('.salah', a), ulang = async i => { await segarkan(); await gambarFonnte(a, i); };
  $('#ftoken', a).onsubmit = e => { e.preventDefault(); aksi($('button', e.target), async () => { await ulang(await api('fonnte', { token: e.target.token.value })); kabar('Token Fonnte disimpan.'); }, salah); };
  $('#fingat', a).onsubmit = e => { e.preventDefault(); aksi($('button', e.target), async () => { await api('pengingat', Object.fromEntries(new FormData(e.target))); await ulang(); kabar('Pengingat disimpan.'); }, salah); };
  if (!f.ada) return;
  $('#cekf', a).onclick = e => aksi(e.target, async () => gambarFonnte(a, await api('cek-fonnte', {})), salah);
  $('#ujif', a).onclick = e => aksi(e.target, () => kirimWa('uji', 0, () => gambarFonnte(a)), salah);
  $('#hapusf', a).onclick = () => formDialog('Hapus token Fonnte?', h`<p>Tombol WA kembali membuka aplikasi WhatsApp biasa.</p>`, async () => { await api('fonnte', { hapus: 1 }); $('#dialog').close(); await ulang(); }, 'Hapus');
}
async function halAtur() {
  const m = utama(), orang = await api('pengguna'), s = S.setelan;
  isi(m, h`<div class="kepala"><h1>Pengaturan</h1></div><div class="kolom2">
    <form class="kotak" id="toko"><h2>Toko dan struk</h2><div class="salah" role="alert"></div><label>Nama toko<input name="toko" required value="${s.toko}"></label><label>Alamat<input name="alamat" value="${s.alamat}"></label><label>Nomor HP<input name="hp" value="${s.hp}"></label><label>Kalimat penutup struk<input name="kaki" value="${s.kaki}"></label>
      <label>Lebar kertas struk<select name="kertas"><option value="80">80 mm</option><option value="58" ${s.kertas === '58' ? h`selected` : ''}>58 mm</option></select></label><label>Pencocokan pajak: cari pembelian berapa hari sebelum tanggal faktur<input name="pajak_hari" type="number" inputmode="numeric" min="0" max="365" step="1" required value="${s.pajak_hari}"><span class="kecil redup">Pembelian di hari yang sama ikut dicari. Isi 0 untuk hari yang sama saja. Pasangan yang sudah disimpan tidak berubah.</span></label><label class="cek"><input type="checkbox" name="stok_minus" value="1" ${s.stok_minus === '1' ? h`checked` : ''}>Boleh menjual walau stok di catatan kurang</label><button class="t utama">Simpan</button></form>
    <section class="kotak"><h2>Pengguna</h2><div class="tabel" style="margin-bottom:1rem"><table><tbody>${orang.map(o => h`<tr><td><b>${o.nama}</b><div class="kecil redup">${o.username}</div></td><td>${o.peran === 'admin' ? 'Admin' : 'Karyawan'}<div class="kecil redup">${o.peran === 'admin' ? 'Semua menu' : o.menu.map(k => HAL[k][0]).join(', ')}</div>${!o.aktif && h`<span class="cap batal">Nonaktif</span>`}</td><td class="k"><button class="tautan" data-o="${o.id}">Ubah</button></td></tr>`)}</tbody></table></div><button class="t" id="orang">Tambah pengguna</button><p class="kecil redup" style="margin-top:.7rem">Admin membuka semua menu. Karyawan hanya membuka menu yang dicentang. Membatalkan nota, menghapus data, mengubah barang dan stok, serta Pengaturan tetap hanya untuk admin.</p></section>
    <section class="kotak" id="logotoko"></section>
    <section class="kotak" id="fonnte"></section>
    <section class="kotak" id="setwa"></section>
    <section class="kotak" id="agen"></section>
    <section class="kotak"><h2>Impor dari Accurate</h2><p>Pilih sekaligus: Daftar Barang, Daftar Pelanggan, Daftar Pemasok, Rincian Penjualan per Pelanggan, dan Rincian Pembelian per Pemasok (.xlsx).</p><p class="kecil redup">Bisa diulang dengan ekspor terbaru selama belum ada transaksi di aplikasi ini. Data impor sebelumnya akan diganti.</p><div class="salah" role="alert"></div><label>Berkas<input type="file" id="berkas" multiple accept=".xlsx"></label><button class="t" id="periksa">Periksa berkas</button><div id="hasil"></div></section>
    <section class="kotak"><h2>Cadangan data</h2><p>Unduh seluruh data toko secara rutin, lalu simpan di tempat lain.</p><a class="t" style="display:inline-block;text-decoration:none;color:inherit" href="api.php?r=cadangan">Unduh cadangan</a></section></div>`);
  gambarLogo($('#logotoko', m));
  aksi(null, () => gambarFonnte($('#fonnte', m)));
  aksi(null, () => gambarSetWa($('#setwa', m)));
  aksi(null, () => gambarAgen($('#agen', m)));
  $('#toko', m).onsubmit = e => { e.preventDefault(); const f = e.target; aksi($('.utama', f), async () => { await api('setelan', { stok_minus: '0', ...Object.fromEntries(new FormData(f)) }); await segarkan(); buka(); kabar('Pengaturan disimpan.'); }, $('.salah', f)); };
  const fo = (o = { aktif: 1, peran: 'kasir' }) => { const d = formDialog(o.id ? 'Ubah pengguna' : 'Tambah pengguna', h`<label>Nama<input name="nama" required value="${o.nama}"></label><label>Nama pengguna<input name="username" required autocapitalize="none" value="${o.username}"></label><label>${o.id ? 'Kata sandi baru (kosongkan jika tetap)' : 'Kata sandi, minimal 8 huruf atau angka'}<input name="sandi" type="password" autocomplete="new-password" minlength="8" ${o.id ? '' : h`required`}></label><label>Peran<select name="peran"><option value="kasir">Karyawan, menu dipilih</option><option value="admin" ${o.peran === 'admin' ? h`selected` : ''}>Admin, semua menu</option></select></label><fieldset id="hak"><legend>Menu yang boleh dibuka</legend><div class="centang">${Object.keys(HAL).filter(k => k !== 'pengaturan' && k !== 'log').map(k => h`<label class="cek"><input type="checkbox" data-m="${k}" ${(o.peran === 'admin' || !o.menu ? BAWAAN : o.menu).includes(k) ? h`checked` : ''}>${k === 'struk' ? 'Biaya: Scan struk' : HAL[k][0]}</label>`)}</div><p class="kecil redup">Dashboard dan Laporan menampilkan laba. Dashboard, Laporan, Pembelian, dan Stock opname menampilkan harga modal. Biaya dan Laporan menampilkan pengeluaran gaji.</p></fieldset><label class="cek"><input type="checkbox" name="aktif" value="1" ${o.aktif ? h`checked` : ''}>Aktif</label>`, async f => { await api('pengguna', { ...f, id: o.id, menu: $$('[data-m]:checked', d).map(c => c.dataset.m) }); d.close(); await segarkan(); buka(); });
    const p = $('[name=peran]', d), lihat = () => $('#hak', d).hidden = p.value === 'admin'; p.onchange = lihat; lihat(); };
  $('#orang', m).onclick = () => fo();
  $$('[data-o]', m).forEach(b => b.onclick = () => fo(orang.find(o => o.id == b.dataset.o)));
  const salah = $('#berkas', m).closest('section').querySelector('.salah');
  const kirim = simpan => { const f = new FormData(); for (const x of $('#berkas', m).files) f.append('berkas[]', x); if (simpan) f.append('simpan', '1'); return api('impor', f); };
  $('#berkas', m).onchange = () => isi($('#hasil', m), '');
  $('#periksa', m).onclick = e => aksi(e.target, async () => {
    if (!$('#berkas', m).files.length) throw new Error('Pilih berkasnya dulu.');
    isi($('#hasil', m), '');
    const r = await kirim(false), p = (j, x, sb) => h`<tr><td>${j}</td><td class="k">${x}</td><td class="k">${sb}</td></tr>`, u = x => [n(x.terbuka + x.saldo_lama), rp(x.sisa + x.nilai_saldo_lama)];
    isi($('#hasil', m), h`<br><table><tbody>${p('Barang', n(r.barang.jumlah), 'stok ' + rp(r.barang.nilai_stok))}${p('Pelanggan', n(r.penjualan.orang), '')}${p('Nota penjualan', n(r.penjualan.faktur), rp(r.penjualan.nilai))}${p('Utang pelanggan', ...u(r.penjualan))}${p('Pemasok', n(r.pembelian.orang), '')}${p('Pembelian', n(r.pembelian.faktur), rp(r.pembelian.nilai))}${p('Utang ke pemasok', ...u(r.pembelian))}${r.penjualan.dobel.jumlah ? p('Nota dobel, dilewati', n(r.penjualan.dobel.jumlah), rp(r.penjualan.dobel.nilai)) : ''}</tbody></table>
      ${r.catatan.length > 0 && h`<details style="margin:.8rem 0"><summary>${r.catatan.length} hal perlu diperiksa</summary><ul class="kecil">${r.catatan.map(c => h`<li>${c}</li>`)}</ul></details>`}<br><button class="t utama" id="simpanimpor">Simpan data ini</button>`);
    $('#simpanimpor', m).onclick = ev => aksi(ev.target, async () => { await kirim(true); await segarkan(); K = notaBaru(); isi($('#hasil', m), h`<p class="tebal" style="margin-top:1rem">Data sudah masuk.</p>`); kabar('Impor selesai.'); }, salah);
  }, salah);
}

mulai().catch(e => { if (S.saya || !$('.gerbang')) isi($('#app'), h`<p class="muat">${e.message}</p>`); });
