<?php
/**
 * Eksport i usuwanie danych osobowych (narzędzia prywatności WordPressa).
 *
 * @package CartHelper
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

final class Privacy {

	const HOOK_RETRY  = 'cart_helper_order_cleanup';
	const MARK_PREFIX = 'cart_helper_cleanup_order_';

	public static function init() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_policy_content' ) );
		// WooCommerce usuwa dane z zamówienia (żądanie klienta, akcja w panelu, automatyczne czyszczenie).
		add_action( 'woocommerce_privacy_before_remove_order_personal_data', array( __CLASS__, 'on_order_anonymized' ) );
		add_action( self::HOOK_RETRY, array( __CLASS__, 'retry_order_cleanup' ), 10, 2 );
		add_action( Abandonment::HOOK_SWEEP, array( __CLASS__, 'retry_marked' ) );
	}

	/**
	 * Szkic informacji dla klientów (do polityki prywatności sklepu). Tekst opisuje, co robi wtyczka;
	 * podstawa prawna i ostateczna treść to sprawa administratora sklepu i jego prawnika.
	 *
	 * @return string Zwykły tekst (akapity oddzielone pustą linią).
	 */
	public static function policy_text() {
		$field = Settings::consent_field_enabled();
		$parts = array();

		if ( $field ) {
			$first = __( 'If you tick the consent box below the email address at checkout, we will save that address, the contents and value of your cart, and the date, version and wording of your consent. We use them to send you reminders about your unfinished order, with a link to your cart. If you do not give consent, we save nothing for this purpose. The legal basis is your consent.', 'cart-helper' );
			if ( Settings::popup_enabled() ) {
				$first .= ' ' . __( 'You can also give this consent in the window for saving your cart.', 'cart-helper' );
			}
			$parts[] = $first;
			$parts[] = __( 'You can withdraw your consent at any time: by unticking the box at checkout or by clicking the opt-out link in the message. The address and cart are then deleted. Withdrawal does not affect the lawfulness of processing before it.', 'cart-helper' );
			$parts[] = __( 'To keep your choice consistent between pages and browser tabs, we also keep for about 7 days a record of your consent decision with a one-way fingerprint of the address. A technical marker linking a saved cart to that decision is kept as long as the cart is saved.', 'cart-helper' );
			$parts[] = __( 'After you opt out with the link in a cart message, we keep a one-way fingerprint of the address for 7 days, so that a checkout page opened earlier does not save it again.', 'cart-helper' );
		} else {
			$parts[] = __( 'When you enter your email address in the checkout form or in the cart saving window, we save that address and the contents and value of your cart. We use them to send you reminders about your unfinished order, with a link to your cart.', 'cart-helper' );
			$stop    = __( 'You can opt out of reminders using the link in the message. We then delete the saved address and cart. To remember your choice, we keep a one-way fingerprint of the address (not the address itself) with no time limit.', 'cart-helper' );
			if ( '' !== Settings::notice_text() ) {
				$stop .= ' ' . __( 'The “No, thanks” link below the email field stops reminders about your current cart. We then delete the saved address and cart.', 'cart-helper' );
			}
			$parts[] = $stop;
		}
		if ( $field && Settings::notice_used() ) {
			$parts[] = __( 'If you opt out of reminders using the link in a message, we keep a one-way fingerprint of the address (not the address itself) with no time limit, to remember your choice.', 'cart-helper' );
		}

		if ( Settings::pending_enabled() ) {
			$parts[] = __( 'If you opt out of payment reminders, we save that choice in the order and keep a one-way fingerprint of the address (not the address itself) with no time limit.', 'cart-helper' );
		}

		$parts[] = ! Settings::click_tracking() ? __( 'We keep a history of the reminders sent to you. We do not record whether you open the links in them. Cart Helper does not add a tracking pixel to its messages.', 'cart-helper' ) : __( 'We keep a history of the reminders sent to you. We also record when a link from a message is opened and whether a paid order followed, to measure how well the reminders work. We check the time of the click and the browser name to recognise automatic email scanners. Cart Helper does not add a tracking pixel to its messages. The legal basis for this measurement is our legitimate interest, and you can object to it.', 'cart-helper' );
		$parts[] = __( 'To protect people from repeated messages, after sending a cart message we keep for 7 days a one-way fingerprint of the address (not the address itself), so that the same address does not receive too many messages.', 'cart-helper' );
		$parts[] = sprintf(
			/* translators: 1: days of retention of personal data, 2: days of retention of the statistics record */
			__( 'We delete the saved email address and cart %1$d days after the last activity. The rest of the record (dates, amounts, message history and the order number, if there is one) is kept for statistics and deleted after %2$d days. It no longer contains your email address or cart, but a record with an order number can still be linked to your order.', 'cart-helper' ),
			Settings::retention_days(),
			Settings::history_days()
		);
		$parts[] = __( 'If you place an order and do not pay for it, we may send you one payment reminder to the address from the order, based on our legitimate interest in completing the order you placed. The message contains a link that lets you opt out of further such messages. If you do, we save a marker in your order.', 'cart-helper' );
		$parts[] = __( 'You can ask us for access to your data, a copy of it, its correction or deletion, or a restriction of processing, and you can object to processing based on legitimate interest. You can also lodge a complaint with a data protection authority.', 'cart-helper' );

		$text = implode( "\n\n", $parts );
		/**
		 * Szkic informacji do polityki prywatności (zwykły tekst). Kto zmienia sposób wysyłki, dopisuje to tutaj.
		 *
		 * @param string $text Tekst domyślny.
		 */
		return (string) apply_filters( 'cart_helper_policy_text', $text );
	}

	/**
	 * Dodaje szkic do przewodnika polityki prywatności WordPressa (Ustawienia > Prywatność).
	 */
	public static function register_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			'Cart Helper',
			wp_kses_post( wpautop( __( 'A draft. Add your store name and contact details and check it before publishing.', 'cart-helper' ) . "\n\n" . esc_html( self::policy_text() ) ) )
		);
	}

	public static function register_exporter( $exporters ) {
		$exporters['cart-helper'] = array(
			'exporter_friendly_name' => __( 'Cart Helper (cart recovery)', 'cart-helper' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Na początek listy: WooCommerce może zatrzeć adres w zamówieniach, a bez niego nie znajdziemy
	 * powiązanych z nimi rekordów.
	 */
	public static function register_eraser( $erasers ) {
		$own = array(
			'cart-helper' => array(
				'eraser_friendly_name' => __( 'Cart Helper (cart recovery)', 'cart-helper' ),
				'callback'             => array( __CLASS__, 'erase' ),
			),
		);
		return $own + (array) $erasers;
	}

	/**
	 * Zamówienia z tym adresem rozliczeniowym, także w koszu.
	 *
	 * @return int[]
	 */
	private static function order_ids( $email ) {
		if ( ! is_email( $email ) ) {
			return array(); // Pusty adres w zapytaniu zwróciłby zamówienia wszystkich klientów.
		}
		$ids = wc_get_orders(
			array(
				'billing_email' => $email,
				'type'          => 'shop_order',
				'status'        => array_merge( array_keys( wc_get_order_statuses() ), array( 'trash' ) ),
				'limit'         => -1,
				'return'        => 'ids',
			)
		);
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Rekordy osoby: z jej adresem oraz powiązane z jej zamówieniami (przypomnienie o płatności i rekord po
	 * usunięciu adresu nie mają e-maila). Rekord z innym adresem należy do innej skrzynki, więc go pomijamy.
	 *
	 * @param string $email     Adres.
	 * @param int[]  $order_ids Zamówienia z tym adresem.
	 * @param bool   $complete  Wynik: false, gdy któregoś odczytu nie udało się wykonać.
	 * @return array[]
	 */
	private static function records( $email, array $order_ids, &$complete = true ) {
		$email    = strtolower( trim( (string) $email ) );
		$rows     = array();
		$by_email = Repository::find_by_email( $email );
		$by_order = Repository::find_by_order_ids( $order_ids );
		$complete = null !== $by_email && null !== $by_order;
		foreach ( (array) $by_email as $row ) {
			$rows[ (int) $row['id'] ] = $row;
		}
		foreach ( (array) $by_order as $row ) {
			if ( '' === (string) $row['email'] || strtolower( $row['email'] ) === $email ) {
				$rows[ (int) $row['id'] ] = $row;
			}
		}
		ksort( $rows );
		return array_values( $rows );
	}

	/**
	 * Usuwa to, co wtyczka dopisała do zamówienia, poza znacznikiem rezygnacji (bez niego sprzeciw przestałby
	 * działać): kopię zgody z Checkout Blocks i znacznik przeglądarki z płatności. Samo zamówienie zostaje.
	 *
	 * @return int 1 = usunięto, 0 = nie było czego, -1 = dane nadal są w bazie.
	 */
	private static function clean_order( \WC_Order $order ) {
		$found = false;
		$keys  = array( CaptureBlocks::CUSTOMER_META, PendingReminder::META_PAY_PROOF, PendingReminder::META_PAY_TO );
		foreach ( $keys as $key ) {
			if ( $order->meta_exists( $key ) ) {
				$order->delete_meta_data( $key );
				$found = true;
			}
		}
		if ( ! $found ) {
			return 0;
		}
		$order->save_meta_data();
		// WooCommerce nie zgłasza błędu zapisu: sprawdzamy w bazie, czy metadane naprawdę zniknęły.
		$order->read_meta_data( true );
		foreach ( $keys as $key ) {
			if ( $order->meta_exists( $key ) ) {
				Logger::error( 'privacy.order_meta', 'could not delete the plugin data saved with an order', array( 'order' => $order->get_id() ) );
				return -1;
			}
		}
		return 1;
	}

	/**
	 * Znacznik "do dokończenia" powstaje przed czyszczeniem i znika dopiero po sukcesie, więc wyjątek albo
	 * przerwany proces zostawia zamówienie na liście przeglądu.
	 *
	 * @param mixed $order Zamówienie, z którego WooCommerce zaraz usunie dane.
	 */
	public static function on_order_anonymized( $order ) {
		try {
			if ( ! $order instanceof \WC_Order ) {
				return;
			}
			$id     = (int) $order->get_id();
			$marked = self::mark( $id );
			if ( self::try_purge( $id, $order ) ) {
				delete_option( self::MARK_PREFIX . $id );
			} else {
				self::schedule_retry( $id, 1, $marked );
			}
		} catch ( \Throwable $e ) {
			Logger::exception( 'privacy.order_anonymized', $e );
		}
	}

	/** WooCommerce nie przyjmie od nas błędu usuwania, więc dokańczamy sami. */
	public static function retry_order_cleanup( $order_id, $attempt = 1 ) {
		$order_id = (int) $order_id;
		if ( self::try_purge( $order_id ) ) {
			delete_option( self::MARK_PREFIX . $order_id );
		} else {
			self::schedule_retry( $order_id, (int) $attempt + 1, self::mark( $order_id ) );
		}
	}

	/** Zamówienia z niedokończonym czyszczeniem (przegląd co 15 minut). */
	public static function retry_marked() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- własne dane wtyczki, potrzebny świeży odczyt.
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 50", $wpdb->esc_like( self::MARK_PREFIX ) . '%' ) );
		foreach ( (array) $names as $name ) {
			if ( self::try_purge( absint( substr( $name, strlen( self::MARK_PREFIX ) ) ) ) ) {
				delete_option( $name );
			}
		}
	}

	/** @return bool Czy znacznik jest zapisany. */
	private static function mark( $order_id ) {
		$name = self::MARK_PREFIX . (int) $order_id;
		return add_option( $name, time(), '', false ) || false !== get_option( $name, false );
	}

	/** @return bool false także po wyjątku. */
	private static function try_purge( $order_id, $order = null ) {
		try {
			if ( null === $order ) {
				$found = wc_get_order( $order_id );
				$order = $found ? $found : null;
			}
			return self::purge_order( $order_id, $order );
		} catch ( \Throwable $e ) {
			Logger::exception( 'privacy.cleanup_run', $e, array( 'order' => $order_id ) );
			return false;
		}
	}

	/** @return bool Czy rekordy i metadane wtyczki przy tym zamówieniu zniknęły. */
	private static function purge_order( $order_id, $order = null ) {
		$rows = Repository::find_by_order_ids( array( $order_id ) );
		$ok   = null !== $rows;
		if ( $rows ) {
			$ok = ConsentState::forget( '', array_map( 'intval', array_column( $rows, 'id' ) ) );
		}
		foreach ( (array) $rows as $row ) {
			$ok = Repository::delete( (int) $row['id'] ) && $ok;
		}
		if ( $order instanceof \WC_Order ) {
			$ok = -1 !== self::clean_order( $order ) && $ok;
		}
		return $ok;
	}

	/** Pięć prób co godzinę; potem (albo gdy zaplanować się nie da) zostaje znacznik dla przeglądu. */
	private static function schedule_retry( $order_id, $attempt, $marked ) {
		if ( (int) $attempt <= 5 && function_exists( 'as_schedule_single_action' ) && as_schedule_single_action( time() + HOUR_IN_SECONDS, self::HOOK_RETRY, array( (int) $order_id, (int) $attempt ), 'cart-helper' ) ) {
			return;
		}
		Logger::error( 'privacy.cleanup', $marked ? 'the plugin data of an anonymized order is not deleted yet; it will be retried' : 'the plugin data of an anonymized order is not deleted and no retry could be saved; erase the data again', array( 'order' => $order_id ) );
	}

	/**
	 * @param string $email Adres e-mail osoby.
	 * @param int    $page  Numer strony (rekordów jest mało, wszystko zwracamy naraz).
	 * @return array|\WP_Error
	 */
	public static function export( $email, $page = 1 ) {
		$items     = array();
		$order_ids = self::order_ids( $email );

		$complete  = true;
		$records   = self::records( $email, $order_ids, $complete );
		if ( ! $complete ) {
			// Niepełny raport nie może wyglądać na kompletny: WordPress pokaże błąd i przerwie eksport.
			return new \WP_Error( 'cart_helper_export', __( 'Cart Helper could not read all of the saved data because of a database error. Run the export again.', 'cart-helper' ) );
		}

		foreach ( $records as $row ) {
			$lines = array();
			foreach ( Repository::get_cart_items( $row ) as $item ) {
				/* translators: 1: product ID, 2: quantity */
				$lines[] = sprintf( __( 'Product ID %1$d x %2$d', 'cart-helper' ), $item['product_id'], $item['quantity'] );
			}

			$data = array(
				array( 'name' => __( 'Source', 'cart-helper' ), 'value' => $row['source'] ),
				array( 'name' => __( 'Status', 'cart-helper' ), 'value' => $row['status'] ),
				array( 'name' => __( 'Consent to reminders', 'cart-helper' ), 'value' => $row['consent'] ? __( 'yes', 'cart-helper' ) : __( 'no', 'cart-helper' ) ),
				array( 'name' => __( 'Consent date (UTC)', 'cart-helper' ), 'value' => (string) $row['consent_at'] ),
				array( 'name' => __( 'Cart', 'cart-helper' ), 'value' => implode( ', ', $lines ) ),
				array( 'name' => __( 'Cart value', 'cart-helper' ), 'value' => trim( $row['cart_total'] . ' ' . $row['currency'] ) ),
				array( 'name' => __( 'Last activity (UTC)', 'cart-helper' ), 'value' => (string) $row['last_activity_at'] ),
			);

			if ( ! empty( $row['order_id'] ) ) {
				$data[] = array( 'name' => __( 'Order number', 'cart-helper' ), 'value' => (string) (int) $row['order_id'] );
			}
			if ( '' !== (string) $row['consent_text_version'] ) {
				$wording = Settings::consent_wording_for( $row );
				$data[]  = array( 'name' => __( 'Consent text version', 'cart-helper' ), 'value' => (string) $row['consent_text_version'] );
				$data[]  = array( 'name' => __( 'Consent wording', 'cart-helper' ), 'value' => $wording ? implode( ' / ', $wording ) : __( 'not recorded', 'cart-helper' ) );
			}
			$history = array();
			foreach ( Repository::get_events( (int) $row['id'] ) as $event ) {
				if ( in_array( $event['event_type'], array( 'send_attempt', 'link_clicked', 'link_confirmed', 'optout' ), true ) ) {
					$history[] = trim( $event['created_at'] . ' ' . $event['event_type'] . ' ' . $event['result'] );
				}
			}
			if ( $history ) {
				$data[] = array( 'name' => __( 'Message and click history (UTC)', 'cart-helper' ), 'value' => implode( '; ', $history ) );
			}

			$items[] = array(
				'group_id'          => 'cart-helper-checkouts',
				'group_label'       => __( 'Cart recovery', 'cart-helper' ),
				'group_description' => __( 'Cart data saved for reminders about an unfinished order.', 'cart-helper' ),
				'item_id'           => 'cart-helper-checkout-' . (int) $row['id'],
				'data'              => $data,
			);
		}

		foreach ( PendingReminder::opted_out_orders( $email ) as $order_id ) {
			$items[] = array(
				'group_id'    => 'cart-helper-optouts',
				'group_label' => __( 'Opt-out from payment reminders', 'cart-helper' ),
				'item_id'     => 'cart-helper-optout-' . (int) $order_id,
				'data'        => array(
					array( 'name' => __( 'Order with the opt-out marker', 'cart-helper' ), 'value' => (string) (int) $order_id ),
				),
			);
		}

		foreach ( $order_ids as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order || ! wc_string_to_bool( (string) $order->get_meta( CaptureBlocks::CUSTOMER_META ) ) ) {
				continue;
			}
			$items[] = array(
				'group_id'    => 'cart-helper-order-consent',
				'group_label' => __( 'Consent to reminders saved with an order', 'cart-helper' ),
				'item_id'     => 'cart-helper-order-consent-' . $order_id,
				'data'        => array(
					array( 'name' => __( 'Order number', 'cart-helper' ), 'value' => (string) $order_id ),
					array( 'name' => __( 'Consent to reminders', 'cart-helper' ), 'value' => __( 'yes', 'cart-helper' ) ),
				),
			);
		}

		return array(
			'data' => $items,
			'done' => true,
		);
	}

	/**
	 * @param string $email Adres e-mail osoby.
	 * @param int    $page  Numer strony.
	 * @return array
	 */
	public static function erase( $email, $page = 1 ) {
		$order_ids = self::order_ids( $email );
		$removed   = 0;
		$failed    = 0;
		$complete  = true;
		$records   = self::records( $email, $order_ids, $complete );
		// Najpierw unieważniamy zgodę: otwarta kasa nie może odtworzyć usuniętego rekordu bez nowego kliknięcia.
		if ( ! ConsentState::forget( $email, array_map( 'intval', array_column( $records, 'id' ) ) ) ) {
			++$failed;
		}
		foreach ( $records as $row ) {
			if ( Repository::delete( (int) $row['id'] ) ) {
				++$removed;
			} else {
				++$failed;
			}
		}
		if ( ! $complete ) {
			++$failed; // Brak odczytu to nie "nie ma czego usuwać".
		}
		foreach ( $order_ids as $order_id ) {
			$order = wc_get_order( $order_id );
			$cleaned = $order ? self::clean_order( $order ) : 0;
			if ( $cleaned > 0 ) {
				++$removed;
			} elseif ( $cleaned < 0 ) {
				++$failed;
			}
		}
		Guard::forget_address( $email );

		// Pamięć rezygnacji zostaje, żeby sprzeciw nadal działał (D77): odcisk adresu i znacznik w zamówieniu.
		$messages = array();
		if ( $failed ) {
			$messages[] = __( 'Cart Helper could not delete some of the saved data because of a database error. Run the erasure again.', 'cart-helper' );
		}
		if ( Optouts::has( $email ) || Optouts::has_pay( $email ) ) {
			$messages[] = __( 'Cart Helper keeps a one-way fingerprint of this address so that the opt-out from reminders keeps working.', 'cart-helper' );
		}
		if ( PendingReminder::opted_out_orders( $email, 1 ) ) {
			$messages[] = __( 'Cart Helper keeps the marker of the opt-out from payment reminders in the order, so that the opt-out keeps working.', 'cart-helper' );
		}

		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => (bool) $messages,
			'messages'       => $messages,
			'done'           => true,
		);
	}
}
