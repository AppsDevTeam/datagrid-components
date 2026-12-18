<?php

declare(strict_types=1);

use ADT\Datagrid\Component\DataGrid;
use Tester\Assert;

/**
 * Sloupec s klíčem `action` nebo `checkbox` (DataGrid::RESERVED_COLUMN_KEYS) vyvolá E_USER_WARNING
 * (ve vývoji ho strict mode Tracy převede na výjimku, v produkci se zaloguje).
 *
 * Datagrid dává sloupci třídu `col-<klíč>`. `col-action` a `col-checkbox` patří sloupcům, které kreslí
 * šablona gridu (akce řádku, zaškrtávátka hromadných akcí). Datový sloupec `action` v logu změn fancyadmin
 * (#179) byl kvůli tomu lepivý vpravo, klik do buňky neotevřel detail a panel filtru nešel zavřít.
 * Výjimka to není, aby v produkci nespadly záměrné sloupce s tlačítky ({define col-action}).
 */

require __DIR__ . '/bootstrap.php';


test('sloupec s vyhrazeným klíčem varuje u všech typů sloupců a přidá se', function () {
	foreach (DataGrid::RESERVED_COLUMN_KEYS as $key) {
		foreach (['addColumnText', 'addColumnNumber', 'addColumnDateTime', 'addColumnLink', 'addColumnStatus'] as $method) {
			$grid = new DataGrid();
			Assert::error(fn() => $grid->$method($key, 'name'), E_USER_WARNING, "%a%[$key] is reserved%a%addCellAttributes(['class' => 'col-$key'])%a%");
			Assert::true(isset($grid->getColumns()[$key]), "$method($key)");
		}
	}
});


test('hodnota z property action jde vypsat pod jiným klíčem', function () {
	$grid = new DataGrid();
	$column = $grid->addColumnText('changeAction', 'name', 'action');

	Assert::same('action', $column->getColumn());
	Assert::same($column, $grid->getColumn('changeAction'));
});


test('podobné klíče vyhrazené nejsou', function () {
	$grid = new DataGrid();

	foreach (['actions', 'actionAt', 'items', 'isActive', 'name'] as $key) {
		Assert::noError(fn() => $grid->addColumnText($key, 'name'));
	}
});
