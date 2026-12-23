<?php

declare(strict_types=1);

namespace OCA\Taskpath\Tests\Unit\Service;

use OCA\Taskpath\Service\Refused;
use OCA\Taskpath\Service\Rows;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PHPUnit\Framework\TestCase;

/** A row placed by the names in the first row, as text; cleared only while it holds what was written (0074 §2). */
class RowsTest extends TestCase {
	private const ORDER = ['date' => '21 December 2026', 'customer' => 'Studio Hout', 'reference' => 'SH-2291',
		'ordered' => '12 x Dune table lamp', 'deliver_by' => null, 'from' => 'inkoop@studiohout.example'];

	private function sheet(array $rows): Worksheet {
		$sheet = (new Spreadsheet())->getActiveSheet();
		$sheet->fromArray($rows, null, 'A1', true);
		return $sheet;
	}

	private function log(): Worksheet {
		return $this->sheet([
			['Date', 'Customer', ' Reference ', 'Ordered', 'Deliver  by', 'From', 'Notes'],
			['20 December 2026', 'Lamp & Co', 'LC-1', '2 x Arc lamp', null, 'buy@lamp.example', 'paid'],
		]);
	}

	public function testAddsOneRowAfterTheLastFilledOnePlacedByTheColumnNamesInAnyCase(): void {
		$sheet = $this->log();
		$row = (new Rows($sheet))->add(array_merge(self::ORDER, ['deliver_by' => '2 January 2027']));

		$this->assertSame(3, $row);
		$this->assertSame(['21 December 2026', 'Studio Hout', 'SH-2291', '12 x Dune table lamp', '2 January 2027', 'inkoop@studiohout.example', null],
			$sheet->rangeToArray('A3:G3', null, false, false)[0], 'deliver_by fills the column "Deliver by"');
		$this->assertSame(2, $sheet->getHighestDataRow() - 1, 'nothing else moved');
	}

	public function testEveryValueIsWrittenAsTextSoAMailCantPutAFormulaInTheSheet(): void {
		$sheet = $this->log();
		$row = (new Rows($sheet))->add(['customer' => '=HYPERLINK("http://evil.example")', 'reference' => '0042', 'ordered' => 12]);

		foreach (['B', 'C', 'D'] as $column) {
			$this->assertSame(DataType::TYPE_STRING, $sheet->getCell($column . $row)->getDataType());
		}
		$this->assertSame('=HYPERLINK("http://evil.example")', $sheet->getCell('B' . $row)->getValue());
		$this->assertSame('0042', $sheet->getCell('C' . $row)->getValue(), 'no number made of it');
		$this->assertSame('12', $sheet->getCell('D' . $row)->getValue());
	}

	public function testInACsvAValueThatStartsLikeAFormulaGetsAnApostrophe(): void {
		$sheet = $this->log();
		$row = (new Rows($sheet, plain: true))->add(['customer' => '=1+1', 'reference' => '-5', 'ordered' => 'Lamp']);

		$this->assertSame(['\'=1+1', '\'-5', 'Lamp'], $sheet->rangeToArray("B$row:D$row", null, false, false)[0]);
	}

	public function testAFieldWithoutAColumnIsRefusedAndNothingIsWritten(): void {
		$sheet = $this->sheet([['Date', 'From'], ['1 Dec', 'a@example.org']]);
		try {
			(new Rows($sheet))->add(['date' => 'today', 'customer' => 'Studio Hout']);
			$this->fail('expected a refusal');
		} catch (Refused $e) {
			$this->assertSame('there\'s no column named customer. Add that column, then try again', $e->getMessage());
		}
		$this->assertSame(2, $sheet->getHighestDataRow());
	}

	public function testASheetWithoutColumnNamesIsRefused(): void {
		$this->expectExceptionObject(new Refused('The first row has no column names. Add them, then try again'));
		(new Rows($this->sheet([[null, null]])))->add(['date' => 'today']);
	}

	public function testRowsEmptiedAtTheBottomDontCountAsFilled(): void {
		$sheet = $this->log();
		$sheet->fromArray([[null, null], ['', '  ']], null, 'A3', true);
		$sheet->getStyle('A9')->getFont()->setBold(true);

		$this->assertSame(3, (new Rows($sheet))->add(['date' => 'today']));
	}

	public function testTheFirstRowWithOnlyNamesGetsItsFirstRowBelowThem(): void {
		$this->assertSame(2, (new Rows($this->sheet([['Date', 'From']])))->add(['date' => 'today', 'from' => 'a@example.org']));
	}

	public function testUndoEmptiesTheRowItAddedWhileItHoldsWhatWasWritten(): void {
		$sheet = $this->log();
		$rows = new Rows($sheet);
		$row = $rows->add(self::ORDER);
		$sheet->setCellValue('B' . $row, 'STUDIO HOUT'); // in other capitals: still the same

		$rows->clear($row, self::ORDER);

		$this->assertSame(array_fill(0, 7, null), $sheet->rangeToArray("A$row:G$row", null, false, false)[0]);
		$this->assertSame('Lamp & Co', $sheet->getCell('B2')->getValue(), 'the row above stays');
	}

	public function testUndoLeavesARowSomeoneChangedOrAddedTo(): void {
		foreach ([['B', 'Studio Hout BV'], ['G', 'called them']] as [$column, $value]) {
			$sheet = $this->log();
			$rows = new Rows($sheet);
			$row = $rows->add(self::ORDER);
			$sheet->setCellValue($column . $row, $value);
			try {
				$rows->clear($row, self::ORDER);
				$this->fail('expected a refusal');
			} catch (Refused $e) {
				$this->assertSame('Row 3 was changed since it was added, so it\'s left as it is', $e->getMessage());
			}
			$this->assertSame($value, $sheet->getCell($column . $row)->getValue());
		}
	}

	public function testUndoInACsvComparesWithTheQuotedValue(): void {
		$sheet = $this->log();
		$rows = new Rows($sheet, plain: true);
		$row = $rows->add(['customer' => '=1+1']);
		$rows->clear($row, ['customer' => '=1+1']);
		$this->assertNull($sheet->getCell('B' . $row)->getValue());
	}

	public function testUndoOfTheHeaderRowIsRefused(): void {
		$this->expectException(Refused::class);
		(new Rows($this->log()))->clear(1, ['date' => 'Date']);
	}

	public function testAFieldLeftOutLeavesItsCellEmpty(): void {
		$sheet = $this->log();
		$rows = new Rows($sheet);
		$order = array_diff_key(self::ORDER, ['deliver_by' => true, 'reference' => true]);
		$row = $rows->add($order);

		$this->assertSame(['21 December 2026', 'Studio Hout', null, '12 x Dune table lamp', null, 'inkoop@studiohout.example', null],
			$sheet->rangeToArray("A$row:G$row", null, false, false)[0]);

		$rows->clear($row, $order);
		$this->assertSame(array_fill(0, 7, null), $sheet->rangeToArray("A$row:G$row", null, false, false)[0], 'and its undo holds');
	}

	public function testASheetWithoutAColumnForALeftOutFieldTakesTheRow(): void {
		$sheet = $this->sheet([['Date', 'Customer']]);
		$this->assertSame(2, (new Rows($sheet))->add(['date' => 'today', 'customer' => 'Studio Hout']));
	}
}
