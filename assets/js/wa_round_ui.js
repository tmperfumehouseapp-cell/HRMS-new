/* wa_round_ui.js — 🔄 7-Day Round page (round7.html). Talks to wa.r7_get / wa.r7_start / wa.r7_save / wa.r7_count (empmanagment/wa_round.php). Needs WaPanels.util + api.js.
   All customers are cut into parts (who they are) x 7 days (fixed per phone number). The page shows, day first, the audience of every part. The owner ticks parts,
   chooses one of his own campaigns and presses Start: one normal campaign is made for "those parts x that day". Nothing runs by itself. */
(function () {
  'use strict';
  if (window.WaRound) return;
  const { esc, fmt, toast, errBox, loading } = WaPanels.util;
  const DAYS = ['', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
  let D = null, host = null, side = null, day = 0, campOf = {}, openG = {}, showEmpty = false, busy = false;

  const nOf = (s) => (s.count ? (s.count.parts[day] || 0) : 0);
  // the campaign list of ONE part (or of a whole group): 📷 = the message has a photo, 🎬 = a video
  const campOpts = (cur, first) => `<option value="">${first}</option>` + (D.camps || []).map((c) => `<option value="${c.id}"${c.id === cur ? ' selected' : ''}>${c.media === 'image' ? '📷 ' : c.media === 'video' ? '🎬 ' : ''}#${c.id} ${esc(c.name)}${c.tpl ? ' · ' + esc(c.tpl) : ''} (${esc(c.status)})</option>`).join('');
  const chosen = () => (D.segs || []).filter((s) => campOf[s.key] && nOf(s) > 0);
  const sentOf = (s) => (s.sent && s.sent[day]) ? s.sent[day] : [];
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
  function draw() {
    const segs = D.segs || [], G = D.groups || {}, byG = {}; segs.forEach((s) => { (byG[s.group] = byG[s.group] || []).push(s); });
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
    h += `<label class="r7-chk"><input type="checkbox" id="r7Skip"${D.skip_lineup ? ' checked' : ''}> Leave out people who are in the lineup (follow-up) right now — they get their messages there</label>`;
    h += `<div class="r7-how"><b>How it works:</b> every customer is in ONE part and has ONE fixed day of the week, so 7 days = everybody once. <b>1.</b> Make your campaigns on the Campaigns page (a draft is enough; 📷 = with a photo). <b>2.</b> Here, choose a campaign beside each part you want to send to (or one for a whole group, in the group's line). <b>3.</b> Press <b>Start all</b> at the bottom: a copy of each campaign (same message, photo, speed, utility share, rules) goes to its parts of that day. Nothing starts by itself. Failed marketing messages go out again as utility; when such a customer answers, he gets your campaign message itself as the reply.</div>`;
    Object.keys(G).forEach((g) => {
      const all = byG[g] || []; if (!all.length) return; const list = all.filter((s) => showEmpty || nOf(s) > 0); const hid = all.length - list.length;
      let tod = 0, tot = 0, sel = 0; all.forEach((s) => { tod += nOf(s); if (s.count) tot += s.count.ok; if (campOf[s.key] && nOf(s) > 0) sel++; });
      const open = openG[g] !== false, live = all.filter((s) => nOf(s) > 0), one = live.length && live.every((s) => campOf[s.key] === campOf[live[0].key]) ? (campOf[live[0].key] || 0) : 0;
      h += `<div class="r7-g"><div class="r7-gh"><div class="r7-gt" data-g="${g}"><b>${open ? '▾' : '▸'} ${esc(G[g])}</b><span class="r7-n">${DAYS[day]}: <b>${fmt(tod)}</b> people · all 7 days ${fmt(tot)}${sel ? ' · <b style="color:#067647">' + sel + ' with a campaign</b>' : ''}</span></div><select class="r7-gsel" data-g="${g}" title="One campaign for every part of this group"${live.length ? '' : ' disabled'}>${campOpts(one, 'Whole group: choose…')}</select></div>`;
      if (open) {
        list.forEach((s) => {
          const week = s.count ? [1, 2, 3, 4, 5, 6, 7].map((d) => `${DAYS[d]} ${fmt(s.count.parts[d] || 0)}`).join(' · ') : '';
          h += `<div class="r7-row${campOf[s.key] ? ' on' : ''}"><div class="r7-l"><b>${esc(s.label)}</b></div>
            <div class="r7-a" title="${esc(week)}"><b>${s.count ? fmt(nOf(s)) : '—'}</b> <span class="r7-n">${DAYS[day]} · all days ${s.count ? fmt(s.count.ok) : '—'}</span></div><div class="r7-s">${sentText(s)}</div>
            <select class="r7-sel" data-k="${s.key}"${nOf(s) > 0 ? '' : ' disabled'}>${campOpts(campOf[s.key] || 0, 'No campaign')}</select></div>`;
        });
        if (hid > 0) h += `<div class="r7-n" style="padding:6px 12px">${hid} part${hid > 1 ? 's' : ''} with nobody on ${DAYS[day]} ${hid > 1 ? 'are' : 'is'} hidden.</div>`;
      }
      h += '</div>';
    });
    h += `<div style="margin-top:8px"><label class="r7-n"><input type="checkbox" id="r7Empty"${showEmpty ? ' checked' : ''}> show the parts that have nobody on this day too</label></div>`;
    const ch = chosen(), nCamp = new Set(ch.map((x) => campOf[x.key])).size; let chN = 0; ch.forEach((x) => { chN += nOf(x); });
    h += `<div class="r7-save"><div class="r7-pk" style="flex:1;min-width:220px"><b>${ch.length}</b> part${ch.length === 1 ? '' : 's'} with a campaign · <b>${fmt(chN)}</b> people · ${DAYS[day]}${nCamp > 1 ? ' · ' + nCamp + ' different campaigns' : ''}</div><a href="whatsapp.html#campaigns" data-wa="campaigns" class="r7-new" title="Make a new campaign on the Campaigns page (a draft is enough), then come back and choose it here">＋ New campaign</a>${ch.length ? '<button type="button" class="wp-btn" id="r7Clear">Clear</button>' : ''}<button type="button" class="wp-btn p" id="r7Go"${ch.length && !busy ? '' : ' disabled'}>${busy ? esc(busy) : '▶ Start all' + (ch.length ? ' (' + ch.length + ')' : '')}</button></div>`;
    h += report();
    if (side) { side.innerHTML = lineBox(); waLinks(side); } else h += '<div style="margin-top:12px">' + lineBox() + '</div>';
    host.innerHTML = h; waLinks(host); bind();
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
    const md = (side || host).querySelector('#r7Mode') || q('#r7Mode'); if (md) md.onclick = (ev) => { ev.preventDefault();
      const on = !(D.short && D.short.days);
      if (!confirm(on ? 'Switch the 2-module mode ON?\n\n- The lineup becomes 5 days of UTILITY messages only (no paid price message).\n- Everybody who is past day 5 leaves the lineup and is in this Round from tomorrow.\n- Whoever wrote to us in the last 5 days is not in the Round.\n\nThe steps that are cancelled do not come back when you switch it off.' : 'Switch the 2-module mode OFF?\n\nThe long lineup runs again for people who come in from now. The steps that were cancelled do not come back.')) return;
      api.post('wa.r7_mode', { on: on ? 1 : 0, sure: 1 }).then((d) => { D = d; toast(on ? '2-module mode is ON. The numbers are counted again in a few minutes.' : '2-module mode is off.'); draw(); }).catch((e) => toast(e.message, true));
    };
    q('#r7Empty').onchange = (e) => { showEmpty = e.target.checked; draw(); };
    q('#r7Go').onclick = () => startAll();
    const cl = q('#r7Clear'); if (cl) cl.onclick = () => { campOf = {}; draw(); };
    qa('.r7-sel').forEach((el) => { el.onchange = () => { const v = parseInt(el.value, 10) || 0; if (v) campOf[el.dataset.k] = v; else delete campOf[el.dataset.k]; draw(); }; });
    qa('.r7-gsel').forEach((el) => { el.onchange = () => { const v = parseInt(el.value, 10) || 0; (D.segs || []).filter((s) => s.group === el.dataset.g && nOf(s) > 0).forEach((s) => { if (v) campOf[s.key] = v; else delete campOf[s.key]; }); draw(); }; });
    qa('.r7-day').forEach((el) => { el.onclick = () => { day = parseInt(el.dataset.d, 10); campOf = {}; draw(); }; });   // another day = other people: the choices start empty
    qa('.r7-gt[data-g]').forEach((el) => { el.onclick = () => { openG[el.dataset.g] = openG[el.dataset.g] === false; draw(); }; });
  }

  // ▶ Start all: one campaign is made per chosen campaign (its parts of this day together), one after the other
  function startAll() {
    const ch = chosen(); if (!ch.length || busy) return;
    const by = {}; ch.forEach((s) => { const c = campOf[s.key]; (by[c] = by[c] || { camp: c, keys: [], n: 0 }).keys.push(s.key); by[c].n += nOf(s); });
    const jobs = Object.values(by), nm = (id) => { const c = (D.camps || []).find((x) => x.id === id); return '#' + id + (c ? ' ' + c.name : ''); }; let all = 0; jobs.forEach((j) => { all += j.n; });
    if (!confirm(`Start ${jobs.length} campaign${jobs.length > 1 ? 's' : ''} now?\n\nDay: ${DAYS[day]}\n` + jobs.map((j) => `• ${nm(j.camp)} → ${j.keys.length} part${j.keys.length > 1 ? 's' : ''}, about ${fmt(j.n)} people`).join('\n') + `\n\nAll together about ${fmt(all)} people. They start sending at once and cost money like any campaign.`)) return;
    const res = { ok: 0, n: 0, bad: [] }; let force = 0, i = 0;
    const one = (j, extra) => api.post('wa.r7_start', Object.assign({ segs: j.keys, camp: j.camp, day }, force ? { force: 1 } : {}, extra)).then((d) => {
      const m = d.made || {}; D = d; if (m.st === 'done') { res.ok++; res.n += m.n || 0; j.keys.forEach((k) => { delete campOf[k]; }); } else res.bad.push(nm(j.camp) + ': nobody left to message' + (m.note ? ' (' + m.note + ')' : ''));
    }).catch((e) => {
      const need = e && e.data && e.data.need;
      if (need === 'again' && confirm(nm(j.camp) + '\n\n' + e.message + '\n\nSend to them again in the same sales day?')) return one(j, Object.assign({}, extra, { again: 1 }));
      if (need === 'force' && confirm(e.message + '\n\nStart ' + (jobs.length > 1 ? 'these campaigns' : 'this campaign') + ' anyway?')) { force = 1; return one(j, extra); }
      res.bad.push(nm(j.camp) + ': ' + (need ? 'not started' : e.message));
    });
    const next = () => {
      if (i >= jobs.length) { busy = false; toast(res.ok ? `Started ${res.ok} campaign${res.ok > 1 ? 's' : ''} for ${fmt(res.n)} people.` + (res.bad.length ? ' Not started: ' + res.bad.join(' · ') : '') : 'Nothing started. ' + res.bad.join(' · '), !res.ok || res.bad.length > 0); draw(); return; }
      busy = `Starting ${i + 1} of ${jobs.length}…`; draw(); const j = jobs[i++]; one(j, {}).then(next);
    };
    next();
  }
  function load() {
    if (busy || (D && document.activeElement && document.activeElement.tagName === 'SELECT' && host.contains(document.activeElement))) return Promise.resolve();   // a list that is open is not redrawn under the finger
    return api.get('wa.r7_get', { fresh: 1 }).then((d) => { D = d; if (!day) day = d.part; draw(); }).catch((e) => { if (!D) host.innerHTML = errBox(e.message); });
  }
  window.WaRound = { mount(el, sideEl) { host = el; side = sideEl || null; host.innerHTML = loading; load(); return load; } };
})();
