<?php

declare(strict_types=1);

namespace OCA\Taskpath\Service;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * A row in a sheet, placed by the names in its first row (0074 §2): adds one
 * after the last filled row with every value as text, and clears it again
 * only while it still holds what was written. Knows nothing of files or of
 * Nextcloud; SpreadsheetWriter reads and saves the file around it.
 *
 * A column's name matches a field's name as Taskpath matches them for Google
 * Sheets and Excel (trimmed, in any case), and an underscore counts as a
 * space, so the field deliver_by fills a column named "Deliver by". A field
 * the sheet has no column for is refused; a column is never added.
 */
class Rows {
	/** What starts like a formula; in a .csv it gets a leading apostrophe, as Taskpath does for Google Sheets. */
	private const FORMULA = '/^[=+\-@\t\r]/';

	/**
	 * @param bool $plain a .csv: no cell types, so a value that starts like a formula is quoted
	 */
	public function __construct(
		private Worksheet $sheet,
		private bool $plain = false,
	) {
	}

	/**
	 * Adds the values as one row after the last filled one, each as text, and
	 * returns the row's number (the first row holds the names, so 2 or more).
	 *
	 * @param array<string, mixed> $values by column name
	 */
	public function add(array $values): int {
		$columns = $this->columns();
		$cells = $this->cells($values, $columns);
		$row = $this->lastFilledRow() + 1;
		foreach ($cells as $column => $text) {
			if ($text !== '') {
				$this->sheet->setCellValueExplicit([$column, $row], $text, DataType::TYPE_STRING);
			}
		}
		return $row;
	}

	/**
	 * Empties the row it added, only while it still holds what was written and
	 * nothing else: a row someone changed or added to stays as it is.
	 *
	 * @param array<string, mixed> $wrote by column name, as Taskpath kept it
	 */
	public function clear(int $row, array $wrote): void {
		if ($row < 2) {
			throw new Refused('That isn\'t a row this app added');
		}
		$columns = $this->columns();
		$cells = $this->cells($wrote, $columns);
		$last = Coordinate::columnIndexFromString($this->sheet->getHighestDataColumn());
		for ($column = 1; $column <= $last; $column++) {
			$holds = $this->text($column, $row);
			$expected = $cells[$column] ?? '';
			if (mb_strtolower($holds) !== mb_strtolower($expected)) {
				throw new Refused(sprintf('Row %d was changed since it was added, so it\'s left as it is', $row));
			}
		}
		if ($this->plain && $row >= $this->sheet->getHighestRow()) {
			// The last line of a .csv goes, rather than staying as a line of separators.
			$this->sheet->removeRow($row);
			return;
		}
		for ($column = 1; $column <= $last; $column++) {
			if ($this->sheet->cellExists([$column, $row])) {
				$this->sheet->getCell([$column, $row])->setValueExplicit(null, DataType::TYPE_NULL);
			}
		}
	}

	/**
	 * The column names of the first row, trimmed and in lower case, by column number.
	 *
	 * @return array<string, int>
	 */
	private function columns(): array {
		$columns = [];
		$last = Coordinate::columnIndexFromString($this->sheet->getHighestDataColumn(1));
		for ($column = 1; $column <= $last; $column++) {
			$name = self::name($this->text($column, 1));
			if ($name !== '' && !isset($columns[$name])) {
				$columns[$name] = $column;
			}
		}
		if ($columns === []) {
			throw new Refused('The first row has no column names. Add them, then try again');
		}
		return $columns;
	}

	/**
	 * Each value as the text it is written as, by column number; refused when
	 * a field has no column, or holds more than one value.
	 *
	 * @param array<string, mixed> $values
	 * @param array<string, int> $columns
	 * @return array<int, string>
	 */
	private function cells(array $values, array $columns): array {
		$cells = [];
		foreach ($values as $field => $value) {
			$column = $columns[self::name((string)$field)] ?? null;
			if ($column === null) {
				throw new Refused(sprintf('there\'s no column named %s. Add that column, then try again', $field));
			}
			$cells[$column] = $this->written((string)$field, $value);
		}
		return $cells;
	}

	/** A value as the text that goes in its cell. */
	private function written(string $field, mixed $value): string {
		if (is_array($value) || is_object($value)) {
			throw new Refused(sprintf('the field \'%s\' holds more than one value', $field));
		}
		$text = match (true) {
			$value === null => '',
			is_bool($value) => $value ? 'true' : 'false',
			default => (string)$value,
		};
		return $this->plain && preg_match(self::FORMULA, $text) === 1 ? '\'' . $text : $text;
	}

	/** The last row with anything in it: rows emptied at the bottom don't count. */
	private function lastFilledRow(): int {
		$last = Coordinate::columnIndexFromString($this->sheet->getHighestDataColumn());
		for ($row = $this->sheet->getHighestDataRow(); $row > 1; $row--) {
			for ($column = 1; $column <= $last; $column++) {
				if ($this->text($column, $row) !== '') {
					return $row;
				}
			}
		}
		return 1;
	}

	/** What a cell holds as text: a formula as its formula, never calculated. */
	private function text(int $column, int $row): string {
		if (!$this->sheet->cellExists([$column, $row])) {
			return '';
		}
		$value = $this->sheet->getCell([$column, $row])->getValue();
		return trim(is_scalar($value) || $value instanceof \Stringable ? (string)$value : '');
	}

	/** "Deliver by", " deliver_by " and "DELIVER  BY" are one name. */
	private static function name(string $name): string {
		return mb_strtolower(trim((string)preg_replace('/[\s_]+/u', ' ', $name)));
	}
}
