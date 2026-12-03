/* wa_round_ui.js — 🔄 7-Day Round page (round7.html). Talks to wa.r7_get / wa.r7_start / wa.r7_save / wa.r7_count (empmanagment/wa_round.php). Needs WaPanels.util + api.js.
   All customers are cut into parts (who they are) x 7 days (fixed per phone number). The page shows, day first, the audience of every part. The owner ticks parts,
   chooses one of his own campaigns and presses Start: one normal campaign is made for "those parts x that day". Nothing runs by itself. */
(function () {
  'use strict';
  if (window.WaRound) return;
  const { esc, fmt, toast, errBox, loading } = WaPanels.util;
  const DAYS = ['', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
  let D = null, host = null, day = 0, picked = {}, camp = 0, openG = {}, showEmpty = false, busy = false;

  const nOf = (s) => (s.count ? (s.count.parts[day] || 0) : 0);
  const campOpts = () => '<option value="">Choose your campaign…</option>' + (D.camps || []).map((c) => `<option value="${c.id}"${c.id === camp ? ' selected' : ''}>#${c.id} ${esc(c.name)}${c.tpl ? ' · ' + esc(c.tpl) : ''} (${esc(c.status)})</option>`).join('');
  const sentOf = (s) => (s.sent && s.sent[day]) ? s.sent[day] : [];
  const sentText = (s) => { const l = sentOf(s); if (!l.length) return '<span style="color:#94a3b8">not sent this week</span>'; const t = l.filter((x) => x.d === D.bizdate); const x = (t.length ? t : l)[0]; return `<span class="wp-pill ${t.length ? 'ok' : ''}">${t.length ? 'sent today' : 'sent ' + esc(x.d.slice(5))} · ${fmt(x.n)} · #${x.cid}</span>`; };

  function draw() {
    const segs = D.segs || [], G = D.groups || {}, byG = {}; segs.forEach((s) => { (byG[s.group] = byG[s.group] || []).push(s); });
    const keys = Object.keys(picked).filter((k) => picked[k]); let pickN = 0; segs.forEach((s) => { if (picked[s.key]) pickN += nOf(s); });
    let h = '';
    h += `<div class="r7-top"><div style="flex:1;min-width:240px"><div style="font-size:17px;font-weight:800">🔄 7-Day Round</div>
      <div class="r7-sub">Sales day <b>${esc(D.day)} ${esc(D.bizdate)}</b> (10 AM to 10 AM) = day <b>${D.part}</b> of 7. ${D.total === null ? 'Customers are not counted yet (the count runs by itself in a minute or two).' : `<b>${fmt(D.total)}</b> customers in all · <b>${fmt(D.can)}</b> can be messaged${D.counted_at ? ' · counted ' + esc(D.counted_at) : ''}`}</div></div>
      <div><button type="button" class="wp-btn" id="r7Count"${D.count_wait ? ' disabled' : ''}>${D.count_wait ? 'Counting…' : 'Count again'}</button></div></div>`;
    h += '<div class="r7-days">' + [1, 2, 3, 4, 5, 6, 7].map((d) => { const done = segs.some((s) => s.sent && s.sent[d] && s.sent[d].length); return `<button type="button" class="r7-day${d === day ? ' sel' : ''}${d === D.part ? ' today' : ''}" data-d="${d}"><b>${DAYS[d]}</b>${d === D.part ? ' <i>today</i>' : ''}<span>${D.days ? fmt(D.days[d] || 0) : '—'}</span>${done ? '<em>✓ sent</em>' : ''}</button>`; }).join('') + '</div>';
    if (day !== D.part) h += `<div class="r7-warn amber">You are looking at <b>${DAYS[day]}</b>, not today's slice (<b>${DAYS[D.part]}</b>). You can still start it, but then those customers get their turn early.</div>`;
    if (D.held) h += `<div class="r7-warn">⏸ ${esc(D.held)} A campaign you start here is still made — you are asked once more before it starts.</div>`;
    const off = (D.rescue || []).filter((x) => !x.on).map((x) => x.name), onR = (D.rescue || []).filter((x) => x.on).map((x) => x.name);
    if (off.length) h += `<div class="r7-warn amber">⚠ Switched OFF right now: <b>${esc(off.join(' · '))}</b>. What is off does not send failed messages again until it is put back.${onR.length ? ' Working now: <b>' + esc(onR.join(' · ')) + '</b>.' : ''}</div>`;
    if (D.err) h += `<div class="r7-warn">⚠ ${esc(D.err)}</div>`;
    const sh = D.short || {}, inL = (sh.active || 0) + (sh.replied || 0), leave = sh.keep === null || sh.keep === undefined ? null : Math.max(0, inL - sh.keep), tot = sh.tot || {};
    h += `<div class="r7-mode${sh.days ? ' on' : ''}"><div style="flex:1;min-width:240px"><b>🖐 2-module mode (this Round + a ${sh.days || 5}-day utility lineup): ${sh.days ? 'ON' : 'off'}</b>
      <div class="r7-n">${sh.days
        ? `Whoever answers us stays ${sh.days} days in the lineup and gets only utility messages there (the offer goes free when he answers); everybody else is in this Round. In the lineup now: <b>${fmt(inL)}</b> people. Left it so far: ${fmt((tot.left || 0) + (tot.left_replied || 0))} · later steps cancelled: ${fmt(tot.cancelled || 0)}${sh.since ? ' · ' + esc(sh.since) : ''}.`
        : `Now the long lineup runs: <b>${fmt(inL)}</b> people are in it and are left out of this Round. ON = whoever answers us stays only 5 days in the lineup and gets only utility messages there (the offer goes free when he answers); everybody else is in this Round.${leave === null ? '' : ` About <b>${fmt(sh.keep)}</b> people (wrote in the last 5 days) stay in the lineup; about <b>${fmt(leave)}</b> leave it and come into the Round.`}`}</div></div>
      <button type="button" class="wp-btn${sh.days ? '' : ' p'}" id="r7Mode">${sh.days ? 'Switch off' : 'Switch ON'}</button></div>`;
    h += `<label class="r7-chk"><input type="checkbox" id="r7Skip"${D.skip_lineup ? ' checked' : ''}> Leave out people who are in the lineup (follow-up) right now — they get their messages there</label>`;
    h += `<div class="r7-how"><b>How it works:</b> every customer is in ONE part and has ONE fixed day of the week, so 7 days = everybody once. Tick the parts, choose one of your campaigns (make it first on the Campaigns page — a draft is enough) and press <b>Start campaign</b>: a copy of your campaign (same message, photo, speed, utility share, rules) goes to the ticked parts of that day. Nothing starts by itself. Failed marketing messages go out again as utility; when such a customer answers, he gets your campaign message itself as the reply.</div>`;
    Object.keys(G).forEach((g) => {
      const all = byG[g] || []; if (!all.length) return; const list = all.filter((s) => showEmpty || nOf(s) > 0); const hid = all.length - list.length;
      let tod = 0, tot = 0, sel = 0; all.forEach((s) => { tod += nOf(s); if (s.count) tot += s.count.ok; if (picked[s.key]) sel++; });
      const open = openG[g] !== false, allSel = list.length > 0 && list.every((s) => picked[s.key]);
      h += `<div class="r7-g"><div class="r7-gh"><label class="r7-gc" title="tick the whole group"><input type="checkbox" class="r7-gall" data-g="${g}"${allSel ? ' checked' : ''}${list.length ? '' : ' disabled'}></label><div class="r7-gt" data-g="${g}"><b>${open ? '▾' : '▸'} ${esc(G[g])}</b><span class="r7-n">${DAYS[day]}: <b>${fmt(tod)}</b> people · all 7 days ${fmt(tot)}${sel ? ' · ' + sel + ' ticked' : ''}</span></div></div>`;
      if (open) {
        list.forEach((s) => {
          const week = s.count ? [1, 2, 3, 4, 5, 6, 7].map((d) => `${DAYS[d]} ${fmt(s.count.parts[d] || 0)}`).join(' · ') : '';
          h += `<label class="r7-row${picked[s.key] ? ' on' : ''}"><input type="checkbox" class="r7-pick" data-k="${s.key}"${picked[s.key] ? ' checked' : ''}><div class="r7-l"><b>${esc(s.label)}</b></div>
            <div class="r7-a" title="${esc(week)}"><b>${s.count ? fmt(nOf(s)) : '—'}</b> <span class="r7-n">${DAYS[day]} · all days ${s.count ? fmt(s.count.ok) : '—'}</span></div><div class="r7-s">${sentText(s)}</div></label>`;
        });
        if (hid > 0) h += `<div class="r7-n" style="padding:6px 12px">${hid} part${hid > 1 ? 's' : ''} with nobody on ${DAYS[day]} ${hid > 1 ? 'are' : 'is'} hidden.</div>`;
      }
      h += '</div>';
    });
    h += `<div style="margin-top:8px"><label class="r7-n"><input type="checkbox" id="r7Empty"${showEmpty ? ' checked' : ''}> show the parts that have nobody on this day too</label></div>`;
    h += `<div class="r7-save"><div class="r7-pk"><b>${keys.length}</b> part${keys.length === 1 ? '' : 's'} ticked · <b>${fmt(pickN)}</b> people · ${DAYS[day]}</div><select id="r7Camp">${campOpts()}</select><button type="button" class="wp-btn p" id="r7Go"${keys.length && camp && !busy ? '' : ' disabled'}>${busy ? 'Making the campaign…' : '▶ Start campaign'}</button></div>`;
    h += report();
    host.innerHTML = h; bind();
  }

  function report() {
    const R = D.report || []; if (!R.length) return '<div class="r7-g"><div class="r7-gh"><div class="r7-gt"><b>📊 Report</b></div></div><div class="r7-n" style="padding:10px">No campaign was started from the Round yet.</div></div>';
    const days = {}; R.forEach((r) => { const d = days[r.d] = days[r.d] || { n: 0, sent: 0, del: 0, read: 0, fail: 0, wait: 0, res: 0, rows: [] }; d.rows.push(r); d.n += r.n; if (r.nums) { d.sent += r.nums.sent; d.del += r.nums.delivered; d.read += r.nums.read; d.fail += r.nums.failed; d.wait += r.nums.queued; d.res += r.nums.rescued || 0; } });
    let h = '<div class="r7-g"><div class="r7-gh"><div class="r7-gt"><b>📊 Report — sales day by sales day</b></div></div><div style="overflow:auto"><table class="r7-rep"><tr><th>Sales day</th><th>Slice</th><th>Parts</th><th>People</th><th>Sent</th><th>Delivered</th><th>Read</th><th>Failed</th><th>Re-sent as utility</th><th>Waiting</th><th>State</th></tr>';
    Object.keys(days).sort().reverse().forEach((k) => {
      const d = days[k];
      h += `<tr class="tot"><td>${esc(k)}</td><td></td><td>All (${d.rows.length} campaign${d.rows.length > 1 ? 's' : ''})</td><td>${fmt(d.n)}</td><td>${fmt(d.sent)}</td><td>${fmt(d.del)}</td><td>${fmt(d.read)}</td><td>${fmt(d.fail)}</td><td>${fmt(d.res)}</td><td>${fmt(d.wait)}</td><td>${d.wait === 0 && d.n > 0 ? '✅ done' : (d.n > 0 ? 'running' : '')}</td></tr>`;
      d.rows.forEach((r) => {
        const n = r.nums || {};
        h += `<tr><td class="r7-n">${esc(r.at)}</td><td>${DAYS[r.part] || ''}</td><td>${esc(r.label)}${r.cid ? ' <span class="r7-n">#' + r.cid + '</span>' : ''}</td><td>${fmt(r.n)}</td><td>${fmt(n.sent)}</td><td>${fmt(n.delivered)}</td><td>${fmt(n.read)}</td><td>${fmt(n.failed)}</td><td>${fmt(n.rescued)}</td><td>${fmt(n.queued)}</td><td>${r.st === 'done' ? esc(r.camp || 'started') : esc(r.st) + (r.note ? ' · ' + esc(r.note.slice(0, 70)) : '')}</td></tr>`;
      });
    });
    return h + '</table></div><div class="r7-n" style="padding:6px 10px">Replies and orders of these campaigns show on the Campaigns page and in Sales Live (line "7-Day Round") like any campaign.</div></div>';
  }

  function bind() {
    const q = (s) => host.querySelector(s), qa = (s) => Array.from(host.querySelectorAll(s));
    q('#r7Count').onclick = () => { api.post('wa.r7_count', {}).then(() => { D.count_wait = true; toast('The count starts within a minute.'); draw(); }).catch((e) => toast(e.message, true)); };
    q('#r7Skip').onchange = (e) => { api.post('wa.r7_save', { skip_lineup: e.target.checked ? 1 : 0 }).then((d) => { D = d; toast('Saved.'); draw(); }).catch((er) => toast(er.message, true)); };
    q('#r7Mode').onclick = () => {
      const on = !(D.short && D.short.days);
      if (!confirm(on ? 'Switch the 2-module mode ON?\n\n- The lineup becomes 5 days of UTILITY messages only (no paid price message).\n- Everybody who is past day 5 leaves the lineup and is in this Round from tomorrow.\n- Whoever wrote to us in the last 5 days is not in the Round.\n\nThe steps that are cancelled do not come back when you switch it off.' : 'Switch the 2-module mode OFF?\n\nThe long lineup runs again for people who come in from now. The steps that were cancelled do not come back.')) return;
      api.post('wa.r7_mode', { on: on ? 1 : 0, sure: 1 }).then((d) => { D = d; toast(on ? '2-module mode is ON. The numbers are counted again in a few minutes.' : '2-module mode is off.'); draw(); }).catch((e) => toast(e.message, true));
    };
    q('#r7Empty').onchange = (e) => { showEmpty = e.target.checked; draw(); };
    q('#r7Camp').onchange = (e) => { camp = parseInt(e.target.value, 10) || 0; draw(); };
    q('#r7Go').onclick = () => start({});
    qa('.r7-day').forEach((el) => { el.onclick = () => { day = parseInt(el.dataset.d, 10); picked = {}; draw(); }; });
    qa('.r7-gt[data-g]').forEach((el) => { el.onclick = () => { openG[el.dataset.g] = openG[el.dataset.g] === false; draw(); }; });
    qa('.r7-pick').forEach((el) => { el.onchange = () => { picked[el.dataset.k] = el.checked; draw(); }; });
    qa('.r7-gall').forEach((el) => { el.onchange = () => { (D.segs || []).filter((s) => s.group === el.dataset.g && (showEmpty || nOf(s) > 0)).forEach((s) => { picked[s.key] = el.checked; }); draw(); }; });
  }

  function start(extra) {
    const keys = Object.keys(picked).filter((k) => picked[k]); if (!keys.length || !camp || busy) return;
    const c = (D.camps || []).find((x) => x.id === camp); let n = 0; (D.segs || []).forEach((s) => { if (picked[s.key]) n += nOf(s); });
    if (!extra.again && !extra.force && !confirm(`Start a campaign now?\n\nCampaign: #${camp} ${c ? c.name : ''}\nParts: ${keys.length}\nDay: ${DAYS[day]}\nPeople: about ${fmt(n)}\n\nIt starts sending at once and costs money like any campaign.`)) return;
    busy = true; draw();
    api.post('wa.r7_start', Object.assign({ segs: keys, camp, day }, extra)).then((d) => {
      busy = false; const m = d.made || {}; D = d; picked = {};
      toast(m.st === 'done' ? `Started: campaign #${m.cid} for ${fmt(m.n)} people.` : 'Nobody left to message: ' + (m.note || ''), m.st !== 'done'); draw();
    }).catch((e) => {
      busy = false; const need = e && e.data && e.data.need;
      if (need === 'again' && confirm(e.message + '\n\nSend to them again in the same sales day?')) return start(Object.assign({}, extra, { again: 1 }));
      if (need === 'force' && confirm(e.message + '\n\nStart this campaign anyway?')) return start(Object.assign({}, extra, { force: 1 }));
      if (!need) toast(e.message, true); draw();
    });
  }
  function load() {
    if (busy) return Promise.resolve();
    return api.get('wa.r7_get', { fresh: 1 }).then((d) => { D = d; if (!day) day = d.part; draw(); }).catch((e) => { if (!D) host.innerHTML = errBox(e.message); });
  }
  window.WaRound = { mount(el) { host = el; host.innerHTML = loading; load(); return load; } };
})();
