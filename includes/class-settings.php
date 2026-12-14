<?php
/**
 * Ustawienia wtyczki (opcja `cart_helper_settings`, ekran: Cart Helper -> Ustawienia).
 *
 * @package CartHelper
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

final class Settings {

	const OPTION = 'cart_helper_settings';

	/**
	 * Wersja tekstu zgody zapisywana przy każdej zgodzie. Zmieniając tekst domyślny, podnieś wersję.
	 */
	const CONSENT_VERSION = '3';

	const PAY_LINK_MAX_DAYS = 2;

	/**
	 * Tekst checkboxa zgody (niezaznaczonego domyślnie).
	 */
	public static function default_consent_text() {
		return __( 'Save my cart and send me reminders about my unfinished order at this email address. I can withdraw my consent at any time, for example with the link in the message.', 'cart-helper' );
	}

	/**
	 * Tekst zgody: własny (z ustawień) albo domyślny.
	 */
	public static function consent_text() {
		$all    = self::all();
		$custom = trim( (string) $all['consent_text'] );
		return '' !== $custom ? $custom : self::default_consent_text();
	}

	/**
	 * Wersja tekstu zgody zapisywana przy każdej zgodzie. Domyślny tekst ma stałą wersję,
	 * własny dostaje wersję z odcisku tekstu, więc każda zmiana treści daje nową wersję.
	 */
	public static function consent_version() {
		$all    = self::all();
		$custom = trim( (string) $all['consent_text'] );
		return '' !== $custom ? 'c-' . substr( md5( $custom ), 0, 10 ) : self::CONSENT_VERSION;
	}

	const CONSENT_TEXTS_OPTION = 'cart_helper_consent_texts';

	/**
	 * Dowód zgody (RODO art. 7 ust. 1): obok numeru wersji przechowujemy treść, którą klient widział.
	 * Wołane przy wyświetleniu pola i przy zapisie zgody. Ta sama wersja domyślna może mieć kilka treści (różne języki).
	 *
	 * @return array{version:string,hash:string} Wersja i odcisk bieżącej treści.
	 */
	public static function remember_consent_text() {
		$version = (string) self::consent_version();
		$text    = (string) self::consent_text();
		$key     = $version . '|' . md5( $text );
		$all     = get_option( self::CONSENT_TEXTS_OPTION, array() );
		$all     = is_array( $all ) ? $all : array();
		if ( ! isset( $all[ $key ] ) ) {
			$all[ $key ] = array(
				'version' => $version,
				'text'    => $text,
				'since'   => gmdate( 'Y-m-d H:i:s' ),
			);
			update_option( self::CONSENT_TEXTS_OPTION, $all, false );
		}
		return array(
			'version' => $version,
			'hash'    => md5( $text ),
		);
	}

	/** Wersja zapisywana, gdy nie wiadomo, jaką treść klient widział (strona sprzed tej funkcji). */
	const CONSENT_VERSION_UNKNOWN = 'unknown';

	/**
	 * Znacznik treści zgody wyświetlanej właśnie na stronie. Wraca z przeglądarki razem ze zgodą, więc zapisujemy
	 * wersję i język, które klient widział, a nie te z ustawień w chwili zapisu. Podpis: przeglądarka może tylko
	 * wskazać treść, którą serwer sam wyświetlił.
	 *
	 * @return string `wersja|odcisk|podpis`.
	 */
	public static function consent_text_ref() {
		$shown = self::remember_consent_text();
		$value = $shown['version'] . '|' . $shown['hash'];
		return $value . '|' . hash_hmac( 'sha256', 'cart_helper_text|' . $value, wp_salt( 'nonce' ) );
	}

	/**
	 * @param string $ref Znacznik z `consent_text_ref()`.
	 * @return array{version:string,hash:string}|false false, gdy znacznik jest pusty albo podrobiony.
	 */
	public static function read_consent_text_ref( $ref ) {
		$parts = explode( '|', (string) $ref );
		if ( 3 !== count( $parts ) || ! hash_equals( hash_hmac( 'sha256', 'cart_helper_text|' . $parts[0] . '|' . $parts[1], wp_salt( 'nonce' ) ), $parts[2] ) ) {
			return false;
		}
		return array(
			'version' => $parts[0],
			'hash'    => $parts[1],
		);
	}

	/**
	 * Treść zgody dla rekordu: dokładnie ta wskazana w historii rekordu, a w starszych rekordach wszystkie
	 * zapisane treści tej wersji.
	 *
	 * @param array $row Rekord.
	 * @return string[]
	 */
	public static function consent_wording_for( array $row ) {
		$version = (string) $row['consent_text_version'];
		$hash    = '';
		foreach ( Repository::get_events( (int) $row['id'] ) as $event ) {
			if ( 'consent_wording' === $event['event_type'] ) {
				$hash = (string) $event['result']; // Ostatni wpis obowiązuje.
			}
		}
		$all = get_option( self::CONSENT_TEXTS_OPTION, array() );
		if ( '' !== $hash && isset( $all[ $version . '|' . $hash ]['text'] ) ) {
			return array( (string) $all[ $version . '|' . $hash ]['text'] );
		}
		return self::consent_texts_for( $version );
	}

	/**
	 * Zapisane treści zgody o danej wersji. Puste dla zgód sprzed tej funkcji.
	 *
	 * @param string $version Wersja z rekordu.
	 * @return string[]
	 */
	public static function consent_texts_for( $version ) {
		$out = array();
		$all = get_option( self::CONSENT_TEXTS_OPTION, array() );
		foreach ( is_array( $all ) ? $all : array() as $entry ) {
			if ( isset( $entry['version'], $entry['text'] ) && (string) $version === (string) $entry['version'] ) {
				$out[] = (string) $entry['text'];
			}
		}
		return $out;
	}

	/**
	 * Czy klient widzi pole zgody (domyślnie tak). Wyłączone liczy się tylko wtedy, gdy zapisano potwierdzenie
	 * (kto i kiedy), więc sama wartość `consent_field = 0` w bazie niczego nie wyłącza.
	 */
	public static function consent_field_enabled() {
		$all = self::all();
		return ! empty( $all['consent_field'] ) || empty( $all['consent_off_at'] );
	}

	/** Opcjonalne zdanie pod polem e-mail, używane tylko bez pola zgody. Pusty = klient nic nie widzi. */
	public static function notice_text() {
		$all = self::all();
		return trim( (string) $all['notice_text'] );
	}

	/** Przykład zdania do wstawienia jednym kliknięciem w ustawieniach. */
	public static function notice_example() {
		return __( 'We will remember your cart and, if needed, remind you about it by email.', 'cart-helper' );
	}

	/** Czy sklep choć raz wyłączył pole zgody (od tej chwili pamiętamy rezygnacje, patrz `Optouts`). */
	public static function notice_used() {
		$all = self::all();
		return ! empty( $all['notice_ever'] );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function defaults() {
		return array(
			'retention_days'     => 7,  // Po tylu dniach od ostatniej aktywności znikają dane osobowe i koszyk.
			'history_days'       => 90, // Po tylu dniach znika cały zanonimizowany rekord (zostaje do statystyk).
			'abandon_minutes'    => 150, // Po tylu minutach bez aktywności checkout uznajemy za porzucony (2,5 h).
			'automation_enabled' => 0,  // Wysyłka wiadomości do klientów. Domyślnie WYŁĄCZONA do czasu, aż administrator ją włączy (wymóg katalogu WP.org).
			'cart_enabled'       => 1,  // Przypomnienie o porzuconym koszyku (włącznik na liście wiadomości; działa tylko przy włączonej wysyłce).
			'test_email'         => '', // Jedyny adres, na który wolno wysłać wiadomość testową.
			'brand_color'        => '', // Kolor przycisku i nagłówków w wiadomości (#rrggbb). Pusty = automat (patrz EmailTemplate::colors()).
			'token_days'         => 3,  // Ważność linku "Wróć do koszyka" (nigdy dłuższa niż retencja danych).
			'pending_enabled'    => 0,  // Osobny przełącznik przypomnienia o nieopłaconym zamówieniu (działa tylko przy włączonej wysyłce). Domyślnie wyłączony.
			'hourly_limit'       => 20, // Maks. wiadomości na godzinę dla całego sklepu (bezpiecznik przed zalewem).
			'capture_limit'      => 60, // Maks. nowych zapisów koszyka z adresem na godzinę dla całego sklepu (bezpiecznik przed botami).
			'pending_delay'      => 2700, // Sekundy od złożenia zamówienia do przypomnienia (45 min).
			'attribution_days'   => 7,  // Okno atrybucji: ile dni po kliknięciu linku opłacone zamówienie liczy się wiadomości.
			'click_tracking'     => 0,  // Pomiar kliknięć linków z wiadomości. Domyślnie WYŁĄCZONY: sklep włącza go świadomie (wytyczna 7 WP.org, RODO).
			'consent_text'       => '', // Własny tekst zgody. Pusty = tekst domyślny.
			'consent_field'      => 1,  // Pole zgody w zamówieniu. Wyłączenie wymaga potwierdzenia (patrz save()).
			'consent_off_user'   => 0,  // Kto potwierdził wyłączenie pola zgody (ID użytkownika).
			'consent_off_at'     => 0,  // Kiedy potwierdził (czas UTC). 0 = brak potwierdzenia.
			'notice_ever'        => 0,  // Pole zgody było kiedyś wyłączone. Nie wraca do 0.
			'notice_text'        => '', // Zdanie pod polem e-mail bez pola zgody. Pusty = nic.
			'popup_enabled'      => 0,  // Okno przy wyjściu (tylko komputer): prośba o e-mail, żeby zapisać koszyk. Domyślnie wyłączone; działa tylko przy włączonej wysyłce.
			'delete_data'        => 0,  // Usuń wszystkie dane wtyczki (tabele, opcje, zadania) przy jej odinstalowaniu. Domyślnie NIE. Odczytuje to uninstall.php.
		);
	}

	/**
	 * Czy wtyczka może zbierać zgody i adresy e-mail w checkoucie: tylko gdy wysyłka jest włączona.
	 * Przy wyłączonej wysyłce pole zgody się nie pokazuje (nie zbieramy adresów "na zapas").
	 */
	public static function capture_active() {
		return self::automation_enabled() && self::cart_enabled();
	}

	/**
	 * Czy przypomnienie o porzuconym koszyku jest włączone (domyślnie tak).
	 */
	public static function cart_enabled() {
		$all = self::all();
		return ! empty( $all['cart_enabled'] );
	}

	/**
	 * Włącznik jednej wiadomości z listy "Wiadomości".
	 *
	 * @param string $variant `cart` albo `pending`.
	 * @param bool   $enabled Nowy stan.
	 */
	public static function save_message_enabled( $variant, $enabled ) {
		$new = self::all();
		$new[ 'pending' === $variant ? 'pending_enabled' : 'cart_enabled' ] = $enabled ? 1 : 0;
		update_option( self::OPTION, $new );
	}

	/**
	 * Czas wysyłki z edytora wiadomości, w minutach (5-1440). Zła wartość = bez zmiany.
	 * `cart`: po tylu minutach bez aktywności; `pending`: tyle minut od złożenia zamówienia.
	 */
	public static function save_delay( $variant, $minutes ) {
		if ( ! is_scalar( $minutes ) || ! is_numeric( trim( (string) $minutes ) ) ) {
			return;
		}
		$minutes = min( 1440, max( 5, (int) $minutes ) );
		$new     = self::all();
		if ( 'pending' === $variant ) {
			$new['pending_delay'] = 60 * $minutes;
		} else {
			$new['abandon_minutes'] = $minutes;
		}
		update_option( self::OPTION, $new );
	}

	/**
	 * Czy okno przy wyjściu jest włączone (domyślnie nie).
	 */
	public static function popup_enabled() {
		$all = self::all();
		return ! empty( $all['popup_enabled'] );
	}

	/**
	 * Czy wolno zapisywać kliknięcia linków z wiadomości i łączyć je z zakupem (domyślnie nie).
	 */
	public static function click_tracking() {
		$all = self::all();
		return ! empty( $all['click_tracking'] );
	}

	/**
	 * Okno atrybucji w dniach (1-30), domyślnie 7.
	 */
	public static function attribution_days() {
		$all = self::all();
		return min( 30, max( 1, (int) $all['attribution_days'] ) );
	}

	/**
	 * Zapis ustawień z formularza. Wartości są obcinane do tych samych zakresów, co odczyt.
	 *
	 * Główny przełącznik wysyłki (`automation_enabled`) i osobny przełącznik przypomnienia o nieopłaconym
	 * zamówieniu (`pending_enabled`). Bez trybu testowego i bez dodatkowego potwierdzenia
	 * (decyzja Pawła 23.11.2026).
	 *
	 * @param array $input Surowe dane z formularza (już po wp_unslash).
	 * Pole zgody zmienia się tylko, gdy formularz je zawiera (`consent_field_present`). Wyłączenie wymaga
	 * dodatkowo `consent_off_confirm` (okienko potwierdzenia); bez niego pole zostaje włączone.
	 *
	 * @return string[] Kody komunikatów (`consent_not_confirmed`) albo pusta tablica.
	 */
	public static function save( array $input ) {
		$old = self::all();
		$new = $old;

		$flag = static function ( $key ) use ( $input ) {
			return empty( $input[ $key ] ) ? 0 : 1;
		};
		$int  = static function ( $key, $min, $max, $fallback ) use ( $input ) {
			if ( ! isset( $input[ $key ] ) || ! is_scalar( $input[ $key ] ) || ! is_numeric( trim( (string) $input[ $key ] ) ) ) {
				return $fallback;
			}
			return min( $max, max( $min, (int) $input[ $key ] ) );
		};

		$new['automation_enabled'] = $flag( 'automation_enabled' );
		$new['popup_enabled']      = $flag( 'popup_enabled' );
		$new['pending_enabled']    = $flag( 'pending_enabled' );
		$new['delete_data']        = $flag( 'delete_data' );
		$new['click_tracking']     = $flag( 'click_tracking' );
		unset( $new['test_mode'] ); // Pozostałość po usuniętym trybie testowym w starych zapisach.

		$color              = isset( $input['brand_color'] ) && is_scalar( $input['brand_color'] ) ? trim( (string) $input['brand_color'] ) : '';
		$new['brand_color'] = '' === $color ? '' : (string) sanitize_hex_color( $color ); // Zły zapis = pusty (automat).

		$new['abandon_minutes']  = $int( 'abandon_minutes', 5, 1440, (int) $old['abandon_minutes'] );
		$new['pending_delay']    = 60 * $int( 'pending_delay_minutes', 5, 1440, (int) round( (int) $old['pending_delay'] / 60 ) );
		$new['retention_days']   = $int( 'retention_days', 1, 365, (int) $old['retention_days'] );
		$new['history_days']     = max( $new['retention_days'], $int( 'history_days', 1, 730, (int) $old['history_days'] ) );
		$new['token_days']       = min( $new['retention_days'], $int( 'token_days', 1, 30, (int) $old['token_days'] ) );
		$new['attribution_days'] = $int( 'attribution_days', 1, 30, (int) $old['attribution_days'] );
		$new['hourly_limit']     = $int( 'hourly_limit', 1, 500, (int) $old['hourly_limit'] );
		$new['capture_limit']    = $int( 'capture_limit', 5, 1000, (int) $old['capture_limit'] );

		$text = isset( $input['consent_text'] ) && is_scalar( $input['consent_text'] ) ? sanitize_text_field( (string) $input['consent_text'] ) : '';
		$text = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 400 ) : substr( $text, 0, 400 );
		$new['consent_text'] = trim( $text ) === trim( self::default_consent_text() ) ? '' : trim( $text );

		if ( isset( $input['notice_text'] ) && is_scalar( $input['notice_text'] ) ) {
			$notice             = sanitize_text_field( (string) $input['notice_text'] );
			$new['notice_text'] = trim( function_exists( 'mb_substr' ) ? mb_substr( $notice, 0, 400 ) : substr( $notice, 0, 400 ) );
		}

		$messages = array();
		if ( $flag( 'consent_field_present' ) ) {
			if ( $flag( 'consent_field' ) ) {
				$new['consent_field']    = 1;
				$new['consent_off_user'] = 0;
				$new['consent_off_at']   = 0; // Następne wyłączenie wymaga nowego potwierdzenia.
			} elseif ( self::consent_field_enabled() ) {
				if ( $flag( 'consent_off_confirm' ) ) {
					$new['consent_field']    = 0;
					$new['consent_off_user'] = get_current_user_id();
					$new['consent_off_at']   = time();
					$new['notice_ever']      = 1;
				} else {
					$messages[] = 'consent_not_confirmed';
				}
			}
		}

		$box_back = ! self::consent_field_enabled() && ! empty( $new['consent_field'] );
		update_option( self::OPTION, $new );
		if ( $box_back ) {
			Repository::drop_waiting_without_consent(); // Pole zgody wraca: czekające wiadomości bez zgody nie wychodzą.
		}
		return $messages;
	}

	/**
	 * Czy przypomnienie o nieopłaconym zamówieniu jest włączone (domyślnie nie). Dodatkowo stoi,
	 * gdy wysyłka jest wyłączona albo inny kod wysyła te przypomnienia (`PendingReminder::legacy_active()`).
	 */
	public static function pending_enabled() {
		$all = self::all();
		return ! empty( $all['pending_enabled'] );
	}

	/**
	 * Limit wiadomości na godzinę dla całego sklepu (1-500), domyślnie 20.
	 */
	public static function hourly_limit() {
		$all = self::all();
		return min( 500, max( 1, (int) $all['hourly_limit'] ) );
	}

	/**
	 * Limit nowych zapisów koszyka na godzinę dla całego sklepu (5-1000), domyślnie 60.
	 */
	public static function capture_limit() {
		$all = self::all();
		return min( 1000, max( 5, (int) $all['capture_limit'] ) );
	}

	/**
	 * Ważność linku do płatności w dniach: jak linku z wiadomości, ale nie dłużej niż `PAY_LINK_MAX_DAYS`,
	 * bo przekazany dalej link otwiera stronę płatności bez pytania o e-mail.
	 */
	public static function pay_link_days() {
		return min( self::PAY_LINK_MAX_DAYS, self::token_days() );
	}

	/**
	 * Własny kolor wiadomości (#rrggbb) albo pusty ciąg (automat).
	 */
	public static function brand_color() {
		$all   = self::all();
		$color = sanitize_hex_color( (string) $all['brand_color'] );
		return $color ? $color : '';
	}

	/**
	 * Opóźnienie przypomnienia `pending` w sekundach (5 min do 24 h), domyślnie 2700 s (45 min).
	 */
	public static function pending_delay() {
		$all = self::all();
		return min( DAY_IN_SECONDS, max( 300, (int) $all['pending_delay'] ) );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	public static function retention_days() {
		$all = self::all();
		/**
		 * Po ilu dniach od ostatniej aktywności znikają dane osobowe i koszyk (1-365). Kto wysyła wiadomości
		 * później niż domyślnie, musi tu objąć cały ich czas. Wartość trafia też do tekstu polityki prywatności.
		 *
		 * @param int $days Wartość z ustawień.
		 */
		$days = (int) apply_filters( 'cart_helper_retention_days', (int) $all['retention_days'] );
		return min( 365, max( 1, $days ) );
	}

	/**
	 * Okno bezczynności w minutach (5 min do 24 h).
	 */
	public static function abandon_minutes() {
		$all = self::all();
		return min( 1440, max( 5, (int) $all['abandon_minutes'] ) );
	}

	/**
	 * Czy automatyczna wysyłka jest włączona (domyślnie nie).
	 */
	public static function automation_enabled() {
		$all = self::all();
		return ! empty( $all['automation_enabled'] );
	}

	/**
	 * @return string Poprawny adres testowy albo pusty ciąg.
	 */
	public static function test_email() {
		$all   = self::all();
		$email = sanitize_email( (string) $all['test_email'] );
		return is_email( $email ) ? strtolower( $email ) : '';
	}

	/**
	 * Zapisuje adres testowy (tylko poprawny e-mail albo pusty).
	 *
	 * @return bool Czy adres jest poprawny (pusty też jest poprawny: czyści adres).
	 */
	public static function save_test_email( $email ) {
		$email = trim( (string) $email );
		if ( '' !== $email && ! is_email( $email ) ) {
			return false; // Zły adres odrzucamy, nie "czyścimy" po cichu do pustego.
		}
		$saved               = get_option( self::OPTION, array() );
		$saved               = is_array( $saved ) ? $saved : array();
		$saved['test_email'] = strtolower( sanitize_email( $email ) );
		update_option( self::OPTION, $saved );
		return true;
	}

	/**
	 * Ważność linku w dniach: 1-30, nie dłużej niż retencja danych (po niej koszyk i tak znika).
	 */
	public static function token_days() {
		$all = self::all();
		/**
		 * Ważność linku z wiadomości w dniach (1-30, nie dłużej niż przechowywanie danych).
		 *
		 * @param int $days Wartość z ustawień.
		 */
		$days = (int) apply_filters( 'cart_helper_token_days', (int) $all['token_days'] );
		return min( self::retention_days(), min( 30, max( 1, $days ) ) );
	}

	/**
	 * Historia nie może być krótsza niż retencja danych roboczych.
	 */
	public static function history_days() {
		$all = self::all();
		return max( self::retention_days(), min( 730, (int) $all['history_days'] ) );
	}
}
