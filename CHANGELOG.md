# Changelog

## 1.0.0 – 2026-12-05

First public release.

- FAQ bot in the browser: trigger words, plurals, accents, small typos, "Did you mean…?" suggestions, 👍/👎 feedback.
- Starter set of 19 general web-shop questions with per-site placeholders (`{shop_name}`, `{contact_email}`, `{privacy_url}`, `{site_url}`); JSON/CSV import and export.
- Hand-off to staff with email notification; live chat from the wp-admin Inbox; replies optionally emailed to the customer.
- Learning list: link unanswered questions to an answer or turn them into a new FAQ; inbox replies can become FAQ answers.
- Daily statistics including the share of questions answered by the bot.
- Privacy and security: configurable retention with daily cleanup, no stored IP addresses, per-IP (IPv6 /64) and site-wide rate limits, `wpslc_client_ip` filter for proxies, WordPress personal-data export and erase, full cleanup on uninstall, browser chat memory expires after 24 hours.
