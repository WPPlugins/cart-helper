<?php
/**
 * Widoczność błędów: log WooCommerce (źródło `cart-helper`) i licznik błędów.
 *
 * Każdy wpis trafia w dwa miejsca:
 * - do logu WooCommerce (WooCommerce -> Status -> Logi, źródło `cart-helper`),
 * - do opcji `cart_helper_error_log`: liczniki dzienne i 20 ostatnich wpisów (dla ekranu Status i raportu
 *   diagnostycznego; działa także, gdy logowanie w WooCommerce jest wyłączone).
 *
 * Zasady:
 * - każdy komunikat przechodzi przez `redact()`: bez adresów e-mail, tokenów, kluczy zamówień, parametrów
 *   z adresów, numerów telefonów i adresów IP. To sito po wzorcach, więc nie obiecuje usunięcia np. nazwiska
 *   z komunikatu obcej wtyczki,
 * - z kontekstu zapisujemy tylko numery rekordu, zamówienia i zadania,
 * - nie zapisujemy zapytań SQL (`$wpdb->last_query` zawiera dane klientów),
 * - zapis błędu nigdy nie może wywrócić sklepu, więc cała klasa łapie własne wyjątki,
 * - ten sam błąd powtarzany w kółko trafia do logu WooCommerce najwyżej raz na minutę (licznik liczy każdy).
 *
 * @package CartHelper
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

final class Logger {

	const SOURCE      = 'cart-helper';
	const OPTION      = 'cart_helper_error_log';
	const MAX_ENTRIES = 20;
	const KEEP_DAYS   = 30;
	const THROTTLE    = 60;  // Sekundy.
	const MAX_LENGTH  = 400; // Znaki komunikatu.

	const ERROR   = 'error';
	const WARNING = 'warning';

	public static function init() {
		// Zadania wtyczki przerwane wyjątkiem, błędem krytycznym albo przekroczeniem czasu.
		add_action( 'action_scheduler_failed_execution', array( __CLASS__, 'on_action_exception' ), 10, 2 );
		add_action( 'action_scheduler_unexpected_shutdown', array( __CLASS__, 'on_action_shutdown' ), 10, 2 );
		add_action( 'action_scheduler_failed_action', array( __CLASS__, 'on_action_timeout' ), 10, 2 );
	}

	/**
	 * Błąd (liczony w liczniku w Statusie).
	 *
	 * @param string $code    Krótki kod miejsca, np. `mail.failed`.
	 * @param string $message Komunikat techniczny po angielsku (przejdzie przez `redact()`).
	 * @param array  $ref     Numery: record, order, action.
	 */
	public static function error( $code, $message = '', array $ref = array() ) {
		self::write( self::ERROR, $code, $message, $ref );
	}

	/**
	 * Ostrzeżenie: widoczne w logu i na liście, ale nie podbija licznika błędów.
	 */
	public static function warning( $code, $message = '', array $ref = array() ) {
		self::write( self::WARNING, $code, $message, $ref );
	}

	/**
	 * Złapany wyjątek: klasa, komunikat, plik i linia (bez śladu stosu, bo zawiera argumenty funkcji).
	 */
	public static function exception( $code, \Throwable $e, array $ref = array() ) {
		self::error( $code, get_class( $e ) . ': ' . $e->getMessage() . ' @ ' . self::short_path( $e->getFile() ) . ':' . $e->getLine(), $ref );
	}

	/**
	 * `WP_Error` zwrócony przez repozytorium. Pomija `cart_helper_db` (zapisany już w miejscu powstania,
	 * razem z komunikatem bazy) i `cart_helper_conflict` (dwa procesy naraz to normalna sytuacja).
	 */
	public static function wp_error( $code, \WP_Error $error, array $ref = array() ) {
		if ( in_array( $error->get_error_code(), array( 'cart_helper_db', 'cart_helper_conflict' ), true ) ) {
			return;
		}
		self::error( $code, $error->get_error_code() . ': ' . $error->get_error_message(), $ref );
	}

	/**
	 * Nieudany zapis do bazy. Wołaj od razu po zapytaniu, zanim następne wyczyści `$wpdb->last_error`.
	 */
	public static function db( $code, array $ref = array() ) {
		global $wpdb;
		$message = isset( $wpdb->last_error ) ? (string) $wpdb->last_error : '';
		self::error( $code, '' !== $message ? $message : 'database write failed (no error message from the database)', $ref );
	}

	/* ------------------------------------------------------------------ */
	/* Action Scheduler                                                    */
	/* ------------------------------------------------------------------ */

	public static function on_action_exception( $action_id, $exception = null ) {
		$hook = self::own_hook( $action_id );
		if ( '' === $hook || ! $exception instanceof \Throwable ) {
			return;
		}
		self::exception( 'task.exception.' . $hook, $exception, array( 'action' => $action_id ) );
	}

	public static function on_action_shutdown( $action_id, $error = array() ) {
		$hook = self::own_hook( $action_id );
		if ( '' === $hook ) {
			return;
		}
		// Komunikat błędu krytycznego PHP ma po pierwszej linii ślad stosu z argumentami: bierzemy tylko pierwszą.
		$message = isset( $error['message'] ) ? strtok( (string) $error['message'], "\n" ) : 'unknown fatal error';
		$file    = isset( $error['file'] ) ? self::short_path( $error['file'] ) . ':' . ( isset( $error['line'] ) ? (int) $error['line'] : 0 ) : '';
		self::error( 'task.fatal.' . $hook, trim( $message . ' @ ' . $file ), array( 'action' => $action_id ) );
	}

	public static function on_action_timeout( $action_id, $timeout = 0 ) {
		$hook = self::own_hook( $action_id );
		if ( '' === $hook ) {
			return;
		}
		self::error( 'task.timeout.' . $hook, sprintf( 'background task did not finish within %d s', (int) $timeout ), array( 'action' => $action_id ) );
	}

	/**
	 * @return string Nazwa haka, jeśli zadanie należy do tej wtyczki, inaczej ''.
	 */
	private static function own_hook( $action_id ) {
		try {
			if ( ! class_exists( '\ActionScheduler' ) ) {
				return '';
			}
			$hook = (string) \ActionScheduler::store()->fetch_action( $action_id )->get_hook();
			return 0 === strpos( $hook, 'cart_helper_' ) ? $hook : '';
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/* ------------------------------------------------------------------ */
	/* Usuwanie danych z komunikatów                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * Usuwa z tekstu to, czego nie wolno zapisać w logu. Wynik jest jedną linią do `MAX_LENGTH` znaków.
	 *
	 * @param string $text Dowolny komunikat.
	 * @return string
	 */
	public static function redact( $text ) {
		$text  = trim( (string) preg_replace( '/\s+/', ' ', (string) $text ) );
		$rules = array(
			// Wartości z komunikatów bazy (np. "Duplicate entry 'X' for key"): mogą być dowolnymi danymi klienta.
			"/(Duplicate entry|Incorrect [a-z]+ value:)\s*'.*?'(?=\s+(?:for|at)\b)/i" => "$1 '[value]'",
			// Parametry adresów (tokeny linków, klucze zamówień).
			'~(https?://[^\s?"\'<>]*)\?[^\s"\'<>]*~i'                                => '$1?[query]',
			'/\b(cart-helper-(?:restore|optout|pay)|key|token|nonce|password|pass|secret|apikey|api_key)=[^\s&"\'<>]+/i' => '$1=[removed]',
			// Adresy e-mail, także zakodowane w adresie (%40).
			'/[^\s<>"\'(),;:\[\]=\/]+(?:@|%40)[^\s<>"\'(),;:\[\]=\/]+/i'             => '[email]',
			'/\bwc_order_[A-Za-z0-9]+/'                                              => '[order_key]',
			// Tokeny i skróty: długie ciągi szesnastkowe oraz długie losowe ciągi z cyframi i literami.
			'/\b[a-f0-9]{24,}\b/i'                                                   => '[secret]',
			'/\b(?=[A-Za-z0-9+_\-]*\d)(?=[A-Za-z0-9+_\-]*[A-Za-z])[A-Za-z0-9+_\-]{40,}={0,2}/' => '[secret]',
			// Adresy IP i numery telefonów.
			'/\b(?:\d{1,3}\.){3}\d{1,3}\b/'                                          => '[ip]',
			'/(?<![\w.\-])(?:\+\d{2}[ \-]?)?(?:\d{9,}|\d{3}[ \-]\d{3}[ \-]\d{3})(?![\w.\-])/' => '[number]',
		);
		$text = self::redact_ipv6( $text );
		foreach ( $rules as $pattern => $replacement ) {
			$result = preg_replace( $pattern, $replacement, $text );
			if ( null === $result ) {
				return '[message removed]'; // Błąd wyrażenia regularnego: lepiej nic niż niewyczyszczony tekst.
			}
			$text = $result;
		}
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, self::MAX_LENGTH ) : substr( $text, 0, self::MAX_LENGTH );
	}

	/**
	 * Adresy IPv6. Wzorzec tylko wskazuje kandydatów, a rozstrzyga `filter_var`, żeby nie ruszać godzin
	 * ani zapisów typu `Klasa::metoda`. Adres bez żadnej cyfry maskujemy, gdy ma co najmniej trzy grupy
	 * albo zaczyna się od `fc`-`ff` (adresy lokalne i multicast): `Klasa::metoda` ma najwyżej dwie.
	 */
	private static function redact_ipv6( $text ) {
		$result = preg_replace_callback(
			'/(?<![\w:.])(?:[0-9a-f]{0,4}:){2,7}(?:(?:\d{1,3}\.){3}\d{1,3}|[0-9a-f]{0,4})(?:%[a-z0-9]+)?(?!\w)/i',
			static function ( $m ) {
				$tail    = ':' === substr( $m[0], -1 ) && '::' !== substr( $m[0], -2 ) ? ':' : ''; // Dwukropek kończący fragment zdania.
				$address = $tail ? substr( $m[0], 0, -1 ) : $m[0];
				$address = (string) strtok( $address, '%' );
				$looks = preg_match( '/\d|^f[c-f][a-f]{2}:/i', $address ) || count( array_filter( explode( ':', $address ), 'strlen' ) ) >= 3;
				return $looks && filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? '[ip]' . $tail : $m[0];
			},
			(string) $text
		);
		return null === $result ? '[message removed]' : $result;
	}

	/**
	 * Ścieżka względem wp-content albo katalogu WordPressa (pełna ścieżka potrafi zdradzać nazwę konta na serwerze).
	 */
	private static function short_path( $path ) {
		$path = str_replace( '\\', '/', (string) $path );
		$bases = array();
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$bases[] = WP_CONTENT_DIR;
		}
		if ( defined( 'ABSPATH' ) ) {
			$bases[] = ABSPATH;
		}
		foreach ( $bases as $base ) {
			$base = rtrim( str_replace( '\\', '/', $base ), '/' ) . '/';
			if ( 0 === stripos( $path, $base ) ) {
				return substr( $path, strlen( $base ) );
			}
		}
		return basename( $path );
	}

	/* ------------------------------------------------------------------ */
	/* Odczyt                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * @return int Liczba błędów z ostatnich $days dni kalendarzowych (UTC, 1 = dzisiaj).
	 */
	public static function error_count( $days = 7 ) {
		$data = self::load();
		$from = gmdate( 'Y-m-d', time() - ( max( 1, (int) $days ) - 1 ) * DAY_IN_SECONDS );
		$sum  = 0;
		foreach ( $data['days'] as $day => $count ) {
			if ( (string) $day >= $from ) {
				$sum += (int) $count;
			}
		}
		return $sum;
	}

	/**
	 * Ostatnie wpisy z ostatnich `KEEP_DAYS` dni, od najnowszych.
	 *
	 * @return array[] level, code, message, ref, first (czas UTC), last (czas UTC), n (ile razy).
	 */
	public static function recent() {
		$data  = self::load();
		$limit = time() - self::KEEP_DAYS * DAY_IN_SECONDS;
		$out   = array();
		foreach ( $data['entries'] as $entry ) {
			if ( (int) $entry['last'] >= $limit ) {
				$out[] = $entry;
			}
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return (int) $b['last'] - (int) $a['last'];
			}
		);
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Zapis                                                               */
	/* ------------------------------------------------------------------ */

	private static function load() {
		$data = get_option( self::OPTION, array() );
		if ( ! is_array( $data ) ) {
			$data = array();
		}
		return array(
			'days'    => isset( $data['days'] ) && is_array( $data['days'] ) ? $data['days'] : array(),
			'entries' => isset( $data['entries'] ) && is_array( $data['entries'] ) ? $data['entries'] : array(),
		);
	}

	private static function write( $level, $code, $message, array $ref ) {
		static $busy = false;
		if ( $busy ) {
			return; // Błąd w trakcie zapisywania błędu: nie zapętlamy się.
		}
		$busy = true;
		try {
			$code    = substr( (string) preg_replace( '/[^a-z0-9_.\-]/', '', strtolower( (string) $code ) ), 0, 80 );
			$message = self::redact( $message );
			$clean   = array();
			foreach ( array( 'record', 'order', 'action' ) as $key ) {
				if ( ! empty( $ref[ $key ] ) ) {
					$clean[ $key ] = absint( $ref[ $key ] );
				}
			}

			$now  = time();
			$data = self::load();
			if ( self::ERROR === $level ) {
				$day                  = gmdate( 'Y-m-d', $now );
				$data['days'][ $day ] = ( isset( $data['days'][ $day ] ) ? (int) $data['days'][ $day ] : 0 ) + 1;
			}
			$oldest = gmdate( 'Y-m-d', $now - self::KEEP_DAYS * DAY_IN_SECONDS );
			foreach ( array_keys( $data['days'] ) as $day ) {
				if ( (string) $day < $oldest ) {
					unset( $data['days'][ $day ] );
				}
			}

			// Ten sam błąd (kod + komunikat) to jeden wpis na liście z licznikiem powtórzeń.
			$fingerprint = md5( $level . '|' . $code . '|' . $message );
			$entry       = null;
			foreach ( $data['entries'] as $index => $existing ) {
				if ( isset( $existing['id'] ) && $existing['id'] === $fingerprint ) {
					$entry = $existing;
					unset( $data['entries'][ $index ] );
					break;
				}
			}
			if ( null === $entry ) {
				$entry = array( 'id' => $fingerprint, 'level' => $level, 'code' => $code, 'message' => $message, 'first' => $now, 'n' => 0, 'logged' => 0 );
			}
			$entry['last'] = $now;
			$entry['ref']  = $clean;
			$entry['n']    = (int) $entry['n'] + 1;
			$to_wc_log     = ( $now - (int) $entry['logged'] ) >= self::THROTTLE;
			if ( $to_wc_log ) {
				$entry['logged'] = $now;
			}
			$data['entries'][] = $entry; // Najnowszy na końcu, najstarsze wypadają z początku.
			$data['entries']   = array_slice( array_values( $data['entries'] ), -self::MAX_ENTRIES );
			update_option( self::OPTION, $data, false );

			if ( $to_wc_log && function_exists( 'wc_get_logger' ) ) {
				$line = '[' . $code . '] ' . $message;
				foreach ( $clean as $key => $value ) {
					$line .= ' | ' . $key . '=' . $value;
				}
				wc_get_logger()->log( $level, $line, array( 'source' => self::SOURCE ) );
			}
		} catch ( \Throwable $e ) {
			unset( $e ); // Jedyne miejsce, w którym błąd może zniknąć: nie ma go już gdzie zapisać.
		}
		$busy = false;
	}
}
