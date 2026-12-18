<?php

declare(strict_types=1);

use Tester\Assert;

/**
 * Obaly filtrů vně tabulky (.form-group-filter) a jejich rozlišení pro styly.
 *
 * Fancyadmin kreslí lupu jen u hledání (.grid-filter-search) a textového filtru (.form-group-filter-text).
 * Datum, rozsah dat a výběrové filtry mají uvnitř taky textové pole (Tom Select, date input), podle typu
 * inputu je proto rozlišit nejde.
 */

require __DIR__ . '/bootstrap.php';


function template(string $name): string
{
	return (string) file_get_contents(__DIR__ . '/../src/Component/' . $name);
}


test('textový filtr má třídu form-group-filter-text', function () {
	Assert::match('%A%class="form-group-filter form-group-filter-text %A%', template('datagrid_filter_text.latte'));
});


test('hledání má třídu grid-filter-search', function () {
	Assert::match('%A%class="form-group-filter grid-filter-search %A%', template('DataGrid.latte'));
});


test('ostatní filtry třídu textového filtru nemají', function () {
	foreach (['datagrid_filter_date.latte', 'datagrid_filter_daterange.latte', 'datagrid_filter_select.latte', 'FilterAjaxSelect.latte'] as $name) {
		Assert::contains('form-group-filter', template($name), $name);
		Assert::notContains('form-group-filter-text', template($name), $name);
	}
});
