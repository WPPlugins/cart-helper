<?php
/**
 * Dostęp do danych: checkouty i ich zdarzenia. Wiadomości i ich linki są w `Messages`.
 *
 * Zasady:
 * - Brak zgody = brak e-maila, koszyka i tokenu w bazie. Wyjątek: sklep świadomie wyłączył pole zgody;
 *   taki rekord ma `capture_mode = notice` i `consent = 0` (to nie jest zgoda).
 * - Zmiana statusu tylko przez update_status() (kontrola przejść, idempotencja, wpis w historii).
 * - Zdarzenia nie zawierają e-maili ani tokenów.
 * - Wszystkie daty w UTC.
 *
 * @package CartHelper
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- własne tabele i znaczniki wtyczki; pamięć podręczna dałaby nieaktualny stan zgody i wysyłki.

final class Repository {

	const DATETIME_RE = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/';

	/** Dalszy ciąg czyszczenia po włączeniu pola zgody (Action Scheduler). */
	const HOOK_DROP_MORE = 'cart_helper_drop_without_consent';
	const DROP_BATCH     = 500;

	/** Adres zebrany bez pola zgody. */
	const MODE_NOTICE = 'notice';

	/** Czy rekord wolno przechowywać i obsłużyć: zgoda klienta albo zapis bez pola zgody. */
	public static function may_contact( array $row ) {
		return ! empty( $row['consent'] ) || self::is_notice( $row );
	}

	public static function is_notice( array $row ) {
		return empty( $row['consent'] ) && isset( $row['capture_mode'] ) && self::MODE_NOTICE === $row['capture_mode'];
	}

	/**
	 * Po ponownym włączeniu pola zgody: zapisy bez zgody, które jeszcze czekają na wiadomość, przestają obowiązywać
	 * (adres i koszyk znikają). To nie jest rezygnacja klienta, więc nie zapamiętujemy sprzeciwu.
	 * Pełna porcja planuje następną w tle. Czego jeszcze nie zdążymy, zatrzyma kontrola przed wysyłką.
	 *
	 * @param int $after_id Ostatnie ID z poprzedniej porcji (rekord, którego nie udało się zapisać, nie zapętla).
	 * @param int $limit    Wielkość porcji.
	 * @return int Liczba wyłączonych zapisów w tej porcji.
	 */
	public static function drop_waiting_without_consent( $after_id = 0, $limit = self::DROP_BATCH ) {
		global $wpdb;
		// Pole mogło zostać znowu wyłączone, zanim ruszyła kolejna porcja: wtedy niczego nie usuwamy.
		if ( ! Installer::ready() || ! Settings::consent_field_enabled() ) {
			return 0;
		}
		$checkouts = Installer::table( 'checkouts' );
		$messages  = Installer::table( 'messages' );
		$rows      = $wpdb->get_results( $wpdb->prepare( "SELECT c.id, c.checkout_key FROM {$checkouts} c WHERE c.id > %d AND c.consent = 0 AND c.capture_mode = %s AND c.email IS NOT NULL AND ( c.status IN ( %s, %s, %s ) OR EXISTS ( SELECT 1 FROM {$messages} m WHERE m.checkout_id = c.id AND m.status IN ( %s, %s ) ) ) ORDER BY c.id ASC LIMIT %d", absint( $after_id ), self::MODE_NOTICE, Status::ACTIVE, Status::ABANDONED, Status::QUEUED, Messages::PLANNED, Messages::CLAIMED, max( 1, absint( $limit ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		$done      = 0;
		foreach ( (array) $rows as $row ) {
			$after_id = (int) $row['id'];
			$saved    = self::save_checkout(
				array(
					'checkout_key'     => $row['checkout_key'],
					'consent'          => 0,
					'consent_required' => true,
				)
			);
			if ( is_wp_error( $saved ) ) {
				Logger::wp_error( 'capture.box_back', $saved );
			} else {
				++$done;
			}
		}
		if ( count( (array) $rows ) >= max( 1, absint( $limit ) ) ) {
			if ( ! function_exists( 'as_schedule_single_action' ) || ! as_schedule_single_action( time(), self::HOOK_DROP_MORE, array( $after_id ), 'cart-helper' ) ) {
				Logger::error( 'task.schedule', 'could not schedule the next batch of the cleanup of saves without consent' );
			}
		}
		return $done;
	}

	/** Opcja z blokadą wysyłki rekordu, którego czyszczenie po wycofaniu mogło się nie udać. */
	const HOLD_PREFIX = 'cart_helper_hold_';

	/**
	 * Zakłada blokadę wysyłki. W innej tabeli niż rekordy, więc zostaje także, gdy ich zapis zawodzi.
	 *
	 * @param int  $id     Rekord.
	 * @param bool $voided Adres usunięty albo zmieniony (potrzebne przy ponawianiu czyszczenia).
	 * @return string|false Wartość założonej blokady (czas, rodzaj i numer decyzji) albo false.
	 */
	public static function hold( $id, $voided = false ) {
		global $wpdb;
		$value = time() . ':' . ( $voided ? 1 : 0 ) . ':' . self::decision_id();
		if ( false === $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' ) ON DUPLICATE KEY UPDATE option_value = VALUES( option_value )", self::HOLD_PREFIX . absint( $id ), $value ) ) ) {
			Logger::db( 'db.hold', array( 'record' => $id ) );
			return false;
		}
		return $value;
	}

	/**
	 * Zapasowa blokada po rezygnacji z linku. Dotyczy tylko tego adresu i zgód starszych od rezygnacji: koszyk
	 * z nowym adresem albo nowszą zgodą nie jest wstrzymany ani czyszczony. Blokady po wycofaniu nie nadpisuje.
	 *
	 * @param int    $id   Rekord.
	 * @param string $hash Odcisk adresu, którego dotyczy rezygnacja.
	 * @param int    $mark Czas rezygnacji (ms).
	 */
	public static function hold_optout( $id, $hash, $mark ) {
		global $wpdb;
		$value = time() . ':0:' . self::decision_id() . ':' . $hash . ':' . (int) $mark;
		if ( false === $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' ) ON DUPLICATE KEY UPDATE option_value = IF( option_value LIKE %s, VALUES( option_value ), option_value )", self::HOLD_PREFIX . absint( $id ), $value, '%:%:%:%:%' ) ) ) { // Starszą po rezygnacji zastępuje.
			Logger::db( 'db.hold', array( 'record' => $id ) );
		}
	}

	/** Czy blokada o tej wartości nadal dotyczy rekordu. Przy błędzie odczytu "tak". */
	public static function hold_applies( $id, $value ) {
		global $wpdb;
		$parts = explode( ':', (string) $value ); // czas:rodzaj:numer decyzji[:odcisk adresu:czas rezygnacji].
		if ( count( $parts ) < 5 ) {
			return true;
		}
		$row = self::get( $id );
		if ( ! $row ) {
			return '' !== (string) $wpdb->last_error;
		}
		return Optouts::cart_hash( $row['email'] ) === $parts[3] && ! Optouts::consent_after( $row['consent_at'], (int) $parts[4] );
	}

	/** Rozróżnia dwie decyzje zapisane w tej samej sekundzie. */
	private static function decision_id() {
		return bin2hex( random_bytes( 6 ) );
	}

	/**
	 * @param int         $id    Rekord.
	 * @param string|null $value Zdejmij tylko blokadę o tej wartości (nowsza zostaje); null = każdą.
	 */
	public static function unhold( $id, $value = null ) {
		if ( ! self::delete_hold( self::HOLD_PREFIX . absint( $id ), $value ) ) {
			Logger::db( 'db.unhold', array( 'record' => $id ) );
		}
	}

	private static function delete_hold( $name, $value ) {
		global $wpdb;
		$where = array( 'option_name' => $name );
		if ( null !== $value ) {
			$where['option_value'] = $value;
		}
		return false !== $wpdb->delete( $wpdb->options, $where );
	}

	/** @return string|null Wartość blokady, '' gdy jej nie ma, null przy błędzie odczytu. */
	public static function hold_value( $id ) {
		return self::read_hold( self::HOLD_PREFIX . absint( $id ) );
	}

	private static function read_hold( $name ) {
		global $wpdb;
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		if ( null === $value && '' !== (string) $wpdb->last_error ) {
			Logger::db( 'db.hold_read' );
			return null;
		}
		return (string) $value;
	}

	/** Prosto z bazy. Przy błędzie odczytu odpowiada "tak": lepiej nie wysłać. */
	public static function is_held( $id ) {
		$value = self::hold_value( $id );
		return null === $value || ( '' !== $value && self::hold_applies( $id, $value ) );
	}

	/**
	 * Blokady założone nie później niż `$before`, do dokończenia czyszczenia.
	 *
	 * @return array<int,bool> ID rekordu => czy to usunięty albo zmieniony adres.
	 */
	public static function held_before( $before, $limit = 50 ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST( option_value AS UNSIGNED ) <= %d LIMIT %d", $wpdb->esc_like( self::HOLD_PREFIX ) . '%', (int) $before, absint( $limit ) ), ARRAY_A );
		$out  = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$parts = explode( ':', $row['option_value'] );
			$out[ absint( substr( $row['option_name'], strlen( self::HOLD_PREFIX ) ) ) ] = isset( $parts[1] ) && '1' === $parts[1];
		}
		return $out;
	}

	/** Blokada wycofania, gdy rekordu nie dało się odczytać: znamy tylko możliwe klucze checkoutu klienta. */
	const KEYHOLD_PREFIX = 'cart_helper_keyhold_';

	/**
	 * @param string   $owner  Odcisk sesji klienta.
	 * @param string[] $keys   Możliwe klucze jego rekordu.
	 * @param bool     $voided Adres usunięty (to nie wycofanie zgody).
	 */
	public static function hold_keys( $owner, array $keys, $voided = false ) {
		global $wpdb;
		$value = time() . ':' . ( $voided ? 1 : 0 ) . ':' . implode( ',', $keys ) . ':' . self::decision_id();
		if ( false === $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' ) ON DUPLICATE KEY UPDATE option_value = VALUES( option_value )", self::KEYHOLD_PREFIX . $owner, $value ) ) ) {
			Logger::db( 'db.hold' );
		}
	}

	/**
	 * Wyłącza jeden klucz z odczytanej wcześniej blokady. Warunek na wartość: jeżeli w międzyczasie przyszło
	 * nowsze wycofanie, jego blokada zostaje w całości.
	 *
	 * @param string $owner Odcisk sesji klienta.
	 * @param array  $hold  Wynik `key_hold()` sprzed zapisu.
	 * @param string $key   Klucz właśnie zapisanego rekordu.
	 */
	public static function release_key( $owner, array $hold, $key ) {
		global $wpdb;
		if ( ! in_array( $key, $hold['keys'], true ) ) {
			return;
		}
		$keys = array_values( array_diff( $hold['keys'], array( $key ) ) );
		if ( ! $keys ) {
			self::unhold_keys( $owner, $hold['value'] );
			return;
		}
		$parts    = explode( ':', $hold['value'] );
		$parts[2] = implode( ',', $keys );
		if ( false === $wpdb->update( $wpdb->options, array( 'option_value' => implode( ':', $parts ) ), array( 'option_name' => self::KEYHOLD_PREFIX . $owner, 'option_value' => $hold['value'] ) ) ) {
			Logger::db( 'db.hold' );
		}
	}

	public static function unhold_keys( $owner, $value = null ) {
		if ( ! self::delete_hold( self::KEYHOLD_PREFIX . $owner, $value ) ) {
			Logger::db( 'db.unhold' );
		}
	}

	/** @return array{voided:bool,keys:string[],value:string}|null Blokada tego klienta. */
	public static function key_hold( $owner ) {
		return self::parse_key_hold( (string) self::read_hold( self::KEYHOLD_PREFIX . $owner ) );
	}

	private static function parse_key_hold( $value ) {
		$parts = explode( ':', $value ); // czas:rodzaj:klucze:numer decyzji.
		return count( $parts ) >= 3 ? array(
			'voided' => '1' === $parts[1],
			'keys'   => explode( ',', $parts[2] ),
			'value'  => $value,
		) : null;
	}

	/** Prosto z bazy. Przy błędzie odczytu odpowiada "tak": lepiej nie wysłać. */
	public static function is_key_held( $key ) {
		global $wpdb;
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value LIKE %s", $wpdb->esc_like( self::KEYHOLD_PREFIX ) . '%', '%' . $wpdb->esc_like( (string) $key ) . '%' ) );
		return null === $found || (int) $found > 0;
	}

	/**
	 * @return array<string,array{voided:bool,keys:string[],value:string}> Odcisk sesji => blokada założona nie później niż `$before`.
	 */
	public static function key_holds_before( $before, $limit = 50 ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST( option_value AS UNSIGNED ) <= %d LIMIT %d", $wpdb->esc_like( self::KEYHOLD_PREFIX ) . '%', (int) $before, absint( $limit ) ), ARRAY_A );
		$out  = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$hold = self::parse_key_hold( $row['option_value'] );
			if ( $hold ) {
				$out[ substr( $row['option_name'], strlen( self::KEYHOLD_PREFIX ) ) ] = $hold;
			}
		}
		return $out;
	}

	/**
	 * Wykonuje operację pod blokadą jednego rekordu w bazie.
	 *
	 * @return mixed Wynik operacji albo null, gdy blokady nie udało się dostać.
	 */
	public static function locked( $id, callable $action ) {
		global $wpdb;
		$lock = 'cart_helper_' . md5( $wpdb->prefix . 'record_' . absint( $id ) );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $lock, 5 ) ) ) {
			return null;
		}
		try {
			return $action();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
		}
	}

	/**
	 * Porzucone koszyki, o których nie ma żadnej decyzji o wysyłce (nieudane wstawienie do kolejki).
	 *
	 * @return int[]
	 */
	public static function ids_abandoned_unhandled( $since, $before, $limit = 100 ) {
		global $wpdb;
		$c   = Installer::table( 'checkouts' );
		$e   = Installer::table( 'events' );
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT c.id FROM {$c} c WHERE c.status = %s AND c.source = %s AND c.anonymized_at IS NULL AND c.abandoned_at >= %s AND c.abandoned_at <= %s AND NOT EXISTS ( SELECT 1 FROM {$e} ev WHERE ev.checkout_id = c.id AND ev.event_type = %s ) ORDER BY c.id ASC LIMIT %d", Status::ABANDONED, Status::SOURCE_CHECKOUT, $since, $before, 'send_skipped', absint( $limit ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		return array_map( 'intval', $ids ? $ids : array() );
	}

	/** @var string Komunikat bazy z ostatniego nieudanego wstawienia rekordu. */
	private static $insert_error = '';

	/**
	 * Aktualna data i godzina w UTC.
	 */
	public static function now() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Identyfikator checkoutu: 32 znaki hex.
	 */
	public static function generate_key() {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * Hash tokenu magic linku (decyzja P5). W bazie nigdy sam token.
	 */
	public static function hash_token( $token ) {
		return hash_hmac( 'sha256', (string) $token, wp_salt( 'auth' ) );
	}

	/**
	 * Zapisuje próbę: tworzy nową albo aktualizuje istniejącą (bez duplikatów).
	 * Rekord rozpoznawany po checkout_key, a dla źródła pending także po (source, order_id).
	 * Status istniejącego rekordu zmieniaj przez update_status(); tu jest ignorowany.
	 *
	 * @param array $data Pola: checkout_key, source, status (tylko nowy), email, consent,
	 *                    consent_text_version, capture_mode (razem z consent), cart_items, currency,
	 *                    cart_total, order_id, last_activity_at.
	 * @return array|\WP_Error array( 'id' => int, 'created' => bool ).
	 */
	public static function save_checkout( array $data ) {
		$key = '';
		if ( isset( $data['checkout_key'] ) && '' !== $data['checkout_key'] ) {
			$key = strtolower( (string) $data['checkout_key'] );
			if ( ! preg_match( '/^[a-f0-9]{32}$/', $key ) ) {
				return new \WP_Error( 'cart_helper_bad_key', 'Invalid checkout identifier.' );
			}
		}

		$source = isset( $data['source'] ) ? $data['source'] : Status::SOURCE_CHECKOUT;
		if ( ! Status::is_valid_source( $source ) ) {
			return new \WP_Error( 'cart_helper_bad_source', 'Invalid source.' );
		}

		$order_id = isset( $data['order_id'] ) ? absint( $data['order_id'] ) : 0;

		$existing = self::find_existing( $key, $source, $order_id );
		if ( null === $existing ) {
			$result = self::insert_checkout( $data, $key, $source, $order_id );
			if ( false !== $result ) {
				return array(
					'id'      => $result,
					'created' => true,
				);
			}
			// Równoległe żądanie mogło właśnie dodać ten sam rekord (klucz unikalny): aktualizujemy go.
			$existing = self::find_existing( $key, $source, $order_id );
			if ( null === $existing ) {
				Logger::error( 'db.insert_checkout', '' !== self::$insert_error ? self::$insert_error : 'could not save a new checkout record' );
				return new \WP_Error( 'cart_helper_db', 'Could not save the checkout.' );
			}
		}

		$updated = self::update_checkout( $existing, $data );
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}
		return array(
			'id'      => (int) $existing['id'],
			'created' => false,
		);
	}

	/**
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$table = Installer::table( 'checkouts' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", absint( $id ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		return $row ? $row : null;
	}

	/**
	 * @return array|null
	 */
	public static function get_by_key( $key ) {
		global $wpdb;
		$table = Installer::table( 'checkouts' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE checkout_key = %s", (string) $key ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		return $row ? $row : null;
	}

	/**
	 * @param string[] $keys Klucze rekordów.
	 * @return array[] Istniejące rekordy, indeksowane kluczem.
	 */
	public static function get_by_keys( array $keys ) {
		global $wpdb;
		$table        = Installer::table( 'checkouts' );
		$placeholders = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		$sql          = "SELECT * FROM {$table} WHERE checkout_key IN ( {$placeholders} )";
		$rows         = $wpdb->get_results( $wpdb->prepare( $sql, $keys ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		$out          = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$out[ $row['checkout_key'] ] = $row;
		}
		return $out;
	}

	/**
	 * @return array|null
	 */
	public static function get_by_order( $source, $order_id ) {
		global $wpdb;
		$table = Installer::table( 'checkouts' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE source = %s AND order_id = %d", (string) $source, absint( $order_id ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		return $row ? $row : null;
	}

	/**
	 * @return array[]|null Rekordy z podanym e-mailem (tylko te, które jeszcze go przechowują); null = błąd odczytu.
	 */
	public static function find_by_email( $email ) {
		global $wpdb;
		$email = strtolower( trim( (string) $email ) );
		if ( '' === $email ) {
			return array();
		}
		$table = Installer::table( 'checkouts' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE email = %s ORDER BY id ASC", $email ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		if ( '' !== (string) $wpdb->last_error ) {
			Logger::db( 'db.find_email' ); // Pusta lista po błędzie to nie "nie ma rekordów".
			return null;
		}
		return $rows ? $rows : array();
	}

	/**
	 * Adres o podanym odcisku. Przeglądamy zapisane adresy: potrzebne tylko, gdy rekord z linku ma już inny.
	 *
	 * @return string|null Adres, '' gdy żaden rekord go nie ma; null = błąd odczytu.
	 */
	public static function email_by_hash( $hash ) {
		global $wpdb;
		$table  = Installer::table( 'checkouts' );
		$emails = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT email FROM {$table} WHERE source = %s AND email <> ''", Status::SOURCE_CHECKOUT ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		if ( '' !== (string) $wpdb->last_error ) {
			Logger::db( 'db.find_email' );
			return null;
		}
		foreach ( $emails as $email ) {
			if ( Optouts::cart_hash( $email ) === (string) $hash ) {
				return (string) $email;
			}
		}
		return '';
	}

	/**
	 * @param int[] $order_ids Numery zamówień.
	 * @return array[]|null Rekordy powiązane z tymi zamówieniami (oba źródła); null = błąd odczytu.
	 */
	public static function find_by_order_ids( array $order_ids ) {
		global $wpdb;
		$table = Installer::table( 'checkouts' );
		$out   = array();
		foreach ( array_chunk( array_values( array_filter( array_map( 'absint', $order_ids ) ) ), 500 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$rows         = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE order_id IN ( {$placeholders} ) ORDER BY id ASC", $chunk ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
			if ( '' !== (string) $wpdb->last_error ) {
				Logger::db( 'db.find_orders' );
				return null;
			}
			$out = array_merge( $out, $rows ? $rows : array() );
		}
		return $out;
	}

	public static function count() {
		global $wpdb;
		$table = Installer::table( 'checkouts' );
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
	}

	/**
	 * Lista prób do tabeli w panelu (bez koszyka i tokenu), od najnowszych.
	 *
	 * @param array $filters source ('' = wszystkie), status ('' = wszystkie), days (0 = bez limitu, wg created_at).
	 * @return array array( 'rows' => array[], 'total' => int )
	 */
	public static function list_rows( array $filters, $page = 1, $per_page = 20 ) {
		global $wpdb;
		$table = Installer::table( 'checkouts' );

		$where = array( '1=1' );
		$args  = array();
		if ( ! empty( $filters['source'] ) && Status::is_valid_source( $filters['source'] ) ) {
			$where[] = 'source = %s';
			$args[]  = $filters['source'];
		}
		if ( ! empty( $filters['status'] ) && Status::is_valid( $filters['status'] ) ) {
			$where[] = 'status = %s';
			$args[]  = $filters['status'];
		}
		if ( ! empty( $filters['days'] ) ) {
			$where[] = 'created_at >= %s';
			$args[]  = gmdate( 'Y-m-d H:i:s', time() - absint( $filters['days'] ) * DAY_IN_SECONDS );
		}
		$clause = implode( ' AND ', $where );

		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$clause}";
		$total     = (int) ( $args ? $wpdb->get_var( $wpdb->prepare( $count_sql, $args ) ) : $wpdb->get_var( $count_sql ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().

		$per_page = min( 100, max( 1, absint( $per_page ) ) );
		$offset   = ( max( 1, absint( $page ) ) - 1 ) * $per_page;
		$sql      = "SELECT id, source, status, email, consent, capture_mode, currency, cart_total, order_id, created_at, last_activity_at, abandoned_at, anonymized_at FROM {$table} WHERE {$clause} ORDER BY id DESC LIMIT %d OFFSET %d";
		$rows     = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $args, array( $per_page, $offset ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().

		return array(
			'rows'  => $rows ? $rows : array(),
			'total' => $total,
		);
	}

	/**
	 * Dla podanych rekordów: czy była wysyłka i kliknięcie (z rejestru zdarzeń, jak w Analytics).
	 *
	 * @param int[] $ids ID rekordów.
	 * @return array<int,array{sent:bool,clicked:bool}>
	 */
	public static function activity_flags( array $ids ) {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		$out = array();
		foreach ( $ids as $id ) {
			$out[ $id ] = array( 'sent' => false, 'clicked' => false, 'uncertain' => false );
		}
		if ( ! $ids ) {
			return $out;
		}
		foreach ( self::events_for( $ids ) as $id => $events ) {
			foreach ( $events as $e ) {
				if ( 'send_attempt' === $e['event_type'] && 'handed_to_transport' === $e['result'] ) {
					$out[ $id ]['sent'] = true;
				}
			}
			$clicks                  = Analytics::clicks( $events );
			$out[ $id ]['clicked']   = ! empty( $clicks['sure'] );
			$out[ $id ]['uncertain'] = empty( $clicks['sure'] ) && $clicks['uncertain'];
		}
		return $out;
	}

	/**
	 * Zdarzenia wielu rekordów jednym zapytaniem.
	 *
	 * @param int[] $ids ID rekordów.
	 * @return array<int,array[]> ID rekordu => zdarzenia od najstarszych.
	 */
	public static function events_for( array $ids ) {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$events       = Installer::table( 'events' );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$sql          = "SELECT checkout_id, event_type, status_to, result, detail, created_at FROM {$events} WHERE checkout_id IN ( {$placeholders} ) ORDER BY id ASC";
		$rows         = $wpdb->get_results( $wpdb->prepare( $sql, $ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		$out          = array();
		foreach ( $rows ? $rows : array() as $e ) {
			$out[ (int) $e['checkout_id'] ][] = $e;
		}
		return $out;
	}

	/**
	 * Rekordy `queued` razem ze stanem i terminem pierwszej wiadomości, stronami po ID (do odtwarzania zadań).
	 *
	 * @param int $after_id Ostatnie ID z poprzedniej strony.
	 * @return array[]
	 */
	public static function queued_rows( $after_id = 0, $limit = 200 ) {
		global $wpdb;
		$c    = Installer::table( 'checkouts' );
		$m    = Installer::table( 'messages' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT c.id, c.source, c.abandoned_at, c.created_at, m.status AS message_status, m.token_hash AS message_token, m.scheduled_at FROM {$c} c LEFT JOIN {$m} m ON m.id = c.primary_message_id WHERE c.status = %s AND c.anonymized_at IS NULL AND c.id > %d ORDER BY c.id ASC LIMIT %d", Status::QUEUED, absint( $after_id ), absint( $limit ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		return $rows ? $rows : array();
	}

	/**
	 * @return bool Czy rekord ma zdarzenie danego typu i wyniku.
	 */
	public static function has_event( $checkout_id, $type, $result ) {
		global $wpdb;
		$table = Installer::table( 'events' );
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE checkout_id = %d AND event_type = %s AND result = %s LIMIT 1", absint( $checkout_id ), sanitize_key( $type ), sanitize_key( $result ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
	}

	/**
	 * Atomowy licznik w oknie czasowym (np. godzina), trzymany w jednej opcji jako `okno:liczba`.
	 * Jedno zapytanie UPDATE z warunkiem: baza blokuje wiersz, więc równoległe procesy nie przekroczą limitu.
	 * Opcji nie czytaj przez get_option(): omijamy tu pamięć podręczną WordPressa.
	 *
	 * @param string $name   Nazwa opcji.
	 * @param string $window Identyfikator bieżącego okna (bez dwukropka).
	 * @param int    $limit  Maksimum w oknie.
	 * @return bool|null true: miejsce zajęte, false: limit wyczerpany, null: błąd bazy.
	 */
	public static function counter_take( $name, $window, $limit ) {
		global $wpdb;
		if ( $limit < 1 ) {
			return false;
		}
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", $name, $window . ':0' ) );
		$rows = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = IF( SUBSTRING_INDEX( option_value, ':', 1 ) = %s, CONCAT( %s, ':', CAST( SUBSTRING_INDEX( option_value, ':', -1 ) AS UNSIGNED ) + 1 ), CONCAT( %s, ':1' ) ) WHERE option_name = %s AND ( SUBSTRING_INDEX( option_value, ':', 1 ) <> %s OR CAST( SUBSTRING_INDEX( option_value, ':', -1 ) AS UNSIGNED ) < %d )",
				$window,
				$window,
				$window,
				$name,
				$window,
				$limit
			)
		);
		if ( false === $rows ) {
			Logger::db( 'db.counter' );
			return null;
		}
		return 1 === (int) $rows;
	}

	/**
	 * Zmienia status z kontrolą przejścia. Idempotentna: ten sam status = sukces bez wpisu w historii.
	 * Zapis warunkowy (WHERE status = poprzedni) chroni przed równoległą zmianą.
	 *
	 * @return true|\WP_Error
	 */
	public static function update_status( $id, $to, $detail = '' ) {
		global $wpdb;

		if ( ! Status::is_valid( $to ) ) {
			return new \WP_Error( 'cart_helper_bad_status', 'Invalid status.' );
		}
		$row = self::get( $id );
		if ( null === $row ) {
			return new \WP_Error( 'cart_helper_not_found', 'Record not found.' );
		}
		$from = $row['status'];
		if ( $from === $to ) {
			return true;
		}
		if ( ! Status::can_transition( $from, $to ) ) {
			return new \WP_Error( 'cart_helper_bad_transition', sprintf( 'Transition %s -> %s is not allowed.', $from, $to ) );
		}

		$now    = self::now();
		$fields = array(
			'status'     => $to,
			'updated_at' => $now,
		);
		if ( Status::ABANDONED === $to ) {
			$fields['abandoned_at'] = $now;
		}
		$table = Installer::table( 'checkouts' );
		$affected = $wpdb->update( $table, $fields, array( 'id' => (int) $row['id'], 'status' => $from ) );
		if ( false === $affected ) {
			Logger::db( 'db.update_status', array( 'record' => $row['id'] ) );
			return new \WP_Error( 'cart_helper_db', 'Could not change the status.' );
		}
		if ( 0 === $affected ) {
			// Ktoś zmienił status w międzyczasie. Jeśli doszedł do tego samego celu, to sukces.
			$fresh = self::get( $id );
			return ( $fresh && $fresh['status'] === $to ) ? true : new \WP_Error( 'cart_helper_conflict', 'The status changed in the meantime.' );
		}

		self::add_event( (int) $row['id'], 'status_changed', array(
			'status_from' => $from,
			'status_to'   => $to,
			'detail'      => $detail,
		) );
		if ( in_array( $to, array( Status::SUPPRESSED, Status::RECOVERED, Status::EXPIRED ), true ) ) {
			Messages::cancel_planned( (int) $row['id'], '' !== (string) $detail ? $detail : $to ); // Koniec drogi rekordu: nic więcej nie wychodzi.
		}
		return true;
	}

	/**
	 * Dopisuje zdarzenie do historii. Nie podawaj tu e-maili ani tokenów.
	 *
	 * @param array $args status_from, status_to, result, detail.
	 * @return int ID zdarzenia lub 0.
	 */
	public static function add_event( $checkout_id, $type, array $args = array() ) {
		global $wpdb;
		$ok = $wpdb->insert(
			Installer::table( 'events' ),
			array(
				'checkout_id' => absint( $checkout_id ),
				'event_type'  => substr( sanitize_key( $type ), 0, 32 ),
				'status_from' => isset( $args['status_from'] ) ? substr( sanitize_key( $args['status_from'] ), 0, 20 ) : null,
				'status_to'   => isset( $args['status_to'] ) ? substr( sanitize_key( $args['status_to'] ), 0, 20 ) : null,
				'result'      => isset( $args['result'] ) ? substr( sanitize_key( $args['result'] ), 0, 32 ) : null,
				'detail'      => isset( $args['detail'] ) && '' !== $args['detail'] ? substr( sanitize_text_field( $args['detail'] ), 0, 255 ) : null,
				'created_at'  => self::now(),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		if ( ! $ok ) {
			Logger::db( 'db.add_event', array( 'record' => $checkout_id ) );
		}
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * @return array[] Historia zdarzeń rekordu, od najstarszych.
	 */
	public static function get_events( $checkout_id ) {
		global $wpdb;
		$table = Installer::table( 'events' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE checkout_id = %d ORDER BY id ASC", absint( $checkout_id ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		return $rows ? $rows : array();
	}

	/**
	 * Koszyk zapisany w rekordzie jako lista pozycji.
	 *
	 * @return array[]
	 */
	public static function get_cart_items( array $row ) {
		if ( empty( $row['cart_data'] ) ) {
			return array();
		}
		$decoded = json_decode( $row['cart_data'], true );
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Usuwa dane osobowe i koszyk, zostawia rekord do statystyk (status, źródło, kwota, order_id, daty, dowód zgody).
	 * Rekordy aktywne, porzucone i w kolejce dostają status expired.
	 */
	public static function anonymize( $id, $detail = 'retention' ) {
		global $wpdb;
		$row = self::get( $id );
		if ( null === $row || null !== $row['anonymized_at'] ) {
			return false;
		}
		$now    = self::now();
		$fields = array(
			'email'            => null,
			'cart_data'        => null,
			'token_hash'       => null,
			'token_expires_at' => null,
			'anonymized_at'    => $now,
			'updated_at'       => $now,
		);
		if ( in_array( $row['status'], array( Status::ACTIVE, Status::ABANDONED, Status::QUEUED ), true ) ) {
			$fields['status'] = Status::EXPIRED;
		}
		if ( false === $wpdb->update( Installer::table( 'checkouts' ), $fields, array( 'id' => (int) $row['id'] ) ) ) {
			Logger::db( 'db.anonymize', array( 'record' => $row['id'] ) );
			return false;
		}
		ConsentState::unbind( (int) $row['id'] );
		Messages::cancel_planned( (int) $row['id'], 'anonymized' );
		Messages::revoke_links( (int) $row['id'] );
		self::add_event( (int) $row['id'], 'anonymized', array(
			'status_from' => $row['status'],
			'status_to'   => isset( $fields['status'] ) ? $fields['status'] : $row['status'],
			'detail'      => $detail,
		) );
		self::announce_removed( (int) $row['id'] );
		return true;
	}

	/** Inna wtyczka może usunąć własne powiązania z rekordem. */
	private static function announce_removed( $id ) {
		try {
			/**
			 * Dane rekordu zostały usunięte albo zanonimizowane.
			 *
			 * @param int $id ID rekordu.
			 */
			do_action( 'cart_helper_record_removed', (int) $id );
		} catch ( \Throwable $e ) {
			Logger::exception( 'hook.record_removed', $e, array( 'record' => $id ) );
		}
	}

	/**
	 * Trwale usuwa rekord razem z historią zdarzeń.
	 */
	public static function delete( $id ) {
		global $wpdb;
		$id = absint( $id );
		$clean = false !== $wpdb->delete( Installer::table( 'events' ), array( 'checkout_id' => $id ), array( '%d' ) );
		if ( ! $clean ) {
			Logger::db( 'db.delete_events', array( 'record' => $id ) );
		}
		self::unhold( $id );
		ConsentState::unbind( $id );
		if ( ! Messages::delete_for( $id ) || ! $clean ) {
			return false; // Rekord zostaje, żeby ponowne usuwanie go znalazło i dokończyło.
		}
		$deleted = $wpdb->delete( Installer::table( 'checkouts' ), array( 'id' => $id ), array( '%d' ) );
		if ( false === $deleted ) {
			Logger::db( 'db.delete_checkout', array( 'record' => $id ) );
		}
		if ( $deleted ) {
			self::announce_removed( $id );
		}
		return (bool) $deleted;
	}

	/**
	 * Powody wyciszenia, po których rekord jest już niepotrzebny (klient kupił), więc znika z listy i statystyk.
	 * `checkout`: zamówienie złożone z tego checkoutu (order_created), opłacone (order_paid) albo czeka na
	 * płatność (order_pending; to zamówienie ma własny rekord `pending`). `pending`: opłacone przed przypomnieniem.
	 * Anulowane i pozostałe powody (duplicate itd.) zostają widoczne.
	 *
	 * @return string[]
	 */
	public static function purge_reasons( $source ) {
		if ( Status::SOURCE_CHECKOUT === $source ) {
			return array( 'order_paid', 'order_created', 'order_pending' );
		}
		return array( 'order_paid' );
	}

	/**
	 * Usuwa rekord wyciszony z powodu zakupu (patrz purge_reasons()). Rekordy wysłane, kliknięte i odzyskane
	 * nigdy tu nie trafiają (z nich liczy się odzyskana sprzedaż).
	 *
	 * @return bool Czy rekord został usunięty.
	 */
	public static function purge_if_resolved( $id, $reason ) {
		$row = self::get( $id );
		if ( null === $row || Status::SUPPRESSED !== $row['status'] ) {
			return false;
		}
		if ( ! in_array( (string) $reason, self::purge_reasons( $row['source'] ), true ) ) {
			return false;
		}
		return self::delete( (int) $row['id'] );
	}

	/**
	 * Rekordy już wyciszone z powodu zakupu (do sprzątania zaległości).
	 *
	 * @return int[]
	 */
	public static function ids_resolved( $limit = 100 ) {
		global $wpdb;
		$c   = Installer::table( 'checkouts' );
		$e   = Installer::table( 'events' );
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT c.id FROM {$c} c INNER JOIN {$e} ev ON ev.checkout_id = c.id WHERE c.status = %s AND ev.event_type = %s AND ev.status_to = %s AND ( ( c.source = %s AND ev.detail IN ( %s, %s, %s ) ) OR ( c.source = %s AND ev.detail = %s ) ) ORDER BY c.id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				Status::SUPPRESSED,
				'status_changed',
				Status::SUPPRESSED,
				Status::SOURCE_CHECKOUT,
				'order_paid',
				'order_created',
				'order_pending',
				Status::SOURCE_PENDING,
				'order_paid',
				absint( $limit )
			)
		);
		return array_map( 'intval', $ids ? $ids : array() );
	}

	/**
	 * Usuwa wszystkie rekordy z danym e-mailem (eraser RODO).
	 *
	 * @return int Liczba usuniętych rekordów.
	 */
	public static function erase_by_email( $email ) {
		$removed = 0;
		foreach ( (array) self::find_by_email( $email ) as $row ) {
			if ( self::delete( (int) $row['id'] ) ) {
				++$removed;
			}
		}
		return $removed;
	}

	/**
	 * @return int[] ID rekordów jeszcze nieanonimizowanych, z ostatnią aktywnością starszą niż $cutoff.
	 */
	public static function ids_to_anonymize( $cutoff, $limit = 100 ) {
		global $wpdb;
		$table = Installer::table( 'checkouts' );
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE anonymized_at IS NULL AND last_activity_at < %s ORDER BY id ASC LIMIT %d", $cutoff, absint( $limit ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		return array_map( 'intval', $ids ? $ids : array() );
	}

	/**
	 * @return int[] ID zanonimizowanych rekordów, z ostatnią aktywnością starszą niż $cutoff (do usunięcia).
	 */
	public static function ids_to_delete( $cutoff, $limit = 100 ) {
		global $wpdb;
		$table = Installer::table( 'checkouts' );
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE anonymized_at IS NOT NULL AND last_activity_at < %s ORDER BY id ASC LIMIT %d", $cutoff, absint( $limit ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		return array_map( 'intval', $ids ? $ids : array() );
	}

	/**
	 * Odnotowuje aktywność klienta (np. powrót na checkout) bez zmiany pozostałych danych.
	 */
	public static function touch_activity( $id ) {
		global $wpdb;
		$now = self::now();
		$ok  = false !== $wpdb->update(
			Installer::table( 'checkouts' ),
			array(
				'last_activity_at' => $now,
				'updated_at'       => $now,
			),
			array( 'id' => absint( $id ) )
		);
		if ( ! $ok ) {
			Logger::db( 'db.touch_activity', array( 'record' => $id ) );
		}
		return $ok;
	}

	/**
	 * Wiąże rekord z zamówieniem (raz; kolejne wywołanie z innym numerem nic nie zmienia).
	 *
	 * @return bool Czy rekord jest powiązany z tym zamówieniem.
	 */
	public static function attach_order( $id, $order_id ) {
		global $wpdb;
		$row      = self::get( $id );
		$order_id = absint( $order_id );
		if ( null === $row || ! $order_id ) {
			return false;
		}
		if ( ! empty( $row['order_id'] ) ) {
			return (int) $row['order_id'] === $order_id;
		}
		$suppress = $wpdb->suppress_errors( true ); // Klucz (source, order_id) jest unikalny.
		$ok       = $wpdb->update( Installer::table( 'checkouts' ), array( 'order_id' => $order_id, 'updated_at' => self::now() ), array( 'id' => (int) $row['id'] ) );
		$error    = (string) $wpdb->last_error;
		$wpdb->suppress_errors( $suppress );
		if ( false === $ok && false === stripos( $error, 'Duplicate entry' ) ) {
			Logger::error( 'db.attach_order', $error, array( 'record' => $id, 'order' => $order_id ) );
		}
		return false !== $ok;
	}

	/**
	 * @return int[] ID aktywnych rekordów ze zgodą (źródło checkout), z ostatnią aktywnością nie późniejszą niż $cutoff.
	 */
	public static function ids_due_for_abandonment( $cutoff, $limit = 100 ) {
		global $wpdb;
		$table = Installer::table( 'checkouts' );
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE status = %s AND source = %s AND ( consent = 1 OR capture_mode = 'notice' ) AND anonymized_at IS NULL AND last_activity_at <= %s ORDER BY last_activity_at ASC LIMIT %d", Status::ACTIVE, Status::SOURCE_CHECKOUT, $cutoff, absint( $limit ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		return array_map( 'intval', $ids ? $ids : array() );
	}

	/**
	 * Czy ten sam e-mail ma inny rekord, któremu wysłano wiadomość albo który czeka na wysyłkę (queued/sent/clicked) od $since.
	 * Rekord tylko `abandoned` (nigdy niewysłany, np. z czasu wyłączonej wysyłki) NIE blokuje kolejnych.
	 */
	public static function has_open_duplicate( $email, $exclude_id, $since ) {
		global $wpdb;
		$email = strtolower( trim( (string) $email ) );
		if ( '' === $email ) {
			return false;
		}
		$table = Installer::table( 'checkouts' );
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE email = %s AND id <> %d AND source = %s AND anonymized_at IS NULL AND status IN ( %s, %s, %s ) AND abandoned_at >= %s LIMIT 1", $email, absint( $exclude_id ), Status::SOURCE_CHECKOUT, Status::QUEUED, Status::SENT, Status::CLICKED, $since ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		return null !== $found;
	}

	/**
	 * Ostatnie nieudane wysyłki (do wiersza "Ostatnie błędy" w Status). Bez e-maili i tokenów.
	 *
	 * @param int $limit Ile zdarzeń (1-20).
	 * @return array[] Wiersze: checkout_id, event_type, result, detail, created_at.
	 */
	public static function recent_failures( $limit = 5 ) {
		global $wpdb;
		$table = Installer::table( 'events' );
		$limit = min( 20, max( 1, absint( $limit ) ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT checkout_id, event_type, result, detail, created_at FROM {$table} WHERE ( event_type = %s AND result = %s ) OR result IN ( %s, %s ) ORDER BY id DESC LIMIT %d", 'send_attempt', 'failed', 'send_failed', 'error', $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Liczby zbiorcze do raportu diagnostycznego.
	 *
	 * @return array[] Wiersze: source, status, n.
	 */
	public static function status_counts() {
		global $wpdb;
		$table = Installer::table( 'checkouts' );
		$rows  = $wpdb->get_results( "SELECT source, status, COUNT(*) AS n FROM {$table} GROUP BY source, status ORDER BY source, status", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Wyniki wysyłek, pominięć i kliknięć od $since (UTC), do raportu diagnostycznego.
	 *
	 * @return array[] Wiersze: event_type, result, n.
	 */
	public static function event_result_counts( $since ) {
		global $wpdb;
		$table = Installer::table( 'events' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT event_type, result, COUNT(*) AS n FROM {$table} WHERE created_at >= %s AND event_type IN ( 'send_attempt', 'send_skipped', 'link_clicked' ) GROUP BY event_type, result ORDER BY event_type, result", (string) $since ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Rekord, do którego należy link z danym haszem tokenu. Ważność w `token_expires_at` jest z tej
	 * wiadomości, a `message_id` mówi, z której wiadomości pochodzi link.
	 *
	 * @return array|null
	 */
	public static function get_by_token_hash( $hash ) {
		$message = Messages::get_by_token_hash( $hash );
		$row     = $message ? self::get( (int) $message['checkout_id'] ) : null;
		if ( ! $row ) {
			return null;
		}
		$row['token_hash']       = $message['token_hash'];
		$row['token_expires_at'] = $message['token_expires_at'];
		$row['recipient_hash']   = isset( $message['recipient_hash'] ) ? (string) $message['recipient_hash'] : '';
		$row['message_id']       = (int) $message['id'];
		return $row;
	}

	const EVENT_OLD_LINK = 'old_link';

	/**
	 * Przed ręczną ponowną wysyłką przypomnienia o płatności: odciski linku, który zaraz zostanie wymieniony,
	 * żeby rezygnacja z poprzedniej wiadomości nadal działała.
	 *
	 * @return bool false = nie zapisano.
	 */
	public static function keep_old_link( $checkout_id, array $message ) {
		return (bool) self::add_event( $checkout_id, self::EVENT_OLD_LINK, array( 'detail' => $message['token_hash'] . ':' . $message['recipient_hash'] ) );
	}

	/**
	 * Rekord `pending` dla wymienionego już linku. Tylko do rezygnacji: do płatności taki link nie służy.
	 *
	 * @return array|null
	 */
	public static function get_by_old_link( $hash ) {
		global $wpdb;
		$hash = strtolower( (string) $hash );
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $hash ) ) {
			return null;
		}
		$table = Installer::table( 'events' );
		$event = $wpdb->get_row( $wpdb->prepare( "SELECT checkout_id, detail FROM {$table} WHERE event_type = %s AND detail LIKE %s ORDER BY id DESC LIMIT 1", self::EVENT_OLD_LINK, $wpdb->esc_like( $hash . ':' ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		$row   = $event ? self::get( (int) $event['checkout_id'] ) : null;
		if ( ! $row || Status::SOURCE_PENDING !== $row['source'] ) {
			return null;
		}
		$row['recipient_hash'] = (string) substr( $event['detail'], 65 );
		return $row;
	}

	/**
	 * Czy ten sam e-mail ma nowszy rekord koszyka (późniejsza próba zakupu). Wtedy dalszych wiadomości
	 * o starszym koszyku nie wysyłamy.
	 */
	public static function has_newer_checkout( $email, $id ) {
		global $wpdb;
		$email = strtolower( trim( (string) $email ) );
		if ( '' === $email ) {
			return false;
		}
		$table = Installer::table( 'checkouts' );
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE email = %s AND id > %d AND source = %s AND anonymized_at IS NULL AND status IN ( %s, %s, %s, %s, %s ) LIMIT 1", $email, absint( $id ), Status::SOURCE_CHECKOUT, Status::ACTIVE, Status::ABANDONED, Status::QUEUED, Status::SENT, Status::CLICKED ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
	}

	/**
	 * @return int Liczba zdarzeń danego typu dla rekordu.
	 */
	public static function count_events( $checkout_id, $type ) {
		global $wpdb;
		$table = Installer::table( 'events' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE checkout_id = %d AND event_type = %s", absint( $checkout_id ), sanitize_key( $type ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
	}

	/**
	 * Oczyszcza pozycje koszyka do znanego kształtu. To tylko higiena formatu:
	 * prawdziwość koszyka (ceny, dostępność) weryfikuje się po stronie WooCommerce (Etap 2).
	 *
	 * @return array[]
	 */
	public static function sanitize_cart_items( $items ) {
		if ( ! is_array( $items ) ) {
			return array();
		}
		$out = array();
		foreach ( array_slice( $items, 0, 100 ) as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$product_id = isset( $item['product_id'] ) ? absint( $item['product_id'] ) : 0;
			if ( ! $product_id ) {
				continue;
			}
			$attrs = array();
			if ( isset( $item['variation'] ) && is_array( $item['variation'] ) ) {
				foreach ( array_slice( $item['variation'], 0, 20, true ) as $name => $value ) {
					if ( is_scalar( $value ) ) {
						$attrs[ sanitize_key( $name ) ] = substr( sanitize_text_field( (string) $value ), 0, 100 );
					}
				}
			}
			$out[] = array(
				'product_id'   => $product_id,
				'variation_id' => isset( $item['variation_id'] ) ? absint( $item['variation_id'] ) : 0,
				'quantity'     => max( 1, isset( $item['quantity'] ) ? absint( $item['quantity'] ) : 1 ),
				'variation'    => $attrs,
			);
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */

	/**
	 * @return array|null
	 */
	private static function find_existing( $key, $source, $order_id ) {
		if ( '' !== $key ) {
			$row = self::get_by_key( $key );
			if ( $row ) {
				return $row;
			}
		}
		if ( $order_id && Status::SOURCE_PENDING === $source ) {
			return self::get_by_order( $source, $order_id );
		}
		return null;
	}

	/**
	 * @return int|false ID nowego rekordu albo false (np. duplikat klucza).
	 */
	private static function insert_checkout( array $data, $key, $source, $order_id ) {
		global $wpdb;

		$now    = self::now();
		$fields = self::normalize( $data, null );
		$status = isset( $data['status'] ) && Status::is_valid( $data['status'] ) ? $data['status'] : Status::ACTIVE;

		$row = array_merge(
			array(
				'checkout_key'     => '' !== $key ? $key : self::generate_key(),
				'source'           => $source,
				'status'           => $status,
				'order_id'         => $order_id ? $order_id : null,
				'last_activity_at' => $now,
				'created_at'       => $now,
				'updated_at'       => $now,
			),
			$fields
		);
		if ( Status::ABANDONED === $status ) {
			$row['abandoned_at'] = $now;
		}
		if ( ! empty( $row['consent'] ) && empty( $row['consent_at'] ) ) {
			$row['consent_at'] = $now;
		}

		$suppress = $wpdb->suppress_errors( true ); // Duplikat klucza to oczekiwana sytuacja, obsługujemy ją wyżej.
		$ok       = $wpdb->insert( Installer::table( 'checkouts' ), $row );
		self::$insert_error = $ok ? '' : (string) $wpdb->last_error; // Logowane wyżej tylko, gdy to nie był zwykły duplikat.
		$wpdb->suppress_errors( $suppress );

		if ( ! $ok ) {
			return false;
		}
		$id = (int) $wpdb->insert_id;
		self::add_event( $id, 'created', array( 'status_to' => $status, 'detail' => $source ) );
		if ( self::is_notice( $row ) ) {
			self::add_event( $id, 'saved_without_box' );
		}
		return $id;
	}

	/**
	 * @return true|\WP_Error
	 */
	private static function update_checkout( array $existing, array $data ) {
		global $wpdb;

		$now    = self::now();
		$fields = self::normalize( $data, $existing );

		$fields['last_activity_at'] = isset( $fields['last_activity_at'] ) ? $fields['last_activity_at'] : $now;
		$fields['updated_at']       = $now;

		$was_consent = (int) $existing['consent'];
		$is_consent  = isset( $fields['consent'] ) ? (int) $fields['consent'] : $was_consent;

		if ( ! $was_consent && $is_consent ) {
			$fields['consent_at']           = empty( $fields['consent_at'] ) ? $now : $fields['consent_at'];
			$fields['consent_withdrawn_at'] = null;
		}
		// Klient potwierdził zgodę przy innej wersji tekstu: data zgody dotyczy tej wersji.
		if ( $was_consent && $is_consent && isset( $fields['consent_text_version'] ) && (string) $existing['consent_text_version'] !== (string) $fields['consent_text_version'] ) {
			$fields['consent_at'] = $now;
		}
		$after       = array_merge( $existing, $fields );
		$was_allowed = self::may_contact( $existing );
		$stopped     = $was_allowed && ! self::may_contact( $after ); // Wycofanie zgody albo sprzeciw przy zapisie bez pola zgody.
		$voided      = ! empty( $data['email_voided'] ); // Klient usunął albo zmienił adres: to nie wycofanie ani sprzeciw.
		$withdrawn   = $stopped && $was_consent && ! $voided;
		if ( $withdrawn ) {
			$fields['consent_withdrawn_at'] = $now;
		}
		if ( $was_consent && self::is_notice( $after ) ) {
			// Inny adres podany już bez pola zgody: dawna zgoda go nie dotyczy.
			$fields['consent_at']           = null;
			$fields['consent_text_version'] = null;
		}

		$where = array( 'id' => (int) $existing['id'] );
		if ( ! empty( $data['consent_required'] ) ) {
			// Czyszczenie w tle: tylko rekord, który w chwili zapisu nadal jest bez zgody (klient mógł ją właśnie dać).
			$where['consent']      = 0;
			$where['capture_mode'] = self::MODE_NOTICE;
		}
		$where['anonymized_at'] = null; // Równoległy zapis nie przywraca danych usuniętych po jego odczycie.
		$affected = $wpdb->update( Installer::table( 'checkouts' ), $fields, $where );
		if ( false === $affected ) {
			Logger::db( 'db.update_checkout', array( 'record' => $existing['id'] ) );
			return new \WP_Error( 'cart_helper_db', 'Could not update the checkout.' );
		}
		if ( 0 === $affected ) {
			return true; // Rekord się zmienił albo został zanonimizowany: nie ruszamy go.
		}

		if ( ! $was_consent && $is_consent ) {
			self::add_event( (int) $existing['id'], 'consent_given' );
		}
		if ( self::is_notice( $after ) && ! self::is_notice( $existing ) ) {
			self::add_event( (int) $existing['id'], 'saved_without_box' );
		}
		if ( ! $stopped && ! empty( $existing['email'] ) && ! empty( $fields['email'] ) && (string) $existing['email'] !== (string) $fields['email'] ) {
			Messages::revoke_links( (int) $existing['id'] ); // Linki wysłane na poprzedni adres przestają działać.
		}
		if ( $stopped ) {
			// Sprzeciwu dla adresu tu nie zapamiętujemy: w formularzu każdy może wpisać cudzy adres.
			// Trwałą blokadę daje tylko link z wiadomości (Restore).
			$reason = $withdrawn ? 'consent_withdrawn' : 'opted_out';
			if ( $voided ) {
				$reason = 'email_voided';
				self::add_event( (int) $existing['id'], 'email_voided' );
			} elseif ( ! empty( $data['consent_required'] ) ) {
				$reason = 'consent_required';
				self::add_event( (int) $existing['id'], 'consent_required' );
			} elseif ( $withdrawn ) {
				self::add_event( (int) $existing['id'], 'consent_withdrawn' );
			} else {
				self::add_event( (int) $existing['id'], 'optout', array( 'result' => 'cart_reminders' ) );
			}
			Messages::cancel_planned( (int) $existing['id'], $reason );
			Messages::revoke_links( (int) $existing['id'] ); // Także wtedy, gdy status jest już końcowy.
			// Blokuje dalszą wysyłkę. Jeśli status jest końcowy, zostaje bez zmian.
			if ( Status::can_transition( $existing['status'], Status::SUPPRESSED ) ) {
				self::update_status( (int) $existing['id'], Status::SUPPRESSED, $reason );
			}
		}
		return true;
	}

	/**
	 * Zamienia dane wejściowe na pola do zapisu. Tylko pola faktycznie przekazane (przy aktualizacji
	 * nie nadpisujemy reszty). Wymusza zasadę: brak zgody = brak e-maila, koszyka i tokenu.
	 *
	 * @param array      $data     Dane wejściowe.
	 * @param array|null $existing Istniejący rekord (null przy tworzeniu).
	 * @return array
	 */
	private static function normalize( array $data, $existing ) {
		$out = array();

		$consent = $existing ? (int) $existing['consent'] : 0;
		if ( array_key_exists( 'consent', $data ) ) {
			$consent        = empty( $data['consent'] ) ? 0 : 1;
			$out['consent'] = $consent;
			// Tryb idzie zawsze razem ze zgodą: samo `consent = 0` (rezygnacja) czyści też tryb.
			$out['capture_mode'] = ( ! $consent && isset( $data['capture_mode'] ) && self::MODE_NOTICE === $data['capture_mode'] ) ? self::MODE_NOTICE : '';
		}
		$mode = isset( $out['capture_mode'] ) ? $out['capture_mode'] : ( $existing && isset( $existing['capture_mode'] ) ? $existing['capture_mode'] : '' );

		if ( isset( $data['consent_text_version'] ) ) {
			$out['consent_text_version'] = substr( sanitize_text_field( $data['consent_text_version'] ), 0, 32 );
		}

		if ( array_key_exists( 'email', $data ) ) {
			$email        = strtolower( trim( sanitize_email( (string) $data['email'] ) ) );
			$out['email'] = ( '' !== $email && is_email( $email ) && strlen( $email ) <= 190 ) ? $email : null;
		}

		if ( array_key_exists( 'cart_items', $data ) ) {
			$items            = self::sanitize_cart_items( $data['cart_items'] );
			$out['cart_data'] = $items ? wp_json_encode( $items ) : null;
		}

		if ( array_key_exists( 'currency', $data ) ) {
			$currency        = strtoupper( (string) $data['currency'] );
			$out['currency'] = preg_match( '/^[A-Z]{3}$/', $currency ) ? $currency : null;
		}

		if ( array_key_exists( 'cart_total', $data ) ) {
			$out['cart_total'] = is_numeric( $data['cart_total'] ) ? number_format( (float) $data['cart_total'], 2, '.', '' ) : null;
		}

		foreach ( array( 'last_activity_at', 'consent_at' ) as $field ) {
			if ( isset( $data[ $field ] ) && preg_match( self::DATETIME_RE, (string) $data[ $field ] ) ) {
				$out[ $field ] = $data[ $field ];
			}
		}

		if ( ! $consent ) {
			unset( $out['consent_at'] );
		}
		if ( ! $consent && self::MODE_NOTICE !== $mode ) {
			$out['email']            = null;
			$out['cart_data']        = null;
			$out['token_hash']       = null; // Kolumny sprzed bazy w wersji 2: tylko czyścimy.
			$out['token_expires_at'] = null;
		}

		if ( $existing && isset( $data['order_id'] ) && absint( $data['order_id'] ) && empty( $existing['order_id'] ) ) {
			$out['order_id'] = absint( $data['order_id'] ); // Numer zamówienia można dopisać raz, potem się nie zmienia.
		}

		return $out;
	}
}
