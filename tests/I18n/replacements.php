<?php

declare(strict_types=1);

/**
 * Placeholders in translated texts: a short name must not eat the start of a longer one (":page" and ":pages").
 *   php tests/I18n/replacements.php
 */

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use CoreCommerce\Core\I18n\Translator;

$method = new ReflectionMethod(Translator::class, 'makeReplacements');
$method->setAccessible(true);
$translator = (new ReflectionClass(Translator::class))->newInstanceWithoutConstructor();
$replace = static fn (string $line, array $values): string => $method->invoke($translator, $line, $values);

$failed = 0;
$check = static function (string $name, string $got, string $want) use (&$failed): void {
    echo ($got === $want ? '  ok   ' : '  FAIL ') . $name . ($got === $want ? '' : "  ({$got})") . "\n";
    $failed += $got === $want ? 0 : 1;
};

$check('page of pages', $replace('Page :page of :pages (:total)', ['page' => 1, 'pages' => 6, 'total' => 126]), 'Page 1 of 6 (126)');
$check('the order of the names does not matter', $replace(':pages/:page', ['pages' => 6, 'page' => 1]), '6/1');
$check('capital forms', $replace(':name :Name :NAME', ['name' => 'anna']), 'anna Anna ANNA');
$check('a value is not replaced again', $replace(':a :b', ['a' => ':b', 'b' => 'x']), ':b x');
$check('no values', $replace('As :is', []), 'As :is');

echo $failed === 0 ? "All checks passed.\n" : "Failed: {$failed}\n";
exit($failed === 0 ? 0 : 1);
