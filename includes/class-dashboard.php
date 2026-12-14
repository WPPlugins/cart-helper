<?php
/**
 * Panel "Cart Helper": KPI, wykresy dzienne (SVG), lejek, ostatnie próby. Wspólne pomocniki ekranów admina.
 *
 * Liczby pochodzą wyłącznie z Analytics (te same reguły co ekran "Raporty", D43-D46) i z bazy.
 * Brak danych pokazujemy jako "brak danych" albo kreskę, nigdy jako wymyślone zero.
 * Style ładują się tylko na ekranach wtyczki (lista hooków z add_menu_page / add_submenu_page).
 *
 * @package CartHelper
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

final class Dashboard {

	const STYLE_HANDLE = 'cart-helper-admin';

	/** @var string[] Hooki ekranów wtyczki (zwrócone przez add_menu_page / add_submenu_page). */
	private static $screens = array();

	public static function init() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Zapamiętuje ekran wtyczki, na którym wolno ładować styl.
	 *
	 * @param string|false $hook_suffix Wynik add_menu_page / add_submenu_page.
	 */
	public static function track( $hook_suffix ) {
		if ( is_string( $hook_suffix ) && '' !== $hook_suffix ) {
			self::$screens[] = $hook_suffix;
		}
	}

	/**
	 * @return string[]
	 */
	public static function screens() {
		return self::$screens;
	}

	public static function enqueue( $hook_suffix ) {
		if ( ! in_array( $hook_suffix, self::$screens, true ) ) {
			return; // Żaden inny ekran admina nie dostaje naszych plików.
		}
		wp_enqueue_style( self::STYLE_HANDLE, CART_HELPER_URL . 'assets/admin.css', array(), CART_HELPER_VERSION );
	}

	/* ------------------------------------------------------------------ */
	/* Filtry z adresu (tylko odczyt, whitelist)                           */
	/* ------------------------------------------------------------------ */

	/**
	 * @return int Jedna z wartości Analytics::periods().
	 */
	public static function filter_days() {
		$days = isset( $_GET['ch_days'] ) ? absint( wp_unslash( $_GET['ch_days'] ) ) : 30; // phpcs:ignore WordPress.Security.NonceVerification -- filtr odczytu, whitelist.
		return in_array( $days, Analytics::periods(), true ) ? $days : 30;
	}

	/**
	 * @return string Pusty ciąg (oba źródła), `checkout` albo `pending`.
	 */
	public static function filter_source() {
		$source = isset( $_GET['ch_source'] ) ? sanitize_key( wp_unslash( $_GET['ch_source'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- filtr odczytu, whitelist.
		return Status::is_valid_source( $source ) ? $source : '';
	}

	public static function page_url( $slug, array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => $slug ), $args ), admin_url( 'admin.php' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Etykiety i formatowanie                                             */
	/* ------------------------------------------------------------------ */

	public static function status_label( $status ) {
		$map = array(
			Status::ACTIVE     => __( 'Active', 'cart-helper' ),
			Status::ABANDONED  => __( 'Abandoned', 'cart-helper' ),
			Status::QUEUED     => __( 'Queued', 'cart-helper' ),
			Status::SENT       => __( 'Sent', 'cart-helper' ),
			Status::CLICKED    => __( 'Clicked', 'cart-helper' ),
			Status::RECOVERED  => __( 'Recovered', 'cart-helper' ),
			Status::EXPIRED    => __( 'Expired', 'cart-helper' ),
			Status::SUPPRESSED => __( 'Suppressed', 'cart-helper' ),
		);
		return isset( $map[ $status ] ) ? $map[ $status ] : (string) $status;
	}

	public static function source_label( $source ) {
		return Status::SOURCE_PENDING === $source ? __( 'Unpaid order', 'cart-helper' ) : __( 'Abandoned checkout', 'cart-helper' );
	}

	/**
	 * Chip statusu (HTML już zabezpieczony).
	 */
	public static function chip( $status ) {
		$class = array(
			Status::RECOVERED => 'good',
			Status::SENT      => 'info',
			Status::CLICKED   => 'info',
			Status::QUEUED    => 'warn',
			Status::ABANDONED => 'warn',
		);
		return '<span class="ch-chip' . ( isset( $class[ $status ] ) ? ' ch-chip--' . esc_attr( $class[ $status ] ) : '' ) . '">' . esc_html( self::status_label( $status ) ) . '</span>';
	}

	/**
	 * Chip rekordu na liście i w szczegółach: opłacone po wiadomości dostają "Odzyskany z maila" albo
	 * "Opłacony bez przypisania do maila", reszta zwykły status.
	 *
	 * @param string $status  Status rekordu.
	 * @param string $outcome Wynik z Analytics::outcomes() albo ''.
	 * @return string HTML już zabezpieczony.
	 */
	public static function outcome_chip( $status, $outcome ) {
		$map = array(
			'attributed'   => array( 'good', __( 'Recovered from email', 'cart-helper' ) ),
			'unattributed' => array( 'warn', __( 'Paid, not attributed to email', 'cart-helper' ) ),
			'voided'       => array( 'bad', __( 'Paid, but later invalidated', 'cart-helper' ) ),
		);
		if ( ! isset( $map[ $outcome ] ) ) {
			return self::chip( $status );
		}
		return '<span class="ch-chip ch-chip--' . esc_attr( $map[ $outcome ][0] ) . '">' . esc_html( $map[ $outcome ][1] ) . '</span>';
	}

	/**
	 * Format daty i godziny zgodny z ustawieniami WordPressa (Ustawienia > Ogólne).
	 */
	public static function datetime_format() {
		return trim( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
	}

	/**
	 * Data z bazy (UTC) w strefie sklepu.
	 */
	public static function fmt_date( $utc ) {
		if ( empty( $utc ) ) {
			return '-';
		}
		$ts = strtotime( $utc . ' UTC' );
		return $ts ? wp_date( self::datetime_format(), $ts ) : '-';
	}

	/**
	 * Adres e-mail zasłonięty (a***@g***.com): w panelu nie pokazujemy pełnych adresów klientów.
	 */
	public static function mask_email( $email ) {
		$email = (string) $email;
		if ( '' === $email || false === strpos( $email, '@' ) ) {
			return '-';
		}
		list( $local, $domain ) = explode( '@', $email, 2 );
		$dot  = strrpos( $domain, '.' );
		$host = false === $dot ? $domain : substr( $domain, 0, $dot );
		$tld  = false === $dot ? '' : substr( $domain, $dot );
		return substr( $local, 0, 1 ) . '***@' . substr( $host, 0, 1 ) . '***' . $tld;
	}

	/**
	 * @param array<string,int> $by_currency Waluta => grosze.
	 */
	public static function money( array $by_currency ) {
		if ( ! $by_currency ) {
			return number_format_i18n( 0, 2 ) . ' ' . get_woocommerce_currency();
		}
		return AnalyticsAdmin::money( $by_currency );
	}

	public static function pending_state_text() {
		if ( PendingReminder::legacy_active() ) {
			return __( 'disabled: reminders are sent by other code', 'cart-helper' );
		}
		if ( ! Settings::pending_enabled() ) {
			return __( 'disabled in Settings (manual sending in the order is available)', 'cart-helper' );
		}
		if ( PendingReminder::is_auto_live() ) {
			return sprintf(
				/* translators: number of minutes */
				__( 'enabled: %d min after the order is placed', 'cart-helper' ),
				(int) round( Settings::pending_delay() / 60 )
			);
		}
		return __( 'disabled (manual sending in the order is available)', 'cart-helper' );
	}

	public static function mode_text() {
		if ( Guard::sending_blocked() ) {
			return __( 'Sending paused: a copy of the site or a non-production environment.', 'cart-helper' );
		}
		if ( Mailer::is_live() ) {
			return __( 'Sending enabled: messages go out to customers.', 'cart-helper' );
		}
		return __( 'Sending disabled: nothing is being sent.', 'cart-helper' );
	}

	/* ------------------------------------------------------------------ */
	/* Tabela prób (panel i ekran "Koszyki")                               */
	/* ------------------------------------------------------------------ */

	/**
	 * @param array[] $rows Wiersze z Repository::list_rows().
	 */
	public static function carts_table( array $rows ) {
		$flags    = Repository::activity_flags( wp_list_pluck( $rows, 'id' ) );
		$outcomes = Analytics::outcomes( $rows );
		?>
		<table class="ch-table ch-table--cards ch-table--carts">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Number', 'cart-helper' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Source', 'cart-helper' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'cart-helper' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Created', 'cart-helper' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Customer', 'cart-helper' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Amount', 'cart-helper' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Mail sent', 'cart-helper' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Clicked through', 'cart-helper' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Order', 'cart-helper' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $rows as $row ) : ?>
				<?php
				$id    = (int) $row['id'];
				$flag  = isset( $flags[ $id ] ) ? $flags[ $id ] : array( 'sent' => false, 'clicked' => false, 'uncertain' => false );
				$order = ! empty( $row['order_id'] ) ? wc_get_order( (int) $row['order_id'] ) : false;
				?>
				<tr>
					<td data-label="<?php esc_attr_e( 'Number', 'cart-helper' ); ?>"><a href="<?php echo esc_url( self::page_url( CartsAdmin::PAGE_SLUG, array( 'ch_id' => $id ) ) ); ?>">#<?php echo esc_html( (string) $id ); ?></a></td>
					<td data-label="<?php esc_attr_e( 'Source', 'cart-helper' ); ?>"><?php echo esc_html( self::source_label( $row['source'] ) ); ?></td>
					<td data-label="<?php esc_attr_e( 'Status', 'cart-helper' ); ?>"><?php echo self::outcome_chip( $row['status'], isset( $outcomes[ $id ] ) ? $outcomes[ $id ] : '' ); // phpcs:ignore WordPress.Security.EscapeOutput -- outcome_chip() escapuje. ?></td>
					<td data-label="<?php esc_attr_e( 'Created', 'cart-helper' ); ?>"><?php echo esc_html( self::fmt_date( $row['created_at'] ) ); ?></td>
					<td data-label="<?php esc_attr_e( 'Customer', 'cart-helper' ); ?>"><?php echo esc_html( self::mask_email( $row['email'] ) ); ?></td>
					<td data-label="<?php esc_attr_e( 'Amount', 'cart-helper' ); ?>"><?php echo null === $row['cart_total'] ? '-' : esc_html( number_format_i18n( (float) $row['cart_total'], 2 ) . ' ' . $row['currency'] ); ?></td>
					<td data-label="<?php esc_attr_e( 'Mail sent', 'cart-helper' ); ?>"><?php echo $flag['sent'] ? esc_html__( 'yes', 'cart-helper' ) : '-'; ?></td>
					<td data-label="<?php esc_attr_e( 'Clicked through', 'cart-helper' ); ?>"><?php echo $flag['clicked'] ? esc_html__( 'yes', 'cart-helper' ) : ( ! empty( $flag['uncertain'] ) ? esc_html__( 'uncertain', 'cart-helper' ) : '-' ); ?></td>
					<td data-label="<?php esc_attr_e( 'Order', 'cart-helper' ); ?>">
						<?php
						if ( $order instanceof \WC_Order ) {
							echo '<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a>';
						} elseif ( ! empty( $row['order_id'] ) ) {
							echo esc_html( '#' . (int) $row['order_id'] );
						} else {
							echo '-';
						}
						?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Panel                                                               */
	/* ------------------------------------------------------------------ */

	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		AdminUi::open( Plugin::MENU_SLUG, __( 'Cart recovery', 'cart-helper' ) );
		if ( ! Installer::tables_exist() ) {
			echo '<p>' . esc_html__( 'Plugin tables are missing. Deactivate and activate the plugin again.', 'cart-helper' ) . '</p>';
			AdminUi::close();
			return;
		}

		$days    = self::filter_days();
		$source  = self::filter_source();
		$sources = '' === $source ? Status::sources() : array( $source );

		$reports = array();
		foreach ( $sources as $s ) {
			$reports[ $s ] = Analytics::report( $days, $s );
		}
		$series = Analytics::daily_series( array_values( $reports ), $days );

		self::render_mode_bar();
		self::render_filters( $days, $source );

		echo '<p class="ch-muted">' . esc_html(
			sprintf(
				/* translators: 1: period in days, 2: attribution window in days */
				__( 'Period: attempts created in the last %1$d days. “Recovered from email” means the customer clicked the link in the message no more than %2$d days before paying. Details and all figures: the “Reports” screen.', 'cart-helper' ),
				$days,
				Analytics::attribution_days()
			)
		) . ' ' . esc_html( self::scanner_note() ) . '</p>';

		self::render_kpis( $reports );
		self::render_charts( $series, $days );

		$list = Repository::list_rows( array( 'source' => $source, 'days' => $days ), 1, 8 );
		echo '<div class="ch-columns"><div class="ch-panel ch-panel--scroll ch-columns__wide">';
		echo '<h2>' . esc_html__( 'Recent carts', 'cart-helper' ) . '</h2>';
		if ( $list['rows'] ) {
			self::recent_table( $list['rows'] );
			echo '<p><a href="' . esc_url( self::page_url( CartsAdmin::PAGE_SLUG, array( 'ch_days' => $days, 'ch_source' => $source ) ) ) . '">' . esc_html(
				sprintf(
					/* translators: number of attempts */
					__( 'See all attempts from this period (%d)', 'cart-helper' ),
					$list['total']
				)
			) . '</a></p>';
		} else {
			echo '<p>' . esc_html__( 'No attempts have been saved in this period yet.', 'cart-helper' ) . '</p>';
		}
		echo '</div><div class="ch-panel ch-columns__narrow">';
		self::render_funnel( $reports, $source );
		echo '</div></div>';
		AdminUi::close();
	}

	/**
	 * Krótka lista na panelu: klient (z linkiem do szczegółów), czas, kwota, wynik.
	 *
	 * @param array[] $rows Wiersze z Repository::list_rows().
	 */
	private static function recent_table( array $rows ) {
		$outcomes = Analytics::outcomes( $rows );
		echo '<table class="ch-table ch-table--cards"><thead><tr>';
		foreach ( array( __( 'Customer', 'cart-helper' ), __( 'Created', 'cart-helper' ), __( 'Amount', 'cart-helper' ), __( 'Status', 'cart-helper' ) ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$id    = (int) $row['id'];
			$who   = self::mask_email( $row['email'] );
			$total = null === $row['cart_total'] ? '-' : number_format_i18n( (float) $row['cart_total'], 2 ) . ' ' . $row['currency'];
			echo '<tr><td data-label="' . esc_attr__( 'Customer', 'cart-helper' ) . '"><a href="' . esc_url( self::page_url( CartsAdmin::PAGE_SLUG, array( 'ch_id' => $id ) ) ) . '">' . esc_html( '-' === $who ? '#' . $id : $who ) . '</a></td>';
			echo '<td data-label="' . esc_attr__( 'Created', 'cart-helper' ) . '">' . esc_html( self::fmt_date( $row['created_at'] ) ) . '</td><td data-label="' . esc_attr__( 'Amount', 'cart-helper' ) . '">' . esc_html( $total ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Status', 'cart-helper' ) . '">' . self::outcome_chip( $row['status'], isset( $outcomes[ $id ] ) ? $outcomes[ $id ] : '' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- outcome_chip() escapuje.
		}
		echo '</tbody></table>';
	}

	/**
	 * Jedno wyjaśnienie o skanerach poczty dla panelu i raportów.
	 */
	public static function scanner_note() {
		return __( 'Mail scanners open links on their own. A link opened within a minute after sending, or by a known scanner, is marked as uncertain and is not counted unless an order or payment then follows from the same browser. A scanner that behaves like a person cannot be recognised, so treat these figures as an upper bound.', 'cart-helper' );
	}

	private static function render_mode_bar() {
		?>
		<div class="ch-mode<?php echo Mailer::is_live() ? ' ch-mode--live' : ''; ?>" role="status">
			<strong><?php echo esc_html( self::mode_text() ); ?></strong>
			<span><?php echo esc_html( __( 'Payment reminder:', 'cart-helper' ) . ' ' . self::pending_state_text() ); ?></span>
			<a href="<?php echo esc_url( self::page_url( SettingsAdmin::PAGE_SLUG ) ); ?>"><?php esc_html_e( 'Settings', 'cart-helper' ); ?></a>
			<a href="<?php echo esc_url( self::page_url( EmailAdmin::PAGE_SLUG ) ); ?>"><?php esc_html_e( 'Messages', 'cart-helper' ); ?></a>
		</div>
		<?php
	}

	private static function render_filters( $days, $source ) {
		?>
		<form class="ch-filters" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
			<input type="hidden" name="page" value="<?php echo esc_attr( Plugin::MENU_SLUG ); ?>">
			<div>
				<label for="ch-days"><?php esc_html_e( 'Period', 'cart-helper' ); ?></label>
				<select id="ch-days" name="ch_days">
					<?php foreach ( Analytics::periods() as $p ) : ?>
						<option value="<?php echo esc_attr( (string) $p ); ?>" <?php selected( $days, $p ); ?>><?php echo esc_html( sprintf( /* translators: number of days */ __( 'Last %d days', 'cart-helper' ), $p ) ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<div>
				<label for="ch-source"><?php esc_html_e( 'Source', 'cart-helper' ); ?></label>
				<select id="ch-source" name="ch_source">
					<option value="" <?php selected( $source, '' ); ?>><?php esc_html_e( 'Both sources', 'cart-helper' ); ?></option>
					<option value="<?php echo esc_attr( Status::SOURCE_CHECKOUT ); ?>" <?php selected( $source, Status::SOURCE_CHECKOUT ); ?>><?php echo esc_html( self::source_label( Status::SOURCE_CHECKOUT ) ); ?></option>
					<option value="<?php echo esc_attr( Status::SOURCE_PENDING ); ?>" <?php selected( $source, Status::SOURCE_PENDING ); ?>><?php echo esc_html( self::source_label( Status::SOURCE_PENDING ) ); ?></option>
				</select>
			</div>
			<div><?php submit_button( __( 'Show', 'cart-helper' ), 'secondary', '', false ); ?></div>
		</form>
		<?php
	}

	/**
	 * Suma kroku lejka po raportach; null, gdy żaden raport nie ma tego kroku.
	 *
	 * @param array[] $reports Raporty z Analytics::report().
	 * @return int|null
	 */
	private static function sum( array $reports, $key ) {
		$sum   = null;
		foreach ( $reports as $report ) {
			if ( null !== $report['funnel'][ $key ] ) {
				$sum = ( null === $sum ? 0 : $sum ) + (int) $report['funnel'][ $key ];
			}
		}
		return $sum;
	}

	/**
	 * Liczba przypisanych zakupów, każde zamówienie raz (jak przychód łączny; to samo zamówienie
	 * może mieć rekord `checkout` i `pending`).
	 *
	 * @param array[] $reports Raporty z Analytics::report().
	 */
	private static function unique_purchases( array $reports ) {
		$ids = array();
		foreach ( $reports as $report ) {
			foreach ( array_keys( $report['orders'] ) as $order_id ) {
				$ids[ $order_id ] = true;
			}
		}
		return count( $ids );
	}

	private static function render_kpis( array $reports ) {
		$sent       = (int) self::sum( $reports, 'sent' );
		$clicked    = (int) self::sum( $reports, 'clicked' );
		$attributed = self::unique_purchases( $reports );
		$revenue    = Analytics::combined_revenue( array_values( $reports ) );
		$loose      = Analytics::combined_unattributed( array_values( $reports ) );
		$cards      = array(
			array(
				__( 'Recovered from email', 'cart-helper' ),
				self::money( $revenue ),
				sprintf(
					/* translators: 1: number of orders, 2: percentage of sent messages */
					__( 'orders: %1$d (%2$s of messages sent), paid after a link click, after refunds', 'cart-helper' ),
					$attributed,
					AnalyticsAdmin::pct( Analytics::ratio( $attributed, $sent ) )
				),
			),
			array(
				__( 'Paid, not attributed to email', 'cart-helper' ),
				self::money( $loose['revenue'] ),
				sprintf(
					/* translators: number of orders */
					__( 'orders: %d, paid after a message but without a counted click in time. Not included in recovered sales.', 'cart-helper' ),
					$loose['count']
				),
			),
			array(
				__( 'Messages sent', 'cart-helper' ),
				(string) $sent,
				__( 'handed over to the mail system, which does not mean “delivered”', 'cart-helper' ),
			),
			array(
				__( 'Link clicks', 'cart-helper' ),
				(string) $clicked,
				sprintf(
					/* translators: 1: percentage, 2: number of uncertain clicks */
					__( 'clicked / sent: %1$s. Uncertain, not counted: %2$d', 'cart-helper' ),
					AnalyticsAdmin::pct( Analytics::ratio( $clicked, $sent ) ),
					(int) self::sum( $reports, 'clicked_uncertain' )
				),
			),
		);
		echo '<div class="ch-kpis">';
		foreach ( $cards as $card ) {
			echo '<div class="ch-card"><p class="ch-card__label">' . esc_html( $card[0] ) . '</p><p class="ch-card__value">' . esc_html( $card[1] ) . '</p><p class="ch-card__hint">' . esc_html( $card[2] ) . '</p></div>';
		}
		echo '</div>';
	}

	private static function render_charts( array $series, $days ) {
		$store_cur = get_woocommerce_currency();
		$dates     = wp_list_pluck( $series['days'], 'date' );
		$sent_vals = array();
		$rev_vals  = array();
		$total     = 0;
		$total_rev = 0;
		foreach ( $series['days'] as $d ) {
			$sent_vals[] = (int) $d['sent'];
			$cents       = isset( $d['revenue'][ $store_cur ] ) ? (int) $d['revenue'][ $store_cur ] : 0;
			$rev_vals[]  = $cents / 100;
			$total      += (int) $d['sent'];
			$total_rev  += $cents;
		}
		$other = array_values( array_diff( $series['currencies'], array( $store_cur ) ) );

		echo '<h2>' . esc_html__( 'Day by day', 'cart-helper' ) . '</h2>';
		if ( 0 === $total && 0 === $total_rev && ! $other ) {
			echo '<p>' . esc_html__( 'No message was sent and no sales were attributed in this period.', 'cart-helper' ) . '</p>';
			return;
		}
		echo '<p class="ch-muted">' . esc_html__( 'Sends are counted on the day of the first send for a given attempt, sales on the day of payment (store time zone). The first day is incomplete.', 'cart-helper' ) . '</p>';

		self::bar_chart(
			'ch-rev',
			sprintf( /* translators: currency code */ __( 'Recovered sales per day (%s)', 'cart-helper' ), $store_cur ),
			$dates,
			$rev_vals,
			static function ( $v ) use ( $store_cur ) {
				return number_format_i18n( $v, 2 ) . ' ' . $store_cur;
			}
		);
		if ( $other ) {
			echo '<p class="ch-muted">' . esc_html(
				sprintf(
					/* translators: list of currencies */
					__( 'The chart shows only the store currency. Sales in other currencies (%s) are on the “Reports” screen.', 'cart-helper' ),
					implode( ', ', $other )
				)
			) . '</p>';
		}
		self::bar_chart(
			'ch-sent',
			__( 'Messages sent per day', 'cart-helper' ),
			$dates,
			$sent_vals,
			static function ( $v ) {
				return (string) (int) $v;
			}
		);
	}

	/**
	 * Wykres słupkowy w SVG (bez bibliotek). Opis dla czytników ekranu i tabela z danymi pod spodem.
	 *
	 * @param string   $id     Prefiks identyfikatorów.
	 * @param string   $title  Tytuł.
	 * @param string[] $dates  Daty Y-m-d.
	 * @param float[]  $values Wartości (te same indeksy co daty).
	 * @param callable $fmt    Formatowanie wartości do opisów.
	 */
	private static function bar_chart( $id, $title, array $dates, array $values, $fmt ) {
		$w  = 720;
		$h  = 200;
		$pl = 100;
		$pr = 8;
		$pt = 10;
		$pb = 34; // Odstęp, żeby "0" nie nachodziło na pierwszą datę przy większych napisach na telefonie.
		$n  = max( 1, count( $values ) );
		$max = $values ? max( $values ) : 0;

		$plot_w = $w - $pl - $pr;
		$plot_h = $h - $pt - $pb;
		$step   = $plot_w / $n;
		$bw     = max( 1.0, $step * 0.72 );
		$base   = $pt + $plot_h;
		$every  = (int) ceil( $n / 6 );

		$summary = sprintf(
			/* translators: 1: chart title, 2: highest daily value, 3: first date, 4: last date */
			__( '%1$s. Highest value of a day: %2$s. Range from %3$s to %4$s. Exact figures are in the table below the chart.', 'cart-helper' ),
			$title,
			call_user_func( $fmt, $max ),
			reset( $dates ),
			end( $dates )
		);
		$f = static function ( $x ) {
			return number_format( (float) $x, 2, '.', '' );
		};
		?>
		<div class="ch-chart">
			<h3 id="<?php echo esc_attr( $id ); ?>-t"><?php echo esc_html( $title ); ?></h3>
			<svg viewBox="0 0 <?php echo esc_attr( (string) $w ); ?> <?php echo esc_attr( (string) $h ); ?>" role="img" aria-labelledby="<?php echo esc_attr( $id ); ?>-t" aria-describedby="<?php echo esc_attr( $id ); ?>-d">
				<desc id="<?php echo esc_attr( $id ); ?>-d"><?php echo esc_html( $summary ); ?></desc>
				<line class="ch-axis" x1="<?php echo esc_attr( (string) $pl ); ?>" y1="<?php echo esc_attr( $f( $base ) ); ?>" x2="<?php echo esc_attr( (string) ( $w - $pr ) ); ?>" y2="<?php echo esc_attr( $f( $base ) ); ?>"></line>
				<line class="ch-axis" x1="<?php echo esc_attr( (string) $pl ); ?>" y1="<?php echo esc_attr( (string) $pt ); ?>" x2="<?php echo esc_attr( (string) ( $w - $pr ) ); ?>" y2="<?php echo esc_attr( (string) $pt ); ?>" stroke-dasharray="3 4"></line>
				<text x="<?php echo esc_attr( (string) ( $pl - 6 ) ); ?>" y="<?php echo esc_attr( (string) ( $pt + 4 ) ); ?>" text-anchor="end"><?php echo esc_html( $max > 0 ? call_user_func( $fmt, $max ) : '' ); ?></text>
				<text x="<?php echo esc_attr( (string) ( $pl - 6 ) ); ?>" y="<?php echo esc_attr( $f( $base + 4 ) ); ?>" text-anchor="end">0</text>
				<?php foreach ( $values as $i => $v ) : ?>
					<?php
					$x   = $pl + $i * $step + ( $step - $bw ) / 2;
					$bh  = ( $max > 0 && $v > 0 ) ? max( 1.0, $v / $max * $plot_h ) : 0;
					$day = isset( $dates[ $i ] ) ? $dates[ $i ] : '';
					?>
					<?php if ( $bh > 0 ) : ?>
						<rect class="ch-bar" x="<?php echo esc_attr( $f( $x ) ); ?>" y="<?php echo esc_attr( $f( $base - $bh ) ); ?>" width="<?php echo esc_attr( $f( $bw ) ); ?>" height="<?php echo esc_attr( $f( $bh ) ); ?>" rx="1.5"><title><?php echo esc_html( $day . ': ' . call_user_func( $fmt, $v ) ); ?></title></rect>
					<?php endif; ?>
					<?php if ( 0 === $i % $every || ( $i === $n - 1 && ( $i % $every ) >= (int) ceil( $every / 2 ) ) ) : ?>
						<text x="<?php echo esc_attr( $f( $x + $bw / 2 ) ); ?>" y="<?php echo esc_attr( (string) ( $h - 6 ) ); ?>" text-anchor="middle"><?php echo esc_html( substr( $day, 8, 2 ) . '.' . substr( $day, 5, 2 ) ); ?></text>
					<?php endif; ?>
				<?php endforeach; ?>
			</svg>
			<details>
				<summary><?php esc_html_e( 'Show chart data as a table', 'cart-helper' ); ?></summary>
				<table class="ch-table">
					<thead><tr><th scope="col"><?php esc_html_e( 'Day', 'cart-helper' ); ?></th><th scope="col"><?php esc_html_e( 'Value', 'cart-helper' ); ?></th></tr></thead>
					<tbody>
					<?php
					$any = false;
					foreach ( $values as $i => $v ) {
						if ( $v > 0 ) {
							$any = true;
							echo '<tr><td>' . esc_html( isset( $dates[ $i ] ) ? $dates[ $i ] : '' ) . '</td><td>' . esc_html( call_user_func( $fmt, $v ) ) . '</td></tr>';
						}
					}
					if ( ! $any ) {
						echo '<tr><td colspan="2">' . esc_html__( 'No values in this period.', 'cart-helper' ) . '</td></tr>';
					}
					?>
					</tbody>
				</table>
			</details>
		</div>
		<?php
	}

	private static function render_funnel( array $reports, $source ) {
		$steps = array( array( __( 'Saved attempts', 'cart-helper' ), self::sum( $reports, 'started' ) ) );
		if ( Status::SOURCE_CHECKOUT === $source ) {
			$steps[] = array( Settings::notice_used() ? __( 'Abandoned, eligible for contact', 'cart-helper' ) : __( 'Abandoned with consent', 'cart-helper' ), self::sum( $reports, 'qualified' ) );
		}
		$steps[] = array( __( 'Messages sent', 'cart-helper' ), self::sum( $reports, 'sent' ) );
		$steps[] = array( __( 'Link clicks', 'cart-helper' ), self::sum( $reports, 'clicked' ) );
		$steps[] = array( __( 'Recovered from email', 'cart-helper' ), self::unique_purchases( $reports ) );

		$first = (int) $steps[0][1];
		echo '<h2>' . esc_html__( 'Funnel', 'cart-helper' ) . '</h2>';
		echo '<ol class="ch-funnel">';
		foreach ( $steps as $step ) {
			$value = (int) $step[1];
			$pct   = $first > 0 ? min( 100, $value / $first * 100 ) : 0;
			$text  = (string) $value;
			if ( $first > 0 ) {
				$text .= ' (' . number_format_i18n( $pct, 1 ) . '% ' . __( 'saved attempts', 'cart-helper' ) . ')';
			}
			echo '<li><span>' . esc_html( $step[0] ) . '</span><span class="ch-funnel__bar" aria-hidden="true"><span style="width:' . esc_attr( number_format( $pct, 2, '.', '' ) ) . '%"></span></span><span class="ch-funnel__num">' . esc_html( $text ) . '</span></li>';
		}
		echo '</ol>';
	}
}
