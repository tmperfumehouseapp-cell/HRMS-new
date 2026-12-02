/* store_rules.js — Store: the commission rules, the price chart and the offers running now, READ-ONLY (they are changed by Admin in Commission Rules / Learning → Pricing) — except 🏪 Store-only offers, added / stopped right here by the Admin.
 *   StoreRules.mount(el)   draws the card into el.   Needs api.js, store_common.js (esc, inr). Talks to st_price.card. */
window.StoreRules = (function () {
  'use strict';
  const f = (n) => Number(n).toLocaleString('en-IN', { maximumFractionDigits: 2 });
  const dd = (x) => x ? new Date(x + 'T00:00:00').toLocaleDateString('en-IN', { day: 'numeric', month: 'short' }) : '';
  function fixRow(r, ed) { return `<div class="srf" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;margin:3px 0"><input class="sx-in" data-f="text" placeholder="Perfume name (a part, e.g. Dress to impress)" value="${esc(r.text || '')}" style="flex:2;min-width:200px" ${ed ? '' : 'disabled'}><input class="sx-in" data-f="ml" type="number" min="1" placeholder="ml" value="${r.ml || ''}" style="width:80px" ${ed ? '' : 'disabled'}><span>ml = ₹</span><input class="sx-in" data-f="price" type="number" min="1" placeholder="price" value="${r.price || ''}" style="width:110px" ${ed ? '' : 'disabled'}><span style="margin-left:8px">🎁 Deal:</span><input class="sx-in" data-f="dq" type="number" min="2" placeholder="3" value="${r.deal_qty || ''}" style="width:64px" title="how many bottles" ${ed ? '' : 'disabled'}><span>for ₹</span><input class="sx-in" data-f="dp" type="number" min="1" placeholder="2700" value="${r.deal_price || ''}" style="width:100px" title="price for that many" ${ed ? '' : 'disabled'}>${ed ? '<button type="button" class="lnk" data-x="1">✕</button>' : ''}</div>`; }
  function fixHtml(d) {
    const ed = !!d.can_edit, rows = d.fixed || [];
    return (rows.length ? rows.map((r) => fixRow(r, ed)).join('') : '<div class="sx-mut" style="font-size:12.5px">None. Every perfume is priced from the price chart.</div>')
      + (ed ? '<div style="margin-top:6px"><button type="button" class="lnk" id="srAdd">＋ Add a fixed price</button> <button type="button" class="sx-btn" id="srSave" style="padding:7px 14px;margin-left:6px">Save</button> <span id="srMsg" class="sx-mut"></span></div><div class="sx-mut" style="font-size:11.5px;margin-top:4px">One scan of that perfume (that ml) shows its fixed price in Billing. A 🎁 Deal (for example 3 for ₹2,700) is charged for every full group of that many bottles; the rest are charged one by one. The commission % is the price chart’s % for that price (a price above the top column pays the top %).</div>' : '');
  }
  // 🧴 the shower gel / attar / combo charts (the same ones Budgeting → Commission shows); the cashier adds them with + / − on the bill
  function xcharts(X) {
    const t = (title, head, C, lab) => (C && C.rows && C.rows.length) ? `<b>${title}</b><div style="overflow:auto;margin:4px 0 12px"><table style="border-collapse:collapse;font-size:12.5px;min-width:420px"><thead><tr><th style="text-align:left;padding:4px 8px">${head}</th>${C.cols.map((c) => `<th style="padding:4px 8px;text-align:right">pays ${f(c)}%</th>`).join('')}</tr></thead><tbody>${C.rows.map((r) => `<tr style="border-top:1px solid var(--sx-line)"><td style="padding:4px 8px"><b>${esc(lab(r))}</b></td>${C.cols.map((c, i) => `<td style="padding:4px 8px;text-align:right">${(r.p[i] || 0) > 0 ? inr(r.p[i]) : '–'}</td>`).join('')}</tr>`).join('')}</tbody></table></div>` : '';
    const h = t('Shower gel', 'Pieces', X.gel, (r) => r.n + ' pc') + t('Attar', 'Pieces', X.attar, (r) => r.n + ' pc') + t('Combos', 'Combo', X.mix, (r) => r.label);
    return h ? '<div class="sx-mut" style="font-size:12.5px;margin-bottom:8px">On the bill (Store → Billing) press + for Shower gel / Attar. One kind alone uses its own chart; with perfume, or gel + attar together, the Combo row of exactly those amounts is used.</div>' + h : '<div class="sx-mut">No shower gel / attar / combo prices yet.</div>';
  }
  function draw(d) {
    const nd = (iso, n) => { const x = new Date(String(iso || new Date().toISOString().slice(0, 10)) + 'T12:00:00'); x.setDate(x.getDate() + n); return x.toISOString().slice(0, 10); };
    const R = d.rules || {}, win = d.window || 20, team = (d.team || []);
    const offers = (d.offers || []).map((o) => `<tr style="border-top:1px solid var(--sx-line)"><td style="padding:5px 8px"><b>${o.ml} ml</b></td><td style="padding:5px 8px">${inr(o.price)} (±₹${f(win)})</td><td style="padding:5px 8px"><b>${f(o.pct)}%</b></td><td style="padding:5px 8px">${dd(o.from)}${o.to ? ' – ' + dd(o.to) : ' → keeps going'}</td><td style="padding:5px 8px">${esc(o.note || '')}</td></tr>`).join('');
    const flash = (d.flash || []).map((x) => `<div class="sx-mut" style="font-size:12.5px">⚡ Flash offer: ${(x.sizes || []).join(' / ')} ml → <b>${f(x.pct)}%</b> till ${esc(String(x.ends_at).slice(11, 16))}</div>`).join('');
    const cols = d.cols || [], rows = d.rows || [];
    const chart = rows.length ? `<div style="overflow:auto"><table style="border-collapse:collapse;font-size:12.5px;min-width:420px"><thead><tr><th style="text-align:left;padding:4px 8px">ML</th>${cols.map((c) => `<th style="padding:4px 8px;text-align:right">pays ${f(c)}%</th>`).join('')}</tr></thead><tbody>${rows.map((r) => `<tr style="border-top:1px solid var(--sx-line)"><td style="padding:4px 8px"><b>${r.ml}</b></td>${cols.map((c, i) => `<td style="padding:4px 8px;text-align:right">${r.p[i] > 0 ? inr(r.p[i]) : '–'}</td>`).join('')}</tr>`).join('')}</tbody></table></div>` : '<div class="sx-mut">The price chart is not available.</div>';
    return `<div class="sx-mut" style="font-size:12.5px;margin-bottom:8px">You can only look at these here. ${d.can_edit ? 'To change them: Commission Rules and Learning → Pricing.' : 'An Admin changes them in Commission Rules and Learning → Pricing.'}</div>
      <div style="display:grid;gap:8px;font-size:13px;line-height:1.5">
        <div><b>📋 Order code</b> — the store has <b>no order-code rule</b>: every bill pays its full % (no “no code = half”).</div>
        <div><b>💰 Price → %</b> — the price the customer paid goes to the nearest price column of that size (table below); below the last column it pays <b>${f(d.floor || 0)}%</b>.</div>
        <div><b>🎁 Offers</b> — a bill with exactly the offer’s total size and a price within ±₹${f(win)} of the offer price pays the <b>offer’s %</b> instead of the chart. The same offers the online sales get, on the day they ran.</div>
        <div><b>🏬 Store</b> — same rules as online, but no over-target extra and no boost.</div></div>
      <h4 style="margin:12px 0 4px">📸 Screenshot rule</h4>
      <div class="sx-mut" style="font-size:12.5px;margin-bottom:6px">After a bill, the salesperson attaches 2 screenshots: the customer's number saved and the customer added to the community. When this rule is ON, a bill pays commission only after BOTH are attached. Bills still get made. Only bills from the day it is switched on are affected.</div>
      ${d.can_edit ? `<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap"><b>${d.follow_from ? 'ON from ' + esc(d.follow_from) : 'OFF'}</b><span class="sx-mut">Apply from</span><input type="date" class="sx-in" id="srFollowDate" value="${esc(nd(d.today, 1))}" min="${esc(d.today)}" style="max-width:170px"><button type="button" class="sx-btn" id="srFollowOn" style="padding:7px 14px">Switch ON from this day</button>${d.follow_from ? '<button type="button" class="sx-btn ghost" id="srFollowOff" style="padding:7px 14px">Switch OFF</button>' : ''}</div><div class="sx-mut" style="font-size:12px;margin-top:4px">Bills of earlier days never change.</div>` : `<b>${d.follow_from ? 'ON from ' + esc(d.follow_from) : 'OFF'}</b>`}
      <h4 style="margin:14px 0 4px">🏪 Store-only offers <small class="sx-mut" style="font-weight:600">(only store bills, never online)</small></h4>
      <div id="soBox"><div class="sx-mut">Loading…</div></div>
      <h4 style="margin:12px 0 4px">Offers running now <small class="sx-mut" style="font-weight:600">(Commission Rules: online + store)</small></h4>
      ${offers ? `<div style="overflow:auto"><table style="border-collapse:collapse;font-size:12.5px"><thead><tr><th style="text-align:left;padding:4px 8px">Size</th><th style="text-align:left;padding:4px 8px">Price</th><th style="text-align:left;padding:4px 8px">Pays</th><th style="text-align:left;padding:4px 8px">Runs</th><th style="text-align:left;padding:4px 8px">Note</th></tr></thead><tbody>${offers}</tbody></table></div>` : '<div class="sx-mut" style="font-size:12.5px">No offer is running now — the normal price chart applies.</div>'}${flash}
      <h4 style="margin:12px 0 4px">Fixed-price perfumes <small class="sx-mut" style="font-weight:600">(for example the OG perfumes: this size always sells at this price)</small></h4>
      <div id="srFix">${fixHtml(d)}</div>
      <details class="sx-d" style="margin-top:10px"><summary>💰 The price chart (what each size pays)</summary><div style="margin-top:8px">${chart}</div></details>
      <details class="sx-d" style="margin-top:10px" open><summary>🧴 Shower gel, attar &amp; combos (same prices as Budgeting → Commission)</summary><div style="margin-top:8px">${xcharts(d.x || {})}</div></details>`;
  }
  // 🏪 store-only offers: add, change, stop, start again (Admin / HR / Commission). Store bills of exactly this total ml, price within ±window, on a running day pay this %.
  function soHtml(L, win) {
    const T = L.today || '', ed = !!L.can_edit, rows = L.offers || [];
    const st = (o) => Number(o.active) ? ((o.to_date && o.to_date < T) ? '<span style="color:#6b7280;font-weight:700">ended ' + esc(dd(o.to_date)) + '</span>' : (o.from_date > T ? '<span style="color:#b45309;font-weight:700">starts ' + esc(dd(o.from_date)) + '</span>' : '<span style="color:#0f7a4f;font-weight:700">● ON</span>')) : '<span style="color:#b42318;font-weight:700">■ Stopped ' + esc(dd(String(o.stopped_at || '').slice(0, 10))) + '</span>';
    const list = rows.length ? '<div style="display:grid;gap:6px">' + rows.map((o) => `<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;padding:9px 12px;border:1px solid var(--sx-line);border-radius:10px;background:${Number(o.active) ? '#f2fbf6' : '#fafafa'}"><b>${o.ml} ml</b><span>${inr(o.price)} <span class="sx-mut">(±₹${f(win)})</span></span><b>${f(o.pct)}%</b><span class="sx-mut">from ${esc(dd(o.from_date))}${o.to_date ? ' to ' + esc(dd(o.to_date)) : ''}</span>${o.note ? '<span class="sx-mut">· ' + esc(o.note) + '</span>' : ''}<span style="margin-left:auto">${st(o)}</span>${ed ? (Number(o.active) ? `<button type="button" class="lnk" data-soed="${o.id}">✎ Change</button><button type="button" class="sx-btn" data-sostop="${o.id}" style="padding:5px 12px;background:#b42318">Stop</button>` : `<button type="button" class="sx-btn" data-soagain="${o.id}" style="padding:5px 12px">▶ Start again</button><button type="button" class="lnk" data-sohide="${o.id}">Remove</button>`) : ''}</div>`).join('') + '</div>' : '<div class="sx-mut" style="font-size:12.5px">No store-only offer yet.</div>';
    const form = ed ? `<div id="soForm" style="margin-top:10px;padding:12px;border:1px dashed var(--sx-line);border-radius:12px;display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end">
      <input type="hidden" id="soId" value="">
      <label style="display:flex;flex-direction:column;font-size:12px;gap:3px">Total ml<input class="sx-in" id="soMl" type="number" min="1" placeholder="550" style="width:90px"></label>
      <label style="display:flex;flex-direction:column;font-size:12px;gap:3px">Offer price ₹<input class="sx-in" id="soPr" type="number" min="1" placeholder="2300" style="width:110px"></label>
      <label style="display:flex;flex-direction:column;font-size:12px;gap:3px">Commission %<input class="sx-in" id="soPc" type="number" min="0" max="50" step="0.5" placeholder="5" style="width:90px"></label>
      <label style="display:flex;flex-direction:column;font-size:12px;gap:3px">From<input class="sx-in" id="soFr" type="date" value="${esc(T)}"></label>
      <label style="display:flex;flex-direction:column;font-size:12px;gap:3px">Till (empty = until you stop)<input class="sx-in" id="soTo" type="date"></label>
      <label style="display:flex;flex-direction:column;font-size:12px;gap:3px;flex:1;min-width:140px">Note<input class="sx-in" id="soNo" placeholder="Winter offer"></label>
      <button type="button" class="sx-btn" id="soSave" style="padding:8px 16px">＋ Add &amp; switch ON</button><button type="button" class="lnk" id="soCancel" style="display:none">Cancel change</button>
      <div id="soMsg" class="sx-mut" style="width:100%;font-size:12.5px"></div></div>` : '<div class="sx-mut" style="font-size:12px;margin-top:6px">Only an Admin can add or stop store offers.</div>';
    return '<div class="sx-mut" style="font-size:12.5px;margin-bottom:8px">A store bill of exactly this total ml, at this price (±₹' + f(win) + '), on a day the offer runs, pays this commission %. Online orders never use these. Stop = the bills up to today keep it.</div>' + list + form;
  }
  async function soLoad(el, win) {
    const box = el.querySelector('#soBox'); if (!box) return;
    try { const L = await api.get('st_offer.list'); box.innerHTML = soHtml(L, win); box._L = L; } catch (e) { box.innerHTML = '<div class="sx-mut" style="color:var(--sx-bad)">' + esc((e && e.message) || 'Could not read the store offers.') + '</div>'; }
  }
  async function soClick(el, e, win) {
    const box = el.querySelector('#soBox'); if (!box || !box.contains(e.target)) return false;
    const t = e.target, L = box._L || {}, msg = (m, bad) => { const x = el.querySelector('#soMsg'); if (x) { x.style.color = bad ? 'var(--sx-bad)' : ''; x.textContent = m; } };
    const act = async (name, id, q) => { if (q && !confirm(q)) return; try { const r = await api.post(name, { id: Number(id) }); await soLoad(el, win); msg(r.message || 'Done'); } catch (er) { alert((er && er.message) || 'Could not save.'); } };
    if (t.dataset.sostop) { const o = (L.offers || []).find((x) => String(x.id) === t.dataset.sostop) || {}; await act('st_offer.stop', t.dataset.sostop, 'Stop the store offer ' + o.ml + ' ml · ₹' + o.price + ' now? Bills up to today keep its commission.'); return true; }
    if (t.dataset.soagain) { await act('st_offer.again', t.dataset.soagain, 'Switch this store offer ON again from today?'); return true; }
    if (t.dataset.sohide) { await act('st_offer.hide', t.dataset.sohide, 'Remove it from the list? Its old bills keep their commission.'); return true; }
    if (t.dataset.soed) { const o = (L.offers || []).find((x) => String(x.id) === t.dataset.soed); if (!o) return true; const v = (i, x) => { el.querySelector('#' + i).value = x == null ? '' : x; };
      v('soId', o.id); v('soMl', o.ml); v('soPr', Math.round(o.price)); v('soPc', Number(o.pct)); v('soFr', o.from_date); v('soTo', o.to_date || ''); v('soNo', o.note || '');
      el.querySelector('#soSave').textContent = '✓ Save the change'; el.querySelector('#soCancel').style.display = ''; el.querySelector('#soMl').focus(); return true; }
    if (t.id === 'soCancel') { await soLoad(el, win); return true; }
    if (t.id === 'soSave') {
      const g = (i) => (el.querySelector('#' + i) || {}).value || '', id = Number(g('soId')) || 0;
      const b = { id, ml: Number(g('soMl')), price: Number(g('soPr')), pct: Number(g('soPc')), from_date: g('soFr'), to_date: g('soTo'), note: g('soNo').trim() };
      if (!b.ml || !b.price || g('soPc') === '') { msg('Type the total ml, the offer price and the commission %.', true); return true; }
      if (!confirm((id ? 'Change' : 'Switch ON') + ' the store offer: ' + b.ml + ' ml for ₹' + b.price + ' → ' + b.pct + '% commission, from ' + b.from_date + (b.to_date ? ' to ' + b.to_date : ' until you stop it') + '?')) return true;
      t.disabled = true; try { const r = await api.post('st_offer.save', b); await soLoad(el, win); msg(r.message || 'Saved ✓'); } catch (er) { t.disabled = false; msg((er && er.message) || 'Could not save.', true); }
      return true;
    }
    return false;
  }
  async function mount(el) {
    el.innerHTML = '<div class="sx-mut">Loading…</div>';
    try {
      const d = await api.get('st_price.card'); el.innerHTML = draw(d); soLoad(el, d.window || 20);
      el.addEventListener('click', async (e) => {
        if (await soClick(el, e, d.window || 20)) return;
        if (e.target.id === 'srFollowOn' || e.target.id === 'srFollowOff') {
          const on = e.target.id === 'srFollowOn', dt = (el.querySelector('#srFollowDate') || {}).value || '';
          if (on && !confirm('Switch the screenshot rule ON from ' + dt + '? Only the bills of that day and later will need both screenshots. Earlier bills do not change.')) return;
          e.target.disabled = true; try { await api.post('st_fix.follow', { on, from: dt }); el.innerHTML = draw(await api.get('st_price.card')); soLoad(el, d.window || 20); } catch (er) { e.target.disabled = false; alert((er && er.message) || 'Could not save.'); } return;
        }
        const box = el.querySelector('#srFix'); if (!box) return;
        if (e.target.id === 'srAdd') { const f0 = box.firstElementChild; if (f0 && !f0.classList.contains('srf') && f0.classList.contains('sx-mut')) f0.remove(); const row = document.createElement('div'); row.innerHTML = fixRow({}, true); box.insertBefore(row.firstChild, e.target.closest('div')); }
        else if (e.target.dataset && e.target.dataset.x) { e.target.closest('.srf').remove(); }
        else if (e.target.id === 'srSave') {
          const rules = [...box.querySelectorAll('.srf')].map((r) => ({ text: r.querySelector('[data-f="text"]').value.trim(), ml: Number(r.querySelector('[data-f="ml"]').value) || 0, price: Number(r.querySelector('[data-f="price"]').value) || 0, deal_qty: Number(r.querySelector('[data-f="dq"]').value) || 0, deal_price: Number(r.querySelector('[data-f="dp"]').value) || 0 }));
          const m = el.querySelector('#srMsg'); m.textContent = 'Saving…';
          try { const r = await api.post('st_fix.save', { rules }); d.fixed = r.rules; box.innerHTML = fixHtml(d); el.querySelector('#srMsg').textContent = 'Saved ✓'; } catch (er) { m.style.color = 'var(--sx-bad)'; m.textContent = (er && er.message) || 'Could not save.'; }
        }
      });
    } catch (e) { el.innerHTML = '<div class="sx-mut" style="color:var(--sx-bad)">' + esc((e && e.message) || 'Could not read the rules.') + '</div>'; }
  }
  return { mount };
})();
