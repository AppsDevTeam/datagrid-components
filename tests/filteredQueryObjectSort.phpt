<?php

declare(strict_types=1);

use ADT\Datagrid\Component\DataGrid;
use ADT\DoctrineComponents\EntityManager;
use ADT\DoctrineComponents\QueryObject\QueryObject;
use ADT\QueryObjectDataSource\QueryObjectDataSource;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Nette\Application\Request;
use Nette\Application\UI\Presenter;
use Tester\Assert;

/**
 * Query object pro export na pozadí (getFilteredQueryObject) má řazení gridu - i výchozí (setDefaultSort), které
 * datagrid jinak nastaví až při vykreslení a starém exportu (onRender, onExport). Export z panelu gridu by šel jen
 * v řazení query objektu (log od nejstaršího).
 */

require __DIR__ . '/bootstrap.php';

#[ORM\Entity]
class SortLog
{
	#[ORM\Id, ORM\Column]
	public int $id;

	#[ORM\Column]
	public string $createdAt;
}

class SortLogQuery extends QueryObject
{
	public function getEntityClass(): string
	{
		return SortLog::class;
	}

	protected function setDefaultOrder(): void
	{
		$this->orderBy(['id' => 'ASC']);
	}
}

class SortPresenter extends Presenter
{
}

function sortGrid(): DataGrid
{
	$config = new Configuration();
	$config->setMetadataDriverImpl(new class ([]) extends AttributeDriver {
		public function getAllClassNames(): array
		{
			return [SortLog::class];
		}
	});
	$config->enableNativeLazyObjects(true);
	$em = new EntityManager(new Doctrine\ORM\EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config));

	$presenter = new SortPresenter();
	(new ReflectionProperty(Presenter::class, 'request'))->setValue($presenter, new Request('Test', 'GET'));
	$grid = new DataGrid();
	$grid->setRememberState(false);
	$presenter->addComponent($grid, 'grid');
	$grid->setDataSource(new QueryObjectDataSource(new SortLogQuery($em)));
	$grid->addColumnText('createdAt', 'Datum')->setSortable();
	$grid->setDefaultSort(['createdAt' => 'DESC']);

	return $grid;
}


test('výchozí řazení gridu', function () {
	Assert::contains('ORDER BY e.createdAt DESC', sortGrid()->getFilteredQueryObject()->getQuery()->getDQL());
});


test('řazení zvolené uživatelem má přednost', function () {
	$grid = sortGrid();
	$grid->sort = ['createdAt' => 'ASC'];

	Assert::contains('ORDER BY e.createdAt ASC', $grid->getFilteredQueryObject()->getQuery()->getDQL());
});
