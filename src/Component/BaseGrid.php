<?php

declare(strict_types=1);

namespace ADT\Datagrid\Component;

use ADT\Application\BasePresenter;
use ADT\Datagrid\Model\Export\CsvExportGenerator;
use ADT\Datagrid\Model\Export\ExcelExportGenerator;
use ADT\Exporter\Model\Service\Exporter;
use ADT\DoctrineComponents\QueryObject\Filters\IsActiveFilter;
use ADT\DoctrineComponents\QueryObject\Filters\SearchFulltextFilter;
use ADT\DoctrineComponents\QueryObject\QueryObject;
use Closure;
use Contributte\Datagrid\Column\Action\Confirmation\StringConfirmation;
use Contributte\Datagrid\Exception\DatagridException;
use Contributte\Datagrid\Filter\FilterText;
use Doctrine\ORM\NonUniqueResultException;
use Exception;
use Kdyby\Autowired\Attributes\Autowire;
use Kdyby\Autowired\AutowireComponentFactories;
use Kdyby\Autowired\AutowireProperties;
use Nette\Application\AbortException;
use Nette\Application\BadRequestException;
use Nette\Application\UI\Control;
use Nette\Application\UI\InvalidLinkException;
use Nette\Application\UI\Presenter;
use Nette\DI\Container;
use ReflectionClass;
use ReflectionException;
use TypeError;

/**
 * @method BasePresenter getPresenter()
 */
abstract class BaseGrid extends Control
{
	use AutowireProperties;
	use AutowireComponentFactories;
	use BaseGridDependencies;

	#[Autowire]
	protected Exporter $exporter;

	#[Autowire]
	protected ExcelExportGenerator $excelExportGenerator;

	#[Autowire]
	protected CsvExportGenerator $csvExportGenerator;

	/** @var callable */
	protected $onDelete;
	protected bool $withoutIsActiveColumn = false;
	protected ?string $treeViewParentProperty = null;

	public function __construct()
	{
		$this->monitor(Presenter::class, function () {
			$grid = $this->getGrid();

			if (!method_exists($this, 'initGrid')) {
				throw new Exception('Define initGrid method!');
			}

			if (isset($grid->getParameter('filter')[DataGrid::SELECTED_GRID_FILTER_KEY])) {
				if (!$this->gridFilterQueryFactory->create()->byId($grid->getParameter('filter')[DataGrid::SELECTED_GRID_FILTER_KEY])->fetchOneOrNull()) {
					$grid->handleResetAdvancedFilter();
				}
			}

			$this->initGrid($grid);
			$this->addIsActive($grid);

			if ($this->isTreeView()) {
				$grid->setTreeView(
					fn ($parentId) => $this->createTreeViewChildrenDataSource($parentId),
					fn ($item) => $this->treeViewItemHasChildren($item),
				);
				$grid->setTemplateFile(__DIR__ . '/DataGridTree.latte');
			}
		});
	}

	protected function isTreeView(): bool
	{
		return $this->treeViewParentProperty !== null;
	}

	protected function createTreeViewChildrenDataSource(mixed $parentId): mixed
	{
		$parent = $this->createQueryObject()->byId($parentId)->fetchOne();

		$queryObject = $this->createQueryObject();
		$this->initQueryObject($queryObject);
		$queryObject->by($this->treeViewParentProperty, $parent);

		return $this->getQueryObjectDataSourceFactory()->create($queryObject);
	}

	protected function treeViewItemHasChildren(object $item): bool
	{
		return $this->createQueryObject()->by($this->treeViewParentProperty, $item)->count() > 0;
	}

	protected function createQueryObject(): QueryObject
	{
		return $this->getDic()->getByType($this->getQueryObjectFactoryClass())->create();
	}

	protected function getDic(): Container
	{
		return $this->autowirePropertiesLocator;
	}

	/**
	 * @throws DatagridException
	 * @throws Exception
	 */
	final protected function createComponentGrid(): DataGrid
	{
		/** @var DataGrid $grid */
		$grid = new ($this->getDataGridClass())();
		$grid->setTranslator($this->getTranslator());
		$grid->setEntityManager($this->getEntityManager());
		$grid->setExporter($this->exporter, $this->excelExportGenerator, $this->csvExportGenerator);
		$grid->setGridFilterQueryFactory($this->getGridFilterQueryFactory());
		$grid->setOuterFilterRendering();
		$grid->setEmail($this->getEmail());
		$grid->setGridName($this->getGridName());

		$this->setGridDataSource($grid);

		if ($this->allowEdit() && (!$this->allowEdit()->acl || $this->getSecurityUser()->isAllowed($this->allowEdit()->acl))) {
			$grid->addAction('edit', '')
				->setIcon('edit')
				->setTitle($this->getTranslator()->translate('ublaboo_datagrid.edit'))
				->setClass('ajax datagrid-edit');
		}

		if ($this->allowDelete() && (!$this->allowDelete()->acl || $this->getSecurityUser()->isAllowed($this->allowDelete()->acl))) {
			$grid->addAction('delete', $this->getTranslator()->translate('ublaboo_datagrid.delete.label'), 'delete!')
				->setIcon('trash')
				->setClass('ajax datagrid-delete')
				->setConfirmation(new StringConfirmation($this->getTranslator()->translate('ublaboo_datagrid.delete.confirm')));
		}

		$grid->setSortableHandler($this->getName() . '-sortRows!');

		$grid->setParentTemplate($this->getTemplateFile());

		return $grid;
	}

	public function getYesNoOptions(): array
	{
		$translator = $this->getTranslator();
		return [
			'1' => $translator->translate('ublaboo_datagrid.yes'),
			'0' => $translator->translate('ublaboo_datagrid.no'),
		];
	}

	public function getGrid(): DataGrid
	{
		return $this['grid'];
	}

	protected function setGridDataSource(DataGrid $grid): void
	{
		$queryObject = $this->createQueryObject();
		$this->initQueryObject($queryObject);

		if ($this->isTreeView()) {
			$queryObject->by($this->treeViewParentProperty, null);
		}

		$queryObjectDataSource = $this->getQueryObjectDataSourceFactory()->create($queryObject);
		if ($this->getDataSourceFilterCallback()) {
			$queryObjectDataSource->setFilterCallback($this->getDataSourceFilterCallback());
		}
		$grid->setDataSource($queryObjectDataSource);
	}

	protected function initQueryObject($queryObject): void
	{
	}

	public function render(): void
	{
		$this->getTemplate()->templateFile = $this->getTemplateFile();
		$this->getTemplate()->setFile(__DIR__ . '/BaseGrid.latte')->render();
	}

	protected function getDataSourceFilterCallback(): ?Closure
	{
		return null;
	}

	/**
	 * @throws AbortException
	 * @throws ReflectionException
	 * @throws NonUniqueResultException
	 * @throws InvalidLinkException
	 */
	final public function handleEdit(int $id): void
	{
		if (!$this->allowEdit()) {
			$this->getPresenter()->error();
		}

		if ($this->allowEdit()->acl && !$this->getSecurityUser()->isAllowed($this->allowEdit()->acl)) {
			$this->getPresenter()->error();
		}
		
		if (str_ends_with($this->allowEdit()->redirect, '!')) {
			$methodName = rtrim('handle' . ucfirst($this->allowEdit()->redirect), '!');

			try {
				$this->getPresenter()->{$methodName}($id);
			} catch (InvalidLinkException|TypeError) {
				$queryObject = $this->createQueryObject();
				$this->initQueryObject($queryObject);
				if (!$row = $queryObject->byId($id)->getQuery()->getOneOrNullResult()) {
					$this->getPresenter()->error();
				}
				if (is_array($row)) {
					$entity = $row[0];
				} else {
					$entity = $row;
				}
				$this->getPresenter()->{$methodName}($entity);
			}
		} else {
			// because of "Argument $order passed to App\Modules\SystemModule\Orders\OrdersPresenter::actionEdit() must be App\Model\Entity\Order, integer given."
			// method Presenter::argsToParams doesn't respect router
			try {
				$this->getPresenter()->redirect($this->allowEdit()->redirect, $id);
			} catch (InvalidLinkException) {
				$queryObject = $this->createQueryObject();
				$this->initQueryObject($queryObject);
				$this->getPresenter()->redirect($this->allowEdit()->redirect, $queryObject->byId($id)->fetchOne());
			}
		}
	}

	/**
	 * @throws ReflectionException
	 * @throws Exception
	 */
	public function handleSortRows(): void
	{
		$itemId = $this->getParameter('item_id');
		$nextId = $this->getParameter('next_id');
		$previousId = $this->getParameter('prev_id');
		$parentId = $this->getParameter('parent_id');
		$item = $this->createQueryObject()->byId($itemId)->fetchOneOrNull();
		$parent = $this->isTreeView() && $parentId ? $this->createQueryObject()->byId($parentId)->fetchOneOrNull() : null;
		$previous = $previousId ? $this->createQueryObject()->byId($previousId)->fetchOneOrNull() : null;
		$next = !$previousId && $nextId ? $this->createQueryObject()->byId($nextId)->fetchOneOrNull() : null;

		// záznam mezitím někdo smazal; přesměrování načte grid se skutečnými řádky
		if (
			!$item
			|| ($this->isTreeView() && $parentId && !$parent)
			|| ($previousId && !$previous)
			|| (!$previousId && $nextId && !$next)
		) {
			$this->getPresenter()->flashMessageError('ublaboo_datagrid.delete.not_found');
			$this->getPresenter()->redirect('this');
		}

		$parentChanged = false;

		if ($this->isTreeView()) {
			$getter = 'get' . ucfirst($this->treeViewParentProperty);
			$setter = 'set' . ucfirst($this->treeViewParentProperty);
			$parentChanged = $item->$getter() !== $parent;
			$item->$setter($parent);
		}

		$item->setPosition(static::getSortRowsPosition($item->getPosition(), $previous?->getPosition(), $next?->getPosition(), $parentChanged));
		$this->getEntityManager()->flush();
	}

	/**
	 * Nova pozice pretazeneho radku: za predchozi radek (prev), a kdyz je radek prvni, pred nasledujici (next).
	 *
	 * Gedmo Sortable pri presunu v ramci skupiny posune radky mezi starou a novou pozici o jedno misto. Pri presunu
	 * dolu se tak predchozi radek posune nahoru a pretazeny radek patri na jeho puvodni pozici, ne o jedno dal
	 * (obdobne next pri presunu dolu bez predchoziho radku). Kdyz radek prechazi do jine skupiny (ve stromu pod jineho
	 * rodice), jeho stara pozice se s pozicemi nove skupiny nesrovnava: patri za predchozi radek (prev + 1), nebo na
	 * misto nasledujiciho (next).
	 */
	protected static function getSortRowsPosition(int $itemPosition, ?int $previousPosition, ?int $nextPosition, bool $groupChanged): int
	{
		if ($previousPosition !== null) {
			$position = $groupChanged || $previousPosition < $itemPosition
				? $previousPosition + 1
				: $previousPosition;
		} elseif ($nextPosition !== null) {
			$position = !$groupChanged && $nextPosition > $itemPosition
				? $nextPosition - 1
				: $nextPosition;
		} else {
			$position = 0;
		}

		return max(0, $position);
	}

	/**
	 * @throws BadRequestException
	 * @throws ReflectionException
	 * @throws NonUniqueResultException
	 * @throws Exception
	 */
	final public function handleDelete($id): void
	{
		if (!$this->allowDelete()) {
			$this->getPresenter()->error();
		}

		if ($this->allowDelete()->acl && !$this->getSecurityUser()->isAllowed($this->allowDelete()->acl)) {
			$this->getPresenter()->error();
		}

		$queryObject = $this->createQueryObject();
		$this->initQueryObject($queryObject);
		// smazaný nebo nedostupný záznam: dvojklik na Smazat, nebo grid ze starší záložky
		if (!$row = $queryObject->byId($id)->getQuery()->getOneOrNullResult()) {
			$this->getPresenter()->flashMessageError('ublaboo_datagrid.delete.not_found');
			return;
		}
		if (is_array($row)) {
			$entity = $row[0];
		} else {
			$entity = $row;
		}

		if ($this->allowDelete()->onDelete && !($this->allowDelete()->onDelete)($entity)) {
			return;
		}

		if ($this->getEntityManager()->isPossibleToDeleteEntity($entity)) {
			$this->getEntityManager()->remove($entity);
			$this->getEntityManager()->flush();
			$this->getPresenter()->flashMessageSuccess('ublaboo_datagrid.delete.done');
		} else {
			$this->getPresenter()->flashMessageError('ublaboo_datagrid.delete.in_use');
		}
	}

	final public function addFilterQuery(DataGrid $grid): void
	{
		$grid->addFilterText('q', '')
			->setTemplate('datagrid_filter_q.latte')
			->setCondition(function ($query, $value) {
				$query->byQuery($value);
			});
	}

	/**
	 * Fulltext search over a column with a FULLTEXT index, the query object has to
	 * implement ADT\DoctrineComponents\QueryObject\Filters\SearchFulltextFilter.
	 *
	 * @param string $column column with a FULLTEXT index, optionally a path over relations (eg. "location.searchString")
	 * @throws DatagridException
	 */
	final public function addFilterFulltext(DataGrid $grid, string $column, string $key = 'search'): FilterText
	{
		$filter = $grid->addFilterText($key, '', [$column]);
		$filter->setCondition(function (SearchFulltextFilter $query, $value) use ($column) {
			$query->searchFulltext($column, (string) $value);
		});

		return $filter;
	}

	protected function allowEdit(): ?EditParams
	{
		return null;
	}

	protected function allowDelete(): ?DeleteParams
	{
		return null;
	}

	/**
	 * @throws DatagridException
	 */
	protected function addIsActive(DataGrid $grid): void
	{
		if ($this->withoutIsActiveColumn) {
			$grid->setIsActiveValue(false);
			return;
		}

		$class = $this->createQueryObject()->getEntityClass();
		$metadata = $this->getEntityManager()->getClassMetadata($class);

		if (
			isset($grid->getColumns()['isActive'])
			|| !$metadata->hasField('isActive')
		) {
			$grid->setIsActiveValue(false);
			return;
		}

		$i = 1;
		$order = [];

		foreach ($grid->getColumns() as $key => $column) {
			if ($i === 2) {
				$order[] = 'isActive';
			}

			$order[] = $key;
			$i++;
		}
		if (count($order) === 1) {
			$order[] = 'isActive';
		}

		$grid->addColumnText('isActive', 'ublaboo_datagrid.is_active.label');
		$grid->setColumnsOrder($order);
		$grid->addIsActiveSwitcher();

		if ($grid->getIsActiveValue()) {
			$grid->getColumns()['isActive']
				->addCellAttributes(['class' => 'd-none']);
		}
	}

	/**
	 * @throws Exception
	 */
	public function handleDeleteGridFilter(): void
	{
		if (!$gridFilter = $this->getGridFilterQueryFactory()->create()->byId($this->getParameter('deleteId'))->fetchOneOrNull()) {
			$this->error();
		}

		$this->getEntityManager()->remove($gridFilter);
		$this->getEntityManager()->flush();
		$this->getPresenter()->flashMessageSuccess('ublaboo_datagrid.delete.done');

		$this->getGrid()->handleResetAdvancedFilter();
	}

	public function getGridName(): string
	{
		return $this->getPresenter()->getName() . '-' . $this->getName();
	}

	protected function getTemplateFile(): ?string
	{
		return null;
	}
}
