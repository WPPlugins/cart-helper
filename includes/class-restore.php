<?php
/**
 * Link z wiadomości: odtworzenie koszyka (magic link) i rezygnacja.
 *
 * Zasady linku odtwarzającego:
 * - token to 32 losowe bajty (hex), w bazie tylko jego hash; w adresie nie ma e-maila,
 * - działa tylko dla rekordu `sent`/`clicked`, ze zgodą, przed wygaśnięciem i bez zakupu,
 * - każda odmowa wygląda tak samo (nie zdradza, czy token istniał, wygasł czy dotyczy zakupu),
 * - nie loguje klienta: tylko dodaje produkty do koszyka w jego sesji,
 * - ceny, nazwy i dostępność pochodzą z WooCommerce w chwili kliknięcia (CartLines),
 * - po odtworzeniu przekierowanie na koszyk (token znika z paska adresu), bez nagłówka Referer.
 *
 * Skanery poczty: otwarcie linku w pierwszej minucie po wysyłce, przez znany skaner albo zapytaniem HEAD
 * jest zapisywane jako niepewne (`link_clicked: uncertain`). Koszyk i tak się odtwarza, ale takie
 * kliknięcie nie liczy się w statystykach, dopóki z tej przeglądarki nie powstanie zamówienie
 * albo płatność. Skanerów udających zwykłą przeglądarkę po czasie nie da się rozpoznać.
 *
 * Rezygnacja: GET pokazuje przycisk potwierdzenia (skanery poczty otwierają linki same),
 * POST (przycisk albo "One-Click" z nagłówka List-Unsubscribe) wycofuje zgodę.
 *
 * @package CartHelper
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

final class Restore {

	const QUERY_RESTORE = 'cart-helper-restore';
	const QUERY_OPTOUT  = 'cart-helper-optout';
	const SESSION_KEY   = 'cart_helper_recovered_from';

	/** Ponowne czyszczenie rekordu po rezygnacji, gdy za pierwszym razem się nie udało (Action Scheduler). */
	const HOOK_OPTOUT_RETRY = 'cart_helper_optout_retry';
	const OPTOUT_RETRY      = 900; // Sekundy.

	const CLICK_GRACE = 60; // Sekundy od przekazania wiadomości, w których otwarcie linku jest niepewne.

	/** Fragmenty User-Agent skanerów poczty, podglądów linków i narzędzi (nie zwykłych przeglądarek). */
	const SCANNER_UA = '~(barracuda|mimecast|proofpoint|safelinks|messagelabs|ironport|trendmicro|fireeye|forcepoint|sophos|urlscan|virustotal|googleimageproxy|google-safety|bingpreview|skypeuripreview|slackbot|twitterbot|facebookexternalhit|discordbot|telegrambot|linkedinbot|whatsapp/|googlebot|bingbot|yandexbot|applebot|headlesschrome|phantomjs|python-requests|python-urllib|go-http-client|okhttp|apache-httpclient|libwww|curl/|wget/|crawler|spider|scanner|linkcheck)~i';

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_handle' ), 1 );
		add_action( self::HOOK_OPTOUT_RETRY, array( __CLASS__, 'retry_optout' ), 10, 4 );
	}

	public static function restore_url( $token ) {
		return add_query_arg( self::QUERY_RESTORE, rawurlencode( (string) $token ), home_url( '/' ) );
	}

	public static function optout_url( $token ) {
		return add_query_arg( self::QUERY_OPTOUT, rawurlencode( (string) $token ), home_url( '/' ) );
	}

	public static function maybe_handle() {
		// phpcs:disable WordPress.Security.NonceVerification -- tokenem jest sam sekretny link.
		if ( isset( $_GET[ self::QUERY_RESTORE ] ) ) {
			self::prepare_response();
			self::handle_restore( self::read_token( sanitize_text_field( wp_unslash( $_GET[ self::QUERY_RESTORE ] ) ) ) );
		} elseif ( isset( $_GET[ self::QUERY_OPTOUT ] ) ) {
			self::prepare_response();
			self::handle_optout( self::read_token( sanitize_text_field( wp_unslash( $_GET[ self::QUERY_OPTOUT ] ) ) ) );
		}
		// phpcs:enable
	}

	/* ------------------------------------------------------------------ */
	/* Odtworzenie koszyka                                                 */
	/* ------------------------------------------------------------------ */

	private static function handle_restore( $token ) {
		$row = '' !== $token ? Repository::get_by_token_hash( Repository::hash_token( $token ) ) : null;
		if ( ! $row || ! self::usable( $row ) ) {
			self::refuse();
		}

		$lines = CartLines::resolve( Repository::get_cart_items( $row ) );
		if ( ! $lines ) {
			self::note_dead_click( (int) $row['id'] );
			self::refuse( __( 'The products from this cart are no longer available in the store.', 'cart-helper' ) );
		}

		if ( ! function_exists( 'WC' ) || ! WC()->session || ! WC()->cart ) {
			wc_load_cart();
		}
		if ( ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}

		$problems = count( Repository::get_cart_items( $row ) ) - count( $lines );
		$present  = 0;
		foreach ( $lines as $line ) {
			$cart_id = WC()->cart->generate_cart_id( $line['product_id'], $line['variation_id'], $line['variation'] );
			if ( WC()->cart->find_product_in_cart( $cart_id ) ) {
				++$present; // Produkt już jest w koszyku tej sesji: nie dublujemy ilości.
				continue;
			}
			try {
				$added = WC()->cart->add_to_cart( $line['product_id'], $line['quantity'], $line['variation_id'], $line['variation'] );
			} catch ( \Throwable $e ) {
				Logger::exception( 'restore.add_to_cart', $e, array( 'record' => $row['id'] ) );
				$added = false;
			}
			if ( $added ) {
				++$present;
			} else {
				++$problems;
			}
		}

		if ( 0 === $present ) {
			self::note_dead_click( (int) $row['id'] );
			self::refuse( __( 'The products from this cart are no longer available in the store.', 'cart-helper' ) );
		}
		if ( $problems > 0 ) {
			wc_add_notice( __( 'Some of the products from the previous cart are no longer available.', 'cart-helper' ), 'notice' );
		}

		if ( self::record_click( $row, 'restored' ) ) {
			Repository::update_status( (int) $row['id'], Status::CLICKED, 'link' );
		}
		if ( Settings::click_tracking() ) {
			WC()->session->set( self::SESSION_KEY, (int) $row['id'] ); // Dla Etapu 6: który rekord odzyskał ten koszyk.
		}
		try {
			/**
			 * Koszyk został odtworzony linkiem z wiadomości, tuż przed przekierowaniem.
			 *
			 * @param int $id ID rekordu.
			 */
			do_action( 'cart_helper_cart_restored', (int) $row['id'] );
		} catch ( \Throwable $e ) {
			Logger::exception( 'hook.cart_restored', $e, array( 'record' => $row['id'] ) );
		}

		/**
		 * Dokąd wysłać klienta po odtworzeniu koszyka.
		 *
		 * @param string $url Domyślnie strona koszyka.
		 * @param int    $id  ID rekordu.
		 */
		wp_safe_redirect( apply_filters( 'cart_helper_restore_redirect', wc_get_cart_url(), (int) $row['id'] ) );
		exit;
	}

	/** Kliknięcie bez skutku (produktów już nie ma): zapisywane tylko przy włączonym pomiarze. */
	private static function note_dead_click( $id ) {
		if ( Settings::click_tracking() ) {
			Repository::add_event( $id, 'link_clicked', array( 'result' => 'cart_unavailable' ) );
		}
	}

	/**
	 * Zapisuje kliknięcie linku jako pewne albo niepewne.
	 *
	 * @param array  $row    Rekord.
	 * @param string $result Wynik pewnego kliknięcia: restored albo to_payment.
	 * @return bool Czy kliknięcie jest pewne (tylko wtedy rekord dostaje status `clicked`). Przy wyłączonym
	 *              pomiarze nic nie zapisujemy i odpowiadamy false.
	 */
	public static function record_click( array $row, $result ) {
		if ( ! Settings::click_tracking() ) {
			return false;
		}
		$doubt = self::click_doubt( (int) $row['id'] );
		if ( '' === $doubt ) {
			if ( ! empty( $row['message_id'] ) ) {
				Messages::note_click( (int) $row['message_id'] );
			}
			Repository::add_event( (int) $row['id'], 'link_clicked', array( 'result' => $result ) );
			return true;
		}
		Repository::add_event( (int) $row['id'], 'link_clicked', array( 'result' => 'uncertain', 'detail' => $doubt ) );
		return false;
	}

	/**
	 * Potwierdza człowieka po niepewnym kliknięciu (zamówienie albo płatność z tej przeglądarki).
	 */
	public static function confirm_click( $id ) {
		if ( ! Settings::click_tracking() ) {
			return;
		}
		$row = Repository::get( $id );
		if ( ! $row || ! Repository::has_event( (int) $row['id'], 'link_clicked', 'uncertain' ) || Repository::has_event( (int) $row['id'], 'link_confirmed', 'confirmed' ) ) {
			return;
		}
		Repository::add_event( (int) $row['id'], 'link_confirmed', array( 'result' => 'confirmed' ) );
		if ( Status::SENT === $row['status'] ) {
			Repository::update_status( (int) $row['id'], Status::CLICKED, 'link' );
		}
	}

	/**
	 * @return string '' (zwykłe kliknięcie), head, scanner albo too_soon.
	 */
	private static function click_doubt( $id ) {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'HEAD' === $method ) {
			return 'head';
		}
		$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		if ( '' === $agent || preg_match( self::SCANNER_UA, $agent ) ) {
			return 'scanner';
		}
		/**
		 * Ile sekund po wysyłce otwarcie linku uznajemy za niepewne (0 wyłącza tę regułę).
		 *
		 * @param int $seconds Domyślnie 60.
		 */
		$grace = max( 0, (int) apply_filters( 'cart_helper_click_grace_seconds', self::CLICK_GRACE ) );
		if ( 0 === $grace ) {
			return '';
		}
		$sent_at = 0;
		foreach ( Repository::get_events( $id ) as $event ) {
			if ( 'send_attempt' === $event['event_type'] && 'handed_to_transport' === $event['result'] ) {
				$sent_at = (int) strtotime( $event['created_at'] . ' UTC' ); // Ostatnia wysyłka (np. ponowiona ręcznie).
			}
		}
		return ( $sent_at && ( time() - $sent_at ) < $grace ) ? 'too_soon' : '';
	}

	/**
	 * Czy rekord nadal może odtworzyć koszyk. Każdy powód odmowy kończy się tym samym komunikatem.
	 */
	private static function usable( array $row ) {
		if ( Status::SOURCE_CHECKOUT !== $row['source'] ) {
			return false;
		}
		if ( ! in_array( $row['status'], array( Status::SENT, Status::CLICKED ), true ) ) {
			// Przerwana wysyłka o nieznanym wyniku: mail mógł dojść, więc jego link ma działać.
			$message = Status::SUPPRESSED === $row['status'] && ! empty( $row['message_id'] ) ? Messages::get_by_id( (int) $row['message_id'] ) : null; // Wiadomość, z której pochodzi link.
			if ( ! $message || Messages::UNKNOWN !== $message['status'] ) {
				return false;
			}
		}
		if ( self::other_mailbox( $row ) ) {
			return false; // Adres w rekordzie się zmienił: odbiorca starego linku nie dostaje nowego koszyka.
		}
		if ( null !== $row['anonymized_at'] || ! Repository::may_contact( $row ) || empty( $row['token_expires_at'] ) ) {
			return false;
		}
		if ( (int) strtotime( $row['token_expires_at'] . ' UTC' ) <= time() ) {
			return false;
		}
		return '' === Abandonment::order_reason( $row ); // Kupione, anulowane albo w trakcie: link nie działa.
	}

	/* ------------------------------------------------------------------ */
	/* Rezygnacja                                                          */
	/* ------------------------------------------------------------------ */

	private static function handle_optout( $token ) {
		$row = '' !== $token ? Repository::get_by_token_hash( Repository::hash_token( $token ) ) : null;
		if ( ! $row && '' !== $token ) {
			$row = Repository::get_by_old_link( Repository::hash_token( $token ) ); // Link sprzed ręcznego ponowienia.
		}
		if ( ! $row || null !== $row['anonymized_at'] ) {
			self::refuse();
		}
		if ( Status::SOURCE_PENDING === $row['source'] ) {
			PendingReminder::handle_optout( $row, $token ); // Przypomnienie o nieopłaconym zamówieniu ma własną rezygnację.
		}

		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- tokenem jest sam sekretny link.
			// Link dotyczy skrzynki, na którą poszedł, także gdy w rekordzie jest już inny adres.
			$done = self::other_mailbox( $row ) ? self::opt_out_recipient( $row ) : self::opt_out_address( $row );
			if ( ! $done ) {
				self::optout_failed();
			}
			wp_die(
				'<p>' . esc_html__( 'Done. We have stopped the cart reminders for this email address and deleted the saved address and cart.', 'cart-helper' ) . '</p>',
				esc_html__( 'Opt-out saved', 'cart-helper' ),
				array(
					'response'  => 200,
					'link_url'  => esc_url( home_url( '/' ) ),
					'link_text' => esc_html__( 'Go to the store', 'cart-helper' ),
				)
			);
		}

		wp_die(
			'<p>' . esc_html__( 'Do you want to stop cart reminders to this email address?', 'cart-helper' ) . '</p>'
			. '<form method="post" action="' . esc_url( self::optout_url( $token ) ) . '"><p><button type="submit" class="button" name="confirm" value="1">'
			. esc_html__( 'Yes, unsubscribe', 'cart-helper' ) . '</button></p></form>',
			esc_html__( 'Unsubscribe', 'cart-helper' ),
			array(
				'response'  => 200,
				'link_url'  => esc_url( home_url( '/' ) ),
				'link_text' => esc_html__( 'No, go to the store', 'cart-helper' ),
			)
		);
	}

	/** Czy link poszedł na inny adres niż ten w rekordzie. Linki bez zapisu odbiorcy (starsze) = nie. */
	private static function other_mailbox( array $row ) {
		$bound = isset( $row['recipient_hash'] ) ? (string) $row['recipient_hash'] : '';
		return '' !== $bound && ! hash_equals( $bound, Optouts::cart_hash( $row['email'] ) );
	}

	/**
	 * Rezygnacja z linku (sekretny link = właściciel skrzynki): kończy wszystkie zapisy koszyków z tym adresem
	 * i w sklepach, które używały trybu bez pola zgody, zapamiętuje sprzeciw dla przyszłych zapisów bez zgody.
	 * Późniejsza własnoręczna zgoda w nowym zakupie nadal działa.
	 *
	 * @param array $row Rekord z linku.
	 * @return bool Czy wszystko udało się zapisać.
	 */
	private static function opt_out_address( array $row ) {
		$email = (string) $row['email'];
		$mark  = Capture::arrived_ms();
		$ok    = self::apply_optout( $email, $row, $mark );
		if ( ! $ok ) {
			self::schedule_optout( (int) $row['id'], Optouts::cart_hash( $email ), $mark, 1 ); // Ponawiamy dla całego adresu.
		}
		return $ok;
	}

	/**
	 * Rekord z linku ma już inny adres: rezygnacja dotyczy odbiorcy wiadomości i jego pozostałych koszyków.
	 *
	 * @param array $row Rekord z linku.
	 * @return bool Czy wszystko udało się zapisać.
	 */
	private static function opt_out_recipient( array $row ) {
		$hash = (string) $row['recipient_hash'];
		$mark = Capture::arrived_ms();
		$ok   = self::apply_optout_hash( $hash, $mark );
		if ( ! $ok ) {
			self::schedule_optout( (int) $row['id'], $hash, $mark, 1 );
		}
		return $ok;
	}

	/**
	 * Rezygnacja, gdy znamy tylko odcisk adresu. Znacznik zapisujemy z samego odcisku, więc działa także, gdy
	 * adresu nie ma już w żadnym koszyku.
	 *
	 * @param string $hash Odcisk adresu.
	 * @param int    $mark Czas rezygnacji (ms).
	 * @return bool Czy wszystko udało się zapisać.
	 */
	private static function apply_optout_hash( $hash, $mark ) {
		$marked = Optouts::link_optout_hash( $hash, $mark );
		if ( ! ConsentState::wait_for_send( $hash ) ) {
			return false;
		}
		$email = Repository::email_by_hash( $hash );
		if ( null === $email ) {
			return false;
		}
		return ( '' === $email || self::apply_optout( $email, null, $mark ) ) && $marked;
	}

	/**
	 * Jedna próba rezygnacji dla całego adresu. Znacznik i lista rekordów muszą się udać, zanim cokolwiek wyczyścimy.
	 *
	 * @param string     $email Adres.
	 * @param array|null $own   Rekord z linku albo null, gdy ma już inny adres albo jest wyczyszczony.
	 * @param int        $mark  Czas rezygnacji (ms).
	 * @return bool Czy wszystko udało się zapisać.
	 */
	private static function apply_optout( $email, $own, $mark ) {
		// Najpierw: otwarty checkout nie zapisze adresu ponownie ze starego zaznaczenia.
		$marked     = Optouts::mark_link_optout( $email, $mark );
		// Wiadomość, która właśnie wychodzi: potwierdzamy dopiero po niej. Rekordów jeszcze nie ruszamy, więc link
		// działa i można ponowić.
		if ( '' !== (string) $email && ! ConsentState::wait_for_send( Optouts::cart_hash( $email ) ) ) {
			return false;
		}
		$found      = Repository::find_by_email( $email );
		$rows       = $own ? array( (int) $own['id'] => $own ) : array();
		$any_notice = $own && Repository::is_notice( $own );
		foreach ( (array) $found as $other ) {
			if ( Status::SOURCE_CHECKOUT === $other['source'] && Repository::may_contact( $other ) ) {
				$rows[ (int) $other['id'] ] = $other;
				$any_notice                 = $any_notice || Repository::is_notice( $other );
			}
		}
		// Przy każdej porażce rekordy i link zostają, żeby dało się ponowić; czekające wiadomości i tak anulujemy.
		if ( ! $marked || null === $found || ! Optouts::remember( $email, $any_notice ) ) {
			self::cancel_older( $rows, $mark, $marked );
			return false;
		}
		// Rekord z linkiem na końcu i tylko, gdy reszta się udała: po jego wyłączeniu link przestaje działać.
		$own_id = $own ? (int) $own['id'] : 0;
		if ( $own ) {
			unset( $rows[ $own_id ] );
			$rows[ $own_id ] = $own;
		}
		$ok = true;
		foreach ( $rows as $id => $one ) {
			if ( $id === $own_id && ! $ok ) {
				break;
			}
			$saved = self::clear_opted_out( $one, $mark );
			if ( is_wp_error( $saved ) ) {
				Logger::wp_error( 'restore.optout', $saved, array( 'record' => $one['id'] ) );
				$ok = false;
			}
		}
		if ( ! $ok ) {
			self::cancel_older( $rows, $mark );
		}
		return $ok;
	}

	/**
	 * Czy rekord zmienił się tak, że rezygnacja go nie dotyczy: inny adres albo zgoda dana po niej.
	 *
	 * @param array $seen  Rekord odczytany przy rezygnacji.
	 * @param array $fresh Ten sam rekord teraz.
	 * @param int   $mark  Czas rezygnacji (ms).
	 */
	private static function newer_than_optout( array $seen, array $fresh, $mark ) {
		if ( strtolower( trim( (string) $fresh['email'] ) ) !== strtolower( trim( (string) $seen['email'] ) ) ) {
			return true;
		}
		return Optouts::consent_after( isset( $fresh['consent_at'] ) ? $fresh['consent_at'] : null, $mark );
	}

	/**
	 * Anuluje czekające wiadomości, gdy rekordów nie udało się wyczyścić. Bez znacznika rezygnacji zakłada też
	 * blokadę wysyłki: koszyk jeszcze aktywny nie ma czego anulować, a mógłby trafić do kolejki przed ponowieniem.
	 * Sprawdzenie adresu i decyzji oraz anulowanie idą pod blokadą rekordu, tą samą co zapis z checkoutu.
	 * Nowszych zapisów nie rusza. Po błędzie odczytu niczego nie zgaduje: wysyłkę wstrzymuje znacznik rezygnacji.
	 *
	 * @param array[] $rows   Rekordy odczytane przy rezygnacji.
	 * @param int     $mark   Czas rezygnacji (ms).
	 * @param bool    $marked Czy znacznik rezygnacji jest w bazie.
	 */
	private static function cancel_older( array $rows, $mark, $marked = true ) {
		foreach ( $rows as $seen ) {
			$id   = (int) $seen['id'];
			$done = Repository::locked(
				$id,
				function () use ( $id, $seen, $mark, $marked ) {
					global $wpdb;
					$fresh = Repository::get( $id );
					if ( ! $fresh && '' !== (string) $wpdb->last_error ) {
						return false;
					}
					if ( ! $fresh || ! self::newer_than_optout( $seen, $fresh, $mark ) ) {
						Messages::cancel_planned( $id, 'opted_out' );
						if ( ! $marked ) {
							Repository::hold_optout( $id, Optouts::cart_hash( $seen['email'] ), $mark );
						}
					}
					return true;
				}
			);
			if ( true !== $done && ! $marked ) {
				Repository::hold_optout( $id, Optouts::cart_hash( $seen['email'] ), $mark );
			}
		}
	}

	private static function schedule_optout( $id, $hash, $mark, $attempt ) {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! as_schedule_single_action( time() + self::OPTOUT_RETRY, self::HOOK_OPTOUT_RETRY, array( (int) $id, (string) $hash, (int) $mark, (int) $attempt ), 'cart-helper' ) ) {
			Logger::error( 'task.schedule', 'could not schedule the retry of an opt-out', array( 'record' => $id ) );
		}
	}

	/**
	 * Ponawia rezygnację dla całego adresu, z jej pierwotnym czasem. Nowszych zapisów i zgód nie rusza.
	 *
	 * @param int    $id      Rekord z linku.
	 * @param string $hash    Odcisk adresu, którego dotyczy rezygnacja.
	 * @param int    $mark    Czas rezygnacji (ms).
	 * @param int    $attempt Numer próby.
	 */
	public static function retry_optout( $id, $hash, $mark, $attempt = 1 ) {
		global $wpdb;
		$row  = Repository::get( (int) $id );
		$read = (bool) $row || '' === (string) $wpdb->last_error;
		if ( $row && Optouts::cart_hash( $row['email'] ) === (string) $hash ) {
			$marked = Optouts::link_optout_hash( (string) $hash, (int) $mark ); // Przed czyszczeniem czegokolwiek.
			$done   = self::apply_optout( (string) $row['email'], Repository::may_contact( $row ) ? $row : null, (int) $mark ) && $marked;
		} else {
			$done = self::apply_optout_hash( (string) $hash, (int) $mark ) && $read;
		}
		if ( ! $done && (int) $attempt < 5 ) {
			self::schedule_optout( $id, $hash, $mark, (int) $attempt + 1 );
		}
	}

	/**
	 * Czyści jeden rekord po rezygnacji. Pod blokadą rekordu i na świeżym odczycie: checkout mógł w tym czasie
	 * zapisać w nim inny adres albo zgodę daną już po rezygnacji, a tych nie ruszamy.
	 *
	 * @param array $seen Rekord odczytany przed czyszczeniem.
	 * @param int   $mark Czas tej rezygnacji (ms).
	 * @return mixed|\WP_Error 'skipped' (dane są nowsze, zostają), inny wynik = wyczyszczono, WP_Error = błąd.
	 */
	private static function clear_opted_out( array $seen, $mark ) {
		$result = Repository::locked(
			(int) $seen['id'],
			function () use ( $seen, $mark ) {
				global $wpdb;
				$fresh = Repository::get( (int) $seen['id'] );
				if ( ! $fresh ) {
					return '' === (string) $wpdb->last_error ? true : new \WP_Error( 'cart_helper_db', 'Could not read the checkout.' );
				}
				if ( self::newer_than_optout( $seen, $fresh, $mark ) ) {
					return 'skipped';
				}
				return Repository::save_checkout(
					array(
						'checkout_key' => $fresh['checkout_key'],
						'consent'      => 0, // Czyści e-mail, koszyk i token, wyciszając rekord.
					)
				);
			}
		);
		return null === $result ? new \WP_Error( 'cart_helper_db', 'Could not lock the checkout.' ) : $result;
	}

	/** Strona, gdy rezygnacji nie udało się zapisać (obie ścieżki: koszyk i płatność). */
	public static function optout_failed() {
		wp_die(
			'<p>' . esc_html__( 'We could not save your choice. Please try again in a moment.', 'cart-helper' ) . '</p>',
			esc_html__( 'Unsubscribe', 'cart-helper' ),
			array( 'response' => 500 )
		);
	}

	/* ------------------------------------------------------------------ */

	/**
	 * Token ma dokładnie 64 znaki hex. Wszystko inne to pusty ciąg (potem zwykła odmowa).
	 */
	public static function read_token( $value ) {
		$value = is_string( $value ) ? strtolower( trim( $value ) ) : '';
		return preg_match( '/^[a-f0-9]{64}$/', $value ) ? $value : '';
	}

	/**
	 * Strona z tokenem w adresie: bez cache, bez indeksowania, bez Referer.
	 */
	public static function prepare_response() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- nazwa narzucona przez wtyczki pamięci podręcznej.
			define( 'DONOTCACHEPAGE', true );
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- nazwa narzucona przez wtyczki pamięci podręcznej.
		do_action( 'litespeed_control_set_nocache', 'cart-helper' );
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Robots-Tag: noindex, nofollow' );
	}

	/**
	 * Jedna, taka sama odmowa dla błędnego, wygasłego i już użytego (kupionego) linku.
	 */
	public static function refuse( $message = '' ) {
		if ( '' === $message ) {
			$message = __( 'This link is invalid or has expired.', 'cart-helper' );
		}
		wp_die(
			'<p>' . esc_html( $message ) . '</p>',
			esc_html__( 'Link unavailable', 'cart-helper' ),
			array(
				'response'  => 404,
				'link_url'  => esc_url( home_url( '/' ) ),
				'link_text' => esc_html__( 'Go to the store', 'cart-helper' ),
			)
		);
	}
}
