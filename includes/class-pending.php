<?php
/**
 * Przypomnienie o nieopłaconym zamówieniu (`pending`), następca starego snippetu "45 minut".
 *
 * Czym różni się od snippetu:
 * - link do płatności to nasz token (w bazie tylko hash, bez e-maila w adresie), który po sprawdzeniu przekierowuje
 *   na standardowe `order-pay` WooCommerce; pytanie o e-mail na tej stronie pomija wąski filtr działający tylko
 *   dla TEGO zamówienia, w TEJ sesji i przez godzinę od kliknięcia (bez zmian uprawnień, P4). E-maila z zamówienia
 *   nie wpisujemy do sesji, żeby przekazany dalej link nie odsłaniał adresu, e-maila ani telefonu,
 * - jedno zamówienie = jeden rekord (`source=pending`, klucz order_id) = jedna wiadomość automatyczna,
 * - nowsze zamówienie klienta wyłącza przypomnienie po DATACH i statusach (nie po porównaniu ID),
 * - `on-hold` nie jest uznawane za opłacone, ale też nie dostaje automatycznego przypomnienia,
 * - nie dubluje przypomnienia `checkout`: jeśli zamówienie powstało z koszyka, któremu już wysłano wiadomość, `pending` milczy,
 * - gdy filtr `cart_helper_pending_blocked_externally` zwraca true (inny kod wysyła te same przypomnienia), automatyzacja `pending` nie rusza.
 *
 * Te same bezpieczniki co w Etapie 4: wysyłka włączona i brak blokady kopii sklepu (`Mailer::is_live()`),
 * plus osobny przełącznik `pending_enabled` i limit godzinowy. Trybu testowego nie ma.
 *
 * Każda wiadomość ma link "Nie chcę więcej takich wiadomości" (Etap 3 publikacji). Rezygnacja zapisuje znacznik
 * `_cart_helper_optout` w zamówieniu (WC CRUD) i blokuje przypomnienia (automatyczne i ręczne) dla każdego
 * zamówienia z tym samym adresem e-mail. E-mail czytany z zamówienia (D6); rekord w tabeli nie przechowuje
 * e-maila ani koszyka, tylko status, order_id i hash tokenu.
 *
 * @package CartHelper
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

final class PendingReminder {

	const HOOK_SEND      = 'cart_helper_send_pending_message';
	/** Nazwa zadania z wersji do 1.0.10: zadanie z jednym argumentem (ID rekordu) wykonuje `run_legacy_send()`. */
	const LEGACY_HOOK_SEND = 'cart_helper_send_pending';
	const GROUP          = 'cart-helper';
	const QUERY_PAY      = 'cart-helper-pay';
	const ACTION_MANUAL  = 'cart_helper_send_pending_reminder';
	const MAX_ATTEMPTS   = 3;
	const RETRY_DELAY    = 900; // Sekundy.
	const META_OPTOUT    = '_cart_helper_optout';
	const META_OPTOUT_TO = '_cart_helper_optout_to'; // Odcisk adresu, który zrezygnował: po zmianie adresu znacznik go nie dotyczy.
	const SESSION_PAY    = 'cart_helper_pay';
	const PAY_GRACE      = 3600; // Sekundy: tyle po kliknięciu linku strona płatności nie pyta o e-mail.
	const ADOPT_MAX_AGE  = 3600; // Sekundy: starszemu zamówieniu bez rekordu zmiana statusu przypomnienia nie zakłada.
	const META_PAY_PROOF = '_cart_helper_pay_proof'; // Losowy znacznik przeglądarki, która ostatnia wysłała formularz płatności.
	const META_PAY_TO    = '_cart_helper_pay_to';    // Zapisywały wersje przed bazą 4: zostaje do usuwania danych.

	public static function init() {
		add_action( 'woocommerce_checkout_order_created', array( __CLASS__, 'on_order_created' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'on_order_created' ) );
		add_action( self::HOOK_SEND, array( __CLASS__, 'run_send' ), 10, 1 );
		add_action( self::LEGACY_HOOK_SEND, array( __CLASS__, 'run_legacy_send' ), 10, 10 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_changed' ), 25, 4 );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_handle_pay' ), 1 );
		add_filter( 'woocommerce_order_email_verification_required', array( __CLASS__, 'skip_email_verification' ), 20, 3 );
		add_action( 'woocommerce_before_pay_action', array( __CLASS__, 'on_pay_submitted' ) );
		add_filter( 'woocommerce_order_actions', array( __CLASS__, 'add_manual_action' ), 10, 2 );
		add_action( 'woocommerce_order_action_' . self::ACTION_MANUAL, array( __CLASS__, 'handle_manual' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Stan automatyzacji                                                  */
	/* ------------------------------------------------------------------ */

	/**
	 * Czy inny kod na tym sklepie (np. stary snippet) już wysyła przypomnienia o płatności.
	 * Domyślnie nie; inna wtyczka może to zgłosić filtrem `cart_helper_pending_blocked_externally`.
	 */
	public static function legacy_active() {
		/**
		 * Zwróć true, gdy inny kod wysyła przypomnienia o płatności i Cart Helper ma ich nie dublować.
		 *
		 * @param bool $blocked Domyślnie false.
		 */
		return (bool) apply_filters( 'cart_helper_pending_blocked_externally', false );
	}

	/**
	 * Czy automatyczne przypomnienia `pending` mogą wychodzić do klientów (wszystkie decyzje podjęte świadomie,
	 * brak innego nadawcy tych przypomnień).
	 */
	public static function is_auto_live() {
		return Mailer::is_live() && Settings::pending_enabled() && ! self::legacy_active();
	}

	/**
	 * @return string Powód, dla którego automatyka stoi, albo pusty ciąg.
	 */
	private static function off_reason() {
		if ( self::legacy_active() ) {
			return 'legacy_active';
		}
		if ( ! Settings::automation_enabled() ) {
			return 'automation_off';
		}
		if ( ! Settings::pending_enabled() ) {
			return 'pending_off';
		}
		return '';
	}

	/* ------------------------------------------------------------------ */
	/* Kolejka                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Zamówienie utworzone w checkoucie (klasyczny: woocommerce_checkout_order_created, Blocks:
	 * woocommerce_store_api_checkout_order_processed). Gdy automatyka stoi, nic nie zapisujemy i nie
	 * nadrabiamy później (jak D26): nikt nie dostanie starego przypomnienia po włączeniu.
	 *
	 * @param \WC_Order $order Zamówienie.
	 */
	public static function on_order_created( $order ) {
		try {
			if ( ! $order instanceof \WC_Order || ! self::is_auto_live() ) {
				return;
			}
			if ( 'pending' !== $order->get_status() || ! $order->needs_payment() || ! is_email( $order->get_billing_email() ) ) {
				return;
			}
			$record = self::ensure_record( $order );
			if ( $record && $record['created'] ) { // Jedno zamówienie = jedna akcja, nawet gdy hak odpali dwa razy.
				self::schedule( (int) $record['id'], time() + Settings::pending_delay() );
			}
		} catch ( \Throwable $e ) {
			Logger::exception( 'pending.order_created', $e ); // Składanie zamówienia nie może się wywrócić przez nasz kod.
		}
	}

	public static function schedule( $id, $timestamp ) {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			Logger::error( 'task.schedule', 'Action Scheduler is not available: the payment reminder was not scheduled', array( 'record' => $id ) );
			return false;
		}
		$timestamp = Messages::filtered_time( $timestamp, $id, Status::SOURCE_PENDING );
		if ( Installer::ready() ) {
			Messages::ensure( $id, $timestamp );
		}
		$scheduled = (bool) as_schedule_single_action( (int) $timestamp, self::HOOK_SEND, array( absint( $id ) ), self::GROUP );
		if ( ! $scheduled ) {
			Logger::error( 'task.schedule', 'could not schedule the payment reminder', array( 'record' => $id ) );
		}
		return $scheduled;
	}

	/**
	 * Zamówienie bez rekordu, które przeszło w `pending` albo `failed` (np. przy składaniu miało inny status).
	 * Tylko świeże zamówienie złożone przez klienta w sklepie: stare ani dodane w panelu nic nie dostaną.
	 *
	 * @param int $order_id ID zamówienia.
	 */
	private static function adopt( $order_id ) {
		if ( ! self::is_auto_live() ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || ! in_array( $order->get_created_via(), array( 'checkout', 'store-api' ), true ) ) {
			return;
		}
		$created = $order->get_date_created();
		if ( ! $created || $created->getTimestamp() < time() - self::ADOPT_MAX_AGE ) {
			return;
		}
		if ( $order->get_date_paid() || ! $order->needs_payment() || ! is_email( $order->get_billing_email() ) ) {
			return;
		}
		$record = self::ensure_record( $order );
		if ( $record && $record['created'] ) {
			self::schedule( (int) $record['id'], max( time(), $created->getTimestamp() + Settings::pending_delay() ) );
		}
	}

	/**
	 * Rekord `pending` dla zamówienia (jeden na zamówienie). Bez e-maila, koszyka i zgody (D6).
	 *
	 * @return array{id:int,created:bool}|null
	 */
	private static function ensure_record( \WC_Order $order ) {
		$saved = Repository::save_checkout(
			array(
				'source'     => Status::SOURCE_PENDING,
				'status'     => Status::QUEUED,
				'order_id'   => (int) $order->get_id(),
				'consent'    => 0,
				'currency'   => $order->get_currency(),
				'cart_total' => $order->get_total(),
			)
		);
		if ( is_wp_error( $saved ) ) {
			Logger::wp_error( 'pending.save', $saved, array( 'order' => $order->get_id() ) );
			return null;
		}
		return $saved;
	}

	/**
	 * Czy rekord ma już zaplanowane zadanie wysyłki: pod obecną nazwą albo pod nazwą z wersji do 1.0.10.
	 */
	public static function has_task( $id ) {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return false;
		}
		$args = array( absint( $id ) );
		return (bool) as_has_scheduled_action( self::HOOK_SEND, $args, self::GROUP ) || (bool) as_has_scheduled_action( self::LEGACY_HOOK_SEND, $args, self::GROUP );
	}

	public static function run_send( $id ) {
		self::process_send( absint( $id ) );
	}

	/**
	 * Zadanie pod starą nazwą (wersje do 1.0.10). Wykonujemy tylko zadanie z dokładnie jednym argumentem, ID rekordu:
	 * jego termin zostaje, a wysyła je ta sama ścieżka co zwykle, ze wszystkimi kontrolami. Zadanie z jakimikolwiek
	 * dodatkowymi argumentami kończy się bez żadnej akcji.
	 */
	public static function run_legacy_send( ...$args ) {
		if ( 1 !== count( $args ) ) {
			return;
		}
		self::process_send( absint( $args[0] ) );
	}

	/**
	 * Zdejmuje zadania pod starą nazwą, które należą do tej wtyczki (`[id]`). Zadań z dodatkowym argumentem nie ruszamy.
	 *
	 * @return int Liczba zdjętych zadań.
	 */
	public static function unschedule_legacy() {
		return Mailer::unschedule_hook_single_arg( self::LEGACY_HOOK_SEND );
	}

	/* ------------------------------------------------------------------ */
	/* Wysyłka automatyczna                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * @return string sent, failed, missing, not_queued, anonymized, legacy_active, automation_off, sending_blocked, rate_limited, pending_off,
	 *                order_missing, order_paid, order_cancelled, order_status, no_email, checkout_reminded,
	 *                opted_out, newer_order_paid, newer_order_pending, send_failed, conflict, error, not_ready, order_changed
	 *                albo powód z filtra `cart_helper_message_veto`.
	 *
	 * Przypomnienie tej wtyczki dotyczy rekordu `queued`.
	 */
	public static function process_send( $id ) {
		if ( ! Installer::ready() ) {
			self::schedule( $id, time() + self::RETRY_DELAY );
			return 'not_ready';
		}
		$row = Repository::get( $id );
		if ( null === $row ) {
			return 'missing';
		}
		if ( Status::SOURCE_PENDING !== $row['source'] || Status::QUEUED !== $row['status'] ) {
			return 'not_queued';
		}
		if ( null !== $row['anonymized_at'] ) {
			return 'anonymized';
		}
		if ( Guard::sending_blocked() ) {
			Mailer::note_blocked( (int) $row['id'] );
			return 'sending_blocked'; // Kopia sklepu: rekord zostaje w kolejce, nic się nie wysyła ani nie wycisza.
		}
		$off = self::off_reason();
		if ( '' !== $off ) {
			return self::skip( $row, $off );
		}

		$order = empty( $row['order_id'] ) ? null : wc_get_order( (int) $row['order_id'] );
		if ( ! $order instanceof \WC_Order ) {
			return self::skip( $row, 'order_missing' );
		}
		$reason = self::auto_ineligible( $order );
		if ( '' !== $reason ) {
			return self::skip( $row, $reason );
		}
		$veto = Messages::veto( $row['id'], Status::SOURCE_PENDING );
		if ( '' !== $veto ) {
			return self::skip( $row, $veto );
		}
		$message = Messages::ensure( (int) $row['id'] );
		if ( ! $message ) {
			return 'error';
		}
		if ( Messages::PLANNED !== $message['status'] ) {
			return 'not_queued';
		}
		if ( (int) $message['attempts'] >= self::MAX_ATTEMPTS ) {
			return self::skip( $row, 'send_failed' );
		}
		if ( ! Guard::reserve_send() ) {
			self::schedule( (int) $row['id'], Guard::next_window_ts() ); // Limit godzinowy: rekord czeka na następną godzinę.
			return 'rate_limited';
		}

		$token   = bin2hex( random_bytes( 32 ) );
		$expires = gmdate( 'Y-m-d H:i:s', time() + Settings::pay_link_days() * DAY_IN_SECONDS );
		if ( ! Messages::claim( $message, Repository::hash_token( $token ), $expires ) ) {
			return 'conflict'; // Inny proces już zajął tę wiadomość.
		}

		$print = self::mail_print( $order );
		$mail  = self::build_mail( $order, $token, (int) $row['id'] );

		// Od ostatniej kontroli do końca `wp_mail()` blokada: rezygnacja z linku potwierdzana w tym czasie czeka.
		$lock = ConsentState::lock_send( array( Optouts::pay_hash( $order->get_billing_email() ) ) );
		if ( false === $lock ) {
			Messages::release( (int) $message['id'], Repository::hash_token( $token ) );
			self::schedule( (int) $row['id'], time() + self::RETRY_DELAY );
			return 'error';
		}
		try {
			// Ostatnia kontrola na świeżo odczytanych danych: zamówienie mogło zostać w tym czasie opłacone.
			$stop = self::last_check( $row );
			if ( '' !== $stop ) {
				return self::stop_claimed( $row, (int) $message['id'], $token, $stop );
			}
			$order = wc_get_order( (int) $row['order_id'] );
			if ( self::mail_print( $order ) !== $print ) {
				// Zmieniony adres albo zawartość: gotowa treść jest nieaktualna. Składamy ją od nowa za chwilę.
				Messages::release( (int) $message['id'], Repository::hash_token( $token ) );
				self::schedule( (int) $row['id'], time() + self::RETRY_DELAY );
				return 'order_changed';
			}
			if ( ! Messages::bind_recipient( (int) $message['id'], Repository::hash_token( $token ), Optouts::pay_hash( $order->get_billing_email() ) ) ) {
				// Bez zapisu odbiorcy link nie zadziała, więc go nie wysyłamy.
				Messages::release( (int) $message['id'], Repository::hash_token( $token ) );
				self::schedule( (int) $row['id'], time() + self::RETRY_DELAY );
				return 'error';
			}
			if ( ! Messages::begin_sending( (int) $message['id'], Repository::hash_token( $token ) ) ) {
				return 'conflict'; // W ostatniej chwili anulowana.
			}

			$late  = '';
			$guard = static function () use ( $row, $print, &$late ) {
				$late = self::last_check( $row );
				if ( '' === $late && self::mail_print( wc_get_order( (int) $row['order_id'] ) ) !== $print ) {
					$late = 'order_changed';
				}
				return $late;
			};
			$ok = Mailer::deliver( $order->get_billing_email(), $mail, Restore::optout_url( $token ), false, false, $guard );
			if ( 'order_changed' === $late && ! $ok ) {
				Messages::release( (int) $message['id'], Repository::hash_token( $token ) );
				self::schedule( (int) $row['id'], time() + self::RETRY_DELAY );
				return $late;
			}
			if ( '' !== $late && ! $ok ) {
				return self::stop_claimed( $row, (int) $message['id'], $token, $late );
			}
		} finally {
			ConsentState::unlock_send( $lock );
		}

		Messages::add_attempt( (int) $message['id'] );
		if ( ! $ok ) {
			Messages::release( (int) $message['id'], Repository::hash_token( $token ) );
			Repository::add_event( (int) $row['id'], 'send_attempt', Mailer::attempt_event( 'failed' ) );
			if ( (int) $message['attempts'] + 1 < self::MAX_ATTEMPTS ) {
				self::schedule( (int) $row['id'], time() + self::RETRY_DELAY );
			} else {
				Logger::warning( 'mail.gave_up', sprintf( 'payment reminder not sent after %d attempts', self::MAX_ATTEMPTS ), array( 'record' => $row['id'], 'order' => $order->get_id() ) );
			}
			return 'failed';
		}

		Messages::mark_sent( (int) $message['id'] );
		Repository::add_event( (int) $row['id'], 'send_attempt', Mailer::attempt_event( 'handed_to_transport' ) );
		$marked = Repository::update_status( (int) $row['id'], Status::SENT, 'email' );
		if ( is_wp_error( $marked ) ) {
			Logger::wp_error( 'pending.mark_sent', $marked, array( 'record' => $row['id'], 'order' => $order->get_id() ) );
		}
		$order->add_order_note( __( 'Cart Helper: an automatic payment reminder was sent.', 'cart-helper' ), false, false );
		Messages::announce_sent( $row['id'], Status::SOURCE_PENDING );
		return 'sent';
	}

	/** @return string '' (można wysyłać) albo powód rezygnacji. */
	private static function last_check( array $row ) {
		Messages::fresh_reads();
		$fresh = Repository::get( (int) $row['id'] );
		if ( ! $fresh || Status::QUEUED !== $fresh['status'] || null !== $fresh['anonymized_at'] ) {
			return 'not_queued';
		}
		if ( Guard::sending_blocked() ) {
			return 'sending_blocked';
		}
		$order = wc_get_order( (int) $row['order_id'] );
		$stop  = self::off_reason();
		if ( '' === $stop ) {
			$stop = $order instanceof \WC_Order ? self::auto_ineligible( $order ) : 'order_missing';
		}
		return '' !== $stop ? $stop : Messages::veto( $row['id'], Status::SOURCE_PENDING );
	}

	/** Zwalnia zajętą wiadomość, której ostatnia kontrola nie przepuściła. */
	private static function stop_claimed( array $row, $message_id, $token, $stop ) {
		Messages::release( $message_id, Repository::hash_token( $token ) );
		if ( 'not_queued' === $stop ) {
			return $stop;
		}
		if ( 'sending_blocked' === $stop ) {
			Mailer::note_blocked( (int) $row['id'] );
			return $stop;
		}
		return self::skip( $row, $stop );
	}

	private static function skip( array $row, $reason ) {
		$changed = Repository::update_status( (int) $row['id'], Status::SUPPRESSED, $reason );
		Repository::add_event( (int) $row['id'], 'send_skipped', array( 'result' => $reason ) );
		if ( is_wp_error( $changed ) ) {
			Logger::wp_error( 'pending.skip', $changed, array( 'record' => $row['id'] ) );
		} else {
			Repository::purge_if_resolved( (int) $row['id'], $reason ); // Klient kupił: rekord niepotrzebny.
		}
		return is_wp_error( $changed ) ? 'error' : $reason;
	}

	/**
	 * Czy zamówienie NIE kwalifikuje się do automatycznego przypomnienia.
	 *
	 * @return string Powód albo pusty ciąg, gdy można wysyłać.
	 */
	private static function auto_ineligible( \WC_Order $order ) {
		$reason = self::payable_reason( $order );
		if ( '' !== $reason ) {
			return $reason;
		}
		if ( ! in_array( $order->get_status(), array( 'pending', 'failed' ), true ) ) {
			return 'order_status'; // Np. on-hold: nie opłacone na pewno, ale automat nie przypomina.
		}
		// Zamówienie z koszyka, któremu `checkout` już wysłał wiadomość: jeden mail na zamówienie.
		$checkout = Repository::get_by_order( Status::SOURCE_CHECKOUT, (int) $order->get_id() );
		if ( $checkout && in_array( $checkout['status'], array( Status::SENT, Status::CLICKED, Status::RECOVERED ), true ) ) {
			return 'checkout_reminded';
		}
		return self::superseded_reason( $order );
	}

	/**
	 * Wspólne warunki (automat i ręcznie): zamówienie istnieje, czeka na płatność, ma poprawny e-mail.
	 *
	 * @return string order_paid, order_cancelled, order_status, no_email albo ''.
	 */
	private static function payable_reason( \WC_Order $order ) {
		if ( $order->is_paid() ) {
			return 'order_paid';
		}
		if ( in_array( $order->get_status(), array( 'cancelled', 'refunded', 'trash', 'checkout-draft' ), true ) ) {
			return 'order_cancelled';
		}
		if ( ! $order->needs_payment() ) {
			return 'order_status';
		}
		if ( ! is_email( $order->get_billing_email() ) ) {
			return 'no_email';
		}
		if ( self::is_opted_out( $order ) ) {
			return 'opted_out';
		}
		return '';
	}

	/**
	 * Czy klient (to zamówienie albo inne z tym samym adresem e-mail) zrezygnował z przypomnień.
	 */
	private static function is_opted_out( \WC_Order $order ) {
		if ( self::marker_applies( $order, $order->get_billing_email() ) ) {
			return true;
		}
		if ( Installer::ready() && Optouts::has_pay( $order->get_billing_email() ) ) {
			return true;
		}
		return (bool) self::opted_out_orders( $order->get_billing_email(), 1 );
	}

	/** Czy znacznik rezygnacji w zamówieniu dotyczy tego adresu. Znacznik bez zapisu odbiorcy (starszy) = tak. */
	private static function marker_applies( \WC_Order $order, $email ) {
		if ( '' === (string) $order->get_meta( self::META_OPTOUT ) ) {
			return false;
		}
		$to = (string) $order->get_meta( self::META_OPTOUT_TO );
		return '' === $to || hash_equals( $to, Optouts::pay_hash( $email ) );
	}

	/**
	 * Zamówienia z tym adresem, w których zapisano rezygnację (także do eksportu danych klienta).
	 *
	 * @param string $email Adres.
	 * @param int    $limit Limit (-1 = wszystkie).
	 * @return int[]
	 */
	public static function opted_out_orders( $email, $limit = -1 ) {
		if ( ! is_email( $email ) ) {
			return array(); // Pusty adres w zapytaniu zwróciłby zamówienia wszystkich klientów.
		}
		$ids = (array) wc_get_orders(
			array(
				'billing_email' => $email,
				'meta_key'      => self::META_OPTOUT, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- tylko przy wysyłce i eksporcie danych.
				'meta_value'    => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'status'        => array_keys( wc_get_order_statuses() ),
				'limit'         => -1,
				'return'        => 'ids',
			)
		);
		$out = array();
		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			if ( $order instanceof \WC_Order && self::marker_applies( $order, $email ) ) {
				$out[] = $id;
				if ( (int) $limit > 0 && count( $out ) >= (int) $limit ) {
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Strona rezygnacji z linku w wiadomości o nieopłaconym zamówieniu (wołana z `Restore`).
	 * GET tylko pyta (skanery poczty nic nie zmienią), POST zapisuje rezygnację.
	 *
	 * @param array  $row   Rekord `pending`.
	 * @param string $token Token z linku.
	 */
	public static function handle_optout( array $row, $token ) {
		$bound = isset( $row['recipient_hash'] ) ? (string) $row['recipient_hash'] : '';
		if ( '' === $bound ) {
			Restore::refuse(); // Nie wiadomo, do kogo poszedł ten link.
		}
		$order = empty( $row['order_id'] ) ? null : wc_get_order( (int) $row['order_id'] );
		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- tokenem jest sam sekretny link.
			if ( $order instanceof \WC_Order && self::sent_to( $bound, $order ) ) {
				$order->update_meta_data( self::META_OPTOUT, '1' );
				$order->update_meta_data( self::META_OPTOUT_TO, $bound );
				$order->save();
				$order->read_meta_data( true ); // WooCommerce nie zgłasza błędu zapisu: sprawdzamy w bazie.
				$marked     = '' !== (string) $order->get_meta( self::META_OPTOUT );
				$remembered = Optouts::remember( (string) $order->get_billing_email() );
				$remembered = Optouts::remember_pay( (string) $order->get_billing_email() ) && $remembered && $marked;
				Messages::cancel_planned( (int) $row['id'], 'opted_out' );
			} else {
				// Adres w zamówieniu się zmienił: sprzeciw dotyczy odbiorcy wiadomości, nie nowego adresu.
				$remembered = Optouts::remember_pay_hash( $bound );
			}
			// Wiadomość, która właśnie wychodzi: potwierdzamy dopiero po niej.
			$remembered = ConsentState::wait_for_send( $bound ) && $remembered;
			Repository::add_event( (int) $row['id'], 'optout', array( 'result' => 'order_reminders' ) );
			if ( ! $remembered ) {
				Restore::optout_failed(); // Link nadal działa: klient może spróbować jeszcze raz.
			}
			wp_die(
				'<p>' . esc_html__( 'Done. We will not send any more payment reminders to this email address.', 'cart-helper' ) . '</p>',
				esc_html__( 'Opt-out saved', 'cart-helper' ),
				array(
					'response'  => 200,
					'link_url'  => esc_url( home_url( '/' ) ),
					'link_text' => esc_html__( 'Go to the store', 'cart-helper' ),
				)
			);
		}
		wp_die(
			'<p>' . esc_html__( 'Are you sure you do not want any more payment reminders?', 'cart-helper' ) . '</p>'
			. '<form method="post" action="' . esc_url( Restore::optout_url( $token ) ) . '"><p><button type="submit" class="button" name="confirm" value="1">'
			. esc_html__( 'Yes, unsubscribe', 'cart-helper' ) . '</button></p></form>',
			esc_html__( 'Unsubscribe', 'cart-helper' ),
			array(
				'response'  => 200,
				'link_url'  => esc_url( home_url( '/' ) ),
				'link_text' => esc_html__( 'No, go to the store', 'cart-helper' ),
			)
		);
	}

	/**
	 * Czy ten sam klient (e-mail) ma NOWSZE zamówienie (wg daty utworzenia, nie numeru ID):
	 * opłacone albo wciąż nieopłacone (to nowsze dostanie własne przypomnienie, starszemu odpuszczamy).
	 * `on-hold` bez śladu płatności (data lub transakcja) nie jest uznawane za opłacone.
	 *
	 * @return string newer_order_paid, newer_order_pending albo ''.
	 */
	private static function superseded_reason( \WC_Order $order ) {
		$created = $order->get_date_created();
		if ( ! $created ) {
			return '';
		}
		$statuses = array_values( array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft' ) ) );
		$newer    = wc_get_orders(
			array(
				'billing_email' => $order->get_billing_email(),
				'status'        => $statuses,
				'date_created'  => '>' . $created->getTimestamp(),
				'limit'         => 20,
				'orderby'       => 'date',
				'order'         => 'DESC',
				'return'        => 'objects',
			)
		);
		foreach ( $newer as $other ) {
			if ( $other->get_id() === $order->get_id() ) {
				continue;
			}
			if ( $other->is_paid() ) {
				return 'newer_order_paid';
			}
			if ( 'on-hold' === $other->get_status() && ( $other->get_date_paid() || '' !== (string) $other->get_transaction_id() ) ) {
				return 'newer_order_paid';
			}
			if ( in_array( $other->get_status(), array( 'pending', 'failed' ), true ) ) {
				return 'newer_order_pending';
			}
		}
		return '';
	}

	/* ------------------------------------------------------------------ */
	/* Wiadomość                                                           */
	/* ------------------------------------------------------------------ */

	/** Odcisk danych zamówienia, które trafiają do wiadomości (i adresu odbiorcy). */
	private static function mail_print( \WC_Order $order ) {
		$parts = array( $order->get_billing_email(), $order->get_order_number(), $order->get_currency(), round( (float) $order->get_total(), 4 ) );
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$parts[] = array( $item->get_name(), (int) $item->get_product_id(), (int) $item->get_variation_id(), (float) $item->get_quantity(), round( (float) $item->get_total() + (float) $item->get_total_tax(), 4 ) );
		}
		return md5( (string) wp_json_encode( $parts ) );
	}

	/**
	 * @return array{subject:string,html:string,text:string}
	 */
	private static function build_mail( \WC_Order $order, $token, $record_id ) {
		$total = $order->get_formatted_order_total();
		$data  = array(
			'variant'      => 'pending',
			'order_number' => $order->get_order_number(),
			'items'        => self::items_from_order( $order ),
			'total'        => $total,
			'total_text'   => html_entity_decode( wp_strip_all_tags( $total ), ENT_QUOTES, 'UTF-8' ),
			'cta_url'      => self::pay_url( $token ),
			'optout_url'   => Restore::optout_url( $token ),
			'days'         => Settings::pay_link_days(),
		);
		return EmailTemplate::render( Messages::filtered_data( $data, $record_id, Status::SOURCE_PENDING ) );
	}

	public static function pay_url( $token ) {
		return add_query_arg( self::QUERY_PAY, rawurlencode( (string) $token ), home_url( '/' ) );
	}

	/**
	 * Pozycje zamówienia do wiadomości. Wynik przechodzi przez filtr `cart_helper_pending_items`
	 * (tamtędy można np. połączyć techniczne pozycje w jeden zestaw).
	 *
	 * @return array[] name, meta, qty, price (HTML), price_text, image, item_id.
	 */
	private static function items_from_order( \WC_Order $order ) {
		$currency = array( 'currency' => $order->get_currency() );
		$items    = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$price = wc_price( (float) $item->get_total() + (float) $item->get_total_tax(), $currency );

			$image   = '';
			$product = $item->get_product();
			if ( $product ) {
				$image_id = $product->get_image_id();
				if ( ! $image_id && $product->get_parent_id() ) {
					$parent   = wc_get_product( $product->get_parent_id() );
					$image_id = $parent ? $parent->get_image_id() : 0;
				}
				$image = $image_id ? (string) wp_get_attachment_image_url( $image_id, 'woocommerce_thumbnail' ) : '';
			}

			$items[] = array(
				'item_id'    => (int) $item->get_id(),
				'name'       => $item->get_name(),
				'meta'       => self::variant_text( $item ),
				'qty'        => (int) $item->get_quantity(),
				'price'      => $price,
				'price_text' => html_entity_decode( wp_strip_all_tags( $price ), ENT_QUOTES, 'UTF-8' ),
				'image'      => $image,
			);
		}

		/**
		 * Pozycje wiadomości o nieopłaconym zamówieniu (np. łączenie technicznych pozycji w jeden zestaw).
		 *
		 * @param array[]   $items Pozycje (klucze: item_id, name, meta, qty, price, price_text, image).
		 * @param \WC_Order $order Zamówienie.
		 */
		$filtered = apply_filters( 'cart_helper_pending_items', $items, $order );
		return is_array( $filtered ) && $filtered ? array_values( $filtered ) : $items;
	}

	/**
	 * Cechy wariantu (np. rozmiar, kolor). Pozostałych danych pozycji nie powtarzamy w wiadomości: inne wtyczki
	 * zapisują tam np. tekst personalizacji wpisany przez klienta. Inna wtyczka może je dopisać filtrem
	 * `cart_helper_pending_items`.
	 */
	private static function variant_text( \WC_Order_Item_Product $item ) {
		$product = $item->get_product();
		if ( ! $product || ! $product->is_type( 'variation' ) ) {
			return '';
		}
		$attributes = array_map( 'strval', array_keys( (array) $product->get_attributes() ) );
		$out        = array();
		foreach ( $item->get_formatted_meta_data( '_', true ) as $entry ) {
			if ( in_array( (string) $entry->key, $attributes, true ) ) {
				$out[] = wp_strip_all_tags( $entry->display_key ) . ': ' . wp_strip_all_tags( $entry->display_value );
			}
		}
		return implode( ', ', $out );
	}

	/* ------------------------------------------------------------------ */
	/* Link do płatności                                                   */
	/* ------------------------------------------------------------------ */

	public static function maybe_handle_pay() {
		// phpcs:disable WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- tokenem jest sam sekretny link; read_token() przepuszcza wyłącznie 64 znaki hex.
		if ( isset( $_GET[ self::QUERY_PAY ] ) ) {
			Restore::prepare_response();
			self::handle_pay( Restore::read_token( wp_unslash( $_GET[ self::QUERY_PAY ] ) ) );
		}
		// phpcs:enable
	}

	/**
	 * Token -> sprawdzenie -> przekierowanie na standardowe `order-pay`. Każda odmowa wygląda tak samo
	 * (zły token, wygasły, opłacone, anulowane). Nie loguje klienta i niczego nie podnosi globalnie:
	 * zapisuje w sesji TEJ przeglądarki numer tego jednego zamówienia (patrz `skip_email_verification()`).
	 */
	private static function handle_pay( $token ) {
		$row = '' !== $token ? Repository::get_by_token_hash( Repository::hash_token( $token ) ) : null;
		if ( ! $row || Status::SOURCE_PENDING !== $row['source'] || null !== $row['anonymized_at'] || empty( $row['order_id'] ) || empty( $row['token_expires_at'] ) ) {
			Restore::refuse();
		}
		if ( (int) strtotime( $row['token_expires_at'] . ' UTC' ) <= time() ) {
			Restore::refuse();
		}
		$order = wc_get_order( (int) $row['order_id'] );
		if ( ! $order instanceof \WC_Order || ! $order->needs_payment() || ! in_array( $order->get_status(), array( 'pending', 'failed' ), true ) ) {
			Restore::refuse();
		}
		if ( ! self::sent_to( $row['recipient_hash'], $order ) ) {
			Restore::refuse(); // Adres w zamówieniu zmienił się po wysłaniu: odbiorca starego linku nie jest już klientem.
		}

		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			wc_load_cart();
		}
		if ( ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}
		WC()->session->set(
			self::SESSION_PAY,
			array(
				'order' => (int) $order->get_id(),
				'row'   => (int) $row['id'],
				'until' => time() + self::PAY_GRACE,
				'token' => Repository::hash_token( $token ),
			)
		);

		if ( Restore::record_click( $row, 'to_payment' ) && Status::SENT === $row['status'] ) {
			Repository::update_status( (int) $row['id'], Status::CLICKED, 'link' );
		}
		wp_safe_redirect( $order->get_checkout_payment_url() );
		exit;
	}

	/** Czy link wystawiono dla adresu, który jest teraz w zamówieniu. Brak zapisu odbiorcy = nie. */
	private static function sent_to( $recipient_hash, \WC_Order $order ) {
		return '' !== (string) $recipient_hash && hash_equals( (string) $recipient_hash, Optouts::pay_hash( $order->get_billing_email() ) );
	}

	/**
	 * Dane z sesji o użytym linku do płatności, o ile dotyczą tego zamówienia, nie wygasły, a sam link nadal
	 * jest ważny (nie wymieniony ani unieważniony) i należy do obecnego adresu zamówienia.
	 *
	 * @return array|null
	 */
	private static function pay_session( \WC_Order $order ) {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return null;
		}
		$data = WC()->session->get( self::SESSION_PAY );
		if ( ! is_array( $data ) || empty( $data['order'] ) || empty( $data['until'] ) || empty( $data['token'] ) || empty( $data['row'] ) ) {
			return null;
		}
		if ( (int) $data['order'] !== (int) $order->get_id() || (int) $data['until'] < time() ) {
			return null;
		}
		$message = Messages::get_by_token_hash( $data['token'] );
		if ( ! $message || (int) $message['checkout_id'] !== (int) $data['row'] || (int) strtotime( $message['token_expires_at'] . ' UTC' ) <= time() ) {
			return null;
		}
		return self::sent_to( isset( $message['recipient_hash'] ) ? $message['recipient_hash'] : '', $order ) ? $data : null;
	}

	/**
	 * Pomija pytanie WooCommerce o e-mail wyłącznie dla zamówienia z linku w tej sesji:
	 * - strona płatności (`order-pay`: produkty i kwoty, bez adresu i kontaktu),
	 * - strona "zamówienie otrzymane" (pokazuje adres i kontakt) tylko po prawdziwej płatności online
	 *   (zamówienie opłacone i ma numer transakcji z bramki) i tylko w przeglądarce, która sama jako ostatnia
	 *   wysłała formularz płatności. Sam link, płatność przy odbiorze ani płatność z innej przeglądarki jej nie otwierają.
	 *
	 * @param bool   $required Czy WooCommerce chce weryfikacji.
	 * @param mixed  $order    Zamówienie.
	 * @param string $context  order-pay, order-received itd.
	 * @return bool
	 */
	public static function skip_email_verification( $required, $order = null, $context = '' ) {
		$data = ( $required && $order instanceof \WC_Order ) ? self::pay_session( $order ) : null;
		if ( ! $data ) {
			return $required;
		}
		if ( 'order-pay' === $context ) {
			return false;
		}
		if ( 'order-received' === $context && $order->is_paid() && '' !== (string) $order->get_transaction_id() && self::submitted_here( $order, $data ) ) {
			return false;
		}
		return $required;
	}

	/** Czy formularz płatności tego zamówienia ostatnio wysłała ta przeglądarka. */
	private static function submitted_here( \WC_Order $order, array $data ) {
		$proof = (string) $order->get_meta( self::META_PAY_PROOF );
		return '' !== $proof && ! empty( $data['proof'] ) && hash_equals( $proof, (string) $data['proof'] );
	}

	/**
	 * Zapisuje, która przeglądarka wysłała formularz płatności. Każde kolejne wysłanie (z dowolnej przeglądarki)
	 * zastępuje albo kasuje poprzedni znacznik.
	 *
	 * @param array|null $data Dane z sesji linku albo null, gdy ta przeglądarka nie przyszła z linku.
	 */
	private static function remember_submitter( \WC_Order $order, $data ) {
		if ( $data ) {
			$data['proof'] = bin2hex( random_bytes( 16 ) );
			WC()->session->set( self::SESSION_PAY, $data );
			$order->update_meta_data( self::META_PAY_PROOF, $data['proof'] );
		} elseif ( '' !== (string) $order->get_meta( self::META_PAY_PROOF ) ) {
			$order->delete_meta_data( self::META_PAY_PROOF );
		} else {
			return;
		}
		$order->save_meta_data();
	}

	/**
	 * Wysłanie formularza płatności z sesji, która przyszła z linku: skaner poczty tego nie robi, więc
	 * kliknięcie oznaczone wcześniej jako niepewne zostaje potwierdzone.
	 *
	 * @param mixed $order Zamówienie.
	 */
	public static function on_pay_submitted( $order ) {
		try {
			if ( ! $order instanceof \WC_Order ) {
				return;
			}
			$data = self::pay_session( $order );
			self::remember_submitter( $order, $data );
			if ( $data && ! empty( $data['row'] ) ) {
				Restore::confirm_click( (int) $data['row'] );
			}
		} catch ( \Throwable $e ) {
			Logger::exception( 'pending.pay_submitted', $e ); // Płatność nie może się wywrócić przez nasz kod.
		}
	}

	/* ------------------------------------------------------------------ */
	/* Zmiany statusu zamówienia                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * Opłacenie po wysłanym przypomnieniu = `recovered`. Opłacenie albo anulowanie przed wysyłką wycisza rekord.
	 */
	public static function on_status_changed( $order_id, $from, $to, $order = null ) {
		try {
			$row = Repository::get_by_order( Status::SOURCE_PENDING, (int) $order_id );
			if ( ! $row ) {
				// Przejście ze szkicu to zwykłe składanie zamówienia w Blocks: obsłuży je `on_order_created()`.
				if ( in_array( $to, array( 'pending', 'failed' ), true ) && 'checkout-draft' !== $from ) {
					self::adopt( (int) $order_id );
				}
				return;
			}
			if ( in_array( $to, wc_get_is_paid_statuses(), true ) ) {
				if ( in_array( $row['status'], array( Status::SENT, Status::CLICKED ), true ) ) {
					Repository::update_status( (int) $row['id'], Status::RECOVERED, 'order_paid' );
				} elseif ( Status::QUEUED === $row['status'] ) {
					$changed = Repository::update_status( (int) $row['id'], Status::SUPPRESSED, 'order_paid' );
					if ( ! is_wp_error( $changed ) ) {
						Repository::purge_if_resolved( (int) $row['id'], 'order_paid' ); // Opłacone przed przypomnieniem: znika z listy.
					}
				}
			} elseif ( in_array( $to, array( 'cancelled', 'refunded', 'trash' ), true ) && Status::QUEUED === $row['status'] ) { // `failed` celowo nie wycisza (rc5): klient chciał kupić, płatność odrzucona.
				Repository::update_status( (int) $row['id'], Status::SUPPRESSED, 'order_cancelled' );
			}
		} catch ( \Throwable $e ) {
			Logger::exception( 'pending.status_changed', $e, array( 'order' => $order_id ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Ręczna akcja w zamówieniu                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * Czy ręczne przypomnienie ma sens: zamówienie czeka na płatność (pending albo failed), ma poprawny e-mail,
	 * a klient nie złożył już nowszego, opłaconego zamówienia.
	 */
	private static function manual_reason( \WC_Order $order ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return 'no_capability';
		}
		$reason = self::payable_reason( $order );
		if ( '' !== $reason ) {
			return $reason;
		}
		if ( ! in_array( $order->get_status(), array( 'pending', 'failed' ), true ) ) {
			return 'order_status'; // Np. on-hold: nie jest opłacone na pewno, ale nie wysyłamy "zapłać".
		}
		$newer = self::superseded_reason( $order );
		return 'newer_order_paid' === $newer ? $newer : '';
	}

	/** @return string '' (można wysyłać) albo powód rezygnacji z ręcznej wysyłki, na świeżo odczytanych danych. */
	private static function manual_stop( $order_id, $print ) {
		Messages::fresh_reads();
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return 'order_missing';
		}
		$reason = self::manual_reason( $order );
		if ( '' !== $reason ) {
			return $reason;
		}
		if ( Guard::sending_blocked() ) {
			return 'sending_blocked';
		}
		return self::mail_print( $order ) !== $print ? 'order_changed' : '';
	}

	private static function note_manual_stop( $order_id, $stop ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		if ( 'sending_blocked' === $stop ) {
			$note = __( 'Cart Helper: sending is paused (a copy of the site or a non-production environment). Nothing was sent.', 'cart-helper' );
		} elseif ( 'order_changed' === $stop ) {
			$note = __( 'Cart Helper: the order changed while the reminder was being prepared. Nothing was sent. Try again.', 'cart-helper' );
		} else {
			/* translators: reason */
			$note = sprintf( __( 'Cart Helper: the payment reminder was NOT sent (%s).', 'cart-helper' ), $stop );
		}
		$order->add_order_note( $note, false, true );
	}

	public static function add_manual_action( $actions, $order = null ) {
		if ( $order instanceof \WC_Order && '' === self::manual_reason( $order ) ) {
			$actions[ self::ACTION_MANUAL ] = __( 'Send payment reminder (Cart Helper)', 'cart-helper' );
		}
		return $actions;
	}

	/**
	 * Wysyła przypomnienie na prośbę człowieka (do klienta, bez limitu godzinowego, ale nie z kopii sklepu).
	 * Każda ręczna wysyłka wymienia token: poprzedni link przestaje działać. Ponowne ręczne przypomnienie po
	 * zakończonej wysyłce jest celowo możliwe; blokowana jest tylko wysyłka równoczesna.
	 *
	 * @param \WC_Order|int $order Zamówienie.
	 */
	public static function handle_manual( $order ) {
		if ( ! $order instanceof \WC_Order ) {
			$order = wc_get_order( $order );
		}
		if ( ! $order ) {
			return;
		}
		$reason = self::manual_reason( $order );
		if ( '' !== $reason ) {
			$order->add_order_note( sprintf( /* translators: reason */ __( 'Cart Helper: the payment reminder was NOT sent (%s).', 'cart-helper' ), $reason ), false, true );
			return;
		}

		if ( Guard::sending_blocked() ) {
			$order->add_order_note( __( 'Cart Helper: sending is paused (a copy of the site or a non-production environment). Nothing was sent.', 'cart-helper' ), false, true );
			return;
		}

		$record = self::ensure_record( $order );
		if ( ! $record ) {
			$order->add_order_note( __( 'Cart Helper: the reminder could not be saved. Nothing was sent.', 'cart-helper' ), false, true );
			return;
		}
		$id      = (int) $record['id'];
		$token   = bin2hex( random_bytes( 32 ) );
		$expires = gmdate( 'Y-m-d H:i:s', time() + Settings::pay_link_days() * DAY_IN_SECONDS );
		$message = Installer::ready() ? Messages::ensure( $id ) : null;
		if ( $message && ! empty( $message['token_hash'] ) && ! empty( $message['recipient_hash'] ) && ! Repository::keep_old_link( $id, $message ) ) {
			$message = null; // Bez zapisu poprzedniego linku nie wymieniamy go: przestałaby działać rezygnacja.
		}
		if ( $message && ! Messages::reissue( $message, Repository::hash_token( $token ), $expires ) ) {
			// Wspólna blokada z automatem i drugim kliknięciem: dwie wysyłki naraz nie przejdą.
			$order->add_order_note( __( 'Cart Helper: a reminder for this order may be being sent right now. Nothing more was sent. Check the order notes in a few minutes.', 'cart-helper' ), false, true );
			return;
		}
		if ( ! $message ) {
			$order->add_order_note( __( 'Cart Helper: the payment link could not be prepared. Nothing was sent.', 'cart-helper' ), false, true );
			return;
		}

		Messages::fresh_reads();
		$read  = wc_get_order( $order->get_id() ); // Z bazy, żeby porównanie niżej dotyczyło tych samych danych.
		$order = $read ? $read : $order;
		$print = self::mail_print( $order );
		$mail  = self::build_mail( $order, $token, $id );

		// Jak w automacie: od ostatniej kontroli do końca `wp_mail()` blokada, na którą czeka rezygnacja z linku.
		$lock = ConsentState::lock_send( array( Optouts::pay_hash( $order->get_billing_email() ) ) );
		if ( false === $lock ) {
			Messages::restore_previous( $message, Repository::hash_token( $token ) );
			$order->add_order_note( __( 'Cart Helper: a reminder for this order may be being sent right now. Nothing more was sent. Check the order notes in a few minutes.', 'cart-helper' ), false, true );
			return;
		}
		$late = '';
		try {
			$stop = self::manual_stop( $order->get_id(), $print );
			if ( '' !== $stop ) {
				Messages::restore_previous( $message, Repository::hash_token( $token ) );
				self::note_manual_stop( $order->get_id(), $stop );
				return;
			}
			$order = wc_get_order( $order->get_id() );
			if ( ! $order ) {
				Messages::restore_previous( $message, Repository::hash_token( $token ) );
				return;
			}
			if ( ! Messages::bind_recipient( (int) $message['id'], Repository::hash_token( $token ), Optouts::pay_hash( $order->get_billing_email() ) ) ) {
				Messages::restore_previous( $message, Repository::hash_token( $token ) );
				$order->add_order_note( __( 'Cart Helper: the payment link could not be prepared. Nothing was sent.', 'cart-helper' ), false, true );
				return;
			}
			$order_id = $order->get_id();
			$guard    = static function () use ( $order_id, $print, &$late ) {
				$late = self::manual_stop( $order_id, $print );
				return $late;
			};
			$ok = Mailer::deliver( $order->get_billing_email(), $mail, Restore::optout_url( $token ), false, true, $guard );
			if ( '' !== $late && ! $ok ) {
				Messages::restore_previous( $message, Repository::hash_token( $token ) );
				self::note_manual_stop( $order_id, $late );
				return;
			}
		} finally {
			ConsentState::unlock_send( $lock );
		}
		Messages::add_attempt( (int) $message['id'] );

		Repository::add_event( $id, 'send_attempt', array( 'result' => $ok ? 'handed_to_transport' : 'failed', 'detail' => 'manual' ) );
		if ( $ok ) {
			Messages::mark_sent( (int) $message['id'] );
			Repository::update_status( $id, Status::SENT, 'manual' ); // Z innych statusów przejście jest niedozwolone: zostają bez zmian.
		} else {
			Messages::restore_previous( $message, Repository::hash_token( $token ) );
		}
		$order->add_order_note(
			$ok ? __( 'Cart Helper: the payment reminder was sent manually to the customer.', 'cart-helper' ) : __( 'Cart Helper: sending the reminder FAILED, check the mail configuration.', 'cart-helper' ),
			false,
			true
		);
	}
}
