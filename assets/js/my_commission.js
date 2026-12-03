/* my_commission.js — the salesperson's own commission, worked out in the browser from their own orders and the commission rules.
 * MOVED UNCHANGED from the old My Sales page (the same functions: calcCommission, shareFor, calcPrice, buildOrders, aggRow, period, archiveRows),
 * only the page / panel bookkeeping was left out. Needs api.js, ml_slab.js (window.MLSLAB) and flash_offer.js.
 *   MyCommission.month(bizDay)         → { month:{ach,n,target,amount,rate,rated,manual}, today:{…}, rows:[…archive rows of the month], note }
 *   MyCommission.archive('YYYY-MM')    → archive rows (day, n, ach, tg, st) of an earlier month, newest day first
 */
(function () {
  'use strict';
  const inr = (v) => '₹' + Number(v || 0).toLocaleString('en-IN', { maximumFractionDigits: 0 });
  const CM = { rules: null, code: { on: false, rules: [], shares: {} }, target: {}, status: {}, idx: {}, ord: [], manual: {}, slab: null, flash: [], bonus: [] };
  const STORE_TO_GROUP = { tmperfumehouse: 'tmph' };
  // 🛍 owner (3 Dec 2026): an order added BY HAND for me (Admin quick entry: Amazon / Myntra / Flipkart, Personal, AiSensy) counts in my sales, my order count and my
  //    commission on the Commission page — but this sheet skipped it, so "My earnings" showed less than the Commission page. The server sends me only my own manual orders.
  const isHand = (o) => (o.store_key === 'manual' || o.source === 'manual') && Number(o.employee_id || 0) > 0 && !o.is_direct;
  const isWeb = (o) => (o.store_key === 'manual' || o.source === 'manual') && (o.channel === 'TM Store' || !!o.web) && Number(o.employee_id || 0) >= 0 && !!o.house;   // a website (TM Store) order that is in the HRMS for a salesperson
  const isPre = (fs) => { fs = String(fs || '').toLowerCase(); return fs.indexOf('cod') === -1 && fs.indexOf('pending') === -1; };
  const DEF_START = ['10:00', '10:00', '10:00', '10:00', '10:00', '10:00', '10:00'];
  function calcCommission(achieved, target, ticket, prepaidPct) {
    const R = CM.rules;
    if (!R || !R.length || achieved <= 0) return null;
    const overPct = target > 0 ? ((achieved / target) - 1) * 100 : 0;
    const hit = target > 0 ? achieved >= target : false;
    const over = R.filter((r) => r.rule_type === 'over_target' && overPct >= Number(r.over_pct) && ticket >= Number(r.ticket_min));
    over.sort((a, b) => Number(b.over_pct) - Number(a.over_pct) || Number(b.ticket_min) - Number(a.ticket_min));
    let rate;
    if (over.length) rate = Number(over[0].rate);
    else {
      const base = R.filter((r) => r.rule_type === 'base' && Number(r.achieved_target) === (hit ? 1 : 0) && ticket >= Number(r.ticket_min));
      base.sort((a, b) => Number(b.ticket_min) - Number(a.ticket_min));
      rate = base.length ? Number(base[0].rate) : 0;
      const pm = R.filter((r) => r.rule_type === 'prepaid' && prepaidPct >= Number(r.prepaid_min));
      pm.sort((a, b) => Number(b.prepaid_min) - Number(a.prepaid_min));
      if (pm.length) rate += Number(pm[0].rate);
    }
    rate = Math.round(rate * 100) / 100;
    return { rate, hit, ticket };
  }

  // Order-code rules: a share set by hand wins, else the first switched-on rule that matches, else the full 100%.
  function shareFor(x, ctx) {
    const m = CM.code.shares[x.key];
    if (m) return { mode: m.mode || 'pct', v: Number(m.share_pct) };   // pct = share of the normal commission, rate = % of the order, flat = ₹
    if (!CM.code.on) return null;
    const has = !!x.code;
    for (const r of CM.code.rules) {
      if (!Number(r.enabled)) continue;
      if (r.houses && String(r.houses).split(',').indexOf(x.house) === -1) continue;
      const wt = r.when_target || 'any', wk = r.when_ticket || 'any';
      if (wt !== 'any' || wk !== 'any') {
        if (!ctx) continue;
        if (wt === 'hit' && !ctx.hit) continue;
        if (wt === 'miss' && ctx.hit) continue;
        if (wk === 'lt' && !(ctx.ticket < Number(r.when_ticket_val))) continue;
        if (wk === 'gte' && !(ctx.ticket >= Number(r.when_ticket_val))) continue;
      }
      if (r.match_type === 'no_code' && has) continue;
      if (r.match_type === 'has_code' && !has) continue;
      if (r.match_type === 'prefix' && !(has && String(x.code).toUpperCase().indexOf(String(r.prefix).toUpperCase()) === 0)) continue;
      return { mode: r.pay_mode, v: Number(r.pay_value) };
    }
    return null;
  }
  function calcPrice(x, ctx) {
    const sh = shareFor(x, ctx);
    if (!sh) return { eff: x.amt, flat: 0 };
    if (sh.mode === 'flat') return { eff: 0, flat: sh.v };
    if (sh.mode === 'rate') return { eff: 0, flat: x.amt * sh.v / 100 };
    return { eff: x.amt * sh.v / 100, flat: 0 };
  }
  const hasCond = () => CM.code.on && CM.code.rules.some((r) => Number(r.enabled) && ((r.when_target || 'any') !== 'any' || (r.when_ticket || 'any') !== 'any'));


  function bizDayOf(dt, dayStart) {
    const d = new Date(dt);
    const hm = String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
    if (hm < dayStart[d.getDay()]) d.setDate(d.getDate() - 1);
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
  }


  // ➕ add-on sold on the order (Order Allocation → Add-on): its rupees and ML count on the order, the same as the Commission page and the Orders page (2,000 + 500 = 2,500 · 200 + 100 = 300 ml).
  //    The ML is added only when the order's own ML is known (as the commission engine does).
  const adAmt = (o) => Number(o && o.addon_total) || 0;
  const adMl = (o) => Math.round(((o && o.addons) || []).reduce((t, g) => t + ((g && g.items) || []).reduce((s, it) => s + (parseFloat(it.size_ml) || 0) * (Number(it.qty) || 0), 0), 0));
  function buildOrders(orders, from, to, dayStart) {
    CM.idx = {}; CM.ord = [];
    (orders || []).forEach((o) => {
      if (o.cancelled) return;                                                    // cancelled orders earn nothing
      if (!STORE_TO_GROUP[o.store_key] && !(o.allocated && o.house) && !isWeb(o) && !isHand(o)) return;       // only the house stores (+ MySales orders moved to a panel) + 🛍 the website orders given to me (since 24 Nov the orders come from the website: without this the sales and the order count of every day stayed 0 while the commission was paid)
      const day = o.biz_date || bizDayOf(o.created_at, dayStart);
      if (day < from || day > to) return;
      const rk = '';
      const base = Number(o.total || 0), ad = adAmt(o), amt = base + ad, pre = isPre(o.financial_status);
      const ml0 = o.ml == null ? null : Number(o.ml), aml = ad > 0 ? adMl(o) : 0, ml = ml0 != null && ml0 > 0 ? ml0 + aml : ml0;
      const x = { key: (o.store_key || o.source || '') + ':' + (o.id != null ? o.id : (o.manual_order_id || '')), house: o.house || STORE_TO_GROUP[o.store_key] || '', code: o.code || '', amt, base, ad, ml0, adMl: aml, pre, ml, x_amt: Number(o.x_amt) || 0, x_com: Number(o.x_com) || 0, x_note: o.x_note || '', x_all: !!o.x_all, x_pct: o.x_pct == null ? null : Number(o.x_pct), day, rk, created: o.created_at, name: String(((isWeb(o) || isHand(o)) && o.mp_no) || ((isHand(o) && o.channel) ? String(o.order_name || '').replace(/^#/, '') + ' · ' + o.channel : '') || o.name || o.order_name || '') };
      const p = calcPrice(x); x.eff = p.eff; x.flat = p.flat;
      CM.ord.push(x);
      const cell = ((CM.idx[rk] = CM.idx[rk] || {})[day] = CM.idx[rk][day] || { ach: 0, n: 0, pre: 0, eff: 0, flat: 0, orders: [] });
      cell.ach += amt; cell.n++; if (pre) cell.pre += amt; cell.eff += x.eff; cell.flat += x.flat; cell.orders.push(x);
    });
  }

  // 70% code rule: enough of my orders of a day have a code → every order of that day pays full (x.codeOk, used by MLSLAB.orderCom / flashCom).
  function tagMyCodes() { if (window.MLSLAB && CM.slab) CM.codeDays = MLSLAB.tagCodes(CM.slab, CM.ord, CM.slab.me); }
  // ML price slab: his daily target of that day (that row) is complete? No target set = not capped.
  function slabHit(o) {
    const t = Number(((CM.target || {})[o.rk] || {})[o.day] || 0);
    if (!(t > 0)) return null;      // no target that day: no bonus, no cut
    const cell = (CM.idx[o.rk] || {})[o.day];
    return !!cell && cell.ach >= t;
  }
  // How far above the day's target the sales are, in % (0 = just reached) — the over-target bonus steps (+30% → 30% extra …) use it.
  function slabOver(o) {
    const t = Number(((CM.target || {})[o.rk] || {})[o.day] || 0), cell = (CM.idx[o.rk] || {})[o.day];
    return t > 0 && cell ? (cell.ach / t - 1) * 100 : null;
  }
  // One row ('' = all panels, 'tm4u' = the TM4U row) over a set of days.
  function aggRow(rk, days, useManual) {
    let ach = 0, n = 0, pre = 0, eff = 0, flat = 0, target = 0;
    const orders = [];
    days.forEach((d) => {
      const x = (CM.idx[rk] || {})[d];
      if (x) { ach += x.ach; n += x.n; pre += x.pre; eff += x.eff; flat += x.flat; orders.push(...x.orders); }
      target += Number(((CM.target || {})[rk] || {})[d] || 0);
    });
    const ticket = n ? ach / n : 0, prePct = ach > 0 ? Math.min(100, pre / ach * 100) : 0;
    const c = calcCommission(ach, target, ticket, prePct);
    if (c && hasCond()) {                  // rules that depend on this employee's target / ticket size price each order in that context
      eff = 0; flat = 0;
      orders.forEach((o) => { const p = calcPrice(o, { hit: c.hit, ticket: c.ticket }); eff += p.eff; flat += p.flat; });
    }
    const man = useManual ? (CM.manual || {})[rk] : null;      // commission set by hand for him this month (Commission page) replaces the worked-out one
    if (man) return { ach, n, target, rate: man.rate, amount: man.amount, rated: true, manual: true };
    let amount = c ? c.rate * eff / 100 + flat : 0, slabN = 0;
    // ML price slab (same as the Commission page): an order with a known total ML pays its slab % instead of the normal rate.
    if (window.MLSLAB && (MLSLAB.on(CM.slab) || CM.flash.length)) {
      const ctx = c && hasCond() ? { hit: c.hit, ticket: c.ticket } : undefined;
      orders.forEach((o) => {
        // ⚡ Flash Offer: this size sold inside the offer's hours → the offer's flat % (price not compared); wins over the slab
        const f = CM.flash.length ? MLSLAB.flashFor(CM.flash, o.ml, o.created) : null;
        const s = f ? MLSLAB.flashCom(f, o) : (MLSLAB.on(CM.slab) ? MLSLAB.orderCom(CM.slab, Object.assign({ emp: CM.slab.me }, o), slabHit(o), slabOver(o)) : null);   // 📅 special days for me
        if (!s) return;
        const p = ctx ? calcPrice(o, ctx) : o;
        amount += s.v - (c ? c.rate * p.eff / 100 + p.flat : 0); slabN++;
      });
    }
    // Target bonus (Commission Rules → Target bonus), same as the Commission page: each day stands alone. On a day whose collection reaches that day's target
    // (or target + X% more), that day's commission is raised by the step's % — unless the chart's own over-target extra is higher (the higher one counts). Over several days = the sum of each day's own bonus.
    const bonus = n > 0 && (c || slabN > 0) ? targetBonus(rk, days, amount) : 0;
    amount += bonus;
    if (slabN && slabN === n) return { ach, n, target, rate: ach > 0 ? Math.round(amount / ach * 10000) / 100 : 0, amount, rated: true, slab: true, bonus };
    return { ach, n, target, rate: c ? c.rate : 0, amount, rated: !!c || slabN > 0, bonus };
  }
  const bonusIn = (r, d) => (!r.from || d >= r.from) && (!r.to || d <= r.to);
  function bonusStep(rk, d) {
    const r = CM.bonus.find((x) => bonusIn(x, d)); if (!r) return null;
    const x = (CM.idx[rk] || {})[d], t = Number(((CM.target || {})[rk] || {})[d] || 0); if (!x || !(t > 0)) return null;
    const pct = (x.ach / t - 1) * 100; let hit = null;
    r.tiers.forEach((s) => { if (s.on && pct + 1e-9 >= s.over && (!hit || s.over > hit.over)) hit = s; });
    return hit;
  }
  function targetBonus(rk, days, amount) {
    if (!CM.bonus.length) return 0;
    if (days.length === 1) {
      const d = days[0], h = bonusStep(rk, d); if (!h) return 0;
      // the chart's own over-target extra is already inside `amount`: the HIGHER of the two counts, never both (same as the live engine, cm_bonus_pick)
      const x = (CM.idx[rk] || {})[d], t = Number(((CM.target || {})[rk] || {})[d] || 0);
      const sb = window.MLSLAB && MLSLAB.on(CM.slab) ? Number(MLSLAB.bonusFor(CM.slab, (x.ach / t - 1) * 100)) || 0 : 0;
      return h.bonus > sb ? amount * ((1 + h.bonus / 100) / (1 + sb / 100) - 1) : 0;
    }
    let b = 0; days.forEach((d) => { if (bonusStep(rk, d)) b += aggRow(rk, [d], false).bonus || 0; });
    return b;
  }
  function period(days, useManual) {
    const rows = [''].map((rk) => aggRow(rk, days, useManual));
    const sum = (k) => rows.reduce((a, r) => a + r[k], 0);
    const live = rows.filter((r) => (r.ach > 0 || r.manual) && r.rated);
    return { ach: sum('ach'), n: sum('n'), target: sum('target'), amount: sum('amount'), rate: live.length === 1 ? live[0].rate : null, rated: live.length > 0, manual: rows.some((r) => r.manual) };
  }

  const dayTarget = (cm, d) => Number(((cm.target || {})[''] || {})[d] || 0) + Number(((cm.target || {}).tm4u || {})[d] || 0);
  function archiveRows(cm, orders, from, to, dayStart) {
    const by = {};
    (orders || []).forEach((o) => {
      if (o.cancelled) return;
      if (!STORE_TO_GROUP[o.store_key] && !(o.allocated && o.house) && !isWeb(o) && !isHand(o)) return;
      const day = o.biz_date || bizDayOf(o.created_at, dayStart);
      if (day < from || day > to) return;
      const x = by[day] = by[day] || { n: 0, ach: 0 };
      x.n++; x.ach += Number(o.total || 0) + adAmt(o);
    });
    const rows = [];
    for (let x = from; x <= to; ) {
      const b = by[x] || { n: 0, ach: 0 };
      rows.push({ day: x, n: b.n, ach: b.ach, tg: dayTarget(cm, x), st: (cm.status || {})[x] || '' });
      const t = new Date(x + 'T00:00:00'); t.setDate(t.getDate() + 1);
      x = t.getFullYear() + '-' + String(t.getMonth() + 1).padStart(2, '0') + '-' + String(t.getDate()).padStart(2, '0');
    }
    return rows.reverse();
  }
  const ST_TXT = { absent: 'Absent', leave: 'Leave', half_leave: 'Half leave', wfh: 'WFH', holiday: 'Holiday', week_off: 'Week off' };
  const rateTxt = (r, man) => r === null ? (man ? 'set by Admin' : '') : (man ? 'set by Admin · ' : '') + (Math.round(r * 100) / 100) + '% rate';

  const ymd = (d) => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
  const dayList = (from, to) => { const days = []; for (let x = from; x <= to; ) { days.push(x); const t = new Date(x + 'T00:00:00'); t.setDate(t.getDate() + 1); x = ymd(t); } return days; };
  let LAST = null;   // { cm, orders, dayStart, from, to } of the current month

  // 📅 every day of the month for the salesperson's own sheet: target, what was collected, the commission the live engine PAYS for the day (worked out here when the engine is off) and each order of the day with its own commission
  function dayDetail(cm, from, to) {
    const pd = cm.paid && cm.paid.live ? cm.paid : null, po = (pd && pd.ord) || {}, dx = (pd && pd.dx) || {}, out = [];
    dayList(from, to).forEach((d) => {
      const cell = (CM.idx[''] || {})[d] || { ach: 0, n: 0, orders: [] };
      const com = pd ? Number((pd.days || {})[d]) || 0 : (cell.n ? aggRow('', [d], false).amount : 0), ex = dx[d] || [0, ''];
      const orders = (cell.orders || []).slice().sort((a, b) => String(a.created).localeCompare(String(b.created))).map((x) => { const q = po[x.key]; return { name: x.name, amt: x.amt, base: x.base, ad: x.ad, ml: x.ml, ml0: x.ml0, adMl: x.adMl, code: x.code, com: q ? Number(q[0]) : null, why: q ? String(q[1] || '') : '' }; });
      out.push({ day: d, tg: dayTarget(cm, d), ach: cell.ach, n: cell.n, com, st: (cm.status || {})[d] || '', extra: Number(ex[0]) || 0, xname: String(ex[1] || ''), orders });
    });
    return out.reverse();
  }
  async function month(bizDay) {
    const to = bizDay, from = to.slice(0, 8) + '01';
    const [cm, od, tm, fo] = await Promise.all([api.get('my.commission'), api.get('shopify.orders', { date_from: from, date_to: to, lite: 1 }), api.get('day_timing.get').catch(() => null), api.get('flash_offer.get').catch(() => null)]);
    CM.flash = (fo && (fo.all || fo.history)) || [];
    if (cm.applicable === false) return { applicable: false, why: cm.why || '' };
    const dayStart = tm && Array.isArray(tm.start) && tm.start.length === 7 ? tm.start : DEF_START;
    CM.rules = cm.rules || [];
    CM.code = { on: !!(cm.code && cm.code.on), rules: (cm.code && cm.code.rules) || [], shares: (cm.shares && !Array.isArray(cm.shares)) ? cm.shares : {} };
    CM.target = cm.target || {}; CM.status = cm.status || {}; CM.manual = (cm.manual && !Array.isArray(cm.manual)) ? cm.manual : {}; CM.slab = cm.ml_slab || null;
    CM.bonus = (cm.bonus || []).map((r) => ({ label: r.label || 'Target bonus', from: String(r.date_from || ''), to: String(r.date_to || ''), tiers: (r.tiers || []).map((s) => ({ on: !!Number(s.on), over: Number(s.over), bonus: Number(s.bonus) })) }));
    buildOrders(od.orders || [], from, to, dayStart); tagMyCodes();
    const days = dayList(from, to), m = period(days, true), t = period([to]);
    // ONE figure everywhere: when the live engine is on, the month and today are what it PAYS (the Commission page's own numbers), day by day. A commission set by hand for the month still wins.
    const paid = cm.paid && cm.paid.live ? (cm.paid.days || {}) : null;
    if (paid) {
      if (!m.manual) { m.amount = days.reduce((a, d) => a + (Number(paid[d]) || 0), 0); m.rate = m.ach > 0 ? Math.round(m.amount / m.ach * 10000) / 100 : null; m.rated = true; }
      t.amount = Number(paid[to]) || 0; t.rate = t.ach > 0 ? Math.round(t.amount / t.ach * 10000) / 100 : null; t.rated = true;
    }
    LAST = { cm, orders: od.orders || [], dayStart, from, to };
    const errs = (od.errors || []).filter(Boolean);
    return { applicable: true, month: m, today: t, monthRate: m.rated ? rateTxt(m.rate, m.manual) : '', todayRate: t.rated ? rateTxt(t.rate) : '', rows: (() => { const dd = dayDetail(cm, from, to), by = {}; dd.forEach((x) => { by[x.day] = x.com; }); return archiveRows(cm, od.orders || [], from, to, dayStart).map((r) => Object.assign(r, { com: by[r.day] })); })(), days: dayDetail(cm, from, to), noRules: !CM.rules.length, note: errs.length ? 'Some orders could not be loaded, so month figures may be incomplete: ' + errs.join(' · ') : '' };
  }
  async function archive(mo) {
    const from = mo + '-01', last = new Date(Number(mo.slice(0, 4)), Number(mo.slice(5, 7)), 0), to = mo + '-' + String(last.getDate()).padStart(2, '0');
    const [cm, od] = await Promise.all([api.get('my.commission', { month: mo }), api.get('shopify.orders', { date_from: from, date_to: to })]);
    return archiveRows(cm, od.orders || [], from, to, LAST ? LAST.dayStart : DEF_START);
  }
  window.MyCommission = { month, archive, ST_TXT, inr };
})();
