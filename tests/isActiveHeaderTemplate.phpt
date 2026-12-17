<?php

declare(strict_types=1);

use Tester\Assert;

require __DIR__ . '/bootstrap.php';

/**
 * Hlavicka sloupce isActive (JS v src/Component/DataGrid.latte).
 *
 * Bunky sloupce skryva server (d-none), hlavicku tabulky ale AJAX nepreklesli. Synchronizace
 * driv bezela jen na jQuery ajaxComplete, ktery u AJAXu pres Naja (fetch) nenastane - hlavicka
 * pak zustala skryta nad viditelnymi bunkami. Pri vic gridech na strance navic brala prvni
 * hlavicku a prvni bunku dokumentu bez ohledu na tabulku.
 */

$template = file_get_contents(__DIR__ . '/../src/Component/DataGrid.latte');

preg_match('~function syncIsActiveHeaders\(\) \{(.*?)\n\t\t\}\n~s', $template, $m);
$sync = $m[1] ?? '';


test('sablona ma funkci, ktera sladi hlavicku isActive s bunkami', function () use ($sync) {
	Assert::notSame('', $sync);
});


test('kazda hlavicka se ridi bunkou sve tabulky, ne prvni bunkou dokumentu', function () use ($sync) {
	Assert::contains("document.querySelectorAll('thead .col-isActive')", $sync);
	Assert::contains("header.closest('table')?.querySelector('tbody .col-isActive')", $sync);
	Assert::contains("header.classList.toggle('d-none', cell.classList.contains('d-none'))", $sync);
});


test('synchronizace nezavisi na jQuery ajaxComplete (Naja ho nevyvola)', function () use ($template) {
	Assert::notContains('.ajaxComplete(', $template);
	Assert::notContains('hideIsActiveHeader', $template);
});


test('po kazde zmene DOM se hlavicky sladi, observer jen jednou na strance', function () use ($template) {
	Assert::match('~if \(!window\.datagridIsActiveHeaderObserved\) \{\s*window\.datagridIsActiveHeaderObserved = true;~', $template);
	Assert::match('~new MutationObserver\(.*?syncIsActiveHeaders\(\);.*?\}\)\.observe\(document\.documentElement, \{ childList: true, subtree: true \}\)~s', $template);
});


test('hlavicky se sladi i pri nacteni stranky', function () use ($template) {
	Assert::match('~document\.addEventListener\("DOMContentLoaded", \(\) => \{.*?syncIsActiveHeaders\(\);~s', $template);
});
