/* 🏦 Bank details: type once, then CHECK by typing again (owner 2 Dec: "the second box was just copied, nothing was checked").
 *  - the first account box is hidden like a password (dots) and can not be copied
 *  - the second box can not be pasted or dropped into: it must be typed by hand; it says live "✓ same" / "✗ not the same"
 *  - the IFSC is looked up in the public IFSC list (Razorpay's free IFSC service): ✓ bank + branch + city, the bank name fills by itself; ✗ = no such IFSC
 * bvSetup({ a, a2, ifsc, bank, hint }) → { ok(): '' when all fine, else the problem } */
(function () {
  const $ = (x) => (typeof x === 'string' ? document.getElementById(x) : x);
  const mk = (after) => { const d = document.createElement('div'); d.style.cssText = 'font-size:12.5px;margin-top:4px;min-height:16px;font-weight:600'; after.insertAdjacentElement('afterend', d); return d; };
  window.bvSetup = function (o) {
    const a = $(o.a), a2 = $(o.a2), fi = $(o.ifsc), fb = o.bank ? $(o.bank) : null;
    const st = { ifsc: '', ifscOk: null, ifscInfo: '' };
    // 1st box: dots + a 👁 to look once, no copy
    a.type = 'password'; a.setAttribute('autocomplete', 'new-password'); a.setAttribute('inputmode', 'numeric');
    const eye = document.createElement('button'); eye.type = 'button'; eye.textContent = '👁 show'; eye.style.cssText = 'width:auto;min-height:0;margin-top:4px;padding:3px 10px;font-size:12px;border:1px solid #d5d9e0;border-radius:99px;background:#fff;cursor:pointer;color:#374151';
    a.insertAdjacentElement('afterend', eye);
    eye.onclick = () => { a.type = a.type === 'password' ? 'text' : 'password'; eye.textContent = a.type === 'password' ? '👁 show' : '🙈 hide'; };
    ['copy', 'cut'].forEach((ev) => a.addEventListener(ev, (e) => { e.preventDefault(); }));
    // 2nd box: typed by hand only
    a2.setAttribute('autocomplete', 'off'); a2.setAttribute('inputmode', 'numeric'); a2.placeholder = 'Type the account number again (no paste)';
    const m2 = mk(a2);
    ['paste', 'drop'].forEach((ev) => a2.addEventListener(ev, (e) => { e.preventDefault(); m2.style.color = '#b42318'; m2.textContent = '✋ Do not paste — type the account number again by hand, so a mistake is caught.'; }));
    const clean = (v) => String(v || '').replace(/\s+/g, '');
    const check2 = () => {
      const x = clean(a.value), y = clean(a2.value);
      if (!y) { m2.textContent = ''; return; }
      if (x === y) { m2.style.color = '#0f7a4f'; m2.textContent = '✓ Both account numbers are the same'; }
      else if (x.startsWith(y)) { m2.style.color = '#6b7280'; m2.textContent = '… keep typing (' + y.length + ' of ' + x.length + ' digits)'; }
      else { m2.style.color = '#b42318'; m2.textContent = '✗ Not the same as the first box — check the digits'; }
    };
    a.addEventListener('input', check2); a2.addEventListener('input', check2);
    // IFSC: look it up
    const mi = mk(fi);
    const look = async () => {
      const v = clean(fi.value).toUpperCase(); if (fi.value !== v) fi.value = v;
      if (v === st.ifsc) return; st.ifsc = v; st.ifscOk = null; st.ifscInfo = '';
      if (!v) { mi.textContent = ''; return; }
      if (!/^[A-Z]{4}0[A-Z0-9]{6}$/.test(v)) { mi.style.color = v.length >= 11 ? '#b42318' : '#6b7280'; mi.textContent = v.length >= 11 ? '✗ Looks wrong: 4 letters, then 0, then 6 (like SBIN0001234)' : '… ' + v.length + ' of 11'; return; }
      mi.style.color = '#6b7280'; mi.textContent = 'Checking the IFSC…';
      try {
        const r = await fetch('https://ifsc.razorpay.com/' + encodeURIComponent(v));
        if (st.ifsc !== v) return;
        if (r.status === 404) { st.ifscOk = false; mi.style.color = '#b42318'; mi.textContent = '✗ No bank branch has this IFSC — check it on the cheque book / passbook'; return; }
        if (!r.ok) throw new Error('x');
        const j = await r.json(); if (st.ifsc !== v) return;
        st.ifscOk = true; st.ifscInfo = [j.BANK, j.BRANCH, j.CITY].filter(Boolean).join(' · ');
        mi.style.color = '#0f7a4f'; mi.textContent = '✓ ' + st.ifscInfo;
        if (fb && j.BANK && !fb.value.trim()) fb.value = j.BANK;
      } catch (e) { if (st.ifsc === v) { st.ifscOk = null; mi.style.color = '#6b7280'; mi.textContent = 'Could not check the IFSC just now (internet) — the format is right.'; } }
    };
    fi.addEventListener('input', () => { clearTimeout(st.t); st.t = setTimeout(look, 350); });
    fi.addEventListener('blur', look);
    if (fi.value) look();
    return {
      ok() {
        const x = clean(a.value), y = clean(a2.value);
        if (!/^\d{6,20}$/.test(x)) return 'The account number has only digits (6 to 20).';
        if (!y) return 'Type the account number again in the second box.';
        if (x !== y) return 'The two account numbers are not the same — check the digits.';
        const v = clean(fi.value).toUpperCase();
        if (!/^[A-Z]{4}0[A-Z0-9]{6}$/.test(v)) return 'The IFSC code looks wrong (like SBIN0001234).';
        if (st.ifsc === v && st.ifscOk === false) return 'This IFSC does not belong to any bank branch — check it.';
        return '';
      },
      info() { return st.ifscInfo; },
    };
  };
})();
