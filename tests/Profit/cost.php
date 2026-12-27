<?php

declare(strict_types=1);

/**
 * Purchase cost: the weighted average on goods receipt, the cost field of the product form and the CSV column.
 * Uses the database of .env, makes its own rows (names and codes that start with PNLTEST) and removes them at the end;
 * run it on a development or test database, never on a live shop.
 *   php tests/Profit/cost.php
 */

$tree = dirname(__DIR__, 2);
require_once $tree . '/config.php';
$app = require $tree . '/bootstrap/cron.php';

use App\Import\ProductRowImporter;
use App\Models\Product;
use App\Profit\CostService;
use App\Services\ProductService;
use App\Services\StockService;
use CoreCommerce\Core\Database\Connection;

$pdo = Connection::getInstance();
$t = static fn (string $table): string => Connection::getQuotedTableName($table);

$failed = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$failed): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . ($ok || $detail === '' ? '' : '  (' . $detail . ')') . "\n";
    $failed += $ok ? 0 : 1;
};

// the console bootstrap does not know the uploads folder that the photo services of the import need
$app->getContainer()->singleton(App\Services\MediaSettingsService::class, fn ($c) => new App\Services\MediaSettingsService($c->make(App\Services\SettingsService::class), PUBLIC_PATH . DIRECTORY_SEPARATOR . 'uploads'));
$products = $app->make(ProductService::class);
$stock = $app->make(StockService::class);
$costs = $app->make(CostService::class);
$importer = $app->make(ProductRowImporter::class);

$brandId = (int) $pdo->query('SELECT id FROM ' . $t('brands') . ' ORDER BY id LIMIT 1')->fetchColumn();
$ownBrand = $brandId === 0;

if ($ownBrand) {
    $pdo->exec('INSERT INTO ' . $t('brands') . " (name, slug) VALUES ('PNLTEST', 'pnltest')");
    $brandId = (int) $pdo->lastInsertId();
}

$variantOf = static function (int $productId) use ($pdo, $t): int {
    $stmt = $pdo->prepare('SELECT id FROM ' . $t('product_variants') . ' WHERE product_id = ?');
    $stmt->execute([$productId]);

    return (int) $stmt->fetchColumn();
};
$receive = static fn (string $type, string $quantity, string $cost) => $stock->adjust(['sku' => 'PNLTEST-1', 'type' => $type, 'quantity' => $quantity, 'cost' => $cost], null);
$id = 0;

try {
    $input = ['name' => 'PNLTEST product', 'brand_id' => (string) $brandId, 'price' => '200', 'stock' => '0', 'sku' => 'PNLTEST-1'];
    $result = $products->save($input + ['cost' => 'abc']);
    $check('a wrong cost is refused', ($result['errors']['cost'] ?? '') === 'error_cost_invalid', json_encode($result['errors']));

    $result = $products->save($input + ['cost' => '']);
    $check('a product without a cost is saved', $result['product'] instanceof Product, json_encode($result['errors']));
    $id = (int) $result['product']->id;
    $variant = $variantOf($id);
    $check('the cost is unknown, not zero', $costs->get($variant) === null);

    $receive('add', '10', '100');
    $receive('add', '10', '120');
    $check('average of 10 x 100 and 10 x 120 is 110', $costs->get($variant) === '110.0000', (string) $costs->get($variant));

    $receive('add', '5', '');
    $check('a receipt without a price keeps the average', $costs->get($variant) === '110.0000');

    $receive('add', '5', '140,50');
    $check('decimal comma: (25 x 110 + 5 x 140.5) / 30', $costs->get($variant) === '115.0833', (string) $costs->get($variant));

    $movement = $pdo->query('SELECT unit_cost, cost_currency FROM ' . $t('stock_movements') . " WHERE sku = 'PNLTEST-1' ORDER BY id DESC LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
    $check('the journal keeps the purchase price and its currency', $movement['unit_cost'] === '140.5000' && strlen((string) $movement['cost_currency']) === 3);

    $result = $receive('subtract', '1', '50');
    $check('a write-off with a price is refused', $result['error'] === 'error_cost_not_for_writeoff');

    $receive('set', '30', '90');
    $check('"set" with a price replaces the cost', $costs->get($variant) === '90.0000');

    $form = $products->valuesOf(Product::find($id));
    $check('the form shows the cost', $form['cost'] === '90.00', $form['cost']);

    $receive('add', '30', '110');   // the average becomes 100 while the form is open
    $products->save(['stock' => '60'] + $form, Product::find($id), ['keep_attributes' => true]);
    $check('an untouched cost field does not overwrite a newer average', $costs->get($variant) === '100.0000', (string) $costs->get($variant));

    $form = $products->valuesOf(Product::find($id));
    $products->save(['cost' => '95.5'] + $form, Product::find($id), ['keep_attributes' => true]);
    $check('a changed cost field is saved', $costs->get($variant) === '95.5000');

    $importer->process(['sku' => 'PNLTEST-1', 'price' => '210'], false);
    $check('import without the column keeps the cost', $costs->get($variant) === '95.5000');

    $row = $importer->process(['sku' => 'PNLTEST-1', 'cost' => '77,25'], false);
    $check('import sets the cost', $row['status'] === 'updated' && $costs->get($variant) === '77.2500', json_encode($row['errors']));

    $row = $importer->process(['sku' => 'PNLTEST-1', 'cost' => '-1'], false);
    $check('import refuses a wrong cost', $row['status'] === 'failed' && $row['errors'][0]['column'] === 'cost');

    $levels = $stock->levels('PNLTEST-1', 1);
    $check('the stock list shows the average cost', $levels['rows'][0]['cost'] === '77.25');

    $form = $products->valuesOf(Product::find($id));
    $products->save(['cost' => ''] + $form, Product::find($id), ['keep_attributes' => true]);
    $check('an emptied field makes the cost unknown again', $costs->get($variant) === null);
} finally {
    if ($id > 0) {
        $pdo->exec('DELETE FROM ' . $t('stock_movements') . " WHERE sku = 'PNLTEST-1'");
        Product::find($id)?->delete();
    }

    if ($ownBrand) {
        $pdo->exec('DELETE FROM ' . $t('brands') . " WHERE name = 'PNLTEST'");
    }
}

echo $failed === 0 ? "All checks passed.\n" : "Failed: {$failed}\n";
exit($failed === 0 ? 0 : 1);
