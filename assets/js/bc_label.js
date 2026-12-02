/* 🏷 ONE barcode label design for every label we print (owner, 1 Dec): Sales → SKU sheet labels, Shop wholesale → Barcodes, …
 * BCLabel.node(l, size, opts) → a <div> sized in mm (the same node on the screen and in the print / PDF).
 *   l    = {code, name, size ('50 ml' | 'Shower Gel' | …), kind ('bottle' | 'chain'), batch, mfg 'Y-m-d', exp 'Y-m-d', mrp}
 *   size = 'in24' (2 × 4 inch) | 'cm24' (2 × 4 cm) | 'st' (31 × 21 mm, the Store label)
 *   opts = {mfg: 1, exp: 1, bat: 1}  which lines are printed
 * BCLabel.print(list, size, opts, title) opens the print window: one label a page, exactly the sticker size.
 * Moved here unchanged from assets/js/sku_barcode.js, so the Sales labels and the Shop wholesale labels can never look different. Needs jsbarcode.code128.min.js. */
(function () {
  const E = (t) => String(t == null ? '' : t).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const DIM = { in24: [101.6, 50.8, '2 × 4 inch'], cm24: [40, 20, '2 × 4 cm'], st: [31, 21, '31 × 21 mm (Store label)'] };
  const dShort = (s) => { const p = String(s || '').split('-'); return p.length === 3 ? p[2] + '/' + p[1] + '/' + p[0].slice(2) : ''; };
  // type sizes (pt) and the bar height (mm) of each sticker size, chosen so every line is readable when printed — a small sticker is NOT a shrunk big one
  const SPEC = { in24: { px: 3.5, py: 2, name: 20, l2: 16, bar: 17, num: 12, bot: 11, wide: 1, zoom: 1 }, cm24: { px: 1.5, py: 0.8, name: 7.6, l2: 6.6, bar: 6.4, num: 5.6, bot: 5.8, zoom: 2.3 }, st: { px: 1.4, py: 0.7, name: 6.6, l2: 6, bar: 7.6, num: 5.8, bot: 5.3, zoom: 2.5 } };
  /** Every label (owner, 1 Dec): the FULL name is printed, never cut with "…". It is measured in the browser: one line at the big size, else two lines, else three lines at a smaller type.
   *  Returns {pt, lines}. nameW = the width in mm, big = the type size (pt) of a one-line name on this sticker. */
  function fitName(name, nameW, big) {
    // the measure is 3% narrower than the real room: the screen preview has a 1px border, and no browser may wrap one word more than the measure did
    const m = document.createElement('div'); m.style.cssText = 'position:absolute;visibility:hidden;left:-9999px;top:0;font-family:Arial,Helvetica,sans-serif;font-weight:800;line-height:1.1;overflow-wrap:break-word;width:' + (nameW * 0.97).toFixed(2) + 'mm'; m.textContent = name; document.body.appendChild(m);
    let res = null;
    for (const t of [[1, big, big * 0.82], [2, big * 0.87, big * 0.7], [3, big * 0.68, big * 0.6]]) {
      for (let f = t[1]; f >= t[2] - 0.001; f -= 0.2) { m.style.fontSize = f + 'pt'; if (Math.round(m.scrollHeight / (f * 1.1 * 1.3333)) <= t[0]) { res = { pt: f, lines: t[0] }; break; } }
      if (res) break;
    }
    m.remove(); return res || { pt: big * 0.6, lines: 3 };
  }
  /** one label as an element sized in mm (the same node is used on the screen and in the PDF) */
  function labelNode(l, size, O) {
    O = Object.assign({ mfg: 1, exp: 1, bat: 1 }, O || {}); size = DIM[size] ? size : 'in24'; O.size = size;
    const W = DIM[O.size][0], H = DIM[O.size][1], S = SPEC[O.size], d = document.createElement('div');
    d.style.cssText = 'width:' + W + 'mm;height:' + H + 'mm;box-sizing:border-box;padding:' + S.py + 'mm ' + S.px + 'mm;background:#fff;color:#000;font-family:Arial,Helvetica,sans-serif;display:flex;flex-direction:column;justify-content:space-between;overflow:hidden';
    const nm = String(l.name || ''), isCh = l.kind === 'chain', fn = fitName(nm, W - 2 * S.px, S.name);
    const fs = fn.pt;      // every label (bottle and chain, owner 1 Dec): the FULL name — as big as fits on ONE line, else on 2-3 lines (fitName); never cut with "…"
    const isMl = /^\d+\s*ml$/i.test(String(l.size || '')), sz = isMl ? String(l.size) : '', typ = isMl ? 'Perfume' : String(l.size || ''), bat = O.bat ? String(l.batch || '') : '';      // owner, 28 Nov: no price on the label; the product type (Perfume / Shower Gel / Solid Perfume / Attar / Chain) is printed
    const mfg = O.mfg ? (l.kind === 'chain' ? 'PKD ' : 'MFG ') + dShort(l.mfg) : '', exp = O.exp && l.kind !== 'chain' ? 'EXP ' + dShort(l.exp) : '';
    const row = (cells, pt) => '<div style="display:flex;justify-content:space-between;gap:1.5mm;font-weight:800;font-size:' + pt + 'pt;line-height:1.15;white-space:nowrap">' + cells.map((c) => '<span>' + E(c) + '</span>').join('') + '</div>';
    const top = document.createElement('div');
    // big sticker: size and MRP large under the name, then batch · MFG · EXP in one clear line at the bottom. Small stickers: the batch sits beside the size, the dates have the bottom line to themselves.
    const price = isCh && Number(l.mrp) > 0 ? '₹' + Number(l.mrp).toLocaleString('en-IN') : '';      // owner, 1 Dec: a chain label shows its price (the price of the chain report, saved with the label); bottles still have no price
    const MMPT = 0.3528, nameH = fn.lines * fs * 1.1 * MMPT, rowH = S.l2 * (price ? 1.27 : 1) * 1.15 * MMPT, numH = S.num * 1.1 * MMPT, botH = S.bot * 1.15 * MMPT;
    const barH = Math.max(S.bar * 0.5, Math.min(S.bar, H - 2 * S.py - nameH - rowH - numH - botH - 0.4));      // a name on 2-3 lines takes the height it needs from the bars (never more than there is room for), so the bottom line is never cut or touched
    const priceRow = '<div style="display:flex;justify-content:space-between;align-items:baseline;gap:1.5mm;font-weight:800;font-size:' + S.l2 + 'pt;line-height:1.15;white-space:nowrap"><span>' + E(typ) + '</span><span style="font-size:' + (S.l2 * 1.27).toFixed(1) + 'pt">' + E(price) + '</span></div>';
    const nameCss = 'overflow-wrap:break-word';
    top.innerHTML = '<div style="font-weight:800;font-size:' + fs + 'pt;line-height:1.1;' + nameCss + '">' + E(nm) + '</div>' + (price ? priceRow : (S.wide ? row(sz ? [sz, typ] : [typ, ''], S.l2) : row([[sz, typ].filter(Boolean).join(' · '), bat], S.l2)));
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    try { JsBarcode(svg, String(l.code), { format: 'CODE128C', width: 3, height: 80, margin: 0, displayValue: false }); svg.setAttribute('viewBox', '0 0 ' + String(svg.getAttribute('width')).replace('px', '') + ' 80'); svg.removeAttribute('width'); svg.removeAttribute('height'); } catch (e) { }
    svg.setAttribute('preserveAspectRatio', 'none'); svg.style.cssText = 'width:100%;height:' + barH + 'mm;display:block;flex:none';
    const num = document.createElement('div'); num.style.cssText = 'text-align:center;font:700 ' + S.num + 'pt monospace;letter-spacing:' + (S.wide ? 1 : 0.4) + 'mm;line-height:1.1'; num.textContent = l.code;
    const bot = document.createElement('div'); const cells = (S.wide ? [bat ? 'BATCH ' + bat : '', mfg, exp] : (price ? [bat, mfg, exp] : [mfg, exp])).filter(Boolean);      // small sticker with a price: the batch is not beside the type any more, it is on the bottom line
    bot.innerHTML = cells.length === 1 ? '<div style="text-align:center;font-weight:800;font-size:' + S.bot + 'pt;line-height:1.15">' + E(cells[0]) + '</div>' : row(cells, S.bot);
    d.append(top, svg, num, bot); return d;
  }
  function print(list, size, O, title) {
    if (!list || !list.length) return false; size = DIM[size] ? size : 'in24'; const W = DIM[size][0], H = DIM[size][1], w = window.open('', '_blank'); if (!w) return false;
    const tmp = document.createElement('div'); list.forEach((l) => { const n = labelNode(l, size, O); n.style.pageBreakAfter = 'always'; n.style.breakAfter = 'page'; tmp.appendChild(n); });
    w.document.write('<!doctype html><html><head><meta charset="utf-8"><title>' + E(title || 'barcodes') + '</title><style>@page{size:' + W + 'mm ' + H + 'mm;margin:0}html,body{margin:0;padding:0}@media screen{body{background:#e5e7eb;padding:10px}body>div>div{margin:0 auto 8px;box-shadow:0 1px 4px rgba(0,0,0,.25)}.tip{font:13px Arial;margin:0 auto 10px;max-width:520px;background:#fff;border-radius:8px;padding:10px}}@media print{.tip{display:none}}</style></head><body><div class="tip"><b>' + list.length + ' labels.</b> In the print window choose <b>Save as PDF</b> (or your label printer), paper = ' + E(DIM[size][2]) + ', margins <b>None</b>, scale <b>100%</b>.</div><div>' + tmp.innerHTML + '</div></body></html>');
    w.document.close(); setTimeout(() => { try { w.focus(); w.print(); } catch (e) { } }, 400); return true;
  }
  window.BCLabel = { DIM, SPEC, node: labelNode, print, fitName, dShort };
})();
