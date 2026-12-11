<?php

declare(strict_types=1);

namespace OCA\Taskpath\Tests\Unit\Service;

require_once __DIR__ . '/../../stubs/oca_groupfolders.php';

use OCA\GroupFolders\Folder\FolderManager;
use OCA\GroupFolders\Mount\GroupMountPoint;
use OCA\Taskpath\Service\AccessDenied;
use OCA\Taskpath\Service\Connection;
use OCA\Taskpath\Service\FilingAccount;
use OCA\Taskpath\Service\TaskpathClient;
use OCA\Taskpath\Service\TeamFolder;
use OCA\Taskpath\Service\TeamFolders;
use OCP\Files\Config\ICachedMountFileInfo;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMountPoint;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use OCP\Share\IManager as Shares;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * The filing account (design 0054): checked before background work, told once
 * per break on both sides, changed only by a person who manages the folder.
 */
class FilingAccountTest extends TestCase {
	private const INTAKE = 10;
	private const ARCHIVE = 20;
	private const TEAM_FOLDER = 7;

	private string $account = 'anna';
	private string $problem = '';
	private string $reported = '';
	/** @var array<string, array<int, list<Folder>>> */
	private array $views = [];
	/** @var array<string, IUser> */
	private array $users = [];
	/** @var list<string> */
	private array $admins = [];
	/** @var list<string> team folder managers */
	private array $managers = [];
	/** @var list<string> who Nextcloud says has the folders */
	private array $mounted = [];
	/** @var list<string> who the team folder is given to */
	private array $teamMembers = [];
	/** @var list<string> who a folder of someone's own is shared with, the owner included */
	private array $sharedWith = [];
	/** @var list<string> */
	private array $notified = [];
	private int $dismissed = 0;
	/** @var list<array> */
	private array $updates = [];
	private bool $taskpathDown = false;
	private TaskpathClient&MockObject $client;

	protected function setUp(): void {
		foreach (['anna' => 'Anna de Vries', 'bob' => 'Bob', 'carol' => 'Carol', 'root' => 'Admin'] as $uid => $name) {
			$this->user($uid, $name);
		}
		$this->client = $this->createMock(TaskpathClient::class);
		$this->client->method('updateConnection')->willReturnCallback(function (array $update): array {
			if ($this->taskpathDown) {
				throw new \RuntimeException('unreachable');
			}
			$this->updates[] = $update;
			return [];
		});
	}

	private function user(string $uid, string $name, bool $enabled = true): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$user->method('getDisplayName')->willReturn($name);
		$user->method('isEnabled')->willReturn($enabled);
		return $this->users[$uid] = $user;
	}

	private function service(): FilingAccount {
		$connection = $this->createMock(Connection::class);
		$connection->method('isReady')->willReturn(true);
		$connection->method('filingAccount')->willReturnCallback(fn (): ?string => $this->account ?: null);
		$connection->method('saveFilingAccount')->willReturnCallback(function (string $uid): void {
			$this->account = $uid;
		});
		$connection->method('intakeId')->willReturn(self::INTAKE);
		$connection->method('archiveId')->willReturn(self::ARCHIVE);
		$connection->method('intakePath')->willReturn('/Finance/To file');
		$connection->method('archivePath')->willReturn('/Finance');
		$connection->method('filingAccountProblem')->willReturnCallback(fn (): string => $this->problem);
		$connection->method('saveFilingAccountProblem')->willReturnCallback(function (string $problem): void {
			$this->problem = $problem;
		});
		$connection->method('filingAccountReported')->willReturnCallback(fn (): string => $this->reported);
		$connection->method('saveFilingAccountReported')->willReturnCallback(function (string $state): void {
			$this->reported = $state;
		});

		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturnCallback(function (string $uid): Folder {
			$home = $this->createMock(Folder::class);
			$home->method('getById')->willReturnCallback(fn (int $id): array => $this->views[$uid][$id] ?? []);
			return $home;
		});
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturnCallback(fn (string $uid): ?IUser => $this->users[$uid] ?? null);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->willReturnCallback(fn (string $uid): bool => in_array($uid, $this->admins, true));
		$adminGroup = $this->createMock(IGroup::class);
		$adminGroup->method('getUsers')->willReturnCallback(fn (): array => array_map(fn ($uid) => $this->users[$uid], $this->admins));
		$groups->method('get')->willReturnCallback(fn (string $gid): ?IGroup => $gid === 'admin' ? $adminGroup : null);
		$mounts = $this->createMock(IUserMountCache::class);
		$mounts->method('getMountsForFileId')->willReturnCallback(fn (): array => array_map(function (string $uid) {
			$mount = $this->createMock(ICachedMountFileInfo::class);
			$mount->method('getUser')->willReturn($this->users[$uid]);
			return $mount;
		}, $this->mounted));

		$notifications = $this->createMock(IManager::class);
		$notifications->method('createNotification')->willReturnCallback(function (): INotification {
			$notification = $this->createMock(INotification::class);
			foreach (['setApp', 'setDateTime', 'setObject', 'setSubject'] as $setter) {
				$notification->method($setter)->willReturnSelf();
			}
			$notification->method('setUser')->willReturnCallback(function (string $uid) use ($notification) {
				$this->notified[] = $uid;
				return $notification;
			});
			return $notification;
		});
		$notifications->method('markProcessed')->willReturnCallback(function (): void {
			$this->dismissed++;
		});

		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(fn (string $text, array $params = []): string => vsprintf($text, $params));
		$l10n = $this->createMock(IFactory::class);
		$l10n->method('get')->willReturn($l);

		$folders = $this->createMock(FolderManager::class);
		$folders->method('canManageACL')->willReturnCallback(fn (int $id, IUser $user): bool => $id === self::TEAM_FOLDER && in_array($user->getUID(), $this->managers, true));
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($folders);

		$teamFolders = $this->createMock(TeamFolders::class);
		$teamFolders->method('of')->willReturnCallback(fn (Folder $node): ?TeamFolder => $node->getMountPoint() instanceof GroupMountPoint
			? new TeamFolder(self::TEAM_FOLDER, 'Finance', true) : null);
		$teamFolders->method('memberIds')->willReturnCallback(fn (): array => $this->teamMembers);
		$shares = $this->createMock(Shares::class);
		$shares->method('getAccessList')->willReturnCallback(fn (): array => ['users' => $this->sharedWith]);

		return new FilingAccount($connection, $root, $users, $groups, $mounts, $notifications, $this->client, $l10n, $container, new NullLogger(),
			$teamFolders, $shares);
	}

	private function folder(int $id, bool $readable = true, bool $creatable = true, ?IMountPoint $mount = null, ?string $owner = null): Folder {
		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn($id);
		$folder->method('isReadable')->willReturn($readable);
		$folder->method('isCreatable')->willReturn($creatable);
		$folder->method('getMountPoint')->willReturn($mount ?? $this->createMock(IMountPoint::class));
		$folder->method('getOwner')->willReturn($owner === null ? null : $this->users[$owner]);
		return $folder;
	}

	/** This person has both folders, the archive writable unless said otherwise. */
	private function hasFolders(string $uid, bool $archiveWritable = true, ?IMountPoint $mount = null, ?string $owner = null): void {
		$this->views[$uid][self::INTAKE] = [$this->folder(self::INTAKE, mount: $mount, owner: $owner)];
		$this->views[$uid][self::ARCHIVE] = [$this->folder(self::ARCHIVE, creatable: $archiveWritable, mount: $mount, owner: $owner)];
		$this->mounted[] = $uid;
	}

	private function teamFolder(): IMountPoint {
		$mount = $this->createMock(GroupMountPoint::class);
		$mount->method('getFolderId')->willReturn(self::TEAM_FOLDER);
		return $mount;
	}

	public function testAnAccountThatSeesBothFoldersAndMayAddToTheArchiveIsFit(): void {
		$this->hasFolders('anna');

		$this->assertNull($this->service()->problemFor('anna'));
	}

	public function testWhatStopsAnAccount(): void {
		$this->hasFolders('bob', archiveWritable: false);
		$this->views['carol'][self::INTAKE] = [$this->folder(self::INTAKE)];
		$this->user('dave', 'Dave', enabled: false);
		$this->hasFolders('dave');
		$service = $this->service();

		$this->assertSame(FilingAccount::READ_ONLY, $service->problemFor('bob'));
		$this->assertSame(FilingAccount::NO_ARCHIVE, $service->problemFor('carol'));
		$this->assertSame(FilingAccount::NO_INTAKE, $service->problemFor('root'));
		$this->assertSame(FilingAccount::GONE, $service->problemFor('dave'), 'disabled');
		$this->assertSame(FilingAccount::GONE, $service->problemFor('erin'), 'deleted');
	}

	public function testABreakIsToldOnceOnBothSidesAndTheFixClearsIt(): void {
		$team = $this->teamFolder();
		$this->hasFolders('anna', mount: $team);
		$this->hasFolders('bob', mount: $team);
		$this->managers = ['bob'];
		$service = $this->service();

		$this->assertTrue($service->check());
		$this->assertSame([['filing_account' => 'ok', 'filing_account_name' => 'Anna de Vries']], $this->updates, 'Taskpath hears the state once');

		// Anna leaves the team folder.
		unset($this->views['anna']);
		$this->assertFalse($service->check());
		$this->assertFalse($service->check(), 'still broken');
		$this->assertSame(['bob'], $this->notified, 'the manager, once');
		$this->assertCount(2, $this->updates);
		$this->assertSame('needs_attention', $this->updates[1]['filing_account']);
		$this->assertStringContainsString('Anna de Vries can no longer see the intake folder Finance/To file', $this->updates[1]['filing_account_reason']);
		$this->assertStringContainsString('approving by hand still works', $this->updates[1]['filing_account_reason']);
		$this->assertSame('Anna de Vries', $this->updates[1]['filing_account_name']);
		$this->assertArrayNotHasKey('filing_account_fixers', $this->updates[1], 'the people who can fix it are told in Nextcloud only');

		// Bob picks himself.
		$service->change('bob', 'bob');
		$this->assertSame('bob', $this->account);
		$this->assertSame(1, $this->dismissed, 'the notification goes');
		$this->assertSame(['filing_account' => 'ok', 'filing_account_name' => 'Bob'], $this->updates[2]);
		$this->assertTrue($service->check());
		$this->assertCount(3, $this->updates, 'no news, nothing sent');
	}

	public function testAnotherReasonWithinTheSameBreakIsNotToldAgainInNextcloud(): void {
		$this->hasFolders('anna', archiveWritable: false, owner: 'anna');
		$service = $this->service();

		$this->assertFalse($service->check());
		unset($this->views['anna']);
		$this->assertFalse($service->check());

		$this->assertSame(['anna'], $this->notified, 'the owner of the folder, once');
		$this->assertCount(2, $this->updates, 'Taskpath gets the new reason');
	}

	public function testWhenTaskpathCantBeReachedItIsToldOnTheNextRun(): void {
		$this->hasFolders('anna');
		$this->taskpathDown = true;
		$service = $this->service();

		$this->assertTrue($service->check(), 'background work doesn\'t wait for Taskpath to hear it');
		$this->taskpathDown = false;
		$service->check();

		$this->assertCount(1, $this->updates);
	}

	public function testNobodyManagesTheFolderSoTheAdminsAreTold(): void {
		$this->hasFolders('anna', mount: $this->teamFolder());
		$this->admins = ['root'];
		unset($this->views['anna']);

		$this->service()->check();

		$this->assertSame(['root'], $this->notified);
	}

	public function testWhoMayChangeIt(): void {
		$team = $this->teamFolder();
		$this->hasFolders('anna', mount: $team);
		$this->hasFolders('bob', mount: $team);
		$this->hasFolders('carol', mount: $team);
		$this->managers = ['bob'];
		$this->admins = ['root'];
		$service = $this->service();

		$this->assertTrue($service->mayChange('bob'), 'manages the team folder');
		$this->assertTrue($service->mayChange('root'), 'an admin of this Nextcloud');
		$this->assertFalse($service->mayChange('carol'));
		$this->assertFalse($service->mayChange('anna'), 'being the filing account isn\'t enough');
	}

	public function testInAFolderOfTheirOwnTheOwnerMayChangeIt(): void {
		$this->hasFolders('anna', owner: 'anna');
		$this->hasFolders('bob', owner: 'anna');

		$this->assertTrue($this->service()->mayChange('anna'));
		$this->assertFalse($this->service()->mayChange('bob'));
	}

	public function testWhoMayChooseAnotherArchive(): void {
		$team = $this->teamFolder();
		$this->hasFolders('anna', mount: $team);
		$this->hasFolders('bob', mount: $team);
		$this->hasFolders('carol', mount: $team);
		$this->managers = ['bob'];
		$this->admins = ['root'];
		$service = $this->service();

		$this->assertTrue($service->mayChooseArchive('anna'), 'the filing account');
		$this->assertTrue($service->mayChooseArchive('bob'), 'manages the team folder');
		$this->assertTrue($service->mayChooseArchive('root'), 'an admin, even when someone else is the filing account');
		$this->assertFalse($service->mayChooseArchive('carol'), 'a member who doesn\'t manage it');
	}

	public function testANewArchiveHasToBeInTheFilingAccountsView(): void {
		$this->hasFolders('anna');
		$this->views['anna'][99] = [$this->folder(99)];
		$service = $this->service();

		$this->assertSame(99, $service->folderInView(99)?->getId());
		$this->assertNull($service->folderInView(98), 'a folder only someone else sees');
		$this->account = '';
		$this->assertNull($service->folderInView(99), 'no filing account');
	}

	public function testAutomaticFilingIsForTheManagersAndTheFilingAccount(): void {
		$team = $this->teamFolder();
		$this->hasFolders('anna', mount: $team);
		$this->hasFolders('bob', mount: $team);
		$this->hasFolders('carol', mount: $team);
		$this->managers = ['bob'];
		$this->admins = ['root'];
		$service = $this->service();

		$this->assertTrue($service->mayDecideAutomaticFiling('anna'));
		$this->assertTrue($service->mayDecideAutomaticFiling('bob'));
		$this->assertFalse($service->mayDecideAutomaticFiling('carol'));
		$this->assertFalse($service->mayDecideAutomaticFiling('root'), 'being an admin isn\'t enough');
	}

	public function testOnlySomeoneWhoCanActCanBePicked(): void {
		$this->hasFolders('anna', owner: 'anna');
		$this->hasFolders('bob', archiveWritable: false, owner: 'anna');
		$service = $this->service();

		try {
			$service->change('anna', 'bob');
			$this->fail('bob may not add to the archive');
		} catch (\RuntimeException $e) {
			$this->assertStringContainsString('Bob can no longer add to the archive Finance', $e->getMessage());
		}
		$this->assertSame('anna', $this->account);

		$this->expectException(AccessDenied::class);
		$service->change('bob', 'anna');
	}

	public function testThePickerListsEveryoneWithTheFoldersThoseWhoCanActFirst(): void {
		$this->hasFolders('carol', owner: 'anna');
		$this->hasFolders('bob', archiveWritable: false, owner: 'anna');
		$this->hasFolders('anna', owner: 'anna');

		$people = $this->service()->candidates();

		$this->assertSame(['anna', 'carol', 'bob'], array_column($people, 'id'));
		$this->assertSame([null, null, FilingAccount::READ_ONLY], array_column($people, 'problem'));
	}

	public function testAColleagueWhoNeverOpenedFilesIsListedFromTheTeamFoldersGroups(): void {
		$this->hasFolders('anna', mount: $this->teamFolder());
		$this->teamMembers = ['anna', 'carol'];
		// Carol never used Files: Nextcloud hasn't recorded her folders yet, but
		// opening them (as checking her does) works.
		$this->views['carol'][self::INTAKE] = [$this->folder(self::INTAKE, mount: $this->teamFolder())];
		$this->views['carol'][self::ARCHIVE] = [$this->folder(self::ARCHIVE, mount: $this->teamFolder())];

		$people = $this->service()->candidates();

		$this->assertSame(['anna', 'carol'], array_column($people, 'id'));
		$this->assertSame([null, null], array_column($people, 'problem'));
	}

	public function testAColleagueAFolderIsSharedWithIsListedBeforeOpeningFiles(): void {
		$this->hasFolders('anna', owner: 'anna');
		$this->sharedWith = ['anna', 'bob'];

		$people = $this->service()->candidates();

		$this->assertSame(['anna', 'bob'], array_column($people, 'id'));
		$this->assertSame(FilingAccount::NO_INTAKE, $people[1]['problem'], 'shown, with what stops him until his folders exist');
	}

	public function testADisabledColleagueIsNotListed(): void {
		$this->hasFolders('anna', owner: 'anna');
		$this->user('dave', 'Dave', enabled: false);
		$this->sharedWith = ['anna', 'dave'];

		$this->assertSame(['anna'], array_column($this->service()->candidates(), 'id'));
	}
}
