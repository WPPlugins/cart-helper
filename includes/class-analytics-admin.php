<?php
/**
 * Ekran admina "Raporty": tabele z liczbami z Analytics (bez wykresów, te są w Etapie 7).
 *
 * @package CartHelper
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

final class AnalyticsAdmin {

	const PAGE_SLUG = 'cart-helper-reports';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ), 13 );
	}

	public static function register_menu() {
		Dashboard::track(
			add_submenu_page(
				Plugin::MENU_SLUG,
				__( 'Reports', 'cart-helper' ),
				__( 'Reports', 'cart-helper' ),
				'manage_woocommerce',
				self::PAGE_SLUG,
				array( __CLASS__, 'render' )
			)
		);
	}

	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$ready = Installer::tables_exist();
		?>
		<?php AdminUi::open( self::PAGE_SLUG, __( 'Reports', 'cart-helper' ) ); ?>
			<?php if ( ! $ready ) : ?>
				<p><?php esc_html_e( 'Plugin tables are missing. Deactivate and activate the plugin again.', 'cart-helper' ); ?></p>
				<?php
				AdminUi::close();
				return;
			endif;
			$days_attr = Analytics::attribution_days();
			?>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: attribution window in days, 2: history retention in days */
						__( 'The period is counted from the date the attempt (cart or order) was created. Sales are attributed to a message when the customer clicked its link no more than %1$d days before paying. Records older than %2$d days are deleted, so longer periods will not reach further back.', 'cart-helper' ),
						$days_attr,
						Settings::history_days()
					)
				);
				?>
			</p>
			<p><?php echo esc_html( Dashboard::scanner_note() ); ?></p>
			<p><?php esc_html_e( 'A message handed over for sending does not mean it was delivered. The last 3 days or so of the period may still change (the link stays valid for a few days).', 'cart-helper' ); ?></p>
			<?php
			$reports = array();
			foreach ( array( Status::SOURCE_CHECKOUT, Status::SOURCE_PENDING ) as $source ) {
				foreach ( Analytics::periods() as $days ) {
					$reports[ $source ][ $days ] = Analytics::report( $days, $source );
				}
				self::render_source( $source, $reports[ $source ] );
			}
			self::render_combined( $reports );
		AdminUi::close();
	}

	/**
	 * @param string  $source  Źródło.
	 * @param array[] $periods Raporty wg liczby dni.
	 */
	private static function render_source( $source, array $periods ) {
		$is_co = Status::SOURCE_CHECKOUT === $source;
		$title = $is_co ? __( 'Abandoned checkouts (checkout)', 'cart-helper' ) : __( 'Unpaid orders (pending)', 'cart-helper' );

		$lines = array(
			array( $is_co ? __( 'Saved attempts', 'cart-helper' ) : __( 'Unpaid orders (saved)', 'cart-helper' ), 'started' ),
			array( Settings::notice_used() ? __( 'With a saved address', 'cart-helper' ) : __( 'With consent', 'cart-helper' ), 'consent' ),
			array( __( 'of which saved from the exit popup', 'cart-helper' ), 'popup_signups' ),
			array( __( 'from the exit popup: later paid', 'cart-helper' ), 'popup_paid' ),
			array( __( 'Considered abandoned', 'cart-helper' ), 'abandoned' ),
			array( Settings::notice_used() ? __( 'Abandoned, eligible for contact', 'cart-helper' ) : __( 'Abandoned with consent (eligible for contact)', 'cart-helper' ), 'qualified' ),
			array( __( 'In the sending queue (queued)', 'cart-helper' ), 'queued' ),
			array( __( 'Sent (handed over to the mail transport)', 'cart-helper' ), 'sent' ),
			array( __( 'of which sent manually', 'cart-helper' ), 'sent_manual' ),
			array( __( 'Failed sending attempts', 'cart-helper' ), 'send_failed' ),
			array( __( 'Link clicks (records)', 'cart-helper' ), 'clicked' ),
			array( __( 'Uncertain clicks only (possible mail scanner, not counted)', 'cart-helper' ), 'clicked_uncertain' ),
			array( __( 'Clicks with no effect (products unavailable)', 'cart-helper' ), 'click_no_effect' ),
			array( __( 'Paid after the message was sent', 'cart-helper' ), 'paid_after_send' ),
			array( __( 'of which recovered from email', 'cart-helper' ), 'attributed' ),
			array( __( 'of which paid, not attributed to email', 'cart-helper' ), 'unattributed' ),
			array( __( 'Paid, but later invalidated', 'cart-helper' ), 'paid_voided' ),
			array( __( 'Paid, order not found', 'cart-helper' ), 'no_order' ),
		);
		?>
		<h2><?php echo esc_html( $title ); ?></h2>
		<div class="ch-panel ch-panel--scroll"><table class="ch-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Count', 'cart-helper' ); ?></th>
					<?php foreach ( $periods as $days => $unused ) : ?>
						<th scope="col"><?php echo esc_html( sprintf( /* translators: number of days */ __( '%d days', 'cart-helper' ), $days ) ); ?></th>
					<?php endforeach; ?>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $lines as $line ) : ?>
				<tr>
					<th scope="row"><?php echo esc_html( $line[0] ); ?></th>
					<?php foreach ( $periods as $report ) : ?>
						<td><?php echo esc_html( self::num( $report['funnel'][ $line[1] ] ) ); ?></td>
					<?php endforeach; ?>
				</tr>
			<?php endforeach; ?>
				<?php
				self::money_row( __( 'Recovered from email: amount', 'cart-helper' ), $periods, 'revenue' );
				self::money_row( __( 'Paid, not attributed to email: amount', 'cart-helper' ), $periods, 'unattributed' );
				foreach ( array(
					array( __( 'Clicks / sent', 'cart-helper' ), 'click_per_sent' ),
					array( __( 'Attributed purchases / sent', 'cart-helper' ), 'attributed_per_sent' ),
					array( __( 'Attributed purchases / clicked', 'cart-helper' ), 'attributed_per_click' ),
					array( __( 'All paid after sending / sent', 'cart-helper' ), 'paid_per_sent' ),
				) as $rate ) :
					?>
					<tr>
						<th scope="row"><?php echo esc_html( $rate[0] ); ?></th>
						<?php foreach ( $periods as $report ) : ?>
							<td><?php echo esc_html( self::pct( $report['rates'][ $rate[1] ] ) ); ?></td>
						<?php endforeach; ?>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table></div>
		<?php
	}

	private static function render_combined( array $reports ) {
		?>
		<h2><?php esc_html_e( 'Total (each order counted once)', 'cart-helper' ); ?></h2>
		<div class="ch-panel ch-panel--scroll"><table class="ch-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Count', 'cart-helper' ); ?></th>
					<?php foreach ( Analytics::periods() as $days ) : ?>
						<th scope="col"><?php echo esc_html( sprintf( /* translators: number of days */ __( '%d days', 'cart-helper' ), $days ) ); ?></th>
					<?php endforeach; ?>
				</tr>
			</thead>
			<tbody>
				<tr>
					<th scope="row"><?php esc_html_e( 'Revenue attributed to both reminders', 'cart-helper' ); ?></th>
					<?php
					foreach ( Analytics::periods() as $days ) {
						echo '<td>' . esc_html( self::money( Analytics::combined_revenue( array( $reports[ Status::SOURCE_CHECKOUT ][ $days ], $reports[ Status::SOURCE_PENDING ][ $days ] ) ) ) ) . '</td>';
					}
					?>
				</tr>
			</tbody>
		</table></div>
		<?php
	}

	private static function money_row( $label, array $periods, $key ) {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th>';
		foreach ( $periods as $report ) {
			echo '<td>' . esc_html( self::money( $report[ $key ] ) ) . '</td>';
		}
		echo '</tr>';
	}

	/**
	 * @param array<string,int> $by_currency Waluta => grosze.
	 */
	public static function money( array $by_currency ) {
		if ( ! $by_currency ) {
			return number_format_i18n( 0, 2 );
		}
		$parts = array();
		foreach ( $by_currency as $currency => $cents ) {
			$parts[] = number_format_i18n( $cents / 100, 2 ) . ' ' . $currency;
		}
		return implode( '; ', $parts );
	}

	public static function num( $value ) {
		return null === $value ? '-' : (string) (int) $value; // Krok, który nie dotyczy źródła, to kreska, nie zero.
	}

	public static function pct( $value ) {
		return null === $value ? __( 'no data', 'cart-helper' ) : number_format_i18n( $value, 1 ) . '%';
	}
}
