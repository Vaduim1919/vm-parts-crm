'use strict';
// Спільне: запити, формати, діалоги, поля.
const {html, render, useState, useEffect, useRef, useMemo} = htmPreact;
let B = null;            // дані, отримані під час входу
const can = p => B.me.perms.includes(p);
const bus = new EventTarget();
const changed = () => bus.dispatchEvent(new Event('change'));
const useChange = f => useEffect(() => { bus.addEventListener('change', f); return () => bus.removeEventListener('change', f); });

async function api(a, d = {}, file) {
  const o = {method: 'POST', headers: {'X-CRM': B?.csrf || '1'}, credentials: 'same-origin'};
  if (file) { o.body = new FormData(); for (const k in d) o.body.append(k, d[k]); o.body.append('file', file); }
  else { o.headers['Content-Type'] = 'application/json'; o.body = JSON.stringify(d); }
  let r, j;
  try { r = await fetch('api.php?a=' + a, o); } catch { throw new Error('Немає зв’язку з сервером. Перевірте інтернет.'); }
  try { j = await r.json(); } catch { throw new Error('Сервер відповів помилкою ' + r.status); }
  if (j.auth && B) { location.reload(); }
  if (!r.ok) throw new Error(j.error || 'Помилка');
  return j;
}
const num = v => { const x = parseFloat(String(v ?? '').replace(/[\s  ]/g, '').replace(',', '.')); return isFinite(x) ? x : 0; };
const fm = v => num(v).toLocaleString('uk-UA', {minimumFractionDigits: num(v) % 1 ? 2 : 0, maximumFractionDigits: 2}) + ' ₴';
const fq = v => num(v).toLocaleString('uk-UA');
const dt = v => v ? new Date(v.replace(' ', 'T')) : null;
const MON = ['січ', 'лют', 'бер', 'кві', 'тра', 'чер', 'лип', 'сер', 'вер', 'жов', 'лис', 'гру'];
const p2 = n => String(n).padStart(2, '0');
const iso = d => `${d.getFullYear()}-${p2(d.getMonth() + 1)}-${p2(d.getDate())}`;
const fd = (v, time = true) => {
  const d = dt(v); if (!d) return '';
  const day = iso(d), t = time ? ' ' + p2(d.getHours()) + ':' + p2(d.getMinutes()) : '', n = new Date();
  if (day === iso(n)) return 'сьогодні' + t;
  if (day === iso(new Date(n - 864e5))) return 'вчора' + t;
  return d.getDate() + ' ' + MON[d.getMonth()] + (d.getFullYear() !== n.getFullYear() ? ' ' + d.getFullYear() : '') + t;
};
const days = v => v ? Math.floor((Date.now() - dt(v)) / 864e5) : 0;
const pl = (n, a, b, c) => n + ' ' + (n % 10 === 1 && n % 100 !== 11 ? a : n % 10 > 1 && n % 10 < 5 && (n % 100 < 10 || n % 100 > 20) ? b : c);
/** Чат із клієнтом. На телефоні Viber отримує готовий текст, на комп’ютері він приймає лише номер, тому текст ще й копіюється. */
const chatUrl = (c, ph, x = '') => { const t = encodeURIComponent(x), m = matchMedia('(pointer:coarse)').matches; return c === 'Viber' ? 'viber://chat?number=%2B' + ph + (x && m ? `&text=${t}&draft=${t}` : '') : c === 'Telegram' ? `https://t.me/+${ph}` + (x ? '?text=' + t : '') : `sms:+${ph}` + (x ? '?body=' + t : ''); };
const Chat = ({p}) => { const ph = tel(p).slice(5); return ph.length > 10 && html`<a class="b s" href=${chatUrl('Viber', ph)}>Viber</a><a class="b s" target="_blank" rel="noopener" href=${chatUrl('Telegram', ph)}>Telegram</a>`; };
const tel = p => 'tel:+' + String(p || '').replace(/\D/g, '').replace(/^0/, '380');
const st = id => B.statuses.find(s => +s.id === +id) || {name: '?', color: '#888'};
const code = c => B.statuses.find(s => s.code === c);

let setToast = () => {};
const say = (t, bad, undo) => setToast({t, bad, undo, k: Math.random()});
const fail = e => say(e.message, true);
/** Кнопка, яка сама блокується, поки дія триває. */
function Btn({on, cls = '', children, ...x}) {
  const [w, sw] = useState(false), live = useRef(true);
  useEffect(() => () => { live.current = false; }, []);
  return html`<button type="button" class=${'b ' + cls} disabled=${w || x.disabled} ...${x} onClick=${async e => { e.stopPropagation(); sw(true); try { await on(e); } catch (er) { fail(er); } live.current && sw(false); }}>${w ? 'Хвилинку…' : children}</button>`;
}
const F = ({l, children, t, cls = ''}) => html`<label class=${'f ' + cls}><span class="t">${l}</span>${children}${t && html`<span class="t">${t}</span>`}</label>`;
const Inp = ({v, on, ...x}) => html`<input value=${v ?? ''} onInput=${e => on(e.target.value)} ...${x} />`;
const Num = ({v, on, ...x}) => html`<input inputmode="decimal" autocomplete="off" value=${v ?? ''} onFocus=${e => e.target.select()} onInput=${e => on(e.target.value)} ...${x} />`;
const Sel = ({v, on, o, empty, ...x}) => html`<select value=${v ?? ''} onChange=${e => on(e.target.value)} ...${x}>${empty !== undefined && html`<option value="">${empty}</option>`}${o.map(i => { const [k, t] = Array.isArray(i) ? i : [i.id, i.name]; return html`<option value=${k} selected=${String(k) === String(v ?? '')}>${t}</option>`; })}</select>`;
const Chk = ({v, on, children}) => html`<label class="chk"><input type="checkbox" checked=${!!v} onChange=${e => on(e.target.checked)} /><span>${children}</span></label>`;
const srcO = v => [...new Set([...B.sources, ...(v ? [v] : [])])].map(s => [s, s]);
const srcF = () => [...new Set([...B.sources, ...(B.srcs || [])])].map(s => [s, s]).concat([['-', 'Не вказано']]);

const X = ({on}) => html`<button type="button" class="b q ic" aria-label="Закрити" onClick=${on}><svg width="20" height="20" viewBox="0 0 20 20" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 4l12 12M16 4L4 16"/></svg></button>`;
/** Сусідні замовлення з того списку, звідки відкрили картку. */
let SEQ = [];
const openO = (id, list) => { SEQ = (list || []).map(Number); location.hash = 'o' + id; };
/** Зміну статусу можна повернути одразу з повідомлення. */
const undoSt = (id, was) => async () => { await api('orders.status', {id, status_id: was}); say('Повернуто'); changed(); };
const stack = [];
addEventListener('keydown', e => { if (e.key === 'Escape' && stack.length) { e.preventDefault(); stack[stack.length - 1](); } });
function useEsc(f) { const r = useRef(f); r.current = f; useEffect(() => { const g = () => r.current(); stack.push(g); return () => stack.splice(stack.indexOf(g), 1); }, []); }
function Dlg({title, close, children, foot, wide}) {
  const box = useRef(); useEsc(close);
  useEffect(() => { const was = document.activeElement, a = box.current.querySelector('[autofocus]') || box.current.querySelector('.bd input:not([type=checkbox]):not([type=radio]),footer .p'); a?.focus(); return () => was?.focus?.(); }, []);
  return html`<div class="ov" onMouseDown=${e => e.target === e.currentTarget && close()} onClick=${e => e.stopPropagation()}><div class=${'dlg' + (wide ? ' w' : '')} ref=${box} role="dialog" aria-modal="true" aria-label=${title}><header><h2>${title}</h2><${X} on=${close} /></header><div class="bd">${children}</div>${foot && html`<footer>${foot}</footer>`}</div></div>`;
}
let setAsk = () => {};
const ask = (t, yes = 'Так', bad) => new Promise(r => setAsk({t, yes, bad, r}));
function Asker() {
  const [a, s] = useState(null); setAsk = s;
  if (!a) return null;
  const z = v => { s(null); a.r(v); };
  return html`<${Dlg} title=${a.t} close=${() => z(false)} foot=${html`<button class="b" onClick=${() => z(false)}>Ні, назад</button><button class=${'b p'} onClick=${() => z(true)}>${a.yes}</button>`} />`;
}
function Toast() {
  const [t, s] = useState(null); setToast = s;
  useEffect(() => { if (t) { const i = setTimeout(() => s(null), t.bad || t.undo ? 7000 : 3000); return () => clearTimeout(i); } }, [t]);
  return t && html`<div class=${'toast' + (t.bad ? ' bad' : '')} role="status" onClick=${() => s(null)}>${t.t}${t.undo && html`<button type="button" onClick=${async e => { e.stopPropagation(); s(null); try { await t.undo(); } catch (er) { fail(er); } }}>Повернути</button>`}</div>`;
}
/** Пошук із підказками: друкуєш — вибираєш стрілками або мишкою. */
function Sug({v, on, load, pick, item, min = 2, enter, foot, ...x}) {
  const [l, sl] = useState(null), [i, si] = useState(0), t = useRef(), n = useRef(0), el = useRef();
  const go = (q, now) => { clearTimeout(t.current); const k = ++n.current; if (q.trim().length < min) return sl(null); t.current = setTimeout(async () => { try { const r = await load(q.trim()); if (k === n.current && el.current) { sl(r); si(0); } } catch (e) { fail(e); } }, now ? 0 : 220); };
  useEffect(() => () => clearTimeout(t.current), []);
  const take = o => { n.current++; clearTimeout(t.current); sl(null); pick(o); };
  const key = e => {
    if (l && e.key === 'Escape') { e.stopPropagation(); sl(null); }
    else if (l?.length && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) { e.preventDefault(); si((i + (e.key === 'ArrowDown' ? 1 : l.length - 1)) % l.length); }
    else if (e.key === 'Enter') { e.preventDefault(); if (l?.length) take(l[i]); else if (enter && v.trim()) { n.current++; sl(null); enter(); } }
  };
  return html`<div class="sug"><input ref=${el} value=${v ?? ''} autocomplete="off" ...${x} onInput=${e => { on(e.target.value); go(e.target.value); }} onFocus=${e => min === 0 && go(e.target.value, 1)} onKeyDown=${key} onBlur=${() => setTimeout(() => sl(null), 160)} />
    ${l && (l.length > 0 || foot) && html`<div class="dd" onMouseDown=${e => e.preventDefault()}>${l.map((o, k) => html`<button type="button" class=${k === i ? 'on' : ''} onClick=${() => take(o)}>${item(o)}</button>`)}${foot && foot(l, () => { n.current++; sl(null); })}</div>`}</div>`;
}
/** Завантаження списку з пошуком, сторінками й сортуванням. */
function useList(a, init, key) {
  const [f, sf] = key ? useF(key, init) : (([x, s]) => [x, v => s(y => ({...y, ...v}))])(useState(init)), [d, sd] = useState(null), n = useRef(0);
  const load = async () => { const k = ++n.current; try { const r = await api(a, f); if (k === n.current) sd(r); } catch (e) { fail(e); } };
  useEffect(() => { const t = setTimeout(load, d ? 200 : 0); return () => clearTimeout(t); }, [JSON.stringify(f)]);
  useChange(load);
  return [d, f, o => sf({page: 1, ...o}), load];
}
const Th = ({k, f, set, r, children}) => html`<th class=${'s' + (r ? ' r' : '')} aria-sort=${f.sort === k ? (f.dir === 'asc' ? 'ascending' : 'descending') : 'none'} onClick=${() => set({sort: k, dir: f.sort === k && f.dir === 'desc' ? 'asc' : 'desc'})}>${children}${f.sort === k ? (f.dir === 'asc' ? ' ↑' : ' ↓') : ''}</th>`;
function Pg({d, f, set, csv}) {
  const n = +d.sum.n, P = Math.max(1, Math.ceil(n / d.per)), p = f.page || 1;
  const url = csv && 'api.php?' + new URLSearchParams({a: 'export', kind: csv, f: JSON.stringify({...f, page: undefined})});
  return html`<div class="pg"><span class="mut">Усього ${fq(n)}</span><span class="sp"></span>${P > 1 && html`<button class="b s" disabled=${p < 2} onClick=${() => set({page: p - 1})}>Назад</button><span>${p} з ${P}</span><button class="b s" disabled=${p >= P} onClick=${() => set({page: p + 1})}>Далі</button>`}${csv && can('export') && html`<a class="b s" href=${url}>У файл Excel (CSV)</a>`}</div>`;
}
const Emp = ({t, children}) => html`<div class="emp"><h2>${t}</h2>${children}</div>`;
const Wait = () => html`<div class="emp">Завантажую…</div>`;
const per = {today: 'Сьогодні', week: '7 днів', month: 'Цей місяць', prev: 'Минулий місяць', year: 'Цей рік'};
function range(k) { const n = new Date(), y = n.getFullYear(), m = n.getMonth(); return {today: [n, n], week: [new Date(n - 6 * 864e5), n], month: [new Date(y, m, 1), n], prev: [new Date(y, m - 1, 1), new Date(y, m, 0)], year: [new Date(y, 0, 1), n]}[k].map(iso); }
const Period = ({f, set, all}) => { const [own, so] = useState(false), cur = own ? 'own' : !f.from && !f.to ? '' : Object.keys(per).find(k => range(k).join() === [f.from, f.to].join()) || 'own';
  return html`<${Sel} v=${cur} aria-label="Період" on=${k => { so(k === 'own'); k === '' ? set({from: '', to: ''}) : k !== 'own' && set({from: range(k)[0], to: range(k)[1]}); }} o=${[...(all ? [['', 'За весь час']] : []), ...Object.entries(per), ['own', 'Свій період']]} />${cur === 'own' && html`<input type="date" aria-label="Від" value=${f.from || ''} onChange=${e => set({from: e.target.value})} /><input type="date" aria-label="До" value=${f.to || ''} onChange=${e => set({to: e.target.value})} />`}`; };
/** Фільтри: кнопка «Фільтри», за нею плашки з вибором. Вибране видно завжди. */
const useF = (k, d) => { const [f, s] = useState(() => { try { return {...d, ...JSON.parse(localStorage['f:' + k] || '{}')}; } catch { return d; } }); return [f, v => s(x => { const y = {...x, ...v}; try { const {q, page, limit, focus, sort, dir, ...z} = y; localStorage['f:' + k] = JSON.stringify(z); } catch {} return y; })]; };
const isOn = (d, f) => d.t === 'period' ? !!(f[d.from || d.k + '_from'] || f[d.to || d.k + '_to']) : d.t === 'range' ? !!(f[d.k + '_from'] || f[d.k + '_to']) : d.t === 'multi' ? f[d.k]?.length > 0 : !!f[d.k];
const clearF = defs => { const z = {}; defs.forEach(d => { if (d.t === 'period') { z[d.from || d.k + '_from'] = ''; z[d.to || d.k + '_to'] = ''; } else if (d.t === 'range') { z[d.k + '_from'] = ''; z[d.k + '_to'] = ''; } else z[d.k] = d.t === 'multi' ? [] : ''; }); return z; };
function Filt({d, f, set}) {
  const [op, so] = useState(false), [q, sq] = useState(''), el = useRef();
  useEffect(() => { if (!op) return; const c = e => !el.current?.contains(e.target) && so(false), k = e => { if (e.key === 'Escape') { e.stopPropagation(); so(false); } }; document.addEventListener('mousedown', c); document.addEventListener('keydown', k, true); return () => { document.removeEventListener('mousedown', c); document.removeEventListener('keydown', k, true); }; }, [op]);
  const a = d.from || d.k + '_from', b = d.to || d.k + '_to', sel = d.t === 'multi' ? f[d.k] || [] : [], nm = v => d.o.find(o => String(o[0]) === String(v))?.[1] ?? v, day = v => v ? fd(v + ' 12:00', false) : '…';
  if (d.t === 'flag') return html`<button type="button" class=${'chip nt' + (f[d.k] ? ' on' : '')} aria-pressed=${!!f[d.k]} onClick=${() => set({[d.k]: f[d.k] ? '' : 1})}>${d.l}</button>`;
  const val = !isOn(d, f) ? 'усі' : d.t === 'multi' ? (sel.length > 2 ? 'вибрано ' + sel.length : sel.map(nm).join(', ')) : d.t === 'period' ? (Object.entries(per).find(([k]) => range(k).join() === [f[a], f[b]].join())?.[1] || `${day(f[a])} – ${day(f[b])}`) : d.t === 'range' ? `${f[a] || '0'} – ${f[b] || '…'}` : d.t === 'text' ? f[d.k] : nm(f[d.k]);
  const list = (d.o || []).filter(o => !q || String(o[1]).toLowerCase().includes(q.toLowerCase()));
  return html`<div class="fi" ref=${el}><button type="button" class=${'chip' + (isOn(d, f) ? ' on' : '')} aria-expanded=${op} onClick=${() => { so(!op); sq(''); }}><span class="mut">${d.l}:</span><span class="el">${val}</span></button>
    ${op && html`<div class="pop" role="dialog" aria-label=${d.l}><b>${d.l}</b>
      ${d.t === 'multi' && html`${d.o.length > 8 && html`<${Inp} v=${q} on=${sq} placeholder="Знайти" aria-label="Знайти у списку" />`}<div class="ls">${list.map(([v, t]) => html`<${Chk} v=${sel.map(String).includes(String(v))} on=${z => set({[d.k]: z ? [...sel, v] : sel.filter(x => String(x) !== String(v))})}>${t}<//>`)}${!list.length && html`<p class="mut">Нічого немає</p>`}</div>`}
      ${d.t === 'one' && html`<div class="ls">${[['', 'Усі'], ...d.o].map(([v, t]) => html`<button type="button" class=${String(f[d.k] || '') === String(v) ? 'on' : ''} onClick=${() => { set({[d.k]: v}); so(false); }}>${t}</button>`)}</div>`}
      ${d.t === 'period' && html`<div class="ls">${[['', 'За весь час'], ...Object.entries(per)].map(([k, t]) => { const r = k ? range(k) : ['', '']; return html`<button type="button" class=${r.join() === [f[a] || '', f[b] || ''].join() ? 'on' : ''} onClick=${() => { set({[a]: r[0], [b]: r[1]}); so(false); }}>${t}</button>`; })}</div><div class="ff" style="grid-template-columns:1fr 1fr"><${F} l="Від"><input type="date" value=${f[a] || ''} onChange=${e => set({[a]: e.target.value})} /><//><${F} l="До"><input type="date" value=${f[b] || ''} onChange=${e => set({[b]: e.target.value})} /><//></div>`}
      ${d.t === 'range' && html`<div class="ff" style="grid-template-columns:1fr 1fr"><${F} l="Від"><${Num} v=${f[a]} on=${v => set({[a]: v})} /><//><${F} l="До"><${Num} v=${f[b]} on=${v => set({[b]: v})} /><//></div>`}
      ${d.t === 'text' && html`<${Inp} v=${f[d.k]} on=${v => set({[d.k]: v})} />`}
      <div class="row"><button type="button" class="b s q" onClick=${() => { set(clearF([d])); so(false); }}>Очистити</button><span class="sp"></span><button type="button" class="b s p" onClick=${() => so(false)}>Готово</button></div></div>`}</div>`;
}
function Filters({defs, f, set, open = innerWidth > 860}) {
  const [o, so_] = useState(() => { try { return localStorage.flt ? localStorage.flt === '1' && open : open; } catch { return open; } }), so = v => { so_(v); try { if (innerWidth > 860) localStorage.flt = v ? '1' : '0'; } catch {} }, n = defs.filter(d => isOn(d, f)).length, sh = o ? defs : defs.filter(d => isOn(d, f));
  return html`<button type="button" class="b s" aria-expanded=${o} onClick=${() => so(!o)}><svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M2 4h12M4.5 8h7M6.5 12h3" /></svg>Фільтри${n ? ` (${n})` : ''}</button>${sh.map(d => html`<${Filt} key=${d.k} d=${d} f=${f} set=${set} />`)}${n > 0 && html`<button type="button" class="b s q" onClick=${() => set(clearF(defs))}>Скинути все</button>`}`;
}
/** Ім'я зберігається одним рядком «Ім'я Прізвище», а вводиться двома полями. */
const splitN = v => { const w = String(v || '').trim().split(/\s+/).filter(Boolean); return w.length > 1 ? [w.slice(0, -1).join(' '), w[w.length - 1]] : [w[0] || '', '']; };
const joinN = (a, b) => [a.trim(), b.trim()].filter(Boolean).join(' ');
function NameF({v, on, sg}) {
  const [p, sp] = useState(() => splitN(v)), cur = joinN(...p) === String(v || '').trim().replace(/\s+/g, ' ') ? p : splitN(v);
  const set = (i, x) => { const n = [...cur]; n[i] = x; sp(n); on(joinN(...n)); };
  const I = (i, x) => sg ? html`<${Sug} v=${cur[i]} on=${t => set(i, t)} ...${sg} ...${x} />` : html`<${Inp} v=${cur[i]} on=${t => set(i, t)} ...${x} />`;
  return html`<${F} l="Ім’я">${I(0, {autocomplete: 'off'})}<//><${F} l="Прізвище">${I(1, {autocomplete: 'off'})}<//>`;
}
const go = h => { location.hash = h; };
/** Позначка запиту: повтор того самого збереження сервер не виконає вдруге. */
const newRid = () => Array.from(crypto.getRandomValues(new Uint8Array(12)), b => b.toString(16).padStart(2, '0')).join('');
const useRid = () => { const r = useRef(); return r.current ||= newRid(); };
const defAcc = pay => (B.accounts.find(a => a.kind === ({cash: 'cash', card: 'card'}[pay] || 'bank')) || B.accounts[0])?.id;
const reboot = async () => { Object.assign(B, await api('boot')); bus.dispatchEvent(new Event('boot')); };
