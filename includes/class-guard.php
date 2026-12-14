<?php
/**
 * Bezpieczniki wysyłki.
 *
 * 1. Blokada kopii sklepu (staging, klon, Local): wtyczka zapamiętuje adres sklepu przy aktywacji. Gdy baza
 *    trafi na inny adres albo środowisko nie jest produkcyjne (`wp_get_environment_type()`), wysyłka staje,
 *    żeby kopia z prawdziwymi rekordami nie wysłała klientom maili po raz drugi.
 * 2. Limit globalny: maksymalnie X wiadomości na godzinę dla całego sklepu (Ustawienia). Po przekroczeniu
 *    wysyłka tej godziny staje, a w panelu zostaje alert. Rekordy czekają i wychodzą w następnej godzinie.
 * 3. Pieczątka czasu formularza: zapis e-maila przez AJAX wymaga pieczątki z czasu wyrenderowania strony,
 *    minimalnego czasu wypełnienia i nie starszej niż `STAMP_MAX_AGE`. Razem z polem-pułapką (honeypot)
 *    odsiewa proste boty.
 * 4. Limit nowych zapisów: najwyżej X nowych koszyków z adresem na godzinę dla całego sklepu (Ustawienia),
 *    bo limit żądań na sesję nie zatrzyma bota, który co chwilę zaczyna nową sesję.
 * 5. Limit na adres: jeden adres dostaje najwyżej `ADDRESS_LIMIT` wiadomości o koszyku w ciągu
 *    `ADDRESS_WINDOW`, także gdy ktoś (bot albo żartowniś) wpisuje cudzy adres w kółko.
 *
 * @package CartHelper
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

final class Guard {

	const OPTION_HOME   = 'cart_helper_home_hash';
	const OPTION_WINDOW = 'cart_helper_send_window';
	const OPTION_ALERT  = 'cart_helper_limit_alert';
	const ACTION_ACCEPT = 'cart_helper_accept_site';

	/** Typ środowiska, które administrator świadomie uznał za produkcję (przycisk w panelu). */
	const OPTION_ENV_OK     = 'cart_helper_env_accepted';
	const ACTION_ACCEPT_ENV = 'cart_helper_accept_env';

	/** Minimalny czas (sekundy) od wyrenderowania strony do zapisu e-maila z formularza. */
	const MIN_FILL_SECONDS = 2;

	/** Maksymalny wiek pieczątki (7 dni). Celowo długi: strona może pochodzić z pamięci podręcznej. */
	const STAMP_MAX_AGE = 604800;

	const OPTION_CAPTURE_WINDOW = 'cart_helper_capture_window';
	const OPTION_CAPTURE_ALERT  = 'cart_helper_capture_alert';

	const ADDRESS_LIMIT  = 2;      // Wiadomości o koszyku na jeden adres...
	const ADDRESS_WINDOW = 604800; // ...w ciągu 7 dni.

	public static function init() {
		if ( is_admin() ) {
			add_action( 'admin_notices', array( __CLASS__, 'render_notices' ) );
			add_action( 'admin_post_' . self::ACTION_ACCEPT, array( __CLASS__, 'handle_accept' ) );
			add_action( 'admin_post_' . self::ACTION_ACCEPT_ENV, array( __CLASS__, 'handle_accept_env' ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* 1. Blokada kopii sklepu                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Odcisk adresu sklepu bez schematu (zmiana http na https nie jest przeprowadzką).
	 */
	public static function current_hash() {
		$home = strtolower( (string) preg_replace( '#^https?://#i', '', untrailingslashit( home_url() ) ) );
		return md5( $home );
	}

	/**
	 * Zapamiętuje adres sklepu, jeśli jeszcze go nie ma (aktywacja albo pierwsze wejście do panelu po aktualizacji).
	 */
	public static function remember() {
		if ( '' === (string) get_option( self::OPTION_HOME, '' ) ) {
			update_option( self::OPTION_HOME, self::current_hash(), false );
		}
	}

	/**
	 * Każdy powód blokady jest oceniany osobno: odblokowanie jednego (np. środowiska) nie wyłącza drugiego.
	 *
	 * @return string '' (wysyłka dozwolona), 'environment' (środowisko inne niż produkcja) albo 'moved' (inny adres sklepu).
	 */
	public static function blocked_reason() {
		if ( defined( 'CART_HELPER_ALLOW_SENDING' ) && CART_HELPER_ALLOW_SENDING ) {
			return '';
		}
		$stored = (string) get_option( self::OPTION_HOME, '' );
		$active = array(
			'environment' => 'production' !== wp_get_environment_type() && wp_get_environment_type() !== (string) get_option( self::OPTION_ENV_OK, '' ),
			'moved'       => '' !== $stored && ! hash_equals( $stored, self::current_hash() ),
		);
		foreach ( $active as $reason => $is_active ) {
			/**
			 * Pozwala świadomie odblokować wysyłkę (np. środowisko oznaczone jako staging, a wysyłka ma działać).
			 *
			 * @param bool   $allowed Czy wysyłka ma być dozwolona mimo blokady.
			 * @param string $reason  environment albo moved.
			 */
			if ( $is_active && ! apply_filters( 'cart_helper_sending_allowed', false, $reason ) ) {
				return $reason;
			}
		}
		return '';
	}

	public static function sending_blocked() {
		return '' !== self::blocked_reason();
	}

	/**
	 * Komunikat o blokadzie (panel, Status) albo pusty ciąg.
	 */
	public static function blocked_text() {
		switch ( self::blocked_reason() ) {
			case 'moved':
				return __( 'Sending paused: this database is used at a different address than the one where the plugin was enabled (it looks like a copy of the site). This way the copy will not send customers emails a second time.', 'cart-helper' );
			case 'environment':
				return __( 'Sending paused: this environment is not marked as production (WP_ENVIRONMENT_TYPE).', 'cart-helper' );
		}
		return '';
	}

	/**
	 * Potwierdzenie, że to ten sam sklep pod nowym adresem (np. zmiana domeny).
	 */
	public static function accept_current_site() {
		update_option( self::OPTION_HOME, self::current_hash(), false );
		self::resume_queue();
	}

	/**
	 * Świadome uznanie obecnego środowiska za produkcję. Zapamiętuje typ środowiska, więc jego zmiana
	 * (np. staging na development) znów wstrzymuje wysyłkę.
	 */
	public static function accept_current_environment() {
		update_option( self::OPTION_ENV_OK, wp_get_environment_type(), false );
		self::resume_queue();
	}

	/**
	 * Po zdjęciu blokady planuje od nowa wiadomości, których zadanie trafiło na blokadę.
	 */
	private static function resume_queue() {
		try {
			Mailer::requeue_waiting();
		} catch ( \Throwable $e ) {
			Logger::exception( 'mail.requeue', $e ); // Nadrobi to cykliczne zadanie co 15 minut.
		}
	}

	public static function handle_accept_env() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'cart-helper' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION_ACCEPT_ENV );
		self::accept_current_environment();
		wp_safe_redirect( add_query_arg( array( 'page' => Plugin::MENU_SLUG ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function handle_accept() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'cart-helper' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION_ACCEPT );
		self::accept_current_site();
		wp_safe_redirect( add_query_arg( array( 'page' => Plugin::MENU_SLUG ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* 2. Limit globalny                                                   */
	/* ------------------------------------------------------------------ */

	/**
	 * Rezerwuje jedno miejsce w limicie bieżącej godziny (UTC). Licznik jest atomowy (`Repository::counter_take()`),
	 * więc równoległe zadania nie przekroczą limitu.
	 *
	 * @return bool false, gdy limit został osiągnięty (wtedy zapisuje alert) albo baza nie przyjęła zapisu.
	 */
	public static function reserve_send() {
		$limit = Settings::hourly_limit();
		$taken = Repository::counter_take( self::OPTION_WINDOW, gmdate( 'YmdH' ), $limit );
		if ( false === $taken ) {
			update_option( self::OPTION_ALERT, array( 'at' => time(), 'limit' => $limit ), false );
			Logger::warning( 'mail.hourly_limit', sprintf( 'hourly limit of %d messages reached, waiting messages move to the next hour', $limit ) );
		}
		return true === $taken; // Błąd bazy (null): bez pewności co do limitu nie wysyłamy, rekord czeka.
	}

	/**
	 * Początek następnej godziny UTC plus minuta zapasu (kiedy czekające rekordy mogą spróbować ponownie).
	 */
	public static function next_window_ts() {
		return ( (int) floor( time() / HOUR_IN_SECONDS ) + 1 ) * HOUR_IN_SECONDS + 60;
	}

	/**
	 * Alert o przekroczonym limicie z ostatnich 24 godzin albo null.
	 *
	 * @return array{at:int,limit:int}|null
	 */
	public static function limit_alert() {
		return self::read_alert( self::OPTION_ALERT );
	}

	private static function read_alert( $option ) {
		$alert = get_option( $option, null );
		if ( ! is_array( $alert ) || empty( $alert['at'] ) || ( time() - (int) $alert['at'] ) > DAY_IN_SECONDS ) {
			return null;
		}
		return array( 'at' => (int) $alert['at'], 'limit' => isset( $alert['limit'] ) ? (int) $alert['limit'] : 0 );
	}

	public static function limit_alert_text() {
		$alert = self::limit_alert();
		if ( ! $alert ) {
			return '';
		}
		return sprintf(
			/* translators: 1: time of the alert, 2: limit per hour */
			__( 'The limit of %2$d messages per hour has been reached (%1$s). Sending for this hour has stopped, and waiting messages will go out in the next hour. If this is not high traffic, check the saved email addresses: they may come from a bot.', 'cart-helper' ),
			get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $alert['at'] ), Dashboard::datetime_format() ),
			$alert['limit']
		);
	}

	/* ------------------------------------------------------------------ */
	/* 4. Limit nowych zapisów                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Rezerwuje miejsce na nowy zapis koszyka z adresem w bieżącej godzinie (UTC).
	 *
	 * @return bool false, gdy limit został osiągnięty (wtedy zapisuje alert) albo baza nie przyjęła zapisu.
	 */
	public static function reserve_capture() {
		$limit = Settings::capture_limit();
		$taken = Repository::counter_take( self::OPTION_CAPTURE_WINDOW, gmdate( 'YmdH' ), $limit );
		if ( false === $taken ) {
			update_option( self::OPTION_CAPTURE_ALERT, array( 'at' => time(), 'limit' => $limit ), false );
			Logger::warning( 'capture.hourly_limit', sprintf( 'hourly limit of %d new saved carts reached, further new carts are not saved until the next hour', $limit ) );
		}
		return true === $taken;
	}

	/**
	 * @return array{at:int,limit:int}|null Alert o limicie nowych zapisów z ostatnich 24 godzin.
	 */
	public static function capture_alert() {
		return self::read_alert( self::OPTION_CAPTURE_ALERT );
	}

	public static function capture_alert_text() {
		$alert = self::capture_alert();
		if ( ! $alert ) {
			return '';
		}
		return sprintf(
			/* translators: 1: time of the alert, 2: limit per hour */
			__( 'The limit of %2$d new saved carts per hour has been reached (%1$s). Further new carts were not saved until the end of that hour. If this is not high traffic, a bot may be filling in email addresses. If it is real traffic, raise the limit in Settings.', 'cart-helper' ),
			get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $alert['at'] ), Dashboard::datetime_format() ),
			$alert['limit']
		);
	}

	/* ------------------------------------------------------------------ */
	/* 5. Limit na adres                                                   */
	/* ------------------------------------------------------------------ */

	/**
	 * Nazwa transientu: odcisk adresu z solą witryny, nigdy sam adres.
	 */
	private static function address_key( $email ) {
		return 'cart_helper_addr_' . substr( hash_hmac( 'sha256', 'cart_helper_addr|' . strtolower( trim( (string) $email ) ), wp_salt( 'auth' ) ), 0, 32 );
	}

	/**
	 * @return int[] Czasy wiadomości wysłanych na ten adres w bieżącym oknie.
	 */
	private static function address_history( $email ) {
		$times = get_transient( self::address_key( $email ) );
		$since = time() - self::ADDRESS_WINDOW;
		return array_values(
			array_filter(
				is_array( $times ) ? array_map( 'intval', $times ) : array(),
				static function ( $t ) use ( $since ) {
					return $t > $since;
				}
			)
		);
	}

	/**
	 * Czy na ten adres wolno wysłać kolejną wiadomość o koszyku. Historia przeżywa rezygnację i usunięcie
	 * rekordu, więc wpisanie tego samego adresu od nowa nie omija limitu.
	 */
	public static function address_allowed( $email ) {
		/**
		 * Ile wiadomości o koszyku może dostać jeden adres w ciągu 7 dni.
		 *
		 * @param int $limit Domyślnie 2.
		 */
		$limit = (int) apply_filters( 'cart_helper_address_limit', self::ADDRESS_LIMIT );
		return count( self::address_history( $email ) ) < max( 1, $limit );
	}

	public static function note_address( $email ) {
		$times   = self::address_history( $email );
		$times[] = time();
		set_transient( self::address_key( $email ), $times, self::ADDRESS_WINDOW );
	}

	/** Usuwa historię adresu (narzędzie usuwania danych osobowych WordPressa). */
	public static function forget_address( $email ) {
		delete_transient( self::address_key( $email ) );
	}

	/* ------------------------------------------------------------------ */
	/* Powiadomienia w panelu                                              */
	/* ------------------------------------------------------------------ */

	public static function render_notices() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- tylko wyświetlanie.
		if ( 0 !== strpos( $page, 'cart-helper' ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$text = self::blocked_text();
		if ( '' !== $text ) {
			echo '<div class="notice notice-error"><p><strong>' . esc_html( $text ) . '</strong></p>';
			if ( 'moved' === self::blocked_reason() ) {
				echo '<p><a class="button button-primary" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION_ACCEPT ), self::ACTION_ACCEPT ) ) . '">' . esc_html__( 'This is the same site, resume sending', 'cart-helper' ) . '</a></p>';
			} else {
				echo '<p><a class="button button-primary" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION_ACCEPT_ENV ), self::ACTION_ACCEPT_ENV ) ) . '">' . esc_html__( 'This is production, resume sending', 'cart-helper' ) . '</a></p>';
				echo '<p>' . esc_html__( 'You can also set WP_ENVIRONMENT_TYPE to production or add this to wp-config.php: define( \'CART_HELPER_ALLOW_SENDING\', true );', 'cart-helper' ) . '</p>';
			}
			echo '</div>';
		}
		foreach ( array_filter( array( self::limit_alert_text(), self::capture_alert_text() ) ) as $alert ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( $alert ) . '</p></div>';
		}
	}

	/* ------------------------------------------------------------------ */
	/* 3. Pieczątka czasu formularza                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * Podpisany znacznik czasu wyrenderowania strony. Nie zależy od sesji, więc przeżyje pamięć podręczną strony.
	 * Ważna `STAMP_MAX_AGE` (długo, bo strona z pamięci podręcznej może być stara). To tylko proste sito: odsiewa boty,
	 * które wysyłają formularz natychmiast albo bez wczytania strony, nie zastępuje podwójnego potwierdzenia adresu.
	 */
	public static function stamp() {
		$time = time();
		return $time . '.' . substr( hash_hmac( 'sha256', 'cart_helper_stamp|' . $time, wp_salt( 'nonce' ) ), 0, 24 );
	}

	/**
	 * @param string $stamp Pieczątka odesłana przez przeglądarkę.
	 * @return string ok, bad (brak albo zła), fast (formularz wypełniony szybciej niż człowiek) lub expired (za stara).
	 */
	public static function check_stamp( $stamp ) {
		$stamp = (string) $stamp;
		if ( ! preg_match( '/^(\d{9,11})\.([a-f0-9]{24})$/', $stamp, $m ) ) {
			return 'bad';
		}
		$expected = substr( hash_hmac( 'sha256', 'cart_helper_stamp|' . $m[1], wp_salt( 'nonce' ) ), 0, 24 );
		if ( ! hash_equals( $expected, $m[2] ) ) {
			return 'bad';
		}
		$age = time() - (int) $m[1];
		if ( $age > self::STAMP_MAX_AGE ) {
			return 'expired';
		}
		return $age >= self::MIN_FILL_SECONDS ? 'ok' : 'fast';
	}
}
