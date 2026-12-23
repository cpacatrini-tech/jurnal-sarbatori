// Interfața aplicației: formularele se construiesc din app.config.json.
// Fără framework și fără pas de build: se urcă pe server așa cum e.
'use strict';

const API = 'api/index.php?r=';
const S = {
  cfg: null,
  token: storeGet('token'),
  me: null,
  entries: storeGet('entries') || [],
};
const root = document.getElementById('app');

// ---------- utilitare ----------

function storeGet(k) { try { return JSON.parse(localStorage.getItem('as_' + k)); } catch (e) { return null; } }
function storeSet(k, v) { try { localStorage.setItem('as_' + k, JSON.stringify(v)); } catch (e) { toast('Memoria telefonului e plină. Conectează-te la internet ca să trimiți înregistrările.'); } }
function storeDel(k) { try { localStorage.removeItem('as_' + k); } catch (e) { /* nimic */ } }

/** Creează un element. Textul intră mereu ca text, niciodată ca HTML. */
function el(tag, attrs, ...kids) {
  const n = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs || {})) {
    if (v === null || v === undefined || v === false) continue;
    if (k === 'class') n.className = v;
    else if (k === 'text') n.textContent = v;
    else if (k.startsWith('on')) n.addEventListener(k.slice(2), v);
    else if (k === 'value') n.value = v;
    else if (k === 'checked') n.checked = !!v;
    else n.setAttribute(k, v === true ? '' : v);
  }
  for (const kid of kids.flat()) {
    if (kid === null || kid === undefined || kid === false) continue;
    n.append(kid instanceof Node ? kid : document.createTextNode(String(kid)));
  }
  return n;
}

/** Tema unei aplicații (assets/theme.js, opțional) poate asculta aceste evenimente. */
function emit(name, detail) {
  try { document.dispatchEvent(new CustomEvent('app:' + name, { detail })); } catch (e) { /* fără temă */ }
}

function screen(...kids) {
  root.replaceChildren(...kids.flat().filter((k) => k !== null && k !== undefined && k !== false));
  window.scrollTo(0, 0);
}

let toastTimer = null;
function toast(msg) {
  let t = document.getElementById('toast');
  if (!t) { t = el('div', { id: 'toast', role: 'status' }); document.body.append(t); }
  t.textContent = msg;
  t.classList.add('vizibil');
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => t.classList.remove('vizibil'), 3500);
}

function uuid() {
  if (crypto.randomUUID) return crypto.randomUUID();
  const b = crypto.getRandomValues(new Uint8Array(16));
  b[6] = (b[6] & 0x0f) | 0x40; b[8] = (b[8] & 0x3f) | 0x80;
  const h = [...b].map((x) => x.toString(16).padStart(2, '0')).join('');
  return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`;
}

function fmtDate(iso) {
  const d = new Date(iso);
  return isNaN(d) ? '' : d.toLocaleString('ro-RO', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
}

function localInputValue(date, withTime) {
  const p = (x) => String(x).padStart(2, '0');
  const s = `${date.getFullYear()}-${p(date.getMonth() + 1)}-${p(date.getDate())}`;
  return withTime ? `${s}T${p(date.getHours())}:${p(date.getMinutes())}` : s;
}

class ApiError extends Error {
  constructor(status, data) { super(data.error || 'Eroare'); this.status = status; this.data = data; }
}

async function api(route, opts = {}) {
  const headers = {};
  if (S.token) headers['X-Session-Token'] = S.token;
  let body;
  if (opts.form) body = opts.form;
  else if (opts.body !== undefined) { headers['Content-Type'] = 'application/json'; body = JSON.stringify(opts.body); }
  const res = await fetch(API + route, { method: opts.method || (body ? 'POST' : 'GET'), headers, body });
  if (opts.raw) {
    if (!res.ok) throw new ApiError(res.status, {});
    return res;
  }
  const data = await res.json().catch(() => ({}));
  if (!res.ok) {
    if (res.status === 401 && route !== 'auth/code' && !route.startsWith('auth/email')) { logoutLocal(); }
    throw new ApiError(res.status, data);
  }
  return data;
}

function logoutLocal() {
  S.token = null; S.me = null; S.entries = [];
  storeDel('token'); storeDel('entries');
}

// ---------- coadă pentru lucru fără internet ----------

function queue() { return storeGet('queue') || []; }
function setQueue(q) { storeSet('queue', q); }

let syncing = false;
async function sync() {
  if (syncing || !S.token || !navigator.onLine) return;
  syncing = true;
  try {
    let q = queue();
    while (q.length) {
      const item = q[0];
      try {
        for (const [field, list] of Object.entries(item.photos || {})) {
          const ids = item.data[field] || [];
          while (list.length) {
            const blob = dataUrlToBlob(list[0]);
            const form = new FormData();
            form.append('photo', blob, 'foto.jpg');
            const r = await api('upload', { method: 'POST', form });
            ids.push(r.id);
            list.shift();
            item.data[field] = ids;
            setQueue([item, ...q.slice(1)]);
          }
        }
        await api('entries', { body: { client_uuid: item.client_uuid, type: item.type, data: item.data, created_at: item.created_at, update: !!item.update } });
        // Ce a plecat (cu identificatorii fotografiilor urcate), pentru completările care urmează.
        S.sent = S.sent || {}; S.sent[item.client_uuid] = item.data;
        q = queue().slice(1);
        setQueue(q);
      } catch (e) {
        if (e instanceof ApiError && e.status >= 400 && e.status < 500 && ![401, 403, 408, 429].includes(e.status)) {
          const failed = storeGet('failed') || [];
          failed.push({ item, error: e.message, fields: e.data.fields || null });
          storeSet('failed', failed);
          q = queue().slice(1);
          setQueue(q);
          toast('O înregistrare nu a putut fi trimisă: ' + e.message);
          continue;
        }
        break; // rețea sau server: reîncercăm mai târziu
      }
    }
  } finally {
    syncing = false;
  }
}

window.addEventListener('online', () => sync().then(() => S.view === 'home' && showHome()));

// ---------- fotografii ----------

// Fără fetch(dataURL): politica de securitate (CSP) permite fetch doar către propriul server.
function dataUrlToBlob(dataUrl) {
  const [head, b64] = dataUrl.split(',');
  const mime = (head.match(/data:([^;]+)/) || [])[1] || 'image/jpeg';
  const bin = atob(b64);
  const bytes = new Uint8Array(bin.length);
  for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
  return new Blob([bytes], { type: mime });
}

/** Micșorează poza în telefon. Recodarea elimină și datele EXIF (inclusiv locația GPS). */
async function resizeImage(file, max = 1600, quality = 0.8) {
  let img;
  if (window.createImageBitmap) {
    img = await createImageBitmap(file);
  } else {
    img = await new Promise((ok, ko) => {
      const i = new Image();
      i.onload = () => ok(i); i.onerror = ko;
      i.src = URL.createObjectURL(file);
    });
  }
  const scale = Math.min(1, max / Math.max(img.width, img.height));
  const c = document.createElement('canvas');
  c.width = Math.round(img.width * scale);
  c.height = Math.round(img.height * scale);
  c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
  return c.toDataURL('image/jpeg', quality);
}

// ---------- ecrane ----------

function header(title, back) {
  return el('header', { class: 'bara-sus' },
    back ? el('button', { class: 'inapoi', 'aria-label': 'Înapoi', onclick: back, text: '‹' }) : null,
    el('h1', { text: title }));
}

function showLogin() {
  S.view = 'login';
  const mode = (S.cfg.auth && S.cfg.auth.mode) || 'code';
  const err = el('p', { class: 'eroare', role: 'alert' });
  const parts = [header(S.cfg.app.name)];
  if (S.cfg.app.intro) parts.push(el('p', { class: 'intro', text: S.cfg.app.intro }));

  if (mode === 'code' || mode === 'both') {
    const len = Math.max(6, Math.min(16, Number((S.cfg.auth && S.cfg.auth.code_length) || 12)));
    const sample = 'X'.repeat(len).match(new RegExp('.{1,' + (len <= 9 ? 3 : 4) + '}', 'g')).join('-');
    const input = el('input', { id: 'cod', autocomplete: 'one-time-code', autocapitalize: 'characters', placeholder: sample, required: true });
    parts.push(el('form', {
      class: 'card', onsubmit: async (ev) => {
        ev.preventDefault(); err.textContent = '';
        try {
          const r = await api('auth/code', { body: { code: input.value } });
          S.token = r.token; storeSet('token', r.token); start();
        } catch (e) { err.textContent = e.message; }
      },
    }, el('label', { for: 'cod', text: 'Codul tău de participant' }), input, el('button', { text: 'Intră' })));
  }
  if (mode === 'email' || mode === 'both') {
    const email = el('input', { id: 'email', type: 'email', autocomplete: 'email', required: true });
    const code = el('input', { id: 'codemail', inputmode: 'numeric', autocomplete: 'one-time-code', maxlength: '6' });
    const step2 = el('div', { hidden: true }, el('label', { for: 'codemail', text: 'Codul primit pe email' }), code);
    const btn = el('button', { text: 'Trimite-mi un cod' });
    parts.push(el('form', {
      class: 'card', onsubmit: async (ev) => {
        ev.preventDefault(); err.textContent = '';
        try {
          if (step2.hidden) {
            await api('auth/email/request', { body: { email: email.value } });
            step2.hidden = false; btn.textContent = 'Intră'; code.focus();
            toast('Ți-am trimis un cod pe email.');
          } else {
            const r = await api('auth/email/verify', { body: { email: email.value, code: code.value } });
            S.token = r.token; storeSet('token', r.token); start();
          }
        } catch (e) { err.textContent = e.message; }
      },
    }, el('label', { for: 'email', text: 'Adresa ta de email' }), email, step2, btn));
  }
  parts.push(err);
  screen(...parts);
}

function paragraphs(text) {
  return String(text || '').split(/\n\s*\n/).map((p) => el('p', { text: p.trim() }));
}

function showConsent() {
  S.view = 'consent';
  const c = S.cfg.consent;
  const box = el('input', { type: 'checkbox', id: 'acord' });
  const err = el('p', { class: 'eroare', role: 'alert' });
  screen(
    header(c.title || 'Acordul tău'),
    el('div', { class: 'card text-acord' }, paragraphs(c.text)),
    el('form', {
      class: 'card', onsubmit: async (ev) => {
        ev.preventDefault();
        if (!box.checked) { err.textContent = 'Bifează acordul ca să continui.'; return; }
        try { await api('consent', { body: { version: c.version, accept: true } }); start(); } catch (e) { err.textContent = e.message; }
      },
    },
    el('label', { class: 'bifa' }, box, c.checkbox_label || 'Am citit și sunt de acord să particip.'),
    el('button', { text: 'Continui' }), err),
    el('button', { class: 'link', text: 'Nu sunt de acord, ies', onclick: logout }),
  );
}

function entryTypeById(id) { return S.cfg.entry_types.find((t) => t.id === id); }
// Tipurile cu "setup": true (de exemplu „Despre tine”) se completează o singură dată, la început,
// și nu apar printre capitolele de pe prima pagină.
function dailyTypes() { return S.cfg.entry_types.filter((t) => !t.setup); }
function setupTypeTodo() {
  const all = [...queue(), ...S.entries];
  return S.cfg.entry_types.find((t) => t.setup && !all.some((e) => e.type === t.id) && !storeGet('sarit_' + t.id));
}
function afterSetupStep() {
  const t = setupTypeTodo();
  if (t) showForm(t); else if (needsSetup()) showSetup(); else showHome();
}

function summary(entry) {
  const type = entryTypeById(entry.type);
  if (!type) return '';
  for (const f of type.fields) {
    const v = entry.data[f.id];
    if (v === undefined || v === null || v === '') continue;
    if (f.type === 'text' || f.type === 'longtext') return String(v).slice(0, 80);
    if (f.type === 'choice') { const o = (f.options || []).find((x) => x.value === v); if (o) return o.label; }
  }
  return '';
}

function studyPeriod() {
  const p = S.cfg.app && S.cfg.app.period;
  if (!p || !p.start || !p.end) return null;
  const d = (s) => { const [y, m, z] = s.split('-').map(Number); return new Date(y, m - 1, z); };
  const today = new Date(); today.setHours(0, 0, 0, 0);
  const start = d(p.start), end = d(p.end);
  return { day: Math.round((today - start) / 864e5) + 1, total: Math.round((end - start) / 864e5) + 1, start, end };
}

function periodCard(items) {
  const p = studyPeriod();
  const counts = dailyTypes().map((t) => [t, items.filter((e) => e.type === t.id).length]).filter(([, n]) => n);
  // count_label: ["masă", "mese"] dă „1 masă, 3 mese”; fără el, „3 × Eticheta”.
  const say = (t, n) => (Array.isArray(t.count_label) ? `${n} ${n === 1 ? t.count_label[0] : t.count_label[1]}` : `${n} × ${t.label.toLowerCase()}`);
  const tally = counts.length ? 'Ai notat până acum: ' + counts.map(([t, n]) => say(t, n)).join(', ') : 'Încă nu ai notat nimic.';
  if (!p) return el('p', { class: 'intro', text: tally });
  const fmt = (x) => x.toLocaleDateString('ro-RO', { day: 'numeric', month: 'long' });
  let title, pct;
  if (p.day < 1) { title = `Jurnalul începe pe ${fmt(p.start)}.`; pct = 0; }
  else if (p.day > p.total) { title = 'Perioada jurnalului s-a încheiat. Mulțumim!'; pct = 100; }
  else { title = `Ziua ${p.day} din ${p.total}`; pct = Math.round(p.day / p.total * 100); }
  return el('div', { class: 'perioada' },
    el('strong', { text: title }),
    el('div', { class: 'bara-progres', role: 'progressbar', 'aria-valuenow': String(pct), 'aria-valuemin': '0', 'aria-valuemax': '100' }, el('i', { 'data-w': String(pct) })),
    el('small', { text: `${fmt(p.start)} – ${fmt(p.end)} · ${tally}` }));
}

// ---------- aplicația pe ecranul telefonului ----------
// Android/Chrome oferă evenimentul beforeinstallprompt; pe iPhone se adaugă manual, din Safari.
let installPrompt = null;
window.addEventListener('beforeinstallprompt', (e) => {
  e.preventDefault();
  installPrompt = e;
  if (S.view === 'setup') showSetup();
  if (S.view === 'home' && S.cfg && S.cfg.app.home === 'modern') showHomeModern();
});
window.addEventListener('appinstalled', () => { installPrompt = null; storeSet('instalat', true); if (S.view === 'setup') showSetup(); if (S.view === 'home') showHome(); });

function isStandalone() {
  return window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
}

function installCard(withLater = true) {
  if (isStandalone() || storeGet('instalat') || (withLater && storeGet('fara_instalare'))) return null;
  const ios = /iPad|iPhone|iPod/.test(navigator.userAgent);
  const later = withLater ? el('button', { class: 'link', text: 'Nu acum', onclick: () => { storeSet('fara_instalare', true); showHome(); } }) : null;
  if (installPrompt) {
    return el('div', { class: 'install-card' },
      el('button', { class: 'activeaza', text: '📲 Pune aplicația pe ecranul telefonului', onclick: async () => {
        installPrompt.prompt();
        const r = await installPrompt.userChoice.catch(() => null);
        installPrompt = null;
        if (r && r.outcome === 'accepted') storeSet('instalat', true);
        if (S.view === 'setup') showSetup(); else showHome();
      } }),
      el('small', { text: 'O găsești apoi ca pe orice aplicație, cu iconița ei.' }), later);
  }
  if (ios) {
    return el('div', { class: 'install-card' },
      el('strong', { text: '📲 Pune aplicația pe ecranul telefonului' }),
      el('ol', {},
        el('li', { text: 'În Safari, apasă butonul Partajează (pătratul cu săgeata în sus, jos pe ecran).' }),
        el('li', { text: 'Alege „Adaugă pe ecranul principal”, apoi „Adaugă”.' }),
        el('li', { text: 'Deschide de acum jurnalul de pe iconița nouă.' })),
      later);
  }
  return el('div', { class: 'install-card' },
    el('strong', { text: '📲 Pune aplicația pe ecranul telefonului' }),
    el('small', { text: 'Din meniul browserului (⋮ sau ⋯), alege „Adaugă pe ecranul de pornire” sau „Instalează aplicația”.' }), later);
}

// ---------- ecranul de început ----------
function needsSetup() {
  if (storeGet('setup_gata')) return false;
  const push = S.cfg.reminder && S.cfg.reminder.push && pushState() !== 'nesuportat';
  return !isStandalone() || push;
}

function showSetup() {
  S.view = 'setup';
  const parts = [];
  const inst = installCard(false);
  if (inst) parts.push(el('h2', { text: '1. Aplicația, la îndemână' }), inst);
  if (S.cfg.reminder && S.cfg.reminder.push) parts.push(el('h2', { text: (inst ? '2. ' : '') + (S.cfg.reminder.slots && S.cfg.reminder.slots.length > 1 ? 'Notificările zilnice' : 'Un memento seara') }), pushCard());
  screen(
    header('Încă un pas'),
    el('p', { class: 'intro', text: 'Două lucruri care te ajută să nu uiți de jurnal. Le poți schimba oricând din „Datele mele”.' }),
    ...parts,
    el('button', { class: 'gata', text: 'Gata, mergi la jurnal', onclick: () => { storeSet('setup_gata', true); showHome(); } }),
  );
}

// ---------- notificări push ----------
// iPhone: merge doar cu aplicația adăugată pe ecranul principal (iOS 16.4+).
function pushState() {
  const ios = /iPad|iPhone|iPod/.test(navigator.userAgent);
  const standalone = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
  if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) return ios && !standalone ? 'ios-instaleaza' : 'nesuportat';
  if (Notification.permission === 'denied') return 'refuzat';
  return 'posibil';
}

function urlB64ToBytes(s) {
  const pad = '='.repeat((4 - (s.length % 4)) % 4);
  const raw = atob((s + pad).replace(/-/g, '+').replace(/_/g, '/'));
  return Uint8Array.from([...raw].map((c) => c.charCodeAt(0)));
}

async function currentSub() {
  try { const reg = await navigator.serviceWorker.ready; return await reg.pushManager.getSubscription(); } catch (e) { return null; }
}

async function enablePush() {
  const perm = await Notification.requestPermission();
  if (perm !== 'granted') { toast('Fără permisiune, nu pot trimite mementoul.' + calAlt()); return false; }
  const { key } = await api('push/key');
  const reg = await navigator.serviceWorker.ready;
  const sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: urlB64ToBytes(key) });
  await api('push/subscribe', { body: sub.toJSON() });
  return true;
}

/** Trimite la mementoul din calendar doar dacă aplicația îl are. */
function calAlt() {
  return S.cfg.reminder && S.cfg.reminder.calendar !== false ? ' Poți folosi mementoul din calendar.' : '';
}

function pushCard() {
  const r = S.cfg.reminder, ora = r.time || '20:00';
  const multi = Array.isArray(r.slots) && r.slots.length > 1;
  const when = multi ? r.slots.map((x) => x.time).join(' și ') : ora;
  const box = el('div', { class: 'push-card' });
  const draw = async () => {
    const st = pushState();
    if (st === 'ios-instaleaza') {
      box.replaceChildren(el('strong', { text: `🔔 Memento la ${ora}` }), el('small', { text: 'Pe iPhone, notificările merg după ce adaugi aplicația pe ecranul principal: butonul Partajează din Safari, apoi „Adaugă pe ecranul principal”. Deschide-o de acolo și revino aici.' }));
      return;
    }
    if (st === 'nesuportat') { box.replaceChildren(el('small', { text: 'Telefonul acesta nu primește notificări din aplicații web.' + calAlt() })); return; }
    if (st === 'refuzat') { box.replaceChildren(el('small', { text: 'Notificările sunt blocate pentru această aplicație, din setările telefonului sau ale browserului. Le poți porni de acolo, apoi revino aici.' + calAlt() })); return; }
    const sub = await currentSub();
    if (sub) {
      box.replaceChildren(el('strong', { text: multi ? `🔔 Notificări pornite, la ${when}` : `🔔 Memento activ, seara la ${ora}` }), el('small', { text: r.summary || 'Îl primești doar în zilele în care n-ai notat încă nimic.' }),
        el('button', { class: 'link', text: multi ? 'Oprește notificările' : 'Oprește mementoul', onclick: async () => {
          try { await api('push/unsubscribe', { body: { endpoint: sub.endpoint } }); await sub.unsubscribe(); toast(multi ? 'Notificările au fost oprite.' : 'Mementoul a fost oprit.'); } catch (e) { handleError(e); }
          draw();
        } }));
    } else {
      box.replaceChildren(el('button', { class: 'activeaza', text: multi ? `🔔 Pornește notificările (${when})` : `🔔 Vreau un memento seara, la ${ora}`, onclick: async (ev) => {
        ev.target.disabled = true;
        try { if (await enablePush()) toast(multi ? `Gata! Primești notificările la ${when}.` : `Gata! Te anunț seara, la ${ora}, dacă n-ai notat nimic.`); } catch (e) { toast('Nu am putut porni notificările.' + calAlt()); }
        draw();
      } }), el('small', { text: r.summary || 'Doar în zilele în care n-ai notat încă nimic.' }));
    }
  };
  draw();
  return box;
}

// ---------- profilul participantului ----------
// Se calculează în telefon, din înregistrările lui; nimic nou nu pleacă spre server.
function profileTeaser() {
  const p = S.cfg.profile, per = studyPeriod();
  const n = [...queue(), ...S.entries].filter((e) => !(entryTypeById(e.type) || {}).setup).length;
  if (p.teaser) return p.teaser;
  if (per && per.day <= per.total) return `${p.subtitle || 'Se construiește din ce notezi.'} Versiunea finală, pe ${per.end.toLocaleDateString('ro-RO', { day: 'numeric', month: 'long' })}. Până acum: ${n} înregistrări.`;
  return p.subtitle || 'Se construiește din ce notezi.';
}

function fieldDef(path) {
  const [tid, fid] = path.split('.');
  const t = entryTypeById(tid);
  return { t, f: t && t.fields.find((x) => x.id === fid) };
}

function optLabel(f, v) {
  const o = (f.options || []).find((x) => x.value === v);
  return o ? o.label : (f.type === 'boolean' ? (v ? 'Da' : 'Nu') : String(v));
}

function profileItem(item, all) {
  const box = el('section', { class: 'profil-item' }, el('h2', { text: item.label }));
  if (item.kind === 'count') {
    const n = all.filter((e) => e.type === item.type).length;
    box.append(el('p', { class: 'mare', text: String(n) }), item.note ? el('small', { text: item.note }) : '');
    return box;
  }
  const { t, f } = fieldDef(item.field);
  if (!f) return null;
  const vals = all.filter((e) => e.type === t.id).map((e) => e.data[f.id]).filter((v) => v !== undefined && v !== null && v !== '');
  if (!vals.length) { box.append(el('p', { class: 'ajutor', text: 'Încă nimic aici.' })); return box; }
  if (item.kind === 'top') {
    const c = new Map();
    vals.flat().forEach((v) => c.set(v, (c.get(v) || 0) + 1));
    const top = [...c.entries()].sort((a, b) => b[1] - a[1]).slice(0, item.n || 5);
    const max = top[0][1];
    top.forEach(([v, n]) => {
      const bar = el('i'); bar.style.width = Math.round(n / max * 100) + '%';
      box.append(el('div', { class: 'profil-rand' }, el('span', { text: optLabel(f, v) }), el('span', { class: 'profil-bara' }, bar), el('b', { text: String(n) })));
    });
  } else if (item.kind === 'avg') {
    const nums = vals.map(Number).filter((x) => !isNaN(x));
    const avg = nums.reduce((a, b) => a + b, 0) / nums.length;
    box.append(el('p', { class: 'mare', text: avg.toFixed(1).replace('.', ',') }), el('small', { text: `din ${f.max || 5}, în medie, din ${nums.length} ${nums.length === 1 ? 'răspuns' : 'răspunsuri'}` }));
  } else {
    const list = el('ul', { class: 'profil-lista' });
    [...new Set(vals.flat().map((v) => String(v).trim()))].slice(0, item.n || 8).forEach((v) => list.append(el('li', { text: v })));
    box.append(list);
  }
  return box;
}

function showProfile() {
  S.view = 'profile';
  const p = S.cfg.profile, per = studyPeriod();
  const all = [...queue(), ...S.entries];
  const final = !per || per.day > per.total;
  screen(
    header(p.title || 'Profilul tău', showHome),
    el('p', { class: 'intro', text: final ? (p.final_text || 'Așa au arătat zilele tale, din ce ai notat.') : (p.draft_text || 'Profilul se completează pe măsură ce notezi. Aici e versiunea de până acum.') }),
    ...(p.items || []).map((i) => profileItem(i, all)).filter(Boolean),
    el('button', { class: 'secundar', text: 'Înapoi', onclick: showHome }),
  );
}

// Bulina de pe iconița aplicației: câte capitole mai sunt de completat azi (app.badge = "remaining_today").
// Merge pe aplicația instalată: Windows/macOS și iPhone (cu notificările permise); unde nu e suportată, nu face nimic.
function updateBadge() {
  if (!S.cfg || S.cfg.app.badge !== 'remaining_today' || !('setAppBadge' in navigator)) return;
  const today = new Date().toDateString();
  const all = [...queue(), ...S.entries];
  const left = dailyTypes().filter((t) => !all.some((e) => e.type === t.id && new Date(e.created_at).toDateString() === today)).length;
  (left ? navigator.setAppBadge(left) : navigator.clearAppBadge()).catch(() => {});
}

async function showHome() {
  // Scurtăturile din manifest (apăsare lungă pe iconiță) deschid direct un formular: ./#nou=<id>
  const jump = location.hash.match(/^#nou=([\w-]+)$/);
  if (jump) {
    history.replaceState(null, '', location.pathname + location.search);
    const t = entryTypeById(jump[1]);
    if (t) { if (t.sections) showQuick(t); else showForm(t); return; }
  }
  if (S.cfg.app.home === 'modern') { showHomeModern(); return; }
  S.view = 'home';
  const pending = queue();
  const list = el('ul', { class: 'lista' });
  // app.home_recent: "today" = pe prima pagină doar înregistrările de azi (secțiunea dispare dacă nu e niciuna).
  const onlyToday = S.cfg.app.home_recent === 'today';
  const recentBox = el('section', { class: 'recente' });
  const render = () => {
    const today = new Date().toDateString();
    const items = [
      ...pending.map((p) => ({ ...p, pending: true })),
      ...S.entries,
    ].filter((e) => !onlyToday || new Date(e.created_at).toDateString() === today).slice(0, 30);
    recentBox.hidden = onlyToday && !items.length;
    list.replaceChildren(...(items.length ? items.map((e) => {
      const type = entryTypeById(e.type);
      return el('li', {},
        el('span', { class: 'tip', text: (type && (type.icon ? type.icon + ' ' : '') + type.label) || e.type }),
        el('span', { class: 'cand', text: fmtDate(e.created_at) + (e.pending ? ' · netrimis' : '') }),
        el('span', { class: 'rezumat', text: summary(e) }));
    }) : [el('li', { class: 'gol', text: 'Încă nu ai nicio înregistrare.' })]));
  };
  recentBox.append(el('h2', { text: onlyToday ? 'Ce ai notat azi' : 'Ultimele înregistrări' }), list);
  render();
  // Capitolele cu înregistrări azi (după ora telefonului) apar colorate, cu numărul lor.
  const todayKey = new Date().toDateString();
  const todayCount = (tid) => [...queue(), ...S.entries].filter((e) => e.type === tid && new Date(e.created_at).toDateString() === todayKey).length;
  const makeButtons = () => dailyTypes().map((t) => {
    const n = todayCount(t.id);
    return el('button', { class: 'tip-nou' + (n ? ' azi' : ''), onclick: () => showForm(t) },
      t.icon ? el('span', { class: 'icon', text: t.icon }) : null,
      el('span', { class: 'tip-text' }, el('strong', { text: t.label }), t.description ? el('small', { text: t.description }) : null),
      n ? el('span', { class: 'azi-bifa', text: `✓ azi: ${n}` }) : null);
  });
  const buttons = makeButtons();
  updateBadge();
  const card = el('div');
  const drawCard = () => {
    card.replaceChildren(periodCard([...queue(), ...S.entries]));
    // Lățimea barei se pune din script: politica de securitate nu permite style="..." în HTML.
    card.querySelectorAll('[data-w]').forEach((i) => { i.style.width = i.dataset.w + '%'; });
  };
  drawCard();
  screen(
    header(S.cfg.app.name),
    card,
    el('section', { class: 'noi' }, el('h2', { text: S.cfg.app.add_label || 'Adaugă' }), buttons),
    S.cfg.profile ? el('button', { class: 'profil-card', onclick: showProfile },
      el('strong', { text: S.cfg.profile.title || 'Profilul tău' }),
      el('small', { text: profileTeaser() })) : null,
    S.cfg.reminder && S.cfg.reminder.calendar !== false ? el('a', { class: 'buton secundar memento', href: API + 'reminder.ics' }, '📅 ' + (S.cfg.reminder.button || 'Pune un memento zilnic în calendar')) : null,
    pending.length ? el('p', { class: 'atentie', text: `${pending.length} înregistrări așteaptă internetul ca să fie trimise.` }) : null,
    recentBox,
    el('nav', { class: 'jos' },
      S.cfg.ai && S.cfg.ai.enabled ? el('button', { class: 'secundar', text: S.cfg.ai.label, onclick: showAsk }) : null,
      el('button', { class: 'secundar', text: 'Datele mele', onclick: showMine })),
  );
  if (navigator.onLine) {
    try {
      await sync();
      const r = await api('entries');
      S.entries = r.entries; storeSet('entries', r.entries);
      if (S.view === 'home') { pending.length = 0; pending.push(...queue()); render(); drawCard(); const box = root.querySelector('.noi'); if (box) box.querySelectorAll('.tip-nou').forEach((b, i) => b.replaceWith(makeButtons()[i])); updateBadge(); }
    } catch (e) { handleError(e); }
  }
}

// ---------- prima pagină „modern”: ziua, acțiunea principală, mesele de azi, activitatea, profilul ----------
// app.home = "modern", app.primary = id-ul tipului principal (de obicei unul cu "sections").
let homeFetched = 0;
function showHomeModern() {
  S.view = 'home';
  const per = studyPeriod();
  const all = allEntries().filter((e) => !(entryTypeById(e.type) || {}).setup);
  const primary = entryTypeById(S.cfg.app.primary) || dailyTypes()[0];
  const others = dailyTypes().filter((t) => t !== primary);
  const now = new Date();
  const dayKey = (d) => d.toDateString();
  const byDay = new Map(); all.forEach((e) => { const k = dayKey(new Date(e.created_at)); byDay.set(k, (byDay.get(k) || 0) + 1); });

  let title;
  if (!per) title = el('h1', { class: 'zi-mare', text: S.cfg.app.name });
  else if (per.day < 1) title = el('h1', { class: 'zi-mare' }, 'Începem pe', el('br'), el('span', { text: per.start.toLocaleDateString('ro-RO', { day: 'numeric', month: 'long' }) }));
  else if (per.day > per.total) title = el('h1', { class: 'zi-mare' }, 'Jurnalul', el('br'), el('span', { text: 's-a încheiat' }));
  else title = el('h1', { class: 'zi-mare' }, `Ziua ${per.day} `, el('span', { text: `din ${per.total}` }));
  const segs = per ? el('div', { class: 'segmente', 'aria-hidden': 'true' }, ...Array.from({ length: per.total }, (_, i) => {
    const d = new Date(per.start); d.setDate(d.getDate() + i);
    return el('i', { class: byDay.get(dayKey(d)) ? 'plin' : (dayKey(d) === dayKey(now) ? 'azi' : '') });
  })) : null;

  const seen = new Set();
  const todayPrimary = all.filter((e) => e.type === primary.id && sameDay(e.created_at))
    .sort((a, b) => new Date(b.created_at) - new Date(a.created_at))
    .filter((e) => { const k = primary.title_field ? String(e.data[primary.title_field]) : e.client_uuid; if (seen.has(k)) return false; seen.add(k); return true; })
    .reverse();
  const main = el('button', { type: 'button', class: 'card-principal', onclick: () => (primary.sections ? showQuick(primary) : showForm(primary)) },
    el('small', { text: primary.home_eyebrow || 'Următorul pas' }),
    el('strong', { text: primary.home_title || primary.label }),
    el('span', { class: 'card-jos' }, el('span', { text: primary.home_note || primary.description || '' }), el('span', { class: 'sageata', 'aria-hidden': 'true', text: '→' })));

  const meals = todayPrimary.length ? el('section', { class: 'mesele-azi' },
    el('h2', { text: primary.home_today || 'Azi' }),
    ...todayPrimary.map((e) => {
      const n = primary.sections ? primary.sections.length : 0;
      const done = primary.sections ? primary.sections.filter((s) => sectionDone(s, e.data)).length : 0;
      const full = !primary.sections || done === n;
      // Notată doar în parte: „Continuă” duce la primul pas necompletat. Completă: bifă; se deschide pentru corectat.
      const next = primary.sections ? primary.sections.findIndex((s) => !sectionDone(s, e.data)) : -1;
      return el('button', { type: 'button', class: 'rand-masa', onclick: () => (primary.sections ? showSection(primary, e.client_uuid, next >= 0 ? next : 0) : null) },
        el('span', { class: 'rand-text' }, el('strong', { text: cap(entryTitle(primary, e)) }),
          el('small', { text: full ? sectionSummary(primary, primary.sections[0], e.data) : `Ai completat ${done} din ${n} pași. ${n - done === 1 ? 'Mai ai unul.' : `Mai ai ${n - done}.`}` })),
        el('span', { class: 'rand-dreapta' + (full ? ' gata' : ''), text: full ? '✓' : 'Continuă' }));
    })) : null;

  const tiles = el('div', { class: 'placi' }, ...others.map((t) => {
    const done = all.some((e) => e.type === t.id && sameDay(e.created_at));
    return el('button', { type: 'button', class: 'placa' + (done ? ' notat' : ''), onclick: () => showForm(t) },
      el('span', { class: 'placa-text', text: t.short_label || t.label }),
      el('span', { class: 'placa-sageata' + (done ? ' gata' : ''), 'aria-label': done ? 'notat azi' : null, 'aria-hidden': done ? null : 'true', text: done ? '✓' : '→' }));
  }));

  let week = null;
  if (per && per.day >= 1) {
    const first = Math.max(0, Math.min(per.day - 4, per.total - 7));
    week = el('section', { class: 'activitate' },
      el('div', { class: 'activitate-sus' }, el('h2', { text: 'Activitatea pe zile' })),
      el('div', { class: 'zile' }, ...Array.from({ length: Math.min(7, per.total) }, (_, i) => {
        const d = new Date(per.start); d.setDate(d.getDate() + first + i);
        const n = byDay.get(dayKey(d)) || 0;
        const isToday = dayKey(d) === dayKey(now);
        const bar = el('i'); bar.style.height = n ? Math.min(100, 30 + n * 18) + '%' : '';
        return el('span', { class: 'zi' + (n ? ' plin' : '') + (isToday ? ' azi' : ''), title: n ? `${n} înregistrări` : 'nimic notat' },
          el('span', { class: 'zi-bara' }, bar), el('small', { text: isToday ? 'azi' : d.toLocaleDateString('ro-RO', { weekday: 'short' }).replace('.', '') }));
      })));
  }

  const pct = profilePct();
  const prof = S.cfg.profile ? el('button', { type: 'button', class: 'profil-mic', onclick: showProfile },
    ringEl(pct, pct + '%'),
    el('span', {}, el('strong', { text: S.cfg.profile.title || 'Profilul tău' }), el('small', { text: mirrorLines(primary)[0] || profileTeaser() }))) : null;

  const pending = queue().length;
  // Pe Android, cât aplicația nu e instalată: o bandă cu butonul de instalare (dispare după instalare sau la ×).
  const installBand = installPrompt && !isStandalone() && !storeGet('banda_instalare_inchisa') ? el('div', { class: 'banda-instalare' },
    el('span', { text: 'Pune aplicația pe ecranul telefonului' }),
    el('button', { type: 'button', text: 'Instalează', onclick: async () => {
      installPrompt.prompt();
      try { await installPrompt.userChoice; } catch (e) { /* nimic */ }
      installPrompt = null; showHome();
    } }),
    el('button', { type: 'button', class: 'inchide', 'aria-label': 'Închide', text: '×', onclick: () => { storeSet('banda_instalare_inchisa', true); showHome(); } })) : null;
  screen(
    installBand,
    el('div', { class: 'sus-acasa' },
      el('span', { text: now.toLocaleDateString('ro-RO', { weekday: 'long', day: 'numeric', month: 'long' }) }),
      el('button', { type: 'button', class: 'eu', 'aria-label': 'Datele mele', onclick: showMine, text: 'Datele mele' })),
    title, segs,
    main,
    others.length ? el('h2', { text: S.cfg.app.add_label || 'Sau notează' }) : null, tiles,
    meals, week, prof,
    pending ? el('p', { class: 'atentie', text: pending === 1 ? 'O înregistrare așteaptă internetul ca să fie trimisă.' : `${pending} înregistrări așteaptă internetul ca să fie trimise.` }) : null,
  );
  updateBadge();
  if (navigator.onLine && Date.now() - homeFetched > 5000) {
    homeFetched = Date.now();
    (async () => {
      try {
        await sync();
        const r = await api('entries');
        S.entries = r.entries; storeSet('entries', r.entries);
        if (S.view === 'home') showHomeModern();
      } catch (e) { handleError(e); }
    })();
  }
}

// Dictare: browserul transformă vorbirea în text. Pe server ajunge doar textul, nu sunetul.
// O frază pe apăsare (continuous=false): pe Android, modul continuu dublează cuvintele.
const SpeechRec = window.SpeechRecognition || window.webkitSpeechRecognition;
function dictation(target) {
  if (!SpeechRec) return el('p', { class: 'ajutor', text: 'Poți dicta și cu microfonul de pe tastatura telefonului.' });
  let rec = null;
  const btn = el('button', { type: 'button', class: 'dicteaza', text: '🎤 Dictează' });
  const stop = () => { rec = null; btn.textContent = '🎤 Dictează'; btn.classList.remove('activ'); };
  btn.addEventListener('click', () => {
    if (rec) { rec.stop(); return; }
    rec = new SpeechRec();
    rec.lang = 'ro-RO'; rec.continuous = false; rec.interimResults = true;
    const base = target.value ? target.value.replace(/\s+$/, '') + ' ' : '';
    const max = Number(target.getAttribute('maxlength')) || 5000;
    rec.onresult = (e) => {
      const said = [...e.results].map((r) => r[0].transcript).join(' ');
      target.value = (base + said).slice(0, max);
      target.dispatchEvent(new Event('input', { bubbles: true }));
    };
    rec.onerror = (e) => toast(e.error === 'not-allowed' ? 'Permite accesul la microfon ca să poți dicta.' : 'Dictarea s-a oprit. Apasă din nou ca să continui.');
    rec.onend = stop;
    try { rec.start(); btn.textContent = '■ Oprește'; btn.classList.add('activ'); } catch (err) { stop(); }
  });
  return el('div', { class: 'dictare' }, btn, el('small', { text: 'Se păstrează doar textul, pe care îl poți corecta.' }));
}

function fieldInput(f) {
  const id = 'f_' + f.id;
  const wrap = el('div', { class: 'camp', 'data-field': f.id });
  const label = el('label', { for: id, class: 'eticheta', text: f.label + (f.required ? ' *' : '') });
  const help = f.help ? el('p', { class: 'ajutor', text: f.help }) : null;
  let get;
  let set = () => {};

  switch (f.type) {
    case 'text': {
      const i = (f.rows || 1) > 1
        ? el('textarea', { id, rows: String(f.rows), maxlength: String(f.max_length || 500), placeholder: f.placeholder || '' })
        : el('input', { id, maxlength: String(f.max_length || 500), placeholder: f.placeholder || '' });
      wrap.append(label, help || '', i, f.voice ? dictation(i) : ''); get = () => i.value.trim(); set = (v) => { i.value = v ?? ''; }; break;
    }
    case 'longtext': {
      const i = el('textarea', { id, rows: String(f.rows || 4), maxlength: String(f.max_length || 5000), placeholder: f.placeholder || '' });
      wrap.append(label, help || '', i, f.voice ? dictation(i) : ''); get = () => i.value.trim(); set = (v) => { i.value = v ?? ''; }; break;
    }
    case 'number': {
      const i = el('input', { id, type: 'number', inputmode: 'decimal', min: f.min, max: f.max, step: f.step || 'any' });
      wrap.append(label, help || '', i); get = () => (i.value === '' ? null : Number(i.value)); set = (v) => { i.value = v ?? ''; }; break;
    }
    case 'date':
    case 'datetime': {
      const withTime = f.type === 'datetime';
      const i = el('input', { id, type: withTime ? 'datetime-local' : 'date', value: f.default_now === false ? '' : localInputValue(new Date(), withTime) });
      wrap.append(label, help || '', i);
      get = () => (i.value ? (withTime ? new Date(i.value).toISOString() : i.value) : null);
      set = (v) => { if (v) i.value = withTime ? localInputValue(new Date(v), true) : v; };
      break;
    }
    case 'scale': {
      const min = f.min || 1; const max = f.max || 5;
      const fs = el('fieldset', { class: 'scala' }, el('legend', { class: 'eticheta', text: f.label + (f.required ? ' *' : '') }));
      if (help) fs.append(help);
      const row = el('div', { class: 'puncte' });
      for (let v = min; v <= max; v++) {
        row.append(el('label', {}, el('input', { type: 'radio', name: id, value: String(v) }), el('span', { text: String(v) })));
      }
      const labels = f.scale_labels || {};
      fs.append(row, el('div', { class: 'capete' }, el('small', { text: labels[min] || '' }), el('small', { text: labels[max] || '' })));
      wrap.append(fs);
      get = () => { const c = wrap.querySelector('input:checked'); return c ? Number(c.value) : null; };
      set = (v) => { wrap.querySelectorAll('input').forEach((x) => { x.checked = Number(x.value) === v; }); };
      break;
    }
    case 'choice':
    case 'multi':
    case 'boolean': {
      const opts = f.type === 'boolean' ? [{ value: true, label: 'Da' }, { value: false, label: 'Nu' }] : f.options;
      const fs = el('fieldset', { class: 'optiuni' }, el('legend', { class: 'eticheta', text: f.label + (f.required ? ' *' : '') }));
      // La întrebările cu mai multe răspunsuri se spune clar că se pot bifa mai multe.
      if (f.type === 'multi') fs.append(el('p', { class: 'mai-multe', text: f.multi_hint || 'Poți bifa mai multe.' }));
      if (help) fs.append(help);
      // default_by_date: {"12-24": 1, "*": 8} propune o variantă după ziua de azi (luna-ziua).
      let pre = null;
      if (f.default_by_date) {
        const t = new Date(), k = String(t.getMonth() + 1).padStart(2, '0') + '-' + String(t.getDate()).padStart(2, '0');
        pre = k in f.default_by_date ? f.default_by_date[k] : (f.default_by_date['*'] ?? null);
      }
      opts.forEach((o, i) => fs.append(el('label', { class: 'optiune' },
        el('input', { type: f.type === 'multi' ? 'checkbox' : 'radio', name: id, 'data-i': String(i), checked: pre !== null && o.value === pre }), el('span', { text: o.label }))));
      if (pre !== null && f.default_hint) fs.append(el('p', { class: 'ajutor', text: f.default_hint }));
      // La multi, o opțiune cu "exclusive": true (de ex. „Nimic”) le debifează pe celelalte, și invers.
      if (f.type === 'multi') {
        fs.addEventListener('change', (e) => {
          const box = e.target; if (!box.checked) return;
          const ex = !!opts[Number(box.dataset.i)].exclusive;
          fs.querySelectorAll('input:checked').forEach((x) => { if (x !== box && (ex || opts[Number(x.dataset.i)].exclusive)) x.checked = false; });
        });
      }
      wrap.append(fs);
      get = () => {
        const sel = [...wrap.querySelectorAll('input:checked')].map((x) => opts[Number(x.dataset.i)].value);
        return f.type === 'multi' ? sel : (sel.length ? sel[0] : null);
      };
      set = (v) => {
        const want = Array.isArray(v) ? v : [v];
        wrap.querySelectorAll('input').forEach((x) => { x.checked = want.includes(opts[Number(x.dataset.i)].value); });
      };
      break;
    }
    case 'photo': {
      const shots = [];
      const prev = el('div', { class: 'previzualizare' });
      // Două butoane: camera (capture) și galeria. Pe Android, un singur buton fără capture deschide adesea doar galeria.
      // "camera": false = doar galeria (de exemplu, pentru capturi de ecran).
      const add = async (input) => {
        const max = f.max_photos || 3;
        for (const file of input.files) {
          if (shots.length >= max) { toast(`Cel mult ${max} fotografii.`); break; }
          try { shots.push(await resizeImage(file)); } catch (e) { toast('Fotografia nu a putut fi citită.'); }
        }
        input.value = ''; redraw();
        wrap.dispatchEvent(new Event('change', { bubbles: true }));
      };
      const cam = el('input', { id: id + '_camera', type: 'file', accept: 'image/*', capture: 'environment', class: 'ascuns' });
      const gal = el('input', { id, type: 'file', accept: 'image/*', multiple: true, class: 'ascuns' });
      cam.addEventListener('change', () => add(cam));
      gal.addEventListener('change', () => add(gal));
      const withCam = f.camera !== false;
      const btns = el('div', { class: 'foto-butoane' },
        withCam ? el('label', { for: id + '_camera', class: 'buton secundar foto-buton', text: '📷 ' + (f.button || 'Fă o fotografie') }) : null,
        el('label', { for: id, class: 'buton secundar foto-buton', text: withCam ? (f.button_gallery || 'Alege din telefon') : '🖼️ ' + (f.button || 'Alege din telefon') }));
      const redraw = () => prev.replaceChildren(...shots.map((src, k) => el('div', { class: 'foto' },
        el('img', { src, alt: '' }),
        el('button', { type: 'button', 'aria-label': 'Șterge fotografia', text: '×', onclick: () => { shots.splice(k, 1); redraw(); wrap.dispatchEvent(new Event('change', { bubbles: true })); } }))));
      wrap.append(el('span', { class: 'eticheta', text: f.label + (f.required ? ' *' : '') }), help || '', btns, cam, gal, prev);
      get = () => shots.slice();
      break;
    }
    default:
      wrap.append(el('p', { class: 'eroare', text: 'Tip de câmp necunoscut: ' + f.type }));
      get = () => null;
  }
  const clear = () => wrap.classList.remove('lipsa');
  wrap.addEventListener('input', clear);
  wrap.addEventListener('change', clear);
  return { f, wrap, get, set };
}

function showForm(type, opts = {}) {
  S.view = 'form';
  const only = opts.fields ? new Set(opts.fields) : null;
  const fields = type.fields.filter((f) => !f.hidden && (!only || only.has(f.id))).map(fieldInput);
  // show_if: un câmp apare doar când alt câmp are una dintre valorile date.
  const byId = Object.fromEntries(fields.map((x) => [x.f.id, x]));
  const visible = (x) => {
    const c = x.f.show_if; if (!c) return true;
    const src = byId[c.field]; if (!src || !visible(src)) return false;
    const v = src.get(); const vals = Array.isArray(v) ? v : [v];
    // "filled": true = câmpul apare când celălalt are orice răspuns (de exemplu, o descriere după o fotografie).
    if (c.filled) return !isEmpty(v);
    return vals.some((y) => (c.in || []).includes(y));
  };
  const err = el('p', { class: 'eroare', role: 'alert' });
  const save = el('button', { text: opts.saveLabel || type.save_label || 'Salvează' });
  const counter = el('span', { class: 'contor' });
  const isEmpty = isEmptyVal;
  // Ciorna: dacă formularul e închis la jumătate, se regăsește la redeschidere (fără fotografii).
  const draftKey = 'ciorna_' + type.id + (opts.key || '');
  const saveDraft = () => {
    const d = {};
    fields.forEach((x) => { if (x.f.type !== 'photo' && !x.f.default_by_date) { const v = x.get(); if (!isEmpty(v)) d[x.f.id] = v; } });
    if (Object.keys(d).some((k) => !['cand', 'data'].includes(k))) storeSet(draftKey, d); else storeDel(draftKey);
  };
  const refresh = () => {
    fields.forEach((x) => { x.wrap.hidden = !visible(x); });
    const vis = fields.filter((x) => visible(x));
    const done = vis.filter((x) => !isEmpty(x.get())).length;
    counter.textContent = `${done} din ${vis.length} răspunse`;
  };
  // Strânge răspunsurile; întoarce null dacă lipsesc cele obligatorii.
  const collect = () => {
    err.textContent = '';
    root.querySelectorAll('.camp.lipsa').forEach((n) => n.classList.remove('lipsa'));
    const data = {}; const photos = {}; const missing = [];
    for (const x of fields) {
      if (!visible(x)) continue;
      const v = x.get();
      if (isEmpty(v) && x.f.required) { missing.push(x.f.label); x.wrap.classList.add('lipsa'); }
      if (isEmpty(v)) continue;
      if (x.f.type === 'photo') { photos[x.f.id] = v; data[x.f.id] = []; } else data[x.f.id] = v;
    }
    if (missing.length) { err.textContent = 'Mai ai de completat: ' + missing.join(', '); return null; }
    return { data, photos };
  };
  const runOwn = async (which) => {
    const got = collect(); if (!got) return;
    save.disabled = true;
    storeDel(draftKey);
    await opts.onSubmit(got.data, got.photos, which);
  };
  const secondary = opts.secondary ? el('button', { type: 'button', class: 'link', text: opts.secondary, onclick: () => runOwn('secondary') }) : null;
  const steps = opts.step ? el('div', { class: 'pasi', 'aria-label': `pasul ${opts.step[0]} din ${opts.step[1]}` },
    ...Array.from({ length: opts.step[1] }, (_, k) => el('i', { class: k < opts.step[0] ? 'plin' : '' }))) : null;
  const prefillBox = opts.prefill ? el('div', { class: 'la-fel' },
    el('span', { class: 'la-fel-text' }, el('strong', { text: opts.prefill.title }), el('small', { text: opts.prefill.line })),
    el('button', { type: 'button', text: 'Da, la fel', onclick: () => {
      fields.forEach((x) => { if (x.f.type !== 'photo' && x.f.id in opts.prefill.data) x.set(opts.prefill.data[x.f.id]); });
      refresh(); prefillBox.remove(); toast('Am completat ca data trecută. Poți schimba orice.');
    } })) : null;
  const review = type.review_today && !opts.fields ? reviewToday(type) : null;
  screen(
    header(opts.title || type.form_title || type.label, type.setup ? null : (opts.back || showHome)),
    steps,
    opts.eyebrow ? el('p', { class: 'eticheta-mica', text: opts.eyebrow }) : null,
    (opts.intro ?? type.intro) ? el('p', { class: 'intro', text: opts.intro ?? type.intro }) : null,
    review,
    prefillBox,
    el('form', {
      class: 'formular', novalidate: true, onsubmit: async (ev) => {
        ev.preventDefault();
        if (opts.onSubmit) { await runOwn('primary'); return; }
        err.textContent = '';
        root.querySelectorAll('.camp.lipsa').forEach((n) => n.classList.remove('lipsa'));
        const data = {}; const photos = {}; const missing = [];
        for (const x of fields) {
          const { f, wrap, get } = x;
          if (!visible(x)) continue;
          const v = get();
          const empty = v === null || v === '' || (Array.isArray(v) && v.length === 0);
          if (empty && f.required) { missing.push(f.label); wrap.classList.add('lipsa'); }
          if (empty) continue;
          if (f.type === 'photo') { photos[f.id] = v; data[f.id] = []; } else data[f.id] = v;
        }
        if (missing.length) { err.textContent = 'Mai ai de completat: ' + missing.join(', '); return; }
        save.disabled = true;
        const before = [...queue(), ...S.entries].filter((e) => e.type === type.id).length;
        setQueue([...queue(), { client_uuid: uuid(), type: type.id, data, photos, created_at: new Date().toISOString() }]);
        storeDel(draftKey);
        const sent = queue()[queue().length - 1];
        await sync();
        if (sent && !queue().some((q) => q.client_uuid === sent.client_uuid)) S.entries = [{ ...sent, data: { ...sent.data } }, ...S.entries];
        const n = before + 1;
        const cl = Array.isArray(type.count_label) ? type.count_label : null;
        const tally = cl && !S.cfg.app.home ? ` Ai notat până acum ${n === 1 ? 'o ' + cl[0] : n + ' ' + cl[1]}.` : '';
        toast(queue().length ? 'Salvat pe telefon. Se trimite când ai internet.' : (type.thanks || 'Mulțumesc! Am salvat.') + tally);
        emit('saved', { type: type.id, count: n });
        if (type.setup) afterSetupStep(); else showHome();
      },
    }, fields.map((x) => x.wrap), err, el('div', { class: 'bara-salvare' + (secondary ? ' doua' : '') }, counter, save, secondary)),
    type.setup ? el('button', { class: 'link', text: 'Sari peste', onclick: () => { storeSet('sarit_' + type.id, true); storeDel(draftKey); afterSetupStep(); } }) : null,
  );
  if (opts.entry) {
    fields.forEach((x) => {
      const v = opts.entry.data[x.f.id];
      if (x.f.type === 'photo') {
        const n = (v || []).length;
        if (n) x.wrap.querySelector('.eticheta').after(el('p', { class: 'ajutor', text: n === 1 ? 'Ai salvat deja o fotografie. Poți adăuga încă una.' : `Ai salvat deja ${n} fotografii. Poți adăuga și altele.` }));
      } else if (v !== undefined) x.set(v);
    });
  }
  const draft = opts.entry ? null : storeGet(draftKey);
  if (draft) {
    fields.forEach((x) => { if (x.f.id in draft) x.set(draft[x.f.id]); });
    toast('Am păstrat ce începuseși să completezi.');
  }
  const form = root.querySelector('form.formular');
  form.addEventListener('change', () => { refresh(); saveDraft(); });
  form.addEventListener('input', () => { refresh(); saveDraft(); });
  refresh();
}

// ---------- masa pe părți: notare rapidă, harta, completare ulterioară ----------
// Un tip cu "sections": [{id, title, hint, fields: [...]}] se notează întâi doar cu prima parte
// (câteva secunde), apoi se poate completa pe părți, în aceeași zi.

function isEmptyVal(v) { return v === null || v === undefined || v === '' || (Array.isArray(v) && v.length === 0); }
function sameDay(iso, ref = new Date()) { return new Date(iso).toDateString() === ref.toDateString(); }
function allEntries() {
  const q = queue(); const ids = new Set(q.map((x) => x.client_uuid));
  return [...q.map((x) => ({ ...x, pending: true })), ...S.entries.filter((e) => !ids.has(e.client_uuid))];
}
function entryByUuid(id) { return allEntries().find((e) => e.client_uuid === id); }
function sectionDone(sec, data) { return sec.fields.some((id) => !isEmptyVal(data[id])); }

// „prânzul de azi”, „cina de ieri”: din opțiunea aleasă la câmpul title_field (cu "art") și din dată.
function entryTitle(type, e) {
  const f = type.title_field && type.fields.find((x) => x.id === type.title_field);
  const o = f && (f.options || []).find((x) => x.value === e.data[f.id]);
  const name = (o && o.art) || type.title_default || 'masa';
  const d = new Date(e.created_at), y = new Date(); y.setDate(y.getDate() - 1);
  const when = sameDay(e.created_at) ? 'de azi' : sameDay(e.created_at, y) ? 'de ieri' : 'din ' + d.toLocaleDateString('ro-RO', { day: 'numeric', month: 'long' });
  return name + ' ' + when;
}
function cap(t) { return t.charAt(0).toUpperCase() + t.slice(1); }

function sectionSummary(type, sec, data) {
  const parts = [];
  for (const id of sec.fields) {
    const f = type.fields.find((x) => x.id === id); const v = data[id];
    if (!f || isEmptyVal(v)) continue;
    if (f.type === 'photo') parts.push(v.length === 1 ? 'o fotografie' : `${v.length} fotografii`);
    else if (f.type === 'multi') parts.push(v.slice(0, 2).map((x) => optLabel(f, x).toLowerCase()).join(', ') + (v.length > 2 ? ` și încă ${v.length - 2}` : ''));
    else if (f.type === 'choice' || f.type === 'boolean') parts.push(optLabel(f, v));
    else if (f.type === 'scale') parts.push(`${v} din ${f.max || 5}`);
    else parts.push(String(v).length > 40 ? String(v).slice(0, 38) + '…' : String(v));
  }
  const t = parts.join(' · ');
  return t.length > 90 ? t.slice(0, 88) + '…' : t;
}

async function saveEntry(type, data, photos, existing) {
  const q = queue();
  const item = existing
    ? { client_uuid: existing.client_uuid, type: type.id, data, photos, created_at: existing.created_at, update: true }
    : { client_uuid: uuid(), type: type.id, data, photos, created_at: new Date().toISOString() };
  const i = q.findIndex((x) => x.client_uuid === item.client_uuid);
  // Dacă prima variantă nu a plecat încă, o înlocuim: pleacă una singură, completă.
  if (i >= 0) {
    item.update = q[i].update;
    for (const [f, list] of Object.entries(q[i].photos || {})) item.photos[f] = [...list, ...(item.photos[f] || [])];
    q[i] = item; setQueue(q);
  } else setQueue([...q, item]);
  await sync();
  if (!queue().some((x) => x.client_uuid === item.client_uuid)) {
    const sentData = (S.sent && S.sent[item.client_uuid]) || item.data;
    S.entries = [{ ...item, photos: {}, data: { ...sentData } }, ...S.entries.filter((e) => e.client_uuid !== item.client_uuid)];
    storeSet('entries', S.entries);
  }
  return entryByUuid(item.client_uuid) || item;
}

function showQuick(type) {
  const sec = type.sections[0]; const n = type.sections.length;
  showForm(type, {
    fields: sec.fields, key: '_rapid', title: type.quick_title || type.label, eyebrow: `Pasul 1 din ${n} · ${sec.title}`, intro: type.quick_intro,
    step: [1, n], saveLabel: 'Mai departe', secondary: type.quick_stop || 'Gata, atât',
    onSubmit: async (data, photos, which) => {
      const tf = type.title_field;
      const same = tf && !isEmptyVal(data[tf]) && allEntries().filter((x) => x.type === type.id && sameDay(x.created_at) && x.data[tf] === data[tf])
        .sort((a, b) => new Date(b.created_at) - new Date(a.created_at))[0];
      let e;
      if (same) {
        // Există deja, azi, o masă de același fel: o completăm pe aceea.
        const merged = { ...same.data, ...data };
        sec.fields.forEach((f) => { const def = type.fields.find((x) => x.id === f); if (def && def.type === 'photo') merged[f] = (same.data[f] || []).filter((n) => Number(n) > 0); });
        e = await saveEntry(type, merged, photos, same);
      } else e = await saveEntry(type, data, photos, null);
      emit('saved', { type: type.id });
      if (which === 'secondary') { showSaved(type, e); return; }
      const next = type.sections.findIndex((s, k) => k > 0 && !sectionDone(s, e.data));
      if (same) toast(`Continui ${entryTitle(type, e)}.`);
      showSection(type, e.client_uuid, next > 0 ? next : 1);
    },
  });
}

function ringEl(pct, label, big) {
  const r = el('span', { class: 'cerc' + (big ? ' mare' : ''), role: 'img', 'aria-label': label });
  r.style.background = `conic-gradient(var(--accent) ${Math.max(0, Math.min(100, pct))}%, var(--linie) 0)`;
  r.append(el('span', { text: label }));
  return r;
}

function showMap(type, id) {
  S.view = 'map';
  const e = entryByUuid(id);
  if (!e) { showHome(); return; }
  const secs = type.sections;
  const done = secs.filter((s) => sectionDone(s, e.data)).length;
  screen(
    header(type.map_title || 'Descrie masa', showHome),
    el('p', { class: 'eticheta-mica', text: cap(entryTitle(type, e)) }),
    el('p', { class: 'intro', text: type.map_intro || 'Alege ce vrei să completezi.' }),
    el('div', { class: 'harta-bara' },
      ringEl(done / secs.length * 100, `${done}/${secs.length}`),
      el('span', { text: type.map_note || 'Masa e salvată. Poți adăuga detalii când vrei.' }),
      el('button', { type: 'button', text: 'Am terminat', onclick: () => showSaved(type, entryByUuid(id)) })),
    el('div', { class: 'harta' }, ...secs.map((sec, i) => {
      const ok = sectionDone(sec, e.data);
      return el('button', { type: 'button', class: 'parte' + (ok ? ' gata' : ''), onclick: () => showSection(type, id, i) },
        el('span', { class: 'parte-semn', text: ok ? '✓' : String(i + 1) }),
        el('span', { class: 'parte-text' }, el('strong', { text: sec.title }), el('small', { text: ok ? sectionSummary(type, sec, e.data) : sec.hint || '' })),
        el('span', { class: 'parte-dreapta', text: ok ? 'Editează' : '›' }));
    })),
  );
}

// Răspunsurile ultimei alte înregistrări de același tip, pentru „Completezi la fel ca…?”.
function lastAnswers(type, sec, id) {
  const prev = allEntries().filter((x) => x.type === type.id && x.client_uuid !== id && sec.fields.some((f) => !isEmptyVal(x.data[f])))
    .sort((a, b) => new Date(b.created_at) - new Date(a.created_at))[0];
  if (!prev) return null;
  const data = {}; sec.fields.forEach((f) => { if (!isEmptyVal(prev.data[f])) data[f] = prev.data[f]; });
  return { title: `Completezi la fel ca la ${entryTitle(type, prev)}?`, line: sectionSummary(type, sec, data), data };
}

function showSection(type, id, i) {
  const e = entryByUuid(id); const sec = type.sections[i];
  if (!e || !sec) { showHome(); return; }
  const n = type.sections.length; const last = i === n - 1;
  showForm(type, {
    fields: sec.fields, entry: e, title: type.quick_title || type.label, key: '_' + sec.id,
    eyebrow: `Pasul ${i + 1} din ${n} · ${sec.title}`, step: [i + 1, n],
    intro: sec.intro || '', back: () => (i > 0 ? showSection(type, id, i - 1) : showHome()),
    saveLabel: last ? 'Gata' : 'Mai departe', secondary: last ? null : (type.quick_stop || 'Gata, atât'),
    prefill: sec.prefill_last && !sectionDone(sec, e.data) ? lastAnswers(type, sec, id) : null,
    onSubmit: async (data, photos, which) => {
      const cur = entryByUuid(id) || e;
      const merged = { ...cur.data };
      sec.fields.forEach((f) => {
        const def = type.fields.find((x) => x.id === f);
        if (def && def.type === 'photo') merged[f] = (cur.data[f] || []).filter((n) => Number(n) > 0);
        else delete merged[f];
      });
      Object.entries(data).forEach(([k, v]) => { const def = type.fields.find((x) => x.id === k); if (!(def && def.type === 'photo')) merged[k] = v; });
      const saved = await saveEntry(type, merged, photos, cur);
      if (last || which === 'secondary') showSaved(type, saved); else showSection(type, id, i + 1);
    },
  });
}

// Fraze din datele omului, după salvare: "mirror": [{"field", "text", "min"}], cu {label}, {n}, {total}.
function mirrorLines(type) {
  const all = allEntries().filter((e) => e.type === type.id);
  const out = [];
  (type.mirror || []).forEach((m) => {
    const f = type.fields.find((x) => x.id === m.field); if (!f) return;
    const withVal = all.filter((e) => !isEmptyVal(e.data[f.id]));
    const c = new Map();
    withVal.forEach((e) => [].concat(e.data[f.id]).forEach((v) => c.set(v, (c.get(v) || 0) + 1)));
    const top = [...c.entries()].sort((a, b) => b[1] - a[1])[0];
    if (!top || top[1] < (m.min || 2)) return;
    out.push(m.text.replace('{label}', optLabel(f, top[0]).toLowerCase()).replace('{n}', String(top[1])).replace('{total}', String(withVal.length)));
  });
  return out;
}

function mirrorFallback(type) {
  const n = allEntries().filter((e) => e.type === type.id).length;
  if (n <= 1) return type.mirror_first || 'De la a doua înregistrare, aici vei vedea ce se repetă.';
  const cl = Array.isArray(type.count_label) ? type.count_label : null;
  return (type.mirror_count || 'Ai notat până acum {n}. Cu fiecare, profilul tău spune mai mult.').replace('{n}', cl ? `${n} ${cl[1]}` : String(n));
}

function todayTally() {
  const parts = dailyTypes().map((t) => [t, allEntries().filter((e) => e.type === t.id && sameDay(e.created_at)).length]).filter(([, n]) => n);
  return parts.map(([t, n]) => (Array.isArray(t.count_label) ? (n === 1 ? (t.count_label[2] || 'o ' + t.count_label[0]) : `${n} ${t.count_label[1]}`) : t.label.toLowerCase())).join(', ');
}

function profilePct() {
  const p = studyPeriod(); if (!p) return 0;
  const end = new Date(p.end); end.setDate(end.getDate() + 1);
  const days = new Set(allEntries().filter((e) => !(entryTypeById(e.type) || {}).setup && new Date(e.created_at) >= p.start && new Date(e.created_at) < end)
    .map((e) => new Date(e.created_at).toDateString()));
  return Math.round(days.size / p.total * 100);
}

// După salvare: înapoi pe prima pagină, cu un mesaj scurt. Fraza din datele omului stă pe cardul profilului.
function showSaved(type, e) {
  toast(`Gata, am salvat ${e ? entryTitle(type, e) : 'masa'}.`);
  showHome();
}

// „Hai să revedem ziua de azi”: ce s-a notat azi, înaintea întrebărilor de seară.
function reviewToday(type) {
  const items = allEntries().filter((e) => e.type !== type.id && sameDay(e.created_at) && !(entryTypeById(e.type) || {}).setup)
    .sort((a, b) => new Date(a.created_at) - new Date(b.created_at));
  const box = el('section', { class: 'revedere' });
  if (!items.length) { box.append(el('p', { class: 'ajutor', text: 'Azi n-ai notat nimic. Nu e nicio problemă.' })); return box; }
  items.forEach((e) => {
    const t = entryTypeById(e.type); if (!t) return;
    const time = new Date(e.created_at).toLocaleTimeString('ro-RO', { hour: '2-digit', minute: '2-digit' });
    if (t.sections) {
      box.append(el('div', { class: 'rand-zi' },
        el('span', { class: 'rand-text' }, el('strong', { text: cap(entryTitle(t, e)) }), el('small', { text: `${time} · ${sectionSummary(t, t.sections[0], e.data)}` }))));
    } else {
      box.append(el('div', { class: 'rand-zi' },
        el('span', { class: 'rand-text' }, el('strong', { text: t.short_label || t.label }), el('small', { text: `${time} · ${summary(e)}` }))));
    }
  });
  return box;
}

function showMine() {
  S.view = 'mine';
  const reminder = S.cfg.reminder && S.cfg.reminder.push ? [el('h2', { text: S.cfg.reminder.slots && S.cfg.reminder.slots.length > 1 ? 'Notificările zilnice' : 'Memento seara' }), pushCard()] : [];
  const inst = installCard(false);
  const confirm = el('input', { placeholder: 'scrie STERGE', autocapitalize: 'characters' });
  screen(
    header('Datele mele', showHome),
    reminder.length ? el('div', { class: 'card' }, ...reminder) : null,
    inst ? el('div', { class: 'card' }, el('h2', { text: 'Aplicația pe telefon' }), inst) : null,
    el('div', { class: 'card' },
      el('p', {}, 'Participi ca ', el('strong', { text: S.me ? S.me.pseudonym : '' }), S.me && S.me.email ? ` (${S.me.email})` : ''),
      el('button', {
        class: 'secundar', text: 'Descarcă tot ce am trimis', onclick: async () => {
          try {
            const res = await api('me/export', { raw: true });
            const url = URL.createObjectURL(await res.blob());
            el('a', { href: url, download: 'datele-mele.json' }).click();
            setTimeout(() => URL.revokeObjectURL(url), 5000);
          } catch (e) { handleError(e); }
        },
      })),
    el('div', { class: 'card' },
      el('h2', { text: 'Retrag acordul' }),
      el('p', { text: 'Nu mai trimiți date de acum înainte, iar ce ai trimis nu mai intră în analiză.' }),
      el('button', {
        class: 'secundar', text: 'Retrag acordul', onclick: async () => {
          try { await api('consent/withdraw', { method: 'POST', body: {} }); toast('Acordul a fost retras.'); start(); } catch (e) { handleError(e); }
        },
      })),
    el('div', { class: 'card' },
      el('h2', { text: 'Șterg toate datele' }),
      el('p', { text: 'Se șterg definitiv toate înregistrările și fotografiile tale. Operația nu poate fi anulată.' }),
      confirm,
      el('button', {
        class: 'pericol', text: 'Șterge definitiv', onclick: async () => {
          if (confirm.value.trim().toUpperCase() !== 'STERGE') { toast('Scrie STERGE ca să confirmi.'); return; }
          try { await api('me/delete', { body: { confirm: 'STERGE' } }); setQueue([]); logoutLocal(); toast('Datele tale au fost șterse.'); start(); } catch (e) { handleError(e); }
        },
      })),
    el('button', { class: 'link', text: 'Ieșire din aplicație', onclick: logout }),
  );
}

function showAsk() {
  S.view = 'ask';
  const q = el('textarea', { rows: '4', maxlength: '2000', placeholder: S.cfg.ai.placeholder || 'Scrie întrebarea ta' });
  const out = el('div', { class: 'raspuns', 'aria-live': 'polite' });
  const btn = el('button', { text: 'Întreabă' });
  screen(
    header(S.cfg.ai.label, showHome),
    el('form', {
      class: 'card', onsubmit: async (ev) => {
        ev.preventDefault();
        if (!q.value.trim()) return;
        btn.disabled = true; out.textContent = 'Mă gândesc…';
        try { out.textContent = (await api('ai', { body: { text: q.value } })).answer; } catch (e) { out.textContent = e.message; }
        btn.disabled = false;
      },
    }, q, btn),
    out,
  );
}

async function logout() {
  try { if (S.token) await api('auth/logout', { method: 'POST', body: {} }); } catch (e) { /* oricum ieșim */ }
  logoutLocal(); start();
}

function handleError(e) {
  if (e instanceof ApiError && e.status === 401) { start(); return; }
  if (e instanceof ApiError && e.data && e.data.need_consent) { showConsent(); return; }
  toast(e.message || 'Ceva nu a mers. Încearcă din nou.');
}

// ---------- pornire ----------

async function start() {
  try {
    S.cfg = await api('config');
    storeSet('cfg', S.cfg);
  } catch (e) {
    S.cfg = storeGet('cfg');
    if (!S.cfg) { screen(el('p', { class: 'eroare', text: 'Aplicația are nevoie de internet la prima deschidere.' })); return; }
  }
  document.title = S.cfg.app.name;
  if (!S.token) { showLogin(); return; }
  if (!navigator.onLine) { showHome(); return; }
  try {
    S.me = await api('me');
    if (!S.me.consent.current) { showConsent(); return; }
    try { const r = await api('entries'); S.entries = r.entries; storeSet('entries', r.entries); } catch (e) { /* lista vine și din prima pagină */ }
    afterSetupStep();
  } catch (e) {
    if (e instanceof ApiError && e.status === 401) { showLogin(); return; }
    showHome();
  }
}

if ('serviceWorker' in navigator) {
  navigator.serviceWorker.register('sw.js').catch(() => { /* fără offline, aplicația merge oricum */ });
}
start();
