/* wa_round_ui.js — 🔄 7-Day Round page (round7.html). Talks to wa.r7_get / wa.r7_start / wa.r7_save / wa.r7_count (empmanagment/wa_round.php). Needs WaPanels.util + api.js.
   All customers are cut into parts (who they are) x 7 days (fixed per phone number). The page shows, day first, the audience of every part. The owner ticks parts,
   chooses one of his own campaigns and presses Start: one normal campaign is made for "those parts x that day". Nothing runs by itself. */
(function () {
  'use strict';
  if (window.WaRound) return;
  const { esc, fmt, toast, errBox, loading } = WaPanels.util;
  const DAYS = ['', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
  let D = null, host = null, side = null, day = 0, tab = 'round', newPick = {}, newCamp = 0, newAt = '', lnDay = 1, lnCamp = {}, lnP = {}, npPrev = {}, msgOpen = {}, lnAt = {}, stCamp = {}, stAt = {}, offOf = {}, campOf = {}, atOf = {}, openG = {}, showEmpty = false, busy = false;

  const nOf = (s) => (s.count ? (s.count.parts[day] || 0) : 0);
  // the campaign list of ONE part (or of a whole group): 📷 = the message has a photo, 🎬 = a video
  // 📋 the picker (owner, 3 Dec 2026): a button; it opens "No campaign" and under it two buttons, 📢 Marketing | 🔧 Utility - a click shows all the templates of that kind
  //    (with a search box: there are 1,600+). 📋 = a copy of one of his own campaigns. Value: minus the template id, or the campaign id, 0 = nothing.
  const mIcon = (m) => (m === 'image' ? '📷 ' : m === 'video' ? '🎬 ' : m === 'document' ? '📄 ' : '');
  // 👁 THE MESSAGE ITSELF (owner, 3 Dec 2026: "I chose a message, I must see what goes in it"): as the customer gets it - photo / heading, text with the fill-ins (an example,
  //    marked), footer, buttons. From the server (wa.r7_msg), kept per value + {{2}} line. In the picker: 👁 beside every message; in a Lineup row: "👁 See the message".
  const MSG = {}, LIB = {};
  function msgLoad(c, p, ty) {
    const k = c + '|' + (p || '') + '|' + (ty || ''); if (MSG[k]) return; MSG[k] = { load: 1 };
    api.post('wa.r7_msg', { camp: c, p: p || '', type: ty || '' }).then((r) => { MSG[k] = { m: r.m }; }).catch((e) => { MSG[k] = { err: e.message }; }).then(() => { if (pk && pk.repaint) pk.repaint(); else draw(); });   // an open picker is not redrawn under the hand
  }
  function msgHtml(c, p, ty) {   // ty = the Lineup type, for the example of the automatic price (100 ml -> 2 x 100 ml)
    const X = MSG[c + '|' + (p || '') + '|' + (ty || '')]; if (!X || X.load) { msgLoad(c, p, ty); return '<div class="r7-msg r7-n">Loading the message…</div>'; } if (X.err) return `<div class="r7-msg r7-lw bad">⚠ ${esc(X.err)}</div>`;
    const m = X.m, vs = m.vars || [];
    let b = esc(m.body || '').replace(/\{\{\s*(\d+)\s*\}\}/g, (all, n) => { const v = vs[n - 1]; return v ? `<span class="r7-mv${v[2] ? ' a' : ''}" title="{{${n}}} = ${esc(v[1])}">${esc(v[0])}</span>` : all; });
    b = b.replace(/\*([^*\n]+)\*/g, '<b>$1</b>').replace(/(^|\s)_([^_\n]+)_(?=\s|$)/g, '$1<i>$2</i>').replace(/~([^~\n]+)~/g, '<s>$1</s>').replace(/\n/g, '<br>');
    const hd = m.head === 'IMAGE' ? (m.lib ? `<div class="r7-mh" data-lib="${m.lib}">📷 photo on top</div>` : '<div class="r7-mh">📷 photo on top (none chosen yet)</div>') : m.head === 'VIDEO' ? '<div class="r7-mh">🎬 video on top</div>' : m.head === 'DOCUMENT' ? '<div class="r7-mh">📄 PDF on top</div>' : (m.head_text ? `<div class="r7-mt">${esc(m.head_text)}</div>` : '');
    return `<div class="r7-msg"><div class="r7-mk">${m.cat === 'UTILITY' ? '🔧 Utility' : '📢 Marketing'} · <b>${esc(m.name)}</b>${m.camp ? ' · ' + esc(m.camp) : ''}</div><div class="r7-mbub">${hd}<div class="r7-mx">${b}</div>${m.footer ? `<div class="r7-mf">${esc(m.footer)}</div>` : ''}</div>${(m.buttons || []).length ? '<div class="r7-mb">' + m.buttons.map((x) => `<span>${esc(x)}</span>`).join('') + '</div>' : ''}${vs.length ? '<div class="r7-ml">' + vs.map((v, i) => `<span><b>{{${i + 1}}}</b> = ${esc(v[1])}</span>`).join('') + '</div>' : ''}</div>`;
  }
  function libImgs(root) {
    (root || document).querySelectorAll('[data-lib]:not([data-ld])').forEach((el) => { el.dataset.ld = '1'; const id = el.dataset.lib;
      (LIB[id] ? Promise.resolve(LIB[id]) : Promise.resolve().then(() => fetch(api.buildUrl('wa.lib_file', { id }), { headers: { Authorization: 'Bearer ' + api.token() } })).then((r) => { if (!r.ok) throw new Error('x'); return r.blob(); }).then((bl) => (LIB[id] = URL.createObjectURL(bl))))
        .then((u) => { el.innerHTML = `<img src="${u}" alt="photo">`; }).catch(() => { /* the label stays */ }); });
  }
  let pk = null, pkCat = '';
  const pickBtn = (cls, data, cur, first, off, style) => `<button type="button" class="r7-pkb ${cls}${cur ? ' set' : ''}" ${data} data-v="${cur || 0}" data-first="${esc(first)}"${off ? ' disabled' : ''}${style ? ' style="' + style + '"' : ''}><span>${esc(cur ? campName(cur) : first)}</span><i>▾</i></button>`;
  function closePick() { if (!pk) return; pk.el.remove(); document.removeEventListener('mousedown', pk.out, true); document.removeEventListener('keydown', pk.key, true); pk = null; }
  function openPick(btn, onPick) {
    const again = pk && pk.btn === btn; closePick(); if (again) return;
    const cur = parseInt(btn.dataset.v, 10) || 0, T = D.tpls || [], C = D.camps || [], ss = btn.classList.contains('r7-ssel') || btn.classList.contains('r7-osel'), ln = ss || btn.classList.contains('r7-lsel');   // 🪜 a step of the ladder: a 2-fill-in message only with the automatic price   // a Lineup picker has the {{2}} box beside it: messages with 2 fill-ins can be chosen there
    const can = (t) => t.ok || (ln && !!t.p2 && (!ss || !!t.px));
    const lpOf = (t) => (!ln ? '' : ss ? (t.p2 && !t.ok && t.px ? '@price' : '') : (((cellOf(btn.dataset.t) || {}).c === -t.id && (cellOf(btn.dataset.t) || {}).p) || (t.p2 && !t.ok && t.px ? '@price' : '')));   // the {{2}} of a Lineup message: the row's line, else the automatic price for a price line (as choosing it sets)
    let pv = 0;   // 👁 the message shown in the picker
    let cat = cur < 0 ? ((T.find((t) => -t.id === cur) || {}).cat || pkCat) : (cur > 0 ? 'CAMP' : pkCat), qs = '';
    const cnt = (c) => T.filter((t) => t.cat === c && can(t)).length;
    const list = () => {
      if (!cat) return '<div class="r7-pop-hint">Click <b>📢 Marketing</b> or <b>🔧 Utility</b> to see the templates.</div>';
      const w = qs.trim().toLowerCase();
      let L = cat === 'CAMP' ? C.map((c) => ({ v: c.id, name: '#' + c.id + ' ' + c.name, sub: (c.tpl ? c.tpl + ' · ' : '') + c.status, media: c.media, ok: true }))
        : T.filter((t) => t.cat === cat).map((t) => ({ v: -t.id, name: t.name, sub: t.ok ? '' : (ln && t.p2 ? '✎ 2 fill-ins: you type the line for {{2}} beside it' : t.why), media: t.media, ok: can(t) }));
      if (w) L = L.filter((x) => (x.name + ' ' + x.sub).toLowerCase().indexOf(w) >= 0);
      L.sort((x, y) => (y.ok ? 1 : 0) - (x.ok ? 1 : 0));
      if (!L.length) return '<div class="r7-pop-hint">Nothing found.</div>';
      return L.map((x) => `<div class="r7-pop-row${pv === x.v ? ' on' : ''}"><button type="button" class="r7-pop-it${x.v === cur ? ' sel' : ''}" data-v="${x.v}"${x.ok ? '' : ' disabled'}>${mIcon(x.media)}${esc(x.name)}${x.sub ? '<small>' + esc(x.sub) + '</small>' : ''}</button><button type="button" class="r7-pop-eye" data-e="${x.v}" title="See the message">👁</button></div>`).join('');
    };
    const el = document.createElement('div'); el.className = 'r7-pop';
    const paint = () => {
      el.innerHTML = `<button type="button" class="r7-pop-it none${cur ? '' : ' sel'}" data-v="0">${esc(btn.dataset.first)}</button>
        <div class="r7-pop-tabs"><button type="button" data-c="MARKETING"${cat === 'MARKETING' ? ' class="on"' : ''}>📢 Marketing <b>${fmt(cnt('MARKETING'))}</b></button><button type="button" data-c="UTILITY"${cat === 'UTILITY' ? ' class="on"' : ''}>🔧 Utility <b>${fmt(cnt('UTILITY'))}</b></button>${C.length ? `<button type="button" data-c="CAMP" class="sm${cat === 'CAMP' ? ' on' : ''}" title="A copy of one of your campaigns">📋 Campaigns</button>` : ''}</div>
        ${cat ? `<input type="search" class="r7-pop-q" placeholder="Search ${cat === 'CAMP' ? 'your campaigns' : cat === 'UTILITY' ? 'utility templates' : 'marketing templates'}…" value="${esc(qs)}">` : ''}${view()}<div class="r7-pop-list">${list()}</div>`;
      libImgs(el);
    };
    const view = () => { if (!pv) return ''; const t = pv < 0 ? T.find((x) => -x.id === pv) : null, ok = pv > 0 || (t && can(t));
      return `<div class="r7-pop-view">${msgHtml(pv, pv < 0 && t && t.nvars >= 2 ? lpOf(t) : '', ln ? btn.dataset.t : '')}<div class="r7-pop-vb">${ok ? `<button type="button" class="wp-btn p" data-pick="${pv}">✓ Choose this</button>` : '<span class="r7-n">Cannot be chosen here.</span>'}<button type="button" class="wp-btn" data-close="1">✕ Close</button></div></div>`; };
    el.onclick = (e) => {
      const ey = e.target.closest('.r7-pop-eye'); if (ey) { const v = parseInt(ey.dataset.e, 10) || 0; pv = pv === v ? 0 : v; const sc = el.querySelector('.r7-pop-list').scrollTop; paint(); el.querySelector('.r7-pop-list').scrollTop = sc; const vw = el.querySelector('.r7-pop-view'); if (vw) vw.scrollIntoView({ block: 'nearest' }); return; }
      const ch = e.target.closest('[data-pick]'); if (ch) { const v = parseInt(ch.dataset.pick, 10) || 0; closePick(); onPick(v); return; }
      if (e.target.closest('[data-close]')) { pv = 0; paint(); return; }
      const tb = e.target.closest('[data-c]'); if (tb) { cat = tb.dataset.c; if (cat !== 'CAMP') pkCat = cat; qs = ''; pv = 0; paint(); const i = el.querySelector('.r7-pop-q'); if (i && window.matchMedia && matchMedia('(pointer: fine)').matches) i.focus(); return; }
      const it = e.target.closest('.r7-pop-it'); if (it && !it.disabled) { const v = parseInt(it.dataset.v, 10) || 0; closePick(); onPick(v); }
    };
    el.oninput = (e) => { if (e.target.classList.contains('r7-pop-q')) { qs = e.target.value; el.querySelector('.r7-pop-list').innerHTML = list(); } };
    paint(); document.body.appendChild(el);
    const r = btn.getBoundingClientRect(), vw = document.documentElement.clientWidth, wd = Math.min(Math.max(r.width, 400), vw - 16);
    let left = r.left + window.scrollX; if (left + wd > window.scrollX + vw - 8) left = window.scrollX + vw - 8 - wd; left = Math.max(window.scrollX + 8, left);
    el.style.width = wd + 'px'; el.style.left = left + 'px'; el.style.top = (r.bottom + window.scrollY + 4) + 'px';
    pk = { el, btn, repaint: () => { const L0 = el.querySelector('.r7-pop-list'), sc = L0 ? L0.scrollTop : 0; paint(); const L1 = el.querySelector('.r7-pop-list'); if (L1) L1.scrollTop = sc; }, out: (e) => { if (!el.contains(e.target) && !btn.contains(e.target)) closePick(); }, key: (e) => { if (e.key === 'Escape') closePick(); } };
    document.addEventListener('mousedown', pk.out, true); document.addEventListener('keydown', pk.key, true);
  }
  function setPick(b, v) {
    if (b.classList.contains('r7-lsel')) {
      const t = b.dataset.t;
      const old = cellOf(t), nt = tplOf(v), np = old && old.p && nt && nt.nvars >= 2 ? old.p : (nt && nt.p2 && !nt.ok && nt.px ? '@price' : '');   // a message whose {{2}} is a price line starts with 🤖 his next price
      if (lnDay >= 0) { savePlan({ day: lnDay, type: t, camp: v, p: np }); return; }   // a day of the plan: saved at once
      if (v) lnCamp[t] = v; else delete lnCamp[t]; if (np) lnP[t] = np; else delete lnP[t];
    }
    else if (b.classList.contains('r7-sel')) { if (v) campOf[b.dataset.k] = v; else delete campOf[b.dataset.k]; }
    else if (b.classList.contains('r7-ssel')) { const k = b.dataset.t + '~' + b.dataset.s; if (v) stCamp[k] = v; else delete stCamp[k]; }
    else if (b.classList.contains('r7-gsel')) (D.segs || []).filter((x) => x.group === b.dataset.g && nOf(x) > 0).forEach((x) => { if (v) campOf[x.key] = v; else delete campOf[x.key]; });
    else if (b.id === 'r7NewCamp') newCamp = v;
    else if (b.classList.contains('r7-osel')) { if (v) offOf[b.dataset.o] = v; else delete offOf[b.dataset.o]; }
    draw();
  }
  const chosen = () => (D.segs || []).filter((s) => campOf[s.key] && nOf(s) > 0);
  const sentOf = (s) => (s.sent && s.sent[day]) ? s.sent[day] : [];
  // 📊 owner 4 Dec 2026: "under every campaign write how many were sent, how many failed, and how many of the failed the rescue (utility) reached" - from the report's numbers of that campaign
  const rs = (v) => '₹' + Math.round(+v || 0).toLocaleString('en-IN');
  // one bar: green = marketing delivered · blue = utility delivered · yellow = sent, not confirmed yet · orange = failed but the utility rescue went · red = failed, no rescue · grey = still waiting to go
  const barHtml = (n) => { const tot = (n.sent || 0) + (n.failed || 0) + (n.queued || 0); if (!tot) return ''; const rsc = Math.min(n.rescued || 0, n.failed || 0), w = (v) => (v > 0 ? Math.max(0.6, v * 100 / tot) : 0).toFixed(2) + '%';
    const seg = (v, c, t) => (v > 0 ? `<i style="width:${w(v)};background:${c}" title="${t}: ${fmt(v)}"></i>` : '');
    return `<div class="r7-bar">${seg(n.md, '#16a34a', 'marketing delivered')}${seg(n.ud, '#2563eb', 'utility delivered')}${seg((n.mw || 0) + (n.uw || 0), '#f5c542', 'sent, not confirmed yet')}${seg(rsc, '#f97316', 'failed, utility rescue went')}${seg((n.failed || 0) - rsc, '#dc2626', 'failed, no rescue')}${seg(n.queued, '#cbd5e1', 'waiting to go')}</div>`; };
  const numsText = (n) => { const f = n.failed || 0, r = n.rescued || 0;
    return `<span class="r7-ng">✅ ${fmt(n.md)} 📢</span> + <span class="r7-nb">${fmt(n.ud)} 🔧</span> delivered · <span class="r7-ny">${fmt((n.mw || 0) + (n.uw || 0))} on the way</span> · <span class="r7-nf">❌ ${fmt(f)} failed</span> · <span class="r7-no">🛟 ${fmt(r)} rescued${f ? ' (' + Math.round(r * 100 / f) + '%)' : ''}</span>${n.queued ? ' · ⏳ ' + fmt(n.queued) + ' to go' : ''}`; };
  const moneyText = (n) => (n && n.rs != null ? `<b class="r7-rs">💸 ${rs(n.rs)}</b> <span class="r7-n">= 📢 ${rs(n.rs_m)} + 🔧 ${rs(n.rs_u)} · with GST ${rs(n.rs * 1.18)}</span>` : '') + (n && (n.last || n.last_r) ? ` <span class="r7-n" title="when the last message of this campaign went (latest marketing message · latest utility re-send)">· 🕒 last ${n.last ? 'msg <b>' + String(n.last).slice(11, 16) + '</b>' : ''}${n.last && n.last_r ? ' · ' : ''}${n.last_r ? 'rescue <b>' + String(n.last_r).slice(11, 16) + '</b>' : ''}</span>` : '');
  const numLine = (cid) => { const r = (D.report || []).find((x) => x.cid === cid && x.nums); if (!r) return ''; const n = r.nums;
    return `<div class="r7-full">${barHtml(n)}<div class="r7-fl">#${cid} · 📤 <b>${fmt((n.sent || 0) + (n.failed || 0))}</b> sent · ${numsText(n)} · ${moneyText(n)}</div></div>`; };
  let seenCid = {};
  const numOnce = (cid) => { if (!cid) return ''; if (seenCid[cid]) return `<div class="r7-full r7-fl">↑ the same campaign #${cid} as above — one campaign for these parts together, its numbers are shown once</div>`; seenCid[cid] = 1; return numLine(cid); };
  // 💸 the box on top: what the 7-Day campaigns cost in this sales day (the Live page's own number) + sent / delivered / failed / rescued / still to go
  function spendTop() {
    const H = D.hours || [], T = H.reduce((a, x) => { ['sent', 'md', 'ud', 'f', 'rs', 'rd', 'rs_m', 'rs_u', 'rs_t'].forEach((k) => { a[k] = (a[k] || 0) + (+x[k] || 0); }); return a; }, {}), Y = D.today || {}, L = Y.live && +Y.live.rs > 0 ? Y.live : null, rt = D.rates || {};   // the Live page's number only when it has one; else counted here
    const tot = L ? L.rs : (T.rs_t || 0), m = L ? L.m * (+rt.m || 0) : (T.rs_m || 0), u = L ? L.u * (+rt.u || 0) : (T.rs_u || 0), del = (T.md || 0) + (T.ud || 0), sent = T.sent || 0, f = T.f || 0;
    return `<div class="r7-sp"><div class="r7-sp1"><small>💸 Spent today · 7-Day (${esc(D.day || '')})</small><b>${rs(tot)}</b><span>with 18% GST <b>${rs(tot * 1.18)}</b></span></div>
      <div class="r7-sp2"><div><small>📢 Marketing</small><b>${rs(m)}</b><span>${fmt(L ? L.m : T.md)} delivered × ₹${(+rt.m || 0).toFixed(2)}</span></div><div><small>🔧 Utility + rescue</small><b>${rs(u)}</b><span>${fmt(L ? L.u : (T.ud || 0) + (T.rd || 0))} delivered × ₹${(+rt.u || 0).toFixed(2)}</span></div>
      <div><small>📤 Sent today</small><b>${fmt(sent)}</b><span>✅ ${fmt(del)} delivered${sent ? ' · ' + Math.round(del * 100 / sent) + '%' : ''}</span></div>
      <div><small>❌ Failed → 🛟 utility</small><b class="r7-nf">${fmt(Y.ff != null ? Y.ff : f)}</b><span>${Y.ff != null ? `🛟 ${fmt(Y.fr)} got the utility (${Y.ff ? Math.round(Y.fr * 100 / Y.ff) : 0}%) · ⏳ ${fmt(Y.fw)} waiting · ✋ ${fmt(Y.fx)} cannot (number)` : '🛟 ' + fmt(T.rs || 0) + ' rescued (utility)'}</span></div>
      <div><small>⏳ Still to send</small><b>${fmt((Y.togo || 0) + (Y.hw || 0) + (Y.fw || 0))}</b><span>📢 marketing ${fmt(Y.togo || 0)} · 🔧 utility ${fmt((Y.hw || 0) + (Y.fw || 0))}${Y.hw != null ? ` (Meta-held ${fmt(Y.hw)} · failed ${fmt(Y.fw)})` : ''}</span></div>
      <div><small>🔧 Meta-held → utility</small><b>${fmt((Y.ho || 0) + (Y.hw || 0))}</b><span>🛟 ${fmt(Y.ho || 0)} got it · ⏳ ${fmt(Y.hw || 0)} waiting (8,000 an hour, day and night)</span></div></div>
      ${Y.ch ? `<div class="r7-ch">🛟 <b>Utility today → answer → message</b>: 📤 <b>${fmt(Y.ch.us)}</b> utility sent · ✅ ${fmt(Y.ch.ud)} delivered · 💬 <b>${fmt(Y.ch.ua)}</b> answered${Y.ch.ud ? ' (' + (Y.ch.ua * 100 / Y.ch.ud).toFixed(1) + '%)' : ''} → 🎯 <b>${fmt(Y.ch.ur)}</b> got your campaign message / chosen offer · 🤖 ${fmt(Y.ch.uo)} got the price offer · ⏳ ${fmt(Y.ch.uw)} not answered yet by us · ✋ ${fmt(Y.ch.un)} no message (thanks / complaint / a salesperson has him) · 🛒 <b>${fmt(Y.ch.ord)}</b> ordered</div>` : ''}
      <div class="r7-n">${L ? 'Same number as the Live page (💸 box, row 🔄 7-Day Lineup) · counted ' + esc(L.at) : 'Counted from the delivered messages'} · ${rt.meta ? "Meta's own price of today" : 'HRMS price'} · Meta charges only delivered messages.</div></div>`;
  }
  // ⏰ a timed start that waits shows ON its part row (and the ones of other days in a box below), with ▶ Start now / 🕒 Change time / ✕ Take back
  const waitPlans = () => (D.plan || []).filter((x) => x.kind === 'round' && (x.st === 'wait' || x.st === 'making'));
  const planOf = (s) => waitPlans().find((x) => x.part === day && (x.keys || []).indexOf(s.key) >= 0);
  const whenText = (at) => { const d = String(at).slice(0, 10), dd = dnum(d) - dnum(String(D.now || D.bizdate).slice(0, 10)); return (dd === 0 ? 'today' : dd === 1 ? 'tomorrow' : dshow(d)) + ' ' + String(at).slice(11, 16); };
  // 🧵 the same for the 7-Day Lineup: a plan of one type (key ln:<type>:<days>) shows on its type row; ladder-step plans and other days are listed in a box
  const lnPlans = () => (D.plan || []).filter((x) => x.kind === 'ln' && (x.st === 'wait' || x.st === 'making'));
  const lnScope = () => (lnDay < 0 ? 'all' : String(lnDay));
  const lnPlanOf = (t) => lnPlans().find((x) => (x.keys || []).indexOf('ln:' + t + ':' + lnScope()) >= 0);
  const lnPlanTab = (k) => lnPlans().filter((x) => (x.keys || []).some((key) => { const sc = key.split(':')[2] || ''; return k < 0 ? sc === 'all' : sc !== 'all' && sc.split('.').indexOf(String(k)) >= 0; })).length;
  const planBtns = (x, now) => x.st === 'wait' ? `${now ? `<button type="button" class="wp-btn p r7-pnow" data-id="${esc(x.id)}">▶ Start now</button>` : ''}<select class="r7-pat" data-id="${esc(x.id)}" title="Change the start time">${timeOpts('', '🕒 Change time')}</select><button type="button" class="wp-btn r7-pdel" data-id="${esc(x.id)}">✕ Take back</button>` : '';
  const planBlock = (x) => `<div class="r7-tp"><b>⏰ Will start ${esc(whenText(x.at))}</b> · ${x.camp > 0 ? '#' + x.camp + ' ' : ''}${esc(x.cname)}${x.st === 'making' ? ' · <i>starting now…</i>' : ''}<span class="r7-pb">${planBtns(x, true)}</span></div>`;
  const sentCid = (s) => { const l = sentOf(s); if (!l.length) return 0; const t = l.filter((x) => x.d === D.bizdate); return (t.length ? t : l)[0].cid; };
  // 🎁 owner 4 Dec 2026: "when I choose a UTILITY message, give me an offer message beside it: whoever answers the utility gets that offer on the spot" (a 1-point-down price message too: 🤖 his next price)
  const isUtil = (v) => (v < 0 ? ((tplOf(v) || {}).cat === 'UTILITY') : v > 0 ? (((D.camps || []).find((c) => c.id === v) || {}).cat === 'UTILITY') : false);
  const offPick = (key, v) => (isUtil(v) ? `<div class="r7-op">🎁 ${pickBtn('r7-osel', `data-o="${esc(key)}"`, offOf[key] || 0, 'Offer when he replies: choose… (else the usual price offer)', false)}</div>` : '');
  const sentText = (s) => { const l = sentOf(s); if (!l.length) return '<span style="color:#94a3b8">not sent this week</span>'; const t = l.filter((x) => x.d === D.bizdate); const x = (t.length ? t : l)[0]; return `<span class="wp-pill ${t.length ? 'ok' : ''}">${t.length ? 'sent today' : 'sent ' + esc(x.d.slice(5))} · ${fmt(x.n)} · #${x.cid}</span>`; };

  // a link to another WhatsApp screen: inside WhatsApp (this page sits in its frame) it switches the screen there, on its own it opens that page
  const waLinks = (el) => { el.querySelectorAll('a[data-wa]').forEach((a) => { a.onclick = (e) => { try { if (window.parent && window.parent !== window && window.parent.location.pathname.indexOf('whatsapp') >= 0) { e.preventDefault(); window.parent.location.hash = '#' + a.dataset.wa; } } catch (er) { /* another origin: the plain link works */ } }; }); };
  // 🧵 the lineup beside the Round (owner 3 Dec 2026): who is in it, on which day, what went this sales day
  function lineBox() {
    const sh = D.short || {}, L = D.line || {}, dd = L.days || {}, st = L.sent || {}, inL = (sh.active || 0) + (sh.replied || 0), short = !!sh.days, tot = (st.free || 0) + (st.utility || 0) + (st.marketing || 0), T = sh.tot || {};
    const keep = sh.keep === null || sh.keep === undefined ? null : Math.min(inL, sh.keep), leave = keep === null ? null : Math.max(0, inL - keep);
    const cell = (d) => `<div class="r7-ld${d === 6 ? ' late' : ''}"><small>${d === 6 ? 'Day 6+' : 'Day ' + d}</small><b>${fmt(dd[d] || 0)}</b></div>`;
    let h = `<div class="r7-line"><div style="font-size:17px;font-weight:800;color:#5b21b6">🧵 Lineup <span style="font-weight:600;font-size:13px;color:#6b7280">people who replied · runs by itself</span></div>`;
    h += `<div class="r7-lmode${short ? ' on' : ''}">${short ? `Now: <b>${sh.days} days · utility messages only</b> (the offer goes free when he answers)${sh.since ? ' · since ' + esc(String(sh.since).replace(/ on$/, '')) : ''}` : 'Now: <b>the long lineup (60 days)</b> — paid price messages go too.'}${L.mode && L.mode !== 'auto' ? ' · <b style="color:#b42318">sending mode: ' + esc(L.mode) + '</b>' : ''}</div>`;
    h += `<div class="r7-lbig"><b>${fmt(inL)}</b> people in it</div><div class="r7-n">${fmt(sh.active || 0)} getting messages · ${fmt(sh.replied || 0)} answered (their turn comes after a quiet day)${L.entered === null || L.entered === undefined ? '' : ' · came in this sales day: <b>' + fmt(L.entered) + '</b>'}</div>`;
    // the 5-day split: who stays here and who is the Round's
    if (short) h += `<div class="r7-split"><div class="r7-ld keep"><small>In the 5-day lineup now</small><b>${fmt(inL)}</b></div><div class="r7-ld late"><small>Went to the 7-Day Round so far</small><b>${fmt((T.left || 0) + (T.left_replied || 0))}</b></div></div><div class="r7-n">Wrote to us in the last ${sh.days} days: ${keep === null ? '—' : fmt(sh.keep)} people — they are not in the Round's campaigns.</div>`;
    else if (keep !== null) h += `<div class="r7-split"><div class="r7-ld keep"><small>Stay in the lineup (wrote in the last 5 days)</small><b>${fmt(keep)}</b></div><div class="r7-ld late"><small>Go to the 7-Day Round</small><b>${fmt(leave)}</b></div></div>`;
    h += `<div class="r7-lh">On which day they are</div><div class="r7-lds">${[1, 2, 3, 4, 5, 6].map(cell).join('')}</div>${short ? '<div class="r7-n">Day 6+ = their 5 days are over; they leave the lineup after their last message.</div>' : ''}`;
    h += `<div class="r7-lh">Sent this sales day: ${fmt(tot)}</div><div class="r7-lds"><div class="r7-ld"><small>Free offer text</small><b>${fmt(st.free || 0)}</b></div><div class="r7-ld"><small>Utility</small><b>${fmt(st.utility || 0)}</b></div><div class="r7-ld${st.marketing ? ' late' : ''}"><small>Marketing (paid)</small><b>${fmt(st.marketing || 0)}</b></div></div>`;
    h += `<div class="r7-n" style="margin-top:8px">${D.skip_lineup ? 'The people in the lineup are left out of the campaigns you start from the Round.' : '<b style="color:#b42318">The tick "Leave out people who are in the lineup" is off: they can get your Round campaign too.</b>'}</div>`;
    h += short
      ? `<div class="r7-n" style="margin-top:8px">Whoever answers us comes in here by himself and stays ${sh.days} days.${T.cancelled ? ' Later steps cancelled: ' + fmt(T.cancelled) + '.' : ''} <a href="#" id="r7Mode" style="color:#6b7280">switch back to the long lineup</a></div>`
      : `<div class="r7-go5"><b>Make it the 5-day lineup</b><div class="r7-n">Only the ${keep === null ? '' : fmt(keep) + ' '}people who wrote in the last 5 days stay, and they get utility messages only. The other ${leave === null ? '' : fmt(leave) + ' '}come into the Round. The later steps are cancelled and do not come back.</div><button type="button" class="wp-btn p" id="r7Mode" style="margin-top:8px">Make it 5 days now</button></div>`;
    h += `<a href="lineup.html" data-wa="lineup" class="r7-more">all details of the lineup ›</a></div>`;
    return h;
  }
  // dates of the lists ('Y-m-d'): how many days before the sales day, and a short name
  const dnum = (d) => Math.round(Date.parse(d + 'T00:00:00Z') / 86400000), ago = (d) => dnum(D.bizdate) - dnum(d);
  const dshow = (d) => { const t = new Date(d + 'T00:00:00Z'); return ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'][t.getUTCDay()] + ' ' + t.getUTCDate() + ' ' + ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][t.getUTCMonth()]; };
  const agoText = (d) => { const a = ago(d); return a <= 0 ? 'today' : a === 1 ? 'yesterday' : a + ' days ago'; };
  const dplus = (d, n) => new Date(Date.parse(d + 'T00:00:00Z') + n * 86400000).toISOString().slice(0, 10);

  // ⏰ start times: "now" or a half hour of today / the next two days (08:00-22:30), in the server's clock (D.now)
  const pad2 = (n) => (n < 10 ? '0' : '') + n;
  function slots() {
    const base = Date.parse(String(D.now || '').replace(' ', 'T') + ':00Z'); if (!base) return []; const out = [], today = String(D.now).slice(0, 10);
    for (let t = Math.ceil((base + 5 * 60000) / 1800000) * 1800000, i = 0; i < 150; i++, t += 1800000) { const d = new Date(t), hr = d.getUTCHours(); if (hr < 8 || hr >= 23) continue; const dy = d.toISOString().slice(0, 10), dd = dnum(dy) - dnum(today); if (dd > 2) break; out.push([dy + ' ' + pad2(hr) + ':' + pad2(d.getUTCMinutes()), (dd === 0 ? 'today' : dd === 1 ? 'tomorrow' : dshow(dy)) + ' ' + pad2(hr) + ':' + pad2(d.getUTCMinutes())]); }
    return out;
  }
  const okAt = (v) => (v && slots().some((x) => x[0] === v) ? v : '');
  const atText = (v) => { const x = slots().find((y) => y[0] === v); return x ? '⏰ ' + x[1] : '▶ now'; };
  const timeOpts = (cur, first) => `<option value="">${first || '▶ start now'}</option>` + slots().map((x) => `<option value="${x[0]}"${cur === x[0] ? ' selected' : ''}>⏰ ${x[1]}</option>`).join('');

  function draw() {
    closePick();
    const S = D.sum, nw = D.imp || []; let newFree = 0; nw.forEach((x) => { newFree += x.free || 0; });
    let h = `<div class="r7-top"><div style="flex:1;min-width:240px"><div style="font-size:17px;font-weight:800">🔄 7-Day Round + 🧵 Lineup</div>
      <div class="r7-sub">Sales day <b>${esc(D.day)} ${esc(D.bizdate)}</b> (10 AM to 10 AM) = day <b>${D.part}</b> of 7. ${D.total === null ? 'Customers are not counted yet (the count runs by itself in a minute or two).' : `Counted ${esc(D.counted_at || '')} · the count runs every night at 3 and when you press Count again.`}</div></div>
      <div><button type="button" class="wp-btn" id="r7Count"${D.count_wait ? ' disabled' : ''}>${D.count_wait ? 'Counting…' : 'Count again'}</button></div></div>`;
    // 📊 every customer is in ONE box; the boxes add up to everybody
    const T = [['round', '🔄 7-Day Round', S ? S.round : D.can, 'everybody else · you start the campaigns'], ['ln', '🧵 7-Day Lineup', S ? S.ln : null, `wrote to us in the last ${(D.ln || {}).days || 7} days`], ['new', '🆕 New customers', S && D.imp ? newFree : null, 'numbers you inserted in the last 7 days'], ['rest', '🛍 Ordered · rest', S ? S.rest : null, `ordered in the last ${(D.rest || {}).days || 15} days · no campaign`], ['off', '⚡ Offers today', D.offers && D.offers.inst ? D.offers.inst[3] : null, 'offers after a reply · within 5 / 10 min · 24 hours']];
    h += '<div class="r7-tiles">' + T.map((t) => `<button type="button" class="r7-tile${tab === t[0] ? ' sel' : ''} t-${t[0]}" data-tab="${t[0]}"><span>${t[1]}</span><b>${t[2] === null || t[2] === undefined ? '…' : fmt(t[2])}</b><small>${esc(t[3])}</small></button>`).join('') + '</div>';
    h += S ? `<div class="r7-sum"><b>${fmt(S.total)}</b> customers in all = 🔄 Round <b>${fmt(S.round)}</b> + 🧵 Lineup <b>${fmt(S.ln)}</b> + 🛍 ordered (rest) <b>${fmt(S.rest)}</b>${S.old ? ' + in the automatic follow-up from before <b>' + fmt(S.old) + '</b>' : ''} + cannot be messaged <b>${fmt(S.cant)}</b>. <span class="r7-n">Everybody is in one box only. 🆕 New customers (${fmt(newFree)}, the files you inserted) are part of the Round's number.</span></div>` : `<div class="r7-sum">${D.count_wait ? 'The boxes are being counted now — a minute or two.' : 'The boxes are not counted yet.'}</div>`;
    if (D.held) h += `<div class="r7-warn">⏸ ${esc(D.held)} A campaign you start here is still made — you are asked once more before it starts.</div>`;
    const off = (D.rescue || []).filter((x) => !x.on).map((x) => x.name), onR = (D.rescue || []).filter((x) => x.on).map((x) => x.name);
    if (off.length) h += `<div class="r7-warn amber">⚠ Switched OFF right now: <b>${esc(off.join(' · '))}</b>. What is off does not send failed messages again until it is put back.${onR.length ? ' Working now: <b>' + esc(onR.join(' · ')) + '</b>.' : ''}</div>`;
    if (D.err) h += `<div class="r7-warn">⚠ ${esc(D.err)}</div>`;
    h += tab === 'ln' ? lnHtml() : tab === 'new' ? newHtml() : tab === 'rest' ? restHtml() : tab === 'off' ? offHtml() : roundHtml();
    h += planHtml();
    h += hoursHtml() + report();
    host.innerHTML = h; waLinks(host); bind();
  }

  // 🧵 7-Day Lineup: who wrote to us, cut into TYPES (the night's sorting) x the day of his last message; a campaign beside every type; under it the automatic follow-up as it runs now
  const lnMatrix = () => { const M = {}, days = {}; (((D.lnt || {}).m) || []).forEach((x) => { const k = Math.max(0, ago(x[1])); (M[x[0]] = M[x[0]] || {})[k] = ((M[x[0]] || {})[k] || 0) + x[2]; days[k] = (days[k] || 0) + x[2]; }); return { M, days }; };
  const lnN = (M, t) => { const r = M[t] || {}; if (lnDay >= 0) return r[lnDay] || 0; let n = 0; Object.keys(r).forEach((k) => { n += r[k]; }); return n; };
  // 🗓 THE PLAN (owner, 3 Dec 2026: "fill in every type x day by itself; I look, change what I want, and start it"): on a day (Today … 6 days ago) the pickers ARE the plan,
  //    kept on the server (wa.r7_ln_plan, first filled from the suggestion of wr7_ln_plan_def) - a change is saved at once and holds for the next days too (every day the people
  //    move one day on, so the same plan fits every day). On "All 7 days" the pickers are a one-time choice, as before. p = the line for {{2}} of a message with 2 fill-ins.
  const LP = () => D.lnplan || { d: {}, def: {} };
  const cellOf = (t, k) => { if (k === undefined) k = lnDay; if (k < 0) return lnCamp[t] ? { c: lnCamp[t], p: lnP[t] || '' } : null; const x = (LP().d[k] || {})[t]; return x && x.c ? x : null; };
  const defOf = (t, k) => ((LP().def || {})[k] || {})[t] || null;
  const tplOf = (c) => (c < 0 ? (D.tpls || []).find((x) => -x.id === c) || null : null);
  const cellBad = (x) => { if (!x) return ''; const t = tplOf(x.c); if (x.c < 0 && !t) return 'not approved on a sales number now - choose another'; if (!t || t.ok) return ''; return t.p2 ? (x.p ? '' : 'type the line for {{2}} first') : t.why; };
  const needLine = (x) => { const t = x ? tplOf(x.c) : null; return !!(t && t.nvars >= 2 && (t.p2 || t.ok)); };
  // 🤖 p '@price' = HIS NEXT PRICE in {{2}}: worked out for every customer from his own chat when it is sent (server wa_nprice.php) - Rs <step> below the lowest price he was told
  const AUTO = '@price', setLine = (t, v) => { if (lnDay >= 0) { const x = cellOf(t); if (x) savePlan({ day: lnDay, type: t, camp: x.c, p: v }); } else { if (v) lnP[t] = v; else delete lnP[t]; draw(); } };
  function lineHtml(t, x) {
    if (x.p !== AUTO) return `<div class="r7-np"><input type="text" class="r7-lp" data-t="${t}" maxlength="300" value="${esc(x.p || '')}" placeholder="{{2}} line, e.g. 4 x 50 ml (200 ml) combo sirf Rs 2,200" title="The text for {{2}} - {{1}} is his first name"><button type="button" class="r7-npb" data-t="${t}" title="Every customer gets his own price from his chat">🤖 Auto price</button></div>`;
    const P = npPrev[t + '|' + lnDay];
    let h = `<div class="r7-np on"><span class="r7-npc">🤖 <b>His next price</b> · every customer gets his own, from his chat</span><a href="#" class="r7-npv" data-t="${t}">👀 ${P ? 'hide' : 'see who gets what'}</a><a href="#" class="r7-npo" data-t="${t}">✎ type one line for all</a></div>`;
    if (P) h += P.load ? '<div class="r7-npp r7-n">Working out…</div>' : P.err ? `<div class="r7-npp r7-lw bad">⚠ ${esc(P.err)}</div>` : !P.rows.length ? '<div class="r7-npp r7-n">Nobody of this type on this day.</div>'
      : '<div class="r7-npp"><table class="r7-npt">' + P.rows.map((r) => `<tr><td><b>${esc(r[0])}</b> <span class="r7-n">${esc(r[1])}</span></td><td><b>${esc(r[2])}</b><div class="r7-n">${esc(r[4])}</div></td></tr>`).join('') + `</table><div class="r7-n">The ${P.rows.length} newest of this type${lnDay >= 0 ? '' : ' (all days)'} · worked out again at the moment it is sent, so it is always the newest.</div></div>`;
    return h;
  }
  function npLoad(t) {
    const k = t + '|' + lnDay; if (npPrev[k]) { delete npPrev[k]; draw(); return; }
    npPrev[k] = { load: 1 }; draw();
    api.post('wa.r7_np_preview', { type: t, day: lnDay }).then((r) => { npPrev[k] = { rows: (r && r.rows) || [], err: (r && r.err) || '' }; draw(); }).catch((e) => { npPrev[k] = { rows: [], err: e.message }; draw(); });
  }
  const lnSentOf = (t, k) => { const S = D.lnsent || {}; return S['ln:' + t + ':' + k] || S['ln:' + t + ':all'] || 0; };
  const lnChosen = (M) => Object.keys((D.lnt || {}).types || {}).filter((t) => { const x = cellOf(t); return x && lnN(M, t) > 0 && !cellBad(x) && !(lnDay >= 0 && lnSentOf(t, lnDay)); });
  // ▶ every day of the plan at once: one campaign per day x message (x line x start time), only types with people on that day, not sent yet in this sales day
  function lnEvery(M) {
    const TY = (D.lnt || {}).types || {}, N = (D.ln || {}).days || 7, by = {}, days = {}; let n = 0;
    for (let k = 0; k < N; k++) Object.keys(TY).forEach((t) => { const x = cellOf(t, k), m = (M[t] || {})[k] || 0; if (!x || !m || cellBad(x) || lnSentOf(t, k)) return; const at = okAt(lnAt[t]), id = k + '|' + x.c + '|' + (x.p || '') + '|' + at; (by[id] = by[id] || { day: k, camp: x.c, p: x.p || '', at, keys: [], n: 0 }).keys.push(t); by[id].n += m; n += m; days[k] = (days[k] || 0) + m; });
    return { jobs: Object.values(by).sort((a, b) => a.day - b.day), n, days };
  }
  function savePlan(body) {
    if (!body.reset) { const P = LP(), d = Object.assign({}, P.d[body.day] || {}); if (body.camp) d[body.type] = { c: body.camp, p: body.p || '' }; else delete d[body.type]; P.d[body.day] = d; P.own = true; D.lnplan = P; }
    draw();
    api.post('wa.r7_ln_plan', body).then((r) => { if (r && r.lnplan) D.lnplan = r.lnplan; if (body.reset) toast('Back to the suggestion.'); if (!pk) draw(); }).catch((e) => { toast(e.message, true); load(); });
  }
  // 🪜 THE LADDER (owner, 3 Dec 2026: "who got the 20 ml offer yesterday must get something else today - excitement - and a heavy offer the day after; show me apart who
  //    already got what, step by step, inside every type"): under a type, one row per step = what this page's Lineup campaigns of that type sent him, in order (server
  //    wr7_lad_info). Each step has its own message, time and ▶ Start; only who is on that step when it is made gets it. Who got a message today moves up tomorrow.
  const ladOf = (t) => (((D.lad || {}).types || {})[t]) || null;
  const ladN = (o) => { if (!o) return 0; if (lnDay >= 0) return (o.d || {})[lnDay] || 0; return o.n || 0; };
  const stName = (st) => (st.k === '0' ? 'nothing from this page yet' : st.names.length + ' got: ' + st.names.join(' → '));
  function ladHtml(t) {
    const L = ladOf(t); if (!L) return '';
    const steps = (L.steps || []).filter((st) => ladN(st) > 0), td = ladN(L.today);
    if (!steps.some((st) => st.k !== '0') && !td) return '';   // nobody of this type got anything from this page yet: the type row above is the first step
    let h = '';
    steps.forEach((st) => {
      const key = t + '~' + st.k, v = stCamp[key] || 0, no = (st.k === '0' ? 0 : st.names.length) + 1;
      h += `<div class="r7-row r7-st${v ? ' on' : ''}"><div class="r7-l">🪜 <b>Step ${no}</b> · ${esc(stName(st))}${st.u && lnDay < 0 ? ' <span class="r7-n">(' + fmt(st.u) + ' of them by the utility rescue)</span>' : ''}</div><div class="r7-a"><b>${fmt(ladN(st))}</b> <span class="r7-n">people</span></div><div class="r7-s r7-n">${st.k === '0' ? 'gets the 1st message' : 'gets message no. ' + no}</div>
        <div class="r7-pick"><div class="r7-pl1">${pickBtn('r7-ssel', `data-t="${t}" data-s="${esc(st.k)}"`, v, 'Choose the message for this step', false)}${v ? `<select class="r7-sat" data-k="${esc(key)}" title="When this step starts">${timeOpts(okAt(stAt[key]))}</select>${offPick('s:' + key, v)}<button type="button" class="wp-btn p r7-sgo" data-t="${t}" data-s="${esc(st.k)}"${busy ? ' disabled' : ''}>▶ Start</button>` : ''}</div></div></div>`;
    });
    if (td) h += `<div class="r7-row r7-st r7-std"><div class="r7-l">✓ Got a message today (or waits for it)</div><div class="r7-a"><b>${fmt(td)}</b> <span class="r7-n">people</span></div><div class="r7-s r7-n">next step tomorrow</div><div></div></div>`;
    return h;
  }
  function startStep(t, sk) {
    const key = t + '~' + sk, v = stCamp[key]; if (!v || busy) return;
    const st = ((ladOf(t) || {}).steps || []).find((x) => x.k === sk), TY = (D.lnt || {}).types || {}, nt = tplOf(v), p = nt && nt.nvars >= 2 && nt.p2 && !nt.ok && nt.px ? '@price' : '', at = okAt(stAt[key]);
    const dn = lnDay < 0 ? 'all days' : lnDay === 0 ? 'today' : lnDay === 1 ? 'yesterday' : lnDay + ' days ago';
    if (!confirm(`Start this step of the ladder?\n\n${TY[t] || t} · last message: ${dn}\n🪜 ${st ? stName(st) : sk}\n${atText(at)} · ${campName(v)}${p ? ' [🤖 his next price]' : ''} → about ${fmt(st ? ladN(st) : 0)} people\n\nOnly who is on this step when it is made gets it (nobody gets two of our campaign messages in one sales day). It costs money like any campaign.`)) return;
    runJobs([{ camp: v }], () => ({ kind: 'ln', types: [t], days: lnDay < 0 ? [] : [lnDay], camp: v, p, at, step: sk, roff: isUtil(v) ? (offOf['s:' + key] || 0) : 0 }), () => { delete stCamp[key]; delete stAt[key]; delete offOf['s:' + key]; });
  }
  function lnHtml() {
    const L = D.ln || {}, N = L.days || 7, TY = (D.lnt || {}).types || {}, mx = lnMatrix(), M = mx.M, so = (D.lnt || {}).sort || null; let tot = 0; Object.keys(mx.days).forEach((k) => { tot += mx.days[k]; });
    const dname = (k) => (k === 0 ? 'Today' : k === 1 ? 'Yesterday' : k + ' days ago');
    let h = `<div class="r7-how">Whoever writes to us is here for ${N} days, counted from his LAST message: when he writes again he starts at "today" again, and after ${N} quiet days he is in the 7-Day Round again. Every night at 3 everybody is sorted again into the types below from what he wrote. Choose a day: <b>its plan is already filled in</b> (a message beside each type) — change what you want, then press <b>▶ Start</b> for that day or <b>▶ Start every day</b>. People who ordered are not here (🛍 rest). <b>🪜 Steps:</b> once a type got a message from here, its people are shown under it by what they already got (step 1, step 2 …) — give every step its own next message and start it with its own ▶ Start; the type's own Start sends to all its steps.${so && so.at ? ' <span class="r7-n">Last sorting: ' + esc(so.at) + ' · ' + fmt(so.n || 0) + ' people' + (so.left ? ' · ' + fmt(so.left) + ' still to sort' : '') + '.</span>' : ''}${so && so.err ? ' <b style="color:#b42318">Sorting error: ' + esc(so.err) + '</b>' : ''}</div>`;
    h += '<div class="r7-days r7-ldays" style="grid-template-columns:repeat(' + (N + 1) + ',1fr)">' + [-1].concat(Array.from({ length: N }, (x, k) => k)).map((k) => `<button type="button" class="r7-day r7-lday${k === lnDay ? ' sel' : ''}" data-k="${k}"><b>${k < 0 ? 'All ' + N + ' days' : dname(k)}</b><span>${fmt(k < 0 ? tot : (mx.days[k] || 0))}</span>${lnPlanTab(k) ? '<em class="r7-pcnt">⏰ ' + lnPlanTab(k) + ' planned</em>' : ''}</button>`).join('') + '</div>' + hourTiles();
    h += `<div class="r7-g"><div class="r7-gh"><div class="r7-gt"><b>🧵 Types — ${lnDay < 0 ? 'all ' + N + ' days' : dname(lnDay).toLowerCase()}</b><span class="r7-n"><b>${fmt(lnDay < 0 ? tot : (mx.days[lnDay] || 0))}</b> people</span></div></div>`;
    if (!tot) h += `<div class="r7-n" style="padding:10px 12px">${D.count_wait ? 'Being counted and sorted now — a minute or two.' : 'Not counted yet. Press Count again.'}</div>`;
    const PL = LP();
    h += lnDay >= 0
      ? `<div class="r7-plan">🗓 <b>Plan for ${esc(dname(lnDay).toLowerCase())}</b>: ${PL.own ? 'your plan' + (PL.at ? ' (last changed ' + esc(PL.at) + ')' : '') : 'filled in by itself from the suggestion (chosen on the results of the last 30 days of campaigns: utility and marketing take turns, the price goes down day by day)'}. Change any picker and it is kept for this day — every day the people move one day on, so the same plan works every day. Nothing starts before you press Start.${lnDay === 0 ? ' <b>Today</b>: their chat is open (24 hours), so nothing is planned here.' : ''}${(PL.miss || []).length ? ' <b>Not approved now, left empty:</b> ' + esc(PL.miss.join(', ')) + '.' : ''}${PL.own ? ' <a href="#" id="r7LnResetAll">put every day back to the suggestion</a>' : ''}<div class="r7-nps">🤖 <b>Auto price</b> (the price days): every customer gets <b>his own</b> price, worked out from his chat when it is sent — nothing told yet → the chart’s 6% price; else <label>Rs <input type="number" id="r7NpStep" min="10" max="1000" step="10" value="${esc(D.np_step || 100)}"></label> less than the lowest price our side already told him (salesman, bot, price offer, an earlier price message), never below the chart’s lowest price. The same variable is in Campaigns → variables → “🤖 His next price”.</div></div>`
      : '<div class="r7-plan">One-time choice for all days together. <b>Choose a day</b> (Yesterday, 2 days ago …) to see and change the plan of that day.</div>';
    Object.keys(TY).forEach((t) => {
      const n = lnN(M, t); let all = 0; Object.keys(M[t] || {}).forEach((k) => { all += M[t][k]; }); if (!all && t === 'fresh') return;
      const week = Array.from({ length: N }, (x, k) => dname(k) + ' ' + fmt((M[t] || {})[k] || 0)).join(' · ');
      const x = cellOf(t), bad = cellBad(x), sent = lnDay >= 0 ? lnSentOf(t, lnDay) : 0, df = lnDay >= 0 ? defOf(t, lnDay) : null, on = !!x && n > 0 && !bad && !sent; let note = '';
      if (sent) note += `<div class="r7-lw ok">✓ sent in this sales day · campaign #${sent}</div>`;
      else if (bad) note += `<div class="r7-lw bad">⚠ ${esc(bad)}</div>`;
      const mo = !!x && !!msgOpen[t + '|' + lnDay];
      if (x) note += `<a href="#" class="r7-eye" data-t="${t}">👁 ${mo ? 'Hide the message' : 'See the message'}</a>` + (mo ? msgHtml(x.c, x.p || '', t) : '');
      if (lnDay >= 0) { if (df && x && df.c === x.c && (df.p || '') === (x.p || '')) note += `<div class="r7-lw">💡 ${esc(df.w || '')}</div>`; else if (df || x) note += `<div class="r7-lw">✎ your change${df ? ' · suggested: ' + esc(campName(df.c)) : ' · nothing was suggested here'}</div>`; }
      h += `<div class="r7-row${on ? ' on' : ''}"><div class="r7-l"><b>${esc(TY[t])}</b></div><div class="r7-a" title="${esc(week)}"><b>${fmt(n)}</b> <span class="r7-n">${lnDay < 0 ? 'people' : dname(lnDay).toLowerCase()}</span></div><div class="r7-s r7-n">all ${N} days ${fmt(all)}</div>
        <div class="r7-pick r7-lpk">${!x && lnPlanOf(t) ? planBlock(lnPlanOf(t)) : ''}<div class="r7-pl1"${!x && lnPlanOf(t) ? ' style="display:none"' : ''}>${pickBtn('r7-lsel', `data-t="${t}"`, x ? x.c : 0, 'No campaign', lnDay < 0 && !(n > 0))}${x && n > 0 && !sent ? `<select class="r7-lat" data-t="${t}" title="When this type starts">${timeOpts(okAt(lnAt[t]))}</select>` : ''}${x && !sent ? offPick('l:' + t, x.c) : ''}</div>${needLine(x) ? lineHtml(t, x) : ''}${note}</div>${sent ? numLine(sent) : ''}</div>`;
      h += ladHtml(t);
    });
    h += '</div>';
    const ch = lnChosen(M), nCamp = new Set(ch.map((t) => { const x = cellOf(t); return x.c + '|' + (x.p || ''); })).size; let chN = 0; ch.forEach((t) => { chN += lnN(M, t); });
    const nBad = Object.keys(TY).filter((t) => cellBad(cellOf(t)) && lnN(M, t) > 0).length, ev = lnDay >= 0 ? lnEvery(M) : null;
    const lnShown = {}; Object.keys(TY).forEach((t) => { const p0 = lnPlanOf(t); if (p0 && !cellOf(t)) lnShown[p0.id] = 1; });
    const lnOth = lnPlans().filter((x) => !lnShown[x.id]);
    if (lnOth.length) h += `<div class="r7-g r7-oth"><div class="r7-gh"><div class="r7-gt"><b>📅 Planned — other days / ladder steps — ${lnOth.length} waiting</b><span class="r7-n">choose that day's tab to see it on its row and start it earlier</span></div></div>${lnOth.map((x) => `<div class="r7-tp"><b>⏰ ${esc(whenText(x.at))}</b> · ${esc(x.what)} · ${x.camp > 0 ? '#' + x.camp + ' ' : ''}${esc(x.cname)}<span class="r7-pb">${planBtns(x, false)}</span></div>`).join('')}</div>`;
    h += `<div class="r7-save"><div class="r7-pk" style="flex:1;min-width:220px"><b>${ch.length}</b> type${ch.length === 1 ? '' : 's'} ready · <b>${fmt(chN)}</b> people · ${lnDay < 0 ? 'all ' + N + ' days' : dname(lnDay).toLowerCase()}${nCamp > 1 ? ' · ' + nCamp + ' different messages' : ''}${nBad ? ' · <b style="color:#b42318">⚠ ' + nBad + ' to fix</b>' : ''}</div><a href="whatsapp.html#campaigns" data-wa="campaigns" class="r7-new">＋ New campaign</a>${lnDay >= 0 ? '<button type="button" class="wp-btn" id="r7LnReset" title="This day back to the suggestion">↺ Suggested</button>' : ''}${ch.length || (ev && ev.jobs.length) ? '<select id="r7LnAtAll" class="r7-atall" title="One start time for every type">' + timeOpts('', 'Time for all…') + '</select>' : ''}${lnDay < 0 && ch.length ? '<button type="button" class="wp-btn" id="r7LnClear">Clear</button>' : ''}<button type="button" class="wp-btn p" id="r7LnGo"${ch.length && !busy ? '' : ' disabled'}>${busy ? esc(busy) : '▶ Start ' + (lnDay < 0 ? 'all' : dname(lnDay).toLowerCase()) + (ch.length ? ' (' + ch.length + ')' : '')}</button>${ev ? `<button type="button" class="wp-btn p" id="r7LnEvery"${ev.jobs.length && !busy ? '' : ' disabled'} title="The plan of every day at once">▶ Start every day (${ev.jobs.length} campaign${ev.jobs.length === 1 ? '' : 's'} · ${fmt(ev.n)} people)</button>` : ''}</div>`;
    h += '<details class="r7-g" style="padding:10px 12px"><summary style="cursor:pointer;font-weight:800">The automatic follow-up that runs by itself now (the old lineup)</summary><div style="margin-top:8px">' + lineBox() + '</div></details>';
    return h;
  }

  // 🆕 New customers: the numbers we first saw in the last 7 days, day by day; tick days, choose a campaign, start
  // 🆕 New customers = the files the team inserted (Contacts → Add customers), one row per file, grouped by the day it was inserted
  function newHtml() {
    const nw = D.imp || [], days = [], byDay = {}; let pickN = 0, pk = 0;
    nw.forEach((x) => { const d = String(x.at || '').slice(0, 10); if (!byDay[d]) { byDay[d] = []; days.push(d); } byDay[d].push(x); if (newPick[x.b] && x.free > 0) { pickN += x.free; pk++; } });
    let h = `<div class="r7-g"><div class="r7-gh"><div class="r7-gt"><b>🆕 New customers — the numbers you inserted in the last 7 days</b></div><a href="whatsapp.html#contacts" data-wa="contacts" class="r7-new">＋ Insert new customers</a></div>`;
    h += `<div class="r7-how" style="margin:10px 12px">This box fills <b>only from the files you insert</b> (Contacts → Add customers — the numbers from your ads). Tick the files, choose your campaign and press Start. The campaign goes only to the people in the column <b>Can get a campaign</b>: who already wrote to us is in the 🧵 Lineup, who already ordered is in 🛍 rest. A newly inserted file shows here within about 10 minutes; 7 days after its insert it is only in the 7-Day Round (the overall customers).${D.imp_from ? ' Counted are the files inserted from <b>' + esc(dshow(String(D.imp_from).slice(0, 10))) + ' ' + esc(String(D.imp_from).slice(11, 16)) + '</b> on — the files of before are in the Round already.' : ''}</div>`;
    if (!D.imp) h += '<div class="r7-n" style="padding:10px 12px">Not counted yet — a few minutes.</div>';
    else if (!nw.length) h += '<div class="r7-n" style="padding:10px 12px"><b>0 new customers now.</b> Insert your new numbers with <b>＋ Insert new customers</b> — the file shows here by itself, you tick it and start your campaign.</div>';
    else {
      h += '<div style="overflow:auto"><table class="r7-rep"><tr><th></th><th>Inserted</th><th>Numbers in the file</th><th>Can get a campaign</th><th>of them: no message yet</th><th>Wrote to us (Lineup)</th><th>Ordered (rest)</th></tr>';
      const T = [0, 0, 0, 0, 0];
      days.forEach((d) => {
        const fs = byDay[d], t = [0, 0, 0, 0, 0]; fs.forEach((x) => { t[0] += x.n; t[1] += x.free; t[2] += x.nv || 0; t[3] += x.ln; t[4] += x.rest; }); t.forEach((v, i) => { T[i] += v; });
        const can = fs.filter((x) => x.free > 0), all = can.length > 0 && can.every((x) => newPick[x.b]);
        h += `<tr style="background:#f4f7f5"><td><input type="checkbox" class="r7-ndall" data-d="${esc(d)}"${all ? ' checked' : ''}${can.length ? '' : ' disabled'} style="width:18px;height:18px"></td><td><b>${esc(agoText(d))}</b> <span class="r7-n">${esc(dshow(d))} · ${fs.length} file${fs.length === 1 ? '' : 's'}</span></td><td><b>${fmt(t[0])}</b></td><td><b style="color:#067647">${fmt(t[1])}</b></td><td>${fmt(t[2])}</td><td>${fmt(t[3])}</td><td>${fmt(t[4])}</td></tr>`;
        fs.forEach((x) => { h += `<tr><td style="padding-left:18px"><input type="checkbox" class="r7-npick" data-b="${esc(x.b)}"${newPick[x.b] && x.free > 0 ? ' checked' : ''}${x.free > 0 ? '' : ' disabled'} style="width:16px;height:16px"></td><td style="padding-left:18px">${esc(String(x.at || '').slice(11, 16))} <span class="r7-n">${esc(String(x.b).replace(/^import_/, 'file '))}</span></td><td>${fmt(x.n)}</td><td><b style="color:#067647">${fmt(x.free)}</b></td><td>${fmt(x.nv || 0)}</td><td>${fmt(x.ln)}</td><td>${fmt(x.rest)}</td></tr>`; });
      });
      h += `<tr class="tot"><td></td><td>7 days · ${nw.length} files</td><td>${fmt(T[0])}</td><td>${fmt(T[1])}</td><td>${fmt(T[2])}</td><td>${fmt(T[3])}</td><td>${fmt(T[4])}</td></tr></table></div><div class="r7-n" style="padding:6px 12px 10px">A number that is in two files is counted in each file; the campaign sends to it once.</div>`;
    }
    h += `</div><div class="r7-save"><div class="r7-pk" style="flex:1;min-width:200px"><b>${pk}</b> file${pk === 1 ? '' : 's'} ticked · about <b>${fmt(pickN)}</b> people</div>${pickBtn('', 'id="r7NewCamp"', newCamp, 'Choose a template or campaign…', false, 'flex:1;min-width:200px;max-width:340px;padding:8px;border:1px solid #cbd5d0;border-radius:8px;font:inherit;font-size:13px;background:#fff')}<select id="r7NewAt" class="r7-atall" title="When it starts">${timeOpts(okAt(newAt))}</select>${offPick('new', newCamp)}<a href="whatsapp.html#campaigns" data-wa="campaigns" class="r7-new">＋ New campaign</a><button type="button" class="wp-btn p" id="r7NewGo"${pk && newCamp && !busy ? '' : ' disabled'}>${busy ? esc(busy) : '▶ Start campaign'}</button></div>`;
    return h;
  }

  // 🛍 Ordered · rest: who ordered in the last 15 days gets no campaign; day by day they come out and go to the Round
  function restHtml() {
    const R = D.rest || {}, N = R.days || 15, by = (R.by || []).slice().sort((a, b) => (a[0] < b[0] ? -1 : 1)); let tot = 0, tom = 0, wk = 0;
    by.forEach((x) => { tot += x[1]; const inDays = N - ago(x[0]); if (inDays <= 1) tom += x[1]; if (inDays <= 7) wk += x[1]; });
    let h = `<div class="r7-g"><div class="r7-gh"><div class="r7-gt"><b>🛍 Ordered in the last ${N} days — rest, no campaign</b><span class="r7-n"><b>${fmt(tot)}</b> people now</span></div></div>`;
    h += `<div class="r7-how" style="margin:10px 12px">Who ordered gets no campaign from this page for ${N} days (order, tracking and after-order messages go as always). After ${N} days he comes out by himself and is in the 7-Day Round again — or in the 🧵 Lineup if he wrote to us in the last days.</div>`;
    h += `<div class="r7-lds" style="padding:0 12px 10px"><div class="r7-ld keep"><small>In rest now</small><b>${fmt(tot)}</b></div><div class="r7-ld late"><small>Come out tomorrow</small><b>${fmt(tom)}</b></div><div class="r7-ld late"><small>Come out in the next 7 days</small><b>${fmt(wk)}</b></div></div>`;
    if (by.length) { h += '<div style="overflow:auto"><table class="r7-rep"><tr><th>Ordered on</th><th>People</th><th>Come out on</th><th></th></tr>'; by.forEach((x) => { const inDays = N - ago(x[0]); h += `<tr><td>${esc(dshow(x[0]))} <span class="r7-n">${esc(agoText(x[0]))}</span></td><td><b>${fmt(x[1])}</b></td><td>${esc(dshow(dplus(x[0], N)))}</td><td class="r7-n">${inDays <= 1 ? 'tomorrow' : 'in ' + inDays + ' days'}</td></tr>`; }); h += '</table></div>'; }
    else h += '<div class="r7-n" style="padding:10px 12px">Not counted yet.</div>';
    return h + '</div>';
  }

  function roundHtml() {
    const segs = D.segs || [], G = D.groups || {}, byG = {}; segs.forEach((s) => { (byG[s.group] = byG[s.group] || []).push(s); });
    let h = spendTop(); seenCid = {};
    h += '<div class="r7-days">' + [1, 2, 3, 4, 5, 6, 7].map((d) => { const done = segs.some((s) => s.sent && s.sent[d] && s.sent[d].length); return `<button type="button" class="r7-day${d === day ? ' sel' : ''}${d === D.part ? ' today' : ''}" data-d="${d}"><b>${DAYS[d]}</b>${d === D.part ? ' <i>today</i>' : ''}<span>${D.days ? fmt(D.days[d] || 0) : '—'}</span>${done ? '<em>✓ sent</em>' : ''}${waitPlans().filter((x) => x.part === d).length ? '<em class="r7-pcnt">⏰ ' + waitPlans().filter((x) => x.part === d).length + ' planned</em>' : ''}</button>`; }).join('') + '</div>' + hourTiles();
    if (day !== D.part) h += `<div class="r7-warn amber">You are looking at <b>${DAYS[day]}</b>, not today's slice (<b>${DAYS[D.part]}</b>). You can still start it, but then those customers get their turn early.</div>`;
    h += `<label class="r7-chk"><input type="checkbox" id="r7Skip"${D.skip_lineup ? ' checked' : ''}> Leave out people who are in the lineup (follow-up) right now — they get their messages there</label>`;
    h += `<div class="r7-how"><b>How it works:</b> every customer is in ONE part and has ONE fixed day of the week, so 7 days = everybody once. <b>1.</b> Make your campaigns on the Campaigns page (a draft is enough; 📷 = with a photo). <b>2.</b> Here, choose a campaign beside each part you want to send to (or one for a whole group, in the group's line). <b>3.</b> Press <b>Start all</b> at the bottom: a copy of each campaign (same message, photo, speed, utility share, rules) goes to its parts of that day. Beside a chosen campaign you can set a <b>start time</b> (⏰): it then starts by itself at that time, for the people who are in the part at that moment, and shows under "Timed starts" until then. Without a time nothing starts by itself. Failed marketing messages go out again as utility; when such a customer answers, he gets your campaign message itself as the reply.</div>`;
    Object.keys(G).forEach((g) => {
      const all = byG[g] || []; if (!all.length) return; const list = all.filter((s) => showEmpty || nOf(s) > 0); const hid = all.length - list.length;
      let tod = 0, tot = 0, sel = 0; all.forEach((s) => { tod += nOf(s); if (s.count) tot += s.count.ok; if (campOf[s.key] && nOf(s) > 0) sel++; });
      const open = openG[g] !== false, live = all.filter((s) => nOf(s) > 0), one = live.length && live.every((s) => campOf[s.key] === campOf[live[0].key]) ? (campOf[live[0].key] || 0) : 0;
      h += `<div class="r7-g"><div class="r7-gh"><div class="r7-gt" data-g="${g}"><b>${open ? '▾' : '▸'} ${esc(G[g])}</b><span class="r7-n">${DAYS[day]}: <b>${fmt(tod)}</b> people · all 7 days ${fmt(tot)}${sel ? ' · <b style="color:#067647">' + sel + ' with a campaign</b>' : ''}</span></div>${pickBtn('r7-gsel', `data-g="${g}" title="One campaign for every part of this group"`, one, 'Whole group: choose…', !live.length)}</div>`;
      if (open) {
        list.forEach((s) => {
          const week = s.count ? [1, 2, 3, 4, 5, 6, 7].map((d) => `${DAYS[d]} ${fmt(s.count.parts[d] || 0)}`).join(' · ') : '';
          h += `<div class="r7-row${campOf[s.key] ? ' on' : ''}"><div class="r7-l"><b>${esc(s.label)}</b></div>
            <div class="r7-a" title="${esc(week)}"><b>${s.count ? fmt(nOf(s)) : '—'}</b> <span class="r7-n">${DAYS[day]} · all days ${s.count ? fmt(s.count.ok) : '—'}</span></div><div class="r7-s">${sentText(s)}</div>
            ${!campOf[s.key] && planOf(s) ? planBlock(planOf(s)) : ''}<div class="r7-pick"${!campOf[s.key] && planOf(s) ? ' style="display:none"' : ''}>${pickBtn('r7-sel', `data-k="${s.key}"`, campOf[s.key] || 0, 'No campaign', !(nOf(s) > 0))}${campOf[s.key] && nOf(s) > 0 ? `<select class="r7-at" data-k="${s.key}" title="When this part starts">${timeOpts(okAt(atOf[s.key]))}</select>` : ''}${nOf(s) > 0 ? offPick('r:' + s.key, campOf[s.key] || 0) : ''}</div>${numOnce(sentCid(s))}</div>`;
        });
        if (hid > 0) h += `<div class="r7-n" style="padding:6px 12px">${hid} part${hid > 1 ? 's' : ''} with nobody on ${DAYS[day]} ${hid > 1 ? 'are' : 'is'} hidden.</div>`;
      }
      h += '</div>';
    });
    h += `<div style="margin-top:8px"><label class="r7-n"><input type="checkbox" id="r7Empty"${showEmpty ? ' checked' : ''}> show the parts that have nobody on this day too</label></div>`;
    const ch = chosen(), nCamp = new Set(ch.map((x) => campOf[x.key])).size; let chN = 0; ch.forEach((x) => { chN += nOf(x); });
    const oth = waitPlans().filter((x) => x.part !== day);
    if (oth.length) h += `<div class="r7-g r7-oth"><div class="r7-gh"><div class="r7-gt"><b>📅 Planned for other days — ${oth.length} waiting</b><span class="r7-n">open that day's tab to start one earlier</span></div></div>${oth.map((x) => `<div class="r7-tp"><b>${esc(DAYS[x.part] || '')} · ⏰ ${esc(whenText(x.at))}</b> · ${esc(x.what)} · ${x.camp > 0 ? '#' + x.camp + ' ' : ''}${esc(x.cname)}<span class="r7-pb">${planBtns(x, false)}</span></div>`).join('')}</div>`;
    h += `<div class="r7-save"><div class="r7-pk" style="flex:1;min-width:220px"><b>${ch.length}</b> part${ch.length === 1 ? '' : 's'} with a campaign · <b>${fmt(chN)}</b> people · ${DAYS[day]}${nCamp > 1 ? ' · ' + nCamp + ' different campaigns' : ''}</div><a href="whatsapp.html#campaigns" data-wa="campaigns" class="r7-new" title="Make a new campaign on the Campaigns page (a draft is enough), then come back and choose it here">＋ New campaign</a>${ch.length ? '<select id="r7AtAll" class="r7-atall" title="One start time for every chosen part">' + timeOpts('', 'Time for all…') + '</select><button type="button" class="wp-btn" id="r7Stag" title="First part starts now, every next part 30 minutes after the one before">⏱ Stagger 30 min</button><button type="button" class="wp-btn" id="r7AllNow" title="Start every chosen part right now, all together (no times)">⚡ All parts together now</button><button type="button" class="wp-btn" id="r7Clear">Clear</button>' : ''}<button type="button" class="wp-btn p" id="r7Go"${ch.length && !busy ? '' : ' disabled'}>${busy ? esc(busy) : '▶ Start all' + (ch.length ? ' (' + ch.length + ')' : '')}</button></div>`;
    return h;
  }

  // ⚡ Offers: does the offer go right after a reply (5 / 10 minutes) and the 24-hour offer of the lineup — this sales day
  function offHtml() {
    const O = D.offers || {}, I = O.inst || [0, 0, 0, 0], L = O.last2h || [0, 0, 0, 0], D1 = O.day1 || {}, pc = (a, b) => (b > 0 ? ' · ' + Math.round(a * 100 / b) + '%' : '');
    const box = (cls, t, v, sub) => `<div class="r7-ld ${cls}"><small>${t}</small><b>${v}</b>${sub ? '<small>' + sub + '</small>' : ''}</div>`;
    let h = `<div class="r7-g"><div class="r7-gh"><div class="r7-gt"><b>⚡ The offer after a reply — this sales day (since ${esc(String(O.from || '').slice(11, 16) || '10:00')})</b><span class="r7-n"><b>${fmt(I[3])}</b> offers</span></div></div>`;
    h += `<div class="r7-how" style="margin:10px 12px">When a customer answers any message of ours (a campaign of this page, the rescue utility, the lineup), the offer goes by itself. A Lineup customer whose campaign message <b>failed</b> gets <b>your campaign message itself</b>; everyone else gets <b>one offer of the reply-offer list</b> below — the one that fits what he wants and that he has not seen yet. The numbers are refreshed every 10 minutes.</div>`;
    h += '<div class="r7-lds" style="padding:0 12px 10px">' + box('keep', 'Within 5 minutes', fmt(I[0]), pc(I[0], I[3]).replace(' · ', '')) + box('keep', '5 to 10 minutes', fmt(I[1]), pc(I[1], I[3]).replace(' · ', '')) + box('late', 'Later than 10 minutes', fmt(I[2]), pc(I[2], I[3]).replace(' · ', '')) + box('', 'Reminder 2 hours after an offer', fmt(O.rem || 0), 'sent today') + '</div>';
    h += `<div class="r7-n" style="padding:0 12px 10px">Last 2 hours: <b>${fmt(L[0])}</b> of ${fmt(L[3])} within 5 minutes · ${fmt(L[1])} in 5-10 minutes · ${fmt(L[2])} later.</div>`;
    if ((O.no || []).length) h += '<div class="r7-n" style="padding:0 12px 10px">No offer went (top reasons): ' + O.no.map((x) => esc(x[0] || '-') + ' <b>' + fmt(x[1]) + '</b>').join(' · ') + '</div>';
    // 🎁 owner 4 Dec 2026: the reply-offer list — each customer gets the offer that fits him (size he asked, bought before, asked the price), in turn between customers
    const LS = O.list || {}, LI = LS.items || [];
    if (LI.length) {
      const FOR = { any: 'everyone (size not known)', ml20: '20 ml', ml50: '50 ml', ml100: '100 ml', re: 'bought before', price: 'asked the price' }, hh = (m) => String(Math.floor(m / 60)).padStart(2, '0') + ':' + String(m % 60).padStart(2, '0');
      h += `<div class="r7-n" style="padding:0 12px 6px"><b>🎁 Reply-offer list — ${LI.length} offers${LS.on ? '' : ' (OFF)'}</b> · a customer who answers gets the offer that fits what he wants and that he has not seen; between customers they go in turn (the one sent least first). When he has seen all that fit him, the price offer goes.</div>`;
      h += '<div style="overflow:auto;padding:0 12px 10px"><table class="r7-rep"><tr><th>Offer</th><th>Goes to</th><th>Hours</th><th>Sent this sales day</th></tr>';
      LI.forEach((x) => { h += `<tr><td><b>${esc(x.n)}</b>${x.tpl > 0 ? `<br><span class="r7-n">${esc(x.body || '')}</span>` : '<br><span class="r7-n" style="color:#b42318">⚠ template not found / not approved — it does not go</span>'}</td><td>${esc((x.for || []).map((f) => FOR[f] || f).join(' · '))}</td><td>${x.h && x.h.length === 2 ? esc(hh(x.h[0]) + ' – ' + hh(x.h[1])) : 'any time'}</td><td><b>${fmt(x.sent || 0)}</b></td></tr>`; });
      h += '</table></div>';
    }
    h += `</div><div class="r7-g"><div class="r7-gh"><div class="r7-gt"><b>🕐 The 24-hour offer (first message of the automatic follow-up)</b></div></div>`;
    h += '<div class="r7-lds" style="padding:10px 12px">' + box('keep', 'Sent FREE today (inside his 24 hours)', fmt(D1.free || 0)) + box('late', 'Sent as a PAID price message (24 hours missed)', fmt(D1.paid || 0)) + box('', 'Sent as utility (Meta held it)', fmt(D1.util || 0)) + box('', 'Waiting now', fmt(D1.wait || 0), `window still open ${fmt(D1.open || 0)} · closes in 3 hours ${fmt(D1.soon || 0)}`) + '</div></div>';
    return h;
  }
  // ⏰ timed starts that wait (made by the server at their time, with the people of that moment)
  function planHtml() {
    const P = (D.plan || []); if (!P.length) return '';
    let h = `<div class="r7-g"><div class="r7-gh"><div class="r7-gt"><b>⏰ Timed starts — ${P.length} waiting</b><span class="r7-n">each one starts by itself at its time, for the people who are in it at that moment</span></div></div><div style="overflow:auto"><table class="r7-rep"><tr><th>Starts at</th><th>For</th><th>Campaign</th><th>State</th><th></th></tr>`;
    P.forEach((x) => { const d = String(x.at).slice(0, 10), dd = dnum(d) - dnum(String(D.now || D.bizdate).slice(0, 10)); h += `<tr><td><b>${esc(String(x.at).slice(11, 16))}</b> <span class="r7-n">${esc(dd === 0 ? 'today' : dd === 1 ? 'tomorrow' : dshow(d))}</span></td><td>${esc(x.kind === 'ln' ? '🧵 ' : x.kind === 'new' ? '🆕 ' : '🔄 ')}${esc(x.what)}</td><td>${x.camp > 0 ? '#' + x.camp + ' ' : ''}${esc(x.cname)}</td><td>${x.st === 'wait' ? 'waiting' : esc(x.st === 'making' ? 'starting now…' : x.st)}</td><td>${x.st === 'wait' ? `<button type="button" class="wp-btn r7-pdel" data-id="${esc(x.id)}">Take back</button>` : ''}</td></tr>`; });
    return h + '</table></div></div>';
  }
  // ⏱ owner 4 Dec 2026: hour by hour, how many messages of the 7-Day page's campaigns went in this sales day, what happened to them and what they cost
  // owner 4 Dec 2026: on a day of the Lineup (Yesterday, 2 days ago …) the tiles show only THAT day's Lineup campaigns (server hours_ln); "All N days" shows every 7-Day campaign
  function hourTiles() {
    const one = tab === 'ln' && lnDay >= 0, dn = lnDay === 0 ? 'Today' : lnDay === 1 ? 'Yesterday' : lnDay + ' days ago';
    const H = (one ? (D.hours_ln || {})[lnDay] : D.hours) || [];
    if (!H.length) return one ? `<div class="r7-ht"><div class="r7-htt">⏱ <b>Today hour by hour</b> · Lineup · <b>${dn}</b> · nothing was sent to this day's customers in this sales day yet.</div></div>` : '';
    // 👥 owner 4 Dec 2026: "reached" = the marketing message went (sent, not failed) + the utility message went instead (Meta held the marketing one / it failed) — the real number of customers
    const T = H.reduce((a, x) => { a.s += x.sent; a.r += +x.rs_t || 0; a.rs += x.rs; a.d += x.md + x.ud; a.f += x.f; return a; }, { s: 0, r: 0, rs: 0, d: 0, f: 0 }), mx = Math.max(1, ...H.map((x) => x.sent)), pc = (a, b) => (b > 0 ? Math.round(a * 100 / b) : 0), dc = (v) => (v >= 60 ? '#15803d' : v >= 40 ? '#a16207' : '#b42318');
    return `<div class="r7-ht"><div class="r7-htt">⏱ <b>Today hour by hour</b> · ${one ? 'Lineup · <b>' + dn + '</b>' : '7-Day campaigns'} · 👥 <b>${fmt(T.s - T.f + T.rs)}</b> reached = 📢 ${fmt(T.s - T.f)} marketing + 🔧 ${fmt(T.rs)} utility · 📢 marketing: ${fmt(T.s)} sent · <b style="color:${dc(pc(T.d, T.s))}">✅ ${pc(T.d, T.s)}% delivered</b> (${fmt(T.d)}) · ❌ ${pc(T.f, T.s)}% failed · 💸 <b>${rs(T.r)}</b> (+GST ${rs(T.r * 1.18)})</div><div class="r7-hg">` + H.map((x) => {
      const n = { md: x.md, ud: x.ud, mw: x.w, failed: x.f, rescued: x.rs, sent: x.sent - x.f }, hh = +x.h.slice(11);
      return `<div class="r7-hb" title="${esc(x.h.slice(11))}:00–${String((hh + 1) % 24).padStart(2, '0')}:00 · reached ${fmt(x.sent - x.f + x.rs)} (marketing ${fmt(x.sent - x.f)} + utility ${fmt(x.rs)}) · marketing sent ${fmt(x.sent)} · delivered 📢 ${fmt(x.md)} + 🔧 ${fmt(x.ud)} · on the way ${fmt(x.w)} · failed ${fmt(x.f)} · ${rs(x.rs_t)} (📢 ${rs(x.rs_m)} + 🔧 ${rs(x.rs_u)})"><span>${String(hh).padStart(2, '0')}:00</span><b>${fmt(x.sent - x.f + x.rs)} <small class="r7-hl">reached</small></b><small class="r7-hm">📢 ${fmt(x.sent - x.f)} · 🔧 ${fmt(x.rs)}</small>${x.sent ? `<em style="color:${dc(pc(x.md + x.ud, x.sent))}">✅ ${pc(x.md + x.ud, x.sent)}% 📢</em>` : ''}<i class="r7-hbar"><u style="height:${Math.max(3, x.sent * 100 / mx).toFixed(0)}%"></u></i>${barHtml(n)}<small class="r7-nf">❌ ${fmt(x.f)}</small><small class="r7-rs">${rs(x.rs_t)}</small></div>`; }).join('') + '</div></div>';
  }
  function hoursHtml() {
    const H = D.hours || []; if (!H.length) return '';
    const T = H.reduce((a, x) => { ['sent', 'md', 'ud', 'w', 'f', 'rs', 'rd', 'rs_m', 'rs_u', 'rs_t'].forEach((k) => { a[k] = (a[k] || 0) + (+x[k] || 0); }); return a; }, {}), mx = Math.max(1, ...H.map((x) => x.sent + x.rs));
    const row = (x, tot) => { const n = { md: x.md, ud: x.ud, mw: x.w, failed: x.f, rescued: x.rs, sent: x.sent - x.f };
      return `<tr${tot ? ' class="tot"' : ''}><td>${tot ? 'Total' : esc(x.h.slice(11)) + ':00–' + String((+x.h.slice(11) + 1) % 24).padStart(2, '0') + ':00'}</td><td><b>${fmt(x.sent - x.f + x.rs)}</b></td><td><b>${fmt(x.sent)}</b></td><td class="r7-ng">${fmt(x.md)}</td><td class="r7-nb">${fmt(x.ud)}</td><td><b>${x.sent ? Math.round((x.md + x.ud) * 100 / x.sent) : 0}%</b></td><td class="r7-ny">${fmt(x.w)}</td><td class="r7-nf">${fmt(x.f)}</td><td class="r7-no">${fmt(x.rs)}</td><td><b>${rs(x.rs_t)}</b></td><td class="r7-n">${rs(x.rs_m)}</td><td class="r7-n">${rs(x.rs_u)}</td><td style="min-width:140px">${tot ? '' : `<div style="width:${Math.max(4, (x.sent + x.rs) * 100 / mx).toFixed(1)}%">${barHtml(n)}</div>`}</td></tr>`; };
    const rt = D.rates || {};
    return `<div class="r7-g"><div class="r7-gh"><div class="r7-gt"><b>⏱ Hour by hour — this sales day (${esc(D.day || '')})</b> <span class="r7-n">messages of the campaigns started on this page</span></div></div>
      <div class="r7-hsum">💸 <b>${rs(T.rs_t)}</b> spent today = 📢 marketing <b>${rs(T.rs_m)}</b> + 🔧 utility <b>${rs(T.rs_u)}</b> <span class="r7-n">(utility + rescue) · with 18% GST <b>${rs(T.rs_t * 1.18)}</b> · price ${rt.meta ? "Meta's own of today" : 'HRMS rate'}: 📢 ₹${(+rt.m || 0).toFixed(2)} · 🔧 ₹${(+rt.u || 0).toFixed(2)} a delivered message</span></div>
      <div style="overflow:auto"><table class="r7-rep r7-hrs"><tr><th>Hour</th><th title="marketing sent and not failed + utility sent instead">👥 Reached</th><th>📢 Sent</th><th>✅ 📢 delivered</th><th>✅ 🔧 delivered</th><th>✅ %</th><th>On the way</th><th>❌ Failed</th><th>🛟 Rescued</th><th>💸 ₹</th><th>📢 ₹</th><th>🔧 ₹</th><th></th></tr>${H.map((x) => row(x)).join('')}${row(Object.assign({ h: '' }, T), true)}</table></div>
      <div class="r7-n" style="padding:6px 10px">Bar: <span class="r7-ng">■ marketing delivered</span> · <span class="r7-nb">■ utility delivered</span> · <span class="r7-ny">■ on the way</span> · <span class="r7-no">■ failed, rescue went</span> · <span class="r7-nf">■ failed, no rescue</span> · ■ grey = to go. A rescue is counted in the hour it went. ₹ = delivered messages only (Meta does not charge a failed one).</div></div>`;
  }
  function report() {
    const R = D.report || []; if (!R.length) return '<div class="r7-g"><div class="r7-gh"><div class="r7-gt"><b>📊 Report</b></div></div><div class="r7-n" style="padding:10px">No campaign was started from the Round yet.</div></div>';
    const days = {}; R.forEach((r) => { const d = days[r.d] = days[r.d] || { n: 0, sent: 0, del: 0, read: 0, fail: 0, wait: 0, res: 0, util: 0, rows: [] }; d.rows.push(r); d.n += r.n; if (r.nums) { d.util += r.nums.util || 0; d.sent += r.nums.sent; d.del += r.nums.delivered; d.read += r.nums.read; d.fail += r.nums.failed; d.wait += r.nums.queued; d.res += r.nums.rescued || 0; } });
    let h = '<div class="r7-g"><div class="r7-gh"><div class="r7-gt"><b>📊 Report — sales day by sales day</b></div></div><div style="overflow:auto"><table class="r7-rep"><tr><th>Sales day · started</th><th>Slice</th><th>Parts</th><th>People</th><th>Sent</th><th>of them as utility</th><th>Delivered</th><th>Read</th><th>Failed</th><th>Rescue (re-sent as utility)</th><th>Waiting</th><th>State</th></tr>';
    Object.keys(days).sort().reverse().forEach((k) => {
      const d = days[k];
      h += `<tr class="tot"><td>${esc(k)}</td><td></td><td>All (${d.rows.length} campaign${d.rows.length > 1 ? 's' : ''})</td><td>${fmt(d.n)}</td><td>${fmt(d.sent)}</td><td>${fmt(d.util)}</td><td>${fmt(d.del)}</td><td>${fmt(d.read)}</td><td>${fmt(d.fail)}</td><td>${fmt(d.res)}</td><td>${fmt(d.wait)}</td><td>${d.wait === 0 && d.n > 0 ? '✅ done' : (d.n > 0 ? 'running' : '')}</td></tr>`;
      d.rows.forEach((r) => {
        const n = r.nums || {};
        h += `<tr><td class="r7-n">${esc(r.at)}${r.timed ? ' ⏰' : ''}</td><td>${DAYS[r.part] || ''}</td><td>${esc(r.label)}${r.cid ? ' <span class="r7-n">#' + r.cid + '</span>' : ''}${r.src ? '<br><span class="r7-n">' + esc(r.src) + '</span>' : ''}</td><td>${fmt(r.n)}</td><td>${fmt(n.sent)}</td><td>${fmt(n.util)}</td><td>${fmt(n.delivered)}</td><td>${fmt(n.read)}</td><td>${fmt(n.failed)}</td><td>${fmt(n.rescued)}</td><td>${fmt(n.queued)}</td><td>${r.st === 'done' ? esc(r.camp || 'started') : esc(r.st) + (r.note ? ' · ' + esc(r.note.slice(0, 70)) : '')}</td></tr>`;
      });
    });
    return h + '</table></div><div class="r7-n" style="padding:6px 10px">Replies and orders of these campaigns show on the Campaigns page and in Sales Live (line "7-Day Round") like any campaign.</div></div>';
  }

  function bind() {
    const q = (s) => host.querySelector(s), qa = (s) => Array.from(host.querySelectorAll(s));
    q('#r7Count').onclick = () => { api.post('wa.r7_count', {}).then(() => { D.count_wait = true; toast('The count starts within a minute.'); draw(); }).catch((e) => toast(e.message, true)); };
    qa('.r7-tile').forEach((el) => { el.onclick = () => { tab = el.dataset.tab; draw(); }; });
    qa('.r7-lday').forEach((el) => { el.onclick = () => { lnDay = parseInt(el.dataset.k, 10); draw(); }; });
    qa('.r7-pkb').forEach((el) => { el.onclick = (e) => { e.stopPropagation(); openPick(el, (v) => setPick(el, v)); }; });
    if (q('#r7LnGo')) q('#r7LnGo').onclick = () => startLn();
    if (q('#r7LnClear')) q('#r7LnClear').onclick = () => { lnCamp = {}; lnP = {}; draw(); };
    if (q('#r7LnEvery')) q('#r7LnEvery').onclick = () => startEvery();
    qa('.r7-lp').forEach((el) => { el.onchange = () => setLine(el.dataset.t, el.value.trim()); });
    qa('.r7-eye').forEach((el) => { el.onclick = (e) => { e.preventDefault(); const k = el.dataset.t + '|' + lnDay; if (msgOpen[k]) delete msgOpen[k]; else msgOpen[k] = 1; draw(); }; });
    libImgs(host);
    qa('.r7-npb').forEach((el) => { el.onclick = () => setLine(el.dataset.t, AUTO); });
    qa('.r7-npo').forEach((el) => { el.onclick = (e) => { e.preventDefault(); delete npPrev[el.dataset.t + '|' + lnDay]; setLine(el.dataset.t, ''); }; });
    qa('.r7-npv').forEach((el) => { el.onclick = (e) => { e.preventDefault(); npLoad(el.dataset.t); }; });
    if (q('#r7NpStep')) q('#r7NpStep').onchange = (e) => { const v = Math.round(+e.target.value || 0); if (v < 10 || v > 1000) { toast('Between Rs 10 and Rs 1,000.', true); e.target.value = D.np_step || 100; return; }
      api.post('wa.r7_ln_plan', { np_step: v }).then(() => { D.np_step = v; npPrev = {}; toast('🤖 Auto price: Rs ' + v + ' less each time.'); draw(); }).catch((er) => toast(er.message, true)); };
    if (q('#r7LnReset')) q('#r7LnReset').onclick = () => { const dn = lnDay === 0 ? 'today' : lnDay === 1 ? 'yesterday' : lnDay + ' days ago'; if (confirm(`Put the plan of "${dn}" back to the suggestion?\n\nYour changes of this day are lost; the other days stay as they are.`)) savePlan({ reset: 1, day: lnDay }); };
    if (q('#r7LnResetAll')) q('#r7LnResetAll').onclick = (e) => { e.preventDefault(); if (confirm('Put EVERY day of the plan back to the suggestion?\n\nAll your changes are lost.')) savePlan({ reset: 1, day: -1 }); };
    qa('.r7-npick').forEach((el) => { el.onchange = () => { newPick[el.dataset.b] = el.checked; draw(); }; });
    qa('.r7-ndall').forEach((el) => { el.onchange = () => { (D.imp || []).forEach((x) => { if (String(x.at || '').slice(0, 10) === el.dataset.d && x.free > 0) newPick[x.b] = el.checked; }); draw(); }; });
    const ng = q('#r7NewGo'); if (ng) ng.onclick = () => startNew({});
    if (q('#r7Skip')) q('#r7Skip').onchange = (e) => { api.post('wa.r7_save', { skip_lineup: e.target.checked ? 1 : 0 }).then((d) => { D = d; toast('Saved.'); draw(); }).catch((er) => toast(er.message, true)); };
    const md = (side || host).querySelector('#r7Mode') || q('#r7Mode'); if (md) md.onclick = (ev) => { ev.preventDefault();
      const on = !(D.short && D.short.days);
      if (!confirm(on ? 'Switch the 2-module mode ON?\n\n- The lineup becomes 5 days of UTILITY messages only (no paid price message).\n- Everybody who is past day 5 leaves the lineup and is in this Round from tomorrow.\n- Whoever wrote to us in the last 5 days is not in the Round.\n\nThe steps that are cancelled do not come back when you switch it off.' : 'Switch the 2-module mode OFF?\n\nThe long lineup runs again for people who come in from now. The steps that were cancelled do not come back.')) return;
      api.post('wa.r7_mode', { on: on ? 1 : 0, sure: 1 }).then((d) => { D = d; toast(on ? '2-module mode is ON. The numbers are counted again in a few minutes.' : '2-module mode is off.'); draw(); }).catch((e) => toast(e.message, true));
    };
    if (q('#r7Empty')) q('#r7Empty').onchange = (e) => { showEmpty = e.target.checked; draw(); };
    if (q('#r7Go')) q('#r7Go').onclick = () => startAll();
    qa('.r7-at').forEach((el) => { el.onchange = () => { if (el.value) atOf[el.dataset.k] = el.value; else delete atOf[el.dataset.k]; draw(); }; });
    if (q('#r7AtAll')) q('#r7AtAll').onchange = (e) => { chosen().forEach((x) => { if (e.target.value) atOf[x.key] = e.target.value; else delete atOf[x.key]; }); draw(); };
    qa('.r7-sat').forEach((el) => { el.onchange = () => { if (el.value) stAt[el.dataset.k] = el.value; else delete stAt[el.dataset.k]; draw(); }; });
    qa('.r7-sgo').forEach((el) => { el.onclick = () => startStep(el.dataset.t, el.dataset.s); });
    qa('.r7-lat').forEach((el) => { el.onchange = () => { if (el.value) lnAt[el.dataset.t] = el.value; else delete lnAt[el.dataset.t]; draw(); }; });
    if (q('#r7LnAtAll')) q('#r7LnAtAll').onchange = (e) => { Object.keys((D.lnt || {}).types || {}).forEach((t) => { if (e.target.value) lnAt[t] = e.target.value; else delete lnAt[t]; }); draw(); };
    if (q('#r7NewAt')) q('#r7NewAt').onchange = (e) => { newAt = e.target.value; draw(); };
    qa('.r7-pdel').forEach((el) => { el.onclick = () => { if (!confirm('Take this timed start back? Nothing of it was sent.')) return; api.post('wa.r7_plan_del', { id: el.dataset.id }).then((d) => { D = d; toast('Taken back.'); draw(); }).catch((e) => toast(e.message, true)); }; });
    // ⏱ Stagger: the first chosen part starts now, each next one half an hour after the one before (08:00-22:30 slots), so not everybody goes at once
    const stg = q('#r7Stag'); if (stg) stg.onclick = () => { const ch = chosen(), sl = slots(); if (ch.length - 1 > sl.length) { toast('Not enough time slots for ' + ch.length + ' parts (08:00-22:30, 30 min apart). Choose fewer parts.', true); return; } ch.forEach((x, i) => { if (i === 0) delete atOf[x.key]; else atOf[x.key] = sl[i - 1][0]; }); toast('Staggered: ' + ch.length + ' parts, 30 minutes apart. Check the times, then press Start all.'); draw(); };
    qa('.r7-pnow').forEach((el) => { el.onclick = () => { const go = (force) => api.post('wa.r7_plan_now', Object.assign({ id: el.dataset.id }, force ? { force: 1 } : {})).then((d) => { D = d; toast(d.ran === 'done' ? 'Started now.' : d.ran === 'skipped' ? 'Not started: already sent in this sales day.' : d.ran ? 'Not started (' + d.ran + ') — see the campaigns list.' : 'Starting… it goes in a minute.', d.ran !== 'done' && !!d.ran); draw(); }).catch((e) => { if (e && e.data && e.data.need === 'force' && confirm(e.message + '\n\nStart anyway?')) return go(true); toast(e.message, true); }); if (!confirm('Start this campaign NOW, for the people who are in the part at this moment?')) return; go(false); }; });
    qa('.r7-pat').forEach((el) => { el.onchange = () => { if (!el.value) return; api.post('wa.r7_plan_at', { id: el.dataset.id, at: el.value }).then((d) => { D = d; toast('Time changed.'); draw(); }).catch((e) => toast(e.message, true)); }; });
    const alln = q('#r7AllNow'); if (alln) alln.onclick = () => { const ch = chosen(); if (!ch.length) return; if (!confirm('Start all ' + ch.length + ' chosen parts RIGHT NOW, all together (any times you chose are ignored)?\n\nThe total speed still follows the hourly limit.')) return; ch.forEach((x) => { delete atOf[x.key]; }); draw(); const g2 = q('#r7Go'); if (g2 && !g2.disabled) g2.click(); };
    const cl = q('#r7Clear'); if (cl) cl.onclick = () => { campOf = {}; draw(); };
    qa('.r7-day:not(.r7-lday)').forEach((el) => { el.onclick = () => { day = parseInt(el.dataset.d, 10); campOf = {}; atOf = {}; draw(); }; });   // another day = other people: the choices start empty
    qa('.r7-gt[data-g]').forEach((el) => { el.onclick = () => { openG[el.dataset.g] = openG[el.dataset.g] === false; draw(); }; });
  }

  // ▶ Start all: one campaign is made per chosen campaign (its parts / types together), one after the other
  const campName = (id) => {
    if (id < 0) { const t = (D.tpls || []).find((x) => -x.id === id); return t ? (t.cat === 'UTILITY' ? '🔧 ' : '📢 ') + t.name : 'Pre-made message #' + -id; }
    const c = (D.camps || []).find((x) => x.id === id); return '#' + id + (c ? ' ' + c.name : '');
  };
  function runJobs(jobs, payload, done) {
    const res = { ok: 0, n: 0, pl: 0, bad: [] }; let force = 0, i = 0;
    const one = (j, extra) => api.post('wa.r7_start', Object.assign(payload(j), force ? { force: 1 } : {}, extra)).then((d) => {
      const m = d.made || {}; D = d; if (d.planned) { res.pl++; done(j); } else if (m.st === 'done') { res.ok++; res.n += m.n || 0; done(j); } else res.bad.push(campName(j.camp) + ': nobody left to message' + (m.note ? ' (' + m.note + ')' : ''));
    }).catch((e) => {
      const need = e && e.data && e.data.need;
      if (need === 'again' && confirm(campName(j.camp) + '\n\n' + e.message + '\n\nSend to them again in the same sales day?')) return one(j, Object.assign({}, extra, { again: 1 }));
      if (need === 'force' && confirm(e.message + '\n\nStart ' + (jobs.length > 1 ? 'these campaigns' : 'this campaign') + ' anyway?')) { force = 1; return one(j, extra); }
      res.bad.push(campName(j.camp) + ': ' + (need ? 'not started' : e.message));
    });
    const next = () => {
      if (i >= jobs.length) { busy = false; toast(res.ok || res.pl ? (res.ok ? `Started ${res.ok} campaign${res.ok > 1 ? 's' : ''} for ${fmt(res.n)} people. ` : '') + (res.pl ? `${res.pl} timed start${res.pl > 1 ? 's' : ''} saved — see "Timed starts" below. ` : '') + (res.bad.length ? 'Not started: ' + res.bad.join(' · ') : '') : 'Nothing started. ' + res.bad.join(' · '), !(res.ok || res.pl) || res.bad.length > 0); draw(); return; }
      busy = `Starting ${i + 1} of ${jobs.length}…`; draw(); const j = jobs[i++]; one(j, {}).then(next);
    };
    next();
  }
  function startAll() {
    const ch = chosen(); if (!ch.length || busy) return;
    const by = {}; ch.forEach((s) => { const c = campOf[s.key], at = okAt(atOf[s.key]), ro = isUtil(c) ? (offOf['r:' + s.key] || 0) : 0, id = c + '|' + at + '|' + ro; (by[id] = by[id] || { camp: c, at, roff: ro, keys: [], n: 0 }).keys.push(s.key); by[id].n += nOf(s); });
    const jobs = Object.values(by); let all = 0; jobs.forEach((j) => { all += j.n; });
    if (!confirm(`Start ${jobs.length} campaign${jobs.length > 1 ? 's' : ''}?\n\nDay: ${DAYS[day]}\n` + jobs.map((j) => `• ${atText(j.at)} · ${campName(j.camp)} → ${j.keys.length} part${j.keys.length > 1 ? 's' : ''}, about ${fmt(j.n)} people`).join('\n') + `\n\nAll together about ${fmt(all)} people. "now" starts sending at once; a timed one starts by itself at its time, for the people who are in the part then. They cost money like any campaign.`)) return;
    runJobs(jobs, (j) => ({ segs: j.keys, camp: j.camp, day, at: j.at, roff: j.roff }), (j) => { j.keys.forEach((k) => { delete campOf[k]; delete atOf[k]; delete offOf['r:' + k]; }); });
  }
  // ▶ the same for the 7-Day Lineup: the chosen types of the chosen day (or of all its days)
  function startLn() {
    const M = lnMatrix().M, ch = lnChosen(M); if (!ch.length || busy) return;
    const by = {}; ch.forEach((t) => { const x = cellOf(t), at = okAt(lnAt[t]), ro = isUtil(x.c) ? (offOf['l:' + t] || 0) : 0, id = x.c + '|' + (x.p || '') + '|' + at + '|' + ro; (by[id] = by[id] || { camp: x.c, p: x.p || '', at, roff: ro, keys: [], n: 0 }).keys.push(t); by[id].n += lnN(M, t); });
    const jobs = Object.values(by), TY = (D.lnt || {}).types || {}; let all = 0; jobs.forEach((j) => { all += j.n; });
    if (!confirm(`Start ${jobs.length} campaign${jobs.length > 1 ? 's' : ''} for the Lineup?\n\nLast message: ${lnDay < 0 ? 'all days' : lnDay === 0 ? 'today' : lnDay === 1 ? 'yesterday' : lnDay + ' days ago'}\n` + jobs.map((j) => `• ${atText(j.at)} · ${campName(j.camp)}${j.p ? ' [' + j.p + ']' : ''} → ${j.keys.map((t) => TY[t] || t).join(', ')}: about ${fmt(j.n)} people`).join('\n') + `\n\nAll together about ${fmt(all)} people. "now" starts sending at once; a timed one starts by itself at its time, for the people who are in the type then. They cost money like any campaign.`)) return;
    const plan = lnDay >= 0;
    runJobs(jobs, (j) => ({ kind: 'ln', types: j.keys, days: lnDay < 0 ? [] : [lnDay], camp: j.camp, p: j.p, at: j.at, roff: j.roff }), (j) => { if (!plan) j.keys.forEach((t) => { delete lnCamp[t]; delete lnP[t]; delete lnAt[t]; }); });
  }
  // ▶ the plan of every day at once (one campaign per day x message), after one question
  function startEvery() {
    const M = lnMatrix().M, ev = lnEvery(M); if (!ev.jobs.length || busy) return;
    const dn = (k) => (k === 0 ? 'Today' : k === 1 ? 'Yesterday' : k + ' days ago'), per = {}; ev.jobs.forEach((j) => { per[j.day] = (per[j.day] || 0) + 1; });
    if (!confirm(`Start the Lineup plan of EVERY day?\n\n` + Object.keys(per).map((k) => `• ${dn(+k)}: ${per[k]} campaign${per[k] > 1 ? 's' : ''}, about ${fmt(ev.days[k] || 0)} people`).join('\n') + `\n\nAll together ${ev.jobs.length} campaigns, about ${fmt(ev.n)} people. Types already sent in this sales day are left out. They cost money like any campaign.`)) return;
    runJobs(ev.jobs, (j) => ({ kind: 'ln', types: j.keys, days: [j.day], camp: j.camp, p: j.p, at: j.at }), () => {});
  }
  // ▶ a campaign for the new customers of the ticked days
  function startNew(extra) {
    const files = (D.imp || []).filter((x) => newPick[x.b] && x.free > 0).map((x) => x.b); if (!files.length || !newCamp || busy) return;
    if (files.length > 30) { toast('At most 30 files in one campaign — untick some and start a second campaign for them.', true); return; }
    let n = 0; (D.imp || []).forEach((x) => { if (newPick[x.b]) n += x.free || 0; });
    if (!extra.again && !extra.force && !confirm(`Start a campaign for the new customers?\n\nCampaign: ${campName(newCamp)}\nInserted files: ${files.length}\nPeople: about ${fmt(n)}\nStart: ${atText(okAt(newAt))}\n\nIt costs money like any campaign.`)) return;
    busy = 'Making the campaign…'; draw();
    api.post('wa.r7_start', Object.assign({ kind: 'new', files, camp: newCamp, at: okAt(newAt), roff: isUtil(newCamp) ? (offOf['new'] || 0) : 0 }, extra)).then((d) => {
      busy = false; const m = d.made || {}; D = d; newPick = {};
      toast(d.planned ? `Timed start saved for ${d.planned.at} — see "Timed starts" below.` : m.st === 'done' ? `Started: campaign #${m.cid} for ${fmt(m.n)} new customers.` : 'Nobody left to message: ' + (m.note || ''), !d.planned && m.st !== 'done'); draw();
    }).catch((e) => {
      busy = false; const need = e && e.data && e.data.need;
      if (need === 'again' && confirm(e.message + '\n\nSend to them again in the same sales day?')) return startNew(Object.assign({}, extra, { again: 1 }));
      if (need === 'force' && confirm(e.message + '\n\nStart this campaign anyway?')) return startNew(Object.assign({}, extra, { force: 1 }));
      if (!need) toast(e.message, true); draw();
    });
  }
  function load() {
    if (busy || pk || (D && document.activeElement && (document.activeElement.tagName === 'SELECT' || (document.activeElement.tagName === 'INPUT' && (document.activeElement.type === 'text' || document.activeElement.type === 'number'))) && host.contains(document.activeElement))) return Promise.resolve();   // a list that is open is not redrawn under the finger
    return api.get('wa.r7_get', { fresh: 1 }).then((d) => { D = d; if (!day) day = d.part; draw(); }).catch((e) => { if (!D) host.innerHTML = errBox(e.message); });
  }
  window.WaRound = { mount(el, sideEl) { host = el; side = sideEl || null; host.innerHTML = loading; load(); return load; } };
})();
