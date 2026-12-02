/* wa_round_ui.js — 🔄 7-Day Round page (round7.html). Talks to wa.r7_get / wa.r7_save / wa.r7_count (empmanagment/wa_round.php). Needs WaPanels.util + api.js.
   All customers are cut into parts (who they are) x 7 days (fixed per phone number). The owner puts his own campaign + a time on each part; the module makes
   that campaign every day for today's slice. Nothing is sent from this page: it only saves the choices. */
(function () {
  'use strict';
  if (window.WaRound) return;
  const { esc, fmt, toast, errBox, loading } = WaPanels.util;
  const DAYS = ['', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
  let D = null, E = null, host = null, dirty = false, openG = {};

  const campName = (id) => { const c = (D.camps || []).find((x) => x.id === id); return c ? '#' + c.id + ' ' + c.name : '#' + id + ' (not found)'; };
  const campOpts = () => '<option value="">+ add a campaign…</option>' + (D.camps || []).map((c) => `<option value="${c.id}">#${c.id} ${esc(c.name)}${c.tpl ? ' · ' + esc(c.tpl) : ''} (${esc(c.status)})</option>`).join('');
  const stateText = (t) => {
    if (!t) return '<span style="color:#94a3b8">—</span>';
    if (t.st === 'done') return `<span class="wp-pill ok">made · ${fmt(t.n)} people</span>`;
    if (t.st === 'building') return '<span class="wp-pill">being made…</span>';
    if (t.st === 'empty') return `<span class="wp-pill warn" title="${esc(t.note || '')}">nobody left · new campaign needed</span>`;
    return `<span class="wp-pill bad" title="${esc(t.note || '')}">error: ${esc((t.note || '').slice(0, 60))}</span>`;
  };

  function draw() {
    const part = D.part, segs = D.segs || [], G = D.groups || {};
    const byG = {}; segs.forEach((s) => { (byG[s.group] = byG[s.group] || []).push(s); });
    const onN = segs.filter((s) => E.segs[s.key].on && E.segs[s.key].camps.length).length;
    let todayAll = 0, todayOn = 0; segs.forEach((s) => { const n = s.count ? (s.count.parts[part] || 0) : 0; todayAll += n; if (E.segs[s.key].on && E.segs[s.key].camps.length) todayOn += n; });
    let h = '';
    h += `<div class="r7-top"><div style="flex:1;min-width:240px"><div style="font-size:17px;font-weight:800">🔄 7-Day Round is <span style="color:${E.on ? '#067647' : '#b42318'}">${E.on ? 'ON' : 'OFF'}</span></div>
      <div class="r7-sub">Today is <b>${esc(D.day)}</b> = day <b>${part}</b> of 7. ${D.total === null ? 'Customers are not counted yet (the count runs by itself in a minute or two).' : `<b>${fmt(D.total)}</b> customers in all · <b>${fmt(D.can)}</b> can be messaged · today's slice <b>${fmt(todayAll)}</b>`}</div>
      <div class="r7-sub">Parts with a campaign: <b>${onN}</b> of ${segs.length} · they would message about <b>${fmt(todayOn)}</b> people today${D.counted_at ? ' · counted ' + esc(D.counted_at) : ''}</div></div>
      <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center"><button type="button" class="wp-btn ${E.on ? '' : 'p'}" id="r7On">${E.on ? 'Switch OFF' : 'Switch ON'}</button><button type="button" class="wp-btn" id="r7Count"${D.count_wait ? ' disabled' : ''}>${D.count_wait ? 'Counting…' : 'Count again'}</button></div></div>`;
    if (D.held) h += `<div class="r7-warn">⏸ ${esc(D.held)}</div>`;
    if (D.err) h += `<div class="r7-warn">⚠ ${esc(D.err)}</div>`;
    h += `<label class="r7-chk"><input type="checkbox" id="r7Skip"${E.skip_lineup ? ' checked' : ''}> Leave out people who are in the 60-Day Follow-up right now (they already get their messages there)</label>`;
    h += `<div class="r7-how"><b>How it works:</b> every customer is in ONE part and has ONE fixed day of the week. Put one of your campaigns and a time on a part: every day, 15 minutes before that time, a copy of your campaign is made for that day's slice of the part and sent like any campaign (same message, photo, speed, utility share and rules). In 7 days the whole part has had its turn. Several campaigns on one part take turns week by week. The same message is not sent twice to the same person, so give a part a new campaign when it says "nobody left".</div>`;
    Object.keys(G).forEach((g) => {
      const list = byG[g] || []; if (!list.length) return;
      let tot = 0, tod = 0, on = 0; list.forEach((s) => { if (s.count) { tot += s.count.ok; tod += s.count.parts[part] || 0; } if (E.segs[s.key].on && E.segs[s.key].camps.length) on++; });
      const open = openG[g] !== false;
      h += `<div class="r7-g"><div class="r7-gh" data-g="${g}"><b>${open ? '▾' : '▸'} ${esc(G[g])}</b><span class="r7-n">${fmt(tot)} people · today ${fmt(tod)} · ${on}/${list.length} parts on</span></div>`;
      if (open) {
        if (list.length > 1) h += `<div class="r7-all">Whole group: <select class="r7-gsel" data-g="${g}">${campOpts().replace('+ add a campaign…', 'put this campaign on every part…')}</select> <input type="time" class="r7-gat" data-g="${g}" min="09:00" max="21:59" value="11:00"> <button type="button" class="wp-btn r7-gset" data-g="${g}">Apply to the group</button> <button type="button" class="wp-btn r7-gclr" data-g="${g}">Clear the group</button></div>`;
        h += '<div class="r7-tbl">';
        list.forEach((s) => {
          const c = E.segs[s.key], n = s.count ? s.count.ok : null, t = s.count ? (s.count.parts[part] || 0) : null;
          const week = s.count ? [1, 2, 3, 4, 5, 6, 7].map((d) => `${DAYS[d]} ${fmt(s.count.parts[d] || 0)}`).join(' · ') : '';
          h += `<div class="r7-row${c.on && c.camps.length ? ' on' : ''}"><div class="r7-l"><b>${esc(s.label)}</b><div class="r7-n" title="${esc(week)}">${n === null ? 'not counted yet' : fmt(n) + ' people · today ' + fmt(t)}</div></div>
            <div class="r7-c">${c.camps.map((id) => `<span class="r7-chip">${esc(campName(id))} <a href="#" class="r7-x" data-k="${s.key}" data-id="${id}">✕</a></span>`).join('')}<select class="r7-add" data-k="${s.key}">${campOpts()}</select></div>
            <div class="r7-t"><input type="time" class="r7-at" data-k="${s.key}" min="09:00" max="21:59" value="${esc(c.at)}"><label><input type="checkbox" class="r7-on" data-k="${s.key}"${c.on ? ' checked' : ''}${c.camps.length ? '' : ' disabled'}> on</label></div>
            <div class="r7-s">${stateText(s.today)}</div></div>`;
        });
        h += '</div>';
      }
      h += '</div>';
    });
    h += `<div class="r7-save"><button type="button" class="wp-btn p" id="r7Save"${dirty ? '' : ' disabled'}>${dirty ? 'Save the changes' : 'Saved'}</button><span class="r7-n">Nothing is sent from this page. Saving only stores your choices; campaigns are made only while the Round is ON.</span></div>`;
    h += report();
    host.innerHTML = h; bind();
  }

  function report() {
    const R = D.report || []; if (!R.length) return '<div class="r7-g"><div class="r7-gh"><b>📊 Report</b></div><div class="r7-n" style="padding:10px">No campaign was made by the Round yet.</div></div>';
    const days = {}; R.forEach((r) => { const d = days[r.d] = days[r.d] || { part: r.part, n: 0, sent: 0, del: 0, read: 0, fail: 0, wait: 0, rows: [] }; d.rows.push(r); d.n += r.n; if (r.nums) { d.sent += r.nums.sent; d.del += r.nums.delivered; d.read += r.nums.read; d.fail += r.nums.failed; d.wait += r.nums.queued; } });
    let h = '<div class="r7-g"><div class="r7-gh"><b>📊 Report — day by day (each day = one of the 7 slices)</b></div><div style="overflow:auto"><table class="r7-rep"><tr><th>Date</th><th>Day</th><th>Part</th><th>People</th><th>Sent</th><th>Delivered</th><th>Read</th><th>Failed</th><th>Waiting</th><th>State</th></tr>';
    Object.keys(days).sort().reverse().forEach((k) => {
      const d = days[k];
      h += `<tr class="tot"><td>${esc(k)}</td><td>${DAYS[d.part] || ''} (${d.part}/7)</td><td>All parts (${d.rows.length})</td><td>${fmt(d.n)}</td><td>${fmt(d.sent)}</td><td>${fmt(d.del)}</td><td>${fmt(d.read)}</td><td>${fmt(d.fail)}</td><td>${fmt(d.wait)}</td><td>${d.wait === 0 && d.n > 0 ? '✅ done' : (d.n > 0 ? 'running' : '')}</td></tr>`;
      d.rows.forEach((r) => {
        const n = r.nums || {};
        h += `<tr><td></td><td>${esc(r.at)}</td><td>${esc(r.label)}${r.cid ? ' <span class="r7-n">#' + r.cid + '</span>' : ''}</td><td>${fmt(r.n)}</td><td>${fmt(n.sent)}</td><td>${fmt(n.delivered)}</td><td>${fmt(n.read)}</td><td>${fmt(n.failed)}</td><td>${fmt(n.queued)}</td><td>${r.st === 'done' ? esc(r.camp || 'made') : esc(r.st) + (r.note ? ' · ' + esc(r.note.slice(0, 70)) : '')}</td></tr>`;
      });
    });
    return h + '</table></div><div class="r7-n" style="padding:6px 10px">Failed marketing messages go out again as utility by the usual rescue; replies and orders of these campaigns show on the Campaigns page and in Sales Live like any campaign.</div></div>';
  }

  function bind() {
    const q = (s) => host.querySelector(s), qa = (s) => Array.from(host.querySelectorAll(s)), ch = () => { dirty = true; draw(); };
    q('#r7On').onclick = () => {
      if (!E.on && !confirm('Switch the 7-Day Round ON?\n\nFrom now on, every day, each part that has a campaign and is ticked "on" gets a campaign for today\'s slice at its time. Messages cost money like any campaign.')) return;
      E.on = E.on ? 0 : 1; save();
    };
    q('#r7Count').onclick = () => { api.post('wa.r7_count', {}).then(() => { D.count_wait = true; toast('The count starts within a minute.'); draw(); }).catch((e) => toast(e.message, true)); };
    q('#r7Skip').onchange = (e) => { E.skip_lineup = e.target.checked ? 1 : 0; ch(); };
    q('#r7Save').onclick = save;
    qa('.r7-gh[data-g]').forEach((el) => { el.onclick = () => { openG[el.dataset.g] = openG[el.dataset.g] === false; draw(); }; });
    qa('.r7-add').forEach((el) => { el.onchange = () => { const id = parseInt(el.value, 10), c = E.segs[el.dataset.k]; if (id > 0 && c.camps.indexOf(id) < 0 && c.camps.length < 8) { c.camps.push(id); c.on = 1; } ch(); }; });
    qa('.r7-x').forEach((el) => { el.onclick = (ev) => { ev.preventDefault(); const c = E.segs[el.dataset.k]; c.camps = c.camps.filter((x) => x !== parseInt(el.dataset.id, 10)); if (!c.camps.length) c.on = 0; ch(); }; });
    qa('.r7-at').forEach((el) => { el.onchange = () => { E.segs[el.dataset.k].at = okTime(el.value); ch(); }; });
    qa('.r7-on').forEach((el) => { el.onchange = () => { E.segs[el.dataset.k].on = el.checked ? 1 : 0; ch(); }; });
    qa('.r7-gset').forEach((el) => { el.onclick = () => {
      const g = el.dataset.g, id = parseInt(q('.r7-gsel[data-g="' + g + '"]').value, 10), at = okTime(q('.r7-gat[data-g="' + g + '"]').value); if (!(id > 0)) { toast('Choose a campaign first.', true); return; }
      (D.segs || []).filter((s) => s.group === g).forEach((s) => { const c = E.segs[s.key]; if (c.camps.indexOf(id) < 0 && c.camps.length < 8) c.camps.push(id); c.at = at; c.on = 1; }); ch();
    }; });
    qa('.r7-gclr').forEach((el) => { el.onclick = () => { (D.segs || []).filter((s) => s.group === el.dataset.g).forEach((s) => { E.segs[s.key].camps = []; E.segs[s.key].on = 0; }); ch(); }; });
  }
  const okTime = (v) => { const m = /^(\d{2}):(\d{2})$/.exec(v || ''); if (!m) return '11:00'; const hh = Math.min(21, Math.max(9, parseInt(m[1], 10))); return (hh < 10 ? '0' : '') + hh + ':' + m[2]; };

  function take(d) { D = d; E = { on: d.on, skip_lineup: d.skip_lineup, segs: {} }; (d.segs || []).forEach((s) => { E.segs[s.key] = { on: s.cfg.on, camps: (s.cfg.camps || []).slice(), at: s.cfg.at }; }); dirty = false; }
  function save() {
    const b = host.querySelector('#r7Save'); if (b) b.disabled = true;
    api.post('wa.r7_save', E).then((d) => { take(d); toast('Saved.'); draw(); }).catch((e) => { toast(e.message, true); draw(); });
  }
  function load() {
    return api.get('wa.r7_get', { fresh: 1 }).then((d) => { if (dirty) { D.report = d.report; D.held = d.held; D.err = d.err; D.count_wait = d.count_wait; (d.segs || []).forEach((s) => { const o = (D.segs || []).find((x) => x.key === s.key); if (o) { o.count = s.count; o.today = s.today; } }); D.total = d.total; D.can = d.can; D.counted_at = d.counted_at; } else take(d); draw(); })
      .catch((e) => { if (!D) host.innerHTML = errBox(e.message); });
  }
  window.WaRound = { mount(el) { host = el; host.innerHTML = loading; load(); return load; } };
})();
