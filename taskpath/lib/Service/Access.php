<?php

declare(strict_types=1);

namespace OCA\Taskpath\Service;

use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;

/**
 * Who may do what with the shared intake folder (design 0020 §2), asked of
 * Nextcloud as that person, every time: what they can see in Files is what they
 * can see here, and they can file a document only where they could put it
 * themselves. No copy of permissions is kept.
 */
class Access {
	public function __construct(
		private IRootFolder $root,
		private Connection $connection,
	) {
	}

	/** The intake folder as this person sees it, or null if it isn't shared with them. */
	public function intakeFor(string $uid): ?Folder {
		$readable = null;
		foreach ($this->nodesFor($uid, $this->connection->intakeId()) as $intake) {
			if ($intake instanceof Folder && $intake->isReadable()) {
				if ($intake->isCreatable()) {
					return $intake; // the view they can add to, if they have one
				}
				$readable ??= $intake;
			}
		}
		return $readable;
	}

	public function canRead(string $uid, int $fileId): bool {
		foreach ($this->nodesFor($uid, $fileId) as $file) {
			if ($file instanceof File && $file->isReadable()) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Can this person put a document in this folder under the archive: create a
	 * file there, or create the missing folders in the deepest one that exists.
	 * The folder is found in this person's own view of the archive (design 0054),
	 * so it keeps working when the person who connected leaves a team folder. A
	 * share of just that subfolder counts too.
	 */
	public function canFileInto(string $uid, string $folder): bool {
		return $this->destinationFor($uid, $folder) !== null;
	}

	/**
	 * A folder a person typed, relative to the archive. "Folder in Archive" takes a
	 * path inside the archive, but people copy the path Files shows them, starting
	 * at their own root ("/Archive/Accounts/2026"): that one starts with the
	 * archive as this person sees it, and is cut back to the part inside it, so it
	 * never becomes a second archive inside the first. Anything else is left as
	 * it is (and checked as a path inside the archive, as before).
	 */
	public function insideArchive(string $uid, string $folder): string {
		$folder = trim($folder);
		if (!str_starts_with($folder, '/')) {
			return $folder;
		}
		$home = null;
		try {
			$home = $this->root->getUserFolder($uid);
		} catch (\Exception) {
			return $folder;
		}
		foreach ($this->nodesFor($uid, $this->connection->archiveId()) as $archive) {
			$seen = $home->getRelativePath($archive->getPath());
			if ($seen === null) {
				continue;
			}
			$prefix = rtrim($seen, '/');
			if ($folder === $prefix || str_starts_with($folder, $prefix . '/')) {
				return trim(substr($folder, strlen($prefix)), '/');
			}
		}
		return $folder;
	}

	/**
	 * Where this person would put a document for this folder under the archive:
	 * the deepest existing folder, as they see it and can add to, plus the
	 * folders still to create in it. Null if they can't.
	 *
	 * @return array{0: Folder, 1: string[]}|null
	 */
	public function destinationFor(string $uid, string $folder): ?array {
		$destination = $this->findDestination($uid, $folder);
		// The intake folder can sit inside the archive (a team folder, design 0054):
		// filing into it, or below it, would put the document back where it came from.
		return $destination !== null && $this->isInIntake($uid, $destination[0]) ? null : $destination;
	}

	/** Whether this folder, under the archive, is the intake folder or inside it: refused, with that reason. */
	public function isIntakeDestination(string $uid, string $folder): bool {
		$destination = $this->findDestination($uid, $folder);
		return $destination !== null && $this->isInIntake($uid, $destination[0]);
	}

	private function isInIntake(string $uid, Folder $folder): bool {
		foreach ($this->nodesFor($uid, $this->connection->intakeId()) as $intake) {
			if ($folder->getId() === $intake->getId() || str_starts_with($folder->getPath(), rtrim($intake->getPath(), '/') . '/')) {
				return true;
			}
		}
		return false;
	}

	/** @return array{0: Folder, 1: string[]}|null */
	private function findDestination(string $uid, string $folder): ?array {
		$segments = array_values(array_filter(array_map('trim', explode('/', $folder)), fn ($s) => $s !== ''));
		// As this person: their own view of the archive, then down the path.
		$account = $this->connection->filingAccount();
		$accountsArchive = $account && $account !== $uid ? $this->nodeFor($account, $this->connection->archiveId()) : null;
		foreach ($this->nodesFor($uid, $this->connection->archiveId()) as $archive) {
			if ($archive instanceof Folder) {
				$destination = $this->destinationBelow($uid, $archive, $segments);
				// A folder that exists but is hidden from them (team folder ACL) isn't one
				// to create again: if the filing account sees deeper, they can't file there.
				if ($destination !== null && $destination[1] !== [] && $accountsArchive instanceof Folder
					&& $this->existingDepth($accountsArchive, $segments) > count($segments) - count($destination[1])) {
					return null;
				}
				if ($destination !== null) {
					return $destination;
				}
			}
		}
		// They see only a subfolder of the archive (a share of its own), or their view
		// stops short of it. Then the path can only be walked through the filing
		// account's view, while it has one (FilingAccount checks it and asks for
		// another when it doesn't); the folder is still looked up by id as them.
		return $accountsArchive instanceof Folder ? $this->destinationBelow($uid, $accountsArchive, $segments) : null;
	}

	/** @param string[] $segments How many of these folders exist, from the top. */
	private function existingDepth(Folder $folder, array $segments): int {
		$depth = 0;
		foreach ($segments as $segment) {
			if (!$folder->nodeExists($segment)) {
				break;
			}
			$next = $folder->get($segment);
			if (!$next instanceof Folder) {
				break;
			}
			$folder = $next;
			$depth++;
		}
		return $depth;
	}

	/**
	 * Walks down from the archive as far as the folders exist, then finds that
	 * deepest folder by id as this person, in a view they can add to.
	 *
	 * @param string[] $segments
	 * @return array{0: Folder, 1: string[]}|null
	 */
	private function destinationBelow(string $uid, Folder $target, array $segments): ?array {
		while ($segments !== [] && $target->nodeExists($segments[0])) {
			$next = $target->get($segments[0]);
			if (!$next instanceof Folder) {
				return null; // a file is in the way
			}
			$target = $next;
			array_shift($segments);
		}
		foreach ($this->nodesFor($uid, $target->getId()) as $seen) {
			if ($seen instanceof Folder && $seen->isCreatable()) {
				return [$seen, $segments];
			}
		}
		return null;
	}

	/** The document as this person sees it, where they may also move it away. */
	public function movableFor(string $uid, int $fileId): ?File {
		foreach ($this->nodesFor($uid, $fileId) as $file) {
			if ($file instanceof File && $file->isReadable() && $file->isDeletable()) {
				return $file;
			}
		}
		return null;
	}

	/**
	 * The path Taskpath records for a node, from wherever it was moved: as the
	 * filing account sees it. When the filing account no longer sees it (it left
	 * the team folder, or lost the share), it's worked out from this person's view
	 * instead: the node's place under the intake or the archive, put under the
	 * paths Taskpath already has for those folders. So the path means the same
	 * whoever looked it up.
	 */
	public function recordedPath(int $id, ?string $uid = null): ?string {
		$account = $this->connection->filingAccount();
		$node = $account ? $this->nodeFor($account, $id) : null;
		if ($node) {
			return $this->root->getUserFolder($account)->getRelativePath($node->getPath());
		}
		return $uid !== null && $uid !== $account ? $this->pathAsSeenBy($uid, $id) : null;
	}

	private function pathAsSeenBy(string $uid, int $id): ?string {
		$bases = [
			[$this->connection->archiveId(), $this->connection->archivePath()],
			[$this->connection->intakeId(), $this->connection->intakePath()],
		];
		foreach ($this->nodesFor($uid, $id) as $node) {
			foreach ($bases as [$folderId, $recorded]) {
				foreach ($this->nodesFor($uid, $folderId) as $folder) {
					$prefix = rtrim($folder->getPath(), '/') . '/';
					if (str_starts_with($node->getPath(), $prefix)) {
						return rtrim($recorded, '/') . '/' . substr($node->getPath(), strlen($prefix));
					}
				}
			}
		}
		return null;
	}

	/**
	 * Whether this person can see where a filing is going: every folder of the path
	 * that exists for the filing account exists for them too. A team folder can hide
	 * a subfolder from some members (ACL); for them even the folder's name stays
	 * hidden, so the proposal is shown without it (see forViewer()).
	 */
	public function seesFolder(string $uid, string $folder): bool {
		$segments = array_values(array_filter(array_map('trim', explode('/', $folder)), fn ($s) => $s !== ''));
		$account = $this->connection->filingAccount();
		if ($segments === [] || !$account || $account === $uid) {
			return true;
		}
		$accountsArchive = $this->nodeFor($account, $this->connection->archiveId());
		if (!$accountsArchive instanceof Folder) {
			return true;
		}
		$theirs = 0;
		foreach ($this->nodesFor($uid, $this->connection->archiveId()) as $archive) {
			if ($archive instanceof Folder) {
				$theirs = max($theirs, $this->existingDepth($archive, $segments));
			}
		}
		return $this->existingDepth($accountsArchive, $segments) <= $theirs;
	}

	/**
	 * A filing as this person may see it: when it's going to a folder hidden from
	 * them, the folder, the proposed name and the folders to create are left out, and
	 * destination_hidden says so. They can still see the document itself (it's in
	 * the intake folder they share), but not the hidden folder's name.
	 *
	 * @param array<string, mixed>|null $filing
	 * @return array<string, mixed>|null
	 */
	public function forViewer(string $uid, ?array $filing): ?array {
		if ($filing === null) {
			return null;
		}
		$folder = (string)($filing['action']['folder'] ?? $filing['proposal']['folder'] ?? '');
		if ($folder === '' || $this->seesFolder($uid, $folder)) {
			return $filing;
		}
		foreach (['action', 'proposal'] as $part) {
			if (is_array($filing[$part] ?? null)) {
				$filing[$part]['folder'] = null;
				$filing[$part]['name'] = null;
				if ($part === 'proposal') {
					$filing[$part]['new_folders'] = [];
				}
			}
		}
		// Once filed or on its way, the path is the hidden folder's too; an error may name it.
		$intake = rtrim($this->connection->intakePath(), '/') . '/';
		if (isset($filing['path']) && !str_starts_with((string)$filing['path'], $intake)) {
			$filing['path'] = null;
		}
		$filing['error'] = null;
		if (is_array($filing['action'] ?? null)) {
			$filing['action']['error'] = null;
		}
		$filing['destination_hidden'] = true;
		$filing['can_decide'] = false;
		return $filing;
	}

	/**
	 * Whether this person may see a rule's folder pattern: the folders it names
	 * before its first placeholder ("Staff/Payslips" of "Staff/Payslips/{year}")
	 * must not be hidden from them, as for a proposal (seesFolder()).
	 */
	public function seesRule(string $uid, string $folderPattern): bool {
		return $this->seesFolder($uid, self::fixedPart($folderPattern));
	}

	/** The folders of a pattern before its first placeholder. */
	public static function fixedPart(string $pattern): string {
		$fixed = [];
		foreach (explode('/', $pattern) as $segment) {
			if (str_contains($segment, '{')) {
				break;
			}
			$fixed[] = $segment;
		}
		return implode('/', $fixed);
	}

	/** Approve, change or skip: read the document, and file it where it's going. */
	public function canDecide(string $uid, array $filing, ?string $folder = null): bool {
		return $this->canRead($uid, (int)$filing['file_id'])
			&& $this->canFileInto($uid, $folder ?? (string)($filing['action']['folder'] ?? ''));
	}

	/**
	 * Undo: take the filed document out of the archive (so they must be allowed to
	 * remove it there) and put it back in the intake folder.
	 */
	public function canUndo(string $uid, array $filing): bool {
		$intake = $this->intakeFor($uid);
		return $intake !== null && $intake->isCreatable() && $this->movableFor($uid, (int)$filing['file_id']) !== null;
	}

	private function nodeFor(string $uid, ?int $id): ?Node {
		return $this->nodesFor($uid, $id)[0] ?? null;
	}

	/**
	 * Every place this person sees the node: shared twice (the archive read-only,
	 * a subfolder of it writable) means two, with different permissions.
	 *
	 * @return Node[]
	 */
	private function nodesFor(string $uid, ?int $id): array {
		if (!$id || !$this->connection->isReady()) {
			return [];
		}
		try {
			return $this->root->getUserFolder($uid)->getById($id);
		} catch (\Exception) {
			return [];
		}
	}
}
