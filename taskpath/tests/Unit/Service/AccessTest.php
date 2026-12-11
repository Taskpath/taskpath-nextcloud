<?php

declare(strict_types=1);

namespace OCA\Taskpath\Tests\Unit\Service;

use OCA\Taskpath\Service\Access;
use OCA\Taskpath\Service\Connection;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use PHPUnit\Framework\TestCase;

/**
 * Who may do what with the shared intake folder (design 0020 §2): asked of
 * Nextcloud as each person, through whichever share they have.
 */
class AccessTest extends TestCase {
	private const INTAKE = 10;
	private const ARCHIVE = 20;

	/** @var array<string, array<int, list<object>>> what each person sees, by node id */
	private array $views = [];
	private Access $access;

	protected function setUp(): void {
		$connection = $this->createMock(Connection::class);
		$connection->method('isReady')->willReturn(true);
		$connection->method('filingAccount')->willReturn('anna');
		$connection->method('intakeId')->willReturn(self::INTAKE);
		$connection->method('archiveId')->willReturn(self::ARCHIVE);
		$connection->method('intakePath')->willReturn('/Finance/Inbox');
		$connection->method('archivePath')->willReturn('/Finance/Archief');

		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturnCallback(function (string $uid): Folder {
			$home = $this->createMock(Folder::class);
			$home->method('getById')->willReturnCallback(fn (int $id): array => $this->views[$uid][$id] ?? []);
			$home->method('getRelativePath')->willReturnCallback(
				fn (string $path): ?string => str_starts_with($path, "/$uid/files/") ? substr($path, strlen("/$uid/files")) : null);
			return $home;
		});
		$this->access = new Access($root, $connection);
	}

	private function folder(int $id, bool $creatable = true, bool $readable = true, array $children = [], string $path = ''): Folder {
		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn($id);
		$folder->method('getPath')->willReturn($path);
		$folder->method('isReadable')->willReturn($readable);
		$folder->method('isCreatable')->willReturn($creatable);
		$folder->method('nodeExists')->willReturnCallback(fn (string $name): bool => isset($children[$name]));
		$folder->method('get')->willReturnCallback(fn (string $name) => $children[$name]);
		return $folder;
	}

	private function file(int $id, bool $readable = true, bool $deletable = true, string $path = ''): File {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn($id);
		$file->method('getPath')->willReturn($path);
		$file->method('isReadable')->willReturn($readable);
		$file->method('isDeletable')->willReturn($deletable);
		return $file;
	}

	private function sees(string $uid, int $id, object ...$nodes): void {
		$this->views[$uid][$id] = $nodes;
	}

	/** The filing account's archive: Administratie/Inkoop (id 22) and Personeel (id 23). */
	private function archive(): void {
		$inkoop = $this->folder(22);
		$administratie = $this->folder(21, children: ['Inkoop' => $inkoop]);
		$personeel = $this->folder(23);
		$this->sees('anna', self::ARCHIVE, $this->folder(self::ARCHIVE, children: [
			'Administratie' => $administratie, 'Personeel' => $personeel, 'notes.txt' => $this->file(29),
		]));
	}

	public function testAFullPathFromTheirOwnRootIsCutBackToTheArchive(): void {
		$this->sees('anna', self::ARCHIVE, $this->folder(self::ARCHIVE, path: '/anna/files/Finance/Archief'));
		$this->sees('ben', self::ARCHIVE, $this->folder(self::ARCHIVE, path: '/ben/files/Archief (Anna)'));

		$this->assertSame('Administratie/Inkoop', $this->access->insideArchive('anna', '/Finance/Archief/Administratie/Inkoop'));
		$this->assertSame('', $this->access->insideArchive('anna', '/Finance/Archief/'));
		// As Ben sees it, under the name his share has.
		$this->assertSame('Administratie', $this->access->insideArchive('ben', '/Archief (Anna)/Administratie'));
		// Not the archive's path: left as it is, so the usual checks apply.
		$this->assertSame('/Finance/Archief2/X', $this->access->insideArchive('anna', '/Finance/Archief2/X'));
		$this->assertSame('/Elsewhere/X', $this->access->insideArchive('anna', '/Elsewhere/X'));
		$this->assertSame('Administratie/Inkoop', $this->access->insideArchive('anna', 'Administratie/Inkoop'));
	}

	public function testTheIntakeFolderIsOnlyThereForPeopleItIsSharedWith(): void {
		$this->sees('bob', self::INTAKE, $this->folder(self::INTAKE));

		$this->assertNotNull($this->access->intakeFor('bob'));
		$this->assertNull($this->access->intakeFor('carol'));
	}

	public function testSharedTwiceTheViewThatCanAddWins(): void {
		$readOnly = $this->folder(self::INTAKE, creatable: false);
		$writable = $this->folder(self::INTAKE);
		$this->sees('bob', self::INTAKE, $readOnly, $writable);

		$this->assertSame($writable, $this->access->intakeFor('bob'));
	}

	public function testReadingNeedsAReadableFile(): void {
		$this->sees('bob', 5, $this->file(5));
		$this->sees('carol', 5, $this->file(5, readable: false));
		$this->sees('dave', 5, $this->folder(5));

		$this->assertTrue($this->access->canRead('bob', 5));
		$this->assertFalse($this->access->canRead('carol', 5));
		$this->assertFalse($this->access->canRead('dave', 5), 'a folder is not a document');
		$this->assertFalse($this->access->canRead('erin', 5));
	}

	public function testFilingIntoAFolderSharedOnItsOwnCounts(): void {
		$this->archive();
		// Bob sees the archive read-only, and Inkoop through a writable share of its own.
		$this->sees('bob', self::ARCHIVE, $this->folder(self::ARCHIVE, creatable: false));
		$this->sees('bob', 22, $this->folder(22, creatable: false), $this->folder(22));

		$this->assertTrue($this->access->canFileInto('bob', 'Administratie/Inkoop'));
		$this->assertFalse($this->access->canFileInto('bob', 'Personeel'), 'no share of Personeel');
	}

	public function testTheIntakeInsideTheArchiveIsNoPlaceToFile(): void {
		// A team folder as the archive, with the intake folder inside it (design 0054).
		$sub = $this->folder(31, path: '/anna/files/Finance/To file/Old');
		$intake = $this->folder(self::INTAKE, children: ['Old' => $sub], path: '/anna/files/Finance/To file');
		$inkoop = $this->folder(22, path: '/anna/files/Finance/Inkoop');
		$this->sees('anna', self::ARCHIVE, $this->folder(self::ARCHIVE, children: ['To file' => $intake, 'Inkoop' => $inkoop], path: '/anna/files/Finance'));
		$this->sees('anna', self::INTAKE, $intake);
		$this->sees('anna', 22, $inkoop);
		$this->sees('anna', 31, $sub);

		$this->assertTrue($this->access->canFileInto('anna', 'Inkoop'));
		$this->assertFalse($this->access->canFileInto('anna', 'To file'));
		$this->assertFalse($this->access->canFileInto('anna', 'To file/Old'));
		$this->assertFalse($this->access->canFileInto('anna', 'To file/New'), 'not a new folder inside it either');
		// Refused for that reason, not for lack of access (9 Dec QA run).
		$this->assertTrue($this->access->isIntakeDestination('anna', 'To file'));
		$this->assertTrue($this->access->isIntakeDestination('anna', 'To file/New'));
		$this->assertFalse($this->access->isIntakeDestination('anna', 'Inkoop'));
	}

	public function testReadOnlyIsNotEnoughToFile(): void {
		$this->archive();
		$this->sees('bob', 22, $this->folder(22, creatable: false));

		$this->assertFalse($this->access->canFileInto('bob', 'Administratie/Inkoop'));
	}

	public function testNewFoldersNeedCreateRightsInTheDeepestOneThatExists(): void {
		$this->archive();
		$this->sees('bob', 22, $this->folder(22));

		$this->assertTrue($this->access->canFileInto('bob', 'Administratie/Inkoop/2026/Groothandel Brink'));
		[$folder, $missing] = $this->access->destinationFor('bob', 'Administratie/Inkoop/2026/Groothandel Brink');
		$this->assertSame(22, $folder->getId());
		$this->assertSame(['2026', 'Groothandel Brink'], $missing);
	}

	public function testAFileInTheWayOfAFolderIsNoDestination(): void {
		$this->archive();
		$this->sees('anna', 29, $this->file(29));

		$this->assertFalse($this->access->canFileInto('anna', 'notes.txt/2026'));
	}

	public function testDecidingNeedsTheDocumentAndTheDestination(): void {
		$this->archive();
		$this->sees('bob', 5, $this->file(5));
		$this->sees('bob', 22, $this->folder(22));
		$filing = ['file_id' => 5, 'action' => ['folder' => 'Administratie/Inkoop']];

		$this->assertTrue($this->access->canDecide('bob', $filing));
		$this->assertFalse($this->access->canDecide('bob', $filing, 'Personeel'), 'a change to a folder he cannot reach');
		$this->assertFalse($this->access->canDecide('carol', $filing));
	}

	public function testUndoNeedsTheRightToTakeItOutOfTheArchive(): void {
		$this->sees('bob', self::INTAKE, $this->folder(self::INTAKE));
		$this->sees('bob', 5, $this->file(5, deletable: false));
		$this->sees('carol', self::INTAKE, $this->folder(self::INTAKE));
		$this->sees('carol', 5, $this->file(5));
		$this->sees('dave', self::INTAKE, $this->folder(self::INTAKE, creatable: false));
		$this->sees('dave', 5, $this->file(5));
		$filing = ['file_id' => 5];

		$this->assertFalse($this->access->canUndo('bob', $filing), 'read-only in the archive');
		$this->assertTrue($this->access->canUndo('carol', $filing));
		$this->assertFalse($this->access->canUndo('dave', $filing), 'cannot put it back in the intake folder');
	}

	/**
	 * A team folder (design 0054): every member sees the same folders, ids and
	 * all. Bob's own view of the archive: Administratie/Inkoop (id 22).
	 */
	private function bobsArchive(bool $creatable = true): void {
		$inkoop = $this->folder(22, creatable: $creatable);
		$administratie = $this->folder(21, creatable: $creatable, children: ['Inkoop' => $inkoop]);
		$this->sees('bob', self::ARCHIVE, $this->folder(self::ARCHIVE, creatable: $creatable, children: ['Administratie' => $administratie]));
		$this->sees('bob', 21, $administratie);
		$this->sees('bob', 22, $inkoop);
	}

	public function testATeamFolderStillWorksWhenThePersonWhoConnectedLeaves(): void {
		$this->bobsArchive(); // anna, who connected, left the group: she sees nothing

		$this->assertTrue($this->access->canFileInto('bob', 'Administratie/Inkoop'));
		[$folder, $missing] = $this->access->destinationFor('bob', 'Administratie/Inkoop/2026');
		$this->assertSame(22, $folder->getId());
		$this->assertSame(['2026'], $missing);
	}

	public function testReadOnlyInTheirOwnViewIsStillNotEnough(): void {
		$this->bobsArchive(creatable: false);

		$this->assertFalse($this->access->canFileInto('bob', 'Administratie/Inkoop'));
	}

	public function testAFolderHiddenByTheAclIsNotOneToCreateAgain(): void {
		$this->archive(); // anna still sees Administratie/Inkoop and Personeel
		// Bob sees the archive, but the team folder's ACL hides Personeel from him.
		$this->sees('bob', self::ARCHIVE, $this->folder(self::ARCHIVE, children: ['Administratie' => $this->folder(21)]));

		$this->assertFalse($this->access->canFileInto('bob', 'Personeel'));
		$this->assertFalse($this->access->canFileInto('bob', 'Personeel/2026'));
		$this->assertTrue($this->access->canFileInto('bob', 'Nieuw'), 'a folder nobody has yet he may create');
	}

	public function testAProposalIntoAHiddenFolderIsShownWithoutTheFolder(): void {
		$this->archive();
		$this->sees('bob', self::ARCHIVE, $this->folder(self::ARCHIVE, children: ['Administratie' => $this->folder(21, children: ['Inkoop' => $this->folder(22)])]));
		$filing = ['file_id' => 5, 'status' => 'proposed',
			'action' => ['folder' => 'Personeel/Loonstroken/2026', 'name' => '2026-11 Loonstrook Aoife.pdf'],
			'proposal' => ['folder' => 'Personeel/Loonstroken/2026', 'name' => '2026-11 Loonstrook Aoife.pdf', 'new_folders' => ['Personeel/Loonstroken/2026']]];

		$this->assertFalse($this->access->seesFolder('bob', 'Personeel/Loonstroken/2026'));
		$seen = $this->access->forViewer('bob', $filing);
		$this->assertTrue($seen['destination_hidden']);
		$this->assertFalse($seen['can_decide']);
		$this->assertNull($seen['action']['folder']);
		$this->assertNull($seen['proposal']['name']);
		$this->assertSame([], $seen['proposal']['new_folders']);
		$this->assertStringNotContainsString('Personeel', json_encode($seen));

		$this->assertTrue($this->access->seesFolder('bob', 'Administratie/Inkoop/2026'), 'a folder he sees, with a new year below');
		$this->assertSame($filing, $this->access->forViewer('anna', $filing), 'the filing account sees it all');
		$open = ['action' => ['folder' => 'Administratie/Inkoop'], 'proposal' => ['folder' => 'Administratie/Inkoop']];
		$this->assertSame($open, $this->access->forViewer('bob', $open));
		$this->assertNull($this->access->forViewer('bob', null));
	}

	public function testASkippedFailedOrUndoneFilingIntoAHiddenFolderKeepsItHiddenToo(): void {
		$this->archive();
		$this->sees('bob', self::ARCHIVE, $this->folder(self::ARCHIVE, children: ['Administratie' => $this->folder(21)]));
		$failed = ['file_id' => 5, 'status' => 'failed', 'path' => '/Finance/Archief/Personeel/Loonstroken/2026/Loonstrook.pdf',
			'error' => 'Could not move it to Personeel/Loonstroken/2026',
			'action' => ['folder' => 'Personeel/Loonstroken/2026', 'name' => 'Loonstrook.pdf', 'error' => 'Personeel is locked'],
			'proposal' => ['folder' => 'Personeel/Loonstroken/2026', 'name' => 'Loonstrook.pdf', 'new_folders' => []]];

		$seen = $this->access->forViewer('bob', $failed);
		$this->assertTrue($seen['destination_hidden']);
		$this->assertNull($seen['path']);
		$this->assertStringNotContainsString('Personeel', json_encode($seen));

		$undone = ['path' => '/Finance/Inbox/Loonstrook.pdf'] + $failed;
		$this->assertSame('/Finance/Inbox/Loonstrook.pdf', $this->access->forViewer('bob', $undone)['path'], 'back in the intake folder: that path he sees');
	}

	public function testARuleIntoAHiddenFolderIsHidden(): void {
		$this->archive();
		$this->sees('bob', self::ARCHIVE, $this->folder(self::ARCHIVE, children: ['Administratie' => $this->folder(21, children: ['Inkoop' => $this->folder(22)])]));
		$this->sees('carl', self::INTAKE, $this->folder(self::INTAKE)); // only the intake folder, not the archive

		$this->assertSame('Personeel/Loonstroken', Access::fixedPart('Personeel/Loonstroken/{year}'));
		$this->assertSame('', Access::fixedPart('{party}/{year}'));
		$this->assertFalse($this->access->seesRule('bob', 'Personeel/Loonstroken/{year}'));
		$this->assertTrue($this->access->seesRule('bob', 'Administratie/Inkoop/{year}/{party}'));
		$this->assertTrue($this->access->seesRule('bob', 'Nieuw/{year}'), 'a folder nobody has yet names nothing hidden');
		$this->assertTrue($this->access->seesRule('bob', '{party}/{year}'));
		$this->assertFalse($this->access->seesRule('carl', 'Administratie/Inkoop/{year}'), 'no view of the archive at all');
		$this->assertTrue($this->access->seesRule('anna', 'Personeel/Loonstroken/{year}'), 'the filing account sees it all');
	}

	public function testAShareOfOnlyASubfolderNeedsTheFilingAccountToStillSeeTheArchive(): void {
		$this->sees('bob', 22, $this->folder(22)); // and anna no longer sees anything

		$this->assertFalse($this->access->canFileInto('bob', 'Administratie/Inkoop'));
	}

	public function testThePathIsTheFilingAccountsWhileItStillSeesIt(): void {
		$this->sees('anna', 5, $this->file(5, path: '/anna/files/Finance/Archief/Inkoop/factuur.pdf'));
		$this->sees('bob', 5, $this->file(5, path: '/bob/files/Finance/Archief/Inkoop/factuur.pdf'));

		$this->assertSame('/Finance/Archief/Inkoop/factuur.pdf', $this->access->recordedPath(5, 'bob'));
	}

	public function testWhenTheFilingAccountLostAccessThePathComesFromThePersonsViewUnderTheRecordedFolder(): void {
		// A shared personal folder, mounted for bob under another name.
		$this->sees('bob', self::ARCHIVE, $this->folder(self::ARCHIVE, path: '/bob/files/Archief (anna)'));
		$this->sees('bob', self::INTAKE, $this->folder(self::INTAKE, path: '/bob/files/Inbox (anna)'));
		$this->sees('bob', 5, $this->file(5, path: '/bob/files/Archief (anna)/Inkoop/factuur.pdf'));
		$this->sees('bob', 6, $this->file(6, path: '/bob/files/Inbox (anna)/scan.pdf'));
		$this->sees('bob', 7, $this->file(7, path: '/bob/files/Elders/notes.pdf'));

		$this->assertSame('/Finance/Archief/Inkoop/factuur.pdf', $this->access->recordedPath(5, 'bob'));
		$this->assertSame('/Finance/Inbox/scan.pdf', $this->access->recordedPath(6, 'bob'));
		$this->assertNull($this->access->recordedPath(7, 'bob'), 'outside the intake and the archive');
		$this->assertNull($this->access->recordedPath(5), 'nobody to ask');
	}
}
