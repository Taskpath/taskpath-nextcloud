<?php

declare(strict_types=1);

namespace OCA\Taskpath\Service;

/**
 * A folder of the Team folders app that a node lives in (design 0054). Its
 * name is the mount point's, the same for every member.
 */
final class TeamFolder {
	public function __construct(
		public readonly int $id,
		public readonly string $name,
		/** The node is the team folder itself, not a folder inside it. */
		public readonly bool $isRoot,
	) {
	}
}
