<?php

declare(strict_types=1);

use ADT\Datagrid\Model\Export\CsvExportGenerator;
use ADT\Datagrid\Model\Export\ExcelExportGenerator;
use Contributte\Datagrid\Column\ColumnText;
use Nette\Localization\Translator;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';

/**
 * Grid exportovaný přes vyrenderované řádky (pole jako zdroj, skalární select) předává místo definic sloupců jen
 * popisky. Prázdná sekce nemá řádek, podle kterého by se poznala, a generátor ji skládal jako entity - popisek
 * sloupce pak spadl na "Cannot access offset of type string on string".
 */

$translator = new class implements Translator {
	public function translate(string|\Stringable $message, mixed ...$parameters): string
	{
		return (string) $message;
	}
};

test('empty raw section exports header only', function () use ($translator) {
	$sections = ['product' => ['items' => [], 'columns' => ['Název', 'Počet']]];

	Assert::same("Název,Počet\n", file_get_contents((new CsvExportGenerator($translator))->generate($sections, 'Grid-productGrid')));
	Assert::true(is_file((new ExcelExportGenerator($translator))->generate($sections, 'Grid-productGrid')));
});

test('empty entity section exports header only', function () use ($translator) {
	$sections = ['product' => ['items' => [], 'columns' => [
		'name' => ['name' => 'Název', 'column' => 'name', 'class' => ColumnText::class],
	]]];

	Assert::same("Název\n", file_get_contents((new CsvExportGenerator($translator))->generate($sections, 'Grid-productGrid')));
});
