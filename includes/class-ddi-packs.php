<?php
/**
 * Packs: a variation that sells N units of its parent's stock.
 *
 * A pack has no stock of its own. It is a variation whose stock is managed by
 * the parent product (Manage stock off on the variation, on on the parent),
 * with a pack size in "_ddi_pack_units". The inventory system sets the pack
 * size; this class makes WooCommerce honour it everywhere stock is read or
 * moved:
 *
 * - Availability: a pack shows floor(parent stock / units) and is out of stock
 *   when fewer than `units` remain.
 * - Orders: stock reduction and checkout reservations take quantity x units
 *   from the parent, so "_reduced_stock" on a pack line is in parent units and
 *   cancellation restores exactly that.
 * - Cart and checkout (classic and Store API): every line drawing on the same
 *   parent is counted in parent units against the parent's stock.
 * - Refund restocks and admin line edits on pack lines are done here in parent
 *   units, because core counts them in line quantity.
 *
 * @package DD_Inventory
 */

defined('ABSPATH') || exit;

class DDI_Packs {

    const META = '_ddi_pack_units';

    private static $instance = null;

    public static function instance() {
        if (is_null(self::$instance)) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        // Availability.
        add_filter('woocommerce_product_variation_get_stock_quantity', array($this, 'filter_stock_quantity'), 10, 2);
        add_filter('woocommerce_product_is_in_stock', array($this, 'filter_is_in_stock'), 10, 2);

        // Stock taken by orders and held by pending checkouts.
        add_filter('woocommerce_order_item_quantity', array($this, 'filter_order_item_quantity'), 10, 3);

        // Cart and checkout checks.
        add_filter('woocommerce_cart_item_required_stock_is_not_enough', array($this, 'filter_cart_stock_not_enough'), 10, 3);
        add_filter('woocommerce_store_api_product_quantity_limit', array($this, 'filter_store_api_limit'), 10, 3);
        add_action('woocommerce_store_api_validate_cart_item', array($this, 'validate_store_api_cart_item'), 10, 2);
        add_filter('woocommerce_pay_order_product_has_enough_stock', array($this, 'filter_pay_order_has_enough_stock'), 10, 3);

        // Stock returned or adjusted after the order.
        add_filter('woocommerce_can_restock_refunded_items', array($this, 'restock_refunded_items'), 10, 3);
        add_filter('woocommerce_prevent_adjust_line_item_product_stock', array($this, 'adjust_line_item_stock'), 10, 3);

        // Admin: show the pack size on the variation.
        add_action('woocommerce_variation_options_inventory', array($this, 'render_variation_notice'), 10, 3);
    }

    /**
     * Parent units one of this product uses: the pack size for a pack, else 1.
     * Only a variation whose stock is managed by its parent can be a pack.
     *
     * @param WC_Product|false|null $product
     */
    public static function units($product) {
        if (!$product instanceof WC_Product_Variation) {
            return 1;
        }
        $units = (int) $product->get_meta(self::META, true);
        if ($units < 2) {
            return 1;
        }
        if ((int) $product->get_stock_managed_by_id() === (int) $product->get_id()) {
            return 1;
        }
        return $units;
    }

    // ------------------------------------------------------------------
    // Availability
    // ------------------------------------------------------------------

    /** A pack's stock is whole packs of its parent's stock. */
    public function filter_stock_quantity($quantity, $product) {
        $units = self::units($product);
        if ($units < 2 || $quantity === null || $quantity === '') {
            return $quantity;
        }
        return (int) floor((float) $quantity / $units);
    }

    /** Out of stock when fewer than one full pack remains, unless backorders are allowed. */
    public function filter_is_in_stock($in_stock, $product) {
        if (!$in_stock || self::units($product) < 2) {
            return $in_stock;
        }
        if (!$product->managing_stock() || $product->backorders_allowed()) {
            return $in_stock;
        }
        return (int) $product->get_stock_quantity() >= 1;
    }

    // ------------------------------------------------------------------
    // Orders
    // ------------------------------------------------------------------

    /** Used by stock reduction and checkout reservations: a pack line takes quantity x units. */
    public function filter_order_item_quantity($quantity, $order, $item) {
        if (!is_object($item) || !is_callable(array($item, 'get_product'))) {
            return $quantity;
        }
        $units = self::units($item->get_product());
        return $units < 2 ? $quantity : $quantity * $units;
    }

    // ------------------------------------------------------------------
    // Cart and checkout
    // ------------------------------------------------------------------

    /** Parent stock as stored, for the product that manages `$product`'s stock. */
    private static function base_stock($product) {
        $base = wc_get_product($product->get_stock_managed_by_id());
        return $base ? (float) $base->get_stock_quantity() : 0.0;
    }

    /** Cart lines drawing on one stock owner, in parent units, optionally leaving one line out. */
    private static function cart_base_units($managed_by_id, $exclude_key = null) {
        if (!function_exists('WC') || !WC()->cart) {
            return 0;
        }
        $total = 0;
        foreach (WC()->cart->get_cart() as $key => $values) {
            $line = $values['data'] ?? null;
            if ($key === $exclude_key || !$line || (int) $line->get_stock_managed_by_id() !== (int) $managed_by_id) {
                continue;
            }
            $total += (float) $values['quantity'] * self::units($line);
        }
        return $total;
    }

    /** Whether any cart line drawing on this stock owner is a pack. */
    private static function cart_has_pack($managed_by_id) {
        if (!function_exists('WC') || !WC()->cart) {
            return false;
        }
        foreach (WC()->cart->get_cart() as $values) {
            $line = $values['data'] ?? null;
            if ($line && (int) $line->get_stock_managed_by_id() === (int) $managed_by_id && self::units($line) > 1) {
                return true;
            }
        }
        return false;
    }

    private static function limited_stock($product) {
        return $product->managing_stock() && !$product->backorders_allowed();
    }

    /** Classic cart and checkout: count every line on this parent in parent units. */
    public function filter_cart_stock_not_enough($not_enough, $product, $values) {
        $managed_by_id = $product->get_stock_managed_by_id();
        if (!self::limited_stock($product) || !self::cart_has_pack($managed_by_id)) {
            return $not_enough;
        }
        $session  = WC()->session;
        $order_id = $session && isset($session->order_awaiting_payment)
            ? absint($session->order_awaiting_payment)
            : ($session ? absint($session->get('store_api_draft_order', 0)) : 0);
        $held = wc_get_held_stock_quantity($product, $order_id);
        return self::base_stock($product) < $held + self::cart_base_units($managed_by_id);
    }

    /** Store API stock left for checkouts other than this session's draft order, in parent units. */
    private static function store_api_available($product) {
        $draft = (function_exists('WC') && WC()->session) ? absint(WC()->session->get('store_api_draft_order', 0)) : 0;
        $reserved = 0;
        if (class_exists('\Automattic\WooCommerce\Checkout\Helpers\ReserveStock')) {
            $reserved = (new \Automattic\WooCommerce\Checkout\Helpers\ReserveStock())->get_reserved_stock($product, $draft);
        }
        return self::base_stock($product) - $reserved;
    }

    /** Store API quantity selector: what is left after the other lines on this parent, in this line's units. */
    public function filter_store_api_limit($limit, $product, $cart_item) {
        $units         = self::units($product);
        $managed_by_id = $product->get_stock_managed_by_id();
        if (!self::limited_stock($product) || ($units < 2 && !self::cart_has_pack($managed_by_id))) {
            return $limit;
        }
        $key       = is_array($cart_item) ? ($cart_item['key'] ?? null) : null;
        $remaining = self::store_api_available($product) - self::cart_base_units($managed_by_id, $key);
        $fits      = max(0, (int) floor($remaining / $units));
        return min((float) $limit, $fits);
    }

    /** Store API cart and checkout: refuse when the lines on this parent need more than it has. */
    public function validate_store_api_cart_item($product, $cart_item) {
        $managed_by_id = $product->get_stock_managed_by_id();
        if (!self::limited_stock($product) || !self::cart_has_pack($managed_by_id)) {
            return;
        }
        if (self::store_api_available($product) >= self::cart_base_units($managed_by_id)) {
            return;
        }
        $message = sprintf(
            /* translators: %s: product name */
            __('There is not enough "%s" in stock for the packs and quantities in your cart. Please reduce the quantity and try again.', 'dd-inventory'),
            $product->get_name()
        );
        if (class_exists('\Automattic\WooCommerce\StoreApi\Exceptions\RouteException')) {
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('woocommerce_rest_product_partially_out_of_stock', $message, 400);
        }
        throw new Exception($message);
    }

    /** Paying for an existing order: the order's lines on this parent, in parent units. */
    public function filter_pay_order_has_enough_stock($has_enough, $product, $order) {
        $managed_by_id = $product->get_stock_managed_by_id();
        $needed        = 0;
        $has_pack      = false;
        foreach ($order->get_items() as $item) {
            $line = is_callable(array($item, 'get_product')) ? $item->get_product() : null;
            if (!$line || (int) $line->get_stock_managed_by_id() !== (int) $managed_by_id) {
                continue;
            }
            $units     = self::units($line);
            $has_pack  = $has_pack || $units > 1;
            $needed   += (float) $item->get_quantity() * $units;
        }
        if (!$has_pack) {
            return $has_enough;
        }
        return self::base_stock($product) >= wc_get_held_stock_quantity($product, $order->get_id()) + $needed;
    }

    // ------------------------------------------------------------------
    // Refunds and admin line edits
    // ------------------------------------------------------------------

    /**
     * Restock a refund in parent units when it includes a pack line. Same steps
     * as wc_restock_refunded_items(), with each line's quantity times its units;
     * returning false stops core from restocking the lines a second time.
     */
    public function restock_refunded_items($can_restock, $order, $refunded_line_items) {
        if (!$can_restock || !is_array($refunded_line_items)) {
            return $can_restock;
        }
        $items    = $order->get_items();
        $has_pack = false;
        foreach ($items as $item_id => $item) {
            if (isset($refunded_line_items[$item_id]) && self::units($item->get_product()) > 1) {
                $has_pack = true;
                break;
            }
        }
        if (!$has_pack) {
            return $can_restock;
        }

        foreach ($items as $item_id => $item) {
            if (!isset($refunded_line_items[$item_id], $refunded_line_items[$item_id]['qty'])) {
                continue;
            }
            $product      = $item->get_product();
            $reduced      = $item->get_meta('_reduced_stock', true);
            $restocked    = (int) $item->get_meta('_restock_refunded_items', true);
            $qty          = $refunded_line_items[$item_id]['qty'];
            if (!$reduced || !$qty || !$product || !$product->managing_stock()) {
                continue;
            }
            $qty       = $qty * self::units($product);
            $base      = wc_get_product($product->get_stock_managed_by_id());
            $old_stock = $base ? $base->get_stock_quantity() : null;
            $new_stock = wc_update_product_stock($product, $qty, 'increase');

            $item->update_meta_data('_reduced_stock', $reduced - $qty);
            $item->update_meta_data('_restock_refunded_items', $qty + $restocked);

            /* translators: 1: product ID 2: old stock level 3: new stock level */
            $note = sprintf(__('Item #%1$s stock increased from %2$s to %3$s.', 'woocommerce'), $product->get_id(), $old_stock, $new_stock);
            $note = apply_filters('woocommerce_refund_restock_note', $note, $old_stock, $new_stock, $order, $product);
            $order->add_order_note($note);
            $item->save();

            do_action('woocommerce_restock_refunded_item', $product->get_id(), $old_stock, $new_stock, $order, $product);
        }
        return false;
    }

    /**
     * Admin edits to a pack line's quantity: same steps as
     * wc_maybe_adjust_line_item_product_stock(), in parent units. Returning
     * true stops core from adjusting the line in pack counts.
     */
    public function adjust_line_item_stock($prevent, $item, $item_quantity) {
        if ($prevent || !is_object($item) || 'line_item' !== $item->get_type()) {
            return $prevent;
        }
        $product = $item->get_product();
        $units   = self::units($product);
        if ($units < 2 || !$product->managing_stock()) {
            return $prevent;
        }

        $quantity  = wc_stock_amount($item_quantity >= 0 ? $item_quantity : $item->get_quantity()) * $units;
        $reduced   = wc_stock_amount($item->get_meta('_reduced_stock', true));
        $restocked = wc_stock_amount($item->get_meta('_restock_refunded_items', true));
        $diff      = 0 === $quantity ? -$reduced : $quantity - $restocked - $reduced;
        if (0 == $diff) {
            return true;
        }

        $new_stock = $diff < 0
            ? wc_update_product_stock($product, -$diff, 'increase')
            : wc_update_product_stock($product, $diff, 'decrease');
        if (is_wp_error($new_stock)) {
            return true;
        }

        $item->update_meta_data('_reduced_stock', $quantity - $restocked);
        $item->save();

        $order = $item->get_order();
        if ($order) {
            if ($quantity > 0) {
                $store = WC_Data_Store::load('order');
                if (!$store->get_stock_reduced($order->get_id())) {
                    $store->set_stock_reduced($order->get_id(), true);
                }
            }
            $order->add_order_note(sprintf(
                /* translators: 1: item name 2: units per pack 3: old stock 4: new stock */
                __('Adjusted stock for pack %1$s (%2$s units each): %3$s to %4$s.', 'dd-inventory'),
                $product->get_name(),
                $units,
                $new_stock + $diff,
                $new_stock
            ));
        }
        return true;
    }

    // ------------------------------------------------------------------
    // Admin
    // ------------------------------------------------------------------

    public function render_variation_notice($loop, $variation_data, $variation) {
        $product = wc_get_product($variation);
        $units   = (int) ($product ? $product->get_meta(self::META, true) : 0);
        if ($units < 2) {
            return;
        }
        if (self::units($product) < 2) {
            $text = sprintf(
                /* translators: %d: units per pack */
                __('Pack of %d: inactive. A pack needs Manage stock off on this variation and on for the parent product.', 'dd-inventory'),
                $units
            );
        } else {
            $text = sprintf(
                /* translators: %d: units per pack */
                __('Pack of %d: each sale takes %d units of the parent product\'s stock. Set by DD Inventory.', 'dd-inventory'),
                $units,
                $units
            );
        }
        echo '<p class="form-row form-row-full ddi-pack-notice"><em>' . esc_html($text) . '</em></p>';
    }
}
