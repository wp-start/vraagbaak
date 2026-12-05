/* Live chat – beheer (inbox + bot-tester). */
(function () {
  'use strict';
  var A = window.WPSLC_ADMIN || {};

  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) { n.className = cls; }
    if (text != null) { n.textContent = text; }
    return n;
  }
  function api(path, body) {
    return fetch(A.api + path, {
      method: body ? 'POST' : 'GET',
      credentials: 'same-origin',
      headers: { 'X-WP-Nonce': A.nonce, 'Content-Type': 'application/json' },
      body: body ? JSON.stringify(body) : undefined
    }).then(function (r) {
      return r.json().then(function (d) { if (!r.ok) { throw new Error(d.error || d.message || r.status); } return d; });
    });
  }

  /* ---------------- Bot-tester (FAQ-pagina) ---------------- */
  var testIn = document.getElementById('wpslc-test-input');
  if (testIn && window.WPSLCMatcher) {
    var m = new window.WPSLCMatcher.Matcher(A.faqs || [], { threshold: A.threshold });
    var out = document.getElementById('wpslc-test-out');
    testIn.addEventListener('input', function () {
      out.textContent = '';
      var q = testIn.value.trim();
      if (!q) { return; }
      var intent = window.WPSLCMatcher.intent(q);
      if (intent) { out.appendChild(el('p', null, 'Herkend als: ' + ({ human: 'vraag om medewerker', thanks: 'bedankje', greeting: 'begroeting' })[intent])); return; }
      var r = m.match(q);
      var p = el('p', r.confident ? 'wpslc-ok' : 'wpslc-warn');
      p.textContent = r.confident ? '✓ Bot antwoordt met: ' : (r.best ? '? Bot twijfelt en vraagt "bedoel je…": ' : '✗ Geen antwoord, klant wordt doorverbonden.');
      if (r.best) {
        var a = el('a', null, r.best.question);
        a.href = A.faqUrl + '&action=edit&id=' + r.best.id;
        p.appendChild(a);
        p.appendChild(document.createTextNode('  (score ' + r.score + ')'));
      }
      out.appendChild(p);
      if (r.suggestions.length) {
        out.appendChild(el('p', 'wpslc-sub', (r.confident ? 'Ook getoond: ' : 'Suggesties: ') + r.suggestions.map(function (f) { return f.question; }).join(' · ')));
      }
    });
  }

  /* ---------------- Inbox ---------------- */
  var listEl = document.getElementById('wpslc-convs');
  if (!listEl) { return; }
  var convEl = document.getElementById('wpslc-conv');
  var filterEl = document.getElementById('wpslc-filter');
  var current = 0, lastId = 0, lastUnread = -1, convTimer = null, baseTitle = document.title;

  function beep() {
    try {
      var ctx = new (window.AudioContext || window.webkitAudioContext)();
      var o = ctx.createOscillator(), g = ctx.createGain();
      o.connect(g); g.connect(ctx.destination);
      o.frequency.value = 880; g.gain.value = 0.08;
      o.start(); o.stop(ctx.currentTime + 0.18);
    } catch (e) {}
  }
  var notifyBtn = document.getElementById('wpslc-notify-btn');
  if (notifyBtn) {
    if (!('Notification' in window) || Notification.permission === 'granted') { notifyBtn.hidden = true; }
    notifyBtn.addEventListener('click', function () {
      Notification.requestPermission().then(function (p) { if (p === 'granted') { notifyBtn.hidden = true; } });
    });
  }

  function loadList() {
    api('convs?status=' + encodeURIComponent(filterEl.value)).then(function (d) {
      listEl.textContent = '';
      if (!d.convs.length) { listEl.appendChild(el('li', 'wpslc-empty', 'Geen gesprekken.')); }
      d.convs.forEach(function (c) {
        var li = el('li', (c.unread ? 'wpslc-unread ' : '') + (c.id === current ? 'wpslc-active' : ''));
        li.tabIndex = 0;
        var top = el('div', 'wpslc-li-top');
        top.appendChild(el('strong', null, c.name || c.email));
        top.appendChild(el('span', 'wpslc-sub', c.updated));
        li.appendChild(top);
        li.appendChild(el('div', 'wpslc-li-prev', c.preview));
        li.appendChild(el('span', 'wpslc-tag wpslc-st-' + c.status, ({ open: 'open', answered: 'beantwoord', closed: 'gesloten' })[c.status] || c.status));
        li.addEventListener('click', function () { openConv(c.id); });
        li.addEventListener('keydown', function (e) { if (e.key === 'Enter') { openConv(c.id); } });
        listEl.appendChild(li);
      });
      if (lastUnread >= 0 && d.unread > lastUnread) {
        beep();
        if (window.Notification && Notification.permission === 'granted') {
          new Notification('Nieuwe chat' + (WPSLC_ADMIN.siteName ? ' op ' + WPSLC_ADMIN.siteName : ''), { body: (d.convs[0] && d.convs[0].preview) || '' });
        }
      }
      lastUnread = d.unread;
      document.title = (d.unread ? '(' + d.unread + ') ' : '') + baseTitle;
    }).catch(function () {});
  }

  function msgRow(m) {
    var row = el('div', 'wpslc-amsg wpslc-a-' + m.from);
    var who = ({ customer: 'Klant', bot: 'Bot', agent: 'Medewerker', system: '' })[m.from];
    if (who) { row.appendChild(el('span', 'wpslc-sub', who + ' · ' + m.time)); }
    row.appendChild(el('div', 'wpslc-abubble', m.text));
    return row;
  }

  function openConv(id) {
    current = id; lastId = 0;
    if (convTimer) { clearInterval(convTimer); }
    convEl.textContent = 'Laden…';
    api('conv/' + id).then(function (d) {
      convEl.textContent = '';
      var c = d.conv;

      var head = el('div', 'wpslc-chead');
      var info = el('div');
      info.appendChild(el('h2', null, c.name || 'Klant'));
      if (c.email) { var mail = el('a', null, c.email); mail.href = 'mailto:' + c.email; info.appendChild(mail); }
      if (c.phone) {
        if (c.email) { info.appendChild(el('span', 'wpslc-sub', ' · ')); }
        var tel = el('a', null, '📞 ' + c.phone); tel.href = 'tel:' + c.phone.replace(/[^0-9+]/g, ''); info.appendChild(tel);
      }
      info.appendChild(el('span', 'wpslc-sub', '  · gestart ' + c.created));
      if (c.page) {
        var pg = el('a', 'wpslc-sub', ' · pagina'); pg.href = c.page; pg.target = '_blank'; pg.rel = 'noopener';
        info.appendChild(pg);
      }
      head.appendChild(info);
      var actions = el('div', 'wpslc-cactions');
      [['answered', 'Markeer beantwoord'], ['closed', 'Gesprek sluiten'], ['open', 'Heropenen']].forEach(function (s) {
        if (s[0] === c.status) { return; }
        var b = el('button', 'button', s[1]);
        b.type = 'button';
        b.addEventListener('click', function () { api('conv/' + id + '/status', { status: s[0] }).then(function () { openConv(id); loadList(); }); });
        actions.appendChild(b);
      });
      head.appendChild(actions);
      convEl.appendChild(head);

      var log = el('div', 'wpslc-alog');
      convEl.appendChild(log);
      function addMsgs(list) {
        list.forEach(function (m) { lastId = Math.max(lastId, m.id); log.appendChild(msgRow(m)); });
        if (list.length) { log.scrollTop = log.scrollHeight; }
      }
      addMsgs(d.messages);

      /* antwoordformulier */
      var f = el('form', 'wpslc-reply');
      var ta = el('textarea'); ta.rows = 4; ta.placeholder = 'Typ je antwoord… (Ctrl+Enter = versturen)'; ta.required = true;
      f.appendChild(ta);

      var opts = el('div', 'wpslc-ropts');
      var mailLbl = el('label'); var mailCb = el('input'); mailCb.type = 'checkbox'; mailCb.checked = true;
      mailLbl.appendChild(mailCb); mailLbl.appendChild(document.createTextNode(' Ook mailen naar klant'));
      var learnLbl = el('label'); var learnCb = el('input'); learnCb.type = 'checkbox'; learnCb.checked = true;
      learnLbl.appendChild(learnCb); learnLbl.appendChild(document.createTextNode(' Leer dit antwoord aan de bot'));
      opts.appendChild(mailLbl); opts.appendChild(learnLbl);
      f.appendChild(opts);

      var learn = el('fieldset', 'wpslc-learnbox');
      learn.appendChild(el('legend', null, 'Zodat de bot deze vraag voortaan zelf beantwoordt'));
      var modeNew = el('label'); var rNew = el('input'); rNew.type = 'radio'; rNew.name = 'wpslc-lm'; rNew.checked = true;
      modeNew.appendChild(rNew); modeNew.appendChild(document.createTextNode(' Nieuwe vraag (mijn antwoord wordt het bot-antwoord)'));
      var modeOld = el('label'); var rOld = el('input'); rOld.type = 'radio'; rOld.name = 'wpslc-lm';
      modeOld.appendChild(rOld); modeOld.appendChild(document.createTextNode(' Antwoord staat er al in, koppel aan: '));
      var sel = el('select');
      sel.appendChild(el('option', null, '— kies bestaande vraag —')).value = '';
      (A.faqs || []).forEach(function (q) { var o = el('option', null, q.question); o.value = q.id; sel.appendChild(o); });
      modeOld.appendChild(sel);
      var qIn = el('input'); qIn.type = 'text'; qIn.value = d.question || ''; qIn.placeholder = 'Vraag';
      var tIn = el('input'); tIn.type = 'text'; tIn.value = d.triggers || ''; tIn.placeholder = 'triggerwoorden, komma gescheiden';
      var ql = el('label', 'wpslc-block'); ql.appendChild(el('span', null, 'Vraag')); ql.appendChild(qIn);
      var tl = el('label', 'wpslc-block'); tl.appendChild(el('span', null, 'Triggerwoorden')); tl.appendChild(tIn);
      learn.appendChild(modeNew); learn.appendChild(modeOld); learn.appendChild(ql); learn.appendChild(tl);
      f.appendChild(learn);
      sel.addEventListener('change', function () { rOld.checked = true; ql.hidden = true; });
      rNew.addEventListener('change', function () { ql.hidden = false; });
      rOld.addEventListener('change', function () { ql.hidden = true; });
      learnCb.addEventListener('change', function () { learn.hidden = !learnCb.checked; });

      var status = el('span', 'wpslc-sub');
      var send = el('button', 'button button-primary', 'Verstuur');
      send.type = 'submit';
      var bar = el('div', 'wpslc-rbar'); bar.appendChild(send); bar.appendChild(status);
      f.appendChild(bar);

      ta.addEventListener('keydown', function (e) { if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { f.requestSubmit(); } });
      f.addEventListener('submit', function (e) {
        e.preventDefault();
        var text = ta.value.trim();
        if (!text) { return; }
        var body = { text: text, mail: mailCb.checked };
        if (learnCb.checked) {
          if (rOld.checked && !sel.value) { status.textContent = 'Kies een bestaande vraag of zet "leer aan de bot" uit.'; return; }
          body.learn = rOld.checked ? { faq_id: +sel.value, triggers: tIn.value, question: 'koppel' } :
            { question: qIn.value.trim(), triggers: tIn.value, answer: text };
          if (!body.learn.question) { status.textContent = 'Vul de vraag in voor de bot.'; return; }
        }
        send.disabled = true; status.textContent = 'Versturen…';
        api('conv/' + id + '/reply', body).then(function (r) {
          ta.value = ''; send.disabled = false;
          status.textContent = 'Verstuurd' + (r.mailed ? ' en gemaild' : '') + (r.faq_id ? ' · bot heeft het geleerd ✓' : '');
          if (r.faq_id) { learnCb.checked = false; learn.hidden = true; }
          poll(); loadList();
        }).catch(function (x) { send.disabled = false; status.textContent = 'Mislukt: ' + x.message; });
      });
      convEl.appendChild(f);
      ta.focus();

      function poll() {
        if (current !== id) { return; }
        api('conv/' + id + '?after=' + lastId).then(function (u) { addMsgs(u.messages); }).catch(function () {});
      }
      convTimer = setInterval(poll, 3000);
      loadList();
    }).catch(function (x) { convEl.textContent = 'Kon gesprek niet laden: ' + x.message; });
  }

  filterEl.addEventListener('change', loadList);
  loadList();
  setInterval(loadList, 5000);
  if (A.openConv) { openConv(A.openConv); }
})();
