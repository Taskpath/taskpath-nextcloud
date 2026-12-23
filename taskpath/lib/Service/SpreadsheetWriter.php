<?php

declare(strict_types=1);

namespace OCA\Taskpath\Service;

use OCP\Files\File;
use OCP\Files\Lock\ILockManager;
use OCP\ITempManager;
use OCP\Lock\LockedException;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv as CsvReader;
use PhpOffice\PhpSpreadsheet\Reader\IReader;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Csv as CsvWriter;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;

/**
 * Opens a spreadsheet file, lets Rows change its first sheet, and saves it
 * in the same format (0074 §2): an .xlsx, .ods or .csv. Nothing is written
 * while the file is open for editing (a lock from an office editor), or when
 * it changed while the app was at it: that's busy, and Taskpath hands the
 * write over again later, so a person's edits never cross a row. Nextcloud
 * keeps the previous version of the file, as for any save.
 */
class SpreadsheetWriter {
	/** The kinds of file it writes, by extension, as PhpSpreadsheet names them. */
	public const KINDS = ['xlsx' => 'Xlsx', 'ods' => 'Ods', 'csv' => 'Csv'];

	/** Larger lists than this are refused rather than read into memory. */
	public const MAX_SIZE = 20 * 1024 * 1024;

	public function __construct(
		private ITempManager $temp,
		private ILockManager $locks,
	) {
	}

	/** The PhpSpreadsheet kind of a file name, or null when it isn't one it writes. */
	public static function kind(string $name): ?string {
		return self::KINDS[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? null;
	}

	/**
	 * Reads the file, has `$change` change its first sheet, and writes it back,
	 * through the File it was given (so as the person whose view that is).
	 * `$again` finds the file once more, right before writing, to see nobody saved it meanwhile.
	 *
	 * @template T
	 * @param callable(Rows): T $change
	 * @param callable(): ?File $again
	 * @return T
	 */
	public function change(File $file, callable $change, callable $again): mixed {
		$kind = self::kind($file->getName());
		if ($kind === null) {
			throw new Refused(sprintf('%s isn\'t a spreadsheet this app writes (.xlsx, .ods or .csv)', $file->getName()));
		}
		if ($file->getSize() > self::MAX_SIZE) {
			throw new Refused(sprintf('%s is larger than 20 MB, too large to add a row to here', $file->getName()));
		}
		if ($this->isOpen($file)) {
			throw new Busy('The file is open for editing');
		}
		$etag = $file->getEtag();
		$in = $this->tempFile($file->getName());
		$out = $this->tempFile($file->getName());
		try {
			$this->copyOut($file, $in);
			self::refuseUnkeepable($file->getName(), $kind, $in);
			$reader = $this->reader($kind, $in);
			$spreadsheet = $reader->load($in);
			if ($spreadsheet->hasMacros()) {
				throw new Refused(self::unkeepable($file->getName()));
			}
			$result = $change(new Rows($spreadsheet->getSheet(0), $kind === 'Csv'));
			$this->save($spreadsheet, $kind, $reader, $in, $out);
			$spreadsheet->disconnectWorksheets();

			$now = $again();
			if ($now === null || $now->getEtag() !== $etag || $this->isOpen($now)) {
				throw new Busy('The file changed or was opened while the row was being added');
			}
			$stream = fopen($out, 'rb');
			if ($stream === false) {
				throw new \RuntimeException('The spreadsheet couldn\'t be saved');
			}
			try {
				$now->putContent($stream);
			} catch (LockedException $e) {
				throw new Busy('The file is open for editing', 0, $e);
			} finally {
				// Nextcloud may have closed it already.
				/** @psalm-suppress RedundantCondition */
				if (is_resource($stream)) {
					fclose($stream);
				}
			}
			return $result;
		} catch (\PhpOffice\PhpSpreadsheet\Exception $e) {
			throw new Refused(sprintf('%s couldn\'t be read as a spreadsheet', $file->getName()), 0, $e);
		} finally {
			@unlink($in);
			@unlink($out);
		}
	}

	/**
	 * Refuses a workbook this app can't save as it was (picked or written to):
	 * one with macros, pivot tables or links to outside data, which
	 * PhpSpreadsheet would drop when it saves the file again.
	 */
	public function check(File $file): void {
		$kind = self::kind($file->getName());
		if ($kind === null) {
			self::refuseUnkeepable($file->getName(), null, null);
			throw new Refused(sprintf('%s isn\'t a spreadsheet this app writes (.xlsx, .ods or .csv)', $file->getName()));
		}
		if ($kind === 'Csv') {
			return;
		}
		$in = $this->tempFile($file->getName());
		try {
			$this->copyOut($file, $in);
			self::refuseUnkeepable($file->getName(), $kind, $in);
		} finally {
			@unlink($in);
		}
	}

	/** What a workbook holds inside its zip that PhpSpreadsheet doesn't keep. */
	private const UNKEPT = [
		'Xlsx' => ['#^xl/vbaProject\.bin$#', '#^xl/pivotTables/#', '#^xl/pivotCache/#', '#^xl/connections\.xml$#', '#^xl/externalLinks/#', '#^xl/activeX/#'],
		'Ods' => ['#^Basic/#', '#^Scripts/#'],
	];

	/** In an .ods content.xml: pivot tables, links to other files or databases, scripts. */
	private const UNKEPT_ODS = ['<table:data-pilot-table', '<table:table-source', '<table:dde-link', '<table:database-source', '<office:script '];

	private static function refuseUnkeepable(string $name, ?string $kind, ?string $path): void {
		if (self::hasMacrosByName($name)) {
			throw new Refused(self::unkeepable($name));
		}
		if ($kind === null || $path === null || !isset(self::UNKEPT[$kind]) || !class_exists(\ZipArchive::class)) {
			return;
		}
		$zip = new \ZipArchive();
		if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
			return; // not a zip: the reader says it can't be read
		}
		try {
			for ($i = 0; $i < $zip->numFiles; $i++) {
				$entry = (string)$zip->getNameIndex($i);
				foreach (self::UNKEPT[$kind] as $pattern) {
					if (preg_match($pattern, $entry) === 1) {
						throw new Refused(self::unkeepable($name));
					}
				}
			}
			if ($kind === 'Ods') {
				$content = (string)$zip->getFromName('content.xml');
				foreach (self::UNKEPT_ODS as $marker) {
					if (str_contains($content, $marker)) {
						throw new Refused(self::unkeepable($name));
					}
				}
			}
		} finally {
			$zip->close();
		}
	}

	/** A workbook kind that carries macros (or may): .xlsm, .xltm, .xlsb, .xls. */
	public static function hasMacrosByName(string $name): bool {
		return in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['xlsm', 'xltm', 'xlsb', 'xls'], true);
	}

	private static function unkeepable(string $name): string {
		return sprintf('%s has macros, pivot tables or links to other data, which Taskpath can\'t keep when it adds a row. Pick a plain spreadsheet', $name);
	}

	/** Open in an office editor, or locked by someone: a lock from files_lock, when that app is there. */
	private function isOpen(File $file): bool {
		try {
			return $this->locks->isLockProviderAvailable() && $this->locks->getLocks($file->getId()) !== [];
		} catch (\Exception) {
			return false;
		}
	}

	private function tempFile(string $name): string {
		$path = $this->temp->getTemporaryFile('.' . strtolower(pathinfo($name, PATHINFO_EXTENSION)));
		if ($path === false) {
			throw new \RuntimeException('No room for a temporary file');
		}
		return $path;
	}

	private function copyOut(File $file, string $path): void {
		try {
			$from = $file->fopen('rb');
		} catch (LockedException $e) {
			throw new Busy('The file is open for editing', 0, $e);
		}
		$to = fopen($path, 'wb');
		if (!is_resource($from) || $to === false) {
			throw new \RuntimeException('The spreadsheet couldn\'t be read');
		}
		stream_copy_to_stream($from, $to);
		fclose($from);
		fclose($to);
	}

	private function reader(string $kind, string $path): IReader {
		$reader = IOFactory::createReader($kind);
		if ($reader instanceof CsvReader) {
			// Every cell stays the text it is: no numbers or dates made of it, and no
			// formula from a cell that starts with "=", so the other rows come back as they were.
			$reader->setValueBinder(new StringValueBinder());
			$reader->setInputEncoding(CsvReader::guessEncoding($path));
		}
		if ($reader instanceof XlsxReader) {
			$reader->setIncludeCharts(true);
		}
		return $reader;
	}

	private function save(Spreadsheet $spreadsheet, string $kind, IReader $reader, string $in, string $out): void {
		$writer = IOFactory::createWriter($spreadsheet, $kind);
		// Formulas stay formulas; nothing is calculated on the way.
		if (method_exists($writer, 'setPreCalculateFormulas')) {
			$writer->setPreCalculateFormulas(false);
		}
		if ($writer instanceof XlsxWriter) {
			$writer->setIncludeCharts(true);
		}
		if ($writer instanceof CsvWriter && $reader instanceof CsvReader) {
			// The same separator, quotes, line ends and encoding as the file had.
			$head = (string)file_get_contents($in, false, null, 0, 65536);
			$writer->setDelimiter($reader->getDelimiter() ?? ',');
			$writer->setEnclosure($reader->getEnclosure());
			// Quotes around every value only when the file had them: its first line starts with one.
			$writer->setEnclosureRequired(str_starts_with(ltrim($head, "\xEF\xBB\xBF"), $reader->getEnclosure()));
			$writer->setLineEnding(str_contains($head, "\r\n") ? "\r\n" : "\n");
			$writer->setUseBOM(str_starts_with($head, "\xEF\xBB\xBF"));
			$writer->setIncludeSeparatorLine(preg_match('/^(\xEF\xBB\xBF)?sep=/i', $head) === 1);
			$encoding = $reader->getInputEncoding();
			if ($encoding !== '' && strtoupper($encoding) !== 'UTF-8') {
				$writer->setOutputEncoding($encoding);
			}
		}
		$writer->save($out);
	}
}
