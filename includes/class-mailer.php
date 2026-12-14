<?php
/**
 * Wysyłka wiadomości "Wróć do koszyka".
 *
 * Droga rekordu: `abandoned` -> (kolejka) `queued` -> (wysłano do transportu) `sent` -> (klik) `clicked`.
 *
 * Bezpieczniki, wszystkie naraz:
 * - jeden przełącznik wysyłki w Ustawieniach (domyślnie włączony), trybu testowego nie ma,
 * - do klienta wiadomość wychodzi tylko przy włączonej wysyłce i bez blokady kopii sklepu (`Guard`),
 * - limit wiadomości na godzinę dla całego sklepu (`Guard::reserve_send()`),
 * - wiadomość testowa idzie wyłącznie na zapisany adres testowy, nigdy na adres z żądania ani z rekordu,
 * - tuż przed wysyłką wszystko sprawdzamy od nowa: zgoda, status, zakup, duplikat, dostępność produktów,
 * - token zajmujemy zapisem warunkowym, więc ten sam rekord nie dostanie dwóch wiadomości,
 * - po złożeniu treści, tuż przed `wp_mail()`, jeszcze raz czytamy rekord i zamówienia (`last_check()`),
 * - przerwane zadanie: przed pocztą wraca do kolejki, w trakcie wysyłki nie jest ponawiane (`recover_stuck()`).
 *
 * `wp_mail()` zwracające true znaczy "przekazano do transportu", nie "dostarczono".
 * Do rejestru (tabela zdarzeń) nie trafiają e-maile ani tokeny.
 *
 * @package CartHelper
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

final class Mailer {

	const HOOK_QUEUE  = 'cart_helper_retry_queue';
	const QUEUE_RETRY = 900; // Sekundy.
	const HOOK_SEND    = 'cart_helper_send_cart_message';
	const GROUP        = 'cart-helper';

	/** Nazwa zadania z wersji do 1.0.10: zadanie z jednym argumentem (ID rekordu) wykonuje `run_legacy_send()`. */
	const LEGACY_HOOK_SEND = 'cart_helper_send_email';
	const MAX_ATTEMPTS = 3;
	const RETRY_DELAY  = 900; // Sekundy.

	const MAX_QUEUE_AGE = 172800; // 2 dni: starszego przypomnienia po przerwie już nie wysyłamy.
	const STUCK_AFTER   = 900;    // Sekundy: tyle bez zmiany znaczy, że zadanie z zajętą wiadomością przerwano.

	/** Czas wyłączenia wtyczki: wiadomości czekających sprzed niego nie wysyłamy po ponownym włączeniu. */
	const OPTION_REQUEUE_AFTER = 'cart_helper_requeue_after';

	public static function init() {
		add_action( 'cart_helper_checkout_abandoned', array( __CLASS__, 'on_abandoned' ) );
		add_action( self::HOOK_QUEUE, array( __CLASS__, 'retry_queue' ) );
		add_action( self::HOOK_SEND, array( __CLASS__, 'run_send' ), 10, 1 );
		add_action( self::LEGACY_HOOK_SEND, array( __CLASS__, 'run_legacy_send' ), 10, 10 );
		// Co 15 minut: także gdy blokadę zdjął filtr albo stała w wp-config.php, a nie przycisk w panelu.
		add_action( Abandonment::HOOK_SWEEP, array( __CLASS__, 'recover_stuck' ), 9 ); // Przed odtwarzaniem zadań.
		add_action( Abandonment::HOOK_SWEEP, array( __CLASS__, 'requeue_waiting' ) );
		add_action( Abandonment::HOOK_SWEEP, array( __CLASS__, 'requeue_abandoned' ) );
	}

	/**
	 * Porządkuje wiadomości po przerwanych zadaniach. Przerwana przed pocztą wraca do kolejki. Przerwana w trakcie
	 * wysyłki dostaje stan `unknown` i automat jej nie ponawia: mail mógł już dojść.
	 *
	 * @return int Liczba uporządkowanych wiadomości.
	 */
	public static function recover_stuck() {
		if ( ! Installer::ready() ) {
			return 0;
		}
		$before = gmdate( 'Y-m-d H:i:s', time() - self::STUCK_AFTER );
		$done   = 0;
		foreach ( Messages::stuck( $before ) as $message ) {
			$id      = (int) $message['checkout_id'];
			$pending = Status::SOURCE_PENDING === $message['source'];
			if ( Messages::CLAIMED === $message['status'] ) {
				if ( ! Messages::recover_claimed( (int) $message['id'], $before ) ) {
					continue;
				}
				++$done; // Zadanie zaplanuje `requeue_waiting()`.
				continue;
			}
			if ( ! Messages::mark_unknown( (int) $message['id'], $message['status'], $before ) ) {
				continue;
			}
			++$done;
			Repository::add_event( $id, 'send_attempt', self::attempt_event( 'unknown' ) );
			Logger::warning( 'mail.unknown', 'sending was interrupted: it is not known whether the message left, it will not be sent again automatically', array( 'record' => $id ) );
			if ( ! $pending && '' !== (string) $message['email'] ) {
				Guard::note_address( $message['email'] ); // Mogła dojść, więc liczy się do limitu na adres.
			}
			if ( Status::QUEUED === $message['record_status'] ) {
				self::close_queued( $id, Status::SUPPRESSED, 'send_unknown' );
			}
		}
		return $done;
	}

	/**
	 * Odtwarza zadania rekordów `queued`, które go nie mają (nieudane planowanie, blokada kopii sklepu, przerwany
	 * proces). Zbyt stare (`MAX_QUEUE_AGE` albo sprzed wyłączenia wtyczki) są wyciszane z powodem `stale`.
	 * Przed samą wysyłką `process_send()` i tak sprawdza wszystko od nowa.
	 *
	 * @return int Liczba nowo zaplanowanych zadań.
	 */
	public static function requeue_waiting() {
		if ( ! Installer::ready() || Guard::sending_blocked() || ! function_exists( 'as_has_scheduled_action' ) ) {
			return 0;
		}
		$oldest  = max( time() - self::MAX_QUEUE_AGE, (int) get_option( self::OPTION_REQUEUE_AFTER, 0 ) );
		$planned = 0;
		$after   = 0;
		for ( $page = 0; $page < 10 && $planned < 200; $page++ ) {
			$rows = Repository::queued_rows( $after );
			foreach ( $rows as $row ) {
				$id      = (int) $row['id'];
				$after   = $id;
				$pending = Status::SOURCE_PENDING === $row['source'];
				$state   = (string) $row['message_status'];
				// Zajętymi i w trakcie wysyłki (także ze śladem starszej wersji) zajmuje się `recover_stuck()`.
				if ( Messages::CLAIMED === $state || Messages::SENDING === $state || ( Messages::PLANNED === $state && null !== $row['message_token'] ) ) {
					continue;
				}
				// Wiadomość ma już wynik, a rekord został w kolejce (przerwane zadanie): domykamy rekord, nic nie wysyłamy.
				if ( Messages::SENT === $state ) {
					self::close_queued( $id, Status::SENT, 'email' );
					continue;
				}
				if ( Messages::UNKNOWN === $state || Messages::CANCELLED === $state ) {
					self::close_queued( $id, Status::SUPPRESSED, Messages::UNKNOWN === $state ? 'send_unknown' : 'cancelled' );
					continue;
				}
				if ( $pending && '' !== $state && null === $row['scheduled_at'] ) {
					continue; // Powstał przy ręcznym przypomnieniu, które się nie udało: automat go nie planował.
				}
				if ( $pending ? PendingReminder::has_task( $id ) : self::has_task( $id ) ) {
					continue;
				}
				$due   = empty( $row['scheduled_at'] ) ? 0 : (int) strtotime( $row['scheduled_at'] . ' UTC' ); // Samo ' UTC' znaczyłoby "teraz".
				$since = (string) ( ! $pending && ! empty( $row['abandoned_at'] ) ? $row['abandoned_at'] : $row['created_at'] );
				if ( max( $due, (int) strtotime( $since . ' UTC' ) ) < $oldest ) {
					if ( self::close_queued( $id, Status::SUPPRESSED, 'stale' ) ) {
						Repository::add_event( $id, 'send_skipped', array( 'result' => 'stale' ) );
					}
					continue;
				}
				$when = max( time(), $due ); // Termin w przyszłości zostaje.
				if ( $pending ? PendingReminder::schedule( $id, $when ) : self::schedule( $id, $when ) ) {
					++$planned;
				}
			}
			if ( count( $rows ) < 200 ) {
				break;
			}
		}
		return $planned;
	}

	private static function close_queued( $id, $status, $detail ) {
		$changed = Repository::update_status( $id, $status, $detail );
		if ( is_wp_error( $changed ) ) {
			Logger::wp_error( 'mail.requeue', $changed, array( 'record' => $id ) );
			return false;
		}
		return true;
	}

	/**
	 * Zapisuje (raz na rekord), że zadanie wysyłki trafiło na blokadę. Zadanie odtworzy `requeue_waiting()`.
	 */
	public static function note_blocked( $id ) {
		if ( ! Repository::has_event( $id, 'send_skipped', 'sending_blocked' ) ) {
			Repository::add_event( $id, 'send_skipped', array( 'result' => 'sending_blocked' ) );
		}
	}

	/**
	 * Czy wiadomości mogą wychodzić do klientów: wysyłka włączona w Ustawieniach i brak blokady kopii sklepu.
	 */
	public static function is_live() {
		return Settings::automation_enabled() && ! Guard::sending_blocked();
	}

	/* ------------------------------------------------------------------ */
	/* Kolejka                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Rekord uznany za porzucony (akcja z Etapu 3). Przy wyłączonej wysyłce albo zablokowanej kopii sklepu
	 * rekord zostaje `abandoned`, a w rejestrze jest wpis, dlaczego nic nie wyszło.
	 * Rekordy z tego okresu nie są nadrabiane po włączeniu wysyłki (nikt nie dostanie starego przypomnienia).
	 */
	public static function on_abandoned( $id ) {
		try {
			$id = absint( $id );
			if ( ! Settings::automation_enabled() || ! Settings::cart_enabled() ) {
				Repository::add_event( $id, 'send_skipped', array( 'result' => 'automation_off' ) );
				return;
			}
			if ( Guard::sending_blocked() ) {
				Repository::add_event( $id, 'send_skipped', array( 'result' => 'sending_blocked' ) );
				return;
			}
			$queued = Repository::update_status( $id, Status::QUEUED, 'automation' );
			if ( true === $queued ) {
				self::schedule( $id, time() );
			} else {
				Logger::wp_error( 'mail.queue', $queued, array( 'record' => $id ) );
				// Bez tego rekord zostałby w `abandoned` na zawsze: zamiatacz tego stanu nie rusza.
				if ( ! function_exists( 'as_schedule_single_action' ) || ! as_schedule_single_action( time() + self::QUEUE_RETRY, self::HOOK_QUEUE, array( $id ), self::GROUP ) ) {
					Logger::error( 'task.schedule', 'could not schedule the retry of the queue; the next sweep will pick the record up', array( 'record' => $id ) );
				}
			}
		} catch ( \Throwable $e ) {
			Logger::exception( 'mail.queue', $e, array( 'record' => $id ) ); // Przejście do porzuconych jest już zapisane; kolejki nie wywracamy.
		}
	}

	/** Ponawia wstawienie do kolejki po błędzie zapisu. Starych porzuceń nie nadrabia. */
	public static function retry_queue( $id ) {
		$row = Repository::get( absint( $id ) );
		if ( $row && Status::ABANDONED === $row['status'] && (int) strtotime( $row['abandoned_at'] . ' UTC' ) >= time() - self::MAX_QUEUE_AGE ) {
			self::on_abandoned( $row['id'] );
		}
	}

	/**
	 * Odzyskuje porzucone koszyki, które nie trafiły do kolejki, choć nic o tym nie zdecydowało (nieudany zapis
	 * i nieudane zaplanowanie ponowienia). Wyłączona wysyłka i blokada kopii sklepu zostawiają wpis
	 * `send_skipped`, więc tych nie nadrabia. Starych porzuceń też nie.
	 *
	 * @return int Liczba obsłużonych rekordów.
	 */
	public static function requeue_abandoned() {
		if ( ! Installer::ready() ) {
			return 0;
		}
		$oldest = max( time() - self::MAX_QUEUE_AGE, (int) get_option( self::OPTION_REQUEUE_AFTER, 0 ) );
		$ids    = Repository::ids_abandoned_unhandled( gmdate( 'Y-m-d H:i:s', $oldest ), gmdate( 'Y-m-d H:i:s', time() - self::QUEUE_RETRY ) );
		$done   = 0;
		foreach ( $ids as $id ) {
			if ( ! function_exists( 'as_has_scheduled_action' ) || ! as_has_scheduled_action( self::HOOK_QUEUE, array( $id ), self::GROUP ) ) {
				self::on_abandoned( $id );
				++$done;
			}
		}
		return $done;
	}

	/**
	 * Planuje wysyłkę wiadomości o koszyku (ta wtyczka wysyła jedną wiadomość na rekord).
	 *
	 * @param int $id        ID rekordu.
	 * @param int $timestamp Czas wysyłki (UTC).
	 */
	public static function schedule( $id, $timestamp ) {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			Logger::error( 'task.schedule', 'Action Scheduler is not available: the cart message was not scheduled', array( 'record' => $id ) );
			return false;
		}
		$timestamp = Messages::filtered_time( $timestamp, $id, Status::SOURCE_CHECKOUT );
		if ( Installer::ready() ) {
			Messages::ensure( $id, $timestamp );
		}
		$scheduled = (bool) as_schedule_single_action( (int) $timestamp, self::HOOK_SEND, array( absint( $id ) ), self::GROUP );
		if ( ! $scheduled ) {
			Logger::error( 'task.schedule', 'could not schedule the cart message', array( 'record' => $id ) );
		}
		return $scheduled;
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
		return self::unschedule_hook_single_arg( self::LEGACY_HOOK_SEND );
	}

	/**
	 * Zdejmuje oczekujące zadania danego haka, które mają dokładnie jeden argument (ID rekordu). Zadań z innymi argumentami nie ruszamy.
	 *
	 * @param string $hook Nazwa haka w grupie wtyczki.
	 * @return int Liczba zdjętych zadań.
	 */
	public static function unschedule_hook_single_arg( $hook ) {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! function_exists( 'as_unschedule_action' ) ) {
			return 0;
		}
		$done   = 0;
		$offset = 0;
		do {
			$ids = as_get_scheduled_actions( array( 'hook' => $hook, 'group' => self::GROUP, 'status' => \ActionScheduler_Store::STATUS_PENDING, 'per_page' => 100, 'offset' => $offset ), 'ids' );
			$cut = 0;
			foreach ( (array) $ids as $action_id ) {
				$action = \ActionScheduler::store()->fetch_action( $action_id );
				$args   = is_object( $action ) && method_exists( $action, 'get_args' ) ? $action->get_args() : array();
				if ( 1 === count( $args ) && as_unschedule_action( $hook, $args, self::GROUP ) ) {
					++$cut;
				}
			}
			$done   += $cut;
			$offset += count( (array) $ids ) - $cut; // Zdjęte zadania znikają z listy, więc przesuwamy się tylko o te, które zostały (cudze, wieloargumentowe).
		} while ( count( (array) $ids ) >= 100 );
		return $done;
	}

	/* ------------------------------------------------------------------ */
	/* Wysyłka do klienta                                                  */
	/* ------------------------------------------------------------------ */

	/**
	 * Wysyła wiadomość o koszyku (przypomnienie tej wtyczki; rekord `queued`).
	 *
	 * @return string sent, failed, missing, not_ready, not_queued, anonymized, no_consent, consent_required, opted_out,
	 *                automation_off, sending_blocked, rate_limited, deferred, order_paid, order_cancelled, order_pending, duplicate,
	 *                address_limit, cart_unavailable, send_failed, conflict, error albo powód z filtra `cart_helper_message_veto`.
	 */
	public static function process_send( $id ) {
		if ( ! Installer::ready() ) {
			self::schedule( $id, time() + self::RETRY_DELAY ); // Baza jeszcze sprzed aktualizacji.
			return 'not_ready';
		}
		$row = Repository::get( $id );
		if ( null === $row ) {
			return 'missing';
		}
		if ( Status::SOURCE_CHECKOUT !== $row['source'] || Status::QUEUED !== $row['status'] ) {
			return 'not_queued';
		}
		if ( null !== $row['anonymized_at'] ) {
			return 'anonymized';
		}
		if ( ! Repository::may_contact( $row ) || '' === (string) $row['email'] || ! ConsentState::permits( $row['id'] ) || Repository::is_held( $row['id'] ) || Repository::is_key_held( $row['checkout_key'] ) ) {
			return self::skip( $row, 'no_consent' );
		}
		if ( Repository::is_notice( $row ) && Settings::consent_field_enabled() ) {
			return self::skip( $row, 'consent_required' );
		}
		if ( ( Repository::is_notice( $row ) && Optouts::has( $row['email'] ) ) || self::left_after_consent( $row ) ) {
			return self::skip( $row, 'opted_out' );
		}
		if ( ! Settings::automation_enabled() || ! Settings::cart_enabled() ) {
			return self::skip( $row, 'automation_off' );
		}
		if ( Guard::sending_blocked() ) {
			self::note_blocked( (int) $row['id'] );
			return 'sending_blocked'; // Kopia sklepu: rekord zostaje w kolejce, nic się nie wysyła ani nie wycisza.
		}

		$reason = Abandonment::order_reason( $row );
		if ( '' !== $reason ) {
			return self::skip( $row, $reason );
		}
		if ( Repository::has_open_duplicate( $row['email'], (int) $row['id'], gmdate( 'Y-m-d H:i:s', time() - Abandonment::DUPLICATE_WINDOW ) ) ) {
			return self::skip( $row, 'duplicate' );
		}

		if ( ! Guard::address_allowed( $row['email'] ) ) {
			return self::skip( $row, 'address_limit' );
		}

		$lines = CartLines::resolve( Repository::get_cart_items( $row ) );
		if ( ! $lines ) {
			return self::skip( $row, 'cart_unavailable' );
		}
		$veto = Messages::veto( $row['id'], Status::SOURCE_CHECKOUT );
		if ( '' !== $veto ) {
			return self::skip( $row, $veto );
		}
		$later = Messages::deferred_until( $row['id'], Status::SOURCE_CHECKOUT );
		if ( $later ) {
			self::schedule( (int) $row['id'], $later );
			return 'deferred';
		}
		$message = Messages::ensure( (int) $row['id'] );
		if ( ! $message ) {
			return 'error';
		}
		if ( Messages::PLANNED !== $message['status'] ) {
			return 'not_queued'; // Wysłana albo anulowana: drugi raz nie wychodzi.
		}
		if ( (int) $message['attempts'] >= self::MAX_ATTEMPTS ) {
			return self::skip( $row, 'send_failed' );
		}
		if ( ! Guard::reserve_send() ) {
			self::schedule( (int) $row['id'], Guard::next_window_ts() ); // Limit godzinowy: czeka na następną godzinę.
			return 'rate_limited';
		}

		$token   = bin2hex( random_bytes( 32 ) );
		$expires = gmdate( 'Y-m-d H:i:s', time() + Settings::token_days() * DAY_IN_SECONDS );
		if ( ! Messages::claim( $message, Repository::hash_token( $token ), $expires ) ) {
			return 'conflict'; // Inny proces już zajął tę wiadomość.
		}

		$data = array_merge(
			EmailTemplate::items_from_lines( $lines, (string) $row['currency'] ),
			array(
				'consented'  => ! Repository::is_notice( $row ),
				'cta_url'    => Restore::restore_url( $token ),
				'optout_url' => Restore::optout_url( $token ),
				'days'       => Settings::token_days(),
			)
		);
		$mail = EmailTemplate::render( Messages::filtered_data( $data, $row['id'], Status::SOURCE_CHECKOUT ) );

		// Od ostatniej kontroli do końca `wp_mail()` blokada: wycofanie potwierdzone wcześniej widzimy w kontroli,
		// a przychodzące w trakcie czeka z potwierdzeniem (`ConsentState::wait_for_send()`).
		$lock = ConsentState::lock_send( array( (string) ConsentState::bound_sid( $row['id'] ), Optouts::cart_hash( $row['email'] ) ) );
		if ( false === $lock ) {
			Messages::release( (int) $message['id'], Repository::hash_token( $token ) );
			self::schedule( (int) $row['id'], time() + self::RETRY_DELAY );
			return 'error';
		}
		try {
			// Składanie treści trwa (produkty, filtry): klient mógł w tym czasie kupić albo wycofać zgodę.
			$stop = self::last_check( $row );
			if ( '' !== $stop ) {
				return self::stop_claimed( $row, (int) $message['id'], $token, $stop );
			}
			if ( ! Messages::begin_sending( (int) $message['id'], Repository::hash_token( $token ) ) ) {
				return 'conflict'; // W ostatniej chwili anulowana.
			}
			// Bez zapisu odbiorcy rezygnacja z linku mogłaby trafić na inny adres, a przy nieprzyjmującej zapisów tabeli
			// opcji mogło przepaść odwołanie: nie wysyłamy.
			if ( ! ConsentState::writable() || ! Messages::bind_recipient( (int) $message['id'], Repository::hash_token( $token ), Optouts::cart_hash( $row['email'] ) ) ) {
				Messages::release( (int) $message['id'], Repository::hash_token( $token ) );
				self::schedule( (int) $row['id'], time() + self::RETRY_DELAY );
				return 'error';
			}
			// Zakup i opróżnienie koszyka czekają na blokadę tylko `ConsentState::SEND_WAIT` sekund. Gdy utkniemy w drodze
			// do transportu dłużej, kontrola powtórzona w ostatniej chwili odbiera prawo do wysłania.
			$late  = '';
			$guard = static function () use ( $row, &$late ) {
				$late = self::last_check( $row );
				return $late;
			};
			$ok = self::deliver( $row['email'], $mail, Restore::optout_url( $token ), false, false, $guard );
			// `$ok` mimo odmowy: wtyczka pocztowa ją zignorowała i wysłała, więc zapisujemy jak wysłaną (link ma działać).
			if ( '' !== $late && ! $ok ) {
				return self::stop_claimed( $row, (int) $message['id'], $token, $late );
			}
			// Status "wysłane" jeszcze pod blokadą: zakup albo opróżnienie koszyka nie usunie rekordu z działającym linkiem.
			if ( $ok ) {
				Messages::mark_sent( (int) $message['id'] );
				$marked = Repository::update_status( (int) $row['id'], Status::SENT, 'email' );
				if ( is_wp_error( $marked ) ) {
					Logger::wp_error( 'mail.mark_sent', $marked, array( 'record' => $row['id'] ) );
				}
			}
		} finally {
			ConsentState::unlock_send( $lock );
		}

		Messages::add_attempt( (int) $message['id'] );
		if ( ! $ok ) {
			Messages::release( (int) $message['id'], Repository::hash_token( $token ) );
			Repository::add_event( (int) $row['id'], 'send_attempt', self::attempt_event( 'failed' ) );
			if ( (int) $message['attempts'] + 1 < self::MAX_ATTEMPTS ) {
				self::schedule( (int) $row['id'], time() + self::RETRY_DELAY );
			} else {
				Logger::warning( 'mail.gave_up', sprintf( 'cart message not sent after %d attempts', self::MAX_ATTEMPTS ), array( 'record' => $row['id'] ) );
			}
			return 'failed';
		}

		Repository::add_event( (int) $row['id'], 'send_attempt', self::attempt_event( 'handed_to_transport' ) );
		Guard::note_address( $row['email'] );
		Messages::announce_sent( $row['id'], Status::SOURCE_CHECKOUT );
		return 'sent';
	}

	/**
	 * Rezygnacja z linku nowsza niż zgoda w rekordzie (np. rekordu nie udało się wtedy wyczyścić). Zgoda dana
	 * po rezygnacji ma nowszą datę. Znacznik żyje `Optouts::LEFT_DAYS` dni.
	 */
	private static function left_after_consent( array $row ) {
		$left = Optouts::link_optout_at( $row['email'] );
		if ( ! $left ) {
			return false;
		}
		return ! Optouts::consent_after( isset( $row['consent_at'] ) ? $row['consent_at'] : null, $left );
	}

	/**
	 * Ostatnia kontrola tuż przed pocztą, na świeżo odczytanych danych. Nie usuwa całkiem okna między
	 * kontrolą a wysłaniem, tylko skraca je do minimum.
	 *
	 * @return string '' (można wysyłać) albo powód rezygnacji.
	 */
	private static function last_check( array $row ) {
		Messages::fresh_reads();
		$fresh = Repository::get( (int) $row['id'] );
		if ( ! $fresh || Status::QUEUED !== $fresh['status'] || null !== $fresh['anonymized_at'] ) {
			return 'not_queued';
		}
		if ( ! Repository::may_contact( $fresh ) || '' === (string) $fresh['email'] || ! ConsentState::permits( $fresh['id'] ) || Repository::is_held( $fresh['id'] ) || Repository::is_key_held( $fresh['checkout_key'] ) ) {
			return 'no_consent';
		}
		if ( $fresh['email'] !== $row['email'] || $fresh['last_activity_at'] !== $row['last_activity_at'] ) {
			return 'not_queued'; // Zmieniony adres albo klient właśnie wrócił: treść jest już nieaktualna.
		}
		if ( Repository::is_notice( $fresh ) && Settings::consent_field_enabled() ) {
			return 'consent_required';
		}
		if ( ( Repository::is_notice( $fresh ) && Optouts::has( $fresh['email'] ) ) || self::left_after_consent( $fresh ) ) {
			return 'opted_out';
		}
		if ( ! Settings::automation_enabled() || ! Settings::cart_enabled() ) {
			return 'automation_off';
		}
		if ( Guard::sending_blocked() ) {
			return 'sending_blocked';
		}
		$reason = Abandonment::order_reason( $fresh );
		// Ustawienia (np. wykluczenia z filtra) mogły się zmienić w trakcie składania treści.
		$reason = '' !== $reason ? $reason : Messages::veto( $fresh['id'], Status::SOURCE_CHECKOUT );
		if ( '' !== $reason ) {
			return $reason;
		}
		// Mogła się też zacząć np. cisza nocna.
		return Messages::deferred_until( $fresh['id'], Status::SOURCE_CHECKOUT ) ? 'deferred' : '';
	}

	/** Zwalnia zajętą wiadomość, której ostatnia kontrola nie przepuściła, i porządkuje rekord. */
	private static function stop_claimed( array $row, $message_id, $token, $stop ) {
		Messages::release( $message_id, Repository::hash_token( $token ) );
		if ( 'deferred' === $stop ) {
			$later = Messages::deferred_until( $row['id'], Status::SOURCE_CHECKOUT );
			self::schedule( (int) $row['id'], $later ? $later : time() + self::RETRY_DELAY );
			return $stop;
		}
		if ( 'not_queued' === $stop ) {
			// Rekord zmienił ktoś inny (np. klient wrócił): niczego mu nie nadpisujemy. Wyciszony w trakcie wysyłki
			// nie może jednak zostać z zaplanowaną wiadomością.
			Messages::fresh_reads();
			$fresh = Repository::get( (int) $row['id'] );
			if ( $fresh && Status::SUPPRESSED === $fresh['status'] ) {
				Messages::cancel_planned( (int) $row['id'], 'no_consent' );
			}
			return $stop;
		}
		if ( 'sending_blocked' === $stop ) {
			self::note_blocked( (int) $row['id'] );
			return $stop;
		}
		return self::skip( $row, $stop );
	}

	/**
	 * @return array Pola zdarzenia `send_attempt`.
	 */
	public static function attempt_event( $result ) {
		return array( 'result' => $result );
	}

	/**
	 * Rezygnacja z wysyłki z zapisaniem powodu w rejestrze: wycisza rekord.
	 */
	private static function skip( array $row, $reason ) {
		$changed = Repository::update_status( (int) $row['id'], Status::SUPPRESSED, $reason );
		Repository::add_event( (int) $row['id'], 'send_skipped', array( 'result' => $reason ) );
		if ( is_wp_error( $changed ) ) {
			Logger::wp_error( 'mail.skip', $changed, array( 'record' => $row['id'] ) );
		} else {
			Repository::purge_if_resolved( (int) $row['id'], $reason ); // Klient kupił: rekord niepotrzebny.
		}
		return is_wp_error( $changed ) ? 'error' : $reason;
	}

	/* ------------------------------------------------------------------ */
	/* Wiadomość testowa                                                   */
	/* ------------------------------------------------------------------ */

	/**
	 * Wysyła przykładową wiadomość wyłącznie na zapisany adres testowy.
	 *
	 * @param string $to Adres: musi być identyczny z zapisanym adresem testowym.
	 * @param string $variant `cart` albo `pending`.
	 * @return string sent, failed, no_test_address, not_test_address.
	 */
	public static function send_test( $to, $variant = 'cart' ) {
		$test = Settings::test_email();
		if ( '' === $test ) {
			return 'no_test_address';
		}
		if ( strtolower( trim( (string) $to ) ) !== $test ) {
			return 'not_test_address';
		}
		$mail = EmailTemplate::render(
			array_merge(
				self::sample_data(),
				array(
					'is_test'      => true,
					'variant'      => 'pending' === $variant ? 'pending' : 'cart',
					'order_number' => '12345',
					'cta_url'    => home_url( '/' ),
					'optout_url' => home_url( '/' ),
				)
			)
		);
		return self::deliver( $test, $mail, home_url( '/' ), true ) ? 'sent' : 'failed';
	}

	/**
	 * Przykładowe dane do podglądu i testu: do dwóch prawdziwych produktów sklepu (bez danych klientów).
	 *
	 * @return array
	 */
	public static function sample_data() {
		$items = array();
		if ( function_exists( 'wc_get_products' ) ) {
			$products = wc_get_products(
				array(
					'status' => 'publish',
					'limit'  => 2,
					'type'   => array( 'simple' ),
					'return' => 'objects',
				)
			);
			foreach ( $products as $product ) {
				$items[] = array(
					'product_id'   => $product->get_id(),
					'variation_id' => 0,
					'quantity'     => 1,
					'variation'    => array(),
				);
			}
		}
		$lines = CartLines::resolve( $items );
		if ( $lines ) {
			return EmailTemplate::items_from_lines( $lines );
		}
		// Cena przykładowa w walucie i formacie sklepu (WooCommerce), gdy dostępne.
		$sample_price      = function_exists( 'wc_price' ) ? wc_price( 99 ) : '99.00';
		$sample_price_text = function_exists( 'wc_price' ) ? html_entity_decode( wp_strip_all_tags( wc_price( 99 ) ), ENT_QUOTES, 'UTF-8' ) : '99.00';
		return array(
			'items'      => array(
				array(
					'name'       => __( 'Sample product', 'cart-helper' ),
					'meta'       => '',
					'qty'        => 1,
					'price'      => $sample_price,
					'price_text' => $sample_price_text,
					'image'      => '',
				),
			),
			'total'      => $sample_price,
			'total_text' => $sample_price_text,
		);
	}

	/* ------------------------------------------------------------------ */

	/**
	 * Jedyne miejsce wywołujące wp_mail(). Podwójna kontrola celu:
	 * wiadomość testowa tylko na adres testowy, wiadomość do klienta tylko przy włączonej wysyłce
	 * i bez blokady kopii sklepu.
	 *
	 * @param string $to         Adres docelowy.
	 * @param array  $mail       subject, html, text.
	 * @param string $optout_url Adres rezygnacji do nagłówka List-Unsubscribe.
	 * @param bool   $is_test    Czy to wiadomość testowa.
	 * @param bool   $manual     Ręczna wysyłka przez człowieka (akcja w zamówieniu): wychodzi do klienta
	 *                           bez wymogu włączonej automatyzacji i bez limitu godzinowego, ale nie z kopii sklepu.
	 * @param callable|null $guard Ostatnia kontrola tuż przed transportem: niepusty wynik zatrzymuje wiadomość.
	 * @return bool Czy wp_mail() przekazało wiadomość do transportu (nie "dostarczono").
	 */
	public static function deliver( $to, array $mail, $optout_url, $is_test, $manual = false, $guard = null ) {
		$to   = strtolower( trim( (string) $to ) );
		$kind = $is_test ? 'test message' : ( $manual ? 'manual payment reminder' : 'customer message' );
		if ( ! is_email( $to ) ) {
			Logger::error( 'mail.bad_address', $kind . ': the recipient address is not a valid email address' );
			return false;
		}
		if ( $is_test ) {
			if ( $to !== Settings::test_email() ) {
				return false;
			}
		} elseif ( $manual ? Guard::sending_blocked() : ! self::is_live() ) {
			return false;
		}

		$headers   = array( 'Content-Type: text/html; charset=UTF-8' );
		$from_name = sanitize_text_field( (string) get_option( 'woocommerce_email_from_name', '' ) );
		$from_mail = sanitize_email( (string) get_option( 'woocommerce_email_from_address', '' ) );
		if ( '' !== $from_name && is_email( $from_mail ) ) {
			$headers[] = 'From: ' . str_replace( array( '"', "\r", "\n" ), '', $from_name ) . ' <' . $from_mail . '>';
		}
		if ( '' !== (string) $optout_url ) { // Wiadomość o zamówieniu `pending` (transakcyjna) nie ma linku rezygnacji.
			$headers[] = 'List-Unsubscribe: <' . esc_url_raw( $optout_url ) . '>';
			$headers[] = 'List-Unsubscribe-Post: List-Unsubscribe=One-Click';
		}

		$text = $mail['text'];
		$alt  = static function ( $phpmailer ) use ( $text ) {
			$phpmailer->AltBody = $text; // Wersja tekstowa obok HTML.
		};
		$reason  = '';
		$on_fail = static function ( $error ) use ( &$reason ) {
			if ( is_wp_error( $error ) ) {
				$reason = (string) $error->get_error_message(); // Powód od PHPMailera; adresy usunie Logger.
			}
		};
		// Kontrola w dwóch miejscach: `pre_wp_mail` dla wtyczek wysyłających przez API (muszą zobaczyć odmowę przed
		// sobą) i `phpmailer_init` jako ostatni hak przed wysłaniem. Naszą wiadomość poznajemy po linku rezygnacji,
		// albo po treści (gdy ktoś usunął nagłówek), żeby nie zatrzymać cudzej, wysłanej w trakcie.
		$blocked = false;
		$mark    = $guard ? '<' . esc_url_raw( $optout_url ) . '>' : '';
		$html    = $mail['html'];
		$early   = static function ( $result, $atts ) use ( $guard, $mark, $html, &$blocked ) {
			if ( null === $result && ( $html === $atts['message'] || false !== strpos( implode( "
", (array) $atts['headers'] ), $mark ) ) && '' !== $guard() ) {
				$blocked = true;
				return false;
			}
			return $result;
		};
		$final   = static function ( $phpmailer ) use ( $guard, $mark, $html, &$blocked ) {
			$ours = $html === $phpmailer->Body;
			foreach ( $phpmailer->getCustomHeaders() as $header ) {
				$ours = $ours || ( isset( $header[1] ) && $mark === $header[1] );
			}
			if ( $ours && '' !== $guard() ) {
				$blocked = true;
				$phpmailer->clearAllRecipients(); // Bez odbiorcy PHPMailer nie wyśle.
			}
		};
		add_action( 'phpmailer_init', $alt );
		add_action( 'wp_mail_failed', $on_fail );
		if ( $guard ) {
			add_filter( 'pre_wp_mail', $early, PHP_INT_MIN, 2 );
			add_action( 'phpmailer_init', $final, PHP_INT_MAX );
		}
		try {
			$ok = (bool) wp_mail( $to, $mail['subject'], $mail['html'], $headers );
			if ( ! $ok && ! $blocked ) {
				Logger::error( 'mail.failed', $kind . ': ' . ( '' !== $reason ? $reason : 'wp_mail() returned false without a reason (check the mail or SMTP plugin)' ) );
			}
		} catch ( \Throwable $e ) {
			Logger::exception( 'mail.exception', $e );
			$ok = false;
		}
		remove_action( 'phpmailer_init', $alt );
		remove_action( 'wp_mail_failed', $on_fail );
		if ( $guard ) {
			remove_filter( 'pre_wp_mail', $early, PHP_INT_MIN );
			remove_action( 'phpmailer_init', $final, PHP_INT_MAX );
		}
		return $ok;
	}
}
