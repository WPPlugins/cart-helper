<?php
/**
 * Okno przy wyjściu (tylko komputer): prośba o e-mail, żeby zapisać koszyk na później.
 *
 * Zasady (decyzja Pawła, 24.11.2026):
 * - tylko komputer: wyzwalaczem jest kursor wyjeżdżający górną krawędzią okna; na telefonie okna nie ma,
 * - tylko koszyk i checkout, tylko z niepustym koszykiem,
 * - brak okna, gdy zgoda już jest (rekord w sesji albo zaznaczony checkbox na stronie),
 * - najwyżej raz na sesję przeglądarki, bez kuponu i bez zapisu do newslettera,
 * - e-mail i zgoda trafiają do tego samego endpointu co checkout (`Capture`), z tym samym tekstem i wersją zgody;
 *   bez pola zgody zamiast checkboxa jest zdanie `notice`, a zapis to wysłanie formularza.
 *
 * @package CartHelper
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

final class ExitPopup {

	const HANDLE = 'cart-helper-exit-popup';

	public static function init() {
		add_action( 'wp', array( __CLASS__, 'ensure_session' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	/**
	 * Czy ta strona w ogóle kwalifikuje się do okna (jeszcze bez sprawdzania koszyka i zgody).
	 */
	private static function on_page() {
		if ( ! Settings::popup_enabled() || ! Mailer::is_live() ) {
			return false; // Bez wysyłki (wyłączonej albo wstrzymanej) obietnica "wyślemy link" byłaby nieprawdziwa.
		}
		if ( ! function_exists( 'is_cart' ) || ! function_exists( 'is_checkout' ) ) {
			return false;
		}
		if ( ! ( is_cart() || is_checkout() ) ) {
			return false;
		}
		return ! ( is_order_received_page() || is_checkout_pay_page() );
	}

	/**
	 * Gość potrzebuje ciasteczka sesji WooCommerce, żeby token żądania był stały (jak w checkoucie).
	 */
	public static function ensure_session() {
		if ( ! self::on_page() || ! function_exists( 'WC' ) ) {
			return;
		}
		if ( WC()->session && ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}
	}

	/**
	 * Czy okno ma sens dla tego klienta: koszyk niepusty i zgody jeszcze nie ma.
	 */
	private static function eligible() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart || ! WC()->session || WC()->cart->is_empty() ) {
			return false;
		}
		$row = Capture::current_record();
		return ! ( $row && Repository::may_contact( $row ) );
	}

	/**
	 * Teksty okna. Filtr `cart_helper_popup_texts` pozwala je zmienić bez edycji wtyczki.
	 *
	 * @return array<string,string>
	 */
	public static function texts() {
		$texts = array(
			'title'       => __( 'Save your cart for later', 'cart-helper' ),
			'text'        => __( 'Leave your email address and we will save this cart. You will be able to return to it with one click on the link in the message, on your phone or on your computer.', 'cart-helper' ),
			'emailLabel'  => __( 'Email address', 'cart-helper' ),
			'emailHint'   => __( 'your@email.com', 'cart-helper' ),
			'submit'      => __( 'Save cart', 'cart-helper' ),
			'sending'     => __( 'Saving…', 'cart-helper' ),
			'dismiss'     => __( 'No, thanks', 'cart-helper' ),
			'close'       => __( 'Close', 'cart-helper' ),
			'notice'      => __( 'If you like, we will save this address and the contents of your cart. If you do not finish your order, we will send you a reminder with a link to your cart. You can opt out of reminders with the link in the message.', 'cart-helper' ),
			'privacy'     => __( 'Privacy policy', 'cart-helper' ),
			'errEmail'    => __( 'Enter a valid email address.', 'cart-helper' ),
			'errConsent'  => __( 'Tick the consent box so that we can send you the cart link.', 'cart-helper' ),
			'errCart'     => __( 'The cart is already empty, so there is nothing to save.', 'cart-helper' ),
			'errGeneric'  => __( 'We could not save the cart. Please try again in a moment.', 'cart-helper' ),
			'doneTitle'   => __( 'Cart saved', 'cart-helper' ),
			'doneText'    => __( 'If you do not finish your order, we will send reminders with a link to your cart to the address you gave. You can opt out with the link in the message.', 'cart-helper' ),
			'doneButton'  => __( 'Back to shopping', 'cart-helper' ),
		);
		$filtered = apply_filters( 'cart_helper_popup_texts', $texts );
		return is_array( $filtered ) ? array_merge( $texts, array_map( 'strval', array_filter( $filtered, 'is_scalar' ) ) ) : $texts;
	}

	public static function enqueue_assets() {
		if ( ! self::on_page() || ! self::eligible() ) {
			return;
		}

		$accent = Settings::brand_color();
		if ( '' === $accent ) {
			$accent = EmailTemplate::auto_color();
		}
		$on_accent = EmailTemplate::text_on( $accent );

		wp_enqueue_style( self::HANDLE, CART_HELPER_URL . 'assets/exit-popup.css', array(), CART_HELPER_VERSION );
		wp_add_inline_style(
			self::HANDLE,
			sprintf( '.cart-helper-popup{--cart-helper-accent:%s;--cart-helper-on-accent:%s;}', esc_attr( $accent ), esc_attr( $on_accent ) )
		);

		wp_enqueue_script( self::HANDLE, CART_HELPER_URL . 'assets/exit-popup.js', array(), CART_HELPER_VERSION, true );
		wp_localize_script(
			self::HANDLE,
			'cartHelperPopup',
			array(
				'url'        => \WC_AJAX::get_endpoint( Capture::AJAX_ACTION ),
				'nonce'      => Capture::request_token(),
				'consent'    => Settings::consent_text(),
				'textRef'    => Settings::consent_field_enabled() ? Settings::consent_text_ref() : '',
				'rev'        => Settings::consent_field_enabled() ? ConsentState::rev() : '',
				'mode'       => Settings::consent_field_enabled() ? 'consent' : 'notice',
				'privacyUrl' => function_exists( 'get_privacy_policy_url' ) ? esc_url_raw( (string) get_privacy_policy_url() ) : '',
				'delay'      => 4000, // Ms od wczytania strony, zanim okno w ogóle może się pokazać.
				'stamp'      => Guard::stamp(),
				'texts'      => self::texts(),
			)
		);
	}
}
