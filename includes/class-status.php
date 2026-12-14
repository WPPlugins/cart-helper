<?php
/**
 * Model statusów próby odzyskania koszyka i dozwolone przejścia.
 *
 * @package CartHelper
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

final class Status {

	const ACTIVE     = 'active';
	const ABANDONED  = 'abandoned';
	const QUEUED     = 'queued';
	const SENT       = 'sent';
	const CLICKED    = 'clicked';
	const RECOVERED  = 'recovered';
	const EXPIRED    = 'expired';
	const SUPPRESSED = 'suppressed';

	const SOURCE_CHECKOUT = 'checkout';
	const SOURCE_PENDING  = 'pending';

	/**
	 * @return string[]
	 */
	public static function all() {
		return array_keys( self::transitions() );
	}

	/**
	 * @return string[]
	 */
	public static function sources() {
		return array( self::SOURCE_CHECKOUT, self::SOURCE_PENDING );
	}

	public static function is_valid( $status ) {
		return is_string( $status ) && in_array( $status, self::all(), true );
	}

	public static function is_valid_source( $source ) {
		return is_string( $source ) && in_array( $source, self::sources(), true );
	}

	/**
	 * Statusy końcowe: z nich nie ma już przejścia dalej.
	 */
	public static function is_terminal( $status ) {
		$map = self::transitions();
		return isset( $map[ $status ] ) && array() === $map[ $status ];
	}

	public static function can_transition( $from, $to ) {
		$map = self::transitions();
		return isset( $map[ $from ] ) && in_array( $to, $map[ $from ], true );
	}

	/**
	 * Mapa: status => dozwolone statusy docelowe.
	 * Powrót klienta (abandoned/queued -> active) jest dozwolony, bo wznowiony checkout wycisza przypomnienie.
	 *
	 * @return array<string,string[]>
	 */
	private static function transitions() {
		return array(
			self::ACTIVE     => array( self::ABANDONED, self::RECOVERED, self::EXPIRED, self::SUPPRESSED ),
			self::ABANDONED  => array( self::ACTIVE, self::QUEUED, self::RECOVERED, self::EXPIRED, self::SUPPRESSED ),
			self::QUEUED     => array( self::ACTIVE, self::SENT, self::RECOVERED, self::EXPIRED, self::SUPPRESSED ),
			self::SENT       => array( self::CLICKED, self::RECOVERED, self::EXPIRED, self::SUPPRESSED ),
			self::CLICKED    => array( self::RECOVERED, self::EXPIRED, self::SUPPRESSED ),
			self::RECOVERED  => array(),
			self::EXPIRED    => array(),
			self::SUPPRESSED => array(),
		);
	}
}
