<?php
/**
 * Analityka: raporty 7/30/90 dni, osobno dla `checkout` i `pending`.
 *
 * Zasady (D43):
 * - Kohorta: do okresu należą rekordy UTWORZONE w ostatnich N dniach (created_at). Każdy kolejny krok lejka
 *   to podzbiór poprzedniego, więc stopy nie przekraczają 100%. Liczą się zdarzenia z rejestru, nie bieżący
 *   status (status zmienia się dalej, a zdarzenia zostają).
 * - Przychód tylko z zamówień czytanych przez WC CRUD, w walucie zamówienia (waluty nigdy się nie mieszają),
 *   pomniejszony o zwroty. Zamówienie musi mieć teraz status opłacony (on-hold ani samo złożenie nie liczy się).
 * - Atrybucja po kliknięciu: sprzedaż jest przypisana ("Odzyskany z maila"), gdy przed opłaceniem był kliknięty
 *   link z wiadomości (maks. `attribution_days` dni wcześniej; dla `checkout` zamówienie musi też powstać po
 *   kliknięciu). Opłacone po wysłaniu, ale bez takiego kliknięcia, liczymy osobno ("Opłacony bez przypisania
 *   do maila"). Te same warunki stosują raporty, panel i lista koszyków (`is_attributed()`).
 * - Kliknięcia niepewne (`uncertain`, patrz Restore) nie liczą się, chyba że potem z tej przeglądarki powstało
 *   zamówienie albo płatność (`link_confirmed`). Skanera udającego przeglądarkę nie da się rozpoznać,
 *   więc przypisanie to nadal górna granica (D29).
 * - Tylko liczby z bazy. Brak danych (dzielenie przez zero, krok nie dotyczy źródła) = null, nigdy zero z powietrza.
 *
 * @package CartHelper
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

final class Analytics {

	const DEFAULT_ATTRIBUTION_DAYS = 7;

	/**
	 * @return int[]
	 */
	public static function periods() {
		return array( 7, 30, 90 );
	}

	/**
	 * Okno atrybucji w dniach: od kliknięcia do opłacenia.
	 */
	public static function attribution_days() {
		$days = (int) apply_filters( 'cart_helper_attribution_days', Settings::attribution_days() );
		return ( $days >= 1 && $days <= 30 ) ? $days : self::DEFAULT_ATTRIBUTION_DAYS;
	}

	/**
	 * Kliknięcia z historii jednego rekordu.
	 *
	 * @param array[] $events Zdarzenia rekordu.
	 * @return array{sure:int[],uncertain:bool,no_effect:bool} `sure`: czasy kliknięć, które się liczą.
	 */
	public static function clicks( array $events ) {
		$sure      = array();
		$doubtful  = array();
		$confirmed = false;
		$no_effect = false;
		foreach ( $events as $e ) {
			if ( 'link_confirmed' === $e['event_type'] ) {
				$confirmed = true;
			} elseif ( 'link_clicked' !== $e['event_type'] ) {
				continue;
			} elseif ( in_array( $e['result'], array( 'restored', 'to_payment' ), true ) ) {
				$sure[] = self::ts( $e['created_at'] );
			} elseif ( 'uncertain' === $e['result'] ) {
				$doubtful[] = self::ts( $e['created_at'] );
			} else {
				$no_effect = true;
			}
		}
		if ( $confirmed ) {
			$sure     = array_merge( $sure, $doubtful );
			$doubtful = array();
		}
		return array(
			'sure'      => $sure,
			'uncertain' => (bool) $doubtful,
			'no_effect' => $no_effect,
		);
	}

	/**
	 * Warunki przypisania sprzedaży do wiadomości.
	 *
	 * @param bool      $is_co  Czy rekord koszyka (`checkout`).
	 * @param int[]     $clicks Czasy kliknięć, które się liczą.
	 * @param int       $paid_t Czas opłacenia.
	 * @param \WC_Order $order  Zamówienie.
	 */
	private static function is_attributed( $is_co, array $clicks, $paid_t, \WC_Order $order ) {
		$window  = self::attribution_days() * DAY_IN_SECONDS;
		$created = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : 0;
		foreach ( $clicks as $click ) {
			$in_window = $click <= $paid_t && ( $paid_t - $click ) <= $window;
			$order_ok  = ! $is_co || $created >= $click; // Koszyk z linku: zamówienie powstaje po kliknięciu.
			if ( $in_window && $order_ok ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Oznaczenia opłaconych rekordów na liście i w szczegółach.
	 *
	 * @param array[] $rows Rekordy (id, source, status, order_id).
	 * @return array<int,string> ID => attributed, unattributed albo voided (opłacone, potem unieważnione).
	 *                           Rekordów, o których nie da się tego powiedzieć, w wyniku nie ma.
	 */
	public static function outcomes( array $rows ) {
		$paid = array();
		foreach ( $rows as $row ) {
			if ( Status::RECOVERED === $row['status'] && ! empty( $row['order_id'] ) ) {
				$paid[ (int) $row['id'] ] = $row;
			}
		}
		$out = array();
		foreach ( Repository::events_for( array_keys( $paid ) ) as $id => $events ) {
			$sent   = false;
			$paid_t = null;
			foreach ( $events as $e ) {
				if ( 'send_attempt' === $e['event_type'] && 'handed_to_transport' === $e['result'] ) {
					$sent = true;
				} elseif ( 'status_changed' === $e['event_type'] && Status::RECOVERED === $e['status_to'] && null === $paid_t ) {
					$paid_t = self::ts( $e['created_at'] );
				}
			}
			$order = wc_get_order( (int) $paid[ $id ]['order_id'] );
			if ( ! $sent || null === $paid_t || ! $order instanceof \WC_Order ) {
				continue;
			}
			if ( ! in_array( $order->get_status(), wc_get_is_paid_statuses(), true ) ) {
				$out[ $id ] = 'voided';
				continue;
			}
			$clicks     = self::clicks( $events );
			$out[ $id ] = self::is_attributed( Status::SOURCE_CHECKOUT === $paid[ $id ]['source'], $clicks['sure'], $paid_t, $order ) ? 'attributed' : 'unattributed';
		}
		return $out;
	}

	/**
	 * Raport dla jednego źródła i okresu.
	 *
	 * @param int      $days   Liczba dni wstecz (kohorta: rekordy utworzone w tym oknie).
	 * @param string   $source Status::SOURCE_CHECKOUT albo Status::SOURCE_PENDING.
	 * @param int|null $now    Znacznik czasu "teraz" (testy); domyślnie bieżący.
	 * @return array
	 */
	public static function report( $days, $source, $now = null ) {
		global $wpdb;

		$days   = max( 1, absint( $days ) );
		$now    = null === $now ? time() : (int) $now;
		$since  = gmdate( 'Y-m-d H:i:s', $now - $days * DAY_IN_SECONDS );
		$until  = gmdate( 'Y-m-d H:i:s', $now );
		$is_co  = Status::SOURCE_CHECKOUT === $source;

		$checkouts = Installer::table( 'checkouts' );
		$events    = Installer::table( 'events' );

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, status, consent_at, capture_mode, abandoned_at, order_id FROM {$checkouts} WHERE source = %s AND created_at >= %s AND created_at <= %s", $source, $since, $until ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- nazwy tabel ze stałych, wartości przez prepare(); własne dane wtyczki, potrzebny świeży odczyt.
		$rows = $rows ? $rows : array();

		$evs = $wpdb->get_results( $wpdb->prepare( "SELECT e.checkout_id, e.event_type, e.status_to, e.result, e.detail, e.created_at FROM {$events} e INNER JOIN {$checkouts} c ON c.id = e.checkout_id WHERE c.source = %s AND c.created_at >= %s AND c.created_at <= %s AND e.event_type IN ( 'created', 'status_changed', 'send_attempt', 'send_skipped', 'link_clicked', 'link_confirmed', 'popup_signup', 'saved_without_box' ) ORDER BY e.id ASC", $source, $since, $until ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- nazwy tabel ze stałych, wartości przez prepare(); własne dane wtyczki, potrzebny świeży odczyt.

		// Zdarzenia pogrupowane po rekordzie.
		$per = array();
		foreach ( $evs ? $evs : array() as $e ) {
			$per[ (int) $e['checkout_id'] ][] = $e;
		}

		$f = array(
			'started'          => count( $rows ),
			'consent'          => $is_co ? 0 : null,
			'popup_signups'    => $is_co ? 0 : null, // Zapisy adresu z okna przy wyjściu (reszta zgód to formularz na checkoucie).
			'popup_paid'       => $is_co ? 0 : null, // Z tych zapisów: rekordy, które potem zostały opłacone.
			'abandoned'        => $is_co ? 0 : null,
			'qualified'        => $is_co ? 0 : null,
			'queued'           => 0,
			'sent'             => 0,
			'sent_manual'      => 0,
			'send_failed'      => 0,
			'clicked'          => 0,
			'click_no_effect'  => 0,
			'clicked_uncertain' => 0,
			'paid_after_send'  => 0,
			'attributed'       => 0,
			'unattributed'     => 0,
			'paid_voided'      => 0,
			'no_order'         => 0,
		);
		$statuses = array();
		$skipped  = array();
		$revenue  = array(); // waluta => grosze, przypisane.
		$other    = array(); // waluta => grosze, opłacone bez kliknięcia.
		$orders   = array(); // order_id => array( waluta, grosze ) tylko przypisane (dedup między źródłami).
		$loose    = array(); // order_id => array( waluta, grosze ) opłacone bez przypisania.
		$daily    = array(); // data (strefa sklepu) => array( 'sent' => int, 'orders' => order_id => array( waluta, grosze ) ).

		foreach ( $rows as $r ) {
			$id     = (int) $r['id'];
			$status = (string) $r['status'];
			$statuses[ $status ] = isset( $statuses[ $status ] ) ? $statuses[ $status ] + 1 : 1;

			if ( $is_co ) {
				// Zgoda albo zapis bez pola zgody (po rezygnacji zostaje po nim zdarzenie).
				$eligible = ! empty( $r['consent_at'] ) || Repository::MODE_NOTICE === $r['capture_mode'] || in_array( 'saved_without_box', array_column( isset( $per[ $id ] ) ? $per[ $id ] : array(), 'event_type' ), true );
				if ( $eligible ) {
					++$f['consent'];
				}
				if ( ! empty( $r['abandoned_at'] ) ) {
					++$f['abandoned'];
					if ( $eligible ) {
						++$f['qualified'];
					}
				}
			}

			$queued = false;
			$sent   = false;
			$manual = false;
			$failed = false;
			$paid_t = null;
			$skip   = array();
			$sent_t = null;
			$popup  = false;
			foreach ( isset( $per[ $id ] ) ? $per[ $id ] : array() as $e ) {
				$type = $e['event_type'];
				if ( 'popup_signup' === $type ) {
					$popup = true;
					continue;
				}
				if ( 'status_changed' === $type && 'recovered' === $e['status_to'] ) {
					$paid_t = null === $paid_t ? self::ts( $e['created_at'] ) : $paid_t;
				}
				if ( in_array( $type, array( 'created', 'status_changed' ), true ) && 'queued' === $e['status_to'] ) {
					$queued = true;
				} elseif ( 'send_attempt' === $type && 'handed_to_transport' === $e['result'] ) {
					$sent   = true;
					$sent_t = null === $sent_t ? self::ts( $e['created_at'] ) : $sent_t;
					if ( 'manual' === $e['detail'] ) {
						$manual = true;
					}
				} elseif ( 'send_attempt' === $type && 'failed' === $e['result'] ) {
					$failed = true;
				} elseif ( 'send_skipped' === $type && '' !== (string) $e['result'] ) {
					$skip[ $e['result'] ] = true;
				}
			}
			$found  = self::clicks( isset( $per[ $id ] ) ? $per[ $id ] : array() );
			$clicks = $found['sure'];

			if ( $is_co && $popup ) {
				++$f['popup_signups'];
				if ( null !== $paid_t ) {
					++$f['popup_paid'];
				}
			}

			if ( null !== $sent_t ) {
				$day = self::day_key( $sent_t );
				$daily[ $day ]['sent'] = ( isset( $daily[ $day ]['sent'] ) ? $daily[ $day ]['sent'] : 0 ) + 1; // Dzień pierwszej wysyłki: suma = funnel['sent'].
			}

			$f['queued']          += $queued ? 1 : 0;
			$f['sent']            += $sent ? 1 : 0;
			$f['sent_manual']     += $manual ? 1 : 0;
			$f['send_failed']     += $failed ? 1 : 0;
			$f['clicked']         += $clicks ? 1 : 0;
			$f['click_no_effect'] += ( $found['no_effect'] && ! $clicks && ! $found['uncertain'] ) ? 1 : 0;
			$f['clicked_uncertain'] += ( $found['uncertain'] && ! $clicks ) ? 1 : 0;
			foreach ( array_keys( $skip ) as $reason ) {
				$skipped[ $reason ] = isset( $skipped[ $reason ] ) ? $skipped[ $reason ] + 1 : 1;
			}

			if ( null === $paid_t || ! $sent ) {
				continue; // `recovered` bez wysyłki nie istnieje, ale nie liczymy czegoś, czego nie umiemy wykazać.
			}
			++$f['paid_after_send'];

			$order = ! empty( $r['order_id'] ) ? wc_get_order( (int) $r['order_id'] ) : false;
			if ( ! $order instanceof \WC_Order ) {
				++$f['no_order'];
				continue;
			}
			if ( ! in_array( $order->get_status(), wc_get_is_paid_statuses(), true ) ) {
				++$f['paid_voided']; // Opłacone, potem anulowane/zwrócone w całości: nie liczymy przychodu.
				continue;
			}
			$cents    = (int) round( ( (float) $order->get_total() - (float) $order->get_total_refunded() ) * 100 );
			$currency = (string) $order->get_currency();

			if ( self::is_attributed( $is_co, $clicks, $paid_t, $order ) ) {
				++$f['attributed'];
				$revenue[ $currency ]      = ( isset( $revenue[ $currency ] ) ? $revenue[ $currency ] : 0 ) + $cents;
				$orders[ (int) $r['order_id'] ] = array( $currency, $cents );
				$day = self::day_key( $paid_t ); // Dzień opłacenia: suma po dniach = przychód przypisany.
				$daily[ $day ]['orders'][ (int) $r['order_id'] ] = array( $currency, $cents );
			} else {
				++$f['unattributed'];
				$other[ $currency ] = ( isset( $other[ $currency ] ) ? $other[ $currency ] : 0 ) + $cents;
				$loose[ (int) $r['order_id'] ] = array( $currency, $cents );
			}
		}

		ksort( $revenue );
		ksort( $other );
		ksort( $statuses );
		ksort( $skipped );
		ksort( $daily );

		$report = array(
			'daily'            => $daily,
			'days'             => $days,
			'source'           => $source,
			'from'             => $since,
			'to'               => $until,
			'attribution_days' => self::attribution_days(),
			'funnel'           => $f,
			'statuses'         => $statuses,
			'skipped'          => $skipped,
			'revenue'          => $revenue,
			'unattributed'     => $other,
			'orders'           => $orders,
			'orders_unattributed' => $loose,
			'rates'            => array(
				'click_per_sent'      => self::ratio( $f['clicked'], $f['sent'] ),
				'attributed_per_sent' => self::ratio( $f['attributed'], $f['sent'] ),
				'attributed_per_click' => self::ratio( $f['attributed'], $f['clicked'] ),
				'paid_per_sent'       => self::ratio( $f['paid_after_send'], $f['sent'] ),
			),
		);
		/**
		 * Raport jednego źródła i okresu. Można dołożyć własne klucze; brakujące i zmienione na inny typ
		 * klucze podstawowe wracają do wartości wtyczki.
		 *
		 * @param array  $report Raport.
		 * @param int    $days   Okres w dniach.
		 * @param string $source checkout albo pending.
		 */
		$filtered = apply_filters( 'cart_helper_report', $report, $days, $source );
		if ( ! is_array( $filtered ) ) {
			return $report;
		}
		foreach ( $report as $key => $value ) {
			if ( ! isset( $filtered[ $key ] ) || gettype( $filtered[ $key ] ) !== gettype( $value ) ) {
				$filtered[ $key ] = $value;
			}
		}
		return $filtered;
	}

	/**
	 * Przychód przypisany z obu źródeł, każde zamówienie raz (waluta => grosze).
	 *
	 * @param array[] $reports Raporty z report() dla tego samego okresu.
	 * @return array<string,int>
	 */
	public static function combined_revenue( array $reports ) {
		$seen = array();
		foreach ( $reports as $report ) {
			foreach ( $report['orders'] as $order_id => $pair ) {
				$seen[ $order_id ] = $pair;
			}
		}
		$sum = array();
		foreach ( $seen as $pair ) {
			$sum[ $pair[0] ] = ( isset( $sum[ $pair[0] ] ) ? $sum[ $pair[0] ] : 0 ) + $pair[1];
		}
		ksort( $sum );
		return $sum;
	}

	/**
	 * Zamówienia opłacone po wiadomości, ale bez przypisania: każde raz i bez tych, które drugie źródło
	 * (koszyk albo płatność) przypisało do maila.
	 *
	 * @param array[] $reports Raporty z report() dla tego samego okresu.
	 * @return array{count:int,revenue:array<string,int>}
	 */
	public static function combined_unattributed( array $reports ) {
		$loose = array();
		$taken = array();
		foreach ( $reports as $report ) {
			$loose += $report['orders_unattributed'];
			$taken += $report['orders'];
		}
		$loose = array_diff_key( $loose, $taken );
		$sum   = array();
		foreach ( $loose as $pair ) {
			$sum[ $pair[0] ] = ( isset( $sum[ $pair[0] ] ) ? $sum[ $pair[0] ] : 0 ) + $pair[1];
		}
		ksort( $sum );
		return array(
			'count'   => count( $loose ),
			'revenue' => $sum,
		);
	}

	/**
	 * Seria dzienna do wykresu z tych samych raportów co KPI (te same reguły, D43-D46).
	 * Dni liczone wg strefy sklepu. Okres kohorty to $days * 24 h wstecz, więc obejmuje $days + 1 dat
	 * (pierwsza jest niepełna): dzięki temu sumy serii zgadzają się z lejkiem i przychodem raportu.
	 * Każde zamówienie raz (dedup między źródłami po order_id).
	 *
	 * @param array[]  $reports Raporty z report() dla tego samego okresu.
	 * @param int      $days    Liczba dni okresu.
	 * @param int|null $now     Znacznik czasu "teraz" (testy).
	 * @return array array( 'days' => array( array( 'date', 'sent', 'revenue' => waluta => grosze ) ), 'currencies' => string[] )
	 */
	public static function daily_series( array $reports, $days, $now = null ) {
		$now   = null === $now ? time() : (int) $now;
		$days  = max( 1, absint( $days ) );
		$tz    = wp_timezone();
		$today = ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( $tz );

		$series = array();
		for ( $i = $days; $i >= 0; $i-- ) {
			$series[ $today->modify( '-' . $i . ' day' )->format( 'Y-m-d' ) ] = array(
				'date'    => $today->modify( '-' . $i . ' day' )->format( 'Y-m-d' ),
				'sent'    => 0,
				'revenue' => array(),
			);
		}

		$seen = array();
		foreach ( $reports as $report ) {
			foreach ( isset( $report['daily'] ) ? $report['daily'] : array() as $day => $data ) {
				if ( ! isset( $series[ $day ] ) ) {
					continue; // Poza oknem wykresu (nie powinno się zdarzyć dla kohorty).
				}
				$series[ $day ]['sent'] += isset( $data['sent'] ) ? (int) $data['sent'] : 0;
				foreach ( isset( $data['orders'] ) ? $data['orders'] : array() as $order_id => $pair ) {
					if ( isset( $seen[ $order_id ] ) ) {
						continue;
					}
					$seen[ $order_id ] = true;
					$cur               = $pair[0];
					$series[ $day ]['revenue'][ $cur ] = ( isset( $series[ $day ]['revenue'][ $cur ] ) ? $series[ $day ]['revenue'][ $cur ] : 0 ) + $pair[1];
				}
			}
		}

		foreach ( $series as $day => $row ) {
			ksort( $series[ $day ]['revenue'] );
		}
		$currencies = array();
		foreach ( $series as $row ) {
			foreach ( array_keys( $row['revenue'] ) as $cur ) {
				$currencies[ $cur ] = true;
			}
		}
		$currencies = array_keys( $currencies );
		sort( $currencies );

		return array(
			'days'       => array_values( $series ),
			'currencies' => $currencies,
		);
	}

	private static function day_key( $timestamp ) {
		return ( new \DateTimeImmutable( '@' . (int) $timestamp ) )->setTimezone( wp_timezone() )->format( 'Y-m-d' );
	}

	/**
	 * Procent z jednym miejscem po przecinku albo null, gdy nie ma z czego liczyć.
	 *
	 * @return float|null
	 */
	public static function ratio( $part, $whole ) {
		return $whole > 0 ? round( 100 * $part / $whole, 1 ) : null;
	}

	private static function ts( $datetime_utc ) {
		return (int) strtotime( $datetime_utc . ' UTC' );
	}
}
