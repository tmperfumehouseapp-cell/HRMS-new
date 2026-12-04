/**
 * wa_app.js — the WhatsApp chat app for salespeople (my_chats.html). Phone first: small, compact, fast.
 *   Chats   only the chats given to YOU; longest-waiting on top with a live timer; a customer who writes again jumps to the top.
 *   Chat    the Claude reply is already written when you open it (one tap to send); photos, video, voice, gallery, PDF, quick replies, pre-made messages.
 *   Finish  every chat ends with a result (order, will order later, price, not interested …) — that is what feeds tags, reports and the Claude suggestions.
 *   History a chat leaves the list 24 hours after the customer's last message; it comes back by itself when the customer writes again.
 *   Me      today's orders against the target, streak, leaderboard, phone alerts.
 * Needs api.js. Talks to wa.g_* (empmanagment/wa_growth.php) and the existing wa.chat / wa.send / wa.send_media / wa.tpl_* / wa.quick_list / wa.media.
 */
(function () {
  const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  // turn web addresses in an (already escaped) message into tappable links that open in a new tab
  const linkify = (h) => String(h).replace(/\b(?:https?:\/\/|www\.)[^\s<]+/gi, (u) => { let t = ''; const m = /(?:[.,!?;:)\]]|&quot;|&#39;)+$/.exec(u); if (m) { t = m[0]; u = u.slice(0, -t.length); } const href = /^www\./i.test(u) ? 'https://' + u : u; return `<a href="${href}" target="_blank" rel="noopener noreferrer" style="color:#027eb5;text-decoration:underline;word-break:break-all">${u}</a>` + t; });
  const money = (n) => '₹' + Number(n || 0).toLocaleString('en-IN');
  const pretty = (p) => { p = String(p || ''); return p.length === 10 ? '+91 ' + p.slice(0, 5) + ' ' + p.slice(5) : p; };
  const parse = (s) => { const m = /^(\d{4})-(\d\d)-(\d\d)[ T](\d\d):(\d\d)(?::(\d\d))?/.exec(s || ''); return m ? new Date(+m[1], +m[2] - 1, +m[3], +m[4], +m[5], +(m[6] || 0)) : null; };
  const hhmm = (s) => { const d = parse(s); return d ? d.toLocaleTimeString('en-IN', { hour: 'numeric', minute: '2-digit', hour12: true }) : ''; };
  const dayLbl = (s) => { const d = parse(s); if (!d) return ''; const t = new Date(); const y = new Date(Date.now() - 864e5); const same = (a, b) => a.toDateString() === b.toDateString(); return same(d, t) ? 'Today' : same(d, y) ? 'Yesterday' : d.toLocaleDateString('en-IN', { day: 'numeric', month: 'short' }); };
  const ago = (days) => days <= 0 ? 'today' : days === 1 ? 'yesterday' : days < 30 ? days + ' days ago' : Math.round(days / 30) + ' mo ago';
  const mmss = (sec) => { sec = Math.max(0, Math.floor(sec)); if (sec < 3600) return Math.floor(sec / 60) + ':' + String(sec % 60).padStart(2, '0'); const h = Math.floor(sec / 3600); return h + 'h ' + Math.floor((sec % 3600) / 60) + 'm'; };
  const initials = (n, p) => { const w = String(n || '').trim().split(/\s+/).filter(Boolean); return (w.length ? (w[0][0] + (w[1] ? w[1][0] : '')) : String(p || '').slice(-2)).toUpperCase(); };
  const hue = (s) => { let h = 0; for (const c of String(s)) h = (h * 31 + c.charCodeAt(0)) % 360; return h; };
  // What goes in each {{n}} of a pre-made message: Meta's label / example if the message has one, else a guess from the words around it ("your order {{2}}" → order number).
  // Used to label the boxes, prefill what HRMS knows, and stop a wrong value (a sentence in an order-number box) before it reaches the customer.
  function tplVarHint(t, i) {
    const lab = String((t.var_labels || [])[i - 1] || '').toLowerCase(), ex = String((t.var_examples || [])[i - 1] || '');
    const body = String(t.body || ''), at = body.indexOf('{{' + i + '}}'), before = at > 0 ? body.slice(Math.max(0, at - 40), at).toLowerCase() : '', after = at >= 0 ? body.slice(at + 5, at + 30).toLowerCase() : '';
    const ctx = lab + ' ' + before.split(/\s+/).slice(-3).join(' ') + ' | ' + after.split(/\s+/).slice(0, 2).join(' ');
    let k = '';
    if (/name|naam|customer/.test(lab)) k = 'name';
    else if (/track|awb|courier|docket/.test(ctx)) k = 'track';
    else if (/order|ऑर्डर|#|invoice|bill/.test(ctx)) k = 'order';
    else if (/amount|total|price|rs\b|rs\.|₹|inr|pay/.test(ctx)) k = 'amount';
    else if (/date|on\b|tarikh|day/.test(lab + ' ' + before.slice(-12))) k = 'date';
    else if (/perfume|product|item|fragrance|attar/.test(ctx)) k = 'perfume';
    else if (/link|http|url/.test(ctx)) k = 'link';
    else if (i === 1 && !lab) k = 'name';   // most messages start "Hi {{1}}"
    const T = { name: ['customer’s name', 'Rakesh'], track: ['tracking number', 'TRK123456789'], order: ['order number', '#TM1234'], amount: ['amount', '₹1,499'], date: ['date', new Date().toLocaleDateString('en-IN', { day: 'numeric', month: 'short' })], perfume: ['perfume name', 'Dior Sauvage 50 ml'], link: ['link', 'https://…'] };
    const lb = lab ? lab.replace(/_/g, ' ') : (T[k] ? T[k][0] : ''), eg = ex || (T[k] ? T[k][1] : '');
    return { k, label: lb, eg };
  }
  function tplVarBad(h, v) {   // a value that cannot be right for this box
    if (!v) return 'Fill every value first.';
    if ((h.k === 'order' || h.k === 'track' || h.k === 'amount') && !/\d/.test(v)) return 'The ' + h.label + ' box needs a number' + (h.eg ? ' (like ' + h.eg + ')' : '') + ' — not “' + v.slice(0, 30) + '”.';
    if ((h.k === 'order' || h.k === 'track') && v.split(/\s+/).length > 3) return 'Put only the ' + h.label + ' in that box' + (h.eg ? ' (like ' + h.eg + ')' : '') + '.';
    if (h.k === 'name' && v.split(/\s+/).length > 3) return 'Put only the customer’s name in the name box.';
    if (h.k === 'link' && !/^https?:\/\//i.test(v)) return 'The link box needs a web link starting with https://';
    return '';
  }
  const first = (n) => (String(n || '').trim().split(/\s+/)[0] || '');
  const MB = 1024 * 1024;

  const CSS = `
  .wx:not(.cxm) #wxCxR{display:none !important}.wx.cxm #wxPf,.wx.cxm #wxOr,.wx.cxm #wxOd,.wx.cxm #wxOrd,.wx.cxm #wxLs,.wx.cxm #wxPrc,.wx.cxm #wxFin{display:none !important}.wx.cxm #wxCxR{background:#f5f0ff;color:#5b21b6}
  .wx.fbm .wx-b{font-size:13px !important;line-height:1.28 !important;padding:4px 8px 3px 9px !important;margin:1px 8px !important;max-width:70% !important}.wx.fbm .wx-ch{padding:4px 8px !important;gap:6px !important}.wx.fbm .wx-ev{margin:3px 10px !important;font-size:11px !important}
  .wx.fbm #wxSug,.wx.fbm #wxPc,.wx.fbm #wxPp,.wx.fbm #wxRd,.wx.fbm #wxGrow,.wx.fbm #wxLife,.wx.fbm #wxCxB,.wx.fbm #wxOdB,.wx.fbm #wxAs,.wx.fbm #wxRs,.wx.fbm #wxMore,.wx.fbm #wxCxR,.wx.fbm .pc-row{display:none !important}
  .wx.emb>*:not(.wx-chat):not(.wx-md):not(.wx-toast){visibility:hidden}.wx.emb .wx-chat{left:0 !important;border-left:0 !important;animation:none}.wx.emb .wx-chat .bk{display:none !important}.wx.emb::after{display:none !important}html.wx-emb body{overflow:hidden}
  .wx{--g:#16a34a;--gd:#0f7a3a;--ink:#0f172a;--mut:#64748b;--line:#e8ecf2;--bg:#f4f6fa;--or:#f97316;--rd:#e5484d;--bl:#3b82f6;--pu:#7c5cfc;position:fixed;inset:0;display:flex;flex-direction:column;background:var(--bg);color:var(--ink);font-size:14px;overflow:hidden}
  .wx *{box-sizing:border-box;margin:0;padding:0;-webkit-tap-highlight-color:transparent}.wx button{font:inherit;color:inherit;border:0;background:none;cursor:pointer}.wx input,.wx textarea,.wx select{font:inherit;color:inherit}
  .wx [hidden]{display:none !important}
  .wx-top{display:flex;align-items:center;gap:8px;padding:calc(10px + env(safe-area-inset-top)) 14px 8px;background:var(--bg)}.wx-top h1{font-size:19px;font-weight:800;flex:1}
  .wx-pill{background:#fff;border:1px solid var(--line);border-radius:20px;padding:5px 11px;font-size:12.5px;font-weight:700;white-space:nowrap}.wx-pill.g{background:#dcfce7;border-color:#bbf7d0;color:#166534}.wx-pill.o{background:#ffedd5;border-color:#fed7aa;color:#9a3412}
  .wx-main{flex:1;overflow-y:auto;-webkit-overflow-scrolling:touch;padding-bottom:8px}
  .wx-tabs{display:flex;background:#fff;border-top:1px solid var(--line);padding:6px 0 calc(8px + env(safe-area-inset-bottom))}.wx-tabs button{flex:1;text-align:center;font-size:11px;font-weight:700;color:#94a3b8;position:relative}.wx-tabs button.on{color:var(--g)}.wx-tabs i{display:block;font-style:normal;font-size:19px;line-height:1.2}
  .wx-tabs b{position:absolute;top:-2px;left:56%;background:var(--rd);color:#fff;border-radius:9px;min-width:17px;padding:1px 5px;font-size:11px}
  .wx-seg{display:flex;gap:6px;padding:0 14px 8px;overflow-x:auto}.wx-seg button{background:#fff;border:1px solid var(--line);border-radius:18px;padding:6px 12px;font-size:12.5px;font-weight:700;white-space:nowrap}.wx-seg button.on{background:var(--g);border-color:var(--g);color:#fff}
  .wx-card{background:#fff;border-radius:18px;border:1px solid var(--line);margin:0 12px 10px;padding:4px 12px}
  .wx-card.wx-lst{margin:0 0 6px;border-radius:0;border-width:1px 0;padding:0 12px}
  .wx-sp{width:34px;height:34px;border-radius:50%;display:grid;place-items:center;background:#fff;border:1px solid var(--line);color:var(--ink);flex:none;text-decoration:none}.wx-sp:active{background:var(--bg)}
  .wx-top{padding-left:10px;padding-right:10px}.wx-row{padding:8px 0}
  .wx-h{font-size:11px;font-weight:800;letter-spacing:.4px;color:var(--mut);padding:8px 16px 4px;text-transform:uppercase}.wx-h.r{color:var(--rd)}
  .wx-rd1{font-size:11.5px;font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;margin-top:1px}.wx-rd{display:flex;flex-direction:column;border-left:4px solid var(--c);background:color-mix(in srgb,var(--c) 13%,#fff);border-bottom:1px solid var(--line)}html.wxdk .wx-rd{background:color-mix(in srgb,var(--c) 22%,#111b21)}.wx-rd .u{display:flex;gap:8px;align-items:center;color:#111b21}html.wxdk .wx-rd .u{color:#e9edef}.wx-rd .u .t{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis}.wx-rd .u em{flex:none;font-style:normal;font-size:.85em;font-weight:800;background:#eef2ff;color:#3730a3;border-radius:99px;padding:0 8px;white-space:nowrap}.wx-rd .d{color:color-mix(in srgb,var(--c) 65%,#000)}html.wxdk .wx-rd .d{color:color-mix(in srgb,var(--c) 55%,#fff)}.wx-rd div{padding:3px 10px;font-size:12px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;min-width:0}.wx-rd .u{font-weight:700}.wx-rd .d{border-top:1px dashed var(--line);font-weight:800}
  .wx-need{margin:6px 8px;border:2px solid #dc2626;border-radius:14px;background:#fef2f2;overflow:hidden}.wx-needh{padding:5px 12px;background:#dc2626;color:#fff;font-weight:800;font-size:13px}.wx-needr{display:flex;align-items:center;gap:8px;padding:7px 10px;border-top:1px solid #fecaca;cursor:pointer}.wx-needb{flex:1;min-width:0;display:flex;flex-direction:column}.wx-needb b{font-size:14px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.wx-needb span{font-size:12px;color:#7f1d1d;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.wx-hold{margin:6px 10px 0;padding:7px 10px;border-radius:12px;background:#fff7ed;color:#9a3412;font-size:12.5px;font-weight:700;border:1px solid #fed7aa}html.wxdk .wx-hold{background:#2a1f12;color:#fdba74;border-color:#5a3b05}
  .wx-pbn{flex:none;width:46px;display:flex;flex-direction:column;align-items:center;gap:3px;background:none;border:0;padding:0;font:inherit;cursor:pointer}.wx-pbx{position:relative;width:42px;height:42px;border-radius:13px;background:#f3e8ff;color:#7c3aed;border:2px solid #7c3aed;display:grid;place-items:center;font-weight:800;font-size:16px}.wx-pbx i{position:absolute;right:-6px;top:-6px;background:#e11d48;color:#fff;font-style:normal;border-radius:99px;min-width:17px;height:17px;display:grid;place-items:center;font-size:10px}.wx-pbt{flex:none;font-size:10.5px;line-height:1.3;color:#9a3412;padding-top:5px;white-space:nowrap}.wx-pbt b{display:block;font-size:11.5px}html.wxdk .wx-pbt{color:#fdba74}.wx-pbl{font-size:10px;font-weight:800;color:#7c3aed;line-height:1}html.wxdk .wx-pbx{background:#2a1f3d;color:#c4b5fd;border-color:#a78bfa}html.wxdk .wx-pbl{color:#c4b5fd}
  .wx-pit{display:flex;align-items:center;gap:10px;padding:9px 0;border-top:1px solid var(--line)}.wx-pic{width:34px;height:34px;border-radius:50%;display:grid;place-items:center;background:#eef2ff;flex:none}.wx-pic.c{background:#f3e8ff}.wx-pib{flex:1;min-width:0}.wx-pib b{display:block;font-size:14px}.wx-pib span{display:block;font-size:12px;color:#667781;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.wx-pit-t{font-weight:800;font-size:12.5px;color:#e11d48;font-variant-numeric:tabular-nums}
  .wx-sts{display:flex;gap:7px;align-items:flex-start;padding:4px 8px 3px;overflow-x:auto;scrollbar-width:none;border-bottom:1px solid var(--line)}.wx-sts::-webkit-scrollbar{display:none}
  .wx-stc{flex:none;display:flex;flex-direction:column;align-items:center;gap:2px;font-size:12px;font-weight:800;color:var(--mut);padding-top:6px}.wx-stc i{font-style:normal}
  .wx-st{flex:none;width:38px;display:flex;flex-direction:column;align-items:center;gap:3px;background:none;border:0;padding:0;font:inherit;color:inherit;cursor:pointer}.wx-ring{width:38px;height:38px;border-radius:50%;padding:2px;background:conic-gradient(var(--sc),color-mix(in srgb,var(--sc) 55%,#fff),var(--sc));display:grid;place-items:center}
  .wx-st.r{--sc:#e11d48}.wx-st.o{--sc:#f59e0b}.wx-st.o.late{--sc:#b45309}.wx-st.late .wx-ring{animation:wxpl 1.4s ease-in-out infinite}@keyframes wxpl{50%{transform:scale(1.06)}}@media (prefers-reduced-motion:reduce){.wx-st.late .wx-ring{animation:none}}
  .wx-sav{width:100%;height:100%;border-radius:50%;background:#f0f2f5;border:2px solid #fff;display:grid;place-items:center;font-weight:800;font-size:13px;color:#111b21}html.wxdk .wx-sav{background:#1f2c34;border-color:#111b21;color:#e9edef}.wx-st.mine .wx-ring{box-shadow:0 0 0 2px #fff,0 0 0 4px #0f6e7e}html.wxdk .wx-st.mine .wx-ring{box-shadow:0 0 0 2px #111b21,0 0 0 4px #4fb3c4}
  .wx-stt{font-size:10px;font-weight:800;line-height:1;color:var(--sc);font-variant-numeric:tabular-nums}.wx-stn{font-size:9.5px;line-height:1;color:var(--mut);max-width:40px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
  .wx-need.o{border-color:#f59e0b;background:#fffbeb}.wx-need.o .wx-needh{background:#f59e0b}.wx-needr.o{border-top-color:#fde68a}.wx-needr.o .wx-needbtn{background:#f59e0b}.wx-needr.o .wx-needb span{color:#78350f}html.wxdk .wx-need.o{background:#2a1f08}.wx-needr.o.late{background:#fde68a}.wx-needx{flex:none;border:0;background:transparent;color:#78350f;font-size:16px;padding:6px 8px;border-radius:8px}html.wxdk .wx-needr.o.late{background:#5a3b05}.wx-needbtn{flex:none;border:0;border-radius:99px;background:#dc2626;color:#fff;font-weight:800;font-size:13px;min-height:34px;padding:0 14px}html.wxdk .wx-need{background:#2a1214}html.wxdk .wx-needb span{color:#fca5a5}
  .wx-row{display:flex;align-items:center;gap:10px;padding:10px 0;border-bottom:1px solid var(--line);cursor:pointer}.wx-row:last-child{border:0}
  .wx-av{width:40px;height:40px;border-radius:50%;display:grid;place-items:center;color:#fff;font-weight:800;font-size:13px;flex:none;position:relative}
  .wx-nm{font-weight:700;font-size:14px;display:flex;gap:5px;align-items:center}.wx-sub{font-size:12.5px;color:var(--mut);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.wx-mid{flex:1;min-width:0}
  .wx-tm{text-align:right;font-size:11px;color:var(--mut);flex:none}.wx-t{font-weight:800;font-variant-numeric:tabular-nums}.wx-t.ok{color:var(--g)}.wx-t.w{color:var(--or)}.wx-t.r{color:var(--rd)}
  .wx-dot{display:inline-block;background:var(--g);color:#fff;border-radius:10px;font-size:11px;padding:1px 6px;margin-top:3px;font-weight:700}
  .wx-chip{display:inline-block;border-radius:20px;padding:2px 8px;font-size:11px;font-weight:800;margin-right:3px}.wx-chip.g{background:#dcfce7;color:#166534}.wx-chip.o{background:#ffedd5;color:#9a3412}.wx-chip.b{background:#dbeafe;color:#1e40af}.wx-chip.p{background:#ede9fe;color:#5b21b6}.wx-chip.r{background:#fee2e2;color:#991b1b}.wx-chip.m{background:#e2e8f0;color:#475569}
  .wx-empty{padding:44px 24px;text-align:center;color:var(--mut);line-height:1.6}.wx-empty b{display:block;font-size:34px;margin-bottom:6px}
  .wx .wx-btn{background:var(--g);color:#fff;border-radius:12px;padding:9px 15px;font-weight:800;font-size:13px;display:inline-block;min-height:38px}.wx .wx-btn.gh{background:#fff;color:var(--ink);border:1px solid var(--line)}.wx .wx-btn.r{background:#fff;color:var(--rd);border:1px solid #fecaca}.wx .wx-btn:disabled{opacity:.5}
  .wx-banner{margin:0 12px 10px;border-radius:14px;padding:10px 12px;font-size:12.5px;display:flex;gap:8px;align-items:center;font-weight:600}.wx-banner.y{background:#fef9c3;color:#854d0e}.wx-banner.b{background:#dbeafe;color:#1e40af}.wx-banner.g{background:#dcfce7;color:#166534}
  /* chat */
  .wx-chat{position:absolute;inset:0;background:var(--bg);display:flex;flex-direction:column;z-index:20;animation:wxin .18s ease-out}@keyframes wxin{from{transform:translateX(24px);opacity:0}to{transform:none;opacity:1}}
  .wx-ch{display:flex;align-items:center;gap:8px;padding:calc(8px + env(safe-area-inset-top)) 10px 8px;background:#fff;border-bottom:1px solid var(--line)}.wx-ch .bk{font-size:26px;line-height:1;padding:0 6px;color:var(--mut)}
  .wx .wx-ic{width:36px;height:36px;border-radius:50%;display:grid;place-items:center;font-size:18px;background:var(--bg);flex:none}.wx .wx-ic.g{background:var(--g);color:#fff}
  .wx-sw{display:flex;gap:6px;align-items:center;font-size:11.5px;background:#fff;border-bottom:1px solid var(--line);padding:5px 12px;color:var(--mut);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.wx-sw b{color:var(--ink)}.wx-sw .go{color:var(--g);font-weight:800}
  .wx-msgs{flex:1;overflow-y:auto;-webkit-overflow-scrolling:touch;padding:8px 0;display:flex;flex-direction:column}.wx-msgs>*{flex:none}.wx-day{text-align:center;font-size:11px;color:var(--mut);margin:8px 0 2px;font-weight:700}
  .wx-b{max-width:80%;padding:7px 11px 5px;border-radius:15px;font-size:14px;line-height:1.36;margin:2px 12px;width:-webkit-fit-content;width:fit-content;white-space:pre-wrap;word-break:break-word;position:relative}.wx-b.in{background:#fff;border:1px solid var(--line);border-bottom-left-radius:4px}.wx-b.out{background:#dcf8c6;margin-left:auto;border-bottom-right-radius:4px}.wx-b.bot{background:#e0f2fe}.wx-b.tpl{background:#ecfdf5}
  .wx .wx-b.in{align-self:flex-start;margin-right:auto}.wx .wx-b.out,.wx .wx-b.bot,.wx .wx-b.tpl{align-self:flex-end;margin-left:auto !important}   /* 📱 like WhatsApp: ours on the RIGHT, the customer's on the LEFT — also on iPhone */
  .wx-b small{display:block;text-align:right;font-size:11px;color:var(--mut);margin-top:1px}.wx-b small .f{color:var(--rd);font-weight:800}.wx-b small .r{color:var(--bl)}.wx-b.tmp{opacity:.65}
  .wx-b img{max-width:100%;max-height:260px;border-radius:10px;display:block;margin-bottom:3px}.wx-b video{max-width:100%;max-height:260px;border-radius:10px;display:block}.wx-b audio{max-width:100%;height:36px}.wx-ld{color:var(--bl);font-weight:700;cursor:pointer;padding:8px 2px}
  .wx-ev{text-align:center;font-size:11px;color:var(--mut);margin:6px 18px}.wx-tag{font-size:11px;font-weight:800;color:var(--gd);display:block;margin-bottom:1px}
  .wx-sug{position:relative;margin:0;background:#fff;border-top:1px solid #e9edef;font-size:13px}.wx-sug .bar{display:block;height:4px;background:#d9fdd3;overflow:hidden}.wx-sug .bar u{display:block;height:100%;width:100%;background:#00a884;animation:wxBar linear forwards}@keyframes wxBar{to{width:0}}
  .wx-sug .r{display:flex;align-items:center;gap:6px;padding:5px 8px}.wx-sug .ic{flex:none;font-size:14px}.wx-sug .t{flex:1;min-width:0;font-size:12.5px;line-height:1.3;color:#111b21;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;white-space:pre-wrap}.wx-sug .t.ld{color:var(--mut)}
  .wx-sug button{flex:none;border:0;border-radius:999px;min-height:30px;padding:0 12px;font-size:12.5px;font-weight:700;background:#00a884;color:#fff}.wx-sug button b{font-variant-numeric:tabular-nums}.wx-sug button.x{background:#f0f2f5;color:#54656f;width:30px;padding:0;font-size:14px}.wx-sug em{flex:none;font-style:normal;font-size:13px}
  @media (prefers-reduced-motion:reduce){.wx-sug .bar u{animation-timing-function:steps(20)}}
  .wx-lock{margin:6px 12px;background:#f1f5f9;border-radius:12px;padding:9px 12px;font-size:12.5px;color:#475569;font-weight:600;display:flex;gap:8px;align-items:center}.wx-lock span{flex:1}
  .wx-bar textarea.cxl{background:#fff7ed !important;box-shadow:inset 0 0 0 1.5px #fdba74}
  .wx-tw{flex:1;min-width:0;position:relative;display:flex}.wx-tw textarea{flex:1;width:100%;padding-right:46px!important}
  .wx-qrb{position:absolute;right:6px;bottom:4px;width:36px;height:36px;border:0;border-radius:50%;background:transparent;font-size:19px;cursor:pointer;color:#54656f;display:grid;place-items:center}.wx-qrb:active{background:rgba(0,0,0,.07)}
  .wx-qs{position:sticky;top:0;z-index:2;background:inherit;padding:2px 0 8px}.wx-sh .wx-qs{background:#fff}html.wxdk .wx-sh .wx-qs{background:#111b21}
  .wx-bar{display:flex;gap:7px;align-items:flex-end;padding:7px 9px calc(9px + env(safe-area-inset-bottom));background:#fff;border-top:1px solid var(--line)}
  .wx-bar textarea{flex:1;background:var(--bg);border:0;border-radius:20px;padding:9px 14px;font-size:16px;max-height:110px;resize:none;outline:none;line-height:1.3}.wx-bar .wx-ic{background:var(--bg)}.wx .wx-bar .snd{background:var(--g);color:#fff}
  .wx-rec{flex:1;display:flex;align-items:center;gap:10px;padding:6px 8px;font-weight:700;color:var(--rd)}.wx-rec i{width:10px;height:10px;border-radius:50%;background:var(--rd);animation:wxp 1s infinite}@keyframes wxp{50%{opacity:.25}}
  /* sheets */
  .wx-md{position:absolute;inset:0;background:rgba(15,23,42,.5);z-index:40;display:flex;align-items:flex-end;animation:wxf .15s}@keyframes wxf{from{opacity:0}to{opacity:1}}
  .wx-sh{background:#fff;width:100%;max-height:88%;border-radius:22px 22px 0 0;display:flex;flex-direction:column;animation:wxu .2s ease-out}@keyframes wxu{from{transform:translateY(40px)}to{transform:none}}
  .wx-sh>h3{padding:14px 16px 6px;font-size:16px;display:flex;align-items:center}.wx-sh>h3 span{flex:1}.wx-sh>h3 button{font-size:20px;color:var(--mut);padding:0 4px;min-width:44px;min-height:44px}.wx-sc{overflow-y:auto;padding:4px 16px calc(16px + env(safe-area-inset-bottom));-webkit-overflow-scrolling:touch}
  .wx-g4{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;text-align:center;font-size:11.5px;font-weight:700;padding:8px 0 4px}.wx-g4 button i{display:grid;place-items:center;width:54px;height:54px;border-radius:50%;margin:0 auto 5px;font-style:normal;font-size:23px}
  .wx-in{width:100%;border:1px solid var(--line);border-radius:12px;padding:10px 12px;font-size:16px;background:#fff;outline:none;margin:4px 0}.wx-in:focus{border-color:var(--g)}textarea.wx-in{min-height:70px;resize:vertical}
  .wx-lb{font-size:12px;font-weight:800;color:var(--mut);margin-top:10px;display:block}
  .wx-res{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin:6px 0}.wx-res button{border:1.5px solid var(--line);border-radius:14px;padding:11px 8px;font-weight:700;font-size:13px;text-align:left;display:flex;gap:7px;align-items:center}.wx-res button.on{border-color:var(--g);background:#f0fdf4;color:var(--gd)}.wx-res button i{font-style:normal;font-size:19px}
  .wx-gr{display:grid;grid-template-columns:repeat(3,1fr);gap:7px}.wx-th{aspect-ratio:1;border-radius:13px;background:#e8ecf2 center/cover no-repeat;position:relative;overflow:hidden;display:grid;place-items:center;font-size:26px}.wx-th small{position:absolute;left:0;right:0;bottom:0;background:linear-gradient(transparent,#000a);color:#fff;font-size:11px;padding:10px 5px 3px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
  .wx-th.sel{outline:3px solid var(--g);outline-offset:-3px}.wx-th .ck{position:absolute;top:5px;right:5px;width:22px;height:22px;border-radius:50%;background:var(--g);color:#fff;display:none;place-items:center;font-size:13px;font-weight:800}.wx-th.sel .ck{display:grid}
  .wx-fo{display:flex;gap:6px;overflow-x:auto;padding:4px 0 8px}.wx-fo button{background:var(--bg);border-radius:16px;padding:6px 12px;font-size:12.5px;font-weight:700;white-space:nowrap}.wx-fo button.on{background:var(--ink);color:#fff}.wx-fo button.cl{background:#dcfce7;color:#166534}
  .wx-kv{display:flex;justify-content:space-between;gap:10px;padding:7px 0;border-bottom:1px solid var(--line);font-size:13px}.wx-kv:last-child{border:0}.wx-kv span{color:var(--mut)}.wx-kv b{text-align:right}
  .wx-bubp{background:#dcf8c6;border-radius:13px;padding:9px 12px;white-space:pre-wrap;line-height:1.4;margin:8px 0;font-size:13.5px}
  .wx-big{font-size:34px;font-weight:800}.wx-bar2{height:10px;background:#e2e8f0;border-radius:6px;overflow:hidden;margin:8px 0}.wx-bar2 i{display:block;height:100%;background:linear-gradient(90deg,#22c55e,#16a34a);border-radius:6px;transition:width .6s}
  .wx-lbd{display:flex;align-items:center;gap:9px;padding:8px 0;border-bottom:1px solid var(--line)}.wx-lbd:last-child{border:0}.wx-lbd.me{background:#f0fdf4;margin:0 -8px;padding:8px;border-radius:10px}.wx-lbd .rk{width:22px;font-weight:800;color:var(--mut)}.wx-lbd .n{flex:1;font-weight:700}
  .wx-win{position:absolute;inset:0;z-index:60;background:rgba(15,23,42,.62);display:grid;place-items:center;animation:wxf .2s;overflow:hidden}.wx-win .c{background:#fff;border-radius:26px;padding:26px 22px;text-align:center;width:300px;max-width:88%;animation:wxpop .35s cubic-bezier(.2,1.4,.4,1)}@keyframes wxpop{from{transform:scale(.6);opacity:0}to{transform:none;opacity:1}}.wx-win .big{font-size:56px}.wx-win h2{font-size:21px;margin:4px 0}
  .wx-cf{position:absolute;top:-20px;font-size:22px;animation:wxfall linear forwards;pointer-events:none}@keyframes wxfall{to{transform:translateY(110vh) rotate(540deg)}}
  .wx-toast{position:absolute;left:50%;bottom:calc(86px + env(safe-area-inset-bottom));transform:translateX(-50%);background:#0f172a;color:#fff;padding:10px 16px;border-radius:99px;font-weight:700;font-size:13px;z-index:80;max-width:90%;text-align:center}.wx-toast.bad{background:#b42318}
  .wx-sk{height:62px;margin:0 12px 8px;border-radius:16px;background:linear-gradient(90deg,#eef1f6 25%,#f8fafc 50%,#eef1f6 75%);background-size:200% 100%;animation:wxsk 1.1s infinite}@keyframes wxsk{to{background-position:-200% 0}}
  /* ===== WhatsApp look (phone): green bars, beige wallpaper, real bubbles ===== */
  .wx{--g:#00a884;--gd:#0f6e7e;--ink:#111b21;--mut:#667781;--line:#e9edef;--bg:#fff;font-size:14px;font-family:system-ui,-apple-system,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif}
  .wx-top{background:#0f6e7e;color:#fff;padding:calc(8px + env(safe-area-inset-top)) 10px 8px;gap:8px}.wx-top h1{font-size:20px;font-weight:600;color:#fff;letter-spacing:.1px}
  .wx-sp{width:32px;height:32px;background:rgba(255,255,255,.16);border:0;color:#fff}.wx-sp.wx-pc{width:auto;min-width:32px;border-radius:99px;padding:0 10px;display:flex;align-items:center;gap:6px;font-size:13px;font-weight:800;line-height:1;white-space:nowrap}
    /* 🧭 the coach / ticket / call-back strips fold into ONE small bar (tap to open) so the chat list gets the screen */
  .wx>.wx-top{order:-30}.wx>#wxSlow{order:-40}.wx>#wxFold{order:-20}.wx>#wxMgr,.wx>#wxTkS,.wx>#wxGl,.wx>#wxNt{order:-10}
  .wx.wx-tips-off>#wxMgr,.wx.wx-tips-off>#wxTkS,.wx.wx-tips-off>#wxGl,.wx.wx-tips-off>#wxNt{display:none !important}
  /* 🎯 owner (1 Dec 2026): "Today's tips & targets" (coach card, ticket size / add-on, call line) is gone — the ratio strip (#wxRt) is at the top instead */
  .wx>#wxFold,.wx>#wxMgr,.wx>#wxTkS,.wx>#wxGl,.wx>#wxNt{display:none !important}
  .wx>#wxRt{order:-20}
  #wxRt{margin:6px 8px 4px;border-radius:14px;padding:8px 12px;border:1.5px solid;cursor:pointer;font-size:13px;line-height:1.35;color:var(--ink)}
  #wxRt.g{background:rgba(22,163,74,.1);border-color:rgba(22,163,74,.45)}#wxRt.r{background:rgba(220,38,38,.08);border-color:rgba(220,38,38,.45)}#wxRt.y{background:rgba(245,158,11,.12);border-color:rgba(245,158,11,.5)}
  #wxRt .l1{display:flex;justify-content:space-between;align-items:center;gap:8px}#wxRt .l1>span:first-child{min-width:0}#wxRt .p{font-size:19px;font-weight:900}#wxRt.g .p{color:#15803d}#wxRt.r .p{color:#dc2626}#wxRt.y .p{color:#b45309}
  #wxRt .tm{flex:none;font-size:11.5px;font-weight:800;border:1px solid var(--line);border-radius:999px;padding:2px 9px;background:var(--bg);white-space:nowrap}
  #wxRt .l2{margin-top:3px;font-weight:800}#wxRt .l2 u{text-decoration:none;border-bottom:2px solid currentColor}
  #wxRt .mx{display:flex;gap:6px;flex-wrap:wrap;margin-top:5px}#wxRt .mx span{border-radius:999px;padding:2px 9px;font-weight:800;font-size:12px;border:1px solid}#wxRt .mx .f{background:#eff6ff;color:#1d4ed8;border-color:#bfdbfe}#wxRt .mx .c{background:#fff7ed;color:#c2410c;border-color:#fed7aa}#wxRt .mx .d{background:#fef2f2;color:#b91c1c;border-color:#fecaca}
  #wxRt table{border-collapse:collapse;width:100%;margin-top:6px;font-size:12.5px}#wxRt td{padding:2px 0}#wxRt td.v{text-align:right;font-weight:800;white-space:nowrap}
  #wxFold{display:flex;align-items:center;gap:8px;margin:3px 8px;padding:6px 12px;border:1px solid var(--line);border-radius:10px;background:var(--bg);color:var(--ink);font-weight:700;font-size:12px;line-height:1.2;font-family:inherit;text-align:left;cursor:pointer;flex:none}
  #wxFold .fl{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}#wxFold b{background:#f97316;color:#fff;border-radius:9px;padding:1px 7px;font-size:11px}#wxFold i{font-style:normal;opacity:.6;transition:transform .15s}.wx:not(.wx-tips-off) #wxFold i{transform:rotate(180deg)}
  .wx .wx-top #wxPace{height:22px;min-width:0;width:auto;padding:0 7px;gap:3px;font-size:10px;font-weight:700;opacity:.92;align-self:center}.wx .wx-top #wxPace i{width:6px !important;height:6px !important}.wx .wx-top #wxPace .wx-tmt{display:none}.wx .wx-top #wxPaceT{gap:3px !important}
  .wx .wx-b{position:relative}.wx .wx-rb{position:absolute;top:4px;right:-30px;width:26px;height:26px;border-radius:50%;border:0;background:rgba(0,0,0,.08);color:#54656f;font-size:14px;cursor:pointer;opacity:0;transition:opacity .15s;padding:0}.wx .wx-b.out .wx-rb{right:auto;left:-30px}.wx .wx-b:hover .wx-rb{opacity:1}@media (hover:none){.wx .wx-rb{display:none}}.wx .wx-rpb{display:flex;gap:8px;align-items:center;padding:6px 10px;background:#f0f2f5;border-top:1px solid #e9edef}.wx .wx-rpb>button{border:0;background:none;font-size:18px;color:#54656f;cursor:pointer;padding:4px 8px}.wx .wx-qt{display:block;border-left:4px solid #06cf9c;background:rgba(0,0,0,.06);border-radius:8px;padding:5px 8px;margin:0 0 5px;cursor:pointer;font-size:13px;line-height:1.35}.wx .wx-qt b{display:block;color:#059669;font-size:12px}.wx .wx-qt span{display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;opacity:.8}@keyframes wxFl{0%,60%{box-shadow:0 0 0 3px #fbbf24}100%{box-shadow:none}}.wx .wx-fl{animation:wxFl 1.6s ease}
  .wx .wx-row.sel,.wx .wx-row.sel.h-hot,.wx .wx-row.sel.h-late,.wx .wx-row.sel.h-active,.wx .wx-row.sel.h-slow,.wx .wx-row.sel.h-cx{background:#cdeedd!important;box-shadow:inset 4px 0 0 #00a884!important}.wx .wx-row.sel .wx-nm{font-weight:800}
  html.wxdk .wx .wx-row.sel,html.wxdk .wx .wx-row.sel[class*="h-"]{background:#1f4537!important;box-shadow:inset 4px 0 0 #00a884!important}
  .wx-fb{display:flex;align-items:center;gap:8px;margin:8px 12px 2px;padding:0 10px;height:40px;border-radius:10px;background:#f0f2f5;border:1.5px solid transparent;flex:none}.wx-fb:focus-within{background:#fff;border-color:#00a884}
  .wx-fb .ic{font-size:14px;opacity:.7}.wx-fb input{flex:1;min-width:0;border:0;background:transparent;font-size:14.5px;outline:none;color:inherit;height:100%}.wx-fb input::-webkit-search-cancel-button{display:none}.wx-fb button{border:0;background:none;font-size:15px;color:#54656f;cursor:pointer;padding:4px}
  .wx-fb .wx-addc{flex:none;background:#00a884;color:#fff;font-weight:800;font-size:12.5px;border-radius:8px;padding:6px 9px;white-space:nowrap}
  .wx.wx-fnd #wxSeg{display:none!important}html.wxdk .wx-fb{background:#202c33}html.wxdk .wx-fb:focus-within{background:#111b21}#wxFR .wx-fd{width:100%;text-align:left}
  .wx-fd small{display:block;font-weight:500;color:#667781;font-size:12px;margin-top:1px}#wxFR .wx-fd.sel{background:#cdeedd;box-shadow:inset 4px 0 0 #00a884}.wx-fd .tg{display:inline-block;align-self:flex-start;white-space:nowrap;margin-top:2px;font-size:11px;font-weight:700;padding:1px 6px;border-radius:6px;background:#e7f8f0;color:#0a7a55;margin-left:6px}.wx-fd .tg.o{background:#f1f2f4;color:#54656f}
  .wx .wx-top #wxDk{width:32px;height:32px;border-radius:50%;background:rgba(255,255,255,.16);color:#fff;font-size:15px;line-height:32px;flex:none}.wx-sp:active{background:rgba(255,255,255,.3)}
  .wx-top .wx-pill{background:rgba(255,255,255,.16);border:0;color:#fff;padding:4px 10px;font-size:12px;font-weight:600}.wx-top .wx-pill.g{background:#d9fdd3;color:#0f6e7e}.wx-top .wx-pill.o{background:#ffedd5;color:#9a3412}
  .wx-seg{background:#fff;padding:8px 12px;gap:6px;border-bottom:1px solid #f0f2f5}.wx-seg button{background:#f0f2f5;border:0;color:#54656f;padding:5px 12px;font-size:13px;font-weight:500}.wx-seg button.on{background:#d9fdd3;color:#0f6e7e;border:0}
  .wx-main{background:#fff}
  .wx-row{padding:8px 12px;gap:12px;border-bottom:0}.wx-row:active{background:#f5f6f6}.wx-av{width:46px;height:46px;font-size:15px;font-weight:600}
  .wx-nm{font-weight:500;font-size:16px;color:#111b21}.wx-sub{font-size:13.5px;color:#667781}.wx-tm{font-size:12px;color:#667781}.wx-dot{background:#25d366;color:#fff;min-width:20px;height:20px;line-height:20px;text-align:center;padding:0 6px;border-radius:10px;font-size:12px;font-weight:600}
  .wx-card.wx-lst{border:0;margin:0;padding:0}
  .wx-h{background:#fff;padding:10px 14px 2px;color:#0f6e7e;font-size:12.5px;font-weight:600;letter-spacing:.2px}.wx-h.r{color:#e5484d}
  .wx-tabs{background:#fff;border-top:1px solid #e9edef;padding:6px 0 calc(6px + env(safe-area-inset-bottom))}.wx-tabs button{color:#667781;font-size:12px;font-weight:500}.wx-tabs button.on{color:#111b21;font-weight:700}.wx-tabs i{display:table;margin:0 auto 2px;padding:2px 20px;border-radius:14px;font-size:18px}.wx-tabs button.on i{background:#d9fdd3}.wx-tabs b{background:#25d366;left:58%}
  .wx-chat{background:#efeae2 radial-gradient(circle at 12px 12px,rgba(11,20,26,.045) 1.4px,transparent 1.6px) 0 0/26px 26px}
  /* 🖥 PC (wide screen): the list stays on the left, the open chat on the right — like the admin Chats */
  @media (min-width:1000px){.wx{--lw:clamp(360px,32vw,460px)}.wx>*:not(.wx-chat):not(.wx-md):not(.wx-toast){width:var(--lw);max-width:var(--lw);box-sizing:border-box}.wx-tabs{border-right:1px solid var(--line)}.wx-main{border-right:1px solid var(--line)}
    .wx-chat{left:var(--lw);border-left:1px solid var(--line);animation:none}.wx-chat .bk{display:none}.wx::after{content:'💬 Pick a chat on the left';position:absolute;left:var(--lw);right:0;top:45%;text-align:center;color:#94a3b8;font-size:15px;font-weight:600;pointer-events:none}
    .wx-row.sel{background:#e7f8f0}html.wxdk .wx-row.sel{background:#103529}}
  .wx-ch{background:#0f6e7e;color:#fff;border:0;padding:calc(6px + env(safe-area-inset-top)) 8px 6px;gap:8px}.wx-ch .bk{color:#fff;font-size:28px;padding:0 2px 2px}.wx-ch .wx-nm{color:#fff;font-size:16.5px;font-weight:500}.wx-ch .wx-sub{color:rgba(255,255,255,.82);font-size:12px}
  .wx-mgr{margin:2px 8px;padding:5px 10px;border-radius:10px;font-size:11.5px;font-weight:600;line-height:1.3;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;background:#eef6ff;color:#1e3a8a}.wx-mgr-first{background:#dcfce7;color:#166534}.wx-mgr-late{background:#fff1e0;color:#9a3412}.wx-mgr-hold{background:#fee2e2;color:#b91c1c}html.wxdk .wx-mgr{background:#13202e;color:#cfe3ff}html.wxdk .wx-mgr-late{background:#33200d;color:#ffd6a8}
  .wx-row.h-hot{background:#effbf3;box-shadow:inset 3px 0 0 #22c55e}.wx-row.h-orange{background:#fff1e0;box-shadow:inset 3px 0 0 #f97316}.wx-row.h-late{background:#fff8e6;box-shadow:inset 3px 0 0 #f59e0b}.wx-row.h-active{background:#f3f8ff;box-shadow:inset 3px 0 0 #60a5fa}.wx-row.h-slow{background:#f6f7f9;box-shadow:inset 3px 0 0 #c4c9d1}.wx-row.h-cx{background:#f7f4ff;box-shadow:inset 3px 0 0 #a78bfa}.wx-row.h-biz{background:#f1f1f1;box-shadow:inset 3px 0 0 #9ca3af;opacity:.8}
  html.wxdk .wx-row.h-hot{background:#10261a}html.wxdk .wx-row.h-orange{background:#33200d}html.wxdk .wx-row.h-late{background:#2a220e}html.wxdk .wx-row.h-active{background:#0f1e2e}html.wxdk .wx-row.h-slow{background:#1a2026}html.wxdk .wx-row.h-cx{background:#201a33}html.wxdk .wx-row.h-biz{background:#1c1f22}
  .wx-lg{display:flex;gap:9px;flex-wrap:wrap;padding:5px 14px;font-size:11px;color:#667781}.wx-lg i{display:inline-block;width:8px;height:8px;border-radius:2px;margin-right:3px}
  .wx-new{display:inline-block;width:13px;height:13px;border-radius:50%;background:#22c55e;margin-right:6px;box-shadow:0 0 0 0 rgba(34,197,94,.55);animation:wxnew 1.6s infinite}@keyframes wxnew{0%{box-shadow:0 0 0 0 rgba(34,197,94,.55)}70%{box-shadow:0 0 0 9px rgba(34,197,94,0)}100%{box-shadow:0 0 0 0 rgba(34,197,94,0)}}
  .wx-tm{display:flex;gap:6px;padding:8px 12px 0}.wx-tm select{flex:0 0 40%;min-width:0;border:1px solid #d0d5dd;border-radius:10px;padding:8px;font-size:14px;background:#fff}.wx-tm input{flex:1;margin:0 !important}
  .wx .wx-rt{border:0;background:#fde4e4;color:#b3261e;border-radius:10px;padding:2px 8px;font-size:11.5px;font-weight:700;margin-left:4px}
  .wx .wx-ch .wx-ib{display:flex;flex-direction:column;align-items:center;justify-content:center;min-width:44px;height:42px;padding:0 4px;border-radius:12px;font-size:17px;line-height:1.05;background:rgba(255,255,255,.16);color:#fff;flex:none;border:0}.wx .wx-ch .wx-ib small{font-size:11px;font-weight:600;margin-top:2px;letter-spacing:.1px}.wx .wx-ch .wx-ib.g{background:#fff;color:#0f6e7e}
  .wx-ch .wx-mid{min-width:0;flex:1}.wx-ch .wx-nm{white-space:nowrap;overflow:hidden;text-overflow:ellipsis;display:block}
  .wx-mi{display:flex;gap:12px;align-items:center;width:100%;text-align:left;padding:12px 6px;border:0;background:none;border-bottom:1px solid #eef0f2;font:inherit;color:inherit}.wx-mi span{font-size:22px;width:32px;text-align:center}.wx-mi b{font-weight:600;font-size:15px;display:flex;flex-direction:column}.wx-mi small{font-weight:400;font-size:12.5px;color:#667781;margin-top:2px}
  html.wxdk .wx-mi{border-bottom-color:#222d34}html.wxdk .wx .wx-ch .wx-ib{background:rgba(255,255,255,.1)}html.wxdk .wx .wx-ch .wx-ib.g{background:#00a884;color:#fff}
  .wx-ch .wx-av{width:36px !important;height:36px !important}.wx-ch .wx-ic{background:rgba(255,255,255,.16);color:#fff;width:34px;height:34px}.wx-ch .wx-ic.g{background:#fff;color:#0f6e7e;font-weight:700}
  .wx-sw{background:#f0f2f5;border:0;padding:3px 12px;font-size:11.5px}
  .wx-msgs{background:transparent;padding:6px 0}.wx-day{display:table;margin:8px auto 6px;background:#fff;color:#54656f;border-radius:8px;padding:4px 10px;font-size:12px;font-weight:500;box-shadow:0 1px .5px rgba(11,20,26,.13)}
  .wx-ev{display:table;margin:5px auto;background:rgba(255,255,255,.85);color:#54656f;border-radius:8px;padding:3px 10px;font-size:11.5px;box-shadow:0 1px .5px rgba(11,20,26,.1)}
  .wx-b{max-width:82%;border-radius:8px;padding:6px 8px 4px 9px;font-size:14.2px;line-height:1.32;margin:1px 10px;box-shadow:0 1px .5px rgba(11,20,26,.13);color:#111b21}.wx-b.in{background:#fff;border:0;border-top-left-radius:0}.wx-b.out{background:#d9fdd3;border-top-right-radius:0}.wx-b.bot{background:#d9fdd3}.wx-b.tpl{background:#d9fdd3}
  .wx-b small{display:inline-block;float:right;margin:5px 0 0 10px;font-size:11px;color:#667781;line-height:1}.wx-b small .r{color:#53bdeb}.wx-b:after{content:"";display:block;clear:both}
  .wx-sug{border-top:0;box-shadow:0 -1px 0 #e9edef}
  .wx-bar{background:transparent;border:0;padding:6px 8px calc(8px + env(safe-area-inset-bottom));gap:6px;align-items:flex-end}
  .wx-tools{display:flex;gap:6px;padding:4px 8px 0}.wx .wx-tl{flex:1 1 0;min-width:0;display:flex;flex-direction:column;align-items:center;justify-content:center;height:42px;border:0;border-radius:12px;background:#fff;color:#3b4a54;font-size:16px;line-height:1.05;box-shadow:0 1px .5px rgba(11,20,26,.13);padding:0}.wx .wx-tl small{font-size:11px;font-weight:600;margin-top:1px;color:#54656f}.wx .wx-tl:disabled{opacity:.45}
  .wx .wx-tl.on{background:#dcfce7!important;color:#14532d!important}.wx-sl{max-height:260px;overflow-y:auto;background:#fff;border:1px solid #d9dde4;border-radius:14px;margin:4px 8px;box-shadow:0 -6px 20px rgba(0,0,0,.08)}.wx-sli{display:flex;gap:8px;align-items:center;padding:9px 10px;border-bottom:1px solid #f0f2f5;cursor:pointer}.wx-sli:last-child{border-bottom:0}.wx-slt{flex:1;min-width:0}.wx-slt b{color:#128c7e}.wx-slt span{font-weight:700}.wx-slt small{display:block;color:#667781;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;font-size:12.5px}.wx-sli button{border:0;background:#128c7e;color:#fff;border-radius:50%;width:38px;height:38px;font-size:16px;flex:none}.wx-sle{padding:10px 12px;color:#667781;font-size:13px}html.wxdk .wx-sl{background:#202c33;border-color:#2a3942}html.wxdk .wx .wx-tl{background:#202c33;color:#e9edef;box-shadow:none}html.wxdk .wx .wx-tl small{color:#aebac1}
  .wx-bar textarea{background:#fff;border-radius:24px;padding:10px 16px;box-shadow:0 1px .5px rgba(11,20,26,.13);font-size:15.5px}
  .wx-bar .wx-ic{width:44px;height:44px;background:#fff;color:#54656f;box-shadow:0 1px .5px rgba(11,20,26,.13);font-size:20px}.wx .wx-bar .snd,.wx .wx-bar #wxMic{background:#00a884;color:#fff;box-shadow:none}
  .wx-lock{background:#fff;box-shadow:0 1px .5px rgba(11,20,26,.13);margin:6px 8px calc(8px + env(safe-area-inset-bottom))}
  .wx-sk{border-radius:8px}
  .wx-qm{display:flex;gap:6px;align-items:center;overflow-x:auto;padding:5px 8px;background:#fff;border-top:1px solid #e9edef}.wx-qm span{flex:none;font-size:13px}.wx-qm button{flex:none;background:#f0f2f5;color:#111b21;border-radius:999px;padding:0 12px;min-height:28px;font-size:12.5px;font-weight:600;white-space:nowrap}.wx-qm button:active{background:#d9fdd3}
  `;


  // ---------------------------------------------------------------- dark mode (night use) — Auto follows the phone, or force Light / Dark
  const DARK_CSS = `
  html.wxdk .wx{--ink:#e9edef;--mut:#8696a0;--line:#222d34;--bg:#0b141a;--g:#00a884;--gd:#00a884}
  html.wxdk .wx,html.wxdk .wx-main{background:#0b141a;color:#e9edef}
  html.wxdk .wx-top{background:#1f2c34}html.wxdk .wx-top h1{color:#e9edef}
  html.wxdk .wx-sp,html.wxdk .wx-top .wx-sp{background:rgba(255,255,255,.1);border:0;color:#e9edef}
  html.wxdk .wx-pill{background:#1f2c34;border-color:#222d34;color:#e9edef}html.wxdk .wx-top .wx-pill{background:rgba(255,255,255,.1);color:#e9edef}
  html.wxdk .wx-pill.g,html.wxdk .wx-top .wx-pill.g{background:#103529;border-color:#14532d;color:#86efac}html.wxdk .wx-pill.o,html.wxdk .wx-top .wx-pill.o{background:#3a2410;border-color:#5b3412;color:#fdba74}
  html.wxdk .wx-seg{background:#111b21;border-bottom-color:#222d34}html.wxdk .wx-seg button{background:#1f2c34;color:#aebac1;border-color:#222d34}html.wxdk .wx-seg button.on{background:#103529;color:#00a884;border-color:#103529}
  html.wxdk .wx-row:active{background:#182229}html.wxdk .wx-nm{color:#e9edef}html.wxdk .wx-sub,html.wxdk .wx-tm{color:#8696a0}
  html.wxdk .wx-h{background:transparent;color:#00a884}html.wxdk .wx-h.r{color:#f87171}
  html.wxdk .wx-tabs{background:#111b21;border-top-color:#222d34}html.wxdk .wx-tabs button{color:#8696a0}html.wxdk .wx-tabs button.on{color:#e9edef}html.wxdk .wx-tabs button.on i{background:#103529}
  html.wxdk .wx-card{background:#111b21;border-color:#222d34;color:#e9edef}
  html.wxdk .wx-chip.g{background:#103529;color:#86efac}html.wxdk .wx-chip.o{background:#3a2410;color:#fdba74}html.wxdk .wx-chip.b{background:#10294d;color:#93c5fd}html.wxdk .wx-chip.p{background:#2a1f4d;color:#c4b5fd}html.wxdk .wx-chip.r{background:#4a1d1d;color:#fca5a5}html.wxdk .wx-chip.m{background:#1f2c34;color:#aebac1}
  html.wxdk .wx .wx-btn.gh{background:#1f2c34;color:#e9edef;border-color:#2a3942}html.wxdk .wx .wx-btn.r{background:#1f2c34;color:#f87171;border-color:#5b2323}
  html.wxdk .wx-banner.y{background:#3a3210;color:#fde68a}html.wxdk .wx-banner.b{background:#10294d;color:#93c5fd}html.wxdk .wx-banner.g{background:#103529;color:#86efac}
  html.wxdk .wx-chat{background:#0b141a radial-gradient(circle at 12px 12px,rgba(255,255,255,.035) 1.4px,transparent 1.6px) 0 0/26px 26px}
  html.wxdk .wx-ch{background:#1f2c34;border-bottom-color:#222d34}html.wxdk .wx-ch .wx-ic{background:rgba(255,255,255,.1);color:#e9edef}html.wxdk .wx-ch .wx-ic.g{background:#00a884;color:#fff}
  html.wxdk .wx-sw{background:#111b21;border-bottom-color:#222d34;color:#8696a0}html.wxdk .wx-sw b{color:#e9edef}
  html.wxdk .wor-sh{background:#111b21;color:#e9edef}
  html.wxdk .wx-day{background:#182229;color:#8696a0;box-shadow:none}html.wxdk .wx-ev{background:rgba(24,34,41,.92);color:#8696a0;box-shadow:none}
  html.wxdk .wx-b{color:#e9edef;box-shadow:none}html.wxdk .wx-b.in{background:#202c33;border-color:#202c33}html.wxdk .wx-b.out,html.wxdk .wx-b.bot,html.wxdk .wx-b.tpl{background:#005c4b;border-color:#005c4b}html.wxdk .wx-b small{color:#9db0ba}html.wxdk .wx-b small .r{color:#53bdeb}
  html.wxdk .wx-sug{background:#111b21;border-top-color:#222d34;box-shadow:0 -1px 0 #222d34}html.wxdk .wx-sug .bar{background:#103529}html.wxdk .wx-sug .t{color:#e9edef}html.wxdk .wx-sug button.x{background:#1f2c34;color:#aebac1}
  html.wxdk .wx-lock{background:#1f2c34;color:#aebac1;box-shadow:none}
  html.wxdk .wx-bar{background:#0b141a;border-top-color:#222d34}html.wxdk .wx-bar textarea{background:#202c33;color:#e9edef;box-shadow:none}html.wxdk .wx-bar .wx-ic{background:#202c33;color:#aebac1;box-shadow:none}
  html.wxdk .wx-qm{background:#111b21;border-top-color:#222d34}html.wxdk .wx-qm button{background:#1f2c34;color:#e9edef}html.wxdk .wx-qm button:active{background:#103529}
  html.wxdk .wx-md{background:rgba(0,0,0,.62)}html.wxdk .wx-sh{background:#111b21;color:#e9edef}
  html.wxdk .wx-in,html.wxdk .wx input,html.wxdk .wx textarea,html.wxdk .wx select{background:#1f2c34;border-color:#2a3942;color:#e9edef}
  html.wxdk .wx-res button{border-color:#2a3942;color:#e9edef}html.wxdk .wx-res button.on{background:#103529;color:#86efac;border-color:#00a884}
  html.wxdk .wx-fo button{background:#1f2c34;color:#e9edef}html.wxdk .wx-fo button.on{background:#e9edef;color:#111b21}html.wxdk .wx-fo button.cl{background:#103529;color:#86efac}
  html.wxdk .wx-bubp{background:#005c4b}html.wxdk .wx-bar2{background:#2a3942}html.wxdk .wx-lbd.me{background:#103529}
  html.wxdk .wx-win .c{background:#1f2c34;color:#e9edef}html.wxdk .wx-th{background:#202c33}
  html.wxdk .wx-sk{background:linear-gradient(90deg,#182229 25%,#202c33 50%,#182229 75%);background-size:200% 100%}
  html.wxdk .wpr-sh{background:#111b21;color:#e9edef}html.wxdk .wpr-x{background:#1f2c34;color:#aebac1}html.wxdk .wpr-sb input{background:#1f2c34;border-color:#2a3942;color:#e9edef}
  html.wxdk .wpr-chip{background:#1f2c34;border-color:#2a3942;color:#e9edef}html.wxdk .wpr-chip.on{background:#103529;color:#86efac;border-color:#00a884}
  html.wxdk .wpr-note{color:#8696a0}html.wxdk .wpr-row{border-bottom-color:#222d34}html.wxdk .wpr-row.sel{background:#14262b}html.wxdk .wpr-th{background:#202c33}
  html.wxdk .wpr-nt{color:#aebac1}html.wxdk .wpr-og{color:#8696a0}html.wxdk .wpr-ch{background:#202c33;color:#aebac1}html.wxdk .wpr-rk{background:#103529;color:#86efac}html.wxdk .wpr-why{color:#86efac}
  html.wxdk .wpr-empty b{color:#e9edef}html.wxdk .wpr-ft{background:#111b21;border-top-color:#222d34}html.wxdk .wpr-seg{background:#202c33}html.wxdk .wpr-seg button{color:#aebac1}html.wxdk .wpr-seg button.on{background:#2a3942;color:#e9edef}
  html.wxdk .wpr-pend,html.wxdk .wpr-pt{background:#111b21;border-top-color:#222d34;color:#8696a0}html.wxdk .wpr-pc{background:#1f2c34;border-color:#222d34}html.wxdk .wpr-pcx{background:#2a3942;color:#aebac1}
  html.wxdk .wpr-snd.again{background:#202c33;color:#aebac1}html.wxdk .wpr-snd.done{background:#103529;color:#86efac}
  `;
  const THEME_LIGHT = '#0f6e7e', THEME_DARK = '#111b21';   // the colour of the phone's top bar (not green, so it is not mistaken for the call bar)
  function themeMode() { try { const m = localStorage.getItem('wa_theme'); return m === 'light' || m === 'dark' ? m : 'auto'; } catch (e) { return 'auto'; } }
  function themeIsDark() { const m = themeMode(); return m === 'dark' || (m === 'auto' && !!(window.matchMedia && matchMedia('(prefers-color-scheme: dark)').matches)); }
  function themeApply() {
    if (!document.getElementById('wxDark')) { const s = document.createElement('style'); s.id = 'wxDark'; s.textContent = DARK_CSS; document.head.appendChild(s); }
    const d = themeIsDark(); document.documentElement.classList.toggle('wxdk', d);
    let m = document.querySelector('meta[name="theme-color"]'); if (!m) { m = document.createElement('meta'); m.name = 'theme-color'; document.head.appendChild(m); } m.content = d ? THEME_DARK : THEME_LIGHT;
    const b = document.getElementById('wxDk'); if (b) b.textContent = d ? '☀️' : '🌙';
    const l = document.getElementById('wxLk'); if (l) l.textContent = themeMode() === 'auto' ? 'Auto (phone)' : (themeMode() === 'dark' ? 'Dark 🌙' : 'Light ☀️');
  }
  function themeSet(m) { try { localStorage.setItem('wa_theme', m); } catch (e) { } themeApply(); }
  function themeNext() { themeSet({ auto: 'dark', dark: 'light', light: 'auto' }[themeMode()]); }
  try { if (window.matchMedia) matchMedia('(prefers-color-scheme: dark)').addEventListener('change', themeApply); } catch (e) { }

  function start(root) {
    if (!document.getElementById('wxCss')) { const s = document.createElement('style'); s.id = 'wxCss'; s.textContent = CSS; document.head.appendChild(s); }
    // 📐 fluid + compact: sizes follow the screen width (clamp), chat room tighter
    if (!document.getElementById('wxFluid')) { const s = document.createElement('style'); s.id = 'wxFluid'; s.textContent =
      '@media(max-width:560px){.wx .wx-top{gap:5px;padding-left:8px;padding-right:8px}.wx .wx-top h1{min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:clamp(15px,4.6vw,19px)}.wx .wx-top .wx-sp{width:30px;height:30px;flex:none}.wx .wx-top .wx-sp.wx-pc{width:auto;padding:0 7px;gap:4px;font-size:12px;flex:none}.wx .wx-top .wx-pill{padding:3px 7px;font-size:11px;flex:none}.wx .wx-tmt{display:none}.wx .wx-top #wxDk{width:30px;height:30px;line-height:30px}}@media(max-width:340px){.wx .wx-top{gap:4px;padding-left:6px;padding-right:6px}.wx .wx-top .wx-pill{padding:3px 5px}.wx .wx-top .wx-sp.wx-pc{padding:0 5px}}' +
      '.wx .wx-ch{padding:calc(clamp(3px,1vw,6px) + env(safe-area-inset-top)) clamp(4px,1.6vw,8px) clamp(3px,1vw,6px);gap:clamp(5px,1.8vw,8px)}.wx .wx-ch .wx-av{width:clamp(30px,8.5vw,36px)!important;height:clamp(30px,8.5vw,36px)!important}.wx .wx-ch .wx-nm{font-size:clamp(14px,4vw,16px)}.wx .wx-ch .wx-ic{width:clamp(30px,8.4vw,34px);height:clamp(30px,8.4vw,34px)}'
      + '.wx .wx-b{font-size:clamp(13px,3.7vw,14.2px);line-height:1.28;padding:clamp(4px,1.2vw,6px) clamp(6px,2vw,8px) 3px;margin:1px clamp(6px,2.4vw,10px);max-width:84%}.wx .wx-b small{font-size:clamp(9.5px,2.6vw,11px)}.wx .wx-day{margin:5px auto 3px;padding:2px 9px;font-size:clamp(10.5px,3vw,12px)}.wx .wx-ev{margin:3px auto;padding:2px 9px;font-size:clamp(10.5px,2.9vw,11.5px)}.wx .wx-msgs{padding:3px 0}'
      + '.wx .wx-tools{gap:clamp(3px,1vw,6px);padding:3px clamp(5px,1.6vw,8px) 0}.wx .wx-tl{height:clamp(32px,8.6vw,40px);font-size:clamp(14px,4vw,16px);border-radius:10px}.wx .wx-tl small{font-size:clamp(8.5px,2.4vw,10.5px)}'
      + '.wx .wx-bar{padding:4px clamp(5px,1.6vw,8px) calc(5px + env(safe-area-inset-bottom));gap:clamp(4px,1.2vw,6px)}.wx .wx-bar textarea{padding:clamp(6px,1.8vw,9px) clamp(11px,3.4vw,15px);font-size:clamp(15px,4vw,15.5px)}.wx .wx-bar .wx-ic{width:clamp(38px,10.5vw,44px);height:clamp(38px,10.5vw,44px);font-size:clamp(17px,5vw,20px)}'
      + '.wx .wx-sug .r{padding:3px 8px}.wx .wx-sug button{min-height:28px}.wx .wx-rd div{padding:2px 10px;font-size:clamp(11px,3.1vw,12.5px)}'
      + '.wx .wx-row{padding:clamp(5px,1.5vw,8px) clamp(8px,2.6vw,12px);gap:clamp(8px,2.6vw,12px)}.wx .wx-row .wx-av{width:clamp(38px,11vw,46px);height:clamp(38px,11vw,46px);font-size:clamp(13px,3.8vw,15px)}.wx .wx-nm{font-size:clamp(14px,4vw,16px)}.wx .wx-sub{font-size:clamp(12px,3.4vw,13.5px)}.wx .wx-chip{font-size:clamp(9.5px,2.7vw,11px);padding:1px 7px}'
      + '.wx .wx-ch .wx-mid{overflow:hidden}.wx #wxOs{min-width:0;max-width:100%;overflow:hidden}.wx #wxOs>*{max-width:100%;box-sizing:border-box;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}'
      + '#wxQk{padding:2px clamp(5px,1.6vw,8px)}#wxQk button{font-size:clamp(11.5px,3.2vw,13px);padding:3px 10px}';
      document.head.appendChild(s); }
    themeApply();
    try { if (!window.WaNotices) { const sc = document.createElement('script'); sc.src = 'assets/js/wa_notices.js?v=5'; document.head.appendChild(sc); } } catch (e) { }   // 🔔 "X took over your chat" bar (your own chats only)
    root.innerHTML = ''; const R = document.createElement('div'); R.className = 'wx'; root.appendChild(R);
    const EMB = new URLSearchParams(location.search).get('embed') === '1'; if (EMB) { R.classList.add('emb'); document.documentElement.classList.add('wx-emb'); }
    const CXID = EMB ? (Number(new URLSearchParams(location.search).get('cx')) || 0) : 0; if (CXID) R.classList.add('cxm');
    const FBM = EMB && new URLSearchParams(location.search).get('fb') === '1'; if (FBM) R.classList.add('cxm', 'fbm');   // 💬 the chat inside the Feedback page: the Complaints-style chat (no sales tools) and NO suggestions / rescue / price-chart bars   // 🎫 inside a complaint ticket: voice + attach + ✨ Replies (Claude's suggestion + the complaint pre-made messages); no sales tools   // 🎫 ONE chat inside another page (the complaint ticket): the same chat box — voice notes, photos, videos, "/" quick replies, pre-made messages — no list
    const S = { tab: 'chats', filter: '', chats: [], counts: {}, stats: {}, cfg: { unans_min: 3, target: 5, sound: true }, me: {}, results: [], mentions: [], reminders: [], fetched: 0, loaded: false,
      hist: { rows: [], page: 0, more: false, q: '', f: '', total: 0, loading: false, sel: new Set(), selOn: false }, board: null, cur: null, sound: (localStorage.getItem('wa_sound') || '1') === '1', seen: null, quick: null, tpls: null, gallery: null, push: null };
    const $ = (q, r) => (r || R).querySelector(q);
    let audioCtx = null;

    // ------------------------------------------------------------------ sound + feedback
    function ctx() { try { if (!audioCtx) audioCtx = new (window.AudioContext || window.webkitAudioContext)(); if (audioCtx.state === 'suspended') audioCtx.resume(); } catch (e) { } return audioCtx; }
    function tone(freqs, dur, vol) {
      if (!S.sound) return; const a = ctx(); if (!a) return; let t = a.currentTime;
      freqs.forEach((f) => { const o = a.createOscillator(), g = a.createGain(); o.type = 'sine'; o.frequency.value = f; g.gain.setValueAtTime(0, t); g.gain.linearRampToValueAtTime(vol || .15, t + .02); g.gain.exponentialRampToValueAtTime(.0001, t + dur); o.connect(g); g.connect(a.destination); o.start(t); o.stop(t + dur + .02); t += dur * .75; });
    }
    const beepNew = () => { tone([880, 1175], .16, .12); try { navigator.vibrate && navigator.vibrate([60, 40, 60]); } catch (e) { } };
    const chime = () => { tone([523, 659, 784, 1047], .22, .18); try { navigator.vibrate && navigator.vibrate([40, 30, 40, 30, 90]); } catch (e) { } };
    document.addEventListener('touchstart', ctx, { once: true, passive: true }); document.addEventListener('click', ctx, { once: true });
    // 🔔 ORDER RING (owner, 25 Nov): a website order that came for ME rings like a till and shows a banner on top; tap = the customer's chat. Asked every 20 s while the app is on screen (tms.ring gives each order once).
    const cashRing = () => { tone([1319, 1568], .12, .2); setTimeout(() => tone([2093, 2637], .5, .22), 190); try { navigator.vibrate && navigator.vibrate([80, 50, 80, 50, 200]); } catch (e) { } };
    let ringQ = [], ringOn = false;   // one pop-up at a time: a second order waits for the first to leave
    function orderRing(x) { ringQ.push(x); if (!ringOn) ringNext(); }
    function ringNext() {
      const x = ringQ.shift(); if (!x) { ringOn = false; return; } ringOn = true; cashRing();
      if (!document.getElementById('wxRingCss')) { const st = document.createElement('style'); st.id = 'wxRingCss'; st.textContent = '.wx-ring{position:fixed;left:10px;right:10px;top:calc(10px + env(safe-area-inset-top,0px));z-index:99999;max-width:520px;margin:0 auto;background:#14532d;color:#fff;border-radius:16px;box-shadow:0 8px 28px rgba(0,0,0,.35);overflow:hidden;cursor:pointer;transform:translateY(-160%);transition:transform .35s cubic-bezier(.2,.9,.3,1.2)}.wx-ring.show{transform:translateY(0)}.wx-ring .in{display:flex;gap:10px;align-items:center;padding:12px 8px 12px 14px}.wx-ring b{display:block;font-size:16px}.wx-ring small{display:block;font-size:12.5px;color:#bbf7d0;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.wx-ring .x{flex:none;font:inherit;font-size:18px;font-weight:800;width:38px;height:38px;border-radius:50%;border:0;background:rgba(255,255,255,.16);color:#fff;cursor:pointer}.wx-ring .bar{height:4px;background:#86efac;transform-origin:left}.wx-ring.show .bar{animation:wxring 10s linear forwards}@keyframes wxring{to{transform:scaleX(0)}}@media (prefers-reduced-motion:reduce){.wx-ring{transition:none}.wx-ring.show .bar{animation:none}}'; document.head.appendChild(st); }
      const b = document.createElement('div'); b.className = 'wx-ring'; b.setAttribute('role', 'status');
      b.innerHTML = '<div class="in"><span style="font-size:28px;flex:none">💰</span><span style="flex:1;min-width:0"><b>New order · ₹' + Math.round(x.total || 0).toLocaleString('en-IN') + '</b><small>' + esc((x.customer || '') + ' · ' + (x.number || '') + (x.type ? ' · ' + x.type.charAt(0).toUpperCase() + x.type.slice(1) : '')) + '</small></span><button type="button" class="x" data-rx="1" aria-label="Close">✕</button></div><div class="bar"></div>';
      let done = false; const shut = () => { if (done) return; done = true; clearTimeout(tm); b.classList.remove('show'); setTimeout(() => { b.remove(); ringNext(); }, 380); };
      const tm = setTimeout(shut, 10000);   // owner (25 Nov): it leaves by itself after 10 seconds; ✕ closes it at once; a tap opens the customer's chat
      b.onclick = (e) => { const cross = !!e.target.closest('[data-rx]'); shut(); if (!cross) { try { if (x.phone) openChat(x.phone); } catch (er) { } } };
      document.body.appendChild(b); const on = () => b.classList.add('show'); requestAnimationFrame(() => requestAnimationFrame(on)); setTimeout(on, 250);   // also by a timer: an animation frame may never come (a screen that just woke up)
    }
    let ringAfter = -1; if (!EMB) setInterval(() => { if (document.hidden) return; api.get('tms.ring', { after: ringAfter }).then((d) => { (d && d.rows || []).forEach((x) => orderRing(x)); if (d && d.max != null) ringAfter = Math.max(ringAfter, +d.max || 0); S.unpaidAt = (d && d.rows && d.rows.length) ? 0 : S.unpaidAt; }).catch(() => { }); }, 20000);
    function toast(m, bad) { const t = document.createElement('div'); t.className = 'wx-toast' + (bad ? ' bad' : ''); t.textContent = m; R.appendChild(t); setTimeout(() => t.remove(), bad ? 5000 : 2200); }
    function sheet(title, onClose) {
      if (S.cur && S.cur.sg && S.cur.sg.counting) { suggStop(); S.auDone[S.cur.phone + ':' + S.cur.sg.li] = 1; suggDraw(); }
      const m = document.createElement('div'); m.className = 'wx-md'; m.innerHTML = `<div class="wx-sh"><h3><span>${esc(title)}</span><button type="button" aria-label="Close">✕</button></h3><div class="wx-sc"></div></div>`;
      R.appendChild(m); const shut = () => { if (!m.isConnected) return false; m.remove(); if (onClose) onClose(); return true; };
      const close = () => { if (shut() && history.state && history.state.wxSheet) { S.popSkip = (S.popSkip || 0) + 1; history.back(); } };
      m._shut = shut; try { const st = { wxSheet: 1, wxChat: history.state && history.state.wxChat }; if (S.reuseSheet && history.state && history.state.wxSheet) history.replaceState(st, ''); else history.pushState(st, ''); } catch (e) { } S.reuseSheet = 0;   // phone Back closes this sheet first
      m.onclick = (e) => { if (e.target === m) close(); }; m.querySelector('button').onclick = close;
      return { el: m, body: m.querySelector('.wx-sc'), close, title: (t) => { m.querySelector('h3 span').textContent = t; } };
    }

    // ------------------------------------------------------------------ data
    // 🙋 Requests: new chats not given to anybody yet — any salesperson takes one; once a chat has an owner it leaves this list
    async function loadReq() {
      S.reqAt = Date.now();
      try { const r = await api.get('wq.req_list'); const n = r.items || [], lt = r.late || []; const key = (a) => JSON.stringify(a.map((x) => x.phone + '|' + (x.mins ?? x.waiting_min)));
        const nk = JSON.stringify((r.needs || []).map((x) => x.phone + x.level + (x.own ? 1 : 0) + Math.floor((x.sec || 0) / 60))); const ch = key(n) !== key(S.req || []) || key(lt) !== key(S.reqLate || []) || nk !== S.needsKey; S.needsKey = nk;
        if (S.req && S.sound !== false && n.some((x) => !S.req.some((y) => y.phone === x.phone))) beepNew();   // 🔔 a new request came in
        S.req = n; S.reqLate = lt; S.needs = r.needs || []; try { needPop(); } catch (e) { } S.needsHold = +r.needs_hold || 0; S.needsHoldCx = +r.needs_hold_cx || 0; S.holdItems = r.needs_hold_items || []; S.holdAt = Date.now(); S.reqMin = r.late_min || 4; { const rk = JSON.stringify((r.rescue || []).map((x) => x.phone + '|' + x.tier)); if (rk !== S.rescueKey) { S.rescueKey = rk; if (S.tab === 'chats' && S.filter === 'rescue' && (!S.cur || wide())) pend = 1; } S.rescue = r.rescue || []; S.rescueMine = r.rescue_mine || []; S.rescueCfg = r.rescue_cfg || null; S.rescueOn = !!r.rescue_member; }
        if (ch && S.tab === 'chats' && (!S.cur || wide())) { if (held()) pend = 1; else drawList(); } } catch (e) { }
    }
    // ⚡ small "Accept" pop-up: a red / orange chat nobody has taken for 45 s. It asks the server every second and goes away by itself the moment somebody accepts (or answers). ✕ closes it for me only.
    function needPop() {
      const no = S.popNo || (S.popNo = {}), L = (S.needs || []).filter((x) => !x.own && !x.holder && !no[x.key] && (x.sec || 0) >= 45);   // 🏪 auto assign: only 🔴 ready-to-pay pops up, AT ONCE, for everyone — first Accept wins, it leaves everyone else's screen within a second
      const old = R.querySelector('.wx-np'), x = L[0];
      const stop = () => { clearInterval(S.npT); S.npT = 0; const e = R.querySelector('.wx-np'); if (e) e.remove(); };
      if (!x) { if (old) stop(); return; }
      if (old && old.dataset.p === x.phone) return;
      stop(); const el = document.createElement('div'); el.className = 'wx-np'; el.dataset.p = x.phone;
      el.style.cssText = 'position:absolute;left:50%;bottom:calc(100px + env(safe-area-inset-bottom));transform:translateX(-50%);z-index:60;max-width:min(92%,380px);background:#0f172a;color:#fff;border-radius:14px;padding:8px 10px;display:flex;align-items:center;gap:8px;box-shadow:0 6px 20px rgba(0,0,0,.3);font-size:13px';
      el.innerHTML = '<span style="min-width:0;flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">' + (x.level === 'red' ? '🔴 ' : '🟠 ') + esc(x.name || pretty(x.phone)) + ' needs you now</span><button type="button" data-a style="border:0;border-radius:10px;padding:7px 12px;background:#16a34a;color:#fff;font-weight:700;min-height:34px">Accept</button><button type="button" data-x aria-label="Close" style="border:0;background:transparent;color:#cbd5e1;font-size:18px;min-width:32px;min-height:34px">✕</button>';
      R.appendChild(el); if (S.sound !== false) { try { beepNew(); } catch (e) { } }
      el.querySelector('[data-x]').onclick = () => { no[x.key] = 1; stop(); };
      el.querySelector('[data-a]').onclick = async (ev) => { ev.target.disabled = true; ev.target.textContent = '…'; try { await api.post('wq.need_take', { phone: x.phone }); S.needs = (S.needs || []).filter((y) => y.phone !== x.phone); stop(); await loadReq(); openChat(x.phone); } catch (er) { toast(er.message || 'Somebody already took this', true); S.needs = (S.needs || []).filter((y) => y.phone !== x.phone); stop(); loadReq(); } };
      let busy = 0; S.npT = setInterval(async () => { if (busy || document.hidden) return; busy = 1; try { const d = await api.get('wq.need_ping', { phone: x.phone }); if (!d.available) { S.needs = (S.needs || []).filter((y) => y.phone !== x.phone); if (R.querySelector('.wx-np')) { stop(); toast('✅ This query got accepted'); } else stop(); } } catch (e) { /* try again next second */ } busy = 0; }, 1000);
    }
    // ⚠ my customers' complaint tickets (read-only — the Complaint team handles them): status, who answered last, Claude's line (bd.cx_wa_board)
    async function loadCxB() { try { S.cxB = await api.get('bd.cx_wa_board', { f: 'all' }); } catch (e) { S.cxB = { items: [], err: e.message }; } if (S.tab === 'chats' && S.filter === 'cx' && !S.cur) drawList(); }
    function drawCxB() {
      const M = $('#wxM'), d = S.cxB; if (!d) { M.innerHTML = '<div class="wx-sk"></div><div class="wx-sk"></div>'; return; }
      const AI = { not_solved: ['#fee2e2', '#7f1d1d', '🔴 Not solved'], in_progress: ['#fef3c7', '#78350f', '🟡 In progress'], solved: ['#dcfce7', '#14532d', '🟢 Solved'] };
      const ago = (t) => { if (!t) return ''; const m = Math.max(0, Math.round((Date.now() - new Date(String(t).replace(' ', 'T')).getTime()) / 60000)); return m < 60 ? m + ' min ago' : m < 1440 ? Math.floor(m / 60) + ' h ago' : Math.floor(m / 1440) + ' d ago'; };
      M.innerHTML = '<div style="padding:10px 12px 2px"><button type="button" id="wxCxNew" style="width:100%;padding:12px;border-radius:14px;border:0;background:#00a884;color:#fff;font:inherit;font-weight:800;font-size:15px;cursor:pointer">＋ Raise a complaint</button><div style="font-size:12px;color:#667781;margin-top:5px;text-align:center">Any customer — just the phone number. It goes straight to the Complaint team (no group needed).</div></div>'
        + '<div class="wx-h">🎫 Complaints of my customers · ' + d.items.length + ' <small style="font-weight:600;text-transform:none;letter-spacing:0">(read-only — the Complaint team replies)</small></div>' + (d.err ? '<div class="wx-empty">' + esc(d.err) + '</div>' : d.items.length ? '<div class="wx-card wx-lst">' + d.items.map((x) => { const a = x.ai ? AI[x.ai.state] || AI.in_progress : null; return `<div data-p="${esc(x.phone)}" style="padding:11px 14px;border-bottom:1px solid var(--line);cursor:pointer;${x.flag ? 'background:#fff7f7' : ''}"><div style="display:flex;gap:6px;align-items:baseline;flex-wrap:wrap"><b style="font-family:ui-monospace,Menlo,monospace;background:#eef2ff;color:#3730a3;border-radius:6px;padding:0 5px;font-size:12px">${esc(x.code)}</b><b>${esc(x.name)}</b><span style="color:var(--mut);font-size:13px">${x.icon} ${esc(x.problem)} · ${esc(x.owner)}</span></div><div style="font-size:12.5px;color:var(--mut);margin-top:2px">${x.status === 'resolved' || x.status === 'closed' ? '✅ ' + esc(x.status) + ' · ' : ''}${x.status === 'reopened' ? '<b style="color:#c2410c">🔁 re-opened' + (x.repeat ? ' (repeat ×' + x.repeat.n + ')' : '') + '</b> · ' : ''}${x.flag ? '<b style="color:#c2410c">❌ waiting for a reply</b> · ' : ''}${x.last_out ? 'last reply ' + esc(x.last_who || '') + ' ' + ago(x.last_out) : 'no reply yet'}</div>${a ? `<div style="margin-top:5px;font-size:12.5px;border-radius:9px;padding:5px 8px;background:${a[0]};color:${a[1]}">🤖 <b>${a[2]}</b> — ${esc(x.ai.line)}</div>` : ''}</div>`; }).join('') + '</div>' : '<div class="wx-empty"><b>🎉</b>None of your customers has an open complaint.</div>');
      M.onclick = (e) => { if (e.target.closest('#wxCxNew')) { if (!window.CXR) { toast('Refresh the page and try again.', true); return; } CXR.open({ askCustomer: true, source: 'whatsapp', onDone: () => loadCxB() }); return; } const p = e.target.closest('[data-p]'); if (p && p.dataset.p) openChat(p.dataset.p); };
    }

    // 📨 Rescue message sheet: an AI-written draft (copy it into the chat — works inside the 24-hour window) and the owner's approved messages (work after 24 hours too: one tap sends it)
    async function rescueMsg(phone, name) {
      const sh = sheet('Message ' + (name || 'the customer')), B = sh.body; B.innerHTML = '<div class="wx-sk"></div><div class="wx-sk"></div>';
      let t = null; try { t = await api.get('wq.rescue_templates', { phone }); } catch (er) { B.innerHTML = '<div class="wx-empty"><b>⚠</b>' + esc(er.message) + '</div>'; return; }
      const items = t.items || [];
      const draw = (draft, busy) => {
        B.innerHTML = '<div style="padding:12px 14px"><div style="font-weight:800;margin-bottom:6px">✨ A message written for this chat</div>'
          + (draft ? `<textarea id="wxRd" rows="5" style="width:100%;border:1px solid #d1d5db;border-radius:10px;padding:10px;font-size:15px">${esc(draft)}</textarea><div style="display:flex;gap:8px;margin-top:8px"><button type="button" id="wxRc" class="wx-btn" style="flex:1;min-height:44px">Copy</button><button type="button" id="wxRw" class="wx-btn" style="flex:1;min-height:44px;background:#fff;color:#111827;border:1px solid #d1d5db">Write again</button></div><div style="font-size:12.5px;color:#6b7280;margin-top:6px">Copy it, open the chat and paste. This works while the customer's 24-hour window is open.</div>`
            : `<button type="button" id="wxRw" class="wx-btn" style="width:100%;min-height:46px" ${busy ? 'disabled' : ''}>${busy ? 'Writing…' : '✨ Write a message for me'}</button>`)
          + '</div><div style="padding:4px 14px 14px;border-top:1px solid var(--line)"><div style="font-weight:800;margin:10px 0 6px">📨 Approved messages — send after 24 hours too</div>'
          + (items.length ? items.map((x) => `<div style="border:1px solid var(--line);border-radius:12px;padding:10px;margin-bottom:8px;${x.topic === t.best ? 'background:#f0fdf4;border-color:#86efac' : ''}"><div style="font-weight:800;font-size:13px">${x.topic === t.best ? '⭐ Best for this chat · ' : ''}${esc(x.title)}</div><div style="font-size:14px;line-height:1.4;margin:4px 0 8px;white-space:pre-wrap">${esc(x.preview)}</div><button type="button" data-send="${x.id}" class="wx-btn" style="min-height:42px;width:100%">Send this message</button></div>`).join('')
            : '<div style="font-size:13.5px;color:#6b7280">No approved message yet. The owner sends them to Meta from WhatsApp → Rescue team &amp; settings → Messages; Meta usually approves within minutes to a day.</div>') + '</div>';
        const w = $('#wxRw', B); if (w) w.onclick = async () => { draw('', true); try { const r = await api.post('wq.rescue_draft', { phone }); draw(r.text || '', false); } catch (er) { toast(er.message, true); draw('', false); } };
        const c = $('#wxRc', B); if (c) c.onclick = async () => { const v = ($('#wxRd', B) || {}).value || ''; try { await navigator.clipboard.writeText(v); toast('Copied ✓ — paste it in the chat'); } catch (e) { const ta = $('#wxRd', B); if (ta) { ta.select(); document.execCommand('copy'); toast('Copied ✓'); } } };
        B.querySelectorAll('[data-send]').forEach((b) => { b.onclick = async () => { if (!confirm('Send this message to ' + (name || 'the customer') + '?')) return; b.disabled = true; b.textContent = 'Sending…';
          try { await api.post('wa.tpl_send', { phone, id: +b.dataset.send, vars: [t.name || 'there'] }); toast('Sent ✓'); sh.close(); loadList(true); } catch (er) { toast(er.message, true); b.disabled = false; b.textContent = 'Send this message'; } }; });
      };
      draw('', false);
    }
    // 🛟 Rescue (only for the people the owner put on the Rescue team). Two tabs: "To take" = interested customers nobody followed up (most urgent first), "I took" = the ones this person took
    // (an order → ✅; after the decide days with no order → "decide": not a chance, or keep working). "Not a chance" asks why, then the AI double-checks it.
    // 💳 NOT PAID YET (owner, 25 Nov): my customers who have a website order but did not pay (last 5 days, also when the chat is closed / in History). A chip beside Requests + a thin strip; tap a row = the chat opens.
    async function loadUnpaid() { if (S.unpaidBusy) return; S.unpaidBusy = 1; try { const d = await api.get('tms.unpaid_mine'); if (d && d.ok) S.unpaid = d; } catch (e) { } S.unpaidBusy = 0; S.unpaidAt = Date.now(); if (S.tab === 'chats' && !S.cur) { if (S.filter === 'unpaid' && !(S.unpaid && S.unpaid.rows.length)) S.filter = ''; drawList(); } }
    function unpaidN() { return S.unpaid && S.unpaid.rows ? S.unpaid.rows.length : 0; }
    function drawUnpaid() {
      const M = $('#wxM'), U = S.unpaid; if (!U) { M.innerHTML = '<div class="wx-sk"></div><div class="wx-sk"></div>'; return; }
      const R = U.rows || [], rs = (v) => '₹' + Math.round(v || 0).toLocaleString('en-IN'), ago = (m) => m < 60 ? m + ' min' : m < 1440 ? Math.floor(m / 60) + ' h ' + (m % 60) + ' min' : Math.floor(m / 1440) + ' d ' + Math.floor((m % 1440) / 60) + ' h';
      const P = [['Today', '#dcfce7', '#166534'], ['Yesterday', '#fef9c3', '#854d0e'], ['Day before yesterday', '#ffedd5', '#9a3412'], ['Earlier · up to ' + (U.days || 7) + ' days', '#fee2e2', '#991b1b']], cnt = [0, 1, 2, 3].map((k) => R.filter((x) => (x.part || 0) === k).length), sum = (k) => R.filter((x) => (x.part || 0) === k).reduce((a, x) => a + (x.total || 0), 0);
      const up = S.unpaidPart == null ? -1 : S.unpaidPart, chip = (k, lab, n) => '<button type="button" data-upp="' + k + '" style="flex:none;font:inherit;font-size:12.5px;font-weight:800;border-radius:99px;padding:5px 11px;white-space:nowrap;border:1px solid ' + (up === k ? '#9a3412' : '#e5e7eb') + ';background:' + (up === k ? '#9a3412' : '#fff') + ';color:' + (up === k ? '#fff' : '#111827') + '">' + lab + ' ' + n + '</button>';
      const row = (x) => '<div data-p="' + esc(x.phone) + '" role="button" tabindex="0" style="padding:11px 14px;border-bottom:1px solid var(--line);cursor:pointer"><div style="display:flex;gap:8px;align-items:baseline"><b style="flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:15px">' + esc(x.customer || pretty(x.phone)) + '</b><b style="font-size:15px">' + rs(x.total) + '</b></div>'
          + '<div style="font-size:12px;color:#6b7280;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;margin-top:2px">' + esc(x.number) + ' · ' + esc(x.items || '') + '</div>'
          + '<div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin-top:6px"><span style="font-size:11.5px;font-weight:800;border-radius:99px;padding:2px 9px;background:' + (x.mins < 60 ? '#dcfce7;color:#166534' : '#fee2e2;color:#991b1b') + '">' + (x.kind === 'link' ? '🔗 link sent ' + ago(x.mins) + ' ago · no order' : '⏳ order not paid for ' + ago(x.mins)) + '</span>' + (x.emp ? '<span style="font-size:11.5px;font-weight:700;border-radius:99px;padding:2px 9px;background:#eef2ff;color:#3730a3">' + esc(x.emp) + '</span>' : '') + '<span style="margin-left:auto;font-size:12.5px;font-weight:800;border-radius:99px;padding:5px 12px;background:#16a34a;color:#fff">💬 Open chat</span></div></div>';
      M.innerHTML = '<div style="margin:8px 12px;padding:9px 12px;border-radius:12px;background:#ffedd5;color:#9a3412;font-size:13px;font-weight:700">💳 ' + R.length + ' customer' + (R.length === 1 ? ' has' : 's have') + ' an order or a checkout link but did not pay · ' + rs(U.amount) + '<div style="font-weight:600;font-size:12px;margin-top:2px">Last ' + (U.days || 7) + ' days · tap a customer to open the chat · it leaves this list when the payment comes</div></div>'
        + '<div style="display:flex;gap:6px;overflow-x:auto;padding:2px 12px 8px">' + chip(-1, 'All', R.length) + P.map((p, k) => chip(k, p[0].split(' · ')[0], cnt[k])).join('') + '</div>'
        + (R.length ? [0, 1, 2, 3].filter((k) => (up === -1 || up === k) && cnt[k]).map((k) => '<div style="padding:7px 14px;font-size:12px;font-weight:800;letter-spacing:.04em;text-transform:uppercase;background:' + P[k][1] + ';color:' + P[k][2] + ';display:flex;gap:8px"><span style="flex:1">' + P[k][0] + ' · ' + cnt[k] + '</span><span>' + rs(sum(k)) + '</span></div>' + R.filter((x) => (x.part || 0) === k).map(row).join('')).join('') || '<div class="wx-empty" style="padding:24px;text-align:center;color:#6b7280">Nobody in this part.</div>' : '<div class="wx-empty" style="padding:24px;text-align:center;color:#6b7280">🎉 Nobody is waiting to pay.</div>');
      M.onclick = (e) => { const c = e.target.closest('[data-upp]'); if (c) { S.unpaidPart = +c.dataset.upp; drawUnpaid(); return; } const p = e.target.closest('[data-p]'); if (p && p.dataset.p) openChat(p.dataset.p); };
    }
    function drawRescue() {
      const M = $('#wxM'), L = S.rescue, MI = S.rescueMine || [];
      if (!L) { M.innerHTML = '<div class="wx-sk"></div><div class="wx-sk"></div>'; return; }
      const tab = S.rescueTab === 'mine' ? 'mine' : 'take', dd = (S.rescueCfg && S.rescueCfg.decide_days) || 4;
      const TC = { act: '#fee2e2', today: '#ffedd5', week: '#fef9c3', long: '#e5e7eb' };
      const ago = (m) => m < 1 ? 'just now' : m < 60 ? m + ' min ago' : m < 1440 ? Math.floor(m / 60) + ' h ago' : Math.floor(m / 1440) + ' d ago';
      const noBtn = (ph) => S.skipFor === ph
        ? `<div style="display:flex;flex-direction:column;gap:5px"><div style="font-size:11.5px;color:#6b7280;font-weight:700">Why?</div><button type="button" data-rs="price" data-no="${esc(ph)}" style="border:1px solid #d1d5db;border-radius:99px;background:#fff;font-weight:700;font-size:12px;padding:6px 10px">Price</button><button type="button" data-rs="no_reply" data-no="${esc(ph)}" style="border:1px solid #d1d5db;border-radius:99px;background:#fff;font-weight:700;font-size:12px;padding:6px 10px">Stopped replying</button><button type="button" data-rs="other" data-no="${esc(ph)}" style="border:1px solid #d1d5db;border-radius:99px;background:#fff;font-weight:700;font-size:12px;padding:6px 10px">Other</button><button type="button" data-rs-cancel="1" style="border:0;background:none;color:#6b7280;font-size:12px">Cancel</button></div>`
        : `<button type="button" data-ask="${esc(ph)}" style="border:1px solid #d1d5db;border-radius:99px;background:#fff;color:#6b7280;font-weight:700;font-size:12px;padding:6px 10px">Not a chance</button>`;
      const rowTake = (x) => `<div data-peek="${esc(x.phone)}" data-pk="rescue" role="button" tabindex="0" style="display:flex;gap:10px;align-items:center;padding:12px 14px;border-bottom:1px solid var(--line);cursor:pointer"><div style="flex:1;min-width:0">`
        + `<div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap"><b style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;min-width:0">${esc(x.name || pretty(x.phone))}</b><span style="font-size:11px;font-weight:800;border-radius:99px;padding:2px 8px;background:${TC[x.tier] || '#e5e7eb'};color:#1f2937">${esc(x.tier_label || '🛟')}</span>${x.want_label ? `<span style="font-size:11px;font-weight:700;border-radius:99px;padding:2px 8px;background:#f1f5f9;color:#475569">${esc(x.want_label)}</span>` : ''}</div>`
        + `<div style="font-size:14.5px;line-height:1.4;margin-top:3px;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;word-break:break-word">${x.last_in ? '“' + esc(x.last_in) + '”' : ''}</div>`
        + `<div style="font-size:12px;color:#6b7280;margin-top:2px">${esc(x.why || '')} · wrote ${ago(+x.mins || 0)}</div></div>`
        + `<div style="flex:none;display:flex;flex-direction:column;gap:6px;align-items:stretch"><button type="button" data-tk="${esc(x.phone)}" data-pk="rescue" style="border:0;border-radius:99px;background:#00a884;color:#fff;font-weight:800;font-size:13.5px;padding:9px 14px;min-height:40px">✋ Take</button>${noBtn(x.phone)}</div></div>`;
      const rowMine = (x) => `<div data-peek="${esc(x.phone)}" data-pk="mine" role="button" tabindex="0" style="display:flex;gap:10px;align-items:center;padding:12px 14px;border-bottom:1px solid var(--line);cursor:pointer;${x.decide ? 'background:#fef2f2' : ''}"><div style="flex:1;min-width:0">`
        + `<div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap"><b style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;min-width:0">${esc(x.name || pretty(x.phone))}</b>${x.ordered ? '<span style="font-size:11px;font-weight:800;border-radius:99px;padding:2px 8px;background:#dcfce7;color:#166534">✅ Order placed</span>' : ''}</div>`
        + `<div style="font-size:12.5px;color:#6b7280;margin-top:3px">Taken ${x.days < 1 ? 'today' : x.days + ' day' + (x.days === 1 ? '' : 's') + ' ago'}${x.ordered && x.order_name ? ' · ' + esc(x.order_name) : ''}</div>`
        + (x.decide ? `<div style="font-size:13px;color:#b91c1c;font-weight:800;margin-top:3px">⏰ ${dd}+ days, no order — decide: not a chance, or keep working</div>` : '') + '</div>'
        + (x.ordered ? '' : `<div style="flex:none;display:flex;flex-direction:column;gap:6px;align-items:stretch"><button type="button" data-msg="${esc(x.phone)}" style="border:0;border-radius:99px;background:#00a884;color:#fff;font-weight:800;font-size:13px;padding:8px 12px">📨 Message</button>${noBtn(x.phone)}</div>`) + '</div>';
      const mineOpen = MI.filter((x) => !x.ordered).length, mineDecide = MI.filter((x) => x.decide).length;
      const tabs = `<div style="display:flex;gap:6px;padding:8px 12px"><button type="button" data-rtab="take" style="flex:1;border-radius:99px;border:1px solid #d1d5db;padding:9px;font-weight:800;${tab === 'take' ? 'background:#111827;color:#fff;border-color:#111827' : 'background:#fff'}">To take · ${L.length}</button><button type="button" data-rtab="mine" style="flex:1;border-radius:99px;border:1px solid #d1d5db;padding:9px;font-weight:800;${tab === 'mine' ? 'background:#111827;color:#fff;border-color:#111827' : 'background:#fff'}">I took · ${MI.length}${mineDecide ? ' ⏰' + mineDecide : ''}</button></div>`;
      M.innerHTML = tabs + (tab === 'take'
        ? `<div class="wx-h">🛟 Interested customers nobody followed up · most urgent first</div>` + (L.length ? `<div class="wx-card wx-lst">${L.map(rowTake).join('')}</div>` : '<div class="wx-empty"><b>🎉</b>Nothing to rescue right now.</div>')
          + '<div style="padding:10px 14px;font-size:12.5px;color:#6b7280">Tap a customer to read the chat, then press Take. A chat somebody is already talking with is not shown for a few minutes.</div>'
        : `<div class="wx-h">✋ Rescue chats I took · ${mineOpen} still open</div>` + (MI.length ? `<div class="wx-card wx-lst">${MI.map(rowMine).join('')}</div>` : '<div class="wx-empty"><b>✋</b>You have not taken any rescue chat yet.</div>')
          + `<div style="padding:10px 14px;font-size:12.5px;color:#6b7280">If an order comes, it shows ✅. After ${dd} days with no order, press Not a chance (the AI double-checks it) or keep working the customer.</div>`);
      M.onclick = async (e) => {
        const mg = e.target.closest('[data-msg]'); if (mg) { e.stopPropagation(); const ph = mg.dataset.msg, x = (S.rescueMine || []).find((y) => y.phone === ph) || {}; rescueMsg(ph, x.name || ''); return; }
        const rt = e.target.closest('[data-rtab]'); if (rt) { S.rescueTab = rt.dataset.rtab; S.skipFor = ''; drawRescue(); return; }
        if (e.target.closest('[data-rs-cancel]')) { S.skipFor = ''; drawRescue(); return; }
        const ask = e.target.closest('[data-ask]'); if (ask) { e.stopPropagation(); S.skipFor = ask.dataset.ask; drawRescue(); return; }
        const no = e.target.closest('[data-no]');
        if (no) { e.stopPropagation(); const ph = no.dataset.no; no.disabled = true;
          try { await api.post('wq.rescue_skip', { phone: ph, reason: no.dataset.rs || 'other' }); S.skipFor = ''; S.rescue = (S.rescue || []).filter((y) => y.phone !== ph); S.rescueMine = (S.rescueMine || []).filter((y) => y.phone !== ph); toast('Removed — the AI will double-check it'); drawRescue(); drawTabs(); } catch (er) { toast(er.message, true); no.disabled = false; loadReq(); } return; }
        const t = e.target.closest('[data-tk]');
        if (t) { e.stopPropagation(); const ph = t.dataset.tk; t.disabled = true; t.textContent = 'Taking…';
          try { await api.post('wq.rescue_take', { phone: ph }); const x = (S.rescue || []).find((y) => y.phone === ph) || {}; S.rescue = (S.rescue || []).filter((y) => y.phone !== ph); toast('The chat is yours now ✓'); loadList(true); loadReq(); openChat(ph, { name: x.name || '' }); }
          catch (er) { toast(er.message, true); t.disabled = false; t.textContent = '✋ Take'; loadReq(); } return; }
        const b = e.target.closest('[data-peek]'); if (!b) return; const ph = b.dataset.peek;
        if (b.dataset.pk === 'mine') { const x = (S.rescueMine || []).find((y) => y.phone === ph) || {}; openChat(ph, { name: x.name || '' }); return; }
        const x = (S.rescue || []).find((y) => y.phone === ph) || {}; openChat(ph, { peek: 'rescue', name: x.name || '' });
      };
    }
    const reqN = () => (S.req ? S.req.length : 0) + (S.reqLate ? S.reqLate.length : 0);
    function drawReq() {
      const M = $('#wxM'), L = S.req, LT = S.reqLate || [];
      if (!L) { M.innerHTML = '<div class="wx-sk"></div><div class="wx-sk"></div>'; return; }
      const SRC = { query: '📢 Ad', campaign: '📣 Campaign' };
      const clock = (m) => { const d = new Date(Date.now() - m * 60000); let h = d.getHours(); const ap = h >= 12 ? 'pm' : 'am'; h = h % 12 || 12; return h + ':' + String(d.getMinutes()).padStart(2, '0') + ' ' + ap; };
      const since = (m) => m < 1 ? 'just now' : m < 60 ? m + ' min' : Math.floor(m / 60) + ' h ' + (m % 60) + ' min';
      // one request: name · the time the query came · how long ago   [✋ Take over]  /  the customer's last message under it
      const pkOf = (x, late) => x.rescue ? 'rescue' : late ? 'grab' : 'req';
      // 🆕 owner (4 Dec 2026): a FRESH query (website, Meta ad, a direct message) = the name, the number under it and "Fresh query" — no message, no Ad badge, no time. A campaign reply stays as it was.
      const fresh = (x, late) => `<div data-peek="${esc(x.phone)}" data-pk="${pkOf(x, late)}" role="button" tabindex="0" style="display:flex;gap:10px;align-items:center;padding:12px 14px;border-bottom:1px solid var(--line);cursor:pointer"><div style="flex:1;min-width:0;display:flex;flex-direction:column;align-items:flex-start;gap:2px">`
        + `<b style="max-width:100%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">${esc(x.name || pretty(x.phone))}</b>${x.name ? `<span style="font-size:13.5px;color:#667781">${esc(pretty(x.phone))}</span>` : ''}`
        + `<span style="margin-top:4px;font-size:12px;font-weight:700;color:#00664f;background:#e3f5ef;border-radius:99px;padding:2px 10px">Fresh query</span></div>`
        + `<button type="button" data-tk="${esc(x.phone)}" data-pk="${pkOf(x, late)}" style="flex:none;border:0;border-radius:99px;background:#00a884;color:#fff;font-weight:800;font-size:13.5px;padding:9px 14px;min-height:40px;cursor:pointer">✋ Take over</button></div>`;
      const line = (x, late) => { if (x.fresh && !x.rescue) return fresh(x, late); const m = late ? +x.waiting_min || 0 : +x.mins || 0, red = late || m >= (S.reqMin || 4);
        return `<div data-peek="${esc(x.phone)}" data-pk="${x.rescue ? 'rescue' : late ? 'grab' : 'req'}" role="button" tabindex="0" style="display:flex;gap:10px;align-items:center;padding:12px 14px;border-bottom:1px solid var(--line);cursor:pointer"><div style="flex:1;min-width:0">`
        + `<div style="display:flex;align-items:baseline;gap:6px;min-width:0"><b style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;min-width:0">${x.rescue ? (x.tier_label || '🛟') + ' ' : ''}${esc(x.name || pretty(x.phone))}</b>${!late && SRC[x.src] ? `<small style="flex:none;font-weight:700;color:#7c3aed;background:#ede9fe;border-radius:99px;padding:1px 7px">${SRC[x.src]}</small>` : ''}<small style="flex:none;font-weight:700;color:${red ? '#dc2626' : '#667781'};white-space:nowrap">🕒 ${clock(m)} · ${since(m)}</small></div>`
        + `<div style="color:var(--ink,#111827);font-size:14.5px;line-height:1.4;margin-top:3px;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;word-break:break-word">${x.last_in ? esc(x.last_in) : '…'}</div>${x.kind ? `<div style="margin-top:3px;font-size:11.5px;font-weight:700;color:#6b7280">${esc(x.kind)}</div>` : ''}</div>`
        + `<button type="button" data-tk="${esc(x.phone)}" data-pk="${x.rescue ? 'rescue' : late ? 'grab' : 'req'}" style="flex:none;border:0;border-radius:99px;background:#00a884;color:#fff;font-weight:800;font-size:13.5px;padding:9px 14px;min-height:40px;cursor:pointer">✋ Take over</button></div>`; };
      const byNew = (a, b) => (+a.mins || 0) - (+b.mins || 0), byNewL = (a, b) => (+a.waiting_min || 0) - (+b.waiting_min || 0);
      // 🏪 OPEN MARKET (owner, 21 Nov): nobody is given a chat — the best people right now are shown so everybody sees who will take it; the chat does not open until it is taken
      // owner (3 Dec 2026): the "🏅 Taking the hot chats now: …" names are taken off (not wanted) — only the mode line and the person's own line stay
      if (!S.mktAt || Date.now() - S.mktAt > 60000) { S.mktAt = Date.now(); api.get('wa.g_mkt_top').then((r) => { S.mkt = r; if (S.tab === 'chats' && S.filter === 'req') drawReq(); }).catch(() => { }); }
      let h = S.mkt && (S.mkt.mode || S.mkt.my) ? '<div style="margin:8px 12px;padding:9px 12px;border-radius:12px;background:#f2f6fd;color:#2a4a7a;font-size:13px">' + (S.mkt.mode === 'aa' ? (S.mkt.aa_kind === 'camp' ? '⚙️ <b>Auto assign: campaign queries only.</b> Campaign queries are given by the system, equal for everybody. Fresh queries: take them from here.' : '⚙️ <b>Auto assign is on.</b> Queries are given to people by the system.') : S.mkt.mode === 'no' ? '🔓 <b>No rules.</b> Anybody can take any query from here.' : '🏪 <b>Open market.</b> Nobody is given a chat — take what you can close.') + (S.mkt.my ? '<br>You: #' + S.mkt.my.rank + ' of ' + S.mkt.my.of + ' · score ' + S.mkt.my.score + ' · queries ' + (S.mkt.my.q || 0) + ' · orders ' + (S.mkt.my.o || 0) + ' · picked ' + S.mkt.my.taken + (S.mkt.my.dropped ? ' · <span style="color:#b00">🔴 left ' + S.mkt.my.dropped + '</span>' : '') : '') + (S.mkt.fair && S.mkt.fair.hidden ? '<br><span style="color:#a05a00">⏳ Equal share: colleagues who have taken fewer queries today see each new query ' + (S.mkt.fair.window || 45) + ' s before you (you: ' + (S.mkt.fair.picks || 0) + ' today, lowest: ' + (S.mkt.fair.min || 0) + ').</span>' : '') + '</div>' : '';
      if (S.mkt && S.mkt.gate) h += '<div style="margin:8px 12px;padding:10px 12px;border-radius:12px;background:#fdecec;color:#a11;font-size:13px;font-weight:600">' + esc(S.mkt.gate) + '</div>';
      h += '';   // 🆕 the newest query is always on top; the ones nobody answered for 4+ min come after
      h += '<div class="wx-h">🆕 New — not given to anyone · ' + L.length + '</div>' + (L.length ? '<div class="wx-card wx-lst">' + L.slice().sort(byNew).map((x) => line(x, false)).join('') + '</div>' : '<div class="wx-empty"><b>🙋</b>No new requests — every chat has someone.</div>');
      if (LT.length) h += `<div class="wx-h r">⏱ Waiting ${S.reqMin}+ min — nobody replied · ${LT.length}</div><div class="wx-card wx-lst">${LT.slice().sort(byNewL).map((x) => line(x, true)).join('')}</div>`;
      M.innerHTML = h;
      const take = async (ph, pk, t, done) => { t.disabled = true; t.textContent = 'Taking…';
        try { await api.post(pk === 'grab' ? 'wq.grab' : pk === 'rescue' ? 'wq.rescue_take' : 'wq.req_take', { phone: ph }); const x = (S.req || []).concat(S.reqLate || []).find((y) => y.phone === ph) || {}; S.req = (S.req || []).filter((y) => y.phone !== ph); S.reqLate = (S.reqLate || []).filter((y) => y.phone !== ph); S.grab = (S.grab || []).filter((y) => y.phone !== ph); toast('The chat is yours now ✓'); if (done) done(); loadList(true); openChat(ph, { name: x.name || '' }); }
        catch (er) { toast(er.message, true); t.disabled = false; t.textContent = '✋ Take over'; loadReq(); } };
      // 🔒 owner (4 Dec 2026): tapping a request does NOT open the chat (fresh or campaign) — only this Take over box. The whole chat opens after ✋ Take over.
      const askTake = (x, ph, pk) => { const fr = !!x.fresh, sh = sheet('');
        sh.body.innerHTML = '<div style="display:flex;flex-direction:column;gap:10px;padding-top:2px">'
          + `<span style="align-self:flex-start;font-size:12px;font-weight:700;border-radius:99px;padding:2px 10px;${fr ? 'color:#00664f;background:#e3f5ef' : 'color:#7c3aed;background:#ede9fe'}">${fr ? 'Fresh query' : '📣 Campaign'}</span>`
          + `<div style="font-size:20px;font-weight:800;word-break:break-word">${esc(x.name || pretty(ph))}</div>${x.name ? `<div style="font-size:15px;color:#667781">${esc(pretty(ph))}</div>` : ''}`
          + (!fr && x.last_in ? `<div style="background:#f0f2f5;color:#111;border-radius:12px;padding:9px 11px;white-space:pre-wrap;word-break:break-word;font-size:14.5px;line-height:1.4">${esc(x.last_in)}</div>${x.kind ? `<div style="font-size:11.5px;font-weight:700;color:#6b7280">${esc(x.kind)}</div>` : ''}` : '')
          + '<div style="font-size:13px;color:#667781;line-height:1.45">The chat opens after you take it over.</div>'
          + '<button type="button" id="wxRqT" style="margin-top:6px;border:0;border-radius:14px;background:#00a884;color:#fff;font-weight:800;font-size:16px;min-height:50px;cursor:pointer">✋ Take over</button>'
          + '<button type="button" id="wxRqC" style="border:1px solid #d1d7db;border-radius:14px;background:#fff;color:#3b4a54;font-weight:700;font-size:15px;min-height:46px;cursor:pointer">Cancel</button></div>';
        sh.body.querySelector('#wxRqC').onclick = () => sh.close();
        sh.body.querySelector('#wxRqT').onclick = (e) => take(ph, pk, e.currentTarget, () => sh.close()); };
      M.onclick = async (e) => {
        const t = e.target.closest('[data-tk]');
        if (t) { e.stopPropagation(); take(t.dataset.tk, t.dataset.pk, t); return; }
        const b = e.target.closest('[data-peek]'); if (!b) return; const ph = b.dataset.peek, pk = b.dataset.pk, x = (S.req || []).concat(S.reqLate || []).find((y) => y.phone === ph) || {};
        if (pk !== 'rescue' && 'fresh' in x) { askTake(x, ph, pk); return; }   // switch wq_req_hide = 0 → the server sends no "fresh" flag and the old read-only peek comes back
        openChat(ph, { peek: pk === 'grab' ? 'grab' : pk === 'rescue' ? 'rescue' : 'req', name: x.name || '' }); };   // 🛟 a Rescue row opens as before
    }
    async function loadList(quiet) {
      try {
        const d = await api.get('wa.g_inbox', Object.assign(flTag(S.fl) ? { tag: 1 } : {}, flWide(S.fl) ? { wide: 1 } : {}, flUt(S.fl) ? { ut: flUt(S.fl) } : {})); const old = new Set(S.chats.map((c) => c.phone + '|' + c.last_at));
        const firstLoad = !S.loaded; S.sig = d.sig || ''; S.fullAt = Date.now(); S.chats = d.chats || []; S.counts = d.counts || {}; S.stats = d.stats || {}; S.cfg = d.cfg || S.cfg; S.me = d.me || {}; S.results = d.results || []; S.mentions = d.mentions || []; S.reminders = d.reminders || []; S.fetched = Date.now(); S.loaded = true; S.lm = { tag: flTag(S.fl), wide: flWide(S.fl), ut: flUt(S.fl) }; if (!S.ut) loadUt().then(() => { try { drawList(); } catch (e) { } });
        if (!firstLoad && S.chats.some((c) => c.waiting && !old.has(c.phone + '|' + c.last_at) && !(S.cur && S.cur.phone === c.phone))) beepNew();
        if (S.tab === 'chats' && (!S.cur || wide())) { if (quiet && held()) pend = 1; else drawList(); } drawTop(); drawTabs(); try { readLines(); } catch (e) { }
        if (Date.now() - (S.reqAt || 0) > 5000) loadReq();
        if (Date.now() - (S.grabAt || 0) > 30000) { S.grabAt = Date.now(); api.get('wq.grab_list').then((g) => { const n = (g.items || []).filter((x) => !x.mine); const ch = JSON.stringify(n.map((x) => x.phone)) !== JSON.stringify((S.grab || []).map((x) => x.phone)); S.grab = n; S.grabMin = g.min || 4; if (ch && S.tab === 'chats' && (!S.cur || wide())) { if (held()) pend = 1; else drawList(); } }).catch(() => {}); }   // the late-reply list: every 30 s is enough
      } catch (e) { if (!quiet) toast(e.message, true); }
    }
    let POLL = 0;
    // One beat every 4 s: the open chat (if any) — and the chat list every beat on the Chats tab, every 2nd beat anywhere else, so new customers
    // still beep and the Chats badge stays right while a chat or another tab is open. A call that is still running is never started again (slow 3G).
    let beat = 0; const busy = { poll: false, list: false };
    async function once(k, fn) { if (busy[k]) return; busy[k] = true; try { await fn(); } catch (e) { } finally { busy[k] = false; } }
    // ✋ hold: while a dropdown (Everyone / salesperson…) is open, or a finger is on the screen / the list is scrolling, the auto refresh does NOT redraw
    //    the list (redrawing closed the dropdown and jumped the list). It waits and catches up a moment after you pick or let go.
    let holdUntil = 0, touching = false, pend = 0;
    function held() { return touching || Date.now() < holdUntil; }
    function holdFor(ms) { holdUntil = Math.max(holdUntil, Date.now() + ms); }
    const isSel = (e) => e && e.target && e.target.tagName === 'SELECT';
    document.addEventListener('focusin', (e) => { if (isSel(e)) holdFor(20000); });
    document.addEventListener('mousedown', (e) => { if (isSel(e)) holdFor(20000); });
    document.addEventListener('change', (e) => { if (isSel(e)) holdUntil = 0; }, true);
    document.addEventListener('focusout', (e) => { if (isSel(e)) holdUntil = Date.now() + 300; });
    document.addEventListener('touchstart', () => { touching = true; }, { passive: true });
    const letGo = () => { touching = false; holdFor(1200); };
    document.addEventListener('touchend', letGo, { passive: true }); document.addEventListener('touchcancel', letGo, { passive: true });
    document.addEventListener('scroll', () => holdFor(1200), { passive: true, capture: true });
    setInterval(() => { if (!pend || held()) return; pend = 0; if (S.cur) return; if (S.tab === 'chats') drawList(); else if (S.tab === 'history') drawHistory(false); }, 400);
    // ⚡ one light check first; the whole list (many queries) is downloaded only when it changed — or once a minute
    async function smartList() {
      const plain = S.sig && !(S.fl && (flTag(S.fl) || flWide(S.fl) || flUt(S.fl))) && S.filter !== 'team' && Date.now() - (S.fullAt || 0) < 60000;
      if (plain && !(S.noLive && Date.now() - S.noLive < 300000)) { try { const w = await api.get('wa.g_wait', { sig: S.sig }); if (w && w.live) { if (w.sig && w.sig === S.sig) { if (Date.now() - (S.reqAt || 0) > 5000) loadReq(); return; } } else S.noLive = Date.now(); } catch (e) { S.noLive = Date.now(); } }
      if (plain) { try { const g = await api.get('wa.g_sig'); if (g && g.sig && g.sig === S.sig) { if (Date.now() - (S.reqAt || 0) > 5000) loadReq(); return; } } catch (e) { } }
      return loadList(true);
    }
    // 💤 a screen nobody has touched for 2 minutes asks the server every 10 s instead of every 5 s (half the requests of every idle screen); the first touch / key / mouse move brings it up to date at once
    let lastAct = Date.now(); const idleNow = () => !EMB && Date.now() - lastAct > 120000;      // a chat shown INSIDE another page (Feedback / Complaints) is always live: the person works on the page around it, so this frame never sees a touch and must not slow down
    ['pointerdown', 'keydown', 'touchstart', 'mousemove', 'wheel'].forEach((ev) => document.addEventListener(ev, () => { const was = idleNow(); lastAct = Date.now(); if (was && !document.hidden) { if (S.cur) once('poll', pollChat); once('list', smartList); } }, { passive: true, capture: true }));
    function loop() { clearInterval(POLL); POLL = setInterval(() => { if (document.hidden) return; beat++; const __idle = idleNow(); if (__idle && beat % 4) return; const __ev = beat % 2 === 0; if (S.cur) once('poll', pollChat); if (__ev) once('list', smartList); if (!S.cur && S.tab === 'chats' && S.filter === 'team' && __ev) once('team', loadTeam); }, 5000); }   // ⚡ the OPEN chat asks every 5 s (new messages and ticks show at once); the lists and Requests every 10 s (was 5 s); a screen nobody touched for 2 minutes asks every 20 s
    document.addEventListener('visibilitychange', () => { if (!document.hidden) { if (S.cur) pollChat(); loadList(true); } });

    function wide() { return !!(window.matchMedia && matchMedia('(min-width:1000px)').matches); }   // 🖥 PC: list + chat side by side
    // ------------------------------------------------------------------ shell
    R.innerHTML = `<div class="wx-top"><a class="wx-sp" href="my_app.html" title="My Sales" aria-label="Back to My Sales"><svg viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 11l9-8 9 8"/><path d="M5 10v10h5v-6h4v6h5V10"/></svg></a><h1 id="wxT">Chats</h1><button type="button" class="wx-sp" id="wxCxN" aria-label="Raise a complaint" title="Raise a complaint — any customer, just the phone number (also customers on our old phone)">⚠</button><button type="button" class="wx-sp wx-pc" id="wxPace" aria-label="My reply pace" title="My reply pace">⚡<span id="wxPaceT" style="display:inline-flex;align-items:center;gap:5px"></span></button><button type="button" class="wx-sp wx-pc" id="wxTk" aria-label="My ticket" title="My ticket today" hidden>🎯<span id="wxTkT" style="display:inline-flex;align-items:center;gap:5px"></span></button><button type="button" class="wx-sp" id="wxOf" aria-label="Running offers" title="Running offers (view only)">🏷</button><button type="button" class="wx-sp" id="wxDk" aria-label="Dark mode" title="Dark / light">🌙</button><span class="wx-pill" id="wxS1"></span><span class="wx-pill" id="wxS2"></span></div><div class="wx-fb"><span class="ic" aria-hidden="true">🔍</span><input id="wxFb" type="search" inputmode="search" autocomplete="off" placeholder="Search any customer — number or name" aria-label="Search any customer by number or name"><button type="button" id="wxFbX" aria-label="Clear search" hidden>✕</button><button type="button" id="wxAdd" class="wx-addc" title="Add a customer and send a message">＋ Add customer</button></div><div class="wx-seg" id="wxSeg"></div><div class="wx-main" id="wxM"></div><div class="wx-main" id="wxFR" hidden></div>
      <div class="wx-tabs" id="wxTabs"><button data-t="chats"><i>💬</i>Chats</button><button data-t="queries"><i>📋</i>Queries</button><button data-t="history"><i>🕘</i>History</button><button data-t="me"><i>🏆</i>Me</button><button data-home="1" onclick="location.href='my_sales.html'"><i>📈</i>My Sales</button></div>`;
    { const dk = R.querySelector('#wxDk'); if (dk) dk.onclick = themeNext; themeApply(); }
    const TIPS_OFF = true;   // 🎯 owner (1 Dec 2026): "Today's tips & targets — no need" (coach card, ticket size / add-on, manager line, call line); the ratio strip (#wxRt) replaces it
    { // 🧭 one small bar that opens / closes the coach strips
      const top = R.querySelector('.wx-top'); if (top && !document.getElementById('wxFold') && !TIPS_OFF) {
        const fb = document.createElement('button'); fb.type = 'button'; fb.id = 'wxFold'; fb.innerHTML = '<span class="fl">🧭 Today\u2019s tips &amp; targets</span><span id="wxFoldN"></span><i>▾</i>'; top.insertAdjacentElement('afterend', fb);
        const get = () => { try { return localStorage.getItem('wx_tips') === '1'; } catch (e) { return false; } };
        const apply = (open) => { R.classList.toggle('wx-tips-off', !open); try { localStorage.setItem('wx_tips', open ? '1' : '0'); } catch (e) { } };
        R.classList.toggle('wx-tips-off', !get()); fb.onclick = () => apply(R.classList.contains('wx-tips-off'));
        const sync = () => { const nt = document.getElementById('wxNt'), n = document.getElementById('wxFoldN'); if (!n) return; const m = nt && /(\d+)\s*customer|ko call karo/.test(nt.textContent || '') ? ((nt.textContent || '').match(/(\d+)\s*customer/) || [0, 1])[1] : 0; n.innerHTML = m ? '<b>📞 ' + m + '</b>' : ''; };
        sync(); setInterval(sync, 3000);
      } }
    { const of = R.querySelector('#wxOf'); if (of) of.onclick = async () => { if (!window.OffersView) { toast('Refresh the page and try again'); return; } const sh = sheet('🏷 Running offers'); sh.body.innerHTML = '<div class="wx-empty" style="padding:20px;text-align:center">Loading…</div>'; sh.body.innerHTML = await OffersView.load(); OffersView.wire(sh.body); }; }
    { const pc = R.querySelector('#wxPace'); if (pc) pc.onclick = () => { const go = () => window.WaPace && window.WaPace.open(); if (window.WaPace) go(); else { const sc = document.createElement('script'); sc.src = 'assets/js/wq_pace_ui.js?v=8'; sc.onload = go; document.head.appendChild(sc); } }; }   // ⚡ my reply pace (own numbers only)
    // 🎯 MY RATIO TODAY (owner, 1 Dec 2026): always at the top — today's orders ÷ queries against the team; above the team = how many more queries I can take,
    // below = how many orders take me above. Tap = details (my last 5 days, the team, to my own line, to the team in ₹). Own numbers + the team average only (sp.ratio).
    { let RTD = null, RTO = false;
      const rtDraw = () => { const d = RTD; let el = document.getElementById('wxRt'); if (!d || !d.me) { if (el) el.remove(); return; }
        const top = R.querySelector('.wx-top'); if (!top) return;
        if (!el) { el = document.createElement('div'); el.id = 'wxRt'; el.setAttribute('role', 'button'); el.tabIndex = 0; top.insertAdjacentElement('afterend', el); el.onclick = () => { RTO = !RTO; rtDraw(); }; el.onkeydown = (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); RTO = !RTO; rtDraw(); } }; }
        const m = d.me, t = d.team || {}, L = d.line, mq = d.minq || 10, one = (x, w) => x + ' ' + w + (x === 1 ? '' : 's'), qs = (x) => x + (x === 1 ? ' query' : ' queries'), pc = (v) => (v == null ? '–' : (Math.round(v * 10) / 10).toFixed(1) + '%');
        const rs = (x) => '₹' + Math.round(Number(x) || 0).toLocaleString('en-IN'), cnt = (a, b) => ' (' + Number(a || 0).toLocaleString('en-IN') + '/' + Number(b || 0).toLocaleString('en-IN') + ')';
        const early = m.q < mq, above = !early && t.pct != null && d.need_team === 0, cls = early || t.pct == null ? 'y' : above ? 'g' : 'r';
        const l1 = '<div class="l1"><span>🎯 Today ' + (early ? '' : '<span class="p">' + pc(m.pct) + '</span> · ') + one(m.n, 'order') + ' / ' + qs(m.q) + '</span><span class="tm">Team ' + pc(t.pct) + '</span></div>';
        const l2 = early ? '⏳ % shows after ' + mq + ' queries' : t.pct == null ? 'The team has no ratio yet' : above ? (d.can_take > 0 ? '✅ Above team — you can take <u>' + qs(d.can_take) + ' more</u>' : '✅ On the team line — your next order lets you take more queries') : '⚠️ <u>' + one(d.need_team, 'more order') + '</u> to go above team ' + (RTO ? '▴' : '▾');
        // 🆕📣 owner (1 Dec 2026): the fresh / campaign split of the queries I can take (5 fresh → 10 campaign · 10 → 18 · 20 → 32 · 50 → 65), or the campaign queries due for my fresh ones
        const X = d.mix || null; let mx = '';
        if (X) { if (above && d.can_take > 0) mx = (X.take_f > 0 ? '<span class="f">🆕 ' + X.take_f + ' fresh</span>' : '') + (X.take_c > 0 ? '<span class="c">📣 ' + X.take_c + ' campaign</span>' : '');
          else if (X.due > 0) mx = '<span class="d">📣 Campaign due: ' + X.due + ' (for your ' + X.fresh + ' fresh)</span>'; }
        let det = '';
        if (RTO) det = '<table>'
          + '<tr><td>Today</td><td class="v">' + pc(m.pct) + cnt(m.n, m.q) + '</td></tr>'
          + (L ? '<tr><td>My last ' + (L.days || 5) + ' days</td><td class="v">' + pc(L.pct) + cnt(L.n, L.q) + '</td></tr>' : '')
          + '<tr><td>Team today</td><td class="v">' + pc(t.pct) + cnt(t.n, t.q) + '</td></tr>'
          + (L && d.need_line != null && !early ? '<tr><td>To my own line</td><td class="v">' + (d.need_line > 0 ? '+' + one(d.need_line, 'order') : '✓') + '</td></tr>' : '')
          + (!early && t.pct != null ? '<tr><td>To the team</td><td class="v">' + (d.need_team > 0 ? '+' + one(d.need_team, 'order') + ' (≈ ' + rs(d.need_team * (d.ticket || 2400)) + ')' : '✓') + '</td></tr>' : '')
          + (!early && t.pct != null && d.need_team > 0 && d.after_take > 0 ? '<tr><td>After that</td><td class="v">' + qs(d.after_take) + ' more</td></tr>' : '')
          + (X ? '<tr><td>Today 🆕 fresh / 📣 campaign</td><td class="v">' + X.fresh + ' / ' + X.camp + '</td></tr><tr><td>For ' + X.fresh + ' fresh, campaign needed</td><td class="v">' + X.need + '</td></tr><tr><td>📣 Campaign due now</td><td class="v">' + (X.due > 0 ? X.due : '✓') + '</td></tr>' + (above && d.can_take > 0 ? '<tr><td>Next ' + d.can_take + ': take</td><td class="v">🆕 ' + X.take_f + ' + 📣 ' + X.take_c + '</td></tr>' : '') : '')
          + (!early && above && d.can_take > 0 ? '<tr><td>Every new order adds</td><td class="v">+' + qs(Math.max(1, Math.floor(100 / t.pct))) + '</td></tr>' : '')
          + '</table>';
        el.className = cls; el.innerHTML = l1 + '<div class="l2">' + l2 + '</div>' + (mx ? '<div class="mx">' + mx + '</div>' : '') + det; el.title = 'Tap for details'; };
      const paintRt = async () => { try { RTD = await api.get('sp.ratio'); } catch (e) { return; } rtDraw(); };
      paintRt(); setInterval(() => { if (!document.hidden) paintRt(); }, 120000); }
    // 🧭 Team manager card: one line from Claude for ME (only when the admin has switched the manager to Apply): what to do now — clear complaints, take orders, raise the ticket, or "take more chats"
    { const paintMgr = async () => { try { const d = await api.get('wq.mgr_get'); let el = R.querySelector('#wxMgr'); const c = d && d.card;
        if (!c || !c.text) { if (el) el.remove(); return; }
        if (!el) { el = document.createElement('div'); el.id = 'wxMgr'; const top = R.querySelector('.wx-top'); if (!top) return; top.insertAdjacentElement('afterend', el); }
        el.className = 'wx-mgr wx-mgr-' + String(c.level || 'normal').replace(/[^a-z]/g, ''); el.textContent = '🧭 ' + c.text; } catch (e) { /* optional */ } };
      if (!TIPS_OFF) { paintMgr(); setInterval(() => { if (!document.hidden) paintMgr(); }, 300000); } }
    // ⚡ a small chip beside the title: my typical reply time against the team's (own numbers + the team median; today, or the last 7 days when today has too few replies)
    { const paint = async () => { try { let d = await api.get('wq.pace', { days: 1 }), mp = d.mine && (d.mine.pace || d.mine), tp = d.team && d.team.pace;
        if (!mp || mp.median == null || (mp.n || 0) < 3) { d = await api.get('wq.pace', { days: 7 }); mp = d.mine && (d.mine.pace || d.mine); tp = d.team && d.team.pace; }
        const el = R.querySelector('#wxPaceT'), b = R.querySelector('#wxPace'); if (!el || !b) return;
        if (!mp || mp.median == null || !tp || tp.median == null) { el.textContent = ''; return; }
        const f = (x) => x < 1 ? '<1m' : (x < 10 ? Math.round(x * 10) / 10 : Math.round(x)) + 'm', me = +mp.median, tm = +tp.median, col = me <= tm ? '#7cffb2' : me <= tm * 1.25 ? '#ffd166' : '#ff8a80';
        el.innerHTML = '<i style="width:8px;height:8px;border-radius:50%;background:' + col + ';display:inline-block;flex:none"></i>' + f(me) + ' · <span class="wx-tmt">team </span>' + f(tm); b.title = 'Your typical reply time ' + f(me) + ' · team ' + f(tm) + ' — tap for details'; } catch (e) { /* no chip */ } };
      paint(); setInterval(() => { if (!document.hidden) paint(); }, 300000); }
    // 🐢 slow replies: a warning first, then a 45-minute pause of NEW queries (the chats you already have stay yours)
    const slowBanner = (sl) => { try { let el = document.getElementById('wxSlow'); if (!sl) { if (el) el.remove(); return; } const hold = sl.state === 'hold', msg = hold ? '⏸ New queries are paused for ' + sl.mins + ' more min — answer your waiting customers fast, then they come back.' : '🐢 Reply faster! Customers are waiting. If replies stay slow, your new queries pause for 45 minutes.';
        if (!el) { el = document.createElement('div'); el.id = 'wxSlow'; el.setAttribute('role', 'alert'); el.style.cssText = 'position:sticky;top:0;z-index:50;padding:8px 12px;font:600 13px/1.35 system-ui,sans-serif;color:#fff;text-align:center'; R.insertBefore(el, R.firstChild); }
        el.style.background = hold ? '#c0392b' : '#c97a07'; el.textContent = msg; if (!el.dataset.k || el.dataset.k !== sl.state) { el.dataset.k = sl.state; try { toast(msg, true); } catch (e) { } try { if (window.Notification && Notification.permission === 'granted') new Notification('Slow replies', { body: msg }); } catch (e) { } } } catch (e) { } };
    // 🎯 one line under the title (beside the green coach strip): today's ticket, the goal, and what the next order must be
    const strip = (t) => { try { let el = document.getElementById('wxTkS'); if (!t || !(+t.goal > 0)) { if (el) el.remove(); return; } const f = (x) => '₹' + Number(x || 0).toLocaleString('en-IN'), top = R.querySelector('.wx-top'); if (!top) return;
        if (!el) { el = document.createElement('div'); el.id = 'wxTkS'; el.className = 'wx-mgr wx-mgr-first'; const mg = document.getElementById('wxMgr'); (mg || top).insertAdjacentElement('afterend', el); }
        el.textContent = !t.orders ? '🎯 Ticket goal ' + f(t.goal) + ' · Pehla order ' + f(t.goal) + ' ya usse bada lo' : t.status === 'g' ? '🎯 Ticket ' + f(t.ticket) + ' · Goal ' + f(t.goal) + ' ✓ Badhiya! Aise hi chalu rakho' : '🎯 Ticket ' + f(t.ticket) + ' · Goal ' + f(t.goal) + ' · Agla order kam se kam ' + f(t.need_next); } catch (e) { } };
    // 🔗 the payment-link rule: a bottom sheet (used by the chat and by the cart). Resolves {action: 'offer' | 'send' | 'waive', words, reason}. 'send' only exists in the warning phase.
    window.WaGrowAsk = (d) => new Promise((resolve) => {
      const lock = d.grow_gate === 'lock', miss = d.grow_missing || [], id = d.grow_ideas || {}, wAdd = (id.add || [])[0] || '', wBig = (id.big || [])[0] || '', words = miss.indexOf('add') >= 0 ? wAdd : wBig;
      const o = document.createElement('div'); o.style.cssText = 'position:fixed;inset:0;z-index:120;background:rgba(0,0,0,.45);display:flex;align-items:flex-end;justify-content:center';
      const done = (v) => { o.remove(); resolve(v); };
      o.innerHTML = '<div style="background:#fff;color:#111b21;width:100%;max-width:430px;border-radius:16px 16px 0 0;padding:14px 14px calc(14px + env(safe-area-inset-bottom));font:13px/1.45 system-ui,sans-serif"><b style="font-size:15px">' + (lock ? '🔒 Link abhi nahi jayegi' : '⚠️ Link bhejne se pehle offer karo') + '</b>'
        + '<div style="margin-top:5px">' + esc(d.error || '') + '</div>'
        + '<div style="margin-top:7px;background:#fffbeb;border:1px solid #fde68a;border-radius:10px;padding:6px 9px">' + (miss.indexOf('add') >= 0 ? '➕ “' + esc(wAdd) + '”<br>' : '') + (miss.indexOf('big') >= 0 ? '⬆ “' + esc(wBig) + '”' : '') + '</div>'
        + '<button type="button" data-g="offer" style="width:100%;margin-top:9px;border:0;background:#0f6e7e;color:#fff;border-radius:10px;padding:10px;font:700 13px system-ui">✏️ Pehle customer ko offer karta hu</button>'
        + '<div style="margin-top:9px;border-top:1px solid #eef0f4;padding-top:8px"><b>Customer ne mana kiya / sach me zarurat nahi?</b><div style="color:#667781;font-size:11.5px">Reason likho — yeh note hoga aur owner ko dikhega.</div><input data-g="why" maxlength="200" placeholder="Reason (kam se kam 4 akshar)" style="width:100%;box-sizing:border-box;margin-top:5px;padding:8px;border:1px solid #d9dde3;border-radius:8px;font:inherit"><button type="button" data-g="waive" style="width:100%;margin-top:6px;border:1px solid #d9dde3;background:#fff;border-radius:10px;padding:9px;font:700 13px system-ui">Reason ke saath link bhejo</button></div>'
        + (lock ? '' : '<button type="button" data-g="send" style="width:100%;margin-top:8px;border:1px dashed #d9a441;background:#fff;color:#92400e;border-radius:10px;padding:9px;font:700 12.5px system-ui">Fir bhi link bhejo (warning sirf abhi ke liye)</button>') + '</div>';
      o.addEventListener('click', (e) => { const g = e.target.closest('[data-g]'); if (!g) { if (e.target === o) done({ action: 'offer', words: '' }); return; } const k = g.dataset.g;
        if (k === 'offer') done({ action: 'offer', words }); else if (k === 'send') done({ action: 'send' });
        else if (k === 'waive') { const why = (o.querySelector('[data-g="why"]').value || '').trim(); if (why.length < 4) { o.querySelector('[data-g="why"]').style.borderColor = '#dc2626'; return; } done({ action: 'waive', reason: why }); } });
      document.body.appendChild(o);
    });
    window.__wxEffTip = (el) => { try { toast(el.getAttribute('title') || ''); } catch (e) { } };
    // 📈 ONE clear card under the coach lines: in today's read orders, where the salesperson put NO effort — selling bigger (ticket size) and the add-on — in plain words. Tap = the orders to fix + words that work.
    // 💬 hourly coaching (notification only): level 1 = the last hour's orders mostly had no bigger/add-on offer (blue instruction) · level 2 = two hours in a row (red warning). Nothing is blocked.
    function coachHtml() {
      const c = window.__wxCoach; if (!c || !(c.level > 0)) return '';
      const id = window.__wxIdeas || {}, w = (id.add || [])[0] || '', n = (c.h1 || [0, 0])[0], z = (c.h1 || [0, 0])[1];
      return c.level === 2
        ? '<div style="background:#fee2e2;border:1px solid #fecaca;color:#991b1b;border-radius:10px;padding:6px 9px;margin-bottom:6px">🔴 <b>Do ghante se lagatar offer nahi ho raha</b> (pichhle ghante ke ' + n + ' orders me se ' + z + ' me ⬆ bada size aur ➕ extra perfume dono ka offer nahi hua). Aisa chalta raha to aapke liye <b>Requests / Rescue</b> thodi der ke liye band kiye jayenge. <span style="opacity:.8">(abhi sirf warning hai, kuch band nahi hua)</span>' + (w ? '<br>💡 “' + esc(w) + '”' : '') + '</div>'
        : '<div style="background:#dbeafe;border:1px solid #bfdbfe;color:#1e3a8a;border-radius:10px;padding:6px 9px;margin-bottom:6px">💡 <b>Pichhle ghante ke ' + n + ' orders me se ' + z + ' me</b> ⬆ bada size aur ➕ extra perfume dono ka offer nahi hua. Agle order me dono bolo' + (w ? ': “' + esc(w) + '”' : '') + '</div>';
    }
    // 📞 call-backs: ONE line under the card ("N customer ko call karo — add-on karwao ›"); tap = a sheet with each customer (Call / Chat · ✓ Resolve). Resolve needs what happened + a remark; an add-on that gets recorded resolves it by itself.
    function nudgeLine() {
      try {
        let el = document.getElementById('wxNt'); const d = window.__wxAdFull, list = (d && d.missed) || [], n = +((d && d.missed_n) || list.length);
        if (!n) { if (el) el.remove(); return; }
        if (!el) { el = document.createElement('div'); el.id = 'wxNt'; el.className = 'wx-mgr'; const gl = document.getElementById('wxGl'); if (!gl) return; gl.insertAdjacentElement('afterend', el); }
        else { const gl = document.getElementById('wxGl'); if (gl && gl.nextElementSibling !== el) gl.insertAdjacentElement('afterend', el); }
        el.style.cssText += ';cursor:pointer;background:#fff7ed;border:1px solid #fed7aa;color:#9a3412;white-space:nowrap;overflow:hidden;text-overflow:ellipsis';
        const f = list[0], nm = f ? (f.name || ('#' + String(f.order).replace('#', ''))) : '';
        el.innerHTML = '📞 ' + (n === 1 ? '<b>' + esc(nm) + '</b> ko call karo' : '<b>' + n + ' customer</b> ko call karo' + (nm ? ' (' + esc(nm) + ' …)' : '')) + ' — add-on karwao ›';
        el.onclick = () => cbSheet();
      } catch (e) { }
    }
    function cbSheet() {
      const d = window.__wxAdFull, list = (d && d.missed) || []; if (!list.length) return;
      const o = document.createElement('div'); o.style.cssText = 'position:fixed;inset:0;z-index:99;background:rgba(0,0,0,.35);display:flex;align-items:flex-end;justify-content:center'; o.onclick = (e) => { if (e.target === o) o.remove(); };
      const draw = () => { const cur = ((window.__wxAdFull || {}).missed || []);
        o.innerHTML = '<div style="background:#fff;color:#111b21;width:100%;max-width:430px;border-radius:16px 16px 0 0;padding:12px 14px calc(14px + env(safe-area-inset-bottom));font:13px/1.45 system-ui,sans-serif;max-height:80vh;overflow:auto"><b style="font-size:15px">📞 Inhe call karo — add-on karwao</b><div style="color:#667781;font-size:11.5px">Order ho chuka hai, extra perfume ka offer nahi hua. Customer se baat karke add-on karwao, phir Resolve karo (remark ke saath).</div>'
          + (cur.length ? cur.map((m, i) => '<div style="display:flex;align-items:center;gap:8px;border-top:1px solid #fde7cf;padding:8px 0"><div style="flex:1;min-width:0"><b>' + esc(m.name || ('#' + String(m.order).replace('#', ''))) + '</b> · ' + esc(m.order) + '</div><button type="button" data-cb="call" data-i="' + i + '" style="border:0;background:#25d366;color:#fff;border-radius:99px;padding:5px 11px;font-weight:700;font-size:11.5px">📞 Call / Chat</button><button type="button" data-cb="res" data-i="' + i + '" style="border:1px solid #d9dde3;background:#fff;color:#166534;border-radius:99px;padding:5px 11px;font-weight:700;font-size:11.5px">✓ Resolve</button></div>').join('') : '<div style="padding:10px 0;color:#15803d;font-weight:700">✓ Sab resolve ho gaye</div>') + '</div>'; };
      draw();
      o.addEventListener('click', (e) => { const b = e.target.closest('[data-cb]'); if (!b) return; const m = ((window.__wxAdFull || {}).missed || [])[+b.dataset.i]; if (!m) return;
        if (b.dataset.cb === 'call') { o.remove(); try { openChat(m.phone, {}); } catch (x) { } return; }
        resolveSheet(m, () => { const A = window.__wxAdFull; if (A && A.missed) { A.missed = A.missed.filter((x) => x.key !== m.key); A.missed_n = A.missed.length; } nudgeLine(); draw(); if (window.__wxPaintAd) window.__wxPaintAd(); }); });
      document.body.appendChild(o);
    }
    function resolveSheet(m, done) {
      const o = document.createElement('div'); o.style.cssText = 'position:fixed;inset:0;z-index:110;background:rgba(0,0,0,.4);display:flex;align-items:flex-end;justify-content:center'; let oc = '';
      o.innerHTML = '<div style="background:#fff;color:#111b21;width:100%;max-width:430px;border-radius:16px 16px 0 0;padding:12px 14px calc(14px + env(safe-area-inset-bottom));font:13px/1.45 system-ui,sans-serif"><b style="font-size:15px">✓ ' + esc(m.name || m.order) + ' — kya hua?</b>'
        + '<div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:7px">' + [['addon_done', '✅ Add-on kar diya'], ['declined', '🙅 Customer ne mana kiya'], ['no_answer', '📵 Call nahi laga']].map((x) => '<span data-oc="' + x[0] + '" style="border:1px solid #d9dde3;border-radius:99px;padding:6px 11px;font-weight:700;font-size:12px;cursor:pointer">' + x[1] + '</span>').join('') + '</div>'
        + '<textarea data-rm rows="2" maxlength="280" placeholder="Remark likho (kam se kam 4 akshar) — kya baat hui, kya add kiya" style="width:100%;box-sizing:border-box;margin-top:8px;padding:8px;border:1px solid #d9dde3;border-radius:8px;font:inherit"></textarea>'
        + '<div style="color:#667781;font-size:11px;margin-top:3px">Remark owner ko dikhta hai. “Add-on kar diya” ke baad order me add-on dikhna chahiye.</div>'
        + '<button type="button" data-go style="width:100%;margin-top:8px;border:0;background:#0f6e7e;color:#fff;border-radius:10px;padding:10px;font:700 13px system-ui">Resolve karo</button>'
        + '<button type="button" data-later style="width:100%;margin-top:6px;border:1px solid #d9dde3;background:#fff;border-radius:10px;padding:9px;font:700 12.5px system-ui">⏳ Baad me karunga (30 min)</button></div>';
      o.addEventListener('click', async (e) => {
        if (e.target === o) { o.remove(); return; }
        const c = e.target.closest('[data-oc]'); if (c) { oc = c.dataset.oc; o.querySelectorAll('[data-oc]').forEach((x) => { x.style.background = x === c ? '#dcfce7' : '#fff'; x.style.borderColor = x === c ? '#86efac' : '#d9dde3'; }); return; }
        const later = e.target.closest('[data-later]'), go = e.target.closest('[data-go]'); if (!later && !go) return;
        const rm = (o.querySelector('[data-rm]').value || '').trim();
        if (go && (!oc || rm.length < 4)) { o.querySelector('[data-rm]').style.borderColor = '#dc2626'; toast(!oc ? 'Pehle batao kya hua' : 'Remark likho (kam se kam 4 akshar)', true); return; }
        try { await api.post('wq.grow_resolve', { key: m.key, outcome: later ? 'later' : oc, remark: later ? '' : rm }); o.remove(); toast(later ? 'Theek hai, 30 min baad yaad dilayenge' : '✓ Resolve ho gaya'); done(); }
        catch (er) { toast(er.message || 'Resolve nahi hua', true); } });
      document.body.appendChild(o);
    }
    function growBox() {
      try {
        const top = R.querySelector('.wx-top'); if (!top) return; let el = document.getElementById('wxGl');
        if (!el) { el = document.createElement('div'); el.id = 'wxGl'; el.className = 'wx-mgr'; const prev = document.getElementById('wxTkS') || document.getElementById('wxMgr') || top; prev.insertAdjacentElement('afterend', el); }
        else { const prev = document.getElementById('wxTkS') || document.getElementById('wxMgr'); if (prev && prev.nextElementSibling !== el) prev.insertAdjacentElement('afterend', el); }
        const d = window.__wxAd, id = window.__wxIdeas || {}, esc2 = (x) => esc(String(x)); el.style.cssText += ';cursor:pointer;white-space:normal;overflow:visible;text-overflow:clip;line-height:1.5;display:block;height:auto'; el.onclick = () => window.__wxAdOpen && window.__wxAdOpen();
        if (!d || !d.read) { const w = (id.big || [])[0]; el.innerHTML = coachHtml() + '📈 <b>Ticket size aur add-on:</b> Aaj ke orders ki chat padhi jaye to yahan saaf dikhega ki kahan effort nahi lagaya.' + (w ? '<br>💡 Har order me bolo: “' + esc2(w.length > 60 ? w.slice(0, 58) + '…' : w) + '”' : ''); return; }
        const n = d.n, z = d.sz || [0, 0, 0, 0];
        const part = (a, no, yes, doneWord) => { const bits = [];
          bits.push(a[0] > 0 ? '<b style="color:#b91c1c">' + a[0] + ' order me ' + no + '</b>' : '<b style="color:#15803d">Sab orders me ' + yes + ' ✓</b>');
          if (a[1] > 0) bits.push(a[1] + ' me sirf ek baar');
          if (a[3] > 0) bits.push('<span style="color:#15803d">' + a[3] + ' me ' + doneWord + ' ✓</span>');
          return bits.join(' · '); };
        const yd = d.yd || null, tm = d.team || [0, 0, 0, 0], tz = d.team_sz || [0, 0, 0, 0], tt = tm[0] + tm[1] + tm[2] + tm[3], pc = (arr) => { const t = arr[0] + arr[1] + arr[2] + arr[3]; return t ? Math.round(100 * (arr[1] + arr[2] + arr[3]) / t) : null; };
        const cmpLine = (yd && yd.read ? 'Kal: ⬆ ' + yd.sz[0] + ' aur ➕ ' + yd.n[0] + ' order me effort nahi tha' : '') + (tt >= 5 ? (yd && yd.read ? ' · ' : '') + 'Team me aaj offer: ⬆ ' + pc(tz) + '% · ➕ ' + pc(tm) + '% (aap ⬆ ' + pc(z) + '% · ➕ ' + pc(n) + '%)' : '');
        el.innerHTML = coachHtml() + '📈 <b>Aaj ke ' + d.read + ' orders me</b><br>⬆ <b>Ticket size</b> (bada size): ' + part(z, 'effort nahi lagaya', 'effort lagaya', 'maane') + '<br>➕ <b>Add-on</b> (extra perfume): ' + part(n, 'extra perfume ka offer nahi kiya', 'extra perfume ka offer kiya', 'maane') + ' ›' + (cmpLine ? '<br><span style="color:#64748b;font-size:11px">' + cmpLine + '</span>' : '');
      } catch (e) { }
    }
    // 🎯 my ticket today against the goal (one small chip, the same number as My Sales; refreshed every 5 minutes)
    { const paintTk = async () => { try { const d = await api.get('wq.tk_me'), t = d && d.tk; window.__wxTk = t; const el = R.querySelector('#wxTkT'), b = R.querySelector('#wxTk'); slowBanner(d && d.slow); if (!TIPS_OFF) { strip(t); growBox(); } if (!el || !b) return; if (!t || !(+t.goal > 0)) { b.hidden = true; return; } b.hidden = false;
        const col = t.status === 'g' ? '#7cffb2' : t.status === 'a' ? '#ffd166' : '#ff8a80', f = (x) => '₹' + Number(x || 0).toLocaleString('en-IN');
        el.innerHTML = '<i style="width:8px;height:8px;border-radius:50%;background:' + col + ';display:inline-block;flex:none"></i>' + (t.orders ? f(t.ticket) + '<span class="wx-tmt"> / ' + f(t.goal) + '</span>' : '<span class="wx-tmt">goal </span>' + f(t.goal)); b.title = 'Ticket today ' + f(t.ticket) + ' · goal ' + f(t.goal) + (t.status === 'g' ? ' ✓' : ' · next order ' + f(t.need_next)); } catch (e) { } };
      paintTk(); setInterval(() => { if (!document.hidden) paintTk(); }, 90000); }

    // 📈 my growth effort today (bigger size + add-on = extra perfume) feeds the card under the coach lines (wq.ad_me, own numbers only)
    { const paintAd = async () => { try { const d = await api.get('wq.ad_me'); window.__wxIdeas = (d && d.ideas) || null; window.__wxCoach = (d && d.coach) || null;
          { const lv = d && d.coach ? +d.coach.level || 0 : 0, key = lv + ':' + new Date().getHours(); if (lv > 0 && window.__wxCoachKey !== key) { window.__wxCoachKey = key; try { toast(lv === 2 ? '🔴 Do ghante se offer nahi ho raha — bada size + extra perfume offer karo' : '💡 Pichhle ghante me offer kam — agle order me bada size + extra perfume offer karo', lv === 2); } catch (e) { } } } window.__wxAd = d && +d.read > 0 ? d : null; window.__wxAdFull = d || null; growBox(); nudgeLine(); } catch (e) { /* no card */ } };
      window.__wxAdOpen = () => { const d = window.__wxAd || { n: [0, 0, 0, 0], sz: [0, 0, 0, 0], read: 0, missed: [], tip: '' }, ID = window.__wxIdeas || { big: [], add: [] }; const n = d.n, z = d.sz || [0, 0, 0, 0], f = (x) => '₹' + Number(x || 0).toLocaleString('en-IN'), tm = d.team || [0, 0, 0, 0], tt = tm[0] + tm[1] + tm[2] + tm[3];
        const box = (c, v, t) => '<div style="background:' + c + ';color:#fff;border-radius:9px;padding:5px 0;text-align:center;flex:1;line-height:1.15"><b style="font-size:19px;display:block">' + v + '</b><span style="font-size:10px;font-weight:700">' + t + '</span></div>';
        const o = document.createElement('div'); o.style.cssText = 'position:fixed;inset:0;z-index:99;background:rgba(0,0,0,.35);display:flex;align-items:flex-end;justify-content:center'; o.onclick = (e2) => { if (e2.target === o) o.remove(); };
        o.innerHTML = '<div style="background:#fff;color:#111b21;width:100%;max-width:430px;border-radius:16px 16px 0 0;padding:12px 14px calc(14px + env(safe-area-inset-bottom));font:13px/1.45 system-ui,sans-serif"><div style="display:flex;justify-content:space-between;align-items:center"><b style="font-size:15px">📈 Growth · today</b><span style="color:#667781;font-size:12px">' + (d.read ? d.read + ' orders read' : 'no order read yet') + (d.stars != null ? ' · ★' + d.stars : '') + (d.addon_rs ? ' · ' + f(d.addon_rs) : '') + '</span></div>'
          + '<div style="font-weight:800;margin-top:8px">⬆ Selling bigger</div><div style="display:flex;gap:5px;margin-top:3px">' + box('#2563eb', z[3], '🔵 sold bigger') + box('#7c3aed', z[2], '🟣 tried hard') + box('#92400e', z[1], '🟤 little') + box('#1f2937', z[0], '⚫ none') + '</div>'
          + '<div style="font-weight:800;margin-top:8px">➕ Add-on</div><div style="display:flex;gap:5px;margin-top:3px">' + box('#16a34a', n[3], '🟢 took') + box('#d97706', n[2], '🟡 tried hard') + box('#ea580c', n[1], '🟠 little') + box('#dc2626', n[0], '🔴 none') + '</div>'
          + (tt ? '<div style="color:#667781;font-size:11.5px;margin-top:6px">Team today: ' + Math.round(100 * tm[3] / tt) + '% of orders took the add-on · you ' + Math.round(100 * n[3] / Math.max(1, d.read)) + '%</div>' : '')
          + (ID.big.length || ID.add.length ? '<div style="margin-top:8px;background:#eff6ff;border:1px solid #bfdbfe;border-radius:10px;padding:6px 9px"><b>💡 ' + (d.read ? 'Team me chale hue shabd' : 'Aise bharega — har order me yeh bolo') + '</b>' + ID.big.map((x) => '<div style="margin-top:3px">⬆ “' + esc(x) + '”</div>').join('') + ID.add.map((x) => '<div style="margin-top:3px">➕ “' + esc(x) + '”</div>').join('') + '<div style="color:#667781;font-size:11px;margin-top:4px">Sirf clear offer (perfume + price/fayda) ginegi; chain/gift nahi; "ek aur kar du?" nahi.</div></div>' : '')
          + (d.tip ? '<div style="margin-top:8px;background:#fffbeb;border:1px solid #fde68a;border-radius:10px;padding:6px 9px">💡 Your words that worked: “' + esc(d.tip) + '”</div>' : '')
          + (((d.missed_big || []).length ? ((l) => '<div style="margin-top:8px"><b>' + l[0] + '</b>' + l[1].map((m) => '<div style="display:flex;justify-content:space-between;align-items:center;border-top:1px solid #eef0f4;padding:5px 0"><span>#' + esc(String(m.order).replace('#', '')) + '</span>' + (m.phone ? '<button type="button" data-adopen="' + esc(m.phone) + '" style="border:0;background:#25d366;color:#fff;border-radius:99px;padding:4px 11px;font-weight:700;font-size:11.5px">💬 Follow up</button>' : '') + '</div>').join('') + '</div>')(['⬆ Bada size bechne ka effort nahi — yeh orders:', d.missed_big]) : '') + ((d.missed || []).length ? ((l) => '<div style="margin-top:8px"><b>' + l[0] + '</b>' + l[1].map((m) => '<div style="display:flex;justify-content:space-between;align-items:center;border-top:1px solid #eef0f4;padding:5px 0"><span>#' + esc(String(m.order).replace('#', '')) + '</span>' + (m.phone ? '<button type="button" data-adopen="' + esc(m.phone) + '" style="border:0;background:#25d366;color:#fff;border-radius:99px;padding:4px 11px;font-weight:700;font-size:11.5px">💬 Follow up</button>' : '') + '</div>').join('') + '</div>')(['➕ Add-on offer nahi — yeh orders:', d.missed]) : ''))
          + '</div>'; document.body.appendChild(o);
        o.addEventListener('click', (e3) => { const g = e3.target.closest('[data-adopen]'); if (g) { o.remove(); try { openChat(g.dataset.adopen, {}); } catch (e4) { } } }); };
      window.__wxPaintAd = paintAd; paintAd(); setInterval(() => { if (!document.hidden) paintAd(); }, 90000); }

    // 📣 Performance popups: a morning briefing (goes away by itself) and a summary about every 4–5 hours (stays until closed). Each shown once per slot; all numbers come from My Sales (my.coach).
    { const SLOTS = [['m', 0, 'Good morning'], ['a', 14.5, 'Afternoon check'], ['e', 19, 'Evening check']], f = (x) => '₹' + Number(x || 0).toLocaleString('en-IN'), ls = (k, v) => { try { if (v === undefined) return localStorage.getItem(k); localStorage.setItem(k, v); } catch (e) { return null; } };
      const popup = (slot, d) => { const m = d.me || {}, t = d.tk || {}, qi = d.qinfo || {}, tm = d.team || {}, rows = [], pct = m.target > 0 ? Math.round(100 * (m.sales || 0) / m.target) : null;
        rows.push(['🧾 Orders', (m.orders || 0)], ['💰 Sales', f(m.sales) + (pct != null ? ' · ' + pct + '% of ' + f(m.target) : '')]);
        if (t && t.goal) rows.push(['🎯 Ticket', f(t.ticket) + ' / goal ' + f(t.goal) + (t.status === 'g' ? ' ✓' : t.need_next ? ' · next order ' + f(t.need_next) : '')]);
        if (qi && qi.queries != null) rows.push(['💬 Queries', qi.queries + ' given · ' + (qi.query_orders || 0) + ' orders' + (qi.conv != null ? ' (' + qi.conv + '%)' : '') + (qi.need_more > 0 ? ' · ' + qi.need_more + ' more order' + (qi.need_more > 1 ? 's' : '') + ' for the goal' : '')]);
        if (qi && qi.median != null) rows.push(['⚡ Reply speed', (+qi.median < 1 ? '<1' : Math.round(+qi.median * 10) / 10) + ' min typical']);
        if (t && t.pct) rows.push(['🏅 Ticket bonus', t.hit ? '+' + t.pct + '% earned' : 'worth +' + t.pct + '% when your ticket reaches the goal']);
        const tip = (d.tips || [])[0], tipT = tip ? (tip.text || tip.msg || tip.title || (Array.isArray(tip) ? tip[1] : '')) : '';
        const el = document.createElement('div'); el.setAttribute('role', 'dialog'); el.setAttribute('aria-label', 'Performance summary');
        el.style.cssText = 'position:fixed;left:50%;top:14px;transform:translateX(-50%);z-index:99999;width:min(94vw,380px);background:#1b2540;color:#fff;border-radius:16px;padding:14px 16px;box-shadow:0 10px 30px rgba(0,0,0,.35);font:14px/1.4 system-ui,sans-serif';
        el.innerHTML = '<div style="display:flex;justify-content:space-between;align-items:center;gap:8px"><b style="font-size:16px">' + esc(slot[2]) + (S.me && S.me.name ? ', ' + esc(String(S.me.name).split(' ')[0]) : '') + '</b><button type="button" aria-label="Close" style="background:rgba(255,255,255,.15);color:#fff;border:0;border-radius:99px;width:30px;height:30px;font-size:16px;cursor:pointer">✕</button></div><div style="margin-top:8px;display:grid;gap:5px">' + rows.map((r) => '<div style="display:flex;justify-content:space-between;gap:10px"><span style="opacity:.85">' + r[0] + '</span><b style="text-align:right">' + esc(r[1]) + '</b></div>').join('') + '</div>' + (tipT ? '<div style="margin-top:9px;background:rgba(124,255,178,.15);border-radius:10px;padding:7px 9px;font-size:13px">💡 ' + esc(String(tipT).slice(0, 160)) + '</div>' : '');
        const close = () => { try { el.remove(); } catch (e) { } }; el.querySelector('button').onclick = close; document.body.appendChild(el); if (slot[0] === 'm') setTimeout(close, 15000); };
      const check = async () => { try { if (document.hidden) return; const now = new Date(), h = now.getHours() + now.getMinutes() / 60, biz = (h < 10 ? new Date(now - 864e5) : now).toISOString().slice(0, 10); let pick = null;
          for (const sl of SLOTS) { const due = sl[0] === 'm' ? h >= 10 || h < 3 : h >= sl[1]; if (due && !ls('wxPop_' + biz + sl[0])) pick = sl; }
          if (!pick) return; const d = await api.get('my.coach'); if (!d || !d.me) return; SLOTS.forEach((sl) => { if (sl[1] <= pick[1] && !ls('wxPop_' + biz + sl[0])) ls('wxPop_' + biz + sl[0], '1'); }); popup(pick, d); } catch (e) { } };
      setTimeout(check, 4000); setInterval(check, 600000); }
    { const cn = R.querySelector('#wxCxN'); if (cn) cn.onclick = () => { if (!window.CXR) { toast('Refresh the page and try again.', true); return; } CXR.open({ askCustomer: true, source: 'whatsapp', onDone: () => { try { loadCxB(); } catch (e) { } } }); }; }   // ⚠ raise a complaint for ANY number — not the chat that is open
    { const fb = R.querySelector('#wxFb'); if (fb) custFindBar(fb); }
    { const ab = R.querySelector('#wxAdd'); if (ab) ab.onclick = () => addCustomer(); }
    // the open chat stays marked in the list on the left (PC), whichever list is drawn (Chats, Team, Requests, History)
    function markSel() { const p = S.cur && S.cur.phone; R.querySelectorAll('#wxM [data-p]').forEach((r) => r.classList.toggle('sel', !!p && r.dataset.p === p)); }
    try { new MutationObserver(() => markSel()).observe(R.querySelector('#wxM'), { childList: true }); } catch (e) { }
    // ---- 🔍 Search any customer (bar at the top of Chats): number with or without +91, part of a number, or a name — who has the chat; open it if allowed
    //      (a colleague's chat opens read only with Take over). The results replace the list until the box is cleared.
    function custFindBar(inp) {
      const out = R.querySelector('#wxFR'), x = R.querySelector('#wxFbX'); let t = 0, seq = 0;
      const show = (on) => { out.hidden = !on; R.querySelector('#wxM').hidden = on; R.classList.toggle('wx-fnd', on); x.hidden = !inp.value; };   // .wx-fnd hides the filter chips while searching
      const hint = '<div class="wx-empty" style="padding:22px 8px"><b>🔍</b>Type at least 3 digits or letters</div>';
      const draw = (items, q) => {
        if (!items.length) { out.innerHTML = '<div class="wx-empty" style="padding:22px 8px"><b>🤷</b>No customer found for “' + esc(q) + '”</div>'; return; }
        out.innerHTML = '<div class="wx-h">Customers · ' + items.length + '</div>' + items.map((c) => `<button type="button" class="wx-mi wx-fd" data-ph="${c.phone}" ${c.open ? '' : 'style="opacity:.6"'}><span>${c.cx ? '⚠️' : '💬'}</span><b>${esc(c.name || pretty(c.phone))}${c.mine ? '<span class="tg">Yours</span>' : (c.with ? '<span class="tg o">with ' + esc(c.with) + '</span>' : '<span class="tg o">not given to anyone</span>')}<small>${esc(pretty(c.phone))}${c.last ? ' · ' + esc(String(c.last).slice(0, 16)) : ''}${c.open ? '' : ' · ask ' + esc(c.with || 'your manager')}</small></b></button>`).join('');
      };
      S.findClear = () => { inp.value = ''; seq++; clearTimeout(t); show(false); };
      inp.oninput = () => { const q = inp.value.trim(); clearTimeout(t); if (!q) { S.findClear(); return; } show(true);
        if (q.replace(/\s/g, '').length < 3) { out.innerHTML = hint; return; }
        t = setTimeout(async () => { const my = ++seq; out.innerHTML = '<div class="wx-sk"></div><div class="wx-sk"></div>'; try { const d = await api.get('wa.g_find', { q }); if (my === seq) { S.find = d.items || []; draw(S.find, q); } } catch (e) { if (my === seq) out.innerHTML = '<div class="wx-empty">' + esc(e.message) + '</div>'; } }, 300); };
      inp.onkeydown = (e) => { if (e.key === 'Escape') S.findClear(); };
      x.onclick = () => { S.findClear(); inp.focus(); };
      out.onclick = (e) => { const b = e.target.closest('[data-ph]'); if (!b) return; const c = (S.find || []).find((y) => y.phone === b.dataset.ph); if (!c) return;
        if (!c.open) { toast('This chat is with ' + (c.with || 'someone else') + ' — ask them or your manager', true); return; }
        R.querySelectorAll('#wxFR .wx-fd').forEach((r) => r.classList.toggle('sel', r === b)); openChat(c.phone, { name: c.name }); };
    }
    R.querySelector('#wxTabs').onclick = (e) => { const b = e.target.closest('button[data-t]'); if (b) setTab(b.dataset.t); };
    function setTab(t) { if (S.findClear) S.findClear(); if (S.cur) closeChat(); if (t !== 'queries' && S.qView && S.qView.destroy) { S.qView.destroy(); S.qView = null; } S.tab = t; S.cur = null; R.querySelectorAll('.wx-chat').forEach((c) => c.remove()); draw(); }   // the old Queries view stops completely (its listener + 30 s timer)
    function drawTabs() {
      const n = (S.chats || []).filter((c) => c.waiting && c.window).length; R.querySelectorAll('#wxTabs button').forEach((b) => { b.classList.toggle('on', b.dataset.t === S.tab); const bd = b.querySelector('b'); if (bd) bd.remove(); });
      if (n) { const b = $('#wxTabs [data-t=chats]'); b.insertAdjacentHTML('beforeend', `<b>${n}</b>`); }
    }
    function drawTop() {
      const st = S.stats || {}; $('#wxS1').innerHTML = st.streak > 0 ? `🔥 ${st.streak}` : '🔥 0'; $('#wxS2').className = 'wx-pill' + (st.orders_today >= S.cfg.target ? ' g' : ''); $('#wxS2').textContent = `🎯 ${st.orders_today || 0}/${S.cfg.target || 5}`;
      $('#wxT').textContent = S.tab === 'chats' ? 'Chats' : S.tab === 'queries' ? 'My queries' : S.tab === 'history' ? 'History' : (S.me.name || 'Me');
    }
    function draw() { drawTabs(); drawTop(); if (S.tab === 'chats') { drawList(); } else if (S.tab === 'queries') drawQueries(); else if (S.tab === 'history') drawHistory(true); else drawMe(); }
    // ---- 📋 My queries (WhatsApp Sales: wq.php / wq_ui.js). The list, the type pills and the waiting timers live in wq_ui.js; a tap on a row opens the chat here.
    let qLd = null;
    function qReady(cb) {
      if (window.WaQ) return cb(); if (qLd) { qLd.push(cb); return; } qLd = [cb];
      const sc = document.createElement('script'); sc.src = 'assets/js/wq_ui.js?v=q3';
      sc.onload = () => { const q = qLd || []; qLd = null; q.forEach((f) => f()); }; sc.onerror = () => { const q = qLd || []; qLd = null; q.forEach((f) => f()); }; document.head.appendChild(sc);
    }
    function drawQueries() {
      $('#wxSeg').hidden = true; const M = $('#wxM'); if (S.qView && S.qView.destroy) S.qView.destroy(); S.qView = null; M.innerHTML = '<div class="wx-sk"></div><div class="wx-sk"></div>';
      qReady(() => {
        if (S.tab !== 'queries') return;
        if (!window.WaQ) { M.innerHTML = '<div class="wx-empty"><b>📋</b>Could not open My queries. Refresh the page.</div>'; return; }
        M.innerHTML = ''; S.qView = WaQ.myQueries(M, { api, onOpen: (p) => openChat(p) });
      });
    }

    // ------------------------------------------------------------------ chats list
    const SRC = { query: ['Query', 'o'], community: ['Community', 'g'], campaign: ['Campaign', 'b'] };
    const RDC = { pay: '#16a34a', addr: '#0284c7', neg: '#d97706', think: '#7c3aed', ask: '#475569', cold: '#64748b', cx: '#7c3aed' };
    // 📈 live growth line INSIDE an open chat — only while the order is being confirmed (the chat reads "Ready to pay"): two 3-step bars (bigger · add-on) filled by real, proper offers, and one instruction (wq.grow_chat; no lock yet)
    const GROW = { big: ['#92400e', '#7c3aed', '#2563eb'], add: ['#ea580c', '#d97706', '#16a34a'] };
    function growDraw(g) {
      const el = document.getElementById('wxGrow'); if (!el) return;
      if (!g || !g.big || !g.add) { el.innerHTML = ''; return; }
      const seg = (x, cols) => { const n = x.worked ? 3 : Math.min(2, x.tries); return '<span style="display:inline-flex;gap:2px;vertical-align:middle">' + [0, 1, 2].map((i) => '<i style="width:15px;height:8px;border-radius:4px;display:inline-block;background:' + (i < n ? cols[i] : (i === 0 && x.weak > 0 && !x.tries ? 'repeating-linear-gradient(45deg,#e5e7eb,#e5e7eb 2px,#fca5a5 2px,#fca5a5 4px)' : '#e5e7eb')) + '"></i>').join('') + '</span>'; };
      const lv = (x) => x.level, B = g.big, A = g.add;
      let ins = '', words = '';
      if (lv(A) === 0) { ins = '➕ Extra perfume offer karo'; words = '4 ki jagah 5 perfume le lo, 5th pe ₹100 off'; }
      else if (lv(B) === 0) { ins = '⬆ Bada size offer karo'; words = '50ml ki jagah 100ml le lo, per ml sasta padega'; }
      else if (lv(B) < 3 && lv(A) < 3 && !(B.refused && A.refused)) ins = 'Naye reason ke saath ek baar phir bolo';
      else ins = '✓ Badhiya — dono offer ho gaye';
      const weak = (B.weak > 0 && !B.tries) || (A.weak > 0 && !A.tries);
      el.innerHTML = '<div style="background:#fff;border-bottom:1px solid #eceef3;padding:5px 10px;display:flex;align-items:center;gap:8px;font:600 12px/1.3 system-ui,sans-serif;flex-wrap:wrap"><span>⬆ ' + seg(B, GROW.big) + '</span><span>➕ ' + seg(A, GROW.add) + '</span><span style="flex:1;min-width:120px;color:#7a4b00;cursor:' + (words ? 'pointer' : 'default') + '"' + (words ? ' data-gw="' + esc(words) + '"' : '') + '>→ ' + esc(ins) + (words ? ' <u>Use</u>' : '') + '</span>' + (weak ? '<span style="color:#b91c1c;font-size:11px">Chhoti line count nahi hui</span>' : '') + '</div>';
      const w = el.querySelector('[data-gw]'); if (w) w.onclick = () => { const t = $('#wxTx'); if (t) { t.value = w.dataset.gw; t.focus(); try { t.dispatchEvent(new Event('input')); } catch (e) { } } };
    }
    let growBusy = false;
    async function growCheck() {
      try {
        const cur = S.cur, ph = cur && cur.phone, c = ph && ((S.chats || []).find((y) => y.phone === ph) || cur.row), pay = c && c.read && c.read.k === 'pay';
        if (!pay) { growDraw(null); const el = document.getElementById('wxGrow'), ef = c && c.eff; if (el && ef && ef.length) { const A = EFFS[ef[0]], B = EFFB[ef[4] == null ? 0 : ef[4]]; el.innerHTML = '<div style="background:#f8fafc;border-bottom:1px solid #eceef3;padding:4px 10px;font:600 11.5px/1.3 system-ui,sans-serif;color:#475569">📋 Pichhle order me: ⬆ ' + B[0] + ' ' + esc(B[2]) + ' · ➕ ' + A[0] + ' ' + esc(A[2]) + '</div>'; } return; } const key = ph + ':' + (cur.last || 0);
        if (cur.growKey === key && cur.grow) { growDraw(cur.grow); return; } if (growBusy) return; growBusy = true;
        const d = await api.get('wq.grow_chat', { phone: ph }); growBusy = false; if (!S.cur || S.cur.phone !== ph) return; cur.growKey = key; cur.grow = d; growDraw(d);
      } catch (e) { growBusy = false; }
    }
    setInterval(() => { if (!document.hidden && S.cur) growCheck(); }, 25000);
    function readLines() {
      const el = document.getElementById('wxRd'); if (!el) return; const ph = S.cur && S.cur.phone, c = ph && ((S.chats || []).find((y) => y.phone === ph) || S.cur.row), r = c && c.read, life = (S.cur && S.cur.life) || '';
      growCheck(); if (!r && !life) { el.innerHTML = ''; return; } const col = r ? (RDC[r.k] || '#64748b') : '#3730a3';
      el.innerHTML = '<div class="wx-rd" style="--c:' + col + '"><div class="u"><span class="t">' + esc(r ? r.u : life) + '</span>' + (r && life ? '<em>' + esc(life) + '</em>' : '') + '</div>' + (r ? '<div class="d">👉 Do: ' + esc(r.d) + '</div>' : '') + '</div>';
    }
    // ➕ add-on effort of this customer's last read order: [level 0-3, stars, reason, order] → a tiny coloured chip (🔴 none · 🟠 little · 🟡 tried hard · 🟢 took it)
    const EFFS = [['🔴', '#dc2626', 'No add-on effort'], ['🟠', '#ea580c', 'Little add-on effort'], ['🟡', '#d97706', 'Tried hard, customer did not take the add-on'], ['🟢', '#16a34a', 'Tried, and the customer took the add-on']];
    const EFFB = [['⚫', '#1f2937', 'No effort to sell bigger (ticket size)'], ['🟤', '#92400e', 'Little effort to sell bigger'], ['🟣', '#7c3aed', 'Tried hard to sell bigger, customer did not take'], ['🔵', '#2563eb', 'Sold bigger']];
    // both efforts of the customer's last read order, two tiny chips: ⬆ ticket size (bigger) and ➕ add-on — [add-on level, stars, reason, order, bigger level]
    const effChip = (e) => { if (!(e && e.length)) return ''; const a = EFFS[e[0]], b = EFFB[e[4] == null ? 0 : e[4]]; const t = esc('order ' + (e[3] || '') + ' · ★' + e[1] + ' — ' + (e[2] || ''));
      return ' <span class="wx-chip" onclick="event.stopPropagation();window.__wxEffTip&&window.__wxEffTip(this)" style="background:' + b[1] + ';color:#fff;font-weight:800;padding:0 5px" title="' + esc(b[2]) + ' · ' + t + '">⬆' + b[0] + '</span> <span class="wx-chip" onclick="event.stopPropagation();window.__wxEffTip&&window.__wxEffTip(this)" style="background:' + a[1] + ';color:#fff;font-weight:800;padding:0 5px" title="' + esc(a[2]) + ' · ' + t + '">➕' + a[0] + '</span>'; };
    function badgeOf(c) { const b = c.badge || {}; return b.k === 'vip' ? '<span title="Very good customer">⭐</span>' : b.k === 'hot' ? '<span title="Ready to pay">🔥</span>' : b.k === 'repeat' ? '<span title="Repeat buyer">🔁</span>' : ''; }
    function timerOf(c) {
      if (!c.waiting || !c.window) return `<div>${hhmm(c.last_at)}</div>`;
      const s = c.wait_sec + (Date.now() - S.fetched) / 1000, lim = (S.cfg.unans_min || 3) * 60; const cls = s >= lim ? 'r' : s >= lim / 2 ? 'w' : 'ok';
      return `<div class="wx-t ${cls}" data-s="${c.wait_sec}">${mmss(s)}</div>`;
    }
    // ---- 👥 Team (WhatsApp managers only): every live chat of the team, filter by salesperson or search; open one → "Take over"
    // 🔎 a salesperson picker with a SEARCH box (replaces the plain "Everyone" dropdown): type a name, tap the person → only that person's chats
    function ppName(people, id, extra) { if (!id) return 'Everyone'; const a = (extra || []).concat(people || []).find((x) => x.emp_id === id); return a ? a.name : 'Everyone'; }
    function ppClose() { const d = document.getElementById('wxPp'); if (d) d.remove(); holdUntil = Date.now() + 300; }
    function ppOpen(btn, people, cur, extra, onPick) {
      ppClose(); holdFor(120000);
      if (!document.getElementById('wxPpCss')) { const st = document.createElement('style'); st.id = 'wxPpCss'; st.textContent = '.wx-ppb{flex:0 0 40%;min-width:0;border:1px solid #d0d5dd;border-radius:10px;padding:8px 10px;font-size:14px;background:#fff;text-align:left;display:flex;align-items:center;gap:6px;cursor:pointer;font-family:inherit}.wx-ppb span{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.wx-ppb i{font-style:normal;color:#667781;font-size:11px}#wxPp{position:fixed;z-index:9500;background:#fff;border:1px solid #d0d5dd;border-radius:14px;box-shadow:0 18px 50px rgba(0,0,0,.28);padding:8px;display:flex;flex-direction:column;gap:6px;max-height:64vh}#wxPp .wx-in{margin:0 !important;width:100%;box-sizing:border-box}#wxPp .l{overflow:auto;flex:1}#wxPp .it{display:flex;align-items:center;gap:8px;padding:10px 10px;border-radius:10px;font-size:15px;cursor:pointer}#wxPp .it:hover,#wxPp .it:active{background:#f0f2f5}#wxPp .it.on{background:#e7f8ef;font-weight:800}#wxPp .it small{margin-left:auto;color:#667781;font-size:11.5px}#wxPp .it em{font-style:normal;color:#16a34a;margin-left:auto}'; document.head.appendChild(st); }
      const all = [{ emp_id: 0, name: 'Everyone' }].concat(extra || []).concat((people || []).map((p) => ({ emp_id: p.emp_id, name: p.name, away: !p.present })));
      const d = document.createElement('div'); d.id = 'wxPp'; d.innerHTML = '<input class="wx-in" id="wxPpQ" type="search" placeholder="Search a salesperson…" autocomplete="off"><div class="l" id="wxPpL"></div>'; document.body.appendChild(d);
      const r = btn.getBoundingClientRect(), w = Math.min(340, window.innerWidth - 16); d.style.width = w + 'px'; d.style.left = Math.max(8, Math.min(r.left, window.innerWidth - w - 8)) + 'px'; d.style.top = (r.bottom + 4) + 'px';
      const L = d.querySelector('#wxPpL'), draw = (q) => { q = (q || '').toLowerCase().trim(); const rows = all.filter((x) => !q || x.name.toLowerCase().includes(q));
        L.innerHTML = rows.map((x) => `<div class="it ${x.emp_id === cur ? 'on' : ''}" data-e="${x.emp_id}">${esc(x.name)}${x.away ? '<small>away</small>' : ''}${x.emp_id === cur ? '<em>✓</em>' : ''}</div>`).join('') || '<div class="wx-empty" style="padding:14px">Nobody found.</div>';
        L.querySelectorAll('[data-e]').forEach((it) => { it.onclick = () => { const id = +it.dataset.e; ppClose(); document.removeEventListener('mousedown', out, true); onPick(id); }; }); };
      const out = (e) => { if (!d.contains(e.target) && e.target !== btn && !btn.contains(e.target)) { ppClose(); document.removeEventListener('mousedown', out, true); } };
      setTimeout(() => document.addEventListener('mousedown', out, true), 0); draw(''); const qi = d.querySelector('#wxPpQ'); qi.oninput = () => draw(qi.value); qi.focus();
    }
    async function loadTeam() {
      if (!(S.me && S.me.team)) return; S.tm = S.tm || { emp: 0, q: '', rows: null, people: null };
      try { const d = await api.get('wa.g_inbox', S.tm.emp ? { all: 1, emp: S.tm.emp } : { all: 1 }); S.tm.rows = d.chats || []; } catch (e) { S.tm.err = e.message; }
      if (!S.tm.people) { try { S.tm.people = (await api.get('wa.people')).people || []; } catch (e) { S.tm.people = []; } }
      if (S.tab === 'chats' && S.filter === 'team' && (!S.cur || wide())) { if (held()) pend = 1; else drawTeam(); }
    }
    function drawTeam() {
      const M = $('#wxM'), T = S.tm || {}; if (!T.rows) { M.innerHTML = '<div class="wx-sk"></div><div class="wx-sk"></div>'; return; }
      const q = (T.q || '').toLowerCase().trim(), rows = T.rows.filter((c) => !q || (c.name || '').toLowerCase().includes(q) || String(c.phone).includes(q.replace(/\D/g, '').slice(-10) || '@'));
      const keep = document.activeElement && document.activeElement.id === 'wxTq';
      M.innerHTML = `<div class="wx-tm"><button type="button" id="wxTe" class="wx-ppb" aria-label="Salesperson"><span>${esc(ppName(T.people, T.emp))}</span><i>▾</i></button><input id="wxTq" class="wx-in" type="search" placeholder="Search name or number" value="${esc(T.q || '')}"></div>
        <div class="wx-h">Team live chats · ${rows.length}${T.emp ? ' · ' + esc(((T.people || []).find((p) => p.emp_id === T.emp) || {}).name || '') : ''}</div>`
        + (rows.length ? `<div class="wx-card wx-lst">${rows.map((c) => row(Object.assign({}, c, { team: 1 }))).join('')}</div>` : '<div class="wx-empty"><b>👥</b>No live chats here.</div>');
      $('#wxTe').onclick = function () { ppOpen(this, T.people, T.emp, [], (id) => { T.emp = id; T.rows = null; drawTeam(); loadTeam(); }); };
      const ti = $('#wxTq'); ti.oninput = () => { const p = ti.selectionStart; T.q = ti.value; drawTeam(); const n = $('#wxTq'); n.focus(); n.setSelectionRange(p, p); }; if (keep) { ti.focus(); ti.setSelectionRange(ti.value.length, ti.value.length); }
      M.querySelectorAll('.wx-row[data-p]').forEach((r) => { r.onclick = () => openChat(r.dataset.p); });
    }
    // 🙋 a Requests chat read before taking it: the big button at the bottom takes it (new chat → wq.req_take, a late one → wq.grab)
    async function takeReq() {
      if (!S.cur || !S.cur.peek) return; const phone = S.cur.phone, pkk = S.cur.peek, b = $('#wxPk'); if (b) { b.disabled = true; b.textContent = 'Taking…'; }
      try { await api.post(pkk === 'grab' ? 'wq.grab' : pkk === 'rescue' ? 'wq.rescue_take' : 'wq.req_take', { phone }); S.req = (S.req || []).filter((x) => x.phone !== phone); S.reqLate = (S.reqLate || []).filter((x) => x.phone !== phone); S.grab = (S.grab || []).filter((x) => x.phone !== phone); S.rescue = (S.rescue || []).filter((x) => x.phone !== phone);
        if (S.cur && S.cur.phone === phone) { S.cur.peek = ''; S.cur.row.emp = S.me && S.me.emp_id; const bx = $('#wxPkB'); if (bx) bx.remove(); drawFoot(); } toast('The chat is yours now ✓ — reply below'); loadList(true); }
      catch (er) { toast(er.message, true); if (b) { b.disabled = false; b.textContent = '✋ Take over this chat'; } loadReq(); }
    }
    async function takeOver() {
      if (!S.cur) return; const phone = S.cur.phone, b = $('#wxToB'); if (b) { b.disabled = true; b.textContent = 'Taking over…'; }
      try { const r = await api.post('wa.takeover', { phone }); if (S.cur && S.cur.phone === phone) { S.cur.row.emp = S.me.emp_id; S.cur.watch = false; const bx = $('#wxTo'); if (bx) bx.remove(); const f = $('#wxFoot'); if (f) f.innerHTML = ''; drawFoot(); } toast(r.from ? 'You took over from ' + r.from + ' ✓' : 'The chat is yours now ✓'); loadList(true); if (S.tm) loadTeam(); }
      catch (e) { toast(e.message, true); if (b) { b.disabled = false; b.textContent = '🔄 Take over'; } }
    }
    // ---- ↪️ Hand over (every salesperson): give your own chat to a colleague — search by name, see who is at work / full
    function openHandover(mgr) {
      if (!S.cur) return; const phone = S.cur.phone, sh = sheet(mgr ? 'Assign this chat to…' : 'Hand over this chat'); let people = null, q = '';
      const draw = () => {
        if (!people) { sh.body.innerHTML = '<div class="wx-sk"></div>'; return; }
        const me = S.me && S.me.emp_id, l = people.filter((p) => p.emp_id !== me && (!q || p.name.toLowerCase().includes(q)));
        sh.body.innerHTML = `<input class="wx-in" id="wxHo" type="search" placeholder="Search a colleague" value="${esc(q)}" style="margin-top:0">` + (l.length ? l.map((p) => `<button type="button" class="wx-mi" data-e="${p.emp_id}" ${p.present && !p.full ? '' : 'style="opacity:.6"'}><span>${p.present ? '🟢' : '⚪'}</span><b>${esc(p.name)}<small>${p.present ? (p.full ? 'Online · full' : 'Online') : 'Offline · not punched in'}</small></b></button>`).join('') : '<div class="wx-empty">Nobody matches.</div>');
        const i = $('#wxHo', sh.body) || sh.body.querySelector('#wxHo'); i.oninput = () => { q = i.value.toLowerCase().trim(); const p = i.selectionStart; draw(); const n = sh.body.querySelector('#wxHo'); n.focus(); n.setSelectionRange(p, p); };
      };
      sh.body.onclick = async (e) => {
        const b = e.target.closest('[data-e]'); if (!b) return; const p = people.find((x) => x.emp_id === +b.dataset.e); if (!p) return;
        if (!confirm('Hand this chat to ' + p.name + '?' + (p.present ? (p.full ? '\n' + p.name + ' already has many open chats.' : '') : '\n' + p.name + ' is not at work right now.'))) return;
        if (mgr) {      // manager / admin: assign straight away; a manager who is not a WhatsApp admin takes the chat first, then hands it on — the chat stays open here
          try { try { await api.post('wa.assign', { phone, emp_id: p.emp_id }); } catch (e1) { if (!/only an admin|only the person/i.test(e1.message || '')) throw e1; await api.post('wa.takeover', { phone }); await api.post('wa.transfer', { phone, emp_id: p.emp_id }); }
            sh.close(); toast('Assigned to ' + p.name + ' ✓'); loadList(true); openChat(phone); }
          catch (er) { toast(er.message, true); } return;
        }
        try { await api.post('wa.transfer', { phone, emp_id: p.emp_id }); sh.close(); toast('Handed over to ' + p.name + ' ✓'); if (history.state && history.state.wxChat) history.back(); else closeChat(); }
        catch (er) { toast(er.message, true); }
      };
      draw(); api.get('wa.people').then((d) => { people = d.people || []; draw(); }).catch((er) => { sh.body.innerHTML = `<div class="wx-empty">${esc(er.message)}</div>`; });
    }
    function row(c) {
      const src = SRC[c.src], h = hue(c.phone);
      if (c.cx) return `<div class="wx-row h-cx${S.cur && S.cur.phone === c.phone ? ' sel' : ''}" data-p="${c.phone}"><div class="wx-av" style="background:hsl(${h} 55% 48%)">${esc(initials(c.name, c.phone))}</div><div class="wx-mid"><div class="wx-nm">${esc(c.name || pretty(c.phone))}</div><div class="wx-sub">${c.mine ? '✓ ' : ''}${esc(c.preview)}</div><div style="margin-top:2px"><span class="wx-chip" style="background:#f3e8ff;color:#6b21a8;font-weight:800">⚠ Complaint</span></div></div><div class="wx-tm">${timerOf(c)}${c.unread ? `<span class="wx-dot">${c.unread}</span>` : ''}</div></div>`;   // 🎫 owner (22 Nov): a complaint chat shows ONLY the Complaint tag
      return `<div class="wx-row ${c.heat ? 'h-' + c.heat : ''}${S.cur && S.cur.phone === c.phone ? ' sel' : ''}" data-p="${c.phone}"><div class="wx-av" style="background:hsl(${h} 55% 48%)">${esc(initials(c.name, c.phone))}</div><div class="wx-mid"><div class="wx-nm">${esc(c.name || pretty(c.phone))} ${badgeOf(c)}${effChip(c.eff)}</div>
        <div class="wx-sub">${c.mine ? '✓ ' : ''}${esc(c.preview)}</div>${utRow(c)}${c.read ? `<div class="wx-rd1" style="color:${RDC[c.read.k] || '#64748b'}">${esc(c.read.u.split(' · ')[0])} → ${esc(c.read.d)}</div>` : ''}<div style="margin-top:2px">${c.life ? `<span class="wx-chip" style="background:${({ new: '#fee2e2;color:#991b1b', waiting: '#ffedd5;color:#9a3412', hot: '#fee2e2;color:#991b1b', rescue: '#ede9fe;color:#5b21b6', bot: '#e0f2fe;color:#075985', ordered: '#dcfce7;color:#166534', complaint: '#f3e8ff;color:#6b21a8', talking: '#dcfce7;color:#166534' })[c.life.key] || '#f1f5f9;color:#475569'};font-weight:800">${esc(c.life.label)}</span>` : ''}${c.life && (c.life.want_label || c.life.day != null) ? `<span class="wx-chip" style="background:#f1f5f9;color:#475569">${esc(c.life.want_label || '')}${c.life.day != null ? (c.life.want_label ? ' · ' : '') + 'day ' + c.life.day : ''}</span>` : ''}${c.not_mine ? `<span class="wx-chip" style="background:#fef3c7;color:#92400e">🏷 now with ${esc(c.emp_name || 'nobody')}</span>` : ''}${c.closed ? '<span class="wx-chip" style="background:#e5e7eb;color:#475569">✓ closed</span>' : ''}${src ? `<span class="wx-chip ${src[1]}">${src[0]}</span>` : ''}${c.origin ? `<span class="wx-chip" style="background:#fdf2f8;color:#9d174d">${esc(c.origin)}</span>` : ''}${c.num ? `<span class="wx-chip m">${esc(String(c.num).replace(/^Number\s*/i, 'N').slice(0, 8))}</span>` : ''}${c.hot ? '<span class="wx-chip r">PAY NOW</span>' : ''}${c.biz ? '<span class="wx-chip m">🏢 Business</span>' : ''}${c.team && c.emp_name ? `<span class="wx-chip b">👤 ${esc(c.emp_name)}</span>` : ''}</div></div>
        <div class="wx-tm">${c.fresh ? '<span class="wx-new" title="New for you — it stays until you reply"></span>' : ''}${timerOf(c)}${c.unread ? `<span class="wx-dot">${c.unread}</span>` : ''}</div></div>`;
    }
    // ⏷ Filter (same as the admin Chats): the order of my list + show only … — works on top of All / Waiting / From ad / 🔥
    const FL_SORT = [['', 'Waiting first (default)'], ['new', 'Newest first'], ['old', 'Oldest first'], ['az', 'Name A → Z'], ['za', 'Name Z → A']];
    // 🔥 Hot = every chat that SHOWS 🔥 / the hot colour: the hot flag, the 'ready to buy' tag, or hot marked by the bot (c.heat) — the Filter used to look at the flag only
    const isHot = (c) => !c.cx && !!(c.hot || c.heat === 'hot' || (c.badge && c.badge.k === 'hot'));   // a complaint chat is never hot
    const FL_ONLY = [['noresp', 'Not responded — I have not answered yet'], ['late', 'Waiting too long'], ['hot', '🔥 Hot — ready to buy'], ['cx', 'Complaint'], ['ad', '📣 From ad']];
    // 📅 owner (18 Nov): Filter = WHICH customers (All / 🆕 Query / 📣 Campaign + Community) and WHEN they wrote (any day / today / yesterday / last 7 days / a custom day or range). "Today" = the business day (10 AM → 10 AM).
    // 🏷 MY OWN TAGS (owner, 18 Nov): my private labels on customers — make them in a customer's Details, filter by them in Filter. Colour 0..4.
    const UT_COL = [['#dbeafe', '#1e40af'], ['#fce7f3', '#9d174d'], ['#dcfce7', '#166534'], ['#fef3c7', '#92400e'], ['#ede9fe', '#5b21b6']];
    const utChip = (t, x, sel) => { const k = UT_COL[(+t.color || 0) % 5]; return `<span style="display:inline-flex;align-items:center;gap:5px;background:${k[0]};color:${k[1]};border-radius:14px;padding:3px ${x ? 5 : 9}px 3px 9px;font-weight:800;font-size:12px;margin:0 4px 4px 0;${sel ? 'outline:2px solid #00a884;' : ''}">${esc(t.name)}${x || ''}</span>`; };
    async function loadUt(force) { if (S.ut && !force) return S.ut; try { const d = await api.get('wa.g_utags'); S.ut = d.tags || []; } catch (e) { S.ut = S.ut || []; } return S.ut; }
    const utRow = (c) => { const ids = c.ut || []; if (!ids.length || !S.ut) return ''; const L = ids.map((i) => (S.ut || []).find((t) => t.id === i)).filter(Boolean); if (!L.length) return ''; return `<div style="margin-top:3px">${L.slice(0, 2).map((t) => utChip(t)).join('')}${L.length > 2 ? `<span class="wx-chip m">+${L.length - 2}</span>` : ''}</div>`; };
    const z2 = (n) => String(n).padStart(2, '0'), ymdOf = (d) => d.getFullYear() + '-' + z2(d.getMonth() + 1) + '-' + z2(d.getDate());
    function bizWin(F) {   // [from, to) as 'YYYY-MM-DD HH:MM' strings, or null = no date filter
      const now = new Date(), st = new Date(now.getFullYear(), now.getMonth(), now.getDate(), 10, 0), t0 = now >= st ? st : new Date(st.getTime() - 864e5), f = (d) => ymdOf(d) + ' ' + z2(d.getHours()) + ':' + z2(d.getMinutes());
      if (F.day === 'today') return [f(t0), f(new Date(t0.getTime() + 864e5))];
      if (F.day === 'yesterday') return [f(new Date(t0.getTime() - 864e5)), f(t0)];
      if (F.day === '7d') return [f(new Date(Date.now() - 7 * 864e5)), '9999-12-31 00:00'];
      if (F.day === 'custom' && F.df) { const a = new Date(F.df + 'T10:00:00'), b = new Date((F.dt || F.df) + 'T10:00:00'); return [f(a), f(new Date(b.getTime() + 864e5))]; }
      return null;
    }
    const flWide = (F) => !!F && (F.day === 'today' || F.day === 'yesterday'), flTag = (F) => !!F && (!!F.tag || F.day === '7d' || F.day === 'custom'), flUt = (F) => ((F && F.tags) || []).map(Number).filter((x) => x > 0).sort((a, b) => a - b).join(',');   // 🏷 the picked personal tags: the server adds EVERY customer with one of them to the list (closed / older chats too), so the list matches the number on the tag
    function flApply(list, F) {
      const has = (k) => F.only.includes(k), W = bizWin(F);
      const typeOk = (c) => !F.type || (F.type === 'query' ? c.src === 'query' : F.type === 'other' ? !(c.src === 'query' || c.src === 'campaign' || c.src === 'community') : (c.src === 'campaign' || c.src === 'community'));   // 💬 Other = customers that came through none of the three (an auto message, a direct chat, a salesperson's own add)
      const TG = (F.tags || []).map(Number), tagOk = (c) => { if (!TG.length) return true; const ids = c.ut || [], none = TG.includes(0), real = TG.filter((x) => x !== 0); if (F.tmode === 'all') return (!none || !ids.length) && real.every((x) => ids.includes(x)) && (!none || !real.length); return (none && !ids.length) || real.some((x) => ids.includes(x)); };   // 🏷 Any = one of the picked tags (or "no tag"); All = every picked tag
      const dayOk = (c) => { if (!W) return true; const d = String(c.last_at || '').slice(0, 16); return d >= W[0] && d < W[1]; };   // the customer wrote in that window
      let L = list.filter((c) => (!has('noresp') || c.noresp) && (!has('late') || c.overdue) && (!has('hot') || isHot(c)) && (!has('cx') || c.cx) && (!has('ad') || (c.src === 'query' && !c.cx)) && typeOk(c) && dayOk(c) && tagOk(c));
      const nm = (c) => String(c.name || '').trim().toLowerCase(), t = (c) => String(c.last_at || '');
      if (F.sort === 'new') L = L.slice().sort((a, b) => t(b).localeCompare(t(a))); else if (F.sort === 'old') L = L.slice().sort((a, b) => t(a).localeCompare(t(b)));
      else if (F.sort === 'az' || F.sort === 'za') { const d = F.sort === 'az' ? 1 : -1; L = L.slice().sort((a, b) => (!nm(a)) - (!nm(b)) || d * nm(a).localeCompare(nm(b)) || d * String(a.phone).localeCompare(String(b.phone))); }
      if (!has('cx')) L = L.filter((c) => !c.cx).concat(L.filter((c) => c.cx));   // 🎫 owner (1 Dec 2026): complaint chats at the very bottom under any filter / sort
      return L;
    }
    function openFilter() {
      const F = S.fl || (S.fl = { sort: '', only: [] }), sh = sheet('Filter'), nr = (S.chats || []).filter((c) => c.noresp).length, nh = (S.chats || []).filter(isHot).length;
      const D = { sort: F.sort || '', only: (F.only || []).slice(), tag: !!F.tag && !F.tagAuto, type: F.type || '', day: F.day || '', df: F.df || '', dt: F.dt || '', tags: (F.tags || []).map(Number), tmode: F.tmode || 'any' };
      const lab = (t, top) => `<div style="font-size:12px;font-weight:800;letter-spacing:.05em;color:var(--mut);margin:${top == null ? 14 : top}px 0 6px">${t}</div>`;
      const seg = (k, arr) => `<div style="display:flex;gap:6px">${arr.map(([v, l]) => `<button type="button" data-d="${k}:${v}" style="flex:1;border:1.5px solid ${D[k] === v ? '#00a884' : '#d1d5db'};background:${D[k] === v ? '#e6f6ea' : '#fff'};color:${D[k] === v ? '#047857' : '#111827'};border-radius:12px;padding:11px 4px;font-weight:800;font-size:13.5px">${l}</button>`).join('')}</div>`;
      const chips = (k, arr) => `<div style="display:flex;gap:6px;flex-wrap:wrap">${arr.map(([v, l]) => `<button type="button" data-d="${k}:${v}" style="border:1.5px solid ${D[k] === v ? '#00a884' : '#d1d5db'};background:${D[k] === v ? '#00a884' : '#fff'};color:${D[k] === v ? '#fff' : '#111827'};border-radius:18px;padding:8px 12px;font-size:13.5px;font-weight:${D[k] === v ? 800 : 600}">${l}</button>`).join('')}</div>`;
      const opt = (type, name, k, l, on, extra) => `<label style="display:flex;align-items:center;gap:12px;padding:12px 4px;border-bottom:1px solid var(--line);font-size:15px;cursor:pointer"><input type="${type}" name="${name}" value="${k}"${on ? ' checked' : ''} style="width:22px;height:22px;flex:none;margin:0;accent-color:#00a884"><span style="flex:1">${l}</span>${extra || ''}</label>`;
      const TL = () => S.ut || [];
      const needTag = () => D.tag || D.day === '7d' || D.day === 'custom', needWide = () => D.day === 'today' || D.day === 'yesterday';
      const countTxt = () => { const T = Object.assign({}, D, { only: D.only }); const same = !!(S.lm) && S.lm.tag === needTag() && S.lm.wide === needWide() && (S.lm.ut || '') === flUt(D); if (!same) return 'Show chats'; const n = flApply(S.chats || [], T).length; return 'Show ' + n + ' chat' + (n === 1 ? '' : 's'); };
      const draw = () => {
        const wk = D.type === 'query' ? 'Query came' : D.type === 'camp' ? 'Campaign / Community replied' : D.type === 'other' ? 'Customer wrote' : 'Customer wrote';
        sh.body.innerHTML = lab('WHICH CUSTOMERS', 4) + seg('type', [['', 'All'], ['query', '🆕 Query'], ['camp', '📣 Campaign'], ['other', '💬 Other']]) + '<div style="font-size:12px;color:var(--mut);margin-top:5px">Campaign also includes Community queries. Other = chats that came from none of these (an automatic message, a direct chat, a customer you added).</div>'
          + lab('🏷 MY TAGS') + (TL().length ? `<div style="display:flex;flex-wrap:wrap">${TL().map((t) => `<button type="button" data-d="ut:${t.id}" style="border:0;background:none;padding:0">${utChip({ name: t.name + ' · ' + t.n + (D.tags.includes(t.id) ? ' ✓' : ''), color: t.color }, '', D.tags.includes(t.id))}</button>`).join('')}<button type="button" data-d="ut:0" style="border:0;background:none;padding:0"><span style="display:inline-flex;background:#e5e7eb;color:#475569;border-radius:14px;padding:3px 9px;font-weight:800;font-size:12px;margin:0 4px 4px 0;${D.tags.includes(0) ? 'outline:2px solid #00a884;' : ''}">⊘ No tag${D.tags.includes(0) ? ' ✓' : ''}</span></button></div>` + (D.tags.length > 1 ? seg('tmode', [['any', 'Any one of them'], ['all', 'All of them']]) + '<div style="font-size:12px;color:var(--mut);margin-top:5px">Any = customers with at least one picked tag · All = with every picked tag.</div>' : '') : '<div style="font-size:12px;color:var(--mut)">You have no tags yet. Open a customer → Details → 🏷 My tags → ＋ Tag to make one.</div>')
          + lab(wk.toUpperCase() + ' ON') + chips('day', [['', 'Any day'], ['today', 'Today'], ['yesterday', 'Yesterday'], ['7d', 'Last 7 days'], ['custom', '📅 Pick a date']])
          + (D.day === 'custom' ? `<div style="display:flex;gap:8px;margin-top:8px"><label style="flex:1;font-size:11px;font-weight:800;color:var(--mut)">FROM<input type="date" id="wxDf" value="${esc(D.df)}" max="${ymdOf(new Date())}" style="width:100%;margin-top:2px;padding:9px;border:1.5px solid #00a884;border-radius:10px;font-size:15px;box-sizing:border-box"></label><label style="flex:1;font-size:11px;font-weight:800;color:var(--mut)">TO<input type="date" id="wxDt" value="${esc(D.dt)}" max="${ymdOf(new Date())}" style="width:100%;margin-top:2px;padding:9px;border:1.5px solid #00a884;border-radius:10px;font-size:15px;box-sizing:border-box"></label></div><div style="font-size:12px;color:var(--mut);margin-top:5px">One date = just that day. Older days are searched in “My tag” (30 days).</div>` : '')
          + (D.day === 'today' || D.day === 'yesterday' ? '<div style="font-size:12px;color:var(--mut);margin-top:5px">A day runs from 10 AM to 10 AM.</div>' : '')
          + lab('CHATS') + chips('tag', [['0', 'My chats now'], ['1', '🏷 My tag — ever mine (30 days)']]).replace(/data-d="tag:(\d)"/g, 'data-d="tag:$1"')
          + lab('SORT BY') + FL_SORT.map(([k, l]) => opt('radio', 'fls', k, l, D.sort === k)).join('')
          + lab('SHOW ONLY') + FL_ONLY.map(([k, l]) => opt('checkbox', 'flo', k, l, D.only.includes(k), k === 'noresp' ? `<b style="color:#dc2626">${nr}</b>` : (k === 'hot' ? `<b style="color:#c2410c">${nh}</b>` : ''))).join('')
          + `<div style="display:flex;gap:10px;margin-top:16px;position:sticky;bottom:0;background:var(--card,#fff);padding:8px 0 4px"><button type="button" class="wx-btn" data-x="reset" style="flex:1;min-height:48px;border-radius:99px;background:#fff;color:#111827;border:1px solid #d1d5db;font-weight:700">Reset</button><button type="button" class="wx-btn" data-x="go" style="flex:2;min-height:48px;border-radius:99px;background:#00a884;color:#fff;border:0;font-weight:800">${countTxt()}</button></div>`;
        // the 'tag' chips are 0 / 1: mark the active one
        sh.body.querySelectorAll('[data-d^="tag:"]').forEach((b) => { const on = (b.dataset.d === 'tag:1') === !!D.tag; b.style.background = on ? '#00a884' : '#fff'; b.style.color = on ? '#fff' : '#111827'; b.style.borderColor = on ? '#00a884' : '#d1d5db'; b.style.fontWeight = on ? 800 : 600; });
        const df = sh.body.querySelector('#wxDf'), dt = sh.body.querySelector('#wxDt');
        const ch = () => { D.df = df ? df.value : ''; D.dt = dt ? dt.value : ''; if (D.df && D.dt && D.dt < D.df) D.dt = D.df; }; if (df) df.onchange = () => { ch(); draw(); }; if (dt) dt.onchange = () => { ch(); draw(); };
        sh.body.querySelectorAll('input[name=fls]').forEach((x) => { x.onchange = () => { D.sort = x.value; }; });
        sh.body.querySelectorAll('input[name=flo]').forEach((x) => { x.onchange = () => { D.only = [...sh.body.querySelectorAll('input[name=flo]:checked')].map((y) => y.value); const g = sh.body.querySelector('[data-x=go]'); if (g) g.textContent = countTxt(); }; });
      };
      sh.body.onclick = (e) => {
        const dd = e.target.closest('[data-d]'); if (dd) { const [k, v] = dd.dataset.d.split(':'); if (k === 'ut') { const id = +v, i = D.tags.indexOf(id); if (i >= 0) D.tags.splice(i, 1); else D.tags.push(id); } else if (k === 'tag') D.tag = v === '1'; else { D[k] = v; if (k === 'type') { /* keep the day when switching type */ } if (k === 'day' && v === 'custom' && !D.df) { const y = ymdOf(new Date(Date.now() - 864e5)); D.df = y; D.dt = y; } } draw(); return; }
        const b = e.target.closest('[data-x]'); if (!b) return;
        const wasTag = flTag(F), wasWide = flWide(F), wasUt = flUt(F);
        if (b.dataset.x === 'reset') { F.sort = ''; F.only = []; F.tag = false; F.tagAuto = false; F.type = ''; F.day = ''; F.df = ''; F.dt = ''; F.tags = []; F.tmode = 'any'; }
        else { F.sort = D.sort; F.only = D.only.slice(); F.tag = D.tag; F.tagAuto = false; F.tags = D.tags.slice(); F.tmode = D.tmode; F.type = D.type; F.day = D.day; F.df = D.df; F.dt = D.dt || D.df; if ((D.day === '7d' || D.day === 'custom') && !D.tag) { F.tag = true; F.tagAuto = true; } }   // an older day is searched in the 30-day “My tag” list
        try { localStorage.setItem('wx_fl', JSON.stringify(F)); } catch (er) { } sh.close(); if (wasTag !== flTag(F) || wasWide !== flWide(F) || wasUt !== flUt(F)) { S.loaded = false; drawList(); loadList(); } else drawList(); };
      draw(); loadUt().then(() => { if (sh.body.isConnected) draw(); });
    }
    try { const sv = JSON.parse(localStorage.getItem('wx_fl') || 'null'); if (sv && Array.isArray(sv.only)) { const on = sv.only.map(String), dy = String(sv.day || '') || (on.includes('today') ? 'today' : on.includes('yesterday') ? 'yesterday' : ''); S.fl = { sort: String(sv.sort || ''), only: on.filter((x) => x !== 'today' && x !== 'yesterday'), tag: !!sv.tag, type: String(sv.type || ''), day: dy, df: String(sv.df || ''), dt: String(sv.dt || ''), tags: Array.isArray(sv.tags) ? sv.tags.map(Number) : [], tmode: sv.tmode === 'all' ? 'all' : 'any' }; } } catch (e) { }
    function openPending() {
      const L = S.holdItems || [], off = (Date.now() - (S.holdAt || Date.now())) / 1000, sh = sheet('⏳ Answer these first · ' + L.length + ' left');
      sh.body.innerHTML = '<div style="color:#667781;font-size:12.5px;margin-bottom:6px">Each one needs a proper answer (a few words), not just “ok”. When you have answered all of them, the red and orange chats come back for you.</div>' + (L.length ? L.map((x) => `<div class="wx-pit"><span class="wx-pic ${x.kind === 'cx' ? 'c' : ''}">${x.kind === 'cx' ? '⚠' : '💬'}</span><div class="wx-pib"><b>${esc(x.name || pretty(x.phone))}${x.kind === 'cx' ? ' · complaint' : ''}</b><span>${esc(x.txt || '')}</span></div><div class="wx-pit-t">${mmss((x.sec || 0) + off)}</div><button type="button" class="wx-btn" data-op="${esc(x.phone)}" style="min-height:36px;padding:0 14px;font-weight:800">Open</button></div>`).join('') : '<div class="wx-empty">All answered 🎉</div>');
      sh.body.onclick = (e) => { const b = e.target.closest('[data-op]'); if (!b) return; sh.close(); openChat(b.dataset.op); };
    }
    function openNeed(phone) {
      const x = (S.needs || []).find((y) => y.phone === phone); if (!x) return; const sh = sheet((x.level === 'red' ? '🔴 ' : '🟠 ') + (x.name || pretty(x.phone)));
      sh.body.innerHTML = `<div style="font-weight:700;margin-top:2px">${esc(x.why || '')}</div>${x.txt ? `<div style="margin-top:6px;background:#f0f2f5;border-radius:12px;padding:9px 11px;white-space:pre-wrap">${esc(x.txt)}</div>` : ''}<div id="wxNdC" style="margin-top:8px;max-height:34vh;overflow:auto"></div><div style="margin-top:6px;color:#667781;font-size:12.5px">Waiting ${mmss((x.sec || 0) + ((S.fetched || 0) - (S.reqAt || S.fetched || 0)) / 1000)}${x.holder && !x.own ? ' · ' + esc(x.holder) + ' has the chat' : ''}</div><div style="display:flex;gap:8px;margin-top:12px">${x.level !== 'red' ? '<button class="wx-btn gh" id="wxNdX" style="flex:1">✕ Not a lead</button>' : ''}<button class="wx-btn" id="wxNdG" style="flex:2;min-height:46px;font-weight:800;background:${x.level === 'red' ? '#e11d48' : '#f59e0b'};color:${x.level === 'red' ? '#fff' : '#1c1300'};border:0">${x.own ? 'Reply' : '✋ Take'}</button></div>`;
      // 👀 the last messages of the chat (read-only), so you know what was said before you take it
      (async () => { const box = sh.body.querySelector('#wxNdC'); if (!box) return; box.innerHTML = '<div style="color:#667781;font-size:12.5px">Loading the chat…</div>';
        try { const d = await api.get('wq.need_peek', { phone }); const L = d.messages || []; if (!L.length) { box.innerHTML = ''; return; }
          box.innerHTML = L.map((m) => { const mine = m.dir === 'out', who = m.who === 'bot' ? '🤖 Bot' : (mine ? 'We' : 'Customer'); return `<div style="display:flex;${mine ? 'justify-content:flex-end' : ''};margin:3px 0"><div style="max-width:86%;padding:6px 10px;border-radius:12px;font-size:13px;line-height:1.4;white-space:pre-wrap;background:${mine ? '#d9fdd3' : '#f0f2f5'};color:#111"><div style="font-size:10.5px;color:#667781;font-weight:700">${who}</div>${esc(m.text)}</div></div>`; }).join(''); box.scrollTop = box.scrollHeight; } catch (e) { box.innerHTML = ''; } })();
      const gone = () => { S.needs = (S.needs || []).filter((y) => y.phone !== phone); sh.close(); drawList(); };
      const bx = sh.body.querySelector('#wxNdX'); if (bx) bx.onclick = async () => { bx.disabled = true; try { await api.post('wq.need_dismiss', { phone }); gone(); } catch (er) { toast(er.message, true); bx.disabled = false; } };
      sh.body.querySelector('#wxNdG').onclick = async (e) => { if (x.own) { sh.close(); openChat(phone); return; } e.target.disabled = true; e.target.textContent = '…'; try { await api.post('wq.need_take', { phone }); S.needs = (S.needs || []).filter((y) => y.phone !== phone); sh.close(); await loadList(true); openChat(phone); } catch (er) { toast(er.message, true); e.target.disabled = false; e.target.textContent = '✋ Take'; loadReq(); } };
    }
    setInterval(() => { R.querySelectorAll('.wx-stt[data-s]').forEach((el) => { const sec = (+el.dataset.s) + (Date.now() - S.fetched) / 1000; el.textContent = sec < 3600 ? mmss(sec) : Math.floor(sec / 3600) + 'h' + (sec % 3600 >= 60 ? String(Math.floor((sec % 3600) / 60)).padStart(2, '0') : ''); }); }, 1000);
    function drawList() {
      $('#wxSeg').hidden = false; const M = $('#wxM'); if (!S.loaded) { M.innerHTML = '<div class="wx-sk"></div><div class="wx-sk"></div><div class="wx-sk"></div>'; $('#wxSeg').innerHTML = ''; return; }
      const f = S.filter; const all = S.chats; let list = all.filter((c) => !f || (f === 'wait' ? c.waiting : f === 'new' ? c.src === 'query' : f === 'hot' ? isHot(c) : true));
      const FL = S.fl || (S.fl = { sort: '', only: [] }); list = flApply(list, FL);
      const segs = [['', 'All ' + all.length], ['wait', '⏱ Waiting ' + (S.counts.waiting || 0)], ['req', '🙋 Requests ' + (S.req ? reqN() : '')], ['cx', '⚠ Complaints' + (S.cxB && S.cxB.items.length ? ' ' + S.cxB.items.length : '')], ['new', '📣 From ad'], ['hot', '🔥 ' + (S.counts.hot || 0)]]; if (S.rescueOn) segs.splice(3, 0, ['rescue', '🛟 Rescue ' + (S.rescue ? S.rescue.length : '') + ((S.rescueMine || []).some((x) => x.decide) ? ' ⏰' : '')]); if (S.me && S.me.team) segs.push(['team', '👥 Team']); if (unpaidN()) segs.splice(3, 0, ['unpaid', '💳 Not paid ' + unpaidN()]); else if (S.filter === 'unpaid') S.filter = ''; if (S.needsHold > 0) segs.splice(1, 0, ['pend', '⏳ Pending ' + S.needsHold]);   /* owner (1 Dec 2026): the "N replies pending" box became a chip beside All (tap = Answer these first) */ if (!S.unpaidAt || Date.now() - S.unpaidAt > 120000) { S.unpaidAt = Date.now(); loadUnpaid(); }
      const fln = FL.only.length + (FL.sort ? 1 : 0) + (FL.tag ? 1 : 0) + (FL.type ? 1 : 0) + (FL.day ? 1 : 0) + ((FL.tags || []).length ? 1 : 0);
      $('#wxSeg').innerHTML = `<button data-fl="1" class="${fln ? 'on' : ''}" style="${fln ? 'background:#00a884;color:#fff;border-color:#00a884;' : ''}font-weight:700">⏷ Filter${fln ? ' · ' + fln : ''}</button>` + segs.map(([k, l]) => `<button data-f="${k}" class="${f === k ? 'on' : ''}"${k === 'req' && f !== k && S.req && reqN() ? ' style="background:#f97316;color:#fff;border-color:#f97316;font-weight:800"' : (k === 'rescue' && f !== k && S.rescue && S.rescue.length ? ' style="background:#dc2626;color:#fff;border-color:#dc2626;font-weight:800"' : (k === 'unpaid' && f !== k ? ' style="background:#ffedd5;color:#9a3412;border-color:#fdba74;font-weight:800"' : (k === 'pend' ? ' style="background:#f3e8ff;color:#7e22ce;border-color:#d8b4fe;font-weight:800"' : '')))}>${l}</button>`).join('');   // 🙋 orange while chats are waiting for someone
      $('#wxSeg').onclick = (e) => { if (e.target.closest('[data-fl]')) { openFilter(); return; } const b = e.target.closest('button'); if (b && b.dataset.f === 'pend') { openPending(); return; } if (b) { S.filter = b.dataset.f; if (S.filter === 'team') loadTeam(); if (S.filter === 'req' || S.filter === 'rescue') loadReq(); if (S.filter === 'cx') loadCxB(); drawList(); } };
      if (f === 'team') { drawTeam(); return; }
      if (f === 'req') { drawReq(); return; }
      if (f === 'rescue') { drawRescue(); return; }
      if (f === 'unpaid') { drawUnpaid(); return; }
      if (f === 'cx') { drawCxB(); return; }
      let h = false ? '<div class="wx-lg"><span><i style="background:#22c55e"></i>Hot</span><span><i style="background:#f59e0b"></i>Waiting</span><span><i style="background:#60a5fa"></i>Talking</span><span><i style="background:#c4c9d1"></i>Quiet</span><span><i style="background:#a78bfa"></i>Complaint</span><span><i style="background:#9ca3af"></i>Business</span></div>' : '';
      const rem = (S.reminders || []).map((r) => `<div class="wx-banner y" data-p="${r.phone}" style="cursor:pointer">⏰ Remind: <b>${esc(r.name || pretty(r.phone))}</b></div>`).join(''); const men = (S.mentions || []).slice(0, 2).map((m) => `<div class="wx-banner b" data-p="${m.phone}" style="cursor:pointer">💬 ${esc(m.from)}: ${esc(m.text)}</div>`).join('');
      const gr = []; const grab = gr.length ? `<div class="wx-banner y" style="display:block">🙋 <b>${S.grab.length} customer${S.grab.length === 1 ? '' : 's'} waiting ${S.grabMin}+ min</b> with nobody answering — free? take one:${gr.map((x) => `<div style="display:flex;gap:8px;align-items:center;margin-top:6px"><span style="flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><b>${esc(x.name || pretty(x.phone))}</b> · waiting ${x.waiting_min} min${x.last_in ? ' · ' + esc(x.last_in) : ''}</span><button type="button" data-grab="${esc(x.phone)}" style="border:0;background:#128c7e;color:#fff;border-radius:99px;padding:6px 12px;font-weight:700;flex:none">Take</button></div>`).join('')}</div>` : '';
      { // 🔴🟠 Needs you now — one thin row of round "stories" on top, for EVERYONE: red (ready to pay) first, then orange (interested); tap a round for the details and Take / Reply
        const off = ((S.fetched || 0) - (S.reqAt || S.fetched || 0)) / 1000, need = (S.needs || []).map((x) => Object.assign({}, x, { sec: (x.sec || 0) + off }))   /* owner (13 Nov): the red / orange circles are never hidden — in the auto-assign market too (they were 36 for a second after a refresh, then only your own) */, nR = need.filter((x) => x.level === 'red').length;
        const sh = (sec) => sec < 3600 ? mmss(sec) : Math.floor(sec / 3600) + 'h' + (sec % 3600 >= 60 ? String(Math.floor((sec % 3600) / 60)).padStart(2, '0') : '');
        if (need.length) h += `<div class="wx-sts">${need.length ? `<div class="wx-stc"><i>🔴${nR}</i><i>🟠${need.length - nR}</i></div>${need.map((x) => `<button type="button" class="wx-st ${x.level === 'red' ? 'r' : 'o'}${x.level !== 'red' && x.sec >= 600 ? ' late' : ''}${x.own ? ' mine' : ''}" data-nst="${esc(x.phone)}" aria-label="${esc(x.name || x.phone)}"><span class="wx-ring"><span class="wx-sav">${esc(initials(x.name, x.phone))}</span></span><span class="wx-stt" data-s="${Math.round(x.sec)}">${sh(x.sec)}</span><span class="wx-stn">${esc(first(x.name) || String(x.phone).slice(-4))}</span></button>`).join('')}` : ''}</div>`;
      }
      if (false && unpaidN()) h += '<div data-unp="1" role="button" tabindex="0" style="margin:6px 0;padding:8px 12px;border-radius:12px;background:#ffedd5;color:#9a3412;font-size:13px;font-weight:700;display:flex;gap:8px;align-items:center;cursor:pointer"><span style="flex:1;min-width:0">💳 ' + unpaidN() + ' customer' + (unpaidN() === 1 ? ' has' : 's have') + ' an order or a link but did not pay · ₹' + Math.round(S.unpaid.amount || 0).toLocaleString('en-IN') + '</span>›</div>';   // 💳 the thin strip: only while somebody has not paid
      h += grab + rem + men + pushPrompt();
      if (FL.type || FL.day || (FL.tags || []).length) {   // 🔎 the filter that is ON stays visible above the list; tap ✕ to take one off
        const dn = { today: 'Today', yesterday: 'Yesterday', '7d': 'Last 7 days', custom: FL.df ? (FL.dt && FL.dt !== FL.df ? FL.df.slice(5) + ' → ' + FL.dt.slice(5) : FL.df) : 'Pick a date' }, pill = (k, t) => `<span style="background:#fff;color:#111827;border-radius:14px;padding:4px 6px 4px 10px;font-weight:800;display:inline-flex;gap:6px;align-items:center">${t}<button type="button" data-fx="${k}" aria-label="Remove" style="border:0;background:#f1f5f9;border-radius:50%;width:20px;height:20px;line-height:20px;padding:0;font-size:11px;color:#475569">✕</button></span>`;
        h += `<div style="background:#fff4d6;color:#8a5a00;border-radius:12px;padding:8px 10px;margin:6px 0;font-size:12.5px;font-weight:800;display:flex;gap:6px;align-items:center;flex-wrap:wrap">🔎 Filter on: ${FL.type ? pill('type', FL.type === 'query' ? '🆕 Query' : FL.type === 'other' ? '💬 Other' : '📣 Campaign + Community') : ''}${FL.day ? pill('day', dn[FL.day] || '') : ''}${(FL.tags || []).map((id) => { const t = id === 0 ? { name: '⊘ No tag', color: 0 } : (S.ut || []).find((x) => x.id === id); return t ? pill('ut:' + id, esc(t.name)) : ''; }).join('')}<span style="margin-left:auto;font-weight:700">${list.length} chat${list.length === 1 ? '' : 's'}</span><button type="button" data-fx="all" style="border:0;background:none;color:#8a5a00;text-decoration:underline;font-weight:800;font-size:12.5px">Clear all</button></div>`;
      }
      if (!list.length) h += `<div class="wx-empty"><b>🎉</b>${all.length ? 'Nothing in this filter.' : 'No chats right now.<br>A new query will pop up here with an alert.'}</div>`;
      else {
        const late = FL.sort ? [] : list.filter((c) => c.overdue), nw = FL.sort ? [] : list.filter((c) => c.fresh && !c.overdue), rest = FL.sort ? list : list.filter((c) => !c.overdue && !c.fresh);   // a chosen order is kept as it is. Order: Waiting too long → New for you → Others (a late chat that is also new stays in Waiting too long, with its green dot)
        if (late.length) h += `<div class="wx-h r">⏱ Waiting too long</div><div class="wx-card wx-lst">${late.map(row).join('')}</div>`;
        if (nw.length) h += `<div class="wx-h" style="color:#15803d">🟢 New for you — reply to clear</div><div class="wx-card wx-lst">${nw.map(row).join('')}</div>`;   // 🟢 given to me, no person has answered yet
        if (rest.length) h += `${late.length || nw.length ? '<div class="wx-h">Others</div>' : ''}<div class="wx-card wx-lst">${rest.map(row).join('')}</div>`;
      }
      M.innerHTML = h; M.onclick = async (e) => { if (e.target.closest('[data-unp]')) { S.filter = 'unpaid'; drawList(); return; } const fx = e.target.closest('[data-fx]'); if (fx) { const wasTag = flTag(FL), wasWide = flWide(FL), wasUt = flUt(FL); if (fx.dataset.fx === 'type' || fx.dataset.fx === 'all') FL.type = ''; if (fx.dataset.fx.indexOf('ut:') === 0) FL.tags = (FL.tags || []).filter((x) => x !== +fx.dataset.fx.slice(3)); if (fx.dataset.fx === 'all') FL.tags = []; if (fx.dataset.fx === 'day' || fx.dataset.fx === 'all') { FL.day = ''; FL.df = ''; FL.dt = ''; if (FL.tagAuto) { FL.tag = false; FL.tagAuto = false; } } try { localStorage.setItem('wx_fl', JSON.stringify(FL)); } catch (er) { } if (wasTag !== flTag(FL) || wasWide !== flWide(FL) || wasUt !== flUt(FL)) { S.loaded = false; drawList(); loadList(); } else drawList(); return; } const pbn = e.target.closest('[data-pend]'); if (pbn) { openPending(); return; } const ns = e.target.closest('[data-nst]'); if (ns) { openNeed(ns.dataset.nst); return; } const nx = e.target.closest('[data-nx]'); if (nx) { e.stopPropagation(); try { await api.post('wq.need_dismiss', { phone: nx.dataset.nx }); S.needs = (S.needs || []).filter((x) => x.phone !== nx.dataset.nx); drawList(); } catch (er) { alert(er.message); } return; } const nd = e.target.closest('[data-need]'); if (nd) { nd.disabled = true; nd.textContent = '…'; try { await api.post('wq.need_take', { phone: nd.dataset.need }); S.needs = (S.needs || []).filter((x) => x.phone !== nd.dataset.need); await loadList(true); openChat(nd.dataset.need); } catch (er) { alert(er.message); loadReq(); loadList(true); } return; } const g = e.target.closest('[data-grab]'); if (g) { g.disabled = true; g.textContent = '…'; try { await api.post('wq.grab', { phone: g.dataset.grab }); S.grab = (S.grab || []).filter((x) => x.phone !== g.dataset.grab); await loadList(true); openChat(g.dataset.grab); } catch (er) { alert(er.message); loadList(true); } return; } const p = e.target.closest('[data-p]'); if (p) { const cx = (S.chats || []).find((y) => y.phone === p.dataset.p); openChat(p.dataset.p, cx && cx.not_mine ? { peek: 'tag', name: cx.name || '' } : undefined); } const a = e.target.closest('[data-push]'); if (a) pushAction(a.dataset.push); };
    }
    setInterval(() => { R.querySelectorAll('.wx-t[data-s]').forEach((el) => { const s = (+el.dataset.s) + (Date.now() - S.fetched) / 1000, lim = (S.cfg.unans_min || 3) * 60; el.textContent = mmss(s); el.className = 'wx-t ' + (s >= lim ? 'r' : s >= lim / 2 ? 'w' : 'ok'); }); }, 1000);

    // ------------------------------------------------------------------ phone alerts
    const iOS = /iPad|iPhone|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    const standalone = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone;
    function pushPrompt() {
      if (S.push === 'on' || S.push === 'gone') return ''; if (!('Notification' in window)) return iOS && !standalone ? '<div class="wx-banner b">🔔 iPhone: tap Share → <b>Add to Home Screen</b>, open from the icon, then allow alerts.</div>' : '';
      // ⚡ this runs on EVERY redraw of the list: it registered the phone again each time until the first answer came back (hundreds of push.key / push.subscribe calls per 5 minutes on the server).
      // Now: once per day per phone (remembered), never two at once, and a failed try waits 10 minutes.
      if (Notification.permission === 'granted') { let day = ''; try { day = localStorage.getItem('wa_push_day') || ''; } catch (e) { } if (day === new Date().toDateString()) { S.push = 'on'; return ''; } if (!S.pushBusy && Date.now() - (S.pushFailAt || 0) > 600000) subscribePush(false); return ''; } if (Notification.permission === 'denied') return '';
      const asked = +localStorage.getItem('wa_push_asked') || 0; if (Date.now() - asked < 3 * 864e5) return '';
      if (iOS && !standalone) return '<div class="wx-banner b">🔔 Want an alert when a query is given to you? iPhone: tap Share → <b>Add to Home Screen</b>, open from the icon, then allow.</div>';
      return '<div class="wx-banner g">🔔 <span style="flex:1">Get an alert the moment a query is given to you</span><button class="wx-btn" data-push="allow" style="padding:6px 12px;min-height:32px">Allow</button><button class="wx-btn gh" data-push="later" style="padding:6px 10px;min-height:32px">Later</button></div>';
    }
    async function subscribePush(interactive) {
      if (S.pushBusy) return false; S.pushBusy = true;
      try {
        if (!('serviceWorker' in navigator) || !('PushManager' in window)) return false; const reg = await navigator.serviceWorker.register('sw.js', { updateViaCache: 'none' }); await navigator.serviceWorker.ready;
        if (Notification.permission !== 'granted') { if (!interactive) return false; if ((await Notification.requestPermission()) !== 'granted') return false; }
        const k = await api.get('push.key'); const toKey = (b64) => { const pad = '='.repeat((4 - b64.length % 4) % 4); const raw = atob((b64 + pad).replace(/-/g, '+').replace(/_/g, '/')); const o = new Uint8Array(raw.length); for (let i = 0; i < raw.length; i++) o[i] = raw.charCodeAt(i); return o; };
        let sub = await reg.pushManager.getSubscription(); if (!sub) sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: toKey(k.key) });
        const j = sub.toJSON(); await api.post('push.subscribe', { endpoint: j.endpoint, keys: j.keys, device: navigator.userAgent.slice(0, 160) }); S.push = 'on'; try { localStorage.setItem('wa_push_day', new Date().toDateString()); } catch (e) { } return true;
      } catch (e) { S.pushFailAt = Date.now(); return false; } finally { S.pushBusy = false; }
    }
    async function pushAction(a) {
      localStorage.setItem('wa_push_asked', String(Date.now()));
      if (a === 'allow') { const ok = await subscribePush(true); toast(ok ? 'Alerts are on 🔔' : 'Alerts were not allowed', !ok); }
      if (S.tab === 'chats') drawList(); else if (S.tab === 'me') drawMe();
    }

    // ------------------------------------------------------------------ history
    async function loadHist(reset) {
      const H = S.hist; if (H.loading) return; H.loading = true; if (reset) { H.page = 0; H.rows = []; }
      try {
        const p = { page: H.page, q: H.q }; if (H.f === 'noreply') p.noreply = 1; if (H.f === 'noresult') p.noresult = 1; if (H.emp) p.emp = H.emp; const d = await api.get('wa.g_history', p);
        H.rows = H.rows.concat(d.chats || []); H.more = !!d.more; H.total = d.total || 0; H.page++;
      } catch (e) { toast(e.message, true); }
      H.loading = false; if (S.tab === 'history') { if (held()) pend = 1; else drawHistory(false); }
    }
    function drawHistory(fresh) {
      const H = S.hist; $('#wxSeg').hidden = false;
      $('#wxSeg').innerHTML = [['', 'All'], ['noreply', '😶 Never answered'], ['noresult', 'No result noted']].map(([k, l]) => `<button data-f="${k}" class="${H.f === k ? 'on' : ''}">${l}</button>`).join('');
      $('#wxSeg').onclick = (e) => { const b = e.target.closest('button'); if (b) { H.f = b.dataset.f; loadHist(true); drawHistory(false); } };
      const M = $('#wxM'); if (fresh && !H.rows.length && !H.loading) loadHist(true);
      const rows = H.rows.map((c) => `<div class="wx-row" data-p="${c.phone}">${H.selOn ? `<input type="checkbox" class="wx-hk" ${H.sel.has(c.phone) ? 'checked' : ''} style="width:22px;height:22px;flex:none;margin-right:8px;pointer-events:none">` : ''}<div class="wx-av" style="background:hsl(${hue(c.phone)} 40% 55%)">${esc(initials(c.name, c.phone))}</div><div class="wx-mid"><div class="wx-nm">${esc(c.name || pretty(c.phone))}</div><div class="wx-sub">${esc(c.preview)}</div>
        <div style="margin-top:2px">${c.result ? `<span class="wx-chip g">${c.result_i} ${esc(c.result_t)}</span>` : '<span class="wx-chip m">no result</span>'}${c.unanswered ? '<span class="wx-chip r">never answered</span>' : ''}${c.orders_n ? `<span class="wx-chip p">${c.orders_n} orders</span>` : ''}</div></div><div class="wx-tm">${ago(c.ago_days)}</div></div>`).join('');
      const team = !!(S.me && S.me.team); if (team && !S.tmP) { S.tmP = 1; api.get('wa.people').then((d) => { S.tm = S.tm || { emp: 0, q: '', rows: null, people: null }; S.tm.people = d.people || []; if (S.tab === 'history') drawHistory(false); }).catch(() => { }); }
      const hOpts = team ? '<button type="button" id="wxHe" class="wx-ppb" aria-label="Salesperson" style="margin:0 0 8px;width:100%;min-height:42px;border-radius:12px;font-size:15px;flex:none"><span>' + esc(H.emp === -1 ? 'Nobody (not given)' : ppName((S.tm && S.tm.people) || [], H.emp)) + '</span><i>▾ search</i></button>' : '';
      M.innerHTML = `<div style="padding:0 14px 8px">${hOpts}<input class="wx-in" id="wxHq" placeholder="Search name or number" value="${esc(H.q)}" style="margin:0"></div><div class="wx-h">Chats older than 24 hours · ${H.total}${H.emp > 0 && S.tm && S.tm.people ? ' · ' + esc((S.tm.people.find((x) => x.emp_id === H.emp) || {}).name || '') : ''}</div>` +
        (rows ? `<div class="wx-card wx-lst">${rows}</div>` : (H.loading ? '<div class="wx-sk"></div><div class="wx-sk"></div>' : '<div class="wx-empty"><b>🕘</b>Nothing here yet.<br>A chat moves here 24 hours after the customer\'s last message, and comes back when they write again.</div>')) + (H.more ? '<div style="text-align:center;padding:4px 0 12px"><button class="wx-btn gh" id="wxHm">Load more</button></div>' : '');
      const he = $('#wxHe'); if (he) he.onclick = function () { ppOpen(this, (S.tm && S.tm.people) || [], H.emp, [{ emp_id: -1, name: 'Nobody (not given)' }], (id) => { H.emp = id; loadHist(true); drawHistory(false); }); };   // 👤 one person's history
      let t; $('#wxHq').oninput = function () { clearTimeout(t); const v = this.value; t = setTimeout(() => { H.q = v.trim(); loadHist(true); }, 350); }; const hm = $('#wxHm'); if (hm) hm.onclick = () => loadHist(false);
      // ☑ bulk: pick many History chats and send one pre-made message (each customer gets their own first name)
      const bar = document.createElement('div'); bar.style.cssText = 'display:flex;gap:8px;align-items:center;flex-wrap:wrap;padding:0 14px 8px';
      bar.innerHTML = H.selOn ? `<b style="font-size:13px">${H.sel.size} selected</b><button type="button" class="wx-btn gh" id="wxHsA" style="min-height:38px">${H.total && H.sel.size >= H.total ? 'Unselect all' : 'Select all ' + H.total.toLocaleString('en-IN')}</button><button type="button" class="wx-btn" id="wxHsS" style="min-height:38px" ${H.sel.size ? '' : 'disabled'}>📨 Send template</button>${team ? `<button type="button" class="wx-btn" id="wxHsC" style="min-height:38px;background:#2563eb" title="Send to ALL History chats of this view as a background campaign">📣 Send as campaign</button>` : ''}<button type="button" class="wx-btn gh" id="wxHsX" style="min-height:38px">Cancel</button>` : '<button type="button" class="wx-btn gh" id="wxHsT" style="min-height:38px">☑ Select chats</button>';
      M.insertBefore(bar, M.firstChild.nextSibling);
      const hb = (id, fn) => { const b = bar.querySelector('#' + id); if (b) b.onclick = fn; };
      hb('wxHsT', () => { H.selOn = true; H.sel.clear(); drawHistory(false); }); hb('wxHsX', () => { H.selOn = false; H.sel.clear(); drawHistory(false); });
      hb('wxHsA', async function () {   // ☑ ALL chats of this view (every page), not only the loaded ones
        if (H.sel.size >= H.total && H.total > 0) { H.sel.clear(); H.names = {}; drawHistory(false); return; }
        this.disabled = true; this.textContent = 'Selecting…';
        try { const p = { ids: 1, q: H.q }; if (H.f === 'noreply') p.noreply = 1; if (H.f === 'noresult') p.noresult = 1; if (H.emp) p.emp = H.emp; const d = await api.get('wa.g_history', p); H.names = H.names || {}; (d.ids || []).forEach((x) => { H.sel.add(x.phone); H.names[x.phone] = x.name || ''; }); H.total = d.total || H.total; toast('Selected all ' + H.sel.size.toLocaleString('en-IN') + ' chats'); }
        catch (e) { toast(e.message, true); }
        drawHistory(false);
      });
      hb('wxHsS', () => histBulk());
      hb('wxHsC', () => { if (H.q && !confirm('The search words are not used in a campaign — it goes to ALL History chats of this person / filter. Continue?')) return; const h = {}; if (H.emp) h.emp = H.emp; if (H.f === 'noreply') h.h_noreply = 1; if (H.f === 'noresult') h.h_noresult = 1; const d = new Date(); try { sessionStorage.setItem('wa_camp_go', JSON.stringify({ mode: 'normal', seg: { hist: h, name: 'History · ' + d.getDate() + ' ' + d.toLocaleString('en-GB', { month: 'short' }), n: H.total } })); } catch (e) { } location.href = 'whatsapp.html#campaigns'; });
      M.onclick = (e) => { const p = e.target.closest('.wx-row[data-p]'); if (!p) return; if (H.selOn) { const ph = p.dataset.p; if (H.sel.has(ph)) H.sel.delete(ph); else H.sel.add(ph); drawHistory(false); } else openChat(p.dataset.p); };
    }
    // ＋ Add customer: type a number (+ name) → live check → pick an approved pre-made message → Add & send (the chat becomes mine)
    async function addCustomer() {
      const sh = sheet('＋ Add customer'); let st = null, tp = null, seq = 0;
      sh.body.innerHTML = '<div class="wx-sk"></div>';
      try { if (!S.tpls) S.tpls = (await Promise.race([api.get('wa.tpl_list', { lite: 1 }), new Promise((_, rj) => setTimeout(() => rj(new Error('The messages are taking too long to load. Close this and try again.')), 30000))])).templates || []; } catch (e) { sh.body.innerHTML = `<div class="wx-empty">${esc(e.message)}</div>`; return; }
      const ok = S.tpls.filter((t) => (t.status === 'approved' || t.status === 'partial') && !t.media_header && !t.auto && (t.vars || 0) <= 1).sort((a, b) => (a.category === 'UTILITY' ? 0 : 1) - (b.category === 'UTILITY' ? 0 : 1) || (b.star ? 1 : 0) - (a.star ? 1 : 0));
      if (ok.length) tp = ok[0];
      const fill = (t, v) => String(t || '').replace(/\{\{\s*(\d+)\s*\}\}/g, (m, n) => v[+n - 1] || m);
      sh.body.innerHTML = `<div class="wx-sub">Mobile number *</div><input id="wxAcP" type="tel" inputmode="numeric" maxlength="14" placeholder="98765 43210" style="width:100%;padding:10px;border:1px solid #d0d5dd;border-radius:10px;font-size:16px;box-sizing:border-box"><div class="wx-sub" style="margin-top:8px">Name (optional)</div><input id="wxAcN" maxlength="60" placeholder="Customer name" style="width:100%;padding:10px;border:1px solid #d0d5dd;border-radius:10px;font-size:16px;box-sizing:border-box"><div id="wxAcS"></div><div class="wx-sub" style="margin-top:10px">Which message to send? <small>(a new customer can only get an approved pre-made message)</small></div><div id="wxAcT"></div><div class="wx-bubp" id="wxAcV"></div><div id="wxAcE"></div><button class="wx-btn" id="wxAcG" style="width:100%;margin-top:8px" disabled>📨 Add &amp; send</button><button class="wx-btn gh" id="wxAcO" style="width:100%;margin-top:6px" disabled>Add only (message later)</button>`;
      const P = sh.body.querySelector('#wxAcP'), N = sh.body.querySelector('#wxAcN'), G = sh.body.querySelector('#wxAcG'), O = sh.body.querySelector('#wxAcO');
      const num = () => { let d = P.value.replace(/\D/g, ''); if (d.length > 10 && d.indexOf('91') === 0) d = d.slice(2); return d.slice(-10); };
      const nm = () => first(N.value) || first(st && st.name) || 'ji';
      const tlist = () => { sh.body.querySelector('#wxAcT').innerHTML = ok.length ? ok.slice(0, 8).map((t, i) => `<div class="wx-row" data-i="${i}" style="cursor:pointer;${tp === t ? 'outline:2px solid #00a884;background:#e6f6ea' : ''}"><div class="wx-mid"><div class="wx-nm">${esc(t.name.replace(/_/g, ' '))} <span class="wx-chip ${t.category === 'UTILITY' ? 'g' : 'o'}">${esc(t.category === 'UTILITY' ? 'Utility · cheaper' : (t.category || '').toLowerCase())}</span></div></div></div>`).join('') : '<div class="wx-empty">No approved name-only message yet. Use “Add only”.</div>';
        sh.body.querySelectorAll('#wxAcT [data-i]').forEach((r) => { r.onclick = () => { tp = ok[+r.dataset.i]; tlist(); prev(); }; }); };
      const prev = () => { sh.body.querySelector('#wxAcV').textContent = tp ? ((tp.header_text ? fill(tp.header_text, [nm()]) + '\n' : '') + fill(tp.body, [nm()]) + (tp.footer ? '\n' + tp.footer : '')) : ''; };
      const draw = () => {
        const k = num(), el = sh.body.querySelector('#wxAcS'); let msg = '', cls = 'y', block = true;
        if (k.length < 10) msg = '';
        else if (!st || st.phone !== k) msg = 'Checking…';
        else if (st.state === 'invalid') msg = 'That is not a valid mobile number.';
        else if (st.state === 'optout') { msg = '🚫 Opted out — this customer cannot be messaged.'; }
        else if (st.state === 'other') { msg = '👤 This customer is with ' + st.with + '. You cannot add them — ask your manager to transfer the chat.'; }
        else if (st.left <= 0 && st.state !== 'mine') { msg = 'Daily add limit reached. Try again tomorrow.'; }
        else { block = false; cls = 'g'; msg = st.state === 'mine' ? '🔁 Already in your chats — it will open that chat.' : st.state === 'free' ? '✅ Existing customer, free — it will be given to you.' : '✅ New customer — will be added to you.'; if (st.window) msg += ' (They wrote in the last 24 h — you can also just type in the chat.)'; if (st.orders) msg += ' 🛍 ' + st.orders + ' earlier order' + (st.orders > 1 ? 's' : '') + '.'; if (st.left < 999 && st.state !== 'mine') msg += ' · ' + st.left + ' adds left today'; }
        el.innerHTML = msg ? `<div class="wx-banner ${cls}" style="margin-top:8px">${esc(msg)}</div>` : '';
        G.disabled = block || !tp; O.disabled = block;
      };
      const chk = async () => { const k = num(); st = null; draw(); if (k.length < 10) return; const my = ++seq; try { const r = await api.get('wa.g_add_check', { phone: k }); if (my !== seq) return; st = r; if (!st.phone) st.phone = k; } catch (e) { if (my === seq) { st = { phone: k, state: 'invalid' }; } } if (num() === k) { if (st.state !== 'invalid' && st.name && !N.value.trim()) N.placeholder = st.name; draw(); prev(); } };
      let tm = 0; P.oninput = () => { clearTimeout(tm); tm = setTimeout(chk, 250); draw(); }; N.oninput = () => prev();
      const go = async (send) => {
        const k = num(), E = sh.body.querySelector('#wxAcE'); E.innerHTML = ''; G.disabled = O.disabled = true; const old = send ? G.innerHTML : O.textContent; (send ? G : O).textContent = 'Please wait…';
        try { await api.post('wa.g_add', { phone: k, name: N.value.trim() });
          if (send && tp) { try { await api.post('wa.tpl_send', { phone: k, id: tp.id, vars: (tp.vars || 0) ? [nm()] : [], header_var: tp.header_var ? nm() : '' }); toast('Added & sent ✓'); } catch (e2) { toast('Added, but the message failed: ' + e2.message, true); } } else toast('Added ✓');
          sh.close(); try { loadList(true); } catch (e) { } try { openChat(k); } catch (e) { } }
        catch (e) { E.innerHTML = `<div class="wx-banner r" style="margin-top:8px">${esc(e.message)}</div>`; G.disabled = O.disabled = false; if (send) G.innerHTML = old; else O.textContent = old; draw(); } };
      G.onclick = () => go(true); O.onclick = () => go(false);
      tlist(); prev(); draw(); setTimeout(() => P.focus(), 100);
    }
    async function histBulk() {
      const H = S.hist, phones = [...H.sel]; if (!phones.length) return; const sh = sheet('Send to ' + phones.length + ' chats'); sh.body.innerHTML = '<div class="wx-sk"></div>';
      try { if (!S.tpls) S.tpls = (await Promise.race([api.get('wa.tpl_list', { lite: 1 }), new Promise((_, rj) => setTimeout(() => rj(new Error('The messages are taking too long to load. Close this and open Pre-made again.')), 30000))])).templates || []; } catch (e) { sh.body.innerHTML = `<div class="wx-empty">${esc(e.message)}</div>`; return; }
      // 🔧 owner (4 Dec 2026): from History a salesperson sends ONLY Utility messages in bulk — no Marketing message at all (the server refuses one too, wa.tpl_send bulk)
      const ok = S.tpls.filter((t) => (t.status === 'approved' || t.status === 'partial') && !t.media_header && !t.auto && (t.vars || 0) <= 1 && String(t.category || '').toUpperCase() === 'UTILITY').sort((a, b) => (b.star ? 1 : 0) - (a.star ? 1 : 0));
      const fill = (t, v) => String(t || '').replace(/\{\{\s*(\d+)\s*\}\}/g, (m, n) => v[+n - 1] || m);
      const list = () => { sh.title('Send to ' + phones.length + ' chats'); sh.body.innerHTML = '<div class="wx-sub" style="margin-bottom:8px">Choose an approved <b>Utility</b> message (only Utility messages can be sent to many chats). Each customer gets their own first name. Only messages with just a name blank are listed.</div>' + (ok.length ? ok.map((t, i) => `<div class="wx-row" data-i="${i}"><div class="wx-mid"><div class="wx-nm">${esc(t.name.replace(/_/g, ' '))} <span class="wx-chip ${t.category === 'UTILITY' ? 'g' : 'o'}">${t.category === 'UTILITY' ? 'UTILITY' : 'MARKETING'}</span></div><div class="wx-sub" style="white-space:normal">${esc(t.body)}</div></div></div>`).join('') : '<div class="wx-empty">No approved Utility message found.</div>'); sh.body.onclick = (e) => { const r = e.target.closest('[data-i]'); if (r) pickOne(ok[+r.dataset.i]); }; };
      const pickOne = (t) => {
        sh.title(t.name.replace(/_/g, ' ')); sh.body.onclick = null;
        sh.body.innerHTML = `<div class="wx-bubp" id="wxBkP"></div><label style="display:flex;gap:8px;align-items:center;margin:10px 0;font-size:13px;font-weight:700"><input type="checkbox" id="wxBkSafe" checked style="width:18px;height:18px"> Leave out customers who already ordered</label><div id="wxBkE"></div><div style="display:flex;gap:8px;margin-top:10px"><button class="wx-btn gh" id="wxBkB">‹ Back</button><button class="wx-btn" id="wxBkG" style="flex:1">🚀 Send to ${phones.length}</button></div>`;
        $('#wxBkP').textContent = (t.header_text ? fill(t.header_text, ['Name']) + '\n' : '') + fill(t.body, ['Name']) + (t.footer ? '\n' + t.footer : ''); $('#wxBkB').onclick = list;
        $('#wxBkG').onclick = async function () {
          this.disabled = true; this.textContent = 'Checking…'; let go = phones;
          try { const ord = new Set(), blk = {}; for (let i = 0; i < phones.length; i += 2500) { const r = await api.post('wa.bulk_ordered', { phones: phones.slice(i, i + 2500) }); (r.ordered || []).forEach((x) => ord.add(x)); Object.assign(blk, r.blocked || {}); } go = phones.filter((ph) => blk[ph] !== 'optout' && blk[ph] !== 'complaint'); if ($('#wxBkSafe').checked) go = go.filter((ph) => !ord.has(ph)); }
          catch (e) { $('#wxBkE').innerHTML = `<div class="wx-banner y">${esc(e.message)}</div>`; this.disabled = false; this.textContent = '🚀 Send to ' + phones.length; return; }
          if (!go.length) { $('#wxBkE').innerHTML = '<div class="wx-banner y">Nobody is left to send to (all ordered, opted out or have a complaint).</div>'; this.disabled = false; this.textContent = '🚀 Send to ' + phones.length; return; }
          if (!confirm('Send "' + t.name.replace(/_/g, ' ') + '" to ' + go.length + ' customers now?')) { this.disabled = false; this.textContent = '🚀 Send to ' + phones.length; return; }
          const names = Object.assign({}, H.names || {}); H.rows.forEach((c) => { names[c.phone] = c.name || ''; }); let done = 0, good = 0, bad = 0; const fails = [];
          sh.body.innerHTML = '<div style="text-align:center;padding:12px"><b id="wxBkN">Sending 0 of ' + go.length.toLocaleString('en-IN') + '…</b><div style="height:8px;background:#e5e7eb;border-radius:6px;margin:10px 0;overflow:hidden"><i id="wxBkB2" style="display:block;height:100%;width:0;background:#16a34a"></i></div><div class="wx-sub">Keep this page open until it finishes (5 messages go at a time).</div><button class="wx-btn gh" id="wxBkStop" style="margin-top:10px">⏹ Stop</button></div>';
          let stop = false, idx = 0; $('#wxBkStop').onclick = function () { stop = true; this.disabled = true; this.textContent = 'Stopping…'; }; const leave = (e) => { e.preventDefault(); e.returnValue = ''; }; window.addEventListener('beforeunload', leave);
          const work = async () => { while (!stop && idx < go.length) { const ph = go[idx++], nm = first(names[ph]) || 'ji'; try { await api.post('wa.tpl_send', { phone: ph, bulk: 1, id: t.id, vars: (t.vars || 0) ? [nm] : [], header_var: t.header_var ? nm : '' }); good++; } catch (e) { bad++; if (fails.length < 5) fails.push(e.message); } done++; if (done % 5 === 0 || done === go.length) { const el = $('#wxBkN'), pb = $('#wxBkB2'); if (el) el.textContent = 'Sending ' + done.toLocaleString('en-IN') + ' of ' + go.length.toLocaleString('en-IN') + '…'; if (pb) pb.style.width = Math.round(100 * done / go.length) + '%'; } } };
          await Promise.all([work(), work(), work(), work(), work()]); window.removeEventListener('beforeunload', leave);
          sh.body.innerHTML = `<div style="padding:12px;text-align:center"><div style="font-size:30px">${bad ? '⚠️' : '✅'}</div><b>${good.toLocaleString('en-IN')} sent${bad ? ' · ' + bad + ' failed' : ''}${stop ? ' · stopped (' + (go.length - done).toLocaleString('en-IN') + ' not sent)' : ''}</b>${fails.length ? '<div class="wx-sub" style="margin-top:6px">' + fails.map(esc).join('<br>') + '</div>' : ''}<div style="margin-top:12px"><button class="wx-btn" id="wxBkD">Done</button></div></div>`;
          $('#wxBkD').onclick = () => { sh.close(); H.selOn = false; H.sel.clear(); loadHist(true); };
        };
      };
      list();
    }

    // ------------------------------------------------------------------ me
    // 🙋 My summary: today and this month — my own numbers against the team's average (team.me; nobody else's numbers are ever sent)
    async function msLoad() {
      const M = $('#wxM'); if (!M) return; let box = $('#wxMs'); if (!box) { box = document.createElement('div'); box.id = 'wxMs'; M.insertBefore(box, M.firstChild); }
      box.innerHTML = '<div class="wx-card" style="padding:14px"><div class="wx-sk"></div></div>';
      try {
        const d = await api.get('team.me'); if (!d || d.none) { box.innerHTML = ''; return; }
        const f = (x, suf) => x == null ? '—' : x + (suf || ''), arrow = (a, b) => (a == null || b == null || a === b) ? '' : (a > b ? ' <span style="color:#16a34a">▲</span>' : ' <span style="color:#dc2626">▼</span>');
        const blk = (k, title) => { const p = d.periods[k]; if (!p) return ''; const behind = p.ratio_pct != null && p.team_ratio_pct != null && p.ratio_pct < p.team_ratio_pct;
          return `<div style="margin-top:10px"><div style="font-weight:800;font-size:13px">${title}${k === 'month' && p.rank ? ` · rank ${p.rank} of ${p.people}` : ''}</div>`
            + `<div style="display:grid;grid-template-columns:repeat(4,1fr);gap:6px;margin-top:6px;text-align:center"><div class="wx-pill" style="display:block;padding:6px 2px"><b style="display:block;font-size:15px">${f(p.all_orders)}${arrow(p.all_orders, p.prev_all_orders)}</b><span style="font-size:10.5px">Orders</span></div><div class="wx-pill" style="display:block;padding:6px 2px"><b style="display:block;font-size:15px;${behind ? 'color:#dc2626' : ''}">${f(p.ratio_pct, p.ratio_pct == null ? '' : '%')}${arrow(p.ratio_pct, p.prev_ratio_pct)}</b><span style="font-size:10.5px">Ratio · team ${f(p.team_ratio_pct, p.team_ratio_pct == null ? '' : '%')}</span></div><div class="wx-pill" style="display:block;padding:6px 2px"><b style="display:block;font-size:15px">${p.ticket_30d == null ? '—' : '₹' + p.ticket_30d}${arrow(p.ticket_30d, p.prev_ticket)}</b><span style="font-size:10.5px">Ticket · team ${p.team_ticket == null ? '—' : '₹' + p.team_ticket}</span></div><div class="wx-pill" style="display:block;padding:6px 2px"><b style="display:block;font-size:15px">${f(p.speed_median_min_30d, p.speed_median_min_30d == null ? '' : ' m')}</b><span style="font-size:10.5px">Reply speed</span></div></div>`
            + (k === 'today' && p.target_today > 0 ? `<div style="margin-top:8px;font-size:12.5px">🎯 Target ₹${Math.round(p.target_today)} · <b>${f(p.target_pct_today, '%')}</b> done${p.should_pct_today != null ? ' (should be ' + p.should_pct_today + '%)' : ''}</div>` : '') + '</div>'; };
        const medals = ((d.periods.month || d.periods.today || {}).medals || []);
        box.innerHTML = `<div class="wx-card" style="padding:14px"><div style="font-weight:900;font-size:15px">🙋 My summary</div>${d.card ? `<div style="margin-top:8px;font-size:13px;font-weight:600">🧭 ${esc(d.card.text)}</div>` : ''}${medals.length ? `<div style="margin-top:8px">${medals.map((m) => `<span class="wx-pill">${esc(m)}</span>`).join(' ')}</div>` : ''}${blk('today', 'Today')}${blk('month', 'This month')}</div>`;
      } catch (e) { box.innerHTML = ''; }
    }
    async function drawMe() {
      $('#wxSeg').hidden = true; const M = $('#wxM'); const st = S.stats || {}, tg = S.cfg.target || 5; const pc = Math.min(100, Math.round(100 * (st.orders_today || 0) / tg));
      M.innerHTML = `<div class="wx-card" style="padding:14px"><div style="display:flex;align-items:baseline;gap:8px"><span class="wx-big">${st.orders_today || 0}</span><span style="color:var(--mut);font-weight:700">of ${tg} orders today</span><span style="margin-left:auto;font-weight:800">${money(st.revenue_today)}</span></div><div class="wx-bar2"><i style="width:${pc}%"></i></div>
        <div style="display:flex;gap:8px;flex-wrap:wrap"><span class="wx-pill">🔥 Streak ${st.streak || 0} days</span><span class="wx-pill">🏅 Rank ${st.rank || '—'}${st.team ? ' of ' + st.team : ''}</span><span class="wx-pill">📅 Week ${st.week_orders || 0}</span><span class="wx-pill">💬 Chats today ${st.chats_today || 0}</span></div></div>
        <div id="wxLb"><div class="wx-sk"></div></div>
        <div class="wx-card" style="padding:10px 12px"><div class="wx-kv"><span>Look</span><button class="wx-btn gh" id="wxLk">Auto (phone)</button></div><div class="wx-kv"><span>Sound</span><button class="wx-btn gh" id="wxSnd">${S.sound ? 'On 🔊' : 'Off 🔇'}</button></div><div class="wx-kv"><span>Phone alerts</span><button class="wx-btn gh" id="wxPs">${'Notification' in window && Notification.permission === 'granted' ? 'On 🔔' : 'Turn on'}</button></div><div class="wx-kv"><span>Check my phone</span><button class="wx-btn gh" id="wxPc">Run check</button></div><div class="wx-kv"><span>How it works</span><button class="wx-btn gh" id="wxGd">Open</button></div></div>`;
      $('#wxLk').onclick = themeNext; themeApply();
      $('#wxSnd').onclick = function () { S.sound = !S.sound; localStorage.setItem('wa_sound', S.sound ? '1' : '0'); this.textContent = S.sound ? 'On 🔊' : 'Off 🔇'; if (S.sound) beepNew(); };
      $('#wxPc').onclick = phoneCheck; $('#wxGd').onclick = () => showGuide(false);
      $('#wxPs').onclick = () => { if (iOS && !standalone) return toast('iPhone: Share → Add to Home Screen first, then open from the icon.', true); pushAction('allow').then(drawMe); };
      msLoad();
      try { const d = await api.get('wa.g_me'); S.stats = d.stats; S.board = d.board; drawTop(); const lb = $('#wxLb'); if (lb) lb.innerHTML = ['today', 'week'].map((k) => `<div class="wx-h">${k === 'today' ? 'Leaderboard · today' : 'Leaderboard · 7 days'}</div><div class="wx-card">${(d.board[k] || []).map((r, i) => `<div class="wx-lbd ${r.me ? 'me' : ''}"><span class="rk">${['🥇', '🥈', '🥉'][i] || i + 1}</span><span class="n">${esc(r.name)}</span><b>${r.n}</b><span style="color:var(--mut);font-size:12px">${money(r.amount)}</span></div>`).join('') || '<div class="wx-empty" style="padding:14px">No orders yet.</div>'}</div>`).join(''); } catch (e) { }
    }


    // ------------------------------------------------------------------ "How it works" guide + "Check my phone"
    const GUIDE = [
      ['💬', 'Longest wait is on top', 'Answer the red timers first.'],
      ['🔔', 'A chat is given to you', 'Your phone buzzes. If nobody replies in time it moves to the next free person.'],
      ['⏱', '24-hour rule', 'Free typing for 24 h after the customer writes. After that, only Pre-made (open it from History).'],
      ['✅', 'Tap the result', 'Ordered, Thinking, Price, No reply… one tap — this is how orders are counted.'],
      ['🚫', 'STOP means stop', 'The chat is switched off. Do not message them another way.'],
    ];
    async function showGuide(first) {
      const sh = sheet('How it works', () => { if (first) api.post('wa.g_guide_seen', {}).catch(() => { }); });
      sh.body.innerHTML = `<div style="padding:0 14px 12px">${GUIDE.map((g) => `<div style="display:flex;gap:12px;align-items:flex-start;padding:9px 0;border-bottom:1px solid var(--line)"><span style="font-size:20px;width:26px;text-align:center">${g[0]}</span><div><b style="font-size:14.5px">${esc(g[1])}</b><div style="color:var(--mut);margin-top:1px;line-height:1.35;font-size:13px">${esc(g[2])}</div></div></div>`).join('')}<button class="wx-btn" id="wxGotIt" style="width:100%;min-height:44px;margin-top:12px;border-radius:24px">Got it</button></div>`;
      sh.body.querySelector('#wxGotIt').onclick = () => { api.post('wa.g_guide_seen', {}).catch(() => { }); sh.close(); };
    }
    async function firstGuide() { if (EMB) return; try { const d = await api.get('wa.g_guide_state'); if (!d.seen) setTimeout(() => showGuide(true), 800); } catch (e) { } }
    const devName = () => { const u = navigator.userAgent; let m; if (/iPhone/.test(u)) return 'iPhone · iOS ' + ((/OS (\d+)/.exec(u) || [])[1] || ''); if (/iPad/.test(u)) return 'iPad'; if ((m = /Android [\d.]+; ([^)]+?)(?: Build|\))/.exec(u))) return 'Android · ' + m[1].trim(); return (navigator.platform || 'Device') + ' · Chrome ' + ((/Chrome\/(\d+)/.exec(u) || [])[1] || ''); };
    async function phoneCheck() {
      const sh = sheet('Check my phone'), B = sh.body; const K = { heard: null, buzz: '' };
      async function run() {
        B.innerHTML = '<div style="padding:14px"><div class="wx-sk"></div><div class="wx-sk"></div></div>'; const R2 = [];
        const add = (ok, t, fix, act) => R2.push({ ok, t, fix, act });
        const supports = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
        add(standalone || !iOS, standalone ? 'Opened from the home-screen icon' : (iOS ? 'Not opened from the home-screen icon' : 'Running in the browser (works; installing is nicer)'), iOS && !standalone ? 'iPhone only gives alerts to apps added to the Home Screen: tap Share → Add to Home Screen, then open Chats from that icon and run this check again.' : '');
        add(supports, supports ? 'This phone supports alerts' : 'This browser cannot show alerts', supports ? '' : 'Use Chrome on Android, or Safari on iPhone (iOS 16.4 or newer) from the Home Screen icon.');
        const perm = supports && Notification.permission === 'granted'; add(perm, perm ? 'Alerts are allowed' : 'Alerts are not allowed yet', perm ? '' : (supports && Notification.permission === 'denied' ? 'Alerts are blocked. Phone Settings → Notifications → this app (or the browser) → Allow.' : 'Tap “Allow alerts” below and press Allow.'), perm ? '' : 'allow');
        let reg = false, ms = 0; try { const t0 = performance.now(); const d = await api.get('wa.g_push_state'); ms = performance.now() - t0; reg = !!d.subscribed; } catch (e) { }
        add(reg, reg ? 'This phone is registered for alerts' : 'This phone is not registered for alerts', reg ? '' : 'Allow alerts first; it registers by itself.');
        add(ms > 0 && ms < 2000, ms ? 'Connection is fast enough (' + Math.round(ms) + ' ms)' : 'Could not reach the server', ms && ms < 2000 ? '' : 'Move to better signal or Wi-Fi and run the check again.');
        const fit = document.documentElement.scrollWidth <= window.innerWidth + 1; add(fit, fit ? 'Screen fits without sideways scrolling' : 'The screen scrolls sideways', fit ? '' : 'Tell your Admin the phone model — this should not happen.');
        const sound = K.heard === null ? null : K.heard; add(sound === true, sound === null ? 'Sound: not tested yet' : (sound ? 'You heard the sound' : 'You did not hear the sound'), sound === false ? 'Turn the phone off silent mode and raise the volume, then test again. On iPhone the ring/silent switch mutes web sound.' : '', 'sound');
        const ok = R2.filter((r) => r.ok).length; const dev = devName();
        B.innerHTML = `<div style="padding:4px 14px 14px"><div class="wx-card" style="padding:12px 14px;margin:0 0 10px"><b style="font-size:16px">${ok} of ${R2.length} passed</b><div style="color:var(--mut);font-size:12.5px;margin-top:2px">${esc(dev)}</div></div>
          ${R2.map((r) => `<div class="wx-card" style="padding:10px 14px;margin:0 0 8px"><div style="display:flex;gap:10px;align-items:flex-start"><span style="font-size:18px">${r.ok ? '✅' : '❌'}</span><div style="flex:1"><b style="font-size:14px">${esc(r.t)}</b>${r.fix ? `<div style="color:var(--mut);font-size:12.5px;margin-top:3px;line-height:1.45">${esc(r.fix)}</div>` : ''}${r.act === 'allow' ? '<button class="wx-btn" data-a="allow" style="margin-top:8px">Allow alerts</button>' : ''}${r.act === 'sound' ? '<div style="margin-top:8px;display:flex;gap:8px;flex-wrap:wrap"><button class="wx-btn gh" data-a="beep">▶ Play sound</button><button class="wx-btn" data-a="heard">I heard it</button><button class="wx-btn gh" data-a="nohear">I did not</button></div>' : ''}</div></div></div>`).join('')}
          <button class="wx-btn gh" data-a="buzz" style="width:100%;min-height:46px;margin-top:4px">Send a test buzz to this phone</button>${K.buzz ? `<div style="margin:8px 2px;font-size:13px;color:var(--mut)">${esc(K.buzz)}</div>` : ''}
          <button class="wx-btn" data-a="done" style="width:100%;min-height:48px;margin-top:10px">Finish</button></div>`;
        api.post('wa.g_dev_report', { device: dev, pass: ok, of: R2.length, standalone: !!standalone, push: reg, sw: supports, sound: K.heard === true, w: window.innerWidth }).catch(() => { });
      }
      B.onclick = async (e) => {
        const b = e.target.closest('[data-a]'); if (!b) return; const a = b.dataset.a;
        if (a === 'allow') { if (iOS && !standalone) { toast('iPhone: Share → Add to Home Screen first.', true); return; } await pushAction('allow'); run(); }
        else if (a === 'beep') { const was = S.sound; S.sound = true; tone([880, 1175, 1568], .2, .2); try { navigator.vibrate && navigator.vibrate([60, 40, 60]); } catch (x) { } S.sound = was; }
        else if (a === 'heard') { K.heard = true; run(); } else if (a === 'nohear') { K.heard = false; run(); }
        else if (a === 'buzz') { b.disabled = true; try { const d = await api.post('wa.g_push_self', {}); K.buzz = d.note || ''; } catch (x) { K.buzz = x.message; } run(); }
        else if (a === 'done') sh.close();
      };
      run();
    }

    // ------------------------------------------------------------------ one chat
    const MEDIA = {};
    // 🖼 like normal WhatsApp: photos and videos (sent or received) show by themselves — no tap. Photos: the last 16 of the chat load first; videos show their first frame (not playing). Voice notes / documents stay tap-to-open.
    function autoMedia(list) {
      (list || []).filter((m) => m.media_id && m.mtype === 'image' && !MEDIA[m.media_id]).slice(-16).forEach((m) => mediaUrl(m.media_id).then((u) => { const el = $('.wx-ld[data-m="' + m.media_id + '"]'); if (el) el.outerHTML = `<img src="${u}" alt="">`; }).catch(() => { }));
      (list || []).filter((m) => m.media_id && m.mtype === 'video' && !MEDIA[m.media_id]).slice(-4).forEach((m) => streamUrl(m.media_id).then((u) => { MEDIA[m.media_id] = u; const el = $('.wx-ld[data-m="' + m.media_id + '"]'); if (el) el.outerHTML = `<video controls playsinline preload="metadata" src="${u}"></video>`; }).catch(() => { }));
    }
    async function streamUrl(id) { const d = await api.get('wa.media_link', { id }); return api.buildUrl('wa.mfile', { id: d.id, e: d.e, s: d.s }); }   // ⚡ a signed link the browser streams (videos start at once, seek works)
    async function mediaUrl(id) {
      if (MEDIA[id]) return MEDIA[id];
      if (/^link:/.test(id)) { const d = await api.get('wa.img_link', { id }); if (!d || !d.url) throw new Error('This photo is no longer available to open.'); return (MEDIA[id] = d.url); }   // a photo sent by link (collage / product card)
      if (/^prod:/.test(id)) { await new Promise((ok) => prodReady(ok)); const u = window.WaProd ? await WaProd.imgFor(id) : ''; if (!u) throw new Error('Could not load the photo.'); return (MEDIA[id] = u); }   // a product photo from "Find a perfume": it lives on the website
      const res = await fetch(api.buildUrl('wa.media', { id }), { headers: { Authorization: 'Bearer ' + api.token() } });
      if (!res.ok) { let m = 'Could not load the file.'; try { m = (await res.json()).error || m; } catch (e) { } throw new Error(m); } return (MEDIA[id] = URL.createObjectURL(await res.blob()));
    }
    const capOf = (m) => { const x = /^[^:]{1,20}:\s*([\s\S]+)$/.exec(m.body || ''); return x ? x[1] : ''; };
    const failWhy = (m) => { const c = +m.err_code || 0, t = String(m.err || '').slice(0, 90); const h = { 131053: 'WhatsApp could not use this file (format / size)', 131052: 'WhatsApp could not download this file', 131047: 'the customer has not written in 24 hours', 131026: 'the customer cannot receive it (not on WhatsApp / blocked)', 131049: 'Meta limit for this customer', 130429: 'sending too fast, wait a minute', 131051: 'unsupported message type' }[c]; return (h || t) ? ' — ' + (h || t) + (c ? ' (' + c + ')' : '') : ''; };
    function tick(m) { if (m.dir !== 'out') return ''; const s = m.status; return s === 'failed' ? (m.retry ? ` <button type="button" class="wx-rt" data-rt="${esc(m.cid)}">⚠ Not sent · Retry</button>` : ` <span class="f">⚠ failed${esc(failWhy(m))}</span>`) : s === 'read' ? ' <span class="r">✓✓</span>' : s === 'delivered' ? ' ✓✓' : s === 'sending' ? ' …' : ' ✓'; }
    function bubble(m) {
      if (m.dir === 'sys') { const t0 = hhmm(m.ts); return `<div class="wx-ev">${esc(m.body || '')}${t0 ? ' · <b>' + t0 + '</b>' : ''}</div>`; }   // 🕒 who took / moved the chat AND at what time
      const cls = m.dir === 'in' ? 'in' : (m.who === 'bot' ? 'out bot' : m.mtype === 'template' ? 'out tpl' : 'out'); let b = '';
      const cap = (m.mtype === 'image' || m.mtype === 'video') ? capOf(m) : '';
      if (m.media_id && (m.mtype === 'image' || m.mtype === 'sticker')) b = (MEDIA[m.media_id] ? `<img src="${MEDIA[m.media_id]}" alt="">` : `<div class="wx-ld" data-m="${esc(m.media_id)}" data-k="img">📷 Photo</div>`) + (cap ? linkify(esc(cap)) : '');
      else if (m.media_id && m.mtype === 'audio') b = `<div class="wx-ld" data-m="${esc(m.media_id)}" data-k="aud">🎤 Voice note — tap to play</div><div class="tx" data-tm="${esc(m.media_id)}" hidden></div>`;
      else if (m.media_id && m.mtype === 'video') b = (MEDIA[m.media_id] ? `<video controls preload="metadata" src="${MEDIA[m.media_id]}"></video>` : `<div class="wx-ld" data-m="${esc(m.media_id)}" data-k="vid">🎬 Video</div>`) + (cap ? esc(cap) : '');
      else if (m.media_id) b = `<div class="wx-ld" data-m="${esc(m.media_id)}" data-k="doc" data-n="${esc(capOf(m) || 'Document')}">📄 ${esc(capOf(m) || 'Document')}</div>`;
      else b = linkify(esc(m.body || ''));
      const qt = m.quote ? `<div class="wx-qt" data-qid="${m.quote.id}"><b>${m.quote.dir === 'in' ? 'Customer' : 'You'}</b><span>${esc(m.quote.text)}</span></div>` : '';   // ↩ the customer swiped on this earlier message
      const rb = !m.tmp && m.dir !== 'sys' && /^\d+$/.test(String(m.id)) ? '<button type="button" class="wx-rb" data-rb="' + m.id + '" title="Reply to this message" aria-label="Reply">↩</button>' : '';   // ↩ reply to this message (on a phone: swipe it right)
      return `<div class="wx-b ${cls} ${m.tmp ? 'tmp' : ''}" data-id="${m.id}">${rb}${m.who === 'bot' ? '<span class="wx-tag">🤖 BOT</span>' : m.who === 'phone' ? '<span class="wx-tag">📱 PHONE APP</span>' : m.who === 'flow' ? '<span class="wx-tag">⚡ AUTO</span>' : m.mtype === 'template' ? '<span class="wx-tag">PRE-MADE</span>' : ''}${qt}${b}<small>${hhmm(m.ts)}${tick(m)}</small></div>`;
    }

    // 🖼 tap a photo → it opens full screen (phone and PC): pinch to zoom, tap anywhere or ✕ to close
    function photoOpen(src) {
      if (document.querySelector('.ph-lb')) return;   // one viewer at a time (a photo can be tapped through two handlers)
      if (!document.getElementById('phStyle')) { const st = document.createElement('style'); st.id = 'phStyle'; st.textContent = '.ph-lb{position:fixed;inset:0;background:rgba(0,0,0,.92);z-index:99999;display:flex;align-items:center;justify-content:center;touch-action:pinch-zoom;overscroll-behavior:contain}.ph-lb img{max-width:100vw;max-height:100vh;width:auto;height:auto;object-fit:contain;touch-action:pinch-zoom}.ph-lb .ph-x{position:fixed;top:max(12px,env(safe-area-inset-top));right:14px;width:44px;height:44px;border-radius:50%;border:0;background:rgba(255,255,255,.18);color:#fff;font-size:22px;line-height:1;cursor:pointer}.ph-lb .ph-o{position:fixed;bottom:max(14px,env(safe-area-inset-bottom));left:50%;transform:translateX(-50%);background:rgba(255,255,255,.18);color:#fff;padding:10px 16px;border-radius:99px;font:600 14px system-ui,sans-serif;text-decoration:none}'; document.head.appendChild(st); }
      const d = document.createElement('div'); d.className = 'ph-lb'; d.innerHTML = '<img alt="photo"><button type="button" class="ph-x" aria-label="Close">✕</button><a class="ph-o" target="_blank" rel="noopener">Open original</a>';
      d.querySelector('img').src = src; d.querySelector('.ph-o').href = src; const close = () => { d.remove(); document.removeEventListener('keydown', esc2); }; const esc2 = (e) => { if (e.key === 'Escape') close(); };
      d.addEventListener('click', (e) => { if (e.target.closest('.ph-o')) return; close(); }); document.addEventListener('keydown', esc2); document.body.appendChild(d);
    }
    document.addEventListener('click', (e) => { const im = e.target.closest('#wxMs .wx-b img'); if (im && !e.target.closest('.wx-qt,a')) { e.preventDefault(); photoOpen(im.currentSrc || im.src); } });
    document.addEventListener('click', (e) => { const q = e.target.closest('.wx-qt'); if (!q) return; const t = document.querySelector('.wx-b[data-id="' + q.dataset.qid + '"]');
      const go = (el) => { el.scrollIntoView({ behavior: 'smooth', block: 'center' }); el.classList.remove('wx-fl'); void el.offsetWidth; el.classList.add('wx-fl'); };
      if (t) { go(t); return; }
      (async () => {   // the quoted message is older than what is loaded: load older pages until it appears
        for (let i = 0; i < 40 && S.cur && S.cur.moreOld; i++) { await loadOlder(); const f = document.querySelector('.wx-b[data-id="' + q.dataset.qid + '"]'); if (f) { go(f); return; } }
        toast('That message could not be found in this chat.');
      })(); });
    // ↩ reply to one message (WhatsApp style): swipe a bubble right on the phone, or press ↩ on it; a bar above the box shows what you answer
    function rpText(m) { const lab = { image: '📷 Photo', video: '🎥 Video', audio: '🎤 Voice note', document: '📄 Document', sticker: '🙂 Sticker' }[m.mtype] || ''; const b = String(m.body || '').trim(); return (lab && b ? lab + ' · ' + b : (b || lab || 'Message')).slice(0, 160); }
    function rpSet(id) { if (!S.cur) return; if (S.cur.contact && (S.cur.contact.optout || !S.cur.contact.window_open)) { toast('24 hours passed — only a pre-made message can go now, so you cannot reply to one message.'); return; } const m = S.cur.msgs.find((x) => String(x.id) === String(id)); if (!m) return; S.cur.rp = { id: m.id, dir: m.dir, text: rpText(m) }; rpDraw(); const t = $('#wxTx'); if (t) t.focus(); }
    function rpDraw() {
      let bar = $('#wxRpB'); const f = $('#wxFoot'); if (!S.cur || !S.cur.rp || !f) { if (bar) bar.remove(); return; }
      if (!bar) { bar = document.createElement('div'); bar.id = 'wxRpB'; bar.className = 'wx-rpb'; f.parentNode.insertBefore(bar, f); }
      bar.innerHTML = '<div class="wx-qt" style="flex:1;margin:0"><b>' + (S.cur.rp.dir === 'in' ? 'Customer' : 'You') + '</b><span>' + esc(S.cur.rp.text) + '</span></div><button type="button" aria-label="Cancel reply" id="wxRpX">✕</button>';
      $('#wxRpX').onclick = () => { S.cur.rp = null; rpDraw(); };
    }
    { let sx = 0, sy = 0, el = null, dx = 0;   // swipe right on a bubble = reply
      R.addEventListener('touchstart', (e) => { const b = e.target.closest('#wxMs .wx-b[data-id]'); el = b && /^\d+$/.test(b.dataset.id) ? b : null; if (!el) return; sx = e.touches[0].clientX; sy = e.touches[0].clientY; dx = 0; }, { passive: true });
      R.addEventListener('touchmove', (e) => { if (!el) return; const x = e.touches[0].clientX - sx, y = e.touches[0].clientY - sy; if (Math.abs(y) > 30 && Math.abs(y) > Math.abs(x)) { el.style.transform = ''; el = null; return; } dx = Math.max(0, Math.min(80, x)); el.style.transform = 'translateX(' + dx + 'px)'; }, { passive: true });
      let lastTap = { id: '', t: 0 };   // double tap on a bubble = reply (like double-clicking on PC)
      R.addEventListener('dblclick', (e) => { const b = e.target.closest('#wxMs .wx-b[data-id]'); if (b && /^\d+$/.test(b.dataset.id) && !e.target.closest('a,button,img,video,audio,.wx-ld')) { e.preventDefault(); const sel = window.getSelection && window.getSelection(); if (sel) sel.removeAllRanges(); rpSet(b.dataset.id); } });
      R.addEventListener('touchend', (e) => { const b0 = e.target.closest && e.target.closest('#wxMs .wx-b[data-id]'); if (b0 && dx < 8 && /^\d+$/.test(b0.dataset.id) && !e.target.closest('a,button,img,video,audio,.wx-ld,.wx-qt')) { const now = Date.now(); if (lastTap.id === b0.dataset.id && now - lastTap.t < 320) { lastTap = { id: '', t: 0 }; try { e.preventDefault(); } catch (er) { } rpSet(b0.dataset.id); return; } lastTap = { id: b0.dataset.id, t: now }; } }, { passive: false });
      R.addEventListener('touchend', () => { if (!el) return; const b = el; el = null; b.style.transition = 'transform .15s'; b.style.transform = ''; setTimeout(() => { b.style.transition = ''; }, 160); if (dx >= 55) { try { navigator.vibrate && navigator.vibrate(15); } catch (e) { } rpSet(b.dataset.id); } }); }
    function msgsHtml() {
      let last = '', h = S.cur.moreOld ? '<div class="wx-ev" id="wxOld" style="cursor:pointer">⬆ Load older messages</div>' : '', lastNum = ''; for (const m of S.cur.msgs) { const d = dayLbl(m.ts); if (d !== last) { h += `<div class="wx-day">${d}</div>`; last = d; } if (m.dir !== 'sys' && m.number) { if (lastNum && m.number !== lastNum) h += `<div class="wx-ev">📱 Continued on ${esc(m.number)}</div>`; lastNum = m.number; } h += bubble(m); } return h;
    }
    // ⬆ older messages: the chat opens with the newest 80; scrolling to the top (or tapping the bar) loads the 80 before them, until the first message
    async function loadOlder() {
      if (!S.cur || !S.cur.moreOld) return; while (S.cur && S.cur.oldBusy) await new Promise((z) => setTimeout(z, 80)); if (!S.cur || !S.cur.moreOld) return; const phone = S.cur.phone, box = $('#wxMs'); S.cur.oldBusy = true;
      try {
        const ids = S.cur.msgs.filter((m) => /^\d+$/.test(String(m.id))).map((m) => +m.id), d = await api.get('wa.chat', { phone, before: (S.cur.msgs.find((m) => /^\d+$/.test(String(m.id))) || {}).id || Math.min.apply(null, ids), limit: 80 });
        if (!S.cur || S.cur.phone !== phone) return;
        const have = new Set(S.cur.msgs.map((m) => m.id)); S.cur.msgs = d.messages.filter((m) => !have.has(m.id)).concat(S.cur.msgs); S.cur.moreOld = !!d.more;
        const h0 = box.scrollHeight, t0 = box.scrollTop; box.innerHTML = msgsHtml(); box.scrollTop = box.scrollHeight - h0 + t0;   // stay where you were reading
      } catch (e) { } finally { if (S.cur) S.cur.oldBusy = false; }
    }
    function scrollEnd(force) { const e = $('#wxMs'); if (!e) return; if (force || e.scrollHeight - e.scrollTop - e.clientHeight < 160) e.scrollTop = e.scrollHeight; }
    async function openChat(phone, opt) {
      if (S.cur && S.cur.phone === phone && $('.wx-chat')) return;   // already open (a double tap)
      if (S.cur) { stopRec(true); suggStop(); } R.querySelectorAll('.wx-chat').forEach((c) => c.remove());   // never two chat screens on top of each other
      const row = S.chats.find((c) => c.phone === phone) || ((S.tm && S.tm.rows) || []).find((c) => c.phone === phone) || S.hist.rows.find((c) => c.phone === phone) || {};
      setTimeout(markSel, 0);
      S.cur = { phone, msgs: [], contact: { phone, name: row.name || (opt && opt.name) || '', window_open: true }, row, sugg: undefined, info: null, last: 0, tmp: 0, files: [], peek: (opt && opt.peek) || '' };
      const v = document.createElement('div'); v.className = 'wx-chat'; R.appendChild(v); drawChatShell(); loadChat();
      if (wide() && S.tab === 'chats' && !['team', 'req', 'rescue', 'cx'].includes(S.filter)) { try { drawList(); } catch (e) { } }
      // phone Back closes the chat (back to the list), not the app. A sheet that was just closed (e.g. "Open" in the Pending sheet) is still taking its history entry off (history.back() is asynchronous):
      // pushing now would be undone by it and Back would leave the app — so the push waits until that step is done.
      if (S.popSkip) { S.pushAfter = phone; setTimeout(() => pushChatState(), 700); } else pushChatState(phone);
    }
    function drawChatShell() {
      const v = $('.wx-chat'), c = S.cur.contact, r = S.cur.row;
      S.cur.watch = !!(S.me && S.me.team && r.emp && r.emp !== S.me.emp_id);   // a colleague's chat opened from 👥 Team: read only until "Take over"
      v.innerHTML = `<div class="wx-ch"><button class="bk" id="wxBk" aria-label="Back">‹</button><div class="wx-av" style="background:hsl(${hue(c.phone)} 55% 48%);width:34px;height:34px;font-size:12px">${esc(initials(c.name, c.phone))}</div>
        <div class="wx-mid" id="wxCi" style="cursor:pointer"><div class="wx-nm" id="wxCn">${esc(c.name || pretty(c.phone))} ${badgeOf(r)}</div><div class="wx-sub" id="wxCs">${esc(pretty(c.phone))}</div><div id="wxOs"></div></div>
        ${S.me && S.me.team ? `${r.emp && r.emp === S.me.emp_id || S.me.can_to === false ? '' : '<button class="wx-ib g" id="wxTk" title="Take this chat for yourself — one tap">✋<small>Take over</small></button>'}${S.me.can_as === false ? '' : '<button class="wx-ib" id="wxAs" title="Give this chat to a salesperson">👤<small>Assign</small></button>'}` : ''}${S.cur.watch || S.cur.peek ? '' : '<button class="wx-ib" id="wxBp" title="Stop bot messages for this customer for some time (e.g. he will send the address in the evening)">⏸<small>Stop bot</small></button>'}<button class="wx-ib g" id="wxRs" title="Resolve: one tap — the chat is closed and leaves your list (and the inbox)">✅<small>Resolve</small></button><button class="wx-ib" id="wxFin" title="Done: say how the chat ended (order, later, price …) and close it">✔<small>Done</small></button><button class="wx-ib" id="wxMore" aria-haspopup="dialog" title="More: complaint, report, journey, customer">⋯<small>More</small></button></div>
        <div id="wxRd"></div><div id="wxGrow"></div><div id="wxLife"></div><div id="wxCxB"></div><div id="wxBotB"></div><div id="wxOdB"></div><div id="wxBpB"></div>${S.cur.peek === 'tag' ? `<div class="wx-banner y" id="wxPkB">🏷 This chat was yours first — now with <b>${esc(((S.chats || []).find((y) => y.phone === S.cur.phone) || {}).emp_name || 'someone else')}</b>. You can read it; only they can reply.</div>` : S.cur.peek ? `<div class="wx-banner b" id="wxPkB">🙋 A ${S.cur.peek === 'grab' ? 'late chat (nobody replied)' : 'new chat — not given to anyone yet'}. Read it, then take it with the button below.</div>` : ''}${S.cur.watch ? `<div class="wx-banner b" id="wxTo" style="display:flex;gap:8px;align-items:center">👀 <span style="flex:1">With <b>${esc(r.emp_name || 'a colleague')}</b> — you are watching.</span>${r.heat === 'cx' ? '<small>Complaint chat</small>' : '<button class="wx-btn" id="wxToB">🔄 Take over</button>'}</div>` : ''}<div class="wx-sw" id="wxNum" hidden></div><div class="wx-msgs" id="wxMs"><div class="wx-sk"></div></div><div class="wx-qm" id="wxQk" hidden></div><div id="wxSug"></div><div id="wxPc"></div><div id="wxPp"></div><div id="wxFoot"></div>`;
      $('#wxBk').onclick = () => { if (history.state && history.state.wxChat) history.back(); else closeChat(); }; $('#wxCi').onclick = openCustomer; $('#wxFin').onclick = openFinish; $('#wxRs').onclick = async function () { if (CXID) { /* 🎫 inside a complaint ticket "Resolve" means the TICKET: it used to close only the chat, so the ticket stayed in "Still to solve" */ try { window.parent.postMessage({ cxResolve: CXID }, location.origin); } catch (e) { } return; } this.disabled = true; const phone = S.cur.phone; try { await api.post('wa.close', { phone, quick: 1 }); closeChat(); toast('Resolved ✓ — removed from your chats'); loadList(true); } catch (e) { toast(e.message, true); this.disabled = false; } }; $('#wxMore').onclick = openMore; if ($('#wxBp')) $('#wxBp').onclick = openBotPause;
      if ($('#wxToB')) $('#wxToB').onclick = takeOver;
      if ($('#wxTk')) $('#wxTk').onclick = function () { this.disabled = true; takeOver().then(() => { const t = $('#wxTk'); if (S.cur && S.cur.row && S.cur.row.emp === (S.me && S.me.emp_id) && t) t.remove(); else if (t) t.disabled = false; }); };   // ✋ manager / admin: one tap, no confirmation
      if ($('#wxAs')) $('#wxAs').onclick = () => openHandover(true);   // 👤 give this chat to anybody
      if ($('#wxPrc')) $('#wxPrc').onclick = async function () { this.disabled = true; try { pcView(await api.post('wa.price_photo', { phone: S.cur.phone, preview: true })); } catch (e) { toast(e.message, true); } this.disabled = false; }; botBanner(); cxBanner(); odBanner(); bpBanner(); orderPill(); readLines();
      $('#wxMs').onclick = async (e) => {
        const rb0 = e.target.closest('[data-rb]'); if (rb0) { rpSet(rb0.dataset.rb); return; }
        const rt = e.target.closest('[data-rt]'); if (rt) { const m = S.cur && S.cur.msgs.find((x) => x.cid === rt.dataset.rt); if (m) sendText(m.body, null, false, m); return; }   // Retry: same id, so it can never go twice
        const l = e.target.closest('.wx-ld'); if (!l) return; l.textContent = 'Loading…';
        try {
          const k = l.dataset.k, u = (k === 'vid' || k === 'doc' || k === 'aud') && !/^prod:/.test(l.dataset.m) && !MEDIA[l.dataset.m] ? await streamUrl(l.dataset.m) : await mediaUrl(l.dataset.m);
          if (k === 'img') { l.outerHTML = `<img src="${u}" alt="">`; } else if (k === 'vid') { MEDIA[l.dataset.m] = u; l.outerHTML = `<video controls autoplay playsinline preload="auto" src="${u}"></video>`; }
          else if (k === 'aud') { const mid = l.dataset.m; l.outerHTML = `<span class="wx-aud" data-am="${esc(mid)}"><audio controls autoplay preload="auto" src="${u}"></audio></span>`; audioWatch(mid, u); transcribe(mid); } else { const w = window.open(u, '_blank'); if (!w) { const a = document.createElement('a'); a.href = u; a.download = l.dataset.n || 'file'; a.click(); } l.textContent = '📄 ' + (l.dataset.n || 'Document'); }
        } catch (er) { l.textContent = er.message; }
      };
    }
    // ⋯ More: the actions staff use less often, each with a plain-words label (no guessing what an icon means)
    function openMore() {
      const sh = sheet('More for this chat'); const it = (k, ic, t, d) => `<button type="button" class="wx-mi" data-k="${k}"><span>${ic}</span><b>${t}<small>${d}</small></b></button>`;
      sh.body.innerHTML = it('cust', '👤', 'Customer details', 'Manual order, chain cart, orders, tags, notes') + it('jr', '🧭', 'Customer journey', 'Everything this customer did, step by step')
        + it('hand', '↪️', 'Hand over to a colleague', 'Search a name — the chat moves to them') + it('cx', '⚠️', 'Mark as complaint', 'Send this chat to the Complaint team') + it('rep', '🚩', 'Report a bad bot reply', 'The owner sees it on the Teach screen');
      sh.body.onclick = (e) => {
        const b = e.target.closest('[data-k]'); if (!b) return; const k = b.dataset.k;
        if (k === 'cust' || k === 'rep' || k === 'hand') { sh.el._shut(); S.reuseSheet = 1; (k === 'cust' ? openCustomer : k === 'hand' ? openHandover : reportBad)(); return; }   // the next sheet takes this one's Back step
        sh.close(); setTimeout(() => (k === 'jr' ? openJourney : markComplaint)(), 60);
      };
    }
    // ---- ⏸ Stop bot messages for ONE customer for a time (owner, 22 Nov: "I will send the address in the evening" and the bot keeps following up). Button in the chat header → choose the time → Done; a yellow strip shows the end time with Resume. Server: wa.bot_pause (wa_done.php) — nothing automatic goes until then; the customer may still write, a person always can.
    async function bpBanner() {
      const ph = S.cur && S.cur.phone; if (!ph) return; let st; try { st = await api.get('wa.bot_pause', { phone: ph }); } catch (e) { return; } if (!S.cur || S.cur.phone !== ph) return;
      const b = $('#wxBpB'), tb = $('#wxBp'); if (tb) tb.classList.toggle('g', !!(st && st.paused)); if (!b) return;
      if (!st || !st.paused) { b.innerHTML = ''; return; }
      const t = new Date(String(st.until).replace(' ', 'T')), tl = isNaN(t) ? '' : t.toLocaleTimeString('en-IN', { hour: 'numeric', minute: '2-digit', hour12: true }), left = st.mins_left >= 60 ? Math.floor(st.mins_left / 60) + ' h ' + (st.mins_left % 60 ? st.mins_left % 60 + ' min' : '') : st.mins_left + ' min';
      b.innerHTML = `<div class="wx-banner" style="background:#fef3c7;color:#92400e;display:flex;gap:8px;align-items:center">⏸ <span style="flex:1"><b>Bot paused</b> · till ${esc(tl)} (${esc(left.trim())} left)${st.by ? ' · by ' + esc(st.by) : ''} — no automatic message goes to this customer. You can still write.</span><button class="wx-btn gh" id="wxBpR" style="padding:6px 12px;min-height:32px">Resume</button></div>`;
      $('#wxBpR').onclick = async () => { if (!confirm('Switch bot messages back on for this customer?')) return; try { await api.post('wa.bot_pause', { phone: ph, resume: 1 }); toast('Bot is on again'); } catch (e) { toast(e.message, true); } bpBanner(); };
    }
    function openBotPause() {
      if (!S.cur) return; const ph = S.cur.phone, sh = sheet('⏸ Stop bot messages'); let mins = 0;
      const ch = (m, t) => `<button type="button" class="wx-btn gh" data-m="${m}" style="margin:0 8px 8px 0">${t}</button>`;
      sh.body.innerHTML = `<div style="font-size:13px;color:#667781;margin-bottom:10px">This customer gets <b>no bot message</b> (follow-ups, replies, offers) for the time you choose. He can still write, and you can always write.</div>`
        + ch(30, '30 min') + ch(60, '1 hr') + ch(180, '3 hr') + ch(-1, 'Tonight 9 pm') + `<div style="display:flex;gap:8px;align-items:center;margin:2px 0 10px"><span style="font-size:13px;font-weight:700">Custom:</span><input id="wxBpN" type="number" min="1" max="72" value="" placeholder="hours" style="width:80px;padding:8px;border:1.5px solid #d6dbe3;border-radius:10px;font:inherit"><span style="font-size:13px">hours</span></div>`
        + `<div id="wxBpU" style="font-size:13.5px;font-weight:800;color:#166534;background:#ecfdf5;border-radius:10px;padding:8px 10px;margin-bottom:10px" hidden></div><button type="button" class="wx-btn" id="wxBpD" style="width:100%;text-align:center" disabled>Done</button>`;
      const show = () => { const u = $('#wxBpU'); const d = $('#wxBpD'); if (!mins) { u.hidden = true; d.disabled = true; return; } const t = new Date(Date.now() + mins * 60000); u.hidden = false; u.textContent = 'Bot off till ' + t.toLocaleTimeString('en-IN', { hour: 'numeric', minute: '2-digit', hour12: true }) + (t.toDateString() === new Date().toDateString() ? '' : ' (' + t.toLocaleDateString('en-IN', { day: 'numeric', month: 'short' }) + ')') + ' · then it switches on by itself'; d.disabled = false; };
      sh.body.onclick = (e) => { const b = e.target.closest('[data-m]'); if (!b) return; let m = +b.dataset.m; if (m === -1) { const n = new Date(), t = new Date(n.getFullYear(), n.getMonth(), n.getDate(), 21, 0, 0); if (t <= n) t.setDate(t.getDate() + 1); m = Math.max(1, Math.round((t - n) / 60000)); } mins = m; $('#wxBpN').value = ''; sh.body.querySelectorAll('[data-m]').forEach((x) => { x.style.background = x === b ? '#00a884' : ''; x.style.color = x === b ? '#fff' : ''; }); show(); };
      sh.body.querySelector('#wxBpN').oninput = function () { const h = parseFloat(this.value); mins = h > 0 ? Math.min(72 * 60, Math.round(h * 60)) : 0; sh.body.querySelectorAll('[data-m]').forEach((x) => { x.style.background = ''; x.style.color = ''; }); show(); };
      $('#wxBpD').onclick = async function () { if (!mins) return; this.disabled = true; try { await api.post('wa.bot_pause', { phone: ph, mins }); sh.close(); toast('⏸ Bot paused for this customer'); } catch (e) { toast(e.message, true); this.disabled = false; return; } bpBanner(); };
    }
    // ---- ✅ Order completed: one thank-you, then no automatic messages today and tomorrow (wa_done.php). A green strip says so; Undo switches them back on.
    async function odBanner() {
      const ph = S.cur && S.cur.phone; if (!ph) return; let st; try { st = await api.get('wa.order_done', { phone: ph }); } catch (e) { return; } if (!S.cur || S.cur.phone !== ph) return;
      const b = $('#wxOdB'); if (!b) return; const tb = $('#wxOd'); if (tb) tb.classList.toggle('on', !!(st && st.muted));
      if (!st || !st.muted) { b.innerHTML = ''; return; }
      const till = new Date(String(st.until).replace(' ', 'T')); const tl = isNaN(till) ? '' : till.toLocaleDateString('en-IN', { day: 'numeric', month: 'short' });
      b.innerHTML = `<div class="wx-banner" style="background:#dcfce7;color:#14532d;display:flex;gap:8px;align-items:center">✅ <span style="flex:1">Order completed${st.order ? ' · ' + esc(st.order) : ''}${st.how === 'shopify' ? ' (Shopify)' : st.by ? ' by ' + esc(st.by) : ''} — automatic messages off until ${esc(tl)} night. You can still write.</span><button type="button" id="wxOdU" style="border:0;background:#fff;border-radius:99px;padding:5px 10px;font-weight:700;color:#14532d">Undo</button></div>`;
      $('#wxOdU').onclick = async () => { if (!confirm('Switch automatic messages back on for this customer?')) return; try { await api.post('wa.order_done', { phone: ph, undo: 1 }); toast('Automatic messages are on again'); } catch (e) { toast(e.message, true); } odBanner(); };
    }
    async function markDone() {
      if (!S.cur) return; const ph = S.cur.phone; const o = prompt('✅ Order completed (address + payment received)?\n\nThe customer gets ONE thank-you message, then no automatic messages today and tomorrow.\n\nOrder number (optional):', '');
      if (o === null) return; try { const r = await api.post('wa.order_done', { phone: ph, order: o.trim() }); toast('✅ Order completed' + (r.thanks ? ' · ' + r.thanks : '')); } catch (e) { toast(e.message, true); } odBanner();
    }
    // ---- Complaints: the ⚠ button raises a case; once the chat is with the Complaint team a red strip says so
    // 🤖 the bot is answering this chat: a clear banner, Take over / writing locked meanwhile, and 👎 "Bot answer not good" (you write the better answer, the chat becomes yours, the bot learns)
    async function botBanner() {
      const ph = S.cur && S.cur.phone; if (!ph) return; if (S.botT) clearInterval(S.botT);
      const paint = async () => {
        if (!S.cur || S.cur.phone !== ph) { clearInterval(S.botT); return; }
        let st; try { st = await api.get('wa.g_botstate', { phone: ph }); } catch (e) { return; } if (!S.cur || S.cur.phone !== ph) return;
        const b = $('#wxBotB'); const on = !!(st && st.on); S.cur.botLock = on; S.cur.botHasText = !!(st && st.bot_text);
        const offer = !!(st && st.bot_enabled && !on && st.engaged && st.why !== 'taken');   // the bot decided: the person may take over now
        if (b) b.innerHTML = !st || !st.bot_enabled ? '' : on
          ? `<div class="wx-banner y" style="margin:3px 8px;padding:5px 9px;font-size:12px;line-height:1.25;display:flex;gap:6px;align-items:center;flex-wrap:nowrap"><span style="flex:1;min-width:0">🤖 <b>Bot is answering — wait.</b> Not good? Press 👎.</span>${st.bot_text ? '<button type="button" id="wxBotBad" style="border:0;border-radius:8px;background:#c0392b;color:#fff;padding:5px 9px;font:inherit;font-weight:700;white-space:nowrap">👎 Not good</button>' : '<span style="color:#a60;white-space:nowrap">⏳ writing…</span>'}</div>`
          : (offer ? `<div class="wx-banner" style="margin:3px 8px;padding:5px 9px;font-size:12px;background:#e8f7ee;color:#1b6b3a;display:flex;gap:6px;align-items:center"><span style="flex:1;min-width:0">✅ <b>Bot hands this chat to you.</b></span><button type="button" id="wxBotTake" style="border:0;border-radius:8px;background:#128c4a;color:#fff;padding:6px 10px;font:inherit;font-weight:700;white-space:nowrap">✋ Take over</button></div>` : (st.why === 'taken' ? '<div class="wx-banner" style="margin:6px 8px;background:#e8f7ee;color:#1b6b3a">✅ A salesperson has this chat — the bot is silent.</div>' : ''));
        if (b && st) {   // 🔗 Making link: the holder keeps the chat up to 8 minutes while he makes the payment / order link
          const left = +st.mk_left || 0;
          if (st.can_mk && ph && !(S.adAsked || (S.adAsked = {}))[ph]) { S.adAsked[ph] = 1; api.post('wa.g_addon_check', { phone: ph }).then((a) => { if (a && a.can_offer && S.cur && ((S.cur.contact || {}).phone || S.cur.phone) === ph) addonPrompt(ph, a, false); }).catch(() => { }); }   // the address has arrived: the add-on pop-up comes by itself, once per chat
          if (left > 0) b.innerHTML += `<div class="wx-banner" style="margin:6px 8px;background:#fff6dd;color:#7a5a00;display:flex;gap:8px;align-items:center;flex-wrap:wrap"><span style="flex:1;min-width:180px">✋ <b>Mine</b> — this chat stays with you for ${Math.max(1, Math.ceil(left / 60))} more min.</span><button type="button" id="wxMkDone" style="border:0;border-radius:10px;background:#128c4a;color:#fff;padding:8px 12px;font:inherit;font-weight:700">✅ Done / release</button></div>`;
          else if (st.can_mk) b.innerHTML += `<div style="margin:6px 8px"><button type="button" id="wxMkOn" style="border:1px solid #c9a227;border-radius:10px;background:#fff9e6;color:#7a5a00;padding:8px 12px;font:inherit;font-weight:700">✋ Make mine — hold this chat 1 hour</button></div>`;
          const mo = $('#wxMkOn'); if (mo) mo.onclick = function () { this.disabled = true; api.post('wa.g_makelink', { phone: ph, on: 1 }).then(() => { toast('Yours for 1 hour ✓'); botBanner(); }).catch((e) => toast(e.message, true)); };
          const md = $('#wxMkDone'); if (md) md.onclick = function () { this.disabled = true; api.post('wa.g_makelink', { phone: ph, on: 0 }).then(() => botBanner()).catch((e) => toast(e.message, true)); };
        }
        // the normal Take over buttons are hidden while the bot is in charge: the bot's "Take over now" is the only way in (a chat the bot never touched keeps the normal button)
        for (const id of ['wxTk', 'wxToB']) { const t = $('#' + id); if (t) t.style.display = (on || offer) && st.bot_enabled ? 'none' : ''; }
        const tk = $('#wxBotTake'); if (tk) tk.onclick = function () { this.disabled = true; this.textContent = 'Taking over…'; takeOver().then(() => { if (S.cur && S.cur.phone === ph) botBanner(); }); };
        const bb = $('#wxBotBad'); if (bb) bb.onclick = openBotBad;
      };
      await paint(); S.botT = setInterval(paint, 6000);
    }
    function openBotBad() {
      if (!S.cur) return; const phone = S.cur.phone, sh = sheet('Bot answer not good');
      sh.body.innerHTML = '<p style="margin:0 0 8px;font-size:13px;color:#667">The bot said:</p><div id="bbT" style="background:#f3f4f6;border-radius:10px;padding:8px;font-size:13px;white-space:pre-wrap;margin-bottom:8px">…</div>'
        + '<p style="margin:0 0 6px;font-size:13px;color:#667">Claude’s better answer (change it if you like). When you send it, this chat becomes yours and the bot stops. Everybody sees what you replaced.</p>'
        + '<textarea id="bbN" rows="5" style="width:100%;box-sizing:border-box;font:inherit;padding:8px;border:1px solid #d9dde3;border-radius:10px" placeholder="Writing a better answer…"></textarea>'
        + '<select id="bbR" style="width:100%;margin:8px 0;padding:8px;border-radius:10px;border:1px solid #d9dde3;font:inherit"><option value="">Why was it not good? (optional)</option><option>Wrong price</option><option>Wrong language</option><option>Invented offer</option><option>Did not answer the question</option><option>Too long / pushy</option><option>Other</option></select>'
        + '<button type="button" id="bbS" style="width:100%;border:0;border-radius:12px;background:#128c4a;color:#fff;padding:12px;font:inherit;font-weight:700">Send my answer and take over</button>' + '<button type="button" id="bbT2" style="width:100%;margin-top:8px;border:1px solid #128c4a;border-radius:12px;background:#fff;color:#128c4a;padding:11px;font:inherit;font-weight:700">📋 Send a pre-made message (template) instead</button>';
      const typed = S.cur.botTyped || ''; S.cur.botTyped = ''; if (typed) { const n0 = sh.body.querySelector('#bbN'); if (n0) n0.value = typed; }
      api.post('wa.g_botbad', { phone, mode: 'draft' }).then((d) => { const t = sh.body.querySelector('#bbT'), n = sh.body.querySelector('#bbN'); if (t) t.textContent = d.bot_text || '(the bot has not answered yet)'; if (n && !n.value && !typed) { n.value = d.suggestion || ''; n.placeholder = 'Write the better answer'; } }).catch((e) => { const t = sh.body.querySelector('#bbT'); if (t) t.textContent = '(the bot has not answered yet)'; });
      sh.body.querySelector('#bbT2').onclick = async function () {
        this.disabled = true; this.textContent = 'Taking the chat…';
        try { await api.post('wa.g_botbad', { phone, mode: 'take', reason: sh.body.querySelector('#bbR').value }); if (sh.close) sh.close(); if (S.cur && S.cur.phone === phone) { S.cur.row.emp = S.me.emp_id; S.cur.botLock = false; S.cur.botTplLearn = true; botBanner(); openTemplates(); } }
        catch (e) { toast(e.message, true); this.disabled = false; this.textContent = '📋 Send a pre-made message (template) instead'; }
      };
      sh.body.querySelector('#bbS').onclick = async function () {
        const text = sh.body.querySelector('#bbN').value.trim(); if (text.length < 2) { toast('Write the better answer first.', true); return; }
        this.disabled = true; this.textContent = 'Sending…';
        try { await api.post('wa.g_botbad', { phone, mode: 'send', text, reason: sh.body.querySelector('#bbR').value }); toast('✅ Sent. The chat is yours; the bot has stopped here and will learn from this.'); if (sh.close) sh.close(); else if (sh.m && sh.m._shut) sh.m._shut(); if (S.cur && S.cur.phone === phone) { S.cur.row.emp = S.me.emp_id; S.cur.botLock = false; loadChat(); botBanner(); } }
        catch (e) { toast(e.message, true); this.disabled = false; this.textContent = 'Send my answer and take over'; }
      };
    }
    async function cxBanner() {
      const ph = S.cur && S.cur.phone; if (!ph || !window.CXR) return; const st = await CXR.state(ph); if (!S.cur || S.cur.phone !== ph) return;
      const b = $('#wxCxB'); if (b) b.innerHTML = CXR.bannerHtml(st); const x = $('#wxMore'); if (x && st && st.case) { x.style.background = '#f3efff'; x.style.color = '#6d4fc2'; }
      // ⚠ open complaint, owned by the complaint team: the customer hears ONE voice — this box writes a 📝 note for the team instead (the chat stays here)
      S.cur.cxLock = false; const tx = $('#wxTx');   // the owner's rule: a salesperson can answer a complaint chat too
       if (tx) { tx.placeholder = S.cur.cxLock ? '📝 Note for the complaint team (the customer will not see it)' : 'Message'; tx.classList.toggle('cxl', S.cur.cxLock); }
    }
    // 🚩 one brain, staff side: a bad bot reply goes to the owner's Teach screen (note + screenshots + the last messages). Nothing changes until the owner approves it.
    function reportBad() {
      const sh = sheet('Report a bad reply'), shots = [], ph = S.cur.phone;
      const last = (S.cur.msgs || []).filter((m) => m.dir !== 'sys' && m.body).slice(-8).map((m) => (m.dir === 'in' ? 'Customer: ' : (m.who === 'bot' ? 'Bot: ' : 'Us: ')) + String(m.body).slice(0, 300)).join('\n');
      const draw = () => { sh.body.innerHTML = '<p style="margin:0 0 8px;font-size:13px;color:#667">Tell the owner what the bot (or the suggestion) did wrong and what it should do instead. The last messages of this chat are added for you.</p>'
        + '<textarea id="rpN" rows="4" style="width:100%;box-sizing:border-box;font:inherit;padding:8px;border:1px solid #d9dde3;border-radius:10px" placeholder="e.g. When the customer chose a chain, the bot sent the cart link. It should first send our community link."></textarea>'
        + '<div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin-top:8px"><label class="wx-btn gh" style="cursor:pointer">📷 Screenshots<input type="file" id="rpF" accept="image/*" multiple hidden></label>' + shots.map((x, i) => '<img src="data:' + x.mime + ';base64,' + x.data + '" alt="screenshot ' + (i + 1) + '" style="height:48px;border-radius:6px;border:1px solid #ddd">').join('') + '<span style="font-size:12px;color:#889">' + (shots.length ? shots.length + ' of 4' : 'optional') + '</span></div>'
        + '<div id="rpE"></div><button class="wx-btn" id="rpGo" style="width:100%;margin-top:10px">Send to the owner</button>';
        const keep = sh.body.dataset.note || ''; $('#rpN', sh.body).value = keep; $('#rpN', sh.body).oninput = (e) => { sh.body.dataset.note = e.target.value; };
        $('#rpF', sh.body).onchange = async (e) => { for (const f of [...e.target.files]) { if (shots.length >= 4) break; const x = await shrink(f); if (x) shots.push(x); } draw(); };
        $('#rpGo', sh.body).onclick = async function () { const note = $('#rpN', sh.body).value.trim(); if (!note && !shots.length) { $('#rpE', sh.body).innerHTML = '<div class="wx-banner y">Write what was wrong, or add a screenshot.</div>'; return; }
          this.disabled = true; this.textContent = 'Sending…';
          try { const r = await api.post('teach.report', { note, chat: last, phone: ph, images: shots }); sh.close(); toast(r.message || 'Sent to the owner.'); } catch (er) { $('#rpE', sh.body).innerHTML = '<div class="wx-banner y">' + esc(er.message) + '</div>'; this.disabled = false; this.textContent = 'Send to the owner'; } };
      };
      const shrink = (file) => new Promise((ok) => { if (!file || !/^image\//.test(file.type)) return ok(null); const fr = new FileReader(); fr.onload = () => { const im = new Image(); im.onload = () => { const k = Math.min(1, 1400 / Math.max(im.width, im.height)); const cv = document.createElement('canvas'); cv.width = Math.round(im.width * k); cv.height = Math.round(im.height * k); cv.getContext('2d').drawImage(im, 0, 0, cv.width, cv.height); ok({ mime: 'image/jpeg', data: cv.toDataURL('image/jpeg', 0.8).split(',')[1] }); }; im.onerror = () => ok(null); im.src = fr.result; }; fr.onerror = () => ok(null); fr.readAsDataURL(file); });
      draw();
    }
    function markComplaint() {
      if (!window.CXR) { toast('Complaints are not installed yet. Refresh the page.', true); return; }
      const c = S.cur.contact || {}; CXR.open({ phone: S.cur.phone, name: c.name || '', source: 'whatsapp', onDone: () => { cxBanner(); } });
    }
    // 🎤 a voice note this phone/browser cannot play (WhatsApp sends OGG-Opus; older iPhones/Safari refuse it): say so, and give Download + Open instead of a silent dead player
    function audioWatch(mid, u) {
      const w = $('[data-am="' + mid + '"]'); const a = w && w.querySelector('audio'); if (!a) return;
      const bad = () => { if (!w.isConnected || w.querySelector('.wx-adl')) return; clientErr('voice_play', 'cannot play ' + mid, (a.error && a.error.code) || ''); w.insertAdjacentHTML('beforeend', `<div class="wx-adl" style="font-size:12.5px;margin-top:4px">⚠ This device cannot play the voice note here. <a href="${u}" download="voice-note.ogg" target="_blank" rel="noopener">⬇ Download</a> · <a href="${u}" target="_blank" rel="noopener">Open</a> — or read the text below.</div>`); };
      a.addEventListener('error', bad); setTimeout(() => { if (a.readyState === 0 && !a.error && a.networkState === 3) bad(); }, 6000);
      const pr = a.play && a.play(); if (pr && pr.catch) pr.catch((e) => { if (e && e.name === 'NotSupportedError') bad(); });
    }
    async function transcribe(mid) {
      const box = $('[data-tm="' + mid + '"]'); if (!box) return; box.hidden = false; box.style.cssText = 'font-size:12.5px;color:var(--mut);margin-top:4px'; box.textContent = 'Reading the voice note…';
      try { const d = await api.post('wa.g_transcribe', { phone: S.cur.phone, media_id: mid }); box.style.color = 'var(--ink)'; box.textContent = '“' + d.text + '”'; } catch (e) { box.textContent = e.message; }
    }
    async function loadChat() {
      const phone = S.cur.phone;
      try {
        const d = await api.get('wa.chat', { phone, limit: 40 }); if (!S.cur || S.cur.phone !== phone) return; S.cur.contact = d.contact; try { const lf = $('#wxLife'), L = d.contact && d.contact.life; S.cur.life = L ? String(L.label || '') : ''; if (lf) lf.innerHTML = ''; readLines(); } catch (e) { } S.cur.msgs = d.messages; S.cur.moreOld = !!d.more; S.cur.last = Math.max(0, ...d.messages.map((m) => m.id)); S.cur.row = Object.assign({}, S.cur.row, { name: d.contact.name });
        const c = d.contact; $('#wxCn').innerHTML = esc(c.name || pretty(c.phone)) + ' ' + badgeOf(S.cur.row); $('#wxMs').innerHTML = msgsHtml(); scrollEnd(true); { const mb = $('#wxMs'); mb.onscroll = () => { if (mb.scrollTop < 60) loadOlder(); }; if (!mb.dataset.oldBound) { mb.dataset.oldBound = '1'; mb.addEventListener('click', (e) => { if (e.target.closest('#wxOld')) loadOlder(); }); } } 
        /* addEventListener: the tap handler of this box (voice note, document, retry) is its .onclick and must not be replaced */
        drawFoot(); loadSugg(false); loadInfo();
        autoMedia(S.cur.msgs);
      } catch (e) { toast(e.message, true); closeChat(); }
    }
    async function loadInfo() {
      const phone = S.cur && S.cur.phone; if (!phone) return;
      try { const d = await api.get('wa.g_customer', { phone }); if (!S.cur || S.cur.phone !== phone) return;   // another chat was opened meanwhile: never show this name in it S.cur.info = d; S.cur.row.badge = d.badge; const n = d.numbers || {}, bar = $('#wxNum'); if (bar && n.reply_from) { bar.hidden = false; bar.innerHTML = `📱 Reply from <b>${esc(n.reply_from)}</b>${n.earlier && n.earlier.length > 1 ? ' · also chatted on ' + n.earlier.filter((x) => x.label !== n.reply_from).map((x) => esc(x.label)).join(', ') : ''}${n.switch ? ' · <span class="go">try ' + esc(n.next_utility) + '</span>' : ''}`; }
        $('#wxCn').innerHTML = esc(d.name || pretty(d.phone)) + ' ' + badgeOf({ badge: d.badge }); $('#wxCs').textContent = [pretty(d.phone), d.orders_n ? d.orders_n + ' orders · ' + money(d.ltv) : 'no orders yet'].join(' · '); } catch (e) { }
    }
    async function pollChat() {
      if (!S.cur) return; const phone = S.cur.phone;
      try {
        const d = await api.get('wa.g_poll', { phone, after: S.cur.last }); if (!S.cur || S.cur.phone !== phone) return;
        const fresh = (d.messages || []).filter((m) => !S.cur.msgs.some((x) => x.id === m.id)); const had = S.cur.msgs.length;
        if (fresh.length) {   // only the new bubbles are added; a "sending…" bubble is swapped for the real one in place — no full redraw (that was the lag)
          const box = $('#wxMs'), lastOld = S.cur.msgs[S.cur.msgs.length - 1], add = fresh.slice(); let full = !box || (lastOld && dayLbl(lastOld.ts) !== dayLbl(fresh[0].ts)) || fresh.some((m) => m.number && lastOld && lastOld.number && m.number !== lastOld.number);
          const kept = [];
          for (const m of S.cur.msgs) {
            const i = m.tmp ? add.findIndex((f) => f.dir === 'out' && (f.body === m.body || (m.body && String(f.body || '').indexOf(m.body + '\n\nYour complaint number is ') === 0))) : -1;   /* the first reply on a complaint gets the ticket number added by the server: it is still the same message */ if (i < 0) { kept.push(m); continue; }
            const f = add.splice(i, 1)[0], el = box && box.querySelector('[data-id="' + m.id + '"]');
            if (el && !full) { el.outerHTML = bubble(f); kept.push(f); } else add.push(f);   // the sent copy takes the "sending…" bubble's place
          }
          S.cur.msgs = kept;
          fresh.forEach((f) => { if (!S.cur.msgs.includes(f)) S.cur.msgs.push(f); }); S.cur.last = Math.max(S.cur.last, ...fresh.map((m) => m.id));
          if (full) box.innerHTML = msgsHtml(); else add.forEach((f) => box.insertAdjacentHTML('beforeend', bubble(f))); scrollEnd(false); if (fresh.some((m) => m.dir === 'in')) { beepNew(); loadSugg(true); } }
        (d.status || []).forEach((u) => { const m = S.cur.msgs.find((x) => x.id === u.id); if (m && m.status !== u.status) { m.status = u.status; redrawBubble(m); } });   // ticks: only that bubble changes
        if (S.cur.contact.window_open !== d.window_open || (d.optout != null && !!S.cur.contact.optout !== !!d.optout)) { S.cur.contact.window_open = d.window_open; if (d.optout != null) S.cur.contact.optout = !!d.optout; drawFoot(); }   // STOP while the chat is open locks the box at once
        autoMedia(fresh);
      } catch (e) {
        if (/assigned to someone else|not found/i.test(e.message || '') && S.cur && S.cur.phone === phone && !S.cur.lost) {   // a colleague took this chat (late-reply pick-up / transfer): say so, stop typing into it
          S.cur.lost = true; const f = $('#wxFoot'); if (f) f.innerHTML = '<div class="wx-banner y" style="margin:8px">🔒 <span id="wxLostWho">This chat was given to a colleague.</span> You can no longer reply here. <button class="wx-btn gh" id="wxLostBk" style="margin-left:6px">Back to chats</button></div>';
          { const ms = $('#wxMs'); if (ms && !$('#wxLostTop')) { const tp = document.createElement('div'); tp.id = 'wxLostTop'; tp.className = 'wx-banner y'; tp.style.cssText = 'margin:6px 8px;font-weight:700;position:sticky;top:0;z-index:5'; tp.textContent = '🔔 This chat was taken over by a colleague.'; ms.parentNode.insertBefore(tp, ms); }   // 🔔 a popup at the top of THIS chat: who took it
            api.get('wa.notices').then((d) => { const n = ((d && d.notices) || []).find((x) => x.phone === phone); if (n) { const w = $('#wxLostWho'), tp = $('#wxLostTop'); if (w) w.textContent = n.by + ' took over this chat.'; if (tp) tp.textContent = '🔔 ' + n.by + ' took over this chat.'; } }).catch(() => { }); }
          const bk = $('#wxLostBk'); if (bk) bk.onclick = () => { if (history.state && history.state.wxChat) history.back(); else closeChat(); }; toast('This chat was given to a colleague.', true); loadList(true);
        }
      }
    }
    function pushChatState(ph) {
      try { ph = ph || S.pushAfter; S.pushAfter = null; if (ph && S.cur && S.cur.phone === ph && !(history.state && history.state.wxChat)) history.pushState({ wxChat: ph }, ''); } catch (e) { }
    }
    function closeChat() { if (S.botT) { clearInterval(S.botT); S.botT = 0; } stopRec(true); suggStop(); const phone = S.cur && S.cur.phone; S.cur = null; markSel(); const v = $('.wx-chat'); if (v) v.remove(); loadList(true); if (S.tab === 'history') drawHistory(false); if (S.tab === 'queries' && S.qView && S.qView.refresh) S.qView.refresh(); }

    // ---- Claude's suggestion (written before you open the chat)
    const QK_T = [   // what the customer asked → which quick replies (by their TITLE) fit
      ['greet', /^(?:hi+|hello+|hey+|hlo|helo|namaste|namaskar|good\s*(?:morning|afternoon|evening|night)|gm|jsk|jai\s*shri\s*krishna|kem\s*cho|sir|mam|madam|bhai|team|there|all|everyone|[^\p{L}\p{N}]+)+$/iu, /\bhi\b|hello|hey|greet|welcome|namaste|morning|afternoon|evening/i, /\bhi\b|hello|hey|greet|welcome/i],
      ['price', /price|rate\b|kitna|kimat|keemat|cost|how much|bhav|mrp|₹|\brs\.?\s?\d|amount/i, /price|rate|cost|kimat/i],
      ['discount', /discount|offer|deal|cheap|kam kar|best price|\boff\b/i, /discount|offer|deal/i],
      ['cod', /\bcod\b|cash\s*on/i, /cod|cash/i],
      ['delivery', /deliver|shipping|\bship\b|courier|dispatch|kab tak|kitne din|how many days|track|pincode|pin code/i, /deliver|ship|dispatch|track|courier/i],
      ['original', /original|\breal\b|fake|authentic|genuine|duplicate|\bcopy\b|\boil\b|long.?last|lasting|quality/i, /original|authentic|genuine|oil|quality|lasting/i],
      ['pay', /payment|\bpay\b|upi|gpay|google pay|phonepe|paytm|\blink\b|order karna|confirm|\bbook\b|\bbuy\b|\bqr\b/i, /pay|link|upi|order|confirm/i],
      ['photo', /photo|\bpic\b|image|video|picture|dikhao|show me/i, /photo|pic|image|video/i],
      ['return', /return|exchange|refund|damage|broken|wrong|leak|replace/i, /return|refund|exchange|damage|replace/i],
      ['store', /address|location|\bstore\b|\bshop\b|visit|where are you|kahan|\bkaha\b|vesu/i, /address|location|store|shop|visit/i],
    ];
    const QK_G = [[/morning|\bgm\b/i, /morning/i], [/afternoon/i, /afternoon/i], [/evening|night/i, /evening|night/i], [/namaste|namaskar|jsk|jai\s*shri/i, /namaste|namaskar/i]];
    // up to 3 quick replies that fit the customer's last message (instant — no AI)
    function qkMatch(msg, list) {
      msg = String(msg || '').trim(); if (!msg || !list || !list.length) return []; const out = [], add = (x) => { if (x && out.indexOf(x) < 0) out.push(x); };
      for (const [k, re, tre, gre] of QK_T) {
        if (!re.test(msg) || (k === 'greet' && msg.length > 40)) continue;
        let hit = list.filter((x) => tre.test(x.title || ''));
        if (k === 'greet') { const sp = QK_G.find(([mre]) => mre.test(msg)); hit = sp ? hit.filter((x) => sp[1].test(x.title)).concat(hit.filter((x) => gre.test(x.title) && !sp[1].test(x.title) && !/morning|afternoon|evening|night|namaste/i.test(x.title))) : hit.filter((x) => gre.test(x.title) && !/morning|afternoon|evening|night|namaste/i.test(x.title)); }
        hit.slice(0, k === 'greet' ? 2 : 1).forEach(add); if (out.length >= 3) break;
      }
      return out.slice(0, 3);
    }
    async function drawQk() {
      const q = $('#wxQk'); if (!q || !S.cur) return; const phone = S.cur.phone, c = S.cur.contact, last = S.cur.msgs.filter((m) => m.dir !== 'sys').slice(-1)[0];
      if (!c.window_open || c.optout || !last || last.dir !== 'in' || !last.body) { q.hidden = true; return; }
      if (!S.quick) { try { S.quick = (await api.get('wa.quick_list')).items || []; } catch (e) { S.quick = []; } }
      if (!S.cur || S.cur.phone !== phone) return; let hit = qkMatch(last.body, S.quick); const t = $('#wxTx');
      if (!hit.length) { const rk = ((S.chats || []).find((y) => y.phone === phone) || S.cur.row || {}).read, RQ = { pay: /pay|link|upi|order|confirm/i, addr: /address|confirm|order|deliver/i, neg: /discount|offer|price|sample|best/i, think: /think|follow|time|wait|ok/i, ask: /price|best|available|photo|list|recommend/i }[rk && rk.k]; if (RQ) hit = S.quick.filter((x) => RQ.test(x.title || '')).slice(0, 3); }
      { const OFF = /shower|\bgel\b|body\s*wash|wax|candle|solid|roll[- ]?on|10 ?ml|\bmini\b/i, lb = String(last.body || ''); hit = hit.filter((x) => !OFF.test(x.title || '') || OFF.test(lb)); }   // owner rule: no shower gel / wax / solid perfume chips while perfumes are talked about, unless the customer asks
      if (!hit.length || (t && t.value.trim())) { q.hidden = true; return; }
      const fn = first(c.name); q.hidden = false; q.innerHTML = '<span>⚡</span>' + hit.map((x, i) => `<button data-i="${i}">${esc(x.title)}</button>`).join('');
      q.onclick = (e) => { const b = e.target.closest('button'); if (!b) return; const x = hit[+b.dataset.i], tx = $('#wxTx'); if (!x || !tx) return; suggStop(); if (S.cur.sg) S.auDone[S.cur.phone + ':' + S.cur.sg.li] = 1; tx.value = x.body.replace(/\{name\}/gi, fn).replace(/\s+([!,.])/g, '$1').replace(/  +/g, ' '); autoGrow(tx); swapSend(); tx.focus(); q.hidden = true; if (S.cur.sg) { suggDraw(); } };
    }
    // Claude has already written the reply when the message arrived. A thin green line runs for the team's countdown (20 s); at zero it goes by itself — unless ✕ (cancel) or typing stops it.
    S.auDone = S.auDone || {};
    function suggStop() { const g = S.cur && S.cur.sg; if (g) { clearTimeout(g.tm); clearInterval(g.iv); g.counting = false; } }
    function suggDraw() {
      const box = $('#wxSug'), g = S.cur && S.cur.sg; if (!box) return; if (!g) { box.innerHTML = ''; drawPp(); return; } const n = g.counting;
      box.innerHTML = `<div class="wx-sug">${n ? `<i class="bar"><u style="animation-duration:${g.secs}s;animation-delay:-${Math.max(0, (Date.now() - g.t0) / 1000).toFixed(2)}s"></u></i>` : ''}<div class="r"><span class="ic">✨</span><span class="t" id="wxSgT">${esc(g.text)}</span>${g.call ? '<em title="Better to call">📞</em>' : ''}<button id="wxSgS">${n ? `<b id="wxSgN">${g.secs}</b>s · ` : ''}Send</button><button class="x" id="wxSgX" aria-label="${n ? 'Cancel' : 'Dismiss'}">✕</button></div></div>`;
      $('#wxSgS').onclick = () => { suggStop(); const t = g.text, pr = g.prod; S.cur.sg = null; box.innerHTML = ''; sendText(t, pr); };
      $('#wxSgT').onclick = () => { suggStop(); S.auDone[S.cur.phone + ':' + g.li] = 1; const t = $('#wxTx'); S.cur.armed = g.prod && g.prod.length ? { text: g.text, prod: g.prod } : null; S.cur.sg = null; box.innerHTML = ''; drawPp(); if (t) { t.value = g.text; autoGrow(t); t.focus(); swapSend(); } };
      $('#wxSgX').onclick = () => { if (n) { suggStop(); S.auDone[S.cur.phone + ':' + g.li] = 1; suggDraw(); } else { S.cur.sg = null; box.innerHTML = ''; drawPp(); } };
      if (n) { g.iv = setInterval(() => { const el = $('#wxSgN'); if (el) el.textContent = Math.max(0, Math.ceil(g.secs - (Date.now() - g.t0) / 1000)); }, 250); }
      drawPp();
    }
    async function suggAuto(g) {
      if (!S.cur || S.cur.sg !== g || !g.counting) return; const phone = S.cur.phone; clearInterval(g.iv); g.counting = false;
      const t = $('#wxTx'); if (document.hidden || document.querySelector('.wx-sh') || (t && t.value.trim())) { suggDraw(); return; }   // nobody is looking / something else is open / they are typing: never send behind their back
      try { await pollChat(); } catch (e) { }   // last look before it goes
      if (!S.cur || S.cur.phone !== phone || S.cur.sg !== g) return;
      const last = S.cur.msgs.filter((m) => m.dir !== 'sys' && !m.tmp).slice(-1)[0]; const t2 = $('#wxTx');
      if (!last || last.dir !== 'in' || last.id !== g.li || (t2 && t2.value.trim())) { suggDraw(); return; }
      S.auDone[phone + ':' + g.li] = 1; const pr = g.prod; S.cur.sg = null; $('#wxSug').innerHTML = ''; sendText(g.text, pr, true);
    }
    async function loadSugg(force) {
      const box = $('#wxSug'); if (!box || !S.cur) return; if (FBM) { box.innerHTML = ''; return; }      // Feedback: no suggestion is written (and no AI call is made) const phone = S.cur.phone; const c = S.cur.contact; const last = S.cur.msgs.filter((m) => m.dir !== 'sys').slice(-1)[0];
      suggStop(); S.cur.sg = null; S.cur.armed = null; drawPp(); drawQk(); pcDraw();
      const afterBot = !!last && last.dir === 'out' && last.who === 'bot';   // 🤖 the bot answered first: the person still gets a suggestion for the NEXT step
      if (!c.window_open || c.optout || !last || (last.dir !== 'in' && !afterBot)) { box.innerHTML = ''; return; }
      if (S.cur.sugg === undefined || force) box.innerHTML = '<div class="wx-sug"><div class="r"><span class="ic">✨</span><span class="t ld">Writing a reply…</span></div></div>';
      try {
        // ⚡ the attached perfume photos are looked up WHILE the reply is being written (they were looked up after it, which held the finished reply back for up to 1.2 s)
        const prodP = (async () => { try { await new Promise((ok) => prodReady(ok)); if (window.WaProd) return await WaProd.attached(phone); } catch (e) { } return null; })();
        const d = await api.get('wa.g_sugg', afterBot ? { phone, make: 1, after_bot: 1 } : { phone, make: 1 }); if (!S.cur || S.cur.phone !== phone) return; S.cur.sugg = d.sugg;
        const nowLast = S.cur.msgs.filter((m) => m.dir !== 'sys' && !m.tmp).slice(-1)[0]; if (!nowLast || (nowLast.dir !== 'in' && !afterBot) || nowLast.id !== last.id) return;   // the customer wrote again meanwhile: the newer call draws
        if (!d.sugg) { box.innerHTML = ''; return; }
        let prod = [], flag = ''; try { const a = await Promise.race([prodP, new Promise((z) => setTimeout(() => z(null), 250))]); if (a) { prod = a.items || a.products || []; flag = a.flag || ''; } } catch (e) { }   // the photos are known before the countdown starts, so it never jumps
        if (!S.cur || S.cur.phone !== phone) return; const nl2 = S.cur.msgs.filter((m) => m.dir !== 'sys' && !m.tmp).slice(-1)[0]; if (!nl2 || (nl2.dir !== 'in' && !afterBot) || nl2.id !== last.id) return;
        const au = d.auto || {}, secs = Math.max(5, Math.min(60, +au.secs || 20)), t = $('#wxTx');
        const go = !afterBot && !!au.on && !d.sugg.call_now && !d.hot && !document.hidden && !S.auDone[phone + ':' + last.id] && !(t && t.value.trim()) && !c.hot;
        const g = S.cur.sg = { text: d.sugg.text, li: last.id, secs, call: !!d.sugg.call_now, counting: go, t0: Date.now(), prod, flag };
        suggDraw(); if (go) g.tm = setTimeout(() => suggAuto(g), secs * 1000);
        scrollEnd(false);
      } catch (e) { box.innerHTML = ''; }
    }
    document.addEventListener('visibilitychange', () => { if (document.hidden && S.cur && S.cur.sg && S.cur.sg.counting) { suggStop(); suggDraw(); } });

    // ---- 🧴 products: "Find a perfume" + the photos that follow a prepared reply (wa_prod.php / wa_prod_ui.js)
    let prodLd = null;
    function prodReady(cb) {
      if (window.WaProd) return cb(); if (prodLd) { prodLd.push(cb); return; } prodLd = [cb];
      const sc = document.createElement('script'); sc.src = 'assets/js/wa_prod_ui.js?v=pr4';
      sc.onload = () => { const q = prodLd || []; prodLd = null; q.forEach((f) => f()); }; sc.onerror = () => { const q = prodLd || []; prodLd = null; q.forEach((f) => f()); }; document.head.appendChild(sc);
    }
    function drawPp() {
      const el = $('#wxPp'); if (!el) return; const g = S.cur && S.cur.sg, list = g ? g.prod : (S.cur && S.cur.armed ? S.cur.armed.prod : null), flag = g ? g.flag : '';
      if (!window.WaProd || (!(list && list.length) && !flag)) { el.innerHTML = ''; return; }
      el.innerHTML = (flag ? '<div class="wpr-pt warn">⚠ ' + esc(flag) + '</div>' : '') + (list && list.length ? '<div class="wpr-pt">📷 ' + list.length + (list.length > 1 ? ' photos follow' : ' photo follows') + ' the text · ✕ takes one off</div><div class="wpr-pend">' + WaProd.pendHtml(list) + '</div>' : '');
      el.onclick = (e) => { const b = e.target.closest('[data-rm]'); if (!b || !list) return; list.splice(+b.dataset.rm, 1); drawPp(); };
    }
    // ---- customer journey (wa_seg.php / wa_seg_ui.js)
    let segLd = null;
    function segReady(cb) {
      if (window.WaSeg) return cb(); if (segLd) { segLd.push(cb); return; } segLd = [cb];
      const sc = document.createElement('script'); sc.src = 'assets/js/wa_seg_ui.js?v=4';
      sc.onload = () => { const q = segLd || []; segLd = null; q.forEach((f) => f()); }; sc.onerror = () => { const q = segLd || []; segLd = null; q.forEach((f) => f()); }; document.head.appendChild(sc);
    }
    function openJourney() {
      if (!S.cur) return; const c = S.cur.contact || {}, p = c.phone || S.cur.phone, nm = (c.name || (S.cur.row && S.cur.row.name) || '').trim() || pretty(p);
      segReady(() => { if (!window.WaSeg) { toast('Could not open the journey. Refresh the page.', true); return; } WaSeg.open({ phone: p, name: nm }); });
    }
    // ---- 🛒 chain + perfume cart (wch.php / wch_ui.js): lazy-loaded the first time the entry is used
    let chLd = null;
    function chReady(cb) {
      if (window.WaCart) return cb(); if (chLd) { chLd.push(cb); return; } chLd = [cb];
      const sc = document.createElement('script'); sc.src = 'assets/js/wch_ui.js?v=ch11';
      sc.onload = () => { const q = chLd || []; chLd = null; q.forEach((f) => f()); }; sc.onerror = () => { const q = chLd || []; chLd = null; q.forEach((f) => f()); }; document.head.appendChild(sc);
    }
    // ---- 🧾 manual order (wmo.php / wmo_ui.js): QR / UPI payment first, the customer fills the address on a link
    let moLd = null;
    function moReady(cb) {
      if (window.WaManual) return cb(); if (moLd) { moLd.push(cb); return; } moLd = [cb];
      const sc = document.createElement('script'); sc.src = 'assets/js/wmo_ui.js?v=16';
      sc.onload = () => { const q = moLd || []; moLd = null; q.forEach((f) => f()); }; sc.onerror = () => { const q = moLd || []; moLd = null; q.forEach((f) => f()); }; document.head.appendChild(sc);
    }
    // ---- 🛒 website order (wso.php / wso_ui.js): the website's Create order + payment link, sent in the chat
    let wsLd = null;
    function wsReady(cb) {
      if (window.WaWebOrder) return cb(); if (wsLd) { wsLd.push(cb); return; } wsLd = [cb];
      const sc = document.createElement('script'); sc.src = 'assets/js/wso_ui.js?v=4';
      sc.onload = () => { const q = wsLd || []; wsLd = null; q.forEach((f) => f()); }; sc.onerror = () => { const q = wsLd || []; wsLd = null; q.forEach((f) => f()); }; document.head.appendChild(sc);
    }
    function openWeb() {
      if (!S.cur) return; const c = S.cur.contact || {}, p = c.phone || S.cur.phone, nm = (c.name || (S.cur.row && S.cur.row.name) || '').trim() || pretty(p);
      wsReady(() => { if (!window.WaWebOrder) { toast('Could not open the website order. Refresh the page.', true); return; } WaWebOrder.open({ phone: p, name: nm, api, onDone: () => { try { pollChat(); } catch (e) { } } }); });
    }
    function openManual() {
      if (!S.cur) return; const c = S.cur.contact || {}, p = c.phone || S.cur.phone, nm = (c.name || (S.cur.row && S.cur.row.name) || '').trim() || pretty(p);
      moReady(() => { if (!window.WaManual) { toast('Could not open the manual order. Refresh the page.', true); return; } WaManual.open({ phone: p, name: nm, api, onDone: () => { try { pollChat(); } catch (e) { } } }); });
    }
    function addonModal(title, body, btns) {   // a pop-up the salesperson cannot ignore (owner, 21 Nov: "the add-on must go before the link - a pop-up")
      const old = document.getElementById('wxAdM'); if (old) old.remove();
      const d = document.createElement('div'); d.id = 'wxAdM'; d.style.cssText = 'position:fixed;inset:0;z-index:99999;background:rgba(0,0,0,.55);display:flex;align-items:center;justify-content:center;padding:18px';
      d.innerHTML = `<div style="background:#fff;color:#111827;border-radius:16px;max-width:380px;width:100%;padding:18px 16px;box-shadow:0 10px 40px rgba(0,0,0,.35);font:inherit"><div style="font-size:17px;font-weight:800;margin-bottom:8px">${title}</div><div style="font-size:14px;line-height:1.5;margin-bottom:14px;white-space:pre-line">${body}</div><div style="display:flex;flex-direction:column;gap:8px">${btns.map((x, i) => `<button type="button" data-i="${i}" style="border:0;border-radius:12px;padding:12px;font:inherit;font-weight:800;font-size:15px;cursor:pointer;${x.primary ? 'background:#128c4a;color:#fff' : 'background:#eef2f7;color:#334155'}">${x.t}</button>`).join('')}</div></div>`;
      document.body.appendChild(d); d.querySelectorAll('button').forEach((bt) => { bt.onclick = () => { d.remove(); const f = btns[+bt.dataset.i].f; if (f) f(); }; });
    }
    function addonPrompt(p0, a, thenCart) {   // 🧩 the compact pop-up (owner 22 Nov): the ready add-on messages in 3 styles + ✏️ Edit (names, words, prices); still compulsory, no Cancel; what was changed is recorded (learning)
      const send = (p) => { api.post('wa.g_addon_offer', { phone: p0, opt: p.opt, text: p.edited ? p.text : '', p1: p.p1, p2: p.p2 }).then((r) => { toast(r.message || 'Done', !r.ok); if (!r.ok) { if (thenCart) openCart2(); } }).catch((e) => { toast(e.message, true); if (thenCart) openCart2(); }); };
      if (!(a.options || []).length || !window.waAddonPop) { addonModal('➕ Add-on offer', 'Continue to the link.', [{ t: 'Continue', f: () => { if (thenCart) openCart2(); } }]); return; }   // only when the system has no message to offer (or the script did not load), so nobody is ever stuck
      window.waAddonPop({ options: a.options, p1: a.p1, p2: a.p2, tot: a.tot, ml: a.ml, onSend: send });
    }
    function openCart() {   // 🧩 the add-on offer goes first and is COMPULSORY (owner, 21 Nov): before the payment link the customer is offered 1 or 2 more bottles — the pop-up cannot be skipped
      if (!S.cur) return; const c0 = S.cur.contact || {}, p0 = c0.phone || S.cur.phone;
      api.post('wa.g_addon_check', { phone: p0 }).then((a) => {
        if (a && a.can_offer) { addonPrompt(p0, a, true); return; }
        if (a && a.state === 'offered') { const lm = Math.max(1, Math.ceil((a.left || 0) / 60)); const btns = [{ t: 'OK — I will wait for his answer', primary: true }]; if ((a.left || 0) < 180) btns.push({ t: 'He is not answering — make the link', f: () => openCart2() }); addonModal('⏳ Add-on offer is with the customer', 'He has not answered yet (about ' + lm + ' min left). Make the link after his answer — the total changes if he accepts.', btns); return; }
        if (a && a.state === 'accepted') { addonModal('✅ Add-on accepted', a.n + ' extra bottle(s), Rs ' + a.amount + ' — put it in the cart before you make the link. You earn a fixed 6% on it.', [{ t: 'Open the cart', primary: true, f: () => openCart2() }]); return; }
        openCart2();
      }).catch(() => openCart2());
    }
    function openCart2() {
      if (!S.cur) return; const c = S.cur.contact || {}, p = c.phone || S.cur.phone, nm = (c.name || (S.cur.row && S.cur.row.name) || '').trim() || pretty(p);
      chReady(() => { if (!window.WaCart) { toast('Could not open the cart. Refresh the page.', true); return; } WaCart.open({ phone: p, name: nm, api, onChange: () => { try { pollChat(); } catch (e) { } } }); });
    }
    // ---- 📦 live orders of this customer (wa_orders.php / wa_ord_ui.js)
    let ordLd = null;
    function ordReady(cb) {
      if (window.WaOrd) return cb(); if (ordLd) { ordLd.push(cb); return; } ordLd = [cb];
      const sc = document.createElement('script'); sc.src = 'assets/js/wa_ord_ui.js?v=28';
      sc.onload = () => { const q = ordLd || []; ordLd = null; q.forEach((f) => f()); }; sc.onerror = () => { const q = ordLd || []; ordLd = null; q.forEach((f) => f()); }; document.head.appendChild(sc);
    }
    // the little "📦 3 orders · ₹4,200" pill under the phone number; tap = the customer's order card (copy of the Dispatch tracking data)
    function orderPill() {
      const el = $('#wxOs'); if (!el || !S.cur) return; const c = S.cur.contact || {}, p = c.phone || S.cur.phone, nm = (c.name || '').trim();
      ordReady(() => { if (window.WaOrd && $('#wxOs') === el) WaOrd.badge(el, { phone: p, name: nm, onChange: () => { try { pollChat(); } catch (e) { } } }); });
    }
    function openOrders() {
      if (!S.cur) return; const c = S.cur.contact || {}, p = c.phone || S.cur.phone, nm = (c.name || (S.cur.row && S.cur.row.name) || '').trim() || pretty(p);
      ordReady(() => { if (!window.WaOrd) { toast('Could not open orders. Refresh the page.', true); return; } WaOrd.open({ phone: p, name: nm, onChange: () => { pollChat(); } }); });
    }
    function openFind() {
      if (!S.cur) return; const c = S.cur.contact;
      prodReady(() => { if (!window.WaProd) { toast('Could not open the perfume list. Refresh the page.', true); return; } WaProd.open({ phone: c.phone, name: (c.name || '').trim() || pretty(c.phone), canSend: !!c.window_open && !c.optout, whyNot: 'The 24-hour window is closed, so a photo cannot be sent now.', onSent: () => { pollChat(); } }); });
    }


    // 👁 The price chart is only SHOWN to the salesperson — it is never sent to a customer (owner's rule). One shared viewer.
    function pcView(v) {
      const o = document.createElement('div'); o.style.cssText = 'position:fixed;inset:0;z-index:99999;background:rgba(0,0,0,.82);display:flex;flex-direction:column;align-items:center;justify-content:flex-start;padding:14px;overflow:auto';
      o.innerHTML = '<div style="color:#fff;font-weight:800;font-size:15px;margin-bottom:6px;text-align:center">👁 Price chart · ' + esc(v.level || '') + '</div><div style="background:#fff3cd;color:#7a4b00;border-radius:10px;padding:7px 12px;font-size:13px;font-weight:700;margin-bottom:10px;max-width:520px;text-align:center">Only you can see this. It is NOT sent to the customer.</div><img alt="Price chart" style="max-width:100%;max-height:78vh;border-radius:10px;background:#fff" src="' + esc(v.url) + '"><button type="button" style="margin-top:12px;min-height:42px;padding:0 26px;border:0;border-radius:999px;background:#fff;font-weight:800;font-size:15px;cursor:pointer">Close</button>';
      o.onclick = (e) => { if (e.target === o || e.target.tagName === 'BUTTON') o.remove(); }; document.body.appendChild(o);
    }
    // 💰 Price chart chip: always one small button above the box; it lights up ("asked for the price") when the customer's last message asks for prices. One tap sends the chart at this chat's price level.
    const PC_RE = /price ?list|pricelist|price ?chart|rate ?card|rate ?list|all prices|sabke rate|sab ke rate|rate bhejo|price bhejo|catalog|brochure|ભાવ|પ્રાઇસ|પ્રાઈસ|કિંમત|भाव|प्राइस|रेट|\bprices?\b|\brates?\b|kimat|bhav|kitne ka|kitna|how much|cost/i;
    const pcLv = {};
    async function pcDraw() {
      const box = document.getElementById('wxPc'); if (!box || !S.cur) return; const phone = S.cur.phone, last = S.cur.msgs.filter((m) => m.dir !== 'sys' && !m.tmp).slice(-1)[0];
      if (!S.cur.contact.window_open && !S.cur.contact.optout && !S.cur.peek && !S.cur.watch) { box.innerHTML = ''; return; }
      const asks = !!last && last.dir === 'in' && !!last.body && PC_RE.test(String(last.body));
      let lv = pcLv[phone]; if (!lv || Date.now() - lv.at > 20000) { try { const v = await api.post('wa.price_photo', { phone, preview: true }); lv = pcLv[phone] = { at: Date.now(), level: v.level, why: v.why }; } catch (e) { lv = pcLv[phone] = { at: Date.now(), level: '', why: e.message || '', bad: true }; } }
      if (!S.cur || S.cur.phone !== phone) return; const b = document.getElementById('wxPc'); if (!b) return;
      if (lv.bad) { b.innerHTML = ''; return; }
      if (!document.getElementById('pcStyle')) { const st = document.createElement('style'); st.id = 'pcStyle'; st.textContent = '.pc-row{display:flex;align-items:center;gap:8px;padding:4px 10px}.pc-row button{border:1px solid #cfd8dc;background:#fff;color:#0f6e7e;border-radius:999px;min-height:32px;padding:0 12px;font-size:12.5px;font-weight:700;cursor:pointer;max-width:100%}.pc-row.hot{background:#ecfdf5}.pc-row.hot button{background:#00a884;color:#fff;border-color:#00a884;min-height:36px}.pc-row span{font-size:12px;color:#065f46;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.pc-row button[disabled]{opacity:.6}@media (prefers-color-scheme:dark){.pc-row button{background:#1f2c34;color:#7fd1e0;border-color:#2a3942}.pc-row.hot{background:#0b2a22}.pc-row span{color:#8fe3c3}}'; document.head.appendChild(st); }
      b.innerHTML = '<div class="pc-row' + (asks ? ' hot' : '') + '"><button type="button" id="wxPcB" title="' + esc(lv.why) + '">👁 View price chart · ' + esc(lv.level) + '</button>' + (asks ? '<span>They asked for the price — view only, not sent</span>' : '') + '</div>';
      document.getElementById('wxPcB').onclick = async function () { this.disabled = true; try { pcView(await api.post('wa.price_photo', { phone, preview: true })); } catch (e) { toast(e.message, true); } this.disabled = false; };
    }

    // ---- footer: composer or the 24-hour lock
    function drawFoot() {
      const f = $('#wxFoot'); if (!f) return; const c = S.cur.contact; const off = c.optout || !c.window_open;
      if (S.cur.peek === 'tag') { f.innerHTML = '<div style="padding:12px 14px calc(14px + env(safe-area-inset-bottom));text-align:center;color:#92400e;background:#fffbeb;font-weight:700">👀 Read only — this chat is with someone else now</div>'; return; }
      if (S.cur.peek) { f.innerHTML = '<div style="padding:10px 12px calc(12px + env(safe-area-inset-bottom))"><button class="wx-btn" id="wxPk" style="width:100%;min-height:52px;font-size:17px;font-weight:800;border-radius:99px;background:#00a884;color:#fff;border:0">✋ Take over this chat</button></div>'; $('#wxPk').onclick = takeReq; return; }
      if (S.cur.watch) { f.innerHTML = '<div class="wx-lock"><span>👀 You are watching a colleague’s chat. Take over to reply.</span>' + (S.cur.row.heat === 'cx' ? '' : '<button class="wx-btn" id="wxTo2">🔄 Take over</button>') + '</div>'; const t2 = $('#wxTo2'); if (t2) t2.onclick = takeOver; return; }
      if (c.optout) { f.innerHTML = '<div class="wx-lock"><span>🚫 This customer opted out. Do not message them.</span></div>'; return; }
      if (off) { f.innerHTML = '<div class="wx-lock"><span>🔒 24 hours passed since their last message. Only a pre-made message can go now.</span><button class="wx-btn" id="wxTp">Pre-made</button></div>'; $('#wxTp').onclick = openTemplates; return; }
      if (f.querySelector('#wxTx')) return;
      f.innerHTML = `<div class="wx-tools"><button class="wx-tl" id="wxOrd" title="Order: send the customer a checkout link (ready cart, the gift offer, prepaid or COD)" style="background:#00a884;color:#fff;border-radius:12px">🛍️<small style="color:#fff">Order</small></button><button class="wx-tl" id="wxAt" title="Send a photo, video or document">📎<small>Attach</small></button><button class="wx-tl" id="wxPf" title="Find a perfume and send its photo">🧴<small>Perfume</small></button><button class="wx-tl" id="wxOr" title="Orders of this customer">📦<small>Orders</small></button><button class="wx-tl" id="wxOd" title="Order completed: one thank-you, then no automatic messages today and tomorrow">✅<small>Order done</small></button><button class="wx-tl" id="wxLs" title="Send a ready perfume list">🗒️<small>Lists</small></button><button class="wx-tl" id="wxCxR" title="Claude's suggested reply and the complaint pre-made messages — pick one, edit, send">✨<small>Replies ▾</small></button></div><div class="wx-bar"><div class="wx-tw"><textarea id="wxTx" rows="1" placeholder="Message"></textarea><button type="button" class="wx-qrb" id="wxQr" aria-label="Quick replies" title="Quick replies">⚡</button></div><button class="wx-ic" id="wxMic" aria-label="Voice note">🎤</button><button class="wx-ic snd" id="wxGo" aria-label="Send" hidden>➤</button></div>`;
      const t = $('#wxTx'); t.oninput = () => { typingPing(); autoGrow(t); swapSend(); slashW(t); { const qk = $('#wxQk'); if (qk && t.value.trim()) qk.hidden = true; } if (S.cur && S.cur.sg && S.cur.sg.counting) { suggStop(); S.auDone[S.cur.phone + ':' + S.cur.sg.li] = 1; suggDraw(); } }; $('#wxAt').onclick = openAttach; $('#wxPf').onclick = openFind; $('#wxOr').onclick = openOrders; $('#wxOd').onclick = markDone; $('#wxOrd').onclick = openWeb; $('#wxLs').onclick = openLists; { const cr = $('#wxCxR'); if (cr) cr.onclick = openCxReplies; } $('#wxMic').onclick = startRec; $('#wxGo').onclick = () => { const v = t.value.trim(); if (v) { const ar = S.cur && S.cur.armed; const pr = ar && v.slice(0, 8).toLowerCase() === ar.text.slice(0, 8).toLowerCase() ? ar.prod : null; if (S.cur) S.cur.armed = null; t.value = ''; autoGrow(t); swapSend(); sendText(v, pr); } };
      t.onkeydown = (e) => { if (e.key === 'Enter' && !e.shiftKey && !('ontouchstart' in window)) { e.preventDefault(); $('#wxGo').click(); } };
      { const qr = $('#wxQr'); if (qr) qr.onclick = openQuick; }
    }
    // ✨ Replies (complaint ticket): Claude's suggested reply + the complaint team's pre-made messages in ONE list — tap one, it goes into the box, edit, send
    async function openCxReplies() {
      if (!CXID) return; const sh = sheet('✨ Replies'); sh.body.innerHTML = '<input class="wx-in" id="wxCrQ" placeholder="Search the pre-made messages" style="width:100%;box-sizing:border-box;margin-bottom:8px"><div id="wxCrL"><div class="wx-sk"></div></div>';
      let sug = null, quick = [];
      const put = (txt) => { const t = $('#wxTx'); if (!t) return; t.value = (t.value.trim() ? t.value.trim() + '\n' : '') + txt; autoGrow(t); swapSend(); sh.close(); setTimeout(() => { t.focus(); try { t.setSelectionRange(t.value.length, t.value.length); } catch (e) { } }, 60); };
      const draw = () => { const q = ($('#wxCrQ', sh.el) || {}).value ? $('#wxCrQ', sh.el).value.trim().toLowerCase() : ''; const L = quick.filter((x) => !q || (String(x.title) + ' ' + String(x.text)).toLowerCase().includes(q));
        $('#wxCrL', sh.el).innerHTML = (sug && sug.text && !q ? '<div class="wx-h" style="padding:4px 2px">✨ Claude suggests</div><div class="wx-row" data-s="1" style="cursor:pointer;border:1px solid #e9d5ff;background:#faf5ff;border-radius:12px;padding:10px 12px;margin-bottom:6px;white-space:pre-wrap">' + esc(sug.text) + '</div><button type="button" class="wx-btn gh" id="wxCrRe" style="margin-bottom:10px">↻ Another suggestion</button>' : (!q && sug === null ? '<div class="wx-sub" style="padding:4px 2px 10px">✨ Claude is reading the chat…</div>' : ''))
          + '<div class="wx-h" style="padding:4px 2px">📋 Pre-made messages</div>' + (L.length ? L.map((x, i) => '<div class="wx-row" data-q="' + quick.indexOf(x) + '" style="cursor:pointer;border:1px solid var(--line,#e9edef);border-radius:12px;padding:10px 12px;margin-bottom:6px;display:block"><b style="display:block">' + esc(x.title) + '</b><span style="white-space:pre-wrap;color:#54656f;font-size:13px">' + esc(String(x.text).slice(0, 220)) + '</span></div>').join('') : '<div class="wx-empty">No pre-made message' + (q ? ' matches' : ' yet — add them in Complaints → Settings → Quick replies') + '.</div>');
        const re = $('#wxCrRe', sh.el); if (re) re.onclick = () => { sug = null; draw(); loadSug(); }; };
      const loadSug = () => api.get('bd.cx_suggest', { id: CXID }).then((d) => { sug = d && d.text ? d : { text: '' }; if (sh.el.isConnected) draw(); }).catch(() => { sug = { text: '' }; if (sh.el.isConnected) draw(); });
      sh.body.onclick = (e) => { const r = e.target.closest('[data-q],[data-s]'); if (!r) return; if (r.dataset.s) { if (sug && sug.text) put(sug.text); return; } const x = quick[+r.dataset.q]; if (x) put(String(x.text)); };
      $('#wxCrQ', sh.el).oninput = draw;
      try { const d = await api.get('bd.cx_quick', { id: CXID }); quick = (d && d.quick) || []; } catch (e) { quick = []; } draw(); loadSug();
    }
    const autoGrow = (t) => { t.style.height = 'auto'; t.style.height = Math.min(110, t.scrollHeight) + 'px'; };
    // "I am typing": at most once every 20 s the server is told, so the no-answer flow leaves this chat alone for a minute (wq.typing)
    const tpAt = {};   // per customer: typing in one chat never hides that you are typing in another
    function typingPing() { const n = Date.now(); if (!S.cur || n - (tpAt[S.cur.phone] || 0) < 20000) return; tpAt[S.cur.phone] = n; try { api.post('wq.typing', { phone: S.cur.phone }).catch(() => { }); } catch (e) { } }
    function swapSend() { const t = $('#wxTx'); if (!t) return; const has = t.value.trim() !== ''; $('#wxGo').hidden = !has; $('#wxMic').hidden = has; }

    // ---- sending (optimistic: the bubble is there at once)
    // Sending: the bubble shows at once (only it is added — the chat is not redrawn), the server call goes behind it. Every tap carries its own id (cid),
    // so a slow network, a double tap or a Retry can never make the customer get the message twice.
    function addBubble(m) {
      const box = $('#wxMs'); if (!box) return; const prev = S.cur.msgs[S.cur.msgs.length - 2];
      if (prev && dayLbl(prev.ts) === dayLbl(m.ts)) box.insertAdjacentHTML('beforeend', bubble(m)); else box.innerHTML = msgsHtml();
    }
    function redrawBubble(m) { const el = $('#wxMs') && $('#wxMs').querySelector('[data-id="' + m.id + '"]'); if (el) el.outerHTML = bubble(m); else if ($('#wxMs')) $('#wxMs').innerHTML = msgsHtml(); }
    async function sendText(text, prod, auto, again) {
      if (!S.cur) return; const phone = S.cur.phone;
      if (S.cur.cxLock && !again) { if (auto) return; try { await api.post('wa.cx_note', { phone, text }); toast('📝 Note sent to the complaint team — the customer does not see it.'); } catch (e) { toast(e.message, true); const t = $('#wxTx'); if (t && !t.value) t.value = text; } return; }
      const cid = again ? again.cid : 'c' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
      const now = new Date(), ts = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')} ${String(now.getHours()).padStart(2, '0')}:${String(now.getMinutes()).padStart(2, '0')}:00`;
      const rp = !auto && !again && S.cur.rp ? S.cur.rp : null; if (rp) { S.cur.rp = null; rpDraw(); }
      const tmp = again || { id: 'tmp' + (++S.cur.tmp), dir: 'out', mtype: 'text', body: text, who: 'emp', ts, tmp: true, cid, quote: rp ? { id: rp.id, dir: rp.dir, text: rp.text } : null, reply_id: rp ? rp.id : 0 };
      tmp.status = 'sending'; tmp.retry = false; tmp.tmp = true;
      suggStop(); S.cur.sg = null; S.cur.armed = null; $('#wxSug').innerHTML = ''; { const pp = $('#wxPp'); if (pp) pp.innerHTML = ''; }
      if (again) redrawBubble(tmp); else { S.cur.msgs.push(tmp); addBubble(tmp); } scrollEnd(true);
      try {
        const gx = window.__wxGrowNext || {}; window.__wxGrowNext = null;
        await api.post('wa.send', auto ? { phone, text, auto: true, cid } : Object.assign(tmp.reply_id ? { phone, text, cid, reply_id: tmp.reply_id } : { phone, text, cid }, gx));   // auto: the countdown reply; lets the server claim the customer message (wq no-answer flow)
        if (tmp.status === 'sending') { tmp.status = 'sent'; if (S.cur && S.cur.phone === phone) { const te = $('#wxMs') && $('#wxMs').querySelector('[data-id="' + tmp.id + '"]'); if (te) te.outerHTML = bubble(tmp); } }   // WhatsApp took it: one tick at once (two ticks / blue follow when the chat refreshes)
        if (prod && prod.length && window.WaProd) { try { await WaProd.send(phone, prod.map((p) => p.id), 'why'); } catch (e) { toast('The text went, but the photos did not: ' + e.message, true); } }   // the photos follow the text, one by one
        if (S.cur && S.cur.phone === phone) pollChat();
        if (S.cur && S.cur.phone === phone && S.cur.heldLink) { const t = $('#wxTx'); if (t && !t.value) { t.value = S.cur.heldLink; S.cur.heldLink = ''; try { t.dispatchEvent(new Event('input')); } catch (x) { } toast('Link phir se ready hai — ab bhejo'); } }   // the link that was held back comes back after the offer went
      }
      catch (e) {
        if (e && e.data && e.data.grow_gate) {   // 🔗 payment-link rule
          if (S.cur) { S.cur.msgs = S.cur.msgs.filter((m) => m !== tmp); $('#wxMs').innerHTML = msgsHtml(); }
          const ch = await window.WaGrowAsk(e.data);
          if (ch.action === 'offer') { if (S.cur && S.cur.phone === phone) { S.cur.heldLink = text; const t = $('#wxTx'); if (t) { t.value = ch.words || ''; t.focus(); try { t.dispatchEvent(new Event('input')); } catch (x) { } } } toast('Pehle offer bhejo — phir link ready ho jayegi'); return; }
          window.__wxGrowNext = ch.action === 'waive' ? { grow_waive: ch.reason } : { grow_ok: 1 }; return sendText(text, prod, auto);
        }
        if (auto && /already (been )?(answered|replied|claimed)|someone else/i.test(e.message || '')) { if (S.cur) { S.cur.msgs = S.cur.msgs.filter((m) => m !== tmp); $('#wxMs').innerHTML = msgsHtml(); } toast('Already answered by the bot or a colleague. Nothing was sent twice.'); return; }   // HTTP 409 from wq: quiet
        if (!auto && /bot is answering this customer/i.test(e.message || '')) { if (S.cur) { S.cur.msgs = S.cur.msgs.filter((m) => m !== tmp); $('#wxMs').innerHTML = msgsHtml(); } if (S.cur.botHasText) { S.cur.botTyped = text; try { openBotBad(); } catch (x) { } } else { const t = $('#wxTx'); if (t) { t.value = text; autoGrow(t); } toast('The bot is writing — your words are kept; send them in a few seconds.'); } return; }   // the bot is answering: your words are not lost — the "Bot answer not good" sheet opens with them (send them there and the chat becomes yours)
        if (/open complaint/i.test(e.message || '')) { S.cur.cxLock = true; S.cur.msgs = S.cur.msgs.filter((m) => m !== tmp); $('#wxMs').innerHTML = msgsHtml(); const t = $('#wxTx'); if (t) { t.value = text; t.placeholder = '📝 Note for the complaint team (the customer will not see it)'; t.classList.add('cxl'); } toast(e.message, true); return; }   // the server says: complaint team only — keep the words, send them as a note
        tmp.status = 'failed'; tmp.retry = !auto && !/opted out|window is closed|assigned to someone|not written to this number/i.test(e.message || ''); if (/not written to this number|window is closed/i.test(e.message || '') && S.cur && S.cur.phone === phone) setTimeout(() => { try { openTemplates(); } catch (x) { } }, 400);   // a chat on another number has no window yet → open the pre-made messages straight away
         if (S.cur && S.cur.phone === phone) redrawBubble(tmp); toast(e.message, true);
      }
    }
    function upload(f, phone, caption, onp) {
      return new Promise((res, rej) => {
        const fd = new FormData(); fd.append('phone', phone); fd.append('caption', caption || ''); fd.append('file', f, f.name); const x = new XMLHttpRequest(); x.open('POST', api.buildUrl('wa.send_media')); x.setRequestHeader('Authorization', 'Bearer ' + api.token()); x.timeout = 300000;
        x.upload.onprogress = (e) => { if (e.lengthComputable && onp) onp(e.loaded / e.total); };
        x.onload = () => { let d = {}; try { d = JSON.parse(x.responseText); } catch (e) { } if (x.status >= 200 && x.status < 300 && !d.error) res(d); else rej(new Error(d.error || ('The file could not be sent (' + x.status + ').'))); };
        x.onerror = () => rej(new Error('Network problem — check the connection.')); x.ontimeout = () => rej(new Error('Sending took too long. Try a smaller file.')); x.send(fd);
      });
    }
    async function squeeze(f) {
      if (f.type === 'image/jpeg' && f.size < 1.2 * MB) return f;
      try { const bmp = await createImageBitmap(f); let sc = Math.min(1, 1600 / Math.max(bmp.width, bmp.height)), q = .82, blob = null;
        for (let i = 0; i < 5; i++) { const cv = document.createElement('canvas'); cv.width = Math.max(1, Math.round(bmp.width * sc)); cv.height = Math.max(1, Math.round(bmp.height * sc)); const cx = cv.getContext('2d'); cx.fillStyle = '#fff'; cx.fillRect(0, 0, cv.width, cv.height); cx.drawImage(bmp, 0, 0, cv.width, cv.height); blob = await new Promise((r) => cv.toBlob(r, 'image/jpeg', q)); if (blob && blob.size <= 4.5 * MB) break; q = Math.max(.55, q - .1); sc *= .8; }
        return blob ? new File([blob], (f.name || 'photo').replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }) : f; } catch (e) { return f; }
    }
    async function sendFiles(list, caption) {
      if (S.cur && S.cur.sg) { suggStop(); S.cur.sg = null; const bx = $('#wxSug'); if (bx) bx.innerHTML = ''; drawPp(); }
      if (!S.cur) return; const phone = S.cur.phone; let cap = caption || '';
      for (const f0 of list) {
        const isImg = /^image\//.test(f0.type), isVid = /^video\//.test(f0.type), isAud = /^audio\//.test(f0.type);
        if (/\.mov$/i.test(f0.name) || f0.type === 'video/quicktime') { toast(f0.name + ' is .mov — WhatsApp needs MP4.', true); continue; }
        let f = f0; if (isImg) f = await squeeze(f0); const lim = isVid ? 16 : isImg ? 5 : isAud ? 16 : 100; if (f.size > lim * MB) { toast(f0.name + ' is ' + (f.size / MB).toFixed(1) + ' MB — WhatsApp allows ' + lim + ' MB.', true); continue; }
        const here = () => S.cur && S.cur.phone === phone;   // the person may leave this chat while files upload: the upload goes on, the screen of another chat is never touched
        const url = isImg || isVid ? URL.createObjectURL(f) : ''; const tmp = { id: 'tmp' + (here() ? ++S.cur.tmp : Date.now()), dir: 'out', mtype: isImg ? 'image' : isVid ? 'video' : isAud ? 'audio' : 'document', body: '', status: 'sending', who: 'emp', ts: (function () { const n = new Date(); return `${n.getFullYear()}-${String(n.getMonth() + 1).padStart(2, '0')}-${String(n.getDate()).padStart(2, '0')} ${String(n.getHours()).padStart(2, '0')}:${String(n.getMinutes()).padStart(2, '0')}:00`; })(), tmp: true, media_id: 'local' + Date.now() };
        if (url) MEDIA[tmp.media_id] = url; if (here()) { S.cur.msgs.push(tmp); $('#wxMs').innerHTML = msgsHtml(); scrollEnd(true); }
        try { const r = await upload(f, phone, isAud ? '' : cap); cap = ''; if (r.media_id && url) MEDIA[r.media_id] = url; if (here()) { S.cur.msgs = S.cur.msgs.filter((m) => m !== tmp); await pollChat(); } }
        catch (e) { if (here()) { S.cur.msgs = S.cur.msgs.filter((m) => m !== tmp); $('#wxMs').innerHTML = msgsHtml(); } toast(e.message, true); if (isAud) clientErr('voice_send', e.message, f.type + ' ' + f.size); }
      }
    }

    // 📋 Paste a copied photo / screenshot (Ctrl+V) into the message box: it goes to the customer at once (what is typed in the box becomes its caption)
    document.addEventListener('paste', (e) => {
      const t = e.target; if (!t || t.id !== 'wxTx' || !S.cur) return;
      const files = [...((e.clipboardData && e.clipboardData.files) || [])].filter((f) => /^image\//.test(f.type)); if (!files.length) return;
      e.preventDefault(); const cap = (t.value || '').trim(); if (cap) { t.value = ''; t.style.height = 'auto'; }
      toast('Sending the pasted photo…'); sendFiles(files, cap);
    });

    // ---- voice note (MP3 / MP4 only: that is what WhatsApp accepts)
    let REC = null;
    const clientErr = (kind, msg, info) => { try { api.post('wa.client_err', { kind, msg: String(msg || '').slice(0, 200), info: String(info || '').slice(0, 80), ua: (navigator.userAgent || '').replace(/^Mozilla\/5\.0\s*/, '').slice(0, 90) }).catch(() => { }); } catch (e) { } };   // reported to the WhatsApp log: why a voice note failed
    async function startRec() {
      if (S.cur && S.cur.sg && S.cur.sg.counting) { suggStop(); S.auDone[S.cur.phone + ':' + S.cur.sg.li] = 1; suggDraw(); }
      if (!navigator.mediaDevices || !window.MediaRecorder) return toast('This phone cannot record here. Use 📎 Attach → Voice to pick a voice file.', true);
      try {
        const st = await navigator.mediaDevices.getUserMedia({ audio: true }); const types = ['audio/ogg;codecs=opus', 'audio/mp4;codecs=mp4a.40.2', 'audio/webm;codecs=opus', 'audio/webm', 'audio/mp4']; const mt = types.find((t) => MediaRecorder.isTypeSupported(t)) || '';   // WhatsApp plays OGG-Opus and MP4-AAC; anything else is turned into MP3 below
        const mr = new MediaRecorder(st, mt ? { mimeType: mt } : {}); const chunks = []; mr.ondataavailable = (e) => { if (e.data.size) chunks.push(e.data); }; REC = { mr, st, chunks, t0: Date.now(), mt: mr.mimeType || mt, req: mt, cancel: false };
        mr.onstop = async () => { st.getTracks().forEach((t) => t.stop()); const r = REC; REC = null; drawFoot2(); if (!r || r.cancel || !chunks.length) return; await finishRec(new Blob(chunks, { type: r.mt }), r.req); };
        // the Send button has its OWN id (wxRgo): it was 'wxRs', the same id as the header's Resolve button, so the Send tap was bound to Resolve and the voice note could not be sent
        mr.start(); const f = $('#wxFoot'); f.innerHTML = `<div class="wx-bar"><button class="wx-ic" id="wxRx" aria-label="Cancel">🗑</button><div class="wx-rec"><i></i><span id="wxRt">0:00</span></div><button class="wx-ic snd" id="wxRgo" aria-label="Send voice note">➤</button></div>`;
        f.querySelector('#wxRx').onclick = () => stopRec(true); f.querySelector('#wxRgo').onclick = () => stopRec(false); REC.tm = setInterval(() => { const e = $('#wxRt'); if (e && REC) e.textContent = mmss((Date.now() - REC.t0) / 1000); }, 500);
      } catch (e) { const nm = (e && e.name) || ''; clientErr('voice_record', nm + ' ' + ((e && e.message) || ''), ''); toast(nm === 'NotAllowedError' || nm === 'SecurityError' ? 'Allow the microphone for this app (phone Settings → the browser → Microphone), then try again.' : nm === 'NotFoundError' ? 'No microphone found on this phone.' : nm === 'NotReadableError' ? 'Another app is using the microphone (a call?). Close it and try again.' : 'Could not start recording: ' + (e.message || nm), true); }
    }
    function stopRec(cancel) { if (!REC) return; clearInterval(REC.tm); REC.cancel = !!cancel; try { REC.mr.stop(); } catch (e) { } }
    function drawFoot2() { const f = $('#wxFoot'); if (f) { f.innerHTML = ''; if (S.cur) drawFoot(); } }
    async function finishRec(blob, req) {
      try {
        let file; const ty = (blob.type || '') + ' ' + (req || '');
        // Only two recordings go as they are: OGG with Opus (Firefox) and MP4 with AAC (iPhone). Chrome's WebM and Chrome's newer "MP4 with Opus" are refused
        // by WhatsApp at delivery (the voice note shows as failed), so they are turned into MP3 here.
        if (/ogg/.test(ty) && !/mp4|webm/.test(blob.type || '')) file = new File([blob], 'voice.ogg', { type: 'audio/ogg' });
        else if (/mp4a|aac/.test(ty) && /iPhone|iPad|iPod/.test(navigator.userAgent || '')) file = new File([blob], 'voice.m4a', { type: 'audio/mp4' });   // only an iPhone really records AAC; Android Chrome says "mp4a" for what it asked for but records Opus-in-MP4, which WhatsApp refuses (voice note shows failed) → it goes through the MP3 converter below
        else file = new File([await toMp3(blob)], 'voice.mp3', { type: 'audio/mpeg' });
        await sendFiles([file], '');
      } catch (e) { toast('Could not prepare the voice note: ' + e.message, true); clientErr('voice_prepare', e.message, (blob && blob.type) + ' ' + (blob && blob.size)); }
    }
    function loadScript(src) { return new Promise((res, rej) => { if (window.lamejs) return res(); const s = document.createElement('script'); s.src = src; s.onload = res; s.onerror = () => rej(new Error('Could not load the voice converter (check the internet).')); document.head.appendChild(s); }); }
    async function toMp3(blob) {
      try { await loadScript('assets/js/lame.min.js?v=1'); } catch (e1) { await loadScript('https://cdnjs.cloudflare.com/ajax/libs/lamejs/1.2.1/lame.min.js'); }   // our own copy first (no internet service needed), the public one only as a spare
       const a = new (window.AudioContext || window.webkitAudioContext)(); const buf = await a.decodeAudioData(await blob.arrayBuffer()); const ch = buf.getChannelData(0), n = ch.length, pcm = new Int16Array(n);
      for (let i = 0; i < n; i++) { const s = Math.max(-1, Math.min(1, ch[i])); pcm[i] = s < 0 ? s * 0x8000 : s * 0x7FFF; } const enc = new lamejs.Mp3Encoder(1, buf.sampleRate, 64), out = []; for (let i = 0; i < n; i += 1152) { const b = enc.encodeBuffer(pcm.subarray(i, i + 1152)); if (b.length) out.push(new Int8Array(b)); } const e = enc.flush(); if (e.length) out.push(new Int8Array(e)); a.close(); return new Blob(out, { type: 'audio/mpeg' });
    }

    // ---- attach sheet
    function pick(accept, multiple, cb) { const i = document.createElement('input'); i.type = 'file'; i.accept = accept; i.multiple = !!multiple; i.style.display = 'none'; i.onchange = () => { const l = [...i.files]; i.remove(); if (l.length) cb(l); }; document.body.appendChild(i); i.click(); }
    function openAttach() {
      const sh = sheet('Send'); sh.body.innerHTML = `<div class="wx-g4"><button data-a="photo"><i style="background:#dcfce7">📷</i>Photo</button><button data-a="video"><i style="background:#dbeafe">🎥</i>Video</button><button data-a="voice"><i style="background:#fee2e2">🎤</i>Voice</button><button data-a="gallery"><i style="background:#ede9fe">🖼</i>Gallery</button>
        <button data-a="pdf"><i style="background:#ffedd5">📄</i>PDF</button><button data-a="tpl"><i style="background:#e0f2fe">📋</i>Pre-made</button><button data-a="lists"><i style="background:#ede9fe">🗒️</i>Lists</button><button data-a="cust"><i style="background:#f1f5f9">👤</i>Customer</button></div>`;
      sh.body.onclick = (e) => { const b = e.target.closest('[data-a]'); if (!b) return; const a = b.dataset.a; sh.close();
        if (a === 'photo') pick('image/*', true, (l) => sendFiles(l, '')); else if (a === 'video') pick('video/*', false, (l) => sendFiles(l, '')); else if (a === 'voice') startRec(); else if (a === 'pdf') pick('application/pdf', false, (l) => sendFiles(l, ''));
        else if (a === 'gallery') openGallery(); else if (a === 'quick') openQuick(); else if (a === 'tpl') openTemplates(); else if (a === 'lists') openLists(); else openCustomer(); };
    }
    // 🗒️ Lists (wa_lists_ui.js, loaded the first time): ready perfume lists — the ones matching what the customer asked come first
    function openLists() {
      if (!S.cur) return; const phone = S.cur.phone;
      const go = () => { const sh = sheet('Lists'); WaLists.sheet(sh.body, { phone, close: sh.close, onSent: () => { if (S.cur && S.cur.phone === phone) pollChat(); } }); };
      if (window.WaLists) return go(); const sc = document.createElement('script'); sc.src = 'assets/js/wa_lists_ui.js?v=l12'; sc.onload = go; sc.onerror = () => toast('Could not open the lists. Check the internet.', true); document.head.appendChild(sc);
    }
    const qkCode = (t) => '/' + (String(t || '').toLowerCase().replace(/[^a-z0-9]+/g, '') || 'reply');   // the title is the shortcut: "Pre Diwali" → /prediwali
    const qkFind = (list, q) => { q = String(q || '').toLowerCase().replace(/[^a-z0-9]+/g, ''); if (!q) return list.slice(0, 12); const sc = (x) => { const c = qkCode(x.title).slice(1); return c.startsWith(q) ? 0 : c.includes(q) ? 1 : String(x.body || '').toLowerCase().replace(/[^a-z0-9]+/g, '').includes(q) ? 2 : 9; }; return list.map((x) => [sc(x), x]).filter((a) => a[0] < 9).sort((a, b) => a[0] - b[0]).map((a) => a[1]).slice(0, 12); };
    // ⚡ type "/" in the message box (like the WhatsApp Business app): matching quick replies pop up — tap one to put it in the box, or ➤ to send it at once
    async function slashW(t) {
      let box = $('#wxSl'); const v = t.value;
      if (v.charAt(0) !== '/' || v.indexOf('\n') >= 0 || v.length > 40) { if (box) box.remove(); return; }
      if (!S.quick) { try { S.quick = (await api.get('wa.quick_list')).items || []; } catch (e) { S.quick = []; } }
      const hit = qkFind(S.quick, v.slice(1)), fn = first(S.cur && S.cur.contact.name);
      if (!box) { box = document.createElement('div'); box.id = 'wxSl'; box.className = 'wx-sl'; const f = $('#wxFoot') || t.parentNode; f.insertBefore(box, f.firstChild); }
      box.innerHTML = hit.length ? hit.map((x, i) => `<div class="wx-sli" data-i="${i}"><div class="wx-slt"><b>${esc(qkCode(x.title))}</b> <span>${esc(x.title)}</span><small>${esc(x.body)}</small></div><button type="button" data-go="${i}" title="Send now">➤</button></div>`).join('') : `<div class="wx-sle">No quick reply starts with “${esc(v.slice(1))}”.</div>`;
      box.onclick = (e) => { const g = e.target.closest('[data-go]'), r0 = e.target.closest('[data-i]'); const it = g ? hit[+g.dataset.go] : r0 ? hit[+r0.dataset.i] : null; if (!it) return;
        t.value = String(it.body).replace(/\{name\}/gi, fn); box.remove(); autoGrow(t); swapSend(); t.focus(); if (g) { const go = $('#wxGo'); if (go) go.click(); } };
    }
    async function openQuick() {
      const sh = sheet('⚡ Quick replies'); sh.body.innerHTML = '<div class="wx-sk"></div>';
      try { if (!S.quick) S.quick = (await api.get('wa.quick_list')).items || []; } catch (e) { S.quick = []; }
      const fn = first(S.cur && S.cur.contact.name), all = S.quick.map((x, i) => Object.assign({ i }, x));
      sh.body.innerHTML = `<div class="wx-qs"><input class="wx-in" id="wxQs" type="search" placeholder="🔍 Search quick replies — e.g. price, cod, delivery" autocomplete="off" style="margin:0"></div><div id="wxQl"></div>`;
      const inp = sh.body.querySelector('#wxQs'), box = sh.body.querySelector('#wxQl');
      const norm = (v) => String(v || '').toLowerCase();
      const draw = () => {
        const q = norm(inp.value).trim(), words = q.split(/\s+/).filter(Boolean);
        const hit = !words.length ? all : all.map((x) => { const t = norm(x.title), b = norm(x.body), c = norm(qkCode(x.title)); let sc = 0;
          for (const w of words) { if (t.startsWith(w) || c.startsWith(w.replace(/^\//, ''))) sc += 3; else if (t.includes(w)) sc += 2; else if (b.includes(w)) sc += 1; else return null; } return [sc, x]; }).filter(Boolean).sort((p, q2) => q2[0] - p[0]).map((p) => p[1]);
        box.innerHTML = !all.length ? '<div class="wx-empty">No quick replies yet — Admin adds them in WhatsApp → Replies.</div>' : (hit.length ? hit.map((x) => `<div class="wx-row" data-i="${x.i}"><div class="wx-mid"><div class="wx-nm"><b style="color:#128c7e">${esc(qkCode(x.title))}</b> · ${esc(x.title)}</div><div class="wx-sub" style="white-space:normal">${esc(x.body)}</div></div></div>`).join('') : `<div class="wx-empty" style="padding:18px 8px">Nothing matches “${esc(inp.value)}”</div>`);
        S.qkHit = hit;
      };
      const pick = (i) => { const t = $('#wxTx'); if (t) { t.value = S.quick[i].body.replace(/\{name\}/gi, fn); autoGrow(t); swapSend(); t.focus(); } sh.close(); };
      inp.oninput = draw; inp.onkeydown = (e) => { if (e.key === 'Enter' && S.qkHit && S.qkHit.length) { e.preventDefault(); pick(S.qkHit[0].i); } };
      box.onclick = (e) => { const r = e.target.closest('[data-i]'); if (r) pick(+r.dataset.i); };
      draw(); setTimeout(() => inp.focus(), 60);
    }
    async function openTemplates() {
      const sh = sheet('Pre-made messages'); sh.body.innerHTML = '<div class="wx-sk"></div>'; const c = S.cur.contact;
      try { if (!S.tpls) S.tpls = (await Promise.race([api.get('wa.tpl_list', { lite: 1 }), new Promise((_, rj) => setTimeout(() => rj(new Error('The messages are taking too long to load. Close this and open Pre-made again.')), 30000))])).templates || []; } catch (e) { sh.body.innerHTML = `<div class="wx-empty">${esc(e.message)}</div>`; return; }
      const ok = S.tpls.filter((t) => (t.status === 'approved' || t.status === 'partial') && !t.media_header && !t.auto).sort((a, b) => (a.category === 'UTILITY' ? 0 : 1) - (b.category === 'UTILITY' ? 0 : 1) || (b.star ? 1 : 0) - (a.star ? 1 : 0));
      const fill = (t, v) => String(t || '').replace(/\{\{\s*(\d+)\s*\}\}/g, (m, n) => v[+n - 1] || m);
      let tq = '';      // 🔎 search the pre-made messages by name or words in the message
      const rowsHtml = () => { const q = tq.trim().toLowerCase(), words = q.split(/\s+/).filter(Boolean); const hit = (t) => { const hay = (t.name.replace(/_/g, ' ') + ' ' + (t.body || '') + ' ' + (t.category || '')).toLowerCase(); return words.every((w) => hay.includes(w)); };
        const out = ok.map((t, i) => [t, i]).filter(([t]) => hit(t));
        return out.length ? out.map(([t, i]) => `<div class="wx-row" data-i="${i}"><div class="wx-mid"><div class="wx-nm">${esc(t.name.replace(/_/g, ' '))} <span class="wx-chip ${t.category === 'UTILITY' ? 'g' : 'o'}">${t.category === 'UTILITY' ? 'UTILITY' : 'MARKETING'}</span></div><div class="wx-sub" style="white-space:normal">${esc(t.body)}</div></div></div>`).join('') : (ok.length ? '<div class="wx-empty">No pre-made message matches “' + esc(tq.trim()) + '”.</div>' : '<div class="wx-empty">No approved pre-made message yet. The Admin makes them in WhatsApp → Pre-made messages.</div>'); };
      const list = () => { sh.title('Pre-made messages'); sh.body.innerHTML = (ok.length ? '<input class="wx-in" id="wxTpQ" type="search" placeholder="🔎 Search messages…" autocomplete="off" style="margin-bottom:8px">' : '') + '<div id="wxTpL">' + rowsHtml() + '</div>';
        const qi = $('#wxTpQ'); if (qi) { qi.value = tq; qi.oninput = function () { tq = this.value; $('#wxTpL').innerHTML = rowsHtml(); }; } };
      list(); sh.body.onclick = (e) => { const r = e.target.closest('[data-i]'); if (!r) return; one(ok[+r.dataset.i]); };
      function one(t) {
        const nv = t.vars || 0, fn = first(c.name) || 'ji'; sh.title(t.name.replace(/_/g, ' ')); let h = '<div class="wx-bubp" id="wxTpP"></div>';
        if (t.header_var) h += `<label class="wx-lb">Heading value</label><input class="wx-in" id="wxTpH" value="${esc(fn)}">`; const H = []; for (let i = 1; i <= nv; i++) { const hn = H[i - 1] = tplVarHint(t, i), pre = hn.k === 'name' ? fn : hn.k === 'date' ? hn.eg : ''; h += `<label class="wx-lb">{{${i}}}${hn.label ? ' · ' + esc(hn.label) : ''}</label><input class="wx-in wxv" data-i="${i}" value="${esc(pre)}" placeholder="${hn.eg ? 'e.g. ' + esc(hn.eg) : 'Write it here'}">`; }
        h += '<div id="wxTpE"></div><div style="display:flex;gap:8px;margin-top:10px"><button class="wx-btn gh" id="wxTpB">‹ Back</button><button class="wx-btn" id="wxTpS" style="flex:1">Send</button></div>'; sh.body.innerHTML = h; sh.body.onclick = null;
        const vals = () => [...sh.body.querySelectorAll('.wxv')].map((x) => x.value.trim()); const prev = () => { $('#wxTpP').textContent = (t.header_text ? fill(t.header_text, [$('#wxTpH') ? $('#wxTpH').value : '']) + '\n' : '') + fill(t.body, vals()) + (t.footer ? '\n' + t.footer : ''); }; sh.body.querySelectorAll('input').forEach((x) => { x.oninput = prev; }); prev();
        $('#wxTpB').onclick = () => { list(); sh.body.onclick = (e) => { const r = e.target.closest('[data-i]'); if (r) one(ok[+r.dataset.i]); }; };
        $('#wxTpS').onclick = async function () { const v = vals(); const bad = v.map((x, i) => tplVarBad(H[i] || {}, x)).find(Boolean); if (bad) { $('#wxTpE').innerHTML = '<div class="wx-banner y">' + esc(bad) + '</div>'; return; } this.disabled = true; this.textContent = 'Sending…';
          try { await api.post('wa.tpl_send', { phone: c.phone, id: t.id, vars: v, header_var: $('#wxTpH') ? $('#wxTpH').value.trim() : '' }); if (S.cur && S.cur.botTplLearn) { S.cur.botTplLearn = false; api.post('wa.g_botbad', { phone: c.phone, mode: 'tpl_done', tpl_id: t.id }).catch(() => { }); } sh.close(); toast('Sent ✓'); pollChat(); } catch (er) { $('#wxTpE').innerHTML = `<div class="wx-banner y">${esc(er.message)}</div>`; this.disabled = false; this.textContent = 'Send'; } };
      }
    }

    // ---- gallery (topic folders + "Our storage")
    const THUMB = {}; let thumbQ = 0;
    async function thumb(id) { if (THUMB[id]) return THUMB[id]; while (thumbQ >= 4) await new Promise((r) => setTimeout(r, 80)); thumbQ++; try { const res = await fetch(api.buildUrl('wa.g_thumb', { id }), { headers: { Authorization: 'Bearer ' + api.token() } }); if (!res.ok) return ''; return (THUMB[id] = URL.createObjectURL(await res.blob())); } catch (e) { return ''; } finally { thumbQ--; } }
    const KEYMAP = [[/price|rate|kitn|cost|list|prize/i, 'prices'], [/size|ml|kitna bada|quantity/i, 'sizes'], [/gel/i, 'gel'], [/attar|itra/i, 'attars'], [/offer|discount|sale|deal/i, 'offers'], [/review|proof|real|fake|original/i, 'reviews'], [/box|pack|gift/i, 'packaging'], [/video/i, 'videos'], [/bottle|perfume|photo|pic|dikhao|show/i, 'bottles']];
    async function openGallery() {
      const sh = sheet('Gallery'); sh.body.innerHTML = '<div class="wx-sk"></div>'; try { if (!S.gallery) S.gallery = (await api.get('wa.g_gallery')).gallery; } catch (e) { sh.body.innerHTML = `<div class="wx-empty">${esc(e.message)}</div>`; return; }
      const G = S.gallery, sel = new Set(); let mode = 'folders', folder = ''; const lastIn = (S.cur.msgs.filter((m) => m.dir === 'in').slice(-1)[0] || {}).body || ''; const sugg = (KEYMAP.find(([re]) => re.test(lastIn)) || [])[1] || ''; folder = sugg && G.folders.some((f) => f.k === sugg) ? sugg : (G.folders[0] || {}).k || '';
      function items() { return mode === 'storage' ? G.items : G.items.filter((i) => i.folder === folder); }
      function draw() {
        const q = (sh.body.querySelector('#wxGq') || {}).value || ''; const its = items().filter((i) => !q || i.title.toLowerCase().includes(q.toLowerCase()));
        sh.body.innerHTML = `<div class="wx-fo"><button class="${mode === 'folders' ? 'on' : ''}" data-m="folders">Gallery</button><button class="${mode === 'storage' ? 'on' : ''}" data-m="storage">Our storage · ${G.items.length}</button></div>` +
          (mode === 'folders' ? `<div class="wx-fo">${G.folders.map((f) => `<button class="${folder === f.k ? 'on' : (sugg === f.k ? 'cl' : '')}" data-f="${f.k}">${sugg === f.k ? '✨ ' : ''}${esc(f.t)} ${f.n}</button>`).join('')}</div>${sugg && folder !== sugg && G.folders.some((f) => f.k === sugg) ? '' : ''}` : `<input class="wx-in" id="wxGq" placeholder="Search saved photos" value="${esc(q)}" style="margin-top:0">`) +
          `<div class="wx-gr">${its.map((i) => `<div class="wx-th ${sel.has(i.id) ? 'sel' : ''}" data-id="${i.id}">${i.kind === 'image' ? '' : (i.kind === 'video' ? '🎬' : '📄')}<small>${esc(i.title)}</small><span class="ck">✓</span></div>`).join('') || '<div class="wx-empty" style="grid-column:1/-1">Nothing here.</div>'}</div>` +
          (sel.size ? `<div style="position:sticky;bottom:0;background:#fff;padding:10px 0 2px"><input class="wx-in" id="wxGc" placeholder="Caption (optional)" style="margin-top:0"><button class="wx-btn" id="wxGs" style="width:100%;margin-top:6px">Send ${sel.size}</button></div>` : '');
        sh.body.querySelectorAll('.wx-th[data-id]').forEach((el) => { const it = G.items.find((x) => x.id === +el.dataset.id); if (it && it.kind === 'image') thumb(it.id).then((u) => { if (u) el.style.backgroundImage = `url(${u})`; }); });
        const gq = sh.body.querySelector('#wxGq'); if (gq) { gq.oninput = () => { const p = gq.selectionStart; draw(); const n = sh.body.querySelector('#wxGq'); n.focus(); n.setSelectionRange(p, p); }; }
        const gs = sh.body.querySelector('#wxGs'); if (gs) gs.onclick = async function () { this.disabled = true; this.textContent = 'Sending…'; try { const r = await api.post('wa.g_gallery_send', { phone: S.cur.phone, ids: [...sel], caption: (sh.body.querySelector('#wxGc') || {}).value || '' }); sh.close(); toast('Sent ' + r.sent + ' ✓'); pollChat(); } catch (e) { toast(e.message, true); this.disabled = false; this.textContent = 'Send ' + sel.size; } };
      }
      sh.body.onclick = (e) => { const m = e.target.closest('[data-m]'), f = e.target.closest('[data-f]'), t = e.target.closest('.wx-th[data-id]'); if (m) { mode = m.dataset.m; draw(); } else if (f) { folder = f.dataset.f; draw(); } else if (t) { const id = +t.dataset.id; if (sel.has(id)) sel.delete(id); else if (sel.size < 6) sel.add(id); else toast('Up to 6 at a time'); draw(); } };
      draw();
    }

    // ---- customer card
    // 🏷 pick / create my tags for ONE customer: type to search or create, tick the ones that fit, Save
    function openUtPicker(phone, mine, all, done) {
      const sh = sheet('🏷 Tags'); let sel = new Set(mine), creates = [], q = '', color = 0, tags = (all || []).slice(), busy = false;
      const draw = () => {
        const ql = q.trim().toLowerCase(), exact = ql && (tags.some((t) => t.name.toLowerCase() === ql) || creates.some((c) => c.name.toLowerCase() === ql)), list = tags.filter((t) => !ql || t.name.toLowerCase().includes(ql)), n = sel.size + creates.length;
        sh.body.innerHTML = `<input class="wx-in" id="wxUq" maxlength="30" placeholder="Type to search or make a new tag" value="${esc(q)}" style="width:100%;box-sizing:border-box;border:1.5px solid #00a884;font-size:16px">`
          + (ql && !exact ? `<div style="background:#e6f6ea;border:1.5px solid #00a884;border-radius:12px;padding:10px;margin-top:8px"><button type="button" id="wxUcr" style="border:0;background:none;color:#047857;font-weight:800;font-size:14.5px;padding:0;text-align:left;width:100%">＋ Make new tag “${esc(q.trim())}”</button><div style="display:flex;gap:8px;margin-top:8px;align-items:center"><span style="font-size:12px;color:var(--mut)">Colour</span>${UT_COL.map((k, i) => `<button type="button" data-uc="${i}" style="width:26px;height:26px;border-radius:50%;border:2px solid ${color === i ? '#111827' : 'transparent'};background:${k[0]}"></button>`).join('')}</div></div>` : '')
          + (creates.length ? `<div style="margin-top:8px">${creates.map((c, i) => utChip({ name: c.name, color: c.color }, `<button type="button" data-ux="${i}" style="border:0;background:rgba(255,255,255,.55);border-radius:50%;width:17px;height:17px;font-size:10px;line-height:17px;padding:0;color:inherit">✕</button>`) + '').join('')}<span style="font-size:11.5px;color:var(--mut)">new — saved with Save</span></div>` : '')
          + `<div style="font-size:12px;font-weight:800;letter-spacing:.05em;color:var(--mut);margin:12px 0 4px">MY TAGS</div>`
          + (list.map((t) => `<div style="display:flex;align-items:center;gap:10px;padding:9px 2px;border-bottom:1px solid var(--line)"><label style="display:flex;align-items:center;gap:10px;flex:1;cursor:pointer"><input type="checkbox" data-ut="${t.id}"${sel.has(t.id) ? ' checked' : ''} style="width:21px;height:21px;margin:0;accent-color:#00a884">${utChip(t)}</label><span style="color:var(--mut);font-size:12px">${t.n} customer${t.n === 1 ? '' : 's'}</span><button type="button" data-ud="${t.id}" aria-label="Delete tag" style="border:0;background:none;font-size:15px;opacity:.55">🗑</button></div>`).join('') || `<div class="wx-sub" style="padding:8px 0">${tags.length ? 'No tag like that.' : 'No tags yet — type a name above to make your first one.'}</div>`)
          + `<div style="display:flex;gap:10px;margin-top:14px;position:sticky;bottom:0;background:var(--card,#fff);padding:8px 0 4px"><button type="button" class="wx-btn" data-x="no" style="flex:1;min-height:46px;border-radius:99px;background:#fff;color:#111827;border:1px solid #d1d5db;font-weight:700">Cancel</button><button type="button" class="wx-btn" data-x="save" style="flex:2;min-height:46px;border-radius:99px;background:#00a884;color:#fff;border:0;font-weight:800"${busy ? ' disabled' : ''}>Save · ${n} tag${n === 1 ? '' : 's'}</button></div>`;
        const qi = sh.body.querySelector('#wxUq'); qi.oninput = () => { q = qi.value; const pos = qi.selectionStart; draw(); const x = sh.body.querySelector('#wxUq'); x.focus(); x.setSelectionRange(pos, pos); };
        sh.body.querySelectorAll('[data-ut]').forEach((x) => { x.onchange = () => { const id = +x.dataset.ut; if (x.checked) sel.add(id); else sel.delete(id); draw(); }; });
        sh.body.querySelectorAll('[data-uc]').forEach((x) => { x.onclick = () => { color = +x.dataset.uc; draw(); const y = sh.body.querySelector('#wxUq'); if (y) y.focus(); }; });
        sh.body.querySelectorAll('[data-ux]').forEach((x) => { x.onclick = () => { creates.splice(+x.dataset.ux, 1); draw(); }; });
        const cr = sh.body.querySelector('#wxUcr'); if (cr) cr.onclick = () => { creates.push({ name: q.trim().slice(0, 30), color }); q = ''; draw(); const y = sh.body.querySelector('#wxUq'); if (y) y.focus(); };
        sh.body.querySelectorAll('[data-ud]').forEach((x) => { x.onclick = async () => { const t = tags.find((y) => y.id === +x.dataset.ud); if (!t || !confirm('Delete the tag “' + t.name + '”? It comes off all ' + t.n + ' customer' + (t.n === 1 ? '' : 's') + '.')) return; try { const r = await api.post('wa.g_utag_del', { id: t.id }); tags = r.tags || []; S.ut = tags; sel.delete(t.id); draw(); toast('Tag deleted'); } catch (e) { toast(e.message, true); } }; });
        sh.body.querySelector('[data-x=no]').onclick = () => sh.close();
        sh.body.querySelector('[data-x=save]').onclick = async function () { if (sel.size + creates.length > 10) { toast('A customer can have at most 10 tags.', true); return; } busy = true; this.disabled = true; this.textContent = 'Saving…'; try { const r = await api.post('wa.g_utag_set', { phone, ids: [...sel], create: creates }); sh.close(); toast('Tags saved ✓'); done(r); } catch (e) { toast(e.message, true); busy = false; draw(); } };
      };
      draw();
    }
    async function openCustomer() {
      const sh = sheet(S.cur.contact.name || pretty(S.cur.contact.phone)); sh.body.innerHTML = '<div class="wx-sk"></div>'; let d;
      try { d = S.cur.info && Date.now() - (S.cur.infoAt || 0) < 3e4 ? S.cur.info : await api.get('wa.g_customer', { phone: S.cur.phone }); S.cur.info = d; S.cur.infoAt = Date.now(); } catch (e) { sh.body.innerHTML = `<div class="wx-empty">${esc(e.message)}</div>`; return; }
      const n = d.numbers || {};
      const mountQ = () => { const b = sh.body.querySelector('#wxQt'); if (b) qReady(() => { if (window.WaQ && b.isConnected) WaQ.tags(b, { noTransfer: true, phone: d.phone || (S.cur && S.cur.phone), name: d.name || '', api, onTransferred: () => { sh.close(); closeChat(); toast('Transferred ✓'); } }); }); };
      const mountUt = async () => {
        const b = sh.body.querySelector('#wxUt'); if (!b) return; let mine = [], all = S.ut || [];
        try { const r = await api.get('wa.g_utags', { phone: d.phone }); S.ut = all = r.tags || []; mine = r.mine || []; } catch (e) { return; }
        const sync = () => { const c = (S.chats || []).find((x) => x.phone === d.phone); if (c) c.ut = mine.slice(); try { drawList(); } catch (e) { } };
        const paint = () => {
          b.innerHTML = `<div class="wx-card" style="padding:10px 12px"><div style="font-weight:800;font-size:13px;margin-bottom:6px">🏷 My tags</div>${mine.map((id) => all.find((t) => t.id === id)).filter(Boolean).map((t) => utChip(t, `<button type="button" data-ur="${t.id}" aria-label="Remove" style="border:0;background:rgba(255,255,255,.55);border-radius:50%;width:17px;height:17px;font-size:10px;line-height:17px;padding:0;color:inherit">✕</button>`)).join('')}<button type="button" id="wxUtAdd" style="min-height:30px;padding:0 11px;border:1.5px dashed #00a884;background:none;color:#00a884;border-radius:14px;font-weight:800;font-size:12.5px;margin-bottom:4px">＋ Tag</button></div>`;
          b.querySelectorAll('[data-ur]').forEach((x) => { x.onclick = async () => { const id = +x.dataset.ur; try { const r = await api.post('wa.g_utag_set', { phone: d.phone, ids: mine.filter((i) => i !== id) }); S.ut = all = r.tags || []; mine = r.mine || []; paint(); sync(); } catch (e) { toast(e.message, true); } }; });
          b.querySelector('#wxUtAdd').onclick = () => openUtPicker(d.phone, mine, all, (r) => { S.ut = all = r.tags || []; mine = r.mine || []; paint(); sync(); });
        };
        paint();
      };
      const mountCart = () => { const mo = sh.body.querySelector('#wxMoGo'); if (mo) mo.onclick = () => { sh.close(); openManual(); }; const b = sh.body.querySelector('#wxCtGo'); if (!b) return; b.onclick = () => { sh.close(); openCart(); }; chReady(() => { const st = sh.body.querySelector('#wxCtS'); if (window.WaCart && st && st.isConnected) WaCart.status(st, { phone: d.phone || (S.cur && S.cur.phone), name: d.name || '', api, onChange: () => { try { pollChat(); } catch (e) { } } }); }); };
      const draw = () => { sh.body.innerHTML = `<div id="wxCt2" style="margin:0 0 12px"><div style="font-size:11.5px;font-weight:800;color:#667781;text-transform:uppercase;letter-spacing:.4px;margin:0 0 6px">Other order tools</div><button class="wx-btn" id="wxCtGo" style="width:100%;min-height:44px">🛒 Chain cart</button><button class="wx-btn" id="wxMoGo" style="width:100%;min-height:44px;margin-top:6px">🧾 Manual order (QR / UPI / COD)</button><div id="wxCtS" style="margin-top:8px"></div></div><div id="wxUt" style="margin:0 0 12px"></div><div id="wxQt" style="margin:0 0 12px"></div><div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:6px">${d.badge && d.badge.t ? `<span class="wx-chip ${d.badge.k === 'vip' ? 'p' : d.badge.k === 'hot' ? 'r' : 'g'}">${esc(d.badge.t)}</span>` : ''}${(d.tags || []).map((t) => `<span class="wx-chip m">${esc(t.t)}</span>`).join('')}</div>
 <div class="wx-kv"><span>Phone</span><b><a href="tel:+91${d.phone}" style="color:inherit">${pretty(d.phone)}</a></b></div><div class="wx-kv"><span>Orders</span><b>${d.orders_n} · ${money(d.ltv)}</b></div>${d.ad ? `<div class="wx-kv"><span>Came from ad</span><b style="max-width:60%">${esc(d.ad)}</b></div>` : ''}${d.summary ? `<div class="wx-kv"><span>Claude summary</span><b style="max-width:65%;font-weight:600">${esc(d.summary)}</b></div>` : ''}
        ${n.why ? `<div class="wx-banner b" style="margin:8px 0">📱 ${esc(n.why)}</div>` : ''}
        ${(d.orders || []).length ? `<div class="wx-h" style="padding-left:0">Orders</div>${d.orders.map((o) => `<div class="wx-kv"><span>${esc(o.name || '#')} · ${esc(String(o.at || '').slice(0, 10))}</span><b>${money(o.total)} <span class="wx-chip ${o.paid ? 'g' : 'o'}">${esc(o.status || '')}</span></b></div>`).join('')}` : ''}
        ${(d.results || []).length ? `<div class="wx-h" style="padding-left:0">Earlier results</div>${d.results.map((r) => `<div class="wx-kv"><span>${esc(String(r.at).slice(0, 10))} · ${esc(r.by)}</span><b>${r.i} ${esc(r.t)}${r.note ? ' — ' + esc(r.note) : ''}</b></div>`).join('')}` : ''}
        <div class="wx-h" style="padding-left:0">Private notes</div>${(d.notes || []).map((x) => `<div class="wx-kv"><span>${esc(x.by)}${x.to ? ' → ' + esc(x.to) : ''}</span><b style="font-weight:600;max-width:70%">${esc(x.text)}</b></div>`).join('') || '<div class="wx-sub">No notes yet.</div>'}
        <textarea class="wx-in" id="wxNt" placeholder="Write a note for yourself or tag a colleague" style="min-height:54px"></textarea><div style="display:flex;gap:8px"><select class="wx-in" id="wxNm" style="margin:0"><option value="0">Only me</option>${(d.colleagues || []).map((p) => `<option value="${p.emp_id}">@ ${esc(p.name)}</option>`).join('')}</select><button class="wx-btn" id="wxNa">Save</button></div>`;
        mountUt(); mountQ(); mountCart(); $('#wxNa').onclick = async function () { const t = $('#wxNt').value.trim(); if (!t) return; this.disabled = true; try { await api.post('wa.g_note_add', { phone: d.phone, text: t, mention: +$('#wxNm').value }); d = await api.get('wa.g_customer', { phone: d.phone }); S.cur.info = d; draw(); toast('Saved ✓'); } catch (e) { toast(e.message, true); this.disabled = false; } };
      };
      draw();
    }

    // ---- finish: every chat ends with a result
    function openFinish() {
      const sh = sheet('How did this chat end?'); let code = '', remind = 0;
      const draw = () => { sh.body.innerHTML = `<div class="wx-res">${S.results.map((r) => `<button data-k="${r.k}" class="${code === r.k ? 'on' : ''}"><i>${r.i}</i>${esc(r.t)}</button>`).join('')}</div>
        ${code === 'order' ? '<label class="wx-lb">Order amount (₹) — optional</label><input class="wx-in" id="wxAm" inputmode="decimal" placeholder="e.g. 1499">' : ''}
        ${['later', 'price', 'info', 'no_reply'].includes(code) ? `<label class="wx-lb">Remind me</label><div class="wx-fo">${[[0, 'No'], [60, 'In 1 hour'], [180, 'In 3 hours'], [1440, 'Tomorrow'], [4320, 'In 3 days']].map(([m, l]) => `<button data-r="${m}" class="${remind === m ? 'on' : ''}">${l}</button>`).join('')}</div>` : ''}
        <label class="wx-lb">Note (optional)</label><textarea class="wx-in" id="wxFn" placeholder="e.g. wants a discount on 50ml"></textarea><button class="wx-btn" id="wxFd" style="width:100%;margin-top:8px" ${code ? '' : 'disabled'}>Save and close chat</button>`;
        $('#wxFd').onclick = save; };
      async function save() {
        const b = $('#wxFd'); b.disabled = true; b.textContent = 'Saving…'; const phone = S.cur.phone;
        try { const r = await api.post('wa.g_outcome', { phone, code, note: $('#wxFn').value.trim(), amount: +(($('#wxAm') || {}).value || 0), remind_mins: remind }); await api.post('wa.close', { phone }); sh.close(); S.stats = r.stats || S.stats; closeChat(); if (code === 'order') celebrate(); else toast('Chat closed ✓'); }
        catch (e) { toast(e.message, true); b.disabled = false; b.textContent = 'Save and close chat'; }
      }
      sh.body.onclick = (e) => { const k = e.target.closest('[data-k]'), r = e.target.closest('[data-r]'); if (k) { code = k.dataset.k; remind = 0; const n = ($('#wxFn') || {}).value, a = ($('#wxAm') || {}).value; draw(); if (n) $('#wxFn').value = n; if (a && $('#wxAm')) $('#wxAm').value = a; } else if (r) { remind = +r.dataset.r; const n = $('#wxFn').value; draw(); $('#wxFn').value = n; } };
      draw();
    }
    function celebrate() {
      chime(); const st = S.stats || {}, tg = S.cfg.target || 5, n = st.orders_today || 1, pc = Math.min(100, Math.round(100 * n / tg)); const w = document.createElement('div'); w.className = 'wx-win';
      w.innerHTML = `<div class="c"><div class="big">🎉</div><h2>Order #${n} today!</h2><div style="color:var(--mut);font-weight:600">${n >= tg ? 'Target reached — superb!' : (tg - n) + ' more to hit your target'}</div><div class="wx-bar2"><i style="width:0"></i></div><div style="display:flex;gap:8px;justify-content:center;margin:10px 0"><span class="wx-pill">🔥 Streak ${st.streak || 1}</span><span class="wx-pill">🏅 Rank ${st.rank || '—'}</span></div><button class="wx-btn" style="width:100%">Keep going</button></div>`;
      R.appendChild(w); for (let i = 0; i < 28; i++) { const c = document.createElement('span'); c.className = 'wx-cf'; c.textContent = ['🎊', '✨', '🟢', '⭐', '💚'][i % 5]; c.style.left = Math.random() * 100 + '%'; c.style.animationDuration = (1.6 + Math.random() * 1.6) + 's'; c.style.animationDelay = Math.random() * .5 + 's'; w.appendChild(c); }
      setTimeout(() => { const b = w.querySelector('.wx-bar2 i'); if (b) b.style.width = pc + '%'; }, 120); const done = () => { w.remove(); loadList(true); }; w.querySelector('button').onclick = done; setTimeout(done, 6000);
    }

    // ------------------------------------------------------------------ go
    drawTabs(); drawList(); loadList(false); loop(); firstGuide();
    { const wt = new URLSearchParams(location.search).get('tab'); if (wt === 'queries' || wt === 'history' || wt === 'me') setTab(wt); }
    const want = new URLSearchParams(location.search).get('phone'); if (want) setTimeout(() => openChat(String(want).replace(/\D/g, '').slice(-10)), 400);
    window.addEventListener('popstate', () => {
      if (S.popSkip) { S.popSkip--; if (!S.popSkip && S.pushAfter) pushChatState(); return; }   // our own history.back() after ✕ closed a sheet (then the chat's own entry is added)
      const tops = R.querySelectorAll('.wx-md'); if (tops.length) { tops[tops.length - 1]._shut ? tops[tops.length - 1]._shut() : tops[tops.length - 1].remove(); return; }
      if (S.cur && !(history.state && history.state.wxChat)) closeChat();
    });
  }
  window.WaApp = { start };
})();
