<?php
/**
 * Zgoda i przechwytywanie checkoutu: Checkout Blocks (Store API).
 *
 * Jak to działa:
 * - checkbox zgody to natywne "dodatkowe pole checkoutu" (lokalizacja: kontakt, typ: checkbox),
 *   więc pojawia się w sekcji danych kontaktowych każdej strony z blokiem Checkout bez edycji tej strony,
 * - zgodę udziela i odbiera `assets/capture.js` przez ten sam endpoint co w klasycznym checkoucie. Wartość pola
 *   ze Store API (i z zamówienia) NIGDY nie udziela ani nie odbiera zgody (może pochodzić ze starej karty),
 * - żądania Store API odświeżają koszyk w zapisie z obowiązującą zgodą i unieważniają ją po zmianie adresu,
 * - w hakach tylko zapamiętujemy, że coś się zmieniło; zapis robimy po zakończeniu żądania REST
 *   (`rest_post_dispatch`), gdy koszyk ma już przeliczone sumy,
 * - koszyk, waluta i suma pochodzą z WC()->cart po stronie serwera.
 *
 * Ochrona przed botami bez pola zgody (bez JS, bez dodatkowych żądań): gdy serwer renderuje stronę z blokiem
 * Checkout, zapisuje w sesji WooCommerce czas pierwszego wyświetlenia. Adres zapisujemy tylko, gdy ten znacznik
 * istnieje i minęło od niego `Guard::MIN_FILL_SECONDS`. Z polem zgody sito jest w endpoincie (pieczątka czasu,
 * pole-pułapka, podpisana wersja stanu zgody). Checkout Blocks nie pozwala dodać niewidocznego pola (D72).
 *
 * Bez pola zgody checkbox nie jest rejestrowany, a zapis następuje po zmianie e-maila (bez JS). Tylko gdy
 * sklep ustawił zdanie pod e-mailem, wstawia je `assets/capture.js`; bez potwierdzenia, że je pokazał,
 * nic się nie zapisuje.
 *
 * Wymaga Additional Checkout Fields API (WooCommerce 9.0+). Na starszym WC checkbox się nie pojawi
 * i nic nie jest zapisywane (bez zgody brak zapisu).
 *
 * @package CartHelper
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

final class CaptureBlocks {

	const FIELD_ID        = 'cart-helper/consent';
	const SESSION_FP      = 'cart_helper_blocks_fp'; // Odcisk ostatniego zapisu zrobionego w tym checkoucie.
	const SESSION_SEEN    = 'cart_helper_blocks_seen';
	const SESSION_TEXT    = 'cart_helper_blocks_text'; // Treść zgody z ostatnio wyświetlonej strony checkoutu.
	const CUSTOMER_META   = '_wc_other/cart-helper/consent'; // Tu WooCommerce zapamiętuje wartość pola u klienta.
	const MIN_INTERVAL    = 60; // Sekundy: tyle samo dane nie są zapisywane ponownie.

	/** @var bool Czy bieżące żądanie zmieniło dane klienta albo pole zgody. */
	private static $dirty = false;

	/** @var string|null Adres e-mail przysłany w bieżącym żądaniu, null = żądanie go nie niesie. */
	private static $sent = null;

	/** @var bool Czy bieżące żądanie właśnie złożyło zamówienie (wtedy nie tworzymy rekordu koszyka). */
	private static $order_placed = false;

	public static function init() {
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'mark_order_placed' ), 5 );
		add_action( 'woocommerce_init', array( __CLASS__, 'register_field' ) );
		add_action( 'wp', array( __CLASS__, 'mark_page_seen' ), 11 ); // Po Capture::ensure_session (priorytet 10).
		add_action( 'woocommerce_set_additional_field_value', array( __CLASS__, 'on_field_value' ), 10, 4 );
		add_action( 'woocommerce_store_api_cart_update_customer_from_request', array( __CLASS__, 'mark_dirty' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_customer_from_request', array( __CLASS__, 'mark_dirty' ), 10, 2 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'maybe_capture' ), 20, 3 );
		// Po zakupie zgoda nie przechodzi na następny koszyk. `thankyou` obejmuje WooCommerce starsze niż 9.7.
		add_action( 'woocommerce_cart_emptied', array( __CLASS__, 'forget_consent' ) );
		add_action( 'woocommerce_thankyou', array( __CLASS__, 'forget_consent' ) );
		// Usunięcie ostatniej pozycji nie jest "opróżnieniem koszyka": WooCommerce ma na to osobne haki.
		add_action( 'woocommerce_cart_item_removed', array( __CLASS__, 'on_item_gone' ) );
		add_action( 'woocommerce_after_cart_item_quantity_update', array( __CLASS__, 'on_item_gone' ) );
	}

	public static function on_item_gone() {
		if ( function_exists( 'WC' ) && WC()->cart && ! WC()->cart->get_cart_contents() ) {
			self::forget_consent();
		}
	}

	/**
	 * Rejestruje checkbox zgody w sekcji kontaktowej Checkout Blocks. Niezaznaczony, nieobowiązkowy.
	 */
	public static function register_field() {
		if ( ! Settings::capture_active() || ! Settings::consent_field_enabled() || ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		woocommerce_register_additional_checkout_field(
			array(
				'id'       => self::FIELD_ID,
				'label'    => Settings::consent_text(),
				'location' => 'contact',
				'type'     => 'checkbox',
				'required' => false,
			)
		);
	}

	/**
	 * Zapamiętuje w sesji WooCommerce, kiedy klient po raz pierwszy zobaczył stronę z blokiem Checkout
	 * (patrz opis klasy). Sesja gościa dostaje ciasteczko, żeby znacznik przetrwał do żądań Store API.
	 */
	public static function mark_page_seen() {
		if ( ! Settings::capture_active() || ! function_exists( 'WC' ) || ! WC()->session || is_admin() ) {
			return;
		}
		if ( function_exists( 'is_order_received_page' ) && ( is_order_received_page() || is_checkout_pay_page() ) ) {
			return;
		}
		$on_checkout = ( function_exists( 'is_checkout' ) && is_checkout() ) || has_block( 'woocommerce/checkout', get_queried_object_id() );
		if ( ! $on_checkout ) {
			return;
		}
		if ( ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}
		if ( Settings::consent_field_enabled() ) {
			WC()->session->set( self::SESSION_TEXT, Settings::consent_text_ref() );
			self::sync_field();
		}
		if ( ! (int) WC()->session->get( self::SESSION_SEEN, 0 ) ) {
			WC()->session->set( self::SESSION_SEEN, time() );
		}
	}

	/**
	 * Po przeładowaniu pole pokazuje to, co wie serwer: WooCommerce wypełnia je z wartości zapamiętanej u klienta.
	 * Bez żadnej historii zgody w tej sesji nic nie zmieniamy.
	 */
	private static function sync_field() {
		if ( ! WC()->customer ) {
			return;
		}
		$granted = ConsentState::granted();
		$want    = $granted && 'blocks' === $granted['src'];
		if ( ! $want && ! ConsentState::known() ) {
			return;
		}
		if ( wc_string_to_bool( (string) WC()->customer->get_meta( self::CUSTOMER_META ) ) === $want ) {
			return;
		}
		if ( $want ) {
			WC()->customer->update_meta_data( self::CUSTOMER_META, '1' );
		} else {
			WC()->customer->delete_meta_data( self::CUSTOMER_META );
		}
		WC()->customer->save();
	}

	/**
	 * Zgoda dotyczy jednego koszyka. WooCommerce zapamiętuje wartość pola u klienta (gość: w sesji) i zaznaczałby
	 * je przy następnym zakupie, więc po opróżnieniu koszyka i po zakupie ją kasujemy. Kopia w zamówieniu zostaje.
	 */
	public static function forget_consent() {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}
		if ( WC()->customer && '' !== (string) WC()->customer->get_meta( self::CUSTOMER_META ) ) {
			WC()->customer->delete_meta_data( self::CUSTOMER_META );
			WC()->customer->save();
		}
		// Rekord odczytany przed odwołaniem: potem wysyłka mogłaby go już wyciszyć i nie byłby "bieżący".
		$record = Capture::current_record();
		ConsentState::revoke( ConsentState::ENDED ); // Od tej chwili poczta odmawia, także gdy sprzątanie niżej zawiedzie.
		$idle = ConsentState::wait_for_send( ConsentState::sid() ); // Trwające przekazanie kończy się przed czyszczeniem.
		if ( null !== WC()->session->get( self::SESSION_FP ) ) {
			WC()->session->set( self::SESSION_FP, null );
		}
		try {
			if ( $record ) {
				self::close_cart( (int) $record['id'], $idle );
			}
		} catch ( \Throwable $e ) {
			Logger::exception( 'capture.cart_emptied', $e );
		}
	}

	/**
	 * Zapis tego koszyka nie czeka dalej na wiadomość i traci adres oraz zawartość (zostaje do statystyk).
	 * Wysłanemu zostaje wszystko: link z wiadomości ma działać i liczy się sprzedaż.
	 */
	private static function close_cart( $id, $idle ) {
		$row = Repository::get( $id );
		if ( ! $row ) {
			return;
		}
		Messages::cancel_planned( (int) $row['id'], 'cart_emptied' );
		if ( in_array( $row['status'], array( Status::ACTIVE, Status::ABANDONED, Status::QUEUED ), true ) ) {
			$changed = Repository::update_status( (int) $row['id'], Status::SUPPRESSED, 'cart_emptied' );
			if ( is_wp_error( $changed ) ) {
				Logger::wp_error( 'capture.cart_emptied', $changed, array( 'record' => $row['id'] ) );
			}
		}
		// Gdy poczta nadal trwa, danych nie ruszamy (link z tej wiadomości ma działać): usunie je retencja.
		if ( $idle && in_array( $row['status'], array( Status::ACTIVE, Status::ABANDONED, Status::QUEUED, Status::SUPPRESSED ), true ) ) {
			Repository::anonymize( (int) $row['id'], 'cart_emptied' ); // Zgoda się skończyła: dane niepotrzebne.
		}
	}

	/**
	 * Czy sesja wyświetliła stronę checkoutu co najmniej `Guard::MIN_FILL_SECONDS` temu.
	 *
	 * @return bool
	 */
	private static function page_seen_long_enough() {
		$seen = (int) WC()->session->get( self::SESSION_SEEN, 0 );
		return $seen > 0 && ( time() - $seen ) >= Guard::MIN_FILL_SECONDS;
	}

	/**
	 * Pole w żądaniu Store API: tylko znak, że coś się zmieniło. Jego wartość niczego nie udziela ani nie odbiera.
	 *
	 * @param string $key       Klucz pola.
	 * @param mixed  $value     Wartość (nieużywana).
	 * @param string $group     Grupa (shipping|billing|other).
	 * @param mixed  $wc_object Obiekt, na którym zapisano wartość.
	 */
	public static function on_field_value( $key, $value, $group, $wc_object ) {
		if ( self::FIELD_ID === $key && $wc_object instanceof \WC_Customer && WC()->session ) {
			self::$dirty = true;
		}
	}

	/**
	 * @param mixed $customer Klient.
	 * @param mixed $request  Żądanie Store API.
	 */
	public static function mark_dirty( $customer = null, $request = null ) {
		self::$dirty = true;
		$billing     = $request instanceof \WP_REST_Request ? $request['billing_address'] : null;
		if ( is_array( $billing ) && isset( $billing['email'] ) && is_string( $billing['email'] ) ) {
			self::$sent = $billing['email'];
		}
	}

	public static function mark_order_placed() {
		self::$order_placed = true;
	}

	/**
	 * Po zakończeniu żądania Store API (koszyk przeliczony). Nigdy nie zmienia odpowiedzi i nie przerywa zakupu.
	 * Odwołanie i zmiana adresu liczą się także, gdy żądanie skończyło się błędem walidacji; zapis tylko po udanym.
	 *
	 * @param \WP_HTTP_Response $response Odpowiedź.
	 * @return \WP_HTTP_Response
	 */
	public static function maybe_capture( $response, $server = null, $request = null ) {
		$dirty       = self::$dirty;
		$sent        = self::$sent;
		self::$dirty = false;
		self::$sent  = null;
		if ( ! $dirty ) {
			return $response;
		}
		if ( self::$order_placed ) {
			// Zamówienie już powstało w tym żądaniu: rekord "porzuconego koszyka" nie ma sensu (klient kupił).
			self::$order_placed = false;
			return $response;
		}
		if ( ! $response instanceof \WP_HTTP_Response || ! function_exists( 'WC' ) || ! WC()->session || ! WC()->cart || ! WC()->customer ) {
			return $response;
		}
		$failed = $response->get_status() >= 400;
		try {
			if ( Settings::consent_field_enabled() ) {
				self::apply_request( $sent, $failed );
			} elseif ( ! $failed ) {
				self::save_without_box();
			}
		} catch ( \Throwable $e ) {
			// Przechwytywanie nie może psuć checkoutu. Logger usuwa e-maile i tokeny z komunikatu.
			Logger::exception( 'capture.blocks', $e );
		}
		return $response;
	}

	/** Z polem zgody: najpierw to, co zgodę odbiera, potem odświeżenie zapisu z obowiązującą zgodą. */
	private static function apply_request( $sent, $failed ) {
		$granted = ConsentState::granted();
		$row     = Capture::current_record();
		$saved   = $row && Repository::may_contact( $row ) ? (string) $row['email'] : '';

		// Zmiana adresu: tylko adres przysłany w TYM żądaniu. WooCommerce dostaje go z opóźnieniem względem
		// kliknięcia, więc sam adres zapamiętany u klienta niczego nie unieważnia.
		if ( null !== $sent && ( $granted || '' !== $saved ) ) {
			$new = strtolower( trim( sanitize_email( $sent ) ) );
			if ( is_email( $new ) ) {
				$changed = ( $granted && Optouts::cart_hash( $new ) !== $granted['email'] ) || ( '' !== $saved && $new !== $saved );
			} else {
				// Pusty albo błędny: unieważnia tylko zapis z tego checkoutu (np. nie zgodę z okna przy wyjściu).
				$changed = WC()->session->get( self::SESSION_FP ) || ( $granted && 'blocks' === $granted['src'] );
			}
			if ( $changed ) {
				Capture::in_order(
					0,
					true,
					function () {
						ConsentState::revoke( ConsentState::VOIDED );
						WC()->session->set( self::SESSION_FP, null );
						return Capture::void_record( '' );
					}
				);
				return;
			}
		}

		if ( $failed || ! $granted || ! Settings::capture_active() ) {
			return;
		}
		$email = sanitize_email( (string) WC()->customer->get_billing_email() );
		if ( ! is_email( $email ) || Optouts::cart_hash( $email ) !== $granted['email'] ) {
			return;
		}
		$fingerprint = self::fingerprint( $email );
		if ( self::fresh( $fingerprint ) || Capture::is_rate_limited() ) {
			return;
		}
		Capture::in_order(
			0,
			false,
			function () use ( $email, $fingerprint ) {
				$now = ConsentState::granted(); // Pod blokadą jeszcze raz: mogło przyjść odwołanie.
				if ( ! $now || Optouts::cart_hash( $email ) !== $now['email'] ) {
					return 'ignored';
				}
				$state = Capture::save_granted( $email, $now );
				if ( 'saved' === $state ) {
					WC()->session->set( self::SESSION_FP, array( 'hash' => $fingerprint, 'time' => time(), 'notice' => false ) );
				}
				return $state;
			}
		);
	}

	private static function fingerprint( $email ) {
		return hash( 'sha256', ( Settings::consent_field_enabled() ? '' : 'notice|' ) . $email . '|' . wp_json_encode( WC()->cart->get_cart_for_session() ) . '|' . WC()->cart->get_total( 'edit' ) );
	}

	/** Te same dane, świeży zapis: nie męczymy bazy. */
	private static function fresh( $fingerprint ) {
		$previous = WC()->session->get( self::SESSION_FP );
		return is_array( $previous ) && isset( $previous['hash'], $previous['time'] )
			&& $previous['hash'] === $fingerprint && ( time() - (int) $previous['time'] ) < self::MIN_INTERVAL;
	}

	/**
	 * Bez pola zgody: zapis po zmianie e-maila. Pod blokadą i tylko, gdy żądanie nie jest starsze od ostatnio
	 * przyjętego (kolejność wyznacza czas przyjścia na serwer).
	 */
	private static function save_without_box() {
		$email = sanitize_email( (string) WC()->customer->get_billing_email() );
		Capture::in_order(
			Capture::arrived_ms(),
			! is_email( $email ),
			function () use ( $email ) {
				if ( ! Settings::capture_active() ) {
					return 'disabled';
				}
				if ( ! is_email( $email ) ) {
					// Adres usunięty albo zepsuty: zapis zrobiony w tym checkoucie przestaje obowiązywać.
					if ( WC()->session->get( self::SESSION_FP ) ) {
						ConsentState::revoke( ConsentState::VOIDED );
						if ( 'voided' === Capture::void_record( '' ) ) {
							WC()->session->set( self::SESSION_FP, null );
						}
					}
					return 'done';
				}
				if ( '' !== Settings::notice_text() && ! WC()->session->get( Capture::SESSION_NOTICE_SHOWN ) ) {
					return 'done'; // Sklep ustawił zdanie pod e-mailem, a przeglądarka go nie pokazała: nie zapisujemy.
				}
				if ( ! self::page_seen_long_enough() ) {
					return 'done'; // Ochrona przed botami: brak wczytanej strony checkoutu albo zbyt szybko.
				}
				$fingerprint = self::fingerprint( $email );
				if ( self::fresh( $fingerprint ) ) {
					return 'done';
				}
				if ( Capture::is_rate_limited() ) {
					if ( WC()->session->get( self::SESSION_FP ) ) {
						Capture::void_record( $email ); // Zmieniony adres: poprzedniego nie zostawiamy.
					}
					return 'done';
				}
				if ( 'saved' === Capture::save_without_box( $email, false, null ) ) {
					WC()->session->set( self::SESSION_FP, array( 'hash' => $fingerprint, 'time' => time(), 'notice' => true ) );
				}
				return 'done';
			},
			'blocks'
		);
	}
}
