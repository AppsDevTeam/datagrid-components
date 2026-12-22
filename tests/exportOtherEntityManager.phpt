<?php

declare(strict_types=1);

use ADT\BackgroundQueue\BackgroundQueue;
use ADT\Datagrid\Component\DataGrid;
use ADT\Datagrid\Model\Export\CsvExportGenerator;
use ADT\Datagrid\Model\Export\ExcelExportGenerator;
use ADT\DoctrineComponents\EntityManager;
use ADT\DoctrineComponents\QueryObject\QueryObject;
use ADT\Exporter\Model\Entities\Export;
use ADT\Exporter\Model\Entities\ExportTrait;
use ADT\Exporter\Model\Service\DefaultExportMailFactory;
use ADT\Exporter\Model\Service\Exporter;
use ADT\Exporter\Model\Service\ExportFileStorage;
use ADT\QueryObjectDataSource\QueryObjectDataSource;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\Tools\SchemaTool;
use Nette\Application\AbortException;
use Nette\Application\LinkGenerator;
use Nette\Application\Request;
use Nette\Application\UI\Presenter;
use Nette\Localization\Translator;
use Nette\Mail\Mailer;
use Nette\Mail\Message;
use Tester\Assert;

/**
 * Grid nad jiným EntityManagerem, než má exporter (oddělené úložiště logů). Exporter by řádky podle ID
 * hledal ve své databázi a soubor by vyšel prázdný, bez stropu by navíc ID všech řádků zaplnila paměť.
 */

require __DIR__ . '/bootstrap.php';

#[ORM\Entity]
class OtherEmLog
{
	#[ORM\Id, ORM\Column]
	public int $id;

	#[ORM\Column]
	public string $url;

	public function getId(): int
	{
		return $this->id;
	}
}

#[ORM\Entity]
class OtherEmExport implements Export
{
	use ExportTrait;

	#[ORM\Id, ORM\Column, ORM\GeneratedValue]
	protected ?int $id = null;

	public function getId(): ?int
	{
		return $this->id;
	}
}

class OtherEmLogQuery extends QueryObject
{
	public function getEntityClass(): string
	{
		return OtherEmLog::class;
	}

	protected function setDefaultOrder(): void
	{
		$this->orderBy(['id' => 'DESC']);
	}
}

class OtherEmTranslator implements Translator
{
	public function translate(string|\Stringable $message, mixed ...$parameters): string
	{
		return $message . ($parameters ? json_encode($parameters[0], JSON_UNESCAPED_UNICODE) : '');
	}
}

class OtherEmPresenter extends Presenter
{
	public array $warnings = [];

	public function flashMessageWarning(string $message): void
	{
		$this->warnings[] = $message;
	}
}

class OtherEmGrid extends DataGrid
{
	public function redirect(string $destination, $args = []): never
	{
		throw new AbortException();
	}
}

class OtherEmStorage implements ExportFileStorage
{
	public ?Export $export = null;
	public string $sheet = '';

	public function attach(Export $export, string $tmpPath): void
	{
		$this->export = $export;
		$this->sheet = file_get_contents("zip://$tmpPath#xl/worksheets/sheet1.xml");
	}

	public function getLocalPath(Export $export): ?string
	{
		return __FILE__;
	}

	public function purge(Export $export): void
	{
	}
}

function createEntityManager(): EntityManager
{
	$config = new Configuration();
	$config->setMetadataDriverImpl(new class ([]) extends AttributeDriver {
		public function getAllClassNames(): array
		{
			return [OtherEmLog::class, OtherEmExport::class];
		}
	});
	$config->enableNativeLazyObjects(true);
	$em = new EntityManager(new Doctrine\ORM\EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config));
	(new SchemaTool($em))->createSchema([$em->getClassMetadata(OtherEmLog::class), $em->getClassMetadata(OtherEmExport::class)]);

	return $em;
}

/** @return array{OtherEmPresenter, OtherEmGrid, OtherEmStorage, list<int>} grid nad $rowCount logy; poslední jsou velikosti dávek viděné rendererem */
function export(int $rowCount, ?int $limit = null): array
{
	$logEm = createEntityManager();
	for ($id = 1; $id <= $rowCount; $id++) {
		$logEm->getConnection()->insert('OtherEmLog', ['id' => $id, 'url' => '/url-' . $id]);
	}

	$presenter = new OtherEmPresenter();
	(new ReflectionProperty(Presenter::class, 'request'))->setValue($presenter, new Request('Test', 'GET'));

	$storage = new OtherEmStorage();
	$exporter = new Exporter(
		createEntityManager(),
		(new ReflectionClass(BackgroundQueue::class))->newInstanceWithoutConstructor(),
		new class implements Mailer {
			public function send(Message $mail): void
			{
			}
		},
		(new ReflectionClass(DefaultExportMailFactory::class))->newInstanceWithoutConstructor(),
		$storage,
		(new ReflectionClass(LinkGenerator::class))->newInstanceWithoutConstructor(),
		syncRowLimit: 5000,
		downloadLink: 'Export:download',
	);

	$translator = new OtherEmTranslator();
	$grid = new OtherEmGrid();
	$grid->setTranslator($translator);
	$grid->setExporter($exporter, new ExcelExportGenerator($translator), new CsvExportGenerator($translator));
	$grid->setEmail('user@example.com');
	(new ReflectionProperty(DataGrid::class, 'gridName'))->setValue($grid, 'Logs-logGrid');
	if ($limit !== null) {
		$grid->setRenderedExportLimit($limit);
	}
	$presenter->addComponent($grid, 'grid');

	$dataSource = new QueryObjectDataSource(new OtherEmLogQuery($logEm));
	$grid->setDataSource($dataSource);
	$batches = [];
	$grid->addColumnText('url', 'URL')
		->setRenderer(function (OtherEmLog $log) use ($dataSource, &$batches) {
			$batches[$dataSource->getData()[0]->id] = count($dataSource->getData());
			return 'rendered ' . $log->url;
		});
	$grid->addExportExcel('Export', 'export.xlsx');

	try {
		$grid->handleExport((int) array_key_last((new ReflectionProperty($grid, 'exports'))->getValue($grid)));
	} catch (AbortException) {
	}

	return [$presenter, $grid, $storage, array_values($batches)];
}


test('soubor obsahuje vyrenderované řádky, záznam exportu jen ID', function () {
	[$presenter, , $storage] = export(3);

	Assert::same([], $presenter->warnings);
	preg_match_all('~<t[^>]*>([^<]*)</t>~', $storage->sheet, $m);
	Assert::same(['URL', 'rendered /url-3', 'rendered /url-2', 'rendered /url-1'], $m[1]);

	[$section] = $storage->export->getSections();
	Assert::same([3, 2, 1], $section['ids']);
	Assert::null($section['rows']);
	Assert::same(['URL'], $section['columns']);
});


test('řádky se renderují po dávkách a renderer vidí jen svoji', function () {
	[, , $storage, $batches] = export(1001);

	Assert::same([500, 500, 1], $batches);
	Assert::same(1002, substr_count($storage->sheet, '<row '));
});


test('výběr přesně na stropu projde, nad stropem se odmítne beze stopy', function () {
	[$presenter, , $storage] = export(3, 3);
	Assert::same([], $presenter->warnings);
	Assert::notNull($storage->export);

	[$presenter, , $storage, $batches] = export(4, 3);
	Assert::same(['ublaboo_datagrid.export.too_large{"limit":"3"}'], $presenter->warnings);
	Assert::null($storage->export);
	Assert::same([], $batches);
});


test('prázdný výběr dá soubor s hlavičkou', function () {
	[, , $storage] = export(0);

	Assert::same(1, substr_count($storage->sheet, '<row '));
});
