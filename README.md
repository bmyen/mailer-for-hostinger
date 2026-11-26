# Mailer for Hostinger Mail API

A small WordPress plugin that sends **every email WordPress sends** (`wp_mail()`: contact forms, password resets, WooCommerce, notifications…) through the [Hostinger Mail API](https://docs.hostinger.com/emails/mail-api) instead of the server's `mail()` function.

Emails sent by PHP `mail()` on shared hosting often land in spam. Sending through your real Hostinger mailbox fixes that, without SMTP passwords.

*Version française plus bas.*

## Features

- Replaces `wp_mail()` transparently (uses the `pre_wp_mail` filter, WordPress 6.0+).
- Supports To, CC, BCC, HTML or plain text, and attachments (up to 8 MB each).
- Optional **branded HTML template**: color, logo, header title, footer, rounded corners, with a live preview.
- **Detects your mailbox ID** from the token.
- **Test email** button and a **log** of the last 30 sends (addresses partly masked).
- **Fallback** to the server's `mail()` if the API fails (optional).
- Credentials can live in `wp-config.php`, so they never sit in the database or in code.
- English and French interfaces. Clean uninstall.

## Requirements

- WordPress 6.0+, PHP 7.4+.
- A Hostinger email mailbox on your domain, with **Agentic Mail → API access** enabled.

## Installation

1. Download this repository as a ZIP (or `git clone` it) into `wp-content/plugins/mailer-for-hostinger`.
2. Activate **Mailer for Hostinger Mail API** in Plugins.
3. In hPanel: **Emails → your domain → Agentic Mail → API access**, create a token.
   A token from hPanel → API (the VPS/DNS API) does **not** work.
4. Go to **Settings → Hostinger Mail**, paste the token, save, then click **Detect mailboxes**.
5. Send a test email.

### Keeping the token out of the database (recommended)

Add this to `wp-config.php` instead of using the settings field:

```php
define( 'HOSTINGER_MAIL_TOKEN', 'your-token' );
define( 'HOSTINGER_MAIL_MAILBOX', 'ACxxxxxxxxxxxx' ); // optional
```

Never commit `wp-config.php` or a token to a repository.

## Limits of the Hostinger API

- The sender is always the mailbox linked to the token. A custom `From` address and `Reply-To` are not supported (the `From` display name is kept).
- Hostinger applies sending limits. A `429` error means the limit was reached.

## Developer hooks

| Filter | Purpose |
|---|---|
| `mfh_use_template` | `( bool $use, array $atts )`: return `false` to skip the template for one email. |
| `mfh_display_name` | `( string $name, array $atts )`: change the sender display name. |
| `mfh_payload` | `( array $payload, array $atts )`: edit the JSON sent to the API. |

The plugin also fires the core `wp_mail_succeeded` and `wp_mail_failed` actions.

## License

GPL-2.0-or-later. Not affiliated with Hostinger.

---

## En français

Extension WordPress qui envoie **tous les e-mails du site** (`wp_mail()`) via l'API Mail d'Hostinger, au lieu de la fonction `mail()` du serveur, qui finit souvent en spam.

1. Copiez le dossier dans `wp-content/plugins/mailer-for-hostinger` et activez l'extension.
2. Dans hPanel : **E-mails → votre domaine → Agentic Mail → API access**, créez un jeton.
3. **Réglages → Hostinger Mail** : collez le jeton, enregistrez, puis cliquez sur **Détecter les boîtes**.
4. Envoyez un e-mail de test, puis personnalisez le modèle (couleur, logo, pied de page).

Conseil : mettez plutôt le jeton dans `wp-config.php` (voir plus haut) et ne le publiez jamais dans un dépôt.
