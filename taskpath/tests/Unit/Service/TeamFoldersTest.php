<?php

declare(strict_types=1);

namespace OCA\Taskpath\Tests\Unit\Service;

require_once __DIR__ . '/../../stubs/oca_groupfolders.php';

use OCA\GroupFolders\Folder\FolderManager;
use OCA\GroupFolders\Mount\GroupMountPoint;
use OCA\Taskpath\Service\TeamFolders;
use OCP\Files\Folder;
use OCP\Files\Mount\IMountPoint;
use OCP\IGroup;
use OCP\IGroupManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * Setting up on a team folder (design 0054): the intake goes inside the team
 * folder when it is the archive, and the page names the folder's groups.
 */
class TeamFoldersTest extends TestCase {
	private const HOME = 1;

	private ?FolderManager $manager = null;
	/** @var array<string, string> */
	private array $groupNames = [];

	private function service(): TeamFolders {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(fn () => $this->manager ?? throw new \RuntimeException('Team folders is not installed'));
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('get')->willReturnCallback(function (string $gid): ?IGroup {
			if (!isset($this->groupNames[$gid])) {
				return null;
			}
			$group = $this->createMock(IGroup::class);
			$group->method('getDisplayName')->willReturn($this->groupNames[$gid]);
			return $group;
		});
		return new TeamFolders($container, $groups, new NullLogger());
	}

	private function teamMount(int $folderId, string $mountPoint): IMountPoint {
		$mount = $this->createMock(GroupMountPoint::class);
		$mount->method('getFolderId')->willReturn($folderId);
		$mount->method('getMountPoint')->willReturn($mountPoint);
		return $mount;
	}

	private function personalMount(): IMountPoint {
		$mount = $this->createMock(IMountPoint::class);
		$mount->method('getMountPoint')->willReturn('/anna/');
		return $mount;
	}

	private function folder(int $id, string $path, IMountPoint $mount, ?Folder $parent = null): Folder {
		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn($id);
		$folder->method('getPath')->willReturn($path);
		$folder->method('getMountPoint')->willReturn($mount);
		if ($parent !== null) {
			$folder->method('getParent')->willReturn($parent);
		}
		return $folder;
	}

	public function testAPersonalFolderIsNoTeamFolder(): void {
		$archive = $this->folder(5, '/anna/files/Archief', $this->personalMount());
		$this->assertNull($this->service()->of($archive));
	}

	public function testTheTeamFolderItselfIsItsRoot(): void {
		$archive = $this->folder(5, '/anna/files/Finance', $this->teamMount(7, '/anna/files/Finance/'));
		$team = $this->service()->of($archive);
		$this->assertNotNull($team);
		$this->assertSame(7, $team->id);
		$this->assertSame('Finance', $team->name);
		$this->assertTrue($team->isRoot);
	}

	public function testAFolderInsideATeamFolderIsNotItsRoot(): void {
		$archive = $this->folder(6, '/anna/files/Finance/Archief', $this->teamMount(7, '/anna/files/Finance/'));
		$team = $this->service()->of($archive);
		$this->assertSame('Finance', $team?->name);
		$this->assertFalse($team?->isRoot);
	}

	public function testTheIntakeGoesInsideATeamFolderThatIsTheArchive(): void {
		$home = $this->folder(self::HOME, '/anna/files', $this->personalMount());
		$archive = $this->folder(5, '/anna/files/Finance', $this->teamMount(7, '/anna/files/Finance/'), $home);
		$this->assertSame($archive, $this->service()->intakeParent($archive, $home));
	}

	public function testTheIntakeGoesNextToAnArchiveInsideATeamFolder(): void {
		$home = $this->folder(self::HOME, '/anna/files', $this->personalMount());
		$mount = $this->teamMount(7, '/anna/files/Finance/');
		$team = $this->folder(5, '/anna/files/Finance', $mount, $home);
		$archive = $this->folder(6, '/anna/files/Finance/Archief', $mount, $team);
		$this->assertSame($team, $this->service()->intakeParent($archive, $home));
	}

	public function testTheIntakeGoesNextToAPersonalArchiveAsBefore(): void {
		$home = $this->folder(self::HOME, '/anna/files', $this->personalMount());
		$archive = $this->folder(5, '/anna/files/Archief', $this->personalMount(), $home);
		$this->assertSame($home, $this->service()->intakeParent($archive, $home));
	}

	public function testTheIntakeGoesInTheHomeWhenTheHomeIsTheArchive(): void {
		$home = $this->folder(self::HOME, '/anna/files', $this->personalMount());
		$this->assertSame($home, $this->service()->intakeParent($home, $home));
	}

	public function testGroupNamesFromAnOlderTeamFoldersArray(): void {
		$this->manager = $this->createMock(FolderManager::class);
		$this->manager->method('getFolder')->willReturn(['groups' => [
			'finance' => ['displayName' => 'Finance team', 'permissions' => 31, 'type' => 'group'],
			'board' => 31,
		]]);
		$this->groupNames = ['board' => 'Board'];
		$this->assertSame(['Finance team', 'Board'], $this->service()->groupNames(7));
	}

	public function testGroupNamesFromANewerTeamFoldersObject(): void {
		$folder = new \stdClass();
		$folder->groups = ['finance' => (object)['displayName' => 'Finance team']];
		$this->manager = $this->createMock(FolderManager::class);
		$this->manager->method('getFolder')->willReturn($folder);
		$this->assertSame(['Finance team'], $this->service()->groupNames(7));
	}

	public function testNoGroupNamesWhenTeamFoldersCantSay(): void {
		$this->manager = $this->createMock(FolderManager::class);
		$this->manager->method('getFolder')->willThrowException(new \ArgumentCountError('getFolder() expects 2 arguments'));
		$this->assertSame([], $this->service()->groupNames(7));
	}

	public function testNoGroupNamesWithoutTeamFolders(): void {
		$this->assertSame([], $this->service()->groupNames(7));
	}

	public function testMembersAsTheTeamFoldersAppNamesThem(): void {
		$this->manager = $this->createMock(FolderManager::class);
		$this->manager->method('searchUsers')->willReturn([['uid' => 'anna', 'displayname' => 'Anna'], ['uid' => 'carol', 'displayname' => 'Carol']]);
		$this->assertSame(['anna', 'carol'], $this->service()->memberIds(7, 200));
	}

	public function testNoMembersWithoutTeamFolders(): void {
		$this->assertSame([], $this->service()->memberIds(7, 200));
	}
}
