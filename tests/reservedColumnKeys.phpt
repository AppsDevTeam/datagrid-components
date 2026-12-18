<?php

declare(strict_types=1);

use ADT\Datagrid\Component\DataGrid;
use Contributte\Datagrid\Exception\DatagridException;
use Tester\Assert;

/**
 * Sloupec s daty nesmí mít klíč `action` ani `checkbox` (DataGrid::RESERVED_COLUMN_KEYS).
 *
 * Datagrid dává sloupci třídu `col-<klíč>`. `col-action` a `col-checkbox` patří sloupcům, které kreslí
 * šablona gridu (akce řádku, zaškrtávátka hromadných akcí). Datový sloupec `action` v logu změn fancyadmin
 * (#179) byl kvůli tomu lepivý vpravo, klik do buňky neotevřel detail a panel filtru nešel zavřít.
 */

require __DIR__ . '/bootstrap.php';


test('sloupec s vyhrazeným klíčem vyhodí výjimku u všech typů sloupců', function () {
	foreach (DataGrid::RESERVED_COLUMN_KEYS as $key) {
		Assert::exception(fn() => (new DataGrid())->addColumnText($key, 'name'), DatagridException::class, "%a%[$key] is reserved%a%");
		Assert::exception(fn() => (new DataGrid())->addColumnNumber($key, 'name'), DatagridException::class);
		Assert::exception(fn() => (new DataGrid())->addColumnDateTime($key, 'name'), DatagridException::class);
		Assert::exception(fn() => (new DataGrid())->addColumnLink($key, 'name'), DatagridException::class);
		Assert::exception(fn() => (new DataGrid())->addColumnStatus($key, 'name'), DatagridException::class);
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
