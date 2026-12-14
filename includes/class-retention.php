<?php
/**
 * Retencja danych: codzienne czyszczenie przez Action Scheduler.
 *
 * Najpierw znikają rekordy wyciszone z powodu zakupu (`Repository::purge_reasons()`; nowe są usuwane od razu, to sprząta zaległości).
 * Potem dwa stopnie:
 * 1. Po `retention_days` (domyślnie 7) od ostatniej aktywności znikają e-mail, koszyk i token.
 *    Rekord zostaje (status, źródło, kwota, order_id, daty, dowód zgody) do statystyk.
 * 2. Po `history_days` (domyślnie 90) zanonimizowany rekord jest usuwany razem ze zdarzeniami.
 *
 * @package CartHelper
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

final class Retention {

	const HOOK  = 'cart_helper_daily_cleanup';
	const GROUP = 'cart-helper';

	/** Dalszy ciąg czyszczenia, gdy jedno uruchomienie nie zmieściło wszystkich zaległości. */
	const HOOK_MORE  = 'cart_helper_cleanup_continue';
	const MORE_DELAY = 300; // Sekundy przerwy między porcjami, żeby nie obciążać serwera.

	const BATCH       = 100;
	const MAX_BATCHES = 10; // Jedno uruchomienie przetwarza maks. 1000 rekordów na etap, reszta w kolejnej porcji.

	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( self::HOOK_MORE, array( __CLASS__, 'run' ) );
		add_action( 'action_scheduler_init', array( __CLASS__, 'schedule' ) );
	}

	/**
	 * Planuje cykliczne czyszczenie raz na dobę (jeśli jeszcze nie zaplanowane).
	 */
	public static function schedule() {
		if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		if ( self::is_scheduled() ) {
			return;
		}
		as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::HOOK, array(), self::GROUP );
	}

	public static function unschedule() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array(), self::GROUP );
			as_unschedule_all_actions( self::HOOK_MORE, array(), self::GROUP );
		}
	}

	private static function is_scheduled() {
		if ( function_exists( 'as_has_scheduled_action' ) ) {
			return (bool) as_has_scheduled_action( self::HOOK, array(), self::GROUP );
		}
		return false !== as_next_scheduled_action( self::HOOK, array(), self::GROUP );
	}

	/** Planuje jedną następną porcję. Sprawdza tylko oczekujące zadania, bo bieżące może być właśnie taką porcją. */
	private static function schedule_more() {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! function_exists( 'as_get_scheduled_actions' ) ) {
			return;
		}
		$waiting = as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK_MORE,
				'status'   => 'pending',
				'per_page' => 1,
			),
			'ids'
		);
		if ( ! $waiting ) {
			as_schedule_single_action( time() + self::MORE_DELAY, self::HOOK_MORE, array(), self::GROUP );
		}
	}

	/**
	 * Wykonuje czyszczenie. Można też wywołać ręcznie.
	 *
	 * @return array{purged:int,anonymized:int,deleted:int}
	 */
	public static function run() {
		Optouts::purge_link_optouts();
		ConsentState::purge();

		$purged = 0;
		for ( $i = 0; $i < self::MAX_BATCHES; $i++ ) {
			$ids = Repository::ids_resolved( self::BATCH );
			if ( ! $ids ) {
				break;
			}
			foreach ( $ids as $id ) {
				if ( Repository::delete( $id ) ) {
					++$purged;
				}
			}
		}

		$anonymize_cutoff = gmdate( 'Y-m-d H:i:s', time() - Settings::retention_days() * DAY_IN_SECONDS );
		$delete_cutoff    = gmdate( 'Y-m-d H:i:s', time() - Settings::history_days() * DAY_IN_SECONDS );

		$anonymized = 0;
		for ( $i = 0; $i < self::MAX_BATCHES; $i++ ) {
			$ids = Repository::ids_to_anonymize( $anonymize_cutoff, self::BATCH );
			if ( ! $ids ) {
				break;
			}
			foreach ( $ids as $id ) {
				if ( Repository::anonymize( $id ) ) {
					++$anonymized;
				}
			}
		}

		$deleted = 0;
		for ( $i = 0; $i < self::MAX_BATCHES; $i++ ) {
			$ids = Repository::ids_to_delete( $delete_cutoff, self::BATCH );
			if ( ! $ids ) {
				break;
			}
			foreach ( $ids as $id ) {
				if ( Repository::delete( $id ) ) {
					++$deleted;
				}
			}
		}

		// Pełny limit w którymś etapie = mogły zostać zaległości. Liczą się tylko udane operacje,
		// więc przy błędzie bazy nie powstaje pętla kolejnych porcji.
		if ( max( $purged, $anonymized, $deleted ) >= self::BATCH * self::MAX_BATCHES ) {
			self::schedule_more();
		}

		return array(
			'purged'     => $purged,
			'anonymized' => $anonymized,
			'deleted'    => $deleted,
		);
	}
}
