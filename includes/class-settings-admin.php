<?php
/**
 * Ekran "Ustawienia": przełączniki wysyłki, czasy, retencja, okno atrybucji, tekst zgody.
 *
 * Zapis: admin-post + nonce + `manage_woocommerce`, a walidacja i bezpiecznik włączenia wysyłki
 * siedzą w `Settings::save()` (D25/D35).
 *
 * @package CartHelper
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

final class SettingsAdmin {

	const PAGE_SLUG   = 'cart-helper-settings';
	const ACTION_SAVE = 'cart_helper_save_settings';

	/** @var string Identyfikator ekranu ustawień (tylko tam ładujemy skrypt). */
	private static $hook = '';

	public static function init() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ), 14 );
		add_action( 'admin_post_' . self::ACTION_SAVE, array( __CLASS__, 'handle_save' ) );
	}

	public static function register_menu() {
		$hook = add_submenu_page(
			Plugin::MENU_SLUG,
			__( 'Settings', 'cart-helper' ),
			__( 'Settings', 'cart-helper' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			array( __CLASS__, 'render' )
		);
		self::$hook = (string) $hook;
		Dashboard::track( $hook );
	}

	/** Okienko potwierdzenia przy wyłączaniu pola zgody i przycisk "Wstaw przykład". */
	public static function enqueue( $hook_suffix ) {
		if ( '' !== self::$hook && self::$hook === $hook_suffix ) {
			wp_enqueue_script( 'cart-helper-settings', CART_HELPER_URL . 'assets/settings.js', array(), CART_HELPER_VERSION, true );
		}
	}

	public static function handle_save() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'cart-helper' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION_SAVE );

		$input  = isset( $_POST['ch'] ) && is_array( $_POST['ch'] ) ? wp_unslash( $_POST['ch'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- nonce sprawdzony wyżej, wartości czyści Settings::save().
		$messages = Settings::save( $input );
		$code     = in_array( 'consent_not_confirmed', $messages, true ) ? 'consent_kept' : 'saved';

		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE_SLUG, 'ch_notice' => $code ), admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function notice( $code ) {
		$map = array(
			'saved'        => array( 'success', __( 'Settings saved.', 'cart-helper' ) ),
			'consent_kept' => array( 'warning', __( 'The consent checkbox stays on. To turn it off, untick it and confirm in the window that appears. The other settings have been saved.', 'cart-helper' ) ),
		);
		return isset( $map[ $code ] ) ? $map[ $code ] : null;
	}

	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$code   = isset( $_GET['ch_notice'] ) ? sanitize_key( wp_unslash( $_GET['ch_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- tylko komunikat.
		$notice = self::notice( $code );
		$s      = Settings::all();
		?>
		<?php AdminUi::open( self::PAGE_SLUG, __( 'Settings', 'cart-helper' ) ); ?>

			<?php if ( $notice ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice[0] ); ?> is-dismissible"><p><?php echo esc_html( $notice[1] ); ?></p></div>
			<?php endif; ?>

			<div class="ch-mode<?php echo Mailer::is_live() ? ' ch-mode--live' : ''; ?>" role="status">
				<strong><?php echo esc_html( Dashboard::mode_text() ); ?></strong>
				<span><?php echo esc_html( __( 'Payment reminder:', 'cart-helper' ) . ' ' . Dashboard::pending_state_text() ); ?></span>
			</div>

			<form class="ch-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_SAVE ); ?>">
				<?php wp_nonce_field( self::ACTION_SAVE ); ?>

				<fieldset>
					<legend><?php esc_html_e( 'Sending to customers', 'cart-helper' ); ?></legend>
					<?php
					self::checkbox( 'automation_enabled', ! empty( $s['automation_enabled'] ), __( 'Sending enabled', 'cart-helper' ), __( 'Main switch: messages about an abandoned cart and an unpaid order go out to customers. Untick to pause sending (e.g. while working on the store).', 'cart-helper' ) );
					self::checkbox( 'pending_enabled', Settings::pending_enabled(), __( 'Unpaid order reminder', 'cart-helper' ), __( 'One message to a customer who placed an order but did not pay for it. Works only when sending is enabled. Untick to send only abandoned cart messages (the manual reminder in the order is still available).', 'cart-helper' ) );
					self::number( 'hourly_limit', Settings::hourly_limit(), 1, 500, __( 'Messages per hour limit (whole store)', 'cart-helper' ), __( 'A safeguard against floods, e.g. when a bot saves many addresses. When exceeded, sending for that hour stops, an alert appears in the dashboard, and waiting messages go out in the next hour. From 1 to 500, default 20.', 'cart-helper' ) );
					self::number( 'capture_limit', Settings::capture_limit(), 5, 1000, __( 'New saved carts per hour limit (whole store)', 'cart-helper' ), __( 'A safeguard against bots that fill in other people’s addresses. When exceeded, new carts are not saved until the next hour and an alert appears in the dashboard. Carts already saved keep updating. From 5 to 1000, default 60. In addition, one address gets at most 2 cart messages in 7 days.', 'cart-helper' ) );
					?>
					<?php
					if ( PendingReminder::legacy_active() ) :
						?>
						<p class="ch-warn"><?php esc_html_e( 'On this store other code (e.g. an old snippet) is already sending payment reminders. As long as it is active, the Cart Helper payment reminder is blocked so that the customer does not receive two messages.', 'cart-helper' ); ?></p>
					<?php endif; ?>
				</fieldset>

				<fieldset>
					<legend><?php esc_html_e( 'Exit popup', 'cart-helper' ); ?></legend>
					<?php
					self::checkbox( 'popup_enabled', Settings::popup_enabled(), __( 'Popup asking for an email (desktop only)', 'cart-helper' ), __( 'When a customer in the cart or at checkout moves the cursor out through the top edge of the window without having ticked the consent, a popup appears asking for an email address so the cart link can be sent. At most once per browser session, with no coupon. There is no popup on phones. Works only when sending is enabled. Saves from the popup have the “Saved from the exit popup” event in the record history.', 'cart-helper' ) );
					?>
				</fieldset>

				<fieldset>
					<legend><?php esc_html_e( 'Timing', 'cart-helper' ); ?></legend>
					<?php
					?>
					<p class="description">
						<?php esc_html_e( 'You set when each message goes out in its editor.', 'cart-helper' ); ?>
						<a href="<?php echo esc_url( Dashboard::page_url( EmailAdmin::PAGE_SLUG ) ); ?>"><?php esc_html_e( 'Messages', 'cart-helper' ); ?></a>
					</p>
					<?php
					self::number( 'token_days', Settings::token_days(), 1, 30, __( 'Link validity in the message (days)', 'cart-helper' ), __( 'From 1 to 30 days, no longer than the personal data retention period. The payment link in the unpaid order reminder is valid for at most 2 days.', 'cart-helper' ) );
					self::number( 'attribution_days', Settings::attribution_days(), 1, 30, __( 'Attribution window (days)', 'cart-helper' ), __( 'How many days after a link click a paid order counts toward the message in reports. From 1 to 30, default 7. It changes only how things are counted, not the data.', 'cart-helper' ) );
					?>
				</fieldset>

				<fieldset>
					<legend><?php esc_html_e( 'Data storage', 'cart-helper' ); ?></legend>
					<?php
					self::checkbox( 'click_tracking', Settings::click_tracking(), __( 'Record link clicks', 'cart-helper' ), __( 'Off by default. On: the plugin records that a link in a reminder was opened and counts a paid order after it as recovered. Off: no new clicks are saved and the links still work. Clicks recorded earlier stay in reports until the statistics history is deleted. Before you turn it on, check that you have a legal basis and that your privacy policy mentions it.', 'cart-helper' ) );
					self::number( 'retention_days', Settings::retention_days(), 1, 365, __( 'Personal data and cart deleted after (days since last activity)', 'cart-helper' ), __( 'From 1 to 365, default 7. Note: shortening this period will delete older personal data during the next automatic cleanup, and this cannot be undone.', 'cart-helper' ) );
					self::number( 'history_days', Settings::history_days(), 1, 730, __( 'Statistics record (without email and cart) deleted after (days)', 'cart-helper' ), __( 'Not shorter than the period above, at most 730, default 90. Reports will not reach further back than this number of days.', 'cart-helper' ) );
					self::checkbox( 'delete_data', ! empty( $s['delete_data'] ), __( 'Delete all plugin data when it is uninstalled', 'cart-helper' ), __( 'Unticked by default: deleting the plugin removes nothing (neither does deactivation). When ticked, deleting the plugin (the “Delete” button on the plugins list) removes the cart and history tables, the settings, the message texts, and the reminder opt-out markers in orders. This cannot be undone.', 'cart-helper' ) );
					?>
				</fieldset>

				<fieldset>
					<legend><?php esc_html_e( 'Message appearance', 'cart-helper' ); ?></legend>
					<div class="ch-field">
						<label for="ch-brand-color"><?php esc_html_e( 'Button and heading colour', 'cart-helper' ); ?></label>
						<input type="text" id="ch-brand-color" class="small-text" name="ch[brand_color]" value="<?php echo esc_attr( (string) $s['brand_color'] ); ?>" placeholder="<?php echo esc_attr( EmailTemplate::auto_color() ); ?>" maxlength="7" pattern="#[0-9a-fA-F]{3}([0-9a-fA-F]{3})?">
						<p class="description"><?php esc_html_e( 'Format #rrggbb, e.g. #2872fa. Empty field = automatic colour (the field shows which one): the plugin takes the colour changed in the WooCommerce email settings, and if there is none, the theme’s button colour.', 'cart-helper' ); ?></p>
					</div>
				</fieldset>

				<fieldset>
					<legend><?php esc_html_e( 'Consent at checkout', 'cart-helper' ); ?></legend>
					<input type="hidden" name="ch[consent_field_present]" value="1">
					<input type="hidden" name="ch[consent_off_confirm]" id="ch-consent-off-confirm" value="">
					<div class="ch-field">
						<label>
							<input type="checkbox" id="ch-consent-field" name="ch[consent_field]" value="1" data-on="<?php echo esc_attr( Settings::consent_field_enabled() ? '1' : '0' ); ?>" <?php checked( Settings::consent_field_enabled() ); ?>>
							<?php esc_html_e( 'Consent checkbox at checkout (recommended in the EU, GDPR)', 'cart-helper' ); ?>
						</label>
						<p class="description"><?php esc_html_e( 'On: customers see an unticked checkbox, and their address and cart are saved only after they tick it. Off: there is no checkbox, and the address and cart are saved after the customer enters an email address. Turning it off is an option only for countries whose privacy and data collection laws allow it. Being outside the EU is not enough. Check the rules that apply to your store and your customers. If your store is in the EU (including Poland) or sells to customers in the EU, keep it on.', 'cart-helper' ); ?></p>
						<p class="description"><?php esc_html_e( 'When you turn the checkbox back on, reminders still waiting for customers saved without it are cancelled, and their saved email address and cart are deleted.', 'cart-helper' ); ?></p>
						<?php if ( function_exists( 'get_privacy_policy_url' ) && '' === (string) get_privacy_policy_url() ) : ?>
							<p class="ch-warn"><?php esc_html_e( 'No privacy policy page is set in WordPress (Settings, Privacy), so customers see no link to it next to the email field. Make sure your store gives them this information.', 'cart-helper' ); ?></p>
						<?php endif; ?>
					</div>
					<dialog id="ch-consent-dialog" class="ch-dialog" aria-labelledby="ch-consent-dialog-title">
						<h2 id="ch-consent-dialog-title"><?php esc_html_e( 'Turning off the consent checkbox', 'cart-helper' ); ?></h2>
						<p><?php esc_html_e( 'Customers will not see the consent checkbox. The plugin will save their address and cart and send them reminders. Turning the checkbox off is an option only for countries whose privacy and data collection laws allow it. Being outside the EU is not enough. If your store is in the EU (including Poland) or sells to customers in the EU, keep it on.', 'cart-helper' ); ?></p>
						<p><?php esc_html_e( 'By clicking “Confirm and turn off” you declare: “I have checked the rules that apply to my store and customers. I turn this mode on at my own responsibility.”', 'cart-helper' ); ?></p>
						<p class="ch-dialog__buttons">
							<button type="button" class="button button-primary" id="ch-consent-confirm"><?php esc_html_e( 'Confirm and turn off', 'cart-helper' ); ?></button>
							<button type="button" class="button" id="ch-consent-cancel"><?php esc_html_e( 'Cancel', 'cart-helper' ); ?></button>
						</p>
					</dialog>
					<div class="ch-field">
						<label for="ch-consent-text"><?php esc_html_e( 'Text of the checkbox below the email address', 'cart-helper' ); ?></label>
						<textarea id="ch-consent-text" name="ch[consent_text]" rows="4" maxlength="400" placeholder="<?php echo esc_attr( Settings::default_consent_text() ); ?>"><?php echo esc_textarea( (string) $s['consent_text'] ); ?></textarea>
						<p class="description">
							<?php
							echo esc_html(
								sprintf(
									/* translators: consent text version */
									__( 'Used when the checkbox is on. Empty = default text (shown as a hint). Up to 400 characters, no formatting. Every change of the content creates a new version of the text saved with the customer’s consent. Current version: %s.', 'cart-helper' ),
									Settings::consent_version()
								)
							);
							?>
						</p>
					</div>
					<div class="ch-field">
						<label for="ch-notice-text"><?php esc_html_e( 'Information below the email field (optional, used when the checkbox is off)', 'cart-helper' ); ?></label>
						<textarea id="ch-notice-text" name="ch[notice_text]" rows="3" maxlength="400"><?php echo esc_textarea( Settings::notice_text() ); ?></textarea>
						<p><button type="button" class="button" id="ch-notice-example" data-example="<?php echo esc_attr( Settings::notice_example() ); ?>"><?php esc_html_e( 'Insert example', 'cart-helper' ); ?></button></p>
						<p class="description"><?php esc_html_e( 'Empty = customers see nothing there. If you enter text, a “No, thanks” link is added after it. If the text cannot be displayed on the page, the address is not saved. Up to 400 characters.', 'cart-helper' ); ?></p>
					</div>
				</fieldset>

				<fieldset>
						<legend><?php esc_html_e( 'What data we save and for how long', 'cart-helper' ); ?></legend>
						<p class="description">
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: days of retention of personal data, 2: days of retention of the statistics record */
									Settings::consent_field_enabled()
										/* translators: 1: days of retention of personal data, 2: days of retention of the statistics record */
										? __( 'Only after the customer ticks the consent box (the box is unticked by default): email address, cart contents, consent date, version and wording. The address and cart are deleted %1$d days after the last activity, and the rest of the record, kept for statistics, after %2$d days. The unpaid order reminder (a separate switch above) reads the address from the order itself and does not save it a second time. The plugin does not send data to external servers and does not save the IP address.', 'cart-helper' )
										/* translators: 1: days of retention of personal data, 2: days of retention of the statistics record */
										: __( 'The consent checkbox is off: the email address and cart contents are saved after the customer enters the address. They are deleted %1$d days after the last activity, and the rest of the record, kept for statistics, after %2$d days. After an opt-out with the link in a message the plugin keeps a one-way fingerprint of the address (not the address itself). The unpaid order reminder (a separate switch above) reads the address from the order itself and does not save it a second time. The plugin does not send data to external servers and does not save the IP address.', 'cart-helper' ),
									Settings::retention_days(),
									Settings::history_days()
								)
							);
							?>
						</p>
					</fieldset>

					<fieldset>
						<legend><?php esc_html_e( 'Information for customers (for the privacy policy)', 'cart-helper' ); ?></legend>
						<div class="ch-field">
							<label for="ch-policy-text"><?php esc_html_e( 'Draft text to copy', 'cart-helper' ); ?></label>
							<textarea id="ch-policy-text" rows="9" readonly><?php echo esc_textarea( Privacy::policy_text() ); ?></textarea>
							<p class="description"><?php esc_html_e( 'This is a draft describing how the plugin works, not legal advice. Have a lawyer review it before publishing: the legal basis and final wording depend on your store. The same draft is in the WordPress privacy guide (Settings, Privacy).', 'cart-helper' ); ?></p>
						</div>
					</fieldset>

					<?php submit_button( __( 'Save settings', 'cart-helper' ) ); ?>
			</form>
		<?php
		AdminUi::close();
	}

	private static function checkbox( $key, $checked, $label, $help ) {
		?>
		<div class="ch-field">
			<label>
				<input type="checkbox" name="ch[<?php echo esc_attr( $key ); ?>]" value="1" <?php checked( $checked ); ?>>
				<?php echo esc_html( $label ); ?>
			</label>
			<p class="description"><?php echo esc_html( $help ); ?></p>
		</div>
		<?php
	}

	private static function number( $key, $value, $min, $max, $label, $help ) {
		$id = 'ch-' . $key;
		?>
		<div class="ch-field">
			<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
			<input type="number" class="small-text" id="<?php echo esc_attr( $id ); ?>" name="ch[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( (string) (int) $value ); ?>" min="<?php echo esc_attr( (string) $min ); ?>" max="<?php echo esc_attr( (string) $max ); ?>" step="1" required>
			<p class="description"><?php echo esc_html( $help ); ?></p>
		</div>
		<?php
	}
}
