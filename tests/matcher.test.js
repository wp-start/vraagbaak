// Bot-test op de standaard startset (data/faq-start.json). Gebruik: node tests/matcher.test.js
const path = require('path');
const M = require(path.join(__dirname, '../assets/matcher.js'));
const d = require(path.join(__dirname, '../data/faq-start.json'));
const m = new M.Matcher(d.faqs);
const cases = [
  ['wat kost de verzending?', 'Wat zijn de verzendkosten?'],
  ['verzendkoste', 'Wat zijn de verzendkosten?'],
  ['hoelang duurt het voordat ik mijn bestelling heb', 'Wat is de levertijd?'],
  ['wanneer komt mijn pakket', 'Wat is de levertijd?'],
  ['kan ik met paypal betalen', 'Welke betaalmethoden zijn er?'],
  ['waar is mijn pakket', 'Kan ik mijn pakket volgen?'],
  ['track & trace', 'Kan ik mijn pakket volgen?'],
  ['ik wil iets retourneren', 'Hoe kan ik retourneren?'],
  ['retourneeren', 'Hoe kan ik retourneren?'],
  ['hoeveel dagen bedenktijd heb ik', 'Wat is de bedenktijd?'],
  ['wanneer krijg ik mijn geld terug', 'Wanneer krijg ik mijn geld terug?'],
  ['kortingscode werkt niet', 'Hoe gebruik ik een kortingscode?'],
  ['ik heb geen bevestigingsmail gehad', 'Ik heb geen bevestigingsmail ontvangen'],
  ['ik ben niet thuis', 'Wat gebeurt er als ik niet thuis ben?'],
  ['mijn product is kapot', 'Mijn product is kapot of werkt niet'],
  ['telefoonnummer', 'Hoe neem ik contact op?'],
  ['leveren jullie in belgie', 'Leveren jullie ook in het buitenland?'],
  ['kan ik mijn bestelling annuleren', 'Kan ik mijn bestelling nog wijzigen of annuleren?'],
  ['wat doen jullie met mijn gegevens', 'Hoe gaan jullie om met mijn privacy?'],
  ['ik wil een medewerker spreken', '@human'],
  ['hallo', '@greeting'],
  ['bedankt!', '@thanks'],
];
let ok = 0;
for (const [q, exp] of cases) {
  if (exp[0] === '@') { const g = M.intent(q) === exp.slice(1); ok += g; console.log(g ? '✓' : '✗', q, '→ intent', M.intent(q)); continue; }
  const r = m.match(q);
  const got = r.confident ? r.best.question : null;
  const g = got === exp; ok += g;
  console.log(g ? '✓' : '✗', q, '→', got, `(${r.score})`, g ? '' : ' best: ' + (r.best && r.best.question));
}
console.log(`${ok}/${cases.length}`);
process.exit(ok === cases.length ? 0 : 1);
