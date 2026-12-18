<?php

declare(strict_types=1);

use Tester\Assert;

require __DIR__ . '/bootstrap.php';

/**
 * Hlavicka sloupce isActive (JS v src/Component/DataGrid.latte).
 *
 * Bunky sloupce skryva server (d-none), hlavicku tabulky ale AJAX neprekresli. Synchronizace
 * nesmi zaviset na jQuery ajaxComplete, ktery u AJAXu pres Naja (fetch) nenastane.
 */

$template = file_get_contents(__DIR__ . '/../src/Component/DataGrid.latte');


test('synchronizace nezavisi na jQuery ajaxComplete (Naja ho nevyvola)', function () use ($template) {
	Assert::notContains('.ajaxComplete(', $template);
});


test('hlavicky sladi MutationObserver', function () use ($template) {
	Assert::match('~new MutationObserver\(.*?syncIsActiveHeaders\(\)~s', $template);
});
