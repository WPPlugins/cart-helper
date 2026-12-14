<?php
/**
 * Szablon wiadomości "Wróć do koszyka": jeden responsywny układ (HTML w tabelach, style inline)
 * i wersja tekstowa. Kolory i logo z ustawień e-maili WooCommerce, żeby wiadomość pasowała do sklepu.
 *
 * Treść: lista produktów, jeden przycisk, informacja o ważności linku i o rezygnacji.
 * Przycisk i link rezygnacji są częścią szablonu, więc nie da się ich usunąć w edytorze.
 * Bez ofert dodatkowych, rabatów i zegarów.
 *
 * @package CartHelper
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

final class EmailTemplate {

	/**
	 * Dane dla wiadomości z pozycji koszyka (nazwy, ceny i zdjęcia z WooCommerce).
	 *
	 * @param array[] $lines    Wynik CartLines::resolve().
	 * @param string  $currency Waluta zapisana w rekordzie (pusta = waluta sklepu).
	 * @return array{items: array[], total: string, total_text: string}
	 */
	public static function items_from_lines( array $lines, $currency = '' ) {
		$args  = ( '' !== $currency && $currency !== get_woocommerce_currency() ) ? array( 'currency' => $currency ) : array();
		$items = array();
		$total = 0.0;
		foreach ( $lines as $line ) {
			$product = $line['product'];
			$amount  = (float) wc_get_price_to_display( $product, array( 'qty' => $line['quantity'] ) );
			$total  += $amount;

			$meta     = '';
			$name     = $product->get_name();
			$image_id = $product->get_image_id();
			if ( $product instanceof \WC_Product_Variation ) {
				$meta   = wp_strip_all_tags( wc_get_formatted_variation( $product, true, false ) );
				$parent = wc_get_product( $product->get_parent_id() );
				if ( $parent ) {
					$name     = $parent->get_name();
					$image_id = $image_id ? $image_id : $parent->get_image_id();
				}
			}
			$items[] = array(
				'name'       => $name,
				'meta'       => $meta,
				'qty'        => (int) $line['quantity'],
				'price'      => wc_price( $amount, $args ),
				'price_text' => html_entity_decode( wp_strip_all_tags( wc_price( $amount, $args ) ), ENT_QUOTES, 'UTF-8' ),
				'image'      => $image_id ? (string) wp_get_attachment_image_url( $image_id, 'woocommerce_thumbnail' ) : '',
			);
		}
		return array(
			'items'      => $items,
			'total'      => wc_price( $total, $args ),
			'total_text' => html_entity_decode( wp_strip_all_tags( wc_price( $total, $args ) ), ENT_QUOTES, 'UTF-8' ),
		);
	}

	/**
	 * @param array $d shop_name, shop_url, items, total, total_text, cta_url, optout_url, days, is_test,
	 *                 opcjonalnie texts (niezapisane teksty z edytora, do podglądu).
	 * @return array{subject: string, html: string, text: string}
	 */
	public static function render( array $d ) {
		$d = wp_parse_args(
			$d,
			array(
				'shop_name'  => get_bloginfo( 'name' ),
				'shop_url'   => home_url( '/' ),
				'items'      => array(),
				'total'      => '',
				'total_text' => '',
				'cta_url'    => home_url( '/' ),
				'optout_url' => home_url( '/' ),
				'days'       => ( isset( $d['variant'] ) && 'pending' === $d['variant'] ) ? Settings::pay_link_days() : Settings::token_days(),
				'is_test'    => false,
			)
		);

		$shop    = wp_specialchars_decode( (string) $d['shop_name'], ENT_QUOTES );
		$copy    = self::copy( $d, $shop );
		$subject = $copy['subject'];
		if ( $d['is_test'] ) {
			$subject = '[TEST] ' . $subject;
		}

		return array(
			'subject' => $subject,
			'html'    => self::html( $d, $shop, $copy ),
			'text'    => self::text( $d, $shop, $copy ),
		);
	}

	/** Opcja z tekstami zmienionymi przez administratora: [ 'cart' => [ pole => tekst ], 'pending' => [ ... ] ]. */
	const OPTION = 'cart_helper_email_texts';

	/** Warianty wiadomości: `cart` (porzucony koszyk) i `pending` (nieopłacone zamówienie). */
	public static function variants() {
		return array(
			'cart'    => __( 'Abandoned cart', 'cart-helper' ),
			'pending' => __( 'Unpaid order', 'cart-helper' ),
		);
	}

	/** Pola, które administrator może edytować (nazwa => array( etykieta, czy wiele linii )). */
	public static function fields() {
		return array(
			'subject'     => array( __( 'Message subject', 'cart-helper' ), false ),
			'heading'     => array( __( 'Heading', 'cart-helper' ), false ),
			'intro'       => array( __( 'Body', 'cart-helper' ), true ),
			'total_label' => array( __( 'Label next to the total', 'cart-helper' ), false ),
			'cta'         => array( __( 'Button text', 'cart-helper' ), false ),
			'validity'    => array( __( 'Note below the button', 'cart-helper' ), true ),
			'footer'      => array( __( 'Footer', 'cart-helper' ), true ),
		);
	}

	/** Znaczniki do wstawienia w tekstach (opis dla administratora). */
	public static function placeholders( $variant ) {
		$pending = 'pending' === $variant;
		$list    = array(
			'{shop}'  => __( 'Store name', 'cart-helper' ),
			'{total}' => $pending ? __( 'Order amount', 'cart-helper' ) : __( 'Cart value', 'cart-helper' ),
			'{link}'  => $pending ? __( 'Payment link', 'cart-helper' ) : __( 'Cart link', 'cart-helper' ),
			'{days}'  => __( 'Link validity', 'cart-helper' ),
		);
		if ( $pending ) {
			$list['{order}'] = __( 'Order number', 'cart-helper' );
		}
		return $list;
	}

	/**
	 * Gotowe teksty w wybranym języku, niezależnie od języka panelu.
	 *
	 * @param string $variant `cart` albo `pending`.
	 * @param string $lang    `en` (teksty źródłowe) albo `pl` (z dołączonego pliku .mo).
	 * @return array<string,string>
	 */
	public static function defaults_in( $variant, $lang ) {
		$mo   = null;
		$file = CART_HELPER_DIR . 'languages/cart-helper-pl_PL.mo';
		if ( 'pl' === $lang && is_readable( $file ) && class_exists( '\MO' ) ) {
			$mo = new \MO();
			$mo->import_from_file( $file );
		}
		$pick = static function ( $translation, $text ) use ( $mo ) {
			return $mo ? $mo->translate( $text ) : $text;
		};
		add_filter( 'gettext_cart-helper', $pick, 99, 2 );
		$texts = self::defaults( $variant );
		remove_filter( 'gettext_cart-helper', $pick, 99 );
		return $texts;
	}

	/**
	 * Teksty domyślne (ze znacznikami {shop}, {days}, {order}).
	 * Stare znaczniki {sklep}, {dni}, {numer} (z wersji przed i18n) nadal są podstawiane.
	 *
	 * @return array<string,string>
	 */
	public static function defaults( $variant ) {
		if ( 'pending' === $variant ) {
			return array(
				'subject'     => __( 'Complete your order #{order} at {shop}', 'cart-helper' ),
				'heading'     => __( 'Your order is waiting for payment', 'cart-helper' ),
				'intro'       => __( 'Your order was placed, but the payment did not finish, perhaps something interrupted it. Nothing is wrong, and you do not need to pick the products again. One click and you are back at the payment.', 'cart-helper' ),
				'total_label' => __( 'To pay', 'cart-helper' ),
				'cta'         => __( 'Go to payment', 'cart-helper' ),
				'validity'    => __( 'The link is valid for {days}. Once the order is paid or cancelled, it stops working.', 'cart-helper' ),
				'footer'      => __( 'This is the only message about this order. You are receiving it because an order was placed at {shop} and has not been paid. If you have already paid or the order is not yours, please ignore this message.', 'cart-helper' ),
			);
		}
		return array(
			'subject'     => __( 'Your cart is patiently waiting!', 'cart-helper' ),
			'heading'     => __( 'Your cart is patiently waiting!', 'cart-helper' ),
			'intro'       => __( 'It looks like your shopping was not finished. No worries! The products you picked are still waiting in your cart, and you can return to your order with a single click.', 'cart-helper' ),
			'total_label' => __( 'Products total', 'cart-helper' ),
			'cta'         => __( 'Back to my cart', 'cart-helper' ),
			'validity'    => __( 'The link is valid for {days}. In the cart you will see current prices and availability.', 'cart-helper' ),
			'footer'      => Settings::consent_field_enabled() ? self::consent_footer() : self::neutral_footer(),
		);
	}

	/** Stopka dla klienta, który zaznaczył zgodę. */
	private static function consent_footer() {
		return __( 'You are receiving this message because consent to reminders about an unfinished order at {shop} was given for this email address.', 'cart-helper' );
	}

	/** Stopka dla zapisu bez pola zgody: nie wolno w niej twierdzić, że zgoda była. */
	private static function neutral_footer() {
		return __( 'You are receiving this message because this email address was entered while shopping at {shop} and the order was not completed.', 'cart-helper' );
	}

	/** Teksty zapisane przez administratora dla wariantu (tylko pola różne od domyślnych). */
	public static function overrides( $variant ) {
		$all = get_option( self::OPTION, array() );
		return ( is_array( $all ) && isset( $all[ $variant ] ) && is_array( $all[ $variant ] ) ) ? $all[ $variant ] : array();
	}

	/** Teksty w użyciu: domyślne z nałożonymi zmianami administratora (znaczniki jeszcze nie podstawione). */
	public static function texts( $variant ) {
		$texts = self::defaults( $variant );
		foreach ( self::overrides( $variant ) as $key => $value ) {
			if ( isset( $texts[ $key ] ) && is_string( $value ) && '' !== trim( $value ) ) {
				$texts[ $key ] = $value;
			}
		}
		return $texts;
	}

	/** Maksymalna długość treści (z formatowaniem). Pozostałe pola: 1000 znaków. */
	const INTRO_MAX = 5000;

	/**
	 * Czyści teksty z formularza. Zostają tylko pola niepuste i różne od domyślnych.
	 * Treść (`intro`) może mieć formatowanie dozwolone we wpisach (`wp_kses_post`), reszta to zwykły tekst.
	 *
	 * @param string $variant `cart` albo `pending`.
	 * @param array  $input   Dane z formularza (jeszcze z ukośnikami WordPressa).
	 * @return array<string,string>
	 */
	public static function sanitize_texts( $variant, array $input ) {
		$defaults = self::defaults( $variant );
		$clean    = array();
		foreach ( self::fields() as $key => $field ) {
			if ( ! isset( $input[ $key ] ) || ! is_string( $input[ $key ] ) ) {
				continue;
			}
			$raw = wp_unslash( $input[ $key ] );
			$max = 'intro' === $key ? self::INTRO_MAX : 1000;
			if ( 'intro' === $key ) {
				$value = force_balance_tags( wp_kses_post( self::cut( self::drop_code( str_replace( "\r\n", "\n", $raw ) ), $max ) ) );
			} else {
				$value = self::cut( $field[1] ? sanitize_textarea_field( $raw ) : sanitize_text_field( $raw ), $max );
			}
			$value = trim( $value );
			if ( '' !== $value && $value !== $defaults[ $key ] ) {
				$clean[ $key ] = $value;
			}
		}
		return $clean;
	}

	private static function cut( $value, $max ) {
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
	}

	/** Usuwa skrypty i style razem z zawartością (samo kses zostawiłoby ich kod jako tekst). */
	private static function drop_code( $html ) {
		return (string) preg_replace( '#<(script|style)\b[^>]*>.*?</\1\s*>#is', '', $html );
	}

	/**
	 * Zapisuje teksty wariantu z formularza. Puste pole albo tekst równy domyślnemu = wraca domyślny.
	 *
	 * @param string $variant `cart` albo `pending`.
	 * @param array  $input   Dane z formularza (jeszcze z ukośnikami WordPressa).
	 */
	public static function save_texts( $variant, array $input ) {
		if ( ! isset( self::variants()[ $variant ] ) ) {
			return false;
		}
		$clean = self::sanitize_texts( $variant, $input );
		$all = get_option( self::OPTION, array() );
		$all = is_array( $all ) ? $all : array();
		if ( $clean ) {
			$all[ $variant ] = $clean;
		} else {
			unset( $all[ $variant ] );
		}
		if ( $all ) {
			update_option( self::OPTION, $all, false );
		} else {
			delete_option( self::OPTION );
		}
		return true;
	}

	/** Przywraca teksty domyślne wariantu. */
	public static function reset_texts( $variant ) {
		return self::save_texts( $variant, array() );
	}

	/**
	 * Teksty wiadomości gotowe do wstawienia (znaczniki podstawione).
	 *
	 * @return array<string,string|bool>
	 */
	private static function copy( array $d, $shop ) {
		$variant = ( 'pending' === ( isset( $d['variant'] ) ? $d['variant'] : '' ) ) ? 'pending' : 'cart';
		$days    = max( 1, (int) $d['days'] );
		$days_text = sprintf( /* translators: number of days */ _n( '%d day', '%d days', $days, 'cart-helper' ), $days );
		$order_no  = (string) ( isset( $d['order_number'] ) ? $d['order_number'] : '' );
		$map       = array(
			'{total}' => isset( $d['total_text'] ) ? (string) $d['total_text'] : '',
			'{link}'  => '', // Link wstawia się tylko w treści (intro).
			'{shop}'  => $shop,
			'{days}'  => $days_text,
			'{order}' => $order_no,
			// Stare znaczniki (przed wersją z tłumaczeniami) działają dalej.
			'{sklep}' => $shop,
			'{dni}'   => $days_text,
			'{numer}' => $order_no,
		);
		$texts = isset( $d['texts'] ) && is_array( $d['texts'] ) ? array_merge( self::defaults( $variant ), $d['texts'] ) : self::texts( $variant );
		if ( 'cart' === $variant && isset( $d['consented'] ) && self::defaults( $variant )['footer'] === $texts['footer'] ) {
			// Domyślna stopka zależy od tego, jak zapisano TEN rekord, nie od bieżącego ustawienia. Własnej nie ruszamy.
			$texts['footer'] = $d['consented'] ? self::consent_footer() : self::neutral_footer();
		}
		$copy  = array();
		foreach ( $texts as $key => $text ) {
			if ( 'intro' !== $key ) {
				$copy[ $key ] = strtr( $text, $map );
			}
		}
		// Treść: najpierw czyszczenie szablonu, potem wstawienie zabezpieczonych wartości.
		$intro_map = array_map( 'esc_html', $map );
		$link      = '<a href="' . esc_url( $d['cta_url'] ) . '">' . esc_html( $copy['cta'] ) . '</a>';
		foreach ( array( '{link}' ) as $tag ) {
			$intro_map[ $tag ] = $link;
		}
		$copy['intro']      = wp_kses_post( strtr( wpautop( wp_kses_post( self::drop_code( $texts['intro'] ) ) ), $intro_map ) ); // Po podstawieniu znaczników czyścimy gotowy HTML (adresy w href).
		$copy['intro_text'] = self::plain_from_html( $copy['intro'] );
		$plain              = trim( preg_replace( '/\s+/u', ' ', $copy['intro_text'] ) );
		$copy['preview'] = function_exists( 'mb_substr' ) ? mb_substr( $plain, 0, 110 ) : substr( $plain, 0, 110 );
		if ( 'pending' === $variant ) {
			$copy['test_note'] = __( 'This is a test message. The link in the button does not lead to a real order.', 'cart-helper' );
			$copy['optout']    = true; // Link rezygnacji w każdej wiadomości (Etap 3 publikacji).
		} else {
			$copy['test_note'] = __( 'This is a test message. The link in the button does not restore a real cart.', 'cart-helper' );
			$copy['optout']    = true; // Link rezygnacji jest stały i nie podlega edycji.
		}
		return $copy;
	}

	/** Wersja tekstowa treści: akapity jako nowe linie, linki jako „napis: adres”. */
	private static function plain_from_html( $html ) {
		$html = preg_replace_callback(
			'#<a\b[^>]*href=(["\'])(.*?)\1[^>]*>(.*?)</a>#is',
			static function ( $m ) {
				$label = trim( wp_strip_all_tags( $m[3] ) );
				$url   = esc_url_raw( html_entity_decode( $m[2], ENT_QUOTES, 'UTF-8' ) );
				return '' === $label ? $url : $label . ': ' . $url;
			},
			(string) $html
		);
		$html = preg_replace( '#<li\b[^>]*>#i', '- ', $html );
		$html = preg_replace( '#</(p|ul|ol|h[1-6]|blockquote|div)>#i', "$0\n\n", $html );
		$html = preg_replace( '#(<br\s*/?>|</li>)\n?#i', "\n", $html );
		$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' );
		return trim( preg_replace( "/\n{3,}/", "\n\n", $text ) );
	}

	/** Style w treści wiadomości: odstępy akapitów, obrazki nie szersze niż wiadomość, linki w kolorze sklepu. */
	private static function style_intro( $html, $color ) {
		$html = str_replace( '<p>', '<p style="margin:0 0 20px;">', $html );
		$html = str_replace( '<img ', '<img style="max-width:100%;height:auto;border:0;" ', $html );
		return str_replace( '<a ', '<a style="color:' . esc_attr( $color ) . ';" ', $html );
	}

	/* ------------------------------------------------------------------ */

	/** Kolory domyślne WooCommerce (stary i nowy fiolet). Takiego koloru nie uznajemy za wybór sklepu. */
	const WC_DEFAULT_COLORS = array( '#96588a', '#7f54b3' );

	/** Domyślna paleta Blocksy (używana, gdy sklep nie zapisał własnej). */
	const BLOCKSY_PALETTE = array(
		1 => '#2872fa',
		2 => '#1559ed',
		3 => '#3a4f66',
		4 => '#192a3d',
		5 => '#e1e8ed',
		6 => '#f2f5f7',
		7 => '#fafbfc',
		8 => '#ffffff',
	);

	/**
	 * Kolor przewodni wiadomości, gdy administrator nie wpisał własnego.
	 * Kolejność: (1) kolor zmieniony w e-mailach WooCommerce, (2) kolor przycisków motywu Blocksy,
	 * (3) kolor z e-maili WooCommerce (nawet domyślny fiolet).
	 */
	public static function auto_color() {
		$wc = sanitize_hex_color( (string) get_option( 'woocommerce_email_base_color', '' ) );
		if ( $wc && ! in_array( strtolower( $wc ), self::WC_DEFAULT_COLORS, true ) ) {
			return $wc;
		}
		$theme = self::blocksy_button_color();
		if ( '' !== $theme ) {
			return $theme;
		}
		return $wc ? $wc : '#7f54b3';
	}

	/**
	 * Kolor przycisku motywu Blocksy jako #rrggbb albo pusty ciąg (inny motyw, brak ustawienia, nieznany zapis).
	 */
	private static function blocksy_button_color() {
		if ( 'blocksy' !== get_template() ) {
			return '';
		}
		$btn   = get_theme_mod( 'buttonColor' );
		$color = ( is_array( $btn ) && isset( $btn['default']['color'] ) && is_string( $btn['default']['color'] ) ) ? trim( $btn['default']['color'] ) : '';
		$hex   = sanitize_hex_color( $color );
		if ( $hex ) {
			return $hex;
		}
		// Zapis typu var(--theme-palette-color-N): bierzemy kolor N z palety sklepu albo z domyślnej palety Blocksy.
		if ( preg_match( '/^var\(--theme-palette-color-([1-8])\)$/', $color, $m ) ) {
			$n       = (int) $m[1];
			$palette = get_theme_mod( 'colorPalette' );
			if ( is_array( $palette ) && isset( $palette[ 'color' . $n ]['color'] ) ) {
				$hex = sanitize_hex_color( (string) $palette[ 'color' . $n ]['color'] );
				if ( $hex ) {
					return $hex;
				}
			}
			return self::BLOCKSY_PALETTE[ $n ];
		}
		return '';
	}

	/** Najmniejszy kontrast zwykłego tekstu (WCAG 2.1, poziom AA). */
	const MIN_CONTRAST = 4.5;

	/** @return int[] Składowe R, G, B (0-255) koloru #rgb albo #rrggbb. */
	private static function rgb( $hex ) {
		$hex = ltrim( (string) $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		return array_map( 'hexdec', str_split( $hex, 2 ) );
	}

	/** Jasność względna koloru według WCAG (0 = czerń, 1 = biel). */
	private static function luminance( $hex ) {
		$weights = array( 0.2126, 0.7152, 0.0722 );
		$sum     = 0.0;
		foreach ( self::rgb( $hex ) as $i => $value ) {
			$v    = $value / 255;
			$sum += $weights[ $i ] * ( $v <= 0.03928 ? $v / 12.92 : pow( ( $v + 0.055 ) / 1.055, 2.4 ) );
		}
		return $sum;
	}

	/** Kontrast dwóch kolorów: od 1 (te same) do 21 (czerń i biel). */
	public static function contrast( $a, $b ) {
		$x = self::luminance( $a );
		$y = self::luminance( $b );
		return ( max( $x, $y ) + 0.05 ) / ( min( $x, $y ) + 0.05 );
	}

	/**
	 * Kolor tekstu czytelny na podanym tle. Czytelny kolor zostaje bez zmian; za słaby jest stopniowo
	 * przyciemniany (na ciemnym tle rozjaśniany), więc zachowuje odcień sklepu.
	 *
	 * @return string Kolor #rgb albo #rrggbb.
	 */
	public static function readable_on( $color, $background ) {
		if ( self::contrast( $color, $background ) >= self::MIN_CONTRAST ) {
			return $color;
		}
		$dark   = self::contrast( '#000000', $background ) >= self::contrast( '#ffffff', $background );
		$target = $dark ? 0 : 255;
		$rgb    = self::rgb( $color );
		for ( $step = 1; $step < 20; $step++ ) {
			$mixed = '#';
			foreach ( $rgb as $value ) {
				$mixed .= sprintf( '%02x', (int) round( $value + ( $target - $value ) * $step / 20 ) );
			}
			if ( self::contrast( $mixed, $background ) >= self::MIN_CONTRAST ) {
				return $mixed;
			}
		}
		return $dark ? '#000000' : '#ffffff';
	}

	/** Kolor napisu na przycisku: biały albo ciemny, ten czytelny (czerń zawsze wystarcza tam, gdzie biel nie). */
	public static function text_on( $background ) {
		foreach ( array( '#ffffff', '#202020' ) as $color ) {
			if ( self::contrast( $color, $background ) >= self::MIN_CONTRAST ) {
				return $color;
			}
		}
		return '#000000';
	}

	private static function colors() {
		$read = static function ( $option, $default ) {
			$value = sanitize_hex_color( (string) get_option( $option, $default ) );
			return $value ? $value : $default;
		};
		$custom = Settings::brand_color();
		$base   = '' !== $custom ? $custom : self::auto_color();
		$bg   = $read( 'woocommerce_email_background_color', '#f7f7f7' );
		$body = $read( 'woocommerce_email_body_background_color', '#ffffff' );
		$text = $read( 'woocommerce_email_text_color', '#3c3c3c' );
		return array(
			'base'    => $base, // Tło przycisku: zostaje w kolorze sklepu.
			'bg'      => $bg,
			'body'    => $body,
			'text'    => self::readable_on( $text, $body ),
			'footer'  => self::readable_on( $text, $bg ),
			'brand'   => self::readable_on( $base, $body ), // Nagłówek i linki w treści.
			'name'    => self::readable_on( $base, $bg ),   // Nazwa sklepu nad wiadomością.
			'on_btn'  => self::text_on( $base ),
			// Przycisk zlewający się z tłem dostaje obramowanie.
			'outline' => self::contrast( $base, $body ) < 3 ? self::readable_on( $base, $body ) : '',
		);
	}

	private static function html( array $d, $shop, array $copy ) {
		$c       = self::colors();
		// Jedno zdjęcie wystarcza, żeby każdy wiersz dostał kolumnę zdjęcia (inaczej tabela się rozjeżdża).
		$pictures = (bool) array_filter( array_column( $d['items'], 'image' ) );
		$logo   = esc_url_raw( (string) get_option( 'woocommerce_email_header_image', '' ) ); // Puste, gdy adres jest niepoprawny; przy wyjściu jeszcze esc_url.
		$font    = '-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif';
		$preview = $copy['preview'];

		ob_start();
		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( str_replace( '_', '-', get_locale() ) ); ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="x-apple-disable-message-reformatting">
<title><?php echo esc_html( $shop ); ?></title>
<style>
	@media only screen and (max-width:480px) {
		.ch-pad { padding:20px 16px !important; }
		.ch-btn a { display:block !important; }
		.ch-img { width:48px !important; padding-right:10px !important; }
		.ch-img img { width:48px !important; height:48px !important; }
	}
</style>
</head>
<body style="margin:0;padding:0;background-color:<?php echo esc_attr( $c['bg'] ); ?>;">
<div style="display:none;max-height:0;overflow:hidden;opacity:0;"><?php echo esc_html( $preview ); ?></div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:<?php echo esc_attr( $c['bg'] ); ?>;">
<tr><td align="center" style="padding:24px 12px;">
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;">
		<tr><td align="center" style="padding:0 0 16px;font-family:<?php echo $font; // phpcs:ignore WordPress.Security.EscapeOutput ?>;">
			<?php if ( '' !== $logo ) : ?>
				<a href="<?php echo esc_url( $d['shop_url'] ); ?>"><img src="<?php echo esc_url( $logo ); ?>" alt="<?php echo esc_attr( $shop ); ?>" style="max-width:200px;height:auto;border:0;"></a>
			<?php else : ?>
				<a href="<?php echo esc_url( $d['shop_url'] ); ?>" style="font-size:22px;font-weight:700;color:<?php echo esc_attr( $c['name'] ); ?>;text-decoration:none;"><?php echo esc_html( $shop ); ?></a>
			<?php endif; ?>
		</td></tr>
		<tr><td class="ch-pad" style="background-color:<?php echo esc_attr( $c['body'] ); ?>;border-radius:6px;padding:32px 36px;font-family:<?php echo $font; // phpcs:ignore WordPress.Security.EscapeOutput ?>;color:<?php echo esc_attr( $c['text'] ); ?>;font-size:16px;line-height:1.5;">
			<?php if ( $d['is_test'] ) : ?>
				<p style="margin:0 0 16px;padding:8px 12px;background:#fff8e5;color:#202020;border:1px solid #f0c36d;font-size:13px;"><?php echo esc_html( $copy['test_note'] ); ?></p>
			<?php endif; ?>
			<h1 style="margin:0 0 16px;font-size:24px;line-height:1.3;color:<?php echo esc_attr( $c['brand'] ); ?>;"><?php echo esc_html( $copy['heading'] ); ?></h1>
			<?php echo wp_kses_post( self::style_intro( $copy['intro'], $c['brand'] ) ); ?>

			<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-top:1px solid #e5e5e5;">
			<?php foreach ( $d['items'] as $item ) : ?>
				<tr>
					<?php if ( $pictures ) : ?>
						<td class="ch-img" width="72" valign="top" style="padding:12px 12px 12px 0;border-bottom:1px solid #e5e5e5;">
							<?php if ( ! empty( $item['image'] ) ) : ?>
								<img src="<?php echo esc_url( $item['image'] ); ?>" width="60" height="60" alt="" style="display:block;width:60px;height:60px;object-fit:cover;border:0;">
							<?php endif; ?>
						</td>
					<?php endif; ?>
					<td valign="top" style="padding:12px 8px 12px 0;border-bottom:1px solid #e5e5e5;font-size:15px;word-break:break-word;">
						<strong><?php echo esc_html( $item['name'] ); ?></strong>
						<?php if ( '' !== $item['meta'] ) : ?>
							<br><span style="font-size:13px;"><?php echo esc_html( $item['meta'] ); ?></span>
						<?php endif; ?>
						<br><span style="font-size:13px;"><?php echo esc_html( sprintf( /* translators: number of items */ __( 'Quantity: %d', 'cart-helper' ), (int) $item['qty'] ) ); ?></span>
					</td>
					<td valign="top" align="right" style="padding:12px 0;border-bottom:1px solid #e5e5e5;font-size:15px;white-space:nowrap;"><?php echo wp_kses_post( $item['price'] ); ?></td>
				</tr>
			<?php endforeach; ?>
				<tr>
					<td colspan="<?php echo $pictures ? '2' : '1'; ?>" style="padding:14px 8px 0 0;font-size:15px;"><?php echo esc_html( $copy['total_label'] ); ?></td>
					<td align="right" style="padding:14px 0 0;font-size:16px;font-weight:700;white-space:nowrap;"><?php echo wp_kses_post( $d['total'] ); ?></td>
				</tr>
			</table>

			<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:28px 0 8px;">
				<tr><td class="ch-btn" align="center" style="background-color:<?php echo esc_attr( $c['base'] ); ?>;<?php echo '' !== $c['outline'] ? 'border:2px solid ' . esc_attr( $c['outline'] ) . ';' : ''; ?>border-radius:4px;">
					<a href="<?php echo esc_url( $d['cta_url'] ); ?>" style="display:inline-block;padding:14px 32px;font-family:<?php echo $font; // phpcs:ignore WordPress.Security.EscapeOutput ?>;font-size:16px;font-weight:700;color:<?php echo esc_attr( $c['on_btn'] ); ?>;text-decoration:none;"><?php echo esc_html( $copy['cta'] ); ?></a>
				</td></tr>
			</table>
			<p style="margin:12px 0 0;font-size:13px;"><?php echo nl2br( esc_html( $copy['validity'] ) ); ?></p>
		</td></tr>
		<tr><td align="center" style="padding:20px 12px 0;font-family:<?php echo $font; // phpcs:ignore WordPress.Security.EscapeOutput ?>;font-size:12px;line-height:1.5;color:<?php echo esc_attr( $c['footer'] ); ?>;">
			<?php echo nl2br( esc_html( $copy['footer'] ) ); ?>
			<?php if ( $copy['optout'] ) : ?>
				<br><a href="<?php echo esc_url( $d['optout_url'] ); ?>" style="color:<?php echo esc_attr( $c['footer'] ); ?>;"><?php esc_html_e( 'Don’t want to receive reminders like this? Unsubscribe here.', 'cart-helper' ); ?></a>
			<?php endif; ?>
		</td></tr>
	</table>
</td></tr>
</table>
</body>
</html>
		<?php
		$html = (string) ob_get_clean();

		/**
		 * Inna wtyczka może zbudować własny układ wiadomości HTML (wersja tekstowa się nie zmienia).
		 * Musi zachować przycisk z linkiem, listę produktów i link rezygnacji.
		 *
		 * @param string $html    Układ domyślny.
		 * @param array  $context data, shop, copy (teksty z podstawionymi znacznikami), colors, intro_html, logo.
		 */
		$filtered = apply_filters(
			'cart_helper_email_html',
			$html,
			array(
				'data'       => $d,
				'shop'       => $shop,
				'copy'       => $copy,
				'colors'     => $c,
				'intro_html' => self::style_intro( $copy['intro'], $c['brand'] ),
				'logo'       => $logo,
			)
		);
		return ( is_string( $filtered ) && '' !== trim( $filtered ) ) ? $filtered : $html;
	}

	private static function text( array $d, $shop, array $copy ) {
		$lines   = array();
		$lines[] = $d['is_test'] ? '[TEST] ' . $copy['test_note'] : '';
		$lines[] = $copy['heading'];
		$lines[] = '';
		$lines[] = $copy['intro_text'];
		$lines[] = '';
		foreach ( $d['items'] as $item ) {
			$name = $item['name'] . ( '' !== $item['meta'] ? ' (' . $item['meta'] . ')' : '' );
			$lines[] = sprintf( /* translators: 1: product name, 2: quantity, 3: price */ __( '- %1$s, quantity: %2$d, %3$s', 'cart-helper' ), $name, (int) $item['qty'], $item['price_text'] );
		}
		$lines[] = $copy['total_label'] . ': ' . $d['total_text'];
		$lines[] = '';
		$lines[] = $copy['cta'] . ':';
		$lines[] = esc_url_raw( $d['cta_url'] );
		$lines[] = '';
		$lines[] = $copy['validity'];
		$lines[] = '';
		$lines[] = $copy['footer'];
		if ( $copy['optout'] ) {
			$lines[] = __( 'Don’t want to receive reminders like this? Unsubscribe here:', 'cart-helper' ) . ' ' . esc_url_raw( $d['optout_url'] );
		}

		return trim( implode( "\n", $lines ) ) . "\n";
	}
}
