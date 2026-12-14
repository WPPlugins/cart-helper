<?php
/**
 * Ekran Status: lista ostatnich błędów i raport diagnostyczny do skopiowania.
 *
 * Raport jest po angielsku (bez tłumaczeń), żeby każdy, kto pomaga, czytał to samo. Zawiera wersje, ustawienia
 * włącz/wyłącz, liczby zbiorcze, stan zadań w tle, ostatnie błędy i listę aktywnych wtyczek. NIE zawiera adresów
 * e-mail, tokenów, koszyków, zamówień, adresu sklepu ani własnych tekstów. Nigdzie się sam nie wysyła:
 * właściciel sklepu widzi całość i sam go kopiuje.
 *
 * @package CartHelper
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

final class Diagnostics {

	const SCRIPT_HANDLE = 'cart-helper-status';

	/** Zadanie czekające dłużej niż tyle sekund po terminie uznajemy za spóźnione (zwykle: nie działa cron). */
	const OVERDUE_AFTER = 900;

	public static function enqueue_script() {
		wp_enqueue_script( self::SCRIPT_HANDLE, CART_HELPER_URL . 'assets/status.js', array(), CART_HELPER_VERSION, true );
	}

	/**
	 * @return string Wartość wiersza "Błędy" w tabeli Status.
	 */
	public static function counter_text() {
		return sprintf(
			/* translators: 1: number of errors today, 2: number of errors in the last 7 days */
			__( 'today: %1$d, last 7 days: %2$d', 'cart-helper' ),
			Logger::error_count( 1 ),
			Logger::error_count( 7 )
		);
	}

	/**
	 * Lista błędów i raport pod tabelą ekranu Status.
	 */
	public static function render_sections() {
		$entries = Logger::recent();
		?>
		<h2><?php esc_html_e( 'Recent errors and warnings', 'cart-helper' ); ?></h2>
		<?php if ( ! $entries ) : ?>
			<p><?php esc_html_e( 'No errors or warnings have been recorded.', 'cart-helper' ); ?></p>
		<?php else : ?>
			<table class="ch-table" style="max-width:960px">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Last time', 'cart-helper' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Type', 'cart-helper' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Details (technical, in English)', 'cart-helper' ); ?></th>
						<th scope="col"><?php esc_html_e( 'How many times', 'cart-helper' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $entries as $entry ) : ?>
					<tr>
						<td><?php echo esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) $entry['last'] ), Dashboard::datetime_format() ) ); ?></td>
						<td><?php echo esc_html( Logger::ERROR === $entry['level'] ? __( 'Error', 'cart-helper' ) : __( 'Warning', 'cart-helper' ) ); ?></td>
						<td style="word-break:break-word"><code><?php echo esc_html( $entry['code'] ); ?></code> <?php echo esc_html( $entry['message'] . self::ref_text( $entry ) ); ?></td>
						<td><?php echo (int) $entry['n']; ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<p>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-status&tab=logs&source=' . Logger::SOURCE ) ); ?>"><?php esc_html_e( 'Full history in the WooCommerce logs (source: cart-helper)', 'cart-helper' ); ?></a>
		</p>

		<h2><?php esc_html_e( 'Diagnostic report', 'cart-helper' ); ?></h2>
		<p style="max-width:640px"><?php esc_html_e( 'If something does not work, copy this report and send it with your description of the problem. The plugin does not send it anywhere by itself. It contains versions, settings, totals, recent errors and the list of active plugins. It contains no email addresses, links with tokens, carts or order data. Read it before you send it.', 'cart-helper' ); ?></p>
		<p>
			<button type="button" class="button button-primary" id="cart-helper-copy-report"
				data-copied="<?php echo esc_attr__( 'Copied. You can paste it into your message.', 'cart-helper' ); ?>"
				data-failed="<?php echo esc_attr__( 'Could not copy automatically. The text is selected: press Ctrl+C (Cmd+C on a Mac).', 'cart-helper' ); ?>"><?php esc_html_e( 'Copy diagnostic report', 'cart-helper' ); ?></button>
			<span id="cart-helper-copy-result" role="status" aria-live="polite" style="margin-left:8px"></span>
		</p>
		<textarea id="cart-helper-report" readonly rows="18" spellcheck="false" style="width:100%;max-width:960px;font-family:Consolas,Monaco,monospace;font-size:12px" aria-label="<?php echo esc_attr__( 'Diagnostic report', 'cart-helper' ); ?>"><?php echo esc_textarea( self::report() ); ?></textarea>
		<?php
	}

	/**
	 * @return string Cały raport diagnostyczny.
	 */
	public static function report() {
		$sections = array(
			'Environment'                          => array( __CLASS__, 'environment_lines' ),
			'Cart Helper settings'                 => array( __CLASS__, 'settings_lines' ),
			'Data (totals only)'                   => array( __CLASS__, 'data_lines' ),
			'Background tasks (Action Scheduler)'  => array( __CLASS__, 'task_lines' ),
			'Errors and warnings'                  => array( __CLASS__, 'error_lines' ),
			'Active plugins'                       => array( __CLASS__, 'plugin_lines' ),
		);
		$lines    = array(
			'Cart Helper diagnostic report',
			'Generated: ' . gmdate( 'Y-m-d H:i:s' ) . ' UTC (all times in this report are UTC)',
		);
		foreach ( $sections as $title => $builder ) {
			$lines[] = '';
			$lines[] = '== ' . $title . ' ==';
			try {
				$lines = array_merge( $lines, call_user_func( $builder ) );
			} catch ( \Throwable $e ) {
				// Zepsuty fragment sklepu nie może zabrać całego raportu.
				$lines[] = 'This section failed: ' . Logger::redact( get_class( $e ) . ': ' . $e->getMessage() );
			}
		}
		return implode( "\n", $lines ) . "\n";
	}

	/* ------------------------------------------------------------------ */

	private static function environment_lines() {
		global $wpdb;
		$theme  = wp_get_theme();
		$parent = $theme->parent();
		$hpos   = 'unknown';
		if ( class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) ) {
			$hpos = self::yes_no( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() );
		}
		$checkout = 'no checkout page set';
		$page_id  = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'checkout' ) : 0;
		$post     = $page_id > 0 ? get_post( $page_id ) : null;
		if ( $post ) {
			if ( has_block( 'woocommerce/checkout', $post ) ) {
				$checkout = 'Checkout Blocks';
			} elseif ( has_shortcode( $post->post_content, 'woocommerce_checkout' ) || has_block( 'woocommerce/classic-shortcode', $post ) ) {
				$checkout = 'classic (shortcode)';
			} else {
				$checkout = 'other (page builder or theme template)';
			}
		}
		return array(
			'Cart Helper: ' . CART_HELPER_VERSION,
			'WordPress: ' . get_bloginfo( 'version' ),
			'WooCommerce: ' . ( defined( 'WC_VERSION' ) ? WC_VERSION : 'unknown' ),
			'PHP: ' . PHP_VERSION,
			'Database server: ' . (string) $wpdb->db_server_info(),
			'Theme: ' . $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ) . ( $parent ? ' (parent: ' . $parent->get( 'Name' ) . ' ' . $parent->get( 'Version' ) . ')' : '' ),
			'Site language: ' . get_locale() . ', time zone: ' . wp_timezone_string(),
			'Multisite: ' . self::yes_no( is_multisite() ),
			'External object cache: ' . self::yes_no( wp_using_ext_object_cache() ),
			'PHP memory limit: ' . (string) ini_get( 'memory_limit' ),
			'Environment type: ' . wp_get_environment_type(),
			'WP_DEBUG: ' . self::yes_no( defined( 'WP_DEBUG' ) && WP_DEBUG ),
			'DISABLE_WP_CRON: ' . self::yes_no( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ),
			'HPOS: ' . $hpos,
			'Checkout page: ' . $checkout,
		);
	}

	private static function settings_lines() {
		$blocked = Guard::blocked_reason();
		$alert   = Guard::limit_alert();
		$texts   = get_option( EmailTemplate::OPTION, array() );
		return array(
			'Messages go out to customers: ' . self::yes_no( Mailer::is_live() ),
			'Sending switch (settings): ' . self::on_off( Settings::automation_enabled() ),
			'Cart message switch: ' . self::on_off( Settings::cart_enabled() ),
			'Sending paused by safety lock: ' . ( '' === $blocked ? 'no' : 'yes (' . $blocked . ')' ),
			'Payment reminder switch: ' . self::on_off( Settings::pending_enabled() ),
			'Payment reminder blocked by other code: ' . self::yes_no( PendingReminder::legacy_active() ),
			'Exit popup: ' . self::on_off( Settings::popup_enabled() ),
			'Abandoned after: ' . Settings::abandon_minutes() . ' min',
			'Payment reminder delay: ' . (int) round( Settings::pending_delay() / MINUTE_IN_SECONDS ) . ' min',
			'Link valid: ' . Settings::token_days() . ' days',
			'Personal data kept: ' . Settings::retention_days() . ' days, whole record: ' . Settings::history_days() . ' days',
			'Hourly sending limit: ' . Settings::hourly_limit() . ', reached in the last 24 h: ' . self::yes_no( null !== $alert ),
			'Hourly limit of new saved carts: ' . Settings::capture_limit() . ', reached in the last 24 h: ' . self::yes_no( null !== Guard::capture_alert() ),
			'Consent checkbox: ' . ( Settings::consent_field_enabled() ? 'on' : 'off since ' . gmdate( 'Y-m-d H:i', (int) Settings::all()['consent_off_at'] ) . ' UTC, confirmed by user #' . (int) Settings::all()['consent_off_user'] . ', information below email: ' . ( '' !== Settings::notice_text() ? 'set' : 'empty' ) ),
			'Consent text: ' . ( 0 === strpos( (string) Settings::consent_version(), 'c-' ) ? 'custom' : 'default' ) . ' (version ' . Settings::consent_version() . ')',
			'Custom email texts: ' . self::yes_no( is_array( $texts ) && ! empty( $texts ) ),
			'Test email address: ' . ( '' !== Settings::test_email() ? 'set' : 'not set' ),
		);
	}

	private static function data_lines() {
		$tables = Installer::tables_exist();
		$lines  = array(
			'Database version: ' . (string) get_option( Installer::OPTION_DB_VERSION, '-' ),
			'Plugin tables: ' . ( $tables ? 'present' : 'MISSING' ),
		);
		if ( ! $tables ) {
			return $lines;
		}
		$records = array();
		foreach ( Repository::status_counts() as $row ) {
			$records[] = $row['source'] . '/' . $row['status'] . '=' . (int) $row['n'];
		}
		$lines[] = 'Saved records (type/status): ' . ( $records ? implode( ', ', $records ) : 'none' );
		$results = array();
		foreach ( Repository::event_result_counts( gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ) ) as $row ) {
			$results[] = $row['event_type'] . '/' . $row['result'] . '=' . (int) $row['n'];
		}
		$lines[] = 'Sending and link events, last 7 days: ' . ( $results ? implode( ', ', $results ) : 'none' );
		return $lines;
	}

	private static function task_lines() {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( '\ActionScheduler' ) ) {
			return array( 'Action Scheduler is NOT available' );
		}
		$store = \ActionScheduler::store();
		$hooks = array(
			'abandonment sweep (every 15 min)' => Abandonment::HOOK_SWEEP,
			'cart check'                       => Abandonment::HOOK_CHECK,
			'cart message'                     => Mailer::HOOK_SEND,
			'cart message (older task name)'   => Mailer::LEGACY_HOOK_SEND,
			'payment reminder'                 => PendingReminder::HOOK_SEND,
			'payment reminder (older task name)' => PendingReminder::LEGACY_HOOK_SEND,
			'daily cleanup'                    => Retention::HOOK,
		);
		$lines = array();
		foreach ( $hooks as $label => $hook ) {
			$pending = (int) $store->query_actions( array( 'hook' => $hook, 'status' => \ActionScheduler_Store::STATUS_PENDING ), 'count' );
			$overdue = (int) $store->query_actions(
				array(
					'hook'         => $hook,
					'status'       => \ActionScheduler_Store::STATUS_PENDING,
					'date'         => as_get_datetime_object( time() - self::OVERDUE_AFTER ),
					'date_compare' => '<=',
				),
				'count'
			);
			$failed  = (int) $store->query_actions( array( 'hook' => $hook, 'status' => \ActionScheduler_Store::STATUS_FAILED ), 'count' );
			$done    = $store->query_actions( array( 'hook' => $hook, 'status' => \ActionScheduler_Store::STATUS_COMPLETE, 'orderby' => 'date', 'order' => 'DESC', 'per_page' => 1 ) );
			$last    = 'none on record';
			if ( $done ) {
				$date = $store->get_date( reset( $done ) );
				$date->setTimezone( new \DateTimeZone( 'UTC' ) );
				$last = $date->format( 'Y-m-d H:i:s' );
			}
			$lines[] = $label . ': waiting ' . $pending . ', overdue by more than ' . (int) ( self::OVERDUE_AFTER / MINUTE_IN_SECONDS ) . ' min: ' . $overdue . ', failed: ' . $failed . ', last completed (scheduled for): ' . $last;
		}
		return $lines;
	}

	private static function error_lines() {
		$lines = array(
			'WooCommerce logging: ' . self::on_off( 'no' !== get_option( 'woocommerce_logs_logging_enabled', 'yes' ) ),
			'Errors today: ' . Logger::error_count( 1 ) . ', last 7 days: ' . Logger::error_count( 7 ) . ', last ' . Logger::KEEP_DAYS . ' days: ' . Logger::error_count( Logger::KEEP_DAYS ),
		);
		$entries = Logger::recent();
		if ( ! $entries ) {
			$lines[] = 'Recent entries: none';
		}
		foreach ( $entries as $entry ) {
			$lines[] = gmdate( 'Y-m-d H:i:s', (int) $entry['last'] ) . ' ' . strtoupper( $entry['level'] ) . ' [' . $entry['code'] . '] ' . $entry['message'] . self::ref_text( $entry ) . ' (x' . (int) $entry['n'] . ')';
		}
		return $lines;
	}

	private static function plugin_lines() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all    = get_plugins();
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_unique( array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) ) );
		}
		$lines = array();
		foreach ( $active as $file ) {
			$lines[] = isset( $all[ $file ] ) ? wp_strip_all_tags( $all[ $file ]['Name'] ) . ' ' . $all[ $file ]['Version'] : dirname( $file );
		}
		sort( $lines, SORT_NATURAL | SORT_FLAG_CASE );
		return $lines ? $lines : array( 'none' );
	}

	private static function ref_text( array $entry ) {
		$parts = array();
		foreach ( isset( $entry['ref'] ) && is_array( $entry['ref'] ) ? $entry['ref'] : array() as $key => $value ) {
			$parts[] = $key . ' ' . (int) $value;
		}
		return $parts ? ' (' . implode( ', ', $parts ) . ')' : '';
	}

	private static function yes_no( $value ) {
		return $value ? 'yes' : 'no';
	}

	private static function on_off( $value ) {
		return $value ? 'on' : 'off';
	}
}
