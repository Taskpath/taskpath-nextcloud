<?php

declare(strict_types=1);

namespace OCA\Taskpath\Service;

use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\IGroupManager;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Team folders at setup (design 0054). A team folder is another app's mount: it
 * is recognised by its mount point class, never required, and asked about only
 * through that app when it's there. Access to a team folder comes from the
 * groups assigned to it, not from shares.
 */
class TeamFolders {
	private const MOUNT = 'OCA\GroupFolders\Mount\GroupMountPoint';
	private const MANAGER = 'OCA\GroupFolders\Folder\FolderManager';

	public function __construct(
		private ContainerInterface $container,
		private IGroupManager $groups,
		private LoggerInterface $logger,
	) {
	}

	/** The team folder the node lives in, or null for a personal or shared folder. */
	public function of(Node $node): ?TeamFolder {
		$mount = $node->getMountPoint();
		if (!is_a($mount, self::MOUNT) || !method_exists($mount, 'getFolderId')) {
			return null;
		}
		$mountPath = rtrim($mount->getMountPoint(), '/');
		return new TeamFolder((int)$mount->getFolderId(), basename($mountPath), rtrim($node->getPath(), '/') === $mountPath);
	}

	/**
	 * Where the intake folder goes: inside the team folder when the archive is the
	 * team folder itself, so everyone in it can drop documents; otherwise next to
	 * the archive, as before (in the user's home when the archive is the home).
	 */
	public function intakeParent(Folder $archive, Folder $home): Folder {
		if ($archive->getId() === $home->getId() || $this->of($archive)?->isRoot) {
			return $archive;
		}
		return $archive->getParent();
	}

	/**
	 * The names of the groups and teams the team folder is given to, for "everyone
	 * in …". Empty when the Team folders app can't say, so the page names the
	 * folder instead.
	 *
	 * @return string[]
	 */
	public function groupNames(int $folderId): array {
		$names = [];
		foreach ($this->mappings($folderId) as $id => $mapping) {
			$name = is_array($mapping) ? ($mapping['displayName'] ?? null) : (is_object($mapping) && isset($mapping->displayName) ? $mapping->displayName : null);
			if (!is_string($name) || $name === '') {
				$name = $this->groups->get((string)$id)?->getDisplayName() ?? (string)$id;
			}
			$names[] = $name;
		}
		return array_values(array_unique($names));
	}

	/**
	 * The people the team folder is given to, through its groups and teams, at
	 * most $limit per group or team. Asked through the Team folders app when it
	 * can say; otherwise from the groups it names. Empty when neither works.
	 *
	 * @return list<string> user ids
	 */
	public function memberIds(int $folderId, int $limit): array {
		try {
			if (class_exists(self::MANAGER)) {
				$manager = $this->container->get(self::MANAGER);
				if (method_exists($manager, 'searchUsers')) {
					$found = $manager->searchUsers($folderId, '', $limit);
					return array_values(array_unique(array_map(fn ($user) => (string)(is_array($user) ? ($user['uid'] ?? '') : $user), $found)));
				}
			}
		} catch (\Throwable $e) {
			$this->logger->info('Taskpath: could not ask Team folders who is in the folder: ' . $e->getMessage(), ['app' => 'taskpath']);
		}
		$uids = [];
		foreach ($this->mappings($folderId) as $id => $mapping) {
			foreach ($this->groups->get((string)$id)?->searchUsers('', $limit) ?? [] as $user) {
				$uids[] = $user->getUID();
			}
		}
		return array_values(array_unique($uids));
	}

	/** What the Team folders app says the folder is given to, keyed by group or team id. */
	private function mappings(int $folderId): iterable {
		try {
			if (!class_exists(self::MANAGER)) {
				return [];
			}
			$manager = $this->container->get(self::MANAGER);
			if (!method_exists($manager, 'getFolder')) {
				return [];
			}
			$folder = $manager->getFolder($folderId);
		} catch (\Throwable $e) {
			$this->logger->info('Taskpath: could not ask Team folders who has the folder: ' . $e->getMessage(), ['app' => 'taskpath']);
			return [];
		}
		$mappings = is_array($folder) ? ($folder['groups'] ?? []) : (is_object($folder) && isset($folder->groups) ? $folder->groups : []);
		return is_iterable($mappings) ? $mappings : [];
	}
}
