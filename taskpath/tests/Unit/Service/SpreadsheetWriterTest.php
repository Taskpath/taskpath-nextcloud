<?php

declare(strict_types=1);

namespace OCA\Taskpath\Tests\Unit\Service;

use OCA\Taskpath\Service\Busy;
use OCA\Taskpath\Service\Refused;
use OCA\Taskpath\Service\Rows;
use OCA\Taskpath\Service\SpreadsheetWriter;
use OCP\Files\File;
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\ILockManager;
use OCP\ITempManager;
use OCP\Lock\LockedException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * A row added to a real .xlsx, .ods and .csv file, saved back in its own
 * format (0074 §2); nothing written while the file is open for editing, or
 * when it changed meanwhile.
 */
class SpreadsheetWriterTest extends TestCase {
	private const HEADER = ['Date', 'Customer', 'Ordered', 'Total'];

	private string $dir;
	/** What the file holds, and what was saved into it. */
	private string $path = '';
	private ?string $saved = null;
	private string $etag = 'e1';
	/** @var ILock[] */
	private array $locks = [];
	private ILockManager&MockObject $lockManager;
	private SpreadsheetWriter $writer;

	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/taskpath-rows-' . bin2hex(random_bytes(4));
		mkdir($this->dir);
		$temp = $this->createMock(ITempManager::class);
		$temp->method('getTemporaryFile')->willReturnCallback(fn (string $postFix): string => tempnam($this->dir, 'tmp') . $postFix);
		$this->lockManager = $this->createMock(ILockManager::class);
		$this->lockManager->method('isLockProviderAvailable')->willReturn(true);
		$this->lockManager->method('getLocks')->willReturnCallback(fn (): array => $this->locks);
		$this->writer = new SpreadsheetWriter($temp, $this->lockManager);
	}

	protected function tearDown(): void {
		array_map('unlink', glob($this->dir . '/*') ?: []);
		rmdir($this->dir);
	}

	/** A file node over a real file: reading gives its bytes, saving keeps what was put. */
	private function file(string $name, ?\Closure $put = null): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn($name);
		$file->method('getId')->willReturn(4711);
		$file->method('getSize')->willReturnCallback(fn (): int => (int)filesize($this->path));
		$file->method('getEtag')->willReturnCallback(fn (): string => $this->etag);
		$file->method('fopen')->willReturnCallback(fn () => fopen($this->path, 'rb'));
		$file->method('putContent')->willReturnCallback($put ?? function ($stream): void {
			$this->saved = $this->dir . '/saved-' . basename($this->path);
			file_put_contents($this->saved, stream_get_contents($stream));
		});
		return $file;
	}

	private function make(string $kind, string $extension): string {
		$spreadsheet = new Spreadsheet();
		$sheet = $spreadsheet->getActiveSheet();
		$sheet->setTitle('Orders');
		$sheet->fromArray([self::HEADER, ['20 December 2026', 'Lamp & Co', '2 x Arc lamp', null]], null, 'A1', true);
		$sheet->setCellValue('D2', '=2*49.5');
		$sheet->getStyle('A1:D1')->getFont()->setBold(true);
		$spreadsheet->createSheet()->setTitle('Notes')->setCellValue('A1', 'keep me');
		$this->path = $this->dir . '/Order log.' . $extension;
		IOFactory::createWriter($spreadsheet, $kind)->save($this->path);
		return $this->path;
	}

	private function addRow(File $file, array $values = ['date' => '21 December 2026', 'customer' => 'Studio Hout', 'ordered' => '=SUM(1,2)']): int {
		return $this->writer->change($file, fn (Rows $rows): int => $rows->add($values), fn (): File => $file);
	}

	#[RequiresPhpExtension('zip')]
	public function testAddsARowToAnXlsxKeepingTheRestAsItWas(): void {
		$this->make('Xlsx', 'xlsx');
		$this->assertSame(3, $this->addRow($this->file('Order log.xlsx')));

		$back = IOFactory::load((string)$this->saved);
		$sheet = $back->getSheet(0);
		$this->assertSame(['21 December 2026', 'Studio Hout', '=SUM(1,2)'], $sheet->rangeToArray('A3:C3', null, false, false)[0]);
		$this->assertSame(DataType::TYPE_STRING, $sheet->getCell('C3')->getDataType(), 'text, not a formula');
		$this->assertSame('=2*49.5', $sheet->getCell('D2')->getValue(), 'a formula someone wrote stays one');
		$this->assertTrue($sheet->getStyle('A1')->getFont()->getBold());
		$this->assertSame(['Orders', 'Notes'], $back->getSheetNames());
		$this->assertSame('keep me', $back->getSheet(1)->getCell('A1')->getValue());
	}

	#[RequiresPhpExtension('zip')]
	public function testAddsARowToAnOds(): void {
		$this->make('Ods', 'ods');
		$this->assertSame(3, $this->addRow($this->file('Order log.ods')));

		$sheet = IOFactory::createReader('Ods')->load((string)$this->saved)->getSheet(0);
		$this->assertSame(['21 December 2026', 'Studio Hout', '=SUM(1,2)'], $sheet->rangeToArray('A3:C3', null, false, false)[0]);
		$this->assertSame(DataType::TYPE_STRING, $sheet->getCell('C3')->getDataType());
		$this->assertSame('Lamp & Co', $sheet->getCell('B2')->getValue());
	}

	public function testAddsARowToACsvInItsOwnSeparatorAndLeavesTheOtherLinesAsTheyWere(): void {
		$this->path = $this->dir . '/orders.csv';
		file_put_contents($this->path, "Date;Customer;Ordered;Total\r\n20 December 2026;Lamp & Co;2 x Arc lamp;0099\r\n");
		$this->assertSame(3, $this->addRow($this->file('orders.csv')));

		$this->assertSame("Date;Customer;Ordered;Total\r\n20 December 2026;Lamp & Co;2 x Arc lamp;0099\r\n21 December 2026;Studio Hout;'=SUM(1,2);\r\n",
			file_get_contents((string)$this->saved));
	}

	public function testACsvRowCanBeClearedAgain(): void {
		$this->path = $this->dir . '/orders.csv';
		file_put_contents($this->path, "Date,Customer\n20 December 2026,Lamp & Co\n21 December 2026,Studio Hout\n");
		$file = $this->file('orders.csv');
		$this->writer->change($file, fn (Rows $rows) => $rows->clear(3, ['date' => '21 December 2026', 'customer' => 'Studio Hout']), fn (): File => $file);

		$this->assertSame("Date,Customer\n20 December 2026,Lamp & Co\n", file_get_contents((string)$this->saved));
	}

	public function testOpenForEditingIsBusyAndNothingIsWritten(): void {
		$this->path = $this->dir . '/orders.csv';
		file_put_contents($this->path, "Date\n");
		$this->locks = [$this->createMock(ILock::class)];

		$this->expectException(Busy::class);
		try {
			$this->addRow($this->file('orders.csv'));
		} finally {
			$this->assertNull($this->saved);
		}
	}

	public function testSavedBySomeoneElseMeanwhileIsBusy(): void {
		$this->path = $this->dir . '/orders.csv';
		file_put_contents($this->path, "Date\n");
		$file = $this->file('orders.csv');

		$this->expectException(Busy::class);
		try {
			$this->writer->change($file, function (Rows $rows): int {
				$this->etag = 'e2'; // someone saved while the row was being added
				return $rows->add(['date' => 'today']);
			}, fn (): File => $file);
		} finally {
			$this->assertNull($this->saved);
		}
	}

	public function testALockWhenSavingIsBusy(): void {
		$this->path = $this->dir . '/orders.csv';
		file_put_contents($this->path, "Date\n");

		$this->expectException(Busy::class);
		$this->addRow($this->file('orders.csv', function (): void {
			throw new LockedException('orders.csv');
		}), ['date' => 'today']);
	}

	public function testAFileThatIsntASpreadsheetIsRefused(): void {
		$this->path = $this->dir . '/notes.txt';
		file_put_contents($this->path, "Date\n");

		$this->expectExceptionObject(new Refused('notes.txt isn\'t a spreadsheet this app writes (.xlsx, .ods or .csv)'));
		$this->addRow($this->file('notes.txt'));
	}

	public function testAFileThatCantBeReadIsRefusedInWords(): void {
		$this->path = $this->dir . '/broken.xlsx';
		file_put_contents($this->path, 'not a zip');

		$this->expectExceptionObject(new Refused('broken.xlsx couldn\'t be read as a spreadsheet'));
		$this->addRow($this->file('broken.xlsx'));
	}

	/** A workbook with one more part in its zip, as Excel or LibreOffice would write it. */
	private function withPart(string $kind, string $extension, string $part, string $content = 'x'): string {
		$path = $this->make($kind, $extension);
		$zip = new \ZipArchive();
		$zip->open($path);
		if ($part === 'content.xml') {
			$content = str_replace('</office:spreadsheet>', $content . '</office:spreadsheet>', (string)$zip->getFromName('content.xml'));
		}
		$zip->addFromString($part, $content);
		$zip->close();
		return $path;
	}

	private const UNKEPT = 'Order log.%s has macros, pivot tables or links to other data, which Taskpath can\'t keep when it adds a row. Pick a plain spreadsheet';

	#[RequiresPhpExtension('zip')]
	public function testAWorkbookWithMacrosPivotTablesOrOutsideDataIsRefusedAndLeftAsItIs(): void {
		$parts = [['Xlsx', 'xlsx', 'xl/vbaProject.bin', 'x'], ['Xlsx', 'xlsx', 'xl/pivotTables/pivotTable1.xml', '<pivotTableDefinition/>'],
			['Xlsx', 'xlsx', 'xl/pivotCache/pivotCacheDefinition1.xml', '<x/>'], ['Xlsx', 'xlsx', 'xl/connections.xml', '<connections/>'],
			['Xlsx', 'xlsx', 'xl/externalLinks/externalLink1.xml', '<x/>'], ['Ods', 'ods', 'Basic/Standard/Module1.xml', '<x/>'],
			['Ods', 'ods', 'content.xml', '<table:data-pilot-tables><table:data-pilot-table table:name="P"/></table:data-pilot-tables>'],
			['Ods', 'ods', 'content.xml', '<table:dde-links><table:dde-link/></table:dde-links>']];
		foreach ($parts as [$kind, $extension, $part, $content]) {
			$this->saved = null;
			$this->withPart($kind, $extension, $part, $content);
			$file = $this->file('Order log.' . $extension);
			try {
				$this->addRow($file);
				$this->fail('expected a refusal for ' . $part);
			} catch (Refused $e) {
				$this->assertSame(sprintf(self::UNKEPT, $extension), $e->getMessage(), $part);
			}
			$this->assertNull($this->saved, $part);
			try {
				$this->writer->check($file);
				$this->fail('expected the pick to be refused for ' . $part);
			} catch (Refused $e) {
				$this->assertSame(sprintf(self::UNKEPT, $extension), $e->getMessage());
			}
		}
	}

	public function testAMacroWorkbookIsRefusedByItsKind(): void {
		$this->path = $this->dir . '/Order log.xlsm';
		file_put_contents($this->path, 'x');

		$this->expectExceptionObject(new Refused(sprintf(self::UNKEPT, 'xlsm')));
		$this->writer->check($this->file('Order log.xlsm'));
	}

	#[RequiresPhpExtension('zip')]
	public function testAPlainWorkbookPassesTheCheck(): void {
		foreach ([['Xlsx', 'xlsx'], ['Ods', 'ods']] as [$kind, $extension]) {
			$this->make($kind, $extension);
			$this->writer->check($this->file('Order log.' . $extension));
		}
		$this->path = $this->dir . '/orders.csv';
		file_put_contents($this->path, "Date\n");
		$this->writer->check($this->file('orders.csv'));
		$this->addToAssertionCount(1);
	}
}
