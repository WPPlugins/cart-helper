<?php
/**
 * Silnik porzuceń: po bezczynności rekord `active` staje się `abandoned`.
 *
 * Jak to działa:
 * - każdy zapis ze zgodą (Capture) planuje jedną akcję Action Scheduler na rekord,
 *   na czas "ostatnia aktywność + okno bezczynności" (domyślnie 2,5 h),
 * - akcja nie ufa temu, kiedy została zaplanowana: przy uruchomieniu ponownie sprawdza stan
 *   (status, zgoda, czas, zamówienia, duplikaty) i dopiero wtedy zmienia status,
 * - jeśli klient był aktywny w międzyczasie, akcja planuje się na nowo (od ostatniej aktywności),
 * - co 15 minut działa "zamiatacz", który planuje akcję dla rekordów, którym jej brakuje
 *   (np. po deaktywacji wtyczki albo rekordy sprzed tego etapu),
 * - powrót klienta (kolejny zapis albo wejście na checkout) zmienia `abandoned/queued` na `active`,
 * - zamówienie złożone z tego checkoutu wycisza rekord (przypomnienie o opłacie obsłuży Etap 5).
 *
 * Ten etap NIE wysyła żadnych wiadomości. Po uznaniu za porzucony odpala tylko akcję
 * `cart_helper_checkout_abandoned` (dla Etapu 4).
 *
 * @package CartHelper
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

final class Abandonment {

	const HOOK_CHECK = 'cart_helper_check_checkout';
	const HOOK_SWEEP = 'cart_helper_abandonment_sweep';
	const GROUP      = 'cart-helper';

	const SWEEP_INTERVAL   = 900;   // Sekundy.
	const SWEEP_BATCH      = 200;
	const DUPLICATE_WINDOW = 86400; // Sekundy: ten sam e-mail, inny rekord porzucony w tym oknie = duplikat.

	public static function init() {
		add_action( self::HOOK_CHECK, array( __CLASS__, 'run_check' ) );
		add_action( self::HOOK_SWEEP, array( __CLASS__, 'sweep' ) );
		add_action( 'action_scheduler_init', array( __CLASS__, 'schedule_sweep' ) );
		add_action( 'wp', array( __CLASS__, 'maybe_resume' ), 20 );
		add_action( 'woocommerce_checkout_order_created', array( __CLASS__, 'on_order_created' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'on_order_created' ) );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_order_status_changed' ), 20, 4 );
	}

	/* ------------------------------------------------------------------ */
	/* Planowanie                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Planuje sprawdzenie rekordu (jedna oczekująca akcja na rekord).
	 *
	 * @param int      $id        ID rekordu.
	 * @param int|null $timestamp Kiedy sprawdzić (UTC). Domyślnie: ostatnia aktywność + okno bezczynności.
	 * @return bool Czy akcja jest zaplanowana (nowa lub już istniejąca).
	 */
	public static function schedule( $id, $timestamp = null ) {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			Logger::error( 'task.schedule', 'Action Scheduler is not available: the cart check was not scheduled', array( 'record' => $id ) );
			return false;
		}
		$id = absint( $id );
		if ( ! $id || self::has_pending( $id ) ) {
			return (bool) $id;
		}
		if ( null === $timestamp ) {
			$row = Repository::get( $id );
			if ( ! $row ) {
				return false;
			}
			$timestamp = self::due_timestamp( $row );
		}
		$scheduled = (bool) as_schedule_single_action( max( time(), (int) $timestamp ), self::HOOK_CHECK, array( $id ), self::GROUP );
		if ( ! $scheduled ) {
			Logger::error( 'task.schedule', 'could not schedule the cart check', array( 'record' => $id ) );
		}
		return $scheduled;
	}

	/**
	 * Czy dla rekordu czeka już akcja (tylko status pending; akcja w trakcie wykonania się nie liczy,
	 * dzięki temu wykonywana właśnie akcja może zaplanować następną).
	 */
	public static function has_pending( $id ) {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return false;
		}
		$ids = as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK_CHECK,
				'args'     => array( absint( $id ) ),
				'group'    => self::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			),
			'ids'
		);
		return ! empty( $ids );
	}

	public static function due_timestamp( array $row ) {
		return self::to_timestamp( $row['last_activity_at'] ) + Settings::abandon_minutes() * MINUTE_IN_SECONDS;
	}

	public static function schedule_sweep() {
		if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		$scheduled = function_exists( 'as_has_scheduled_action' )
			? as_has_scheduled_action( self::HOOK_SWEEP, array(), self::GROUP )
			: false !== as_next_scheduled_action( self::HOOK_SWEEP, array(), self::GROUP );
		if ( ! $scheduled ) {
			as_schedule_recurring_action( time() + MINUTE_IN_SECONDS, self::SWEEP_INTERVAL, self::HOOK_SWEEP, array(), self::GROUP );
		}
	}

	/**
	 * Deaktywacja: zdejmuje tylko zamiatacz. Zaplanowane sprawdzenia rekordów zostają
	 * (bez wtyczki nic nie robią, a zamiatacz zaplanuje je od nowa po ponownym włączeniu).
	 */
	public static function unschedule() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK_SWEEP, array(), self::GROUP );
		}
	}

	/**
	 * Planuje akcję dla aktywnych rekordów po terminie, którym jej brakuje.
	 *
	 * @return int Liczba nowo zaplanowanych akcji.
	 */
	public static function sweep() {
		$cutoff  = gmdate( 'Y-m-d H:i:s', time() - Settings::abandon_minutes() * MINUTE_IN_SECONDS );
		$planned = 0;
		foreach ( Repository::ids_due_for_abandonment( $cutoff, self::SWEEP_BATCH ) as $id ) {
			if ( ! self::has_pending( $id ) && self::schedule( $id, time() ) ) {
				++$planned;
			}
		}
		return $planned;
	}

	/* ------------------------------------------------------------------ */
	/* Sprawdzenie rekordu                                                 */
	/* ------------------------------------------------------------------ */

	/**
	 * Callback akcji Action Scheduler.
	 */
	public static function run_check( $id ) {
		self::process( absint( $id ) );
	}

	/**
	 * Sprawdza rekord i ewentualnie uznaje go za porzucony. Idempotentne: kolejne wywołania
	 * dla rekordu, który już nie jest `active`, nic nie zmieniają.
	 *
	 * @return string Wynik: abandoned, rescheduled, not_active, not_checkout, anonymized, no_consent,
	 *                order_paid, order_cancelled, order_pending, duplicate, conflict, error, missing.
	 */
	public static function process( $id ) {
		$row = Repository::get( $id );
		if ( null === $row ) {
			return 'missing';
		}
		$result = self::evaluate( $row );
		Repository::add_event( (int) $row['id'], 'abandon_check', array( 'result' => $result ) );
		return $result;
	}

	private static function evaluate( array $row ) {
		$id = (int) $row['id'];

		if ( Status::SOURCE_CHECKOUT !== $row['source'] ) {
			return 'not_checkout'; // Przypomnienia o zamówieniach pending to Etap 5.
		}
		if ( Status::ACTIVE !== $row['status'] ) {
			return 'not_active';
		}
		if ( null !== $row['anonymized_at'] ) {
			return 'anonymized';
		}
		if ( ! Repository::may_contact( $row ) || '' === (string) $row['email'] ) {
			return 'no_consent';
		}
		if ( Repository::is_notice( $row ) && Settings::consent_field_enabled() ) {
			return self::suppress( $id, 'consent_required' );
		}
		if ( Repository::is_notice( $row ) && Optouts::has( $row['email'] ) ) {
			return self::suppress( $id, 'opted_out' );
		}

		// Klient był aktywny po zaplanowaniu akcji: liczymy od nowa od ostatniej aktywności.
		$due = self::due_timestamp( $row );
		if ( $due > time() ) {
			self::schedule( $id, $due );
			return 'rescheduled';
		}

		$reason = self::order_reason( $row );
		if ( '' !== $reason ) {
			return self::suppress( $id, $reason );
		}

		if ( Repository::has_open_duplicate( $row['email'], $id, gmdate( 'Y-m-d H:i:s', time() - self::DUPLICATE_WINDOW ) ) ) {
			return self::suppress( $id, 'duplicate' );
		}

		$changed = Repository::update_status( $id, Status::ABANDONED, 'inactivity' );
		if ( is_wp_error( $changed ) ) {
			Logger::wp_error( 'abandon.status', $changed, array( 'record' => $id ) );
			return 'cart_helper_conflict' === $changed->get_error_code() ? 'conflict' : 'error';
		}
		/**
		 * Rekord uznany za porzucony. Etap 4 podepnie tu przygotowanie wiadomości.
		 *
		 * @param int $id ID rekordu.
		 */
		do_action( 'cart_helper_checkout_abandoned', $id );
		return 'abandoned';
	}

	private static function suppress( $id, $reason ) {
		$changed = Repository::update_status( $id, Status::SUPPRESSED, $reason );
		if ( is_wp_error( $changed ) ) {
			Logger::wp_error( 'abandon.suppress', $changed, array( 'record' => $id ) );
		} else {
			Repository::purge_if_resolved( $id, $reason ); // Klient kupił: rekord niepotrzebny.
		}
		return is_wp_error( $changed ) ? 'error' : $reason;
	}

	/**
	 * Czy klient złożył zamówienie z tego checkoutu (po powiązaniu) albo na ten e-mail po założeniu rekordu.
	 * Przez WC CRUD, więc działa z HPOS i bez. Szkic Blocks (`checkout-draft`) nie jest zamówieniem.
	 *
	 * @return string '', order_paid, order_cancelled albo order_pending.
	 */
	public static function order_reason( array $row ) {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return '';
		}
		if ( ! empty( $row['order_id'] ) ) {
			$order = wc_get_order( (int) $row['order_id'] );
			if ( $order && 'checkout-draft' !== $order->get_status() ) {
				return self::classify_order( $order );
			}
		}

		// WC (Blocks) dodaje `checkout-draft` do listy statusów, a szkic to jeszcze nie zamówienie.
		$statuses = array_values( array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft' ) ) );
		$orders   = wc_get_orders(
			array(
				'billing_email' => $row['email'],
				'status'        => $statuses,
				'date_created'  => '>=' . self::to_timestamp( $row['created_at'] ),
				'limit'         => 1,
				'orderby'       => 'date',
				'order'         => 'DESC',
				'return'        => 'objects',
			)
		);
		if ( $orders ) {
			return self::classify_order( reset( $orders ) );
		}
		return '';
	}

	private static function classify_order( \WC_Order $order ) {
		if ( $order->is_paid() ) {
			return 'order_paid';
		}
		if ( in_array( $order->get_status(), array( 'cancelled', 'failed', 'refunded', 'trash' ), true ) ) {
			return 'order_cancelled';
		}
		return 'order_pending';
	}

	/* ------------------------------------------------------------------ */
	/* Powrót klienta                                                      */
	/* ------------------------------------------------------------------ */

	/**
	 * Po zapisie ze zgodą (Capture): wznawia porzucony rekord i pilnuje, że jest zaplanowane sprawdzenie.
	 */
	public static function after_capture( $id ) {
		$row = Repository::get( $id );
		if ( null === $row || Status::SOURCE_CHECKOUT !== $row['source'] ) {
			return;
		}
		if ( in_array( $row['status'], array( Status::ABANDONED, Status::QUEUED ), true ) ) {
			Repository::update_status( (int) $row['id'], Status::ACTIVE, 'customer_returned' );
			$row['status'] = Status::ACTIVE;
		}
		if ( Status::ACTIVE === $row['status'] ) {
			self::schedule( (int) $row['id'] );
		}
	}

	/**
	 * Wejście klienta na checkout z porzuconym rekordem w sesji = powrót.
	 */
	public static function maybe_resume() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_order_received_page() || is_checkout_pay_page() ) {
			return;
		}
		try {
			$row = Capture::current_record();
			if ( $row && in_array( $row['status'], array( Status::ABANDONED, Status::QUEUED ), true ) ) {
				Repository::touch_activity( (int) $row['id'] );
				self::after_capture( (int) $row['id'] );
			}
		} catch ( \Throwable $e ) {
			Logger::exception( 'abandon.resume', $e ); // Powrót klienta nie może psuć strony checkoutu.
		}
	}

	/* ------------------------------------------------------------------ */
	/* Zamówienia                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Zamówienie utworzone z checkoutu (klasyczny: woocommerce_checkout_order_created,
	 * Blocks: woocommerce_store_api_checkout_order_processed). Wiąże rekord z zamówieniem.
	 * Rekordy aktywne, porzucone i w kolejce są wyciszane (opłatę obsłuży Etap 5);
	 * rekordy z już wysłanym przypomnieniem czekają na wynik płatności.
	 *
	 * @param \WC_Order $order Zamówienie.
	 */
	public static function on_order_created( $order ) {
		try {
			if ( ! $order instanceof \WC_Order || ! function_exists( 'WC' ) || ! WC()->session ) {
				return;
			}
			// Zgoda dotyczyła koszyka, który właśnie stał się zamówieniem.
			ConsentState::revoke( ConsentState::ENDED );
			// Czekamy na trwające przekazanie do poczty; nieudane czekanie nie zatrzymuje zakupu.
			ConsentState::wait_for_send( ConsentState::sid() );
			WC()->session->set( CaptureBlocks::SESSION_FP, null );
			$recovered = Settings::click_tracking() ? (int) WC()->session->get( Restore::SESSION_KEY ) : 0;
			if ( $recovered ) {
				// Koszyk odtworzony linkiem z wiadomości: zamówienie należy do rekordu, który wysłał link.
				$source = Repository::get( $recovered );
				if ( $source && in_array( $source['status'], array( Status::SENT, Status::CLICKED ), true ) && Repository::attach_order( $recovered, (int) $order->get_id() ) ) {
					Repository::add_event( $recovered, 'order_linked', array( 'detail' => 'recovery_link' ) );
					Messages::cancel_planned( $recovered, 'order_created' ); // Jest zamówienie: dalszych wiadomości o koszyku nie ma.
					Restore::confirm_click( $recovered ); // Zamówienie z tej przeglądarki: to nie był skaner.
				}
			}
			$row = Capture::current_record();
			if ( ! $row ) {
				return;
			}
			if ( ! Repository::attach_order( (int) $row['id'], (int) $order->get_id() ) ) {
				return;
			}
			Repository::add_event( (int) $row['id'], 'order_linked' );
			Messages::cancel_planned( (int) $row['id'], 'order_created' );
			if ( in_array( $row['status'], array( Status::ACTIVE, Status::ABANDONED, Status::QUEUED ), true ) ) {
				$changed = Repository::update_status( (int) $row['id'], Status::SUPPRESSED, 'order_created' );
				if ( ! is_wp_error( $changed ) ) {
					Repository::purge_if_resolved( (int) $row['id'], 'order_created' ); // Klient złożył zamówienie: koszyk niepotrzebny.
				}
			}
		} catch ( \Throwable $e ) {
			Logger::exception( 'abandon.order_created', $e ); // Składanie zamówienia nie może się wywrócić przez nasz kod.
		}
	}

	/**
	 * Opłacenie zamówienia powiązanego z rekordem, któremu wysłano przypomnienie = odzyskany koszyk.
	 */
	public static function on_order_status_changed( $order_id, $from, $to, $order = null ) {
		try {
			if ( ! in_array( $to, wc_get_is_paid_statuses(), true ) ) {
				return;
			}
			$row = Repository::get_by_order( Status::SOURCE_CHECKOUT, (int) $order_id );
			if ( $row && in_array( $row['status'], array( Status::SENT, Status::CLICKED ), true ) ) {
				Repository::update_status( (int) $row['id'], Status::RECOVERED, 'order_paid' );
			}
		} catch ( \Throwable $e ) {
			Logger::exception( 'abandon.order_paid', $e, array( 'order' => $order_id ) );
		}
	}

	/* ------------------------------------------------------------------ */

	private static function to_timestamp( $datetime_utc ) {
		return (int) strtotime( $datetime_utc . ' UTC' );
	}
}
