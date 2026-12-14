<?php
/**
 * Stan zgody: jeden na sesję WooCommerce i cykl koszyka, wspólny dla obu checkoutów i okna przy wyjściu.
 *
 * Zasady:
 * - zgodę udziela tylko kliknięcie zgłoszone przez nasz endpoint (`Capture::handle_request()`),
 * - numer odwołań (`cut`) rośnie przy każdym odznaczeniu, zmianie adresu, rezygnacji i końcu koszyka. Rośnie
 *   jednym zapytaniem w bazie, więc odwołanie nie potrzebuje blokady i nie da się go nadpisać,
 * - zgoda obowiązuje tylko, dopóki numer jest ten sam co przy jej udzieleniu,
 * - karta dostaje przed kliknięciem podpisaną wersję (`rev()`); po odwołaniu stara wersja nie przechodzi,
 * - wszystko leży w tabeli opcji i jest czytane prosto z bazy: sesję WooCommerce równoległe żądania
 *   nadpisują sobie nawzajem, a transienty mogą zniknąć z pamięci podręcznej.
 *
 * Wysyłka dzieje się w tle, bez sesji klienta, więc każdy zapisany koszyk ma powiązanie (`bind()`): która sesja
 * i przy którym numerze odwołań go zapisała. Poczta wychodzi tylko, gdy numer nadal jest ten sam (`permits()`).
 *
 * Przy niepewnej kolejności wolno zgubić przypomnienie, nie wolno wysłać bez zgody.
 *
 * @package CartHelper
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- własne tabele i znaczniki wtyczki; pamięć podręczna dałaby nieaktualny stan zgody i wysyłki.

final class ConsentState {

	const PREFIX      = 'cart_helper_cs_';
	const BIND_PREFIX = 'cart_helper_cb_';
	const PROBE       = 'cart_helper_probe';
	const SEND_WAIT   = 10; // Sekundy: tyle potwierdzenie wycofania czeka na trwające przekazanie do poczty.
	const KEEP_DAYS = 7;
	const REV_TTL   = 172800; // Sekundy: tyle żyje wersja wydana karcie (dłużej niż sesja WooCommerce).
	const OPS_KEPT  = 10;

	/** Znacznik w sesji WC: odwołania nie udało się zapisać, więc dotychczasowa zgoda nie obowiązuje. */
	const SESSION_FAILED = 'cart_helper_revoke_failed';

	/** Rodzaje odwołań. */
	const WITHDRAWN = 'w';
	const VOIDED    = 'v'; // Adres usunięty albo zmieniony.
	const DECLINED  = 'n'; // „Nie, dziękuję”.
	const ENDED     = 'e'; // Koszyk opróżniony albo zamówienie złożone.

	public static function sid() {
		return md5( (string) WC()->session->get_customer_id() );
	}

	private static function name( $what, $sid = '' ) {
		return self::PREFIX . $what . '_' . ( '' === $sid ? self::sid() : $sid );
	}

	/** @return string|null Wartość prosto z bazy, '' gdy jej nie ma, null przy błędzie odczytu. */
	private static function read( $what, $sid = '' ) {
		return self::read_option( self::name( $what, $sid ) );
	}

	/** @return string|null Jak `read()`. */
	private static function read_option( $name ) {
		global $wpdb;
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		if ( null === $value && '' !== (string) $wpdb->last_error ) {
			Logger::db( 'db.consent_read' );
			return null;
		}
		return (string) $value;
	}

	private static function write( $what, $value ) {
		return self::write_option( self::name( $what ), $value );
	}

	private static function write_option( $name, $value ) {
		global $wpdb;
		if ( false === $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' ) ON DUPLICATE KEY UPDATE option_value = VALUES( option_value )", $name, $value ) ) ) {
			Logger::db( 'db.consent_write' );
			return false;
		}
		return true;
	}

	/** @return array{0:int,1:string}|null Numer ostatniego odwołania i jego rodzaj; null przy błędzie odczytu. */
	private static function last( $sid = '' ) {
		$value = self::read( 'cut', $sid );
		if ( null === $value ) {
			return null;
		}
		$parts = explode( ':', $value );
		return array( (int) $parts[0], isset( $parts[1] ) ? $parts[1] : '' );
	}

	/** @return int|null Numer ostatniego odwołania (0 = nie było); null przy błędzie odczytu. */
	public static function cut() {
		$last = self::last();
		return null === $last ? null : $last[0];
	}

	/**
	 * Rodzaj odwołania, które przyszło po żądaniu o podanym czasie przyjścia (ms), albo ''.
	 * Przy błędzie odczytu `WITHDRAWN`: lepiej cofnąć zapis.
	 */
	public static function revoked_after( $arrived ) {
		$last = self::last();
		if ( null === $last ) {
			return self::WITHDRAWN;
		}
		return $last[0] > (int) $arrived ? $last[1] : '';
	}

	/**
	 * Odwołuje dotychczasową zgodę i unieważnia wersje wydane kartom. Numer to czas przyjścia żądania w
	 * milisekundach, zawsze wyższy od poprzedniego.
	 *
	 * @param string   $kind     Rodzaj odwołania.
	 * @param int|null $expected Tylko gdy ostatni numer nadal jest taki (null = zawsze).
	 * @return int|false Nowy numer; false = nie zapisano.
	 */
	public static function revoke( $kind, $expected = null, $sid = '' ) {
		global $wpdb;
		$own  = '' === $sid;
		$sid  = $own ? self::sid() : $sid;
		$name = self::name( 'cut', $sid );
		$now  = Capture::arrived_ms();
		if ( null === $expected ) {
			$done = $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' ) ON DUPLICATE KEY UPDATE option_value = CONCAT( GREATEST( CAST( SUBSTRING_INDEX( option_value, ':', 1 ) AS UNSIGNED ) + 1, %d ), ':', %s )", $name, $now . ':' . $kind, $now, $kind ) );
		} else {
			$next = max( (int) $expected + 1, $now );
			$done = 0 === (int) $expected
				? $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", $name, $next . ':' . $kind ) )
				: $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value LIKE %s", $next . ':' . $kind, $name, $wpdb->esc_like( (int) $expected . ':' ) . '%' ) );
			if ( false !== $done ) {
				return $done ? $next : false; // 0 wierszy = w międzyczasie przyszło inne odwołanie (to nie błąd).
			}
		}
		if ( false === $done ) {
			Logger::db( 'db.consent_revoke' );
			// Numeru nie da się zapisać: próbujemy odebrać wysyłce samo powiązanie koszyków tej sesji.
			if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value LIKE %s", $wpdb->esc_like( self::BIND_PREFIX ) . '%', $wpdb->esc_like( $sid . ':' ) . '%' ) ) ) {
				Logger::db( 'db.consent_unbind' );
			}
			if ( $own && WC()->session ) {
				WC()->session->set( self::SESSION_FAILED, 1 );
			}
			return false;
		}
		$last = self::last( $sid );
		return null === $last ? false : $last[0];
	}

	/* ------------------------------------------------------------------ */
	/* Powiązanie zapisanego koszyka ze zgodą i wysyłka                    */
	/* ------------------------------------------------------------------ */

	/** Zapisuje, że ten koszyk zapisała bieżąca sesja przy podanym numerze odwołań. */
	public static function bind( $record_id, $cut ) {
		return self::write_option( self::BIND_PREFIX . absint( $record_id ), self::sid() . ':' . (int) $cut );
	}

	public static function unbind( $record_id ) {
		global $wpdb;
		if ( false === $wpdb->delete( $wpdb->options, array( 'option_name' => self::BIND_PREFIX . absint( $record_id ) ) ) ) {
			Logger::db( 'db.consent_unbind' );
		}
	}

	/** @return string|null Sesja, która zapisała koszyk; '' = brak powiązania, null = błąd odczytu. */
	public static function bound_sid( $record_id ) {
		$value = self::read_option( self::BIND_PREFIX . absint( $record_id ) );
		if ( null === $value ) {
			return null;
		}
		$parts = explode( ':', $value );
		return 2 === count( $parts ) ? $parts[0] : '';
	}

	/**
	 * Czy od zapisania koszyka nie było odwołania (wycofanie, zmiana adresu, opróżnienie koszyka, zamówienie).
	 * Brak powiązania (także zapis sprzed aktualizacji) i błąd odczytu znaczą "nie".
	 */
	public static function permits( $record_id ) {
		$value = self::read_option( self::BIND_PREFIX . absint( $record_id ) );
		$parts = explode( ':', (string) $value );
		if ( null === $value || 2 !== count( $parts ) ) {
			return false;
		}
		$last = self::last( $parts[0] );
		return null !== $last && (int) $parts[1] === $last[0];
	}

	/**
	 * Czy tabela, w której leżą odwołania, przyjmuje zapisy. Gdy nie, odwołanie mogło przepaść mimo działających
	 * odczytów, więc nie wysyłamy.
	 */
	public static function writable() {
		return self::write_option( self::PROBE, (string) microtime( true ) );
	}

	private static function send_lock( $key ) {
		global $wpdb;
		return 'cart_helper_' . md5( $wpdb->prefix . 'send_' . $key );
	}

	/**
	 * Blokady trzymane od ostatniej kontroli do końca `wp_mail()`: dla sesji koszyka i dla adresu.
	 *
	 * @param string[] $keys Sesja i odcisk adresu.
	 * @return string[]|false Założone blokady albo false.
	 */
	public static function lock_send( array $keys ) {
		global $wpdb;
		$held = array();
		foreach ( array_filter( $keys ) as $key ) {
			$name = self::send_lock( $key );
			if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $name, 5 ) ) ) {
				self::unlock_send( $held );
				return false;
			}
			$held[] = $name;
		}
		return $held;
	}

	public static function unlock_send( array $held ) {
		global $wpdb;
		foreach ( $held as $name ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) );
		}
	}

	/**
	 * Wołać PO zapisaniu odwołania albo rezygnacji, przed potwierdzeniem jej klientowi. Czeka, aż skończy się
	 * przekazywanie do poczty, które mogło ruszyć wcześniej; następne zobaczy już odwołanie.
	 *
	 * @param string $key Sesja albo odcisk adresu.
	 * @return bool false = nie można potwierdzić (wysyłka nadal trwa albo błąd bazy).
	 */
	public static function wait_for_send( $key ) {
		global $wpdb;
		$name = self::send_lock( $key );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $name, self::SEND_WAIT ) ) ) {
			Logger::warning( 'mail.revoke_wait', 'a withdrawal could not be confirmed: a message was still being handed to the mail transport' );
			return false;
		}
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) );
		return true;
	}

	/**
	 * Przed usunięciem danych: unieważnia zgodę każdej sesji, która podała ten adres albo zapisała te koszyki,
	 * żeby otwarta kasa nie odtworzyła rekordu bez nowego kliknięcia.
	 *
	 * @param string $email      Adres ('' = tylko według koszyków).
	 * @param int[]  $record_ids Usuwane rekordy.
	 * @return bool Czy wszystko udało się zapisać.
	 */
	public static function forget( $email, array $record_ids ) {
		global $wpdb;
		$ok   = true;
		$sids = array();
		foreach ( $record_ids as $id ) {
			$sid = self::bound_sid( $id );
			if ( null === $sid ) {
				$ok = false;
			} elseif ( '' !== $sid ) {
				$sids[ $sid ] = true;
			}
		}
		$hash = '' === (string) $email ? '' : Optouts::cart_hash( $email );
		if ( '' !== $hash ) {
			$prefix = self::PREFIX . 'state_';
			$names  = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value LIKE %s", $wpdb->esc_like( $prefix ) . '%', '%' . $wpdb->esc_like( '"email":"' . $hash . '"' ) . '%' ) );
			if ( '' !== (string) $wpdb->last_error ) {
				$ok = false;
			}
			foreach ( (array) $names as $name ) {
				$sids[ substr( $name, strlen( $prefix ) ) ] = true;
			}
		}
		foreach ( array_keys( $sids ) as $sid ) {
			$sid = (string) $sid;
			if ( false === self::revoke( self::VOIDED, null, $sid ) || false === $wpdb->delete( $wpdb->options, array( 'option_name' => self::name( 'state', $sid ) ) ) ) {
				$ok = false;
			}
		}
		// Usunięcia nie potwierdzamy, dopóki trwa przekazywanie wiadomości z tymi danymi.
		$keys = array_map( 'strval', array_keys( $sids ) );
		if ( '' !== $hash ) {
			$keys[] = $hash;
		}
		foreach ( $keys as $key ) {
			if ( ! self::wait_for_send( $key ) ) {
				$ok = false;
			}
		}
		return $ok;
	}

	/**
	 * Obowiązująca zgoda tej sesji.
	 *
	 * @return array{cut:int,email:string,op:string,src:string,text:array|false,at:int}|null
	 */
	public static function granted() {
		if ( ! function_exists( 'WC' ) || ! WC()->session || WC()->session->get( self::SESSION_FAILED ) ) {
			return null;
		}
		$value = self::read( 'state' );
		$cut   = self::cut();
		if ( ! $value || null === $cut ) {
			return null;
		}
		$state = json_decode( substr( $value, strpos( $value, ':' ) + 1 ), true );
		if ( ! is_array( $state ) || ! isset( $state['cut'], $state['email'], $state['op'], $state['src'], $state['at'] ) ) {
			return null;
		}
		return (int) $state['cut'] === $cut ? $state : null;
	}

	/**
	 * Zapisuje udzieloną zgodę. Wołać pod blokadą z `Capture::in_order()`.
	 *
	 * @param array $state cut (numer sprawdzony razem z wersją karty), email (odcisk), op, src, text, at.
	 * @return bool
	 */
	public static function grant( array $state ) {
		if ( ! self::write( 'state', (int) $state['at'] . ':' . wp_json_encode( $state ) ) ) {
			return false;
		}
		if ( WC()->session->get( self::SESSION_FAILED ) ) {
			WC()->session->set( self::SESSION_FAILED, null );
		}
		return true;
	}

	/** Czy ta sesja kiedykolwiek miała odwołanie albo zgodę (potrzebne przy zapisach sprzed aktualizacji). */
	public static function known() {
		return '' !== (string) self::read( 'cut' ) || '' !== (string) self::read( 'state' );
	}

	/** Czy operacja o tym identyfikatorze została już wykonana (ponowienie nie wykonuje jej drugi raz). */
	public static function op_done( $op ) {
		$value = self::read( 'ops' );
		return '' !== $op && $value && in_array( $op, explode( ',', substr( $value, strpos( $value, ':' ) + 1 ) ), true );
	}

	public static function remember_op( $op ) {
		if ( '' === $op ) {
			return;
		}
		$value = (string) self::read( 'ops' );
		$ops   = '' === $value ? array() : explode( ',', substr( $value, strpos( $value, ':' ) + 1 ) );
		array_unshift( $ops, $op );
		self::write( 'ops', Capture::arrived_ms() . ':' . implode( ',', array_slice( array_unique( $ops ), 0, self::OPS_KEPT ) ) );
	}

	/**
	 * Wersja stanu zgody dla karty: kiedy serwer ją wydał i który był wtedy numer odwołania. Karta ma ją przed
	 * kliknięciem i odsyła ze zgłoszeniem, więc czas dostarczenia żądania nie ma znaczenia, a zegar
	 * przeglądarki nie jest używany. Podpis wiąże ją z sesją.
	 *
	 * @return string wydana(ms)-numer-podpis albo '' (błąd odczytu, brak sesji).
	 */
	public static function rev() {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return '';
		}
		$cut = self::cut();
		if ( null === $cut ) {
			return '';
		}
		$state = Capture::arrived_ms() . '-' . $cut;
		return $state . '-' . self::signature( $state );
	}

	/**
	 * Rezygnacji z linku tu nie sprawdzamy: odpowiedź nie może zdradzać, czy adres kiedyś zrezygnował.
	 *
	 * @param string $rev Wersja z karty.
	 * @return array{0:int,1:int}|null Numer odwołania i czas wydania wersji (ms); null = nieaktualna.
	 */
	public static function check_rev( $rev ) {
		$parts = explode( '-', (string) $rev );
		if ( 3 !== count( $parts ) || ! hash_equals( self::signature( $parts[0] . '-' . $parts[1] ), $parts[2] ) ) {
			return null;
		}
		$cut = self::cut();
		if ( null === $cut || (int) $parts[1] !== $cut || (int) $parts[0] < Capture::arrived_ms() - self::REV_TTL * 1000 ) {
			return null;
		}
		return array( $cut, (int) $parts[0] );
	}

	private static function signature( $state ) {
		return substr( hash_hmac( 'sha256', 'cart_helper_rev|' . WC()->session->get_customer_id() . '|' . $state, wp_salt( 'nonce' ) ), 0, 32 );
	}

	/**
	 * Usuwa stany sesji starsze niż `KEEP_DAYS` dni (codzienne czyszczenie). Numer odwołań sesji, z którą powiązany
	 * jest jakiś koszyk, zostaje: bez niego powiązanie "nigdy nie odwołane" zaczęłoby znów pasować.
	 */
	public static function purge() {
		global $wpdb;
		$before = ( time() - self::KEEP_DAYS * DAY_IN_SECONDS ) * 1000;
		if ( false === $wpdb->query( $wpdb->prepare( "DELETE o FROM {$wpdb->options} o LEFT JOIN ( SELECT SUBSTRING_INDEX( option_value, ':', 1 ) AS sid FROM {$wpdb->options} WHERE option_name LIKE %s ) b ON o.option_name = CONCAT( %s, b.sid ) WHERE o.option_name LIKE %s AND CAST( SUBSTRING_INDEX( o.option_value, ':', 1 ) AS UNSIGNED ) < %d AND b.sid IS NULL", $wpdb->esc_like( self::BIND_PREFIX ) . '%', self::PREFIX . 'cut_', $wpdb->esc_like( self::PREFIX ) . '%', $before ) ) ) {
			Logger::db( 'db.consent_purge' );
		}
	}
}
