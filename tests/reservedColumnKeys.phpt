<?php

declare(strict_types=1);

use ADT\Datagrid\Component\DataGrid;
use Contributte\Datagrid\Exception\DatagridException;
use Tester\Assert;

/**
 * Sloupec s klíčem `action` nebo `checkbox` (DataGrid::RESERVED_COLUMN_KEYS) dostane třídu sloupce, který kreslí
 * šablona gridu. Sloupec s tlačítky pod tímto klíčem je záměrný, s filtrem jde o datový sloupec a jeho panel
 * filtru v hlavičce nejde zavřít - grid to při vykreslení odmítne.
 */

require __DIR__ . '/bootstrap.php';


function checkReservedColumnKeys(DataGrid $grid): void
{
	(fn() => $this->checkReservedColumnKeys())->call($grid);
}


test('sloupec s vyhrazeným klíčem a filtrem vyhodí výjimku', function () {
	foreach (DataGrid::RESERVED_COLUMN_KEYS as $key) {
		$grid = new DataGrid();
		$grid->addColumnText($key, 'name');
		$grid->addFilterText($key, 'name');

		Assert::exception(fn() => checkReservedColumnKeys($grid), DatagridException::class, "%a%[$key]%a%");
	}
});


test('sloupec s vyhrazeným klíčem bez filtru projde (sloupec s tlačítky)', function () {
	foreach (DataGrid::RESERVED_COLUMN_KEYS as $key) {
		$grid = new DataGrid();
		$grid->addColumnText($key, 'name');

		Assert::noError(fn() => checkReservedColumnKeys($grid));
	}
});


test('filtr s vyhrazeným klíčem bez sloupce projde', function () {
	$grid = new DataGrid();
	$grid->addFilterText('action', 'name');

	Assert::noError(fn() => checkReservedColumnKeys($grid));
});


test('hodnota z property action jde vypsat a filtrovat pod jiným klíčem', function () {
	$grid = new DataGrid();
	$column = $grid->addColumnText('changeAction', 'name', 'action');
	$grid->addFilterText('changeAction', 'name', 'action');

	Assert::same('action', $column->getColumn());
	Assert::noError(fn() => checkReservedColumnKeys($grid));
});
