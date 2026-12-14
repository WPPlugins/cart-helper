<?php
/**
 * Wiadomości jednego rekordu: tabela `messages` (jedyne miejsce z jej zapytaniami; migracja jest w `Installer`).
 *
 * Jeden wiersz = jedna wiadomość: rekord, hash tokenu z linku, planowana i faktyczna wysyłka, kliknięcie i liczba
 * prób. Ta wtyczka tworzy i obsługuje jedną wiadomość rekordu: tę, którą wskazuje `primary_message_id` rekordu.
 * Inne wiersze rekordu, jeśli zostały w tabeli po starszych wersjach, nie sterują wysyłką: ta wtyczka ich nie
 * zajmuje, nie planuje ani nie wysyła. Linki z takich wiadomości dalej działają (szukamy po ID wiadomości lub haszu tokenu).
 *
 * Stany: `planned` (czeka albo ponawia próbę), `claimed` (zajęta, `wp_mail()` jeszcze nie wywołane), `sending`
 * (trwa wywołanie poczty), `sent` (przekazana do transportu), `unknown` (proces przerwany w trakcie wysyłki: nie
 * wiadomo, czy wyszła, więc automat jej nie ponawia), `cancelled` (już nie wyjdzie).
 *
 * @package CartHelper
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- własne tabele i znaczniki wtyczki; pamięć podręczna dałaby nieaktualny stan zgody i wysyłki.

final class Messages {

	const PLANNED   = 'planned';
	const CLAIMED   = 'claimed';
	const SENDING   = 'sending';
	const UNKNOWN   = 'unknown';
	const SENT      = 'sent';
	const CANCELLED = 'cancelled';

	/**
	 * @return array|null Wiadomość rekordu (ta, którą wskazuje `primary_message_id`).
	 */
	public static function get( $checkout_id ) {
		global $wpdb;
		$table = Installer::table( 'messages' );
		$c     = Installer::table( 'checkouts' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT m.* FROM {$table} m INNER JOIN {$c} c ON c.primary_message_id = m.id WHERE c.id = %d", absint( $checkout_id ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		return $row ? $row : null;
	}

	/**
	 * @return array|null Wiadomość o danym ID (także starszy wiersz, z którego pochodzi wysłany link).
	 */
	public static function get_by_id( $id ) {
		global $wpdb;
		$table = Installer::table( 'messages' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", absint( $id ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		return $row ? $row : null;
	}

	/**
	 * Zwraca pierwszą wiadomość rekordu, a gdy jej nie ma, tworzy zaplanowaną. Podany termin aktualizuje
	 * tylko wiadomość, która jeszcze czeka; wysłanej ani anulowanej nie przywraca.
	 *
	 * @param int      $checkout_id  ID rekordu.
	 * @param int|null $scheduled_ts Planowany czas wysyłki (UTC) albo null.
	 * @return array|null
	 */
	public static function ensure( $checkout_id, $scheduled_ts = null ) {
		global $wpdb;
		$table = Installer::table( 'messages' );
		$now   = Repository::now();
		$ok    = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} ( checkout_id, status, attempts, created_at, updated_at ) VALUES ( %d, %s, 0, %s, %s )", absint( $checkout_id ), self::PLANNED, $now, $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		if ( false === $ok ) {
			Logger::db( 'db.message_insert', array( 'record' => $checkout_id ) );
			return null;
		}
		if ( $wpdb->insert_id ) {
			$c = Installer::table( 'checkouts' );
			if ( false === $wpdb->query( $wpdb->prepare( "UPDATE {$c} SET primary_message_id = %d WHERE id = %d AND primary_message_id IS NULL", (int) $wpdb->insert_id, absint( $checkout_id ) ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
				Logger::db( 'db.message_assign', array( 'record' => $checkout_id ) );
				return null;
			}
		} elseif ( ! self::get( $checkout_id ) ) {
			Installer::assign_messages( $checkout_id ); // Wiadomość już istnieje (inny proces), a rekord jeszcze jej nie wskazuje.
		}
		$message = self::get( $checkout_id );
		if ( $message && null !== $scheduled_ts ) {
			if ( false === $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET scheduled_at = %s, updated_at = %s WHERE id = %d AND status = %s", gmdate( 'Y-m-d H:i:s', (int) $scheduled_ts ), $now, (int) $message['id'], self::PLANNED ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
				Logger::db( 'db.message_schedule', array( 'record' => $checkout_id ) );
			}
		}
		return self::get( $checkout_id );
	}

	/**
	 * Zajmuje wysyłkę: zapisuje hash tokenu tylko wtedy, gdy wiadomość czeka i nie ma tokenu, a rekord
	 * nadal wolno obsłużyć. Zapis warunkowy działa jak blokada: tylko jeden proces dostanie `true`.
	 * Wymaga rekordu `queued`. Wiadomość
	 * o koszyku wymaga zgody. Przypomnienie o płatności zgody marketingowej nie ma (D6), więc jej tu nie wymagamy.
	 */
	public static function claim( array $message, $token_hash, $expires_at ) {
		global $wpdb;
		$m        = Installer::table( 'messages' );
		$c        = Installer::table( 'checkouts' );
		$rows     = $wpdb->query( $wpdb->prepare( "UPDATE {$m} m INNER JOIN {$c} c ON c.id = m.checkout_id SET m.status = %s, m.token_hash = %s, m.token_expires_at = %s, m.recipient_hash = NULL, m.updated_at = %s WHERE m.id = %d AND m.status = %s AND m.token_hash IS NULL AND c.anonymized_at IS NULL AND c.status = %s AND ( c.source = %s OR c.consent = 1 OR c.capture_mode = %s )", self::CLAIMED, $token_hash, $expires_at, Repository::now(), (int) $message['id'], self::PLANNED, Status::QUEUED, Status::SOURCE_PENDING, Repository::MODE_NOTICE ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		if ( false === $rows ) {
			Logger::db( 'db.claim_token', array( 'record' => $message['checkout_id'] ) );
		}
		return 1 === (int) $rows;
	}

	/**
	 * Zapisuje przy linku odcisk adresu, na który właśnie pójdzie. Link i odbiorca są potem zastępowane,
	 * przywracane i unieważniane razem. Bez potwierdzonego zapisu nie wysyłamy.
	 */
	public static function bind_recipient( $id, $token_hash, $recipient_hash ) {
		global $wpdb;
		if ( '' === (string) $recipient_hash ) {
			return false;
		}
		$table = Installer::table( 'messages' );
		$rows  = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET recipient_hash = %s, updated_at = %s WHERE id = %d AND token_hash = %s", $recipient_hash, Repository::now(), absint( $id ), $token_hash ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		if ( false === $rows ) {
			Logger::db( 'db.message_recipient' );
		}
		return 1 === (int) $rows;
	}

	/**
	 * Ostatni krok przed `wp_mail()`. Udaje się tylko, gdy zajęcie nadal jest nasze: anulowanie, wycofanie zgody
	 * albo odzyskanie przerwanego zadania zmieniły wcześniej stan lub token.
	 */
	public static function begin_sending( $id, $token_hash ) {
		global $wpdb;
		$table = Installer::table( 'messages' );
		$rows  = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, updated_at = %s WHERE id = %d AND status = %s AND token_hash = %s", self::SENDING, Repository::now(), absint( $id ), self::CLAIMED, $token_hash ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		if ( false === $rows ) {
			Logger::db( 'db.message_sending' );
		}
		return 1 === (int) $rows;
	}

	/**
	 * Ręczna wysyłka przez człowieka: wymienia token (poprzedni link przestaje działać) i zajmuje wiadomość tą samą
	 * blokadą co automat. Nie udaje się, gdy ktoś właśnie ją wysyła albo jej stan zmienił się od odczytu.
	 * Nie działa na rekordzie zanonimizowanym.
	 */
	public static function reissue( array $message, $token_hash, $expires_at ) {
		global $wpdb;
		if ( in_array( $message['status'], array( self::CLAIMED, self::SENDING ), true ) ) {
			return false;
		}
		$m    = Installer::table( 'messages' );
		$c    = Installer::table( 'checkouts' );
		$rows = $wpdb->query( $wpdb->prepare( "UPDATE {$m} m INNER JOIN {$c} c ON c.id = m.checkout_id SET m.status = %s, m.token_hash = %s, m.token_expires_at = %s, m.recipient_hash = NULL, m.updated_at = %s WHERE m.id = %d AND m.status = %s AND COALESCE( m.token_hash, '' ) = %s AND c.anonymized_at IS NULL", self::SENDING, $token_hash, $expires_at, Repository::now(), (int) $message['id'], $message['status'], (string) $message['token_hash'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		if ( false === $rows ) {
			Logger::db( 'db.claim_token_pending', array( 'record' => $message['checkout_id'] ) );
		}
		return 1 === (int) $rows;
	}

	/**
	 * Zwalnia zajętą wiadomość, która nie wyszła (żeby można było ją zająć ponownie). Anulowanej w międzyczasie
	 * nie przywraca. Token pilnuje właściciela: spóźniony proces nie zwolni zajęcia zrobionego po nim przez inny.
	 *
	 * @param int    $id         Wiadomość.
	 * @param string $token_hash Skrót tokenu, którym ten proces zajął wiadomość.
	 * @param string $to         Stan po zwolnieniu (ręczna wysyłka wraca do poprzedniego).
	 */
	public static function release( $id, $token_hash, $to = self::PLANNED ) {
		global $wpdb;
		$table = Installer::table( 'messages' );
		$ok    = false !== $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, token_hash = NULL, token_expires_at = NULL, recipient_hash = NULL, updated_at = %s WHERE id = %d AND status IN ( %s, %s ) AND token_hash = %s", $to, Repository::now(), absint( $id ), self::CLAIMED, self::SENDING, $token_hash ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		if ( ! $ok ) {
			Logger::db( 'db.clear_token' );
		}
		return $ok;
	}

	/**
	 * Ręczna ponowna wysyłka się nie udała: wraca poprzedni stan razem z poprzednim linkiem, który klient
	 * może mieć w skrzynce. Warunek na token jak w `release()` (unieważnionych linków nie przywraca).
	 *
	 * @param array  $previous   Wiersz wiadomości sprzed `reissue()`.
	 * @param string $token_hash Skrót tokenu z nieudanej próby.
	 */
	public static function restore_previous( array $previous, $token_hash ) {
		global $wpdb;
		if ( empty( $previous['token_hash'] ) || empty( $previous['token_expires_at'] ) ) {
			return self::release( (int) $previous['id'], $token_hash, $previous['status'] );
		}
		$table = Installer::table( 'messages' );
		$ok    = false !== $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, token_hash = %s, token_expires_at = %s, recipient_hash = NULLIF( %s, '' ), updated_at = %s WHERE id = %d AND status = %s AND token_hash = %s", $previous['status'], $previous['token_hash'], $previous['token_expires_at'], isset( $previous['recipient_hash'] ) ? (string) $previous['recipient_hash'] : '', Repository::now(), (int) $previous['id'], self::SENDING, $token_hash ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		if ( ! $ok ) {
			Logger::db( 'db.restore_token' );
		}
		return $ok;
	}

	/**
	 * Wiadomości po przerwanym zadaniu: zajęte albo w trakcie wysyłki i nieruszane od `$before`.
	 * `planned` z tokenem to ślad starszej wersji, która nie rozróżniała tych stanów. Bierzemy tylko wiadomość
	 * wskazaną przez rekord (`primary_message_id`): innych wierszy rekordu ta wtyczka nie wysyła ani nie ponawia.
	 *
	 * @param string $before Data UTC.
	 * @return array[]
	 */
	public static function stuck( $before, $limit = 100 ) {
		global $wpdb;
		$m    = Installer::table( 'messages' );
		$c    = Installer::table( 'checkouts' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT m.*, c.source, c.status AS record_status, c.email FROM {$m} m INNER JOIN {$c} c ON c.id = m.checkout_id AND c.primary_message_id = m.id WHERE m.updated_at < %s AND ( m.status IN ( %s, %s ) OR ( m.status = %s AND m.token_hash IS NOT NULL ) ) ORDER BY m.id ASC LIMIT %d", $before, self::CLAIMED, self::SENDING, self::PLANNED, absint( $limit ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		return $rows ? $rows : array();
	}

	/**
	 * Przerwane przed wywołaniem poczty: wraca do kolejki i liczy się jako próba (żeby błąd przy składaniu
	 * treści nie powtarzał się bez końca).
	 */
	public static function recover_claimed( $id, $before ) {
		global $wpdb;
		$table = Installer::table( 'messages' );
		return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, token_hash = NULL, token_expires_at = NULL, recipient_hash = NULL, attempts = attempts + 1, updated_at = %s WHERE id = %d AND status = %s AND updated_at < %s", self::PLANNED, Repository::now(), absint( $id ), self::CLAIMED, $before ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
	}

	/**
	 * Przerwane w trakcie wysyłki: wynik nieznany. Token zostaje, bo mail mógł dojść i linki mają działać.
	 */
	public static function mark_unknown( $id, $from, $before ) {
		global $wpdb;
		$table = Installer::table( 'messages' );
		return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, updated_at = %s WHERE id = %d AND status = %s AND updated_at < %s", self::UNKNOWN, Repository::now(), absint( $id ), $from, $before ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
	}

	/**
	 * Czyści pamięć podręczną tego żądania przed ostatnią kontrolą, żeby zobaczyć zmiany z innych żądań
	 * (płatność, anulowanie, rezygnacja). Przy trwałej pamięci podręcznej bez tej funkcji unieważnia ją
	 * sam proces, który zmienił dane.
	 */
	public static function fresh_reads() {
		if ( function_exists( 'wp_cache_flush_runtime' ) && function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}

	public static function mark_sent( $id ) {
		return self::update( $id, array( 'status' => self::SENT, 'sent_at' => Repository::now() ), 'db.message_sent' );
	}

	public static function add_attempt( $id ) {
		global $wpdb;
		$table = Installer::table( 'messages' );
		if ( false === $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET attempts = attempts + 1, updated_at = %s WHERE id = %d", Repository::now(), absint( $id ) ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
			Logger::db( 'db.message_attempt' );
		}
	}

	/** Zapisuje pierwsze pewne kliknięcie linku tej wiadomości. */
	public static function note_click( $id ) {
		global $wpdb;
		$table = Installer::table( 'messages' );
		$now   = Repository::now();
		if ( false === $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET clicked_at = %s, updated_at = %s WHERE id = %d AND clicked_at IS NULL", $now, $now, absint( $id ) ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
			Logger::db( 'db.message_click' );
		}
	}

	/**
	 * Anuluje jeszcze niewysłane wiadomości rekordu (zakup, rezygnacja, nowsze zamówienie, retencja).
	 *
	 * @param int    $checkout_id ID rekordu.
	 * @param string $reason      Krótki powód (np. order_created, consent_withdrawn).
	 * @return int Liczba anulowanych wiadomości.
	 */
	public static function cancel_planned( $checkout_id, $reason ) {
		global $wpdb;
		$table = Installer::table( 'messages' );
		$rows  = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, token_hash = NULL, token_expires_at = NULL, recipient_hash = NULL, updated_at = %s WHERE checkout_id = %d AND status IN ( %s, %s )", self::CANCELLED, Repository::now(), absint( $checkout_id ), self::PLANNED, self::CLAIMED ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		if ( false === $rows ) {
			Logger::db( 'db.message_cancel', array( 'record' => $checkout_id ) );
			return 0;
		}
		if ( $rows > 0 ) {
			try {
				/**
				 * Zaplanowane wiadomości rekordu zostały anulowane (można np. usunąć własne zadania).
				 *
				 * @param int    $checkout_id ID rekordu.
				 * @param string $reason      Powód.
				 */
				do_action( 'cart_helper_messages_cancelled', absint( $checkout_id ), sanitize_key( $reason ) );
			} catch ( \Throwable $e ) {
				Logger::exception( 'hook.messages_cancelled', $e, array( 'record' => $checkout_id ) );
			}
		}
		return (int) $rows;
	}

	/** Unieważnia wszystkie linki rekordu (wycofanie zgody, anonimizacja). */
	public static function revoke_links( $checkout_id ) {
		global $wpdb;
		$ok = false !== $wpdb->update( Installer::table( 'messages' ), array( 'token_hash' => null, 'token_expires_at' => null, 'recipient_hash' => null, 'updated_at' => Repository::now() ), array( 'checkout_id' => absint( $checkout_id ) ) );
		if ( ! $ok ) {
			Logger::db( 'db.message_revoke', array( 'record' => $checkout_id ) );
		}
		// Także odciski linków sprzed ręcznego ponowienia.
		if ( false === $wpdb->delete( Installer::table( 'events' ), array( 'checkout_id' => absint( $checkout_id ), 'event_type' => Repository::EVENT_OLD_LINK ) ) ) {
			Logger::db( 'db.old_link_revoke', array( 'record' => $checkout_id ) );
			return false;
		}
		return $ok;
	}

	public static function delete_for( $checkout_id ) {
		global $wpdb;
		if ( false === $wpdb->delete( Installer::table( 'messages' ), array( 'checkout_id' => absint( $checkout_id ) ), array( '%d' ) ) ) {
			Logger::db( 'db.delete_messages', array( 'record' => $checkout_id ) );
			return false;
		}
		return true;
	}

	/**
	 * @return array|null Wiadomość o danym haszu tokenu (hash liczy Repository::hash_token).
	 */
	public static function get_by_token_hash( $hash ) {
		global $wpdb;
		$hash = strtolower( (string) $hash );
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $hash ) ) {
			return null;
		}
		$table = Installer::table( 'messages' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE token_hash = %s", $hash ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwy tabel ze stałych, wartości przez prepare().
		return $row ? $row : null;
	}

	private static function update( $id, array $fields, $log_code ) {
		global $wpdb;
		$fields['updated_at'] = Repository::now();
		$ok                   = false !== $wpdb->update( Installer::table( 'messages' ), $fields, array( 'id' => absint( $id ) ) );
		if ( ! $ok ) {
			Logger::db( $log_code );
		}
		return $ok;
	}

	/* ------------------------------------------------------------------ */
	/* Filtry wspólne dla obu rodzajów wiadomości               */
	/* ------------------------------------------------------------------ */

	/**
	 * Termin wysyłki po filtrze.
	 */
	public static function filtered_time( $timestamp, $checkout_id, $source ) {
		try {
			/**
			 * Kiedy zaplanować wysyłkę (np. przesunięcie poza godziny nocne). Nie wcześniej niż podany czas.
			 *
			 * @param int    $timestamp   Proponowany czas (UTC).
			 * @param int    $checkout_id ID rekordu.
			 * @param string $source      checkout albo pending.
			 */
			$filtered = (int) apply_filters( 'cart_helper_message_time', (int) $timestamp, (int) $checkout_id, (string) $source );
			return max( (int) $timestamp, $filtered );
		} catch ( \Throwable $e ) {
			Logger::exception( 'hook.message_time', $e, array( 'record' => $checkout_id ) );
			return (int) $timestamp;
		}
	}

	/**
	 * Czy zadanie, które właśnie ruszyło, trzeba przełożyć (np. spóźnione trafiło w godziny nocne).
	 *
	 * @return int Czas UTC, na który przełożyć, albo 0.
	 */
	public static function deferred_until( $checkout_id, $source ) {
		try {
			/**
			 * Zwróć późniejszy czas (UTC), żeby ta wiadomość nie wyszła teraz, tylko wtedy. 0: wysyłaj.
			 *
			 * @param int    $until       Domyślnie 0.
			 * @param int    $checkout_id ID rekordu.
			 * @param string $source      checkout albo pending.
			 */
			$until = (int) apply_filters( 'cart_helper_message_defer', 0, (int) $checkout_id, (string) $source );
			return $until > time() ? $until : 0;
		} catch ( \Throwable $e ) {
			Logger::exception( 'hook.message_defer', $e, array( 'record' => $checkout_id ) );
			return 0;
		}
	}

	/**
	 * Czy filtr wstrzymuje tę wiadomość. Błąd w filtrze też wstrzymuje: lepiej nie wysłać niż wysłać źle.
	 *
	 * @return string Powód albo pusty ciąg.
	 */
	public static function veto( $checkout_id, $source ) {
		try {
			/**
			 * Zwróć krótki powód (litery, cyfry, `_`), żeby ta wiadomość nie wyszła. Pusty ciąg: wysyłaj.
			 * Sprawdzane po wszystkich kontrolach wtyczki, więc filtr może tylko ograniczyć wysyłkę.
			 *
			 * @param string $reason      Domyślnie ''.
			 * @param int    $checkout_id ID rekordu.
			 * @param string $source      checkout albo pending.
			 */
			return substr( sanitize_key( (string) apply_filters( 'cart_helper_message_veto', '', (int) $checkout_id, (string) $source ) ), 0, 32 );
		} catch ( \Throwable $e ) {
			Logger::exception( 'hook.message_veto', $e, array( 'record' => $checkout_id ) );
			return 'extension_error';
		}
	}

	/**
	 * Dane wiadomości po filtrze. Linków do koszyka i rezygnacji filtr nie może podmienić ani usunąć.
	 *
	 * @param array $data Dane dla EmailTemplate::render().
	 * @return array
	 */
	public static function filtered_data( array $data, $checkout_id, $source ) {
		try {
			/**
			 * Dane wiadomości przed złożeniem treści (np. własne teksty w `texts`).
			 *
			 * @param array  $data        Dane: items, total, total_text, days, cta_url, optout_url...
			 * @param int    $checkout_id ID rekordu.
			 * @param string $source      checkout albo pending.
			 */
			$filtered = apply_filters( 'cart_helper_mail_data', $data, (int) $checkout_id, (string) $source );
		} catch ( \Throwable $e ) {
			Logger::exception( 'hook.mail_data', $e, array( 'record' => $checkout_id ) );
			return $data;
		}
		if ( ! is_array( $filtered ) ) {
			return $data;
		}
		foreach ( array( 'cta_url', 'optout_url', 'is_test' ) as $locked ) {
			if ( array_key_exists( $locked, $data ) ) {
				$filtered[ $locked ] = $data[ $locked ];
			} else {
				unset( $filtered[ $locked ] );
			}
		}
		return $filtered;
	}

	/**
	 * Ogłasza przekazanie wiadomości do transportu.
	 */
	public static function announce_sent( $checkout_id, $source ) {
		try {
			/**
			 * Wiadomość przekazana do transportu pocztowego (to nie znaczy "dostarczona").
			 *
			 * @param int    $checkout_id ID rekordu.
			 * @param string $source      checkout albo pending.
			 */
			do_action( 'cart_helper_message_sent', (int) $checkout_id, (string) $source );
		} catch ( \Throwable $e ) {
			Logger::exception( 'hook.message_sent', $e, array( 'record' => $checkout_id ) );
		}
	}
}
