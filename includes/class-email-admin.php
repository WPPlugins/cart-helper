<?php
/**
 * Ekran "Wiadomości": lista wiadomości (włącznik, czas, wyniki, adres testowy) i edytor jednej wiadomości
 * w panelu bocznym z podglądem na żywo i wiadomością testową.
 *
 * Podgląd i test używają przykładowych produktów sklepu, nigdy danych klientów.
 * Wysyłka testowa idzie wyłącznie na adres zapisany w ustawieniach (Mailer::send_test pilnuje tego drugi raz).
 *
 * @package CartHelper
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

final class EmailAdmin {

	const PAGE_SLUG      = 'cart-helper-email';
	const ACTION_SAVE    = 'cart_helper_save_test_email';
	const ACTION_SEND    = 'cart_helper_send_test';
	const ACTION_TEXTS   = 'cart_helper_save_texts';
	const ACTION_RESET   = 'cart_helper_reset_texts';
	const ACTION_TOGGLE  = 'cart_helper_toggle_message';
	const ACTION_PREVIEW = 'cart_helper_preview';

	const SCRIPT_HANDLE = 'cart-helper-editor';
	const STATS_DAYS    = 30;

	/** @var string Hook ekranu (do ładowania skryptu edytora). */
	private static $hook = '';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ), 12 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_post_' . self::ACTION_SAVE, array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_' . self::ACTION_SEND, array( __CLASS__, 'handle_send' ) );
		add_action( 'admin_post_' . self::ACTION_TEXTS, array( __CLASS__, 'handle_texts' ) );
		add_action( 'admin_post_' . self::ACTION_RESET, array( __CLASS__, 'handle_reset' ) );
		add_action( 'admin_post_' . self::ACTION_TOGGLE, array( __CLASS__, 'handle_toggle' ) );
		add_action( 'wp_ajax_' . self::ACTION_PREVIEW, array( __CLASS__, 'handle_preview' ) );
	}

	public static function register_menu() {
		$hook = add_submenu_page(
			Plugin::MENU_SLUG,
			__( 'Messages', 'cart-helper' ),
			__( 'Messages', 'cart-helper' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			array( __CLASS__, 'render' )
		);
		self::$hook = (string) $hook;
		Dashboard::track( $hook );
	}

	/** Edytor otwiera się tylko dla znanego wariantu w adresie; w każdym innym przypadku widać listę. */
	private static function editor_variant() {
		$variant = isset( $_GET['variant'] ) ? sanitize_key( wp_unslash( $_GET['variant'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- wartość z whitelisty, bez zapisu.
		return isset( EmailTemplate::variants()[ $variant ] ) ? $variant : '';
	}

	public static function enqueue( $hook_suffix ) {
		$variant = self::editor_variant();
		if ( '' === self::$hook || self::$hook !== $hook_suffix || '' === $variant ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_script( self::SCRIPT_HANDLE, CART_HELPER_URL . 'assets/editor.js', array( 'jquery' ), CART_HELPER_VERSION, true );
		wp_localize_script(
			self::SCRIPT_HANDLE,
			'cartHelperEditor',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'action'  => self::ACTION_PREVIEW,
				'nonce'   => wp_create_nonce( self::ACTION_PREVIEW ),
				'variant' => $variant,
				'presets' => array(
					'pl' => EmailTemplate::defaults_in( $variant, 'pl' ),
					'en' => EmailTemplate::defaults_in( $variant, 'en' ),
				),
				'i18n'    => array(
					'confirmPreset' => __( 'Replace all texts of this message with the ready-made ones? Nothing is saved until you click “Save”.', 'cart-helper' ),
					'previewFailed' => __( 'The preview could not be refreshed. Save the message and reload the page.', 'cart-helper' ),
				),
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Akcje                                                               */
	/* ------------------------------------------------------------------ */

	/** Wariant z żądania (whitelista): `cart` albo `pending`. */
	private static function variant_from( $source ) {
		$variant = isset( $source['variant'] ) ? sanitize_key( wp_unslash( $source['variant'] ) ) : 'cart'; // phpcs:ignore WordPress.Security.NonceVerification -- wartość z whitelisty.
		return isset( EmailTemplate::variants()[ $variant ] ) ? $variant : 'cart';
	}

	public static function handle_texts() {
		self::guard( self::ACTION_TEXTS );
		$variant = self::variant_from( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification -- sprawdzone w guard().
		$input   = isset( $_POST['texts'] ) && is_array( $_POST['texts'] ) ? $_POST['texts'] : array(); // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- sanitizacja w EmailTemplate::save_texts().
		EmailTemplate::save_texts( $variant, $input );
		if ( isset( $_POST['delay'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- sprawdzone w guard().
			Settings::save_delay( $variant, sanitize_text_field( wp_unslash( $_POST['delay'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification -- sprawdzone w guard().
		}
		self::back( 'texts_saved', $variant );
	}

	public static function handle_reset() {
		self::guard( self::ACTION_RESET );
		$variant = self::variant_from( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification -- sprawdzone w guard().
		EmailTemplate::reset_texts( $variant );
		self::back( 'texts_reset', $variant );
	}

	public static function handle_toggle() {
		self::guard( self::ACTION_TOGGLE );
		$variant = self::variant_from( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification -- sprawdzone w guard().
		$enabled = ! empty( $_POST['enabled'] ); // phpcs:ignore WordPress.Security.NonceVerification -- sprawdzone w guard().
		Settings::save_message_enabled( $variant, $enabled );
		self::back( $enabled ? 'message_on' : 'message_off' );
	}

	public static function handle_save() {
		self::guard( self::ACTION_SAVE );
		$email = isset( $_POST['test_email'] ) ? sanitize_text_field( wp_unslash( $_POST['test_email'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- sprawdzone w guard().
		self::back( Settings::save_test_email( $email ) ? 'saved' : 'bad_address' );
	}

	public static function handle_send() {
		self::guard( self::ACTION_SEND );
		$variant = self::variant_from( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification -- sprawdzone w guard().
		$result  = Mailer::send_test( Settings::test_email(), $variant ); // Adres tylko z ustawień, nigdy z żądania.
		self::back( $result, $variant );
	}

	/** Podgląd niezapisanej treści. Tylko odczyt: niczego nie zapisuje i niczego nie wysyła. */
	public static function handle_preview() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( null, 403 );
		}
		check_ajax_referer( self::ACTION_PREVIEW, 'nonce' );
		$variant = self::variant_from( $_POST );
		$input   = isset( $_POST['texts'] ) && is_array( $_POST['texts'] ) ? $_POST['texts'] : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitizacja w EmailTemplate::sanitize_texts().
		$mail    = self::sample_mail( $variant, EmailTemplate::sanitize_texts( $variant, $input ) );
		wp_send_json_success(
			array(
				'subject' => $mail['subject'],
				'html'    => $mail['html'],
			)
		);
	}

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'cart-helper' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/** Powrót na listę albo (z wariantem) do edytora. */
	private static function back( $notice, $variant = '' ) {
		$args = array(
			'page'      => self::PAGE_SLUG,
			'ch_notice' => sanitize_key( $notice ),
		);
		if ( '' !== $variant ) {
			$args['variant'] = $variant;
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function notice_text( $code ) {
		$map = array(
			'saved'            => array( 'success', __( 'Test address saved.', 'cart-helper' ) ),
			'bad_address'      => array( 'error', __( 'This is not a valid email address.', 'cart-helper' ) ),
			'sent'             => array( 'success', __( 'The test message was handed over for sending to the test address. Check the inbox (this means “handed over to the mail system”, not “delivered”).', 'cart-helper' ) ),
			'failed'           => array( 'error', __( 'The message could not be handed over for sending. Check the store’s mail settings.', 'cart-helper' ) ),
			'no_test_address'  => array( 'warning', __( 'Save the test address first.', 'cart-helper' ) ),
			'not_test_address' => array( 'error', __( 'A test message can only be sent to the saved test address.', 'cart-helper' ) ),
			'texts_saved'      => array( 'success', __( 'Message saved. The changes apply to the next messages sent.', 'cart-helper' ) ),
			'texts_reset'      => array( 'success', __( 'Default message texts restored.', 'cart-helper' ) ),
			'message_on'       => array( 'success', __( 'Message switched on.', 'cart-helper' ) ),
			'message_off'      => array( 'success', __( 'Message switched off.', 'cart-helper' ) ),
		);
		return isset( $map[ $code ] ) ? $map[ $code ] : null;
	}

	private static function render_notice() {
		$code   = isset( $_GET['ch_notice'] ) ? sanitize_key( wp_unslash( $_GET['ch_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- tylko komunikat.
		$notice = self::notice_text( $code );
		if ( $notice ) {
			echo '<div class="notice notice-' . esc_attr( $notice[0] ) . ' is-dismissible"><p>' . esc_html( $notice[1] ) . '</p></div>';
		}
	}

	/** Wiadomość z przykładowymi produktami (podgląd). `$texts` = null: zapisane teksty. */
	private static function sample_mail( $variant, $texts = null ) {
		$data = array_merge(
			Mailer::sample_data(),
			array(
				'cta_url'      => '#',
				'optout_url'   => '#',
				'variant'      => $variant,
				'order_number' => '12345',
			)
		);
		if ( null !== $texts ) {
			$data['texts'] = $texts;
		}
		return EmailTemplate::render( $data );
	}

	private static function delay_minutes( $variant ) {
		return 'pending' === $variant ? (int) round( Settings::pending_delay() / 60 ) : Settings::abandon_minutes();
	}

	/** „po 45 min” albo „po 2,5 godz.” (godziny tylko przy pełnych i połówkach). */
	private static function delay_label( $minutes ) {
		if ( $minutes >= 60 && 0 === $minutes % 30 ) {
			/* translators: number of hours */
			return sprintf( __( 'after %s h', 'cart-helper' ), number_format_i18n( $minutes / 60, 0 === $minutes % 60 ? 0 : 1 ) );
		}
		/* translators: number of minutes */
		return sprintf( __( 'after %d min', 'cart-helper' ), $minutes );
	}

	private static function message_name( $variant ) {
		return 'pending' === $variant ? __( 'Payment reminder', 'cart-helper' ) : __( 'Cart reminder', 'cart-helper' );
	}

	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$variant = self::editor_variant();
		if ( '' === $variant ) {
			self::render_list();
		} else {
			self::render_editor( $variant );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Lista                                                               */
	/* ------------------------------------------------------------------ */

	private static function render_list() {
		AdminUi::open(
			self::PAGE_SLUG,
			__( 'Messages', 'cart-helper' ),
			/* translators: number of days */
			sprintf( __( 'Figures from the last %d days. After a purchase or an opt-out the message is not sent.', 'cart-helper' ), self::STATS_DAYS )
		);
		self::render_notice();

		if ( ! Mailer::is_live() ) {
			echo '<p class="ch-warn">' . esc_html( Dashboard::mode_text() ) . ' <a href="' . esc_url( Dashboard::page_url( SettingsAdmin::PAGE_SLUG ) ) . '">' . esc_html__( 'Settings', 'cart-helper' ) . '</a></p>';
		}

		self::render_card( 'cart', __( 'Abandoned cart', 'cart-helper' ), __( 'without activity', 'cart-helper' ), Settings::cart_enabled(), Status::SOURCE_CHECKOUT );
		self::render_card( 'pending', __( 'Unpaid order', 'cart-helper' ), __( 'since the order', 'cart-helper' ), Settings::pending_enabled(), Status::SOURCE_PENDING );

		$test = Settings::test_email();
		?>
		<form class="ch-panel ch-testbox" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_SAVE ); ?>">
			<?php wp_nonce_field( self::ACTION_SAVE ); ?>
			<div class="ch-testbox__field">
				<label for="cart-helper-test-email"><?php esc_html_e( 'Address for test messages', 'cart-helper' ); ?></label>
				<p><?php esc_html_e( 'The test goes only to this address and contains sample products from the store. It does not touch customer data.', 'cart-helper' ); ?></p>
				<input type="email" id="cart-helper-test-email" name="test_email" value="<?php echo esc_attr( $test ); ?>" placeholder="adres@przyklad.pl">
			</div>
			<button type="submit" class="ch-btn"><?php esc_html_e( 'Save test address', 'cart-helper' ); ?></button>
		</form>
		<?php
		AdminUi::close();
	}

	private static function render_card( $variant, $heading, $since, $enabled, $source ) {
		$funnel  = Installer::tables_exist() ? Analytics::report( self::STATS_DAYS, $source )['funnel'] : null;
		$mail    = self::sample_mail( $variant );
		$name    = self::message_name( $variant );
		$blocked = 'pending' === $variant && PendingReminder::legacy_active();
		?>
		<h2><?php echo esc_html( $heading ); ?></h2>
		<div class="ch-step">
			<div class="ch-step__time">
				<strong class="<?php echo 'pending' === $variant ? 'is-sand' : ''; ?>"><?php echo esc_html( self::delay_label( self::delay_minutes( $variant ) ) ); ?></strong>
				<span><?php echo esc_html( $since ); ?></span>
			</div>
			<div class="ch-panel ch-step__card">
				<div class="ch-step__info">
					<p class="ch-step__name"><?php echo esc_html( $name ); ?></p>
					<p><?php echo esc_html( __( 'Subject:', 'cart-helper' ) . ' ' . $mail['subject'] ); ?></p>
					<?php if ( $funnel ) : ?>
						<p class="ch-step__stats">
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: sent, 2: clicked, 3: recovered from email */
									__( 'sent %1$s · clicked %2$s · recovered from email %3$s', 'cart-helper' ),
									AnalyticsAdmin::num( $funnel['sent'] ),
									AnalyticsAdmin::num( $funnel['clicked'] ),
									AnalyticsAdmin::num( $funnel['attributed'] )
								)
							);
							?>
						</p>
					<?php endif; ?>
					<?php if ( $blocked ) : ?>
						<p class="ch-warn"><?php esc_html_e( 'On this store other code (e.g. an old snippet) is already sending payment reminders. As long as it is active, the Cart Helper payment reminder is blocked so that the customer does not receive two messages.', 'cart-helper' ); ?></p>
					<?php endif; ?>
				</div>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_TOGGLE ); ?>">
					<input type="hidden" name="variant" value="<?php echo esc_attr( $variant ); ?>">
					<input type="hidden" name="enabled" value="<?php echo $enabled ? '0' : '1'; ?>">
					<?php wp_nonce_field( self::ACTION_TOGGLE ); ?>
					<button type="submit" class="ch-switch" role="switch" aria-checked="<?php echo $enabled ? 'true' : 'false'; ?>" aria-label="<?php echo esc_attr( $name ); ?>">
						<span class="ch-switch__track" aria-hidden="true"><span></span></span>
						<?php echo $enabled ? esc_html__( 'On', 'cart-helper' ) : esc_html__( 'Off', 'cart-helper' ); ?>
					</button>
				</form>
				<a class="ch-btn" href="<?php echo esc_url( Dashboard::page_url( self::PAGE_SLUG, array( 'variant' => $variant ) ) ); ?>"><?php esc_html_e( 'Edit', 'cart-helper' ); ?></a>
			</div>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Edytor                                                              */
	/* ------------------------------------------------------------------ */

	private static function render_editor( $variant ) {
		$texts = EmailTemplate::texts( $variant );
		$list  = Dashboard::page_url( self::PAGE_SLUG );
		$mail  = self::sample_mail( $variant );
		$test  = Settings::test_email();
		$since = 'pending' === $variant ? __( 'minutes after the order is placed', 'cart-helper' ) : __( 'minutes without activity', 'cart-helper' );
		?>
		<div class="wrap ch-app ch-app--editor">
			<div class="ch-drawer">
				<?php
				AdminUi::top(
					self::PAGE_SLUG,
					static function () use ( $list ) {
						?>
						<div class="ch-top__actions">
							<a href="<?php echo esc_url( $list ); ?>"><?php esc_html_e( 'Close', 'cart-helper' ); ?></a>
							<button type="submit" form="ch-editor-form" class="ch-btn ch-btn--mint"><?php esc_html_e( 'Save', 'cart-helper' ); ?></button>
						</div>
						<?php
					}
				);
				?>
				<hr class="wp-header-end">
				<?php self::render_notice(); ?>
				<div class="ch-editor">
					<div class="ch-editor__form">
						<h1 class="ch-title"><?php echo esc_html( self::message_name( $variant ) ); ?></h1>
						<form id="ch-editor-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_TEXTS ); ?>">
							<input type="hidden" name="variant" value="<?php echo esc_attr( $variant ); ?>">
							<?php wp_nonce_field( self::ACTION_TEXTS ); ?>
							<div class="ch-editor__row">
								<div class="ch-input">
									<label for="ch-delay"><?php esc_html_e( 'Send after', 'cart-helper' ); ?></label>
									<span class="ch-input__inline">
										<input type="number" id="ch-delay" name="delay" min="5" max="1440" step="1" required value="<?php echo esc_attr( (string) self::delay_minutes( $variant ) ); ?>">
										<?php echo esc_html( $since ); ?>
									</span>
								</div>
								<div class="ch-input">
									<label for="ch-preset"><?php esc_html_e( 'Ready-made texts', 'cart-helper' ); ?></label>
									<select id="ch-preset">
										<option value=""><?php esc_html_e( 'Choose…', 'cart-helper' ); ?></option>
										<option value="pl"><?php esc_html_e( 'Default (Polish)', 'cart-helper' ); ?></option>
										<option value="en"><?php esc_html_e( 'Default (English)', 'cart-helper' ); ?></option>
									</select>
								</div>
							</div>
							<?php foreach ( EmailTemplate::fields() as $key => $field ) : ?>
								<?php $id = 'ch-text-' . $key; ?>
								<div class="ch-input">
									<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $field[0] ); ?></label>
									<?php if ( 'intro' === $key ) : ?>
										<?php
										wp_editor(
											$texts[ $key ],
											$id,
											array(
												'textarea_name' => 'texts[intro]',
												'textarea_rows' => 9,
												'media_buttons' => current_user_can( 'upload_files' ),
												'tinymce'       => array(
													'toolbar1' => 'bold,italic,bullist,numlist,link,unlink,undo,redo',
													'toolbar2' => '',
												),
											)
										);
										?>
										<div class="ch-inserts">
											<span><?php esc_html_e( 'Insert:', 'cart-helper' ); ?></span>
											<?php foreach ( EmailTemplate::placeholders( $variant ) as $tag => $label ) : ?>
												<button type="button" class="ch-insert" data-tag="<?php echo esc_attr( $tag ); ?>"><?php echo esc_html( $label ); ?> <code><?php echo esc_html( $tag ); ?></code></button>
											<?php endforeach; ?>
										</div>
									<?php elseif ( $field[1] ) : ?>
										<textarea id="<?php echo esc_attr( $id ); ?>" name="texts[<?php echo esc_attr( $key ); ?>]" rows="3" maxlength="1000"><?php echo esc_textarea( $texts[ $key ] ); ?></textarea>
									<?php else : ?>
										<input type="text" id="<?php echo esc_attr( $id ); ?>" name="texts[<?php echo esc_attr( $key ); ?>]" maxlength="200" value="<?php echo esc_attr( $texts[ $key ] ); ?>">
									<?php endif; ?>
								</div>
							<?php endforeach; ?>
						</form>
						<p class="ch-note"><?php esc_html_e( 'The product list, the button with the link and the opt-out link are always added. You cannot remove them by accident.', 'cart-helper' ); ?></p>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Restore the default texts of this message?', 'cart-helper' ) ); ?>');">
							<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_RESET ); ?>">
							<input type="hidden" name="variant" value="<?php echo esc_attr( $variant ); ?>">
							<?php wp_nonce_field( self::ACTION_RESET ); ?>
							<button type="submit" class="ch-linkbtn"><?php esc_html_e( 'Restore default texts', 'cart-helper' ); ?></button>
						</form>
					</div>
					<div class="ch-editor__preview">
						<div class="ch-seg" role="group" aria-label="<?php esc_attr_e( 'Preview type', 'cart-helper' ); ?>">
							<button type="button" data-view="phone" aria-pressed="true"><?php esc_html_e( 'Phone', 'cart-helper' ); ?></button>
							<button type="button" data-view="desktop" aria-pressed="false"><?php esc_html_e( 'Desktop', 'cart-helper' ); ?></button>
						</div>
						<p class="ch-preview__subject"><?php esc_html_e( 'Subject:', 'cart-helper' ); ?> <strong id="ch-preview-subject"><?php echo esc_html( $mail['subject'] ); ?></strong></p>
						<div id="ch-preview-frame" class="ch-frame ch-frame--phone">
							<iframe id="ch-preview" title="<?php esc_attr_e( 'Message preview', 'cart-helper' ); ?>" sandbox="" srcdoc="<?php echo esc_attr( $mail['html'] ); ?>"></iframe>
						</div>
						<p class="ch-muted" id="ch-preview-status" role="status"></p>
						<div class="ch-panel ch-testsend">
							<div>
								<strong><?php esc_html_e( 'Test message', 'cart-helper' ); ?></strong>
								<span>
									<?php
									if ( '' !== $test ) {
										/* translators: test email address */
										echo esc_html( sprintf( __( 'to %s', 'cart-helper' ), $test ) );
									} else {
										echo '<a href="' . esc_url( $list ) . '">' . esc_html__( 'Save the test address first.', 'cart-helper' ) . '</a>';
									}
									?>
								</span>
							</div>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_SEND ); ?>">
								<input type="hidden" name="variant" value="<?php echo esc_attr( $variant ); ?>">
								<?php wp_nonce_field( self::ACTION_SEND ); ?>
								<button type="submit" class="ch-btn"<?php disabled( '', $test ); ?>><?php esc_html_e( 'Send test', 'cart-helper' ); ?></button>
							</form>
							<p><?php esc_html_e( 'The test sends the last saved content.', 'cart-helper' ); ?></p>
						</div>
					</div>
				</div>
			</div>
		</div>
		<?php
	}
}
