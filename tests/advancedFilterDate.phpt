<?php

declare(strict_types=1);

use ADT\Datagrid\Component\DataGrid;
use ADT\DoctrineComponents\QueryObject\QueryObject;
use ADT\DoctrineComponents\QueryObject\QueryObjectByMode;
use Nette\Application\Request;
use Nette\Application\UI\Presenter;
use Nette\Localization\Translator;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';

/**
 * Query objekt, ktery se nikdy nespusti - sbira jen podminky z by(), ktere do nej grid poslal.
 */
class AdvancedFilterDateTestQuery extends QueryObject
{
	public function getEntityClass(): string
	{
		return stdClass::class;
	}

	protected function setDefaultOrder(): void
	{
	}
}

$translator = new class implements Translator {
	public function translate(string|\Stringable $message, mixed ...$parameters): string
	{
		return (string) $message;
	}
};

$createGrid = function () use ($translator): DataGrid {
	$presenter = new class extends Presenter {};
	(new ReflectionProperty(Presenter::class, 'request'))->setValue($presenter, new Request('Test', 'GET'));

	$grid = new DataGrid();
	$grid->setTranslator($translator);
	$presenter->addComponent($grid, 'grid');
	$grid->addFilterDate('createdAt', 'createdAt');
	$grid->addFilterText('number', 'number');

	return $grid;
};

// Hodnota tak, jak ji posila strukturovany filtr (serializovany DateTime).
$date = fn (string $date): array => [
	'date' => $date . ' 00:00:00.000000',
	'timezone_type' => 3,
	'timezone' => 'Europe/Prague',
];

/**
 * @return list<array{column: string|array, value: mixed, mode: QueryObjectByMode}>
 */
$getConditions = function (DataGrid $grid, array $advancedSearch): array {
	$query = (new ReflectionClass(AdvancedFilterDateTestQuery::class))->newInstanceWithoutConstructor();
	$grid->applyAdvancedFilter($query, $advancedSearch);

	return array_map(
		fn ($_closure) => (new ReflectionFunction($_closure))->getClosureUsedVariables(),
		(new ReflectionProperty(QueryObject::class, 'filter'))->getValue($query),
	);
};


// filtr nabizi jen datum, rozsah 30. 11. - 1. 12. musi zahrnout i cely 1. 12.
test('between on date filter covers the whole last day', function () use ($createGrid, $getConditions, $date) {
	$conditions = $getConditions($createGrid(), [
		['label' => 'createdAt', 'operator' => 'bw', 'value' => $date('2026-11-30'), 'value2' => $date('2026-12-01')],
	]);

	Assert::count(1, $conditions);
	Assert::same(QueryObjectByMode::BETWEEN, $conditions[0]['mode']);
	Assert::same(['2026-11-30 00:00:00', '2026-12-01 23:59:59.999999'], $conditions[0]['value']);
});

test('not between on date filter excludes the whole last day', function () use ($createGrid, $getConditions, $date) {
	$conditions = $getConditions($createGrid(), [
		['label' => 'createdAt', 'operator' => 'nbw', 'value' => $date('2026-11-30'), 'value2' => $date('2026-12-01')],
	]);

	Assert::count(1, $conditions);
	Assert::same(QueryObjectByMode::NOT_BETWEEN, $conditions[0]['mode']);
	Assert::same(['2026-11-30 00:00:00', '2026-12-01 23:59:59.999999'], $conditions[0]['value']);
});

// rovnost uz rozsah celeho dne delala, nesmi se rozbit
test('equality on date filter covers the whole day', function () use ($createGrid, $getConditions, $date) {
	$conditions = $getConditions($createGrid(), [
		['label' => 'createdAt', 'operator' => 'eq', 'value' => $date('2026-12-01')],
	]);

	Assert::count(1, $conditions);
	Assert::same(QueryObjectByMode::BETWEEN, $conditions[0]['mode']);
	Assert::same(['2026-12-01 00:00:00', '2026-12-01 23:59:59.999999'], $conditions[0]['value']);
});

// jine nez datumove filtry rozsah nemeni
test('between on text filter keeps values', function () use ($createGrid, $getConditions) {
	$conditions = $getConditions($createGrid(), [
		['label' => 'number', 'operator' => 'bw', 'value' => '10', 'value2' => '20'],
	]);

	Assert::count(1, $conditions);
	Assert::same(QueryObjectByMode::BETWEEN, $conditions[0]['mode']);
	Assert::same(['10', '20'], $conditions[0]['value']);
});
