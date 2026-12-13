<?php

declare(strict_types=1);

namespace OCA\Taskpath\Tests\Unit\Service;

use OCA\Taskpath\Service\Access;
use OCA\Taskpath\Service\Connection;
use OCA\Taskpath\Service\Filer;
use OCA\Taskpath\Service\Marker;
use OCP\Activity\IManager as Activity;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\Security\ICrypto;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Undo takes the document back to the intake folder and removes the folders its
 * filing made, while they're empty. A folder that was there before, or that
 * holds anything now, stays (e2e 12 Dec 2026: Archive/Invoices/2026/Brightline
 * Office Supplies was left behind empty).
 */
class FilerUndoFoldersTest extends TestCase {
	use AppConfigStub;

	private const ARCHIVE = 10;
	private const INTAKE = 11;
	private const FILE = 500;

	private Connection $connection;
	private Access&MockObject $access;
	private Filer $filer;

	/** @var array<int, Folder&MockObject> */
	private array $folders = [];
	/** @var array<int, int|null> folder id => parent id */
	private array $parents = [];
	/** @var array<int, list<Node>> folder id => what's in it */
	private array $contents = [];
	/** @var int[] in the order they were removed */
	private array $deleted = [];
	private int $nextId = 100;
	/** Where the document is now. */
	private int $fileIn = self::INTAKE;

	protected function setUp(): void {
		$this->stored = ['archive_id' => self::ARCHIVE, 'intake_id' => self::INTAKE,
			'archive_path' => '/Archive', 'intake_path' => '/To file'];
		$this->connection = new Connection($this->appConfig($this), $this->createMock(ICrypto::class));
		$this->folder(self::ARCHIVE, null, '/alice/files/Archive');
		$this->folder(self::INTAKE, null, '/alice/files/To file');
		$this->access = $this->createMock(Access::class);
		$this->access->method('intakeFor')->willReturnCallback(fn () => $this->folders[self::INTAKE]);
		$this->access->method('movableFor')->willReturnCallback(fn () => $this->document());
		$this->access->method('recordedPath')->willReturnCallback(fn () => $this->fileIn === self::INTAKE
			? '/To file/invoice.pdf' : '/Archive/Invoices/invoice.pdf');
		$this->filer = new Filer($this->connection, $this->createMock(Marker::class),
			$this->createMock(Activity::class), $this->access);
	}

	public function testUndoRemovesTheEmptyFoldersTheFilingMade(): void {
		$invoices = $this->folder(20, self::ARCHIVE, '/alice/files/Archive/Invoices');
		$this->approve($invoices, ['2026', 'Brightline Office Supplies']);
		[$year, $supplier] = $this->connection->madeFolders(self::FILE);

		$this->undo();

		$this->assertSame([$supplier, $year], $this->deleted, 'deepest first');
		$this->assertSame(self::INTAKE, $this->fileIn);
		$this->assertSame([], $this->connection->madeFolders(self::FILE), 'forgotten once undone');
	}

	public function testAFolderThatWasThereBeforeStays(): void {
		$year = $this->folder(21, 20, '/alice/files/Archive/Invoices/2026');
		$this->folder(20, self::ARCHIVE, '/alice/files/Archive/Invoices');
		$this->approve($year, ['Brightline Office Supplies']);
		[$supplier] = $this->connection->madeFolders(self::FILE);

		$this->undo();

		$this->assertSame([$supplier], $this->deleted);
	}

	public function testAFolderThatHoldsAnythingNowStays(): void {
		$invoices = $this->folder(20, self::ARCHIVE, '/alice/files/Archive/Invoices');
		$this->approve($invoices, ['2026', 'Brightline Office Supplies']);
		[$year] = $this->connection->madeFolders(self::FILE);
		// Another document was filed into the year since.
		$this->contents[$year][] = $this->createMock(File::class);

		$this->undo();

		$this->assertCount(1, $this->deleted, 'only the supplier folder');
		$this->assertNotContains($year, $this->deleted);
	}

	public function testAFilingIntoExistingFoldersRemovesNothing(): void {
		$invoices = $this->folder(20, self::ARCHIVE, '/alice/files/Archive/Invoices');
		$this->approve($invoices, []);

		$this->undo();

		$this->assertSame([], $this->deleted);
	}

	public function testTheArchiveItselfIsNeverRemoved(): void {
		$this->approve($this->folders[self::ARCHIVE], []);
		// Even if it were somehow recorded as made.
		$this->connection->rememberMadeFolders(self::FILE, [self::ARCHIVE]);

		$this->undo();

		$this->assertSame([], $this->deleted);
	}

	public function testOnlyTheMostRecentFilingsAreKept(): void {
		for ($id = 1; $id <= 205; $id++) {
			$this->connection->rememberMadeFolders($id, [$id + 1000]);
		}
		$this->assertSame([], $this->connection->madeFolders(5));
		$this->assertSame([1205], $this->connection->madeFolders(205));
		$this->connection->forget();
		$this->assertSame([], $this->connection->madeFolders(205));
	}

	/** Approves the document into $under, making the folders in $missing. */
	private function approve(Folder $under, array $missing): void {
		$this->access->method('destinationFor')->willReturn([$under, $missing]);
		$this->filer->file(['id' => 1, 'file_id' => self::FILE, 'folder' => 'Invoices', 'name' => 'invoice.pdf'], 'Alice', 'alice');
	}

	private function undo(): void {
		$this->filer->returnToIntake(self::FILE, 'invoice.pdf', 'Alice', 'alice');
	}

	private function folder(int $id, ?int $parent, string $path): Folder&MockObject {
		$folder = $this->createMock(Folder::class);
		$this->folders[$id] = $folder;
		$this->parents[$id] = $parent;
		$this->contents[$id] ??= [];
		if ($parent !== null && isset($this->folders[$parent])) {
			$this->contents[$parent][] = $folder;
		}
		$folder->method('getId')->willReturn($id);
		$folder->method('getPath')->willReturn($path);
		$folder->method('isDeletable')->willReturn(true);
		$folder->method('isCreatable')->willReturn(true);
		$folder->method('nodeExists')->willReturn(false);
		$folder->method('getParent')->willReturnCallback(fn () => $this->folders[$this->parents[$id]]);
		$folder->method('getDirectoryListing')->willReturnCallback(fn () => $this->contents[$id]);
		$folder->method('newFolder')->willReturnCallback(function (string $name) use ($id, $path) {
			return $this->folder($this->nextId++, $id, $path . '/' . $name);
		});
		$folder->method('delete')->willReturnCallback(function () use ($id): void {
			$this->deleted[] = $id;
			$parent = $this->parents[$id];
			$this->contents[$parent] = array_values(array_filter($this->contents[$parent], fn ($node) => $node !== $this->folders[$id]));
		});
		return $folder;
	}

	/** The document, wherever it is now; moving it moves it between folders. */
	private function document(): File {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(self::FILE);
		$file->method('getName')->willReturn('invoice.pdf');
		$file->method('getParent')->willReturnCallback(fn () => $this->folders[$this->fileIn]);
		$file->method('move')->willReturnCallback(function (string $to) use ($file) {
			$this->contents[$this->fileIn] = array_values(array_filter($this->contents[$this->fileIn], fn ($node) => $node !== $file));
			foreach ($this->folders as $id => $folder) {
				if ($folder->getPath() === dirname($to)) {
					$this->fileIn = $id;
					$this->contents[$id][] = $file;
				}
			}
			return $file;
		});
		$this->contents[$this->fileIn] = array_values(array_filter($this->contents[$this->fileIn], fn ($node) => !$node instanceof File || $node->getId() !== self::FILE));
		$this->contents[$this->fileIn][] = $file;
		return $file;
	}
}
