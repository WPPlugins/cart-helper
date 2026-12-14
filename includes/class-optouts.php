<?php
/**
 * Pamięć rezygnacji: odciski adresów (tabela `optouts`), nigdy same adresy.
 *
 * Potrzebna, bo bez pola zgody samo ponowne wpisanie adresu tworzyłoby nowy rekord po rezygnacji.
 * Zapisujemy tylko w sklepach, które choć raz wyłączyły pole zgody; w pozostałych nic się nie zmienia.
 * Sprzeciw trafia tu tylko z sekretnego linku w wiadomości, bo w formularzu każdy może wpisać cudzy adres.
 * Dotyczy zapisów bez pola zgody i nie da się go zdjąć z formularza; zapis z zaznaczoną zgodą działa niezależnie.
 * Odcisk to HMAC z własnym losowym kluczem wtyczki (zmiana soli WordPressa go nie unieważnia).
 *
 * @package CartHelper
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- własne tabele i znaczniki wtyczki; pamięć podręczna dałaby nieaktualny stan zgody i wysyłki.

final class Optouts {

	const OPTION_KEY = 'cart_helper_optout_key';

	/** Opcja z chwilą rezygnacji z linku (jedna na adres, nazwa z odciskiem). */
	const LEFT_PREFIX = 'cart_helper_left_';
	const LEFT_DAYS   = 7;

	/**
	 * @return string Odcisk adresu albo pusty ciąg dla błędnego adresu.
	 */
	private static function hash( $email, $scope = '' ) {
		$email = strtolower( trim( (string) $email ) );
		if ( ! is_email( $email ) ) {
			return '';
		}
		$key = (string) get_option( self::OPTION_KEY, '' );
		if ( '' === $key ) {
			add_option( self::OPTION_KEY, bin2hex( random_bytes( 32 ) ), '', false ); // add_option nie nadpisze klucza z równoległego żądania.
			$key = (string) get_option( self::OPTION_KEY, '' );
		}
		return hash_hmac( 'sha256', 'cart_helper_optout' . $scope . '|' . $email, $key );
	}

	/** Odcisk odbiorcy wiadomości o koszyku: trzymany przy linku, żeby było wiadomo, do kogo poszedł. */
	public static function cart_hash( $email ) {
		return self::hash( $email );
	}

	/**
	 * Rezygnacja odbiorcy, którego adresu rekord już nie ma: znamy tylko odcisk zapisany przy linku.
	 *
	 * @param int $at Czas rezygnacji (ms), 0 = teraz.
	 * @return bool Czy zapisano.
	 */
	public static function link_optout_hash( $hash, $at = 0 ) {
		if ( ! preg_match( '/^[a-f0-9]{64}$/', (string) $hash ) || ! self::write_left( self::LEFT_PREFIX . substr( $hash, 0, 40 ), $at ) ) {
			return false;
		}
		return Settings::notice_used() ? self::insert( $hash ) : true;
	}

	/**
	 * Zapamiętuje rezygnację.
	 *
	 * @param string $email  Adres.
	 * @param bool   $always true, gdy rezygnacja dotyczy zapisu bez pola zgody.
	 * @return bool false tylko, gdy sprzeciw trzeba było zapisać i się nie udało.
	 */
	public static function remember( $email, $always = false ) {
		if ( ! $always && ! Settings::notice_used() ) {
			return true;
		}
		return self::insert( self::hash( $email ) );
	}

	/**
	 * Rezygnacja z przypomnień o płatności. Zawsze zapisywana (znacznik w zamówieniu znika razem z jego danymi),
	 * z osobnym odciskiem, żeby nie mieszała się z rezygnacją z przypomnień o koszyku.
	 */
	public static function remember_pay( $email ) {
		return self::insert( self::pay_hash( $email ) );
	}

	/** Odcisk odbiorcy przypomnienia o płatności: trzymany też przy linku, żeby było wiadomo, do kogo poszedł. */
	public static function pay_hash( $email ) {
		return self::hash( $email, '_pay' );
	}

	/** Sprzeciw odbiorcy, którego adresu nie ma już w zamówieniu: znamy tylko odcisk zapisany przy linku. */
	public static function remember_pay_hash( $hash ) {
		return preg_match( '/^[a-f0-9]{64}$/', (string) $hash ) ? self::insert( $hash ) : false;
	}

	/** Czy ten adres zrezygnował z przypomnień o płatności. */
	public static function has_pay( $email ) {
		return self::find( self::pay_hash( $email ) );
	}

	/**
	 * Chwila rezygnacji z linku (na `LEFT_DAYS` dni): starsze zaznaczenie zgody z otwartego checkoutu przestaje się
	 * liczyć. W bazie, nie w pamięci podręcznej, którą można w każdej chwili wyczyścić.
	 *
	 * @param string $email Adres.
	 * @param int    $at    Czas rezygnacji (ms), 0 = teraz. Nowszego wpisu starszy nie nadpisze.
	 * @return bool Czy zapisano.
	 */
	public static function mark_link_optout( $email, $at = 0 ) {
		$name = self::left_name( $email );
		return '' === $name ? true : self::write_left( $name, $at );
	}

	private static function write_left( $name, $at = 0 ) {
		global $wpdb;
		if ( false === $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' ) ON DUPLICATE KEY UPDATE option_value = GREATEST( CAST( option_value AS UNSIGNED ), CAST( VALUES( option_value ) AS UNSIGNED ) )", $name, (string) ( $at ? (int) $at : Capture::arrived_ms() ) ) ) ) {
			Logger::db( 'db.optout_mark' );
			return false;
		}
		return true;
	}

	/**
	 * Prosto z bazy: rezygnacja mogła przyjść przed chwilą w innym żądaniu.
	 *
	 * @return int Czas rezygnacji z linku w milisekundach albo 0. Przy błędzie odczytu: teraz (nie zapisujemy).
	 */
	public static function link_optout_at( $email ) {
		global $wpdb;
		$name = self::left_name( $email );
		if ( '' === $name ) {
			return 0;
		}
		$at = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		if ( null === $at && '' !== (string) $wpdb->last_error ) {
			Logger::db( 'db.optout_read' );
			return Capture::arrived_ms();
		}
		return (int) $at;
	}

	/**
	 * Jedna kolejność decyzji dla zapisu zgody, wysyłki i czyszczenia: zgoda jest nowsza niż rezygnacja, gdy
	 * jej data wypada po zapasie (`Capture::OPTOUT_MARGIN`). Data zgody ma dokładność do sekundy, więc zapas też.
	 *
	 * @param string|null $consent_at Data zgody (UTC) z rekordu.
	 * @param int         $left       Chwila rezygnacji (ms).
	 */
	public static function consent_after( $consent_at, $left ) {
		return ! empty( $consent_at ) && (int) strtotime( $consent_at . ' UTC' ) >= intdiv( (int) $left + Capture::OPTOUT_MARGIN, 1000 );
	}

	/** Usuwa chwile rezygnacji starsze niż `LEFT_DAYS` dni (codzienne czyszczenie). */
	public static function purge_link_optouts() {
		global $wpdb;
		$before = ( time() - self::LEFT_DAYS * DAY_IN_SECONDS ) * 1000;
		if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST( option_value AS UNSIGNED ) < %d", $wpdb->esc_like( self::LEFT_PREFIX ) . '%', $before ) ) ) {
			Logger::db( 'db.optout_purge' );
		}
	}

	private static function left_name( $email ) {
		$hash = self::hash( $email );
		return '' === $hash ? '' : self::LEFT_PREFIX . substr( $hash, 0, 40 );
	}

	private static function insert( $hash ) {
		global $wpdb;
		if ( '' === $hash ) {
			return true;
		}
		$table = Installer::table( 'optouts' );
		if ( false === $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} ( hash, created_at ) VALUES ( %s, %s )", $hash, Repository::now() ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
			Logger::db( 'db.optout_insert' );
			return false;
		}
		return true;
	}

	/**
	 * Czy ten adres zrezygnował. Przy błędzie bazy odpowiada "tak": lepiej nie zapisać niż zignorować sprzeciw.
	 */
	public static function has( $email ) {
		return self::find( self::hash( $email ) );
	}

	private static function find( $hash ) {
		global $wpdb;
		if ( '' === $hash ) {
			return false;
		}
		$table = Installer::table( 'optouts' );
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE hash = %s", $hash ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		if ( null === $found ) {
			Logger::db( 'db.optout_read' );
			return true;
		}
		return (int) $found > 0;
	}
}
