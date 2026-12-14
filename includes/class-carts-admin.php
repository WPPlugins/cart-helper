<?php
/**
 * Ekran "Koszyki": lista prób z filtrami i szczegóły jednej próby (tylko odczyt).
 *
 * Adresy e-mail są zasłonięte (a***@g***.com), tokenów i ich hashy nie pokazujemy wcale.
 * Pozycje koszyka pochodzą z zapisanych id, a nazwy z WooCommerce w chwili wyświetlenia.
 *
 * @package CartHelper
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

final class CartsAdmin {

	const PAGE_SLUG = 'cart-helper-carts';
	const PER_PAGE  = 20;

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ), 11 );
	}

	public static function register_menu() {
		Dashboard::track(
			add_submenu_page(
				Plugin::MENU_SLUG,
				__( 'Carts', 'cart-helper' ),
				__( 'Carts', 'cart-helper' ),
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
		AdminUi::open( self::PAGE_SLUG, __( 'Carts', 'cart-helper' ) );
		if ( ! Installer::tables_exist() ) {
			echo '<p>' . esc_html__( 'Plugin tables are missing. Deactivate and activate the plugin again.', 'cart-helper' ) . '</p>';
			AdminUi::close();
			return;
		}
		$id = isset( $_GET['ch_id'] ) ? absint( wp_unslash( $_GET['ch_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- odczyt, id jest liczbą.
		if ( $id ) {
			self::render_detail( $id );
		} else {
			self::render_list();
		}
		AdminUi::close();
	}

	private static function filters() {
		// phpcs:disable WordPress.Security.NonceVerification -- filtry odczytu, wszystko przechodzi przez whitelisty.
		$days   = isset( $_GET['ch_days'] ) ? absint( wp_unslash( $_GET['ch_days'] ) ) : 30;
		$status = isset( $_GET['ch_status'] ) ? sanitize_key( wp_unslash( $_GET['ch_status'] ) ) : '';
		$page   = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		// phpcs:enable
		return array(
			'days'   => ( 0 === $days || in_array( $days, Analytics::periods(), true ) ) ? $days : 30,
			'source' => Dashboard::filter_source(),
			'status' => Status::is_valid( $status ) ? $status : '',
			'page'   => $page,
		);
	}

	private static function render_list() {
		$f    = self::filters();
		$list = Repository::list_rows( array( 'source' => $f['source'], 'status' => $f['status'], 'days' => $f['days'] ), $f['page'], self::PER_PAGE );
		?>
		<form class="ch-filters" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>">
			<div>
				<label for="ch-days"><?php esc_html_e( 'Period', 'cart-helper' ); ?></label>
				<select id="ch-days" name="ch_days">
					<?php foreach ( Analytics::periods() as $p ) : ?>
						<option value="<?php echo esc_attr( (string) $p ); ?>" <?php selected( $f['days'], $p ); ?>><?php echo esc_html( sprintf( /* translators: number of days */ __( 'Last %d days', 'cart-helper' ), $p ) ); ?></option>
					<?php endforeach; ?>
					<option value="0" <?php selected( $f['days'], 0 ); ?>><?php esc_html_e( 'Entire saved period', 'cart-helper' ); ?></option>
				</select>
			</div>
			<div>
				<label for="ch-source"><?php esc_html_e( 'Source', 'cart-helper' ); ?></label>
				<select id="ch-source" name="ch_source">
					<option value="" <?php selected( $f['source'], '' ); ?>><?php esc_html_e( 'Both sources', 'cart-helper' ); ?></option>
					<?php foreach ( Status::sources() as $s ) : ?>
						<option value="<?php echo esc_attr( $s ); ?>" <?php selected( $f['source'], $s ); ?>><?php echo esc_html( Dashboard::source_label( $s ) ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<div>
				<label for="ch-status"><?php esc_html_e( 'Status', 'cart-helper' ); ?></label>
				<select id="ch-status" name="ch_status">
					<option value="" <?php selected( $f['status'], '' ); ?>><?php esc_html_e( 'All statuses', 'cart-helper' ); ?></option>
					<?php foreach ( Status::all() as $s ) : ?>
						<option value="<?php echo esc_attr( $s ); ?>" <?php selected( $f['status'], $s ); ?>><?php echo esc_html( Dashboard::status_label( $s ) ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<div><?php submit_button( __( 'Filter', 'cart-helper' ), 'secondary', '', false ); ?></div>
		</form>
		<p class="ch-muted">
			<?php
			echo esc_html(
				sprintf(
					/* translators: number of attempts found */
					_n( 'Found %d attempt.', 'Found %d attempts.', $list['total'], 'cart-helper' ),
					$list['total']
				)
			);
			?>
		</p>
		<?php
		if ( ! $list['rows'] ) {
			echo '<p>' . esc_html__( 'No attempts match the selected filters.', 'cart-helper' ) . '</p>';
			return;
		}
		echo '<div class="ch-panel ch-panel--scroll">';
		Dashboard::carts_table( $list['rows'] );
		echo '</div>';

		$pages = (int) ceil( $list['total'] / self::PER_PAGE );
		if ( $pages > 1 ) {
			$links = paginate_links(
				array(
					'base'      => add_query_arg( 'paged', '%#%' ),
					'format'    => '',
					'current'   => $f['page'],
					'total'     => $pages,
					'prev_text' => '&laquo;',
					'next_text' => '&raquo;',
				)
			);
			if ( $links ) {
				echo '<div class="ch-pagination tablenav-pages">' . wp_kses_post( $links ) . '</div>';
			}
		}
	}

	private static function render_detail( $id ) {
		$row  = Repository::get( $id );
		$back = '<p><a href="' . esc_url( Dashboard::page_url( self::PAGE_SLUG ) ) . '">&larr; ' . esc_html__( 'Back to the list', 'cart-helper' ) . '</a></p>';
		if ( null === $row ) {
			echo $back; // phpcs:ignore WordPress.Security.EscapeOutput -- zbudowane z esc_url/esc_html.
			echo '<p>' . esc_html__( 'This attempt was not found. It may have been deleted after the retention period.', 'cart-helper' ) . '</p>';
			return;
		}

		$order = ! empty( $row['order_id'] ) ? wc_get_order( (int) $row['order_id'] ) : false;
		$flags    = Repository::activity_flags( array( $id ) );
		$flag     = $flags[ $id ];
		$outcomes = Analytics::outcomes( array( $row ) );

		if ( ! empty( $row['consent'] ) ) {
			$consent = sprintf(
				/* translators: 1: consent date, 2: consent text version */
				__( 'yes (since %1$s, text version: %2$s)', 'cart-helper' ),
				Dashboard::fmt_date( $row['consent_at'] ),
				'' !== (string) $row['consent_text_version'] ? $row['consent_text_version'] : '-'
			);
			$wording = Settings::consent_wording_for( $row );
			if ( $wording ) {
				/* translators: text of the consent shown to the customer */
				$consent .= '. ' . sprintf( __( 'Wording: %s', 'cart-helper' ), implode( ' / ', $wording ) );
			}
		} elseif ( ! empty( $row['consent_withdrawn_at'] ) ) {
			$consent = sprintf( /* translators: date */ __( 'withdrawn (%s)', 'cart-helper' ), Dashboard::fmt_date( $row['consent_withdrawn_at'] ) );
		} elseif ( Repository::is_notice( $row ) ) {
			$consent = __( 'none (saved without a consent checkbox)', 'cart-helper' );
		} else {
			$consent = Status::SOURCE_PENDING === $row['source'] ? __( 'not applicable (the unpaid order message is transactional)', 'cart-helper' ) : __( 'none', 'cart-helper' );
		}

		$kv = array(
			__( 'Source', 'cart-helper' )               => esc_html( Dashboard::source_label( $row['source'] ) ),
			__( 'Status', 'cart-helper' )               => Dashboard::outcome_chip( $row['status'], isset( $outcomes[ $id ] ) ? $outcomes[ $id ] : '' ),
			__( 'Customer', 'cart-helper' )               => esc_html( null === $row['email'] ? __( 'none (not saved, or deleted after the retention period)', 'cart-helper' ) : Dashboard::mask_email( $row['email'] ) ),
			__( 'Consent to contact', 'cart-helper' )     => esc_html( $consent ),
			__( 'Created', 'cart-helper' )            => esc_html( Dashboard::fmt_date( $row['created_at'] ) ),
			__( 'Last activity', 'cart-helper' )   => esc_html( Dashboard::fmt_date( $row['last_activity_at'] ) ),
			__( 'Marked as abandoned', 'cart-helper' )  => esc_html( Dashboard::fmt_date( $row['abandoned_at'] ) ),
			__( 'Amount', 'cart-helper' )                => esc_html( null === $row['cart_total'] ? '-' : number_format_i18n( (float) $row['cart_total'], 2 ) . ' ' . $row['currency'] ),
			__( 'Message sent', 'cart-helper' )    => esc_html( $flag['sent'] ? __( 'yes (handed over to the mail system)', 'cart-helper' ) : __( 'no', 'cart-helper' ) ),
			__( 'Link clicked', 'cart-helper' )       => esc_html( $flag['clicked'] ? __( 'yes (may be a mail scanner)', 'cart-helper' ) : ( ! empty( $flag['uncertain'] ) ? __( 'uncertain (possible mail scanner, not counted)', 'cart-helper' ) : __( 'no', 'cart-helper' ) ) ),
			__( 'Personal data', 'cart-helper' )         => esc_html( empty( $row['anonymized_at'] ) ? __( 'stored', 'cart-helper' ) : sprintf( /* translators: date */ __( 'deleted (%s)', 'cart-helper' ), Dashboard::fmt_date( $row['anonymized_at'] ) ) ),
		);
		if ( $order instanceof \WC_Order ) {
			$kv[ __( 'Order', 'cart-helper' ) ] = '<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a> (' . esc_html( wc_get_order_status_name( $order->get_status() ) ) . ')';
		} elseif ( ! empty( $row['order_id'] ) ) {
			$kv[ __( 'Order', 'cart-helper' ) ] = esc_html( '#' . (int) $row['order_id'] . ' ' . __( '(not found)', 'cart-helper' ) );
		}

		echo $back; // phpcs:ignore WordPress.Security.EscapeOutput -- zbudowane z esc_url/esc_html.
		echo '<h2>' . esc_html( sprintf( /* translators: attempt number */ __( 'Attempt #%d', 'cart-helper' ), $id ) ) . '</h2>';
		echo '<table class="ch-table ch-table--kv"><tbody>';
		foreach ( $kv as $label => $html ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . $html . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- wartości zabezpieczone wyżej.
		}
		echo '</tbody></table>';

		self::render_items( $row );
		self::render_events( $id );
	}

	private static function render_items( array $row ) {
		echo '<h2>' . esc_html__( 'Cart', 'cart-helper' ) . '</h2>';
		$items = Repository::get_cart_items( $row );
		if ( ! $items ) {
			echo '<p>' . esc_html__( 'No saved items (they are deleted after an opt-out or after the retention period).', 'cart-helper' ) . '</p>';
			return;
		}
		echo '<table class="ch-table ch-table--cards"><thead><tr><th scope="col">' . esc_html__( 'Product', 'cart-helper' ) . '</th><th scope="col">' . esc_html__( 'Variant', 'cart-helper' ) . '</th><th scope="col">' . esc_html__( 'Quantity', 'cart-helper' ) . '</th></tr></thead><tbody>';
		foreach ( $items as $item ) {
			$pid     = isset( $item['product_id'] ) ? (int) $item['product_id'] : 0;
			$vid     = isset( $item['variation_id'] ) ? (int) $item['variation_id'] : 0;
			$product = wc_get_product( $vid ? $vid : $pid );
			$name    = $product ? $product->get_name() : sprintf( /* translators: product ID */ __( 'Product #%d (unavailable)', 'cart-helper' ), $pid );
			$attrs   = array();
			foreach ( isset( $item['variation'] ) && is_array( $item['variation'] ) ? $item['variation'] : array() as $key => $value ) {
				$attrs[] = str_replace( 'attribute_', '', (string) $key ) . ': ' . (string) $value;
			}
			echo '<tr><td data-label="' . esc_attr__( 'Product', 'cart-helper' ) . '">' . esc_html( $name ) . '</td><td data-label="' . esc_attr__( 'Variant', 'cart-helper' ) . '">' . esc_html( $attrs ? implode( ', ', $attrs ) : '-' ) . '</td><td data-label="' . esc_attr__( 'Quantity', 'cart-helper' ) . '">' . esc_html( (string) ( isset( $item['quantity'] ) ? (int) $item['quantity'] : 1 ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function render_events( $id ) {
		$types   = array(
			'created'          => __( 'Attempt saved', 'cart-helper' ),
			'popup_signup'     => __( 'Saved from the exit popup', 'cart-helper' ),
			'status_changed'   => __( 'Status change', 'cart-helper' ),
			'consent_given'    => __( 'Consent given', 'cart-helper' ),
			'consent_wording'  => __( 'Consent wording recorded', 'cart-helper' ),
			'consent_required' => __( 'Reminder cancelled: the consent checkbox was turned back on', 'cart-helper' ),
			'consent_withdrawn' => __( 'Consent withdrawn', 'cart-helper' ),
			'email_voided'     => __( 'Saved address dropped (the customer removed or changed it)', 'cart-helper' ),
			'cart_emptied'     => __( 'Reminder cancelled: the customer emptied the cart', 'cart-helper' ),
			'saved_without_box' => __( 'Saved without a consent checkbox', 'cart-helper' ),
			'optout'           => __( 'Opted out of reminders', 'cart-helper' ),
			'abandon_check'    => __( 'Abandonment check', 'cart-helper' ),
			'send_attempt'     => __( 'Sending attempt', 'cart-helper' ),
			'send_skipped'     => __( 'Sending skipped', 'cart-helper' ),
			'link_clicked'     => __( 'Link click', 'cart-helper' ),
			'order_linked'     => __( 'Order linked', 'cart-helper' ),
			'link_confirmed'   => __( 'Uncertain click confirmed by an order or payment', 'cart-helper' ),
			'manual_send'      => __( 'Manual sending', 'cart-helper' ),
			'anonymized'       => __( 'Personal data deleted', 'cart-helper' ),
		);
		$results = array(
			'handed_to_transport'      => __( 'handed over to the mail system', 'cart-helper' ),
			'test_handed_to_transport' => __( 'handed over to the mail system (test address)', 'cart-helper' ),
			'failed'                   => __( 'error', 'cart-helper' ),
			'automation_off'           => __( 'automation disabled', 'cart-helper' ),
			'cart_reminders'           => __( 'cart reminders', 'cart-helper' ),
			'order_reminders'          => __( 'payment reminders', 'cart-helper' ),
			'opted_out'                => __( 'the address opted out', 'cart-helper' ),
			'test_mode'                => __( 'test mode (old entries)', 'cart-helper' ), // Tryb testowy już nie istnieje; etykieta zostaje dla starej historii.
			'sending_blocked'          => __( 'sending paused (site copy)', 'cart-helper' ),
			'restored'                 => __( 'cart restored', 'cart-helper' ),
			'to_payment'               => __( 'proceeded to payment', 'cart-helper' ),
			'cart_unavailable'         => __( 'products unavailable', 'cart-helper' ),
			'uncertain'                => __( 'uncertain, not counted', 'cart-helper' ),
			'confirmed'                => __( 'confirmed', 'cart-helper' ),
			'address_limit'            => __( 'message limit for this address', 'cart-helper' ),
			'stale'                    => __( 'too old to send after the pause', 'cart-helper' ),
			'unknown'                  => __( 'sending interrupted, result unknown', 'cart-helper' ),
			'send_unknown'             => __( 'sending interrupted, result unknown', 'cart-helper' ),
		);

		$doubts = array(
			'too_soon' => __( 'opened right after sending', 'cart-helper' ),
			'scanner'  => __( 'opened by a known scanner or tool', 'cart-helper' ),
			'head'     => __( 'address check without opening the page', 'cart-helper' ),
		);

		echo '<h2>' . esc_html__( 'Event history', 'cart-helper' ) . '</h2>';
		$events = Repository::get_events( $id );
		if ( ! $events ) {
			echo '<p>' . esc_html__( 'No events.', 'cart-helper' ) . '</p>';
			return;
		}
		echo '<table class="ch-table ch-table--cards"><thead><tr><th scope="col">' . esc_html__( 'When', 'cart-helper' ) . '</th><th scope="col">' . esc_html__( 'Event', 'cart-helper' ) . '</th><th scope="col">' . esc_html__( 'Details', 'cart-helper' ) . '</th></tr></thead><tbody>';
		foreach ( $events as $e ) {
			if ( Repository::EVENT_OLD_LINK === $e['event_type'] ) {
				continue; // Techniczny zapis (odciski poprzedniego linku), nie zdarzenie dla człowieka.
			}
			$bits = array();
			if ( ! empty( $e['status_from'] ) || ! empty( $e['status_to'] ) ) {
				$names  = array_filter( array( $e['status_from'], $e['status_to'] ) );
				$bits[] = implode( ' → ', array_map( array( Dashboard::class, 'status_label' ), $names ) );
			}
			if ( ! empty( $e['result'] ) ) {
				$bits[] = isset( $results[ $e['result'] ] ) ? $results[ $e['result'] ] : $e['result'];
			}
			if ( ! empty( $e['detail'] ) ) {
				if ( isset( $doubts[ $e['detail'] ] ) && 'link_clicked' === $e['event_type'] ) {
					$bits[] = $doubts[ $e['detail'] ];
				} else {
					$bits[] = $e['detail'];
				}
			}
			echo '<tr><td data-label="' . esc_attr__( 'When', 'cart-helper' ) . '">' . esc_html( Dashboard::fmt_date( $e['created_at'] ) ) . '</td><td data-label="' . esc_attr__( 'Event', 'cart-helper' ) . '">' . esc_html( isset( $types[ $e['event_type'] ] ) ? $types[ $e['event_type'] ] : $e['event_type'] ) . '</td><td data-label="' . esc_attr__( 'Details', 'cart-helper' ) . '">' . esc_html( $bits ? implode( '; ', $bits ) : '-' ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}
}
