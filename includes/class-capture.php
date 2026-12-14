<?php
/**
 * Zgoda i przechwytywanie checkoutu: klasyczny checkout (shortcode). Checkout Blocks to Etap 2B.
 *
 * Zasady:
 * - checkbox zgody jest niezaznaczony i stoi pod polem e-mail,
 * - sklep może świadomie wyłączyć pole zgody: wtedy adres i koszyk zapisują się po wyjściu z pola e-mail
 *   (rekord `capture_mode = notice`, bez zgody), a pod polem jest tylko opcjonalne zdanie sklepu,
 * - identyfikator checkoutu żyje w sesji WooCommerce (przeglądarka go nie dostarcza),
 * - zgodę udziela i odbiera ten sam endpoint w obu checkoutach; stan trzyma `ConsentState`,
 * - koszyk bierzemy z WC()->cart po stronie serwera, z przeglądarki tylko e-mail i stan zgody,
 * - przy włączonym polu zgody nic identyfikowalnego nie jest zapisywane bez jej zaznaczenia.
 *
 * @package CartHelper
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

final class Capture {

	const AJAX_ACTION  = 'cart_helper_capture';
	const NONCE_ACTION = 'cart_helper_capture';
	const RATE_LIMIT   = 40;  // Maks. żądań na sesję w oknie czasowym.
	const RATE_WINDOW  = 300; // Sekundy.
	const ACTIVITY_GAP = 60;  // Sekundy: częściej nie zapisujemy aktywności.

	/** Przycisk „Nie, dziękuję” wygląda jak link w zdaniu. Bez `outline`, żeby było widać fokus klawiatury. */
	const LINK_BUTTON_STYLE = 'display:inline;width:auto;height:auto;min-width:0;min-height:0;margin:0;padding:0;border:0;border-radius:0;background:none;box-shadow:none;color:inherit;font:inherit;letter-spacing:inherit;line-height:inherit;text-transform:none;text-decoration:underline;vertical-align:baseline;cursor:pointer;';

	const SESSION_NO_THANKS    = 'cart_helper_no_thanks';
	const SESSION_NOTICE_SHOWN = 'cart_helper_notice_shown'; // Checkout Blocks: zdanie sklepu zostało pokazane.
	const HOOK_WITHDRAW        = 'cart_helper_withdraw_retry';
	const WITHDRAW_RETRY       = 900; // Sekundy.
	const OPTOUT_MARGIN        = 15000; // Milisekundy: tyle może się spóźnić żądanie, więc bliższe rezygnacji uznajemy za starsze.

	/** @var string Klucz ostatnio zapisanego rekordu (do cofnięcia, gdy w trakcie zapisu przyszło odwołanie). */
	private static $saved_key = '';

	public static function init() {
		add_filter( 'woocommerce_form_field_email', array( __CLASS__, 'append_consent_checkbox' ), 20, 4 );
		add_action( 'wp', array( __CLASS__, 'ensure_session' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'wc_ajax_' . self::AJAX_ACTION, array( __CLASS__, 'handle_request' ) );
		add_action( self::HOOK_WITHDRAW, array( __CLASS__, 'retry_withdraw' ), 10, 3 );
		add_action( Abandonment::HOOK_SWEEP, array( __CLASS__, 'retry_held' ) );
	}

	/**
	 * Dokleja niezaznaczony checkbox zgody pod polem billing_email klasycznego checkoutu.
	 * Pole nie ma atrybutu name, więc nie trafia do zamówienia.
	 *
	 * @param string $field Gotowy HTML pola.
	 * @param string $key   Klucz pola.
	 */
	public static function append_consent_checkbox( $field, $key, $args = array(), $value = null ) {
		if ( 'billing_email' !== $key || ! is_checkout() || ! Settings::capture_active() ) {
			return $field;
		}
		// Pole-pułapka dla botów: człowiek go nie widzi, więc nigdy go nie wypełnia.
		$trap = '<span class="cart-helper-hp" aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden;"><input type="text" id="cart_helper_hp" tabindex="-1" autocomplete="off" value="" /></span>';
		if ( ! Settings::consent_field_enabled() ) {
			$notice = Settings::notice_text();
			if ( '' === $notice ) {
				return $field . $trap; // Bez zdania sklepu klient nic nie widzi.
			}
			$html  = '<p class="form-row form-row-wide cart-helper-notice" id="cart_helper_notice_field">';
			$html .= '<span id="cart_helper_notice">' . esc_html( $notice ) . ' <button type="button" id="cart_helper_no_thanks" style="' . esc_attr( self::LINK_BUTTON_STYLE ) . '">' . esc_html__( 'No, thanks', 'cart-helper' ) . '</button></span>';
			$html .= $trap . self::privacy_link() . '</p>';
			return $field . $html;
		}
		$html  = '<p class="form-row form-row-wide cart-helper-consent" id="cart_helper_consent_field">';
		$html .= '<label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox">';
		$html .= '<input type="checkbox" class="woocommerce-form__input woocommerce-form__input-checkbox input-checkbox" id="cart_helper_consent" value="1" data-ch-text="' . esc_attr( Settings::consent_text_ref() ) . '" /> ';
		$html .= '<span>' . esc_html( Settings::consent_text() ) . '</span>';
		$html .= '</label>';
		$html .= $trap;
		$html .= self::privacy_link();
		$html .= '</p>';
		return $field . $html;
	}

	/** Adres strony polityki prywatności sklepu albo pusty ciąg. */
	private static function privacy_url() {
		return function_exists( 'get_privacy_policy_url' ) ? (string) get_privacy_policy_url() : '';
	}

	/** Informacja w chwili zbierania adresu (RODO art. 13). Poza etykietą, żeby klik nie zaznaczał zgody. */
	private static function privacy_link() {
		$url = self::privacy_url();
		if ( '' === $url ) {
			return '';
		}
		return '<span class="cart-helper-privacy" style="display:block;"><small><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener" style="text-decoration:underline;">' . esc_html__( 'Privacy policy', 'cart-helper' ) . '</a></small></span>';
	}

	public static function enqueue_assets() {
		if ( ! Settings::capture_active() || ! function_exists( 'is_checkout' ) || ! self::on_checkout_page() || is_order_received_page() || is_checkout_pay_page() ) {
			return;
		}
		wp_enqueue_script(
			'cart-helper-capture',
			CART_HELPER_URL . 'assets/capture.js',
			array(),
			CART_HELPER_VERSION,
			true
		);
		wp_localize_script(
			'cart-helper-capture',
			'cartHelperCapture',
			array(
				'url'      => \WC_AJAX::get_endpoint( self::AJAX_ACTION ),
				'rev'      => Settings::consent_field_enabled() ? ConsentState::rev() : '',
				'nonce'    => self::token(),
				'stamp'    => Guard::stamp(),
				'debounce' => 1200,
				'mode'     => Settings::consent_field_enabled() ? 'consent' : 'notice',
				'notice'   => Settings::consent_field_enabled() ? '' : Settings::notice_text(),
				'noThanks' => __( 'No, thanks', 'cart-helper' ),
				'noThanksStyle' => self::LINK_BUTTON_STYLE,
				'privacy'  => __( 'Privacy policy', 'cart-helper' ),
				'privacyUrl' => esc_url_raw( self::privacy_url() ),
				'declined' => __( 'We will not send you a reminder about this cart.', 'cart-helper' ),
				'withdrawFailed' => __( 'We could not save the withdrawal of your consent. Tick and untick the box to try again. You can also opt out with the link in any reminder.', 'cart-helper' ),
				'declineFailed'  => __( 'We could not save your choice. Click "No, thanks" again.', 'cart-helper' ),
			)
		);
	}

	/** Strona checkoutu albo dowolna strona z blokiem Checkout. */
	private static function on_checkout_page() {
		return is_checkout() || has_block( 'woocommerce/checkout', get_queried_object_id() );
	}

	/**
	 * Endpoint ?wc-ajax=cart_helper_capture (dla gości i zalogowanych). Jedyna droga, którą można udzielić zgody,
	 * w obu checkoutach i w oknie przy wyjściu.
	 *
	 * Z polem zgody: consent=1 + email, op (numer kliknięcia), rev (wersja stanu zgody znana karcie w chwili
	 * kliknięcia), src (classic|blocks|popup), text_ref; consent=0 + op odwołuje, z changed=1 po usunięciu albo
	 * zmianie adresu. Bez pola zgody: notice, shown, optout, seen, changed, seq.
	 * Wyjście: JSON { ok, state, rev }.
	 */
	public static function handle_request() {
		if ( ! WC()->session || ! WC()->cart ) {
			wp_send_json( array( 'ok' => false, 'error' => 'session' ), 503 );
		}
		$sent = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- to jest odczyt samego tokenu.
		if ( '' === $sent || ! hash_equals( self::token(), $sent ) ) {
			wp_send_json( array( 'ok' => false, 'error' => 'nonce' ), 403 );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- własny token sesji sprawdzony wyżej (hash_equals).

		// Sygnał "klient nadal wypełnia zamówienie": bez danych, dotyczy tylko istniejącego zapisu z tej sesji.
		if ( ! empty( $_POST['activity'] ) ) {
			wp_send_json( array( 'ok' => true, 'state' => self::note_activity() ) );
		}

		$field   = Settings::consent_field_enabled();
		$consent = isset( $_POST['consent'] ) && is_string( $_POST['consent'] ) && '1' === $_POST['consent'];
		$email   = isset( $_POST['email'] ) && is_string( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$notice  = ! $consent && ! empty( $_POST['notice'] );

		$seq    = self::read_seq( isset( $_POST['seq'] ) ? sanitize_text_field( wp_unslash( $_POST['seq'] ) ) : '' );
		$optout = ! $field && ! empty( $_POST['optout'] );
		$seen   = ! $field && ! $optout && ! empty( $_POST['seen'] );
		$saving = ( $consent || $notice ) && ! $optout && ! $seen;

		// Limit dotyczy tylko zapisów. Wycofanie zgody i "Nie, dziękuję" przechodzą zawsze.
		if ( ( $saving || $seen ) && self::is_rate_limited() ) {
			if ( $saving && is_email( $email ) ) {
				self::drop_other_address( $email ); // Klient zmienił adres: poprzedniego nie zostawiamy, choć nowego nie zapiszemy.
			}
			wp_send_json( array( 'ok' => false, 'error' => 'rate' ), 429 );
		}

		if ( $optout ) {
			self::respond(
				self::in_order(
					$seq,
					true,
					function () {
						return self::no_thanks();
					}
				)
			);
		}
		if ( ! $field ) {
			if ( $seen ) {
				WC()->session->set( self::SESSION_NOTICE_SHOWN, 1 );
				wp_send_json( array( 'ok' => true, 'state' => 'seen' ) );
			}
		} elseif ( $notice ) {
			wp_send_json( array( 'ok' => false, 'error' => 'disabled' ), 403 ); // Strona z pamięci podręcznej sprzed włączenia pola zgody.
		}

		if ( $saving && ! Settings::capture_active() ) {
			wp_send_json( array( 'ok' => false, 'error' => 'disabled' ), 403 ); // Wysyłka wyłączona: nie zapisujemy adresów. Wycofanie zgody działa zawsze.
		}

		// Zapis przechodzi dodatkowe sito antybotowe (wycofanie zgody nigdy nie jest blokowane):
		// puste pole-pułapka, podpisana pieczątka czasu strony i minimalny czas wypełnienia.
		if ( $saving ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- pole-pułapka: sprawdzamy tylko, czy jest puste, wartość nie jest używana.
			$trap = isset( $_POST['hp'] ) ? trim( is_string( $_POST['hp'] ) ? wp_unslash( $_POST['hp'] ) : 'array' ) : '';
			if ( '' !== $trap ) {
				wp_send_json( array( 'ok' => true, 'state' => 'skipped_bot' ) );
			}
			$stamp = Guard::check_stamp( isset( $_POST['stamp'] ) ? sanitize_text_field( wp_unslash( $_POST['stamp'] ) ) : '' );
			if ( 'expired' === $stamp ) {
				// Zwykle bot, który powtarza starą pieczątkę. Częste wpisy u prawdziwych klientów = za długa pamięć podręczna strony.
				Logger::warning( 'capture.stamp_expired', 'consent not saved: the checkout page stamp is older than 7 days (a replayed request or a page cached for too long)' );
			}
			if ( 'ok' !== $stamp ) {
				wp_send_json( array( 'ok' => true, 'state' => 'fast' === $stamp ? 'too_fast' : 'skipped_bot' ) );
			}
		}

		// Zdanie sklepu pod polem e-mail: jeśli jest ustawione, a przeglądarka go nie pokazała, nie zapisujemy.
		if ( $notice && '' !== Settings::notice_text() && empty( $_POST['shown'] ) ) {
			wp_send_json( array( 'ok' => true, 'state' => 'skipped_notice' ) );
		}

		// Adres usunięty albo zepsuty przy zaznaczonej zgodzie: stary zapis przestaje obowiązywać (to nie jest wycofanie).
		$changed = ! $saving && ! empty( $_POST['changed'] );
		$op      = self::read_op( isset( $_POST['op'] ) ? sanitize_text_field( wp_unslash( $_POST['op'] ) ) : '' );
		$rev     = isset( $_POST['rev'] ) ? sanitize_text_field( wp_unslash( $_POST['rev'] ) ) : '';
		$via     = isset( $_POST['via'] ) ? sanitize_key( wp_unslash( $_POST['via'] ) ) : '';
		$src     = isset( $_POST['src'] ) ? sanitize_key( wp_unslash( $_POST['src'] ) ) : '';
		$src     = 'popup' === $via ? 'popup' : ( 'blocks' === $src ? 'blocks' : 'classic' );
		// Treść zgody, którą klient miał na stronie (podpisana przy wyświetleniu). false = nie wiadomo, co widział.
		$text_ref = isset( $_POST['text_ref'] ) ? sanitize_text_field( wp_unslash( $_POST['text_ref'] ) ) : '';
		if ( 'blocks' === $src ) {
			$text_ref = (string) WC()->session->get( CaptureBlocks::SESSION_TEXT, '' );
		}
		$shown = Settings::read_consent_text_ref( $text_ref );

		if ( $field && $saving ) {
			$result = self::in_order(
				0,
				false,
				function () use ( $email, $op, $rev, $src, $shown ) {
					return self::agree( $email, $op, $rev, $src, $shown );
				}
			);
		} elseif ( $field ) {
			$result = self::in_order(
				0,
				true,
				function () use ( $op, $changed ) {
					return self::refuse( $op, $changed );
				}
			);
		} else {
			$result = self::in_order(
				$seq,
				! $saving,
				function () use ( $saving, $changed, $email, $consent, $shown ) {
					if ( $saving ) {
						return self::save_without_box( $email, $consent, $shown );
					}
					$revoked = ConsentState::revoke( $changed ? ConsentState::VOIDED : ConsentState::WITHDRAWN );
					if ( $changed ) {
						WC()->session->set( CaptureBlocks::SESSION_FP, null ); // Ten sam adres wpisany ponownie w Checkout Blocks ma się zapisać.
					}
					$result = $changed ? self::void_record( '' ) : self::withdraw();
					return ( false === $revoked || ! ConsentState::wait_for_send( ConsentState::sid() ) ) ? 'error' : $result;
				}
			);
		}
		// Odpowiedź nie zdradza, czy ten adres kiedyś zrezygnował. Nic nie zapisano. Limit nowych zapisów dotyczy tylko
		// adresów bez rezygnacji, więc też musi wyglądać tak samo.
		if ( 'opted_out' === $result || ( $field && 'skipped_limit' === $result ) ) {
			$result = 'saved';
		}

		// Zapis z okna przy wyjściu (ExitPopup) dostaje własne zdarzenie, żeby było widać, skąd przyszedł adres.
		if ( 'popup' === $via && 'saved' === $result ) {
			$row = self::current_record();
			if ( $row ) {
				Repository::add_event( (int) $row['id'], 'popup_signup', array( 'result' => 'saved' ) );
			}
		}
		self::respond( $result );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Klient zaznaczył zgodę (albo ta sama operacja przyszła jeszcze raz: ponowienie, zmiana koszyka). Wołać pod
	 * blokadą z `in_order()`.
	 *
	 * @param string      $email Adres, który klient widział przy kliknięciu.
	 * @param string      $op    Numer kliknięcia.
	 * @param string      $rev   Wersja stanu zgody znana karcie w chwili kliknięcia.
	 * @param string      $src   'classic', 'blocks' albo 'popup'.
	 * @param array|false $shown Treść zgody widziana przez klienta.
	 * @return string Wynik `capture()` albo 'stale_rev' (kliknięcie się nie liczy), 'unconfirmed' (inny adres wymaga
	 *                nowego kliknięcia), 'superseded' (w trakcie zapisu przyszło odwołanie).
	 */
	private static function agree( $email, $op, $rev, $src, $shown ) {
		if ( ! is_email( $email ) ) {
			return 'skipped_email';
		}
		if ( '' === $op ) {
			return 'stale_rev'; // Skrypt ze strony w pamięci podręcznej sprzed aktualizacji.
		}
		$hash    = Optouts::cart_hash( $email );
		$granted = ConsentState::granted();
		if ( $granted && $granted['op'] === $op ) {
			if ( $granted['email'] !== $hash ) {
				// Kliknięcie należało do innego adresu.
				ConsentState::revoke( ConsentState::VOIDED );
				return 'error' === self::void_record( '' ) ? 'error' : 'unconfirmed';
			}
			return self::save_granted( $email, $granted );
		}
		$known = ConsentState::check_rev( $rev );
		if ( null === $known || ConsentState::op_done( $op ) ) {
			return 'stale_rev';
		}
		list( $cut, $issued ) = $known;
		// Rezygnacja z linku nowsza niż wersja karty: kliknięcie liczy się jak sprzed niej, więc `capture()` niczego
		// nie zapisze. Stan i odpowiedź są takie same jak bez rezygnacji.
		$left = Optouts::link_optout_at( $email );
		$at   = ( $left && $left >= $issued ) ? $issued : self::arrived_ms();
		if ( $granted && $granted['email'] !== $hash ) {
			// Nowe kliknięcie przy innym adresie: karty z dawnym adresem tracą swoją zgodę. Warunek na numer: odwołanie,
			// które przyszło w międzyczasie, wygrywa.
			$cut = ConsentState::revoke( ConsentState::VOIDED, $cut );
			if ( false === $cut ) {
				return 'stale_rev';
			}
		}
		$state = array(
			'cut'   => $cut,
			'email' => $hash,
			'op'    => $op,
			'src'   => $src,
			'text'  => $shown,
			'at'    => $at,
		);
		if ( ! ConsentState::grant( $state ) ) {
			self::void_record( $email );
			return 'error';
		}
		return self::save_granted( $email, $state );
	}

	/**
	 * Zapisuje koszyk na podstawie obowiązującej zgody i cofa zapis, jeśli w jego trakcie przyszło odwołanie
	 * (odwołanie nie czeka na blokadę bez końca). Wołać pod blokadą z `in_order()`.
	 *
	 * @param array $state Wynik `ConsentState::granted()` dla tego adresu.
	 */
	public static function save_granted( $email, array $state ) {
		self::$saved_key = '';
		$result          = self::capture( $email, true, $state['text'], (int) $state['at'], (int) $state['cut'] );
		if ( 'saved' === $result && ConsentState::cut() !== (int) $state['cut'] ) {
			$kind = ConsentState::revoked_after( 0 );
			return self::undo_save( ConsentState::VOIDED === $kind || ConsentState::ENDED === $kind );
		}
		return $result;
	}

	/** Klient odznaczył zgodę albo (`$changed`) usunął lub zmienił adres. Działa zawsze, także bez blokady. */
	private static function refuse( $op, $changed ) {
		if ( ConsentState::op_done( $op ) ) {
			return 'noop'; // Ponowienie: nie może odwołać zgody zaznaczonej później.
		}
		$revoked = ConsentState::revoke( $changed ? ConsentState::VOIDED : ConsentState::WITHDRAWN );
		WC()->session->set( CaptureBlocks::SESSION_FP, null );
		$result = $changed ? self::void_record( '' ) : self::withdraw();
		if ( false === $revoked || 'error' === $result || ! ConsentState::wait_for_send( ConsentState::sid() ) ) {
			return 'error';
		}
		ConsentState::remember_op( $op );
		return $result;
	}

	/** Zapis bez pola zgody. "Nie, dziękuję" albo usunięcie adresu w trakcie zapisu go cofa. */
	public static function save_without_box( $email, $ticked, $shown ) {
		self::$saved_key = '';
		$result          = self::capture( $email, $ticked, $shown );
		$kind            = 'saved' === $result ? ConsentState::revoked_after( self::arrived_ms() ) : '';
		if ( '' === $kind ) {
			return $result;
		}
		if ( ConsentState::DECLINED === $kind ) {
			// Sesja tego (starszego) żądania zapisze się na końcu: nie może zgubić odmowy.
			WC()->session->set( self::SESSION_NO_THANKS, 1 );
		}
		return self::undo_save( ConsentState::VOIDED === $kind );
	}

	/** @return string 'superseded' (cofnięty) albo 'error' (cofnięcie się nie zapisało, zostaje blokada wysyłki). */
	private static function undo_save( $voided ) {
		$row   = Repository::get_by_key( self::$saved_key );
		$saved = $row ? self::stop_record( $row, $voided ) : new \WP_Error( 'cart_helper_db', 'Could not read the checkout.' );
		if ( is_wp_error( $saved ) ) {
			Logger::wp_error( 'capture.undo', $saved );
			self::hold_session( $voided );
			return 'error';
		}
		WC()->session->set( CaptureBlocks::SESSION_FP, null );
		return 'superseded';
	}

	/** Odwołuje zgodę i zapis, jeśli dotyczą innego adresu niż podany. */
	private static function drop_other_address( $email ) {
		$granted = Settings::consent_field_enabled() ? ConsentState::granted() : null;
		if ( $granted && Optouts::cart_hash( $email ) !== $granted['email'] ) {
			ConsentState::revoke( ConsentState::VOIDED );
		}
		self::void_record( $email );
	}

	/** Numer operacji z przeglądarki ('' = brak). */
	private static function read_op( $value ) {
		return preg_match( '/^[A-Za-z0-9]{1,40}$/', (string) $value ) ? (string) $value : '';
	}

	/**
	 * Przesuwa czas ostatniej aktywności zapisanego koszyka; porzucony albo czekający na wysyłkę wraca do aktywnych.
	 * Niczego nie tworzy.
	 *
	 * @return string 'touched' albo 'ignored'.
	 */
	public static function note_activity() {
		if ( ! Settings::capture_active() ) {
			return 'ignored';
		}
		$row = self::current_record();
		if ( ! $row || ! in_array( $row['status'], array( Status::ACTIVE, Status::ABANDONED, Status::QUEUED ), true ) || ! Repository::may_contact( $row ) ) {
			return 'ignored';
		}
		if ( (int) strtotime( $row['last_activity_at'] . ' UTC' ) > time() - self::ACTIVITY_GAP ) {
			return 'ignored';
		}
		Repository::touch_activity( (int) $row['id'] );
		Abandonment::after_capture( (int) $row['id'] );
		return 'touched';
	}

	/** Odpowiedź po decyzji klienta. Przy nieaktualnym numerze podajemy ostatni, żeby przeglądarka mogła go przeskoczyć. */
	private static function respond( $result ) {
		$body = array(
			'ok'    => ! in_array( $result, array( 'error', 'busy' ), true ),
			'state' => $result,
		);
		if ( 'stale' === $result ) {
			$body['seq'] = (string) self::last_seq();
		}
		if ( Settings::consent_field_enabled() ) {
			$body['rev'] = ConsentState::rev(); // Dla następnego kliknięcia; skrypt przyjmuje ją tylko po odwołaniu.
		}
		wp_send_json( $body );
	}

	/** Numer decyzji z przeglądarki (rośnie z każdą decyzją) albo 0, gdy go brak. */
	private static function read_seq( $value ) {
		return preg_match( '/^[0-9]{1,15}$/', (string) $value ) ? (int) $value : 0;
	}

	/**
	 * Klucz numeru ostatniej decyzji sesji (tylko tryb bez pola zgody). Klasyczny checkout (numery z przeglądarki)
	 * i Checkout Blocks (czas przyjścia żądania) liczą inaczej, więc mają osobne numery.
	 *
	 * @param string $scope '' = klasyczny checkout, 'blocks' = Checkout Blocks.
	 */
	private static function seq_key( $scope = '' ) {
		return 'cart_helper_seq_' . ( '' === $scope ? '' : $scope . '_' ) . md5( (string) WC()->session->get_customer_id() );
	}

	private static function last_seq( $scope = '' ) {
		return (int) get_transient( self::seq_key( $scope ) );
	}

	/**
	 * Wykonuje decyzję klienta pod jedną blokadą sesji w bazie, wspólną dla obu checkoutów. Sesja WooCommerce się
	 * do tego nie nadaje: równoległe żądania nadpisują ją sobie nawzajem. Odwołanie nie czeka na blokadę bez
	 * końca, więc może wyprzedzić zapis, który jeszcze trwa; dlatego zapis po sobie sprawdza numer odwołań.
	 *
	 * @param int      $seq    Numer decyzji (tryb bez pola zgody); 0 = bez kontroli kolejności.
	 * @param bool     $stop   Wycofanie albo sprzeciw: wykonuje się także bez blokady (zajęta albo błąd bazy).
	 * @param callable $action Właściwa operacja, zwraca stan. Dostaje true, gdy blokada jest potwierdzona.
	 * @param string   $scope  Zakres numerów decyzji, patrz `seq_key()`.
	 * @return string Stan z operacji, 'stale' albo 'busy'.
	 */
	public static function in_order( $seq, $stop, callable $action, $scope = '' ) {
		global $wpdb;
		$lock = 'cart_helper_' . md5( $wpdb->prefix . 'consent_' . WC()->session->get_customer_id() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- własne dane wtyczki, potrzebny świeży odczyt.
		$got  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $lock, 5 ) );
		if ( null === $got ) {
			Logger::db( 'db.decision_lock' ); // Błąd bazy: blokady nie ma.
		}
		if ( '1' !== (string) $got && ! $stop ) {
			return 'busy'; // Zapis tylko z potwierdzoną blokadą (0 = zajęta, NULL = błąd).
		}
		try {
			if ( $seq > 0 ) {
				// Odczyt z pominięciem pamięci żądania: inne żądanie mogło właśnie zapisać nowszy numer.
				wp_cache_delete( '_transient_' . self::seq_key( $scope ), 'options' );
				wp_cache_delete( '_transient_timeout_' . self::seq_key( $scope ), 'options' );
				wp_cache_delete( 'notoptions', 'options' );
				if ( $seq < self::last_seq( $scope ) ) {
					return 'stale';
				}
				set_transient( self::seq_key( $scope ), $seq, 2 * DAY_IN_SECONDS ); // Przed operacją: starsze nie przejdzie, nawet gdy ta się nie uda.
			}
			return $action( '1' === (string) $got );
		} finally {
			if ( '1' === (string) $got ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- własne dane wtyczki, potrzebny świeży odczyt.
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
			}
		}
	}

	/** Kiedy bieżące żądanie przyszło na serwer (milisekundy). */
	public static function arrived_ms() {
		return (int) round( ( isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true ) ) * 1000 );
	}

	/**
	 * Unieważnia zapis z tej sesji, bo dotyczy adresu, którego klient już nie podaje. Bez wpisu o wycofaniu zgody
	 * i bez zapamiętywania sprzeciwu.
	 *
	 * @param string $new_email Nowy adres ('' = usunięty albo błędny). Gdy zgadza się z zapisanym, nic się nie dzieje.
	 * @return string 'voided', 'no_record' albo 'error' (nie udało się zatrzymać: zostaje blokada wysyłki).
	 */
	public static function void_record( $new_email ) {
		$row = self::lookup();
		if ( false === $row ) {
			self::hold_session( true ); // Nie wiadomo, jaki adres jest w zapisie: nie może dostać wiadomości.
			return 'error';
		}
		if ( ! $row || ! Repository::may_contact( $row ) || strtolower( trim( (string) $new_email ) ) === (string) $row['email'] ) {
			return 'no_record';
		}
		$saved = self::stop_record( $row, true );
		if ( is_wp_error( $saved ) ) {
			Logger::wp_error( 'capture.void', $saved, array( 'record' => $row['id'] ) );
			return 'error';
		}
		return 'voided';
	}

	/**
	 * Kończy zapis: najpierw trwała blokada wysyłki, potem czyszczenie rekordu. Gdy czyszczenie się nie uda,
	 * blokada zostaje i serwer ponawia je sam, także po zamknięciu strony przez klienta.
	 *
	 * @param array $row    Rekord.
	 * @param bool  $voided Adres usunięty albo zmieniony (to nie wycofanie zgody).
	 * @return array|\WP_Error Wynik `Repository::save_checkout()`.
	 */
	private static function stop_record( array $row, $voided = false ) {
		$id    = (int) $row['id'];
		$held  = Repository::hold( $id, $voided );
		$saved = Repository::save_checkout( self::stop_data( $row, $voided ) );
		if ( ! is_wp_error( $saved ) ) {
			if ( $held ) {
				Repository::unhold( $id, $held ); // Tylko własną: nowsze wycofanie ma swoją.
			}
		} elseif ( $held ) {
			self::schedule_withdraw( $id, $voided, 1 );
		}
		return $saved;
	}

	private static function stop_data( array $row, $voided ) {
		$data = array( 'checkout_key' => $row['checkout_key'], 'consent' => 0 );
		if ( $voided ) {
			$data['email_voided'] = true;
		}
		return $data;
	}

	private static function schedule_withdraw( $id, $voided, $attempt ) {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! as_schedule_single_action( time() + self::WITHDRAW_RETRY, self::HOOK_WITHDRAW, array( (int) $id, $voided ? 1 : 0, (int) $attempt ), 'cart-helper' ) ) {
			Logger::error( 'task.schedule', 'could not schedule the retry of a withdrawal; the message stays blocked', array( 'record' => $id ) );
		}
	}

	/** Ponawia nieudane czyszczenie. Bez blokady nie ma czego robić (klient zapisał się od nowa albo gotowe). */
	public static function retry_withdraw( $id, $voided = 0, $attempt = 1 ) {
		if ( ! self::clear_held( (int) $id, (bool) $voided ) && (int) $attempt < 5 ) {
			self::schedule_withdraw( (int) $id, (bool) $voided, (int) $attempt + 1 );
		}
	}

	/** Przegląd co 15 minut: blokady, których nie dokończyło (albo nie dostało) żadne zadanie. */
	public static function retry_held() {
		foreach ( Repository::held_before( time() - self::WITHDRAW_RETRY ) as $id => $voided ) {
			self::clear_held( $id, $voided );
		}
		foreach ( Repository::key_holds_before( time() - self::WITHDRAW_RETRY ) as $owner => $hold ) {
			self::clear_key_hold( $owner, $hold );
		}
	}

	/**
	 * Dokańcza wycofanie, przy którym nie dało się odczytać rekordu. Wyciszony rekord też czyścimy: mogła go
	 * wyciszyć wysyłka, która sama trafiła na tę blokadę, a adres i koszyk nadal w nim są.
	 *
	 * @return bool false = trzeba spróbować jeszcze raz (blokada zostaje).
	 */
	private static function clear_key_hold( $owner, array $hold ) {
		global $wpdb;
		$rows = Repository::get_by_keys( $hold['keys'] );
		if ( '' !== (string) $wpdb->last_error ) {
			return false;
		}
		$done = true;
		foreach ( $rows as $key => $row ) {
			$closed = Status::is_terminal( $row['status'] ) && Status::SUPPRESSED !== $row['status'];
			if ( $closed || ! Repository::may_contact( $row ) ) {
				continue;
			}
			$cleared = Repository::locked(
				(int) $row['id'],
				function () use ( $key, $hold ) {
					if ( ! Repository::is_key_held( $key ) ) {
						return true; // Klient zapisał się w międzyczasie od nowa.
					}
					$fresh = Repository::get_by_key( $key );
					return $fresh && ! is_wp_error( Repository::save_checkout( self::stop_data( $fresh, $hold['voided'] ) ) );
				}
			);
			$done = true === $cleared && $done;
		}
		if ( $done ) {
			Repository::unhold_keys( $owner, $hold['value'] ); // Nowszej blokady tego klienta nie ruszamy.
		}
		return $done;
	}

	/**
	 * Czyści rekord z blokadą wysyłki. Pod blokadą rekordu w bazie: nowy zapis klienta nie może wejść między
	 * sprawdzenie a czyszczenie.
	 *
	 * @return bool false = trzeba spróbować jeszcze raz.
	 */
	private static function clear_held( $id, $voided ) {
		return true === Repository::locked(
			$id,
			function () use ( $id, $voided ) {
				global $wpdb;
				$mark = Repository::hold_value( $id );
				if ( null === $mark ) {
					return false;
				}
				if ( '' === $mark ) {
					return true;
				}
				if ( ! Repository::hold_applies( $id, $mark ) ) {
					Repository::unhold( $id, $mark ); // Rezygnacja nie dotyczy już tego zapisu: niczego nie czyścimy.
					return true;
				}
				$row = Repository::get( $id );
				if ( ! $row ) {
					if ( '' !== (string) $wpdb->last_error ) {
						return false;
					}
				} elseif ( is_wp_error( Repository::save_checkout( self::stop_data( $row, $voided ) ) ) ) {
					return false;
				}
				Repository::unhold( $id, $mark );
				return true;
			}
		);
	}

	/**
	 * Token żądania dla innych skryptów wtyczki (okno przy wyjściu) wysyłających zapis na ten sam endpoint.
	 */
	public static function request_token() {
		return self::token();
	}

	/**
	 * Token żądania związany z sesją WooCommerce klienta (ochrona przed CSRF, także dla gości).
	 * Nie używamy wp_create_nonce(): WooCommerce podmienia dla gości identyfikator użytkownika
	 * w nonce'ach i wartość ze strony nie zgadzała się z tą w żądaniu AJAX.
	 *
	 * Jak to działa: HMAC-SHA256 z identyfikatora klienta WooCommerce i soli `nonce` witryny. Token nie wygasa
	 * (nie zależy od czasu), więc przeżywa pamięć podręczną strony; pozwala tylko zapisać dane TEGO klienta
	 * w jego własnej sesji, a porównanie robi `hash_equals()`. Zapis nie zmienia cudzych danych, bo rekord
	 * jest wybierany z sesji, nie z żądania. Obsługa nadużyć: limit żądań na sesję (`RATE_LIMIT`), sito
	 * antybotowe (`Guard::check_stamp()`, pole-pułapka), limit nowych zapisów na godzinę (`Guard::reserve_capture()`)
	 * i globalny limit wysyłki na godzinę (`Guard::reserve_send()`).
	 */
	private static function token() {
		$id = ( WC()->session ) ? (string) WC()->session->get_customer_id() : '';
		return hash_hmac( 'sha256', self::NONCE_ACTION . '|' . $id, wp_salt( 'nonce' ) );
	}

	/**
	 * Gość na checkoucie musi mieć ciasteczko sesji, żeby identyfikator (a z nim token) był stały.
	 */
	public static function ensure_session() {
		if ( ! Settings::capture_active() || ! function_exists( 'is_checkout' ) || ! is_checkout() || is_order_received_page() || is_checkout_pay_page() ) {
			return;
		}
		if ( WC()->session && ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}
	}

	/**
	 * Klucz bieżącej próby klienta. Wyliczany z identyfikatora klienta WC (nie losowy i nie z sesji),
	 * więc równoległe żądania trafiają w ten sam rekord. Rekord w stanie końcowym (np. po wycofaniu
	 * zgody) nie wraca do gry: wtedy bierzemy kolejną "generację" klucza.
	 */
	private static function current_key() {
		$keys = self::session_keys();
		// Retencja usuwa starsze generacje, więc po wolnym kluczu może stać nowszy, wciąż żywy rekord.
		$rows = Repository::get_by_keys( $keys );
		$free = '';
		foreach ( $keys as $key ) {
			if ( isset( $rows[ $key ] ) ) {
				if ( ! Status::is_terminal( $rows[ $key ]['status'] ) && null === $rows[ $key ]['anonymized_at'] ) {
					return $key;
				}
			} elseif ( '' === $free ) {
				$free = $key;
			}
		}
		return '' !== $free ? $free : end( $keys );
	}

	/** Wszystkie możliwe klucze rekordów tej sesji (bez odczytu bazy). */
	private static function session_keys() {
		$id   = (string) WC()->session->get_customer_id();
		$keys = array();
		for ( $gen = 0; $gen < 50; $gen++ ) {
			$keys[] = substr( hash_hmac( 'sha256', 'cart_helper_key|' . $id . '|' . $gen, wp_salt( 'auth' ) ), 0, 32 );
		}
		return $keys;
	}

	private static function session_owner() {
		return md5( (string) WC()->session->get_customer_id() );
	}

	/** Wycofanie bez znanego rekordu: blokada wysyłki dla wszystkich kluczy sesji, dokańcza ją przegląd. */
	private static function hold_session( $voided = false ) {
		if ( function_exists( 'WC' ) && WC()->session ) {
			Repository::hold_keys( self::session_owner(), self::session_keys(), $voided );
		}
	}

	/**
	 * Zapis adresu i koszyka.
	 *
	 * @param string $email  Adres.
	 * @param bool   $ticked Klient zaznaczył zgodę. false = zapis bez pola zgody (działa tylko, gdy jest wyłączone).
	 * @param array|false|null $shown Treść zgody widziana przez klienta (`Settings::read_consent_text_ref()`),
	 *                                false = nieznana, null = bieżąca z ustawień (wywołanie z kodu).
	 * @param int $granted_at Kiedy serwer przyjął kliknięcie zgody (ms), 0 = nie wiadomo.
	 * @param int|null $cut      Numer odwołań, przy którym obowiązuje ten zapis; null = bieżący.
	 * @return string 'saved', 'opted_out', 'skipped_email', 'skipped_cart', 'skipped_limit', 'disabled' albo 'error'.
	 *                Nie sprawdza, czy klient kliknął: to robi `agree()`.
	 */
	public static function capture( $email, $ticked = true, $shown = null, $granted_at = 0, $cut = null ) {
		if ( ! $ticked && Settings::consent_field_enabled() ) {
			return 'disabled';
		}
		if ( ! is_email( $email ) ) {
			return 'skipped_email';
		}
		$cut = null === $cut ? ConsentState::cut() : (int) $cut;
		// Przed sprawdzeniem rezygnacji: przy pustym koszyku odpowiedź nie może od niej zależeć.
		$items = self::cart_items();
		if ( ! $items ) {
			self::void_record( $email );
			return 'skipped_cart';
		}
		$left = 0;
		if ( $ticked ) {
			// Po rezygnacji z linku liczy się tylko zgoda przyjęta po niej (np. checkout otwarty w drugiej
			// karcie ma starszą). Odznaczenie i ponowne zaznaczenie to nowa zgoda i działa.
			$left = Optouts::link_optout_at( $email );
			if ( $left && (int) $granted_at <= $left + self::OPTOUT_MARGIN ) {
				self::void_record( $email );
				return 'opted_out';
			}
		}
		if ( ! $ticked ) {
			if ( WC()->session->get( self::SESSION_NO_THANKS ) ) {
				self::void_record( $email ); // Odmowa dotyczy tej sesji, także po zmianie adresu.
				return 'opted_out';
			}
			// Zgoda zaznaczona po rezygnacji (jeszcze przy włączonym polu) jest nowsza niż sprzeciw: aktualizujemy ją.
			$current = self::current_record();
			$own     = $current && ! empty( $current['consent'] ) && strtolower( trim( $email ) ) === (string) $current['email'];
			if ( ! $own && Optouts::has( $email ) ) {
				self::void_record( $email );
				return 'opted_out';
			}
		}

		if ( $ticked && null === $shown ) {
			$shown = Settings::remember_consent_text();
		}
		// Dwa podejścia: ponawiane czyszczenie mogło wyciszyć wybrany rekord, zanim dostaliśmy jego blokadę.
		$saved = null;
		$key   = '';
		for ( $try = 0; $try < 2; $try++ ) {
			$key      = self::current_key();
			$existing = Repository::get_by_key( $key );
			$consent  = array(
				'consent'              => 1,
				'consent_text_version' => $shown ? $shown['version'] : Settings::CONSENT_VERSION_UNKNOWN,
			);
			if ( $ticked && $left ) {
				// Nowa zgoda po rezygnacji: data z tego samego zegara co chwila rezygnacji (przyjście żądania).
				$consent['consent_at'] = gmdate( 'Y-m-d H:i:s', intdiv( (int) $granted_at, 1000 ) );
			}
			if ( ! $ticked ) {
				// Wcześniejsza zgoda na ten sam adres zostaje; inaczej to zapis bez pola zgody.
				$keeps   = $existing && ! empty( $existing['consent'] ) && strtolower( trim( $email ) ) === (string) $existing['email'];
				$consent = $keeps ? array() : array(
					'consent'      => 0,
					'capture_mode' => Repository::MODE_NOTICE,
				);
			}

			// Limit nowych zapisów dotyczy tylko nowych rekordów: klient z zapisanym koszykiem aktualizuje go bez ograniczeń.
			if ( ! $existing && ! Guard::reserve_capture() ) {
				return 'skipped_limit';
			}

			$data  = array_merge(
				array(
					'checkout_key' => $key,
					'source'       => Status::SOURCE_CHECKOUT,
					'email'        => $email,
					'cart_items'   => $items,
					'currency'     => get_woocommerce_currency(),
					'cart_total'   => (float) WC()->cart->get_total( 'edit' ),
				),
				$consent
			);
			$store = function () use ( $data, $existing ) {
				if ( $existing ) {
					$fresh = Repository::get( (int) $existing['id'] );
					if ( ! $fresh || Status::is_terminal( $fresh['status'] ) ) {
						return 'moved'; // Wyciszony rekord nie wróci do kolejki: bierzemy następny klucz.
					}
				}
				// Blokady czytamy PRZED zapisem i ruszamy tylko to, co odczytaliśmy: nowsze wycofanie zostaje.
				$mark  = $existing ? Repository::hold_value( (int) $existing['id'] ) : '';
				$keyed = Repository::key_hold( self::session_owner() );
				$saved = Repository::save_checkout( $data );
				if ( ! is_wp_error( $saved ) ) {
					// Nowy zapis klienta zastępuje wcześniejsze, niedokończone wycofanie tego rekordu.
					if ( $mark ) {
						Repository::unhold( (int) $saved['id'], $mark );
					}
					if ( $keyed ) {
						Repository::release_key( self::session_owner(), $keyed, $data['checkout_key'] ); // Reszta nadal czeka.
					}
				}
				return $saved;
			};
			// Istniejący rekord: pod tą samą blokadą co ponawiane czyszczenie po wycofaniu.
			$saved = $existing ? Repository::locked( (int) $existing['id'], $store ) : $store();
			if ( 'moved' !== $saved ) {
				break;
			}
		}
		if ( 'moved' === $saved ) {
			$saved = null;
		}
		if ( null === $saved ) {
			$saved = new \WP_Error( 'cart_helper_db', 'Could not lock the checkout.' );
		}
		if ( is_wp_error( $saved ) ) {
			Logger::wp_error( 'capture.save', $saved );
			self::void_record( $email );
			return 'error';
		}
		self::$saved_key = $key;
		// Bez tego powiązania żadna wiadomość o tym koszyku nie wyjdzie.
		if ( null === $cut || ! ConsentState::bind( (int) $saved['id'], $cut ) ) {
			self::void_record( '' );
			return 'error';
		}
		$hold = Repository::key_hold( self::session_owner() );
		if ( $hold ) {
			self::clear_key_hold( self::session_owner(), $hold ); // Np. rekord wyciszony przez wysyłkę, z danymi.
		}
		if ( $ticked && $shown ) {
			self::note_wording( (int) $saved['id'], $shown['hash'] );
		}
		try {
			Abandonment::after_capture( (int) $saved['id'] ); // Powrót klienta + zaplanowanie sprawdzenia porzucenia.
		} catch ( \Throwable $e ) {
			Logger::exception( 'capture.after_save', $e, array( 'record' => $saved['id'] ) ); // Zapis jest zrobiony; planowanie nadrobi zamiatacz.
		}
		return 'saved';
	}

	/** Zapisuje w historii rekordu, która dokładnie treść zgody (wersja i język) obowiązuje. Tylko gdy się zmieniła. */
	private static function note_wording( $id, $hash ) {
		$last = '';
		foreach ( Repository::get_events( $id ) as $event ) {
			if ( 'consent_wording' === $event['event_type'] ) {
				$last = (string) $event['result'];
			}
		}
		if ( $last !== $hash ) {
			Repository::add_event( $id, 'consent_wording', array( 'result' => $hash ) );
		}
	}

	/**
	 * Niekońcowy rekord bieżącej sesji albo null (nic nie tworzy).
	 *
	 * @return array|null
	 */
	public static function current_record() {
		$row = self::lookup();
		return $row ? $row : null;
	}

	/**
	 * Jak `current_record()`, ale odróżnia błąd odczytu od braku rekordu: wycofanie nie może go uznać za sukces.
	 *
	 * @return array|null|false false = błąd bazy.
	 */
	private static function lookup() {
		global $wpdb;
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return null;
		}
		$key    = self::current_key();
		$failed = '' !== (string) $wpdb->last_error;
		$row    = $failed ? null : Repository::get_by_key( $key );
		if ( $failed || '' !== (string) $wpdb->last_error ) {
			Logger::db( 'db.checkout_read' );
			return false;
		}
		return ( $row && ! Status::is_terminal( $row['status'] ) ) ? $row : null;
	}

	/**
	 * Wycofanie zgody z rekordu tej sesji. Bez rekordu nic się nie dzieje. Odwołanie stanu zgody robi wywołujący
	 * (`ConsentState::revoke()`).
	 *
	 * @return string 'withdrawn', 'no_record' albo 'error' (zostaje blokada wysyłki).
	 */
	public static function withdraw() {
		$existing = self::lookup();
		if ( false === $existing ) {
			self::hold_session();
			return 'error';
		}
		if ( ! $existing || empty( $existing['consent'] ) ) {
			return 'no_record';
		}
		$saved = self::stop_record( $existing );
		if ( is_wp_error( $saved ) ) {
			Logger::wp_error( 'capture.withdraw', $saved, array( 'record' => $existing['id'] ) );
			return 'error';
		}
		return 'withdrawn';
	}

	/**
	 * "Nie, dziękuję" pod polem e-mail (tylko bez pola zgody): usuwa zapis z tej sesji i do końca sesji nic nie
	 * zapisuje. Dotyczy bieżącego koszyka, nie adresu (w formularzu można wpisać cudzy).
	 *
	 * @return string 'declined' albo 'error'.
	 */
	public static function no_thanks() {
		$revoked = ConsentState::revoke( ConsentState::DECLINED );
		WC()->session->set( self::SESSION_NO_THANKS, 1 );
		$row = self::lookup();
		if ( false === $row ) {
			self::hold_session();
			return 'error';
		}
		if ( $row && Repository::may_contact( $row ) ) {
			$saved = self::stop_record( $row );
			if ( is_wp_error( $saved ) ) {
				Logger::wp_error( 'capture.no_thanks', $saved, array( 'record' => $row['id'] ) );
				return 'error';
			}
		}
		if ( false === $revoked || ! ConsentState::wait_for_send( ConsentState::sid() ) ) {
			return 'error';
		}
		return 'declined';
	}

	/**
	 * Koszyk z WooCommerce (serwer), nie z przeglądarki.
	 *
	 * @return array[]
	 */
	private static function cart_items() {
		$items = array();
		foreach ( WC()->cart->get_cart() as $line ) {
			$items[] = array(
				'product_id'   => isset( $line['product_id'] ) ? $line['product_id'] : 0,
				'variation_id' => isset( $line['variation_id'] ) ? $line['variation_id'] : 0,
				'quantity'     => isset( $line['quantity'] ) ? $line['quantity'] : 1,
				'variation'    => isset( $line['variation'] ) && is_array( $line['variation'] ) ? $line['variation'] : array(),
			);
		}
		return Repository::sanitize_cart_items( $items );
	}

	/**
	 * Prosty limit żądań na sesję WooCommerce: `RATE_LIMIT` żądań na `RATE_WINDOW` sekund (nie loguje e-maili ani IP).
	 * To ochrona przed zalewaniem bazy z jednej sesji; bota, który co chwilę zrzuca ciasteczko sesji, ogranicza
	 * limit nowych zapisów na godzinę (`Guard::reserve_capture()`), a nie ten licznik.
	 */
	public static function is_rate_limited() {
		$id        = (string) WC()->session->get_customer_id();
		$transient = 'cart_helper_rl_' . md5( $id );
		$count     = (int) get_transient( $transient );
		if ( $count >= self::RATE_LIMIT ) {
			return true;
		}
		set_transient( $transient, $count + 1, self::RATE_WINDOW );
		return false;
	}
}
