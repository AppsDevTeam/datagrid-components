<?php

declare(strict_types=1);

use ADT\Datagrid\Component\DataGrid;
use Tester\Assert;
use Tracy\Debugger;

/**
 * Sloupec s klíčem `action` nebo `checkbox` (DataGrid::RESERVED_COLUMN_KEYS) vyvolá mimo produkční režim
 * E_USER_DEPRECATED.
 *
 * Datagrid dává sloupci třídu `col-<klíč>`. `col-action` a `col-checkbox` patří sloupcům, které kreslí
 * šablona gridu (akce řádku, zaškrtávátka hromadných akcí). Datový sloupec `action` v logu změn fancyadmin
 * (#179) byl kvůli tomu lepivý vpravo, klik do buňky neotevřel detail a panel filtru nešel zavřít.
 * Výjimka to není: projekty mají pod klíčem `action` i záměrné sloupce s tlačítky ({define col-action}).
 */

require __DIR__ . '/bootstrap.php';


test('sloupec s vyhrazeným klíčem upozorní u všech typů sloupců a přidá se', function () {
	Debugger::$productionMode = false;
	foreach (DataGrid::RESERVED_COLUMN_KEYS as $key) {
		foreach (['addColumnText', 'addColumnNumber', 'addColumnDateTime', 'addColumnLink', 'addColumnStatus'] as $method) {
			$grid = new DataGrid();
			Assert::error(fn() => $grid->$method($key, 'name'), E_USER_DEPRECATED, "%a%[$key] is reserved%a%");
			Assert::true(isset($grid->getColumns()[$key]), "$method($key)");
		}
	}
});


test('v produkčním režimu bez upozornění', function () {
	Debugger::$productionMode = true;
	try {
		Assert::noError(fn() => (new DataGrid())->addColumnText('action', 'name'));
	} finally {
		Debugger::$productionMode = Debugger::Detect;
	}
});


test('hodnota z property action jde vypsat pod jiným klíčem', function () {
	$grid = new DataGrid();
	$column = $grid->addColumnText('changeAction', 'name', 'action');

	Assert::same('action', $column->getColumn());
	Assert::same($column, $grid->getColumn('changeAction'));
});


test('podobné klíče vyhrazené nejsou', function () {
	Debugger::$productionMode = false;
	$grid = new DataGrid();

	foreach (['actions', 'actionAt', 'items', 'isActive', 'name'] as $key) {
		Assert::noError(fn() => $grid->addColumnText($key, 'name'));
	}
});
