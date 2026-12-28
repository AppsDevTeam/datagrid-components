<?php

declare(strict_types=1);

namespace ADT\Datagrid\Component;

use ADT\Datagrid\Model\Export\CsvExportGenerator;
use ADT\Datagrid\Model\Export\ExcelExportGenerator;
use ADT\Datagrid\Model\Export\GeneratorHelper;
use ADT\Exporter\Model\Service\Exporter;
use ADT\Exporter\Model\Service\ExportRequest;
use ADT\Exporter\Model\Service\ExportSection;
use ADT\Datagrid\Model\Export\Excel\ExportExcel;
use ADT\Datagrid\Model\Export\Excel\Model\ExcelDataModel;
use ADT\Datagrid\Model\Queries\GridFilterQueryFactory;
use ADT\DoctrineComponents\EntityManager;
use ADT\DoctrineComponents\QueryObject\Filters\IsActiveFilter;
use ADT\DoctrineComponents\QueryObject\QueryObject;
use ADT\DoctrineComponents\QueryObject\QueryObjectByMode;
use ADT\DoctrineComponents\QueryObject\QueryObjectInterface;
use ADT\Forms\BootstrapFormRenderer;
use ADT\Datagrid\Filter\FilterPeriod;
use ADT\Datagrid\Filter\FilterSwitcher;
use ADT\QueryObjectDataSource\QueryObjectDataSource;
use ADT\Utils\Utils;
use Contributte\Datagrid\Column\ColumnDateTime;
use Contributte\Datagrid\Column\ColumnNumber;
use Contributte\Datagrid\Components\DatagridPaginator\DatagridPaginator as ContributteDatagridPaginator;
use Contributte\Datagrid\Exception\DatagridException;
use Contributte\Datagrid\Export\Export;
use ADT\Datagrid\Model\Export\Csv\ExportCsv;
use Contributte\Datagrid\Filter\Filter;
use Contributte\Datagrid\Row;
use Contributte\Datagrid\Filter\FilterMultiSelect;
use Contributte\Datagrid\Filter\FilterSelect;
use Contributte\Datagrid\Utils\ArraysHelper;
use DateTimeInterface;
use Nette;
use Nette\Application\Responses\FileResponse;
use Nette\Application\UI\Form;
use Nette\Utils\DateTime;
use Nette\Utils\Json;
use Nette\Utils\JsonException;

class DataGrid extends \Contributte\Datagrid\Datagrid
{
	const string SELECTED_GRID_FILTER_KEY = 'advancedFilterId';

	public const string TEMPLATE_DEFAULT = 'DataGrid.latte';

	public const array ACTION_NOT_DROPDOWN_ITEM = [
		'ajax datagrid-edit'
	];

	/**
	 * Datagrid dává sloupci třídu `col-<klíč>` a `col-action` / `col-checkbox` patří sloupcům, které kreslí šablona
	 * (akce řádku, zaškrtávátka). Sloupec s tlačítky pod klíčem `action` je záměrný, filtr na něm ale znamená
	 * datový sloupec a jeho panel v hlavičce nejde zavřít.
	 */
	public const array RESERVED_COLUMN_KEYS = ['action', 'checkbox'];

	private const int RENDERED_EXPORT_BATCH_SIZE = 500;

	/** Nejvíc řádků exportu, který se renderuje v requestu - viz exportRenderedQuery(). */
	protected int $renderedExportLimit = 10000;

	protected GridFilterQueryFactory $gridFilterQueryFactory;
	protected EntityManager $em;
	protected Exporter $exporter;
	protected ExcelExportGenerator $excelExportGenerator;
	protected CsvExportGenerator $csvExportGenerator;
	protected string $templateType = self::TEMPLATE_DEFAULT;
	protected array $classes = [];
	protected array $htmlDataAttributes = [];
	protected bool $actionsToDropdown = true;
	protected bool $showTableFoot = true;
	protected bool $rememberState = false;
	protected string $gridName;
	protected string $email;
	private bool $isActiveValue = true;
	private array $switcherValues = [];
	protected ?string $parentTemplate = null;
	protected bool $infiniteScroll = false;
	protected ?int $infinityPage = null;

	protected ?bool $hasMoreRows = null;

	protected bool $isRenderingRows = false;

	public function getSessionData(?string $key = null, mixed $defaultValue = null): array
	{
		return [];
	}

	public function isActionsToDropdown(): bool
	{
		return $this->actionsToDropdown;
	}

	public function setActionsToDropdown($actionsToDropdown): static
	{
		$this->actionsToDropdown = $actionsToDropdown;
		return $this;
	}

	public function getOriginalTemplateFile(): string
	{
		return __DIR__ . '/' . $this->templateType;
	}

	/**
	 * Get associative array of items_per_page_list
	 * @return array
	 */
	public function getItemsPerPageList(): array
	{
		$this->setItemsPerPageList([20, 50], false);
		return parent::getItemsPerPageList();
	}

	public function createComponentFilter(): Form
	{
		$form = parent::createComponentFilter();
		$form->setRenderer(new BootstrapFormRenderer($form));
		return $form;
	}

	public function createComponentPaginator(): DataGridPaginator
	{
		$component = new DataGridPaginator(
			$this->getTranslator(),
			static::$iconPrefix,
		);
		$paginator = $component->getPaginator();
		$paginator->setPage($this->page);
		$paginator->setItemsPerPage($this->getPerPage());

		return $component;
	}

	public function getPaginator(): ?ContributteDatagridPaginator
	{
		return $this->infiniteScroll ? null : parent::getPaginator();
	}

	public function setDataSource(mixed $source): static
	{
		parent::setDataSource($source);

		$dataSource = $this->dataModel->getDataSource();

		if ($dataSource instanceof QueryObjectDataSource) {
			$previousSortCallback = $dataSource->sortCallback;

			$dataSource->setSortCallback(function (...$args) use ($dataSource, $previousSortCallback): void {
				if (is_callable($previousSortCallback)) {
					$previousSortCallback(...$args);
				}

				if ($this->infiniteScroll && $this->isRenderingRows) {
					$this->applyInfiniteScrollWindow($dataSource);
				}
			});
		}

		return $this;
	}

	/**
	 * @throws DatagridException
	 */
	public function render(): void
	{
		$this->checkReservedColumnKeys();

		$selectedGridFilter = null;
		if ($this->isFilterActive(self::SELECTED_GRID_FILTER_KEY)) {
			$selectedGridFilter = $this->gridFilterQueryFactory
				->create()
				->byId($this->filter[self::SELECTED_GRID_FILTER_KEY])
				->fetchOne();
		}

		$this->template->selectedGridFilter = $selectedGridFilter;
		$this->template->actionsToDropdown = $this->actionsToDropdown;
		$this->template->translator = $this->translator;
		$this->template->gridClasses = $this->classes;
		$this->template->gridHtmlDataAttributes = $this->htmlDataAttributes;
		$this->template->showTableFoot = $this->showTableFoot;
		$this->template->toolbarButons = $this->toolbarButtons;
		$this->template->isActiveValue = $this->isActiveValue;
		$this->template->switcherValues = $this->switcherValues;
		$this->template->exportsBelowFilters = $this->areExportsBelowFilters();
		$this->template->gridFilters = $this->gridFilterQueryFactory->create()->byGrid($this->gridName)->fetch();
		$this->template->parentTemplate = $this->parentTemplate;
		$this->template->infiniteScroll = $this->infiniteScroll;
		$this->template->infinityPage = $this->getInfinityPage();
		$this->template->periodFilters = $this->getPeriodFilters();

		$this->isRenderingRows = true;
		try {
			parent::render();
		} finally {
			$this->isRenderingRows = false;
		}
	}

	public function setInfiniteScroll(bool $infiniteScroll): static
	{
		$this->infiniteScroll = $infiniteScroll;
		return $this;
	}

	public function isInfiniteScroll(): bool
	{
		return $this->infiniteScroll;
	}

	public function handleLoadMore(int $page): void
	{
		$this->infinityPage = $page + 1;
		$this->redrawControl('tbody');
		$this->redrawControl('pagination');
	}

	public function showLoadMoreButton(): bool
	{
		return $this->hasMoreRows === true;
	}

	protected function getInfinityPage(): int
	{
		return $this->infinityPage ?? 1;
	}

	protected function applyInfiniteScrollWindow(QueryObjectDataSource $dataSource): void
	{
		$perPage = $this->getPerPage();

		if (!is_int($perPage)) {
			return;
		}

		$window = $perPage * $this->getInfinityPage();

		$dataSource->limit(0, $window + 1);
		$rows = $dataSource->getData();

		$this->hasMoreRows = count($rows) > $window;

		$dataSource->setData(array_slice($rows, 0, $window));
	}

	public function isSearchActive(): bool
	{
		foreach ($this->filter as $key => $value) {
			if ($key === 'isActive' || isset($this->switcherValues[$key])) {
				continue;
			}

			if (($this->filters[$key] ?? null) instanceof FilterPeriod) {
				continue;
			}

			if (!$this->isFilterValueEmpty($value)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Obdobi s $alwaysApply musi mit hodnotu vzdy - filtr bez hodnoty datagrid vubec
	 * neuplatni a dotaz by sel pres celou historii.
	 */
	public function assembleFilters(): array
	{
		foreach ($this->getPeriodFilters() as $_key => $_filter) {
			if ($_filter->isAlwaysApplied() && $this->isFilterValueEmpty($this->filter[$_key] ?? null)) {
				$this->filter[$_key] = ['range' => $_filter->getDefaultRangeText()];
			}
		}

		return parent::assembleFilters();
	}

	private function isFilterValueEmpty(mixed $value): bool
	{
		return is_iterable($value)
			? ArraysHelper::testEmpty($value)
			: ($value === '' || $value === null || $value === false);
	}

	/**
	 * @return array<string, FilterPeriod>
	 */
	protected function getPeriodFilters(): array
	{
		return array_filter($this->filters, fn (Filter $filter) => $filter instanceof FilterPeriod);
	}

	/**
	 * Kdyby v hornim radku zustal jen export, vykresli se az pod filtry, tesne nad tabulkou.
	 */
	protected function areExportsBelowFilters(): bool
	{
		if (!$this->exports || isset($this->filters['search']) || isset($this->filters['advancedSearch'])) {
			return false;
		}

		foreach (array_keys($this->switcherValues) as $_switcherKey) {
			if (isset($this->filters[$_switcherKey])) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Query object s filtry, hledáním a řazením gridu bez načtení řádků - export na pozadí si z něj vezme ID
	 * (adt/exporter, ExportSection).
	 *
	 * @throws DatagridException
	 */
	public function getFilteredQueryObject(): QueryObjectInterface
	{
		$dataSource = $this->dataModel?->getDataSource();
		if (!$dataSource instanceof QueryObjectDataSource) {
			throw new DatagridException('Grid nemá zdroj dat nad query objektem.');
		}

		$dataSource->filter($this->assembleFilters());
		// výchozí řazení (setDefaultSort) datagrid nastaví až při vykreslení a starém exportu (onRender, onExport)
		$this->findDefaultSort();
		$dataSource->sort($this->createSorting($this->sort, $this->sortCallback));

		return $dataSource->getQueryObject();
	}

	/**
	 * @throws DatagridException
	 */
	public function handleExport($id): void
	{
		if (!isset($this->exports[$id])) {
			throw new Nette\Application\ForbiddenRequestException;
		}

		if ($this->dataModel === null) {
			throw new DatagridException('You have to set a data source first.');
		}

		if ($this->columnsExportOrder !== []) {
			$this->setColumnsOrder($this->columnsExportOrder);
		}

		$export = $this->exports[$id];

		// Export s vlastním callbackem (addExportCallback) si data zpracuje sám, exporter by callback obešel
		if (!$export instanceof ExportExcel && !$export instanceof \Contributte\Datagrid\Export\ExportCsv) {
			parent::handleExport($id);
			return;
		}

		ini_set('memory_limit', '1G');

		$dataSource = $this->dataModel->getDataSource();
		if ($dataSource instanceof QueryObjectDataSource) {
			$this->dataModel->onAfterFilter[] = function() use ($dataSource, $export) {
				$queryObject = $dataSource->getQueryObject();

				// Grid nad pocitanymi skalary (vlastni select, radek = pole) nema entity, ktere by
				// export mohl znovu nacist podle ID - sloupce jako soucty ci per-sklad hodnoty na
				// entite neexistuji a rekonstruovane sloupce bez rendereru by na nich spadly
				// (PropertyAccessor). Takovy grid se exportuje pres vyrenderovane radky (viz
				// exportRenderedItems). Pozna se peekem prvniho radku - entitni hydratace vraci
				// objekty, skalarni pole. Radky se pak ctou az z data source po sort callbacku,
				// ne primo z query objektu: grid jim v nem muze dopocitat sloupce (setData).
				$peek = $queryObject->fetch(1);
				if ($peek !== [] && is_array(reset($peek))) {
					return;
				}

				if (!$this->exporter->canReload($queryObject)) {
					$this->exportRenderedQuery($dataSource, $export);
				}

				$this->sendExport($export, $queryObject, array_map(function ($column) {
					return [
						'name' => $column->getName(),
						'column' => $column->getColumn(),
						'class' => get_class($column),
					];
				}, $this->columns));
			};
		}

		/**
		 * Invoke possible events
		 */
		$this->onExport($this);

		if ($export->isFiltered()) {
			$sort = $this->sort;
			$filter = $this->assembleFilters();
		} else {
			$sort = [$this->primaryKey => 'ASC'];
			$filter = [];
		}

		$items = $this->dataModel->filterData(
			null,
			$this->createSorting($sort, $this->sortCallback),
			$filter
		);

		// Skalarni grid nad query objektem a jiny zdroj nez query object (pole, vlastni data
		// source) - ten se znovu nacist neda
		$this->exportRenderedItems($items, $export);
	}

	/**
	 * Export pres vyrenderovane radky: skutecnymi sloupci gridu vcetne rendereru, exporteru se
	 * predaji jako raw rows (ulozi se primo do provozniho zaznamu, background uz nic
	 * nedopocitava). Audit i doruceni beze zmeny.
	 */
	private function exportRenderedItems(iterable $items, Export $export): never
	{
		$rows = [];
		foreach ($items as $_item) {
			$rows[] = new Row($this, $_item, $this->primaryKey);
		}
		$excelDataModel = new ExcelDataModel($rows, $this->columns, $this->getTranslator());

		$this->sendExport($export, $excelDataModel->getSimpleData(false), $excelDataModel->getHeader());
	}

	/**
	 * Export dotazu nad jiným EntityManagerem, než má exporter (např. oddělené úložiště logů). Podle ID by
	 * řádky hledal ve své databázi a soubor by vyšel prázdný, proto dostane řádky už vyrenderované.
	 *
	 * Renderuje se v requestu (renderery sloupců jinde nejsou), proto strop. Po dávkách, ať v paměti
	 * nezůstanou všechny entity - řádek logu může nést celý payload.
	 */
	private function exportRenderedQuery(QueryObjectDataSource $dataSource, Export $export): never
	{
		$queryObject = $dataSource->getQueryObject();

		if ($queryObject->fetch(1, $this->renderedExportLimit) !== []) {
			$this->getPresenter()->flashMessageWarning($this->getTranslator()->translate(
				'ublaboo_datagrid.export.too_large',
				['limit' => number_format($this->renderedExportLimit, 0, ',', ' ')],
			));
			$this->redirect('this');
		}

		$ids = $rows = $batch = [];
		$renderBatch = function () use ($dataSource, $queryObject, &$ids, &$rows, &$batch): void {
			// renderer si může sáhnout pro načtené řádky do data source (popisky jedním dotazem pro všechny)
			$dataSource->setData($batch);
			$items = array_map(fn(object $item) => new Row($this, $item, $this->primaryKey), $batch);
			foreach ((new ExcelDataModel($items, $this->columns, $this->getTranslator()))->getSimpleData(false) as $_row) {
				$rows[] = $_row;
			}
			foreach ($items as $_item) {
				$ids[] = $_item->getId();
			}
			$batch = [];
			$queryObject->getEntityManager()->clear();
		};

		foreach ($queryObject->getQuery()->setMaxResults($this->renderedExportLimit)->toIterable() as $_item) {
			$batch[] = $_item;
			if (count($batch) === self::RENDERED_EXPORT_BATCH_SIZE) {
				$renderBatch();
			}
		}
		if ($batch !== []) {
			$renderBatch();
		}

		$header = (new ExcelDataModel([], $this->columns, $this->getTranslator()))->getHeader();
		$this->sendExport($export, $rows, array_combine(array_keys($this->columns), $header), $queryObject, $ids);
	}

	/**
	 * @param list<int|string>|null $ids ID záznamů v pořadí řádků, když jsou $source vyrenderované řádky $query
	 */
	private function sendExport(Export $export, mixed $source, array $columns, ?QueryObject $query = null, ?array $ids = null): never
	{
		// audit + doruceni resi adt/exporter (ExportLog vznika VZDY;
		// nad syncRowLimit background + e-mail). Filtry se nepredavaji
		// - audit si je vezme z DQL query objektu, ktera skutecne bezi
		$exportRecord = $this->exporter->export(new ExportRequest(
			identifier: $this->gridName,
			// nazev sekce = nazev sheetu = zaklad nazvu souboru: uzivatel
			// stahne product_....xlsx a najde v nem list "product"
			sections: new ExportSection(GeneratorHelper::baseName($this->gridName), $source, $columns, query: $query, ids: $ids),
			generator: $export instanceof \Contributte\Datagrid\Export\ExportCsv && !$export instanceof \ADT\Datagrid\Model\Export\Excel\ExportExcel
				? $this->csvExportGenerator
				: $this->excelExportGenerator,
			email: $this->email,
		));

		if ($exportRecord->isInBackground()) {
			$this->getPresenter()->flashMessageInfo('Export will be processed in background and sent to your email when finished.');
			$this->redirect('this');
		}

		$this->getPresenter()->sendResponse(new FileResponse($this->exporter->getFilePath($exportRecord), $exportRecord->getFileName()));
	}

	/**
	 * Pridáva gridu class
	 */
	public function addClasses(array|string $classes): void
	{
		if (!is_array($classes)) {
			$this->classes[] = $classes;
		} else {
			$this->classes = array_merge($this->classes, $classes);
		}
	}

	/**
	 * Pridáva gridu data-attributy
	 */
	public function addHtmlDataAttribute(array|string $attr): void
	{
		if (!is_array($attr)) {
			$this->htmlDataAttributes[] = $attr;
		} else {
			$this->htmlDataAttributes = array_merge($this->htmlDataAttributes, $attr);
		}
	}

	public function showTableFoot(bool $bool): static
	{
		$this->showTableFoot = $bool;
		return $this;
	}

	public function addFilterCheckbox(string $key, string $name, ?string $column = null): \ADT\Datagrid\Filter\FilterCheckbox
	{
		$this->addFilterCheck($key);

		return $this->filters[$key] = new \ADT\Datagrid\Filter\FilterCheckbox($this, $key, $name, $column ?? $key);
	}

	/**
	 * Skryté sloupce si grid pamatuje v session, kterou knihovna zakládá při připojení k presenteru. BaseGrid ale
	 * grid nastavuje v initGrid() až po připojení, proto se session doplní tady.
	 */
	public function setColumnsHideable(bool $columnsHideable = true): self
	{
		parent::setColumnsHideable($columnsHideable);

		$presenter = $this->getPresenterIfExists();
		if ($columnsHideable && $presenter && !isset($this->gridSession)) {
			$this->gridSession = $presenter->getSession($this->getSessionSectionName());
		}

		return $this;
	}

	public function addFilterText(string $key, string $name, array|string|null $columns = null): \Contributte\Datagrid\Filter\FilterText
	{
		$columns = $columns === null ? [$key] : (is_string($columns) ? [$columns] : $columns);
		$this->addFilterCheck($key);

		return $this->filters[$key] = new \ADT\Datagrid\Filter\FilterText($this, $key, $name, $columns);
	}

	public function addFilterSelect(string $key, string $name, array $options, ?string $column = null): FilterSelect
	{
		$this->addFilterCheck($key);

		return $this->filters[$key] = new \ADT\Datagrid\Filter\FilterSelect($this, $key, $name, $options, $column ?? $key);
	}

	public function addFilterMultiSelect(
		string $key,
		string $name,
		array $options,
		?string $column = null,
	): FilterMultiSelect {
		return parent::addFilterMultiSelect($key, $name, $options, $column)
			->setAttribute('class', []);
	}

	/**
	 * @throws DatagridException
	 */
	private function checkReservedColumnKeys(): void
	{
		foreach (self::RESERVED_COLUMN_KEYS as $key) {
			if (isset($this->columns[$key], $this->filters[$key])) {
				throw new DatagridException(sprintf(
					'Datagrid column [%1$s] has a filter, but its key is reserved: the column gets the class col-%1$s '
					. 'of the grid\'s own column. Use another key for the column and the filter and pass the property '
					. 'as the column argument, e.g. addColumnText(\'%1$sValue\', $name, \'%1$s\').',
					$key,
				));
			}
		}
	}

	public function addColumnDateTime(string $key, string $name, ?string $column = null): ColumnDateTime
	{
		return parent::addColumnDateTime($key, $name, $column)->setFormat('j. n. Y G:i')->setAlign('left');
	}

	public function addColumnNumber(string $key, string $name, ?string $column = null): ColumnNumber
	{
		return parent::addColumnNumber($key, $name, $column)->setAlign('left');
	}

	public function addFilterSelectMonth(string $key, string $name): FilterSelect|Filter
	{
		return $this->addFilterSelect($key, $name, [
			1 => $this->getTranslator()->translate('ublaboo_datagrid.month.january'),
			2 => $this->getTranslator()->translate('ublaboo_datagrid.month.february'),
			3 => $this->getTranslator()->translate('ublaboo_datagrid.month.march'),
			4 => $this->getTranslator()->translate('ublaboo_datagrid.month.april'),
			5 => $this->getTranslator()->translate('ublaboo_datagrid.month.may'),
			6 => $this->getTranslator()->translate('ublaboo_datagrid.month.june'),
			7 => $this->getTranslator()->translate('ublaboo_datagrid.month.july'),
			8 => $this->getTranslator()->translate('ublaboo_datagrid.month.august'),
			9 => $this->getTranslator()->translate('ublaboo_datagrid.month.september'),
			10 => $this->getTranslator()->translate('ublaboo_datagrid.month.october'),
			11 => $this->getTranslator()->translate('ublaboo_datagrid.month.november'),
			12 => $this->getTranslator()->translate('ublaboo_datagrid.month.december'),
		])->setCondition(function () {});
	}

	public function addFilterSelectYear(string $key, string $name, ?string $maxYear = null): FilterSelect|Filter
	{
		if ($maxYear === null) {
			$maxYear = new DateTime()->format('Y');
		}

		$yearsRange = range($maxYear, 2022);

		return $this->addFilterSelect($key, $name, array_combine($yearsRange, $yearsRange))
			->setCondition(function () {
			});
	}

	public function addFilterSelectQuarter(string $key, string $name): FilterSelect|Filter
	{
		return $this->addFilterSelect($key, $name, [
			1 => 'I.',
			2 => 'II.',
			3 => 'III.',
			4 => 'IV.',
			'*' => 'I.-IV.'
		])->setCondition(function () {});
	}

	public function addExportCsv(
		string $text,
		string $csvFileName,
		string $outputEncoding = 'utf-8',
		string $delimiter = ';',
		bool $includeBom = false,
		bool $filtered = true
	): ExportCsv
	{
		// Vlastni ExportCsv misto parent::addExportCsv() kvuli ochrane proti formula
		// injection - viz Model\Export\FormulaGuard.
		$export = new ExportCsv($this, '', $csvFileName, $filtered, $outputEncoding, $delimiter, $includeBom);
		$this->addToExports($export)->setIcon('file-export');
		return $export;
	}

	/** Strop exportu dotazu nad jiným EntityManagerem, než má exporter; větší výběr grid odmítne. */
	public function setRenderedExportLimit(int $limit): static
	{
		$this->renderedExportLimit = $limit;
		return $this;
	}

	public function addExportExcel(
		string $text,
		string $fileName,
		bool   $filtered = true
	): ExportExcel
	{
		$export = new ExportExcel($this, $text, $fileName, $filtered);
		$this->addToExports($export)->setIcon('file-export')->setText('');
		return $export;
	}

	/**
	 * @throws DatagridException
	 */
	public function addIsActiveSwitcher(): void
	{
		$this->addSwitcher(
			'isActive',
			'ublaboo_datagrid.is_active.label',
			function (IsActiveFilter $query, $value) {
				if (!$value) {
					$query->disableIsActiveFilter();
				}
			},
			title: 'ublaboo_datagrid.is_active.title'
		);

		$this->isActiveValue = $this->switcherValues['isActive'];
	}

	/**
	 * @throws DatagridException
	 */
	public function addSwitcher(string $key, string $name, callable $callback, ?string $column = null, ?string $title = null, bool $defaultValue = true, bool $inAdvancedFilter = true): FilterSwitcher
	{
		$postRequest = $this->getPresenter()->getRequest()->getPost('filter');
		$switcher = $this->addFilterSwitcher($key, $name, $column)
			->setInAdvancedFilter($inAdvancedFilter)
			->setValue($defaultValue)
			->setCondition($callback);

		if ($title) {
			$switcher->addAttribute('title', $this->translator->translate($title));
		}

		$this->switcherValues[$key] = $defaultValue;

		if (
			(
				isset($this->params['filter'][$key])
				&&
				(
					$this->params['filter'][$key] === 'true'
					||
					$this->params['filter'][$key] === '1'
				)
			)
			||
			(isset($postRequest[$key]) && $postRequest[$key] === '1')
		) {
			$switcher
				->setValue(true)
				->setDefaultValue(true)
				->addAttribute('checked', 'checked');

			$this->switcherValues[$key] = true;

		} elseif (
			(
				isset($this->params['filter'][$key])
				&&
				(
					$this->params['filter'][$key] === 'false'
					||
					$this->params['filter'][$key] === '0'
				)
			)
			||
			(isset($postRequest[$key]) && $postRequest[$key] === '0')
		) {
			$this->switcherValues[$key] = false;
		}

		return $switcher;
	}

	/**
	 * @throws DatagridException
	 */
	public function addFilterSwitcher(
		string $key,
		string $name,
		?string $column = null
	): FilterSwitcher
	{
		$column ??= $key;

		$this->addFilterCheck($key);

		return $this->filters[$key] = new FilterSwitcher($this, $key, $this->translator->translate($name), $column);
	}

	/**
	 * $defaultPeriod je predvybrane obdobi (FilterPeriod::DAY az QUARTER), $alwaysApply
	 * omezi obdobi i bez aktivniho filtru - viz FilterPeriod::$alwaysApply. Obdobi vybrane
	 * uzivatelem plati i bez aktivniho filtru vzdy - viz FilterPeriod::isSelectedByUser().
	 *
	 * Proc vychozi obdobi samotny vypis neomezuje: obdobi je hlavne pojistka vykonu pro
	 * hledani, ne filtr pro prohlizeni. Logy byvaji v TimescaleDB rozdelene na casove chunky
	 * a starsi chunky jsou komprimovane. Vypis bez hledani (razeni od nejnovejsich a limit)
	 * sahne jen do nejnovejsiho chunku a je levny i bez omezeni, a vychozi obdobi by v nem
	 * jen schovalo starsi zaznamy. Hledani bez casoveho omezeni ale musi projit vsechny chunky
	 * vcetne komprimovanych, kde nejdou pouzit indexy a kazda davka se dekomprimuje - proto
	 * se pri aktivnim filtru vychozi obdobi uplatni. Obdobi vybrane uzivatelem omezeni jen
	 * zuzi (Timescale preskoci chunky mimo rozsah), takze plati vzdy.
	 *
	 * @throws DatagridException
	 */
	public function addFilterPeriod(
		string $key,
		string $name,
		?string $column = null,
		?string $defaultPeriod = null,
		bool $alwaysApply = false
	): FilterPeriod
	{
		$column ??= $key;

		$this->addFilterCheck($key);

		$filter = $this->filters[$key] = new FilterPeriod($this, $key, $this->translator->translate($name), $column);

		// pred predplnenim hodnoty filtru nize, aby se predplnilo uz vybrane obdobi
		if ($defaultPeriod !== null) {
			$filter->setDefaultPeriod($defaultPeriod);
		}

		$filter->setAlwaysApply($alwaysApply);

		$filter->setCondition(function (QueryObject $query, mixed $value) use ($column, $filter): void {
			if (!$filter->isAlwaysApplied() && !$filter->isSelectedByUser() && !$this->isSearchActive()) {
				return;
			}

			[$from, $to] = $filter->getRange();

			if ($from === null && $to === null) {
				return;
			}

			$query->by($column, [$from, $to], QueryObjectByMode::BETWEEN);
		});

		$postFilter = $this->getPresenter()->getRequest()->getPost('filter');
		if (!isset($this->filter[$key]) && !isset($postFilter[$key])) {
			$this->filter[$key] = ['range' => $filter->getDefaultRangeText()];
		}

		return $filter;
	}

	public function isFilterActive(?string $filter = null): bool
	{
		$filters = $filter ? [$filter => ($this->filter[$filter] ?? null)] : $this->filter;

		if (isset($filters['isActive']) && $filters['isActive'] === 'false') {
			$filters['isActive'] = null;
		}

		$is_filter = ArraysHelper::testTruthy($filters);

		return $is_filter || $this->forceFilterActive;
	}

	public function handleResetAdvancedFilter(): void
	{
		$searchFilter = $this->filter['search'] ?? null;
		$isActive = $this->filter['isActive'] ?? null;
		$this->handleResetFilter();
		if ($searchFilter) {
			$this->filter['isActive'] = $isActive;
			$this->filter['search'] = $searchFilter;
		}
	}

	public function handleSwitchIsActive()
	{
		$this->redirect('this', ['filter' => ['isActive' => 'false']]);
	}

	/**
	 * @throws DatagridException
	 */
	public function addFilterAjaxSelect(string $key, string $name, string $entityName, string $prompt, array|string|null $columns = null, ?callable $onAddToForm = null): FilterAjaxSelect
	{
		$columns = NULL === $columns ? [$key] : (is_string($columns) ? [$columns] : $columns);

		if (!is_array($columns)) {
			throw new DatagridException("Filter AjaxSelect can accept only array or string.");
		}

		$this->addFilterCheck($key);

		$filterAjaxSelect = new FilterAjaxSelect($this, $key, $name, $entityName, $prompt, $columns, $onAddToForm);
		$filterAjaxSelect->setAttribute('data-adt-select2', true);
		return $this->filters[$key] = $filterAjaxSelect;
	}

	public function addAdvancedFilteredSearch(): void
	{
		$this->addFilterSelect(static::SELECTED_GRID_FILTER_KEY, '', $this->getAdvancedFilterItems())
			->setPrompt('---')
			->setCondition(function (QueryObject $query, $value) {
				$this->applyAdvancedFilter($query, $this->gridFilterQueryFactory->create()->byGrid($this->gridName)->byId($value)->fetchOne()->getValue());
			});
		$this->addFilterText('advancedSearch', '')
			->setCondition(function (QueryObject $query, $value) {
				$this->applyAdvancedFilter($query, static::decodeAdvancedSearch($value));
			});
	}

	/**
	 * Hodnota pokrocileho filtru se predava v URL, takze v ni muze byt cokoliv - roboti
	 * a chybne odkazy sem posilaji obycejny text, ktery neni validni JSON. Nesmyslny
	 * vstup se proto ignoruje misto toho, aby cela stranka spadla na vyjimku.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function decodeAdvancedSearch(mixed $value): array
	{
		if (!is_string($value) || $value === '') {
			return [];
		}

		try {
			$decoded = Json::decode($value, forceArrays: true);
		} catch (JsonException) {
			return [];
		}

		if (!is_array($decoded)) {
			return [];
		}

		return array_values(array_filter(
			$decoded,
			fn ($item) => is_array($item)
				&& isset($item['label'], $item['operator'])
				&& is_string($item['label'])
				&& is_string($item['operator'])
				&& array_key_exists('value', $item)
		));
	}

	/**
	 * @throws DatagridException
	 */
	public function applyAdvancedFilter(QueryObject $query, array $advanceSearch): void
	{
		$seenValues = [];
		foreach ($advanceSearch as $key => $item) {
			$fieldValue = $item['value'];

			if (in_array($fieldValue, $seenValues)) {
				// Odstraníme duplicity
				unset($advanceSearch[$key]);
			} else {
				$seenValues[] = $fieldValue;
			}
		}
		$advanceSearch = array_values($advanceSearch);

		foreach ($advanceSearch as $searchFilter) {
			$day = null;
			$operatorMap = [
				'eq' => QueryObjectByMode::EQUALS,
				'ne' => QueryObjectByMode::NOT_EQUALS,
				'sw' => QueryObjectByMode::STARTS_WITH,
				'ct' => QueryObjectByMode::CONTAINS,
				'nct' => QueryObjectByMode::NOT_CONTAINS,
				'fw' => QueryObjectByMode::ENDS_WITH,
				'in' => QueryObjectByMode::IN_ARRAY,
				'null' => QueryObjectByMode::IS_NULL,
				'nn' => QueryObjectByMode::IS_NOT_NULL,
				'gt' => QueryObjectByMode::GREATER,
				'lt' => QueryObjectByMode::LESS,
				'bw' => QueryObjectByMode::BETWEEN,
				'nbw' => QueryObjectByMode::NOT_BETWEEN,
			];

			// Stejne jako cela hodnota filtru muze i nazev sloupce a operator prijit z URL,
			// takze nemusi odpovidat nicemu, co grid zna.
			if (!isset($operatorMap[$searchFilter['operator']], $this->filters[$searchFilter['label']])) {
				continue;
			}

			if (!empty($searchFilter['value2'])) {
				$value = [
					Utils::getDateTimeFromArray($searchFilter['value']) ?: $searchFilter['value'],
					Utils::getDateTimeFromArray($searchFilter['value2']) ?: $searchFilter['value2'],
				];
			} else {
				$value = Utils::getDateTimeFromArray($searchFilter['value']) ?: $searchFilter['value'];

				if ($value instanceof DateTimeInterface) {
					$day = $value;
					$value = $value->format('Y-m-d H:i:s');
				}

				if (isset($searchFilter['delimiter'])) {
					$value = explode($searchFilter['delimiter'], $value);
				}
			}

			if (
				Utils::realEmpty($value)
				&& !in_array($operatorMap[$searchFilter['operator']], [QueryObjectByMode::IS_NULL, QueryObjectByMode::IS_NOT_NULL])
			) {
				continue;
			}

			$label = $searchFilter['label'];
			$mode = $operatorMap[$searchFilter['operator']] ?? QueryObjectByMode::EQUALS;

			// Filtr typu 'date' nabizi jen datum bez casu, ale porovnava se proti sloupci,
			// ktery cas obvykle ma. Rovnost by tak sedla jen na zaznamy presne o pulnoci
			// (a nerovnost naopak na vsechny ostatni), proto z ni delame rozsah celeho dne.
			if (
				$day !== null
				&& in_array($mode, [QueryObjectByMode::EQUALS, QueryObjectByMode::NOT_EQUALS], true)
				&& $this->getFilter($label)->getType() === 'date'
			) {
				$value = [
					$day->format('Y-m-d 00:00:00'),
					$day->format('Y-m-d 23:59:59.999999'),
				];
				$mode = $mode === QueryObjectByMode::EQUALS
					? QueryObjectByMode::BETWEEN
					: QueryObjectByMode::NOT_BETWEEN;
			}

			// Ze stejneho duvodu konci rozsah 'je mezi' az koncem posledniho dne, jinak by
			// z nej vypadly vsechny zaznamy zadaneho dne "do".
			if (
				is_array($value)
				&& ($value[0] ?? null) instanceof DateTimeInterface
				&& ($value[1] ?? null) instanceof DateTimeInterface
				&& in_array($mode, [QueryObjectByMode::BETWEEN, QueryObjectByMode::NOT_BETWEEN], true)
				&& $this->getFilter($label)->getType() === 'date'
			) {
				$value = [
					$value[0]->format('Y-m-d 00:00:00'),
					$value[1]->format('Y-m-d 23:59:59.999999'),
				];
			}

			// without this line, I will get Typed property Contributte\Datagrid\Filter\Filter::$value must not be accessed before initialization
			$this->getFilter($label)->setValue($value);
			$column = array_keys($this->getFilter($label)->getCondition());

			if ($this->getFilter($label)->getConditionCallback()) {
				$this->getFilter($label)->getConditionCallback()($query, $value);
			} else {
				$query->by(
					(!empty($column) ? $column : $label),
					$value,
					$mode
				);
			}
		}
	}

	public function setGridFilterQueryFactory(GridFilterQueryFactory $queryFactory): static
	{
		$this->gridFilterQueryFactory = $queryFactory;
		return $this;
	}

	public function setExporter(Exporter $exporter, ExcelExportGenerator $excel, CsvExportGenerator $csv): static
	{
		$this->exporter = $exporter;
		$this->excelExportGenerator = $excel;
		$this->csvExportGenerator = $csv;
		return $this;
	}

	public const string PERIOD_FILTERS_SNIPPET = 'periodFilters';

	/**
	 * @param list<string> $snippets
	 * @return list<string>
	 */
	public function getReloadSnippets(array $snippets = []): array
	{
		if ($this->getPeriodFilters() && !in_array(self::PERIOD_FILTERS_SNIPPET, $snippets, true)) {
			$snippets[] = self::PERIOD_FILTERS_SNIPPET;
		}

		return $snippets;
	}

	public function reload(array $snippets = []): void
	{
		$snippets = $this->getReloadSnippets($snippets);

		if ($this->getPresenter()->isAjax()) {
			parent::reload($snippets);
		} else {
			$this->getPresenter()->redirect('this');
		}
	}

	public function getGridFilterFields(): array
	{
		$filters = $this->filters;
		unset ($filters['search']);
		unset ($filters['advancedSearch']);
		unset ($filters[static::SELECTED_GRID_FILTER_KEY]);

		$filters = array_filter($filters, fn (Filter $filter) => !$filter instanceof FilterPeriod
			&& !($filter instanceof FilterSwitcher && !$filter->isInAdvancedFilter()));

		$fields = [];
		foreach ($filters as $_filter) {
			$field = [
				'id' => $_filter->getKey(),
				'label' => $this->translator->translate($_filter->getName()),
				'type' => $_filter->getType(),
			];

			if ($_filter->getType() === 'select' || $_filter->getType() === 'multi-select') {
				$field['list'] = array_map(function ($value, $key) {
					return ['id' => $key, 'label' => $value];
				}, $this->filters[$_filter->getKey()]->getOptions(), array_keys($this->filters[$_filter->getKey()]->getOptions()));
			}

			$fields[] = $field;
		}

		return $fields;
	}

	public function setEntityManager(EntityManager $em): static
	{
		$this->em = $em;
		return $this;
	}

	public function setEmail(string $email): static
	{
		$this->email = $email;
		return $this;
	}

	public function setGridName(string $gridName): static
	{
		$this->gridName = $gridName;
		return $this;
	}

	public function getAdvancedFilterItems(): array
	{
		return $this->gridFilterQueryFactory->create()->byGrid($this->gridName)->fetchPairs('name', 'id');
	}

	public function setIsActiveValue($value): static
	{
		$this->isActiveValue = $value;
		return $this;
	}

	public function getIsActiveValue(): bool
	{
		return $this->isActiveValue;
	}

	public function setParentTemplate(?string $parentTemplate): static
	{
		$this->parentTemplate = $parentTemplate;
		return $this;
	}
}
