<?php

declare(strict_types=1);

namespace OCA\Taskpath\Service;

use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IUserManager;

/**
 * Sends one document from the intake folder to Taskpath to be read. Taskpath
 * reads it while we wait and keeps nothing (0052 §1); a Taskpath without that
 * route yet gets it the old way, stored and read later.
 */
class Uploader {
	public function __construct(
		private Connection $connection,
		private TaskpathClient $client,
		private Pace $pace,
		private IRootFolder $root,
		private IUserManager $users,
	) {
	}

	/**
	 * The filing Taskpath made for it, or null if it's no longer in the intake
	 * folder. Throws TaskpathException when Taskpath can't read it now.
	 */
	public function send(int $fileId): ?array {
		$file = $this->intakeFile($fileId);
		if ($file === null) {
			return null;
		}
		$home = $this->root->getUserFolder((string)$this->connection->filingAccount());
		$path = $home->getRelativePath($file->getPath()) ?? $file->getName();
		$uid = $this->connection->dropper($file->getId());
		$droppedBy = $uid === null ? null : ['id' => $uid, 'name' => $this->users->get($uid)?->getDisplayName() ?: $uid];
		$now = time();
		if (!$this->pace->onV1($now)) {
			try {
				return $this->withContent($file, fn ($stream) => $this->client->read((string)$file->getId(), $file->getEtag(), $path,
					$stream, $file->getMimetype(), $droppedBy));
			} catch (TaskpathException $e) {
				if ($e->status !== 404) {
					throw $e;
				}
				// An older Taskpath: no reading in the request yet.
				$this->pace->useV1($now);
			}
		}
		return $this->withContent($file, fn ($stream) => $this->client->upload((string)$file->getId(), $file->getEtag(), $path,
			$file->getName(), $stream, $file->getMimetype(), $droppedBy));
	}

	/** Still in the intake folder, as the filing account sees it. */
	public function intakeFile(int $fileId): ?File {
		$account = $this->connection->filingAccount();
		if ($account === null || !$this->connection->isReady()) {
			return null;
		}
		$file = $this->root->getUserFolder($account)->getById($fileId)[0] ?? null;
		if (!$file instanceof File || $file->getParent()->getId() !== $this->connection->intakeId()) {
			return null;
		}
		return $file;
	}

	/** @param callable(resource): array $send */
	private function withContent(File $file, callable $send): array {
		$stream = $file->fopen('r');
		if (!is_resource($stream)) {
			throw new \RuntimeException('Could not open ' . $file->getName());
		}
		try {
			return $send($stream);
		} finally {
			if (is_resource($stream)) {
				fclose($stream);
			}
		}
	}
}
