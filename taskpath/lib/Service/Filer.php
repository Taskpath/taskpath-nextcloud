<?php

declare(strict_types=1);

namespace OCA\Taskpath\Service;

use OCP\Activity\IManager as Activity;
use OCP\Files\File;
use OCP\Files\Folder;

/**
 * Carries out an approved filing inside this Nextcloud, as the person who
 * decided (0020 §3): move the file from the intake folder to its folder under the archive,
 * under its new name. Checks here, not just in Taskpath, that the file is still
 * in the intake folder and the destination stays inside the archive.
 */
class Filer {
	/**
	 * Files being moved back by Undo in this request. The move fires the arrival
	 * listener in the same request, which then knows not to send it again.
	 *
	 * @var array<int, true>
	 */
	public static array $returning = [];

	public function __construct(
		private Connection $connection,
		private Marker $marker,
		private Activity $activity,
		private Access $access,
	) {
	}

	/**
	 * Moves the file as the person who decided (0020 §3), through their own view
	 * of the folders, and returns the path Taskpath records for it. Checks once more, right before moving, that they may.
	 */
	public function file(array $action, string $person, string $decider): string {
		$this->segments((string)($action['folder'] ?? '')); // inside the archive, before looking anything up
		$file = $this->access->movableFor($decider, (int)$action['file_id']);
		if ($file === null || $file->getParent()->getId() !== $this->connection->intakeId()) {
			throw new \RuntimeException('The document is no longer in the intake folder, or can\'t be moved by this person');
		}
		$destination = $this->access->destinationFor($decider, (string)($action['folder'] ?? ''));
		if ($destination === null) {
			throw new \RuntimeException('No access to put the document there any more');
		}
		[$target, $missing] = $destination;
		// Only folders Taskpath announced as new may be made without a person choosing the
		// folder: a folder renamed or deleted while the document waited isn't made again.
		if (array_key_exists('new_folders', $action)) {
			$gone = self::unannounced((string)($action['folder'] ?? ''), $missing, (array)$action['new_folders']);
			if ($gone !== null) {
				throw new \RuntimeException(sprintf('The folder %s isn\'t in the archive any more. Choose a folder.', $gone));
			}
		}
		foreach ($missing as $segment) {
			if (preg_match(self::UNSAFE, $segment)) {
				throw new \RuntimeException('A new folder\'s name can\'t contain \\ / : * ? " < > |');
			}
		}
		$made = [];
		foreach ($missing as $segment) {
			$target = $target->newFolder($segment);
			$made[] = $target->getId();
		}

		$name = $this->freeName($target, $this->cleanName((string)$action['name']));
		$moved = $file->move($target->getPath() . '/' . $name);
		// Undo removes them again while they're empty.
		$this->connection->rememberMadeFolders($moved->getId(), $made);
		$this->marker->clear((string)$moved->getId());
		$path = $this->access->recordedPath($moved->getId(), $decider) ?? $moved->getName();
		$this->publish(!empty($action['by_itself']) ? 'filed_itself' : 'filed', $moved->getId(), $moved->getName(), $path,
			dirname($path), $person);
		return $path;
	}

	/**
	 * Undo: moves a filed document back into the intake folder under its original
	 * name, as the person undoing it. Only for a file that is still under the
	 * archive folder. Folders the filing made are removed again if they're empty
	 * now; a folder that was there before, or holds anything, stays.
	 */
	public function returnToIntake(int $fileId, string $originalName, string $person, string $decider): string {
		$archivePath = $this->connection->archivePath();
		$current = $this->access->recordedPath($fileId, $decider);
		$file = $this->access->movableFor($decider, $fileId);
		$intake = $this->access->intakeFor($decider);
		// The intake folder can sit inside the archive (a team folder): a document
		// already back in it isn't filed.
		$intakePath = $this->connection->intakePath();
		$inIntake = $current !== null && $intakePath !== '' && str_starts_with($current, rtrim($intakePath, '/') . '/');
		if ($file === null || $current === null || $inIntake || !str_starts_with($current, rtrim($archivePath, '/') . '/')) {
			throw new \RuntimeException('The document is no longer where Taskpath filed it');
		}
		if ($intake === null || !$intake->isCreatable()) {
			throw new \RuntimeException('No access to put the document back in the intake folder');
		}
		self::$returning[$fileId] = true;
		$from = $file->getParent();
		$moved = $file->move($intake->getPath() . '/' . $this->freeName($intake, $this->cleanName($originalName)));
		$this->removeMadeFolders($from, $this->connection->madeFolders($fileId));
		$this->connection->rememberMadeFolders($fileId, []);
		$path = $this->access->recordedPath($moved->getId(), $decider) ?? $moved->getName();
		$this->publish('undone', $moved->getId(), $moved->getName(), $path, $this->connection->intakePath(), $person);
		return $path;
	}

	/**
	 * From the folder the document left, upwards: removes each folder the filing
	 * made while it's empty. Stops at the first folder it didn't make, or that
	 * holds anything. A folder left behind is harmless, so failing here doesn't
	 * fail the Undo.
	 *
	 * @param int[] $made
	 */
	private function removeMadeFolders(Folder $folder, array $made): void {
		try {
			$archiveId = $this->connection->archiveId();
			while (in_array($folder->getId(), $made, true) && $folder->getId() !== $archiveId
				&& $folder->getDirectoryListing() === [] && $folder->isDeletable()) {
				$parent = $folder->getParent();
				$folder->delete();
				$folder = $parent;
			}
		} catch (\Exception) {
			// Leave it: an empty folder does no harm.
		}
	}

	private function publish(string $subject, int $fileId, string $name, string $path, string $folder, string $person): void {
		try {
			$event = $this->activity->generateEvent();
			$event->setApp('taskpath')->setType('taskpath')
				->setAffectedUser((string)$this->connection->filingAccount())
				->setTimestamp(time())
				->setObject('files', $fileId, $path)
				->setSubject($subject, ['file_id' => $fileId, 'name' => $name, 'path' => $path,
					'folder' => ltrim($folder, '/'), 'person' => $person]);
			$this->activity->publish($event);
		} catch (\Exception) {
			// The activity app may be disabled; filing doesn't depend on it.
		}
	}

	/**
	 * The first folder that would be made although Taskpath didn't announce it as new,
	 * relative to the archive, or null when every missing folder was announced.
	 *
	 * @param string[] $missing the folders of $folder that don't exist, from the top
	 * @param string[] $announced the proposal's new folders
	 */
	public static function unannounced(string $folder, array $missing, array $announced): ?string {
		$segments = array_values(array_filter(array_map('trim', explode('/', $folder)), fn ($s) => $s !== ''));
		$existing = array_slice($segments, 0, count($segments) - count($missing));
		$announced = array_map(fn ($f) => trim((string)$f, '/'), $announced);
		$missing = array_values($missing);
		for ($i = 0; $i < count($missing); $i++) {
			$path = implode('/', array_merge($existing, array_slice($missing, 0, $i + 1)));
			if (!in_array($path, $announced, true)) {
				return $path;
			}
		}
		return null;
	}

	/** Characters a new folder's name can't have (other clients can't sync them); existing folders may. */
	private const UNSAFE = '#[\\\\/:*?"<>|\x00-\x1f]#';

	/** @return string[] */
	private function segments(string $folder): array {
		$segments = array_values(array_filter(array_map('trim', explode('/', $folder)), fn ($s) => $s !== ''));
		foreach ($segments as $segment) {
			// Path tricks only: an existing folder may have " or : in its name (F-013).
			if ($segment === '.' || $segment === '..' || preg_match('#[\\\\\x00-\x1f]#', $segment)) {
				throw new \RuntimeException('That folder is outside the archive');
			}
		}
		return $segments;
	}

	private function cleanName(string $name): string {
		$name = trim(preg_replace('#[/\\\\:*?"<>|\x00-\x1f]#', ' ', $name));
		if ($name === '' || str_starts_with($name, '.')) {
			throw new \RuntimeException('That name can\'t be used');
		}
		return $name;
	}

	/** "name.pdf", or "name (2).pdf" if taken: never overwrite. */
	private function freeName(Folder $folder, string $name): string {
		$extension = pathinfo($name, PATHINFO_EXTENSION);
		$base = $extension === '' ? $name : substr($name, 0, -strlen($extension) - 1);
		$candidate = $name;
		for ($i = 2; $folder->nodeExists($candidate); $i++) {
			$candidate = $base . ' (' . $i . ')' . ($extension === '' ? '' : '.' . $extension);
		}
		return $candidate;
	}
}
