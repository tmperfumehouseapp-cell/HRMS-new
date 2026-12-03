/* ↩ Return & Exchange orders (4P) — the box under the barcode generator on the SKU sheet page (owner, 3 Dec).
 * The orders of the 4P panel (MySales 4P) by date: pick From / To, see them, and download one Excel sheet titled "Return & Exchange Orders".
 * The dates start on the day picked at the top of the page (the page calls SkuRX.day(day) when its sheet is drawn). Read-only: nothing is changed in the panel. */
(function () {
  const box = document.getElementById('rxBox'); if (!box || typeof api === 'undefined') return;
  const $ = (id) => document.getElementById(id);
  const E = (t) => String(t == null ? '' : t).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const dmy = (d) => String(d || '').split('-').reverse().join('-'), inr = (n) => '₹' + Number(n || 0).toLocaleString('en-IN');
  const PAY = { paid: 'Prepaid', cod: 'COD', partially_paid: 'Part paid' };
  let R = null, seq = 0, lastTop = '';
  box.innerHTML = '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap"><b>↩ Return &amp; Exchange orders</b><span style="font-size:12px;color:var(--muted)">4P panel · by date</span></div>'
    + '<div style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;margin:8px 0;font-size:12px"><label>From<br><input type="date" id="rxF"></label><label>To<br><input type="date" id="rxT"></label>'
    + '<button type="button" class="btn" id="rxGo" style="background:#fff;color:#111;border:1px solid var(--line)">Show</button><span style="flex:1"></span>'
    + '<button type="button" class="btn" id="rxXl" style="background:#15803d;border-color:#15803d" disabled>⬇ Export Excel</button></div><div id="rxOut" style="font-size:13px"></div>';
  async function load() {
    const f = $('rxF').value, t = $('rxT').value; if (!f) return; const my = ++seq; $('rxXl').disabled = true; $('rxOut').textContent = 'Reading the 4P orders…';
    try {
      const r = await api.get('sku.rx4p', { from: f, to: t && t >= f ? t : f }); if (my !== seq) return; R = r;
      const head = '<div style="margin-bottom:8px;font-size:14px"><b>' + r.count + ' order' + (r.count === 1 ? '' : 's') + '</b> · ' + r.pieces + ' pieces · ' + inr(r.amount) + ' · ' + E(dmy(r.from)) + (r.to !== r.from ? ' → ' + E(dmy(r.to)) : '') + '</div>';
      $('rxOut').innerHTML = head + (r.rows.length ? '<div style="max-height:340px;overflow:auto"><table class="sk" style="width:100%;min-width:720px"><thead><tr><th style="text-align:left">Order</th><th>Date</th><th style="text-align:left">Customer</th><th>Mobile</th><th style="text-align:left">Address</th><th>Qty</th><th>Amount</th><th>Payment</th><th>Status</th></tr></thead><tbody>'
        + r.rows.map((x) => '<tr><td style="text-align:left"><b>' + E(x.order) + '</b></td><td>' + E(dmy(x.date)) + (x.time ? '<br><small>' + E(x.time) + '</small>' : '') + '</td><td style="text-align:left">' + E(x.customer) + '</td><td>' + E(x.phone) + '</td><td style="text-align:left;white-space:normal;min-width:180px;font-size:12px">' + E(x.address || '—') + '</td><td>' + x.qty + '</td><td>' + inr(x.total) + '</td><td>' + E(PAY[x.payment] || x.payment) + '</td><td>' + E(x.status) + '</td></tr>').join('') + '</tbody></table></div>' : '<div>No 4P order on ' + (r.to !== r.from ? 'these dates' : 'this date') + '.</div>');
      { const dg = r.cols || {}, miss = Number(dg.without_address || 0), emp = Number(dg.person_found_but_address_empty || 0);
        if (r.rows.length && miss > 0 && emp >= miss) $('rxOut').insertAdjacentHTML('beforeend', '<div style="margin-top:8px;font-size:12px;border:1px solid #fed7aa;background:#fff7ed;color:#9a3412;border-radius:9px;padding:8px 10px"><b>' + miss + ' of ' + r.rows.length + ' orders have no address:</b> the customer is in the panel, but the address box of that customer is empty there.</div>');
        else if (r.rows.length && miss > 0) {
        $('rxOut').insertAdjacentHTML('beforeend', '<div style="margin-top:8px;font-size:12px;border:1px solid #fed7aa;background:#fff7ed;color:#9a3412;border-radius:9px;padding:8px 10px"><b>' + miss + ' of ' + r.rows.length + ' orders have no address.</b> The HRMS is now checking where the panel keeps one of them. When the text below is ready, press <b>Copy for Claude</b> and paste it to Claude.<div style="margin-top:6px"><button type="button" class="btn" id="rxDc" style="background:#9a3412;border-color:#9a3412" disabled>Checking… (up to 90 seconds)</button></div><textarea id="rxDt" readonly rows="6" style="width:100%;box-sizing:border-box;margin-top:6px;font:11px monospace"></textarea></div>');
        const first = (r.rows.find((x) => !x.address) || {}).order || '', txt = $('rxDt'), bt = $('rxDc'); let pack = { note: dg };
        const done = () => { txt.value = JSON.stringify(pack); bt.disabled = false; bt.textContent = '📋 Copy for Claude'; };
        bt.onclick = async () => { try { await navigator.clipboard.writeText(txt.value); bt.textContent = '✓ Copied — paste it to Claude'; } catch (e) { txt.select(); try { document.execCommand('copy'); bt.textContent = '✓ Copied — paste it to Claude'; } catch (e2) { bt.textContent = 'Select the text below and copy it'; } } };
        const oid = String(first).replace(/^#/, ''), HINT = { '4P_175835': 'Shubham Rajput', '4P_175831': 'Chavda yagnik' };      // the names the panel shows for these orders (owner's photos, 3 Dec): searched as well
        if (first) api.get('sku.rx4p_probe', { order: oid, extra: HINT[oid] || '' }).then((p) => { if (my !== seq) return; pack.check = p; done(); }).catch((e) => { if (my !== seq) return; pack.check_error = e.message; done(); }); else done();
      } }
      if (r.addr_how) $('rxOut').insertAdjacentHTML('beforeend', '<div style="margin-top:6px;font-size:11px;color:var(--muted)">Address read from: ' + E(r.addr_how) + '</div>');
      $('rxXl').disabled = !r.rows.length;
    } catch (e) { if (my === seq) { R = null; $('rxOut').innerHTML = '<span style="color:#b91c1c">' + E(e.message) + '</span>'; } }
  }
  // 🔎 one order searched in every table of the 4P panel: shows WHERE its name / address is kept, as text to copy and send to Claude
  box.insertAdjacentHTML('beforeend', '<details style="margin-top:10px;font-size:12px"><summary style="cursor:pointer;font-weight:700">🔎 Address missing? Find where the panel keeps one order</summary><div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;margin-top:6px"><input id="rxPi" placeholder="Order id, e.g. 4P_175835" style="flex:1;min-width:170px"><button type="button" class="btn" id="rxPg" style="background:#fff;color:#111;border:1px solid var(--line)">Find</button><button type="button" class="btn" id="rxPc" style="background:#fff;color:#111;border:1px solid var(--line)" disabled>Copy</button></div><textarea id="rxPo" readonly rows="8" style="width:100%;box-sizing:border-box;margin-top:6px;font:11px monospace" placeholder="The result comes here. Press Copy and paste it to Claude."></textarea></details>');
  $('rxPg').onclick = async function () { const v = $('rxPi').value.trim(); if (!v) return; this.disabled = true; $('rxPo').value = 'Searching every table of the panel… this can take up to a minute.';
    try { const pr = v.split(','), r = await api.get('sku.rx4p_probe', { order: pr[0].trim(), extra: pr.slice(1).join(',').trim() }); $('rxPo').value = JSON.stringify(r); $('rxPc').disabled = false; } catch (e) { $('rxPo').value = 'Error: ' + e.message; }
    this.disabled = false; };
  $('rxPc').onclick = async function () { const t = $('rxPo'); try { await navigator.clipboard.writeText(t.value); this.textContent = '✓ Copied'; } catch (e) { t.select(); try { document.execCommand('copy'); this.textContent = '✓ Copied'; } catch (e2) { } } setTimeout(() => { this.textContent = 'Copy'; }, 2000); };
  $('rxGo').onclick = load;
  $('rxF').onchange = () => { if ($('rxT').value < $('rxF').value) $('rxT').value = $('rxF').value; load(); };
  $('rxT').onchange = load;
  /* ⬇ one sheet: a title line "Return & Exchange Orders", the dates, then every order of the dates */
  $('rxXl').onclick = async function () {
    if (!R || !R.rows.length) return; const b = this, old = b.textContent; b.disabled = true; b.textContent = 'Making the file…';
    try {
      await lib('assets/js/exceljs.min.js?v=440', () => !!window.ExcelJS);
      const wb = new ExcelJS.Workbook(), ws = wb.addWorksheet('Return & Exchange'), H = ['Sr', 'Order', 'Date', 'Time', 'Customer', 'Mobile', 'Address', 'Qty', 'Amount (Rs)', 'Payment', 'Prepaid (Rs)', 'COD (Rs)', 'Status', 'Salesperson'];
      ws.mergeCells(1, 1, 1, H.length); const t1 = ws.getCell(1, 1); t1.value = 'Return & Exchange Orders'; t1.font = { bold: true, size: 16 }; t1.alignment = { horizontal: 'center' };
      ws.mergeCells(2, 1, 2, H.length); const t2 = ws.getCell(2, 1); t2.value = '4P panel · ' + dmy(R.from) + (R.to !== R.from ? ' to ' + dmy(R.to) : '') + ' · ' + R.count + ' orders · ' + R.pieces + ' pieces · Rs ' + Number(R.amount).toLocaleString('en-IN'); t2.alignment = { horizontal: 'center' };
      const h = ws.addRow(H); h.eachCell((c) => { c.font = { bold: true, color: { argb: 'FFFFFFFF' } }; c.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FF1F4E78' } }; });
      R.rows.forEach((x, i) => ws.addRow([i + 1, x.order, dmy(x.date), x.time, x.customer, x.phone, x.address || '', x.qty, x.total, PAY[x.payment] || x.payment, x.payment === 'paid' ? x.total : (x.paid == null ? (x.payment === 'cod' ? 0 : '') : x.paid), x.payment === 'cod' ? x.total : (x.cod == null ? (x.payment === 'paid' ? 0 : '') : x.cod), x.status, x.salesman]));
      const n = R.rows.length + 3, tr = ws.addRow(['', 'TOTAL', '', '', '', '', '', { formula: 'SUM(H4:H' + n + ')', result: R.pieces }, { formula: 'SUM(I4:I' + n + ')', result: R.amount }]); tr.font = { bold: true };
      [6, 14, 12, 8, 26, 14, 48, 7, 13, 11, 12, 11, 13, 18].forEach((w, i) => { ws.getColumn(i + 1).width = w; }); ws.views = [{ state: 'frozen', ySplit: 3 }];
      const buf = await wb.xlsx.writeBuffer(), a = document.createElement('a');
      a.href = URL.createObjectURL(new Blob([buf], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' })); a.download = 'return_exchange_orders_' + R.from + (R.to !== R.from ? '_to_' + R.to : '') + '.xlsx'; document.body.appendChild(a); a.click(); a.remove();
    } catch (e) { alert(e.message); }
    b.disabled = false; b.textContent = old;
  };
  // a NEW day picked at the top becomes the day shown here; a Refresh of the same day leaves the dates picked in this box alone
  window.SkuRX = { day: function (d) { if (!d || (d === lastTop && $('rxF').value)) return; lastTop = d; $('rxF').value = d; $('rxT').value = d; load(); } };
  // the sheet may have been drawn before this file arrived: start from the day it shows
  try { const d0 = (typeof D !== 'undefined' && D && D.day) || ($('dDay') && $('dDay').value) || ''; if (d0) window.SkuRX.day(d0); } catch (e) { }
})();
