<?php

declare(strict_types=1);

use ADT\Datagrid\Component\BaseGrid;
use ADT\Datagrid\Model\Queries\GridFilterQueryFactory;
use ADT\DoctrineComponents\EntityManager;
use ADT\DoctrineComponents\QueryObject\QueryObject;
use ADT\QueryObjectDataSource\IQueryObjectDataSourceFactory;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\Tools\SchemaTool;
use Nette\Application\AbortException;
use Nette\Application\UI\Presenter;
use Nette\Localization\Translator;
use Nette\Security\User;
use Tester\Assert;

/**
 * Přetažení řádku, když přetahovaný záznam, jeho nový rodič nebo soused mezitím zmizel (grid ze starší
 * záložky): hláška a přesměrování místo NoResultException, pořadí se nezmění.
 */

require __DIR__ . '/bootstrap.php';

#[ORM\Entity]
class SortRow
{
	#[ORM\Id, ORM\Column]
	public int $id;

	#[ORM\Column]
	public int $position;

	#[ORM\ManyToOne]
	public ?SortRow $parent = null;

	public function getId(): int
	{
		return $this->id;
	}

	public function getPosition(): int
	{
		return $this->position;
	}

	public function setPosition(int $position): void
	{
		$this->position = $position;
	}

	public function getParent(): ?SortRow
	{
		return $this->parent;
	}

	public function setParent(?SortRow $parent): void
	{
		$this->parent = $parent;
	}
}

class SortRowQuery extends QueryObject
{
	public function getEntityClass(): string
	{
		return SortRow::class;
	}

	protected function setDefaultOrder(): void
	{
		$this->orderBy(['position' => 'ASC']);
	}
}

class SortRowPresenter extends Presenter
{
	public array $errors = [];

	public function flashMessageError(string $message): void
	{
		$this->errors[] = $message;
	}

	public function redirect(string $destination, $args = []): never
	{
		throw new AbortException();
	}
}

class SortRowGrid extends BaseGrid
{
	public function __construct(private EntityManager $em, private SortRowPresenter $testPresenter, ?string $parentProperty)
	{
		$this->treeViewParentProperty = $parentProperty;
	}

	protected function createQueryObject(): QueryObject
	{
		return new SortRowQuery($this->em);
	}

	public function getPresenter(bool $throw = true): SortRowPresenter
	{
		return $this->testPresenter;
	}

	protected function getEntityManager(): EntityManager
	{
		return $this->em;
	}

	protected function getDataGridClass(): string
	{
		throw new LogicException();
	}

	protected function getTranslator(): Translator
	{
		throw new LogicException();
	}

	protected function getGridFilterQueryFactory(): GridFilterQueryFactory
	{
		throw new LogicException();
	}

	protected function getQueryObjectDataSourceFactory(): IQueryObjectDataSourceFactory
	{
		throw new LogicException();
	}

	protected function getSecurityUser(): User
	{
		throw new LogicException();
	}

	protected function getEmail(): string
	{
		throw new LogicException();
	}
}

/** @return array{list<string>, array<int, int>} hlášky a pozice řádků po přetažení */
function sortRows(array $parameters, bool $tree = false): array
{
	$config = new Configuration();
	$config->setMetadataDriverImpl(new class ([]) extends AttributeDriver {
		public function getAllClassNames(): array
		{
			return [SortRow::class];
		}
	});
	$config->enableNativeLazyObjects(true);
	$em = new EntityManager(new Doctrine\ORM\EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config));
	(new SchemaTool($em))->createSchema([$em->getClassMetadata(SortRow::class)]);
	foreach ([1, 2, 3] as $id) {
		$em->getConnection()->insert('SortRow', ['id' => $id, 'position' => $id - 1]);
	}

	$presenter = new SortRowPresenter();
	$grid = new SortRowGrid($em, $presenter, $tree ? 'parent' : null);
	$grid->loadState($parameters);

	try {
		$grid->handleSortRows();
	} catch (AbortException) {
	}

	return [$presenter->errors, $em->getConnection()->fetchAllKeyValue('SELECT id, position FROM SortRow ORDER BY id')];
}


const NOT_FOUND = [['ublaboo_datagrid.delete.not_found'], [1 => 0, 2 => 1, 3 => 2]];


test('chybějící přetahovaný řádek', function () {
	Assert::same(NOT_FOUND, sortRows(['item_id' => '99', 'prev_id' => '1']));
});


test('chybějící soused', function () {
	Assert::same(NOT_FOUND, sortRows(['item_id' => '1', 'prev_id' => '99', 'next_id' => '3']));
	Assert::same(NOT_FOUND, sortRows(['item_id' => '3', 'next_id' => '99']));
});


test('chybějící rodič', function () {
	Assert::same(NOT_FOUND, sortRows(['item_id' => '1', 'parent_id' => '99'], tree: true));
});


test('existující záznamy se přesunou', function () {
	Assert::same([[], [1 => 2, 2 => 1, 3 => 2]], sortRows(['item_id' => '1', 'prev_id' => '3']));
	Assert::same([[], [1 => 0, 2 => 1, 3 => 0]], sortRows(['item_id' => '3', 'next_id' => '1']));
	Assert::same([[], [1 => 0, 2 => 0, 3 => 2]], sortRows(['item_id' => '2', 'parent_id' => '1'], tree: true));
});
