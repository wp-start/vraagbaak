/*!
 * Live chat – trefwoord-matcher.
 * Zoekt bij een klantvraag de best passende FAQ op basis van triggerwoorden,
 * met tolerantie voor hoofdletters, accenten, meervouden en kleine typfouten.
 * Werkt in de browser (window.WPSLCMatcher) en in Node (tests).
 */
(function (root, factory) {
  if (typeof module === 'object' && module.exports) { module.exports = factory(); }
  else { root.WPSLCMatcher = factory(); }
}(typeof self !== 'undefined' ? self : this, function () {
  'use strict';

  var STOP = (
    'de het een en of in op te ten ter van voor met naar bij aan om tot uit over door als dan dat die dit deze ' +
    'is zijn ben bent was waren wordt worden word kan kun kunt kunnen mag mogen moet moeten wil wilt willen zou zouden ' +
    'heb hebt heeft hebben had ik je jij u jullie we wij mijn mij me jouw uw ons onze hun hen zij ze hij zij er hier daar ' +
    'wat waar wie welk welke hoe hoeveel waarom wanneer nog al ook wel niet geen even graag eens maar want dus toch ' +
    'hallo hoi hey hi beste goedemorgen goedemiddag goedenavond dag vraag vraagje vragen alstublieft aub svp pls please ' +
    'bedankt dank thanks ok oke oké ja nee iets zo zoals hier shop webshop winkel jullie ' +
    'staat staan sta krijg krijgt krijgen doen doe doet gaat gaan ga komt komen kom zit zitten word wordt ' +
    'duurt duren lang heel veel meer maken maak gebruiken gebruik mogelijk zien zie ziet terug alle iemand ' +
    'misschien precies echt gewoon nu snel even'
  ).split(/\s+/);
  var STOPSET = {};
  STOP.forEach(function (w) { STOPSET[w] = 1; });
  // "niet" en "geen" dragen betekenis in triggerzinnen ("niet thuis"), dus die blijven in zinnen staan;
  // als losse woorden tellen ze niet mee.

  function normalize(s) {
    s = String(s || '').toLowerCase();
    if (s.normalize) { s = s.normalize('NFD').replace(/[̀-ͯ]/g, ''); }
    return s
      .replace(/&/g, ' en ')
      .replace(/(\d)\+/g, '$1plus')
      .replace(/['’`]/g, '')
      .replace(/[^a-z0-9]+/g, ' ')
      .replace(/\s+/g, ' ')
      .trim();
  }

  // Lichte Nederlandse stemmer: genoeg om meervouden/verkleinwoorden gelijk te trekken.
  function stem(w) {
    if (w.length <= 3 || /^\d+$/.test(w)) { return w; }
    if (w.length > 6 && /tjes$/.test(w)) { w = w.slice(0, -4); }
    else if (w.length > 5 && /tje$/.test(w)) { w = w.slice(0, -3); }
    else if (w.length > 5 && /jes$/.test(w)) { w = w.slice(0, -3); }
    else if (w.length > 5 && /en$/.test(w)) { w = w.slice(0, -2); }
    else if (w.length > 4 && /[^s]s$/.test(w)) { w = w.slice(0, -1); }
    else if (w.length > 4 && /e$/.test(w)) { w = w.slice(0, -1); }
    // verdubbelde medeklinker na stam strippen (bestell -> bestel, betal ok)
    if (w.length > 4 && /([bdfgklmnprst])\1$/.test(w)) { w = w.slice(0, -1); }
    return w;
  }

  function tokens(s, keepStop) {
    var out = [];
    normalize(s).split(' ').forEach(function (w) {
      if (!w) { return; }
      if (!keepStop && STOPSET[w]) { return; }
      out.push(stem(w));
    });
    return out;
  }

  function lev(a, b, max) {
    if (Math.abs(a.length - b.length) > max) { return max + 1; }
    var prev = [], cur, i, j;
    for (j = 0; j <= b.length; j++) { prev[j] = j; }
    for (i = 1; i <= a.length; i++) {
      cur = [i];
      var best = i;
      for (j = 1; j <= b.length; j++) {
        cur[j] = Math.min(prev[j] + 1, cur[j - 1] + 1, prev[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1));
        if (cur[j] < best) { best = cur[j]; }
      }
      if (best > max) { return max + 1; }
      prev = cur;
    }
    return prev[b.length];
  }

  function fuzzyEq(a, b) {
    if (a === b) { return true; }
    var n = Math.min(a.length, b.length);
    if (n < 5) { return false; }
    return lev(a, b, n >= 8 ? 2 : 1) <= (n >= 8 ? 2 : 1);
  }

  // Samenstellingen: "verzendkostenvraag" bevat "verzendkost"
  function contains(word, trig) {
    return trig.length >= 6 && word.length > trig.length && word.indexOf(trig) !== -1;
  }

  var W_PHRASE = 4, W_WORD = 3, W_FUZZY = 2, W_PART = 2, W_QSIM = 3;

  function Matcher(faqs, opts) {
    opts = opts || {};
    this.threshold = opts.threshold || 2.5;
    this.faqs = [];
    var df = {};
    var self = this;
    (faqs || []).forEach(function (f) {
      var phrases = [], words = {}, qwords = {};
      (f.triggers || []).forEach(function (t) {
        var tk = tokens(t, true);
        if (!tk.length) { return; }
        if (tk.length > 1) {
          var strong = tk.filter(function (w) { return !STOPSET[w]; }).length;
          phrases.push({ seq: tk, weight: strong >= 2 ? W_PHRASE : W_PHRASE * 0.75 });
        }
        // Losse triggerwoorden tellen volledig, woorden die alleen in een zin staan half.
        var wgt = tk.length > 1 ? 0.5 : 1;
        tk.forEach(function (w) {
          if (!STOPSET[w] && w.length > 1) { words[w] = Math.max(words[w] || 0, wgt); }
        });
      });
      tokens(f.question).forEach(function (w) { if (w.length > 2) { qwords[w] = 1; } });
      Object.keys(words).forEach(function (w) { df[w] = (df[w] || 0) + 1; });
      phrases.sort(function (a, b) { return b.seq.length - a.seq.length; }); // langste (meest specifieke) zin eerst
      self.faqs.push({ faq: f, phrases: phrases, words: Object.keys(words), wgt: words, qwords: Object.keys(qwords) });
    });
    this.df = df;
  }

  Matcher.prototype.idf = function (w) {
    return 1 / Math.pow(this.df[w] || 1, 0.35);
  };

  // Zin gevonden als de woorden in volgorde voorkomen, met maximaal 3 woorden ertussen.
  function hasSeq(all, seq) {
    for (var i = 0; i < all.length; i++) {
      if (all[i] !== seq[0]) { continue; }
      var pos = i, ok = true;
      for (var k = 1; k < seq.length && ok; k++) {
        ok = false;
        for (var j = pos + 1; j <= pos + 4 && j < all.length; j++) {
          if (all[j] === seq[k]) { pos = j; ok = true; break; }
        }
      }
      if (ok) { return true; }
    }
    return false;
  }

  Matcher.prototype.score = function (entry, inTokens, inAll) {
    var score = 0, used = {}, self = this, i, j;
    entry.phrases.forEach(function (p) {
      // Een zin telt niet nog eens als al zijn woorden al door een andere zin zijn gebruikt.
      if (p.seq.some(function (w) { return used[w]; }) && p.seq.every(function (w) { return used[w] || STOPSET[w]; })) { return; }
      if (hasSeq(inAll, p.seq)) {
        score += p.weight;
        p.seq.forEach(function (w) { used[w] = 1; });
      }
    });
    for (i = 0; i < inTokens.length; i++) {
      var t = inTokens[i];
      if (used[t]) { continue; }
      var best = 0;
      for (j = 0; j < entry.words.length; j++) {
        var w = entry.words[j], s = 0;
        if (w === t) { s = W_WORD; }
        else if (fuzzyEq(t, w)) { s = W_FUZZY; }
        else if (contains(t, w)) { s = W_PART; }
        s *= self.idf(w) * entry.wgt[w];
        if (s > best) { best = s; }
      }
      if (best) { used[t] = 1; score += best; }
    }
    // Gelijkenis met de vraagzin zelf: hoe beter de klantvraag op de FAQ-vraag lijkt, hoe hoger
    // (beslist bij gelijkspel, en een aangeklikte suggestie matcht altijd zichzelf).
    if (inTokens.length && entry.qwords.length) {
      var hit = 0;
      for (i = 0; i < inTokens.length; i++) {
        for (j = 0; j < entry.qwords.length; j++) {
          var q = entry.qwords[j], t2 = inTokens[i];
          if (q === t2 || fuzzyEq(t2, q) || (t2.length >= 5 && q.indexOf(t2) === 0) || (q.length >= 5 && t2.indexOf(q) === 0)) { hit++; break; }
        }
      }
      var sim = hit / Math.max(entry.qwords.length, inTokens.length);
      score += W_QSIM * sim * sim;
    }
    return score;
  };

  /**
   * Geeft { best, score, confident, suggestions[] } terug.
   * confident = true → direct antwoorden. Anders: suggestions tonen + medewerker aanbieden.
   */
  Matcher.prototype.match = function (text) {
    var inTokens = tokens(text);
    var inAll = tokens(text, true);
    var self = this;
    var ranked = this.faqs.map(function (e) {
      return { faq: e.faq, score: self.score(e, inTokens, inAll) };
    }).filter(function (r) { return r.score > 0; })
      .sort(function (a, b) { return b.score - a.score; });

    var top = ranked[0];
    if (!top) { return { best: null, score: 0, confident: false, suggestions: [] }; }
    var second = ranked[1] ? ranked[1].score : 0;
    var confident =
      (top.score >= this.threshold && (second < top.score * 0.85 || top.score >= this.threshold * 2)) ||
      (top.score >= 2 && second <= top.score * 0.6); // duidelijke winnaar met één sterk woord
    return {
      best: top.faq,
      score: Math.round(top.score * 100) / 100,
      confident: confident,
      suggestions: ranked.slice(confident ? 1 : 0, confident ? 3 : 4)
        .filter(function (r) { return r.score >= (confident ? self.threshold : 1); })
        .map(function (r) { return r.faq; })
    };
  };

  // Ingebouwde "smalltalk": groeten, bedanken en expliciet om een mens vragen.
  var INTENTS = {
    human: /\b(medewerker|mens|persoon|iemand spreken|echt iemand|live chat|livechat|geen bot|met iemand|operator|agent)\b/,
    thanks: /^(dank( je| u)?( wel)?|bedankt|thanks|top|super|fijn|prima|ok(e|ay)?|helder|duidelijk)[\s!.]*$/,
    greeting: /^(hallo|hoi|hey|hi|hee|goedemorgen|goedemiddag|goedenavond|dag|yo)[\s!.]*$/
  };
  function intent(text) {
    var n = normalize(text);
    if (INTENTS.human.test(n)) { return 'human'; }
    if (INTENTS.thanks.test(n)) { return 'thanks'; }
    if (INTENTS.greeting.test(n)) { return 'greeting'; }
    return null;
  }

  return { Matcher: Matcher, normalize: normalize, tokens: tokens, stem: stem, intent: intent };
}));
