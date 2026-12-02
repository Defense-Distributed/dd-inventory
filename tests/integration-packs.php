<?php
/**
 * Integration test for DDI_Packs against a real WordPress + WooCommerce.
 * Run inside a disposable install with both plugins active:
 *   wp eval-file wp-content/plugins/dd-inventory/tests/integration-packs.php
 * Creates its own product and orders and deletes them at the end.
 */
$ok = 0; $bad = 0;
$check = function ($cond, $msg) use (&$ok, &$bad) { if ($cond) { $ok++; echo "  ok   $msg\n"; } else { $bad++; echo "  FAIL $msg\n"; } };
update_option('woocommerce_manage_stock', 'yes');
include_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';
// Leftovers from an interrupted run.
foreach (array('PT-LOWER', 'PT-LOWER-1', 'PT-LOWER-3', 'PT-LOWER-5') as $sku) { $id = wc_get_product_id_by_sku($sku); if ($id && ($x = wc_get_product($id))) $x->delete(true); }

// A raw lower sold as 1, 3 Pack, 5 Pack; stock on the parent only.
$attr = new WC_Product_Attribute(); $attr->set_name('Quantity'); $attr->set_options(array('1', '3 Pack', '5 Pack')); $attr->set_variation(true); $attr->set_visible(true);
$parent = new WC_Product_Variable(); $parent->set_name('Pack Test Lower'); $parent->set_sku('PT-LOWER'); $parent->set_attributes(array($attr));
$parent->set_manage_stock(true); $parent->set_stock_quantity(8); $parent->set_backorders('no'); $parent->save();
$ids = array();
foreach (array('1' => array(59.99, 0), '3 Pack' => array(159.99, 3), '5 Pack' => array(249.99, 5)) as $opt => $cfg) {
    $v = new WC_Product_Variation(); $v->set_parent_id($parent->get_id()); $v->set_attributes(array('quantity' => $opt));
    $v->set_regular_price($cfg[0]); $v->set_manage_stock(false); $v->set_sku('PT-LOWER-' . ($cfg[1] ?: 1));
    if ($cfg[1]) $v->update_meta_data('_ddi_pack_units', $cfg[1]);
    $v->save(); $ids[$cfg[1] ?: 1] = $v->get_id();
}
WC_Product_Variable::sync($parent->get_id());
$P = $parent->get_id();
$v = function ($n) use ($ids) { return wc_get_product($ids[$n]); };
$stock = function () use ($P) { return (int) wc_get_product($P)->get_stock_quantity(); };
$set = function ($n) use ($P) { wc_update_product_stock($P, $n, 'set'); };

echo "Availability, parent stock 8\n";
$check($v(1)->get_stock_quantity() === 8, 'single shows 8');
$check($v(3)->get_stock_quantity() === 2 && $v(3)->is_in_stock(), '3-pack shows 2, in stock');
$check($v(5)->get_stock_quantity() === 1 && $v(5)->is_in_stock(), '5-pack shows 1, in stock');
$check($v(5)->get_max_purchase_quantity() === 1, '5-pack max purchase 1');
$set(4);
echo "Availability, parent stock 4\n";
$check(!$v(5)->is_in_stock(), '5-pack out of stock');
$check($v(3)->get_stock_quantity() === 1 && $v(3)->is_in_stock(), '3-pack shows 1, in stock');
$check($v(1)->is_in_stock() && $v(1)->get_stock_quantity() === 4, 'single unaffected (4)');
$set(8);

echo "Order: 1 x 3-pack + 1 single\n";
$o = wc_create_order(); $o->add_product($v(3), 1); $o->add_product($v(1), 1); $o->calculate_totals(); $o->set_status('processing'); $o->save();
// As checkout does: wc_maybe_reduce_stock_levels() reduces and flags the order, which cancellation checks.
wc_maybe_reduce_stock_levels($o->get_id());
$check($stock() === 4, 'parent 8 -> 4 (3 + 1), got ' . $stock());
$o = wc_get_order($o->get_id()); $pi = null; foreach ($o->get_items() as $id => $it) if ($it->get_variation_id() == $ids[3]) $pi = $id;
$check((int) $o->get_item($pi)->get_meta('_reduced_stock') === 3, 'pack line _reduced_stock = 3');
echo "Cancel restores\n";
$o->update_status('cancelled');
$check($stock() === 8, 'cancel: parent back to 8, got ' . $stock());

echo "Refund 1 pack restocks 3\n";
$o = wc_get_order($o->get_id()); $o->set_status('processing'); $o->save(); wc_maybe_reduce_stock_levels($o->get_id());
$check($stock() === 4, 'reduced again to 4, got ' . $stock());
$o = wc_get_order($o->get_id());
$r = wc_create_refund(array('order_id' => $o->get_id(), 'amount' => 0, 'line_items' => array($pi => array('qty' => 1, 'refund_total' => 0)), 'restock_items' => true));
$check(!is_wp_error($r), 'refund created' . (is_wp_error($r) ? ': ' . $r->get_error_message() : ''));
$check($stock() === 7, 'refund: parent 4 -> 7, got ' . $stock());
$it = wc_get_order($o->get_id())->get_item($pi);
$check((int) $it->get_meta('_reduced_stock') === 0 && (int) $it->get_meta('_restock_refunded_items') === 3, 'pack line meta in units: reduced 0, restocked 3');
$o->update_status('cancelled');
$check($stock() === 8, 'cancel after refund returns only the single, got ' . $stock());

echo "Refund of a single line is untouched\n";
$o3 = wc_create_order(); $o3->add_product($v(1), 2); $o3->save(); wc_reduce_stock_levels($o3->get_id());
$o3 = wc_get_order($o3->get_id()); $si = array_key_first($o3->get_items());
wc_create_refund(array('order_id' => $o3->get_id(), 'amount' => 0, 'line_items' => array($si => array('qty' => 1, 'refund_total' => 0)), 'restock_items' => true));
$check($stock() === 7, 'single refund restocks 1 (8 - 2 + 1 = 7), got ' . $stock());
$set(8);

echo "Admin edit of a pack line\n";
$o2 = wc_create_order(); $o2->add_product($v(5), 1); $o2->save(); wc_reduce_stock_levels($o2->get_id());
$check($stock() === 3, '5-pack order 8 -> 3, got ' . $stock());
$it2 = array_values(wc_get_order($o2->get_id())->get_items())[0];
$it2->set_quantity(2); $it2->save(); wc_maybe_adjust_line_item_product_stock($it2, 2);
$check($stock() === -2, 'quantity 1 -> 2 takes 5 more (3 -> -2), got ' . $stock());
wc_maybe_adjust_line_item_product_stock(wc_get_order($o2->get_id())->get_item($it2->get_id()), 0);
$check($stock() === 8, 'removing the line returns all 10, got ' . $stock());
$check(apply_filters('woocommerce_order_item_quantity', 2, $o2, $it2) === 10, 'reservation of 2 x 5-pack counts 10');

echo "Classic cart, parent stock 8\n";
$set(8);
wc_load_cart(); WC()->session->set_customer_session_cookie(true);
WC()->cart->empty_cart();
WC()->cart->add_to_cart($P, 2, $ids[3], array('attribute_quantity' => '3 Pack'));
WC()->cart->add_to_cart($P, 2, $ids[1], array('attribute_quantity' => '1'));
$check(WC()->cart->check_cart_item_stock() === true, '2 x 3-pack + 2 singles = 8 fits');
WC()->cart->empty_cart();
WC()->cart->add_to_cart($P, 2, $ids[3], array('attribute_quantity' => '3 Pack'));
WC()->cart->add_to_cart($P, 3, $ids[1], array('attribute_quantity' => '1'));
$check(is_wp_error(WC()->cart->check_cart_item_stock()), '2 x 3-pack + 3 singles = 9 refused');
$key = null; foreach (WC()->cart->get_cart() as $k => $c) if ($c['variation_id'] == $ids[1]) $key = $k;
$line = WC()->cart->get_cart()[$key]; $line['key'] = $key;
$lim = apply_filters('woocommerce_store_api_product_quantity_limit', 9999, $v(1), $line);
$check($lim == 2, 'Store API limit for singles beside 2 x 3-pack is 2, got ' . $lim);
$threw = false; try { do_action('woocommerce_store_api_validate_cart_item', $v(1), $line); } catch (Exception $e) { $threw = true; }
$check($threw, 'Store API cart validation refuses 9 units on 8');
WC()->cart->empty_cart();
$added = WC()->cart->add_to_cart($P, 2, $ids[5], array('attribute_quantity' => '5 Pack'));
$check($added === false, 'adding 2 x 5-pack on 8 is refused at add to cart');
WC()->cart->empty_cart();

echo "Non-pack variation with stray meta but own stock is not a pack\n";
$x = $v(3); $x->set_manage_stock(true); $x->set_stock_quantity(10); $x->save();
$check(DDI_Packs::units(wc_get_product($ids[3])) === 1 && wc_get_product($ids[3])->get_stock_quantity() === 10, 'own-stock variation ignores pack size');

foreach (array($o->get_id(), $o2->get_id(), $o3->get_id()) as $oid) { $x = wc_get_order($oid); foreach ($x->get_refunds() as $rf) $rf->delete(true); $x->delete(true); }
wc_get_product($P)->delete(true);
echo "passed $ok, failed $bad\n";
