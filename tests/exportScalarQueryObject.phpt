<?php

declare(strict_types=1);

use ADT\Datagrid\Component\DataGrid;
use ADT\DoctrineComponents\QueryObject\QueryObject;
use ADT\QueryObjectDataSource\QueryObjectDataSource;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\Tools\SchemaTool;
use Nette\Application\AbortException;
use Nette\Application\Request;
use Nette\Application\UI\Presenter;
use Nette\Localization\Translator;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';

#[ORM\Entity]
class ExportScalarTestProduct
{
	#[ORM\Id, ORM\Column]
	public int $id;

	#[ORM\Column]
	public string $name;

	#[ORM\Column]
	public int $quantity;
}

/** Skalární select (řádek = pole), jako mají přehledy s vlastními sloupci. */
class ExportScalarTestQuery extends QueryObject
{
	public function getEntityClass(): string
	{
		return ExportScalarTestProduct::class;
	}

	protected function setDefaultOrder(): void
	{
	}

	protected function initSelect(\Doctrine\ORM\QueryBuilder $qb): void
	{
		$qb->select('e.id, e.name, e.quantity');
	}
}

/**
 * Skalární grid nad query objektem si v sort callbacku data source dopočítá sloupec (setData).
 * Export řádky dřív četl rovnou z query objektu, sort callback obešel a renderer dopočítaného
 * sloupce dostal řádek bez něj (Undefined array key, TypeError na null).
 */
test('export of scalar grid gets rows set in the sort callback', function () {
	$config = new Configuration();
	$config->setMetadataDriverImpl(new AttributeDriver([__DIR__]));
	$config->enableNativeLazyObjects(true);
	$em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config);
	(new SchemaTool($em))->createSchema([$em->getClassMetadata(ExportScalarTestProduct::class)]);
	foreach ([[1, 'a', 2], [2, 'b', 5]] as [$id, $name, $quantity]) {
		$product = new ExportScalarTestProduct();
		$product->id = $id;
		$product->name = $name;
		$product->quantity = $quantity;
		$em->persist($product);
	}
	$em->flush();

	$presenter = new class extends Presenter {};
	(new ReflectionProperty(Presenter::class, 'request'))->setValue($presenter, new Request('Test', 'GET'));

	$grid = new DataGrid();
	$grid->setTranslator(new class implements Translator {
		public function translate(string|\Stringable $message, mixed ...$parameters): string
		{
			return (string) $message;
		}
	});
	$presenter->addComponent($grid, 'grid');

	$dataSource = new QueryObjectDataSource(new ExportScalarTestQuery($em));
	$dataSource->setSortCallback(function () use ($dataSource): void {
		$rows = $dataSource->getQueryObject()->fetch();
		foreach ($rows as &$_row) {
			$_row['double'] = $_row['quantity'] * 2;
		}
		$dataSource->setData(array_reverse($rows));
	});
	$grid->setDataSource($dataSource);

	$rendered = [];
	$grid->addColumnText('double', 'double')
		->setRenderer(function (array $row) use (&$rendered) {
			return $rendered[] = $row['name'] . '=' . $row['double'];
		});
	$grid->addExportExcel('Export', 'export.xlsx');

	// řádky se vyrenderují před předáním exporteru, ten v testu není
	try {
		$grid->handleExport((int) array_key_last((new ReflectionProperty($grid, 'exports'))->getValue($grid)));
	} catch (AbortException|Error) {
	}

	Assert::same(['b=10', 'a=4'], $rendered);
});
