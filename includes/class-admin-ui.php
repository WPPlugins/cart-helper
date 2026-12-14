<?php
/**
 * Wspólna rama ekranów wtyczki: ciemny nagłówek z logo i zakładkami oraz obszar treści.
 *
 * Zakładki to zwykłe ekrany podmenu WordPressa (te same adresy), więc uprawnienia sprawdza WordPress i każdy ekran.
 *
 * @package CartHelper
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

final class AdminUi {

	/**
	 * Zakładki: slug strony => nazwa.
	 *
	 * @return array<string,string>
	 */
	public static function tabs() {
		$tabs = array(
			Plugin::MENU_SLUG         => __( 'Dashboard', 'cart-helper' ),
			CartsAdmin::PAGE_SLUG     => __( 'Carts', 'cart-helper' ),
			EmailAdmin::PAGE_SLUG     => __( 'Messages', 'cart-helper' ),
			AnalyticsAdmin::PAGE_SLUG => __( 'Reports', 'cart-helper' ),
			SettingsAdmin::PAGE_SLUG  => __( 'Settings', 'cart-helper' ),
			Plugin::STATUS_SLUG       => __( 'Status', 'cart-helper' ),
		);
		/** Inne wtyczki mogą dołożyć własne zakładki (slug strony => nazwa). */
		return (array) apply_filters( 'cart_helper_admin_tabs', $tabs );
	}

	/**
	 * Początek ekranu: nagłówek, tytuł i miejsce na komunikaty WordPressa. Zamyka close().
	 *
	 * @param string $active   Slug aktywnej zakładki.
	 * @param string $title    Tytuł ekranu (h1).
	 * @param string $subtitle Krótki opis pod tytułem.
	 */
	public static function open( $active, $title, $subtitle = '' ) {
		?>
		<div class="wrap ch-app">
			<?php
			self::top(
				$active,
				static function () {
					?>
					<span class="ch-top__state<?php echo Mailer::is_live() ? '' : ' ch-top__state--off'; ?>"><?php echo esc_html( self::state_text() ); ?></span>
					<?php
				}
			);
			?>
			<div class="ch-main">
				<h1 class="ch-title"><?php echo esc_html( $title ); ?></h1>
				<?php if ( '' !== $subtitle ) : ?>
					<p class="ch-subtitle"><?php echo esc_html( $subtitle ); ?></p>
				<?php endif; ?>
				<hr class="wp-header-end">
		<?php
	}

	/**
	 * Ciemny nagłówek: logo, zakładki i prawa strona. Ten sam na wszystkich ekranach wtyczki, także w edytorze wiadomości.
	 *
	 * @param string   $active Slug aktywnej zakładki.
	 * @param callable $aside  Wypisuje zawartość po prawej stronie.
	 */
	public static function top( $active, callable $aside ) {
		?>
		<div class="ch-top">
			<div class="ch-brand">
				<svg width="46" height="46" viewBox="0 0 46 46" aria-hidden="true" focusable="false"><rect width="46" height="46" rx="11" fill="#76d9b5"/><path d="M10 13h4.5l4 17h14l3.5-12H16" fill="none" stroke="#151515" stroke-width="2.8" stroke-linecap="round" stroke-linejoin="round"/><circle cx="20.5" cy="35.5" r="2.4" fill="#151515"/><circle cx="31" cy="35.5" r="2.4" fill="#151515"/></svg>
				<div class="ch-brand__text"><span class="ch-brand__name">cart<span>helper</span></span><span class="ch-brand__by">by makeonce</span></div>
			</div>
			<?php self::nav( $active ); ?>
			<?php $aside(); ?>
		</div>
		<?php
	}

	/** Menu z zakładkami w nagłówku. */
	public static function nav( $active ) {
		?>
		<nav class="ch-tabs" aria-label="<?php esc_attr_e( 'Cart Helper sections', 'cart-helper' ); ?>">
			<?php foreach ( self::tabs() as $slug => $label ) : ?>
				<a href="<?php echo esc_url( Dashboard::page_url( $slug ) ); ?>"<?php echo $slug === $active ? ' class="is-active" aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
			<?php endforeach; ?>
		</nav>
		<?php
	}

	public static function close() {
		echo '</div></div>';
	}

	/** Krótki stan wysyłki w nagłówku. */
	private static function state_text() {
		if ( Guard::sending_blocked() ) {
			return __( 'Sending paused', 'cart-helper' );
		}
		return Mailer::is_live() ? __( 'Sending on', 'cart-helper' ) : __( 'Sending off', 'cart-helper' );
	}
}
