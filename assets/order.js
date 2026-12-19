'use strict';
// Картка замовлення та все, що з неї відкривається.
const NEXT = {new: 'Підтвердити', buy: 'Товар замовлено', wait: 'Товар прийшов', pack: 'Відправити', sent: 'Прибуло', arrived: 'Клієнт забрав', taken: 'Гроші отримано', returning: 'Посилка повернулась'};
const HINT = {new: 'Перевірте товар і зателефонуйте клієнту', buy: 'Замовте товар у постачальника', wait: 'Коли товар привезуть, прийміть його на склад', pack: 'Зберіть посилку й відправте', sent: 'Статус оновить Нова Пошта', arrived: 'Чекаємо, поки клієнт забере', taken: 'Дочекайтесь грошей за накладеним платежем', returning: 'Заберіть посилку, товар повернеться на склад', done: 'Замовлення завершено', refused: 'Клієнт відмовився'};
const noNeed = o => st(o.status_id).code === 'buy' && (o.items ? !o.items.some(i => i.buy === 'need') : o.need_n != null && !+o.need_n);
const nextT = o => noNeed(o) ? 'До відправки' : o.ship === 'pickup' && st(o.status_id).code === 'pack' ? 'Видати клієнту' : NEXT[st(o.status_id).code];
const BUY = {stock: ['Є на складі', 'g'], need: ['Треба замовити', 'w'], ordered: ['Їде від постачальника', ''], got: ['Прийшов', 'g']};
const left = o => Math.max(0, Math.round((num(o.total) - num(o.paid)) * 100) / 100);

/** Запускає наступний крок; повертає вікно, якщо потрібне уточнення. */
async function step(o, open) {
  const c = st(o.status_id).code;
  if (c === 'wait') return open({w: 'recv', id: o.id});
  if (c === 'pack' && o.ship !== 'pickup' && !(o.ship === 'other') && !o.ttn) return open({w: 'ship', id: o.id});
  if ((c === 'arrived' || c === 'taken' || (c === 'pack' && o.ship === 'pickup')) && left(o) > 0) return open({w: 'pay', id: o.id, c});
  await api('orders.next', {id: o.id, from: c});
  say(`№${o.num}: ${c === 'new' ? 'підтверджено' : 'готово'}`, 0, ['new', 'sent'].includes(c) ? undoSt(o.id, o.status_id) : null); changed();
}
function Win({w, close}) {
  const [o, so] = useState(null);
  useEffect(() => { api('orders.get', {id: w.id}).then(so, e => { fail(e); close(); }); }, [w.id]);
  if (!o) return null;
  const done = t => { say(t || 'Готово'); changed(); close(); };
  return w.w === 'pay' ? html`<${PayWin} o=${o} c=${w.c} close=${close} done=${done} />` : w.w === 'ship' ? html`<${ShipWin} o=${o} close=${close} done=${done} />` : html`<${RecvWin} o=${o} close=${close} done=${done} />`;
}
function PayWin({o, c, close, done}) {
  const rid = useRid();
  const [a, sa] = useState(left(o)), [acc, sc] = useState(defAcc(o.pay)), [note, sn] = useState('');
  const t = c ? (c === 'arrived' ? 'Клієнт забрав посилку' : c === 'pack' ? 'Видача клієнту' : 'Гроші отримано') : 'Прийняти оплату';
  const run = async amt => { if (c) await api('orders.next', {id: o.id, from: c, amount: amt, account_id: acc}); else await api('orders.pay', {rid, id: o.id, amount: amt, account_id: acc, note}); done(); };
  return html`<${Dlg} title=${t} close=${close} foot=${html`${c && c !== 'taken' && html`<${Btn} on=${() => run(0)}>Гроші ще не прийшли<//>`}<${Btn} cls="p" on=${() => run(a)}>Прийняти ${fm(a)}<//>`}>
    <p>Замовлення №${o.num}, сума ${fm(o.total)}${num(o.paid) ? `, уже оплачено ${fm(o.paid)}` : ''}.</p>
    <div class="ff"><${F} l="Сума, ₴"><${Num} v=${a} on=${sa} autofocus /><//><${F} l="Куди прийшли гроші"><${Sel} v=${acc} on=${sc} o=${B.accounts} /><//></div>
    ${!c && html`<${F} l="Примітка" t="Щоб повернути гроші клієнту, вкажіть суму з мінусом"><${Inp} v=${note} on=${sn} /><//>`}<//>`;
}
function RecvWin({o, close, done}) {
  const L = o.items.filter(i => i.buy === 'ordered' || i.buy === 'need');
  const [ls, sl] = useState(L.map(i => ({...i, price: i.cost ?? '', supplier_id: i.supplier_id || ''}))), [pd, sp] = useState(false), [acc, sa] = useState(B.accounts[0]?.id);
  const set = (k, v) => sl(ls.map((x, n) => n === k ? {...x, ...v} : x));
  const tot = ls.reduce((s, l) => s + num(l.qty) * num(l.price), 0);
  const run = async () => {
    const g = {}; ls.forEach(l => (g[l.supplier_id || 0] ||= []).push(l));
    for (const k in g) await api('purchase.receive', {supplier_id: +k, lines: g[k].map(l => ({item_id: l.id, product_id: l.product_id, qty: l.qty, ...(can('profit') ? {price: l.price} : {})})), paid: pd ? g[k].reduce((s, l) => s + num(l.qty) * num(l.price), 0) : 0, account_id: acc});
    if (!L.length) await api('orders.status', {id: o.id, status_id: code('pack').id});
    done('Товар прийнято на склад');
  };
  return html`<${Dlg} wide title="Товар прийшов" close=${close} foot=${html`<${Btn} cls="p" on=${run}>Прийняти${tot && can('profit') ? ' на ' + fm(tot) : ''}<//>`}>
    ${ls.map((l, k) => html`<div class="it0"><b>${l.name}</b><div class="ff"><${F} l="Кількість"><input value=${fq(l.qty)} disabled /><//>${can('profit') && html`<${F} l="Закупівельна ціна, ₴"><${Num} v=${l.price} on=${v => set(k, {price: v})} /><//>`}<${F} l="Постачальник"><${Sel} v=${l.supplier_id} on=${v => set(k, {supplier_id: v})} o=${B.suppliers} empty="Не вказано" /><//></div></div>`)}
    ${!ls.length && html`<p>Усі товари вже на складі.</p>`}
    ${can('money') && ls.length > 0 && html`<div class="row"><${Chk} v=${pd} on=${sp}>Одразу оплачено постачальнику<//>${pd && html`<${Sel} v=${acc} on=${sa} o=${B.accounts} style="width:auto" />`}</div>`}<//>`;
}
function ShipWin({o, close, done}) {
  const np = o.ship === 'np' && B.np, w = splitN(o.client?.name);
  const [m, sm] = useState(np ? 'new' : 'num'), [ttn, st_] = useState('');
  const [d, sd] = useState({first: w[0] || '', last: w[1] || '', phone: o.client?.phone || '', weight: B.npd.weight || 1, len: 30, wid: 20, hei: 10, ...(o.box || {}), cost: o.total, cod: o.pay === 'cod' ? left(o) : 0, payer: B.npd.payer || 'Recipient', descr: B.npd.descr, city: o.ship_city, city_ref: o.ship_city_ref, wh: o.ship_wh, wh_ref: o.ship_wh_ref, postomat: /поштомат/i.test(o.ship_wh)});
  const s = v => sd(x => ({...x, ...v})), [ad, sad] = useState('');
  useEffect(() => { if (np && !(o.ship_city_ref && o.ship_wh_ref) && (o.ship_city || o.ship_wh)) { sad('Шукаю адресу…'); api('np.parse', {text: [o.ship_city, o.ship_wh].filter(Boolean).join(', ')}).then(r => { if (r.city_ref) s({city: r.city, city_ref: r.city_ref, wh: r.wh || o.ship_wh, wh_ref: r.wh_ref, postomat: r.postomat}); sad(r.sure ? '' : `Клієнт указав: ${[o.ship_city, o.ship_wh].filter(Boolean).join(', ')}. ${r.why}.`); }, () => sad('')); } }, []);
  const run = async () => {
    if (m === 'new') { const r = await api('np.create', {id: o.id, ...d}); window.open('api.php?a=label&id=' + o.id, '_blank'); say(`ТТН ${r.ttn} створено`); changed(); close(); return; }
    await api('orders.next', {id: o.id, from: 'pack', ttn}); done('Відправлено');
  };
  return html`<${Dlg} wide=${m === 'new'} title=${`Відправка замовлення №${o.num}`} close=${close} foot=${html`${m === 'num' && html`<${Btn} on=${async () => { await api('orders.next', {id: o.id, from: 'pack'}); done('Відправлено'); }}>Відправити без ТТН<//>`}<${Btn} cls="p" disabled=${m === 'num' && !ttn.trim()} on=${run}>${m === 'new' ? 'Створити ТТН' : 'Відправлено'}<//>`}>
    ${np && html`<div class="seg"><button class=${m === 'new' ? 'on' : ''} onClick=${() => sm('new')}>Створити ТТН</button><button class=${m === 'num' ? 'on' : ''} onClick=${() => sm('num')}>ТТН уже є</button></div>`}
    ${m === 'num' ? html`<p class="mut">${B.ship[o.ship]}: ${[o.ship_city, o.ship_wh].filter(Boolean).join(', ') || 'адресу не вказано'}</p><${F} l="Номер ТТН"><${Inp} v=${ttn} on=${st_} inputmode="numeric" autofocus onKeyDown=${e => e.key === 'Enter' && ttn.trim() && run().catch(fail)} /><//>`
      : html`<div class="ff"><${F} l="Прізвище"><${Inp} v=${d.last} on=${v => s({last: v})} /><//><${F} l="Ім’я"><${Inp} v=${d.first} on=${v => s({first: v})} /><//><${F} l="Телефон"><${Inp} v=${d.phone} on=${v => s({phone: v})} inputmode="tel" /><//></div>
      ${ad && html`<p class="nt0 sm">${ad}</p>`}<${NpAddr} v=${{ship_city: d.city, ship_city_ref: d.city_ref, ship_wh: d.wh, ship_wh_ref: d.wh_ref}} on=${v => s({...('ship_city' in v ? {city: v.ship_city, city_ref: v.ship_city_ref} : {}), ...('ship_wh' in v ? {wh: v.ship_wh, wh_ref: v.ship_wh_ref, postomat: v.postomat ?? /поштомат/i.test(v.ship_wh)} : {})})} />
      <div class="ff"><${F} l="Вага, кг"><${Num} v=${d.weight} on=${v => s({weight: v})} /><//><${F} l="Довжина, см"><${Num} v=${d.len} on=${v => s({len: v})} /><//><${F} l="Ширина, см"><${Num} v=${d.wid} on=${v => s({wid: v})} /><//><${F} l="Висота, см"><${Num} v=${d.hei} on=${v => s({hei: v})} /><//></div>
      <div class="ff"><${F} l="Оголошена вартість, ₴"><${Num} v=${d.cost} on=${v => s({cost: v})} /><//><${F} l="Накладений платіж, ₴" t="0, якщо вже оплачено"><${Num} v=${d.cod} on=${v => s({cod: v})} /><//><${F} l="Доставку платить"><${Sel} v=${d.payer} on=${v => s({payer: v})} o=${[['Recipient', 'Отримувач'], ['Sender', 'Відправник']]} /><//><${F} l="Опис"><${Inp} v=${d.descr} on=${v => s({descr: v})} /><//></div>`}<//>`;
}
function NpAddr({v, on}) {
  const live = B.np;
  return html`<div class="ff"><${F} l="Місто">${live ? html`<${Sug} v=${v.ship_city} on=${t => on({ship_city: t, ship_city_ref: '', ship_wh_ref: ''})} load=${q => api('np.cities', {q})} pick=${c => on({ship_city: c.name, ship_city_ref: c.ref, ship_wh: '', ship_wh_ref: ''})} item=${c => c.name} />` : html`<${Inp} v=${v.ship_city} on=${t => on({ship_city: t, ship_city_ref: ''})} />`}<//>
    <${F} l="Відділення або поштомат">${live && v.ship_city_ref ? html`<${Sug} min=${0} v=${v.ship_wh} on=${t => on({ship_wh: t, ship_wh_ref: ''})} load=${q => api('np.warehouses', {city: v.ship_city_ref, q})} pick=${c => on({ship_wh: c.name, ship_wh_ref: c.ref, postomat: c.postomat})} item=${c => c.name} />` : html`<${Inp} v=${v.ship_wh} on=${t => on({ship_wh: t, ship_wh_ref: ''})} />`}<//></div>`;
}
/** Повідомлення клієнту за шаблоном: CRM підставляє дані, надсилаєте ви. */
const fillMsg = (x, o) => { const c = o.client || {}, v = {'клієнт': c.name, 'номер': o.num, 'товари': o.items.map(i => i.name + (num(i.qty) > 1 ? ` (${fq(i.qty)} шт)` : '')).join(', '), 'сума': fm(o.total), 'борг': fm(left(o)), 'ттн': o.ttn, 'місто': o.ship_city, 'відділення': o.ship_wh, 'авто': o.car, 'реквізити': B.req, 'посилання': o.url, 'магазин': B.company};
  return x.replace(/\{([^{}]+)\}/g, (m, k) => { k = k.trim().toLowerCase(); return k in v ? v[k] || '' : m; }).replace(/[ \t]{2,}/g, ' ').replace(/ ,/g, ',').replace(/(, ?)+\./g, '.').trim(); };
async function copyT(t) { try { await navigator.clipboard.writeText(t); } catch { const a = document.createElement('textarea'); a.value = t; a.style.position = 'fixed'; document.body.append(a); a.select(); const k = document.execCommand('copy'); a.remove(); if (!k) throw new Error('Браузер не дав скопіювати. Виділіть текст вручну.'); } }
const pubUrl = async id => new URL('p.php?k=' + (await api('orders.link', {id})).k, location.href).href;
/** Ціна продажу за націнкою з налаштувань, округлена вгору до 5 ₴. */
const mk = c => { c = num(c); const m = c > 0 && (B.markup || []).find(x => !x.to || c <= x.to); return m ? Math.ceil(c * (1 + m.pct / 100) / 5 - 1e-9) * 5 : 0; };
const Mk = ({c, p, on}) => { const v = mk(c); return v > 0 && v !== num(p) && html`<button type="button" class="b q s" style="justify-self:start" onClick=${e => { e.preventDefault(); on(v); }}>Продаж з націнкою ${fm(v)}</button>`; };
function RetWin({o, close}) {
  const [r, sr] = useState(Object.fromEntries(o.items.map(i => [i.id, num(i.ret)]))), [bad, sb] = useState(false), [acc, sa] = useState(defAcc(o.pay)), [own, so] = useState(null), [why, sw] = useState('');
  const tot = Math.max(0, o.items.reduce((s, i) => s + (num(i.qty) - num(r[i.id])) * num(i.price), 0) - num(o.discount)), sum = own ?? Math.max(0, Math.round((num(o.paid) - tot) * 100) / 100), more = o.items.some(i => num(r[i.id]) > num(i.ret));
  return html`<${Dlg} wide title=${`Повернення від клієнта, №${o.num}`} close=${close} foot=${html`<${Btn} cls="p" on=${async () => { await api('orders.return', {id: o.id, rets: r, bad: bad && more ? 1 : 0, reason: more ? why : '', refund: sum, account_id: acc}); say('Повернення записано'); changed(); close(); }}>Записати повернення<//>`}>
    ${o.items.map(i => html`<div class="it0 row nw"><div class="sp"><b>${i.name}</b><div class="mut sm">${fq(i.qty)} шт × ${fm(i.price)}</div></div><${F} l="Повернув, шт"><${Num} v=${r[i.id]} on=${v => sr({...r, [i.id]: v})} style="width:96px" /><//><button class="b s" onClick=${() => sr({...r, [i.id]: num(i.qty)})}>Усе</button></div>`)}
    ${more && html`<div class="fl" role="group" aria-label="Причина">${B.reasons.map(x => html`<button class=${'chip nt' + (why === x ? ' on' : '')} aria-pressed=${why === x} onClick=${() => { sw(why === x ? '' : x); if (x === 'Брак') sb(true); }}>${x}</button>`)}</div>`}
    ${more && html`<${Chk} v=${bad} on=${sb}>Товар бракований: одразу списати, на склад не повертати<//>`}
    <div class="ff"><${F} l="Повернути клієнту грошей, ₴" t=${`Клієнт заплатив ${fm(o.paid)}, за товари лишається ${fm(tot)}`}><${Num} v=${sum} on=${so} /><//>${num(sum) > 0 && html`<${F} l="З якої каси"><${Sel} v=${acc} on=${sa} o=${B.accounts} /><//>`}</div><//>`;
}
function LinkWin({id, close}) {
  const [u, su] = useState(''); useEffect(() => { pubUrl(id).then(su, e => { fail(e); close(); }); }, []);
  return html`<${Dlg} title="Посилання для клієнта" close=${close} foot=${html`<${Btn} cls="bad" on=${async () => { if (!await ask('Вимкнути посилання? Клієнт більше не зможе його відкрити.', 'Вимкнути')) return; await api('orders.link', {id, off: 1}); say('Посилання вимкнено'); changed(); close(); }}>Вимкнути<//><a class="b" target="_blank" rel="noopener" href=${u}>Відкрити</a><${Btn} cls="p" disabled=${!u} on=${async () => { await copyT(u); say('Посилання скопійовано'); changed(); close(); }}>Скопіювати<//>`}><input readonly aria-label="Посилання" value=${u} onFocus=${e => e.target.select()} /><p class="mut">Клієнт без входу побачить своє замовлення: товари, суму, статус, доставку й ТТН. Закупівельних цін і приміток там немає. Посилання містить ім’я й телефон клієнта, тому надсилайте його лише йому.</p><//>`;
}
function MsgWin({o: o0, close}) {
  const [url, su] = useState(''), o = {...o0, url}, need = t => /\{\s*посилання\s*\}/i.test(t || '');
  const start = {sent: 'Відправлено', arrived: 'Чекає на відділенні', new: 'Замовлення прийнято'}[st(o.status_id).code], k0 = Math.max(0, B.msgs.findIndex(m => m.t === start));
  const [k, sk] = useState(k0), [x, sx] = useState(fillMsg(B.msgs[k0]?.x || '', o)), ph = tel(o.client?.phone).slice(4);
  useEffect(() => { if (need(B.msgs[k0]?.x)) pubUrl(o.id).then(x => { su(x); sx(fillMsg(B.msgs[k0].x, {...o, url: x})); }, fail); }, []);
  const go1 = async url => { await copyT(x); if (url) window.open(url, url.startsWith('http') ? '_blank' : '_self'); say(url ? 'Текст скопійовано, вставте його в чат' : 'Текст скопійовано'); await api('orders.msg', {id: o.id, t: B.msgs[k]?.t}); changed(); };
  return html`<${Dlg} title="Написати клієнту" close=${close} foot=${html`${ph.length > 10 && html`<${Btn} on=${() => go1('viber://chat?number=%2B' + ph)}>Viber<//><${Btn} on=${() => go1('https://t.me/+' + ph)}>Telegram<//><${Btn} on=${() => go1('sms:+' + ph + '?body=' + encodeURIComponent(x))}>SMS<//>`}<${Btn} cls="p" on=${() => go1()}>Скопіювати<//>`}>
    <div class="fl">${B.msgs.map((m, n) => html`<button class=${'chip nt' + (n === k ? ' on' : '')} onClick=${async () => { try { const x = need(m.x) && !url ? await pubUrl(o.id) : url; su(x); sk(n); sx(fillMsg(m.x, {...o, url: x})); } catch (e) { fail(e); } }}>${m.t}</button>`)}</div><textarea rows="7" aria-label="Текст повідомлення" value=${x} onInput=${e => sx(e.target.value)}></textarea><p class="mut sm">CRM сама нічого не надсилає: текст копіюється, а ви вставляєте його в чат. Шаблони змінюються в налаштуваннях.</p><//>`;
}
const inDays = (n, h = 10) => iso(new Date(Date.now() + n * 864e5)) + `T${p2(h)}:00`;
function TaskWin({t, close}) {
  const [d, sd] = useState({text: '', user_id: B.me.id, ...t, due_at: (t.due_at || '').slice(0, 16).replace(' ', 'T')}), s = v => sd(x => ({...x, ...v}));
  const save = async () => { await api('tasks.save', {id: d.id, text: d.text, due_at: d.due_at, user_id: d.user_id, ...(d.id ? {} : {order_id: d.order_id, contact_id: d.contact_id})}); say('Збережено'); changed(); reboot(); close(); };
  return html`<${Dlg} title=${d.id ? 'Справа' : 'Нова справа'} close=${close} foot=${html`${d.id && html`<${Btn} cls="bad" on=${async () => { if (await ask('Видалити справу?', 'Видалити')) { await api('tasks.delete', {id: d.id}); changed(); reboot(); close(); } }}>Видалити<//>`}<${Btn} cls="p" on=${save}>Зберегти<//>`}>
    ${d.order_num && html`<p class="mut">Замовлення №${d.order_num}${d.contact ? ', ' + d.contact : ''}</p>`}<${F} l="Що зробити"><${Inp} v=${d.text} on=${v => s({text: v})} autofocus placeholder="Передзвонити клієнту" onKeyDown=${e => e.key === 'Enter' && save().catch(fail)} /><//>
    <div class="ff"><${F} l="Коли"><input type="datetime-local" value=${d.due_at} onInput=${e => s({due_at: e.target.value})} /><//><${F} l="Хто виконує"><${Sel} v=${d.user_id} on=${v => s({user_id: v})} o=${B.users} empty="Будь-хто" /><//></div>
    <div class="row"><button class="b s" onClick=${() => s({due_at: (x => iso(x) + `T${p2(x.getHours())}:${p2(x.getMinutes())}`)(new Date(Date.now() + 36e5))})}>За годину</button><button class="b s" onClick=${() => s({due_at: inDays(1)})}>Завтра о 10:00</button><button class="b s" onClick=${() => s({due_at: inDays(3)})}>За 3 дні</button>${d.due_at && html`<button class="b s q" onClick=${() => s({due_at: ''})}>Без часу</button>`}</div><//>`;
}
const late = t => !t.done_at && t.due_at && dt(t.due_at) <= new Date();
const Task = ({t, edit, full}) => html`<div class="row nw tk"><input type="checkbox" aria-label=${'Виконано: ' + t.text} checked=${!!t.done_at} onChange=${e => api('tasks.save', {id: t.id, done: e.target.checked}).then(() => { changed(); reboot(); }, fail)} /><button class="sp" onClick=${() => edit(t)}><span class=${t.done_at ? 'mut' : ''} style=${t.done_at ? 'text-decoration:line-through' : ''}>${t.text}</span>${full && (t.contact || (t.user_id && +t.user_id !== +B.me.id)) && html`<span class="mut sm">${[t.contact, +t.user_id !== +B.me.id && t.user].filter(Boolean).join(', ')}</span>`}</button>${full && t.phone && html`<a class="sm nwr hp" href=${tel(t.phone)}>${t.phone}</a>`}${full && t.order_id && html`<a class="nwr" href=${'#o' + t.order_id}>№${t.order_num}</a>`}${t.due_at && html`<span class=${'tag ' + (late(t) ? 'w' : '')}>${fd(t.due_at)}</span>`}</div>`;
const blank = () => ({id: 0, client: {name: '', phone: ''}, items: [], source: '', car: '', note: '', client_note: '', ship: 'np', ship_city: '', ship_city_ref: '', ship_wh: '', ship_wh_ref: '', ttn: '', pay: 'cod', discount: 0, fee: 0, paid: 0, manager_id: B.me.id});

function Line({i, set, del, s, fresh, legacy}) {
  const p = can('profit'), [op, so] = useState(fresh && (!num(i.cost) || !i.supplier_id)), sup = B.suppliers.find(x => +x.id === +i.supplier_id)?.name, work = ['new', 'work'].includes(s.stage) && !legacy;
  return html`<div class="ol"><div class="row nw"><input class="nm" aria-label="Назва товару" value=${i.name} onInput=${e => set({name: e.target.value})} title=${i.name} /><button type="button" class="b q s ic" aria-label="Прибрати товар" onClick=${del}>✕</button></div>
    <div class="pr"><${Num} v=${i.qty} on=${v => set({qty: v})} aria-label="Кількість" /><span class="mut">шт ×</span><${Num} v=${i.price} on=${v => set({price: v})} aria-label="Ціна продажу" placeholder="Ціна" /><span class="mut">₴</span><b>${fm((num(i.qty) - num(i.ret)) * num(i.price))}</b></div>
    <div class="row sm"><span class="mut">${i.sku || ''}</span>${num(i.ret) > 0 && html`<span class="tag w">повернуто ${fq(i.ret)}</span>`}${i.id && work ? html`<span class=${'tag ' + BUY[i.buy][1]}>${BUY[i.buy][0]}</span>` : fresh && i.stock !== undefined && html`<span class=${'tag ' + (i.stock > 0 ? 'g' : '')}>${i.stock > 0 ? 'на складі ' + fq(i.stock) : 'немає на складі'}</span>`}<span class="sp"></span><button type="button" class="b q s" aria-expanded=${op} onClick=${() => so(!op)}>${op ? 'Сховати закупку' : p && num(i.cost) ? `Закупка ${fm(i.cost)}${sup ? ', ' + sup : ''}` : sup || 'Закупка'}</button></div>
    ${op && html`<div class="ff">${p && html`<${F} l="Закупівельна ціна, ₴"><${Num} v=${i.cost} on=${v => set({cost: v})} /><${Mk} c=${i.cost} p=${i.price} on=${v => set({price: v})} /><//>`}<${F} l="Постачальник"><${Sel} v=${i.supplier_id} on=${v => set({supplier_id: v})} o=${B.suppliers} empty="Не вказано" /><//><${F} l="Артикул"><${Inp} v=${i.sku} on=${v => set({sku: v})} /><//></div>${i.id && work && i.buy !== 'got' && html`<div><button type="button" class="b s" onClick=${() => { const v = i.buy === 'stock' ? 'need' : 'stock'; set({buy: v, buy_set: 1}); }}>${i.buy === 'stock' ? 'Насправді немає, треба замовити' : 'Насправді є на складі'}</button></div>`}`}</div>`;
}
function Order({id, seed, close}) {
  const [o, so] = useState(id ? null : {...blank(), ...(seed || {})}), [dirty, sd] = useState(!id && !!seed), [q, sq] = useState(''), [win, sw] = useState(null), [msg, sm] = useState(''), [ex, sx] = useState({}), [hist, sh] = useState(false), [tw, stw] = useState(null), [mw, smw] = useState(false), [rc, src] = useState(null), [lw, slw] = useState(false), [rw, srw] = useState(false);
  const dr = useRef(false); dr.current = dirty;
  const load = async () => { if (!id) return; try { const x = await api('orders.get', {id}); so(x); sd(false); } catch (e) { fail(e); close(); } };
  useEffect(() => { load(); if (!id) document.querySelector('.dr input[inputmode=tel]')?.focus(); }, [id]);
  useChange(() => { if (!dr.current) load(); });
  const bye = async () => { if (dr.current && o.items.length + (o.client?.phone || '').length > 0 && !await ask('Закрити без збереження?', 'Закрити')) return; close(); };
  useEsc(bye);
  const sv = useRef(), rid = useRid(); useEffect(() => { const k = e => { if ((e.ctrlKey || e.metaKey) && ['s', 'S', 'і', 'І', 'Enter'].includes(e.key) && stack.length === 1 && e.target.tagName !== 'TEXTAREA') { e.preventDefault(); sv.current?.(); } }; addEventListener('keydown', k); return () => removeEventListener('keydown', k); }, []);
  if (!o) return html`<div class="ov"><div class="dr"><${Wait} /></div></div>`;
  const set = v => { so(x => ({...x, ...v})); sd(true); };
  const cl = v => set({client: {...o.client, ...v}});
  const it = (k, v) => set({items: o.items.map((x, n) => n === k ? {...x, ...v} : x)});
  const add = p => { const k = o.items.findIndex(x => p.id && x.product_id === p.id); if (k >= 0) it(k, {qty: num(o.items[k].qty) + 1}); else set({items: [...o.items, {key: Math.random(), product_id: p.id || null, name: p.name, sku: p.sku || '', qty: 1, price: p.price || '', cost: p.cost || '', supplier_id: p.supplier_id || '', stock: p.qty}]}); sq(''); };
  const sub = o.items.reduce((s, i) => s + (num(i.qty) - num(i.ret)) * num(i.price), 0), total = Math.max(0, sub - num(o.discount)), cost = o.items.reduce((s, i) => s + (num(i.qty) - num(i.ret)) * num(i.cost), 0), profit = total - cost - num(o.fee);
  const save = async (quiet, conf) => { const r = await api('orders.save', {...o, client: o.client || {}, ...(id ? {} : {rid})}); sd(false); dr.current = false; if (!quiet) say(id ? 'Збережено' : 'Замовлення створено'); if (!id) { if (o.lead_id) await api('leads.save', {id: o.lead_id, status: 'done', order_id: r.id}); if (conf) await api('orders.next', {id: r.id, from: 'new'}); changed(); go('o' + r.id); } else { await load(); changed(); } return r; };
  const lock = useRef(false); sv.current = () => { if (lock.current || !(dirty || !id)) return; lock.current = true; save(false, !id).catch(fail).finally(() => { lock.current = false; }); };
  const at = id ? SEQ.indexOf(+id) : -1, hop = async n => { try { if (dirty) await save(true); go('o' + SEQ[at + n]); } catch (e) { fail(e); } };
  const s = id ? st(o.status_id) : {name: 'Нове замовлення', color: '#2563eb'};
  const next = async () => { if (dirty) await save(true); await step({...o, total, paid: o.paid}, sw); };
  const act = async (a, d, t) => { await api(a, d); t && say(t); await load(); changed(); };
  return html`<div class="ov" onMouseDown=${e => e.target === e.currentTarget && bye()}><div class="dr" role="dialog" aria-modal="true" aria-label=${id ? 'Замовлення ' + o.num : 'Нове замовлення'} style=${`--c:${s.color}`}>
  <header><div class="row nw"><h1 class="nwr">${id ? '№' + o.num : 'Нове замовлення'}</h1>${at >= 0 && SEQ.length > 1 && html`<span class="hop"><button class="b q ic" aria-label="Попереднє замовлення" disabled=${at < 1} onClick=${() => hop(-1)}>‹</button><span class="mut sm">${at + 1} з ${SEQ.length}</span><button class="b q ic" aria-label="Наступне замовлення" disabled=${at >= SEQ.length - 1} onClick=${() => hop(1)}>›</button></span>`}${id > 0 && html`<${Sel} v=${o.status_id} aria-label="Статус" style="width:auto;max-width:230px;font-weight:600" on=${async v => { try { if (dirty) await save(true); await act('orders.status', {id, status_id: v}, 'Статус змінено'); } catch (e) { fail(e); load(); } }} o=${B.statuses} /><span class="mut sm hp el">${fd(o.created_at)}${o.source ? ', ' + o.source : ''}</span>`}<span class="sp"></span>${id > 0 && html`<button class="b s" onClick=${() => smw(true)}>Написати</button><button class="b s" onClick=${() => slw(true)}>Посилання</button>`}${id > 0 && html`<a class="b s" target="_blank" href=${'print.php?t=invoice&id=' + id}>Друк</a>`}<${X} on=${bye} /></div>
    ${id > 0 && NEXT[s.code] && html`<div class="step"><p><b>Що далі</b>${noNeed(o) ? 'Товар уже є, збирайте посилку' : HINT[s.code] || ''}</p>${NEXT[s.code] && html`<${Btn} cls="p" on=${next}>${nextT(o)}<//>`}</div>`}
    ${o.alert && html`<div class="warn"><b>${o.alert}</b><span class="sp"></span><${Btn} cls="s" on=${() => act('orders.status', {id, status_id: code('refused').id}, 'Переведено у «Відмова»')}>Закрити як відмову<//><${Btn} cls="s q" on=${() => act('orders.alert', {id})}>Сховати<//></div>`}</header>
  <div class="bd"><div class="g2"><div class="col">
    ${!id && html`<${ClientBox} o=${o} cl=${cl} set=${set} />`}
    <section class="sec"><div class="row"><h2>Товари</h2><span class="sp"></span>${id > 0 && ['ship', 'done'].includes(s.stage) && html`<button class="b s" onClick=${() => srw(true)}>Повернення</button>`}${id > 0 && !o.legacy && ['new', 'work'].includes(s.stage) && can('stock') && html`<${Btn} cls="s" on=${async () => { if (dirty) await save(true); const x = await api('orders.get', {id}); src(buySeed(x.items.filter(i => i.buy === 'need' || i.buy === 'ordered').map(i => ({...i, num: x.num})), [{id, num: x.num}], x.items.map(i => i.product_id))); }}>Оприбуткувати<//>`}</div>
      ${o.items.map((i, k) => html`<${Line} key=${i.id || i.key} i=${i} set=${v => it(k, v)} del=${() => set({items: o.items.filter((_, n) => n !== k)})} s=${s} fresh=${!i.id} legacy=${o.legacy} />`)}
      <${Sug} v=${q} on=${sq} placeholder="Додати товар: артикул або назва" aria-label="Додати товар" load=${t => api('products.suggest', {q: t})} pick=${add} enter=${() => add({name: q.trim()})} item=${p => html`<span>${p.name}</span><b class="nwr">${fm(p.price)}</b><span class="mut sm">${[p.sku, p.brand].filter(Boolean).join(', ')}</span><span class=${'sm nwr ' + (p.qty - p.reserved > 0 ? 'ok' : 'mut')}>${p.qty - p.reserved > 0 ? 'є ' + fq(p.qty - p.reserved) : 'немає'}</span>`}
        foot=${(l, x) => html`<button type="button" onClick=${() => { x(); add({name: q.trim()}); }}><span>Додати «${q}» як новий товар</span></button>`} />
      <div class="tot">${num(o.discount) > 0 || ex.d ? html`<span>Знижка, ₴</span><${Num} v=${o.discount} on=${v => set({discount: v})} style="width:112px;text-align:right" aria-label="Знижка" />` : ''}${can('profit') && (num(o.fee) > 0 || ex.f) ? html`<span>Комісія Prom, ₴</span><${Num} v=${o.fee} on=${v => set({fee: v})} style="width:112px;text-align:right" aria-label="Комісія" />` : ''}
        <span class="big">До сплати</span><span class="big r">${fm(total)}</span>${can('profit') && html`<span class="mut">Ваш прибуток</span><b class=${'r ' + (profit > 0 ? 'ok' : profit < 0 ? 'red' : '')}>${fm(o.legacy && !dirty ? o.profit : profit)}</b>`}</div>
      <div class="row">${num(o.client?.discount) > 0 && !num(o.discount) && ['new', 'work'].includes(id ? s.stage : 'new') && sub > 0 && html`<button type="button" class="b s" onClick=${() => set({discount: Math.round(sub * num(o.client.discount)) / 100})}>Знижка клієнта ${fq(o.client.discount)}%: −${fm(Math.round(sub * num(o.client.discount)) / 100)}</button>`}${!(num(o.discount) > 0 || ex.d) && html`<button type="button" class="b q s" onClick=${() => sx({...ex, d: 1})}>+ Знижка</button>`}${can('profit') && !(num(o.fee) > 0 || ex.f) && html`<button type="button" class="b q s" onClick=${() => sx({...ex, f: 1})}>+ Комісія Prom</button>`}</div></section>
    ${id > 0 && html`<section class="sec"><div class="row"><h2>Оплата</h2><span class="sp"></span><span class=${left({total, paid: o.paid}) ? 'red' : 'ok'}>${left({total, paid: o.paid}) ? 'Не оплачено ' + fm(left({total, paid: o.paid})) : 'Оплачено'}</span></div>
      ${o.pays.map(p => html`<div class="row nw"><span class="sp">${p.kind === 'order' ? p.account : p.category}${p.note ? ', ' + p.note : ''} <span class="mut sm">${fd(p.created_at)}</span></span><b class="nwr">${fm(p.amount)}</b>${p.kind === 'order' && can('delete') && html`<button class="b q s ic" aria-label="Видалити оплату" onClick=${async () => { if (await ask(`Видалити оплату ${fm(p.amount)}?`, 'Видалити')) act('orders.unpay', {id: p.id}).catch(fail); }}>✕</button>`}</div>`)}
      <div><button class="b s" onClick=${() => sw({w: 'pay', id})}>Прийняти оплату</button></div></section>
    <section class="sec"><div class="row"><h2>Коментарі</h2><span class="sp"></span><button class="b q s" onClick=${() => sh(!hist)}>${hist ? 'Лише коментарі' : 'Вся історія'}</button></div>
      <form class="row nw" onSubmit=${e => { e.preventDefault(); msg.trim() && act('orders.comment', {id, text: msg}).then(() => sm(''), fail); }}><${Inp} v=${msg} on=${sm} placeholder="Написати коментар" aria-label="Коментар" /><button class="b">Додати</button></form>
      <div class="ev">${o.events.filter(e => hist || e.kind === 'comment').map(e => html`<div><div class="mut sm">${e.user || 'CRM'}, ${fd(e.created_at)}</div><div class=${e.kind === 'comment' ? 'cm' : ''}>${e.text}</div></div>`)}</div></section>`}
  </div><div class="col">
    ${id > 0 && html`<${ClientBox} o=${o} cl=${cl} set=${set} />`}
    <section class="sec"><h2>Доставка</h2>
      <div class="ff"><${F} l="Доставка"><${Sel} v=${o.ship} on=${v => set({ship: v})} o=${Object.entries(B.ship)} /><//><${F} l="Оплата"><${Sel} v=${o.pay} on=${v => set({pay: v})} o=${Object.entries(B.pay)} /><//></div>
      ${o.ship === 'np' ? html`<${NpAddr} v=${o} on=${set} />` : o.ship !== 'pickup' && html`<div class="ff"><${F} l="Місто"><${Inp} v=${o.ship_city} on=${v => set({ship_city: v})} /><//><${F} l="Адреса або індекс"><${Inp} v=${o.ship_wh} on=${v => set({ship_wh: v})} /><//></div>`}
      ${id > 0 && o.ship !== 'pickup' && html`<${F} l="ТТН"><${Inp} v=${o.ttn} on=${v => set({ttn: v})} /><//>${o.track_text && html`<p class="sm">${o.track_text} <span class="mut">${fd(o.track_at)}</span></p>`}
      <div class="row">${o.ttn && o.ship === 'np' && B.np && html`<a class="b s" target="_blank" href=${'api.php?a=label&id=' + id}>Наліпка</a><${Btn} cls="s" on=${() => act('np.track', {id}, 'Оновлено')}>Де посилка<//>`}${o.ttn_ref && html`<${Btn} cls="s q bad" on=${async () => { if (await ask(`Видалити ТТН ${o.ttn} у Новій Пошті?`, 'Видалити')) await act('np.cancel', {id}, 'ТТН видалено'); }}>Видалити ТТН<//>`}${o.ttn && o.ship === 'ukr' && html`<a class="b s" target="_blank" rel="noopener" href=${'https://track.ukrposhta.ua/tracking_UA.html?barcode=' + encodeURIComponent(o.ttn)}>Де посилка</a>`}${!o.ttn && o.ship === 'np' && B.np && ['new', 'buy', 'wait', 'pack'].includes(s.code) && html`<button class="b s" onClick=${async () => { try { if (dirty) await save(true); sw({w: 'ship', id}); } catch (e) { fail(e); } }}>Створити ТТН</button>`}</div>`}</section>
    <section class="sec"><h2>Примітка</h2>
      ${o.client_note && html`<p class="sm"><span class="mut">Клієнт написав:</span> ${o.client_note}</p>`}
      <textarea aria-label="Примітка" placeholder="Видно на картці замовлення" value=${o.note || ''} onInput=${e => set({note: e.target.value})}></textarea>
      <div class="ff">${id > 0 && html`<${F} l="Звідки клієнт"><${Sel} v=${o.source} on=${v => set({source: v})} o=${srcO(o.source)} empty="Не вказано" /><//>`}<${F} l="Хто веде"><${Sel} v=${o.manager_id} on=${v => set({manager_id: v})} o=${B.users} empty="Ніхто" /><//></div></section>
    ${id > 0 && html`<section class="sec"><div class="row"><h2>Справи</h2><span class="sp"></span><button class="b s" onClick=${() => stw({order_id: id, order_num: o.num})}>Нагадати</button></div>${(o.tasks || []).map(t => html`<${Task} key=${t.id} t=${t} edit=${stw} />`)}</section>`}
    ${id > 0 && html`<section class="sec"><div class="row"><h2>Фото й файли</h2><span class="sp"></span><label class="b s">Додати<input type="file" accept="image/*,application/pdf" hidden multiple onChange=${async e => { try { for (const f of e.target.files) await api('files.upload', {id}, f); await load(); } catch (er) { fail(er); } e.target.value = ''; }} /></label></div>
      ${o.files.length > 0 && html`<div class="ph">${o.files.map(f => html`<div class="col" style="gap:2px"><a target="_blank" href=${'api.php?a=file&id=' + f.id}>${f.mime.startsWith('image') ? html`<img alt=${f.name} src=${'api.php?a=file&id=' + f.id} />` : 'PDF'}</a><button class="b q s" style="padding:0" onClick=${async () => { if (await ask('Видалити файл?', 'Видалити')) act('files.delete', {id: f.id}).catch(fail); }}>Видалити</button></div>`)}</div>`}</section>`}
    ${id > 0 && html`<div class="row"><a class="b s" target="_blank" href=${'print.php?t=warranty&id=' + id}>Гарантійний талон</a><button class="b s" onClick=${async () => { if (dr.current && !await ask('Продовжити без збереження змін?', 'Продовжити')) return; dr.current = false; App.seed = {client: o.client, car: o.car, source: o.source, ship: o.ship, pay: o.pay, ship_city: o.ship_city, ship_city_ref: o.ship_city_ref, ship_wh: o.ship_wh, ship_wh_ref: o.ship_wh_ref, items: o.items.map(i => ({key: Math.random(), product_id: i.product_id, name: i.name, sku: i.sku, qty: i.qty, price: i.price, cost: i.cost, supplier_id: i.supplier_id, stock: i.stock}))}; go('new'); }}>Повторити замовлення</button>${can('delete') && html`<${Btn} cls="s q bad" on=${async () => { if (await ask(`Видалити замовлення №${o.num} назавжди?`, 'Видалити')) { await api('orders.delete', {id}); sd(false); dr.current = false; say('Видалено'); changed(); close(); } }}>Видалити замовлення<//>`}</div>`}
  </div></div></div>
  ${(dirty || !id) && html`<footer><span class="mut">${id ? 'Є незбережені зміни' : ''}</span><span class="sp"></span>${id > 0 && html`<button class="b" onClick=${load}>Скасувати зміни</button>`}<b>${fm(total)}</b>${id ? html`<${Btn} cls="p" title="Ctrl + S" on=${() => save()}>Зберегти<//>` : html`<${Btn} on=${() => save()}>Лише записати<//><${Btn} cls="p" title="Ctrl + Enter" on=${() => save(false, 1)}>Створити й підтвердити<//>`}</footer>`}
  </div>${win && html`<${Win} w=${win} close=${() => sw(null)} />`}${rc && html`<${Receipt} seed=${rc} close=${() => src(null)} />`}${rw && html`<${RetWin} o=${o} close=${() => srw(false)} />`}${lw && html`<${LinkWin} id=${id} close=${() => slw(false)} />`}${tw && html`<${TaskWin} t=${tw} close=${() => stw(null)} />`}${mw && html`<${MsgWin} o=${{...o, total}} close=${() => smw(false)} />`}</div>`;
}
function ClientBox({o, cl, set}) {
  const c = o.client || {}, [pb, spb] = useState(false), [bf, sbf] = useState(null), ph = String(c.phone || '').replace(/\D/g, '');
  useEffect(() => { sbf(null); if (o.id || !(c.id || ph.length >= 10)) return; let on = true; const t = setTimeout(() => api('contacts.before', {id: c.id || 0, phone: c.phone}).then(r => on && sbf(r), () => {}), 350); return () => { on = false; clearTimeout(t); }; }, [c.id, ph, o.id]);
  const pick = x => set({client: {...c, ...x}, car: o.car || x.car || '', ...(!o.ship_city && x.city ? {ship_city: x.city, ship_wh: x.address, ship_city_ref: x.ship_city_ref || '', ship_wh_ref: x.ship_wh_ref || ''} : {})});
  const sg = {load: q => api('contacts.suggest', {q}), pick, item: x => html`<span>${x.name}</span><span class="mut sm nwr">${pl(x.orders, 'замовлення', 'замовлення', 'замовлень')}</span><span class="mut sm">${x.phone}</span><span class="mut sm">${x.city}</span>`};
  return html`<section class="sec"><div class="row"><h2>Клієнт</h2><span class="sp"></span>${!!c.id && c.phone && html`<a class="b s" href=${tel(c.phone)}>Подзвонити</a>`}${!o.id && !pb && html`<button type="button" class="b s" onClick=${() => spb(true)}>Вставити з чату</button>`}</div>
    ${bf && (bf.open.length > 0 || bf.refused > 0) && html`<div class="warn" role="status">${bf.open.length > 0 && html`<div>У клієнта вже є відкрите замовлення: ${bf.open.map((x, k) => html`${k ? ', ' : ''}<a href=${'#o' + x.id}>№${x.num}</a> на ${fm(x.total)}, ${st(x.status_id).name.toLowerCase()}`)}</div>`}${bf.refused > 0 && html`<div>Не забрав або відмовився: ${bf.refused} з ${bf.refused + bf.done}. Краще взяти передоплату.</div>`}</div>`}
    ${pb && html`<${PasteBox} o=${o} set=${set} close=${() => spb(false)} />`}
    <${F} l="Телефон"><${Sug} v=${c.phone} on=${v => cl({phone: v, ...(o.id ? {} : {id: 0})})} min=${3} inputmode="tel" autofocus=${!o.id} ...${sg} /><//><div class="ff"><${NameF} v=${c.name} on=${v => cl({name: v})} sg=${sg} /></div>
    ${c.flag === 'risk' && html`<div class="warn"><b>Ненадійний клієнт.</b> Відправляйте лише за передоплатою.</div>`}${c.flag === 'vip' && html`<div><span class="tag g">Постійний клієнт</span></div>`}
    ${c.orders > 0 && html`<div class="row sm"><a href=${'#c' + c.id}>${pl(c.orders, 'замовлення', 'замовлення', 'замовлень')}${c.spent ? ' на ' + fm(c.spent) : ''}</a>${c.refused > 0 && html`<span class="tag w">Відмов: ${c.refused}</span>`}</div>`}
    <${F} l="Авто (марка, модель, рік, VIN)"><${Inp} v=${o.car} on=${v => set({car: v})} /><//>${!o.id && html`<div class="fl" role="group" aria-label="Звідки клієнт"><span class="mut sm">Звідки:</span>${B.sources.map(x => html`<button type="button" class=${'chip nt' + (o.source === x ? ' on' : '')} aria-pressed=${o.source === x} onClick=${() => set({source: o.source === x ? '' : x})}>${x}</button>`)}</div>`}</section>`;
}
