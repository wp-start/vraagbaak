# Changelog

## 1.1.1 – 2026-12-05

- The confirmation after a customer leaves their details is now neutral ("Your details have been received"). The response-time promise comes from the site's own setting ("Tekst als niemand online is"), so each site can state its own term, for example "within 24 hours".
- Fixed hand-off texts no longer promise "as soon as possible".

## 1.1.0 – 2026-12-05

- **Contact form after an answer:** a FAQ can be set to *show contact form* (FAQ editor → "Na het antwoord"). The customer then leaves an email address or phone number right in the chat, and the team is notified at once. Use it for price, quote and appointment questions.
- **Phone number as an alternative to email** in every hand-off form (one field: email address or phone number). The phone number is shown in the Inbox (tap to call), in the team email and in the privacy export.
- **"Aanspreekvorm" setting:** all fixed chat texts and the customer email switch between Dutch "je" and "u".
- Import and export include the new `action` field.
- Database upgrade runs automatically (new columns `action` and `phone`).

## 1.0.0 – 2026-12-05

First public release.

- FAQ bot in the browser: trigger words, plurals, accents, small typos, "Did you mean…?" suggestions, 👍/👎 feedback.
- Starter set of 19 general web-shop questions with per-site placeholders (`{shop_name}`, `{contact_email}`, `{privacy_url}`, `{site_url}`); JSON/CSV import and export.
- Hand-off to staff with email notification; live chat from the wp-admin Inbox; replies optionally emailed to the customer.
- Learning list: link unanswered questions to an answer or turn them into a new FAQ; inbox replies can become FAQ answers.
- Daily statistics including the share of questions answered by the bot.
- Privacy and security: configurable retention with daily cleanup, no stored IP addresses, per-IP (IPv6 /64) and site-wide rate limits, `wpslc_client_ip` filter for proxies, WordPress personal-data export and erase, full cleanup on uninstall, browser chat memory expires after 24 hours.
