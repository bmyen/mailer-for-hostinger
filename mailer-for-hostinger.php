<?php
/**
 * Plugin Name:       Mailer for Hostinger Mail API
 * Plugin URI:        https://github.com/bmyen/mailer-for-hostinger
 * Description:       Sends every WordPress email (wp_mail) through the Hostinger Mail API instead of the server's mail() function. Includes a branded HTML template, a test tool and a send log.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            BoomedYen
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       mailer-for-hostinger
 * Domain Path:       /languages
 *
 * API documentation: https://docs.hostinger.com/emails/mail-api
 *
 * Credentials are never stored in this repository. Set them in
 * Settings → Hostinger Mail, or (recommended) in wp-config.php:
 *
 *   define( 'HOSTINGER_MAIL_TOKEN', 'your-token' );
 *   define( 'HOSTINGER_MAIL_MAILBOX', 'ACxxxxxxxxxxxx' ); // optional, can be detected
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Mailer_For_Hostinger {

	const VERSION  = '1.0.0';
	const API      = 'https://api.mail.hostinger.com';
	const SLUG     = 'mailer-for-hostinger';
	const OPT      = 'mfh_settings';
	const TPL      = 'mfh_template';
	const LOG      = 'mfh_log';
	const BOXES    = 'mfh_mailboxes';
	const LOG_SIZE = 30;
	const MAX_FILE = 8388608; // 8 MB per attachment.
	const MARKER   = '<!-- mfh-template -->';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'load_textdomain' ) );
		add_filter( 'pre_wp_mail', array( __CLASS__, 'send' ), 10, 2 );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_post_mfh_test', array( __CLASS__, 'handle_test' ) );
		add_action( 'admin_post_mfh_detect', array( __CLASS__, 'handle_detect' ) );
		add_action( 'admin_post_mfh_preview', array( __CLASS__, 'preview' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( __CLASS__, 'action_links' ) );
	}

	public static function load_textdomain() {
		load_plugin_textdomain( 'mailer-for-hostinger', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	}

	/* ------------------------------------------------------------------ */
	/* Settings                                                            */
	/* ------------------------------------------------------------------ */

	public static function opts() {
		return wp_parse_args(
			get_option( self::OPT, array() ),
			array(
				'token'    => '',
				'mailbox'  => '',
				'name'     => '',
				'enabled'  => '1',
				'fallback' => '1',
			)
		);
	}

	public static function token() {
		if ( defined( 'HOSTINGER_MAIL_TOKEN' ) && HOSTINGER_MAIL_TOKEN ) {
			return (string) HOSTINGER_MAIL_TOKEN;
		}
		return self::opts()['token'];
	}

	public static function mailbox() {
		if ( defined( 'HOSTINGER_MAIL_MAILBOX' ) && HOSTINGER_MAIL_MAILBOX ) {
			return (string) HOSTINGER_MAIL_MAILBOX;
		}
		return self::opts()['mailbox'];
	}

	public static function ready() {
		return '1' === self::opts()['enabled'] && self::token() && self::mailbox();
	}

	public static function register() {
		register_setting( 'mfh_settings_group', self::OPT, array( 'sanitize_callback' => array( __CLASS__, 'sanitize' ) ) );
		register_setting( 'mfh_template_group', self::TPL, array( 'sanitize_callback' => array( __CLASS__, 'sanitize_tpl' ) ) );
	}

	public static function sanitize( $in ) {
		$old = self::opts();
		$in  = is_array( $in ) ? $in : array();
		$tok = isset( $in['token'] ) ? trim( (string) $in['token'] ) : '';

		return array(
			// The field shows a masked value: keep the stored token unless a new one is typed.
			'token'    => ( '' === $tok || false !== strpos( $tok, '•' ) ) ? $old['token'] : sanitize_text_field( $tok ),
			'mailbox'  => isset( $in['mailbox'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', (string) $in['mailbox'] ) : '',
			'name'     => isset( $in['name'] ) ? sanitize_text_field( $in['name'] ) : '',
			'enabled'  => empty( $in['enabled'] ) ? '0' : '1',
			'fallback' => empty( $in['fallback'] ) ? '0' : '1',
		);
	}

	/* ------------------------------------------------------------------ */
	/* Email template                                                      */
	/* ------------------------------------------------------------------ */

	public static function tpl_defaults() {
		return array(
			'on'     => '1',
			'color'  => '#2b6cb0',
			'logo'   => '',
			'title'  => get_bloginfo( 'name' ),
			/* translators: %s: site domain. */
			'footer' => sprintf( __( 'You are receiving this email because you used %s.', 'mailer-for-hostinger' ), wp_parse_url( home_url(), PHP_URL_HOST ) ),
			'round'  => '1',
		);
	}

	public static function tpl() {
		return wp_parse_args( get_option( self::TPL, array() ), self::tpl_defaults() );
	}

	public static function sanitize_tpl( $in ) {
		$d   = self::tpl_defaults();
		$in  = is_array( $in ) ? $in : array();
		$col = isset( $in['color'] ) ? sanitize_hex_color( $in['color'] ) : '';

		return array(
			'on'     => empty( $in['on'] ) ? '0' : '1',
			'color'  => $col ? $col : $d['color'],
			'logo'   => isset( $in['logo'] ) ? esc_url_raw( $in['logo'] ) : '',
			'title'  => isset( $in['title'] ) ? sanitize_text_field( $in['title'] ) : $d['title'],
			'footer' => isset( $in['footer'] ) ? sanitize_textarea_field( $in['footer'] ) : '',
			'round'  => empty( $in['round'] ) ? '0' : '1',
		);
	}

	/** Mixes a hex color with white. $amount 0 = color, 1 = white. */
	private static function tint( $hex, $amount ) {
		$hex = ltrim( $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		$out = '#';
		foreach ( str_split( $hex, 2 ) as $c ) {
			$v    = hexdec( $c );
			$out .= sprintf( '%02x', (int) round( $v + ( 255 - $v ) * $amount ) );
		}
		return $out;
	}

	/** Wraps an HTML fragment in the branded card layout. */
	public static function wrap( $html, $t = null ) {
		$t   = $t ? $t : self::tpl();
		$c   = esc_attr( $t['color'] );
		$r   = '1' === $t['round'] ? '16px' : '0';
		$bg  = esc_attr( self::tint( $t['color'], 0.94 ) );
		$sep = esc_attr( self::tint( $t['color'], 0.85 ) );

		if ( $t['logo'] ) {
			$top = '<tr><td style="background:#fff;padding:30px 24px 22px;text-align:center;border-radius:' . $r . ' ' . $r . ' 0 0">'
				. '<img src="' . esc_url( $t['logo'] ) . '" alt="' . esc_attr( $t['title'] ) . '" height="52" style="height:52px;max-width:300px;width:auto;display:inline-block;border:0"></td></tr>'
				. '<tr><td style="height:5px;line-height:5px;font-size:0;background:' . $c . '">&nbsp;</td></tr>';
		} else {
			$top = '<tr><td style="background:' . $c . ';padding:26px 24px;text-align:center;border-radius:' . $r . ' ' . $r . ' 0 0">'
				. '<span style="font:700 26px Arial,Helvetica,sans-serif;color:#fff">' . esc_html( $t['title'] ) . '</span></td></tr>';
		}

		return self::MARKER
			. '<div style="margin:0;padding:24px 12px;background:' . $bg . '">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;margin:0 auto;border-collapse:separate">'
			. $top
			. '<tr><td style="background:#fff;padding:32px 30px;font:16px/1.65 Arial,Helvetica,sans-serif;color:#222">' . $html . '</td></tr>'
			. '<tr><td style="background:#fff;padding:0 30px"><div style="height:1px;background:' . $sep . '"></div></td></tr>'
			. '<tr><td style="background:#fff;padding:18px 30px 26px;font:13px/1.5 Arial,Helvetica,sans-serif;color:#888;text-align:center;border-radius:0 0 ' . $r . ' ' . $r . '">'
			. nl2br( esc_html( $t['footer'] ) ) . '</td></tr></table></div>';
	}

	/** Renders a live preview of the template (admin only). */
	public static function preview() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'mailer-for-hostinger' ) );
		}
		check_admin_referer( 'mfh_preview' );

		$t = self::sanitize_tpl(
			array(
				'on'     => '1',
				'color'  => isset( $_GET['color'] ) ? wp_unslash( $_GET['color'] ) : '',
				'logo'   => isset( $_GET['logo'] ) ? wp_unslash( $_GET['logo'] ) : '',
				'title'  => isset( $_GET['title'] ) ? wp_unslash( $_GET['title'] ) : self::tpl_defaults()['title'],
				'footer' => isset( $_GET['footer'] ) ? wp_unslash( $_GET['footer'] ) : '',
				'round'  => empty( $_GET['round'] ) ? '' : '1',
			)
		);

		$radius = '1' === $t['round'] ? '999px' : '4px';
		$body   = '<p style="margin:0 0 14px;font-size:18px"><strong>' . esc_html__( 'Hello Alex,', 'mailer-for-hostinger' ) . '</strong></p>'
			. '<p style="margin:0 0 14px">' . esc_html__( 'This is what your emails will look like. Any HTML email sent by WordPress or a plugin is wrapped in this layout.', 'mailer-for-hostinger' ) . '</p>'
			. '<p style="margin:0 0 22px"><a href="#" style="display:inline-block;background:' . esc_attr( $t['color'] ) . ';color:#fff;text-decoration:none;font-weight:700;padding:13px 26px;border-radius:' . $radius . '">' . esc_html__( 'A button', 'mailer-for-hostinger' ) . '</a></p>'
			. '<p style="margin:0;color:#666">' . esc_html__( 'See you soon!', 'mailer-for-hostinger' ) . '</p>';

		header( 'Content-Type: text/html; charset=UTF-8' );
		echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"></head><body style="margin:0">' . self::wrap( $body, $t ) . '</body></html>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* Admin UI                                                            */
	/* ------------------------------------------------------------------ */

	public static function menu() {
		add_options_page( 'Hostinger Mail', 'Hostinger Mail', 'manage_options', self::SLUG, array( __CLASS__, 'page' ) );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Settings', 'mailer-for-hostinger' ) . '</a>' );
		return $links;
	}

	public static function assets( $hook ) {
		if ( 'settings_page_' . self::SLUG === $hook ) {
			wp_enqueue_media();
		}
	}

	public static function notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s = get_current_screen();
		if ( $s && 'settings_page_' . self::SLUG === $s->id ) {
			return;
		}
		if ( '1' === self::opts()['enabled'] && ( ! self::token() || ! self::mailbox() ) ) {
			printf(
				'<div class="notice notice-warning"><p><strong>Hostinger Mail</strong> %s <a href="%s">%s</a></p></div>',
				esc_html__( 'is not configured yet: emails are still sent by the server (often marked as spam).', 'mailer-for-hostinger' ),
				esc_url( admin_url( 'options-general.php?page=' . self::SLUG ) ),
				esc_html__( 'Add your API token', 'mailer-for-hostinger' )
			);
		}
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$o          = self::opts();
		$tok_locked = defined( 'HOSTINGER_MAIL_TOKEN' ) && HOSTINGER_MAIL_TOKEN;
		$box_locked = defined( 'HOSTINGER_MAIL_MAILBOX' ) && HOSTINGER_MAIL_MAILBOX;
		$mask       = self::token() ? str_repeat( '•', 12 ) . substr( self::token(), -4 ) : '';
		$boxes      = get_transient( self::BOXES );
		$t          = self::tpl();
		$pv         = wp_nonce_url( admin_url( 'admin-post.php?action=mfh_preview' ), 'mfh_preview' );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only redirect message.
		$msg = isset( $_GET['mfh_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['mfh_msg'] ) ) : '';
		$ok  = isset( $_GET['mfh_ok'] ) && '1' === $_GET['mfh_ok'];
		// phpcs:enable
		?>
		<div class="wrap">
			<h1>Hostinger Mail</h1>
			<p><?php esc_html_e( 'All emails sent by this site go through the Hostinger Mail API. The sender is the mailbox linked to the token (the API does not allow another From address or a Reply-To header).', 'mailer-for-hostinger' ); ?></p>

			<?php if ( $msg ) : ?>
				<div class="notice notice-<?php echo $ok ? 'success' : 'error'; ?> is-dismissible"><p><?php echo esc_html( $msg ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="options.php">
				<?php settings_fields( 'mfh_settings_group' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th><?php esc_html_e( 'Enable', 'mailer-for-hostinger' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( self::OPT ); ?>[enabled]" value="1" <?php checked( $o['enabled'], '1' ); ?>> <?php esc_html_e( 'Send emails through Hostinger', 'mailer-for-hostinger' ); ?></label></td>
					</tr>
					<tr>
						<th><label for="mfh-tok"><?php esc_html_e( 'API token', 'mailer-for-hostinger' ); ?></label></th>
						<td>
							<input id="mfh-tok" type="text" class="regular-text" autocomplete="off" name="<?php echo esc_attr( self::OPT ); ?>[token]" value="<?php echo esc_attr( $mask ); ?>" <?php disabled( $tok_locked ); ?>>
							<p class="description">
								<?php
								if ( $tok_locked ) {
									esc_html_e( 'Defined in wp-config.php (HOSTINGER_MAIL_TOKEN).', 'mailer-for-hostinger' );
								} else {
									esc_html_e( 'In hPanel: Emails → your domain → Agentic Mail → API access → create a token. A token from hPanel → API (VPS/DNS) will not work here.', 'mailer-for-hostinger' );
								}
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th><label for="mfh-box"><?php esc_html_e( 'Mailbox ID', 'mailer-for-hostinger' ); ?></label></th>
						<td>
							<input id="mfh-box" type="text" class="regular-text" name="<?php echo esc_attr( self::OPT ); ?>[mailbox]" value="<?php echo esc_attr( self::mailbox() ); ?>" placeholder="AC1a2b3c4d5e6f7g" <?php disabled( $box_locked ); ?>>
							<p class="description"><?php esc_html_e( 'Starts with “AC”. Save the token, then click “Detect mailboxes” below.', 'mailer-for-hostinger' ); ?></p>
							<?php if ( is_array( $boxes ) && $boxes ) : ?>
								<p><strong><?php esc_html_e( 'Detected mailboxes:', 'mailer-for-hostinger' ); ?></strong><br>
								<?php
								foreach ( $boxes as $b ) {
									echo '<code>' . esc_html( $b['resourceId'] ?? '' ) . '</code> — ' . esc_html( $b['address'] ?? '' ) . '<br>';
								}
								?>
								</p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th><label for="mfh-name"><?php esc_html_e( 'Sender name', 'mailer-for-hostinger' ); ?></label></th>
						<td><input id="mfh-name" type="text" class="regular-text" name="<?php echo esc_attr( self::OPT ); ?>[name]" value="<?php echo esc_attr( $o['name'] ); ?>" placeholder="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>"></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Fallback', 'mailer-for-hostinger' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( self::OPT ); ?>[fallback]" value="1" <?php checked( $o['fallback'], '1' ); ?>> <?php esc_html_e( 'If the API fails, try the regular server mail', 'mailer-for-hostinger' ); ?></label></td>
					</tr>
				</table>
				<?php submit_button( __( 'Save', 'mailer-for-hostinger' ) ); ?>
			</form>

			<hr>
			<h2><?php esc_html_e( 'Email template', 'mailer-for-hostinger' ); ?></h2>
			<p><?php esc_html_e( 'HTML emails are wrapped automatically in a clean card layout. Pick a color, a logo and a footer: the preview updates as you type.', 'mailer-for-hostinger' ); ?></p>
			<div style="display:flex;gap:28px;flex-wrap:wrap;align-items:flex-start">
				<form method="post" action="options.php" id="mfh-tpl" style="flex:1 1 340px;max-width:460px">
					<?php settings_fields( 'mfh_template_group' ); ?>
					<p><label><input type="checkbox" name="<?php echo esc_attr( self::TPL ); ?>[on]" value="1" <?php checked( $t['on'], '1' ); ?>> <strong><?php esc_html_e( 'Use this template', 'mailer-for-hostinger' ); ?></strong></label></p>
					<p><label><strong><?php esc_html_e( 'Color', 'mailer-for-hostinger' ); ?></strong><br><input type="color" name="<?php echo esc_attr( self::TPL ); ?>[color]" value="<?php echo esc_attr( $t['color'] ); ?>" style="width:70px;height:40px;padding:2px"></label></p>
					<p><label><strong><?php esc_html_e( 'Header title', 'mailer-for-hostinger' ); ?></strong> <span class="description"><?php esc_html_e( '(shown when there is no logo)', 'mailer-for-hostinger' ); ?></span><br><input type="text" class="regular-text" name="<?php echo esc_attr( self::TPL ); ?>[title]" value="<?php echo esc_attr( $t['title'] ); ?>"></label></p>
					<p><strong><?php esc_html_e( 'Logo', 'mailer-for-hostinger' ); ?></strong> <span class="description"><?php esc_html_e( '(optional)', 'mailer-for-hostinger' ); ?></span><br>
						<input type="hidden" id="mfh-logo" name="<?php echo esc_attr( self::TPL ); ?>[logo]" value="<?php echo esc_attr( $t['logo'] ); ?>">
						<button type="button" class="button" id="mfh-logo-pick"><?php esc_html_e( 'Choose an image', 'mailer-for-hostinger' ); ?></button>
						<button type="button" class="button-link" id="mfh-logo-clear" style="margin-left:8px"><?php esc_html_e( 'Remove', 'mailer-for-hostinger' ); ?></button></p>
					<p><label><strong><?php esc_html_e( 'Footer text', 'mailer-for-hostinger' ); ?></strong><br><textarea name="<?php echo esc_attr( self::TPL ); ?>[footer]" rows="3" class="large-text"><?php echo esc_textarea( $t['footer'] ); ?></textarea></label></p>
					<p><label><input type="checkbox" name="<?php echo esc_attr( self::TPL ); ?>[round]" value="1" <?php checked( $t['round'], '1' ); ?>> <?php esc_html_e( 'Rounded corners', 'mailer-for-hostinger' ); ?></label></p>
					<?php submit_button( __( 'Save template', 'mailer-for-hostinger' ) ); ?>
				</form>
				<div style="flex:1 1 380px;max-width:640px">
					<p><strong><?php esc_html_e( 'Preview', 'mailer-for-hostinger' ); ?></strong></p>
					<iframe id="mfh-prev" title="<?php esc_attr_e( 'Preview', 'mailer-for-hostinger' ); ?>" style="width:100%;height:520px;border:1px solid #ccd0d4;border-radius:8px;background:#fff" src="<?php echo esc_url( $pv ); ?>"></iframe>
				</div>
			</div>
			<script>
			(function () {
				var f = document.getElementById('mfh-tpl'), p = document.getElementById('mfh-prev'),
					base = <?php echo wp_json_encode( html_entity_decode( $pv ) ); ?>, key = <?php echo wp_json_encode( self::TPL ); ?>, tm;
				function field(n) { return f.elements[key + '[' + n + ']']; }
				function upd() {
					var q = new URLSearchParams();
					['color', 'title', 'logo', 'footer'].forEach(function (n) { var e = field(n); if (e) { q.set(n, e.value); } });
					if (field('round').checked) { q.set('round', '1'); }
					p.src = base + '&' + q.toString();
				}
				f.addEventListener('input', function () { clearTimeout(tm); tm = setTimeout(upd, 350); });
				f.addEventListener('change', upd);
				var lg = document.getElementById('mfh-logo');
				document.getElementById('mfh-logo-pick').onclick = function () {
					var m = wp.media({ title: 'Logo', multiple: false, library: { type: 'image' } });
					m.on('select', function () { lg.value = m.state().get('selection').first().toJSON().url; upd(); });
					m.open();
				};
				document.getElementById('mfh-logo-clear').onclick = function () { lg.value = ''; upd(); };
			})();
			</script>

			<hr>
			<h2><?php esc_html_e( 'Detect mailboxes', 'mailer-for-hostinger' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="mfh_detect">
				<?php wp_nonce_field( 'mfh_detect' ); ?>
				<?php submit_button( __( 'Detect mailboxes', 'mailer-for-hostinger' ), 'secondary', '', false ); ?>
			</form>

			<h2><?php esc_html_e( 'Send a test email', 'mailer-for-hostinger' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="mfh_test">
				<?php wp_nonce_field( 'mfh_test' ); ?>
				<input type="email" name="to" class="regular-text" required value="<?php echo esc_attr( wp_get_current_user()->user_email ); ?>">
				<?php submit_button( __( 'Send test', 'mailer-for-hostinger' ), 'secondary', '', false ); ?>
			</form>

			<h2>
			<?php
			/* translators: %d: number of entries. */
			printf( esc_html__( 'Log (last %d emails)', 'mailer-for-hostinger' ), (int) self::LOG_SIZE );
			?>
			</h2>
			<table class="widefat striped" style="max-width:900px">
				<thead><tr><th><?php esc_html_e( 'Date', 'mailer-for-hostinger' ); ?></th><th><?php esc_html_e( 'Recipient', 'mailer-for-hostinger' ); ?></th><th><?php esc_html_e( 'Subject', 'mailer-for-hostinger' ); ?></th><th><?php esc_html_e( 'Result', 'mailer-for-hostinger' ); ?></th></tr></thead>
				<tbody>
				<?php
				$log = get_option( self::LOG, array() );
				if ( ! $log ) {
					echo '<tr><td colspan="4">' . esc_html__( 'No email sent yet.', 'mailer-for-hostinger' ) . '</td></tr>';
				}
				foreach ( array_reverse( (array) $log ) as $e ) {
					echo '<tr><td>' . esc_html( $e['t'] ) . '</td><td>' . esc_html( $e['to'] ) . '</td><td>' . esc_html( $e['s'] ) . '</td><td>' . esc_html( $e['r'] ) . '</td></tr>';
				}
				?>
				</tbody>
			</table>
		</div>
		<?php
	}

	private static function back( $ok, $msg ) {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => self::SLUG,
					'mfh_ok'  => $ok ? '1' : '0',
					'mfh_msg' => rawurlencode( $msg ),
				),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	public static function handle_detect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'mailer-for-hostinger' ) );
		}
		check_admin_referer( 'mfh_detect' );

		$r = self::request( 'GET', '/api/v1/me' );
		if ( is_wp_error( $r ) ) {
			/* translators: %s: error message. */
			self::back( false, sprintf( __( 'Failed: %s', 'mailer-for-hostinger' ), $r->get_error_message() ) );
		}
		$boxes = isset( $r['data']['mailboxes'] ) && is_array( $r['data']['mailboxes'] ) ? $r['data']['mailboxes'] : array();
		set_transient( self::BOXES, $boxes, HOUR_IN_SECONDS );

		$saved = false;
		if ( ! self::mailbox() && 1 === count( $boxes ) && ! empty( $boxes[0]['resourceId'] ) ) {
			$o            = self::opts();
			$o['mailbox'] = $boxes[0]['resourceId'];
			update_option( self::OPT, $o );
			$saved = true;
		}
		/* translators: %d: number of mailboxes. */
		$msg = sprintf( _n( '%d mailbox detected.', '%d mailboxes detected.', count( $boxes ), 'mailer-for-hostinger' ), count( $boxes ) );
		if ( $saved ) {
			$msg .= ' ' . __( 'Mailbox ID saved automatically.', 'mailer-for-hostinger' );
		}
		self::back( true, $msg );
	}

	public static function handle_test() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'mailer-for-hostinger' ) );
		}
		check_admin_referer( 'mfh_test' );

		$to = sanitize_email( wp_unslash( $_POST['to'] ?? '' ) );
		if ( ! is_email( $to ) ) {
			self::back( false, __( 'Invalid email address.', 'mailer-for-hostinger' ) );
		}
		$ok = wp_mail(
			$to,
			/* translators: %s: site name. */
			sprintf( __( 'Hostinger Mail test – %s', 'mailer-for-hostinger' ), get_bloginfo( 'name' ) ),
			/* translators: %s: site name. */
			'<p>' . sprintf( esc_html__( 'This is a test email sent from %s.', 'mailer-for-hostinger' ), '<strong>' . esc_html( get_bloginfo( 'name' ) ) . '</strong>' ) . '</p>',
			array( 'Content-Type: text/html; charset=UTF-8' )
		);
		$log  = get_option( self::LOG, array() );
		$last = $log ? end( $log ) : array();
		$res  = $last['r'] ?? '';
		/* translators: %s: result. */
		self::back( $ok, $ok ? sprintf( __( 'Test email sent (%s).', 'mailer-for-hostinger' ), $res ) : sprintf( __( 'Sending failed: %s', 'mailer-for-hostinger' ), $res ) );
	}

	/* ------------------------------------------------------------------ */
	/* API                                                                 */
	/* ------------------------------------------------------------------ */

	private static function request( $method, $path, $body = null ) {
		$tok = self::token();
		if ( ! $tok ) {
			return new WP_Error( 'mfh_no_token', __( 'Missing API token.', 'mailer-for-hostinger' ) );
		}
		$args = array(
			'method'  => $method,
			'timeout' => 20,
			'headers' => array(
				'Authorization' => 'Bearer ' . $tok,
				'Accept'        => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$r = wp_remote_request( self::API . $path, $args );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		$json = json_decode( wp_remote_retrieve_body( $r ), true );

		if ( $code >= 200 && $code < 300 ) {
			return is_array( $json ) ? $json : array( 'ok' => true );
		}
		$msg = ( is_array( $json ) && ! empty( $json['error'] ) ) ? (string) $json['error'] : 'HTTP ' . $code;
		if ( 429 === $code ) {
			$msg = __( 'Sending limit reached (429). Try again later.', 'mailer-for-hostinger' );
		} elseif ( 401 === $code || 403 === $code ) {
			/* translators: %d: HTTP status code. */
			$msg = sprintf( __( 'Token rejected (%d): check the token and its access to the mailbox.', 'mailer-for-hostinger' ), $code );
		}
		return new WP_Error( 'mfh_api_' . $code, $msg );
	}

	/** Extracts clean addresses from "a@b.c, Name <d@e.f>" strings or arrays. */
	private static function emails( $v ) {
		$out = array();
		foreach ( (array) $v as $part ) {
			foreach ( explode( ',', (string) $part ) as $a ) {
				$a = trim( $a );
				if ( '' === $a ) {
					continue;
				}
				if ( preg_match( '/<([^>]+)>/', $a, $m ) ) {
					$a = $m[1];
				}
				$a = sanitize_email( $a );
				if ( is_email( $a ) ) {
					$out[] = $a;
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** Stores a short log entry. Addresses are partly masked. */
	private static function log( $to, $subject, $result ) {
		$mask = static function ( $a ) {
			$p = explode( '@', $a );
			return isset( $p[1] ) ? substr( $p[0], 0, 2 ) . '…@' . $p[1] : $a;
		};
		$log   = (array) get_option( self::LOG, array() );
		$log[] = array(
			't'  => current_time( 'mysql' ),
			'to' => implode( ', ', array_map( $mask, (array) $to ) ),
			's'  => mb_substr( (string) $subject, 0, 70 ),
			'r'  => $result,
		);
		update_option( self::LOG, array_slice( $log, -self::LOG_SIZE ), false );
	}

	/* ------------------------------------------------------------------ */
	/* Sending (short-circuits wp_mail)                                    */
	/* ------------------------------------------------------------------ */

	public static function send( $pre, $atts ) {
		if ( null !== $pre ) {
			return $pre;
		}
		if ( ! self::ready() ) {
			return null; // Not configured: let WordPress send as usual.
		}
		$o           = self::opts();
		$subject     = (string) ( $atts['subject'] ?? '' );
		$message     = (string) ( $atts['message'] ?? '' );
		$headers     = $atts['headers'] ?? array();
		$attachments = $atts['attachments'] ?? array();
		if ( ! is_array( $headers ) ) {
			$headers = explode( "\n", str_replace( "\r\n", "\n", (string) $headers ) );
		}

		$cc        = array();
		$bcc       = array();
		$ctype     = '';
		$from_name = '';
		foreach ( $headers as $h ) {
			if ( false === strpos( $h, ':' ) ) {
				continue;
			}
			list( $n, $v ) = array_map( 'trim', explode( ':', $h, 2 ) );
			$n             = strtolower( $n );
			if ( 'cc' === $n ) {
				$cc[] = $v;
			} elseif ( 'bcc' === $n ) {
				$bcc[] = $v;
			} elseif ( 'content-type' === $n ) {
				$ctype = strtolower( $v );
			} elseif ( 'from' === $n && preg_match( '/^(.*?)\s*<[^>]+>$/', $v, $m ) ) {
				$from_name = trim( $m[1], ' "' );
			}
		}
		if ( '' === $ctype ) {
			$ctype = strtolower( (string) apply_filters( 'wp_mail_content_type', 'text/plain' ) );
		}

		$to  = self::emails( $atts['to'] ?? array() );
		$cc  = self::emails( $cc );
		$bcc = self::emails( $bcc );
		if ( ! $to && ! $cc && ! $bcc ) {
			return null;
		}

		$payload = array(
			'to'      => $to ? $to : ( $cc ? $cc : $bcc ),
			'subject' => $subject,
		);
		if ( $to && $cc ) {
			$payload['cc'] = $cc;
		}
		if ( $bcc && ( $to || $cc ) ) {
			$payload['bcc'] = $bcc;
		}

		$name = '' !== $o['name'] ? $o['name'] : ( '' !== $from_name ? $from_name : get_bloginfo( 'name' ) );
		/** Filters the sender display name. */
		$name = (string) apply_filters( 'mfh_display_name', $name, $atts );
		if ( '' !== $name ) {
			$payload['displayName'] = $name;
		}

		if ( false !== strpos( $ctype, 'text/html' ) ) {
			$t      = self::tpl();
			$is_doc = false !== stripos( $message, '<html' ) || false !== stripos( $message, '<body' );
			/** Filters whether the branded template is applied to this email. */
			if ( '1' === $t['on'] && false === strpos( $message, self::MARKER ) && ! $is_doc && apply_filters( 'mfh_use_template', true, $atts ) ) {
				$message = self::wrap( $message, $t );
			}
			$payload['html'] = $message;
		} else {
			$payload['text'] = $message;
		}

		// pre_wp_mail runs before WordPress splits newline-separated attachment paths.
		if ( is_string( $attachments ) ) {
			$attachments = explode( "\n", str_replace( "\r\n", "\n", $attachments ) );
		}

		$files = array();
		foreach ( (array) $attachments as $f ) {
			if ( is_string( $f ) && is_readable( $f ) && filesize( $f ) < self::MAX_FILE ) {
				$ft      = wp_check_filetype( basename( $f ) );
				$files[] = array(
					'filename'    => basename( $f ),
					'content'     => base64_encode( (string) file_get_contents( $f ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
					'contentType' => $ft['type'] ? $ft['type'] : 'application/octet-stream',
				);
			}
		}
		if ( $files ) {
			$payload['attachments'] = $files;
		}

		/** Filters the API payload before sending. */
		$payload = apply_filters( 'mfh_payload', $payload, $atts );

		$r = self::request( 'POST', '/api/v1/mailboxes/' . rawurlencode( self::mailbox() ) . '/send', $payload );
		if ( ! is_wp_error( $r ) ) {
			self::log( $payload['to'], $subject, __( 'sent (API)', 'mailer-for-hostinger' ) );
			do_action( 'wp_mail_succeeded', $atts );
			return true;
		}

		/* translators: %s: error message. */
		self::log( $payload['to'], $subject, sprintf( __( 'FAILED: %s', 'mailer-for-hostinger' ), $r->get_error_message() ) );
		do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', $r->get_error_message(), $atts ) );
		return '1' === $o['fallback'] ? null : false;
	}
}

Mailer_For_Hostinger::init();
