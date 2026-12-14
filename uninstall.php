<?php
/**
 * Odinstalowanie wtyczki.
 *
 * Domyślnie NICZEGO nie kasuje. Dane znikają tylko wtedy, gdy w ustawieniach wtyczki zaznaczono
 * "Usuń wszystkie dane wtyczki przy jej odinstalowaniu" (klucz `delete_data` w opcji `cart_helper_settings`).
 * Plik nie ładuje klas wtyczki: wtyczka w tym momencie nie jest wczytana.
 *
 * @package CartHelper
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Czyści dane wtyczki w bieżącej witrynie (w multisite wołane dla każdej witryny osobno).
 */
function cart_helper_uninstall_site() {
	global $wpdb;

	$settings = get_option( 'cart_helper_settings', array() );
	if ( ! is_array( $settings ) || empty( $settings['delete_data'] ) ) {
		return; // Brak świadomego wyboru: zostawiamy wszystko.
	}

	// Zaplanowane zadania (Action Scheduler jest dostępny, gdy działa WooCommerce).
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		foreach ( array( 'cart_helper_daily_cleanup', 'cart_helper_cleanup_continue','cart_helper_abandonment_sweep', 'cart_helper_check_checkout', 'cart_helper_send_cart_message', 'cart_helper_send_pending_message', 'cart_helper_send_email', 'cart_helper_send_pending', 'cart_helper_drop_without_consent', 'cart_helper_retry_queue', 'cart_helper_order_cleanup', 'cart_helper_withdraw_retry', 'cart_helper_optout_retry' ) as $hook ) {
			as_unschedule_all_actions( $hook );
		}
	}

	// Tabele wtyczki.
	foreach ( array( 'checkouts', 'events', 'messages', 'optouts' ) as $name ) {
		$table = $wpdb->prefix . 'cart_helper_' . $name;
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- nazwa tabeli złożona ze stałych.
	}

	// Znacznik rezygnacji z przypomnień zapisany w zamówieniach (HPOS i tradycyjnie).
	$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_cart_helper_optout' ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- jednorazowe sprzątanie przy odinstalowaniu.
	$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_cart_helper_optout_to' ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- jednorazowe sprzątanie przy odinstalowaniu.
	$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_cart_helper_pay_proof' ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- jednorazowe sprzątanie przy odinstalowaniu.
	$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_cart_helper_pay_to' ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- jednorazowe sprzątanie przy odinstalowaniu.
	$orders_meta = $wpdb->prefix . 'wc_orders_meta';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $orders_meta ) ) ) === $orders_meta ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $orders_meta, array( 'meta_key' => '_cart_helper_optout' ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- jednorazowe sprzątanie przy odinstalowaniu.
		$wpdb->delete( $orders_meta, array( 'meta_key' => '_cart_helper_optout_to' ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- jednorazowe sprzątanie przy odinstalowaniu.
		$wpdb->delete( $orders_meta, array( 'meta_key' => '_cart_helper_pay_proof' ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- jednorazowe sprzątanie przy odinstalowaniu.
		$wpdb->delete( $orders_meta, array( 'meta_key' => '_cart_helper_pay_to' ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- jednorazowe sprzątanie przy odinstalowaniu.
	}

	// Wartość pola zgody z Checkout Blocks: WooCommerce trzyma ją w zamówieniu i u klienta z kontem.
	$consent_meta = '_wc_other/cart-helper/consent';
	$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => $consent_meta ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- jednorazowe sprzątanie przy odinstalowaniu.
	$wpdb->delete( $wpdb->usermeta, array( 'meta_key' => $consent_meta ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- jednorazowe sprzątanie przy odinstalowaniu.
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $orders_meta ) ) ) === $orders_meta ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $orders_meta, array( 'meta_key' => $consent_meta ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- jednorazowe sprzątanie przy odinstalowaniu.
	}

	// Opcje wtyczki.
	foreach ( array( 'cart_helper_settings', 'cart_helper_email_texts', 'cart_helper_db_version', 'cart_helper_home_hash', 'cart_helper_send_window', 'cart_helper_limit_alert', 'cart_helper_capture_window', 'cart_helper_capture_alert', 'cart_helper_env_accepted', 'cart_helper_error_log', 'cart_helper_optout_key', 'cart_helper_consent_texts', 'cart_helper_requeue_after' ) as $option ) {
		delete_option( $option );
	}

	delete_transient( 'cart_helper_upgrade_wait' );

	// Opcje z numerem albo odciskiem w nazwie: rezygnacje z linku, blokady wysyłki, niedokończone usuwanie, stany zgody.
	foreach ( array( 'cart_helper_left_', 'cart_helper_hold_', 'cart_helper_keyhold_', 'cart_helper_cleanup_order_', 'cart_helper_cs_', 'cart_helper_cb_', 'cart_helper_probe' ) as $prefix ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	// Liczniki limitu zapytań (transienty zapisane w bazie; przy trwałym cache wygasają same).
	$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->esc_like( '_transient_cart_helper_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_cart_helper_' ) . '%'
		)
	);
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $cart_helper_blog_id ) {
		switch_to_blog( $cart_helper_blog_id );
		cart_helper_uninstall_site();
		restore_current_blog();
	}
} else {
	cart_helper_uninstall_site();
}
