# Vraagbaak – live chat with a FAQ bot for WordPress

Vraagbaak (Dutch for "the place you go with your questions") is a free, open-source live chat for WordPress and WooCommerce. A FAQ bot answers customer questions instantly. When it can't, it hands the customer over to your team with an email notification, and a learning list turns every unanswered question into a better bot.

No external services, no tracking, no account. Everything runs inside your own WordPress site.

> The interface is Dutch for now. English translations are on the roadmap.

## What it does

- **FAQ bot** that runs in the visitor's browser. Matches trigger words, tolerates plurals, accents and small typos, and asks "Did you mean…?" when unsure. 👍/👎 feedback.
- **Starter set** of 19 general web-shop questions. Answers use placeholders that are filled in per site: `{shop_name}`, `{contact_email}`, `{privacy_url}`, `{site_url}`. Import your own set as JSON or CSV.
- **Leads straight from the chat:** mark a FAQ (for example "Is the price negotiable?" or "How do I request a quote?") with *show contact form*. After the answer, the customer can leave an email address **or a phone number** right in the chat, and your team is notified immediately.
- **Formal or informal:** a setting switches all fixed chat texts and the customer email between Dutch "je" and "u".
- **Hand-off to a human:** the customer leaves an email address or phone number, your team gets an email with the full conversation, and you chat live from the **Inbox** in wp-admin. Replies can also be emailed to the customer.
- **Learning list:** unanswered questions, 👎 and hand-offs. Link them to an existing answer or turn them into a new FAQ in one click. Inbox replies can become FAQ answers directly.
- **Stats:** daily counts and the share of questions the bot answered on its own.
- **Privacy by default:**
  - configurable retention (180 days by default, cleaned up daily);
  - IP addresses are never stored;
  - rate limiting per IP and per site;
  - WordPress personal-data export and erase;
  - everything is removed when you uninstall.
- **Your look:** name, colours, welcome text and quick-reply buttons per site. Open the chat from any link to `#chat` or any element with the class `wpslc-open-chat`.

## Roadmap

The goal is feature parity with hosted chat services such as Tawk.to, while keeping everything self-hosted. Planned, in order:

1. Measuring fully automated conversations, product and order-status answers from WooCommerce, and English translations.
2. A central hub: one dashboard for several websites, with WebSockets, staff presence, assignment and take-over without double replies.
3. Chat features: whisper, notes, transfer, typing indicators, secure file transfer, shortcuts, triggers, push notifications, tags, ratings and transcripts.
4. Visitor monitoring with WooCommerce context. It stays **off by default** and needs consent.
5. CRM, tickets and reporting.

## Install

1. Download the zip from the [latest release](../../releases/latest).
2. In WordPress, go to **Plugins → Add New → Upload Plugin** and upload the zip.
3. Activate the plugin. The tables and the starter FAQ are created automatically.
4. Check **Live chat → Instellingen**:
   - **Meldingen naar:** where hand-offs arrive. Customers never see this address.
   - **Publiek e-mailadres:** the address customers see. It defaults to the WooCommerce sender address or the admin email.
5. Replace the starter answers with your own policies under **Live chat → Bot-kennis (FAQ)**. Use **Test de bot** to try questions.

Requirements: WordPress 6.0+, PHP 7.4+. WooCommerce is optional.

### Behind a proxy or CDN

The rate limit uses the visitor's IP address. If your site sits behind a reverse proxy, pass the real client IP:

```php
add_filter( 'wpslc_client_ip', function ( $ip ) {
	return $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $ip; // example for Cloudflare
} );
```

## Development

```bash
node tests/matcher.test.js
```

Smoke and load tests run against a test environment only, never production. See `tests/staging/`, `tests/smoke/` and `tests/load/`.

## License

GPL-2.0-or-later. Made by [WP-Start](https://wp-start.nl/).
