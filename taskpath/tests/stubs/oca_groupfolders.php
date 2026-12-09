<?php

declare(strict_types=1);

// The Team folders app's mount point and folder manager, as far as Taskpath asks
// them (FilingAccount). Not part of nextcloud/ocp; for unit tests only.

namespace OCA\GroupFolders\Mount;

abstract class GroupMountPoint implements \OCP\Files\Mount\IMountPoint {
	abstract public function getFolderId(): int;
}

namespace OCA\GroupFolders\Folder;

class FolderManager {
	public function canManageACL(int $folderId, \OCP\IUser $user): bool {
		return false;
	}
}
