<?php
/**
 * Zapisany koszyk zamieniony na pozycje, które WooCommerce uzna dziś za możliwe do kupienia.
 *
 * Zapis w bazie ma tylko identyfikatory, ilości i wybrane warianty. Nazwy, ceny i dostępność
 * zawsze bierzemy z WooCommerce w chwili użycia (wiadomość, odtworzenie koszyka), po stronie serwera.
 *
 * @package CartHelper
 */

namespace CartHelper;

defined( 'ABSPATH' ) || exit;

final class CartLines {

	/**
	 * @param array[] $items Pozycje z Repository::get_cart_items().
	 * @return array[] Każda: product (WC_Product do wyświetlenia), product_id, variation_id, quantity, variation (atrybuty).
	 */
	public static function resolve( array $items ) {
		$lines = array();
		foreach ( $items as $item ) {
			$line = self::resolve_item( $item );
			if ( null !== $line ) {
				$lines[] = $line;
			}
		}
		return $lines;
	}

	/**
	 * @return array|null Pozycja albo null, gdy produkt zniknął, nie jest opublikowany, nie da się go kupić lub go nie ma.
	 */
	private static function resolve_item( $item ) {
		if ( ! is_array( $item ) || ! function_exists( 'wc_get_product' ) ) {
			return null;
		}
		$product_id   = isset( $item['product_id'] ) ? absint( $item['product_id'] ) : 0;
		$variation_id = isset( $item['variation_id'] ) ? absint( $item['variation_id'] ) : 0;
		$quantity     = isset( $item['quantity'] ) ? max( 1, absint( $item['quantity'] ) ) : 1;
		$stored_attrs = isset( $item['variation'] ) && is_array( $item['variation'] ) ? $item['variation'] : array();
		if ( ! $product_id ) {
			return null;
		}

		$parent = wc_get_product( $product_id );
		if ( ! $parent || 'publish' !== $parent->get_status() ) {
			return null;
		}

		$attrs   = array();
		$display = $parent;
		if ( $variation_id ) {
			$variation = wc_get_product( $variation_id );
			if ( ! $variation || ! $variation instanceof \WC_Product_Variation || (int) $variation->get_parent_id() !== $product_id || 'publish' !== $variation->get_status() ) {
				return null;
			}
			$attrs = $variation->get_variation_attributes();
			foreach ( $attrs as $name => $value ) {
				if ( '' === $value && isset( $stored_attrs[ $name ] ) ) {
					$attrs[ $name ] = (string) $stored_attrs[ $name ]; // Atrybut "dowolny" w wariancie: bierzemy wybór klienta.
				}
			}
			$display = $variation;
		} elseif ( $parent->is_type( 'variable' ) ) {
			return null; // Produkt z wariantami bez wybranego wariantu nie jest kompletną pozycją.
		}

		if ( ! $display->is_purchasable() || ! $display->is_in_stock() || '' === (string) $display->get_price() ) {
			return null;
		}
		if ( $display->is_sold_individually() ) {
			$quantity = 1;
		} elseif ( $display->managing_stock() && ! $display->backorders_allowed() ) {
			$stock = $display->get_stock_quantity();
			if ( null !== $stock && (int) $stock < $quantity ) {
				$quantity = (int) $stock;
			}
		}
		if ( $quantity < 1 ) {
			return null;
		}

		return array(
			'product'      => $display,
			'product_id'   => $product_id,
			'variation_id' => $variation_id,
			'quantity'     => $quantity,
			'variation'    => $attrs,
		);
	}
}
