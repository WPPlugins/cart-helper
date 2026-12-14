<?php
/**
 * Tabele bazy, wersjonowana migracja (dbDelta), aktywacja i deaktywacja.
 *
 * Deaktywacja i aktualizacja NIE kasują danych.
 *
 * Wersja 2 bazy: tabela `messages` (jedna wiadomość = jeden wiersz). Migracja kopiuje do niej linki
 * i historię wysyłek z rekordów. Starych kolumn `token_hash` i `token_expires_at` w `checkouts` nie
 * usuwa i nie zmienia; nowy kod już w nich niczego nie zapisuje (tylko czyści je razem z danymi).
 *
 * Wersja 3 bazy: kolumna `capture_mode` (`notice` = adres zebrany bez pola zgody) i tabela `optouts`
 * (odciski adresów po rezygnacji).
 *
 * Wersja 4 bazy: kolumna `recipient_hash` w `messages` (do kogo poszedł link o płatności).
 *
 * @package CartHelper
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- własne tabele i znaczniki wtyczki; pamięć podręczna dałaby nieaktualny stan zgody i wysyłki.

final class Installer {

	/** Podbij, gdy zmieniasz schemat. dbDelta dołoży brakujące kolumny i indeksy. */
	const DB_VERSION = '5';

	const OPTION_DB_VERSION = 'cart_helper_db_version';

	const UPGRADE_WAIT = 'cart_helper_upgrade_wait';

	/**
	 * @param string $name 'checkouts', 'events' lub 'messages'.
	 * @return string Pełna nazwa tabeli z prefiksem.
	 */
	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'cart_helper_' . $name;
	}

	public static function activate() {
		self::install();
		Guard::remember(); // Adres sklepu, na którym włączono wtyczkę (blokada wysyłki z kopii sklepu).
	}

	/**
	 * Deaktywacja zdejmuje wszystkie zaplanowane zadania wtyczki (czyszczenie, zamiatacz, sprawdzenia
	 * rekordów i wysyłki), ale nie rusza danych. Rekord, który czekał w kolejce, po ponownej aktywacji
	 * nie wysyła już starej wiadomości (zostaje wyciszony jako nieaktualny), bo klient mógł tymczasem kupić.
	 */
	public static function deactivate() {
		update_option( Mailer::OPTION_REQUEUE_AFTER, time(), false );
		Retention::unschedule();
		Abandonment::unschedule();
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			// Bez grupy i bez argumentów: Action Scheduler anuluje wszystkie akcje danego haka (te mają argument: ID rekordu).
			foreach ( array( Abandonment::HOOK_CHECK, Mailer::HOOK_SEND, PendingReminder::HOOK_SEND, Repository::HOOK_DROP_MORE, Mailer::HOOK_QUEUE, Privacy::HOOK_RETRY, Capture::HOOK_WITHDRAW, Restore::HOOK_OPTOUT_RETRY ) as $hook ) {
				as_unschedule_all_actions( $hook );
			}
			PendingReminder::unschedule_legacy();
			Mailer::unschedule_legacy(); // Zadania pod nazwą z wersji do 1.0.10: tylko `[id]`, cudzych argumentów nie ruszamy.
		}
	}

	/**
	 * Nowa wersja schematu po aktualizacji wtyczki. Uruchamiane na każdym żądaniu (także zadania w tle),
	 * bo po automatycznej aktualizacji nikt nie musi wejść do panelu, a linki i wysyłka potrzebują nowej tabeli.
	 * Po nieudanej próbie poza panelem czekamy 5 minut, żeby błąd bazy nie powtarzał dbDelta na każdym wejściu klienta.
	 */
	public static function maybe_upgrade() {
		if ( self::ready() || ( ! is_admin() && get_transient( self::UPGRADE_WAIT ) ) ) {
			return;
		}
		if ( ! self::install() ) {
			set_transient( self::UPGRADE_WAIT, 1, 5 * MINUTE_IN_SECONDS );
		}
	}

	/** Czy baza jest w aktualnej wersji (tabele i przeniesione dane). */
	public static function ready() {
		return get_option( self::OPTION_DB_VERSION ) === self::DB_VERSION;
	}

	/**
	 * Tworzy lub aktualizuje tabele i przenosi dane. Bezpieczne przy wielokrotnym wywołaniu.
	 * Numer wersji zapisuje dopiero, gdy są wszystkie tabele i dane.
	 *
	 * @return bool Czy baza jest w aktualnej wersji.
	 */
	public static function install() {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$previous = (int) get_option( self::OPTION_DB_VERSION, 0 );
		// Rodzaj tabeli wiadomości odczytujemy RAZ i ten sam wynik trafia do tworzenia, sprawdzania i przypisywania.
		$legacy = self::messages_has_legacy_column( self::table( 'messages' ) );
		if ( null === $legacy ) {
			Logger::db( 'db.install' ); // Błąd odczytu bazy: schematu nie zmieniamy, aktualizacja powtórzy się później.
			return false;
		}
		dbDelta( self::schema( $legacy ) );

		$missing = self::schema_problems( $legacy );
		if ( $missing ) {
			Logger::error( 'db.install', 'incomplete schema: ' . implode( ', ', $missing ) );
			return false;
		}
		// Przeniesienie wiadomości dotyczy tylko baz sprzed wersji 2.
		if ( ( $previous >= 2 || self::migrate_messages() ) && self::assign_messages( 0, $legacy ) ) {
			update_option( self::OPTION_DB_VERSION, self::DB_VERSION, false );
			// Sukces dopiero po potwierdzeniu zapisu numeru (odczyt prosto z bazy): inaczej zadziała przerwa w maybe_upgrade().
			wp_cache_delete( self::OPTION_DB_VERSION, 'options' );
			if ( get_option( self::OPTION_DB_VERSION ) === self::DB_VERSION ) {
				return true;
			}
		}
		Logger::db( 'db.install' );
		return false;
	}

	/**
	 * Porównuje bazę ze schematem z `schema()` (rodzaj tabeli wiadomości: podany albo odczytany): każda tabela, kolumna i indeks (z kolumnami i unikalnością).
	 * Bez unikalnych indeksów np. ta sama wiadomość mogłaby powstać dwa razy.
	 *
	 * @return string[] Braki w postaci `tabela`, `tabela.kolumna` albo `tabela:indeks`; pusta tablica = komplet.
	 */
	public static function schema_problems( $legacy = null ) {
		global $wpdb;
		$problems = array();
		foreach ( self::schema( $legacy ) as $sql ) {
			if ( ! preg_match( '/^CREATE TABLE (\S+) \(\s*(.+)\)[^)]*;$/s', trim( $sql ), $parts ) ) {
				$problems[] = 'schema';
				continue;
			}
			$table = $parts[1];
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
				$problems[] = $table;
				continue;
			}
			$columns = array_map( 'strtolower', (array) $wpdb->get_col( "SHOW COLUMNS FROM {$table}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
			$indexes = array();
			foreach ( (array) $wpdb->get_results( "SHOW INDEX FROM {$table}", ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
				$indexes[ $row['Key_name'] ]['unique']                               = ! (int) $row['Non_unique'];
				$indexes[ $row['Key_name'] ]['columns'][ (int) $row['Seq_in_index'] ] = strtolower( $row['Column_name'] );
			}
			foreach ( preg_split( '/,\s*\n/', trim( $parts[2] ) ) as $line ) {
				$line = trim( $line );
				if ( ! preg_match( '/^(PRIMARY |UNIQUE )?KEY\s+(\w*)\s*\(([^)]+)\)$/', $line, $key ) ) {
					$column = strtolower( strtok( $line, ' ' ) );
					if ( ! in_array( $column, $columns, true ) ) {
						$problems[] = $table . '.' . $column;
					}
					continue;
				}
				$name = 'PRIMARY ' === $key[1] ? 'PRIMARY' : $key[2];
				$have = isset( $indexes[ $name ] ) ? $indexes[ $name ] : null;
				if ( $have ) {
					ksort( $have['columns'] );
				}
				if ( ! $have || array_values( $have['columns'] ) !== array_map( 'trim', explode( ',', $key[3] ) )
					|| ( '' !== $key[1] && ! $have['unique'] ) ) {
					$problems[] = $table . ':' . $name;
				}
			}
		}
		return $problems;
	}

	public static function tables_exist() {
		global $wpdb;
		foreach ( array( 'checkouts', 'events', 'messages', 'optouts' ) as $name ) {
			$table = self::table( $name );
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Przenosi do `messages` to, co starsze wersje trzymały w rekordzie i historii: link (hash tokenu i ważność),
	 * czas wysyłki, pierwsze pewne kliknięcie i liczbę prób. Każdy taki rekord dostaje wiadomość.
	 * Istniejących wierszy nie nadpisuje (INSERT IGNORE na unikalnym rekordzie), więc można powtarzać.
	 * Rekordy źródłowe i zdarzenia zostają bez zmian.
	 *
	 * @return bool Czy każdy rekord z linkiem albo próbą wysyłki ma swoją wiadomość.
	 */
	public static function migrate_messages() {
		global $wpdb;
		$c = self::table( 'checkouts' );
		$e = self::table( 'events' );
		$m = self::table( 'messages' );

		$needs  = "( c.token_hash IS NOT NULL OR EXISTS ( SELECT 1 FROM {$e} a WHERE a.checkout_id = c.id AND a.event_type = 'send_attempt' ) )";
		$handed = "FROM {$e} h WHERE h.checkout_id = c.id AND h.event_type = 'send_attempt' AND h.result = 'handed_to_transport'";

		$sql = "INSERT IGNORE INTO {$m} ( checkout_id, status, token_hash, token_expires_at, sent_at, clicked_at, attempts, created_at, updated_at )
			SELECT c.id,
				CASE
					WHEN c.status IN ( 'sent', 'clicked' ) OR EXISTS ( SELECT 1 {$handed} ) THEN 'sent'
					WHEN c.status IN ( 'active', 'abandoned', 'queued' ) AND c.anonymized_at IS NULL THEN 'planned'
					ELSE 'cancelled'
				END,
				c.token_hash, c.token_expires_at,
				( SELECT MAX( h.created_at ) {$handed} ),
				( SELECT MIN( k.created_at ) FROM {$e} k WHERE k.checkout_id = c.id AND k.event_type = 'link_clicked' AND k.result IN ( 'restored', 'to_payment' ) ),
				( SELECT COUNT(*) FROM {$e} n WHERE n.checkout_id = c.id AND n.event_type = 'send_attempt' ),
				c.created_at, UTC_TIMESTAMP()
			FROM {$c} c WHERE {$needs}";
		if ( false === $wpdb->query( $sql ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- same stałe i nazwy tabel, bez danych z zewnątrz.
			Logger::db( 'db.migrate_messages' );
			return false;
		}
		$missing = $wpdb->get_var( "SELECT COUNT(*) FROM {$c} c WHERE {$needs} AND NOT EXISTS ( SELECT 1 FROM {$m} x WHERE x.checkout_id = c.id )" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		if ( null === $missing || (int) $missing > 0 ) {
			Logger::error( 'db.migrate_messages', 'some records have no message row after the migration' );
			return false;
		}
		return true;
	}

	/**
	 * Przypisuje rekordom ich wiadomość (`primary_message_id`): jedyną, a w tabeli ze starszej wersji (ma kolumnę
	 * `step`) wiadomość oznaczoną tam jako pierwsza. Tylko tutaj, przy aktualizacji, ta kolumna jest czytana:
	 * dalej Cart Helper wybiera wiadomość rekordu wyłącznie po tym identyfikatorze. Pozostałe wiersze zostają
	 * w tabeli do obsługi linków i danych klientów.
	 *
	 * @param int       $checkout_id Jeden rekord albo 0 (wszystkie bez przypisanej wiadomości).
	 * @param bool|null $legacy      Rodzaj tabeli już odczytany przez instalator (null = odczytaj tutaj).
	 * @return bool Czy zapytanie się powiodło.
	 */
	public static function assign_messages( $checkout_id = 0, $legacy = null ) {
		global $wpdb;
		$c      = self::table( 'checkouts' );
		$m      = self::table( 'messages' );
		$has    = null === $legacy ? self::messages_has_legacy_column( $m ) : (bool) $legacy;
		if ( null === $has ) {
			Logger::db( 'db.assign_messages' ); // Nie wiadomo, jaka to tabela: nic nie przypisujemy, migracja powtórzy się po odzyskaniu bazy.
			return false;
		}
		$legacy = $has ? ' AND m.step = 1' : '';
		$only   = $checkout_id ? $wpdb->prepare( ' AND c.id = %d', absint( $checkout_id ) ) : '';
		$result = $wpdb->query( "UPDATE {$c} c INNER JOIN {$m} m ON m.checkout_id = c.id{$legacy} SET c.primary_message_id = m.id WHERE c.primary_message_id IS NULL{$only}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartość przez prepare().
		if ( false === $result ) {
			Logger::db( 'db.assign_messages' );
			return false;
		}
		return true;
	}

	/**
	 * Czy tabela wiadomości pochodzi ze starszej wersji (ma kolumnę `step`).
	 *
	 * @return bool|null true = ma kolumnę, false = nie ma kolumny albo tabeli, null = baza zwróciła błąd (nie wiadomo).
	 */
	public static function messages_has_legacy_column( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$exists           = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( '' !== (string) $wpdb->last_error ) {
			return null;
		}
		if ( $exists !== $table ) {
			return false;
		}
		$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwa tabeli ze stałych.
		if ( '' !== (string) $wpdb->last_error || ! is_array( $columns ) ) {
			return null;
		}
		return in_array( 'step', array_map( 'strtolower', $columns ), true );
	}

	/**
	 * Składnia pod dbDelta: dwie spacje po PRIMARY KEY, każde pole w osobnej linii.
	 * Daty w UTC (GMT).
	 *
	 * @return string[]
	 */
	private static function schema( $legacy = null ) {
		global $wpdb;
		$charset   = $wpdb->get_charset_collate();
		$checkouts = self::table( 'checkouts' );
		$events    = self::table( 'events' );

		$sql_checkouts = "CREATE TABLE {$checkouts} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  checkout_key char(32) NOT NULL,
  source varchar(16) NOT NULL DEFAULT 'checkout',
  status varchar(20) NOT NULL DEFAULT 'active',
  email varchar(190) DEFAULT NULL,
  consent tinyint(1) NOT NULL DEFAULT 0,
  consent_at datetime DEFAULT NULL,
  consent_text_version varchar(32) DEFAULT NULL,
  consent_withdrawn_at datetime DEFAULT NULL,
  capture_mode varchar(12) NOT NULL DEFAULT '',
  cart_data longtext DEFAULT NULL,
  currency char(3) DEFAULT NULL,
  cart_total decimal(12,2) DEFAULT NULL,
  order_id bigint(20) unsigned DEFAULT NULL,
  primary_message_id bigint(20) unsigned DEFAULT NULL,
  token_hash char(64) DEFAULT NULL,
  token_expires_at datetime DEFAULT NULL,
  last_activity_at datetime NOT NULL,
  abandoned_at datetime DEFAULT NULL,
  anonymized_at datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY checkout_key (checkout_key),
  UNIQUE KEY token_hash (token_hash),
  UNIQUE KEY source_order (source,order_id),
  KEY status_activity (status,last_activity_at),
  KEY last_activity (last_activity_at),
  KEY email (email)
) {$charset};";

		$sql_events = "CREATE TABLE {$events} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  checkout_id bigint(20) unsigned NOT NULL,
  event_type varchar(32) NOT NULL,
  status_from varchar(20) DEFAULT NULL,
  status_to varchar(20) DEFAULT NULL,
  result varchar(32) DEFAULT NULL,
  detail varchar(255) DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY checkout_id (checkout_id),
  KEY type_created (event_type,created_at)
) {$charset};";

		$messages = self::table( 'messages' );
		// Tabela z wersji do 1.0.10 ma jeszcze kolumnę `step` i unikalny klucz na parze: zostaje bez zmian i nie steruje wysyłką.
		$has_column    = null === $legacy ? self::messages_has_legacy_column( $messages ) : (bool) $legacy;
		$legacy_column = ( null === $has_column || $has_column ) ? "  step smallint(5) unsigned NOT NULL DEFAULT 1,
" : '';
		$unique_record = $legacy_column ? '  UNIQUE KEY checkout_step (checkout_id,step),' : '  UNIQUE KEY checkout_id (checkout_id),';
		$sql_messages  = "CREATE TABLE {$messages} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  checkout_id bigint(20) unsigned NOT NULL,
{$legacy_column}  status varchar(12) NOT NULL DEFAULT 'planned',
  token_hash char(64) DEFAULT NULL,
  token_expires_at datetime DEFAULT NULL,
  recipient_hash char(64) DEFAULT NULL,
  scheduled_at datetime DEFAULT NULL,
  sent_at datetime DEFAULT NULL,
  clicked_at datetime DEFAULT NULL,
  attempts smallint(5) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
{$unique_record}
  UNIQUE KEY token_hash (token_hash)
) {$charset};";

		$optouts     = self::table( 'optouts' );
		$sql_optouts = "CREATE TABLE {$optouts} (
  hash char(64) NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (hash)
) {$charset};";

		return array( $sql_checkouts, $sql_events, $sql_messages, $sql_optouts );
	}
}
