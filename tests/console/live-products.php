<?php
/**
 * Live products only (1.4.2) against a real Craft install: the published CSV
 * and XML leave out a product scheduled for later, one past its expiry date
 * and one disabled for the site, and keep the live ones. In Commerce the first
 * two are still enabled (status `pending` and `expired`), so a check of
 * `enabled` alone put the name and price of an unreleased product in the
 * public list.
 *
 * Usage, from a Craft install with Omnibus and at least four live products:
 *   php tests/console/live-products.php <craft-root> [--src=<plugin src dir>]
 * The dates of the first listed products are changed in one database
 * transaction that is rolled back. Files go to a temporary directory that is
 * removed afterwards. Exit code 0 = all PASS.
 */

$args = array_slice($argv, 1);
$src = null;
foreach ($args as $i => $arg) {
    if (str_starts_with($arg, '--src=')) {
        $src = realpath(substr($arg, 6)) ?: null;
        unset($args[$i]);
    }
}
$root = array_values($args)[0] ?? null;
if (!$root) {
    fwrite(STDERR, "usage: php tests/console/live-products.php <craft-root> [--src=<dir>]\n");
    exit(2);
}
chdir($root);
require $root . '/bootstrap.php';
if ($src !== null) {
    spl_autoload_register(function(string $class) use ($src) {
        $prefix = 'wmd\\craftproductpricehistory\\';
        if (str_starts_with($class, $prefix) && is_file($file = $src . '/' . strtr(substr($class, strlen($prefix)), '\\', '/') . '.php')) {
            require $file;
        }
    }, true, true);
}
/** @var craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\commerce\db\Table as CommerceTable;
use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\Db;
use wmd\craftproductpricehistory\models\Settings;
use wmd\craftproductpricehistory\ProductHistory;
use wmd\craftproductpricehistory\services\PriceListService;

$fail = 0;
$check = function(bool $ok, string $what) use (&$fail) {
    echo ($ok ? 'PASS' : 'FAIL') . "  $what\n";
    $fail += $ok ? 0 : 1;
};

$plugin = ProductHistory::$plugin;
if ($src !== null) {
    // Templates too (the install's plugins.php points the base path at vendor).
    $plugin->setBasePath($src);
    $file = (new ReflectionClass(PriceListService::class))->getFileName();
    $check(str_starts_with($file, $src), "plugin classes load from --src ($file)");
}

$dir = sys_get_temp_dir() . '/omnibus-live-' . bin2hex(random_bytes(4));
register_shutdown_function(function() use ($dir) {
    array_map('unlink', glob("$dir/*") ?: []);
    @rmdir($dir);
});
$plugin->getSettings()->priceListPath = $dir;
if (property_exists(Settings::class, 'priceListSource')) {
    $plugin->getSettings()->priceListSource = Settings::SOURCE_COMMERCE;
}

// The codes in the web shop's files of one publish().
$publish = function() use ($plugin): array {
    $file = $plugin->getPriceList()->publish()['files'][0];
    $lines = array_filter(explode("\n", substr(file_get_contents($file['csv']), 3)));
    $csv = array_map(fn($l) => str_getcsv($l, $plugin->getSettings()->csvDelimiter, '"', ''), $lines);
    $column = array_search('sifra', array_shift($csv), true);
    $xml = [];
    foreach (simplexml_load_file($file['xml'])->proizvod as $item) {
        $xml[] = (string)$item->sifra;
    }
    return ['csv' => array_column($csv, $column), 'xml' => $xml];
};
// Which product each listed code belongs to: [product ID => [codes]].
$byProduct = function(array $codes): array {
    $products = [];
    foreach (Variant::find()->sku(array_map(Db::escapeParam(...), $codes))->status(null)->forCustomer(false)->all() as $variant) {
        $products[$variant->getOwnerId()][] = (string)$variant->sku;
    }
    return $products;
};
$product = fn(int $id): Product => Product::find()->id($id)->status(null)->one();

$db = Craft::$app->getDb();
$siteId = Craft::$app->getSites()->getCurrentSite()->id;
$transaction = $db->beginTransaction();

try {
    $before = $publish();
    $listed = $byProduct($before['csv']);
    $live = array_filter($listed, fn(int $id) => $product($id)->getStatus() === Product::STATUS_LIVE, ARRAY_FILTER_USE_KEY);
    if (count($live) < 4) {
        fwrite(STDERR, "fewer than four live products in the list\n");
        exit(2);
    }
    $notLive = count($listed) - count($live);
    $check($notLive === 0, "every listed product is live ($notLive of " . count($listed) . ' are not)');

    [$scheduled, $expired, $disabled, $kept] = array_slice(array_keys($live), 0, 4);
    $db->createCommand()->update(CommerceTable::PRODUCTS, ['postDate' => Db::prepareDateForDb(new DateTime('+30 days')), 'expiryDate' => null], ['id' => $scheduled])->execute();
    $db->createCommand()->update(CommerceTable::PRODUCTS, ['postDate' => Db::prepareDateForDb(new DateTime('-30 days')), 'expiryDate' => Db::prepareDateForDb(new DateTime('-1 day'))], ['id' => $expired])->execute();
    $db->createCommand()->update(Table::ELEMENTS_SITES, ['enabled' => false], ['elementId' => $disabled, 'siteId' => $siteId])->execute();

    $check($product($scheduled)->enabled && $product($scheduled)->getStatus() === Product::STATUS_PENDING, 'control: the scheduled product is enabled, with status pending');
    $check($product($expired)->enabled && $product($expired)->getStatus() === Product::STATUS_EXPIRED, 'control: the expired product is enabled, with status expired');
    $check($product($disabled)->enabled && $product($disabled)->getStatus() === Product::STATUS_DISABLED, 'control: the third product is enabled, but not for the site');

    $after = $publish();
    foreach (['csv', 'xml'] as $format) {
        $has = fn(int $id) => count(array_intersect($live[$id], $after[$format]));
        $check($has($scheduled) === 0, "$format: the scheduled product is not listed ({$has($scheduled)} row(s))");
        $check($has($expired) === 0, "$format: the expired product is not listed ({$has($expired)} row(s))");
        $check($has($disabled) === 0, "$format: the product disabled for the site is not listed ({$has($disabled)} row(s))");
        $check($has($kept) === count($live[$kept]), "$format: a live product stays ({$has($kept)} of " . count($live[$kept]) . ' row(s))');
        $gone = array_merge($live[$scheduled], $live[$expired], $live[$disabled]);
        $check(array_values(array_diff($before[$format], $gone)) === $after[$format], "$format: every other row stays (" . count($before[$format]) . ' rows before, ' . count($after[$format]) . ' after)');
    }
} finally {
    $transaction->rollBack();
}

$check((new Query())->from(Table::ELEMENTS_SITES)->where(['elementId' => $disabled, 'siteId' => $siteId, 'enabled' => true])->exists()
    && $product($scheduled)->getStatus() === Product::STATUS_LIVE && $product($expired)->getStatus() === Product::STATUS_LIVE, 'rolled back: the three products are live again');

echo ($fail ? "$fail FAIL" : 'all PASS') . "\n";
exit($fail ? 1 : 0);
