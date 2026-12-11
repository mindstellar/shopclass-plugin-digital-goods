<?php
/*
 * This file is part of the Digital Goods plugin for Shopclass.
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * A download needs an account: core's checkout refuses a guest's cart that holds a listing with
 * files, and places it for a signed-in buyer. Runs core's real checkout on a scratch database; on
 * a core before guest orders it only says so.
 *
 * Needs core's scratch MySQL (see core's tests/lib/scratchdb.php). Usage:
 *   SHOPCLASS_CORE=/path/to/core php tests/integration/guest-checkout.php
 */

$core = rtrim(getenv('SHOPCLASS_CORE') ?: dirname(__DIR__, 3) . '/shopclass', '/');
require_once $core . '/tests/lib/boot.php';
require_once $core . '/tests/lib/harness.php';
require_once $core . '/tests/lib/api-admin-kit.php';

if (!interface_exists('mindstellar\\billing\\GuestGateway')) {
    harness_section('a guest cart with a download');
    check('skipped: this core has no guest orders', true);
    exit(harness_result());
}

require_once ABS_PATH . 'oc-includes/osclass/helpers/hDatabase.php';
spl_autoload_register(static function (string $class): void {
    $prefix = 'mindstellar\\digitalgoods\\';
    if (strncmp($class, $prefix, strlen($prefix)) === 0) {
        require __DIR__ . '/../../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

use mindstellar\billing\Buyer;
use mindstellar\billing\GoodsCheckout;
use mindstellar\digitalgoods\Cart;
use mindstellar\digitalgoods\Files;
use mindstellar\exception\InvalidException;
use mindstellar\listing\VariantStore;

$admin = api_admin_boot('osc_dg_guest_checkout');
scratchdb_pin_site_mode($admin, 'shop');

$locale = seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$cat = seed_category($admin, 'Goods', null, $locale);
$sue = seed_user($admin, 'sue', 'sue@example.test');
$tom = seed_user($admin, 'tom', 'tom@example.test');
foreach (array(
    'enabled_users'           => '1',
    'language'                => 'en_US',
    'currency'                => 'USD',
    'billing_currency'        => 'USD',
    'billing_enabled'         => '1',
    'billing_cod_enabled'     => '1',
    'billing_guest_checkout'  => '1',
) as $k => $v) {
    osc_set_preference($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();

Files::install();
$tee   = seed_item($admin, $cat, $sue, 'Tee', 10.0);
$guide = seed_item($admin, $cat, $sue, 'Guide', 10.0);
$teeV   = VariantStore::saveDefault($tee, array('i_stock' => 100));
$guideV = VariantStore::saveDefault($guide, array('i_stock' => 100));
Files::add(array(
    'fk_i_item_id' => $guide,
    's_name'       => 'Guide.pdf',
    's_token'      => str_repeat('a', 32),
    's_key'        => 'digital-goods/' . $guide . '/' . str_repeat('b', 32) . '.pdf',
    'dt_date'      => date('Y-m-d H:i:s'),
));

// As index.php wires it on a core with guest orders.
osc_add_hook('cart_checkout_before', array(Cart::class, 'onCheckout'));

$address  = array('name' => 'Gail Guest', 'phone' => '5550100', 'line1' => '1 Main St', 'line2' => '', 'city' => 'Austin', 'state' => 'TX', 'postcode' => '73301', 'country' => 'US');
$checkout = new GoodsCheckout();
$ip       = 0;
/** The error codes of a refused placement, by pointer and message; [] when it was placed. */
$refused = static function (callable $fn) use ($admin): array {
    $admin->query('DELETE FROM ' . DB_TABLE_PREFIX . 't_rate_counter');
    try {
        $fn();
    } catch (InvalidException $e) {
        return array_map(static fn (array $err): array => array($err['pointer'], $err['code'], $err['message']), $e->errors());
    }

    return array();
};
$guest = static function (array $lines) use ($checkout, $address, &$ip) {
    $ip++;

    return $checkout->placeGuest(Buyer::guest('gail@example.test', '', ''), '198.51.100.' . $ip, $lines, $address, 'standard', 'cod');
};

harness_section('a guest cart with a download');

pin('is refused with its message', array(array('/lines', 'account_needed', 'Sign in to buy downloads.')), $refused(static fn () => $guest(array(array('variant' => $guideV, 'qty' => 1)))));
pin('also with something else in it', array(array('/lines', 'account_needed', 'Sign in to buy downloads.')), $refused(static fn () => $guest(array(array('variant' => $teeV, 'qty' => 1), array('variant' => $guideV, 'qty' => 1)))));
pin('a guest cart with no download is placed', array(), $refused(static fn () => $guest(array(array('variant' => $teeV, 'qty' => 1)))));
pin('a signed-in buyer places the download', array(), $refused(static fn () => $checkout->place($tom, array(array('variant' => $guideV, 'qty' => 1)), $address, 'standard', 'cod')));

exit(harness_result());
