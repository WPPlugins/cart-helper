<?php
/**
 * Bootstrap wtyczki: kontrola WooCommerce i rejestracja menu.
 *
 * @package CartHelper
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	const MENU_SLUG   = 'cart-helper';
	const STATUS_SLUG = 'cart-helper-status';

	/** Tłumaczenia dołączone do wtyczki; WordPress 6.5 (minimum) nie wczyta ich sam. */
	public static function load_textdomain() {
		// phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- wymagane przy wsparciu WordPress 6.5-6.6.
		load_plugin_textdomain( 'cart-helper', false, dirname( plugin_basename( CART_HELPER_FILE ) ) . '/languages' );
	}

	/**
	 * Punkt wejścia (plugins_loaded, priorytet 20 - po WooCommerce).
	 */
	public static function boot() {
		// Tłumaczenia dołączone do wtyczki (languages/cart-helper-pl_PL.mo itd.). WordPress.org dokłada własne paczki językowe.
		add_action( 'init', array( __CLASS__, 'load_textdomain' ) );

		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( __CLASS__, 'notice_missing_woocommerce' ) );
			return; // Bez WooCommerce nic więcej się nie ładuje.
		}

		Logger::init();
		Installer::maybe_upgrade(); // Przed resztą: linki i zadania w tle potrzebują aktualnych tabel.
		Guard::init();
		Retention::init();
		Privacy::init();
		Capture::init();
		CaptureBlocks::init();
		ExitPopup::init();
		Abandonment::init();
		Mailer::init();
		Restore::init();
		PendingReminder::init();
		add_action( Repository::HOOK_DROP_MORE, array( Repository::class, 'drop_waiting_without_consent' ) );

		if ( is_admin() ) {
			Guard::remember(); // Po aktualizacji z wersji bez blokady zapamiętuje adres sklepu przy pierwszym wejściu do panelu.
			Dashboard::init();
			CartsAdmin::init();
			AnalyticsAdmin::init();
			EmailAdmin::init();
			SettingsAdmin::init();
			add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
			add_action( 'admin_menu', array( __CLASS__, 'register_status_menu' ), 16 );
		}
	}

	public static function notice_missing_woocommerce() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>'
			. esc_html__( 'Cart Helper requires the WooCommerce plugin to be active. Activate WooCommerce to use Cart Helper.', 'cart-helper' )
			. '</p></div>';
	}

	/**
	 * Jednokolorowa ikona SVG (data URI): WordPress sam dopasowuje ją do schematu kolorów panelu.
	 * To gotowy zapis pliku `assets/menu-icon.svg` (własny rysunek koszyka), wklejony na stałe, żeby kod
	 * niczego nie kodował ani nie czytał z dysku w trakcie działania. WordPress wymaga dla ikon SVG
	 * dokładnie takiego prefiksu `data:image/svg+xml;base64,`.
	 */
	private static function menu_icon() {
		return 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyMCAyMCIgd2lkdGg9IjIwIiBoZWlnaHQ9IjIwIj48cGF0aCBmaWxsPSIjYTdhYWFkIiBkPSJNMSAyaDMuNmwuNSAySDE5bC0yLjIgOEg3LjNsLjMgMS40aDkuMlYxNUg2LjNMMy40IDMuNUgxeiIvPjxjaXJjbGUgZmlsbD0iI2E3YWFhZCIgY3g9IjcuNyIgY3k9IjE3LjMiIHI9IjEuNyIvPjxjaXJjbGUgZmlsbD0iI2E3YWFhZCIgY3g9IjE1LjIiIGN5PSIxNy4zIiByPSIxLjciLz48L3N2Zz4K';
	}

	public static function register_menu() {
		Dashboard::track(
			add_menu_page(
				__( 'Cart Helper', 'cart-helper' ),
				__( 'Cart Helper', 'cart-helper' ),
				'manage_woocommerce',
				self::MENU_SLUG,
				array( Dashboard::class, 'render' ),
				self::menu_icon(),
				56
			)
		);
		// Pierwsza pozycja podmenu nazywa się "Panel" zamiast powtarzać nazwę menu.
		add_submenu_page( self::MENU_SLUG, __( 'Cart recovery', 'cart-helper' ), __( 'Dashboard', 'cart-helper' ), 'manage_woocommerce', self::MENU_SLUG, array( Dashboard::class, 'render' ) );
	}

	/**
	 * Podmenu "Status" (dane techniczne) na końcu listy.
	 */
	public static function register_status_menu() {
		$hook = add_submenu_page( self::MENU_SLUG, __( 'Technical status', 'cart-helper' ), __( 'Status', 'cart-helper' ), 'manage_woocommerce', self::STATUS_SLUG, array( __CLASS__, 'render_status_page' ) );
		Dashboard::track( $hook );
		if ( $hook ) {
			add_action( 'load-' . $hook, array( __CLASS__, 'load_status_page' ) );
		}
	}

	/**
	 * Skrypt przycisku "Kopiuj raport diagnostyczny": tylko na ekranie Status.
	 */
	public static function load_status_page() {
		add_action( 'admin_enqueue_scripts', array( Diagnostics::class, 'enqueue_script' ) );
	}

	/**
	 * Tekst do wiersza "Ostatnie błędy": do 5 ostatnich nieudanych wysyłek (bez adresów e-mail).
	 */
	private static function failures_text() {
		if ( ! Installer::tables_exist() ) {
			return '-';
		}
		$rows = Repository::recent_failures( 5 );
		if ( ! $rows ) {
			return __( 'none', 'cart-helper' );
		}
		$lines = array();
		foreach ( $rows as $row ) {
			$lines[] = sprintf(
				/* translators: 1: date, 2: attempt number, 3: result */
				__( '%1$s, attempt #%2$d: %3$s', 'cart-helper' ),
				get_date_from_gmt( (string) $row['created_at'], Dashboard::datetime_format() ),
				(int) $row['checkout_id'],
				(string) $row['result']
			);
		}
		return implode( ' | ', $lines );
	}

	public static function render_status_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$wc_version = defined( 'WC_VERSION' ) ? WC_VERSION : '?';
		$hpos       = __( 'no data', 'cart-helper' );
		if ( class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) ) {
			$hpos = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? __( 'active', 'cart-helper' ) : __( 'inactive', 'cart-helper' );
		}
		$as = function_exists( 'as_schedule_single_action' ) ? __( 'available', 'cart-helper' ) : __( 'unavailable', 'cart-helper' );

		$rows = array(
			__( 'Cart Helper version', 'cart-helper' ) => CART_HELPER_VERSION,
			__( 'WooCommerce version', 'cart-helper' ) => $wc_version,
			__( 'HPOS', 'cart-helper' )               => $hpos,
			__( 'Action Scheduler', 'cart-helper' )   => $as,
			__( 'PHP version', 'cart-helper' )         => PHP_VERSION,
			__( 'Database version', 'cart-helper' )        => (string) get_option( Installer::OPTION_DB_VERSION, '-' ),
			__( 'Tables', 'cart-helper' )             => Installer::tables_exist() ? __( 'present', 'cart-helper' ) : __( 'none', 'cart-helper' ),
			__( 'Saved attempts', 'cart-helper' )     => Installer::tables_exist() ? (string) Repository::count() : '-',
			__( 'Abandoned after', 'cart-helper' )       => sprintf(
				/* translators: number of minutes of inactivity */
				__( '%d min of inactivity', 'cart-helper' ),
				Settings::abandon_minutes()
			),
			__( 'Message sending', 'cart-helper' ) => Guard::sending_blocked()
				? Guard::blocked_text()
				: ( Mailer::is_live()
					? __( 'enabled: messages go out to customers', 'cart-helper' )
					: __( 'disabled: nothing is being sent', 'cart-helper' ) ),
			__( 'Sending limit', 'cart-helper' )      => '' !== Guard::limit_alert_text()
				? Guard::limit_alert_text()
				: sprintf(
					/* translators: limit of messages per hour */
					__( '%d messages per hour, the limit has not been exceeded', 'cart-helper' ),
					Settings::hourly_limit()
				),
			__( 'New saved carts limit', 'cart-helper' ) => '' !== Guard::capture_alert_text()
				? Guard::capture_alert_text()
				: sprintf(
					/* translators: limit of new saved carts per hour */
					__( '%d new carts per hour, the limit has not been exceeded', 'cart-helper' ),
					Settings::capture_limit()
				),
			__( 'Payment reminder', 'cart-helper' ) => Dashboard::pending_state_text(),
			__( 'Errors', 'cart-helper' )             => Diagnostics::counter_text(),
			__( 'Recent failed sends', 'cart-helper' ) => self::failures_text(),
			__( 'Data retention', 'cart-helper' )    => sprintf(
				/* translators: 1: days until personal data is deleted, 2: days until the whole record is deleted */
				__( '%1$d days (personal data), %2$d days (whole record)', 'cart-helper' ),
				Settings::retention_days(),
				Settings::history_days()
			),
		);
		?>
		<?php AdminUi::open( self::STATUS_SLUG, __( 'Technical status', 'cart-helper' ), __( 'Technical data of the plugin and the store. Sales and sending figures are on the “Dashboard” screen.', 'cart-helper' ) ); ?>
			<div class="ch-panel ch-panel--scroll">
			<table class="ch-table ch-table--kv">
				<tbody>
				<?php foreach ( $rows as $label => $value ) : ?>
					<tr>
						<th scope="row"><?php echo esc_html( $label ); ?></th>
						<td><?php echo esc_html( $value ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			</div>
			<?php Diagnostics::render_sections(); ?>
		<?php
		AdminUi::close();
	}
}
