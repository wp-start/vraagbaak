/*!
 * Live chat – widget.
 * Bot beantwoordt veelgestelde vragen op triggerwoorden; lukt dat niet, dan kan de klant
 * doorverbinden met een medewerker. Alle tekst wordt via textContent gezet (geen HTML-injectie).
 */
(function () {
  'use strict';

  var CFG = window.WPSLC_CFG || {};
  var M = window.WPSLCMatcher;
  if (!CFG.api || !M) { return; }

  var LS_KEY = 'wpslc_state_v1';
  var FAQ_KEY = 'wpslc_faq_v1';
  var MAX_STORED = 60;

  // Vaste teksten in de je-vorm; met de instelling "Aanspreekvorm: u" toont de chat de u-vorm.
  var FORMAL = {
      "Typ je vraag…": "Typ uw vraag…",
      "Je bericht": "Uw bericht",
      "Heb je hier iets aan?": "Heeft u hier iets aan?",
      "Bedankt voor je feedback.": "Bedankt voor uw feedback.",
      "Jammer dat dit je niet verder helpt. Zal ik je doorverbinden met een medewerker?": "Jammer dat dit u niet verder helpt. Zal ik u doorverbinden met een medewerker?",
      "Hoi! Waar kan ik je mee helpen?": "Goedendag! Waarmee kan ik u helpen?",
      "Graag gedaan! Kan ik je nog ergens anders mee helpen?": "Graag gedaan! Kan ik u nog ergens anders mee helpen?",
      "Misschien zoek je ook:": "Misschien zoekt u ook:",
      "Ik weet niet zeker of ik je goed begrijp. Bedoel je een van deze vragen?": "Ik weet niet zeker of ik u goed begrijp. Bedoelt u een van deze vragen?",
      "Op die vraag heb ik nog geen antwoord. Een medewerker helpt je graag verder.": "Op die vraag heb ik nog geen antwoord. Een medewerker helpt u graag verder.",
      "Ik kan de antwoorden nu even niet laden. Een medewerker helpt je graag.": "Ik kan de antwoorden nu even niet laden. Een medewerker helpt u graag.",
      "Ik verbind je door met een medewerker. Laat je e-mailadres of telefoonnummer achter, dan nemen we contact met je op, ook als je de chat sluit.": "Ik verbind u door met een medewerker. Laat uw e-mailadres of telefoonnummer achter, dan nemen we contact met u op, ook als u de chat sluit.",
      "Er is nu geen medewerker online. Laat je vraag en je e-mailadres of telefoonnummer achter, dan nemen we zo snel mogelijk contact met je op.": "Er is nu geen medewerker online. Laat uw vraag en uw e-mailadres of telefoonnummer achter, dan nemen we zo snel mogelijk contact met u op.",
      "Wil je dat we contact met je opnemen? Laat je e-mailadres of telefoonnummer achter.": "Wilt u dat we contact met u opnemen? Laat uw e-mailadres of telefoonnummer achter.",
      "Naam (mag ook alleen je voornaam)": "Naam (alleen uw voornaam mag ook)",
      "Je vraag *": "Uw vraag *",
      "We gebruiken je gegevens alleen om je vraag te beantwoorden. ": "We gebruiken uw gegevens alleen om uw vraag te beantwoorden. ",
      "Dit gesprek bestaat niet meer. Stel je vraag gerust opnieuw.": "Dit gesprek bestaat niet meer. Stel uw vraag gerust opnieuw.",
      "Je bericht kon niet worden verstuurd. Probeer het nog eens.": "Uw bericht kon niet worden verstuurd. Probeer het nog eens.",
      "Wat is je vraag?": "Wat is uw vraag?",
      "Bedankt! We nemen zo snel mogelijk contact met je op.": "Dank u wel! We nemen zo snel mogelijk contact met u op.",
      "Neem contact met me op": "Neem contact met mij op"
  };
  function T(s) { return (CFG.formal && FORMAL[s]) || s; }

  /* ---------------- opslag ---------------- */
  function load() {
    // Bewaard gesprek vervalt na 24 uur, zodat een volgende gebruiker van hetzelfde apparaat het niet ziet.
    try {
      var s = JSON.parse(localStorage.getItem(LS_KEY));
      if (s && s.t && Date.now() - s.t < 24 * 60 * 60 * 1000) { return s; }
      localStorage.removeItem(LS_KEY);
    } catch (e) { /* opslag niet beschikbaar */ }
    return null;
  }
  function save() {
    try {
      state.msgs = state.msgs.slice(-MAX_STORED);
      state.t = Date.now();
      localStorage.setItem(LS_KEY, JSON.stringify(state));
    } catch (e) { /* privévenster of opslag geblokkeerd: chat werkt gewoon zonder geheugen */ }
  }
  var state = load() || {};
  state.msgs = state.msgs || [];
  state.mode = state.token ? 'live' : 'bot';
  state.lastId = state.lastId || 0;
  state.unread = state.unread || 0;

  var matcher = null, faqById = {}, online = false, pendingUnsure = null, pollTimer = null;

  /* ---------------- netwerk ---------------- */
  function api(path, opts) {
    opts = opts || {};
    var init = { method: opts.method || 'GET', credentials: 'omit', headers: {} };
    if (opts.body) {
      init.headers['Content-Type'] = 'application/json';
      init.body = JSON.stringify(opts.body);
    }
    return fetch(CFG.api + path, init).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (data) {
        if (!r.ok) { var err = new Error(data.error || ('HTTP ' + r.status)); err.status = r.status; throw err; }
        return data;
      });
    });
  }
  function event(type, data) {
    var body = { type: type };
    for (var k in data) { if (Object.prototype.hasOwnProperty.call(data, k)) { body[k] = data[k]; } }
    api('event', { method: 'POST', body: body }).catch(function () {});
  }
  function flushUnsure() {
    if (pendingUnsure) { event('unmatched', { text: pendingUnsure }); pendingUnsure = null; }
  }

  function loadFaqs() {
    if (matcher) { return Promise.resolve(); }
    var cached = null;
    try { cached = JSON.parse(sessionStorage.getItem(FAQ_KEY)); } catch (e) { cached = null; }
    var fresh = cached && (Date.now() - cached.t < 5 * 60 * 1000) ? Promise.resolve(cached.data) :
      api('faq').then(function (data) {
        try { sessionStorage.setItem(FAQ_KEY, JSON.stringify({ t: Date.now(), data: data })); } catch (e) {}
        return data;
      });
    return fresh.then(function (data) {
      matcher = new M.Matcher(data.faqs || [], { threshold: CFG.threshold || 2.5 });
      (data.faqs || []).forEach(function (f) { faqById[f.id] = f; });
      setOnline(!!data.online);
    });
  }

  /* ---------------- DOM-hulpjes ---------------- */
  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) { n.className = cls; }
    if (text != null) { n.textContent = text; }
    return n;
  }
  // Tekst met klikbare links/e-mailadressen, veilig opgebouwd.
  function rich(text) {
    var frag = document.createDocumentFragment();
    var re = /(https?:\/\/[^\s<>"']+[^\s<>"'.,;:!?)]|[\w.+-]+@[\w-]+\.[\w.-]*\w)/g;
    String(text).split('\n').forEach(function (line, i) {
      if (i) { frag.appendChild(document.createElement('br')); }
      var last = 0, m;
      while ((m = re.exec(line))) {
        if (m.index > last) { frag.appendChild(document.createTextNode(line.slice(last, m.index))); }
        var a = el('a', null, m[0]);
        a.href = m[0].indexOf('@') > 0 && m[0].indexOf('http') !== 0 ? 'mailto:' + m[0] : m[0];
        if (a.href.indexOf('mailto:') !== 0) { a.target = '_blank'; a.rel = 'noopener'; }
        frag.appendChild(a);
        last = m.index + m[0].length;
      }
      if (last < line.length) { frag.appendChild(document.createTextNode(line.slice(last))); }
    });
    return frag;
  }

  /* ---------------- opbouw widget ---------------- */
  var root = el('div', 'wpslc-root');
  if (CFG.accent) { root.style.setProperty('--wpslc-accent', CFG.accent); }
  if (CFG.header) { root.style.setProperty('--wpslc-head', CFG.header); }

  var launcher = el('button', 'wpslc-launcher');
  launcher.type = 'button';
  launcher.setAttribute('aria-label', 'Open de chat');
  launcher.setAttribute('aria-expanded', 'false');
  launcher.innerHTML = '<svg viewBox="0 0 24 24" width="26" height="26" aria-hidden="true"><path fill="currentColor" d="M12 3C6.5 3 2 6.9 2 11.6c0 2.4 1.2 4.6 3.1 6.1L4.4 21l3.9-2c1.2.4 2.4.6 3.7.6 5.5 0 10-3.9 10-8.6S17.5 3 12 3Z"/></svg>';
  var badge = el('span', 'wpslc-badge');
  badge.hidden = true;
  launcher.appendChild(badge);

  var panel = el('section', 'wpslc-panel');
  panel.setAttribute('role', 'dialog');
  panel.setAttribute('aria-label', 'Chat met ' + (CFG.botName || 'Chat'));
  panel.hidden = true;

  var head = el('header', 'wpslc-head');
  var titleWrap = el('div', 'wpslc-title');
  titleWrap.appendChild(el('strong', null, CFG.botName || 'Chat'));
  var status = el('span', 'wpslc-status');
  var dot = el('i');
  var statusText = el('span');
  status.appendChild(dot); status.appendChild(statusText);
  titleWrap.appendChild(status);
  var closeBtn = el('button', 'wpslc-close');
  closeBtn.type = 'button';
  closeBtn.setAttribute('aria-label', 'Chat sluiten');
  closeBtn.innerHTML = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>';
  head.appendChild(titleWrap); head.appendChild(closeBtn);

  var log = el('div', 'wpslc-log');
  log.setAttribute('role', 'log');
  log.setAttribute('aria-live', 'polite');

  var form = el('form', 'wpslc-input');
  var input = el('textarea');
  input.rows = 1;
  input.maxLength = 1000;
  input.placeholder = T('Typ je vraag…');
  input.setAttribute('aria-label', T('Je bericht'));
  var send = el('button', 'wpslc-send');
  send.type = 'submit';
  send.setAttribute('aria-label', 'Verstuur');
  send.innerHTML = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path fill="currentColor" d="M3.4 20.4 21 12 3.4 3.6 3.4 10l12.6 2-12.6 2z"/></svg>';
  form.appendChild(input); form.appendChild(send);

  var foot = el('div', 'wpslc-foot');
  var humanLink = el('button', 'wpslc-linkbtn', 'Liever een medewerker spreken?');
  humanLink.type = 'button';
  foot.appendChild(humanLink);

  panel.appendChild(head); panel.appendChild(log); panel.appendChild(form); panel.appendChild(foot);
  root.appendChild(panel); root.appendChild(launcher);

  function mount() { document.body.appendChild(root); }
  if (document.body) { mount(); } else { document.addEventListener('DOMContentLoaded', mount); }

  function setOnline(v) {
    online = v;
    dot.className = v ? 'on' : '';
    if (state.mode === 'live') {
      statusText.textContent = v ? 'Medewerker online' : 'Medewerker reageert per e-mail';
    } else {
      statusText.textContent = v ? 'Assistent · medewerker online' : 'Assistent · direct antwoord';
    }
  }

  function scrollDown() { log.scrollTop = log.scrollHeight; }

  /* ---------------- berichten ---------------- */
  function renderMsg(m) {
    var row = el('div', 'wpslc-msg wpslc-' + m.from);
    var bubble = el('div', 'wpslc-bubble');
    // Alleen teksten van de site zelf krijgen klikbare links; tekst van bezoekers blijft platte tekst.
    if (m.from === 'customer') { bubble.textContent = m.text; } else { bubble.appendChild(rich(m.text)); }
    row.appendChild(bubble);
    if (m.from === 'bot' && m.link) {
      var more = el('a', 'wpslc-more', 'Lees meer');
      more.href = m.link;
      bubble.appendChild(document.createElement('br'));
      bubble.appendChild(more);
    }
    if (m.from === 'agent') { row.insertBefore(el('span', 'wpslc-who', 'Medewerker'), bubble); }
    log.appendChild(row);
    scrollDown();
    return row;
  }

  function add(from, text, extra) {
    var m = { from: from, text: text };
    if (extra) { for (var k in extra) { if (Object.prototype.hasOwnProperty.call(extra, k)) { m[k] = extra[k]; } } }
    state.msgs.push(m);
    save();
    return renderMsg(m);
  }

  function chips(list, onPick) {
    var wrap = el('div', 'wpslc-chips');
    list.forEach(function (item) {
      var b = el('button', 'wpslc-chip' + (item.primary ? ' wpslc-chip-primary' : ''), item.label);
      b.type = 'button';
      b.addEventListener('click', function () {
        wrap.remove();
        onPick(item);
      });
      wrap.appendChild(b);
    });
    log.appendChild(wrap);
    scrollDown();
    return wrap;
  }

  function clearTransient() {
    var t = log.querySelectorAll('.wpslc-chips, .wpslc-card');
    for (var i = 0; i < t.length; i++) { t[i].remove(); }
  }

  /* ---------------- bot-logica ---------------- */
  function answer(faq, question, how) {
    var row = add('bot', faq.answer, { link: faq.link || '', faqId: faq.id });
    event(how === 'picked' ? 'picked' : 'answered', { faq_id: faq.id, text: question });

    var fb = el('div', 'wpslc-feedback');
    fb.appendChild(el('span', null, T('Heb je hier iets aan?')));
    var up = el('button', null, '👍'); up.type = 'button'; up.setAttribute('aria-label', 'Ja, dit helpt');
    var down = el('button', null, '👎'); down.type = 'button'; down.setAttribute('aria-label', 'Nee, dit helpt niet');
    fb.appendChild(up); fb.appendChild(down);
    row.appendChild(fb);
    up.addEventListener('click', function () { fb.textContent = 'Fijn, bedankt!'; });
    down.addEventListener('click', function () {
      fb.textContent = T('Bedankt voor je feedback.');
      event('unhelpful', { faq_id: faq.id, text: question });
      add('bot', T('Jammer dat dit je niet verder helpt. Zal ik je doorverbinden met een medewerker?'));
      offerHuman(question);
    });
    // Verkoopvragen (prijs, offerte, afspraak): meteen de mogelijkheid om contactgegevens achter te laten.
    if (faq.action === 'contact' && !state.token) {
      showHandoffForm(question, { contact: true });
    }
  }

  function offerHuman(question) {
    chips([
      { label: 'Ja, verbind me door', primary: true },
      { label: 'Nee, ik stel een andere vraag' }
    ], function (it) {
      if (it.primary) { showHandoffForm(question); }
      else { input.focus(); }
    });
  }

  function showPopular() {
    var pop = (CFG.popular || []).map(function (q) { return { label: q }; });
    if (pop.length) { chips(pop, function (it) { ask(it.label); }); }
  }

  function ask(text) {
    text = String(text || '').trim();
    if (!text) { return; }
    clearTransient();
    add('customer', text);

    if (state.mode === 'live') { sendLive(text); return; }

    flushUnsure();
    var intent = M.intent(text);
    if (intent === 'greeting') {
      add('bot', T('Hoi! Waar kan ik je mee helpen?'));
      showPopular();
      return;
    }
    if (intent === 'thanks') {
      add('bot', T('Graag gedaan! Kan ik je nog ergens anders mee helpen?'));
      return;
    }
    if (intent === 'human') {
      showHandoffForm(state.lastQuestion || '');
      return;
    }

    state.lastQuestion = text;
    loadFaqs().then(function () {
      var r = matcher.match(text);
      if (r.confident) {
        answer(r.best, text, 'answered');
        if (r.suggestions.length) {
          var also = el('div', 'wpslc-hint', T('Misschien zoek je ook:'));
          log.appendChild(also);
          var c = chips(r.suggestions.map(function (f) { return { label: f.question, faq: f }; }), function (it) {
            also.remove();
            add('customer', it.faq.question);
            answer(it.faq, it.faq.question, 'answered');
          });
          c.insertBefore(also, c.firstChild);
        }
        return;
      }
      if (r.suggestions.length) {
        pendingUnsure = text;
        add('bot', T('Ik weet niet zeker of ik je goed begrijp. Bedoel je een van deze vragen?'));
        var list = r.suggestions.slice(0, 3).map(function (f) { return { label: f.question, faq: f }; });
        list.push({ label: 'Nee, ik wil een medewerker', primary: true });
        chips(list, function (it) {
          if (it.faq) {
            pendingUnsure = null;
            add('customer', it.faq.question);
            answer(it.faq, text, 'picked');
          } else {
            flushUnsure();
            showHandoffForm(text);
          }
        });
        return;
      }
      event('unmatched', { text: text });
      add('bot', T('Op die vraag heb ik nog geen antwoord. Een medewerker helpt je graag verder.'));
      offerHuman(text);
    }).catch(function () {
      add('bot', T('Ik kan de antwoorden nu even niet laden. Een medewerker helpt je graag.'));
      offerHuman(text);
    });
  }

  /* ---------------- doorverbinden ---------------- */
  function showHandoffForm(question, opts) {
    opts = opts || {};
    clearTransient();
    add('bot', opts.contact ? T('Wil je dat we contact met je opnemen? Laat je e-mailadres of telefoonnummer achter.') : online ?
      T('Ik verbind je door met een medewerker. Laat je e-mailadres of telefoonnummer achter, dan nemen we contact met je op, ook als je de chat sluit.') :
      T('Er is nu geen medewerker online. Laat je vraag en je e-mailadres of telefoonnummer achter, dan nemen we zo snel mogelijk contact met je op.'));

    var card = el('form', 'wpslc-card');
    card.noValidate = true;
    function field(label, node) {
      var l = el('label', 'wpslc-field');
      l.appendChild(el('span', null, label));
      l.appendChild(node);
      card.appendChild(l);
      return node;
    }
    var name = field(T('Naam (mag ook alleen je voornaam)'), el('input'));
    name.autocomplete = 'given-name'; name.maxLength = 100;
    // Eén veld: e-mailadres óf telefoonnummer, wat de klant het liefst heeft.
    var email = field('E-mailadres of telefoonnummer *', el('input'));
    email.type = 'text'; email.autocomplete = 'email'; email.required = true; email.maxLength = 190;
    var q = field(T('Je vraag *'), el('textarea'));
    q.rows = opts.contact ? 2 : 3; q.maxLength = 2000; q.value = question || '';
    // Bij een contactverzoek eerst het belangrijkste veld: e-mail of telefoon.
    if (opts.contact) { card.insertBefore(email.parentNode, name.parentNode); }
    var hp = el('input'); hp.name = 'website'; hp.tabIndex = -1; hp.autocomplete = 'off';
    hp.className = 'wpslc-hp'; hp.setAttribute('aria-hidden', 'true');
    card.appendChild(hp);

    var note = el('p', 'wpslc-note', T('We gebruiken je gegevens alleen om je vraag te beantwoorden. '));
    if (CFG.privacyUrl) {
      var pl = el('a', null, 'Privacy');
      pl.href = CFG.privacyUrl; pl.target = '_blank'; pl.rel = 'noopener';
      note.appendChild(pl);
    }
    card.appendChild(note);
    var err = el('p', 'wpslc-error'); err.hidden = true; err.setAttribute('role', 'alert');
    card.appendChild(err);
    var btnLabel = opts.contact ? T('Neem contact met me op') : 'Verstuur naar medewerker';
    var btn = el('button', 'wpslc-btn', btnLabel);
    btn.type = 'submit';
    card.appendChild(btn);

    card.addEventListener('submit', function (e) {
      e.preventDefault();
      err.hidden = true;
      var contact = email.value.trim(), mailVal = '', phoneVal = '';
      if (contact.indexOf('@') > -1) {
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(contact)) {
          err.textContent = 'Vul een geldig e-mailadres in.'; err.hidden = false; email.focus(); return;
        }
        mailVal = contact;
      } else {
        var digits = contact.replace(/\D/g, '');
        if (!/^[+0-9 ()\-.]+$/.test(contact) || digits.length < 8 || digits.length > 15) {
          err.textContent = 'Vul een geldig e-mailadres of telefoonnummer in.'; err.hidden = false; email.focus(); return;
        }
        phoneVal = contact;
      }
      if (q.value.trim().length < 2) {
        err.textContent = T('Wat is je vraag?'); err.hidden = false; q.focus(); return;
      }
      btn.disabled = true; btn.textContent = 'Versturen…';
      var transcript = state.msgs.filter(function (m) { return m.from === 'customer' || m.from === 'bot'; })
        .slice(-12).map(function (m) { return { from: m.from, text: m.text }; });
      api('handoff', {
        method: 'POST',
        body: {
          name: name.value.trim(), email: mailVal, phone: phoneVal, question: q.value.trim(),
          website: hp.value, page: location.href.split('#')[0], transcript: transcript
        }
      }).then(function (res) {
        card.remove();
        state.token = res.token;
        state.mode = 'live';
        state.name = name.value.trim();
        (res.messages || []).forEach(function (m) { state.lastId = Math.max(state.lastId, m.id); });
        add('customer', q.value.trim());
        if (opts.contact) { add('bot', T('Bedankt! We nemen zo snel mogelijk contact met je op.')); }
        add('system', res.online ? (CFG.online || 'Een medewerker reageert zo.') : (CFG.offline || 'We antwoorden per e-mail.'));
        setOnline(!!res.online);
        save();
        startPolling();
      }).catch(function (x) {
        btn.disabled = false; btn.textContent = btnLabel;
        err.textContent = x.message && x.message.indexOf('HTTP') !== 0 ? x.message :
          ('Versturen lukte niet.' + (CFG.contactEmail ? ' Mail ons gerust op ' + CFG.contactEmail + '.' : ' Probeer het later opnieuw.'));
        err.hidden = false;
      });
    });
    log.appendChild(card);
    scrollDown();
    (opts.contact ? email : (email.value ? q : name)).focus();
  }

  /* ---------------- live gesprek ---------------- */
  function sendLive(text) {
    api('conv/' + state.token, { method: 'POST', body: { text: text } }).then(function (r) {
      if (r.id) { state.lastId = Math.max(state.lastId, r.id); save(); }
    }).catch(function (x) {
      if (x.status === 404) { endLive(); add('bot', T('Dit gesprek bestaat niet meer. Stel je vraag gerust opnieuw.')); }
      else { add('system', T('Je bericht kon niet worden verstuurd. Probeer het nog eens.')); }
    });
  }

  function poll() {
    if (!state.token) { return; }
    api('conv/' + state.token + '?after=' + state.lastId).then(function (r) {
      setOnline(!!r.online);
      (r.messages || []).forEach(function (m) {
        state.lastId = Math.max(state.lastId, m.id);
        if (m.from === 'customer') { return; } // die staan al in beeld
        add(m.from === 'agent' ? 'agent' : 'system', m.text);
        if (panel.hidden) { state.unread++; }
      });
      updateBadge();
      save();
      if (r.status === 'closed') { endLive(); }
    }).catch(function (x) {
      if (x.status === 404) { endLive(); }
    });
  }

  function startPolling() {
    stopPolling();
    if (!state.token) { return; }
    var tick = function () {
      if (!state.token) { return; }
      if (!document.hidden) { poll(); }
      pollTimer = setTimeout(tick, panel.hidden ? 30000 : 4000);
    };
    pollTimer = setTimeout(tick, 1500);
  }
  function stopPolling() { if (pollTimer) { clearTimeout(pollTimer); pollTimer = null; } }

  function endLive() {
    state.token = null;
    state.mode = 'bot';
    stopPolling();
    setOnline(online);
    save();
  }

  function updateBadge() {
    badge.hidden = !state.unread;
    badge.textContent = state.unread > 9 ? '9+' : String(state.unread || '');
  }

  /* ---------------- openen / sluiten ---------------- */
  var rendered = false;
  function openPanel() {
    panel.hidden = false;
    root.classList.add('wpslc-is-open');
    launcher.setAttribute('aria-expanded', 'true');
    state.unread = 0; updateBadge();
    if (!rendered) {
      rendered = true;
      state.msgs.forEach(renderMsg);
      if (!state.msgs.length) {
        add('bot', CFG.welcome || T('Hoi! Waar kan ik je mee helpen?'));
        showPopular();
      }
    }
    setOnline(online);
    loadFaqs().catch(function () {});
    if (state.token) { startPolling(); }
    setTimeout(function () { input.focus(); scrollDown(); }, 50);
    state.open = true; save();
  }
  function closePanel() {
    panel.hidden = true;
    root.classList.remove('wpslc-is-open');
    launcher.setAttribute('aria-expanded', 'false');
    state.open = false; save();
    flushUnsure();
    launcher.focus();
  }

  launcher.addEventListener('click', function () { if (panel.hidden) { openPanel(); } else { closePanel(); } });
  closeBtn.addEventListener('click', closePanel);
  panel.addEventListener('keydown', function (e) { if (e.key === 'Escape') { closePanel(); } });
  humanLink.addEventListener('click', function () {
    if (state.mode === 'live') { input.focus(); return; }
    flushUnsure();
    showHandoffForm(state.lastQuestion || '');
  });
  form.addEventListener('submit', function (e) {
    e.preventDefault();
    var t = input.value;
    input.value = '';
    input.style.height = '';
    ask(t);
  });
  input.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); form.requestSubmit ? form.requestSubmit() : form.dispatchEvent(new Event('submit', { cancelable: true })); }
  });
  input.addEventListener('input', function () {
    input.style.height = '';
    input.style.height = Math.min(input.scrollHeight, 120) + 'px';
  });
  window.addEventListener('pagehide', function () {
    if (pendingUnsure && navigator.sendBeacon) {
      try {
        navigator.sendBeacon(CFG.api + 'event', new Blob([JSON.stringify({ type: 'unmatched', text: pendingUnsure })], { type: 'application/json' }));
        pendingUnsure = null;
      } catch (e) {}
    }
  });

  // Lopend gesprek met een medewerker: open de chat weer na het wisselen van pagina.
  updateBadge();
  if (state.token) {
    startPolling();
    if (state.open) { openPanel(); }
  }

  // Openen vanaf elke link/knop op de site: <a href="#chat"> of class="wpslc-open-chat"
  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('a[href="#chat"], .wpslc-open-chat');
    if (a) { e.preventDefault(); openPanel(); }
  });
  window.WPSLCChat = { open: openPanel, close: closePanel, ask: function (q) { openPanel(); ask(q); } };
})();
