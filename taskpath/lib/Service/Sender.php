<?php

declare(strict_types=1);

namespace OCA\Taskpath\Service;

use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * Sends the documents in the intake folder that Taskpath hasn't read yet, one
 * at a time, from a background job (0052 §1). Taskpath keeps nothing it can't
 * read now, so the intake folder is the queue: whatever is still there without
 * a filing is sent again on a later run, paced by Pace.
 */
class Sender {
	/** In-progress uploads and system files. */
	public const SKIP = '/^\.|\.part$|\.tmp$|~$|\.crdownload$/i';
	/** A run stops starting new documents after this long; the next run goes on. */
	public const RUN_SECONDS = 240;
	/** A run started by someone dropping a document, not by the background job: short, the job does the rest. */
	public const NOW_SECONDS = 30;
	/** Documents not among the recent filings are looked up one by one, at most this many per run. */
	private const LOOKUPS = 20;
	private const LOCK = 'taskpath/send-documents';

	public function __construct(
		private Connection $connection,
		private TaskpathClient $client,
		private Uploader $uploader,
		private Pace $pace,
		private FilingAccount $filingAccount,
		private IRootFolder $root,
		private ILockingProvider $locks,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * How many documents were sent. $seconds bounds how long it goes on starting
	 * new documents: the background job's full run, or a short one right after a drop.
	 */
	public function run(?int $now = null, int $seconds = self::RUN_SECONDS): int {
		$now ??= time();
		if (!$this->connection->isReady() || $now < $this->pace->notBefore()) {
			return 0;
		}
		// Sent as the filing account (0054): while it can't act, documents wait in the folder.
		if (!$this->filingAccount->check()) {
			return 0;
		}
		try {
			// One document in flight per Nextcloud, also across jobs.
			$this->locks->acquireLock(self::LOCK, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (LockedException) {
			return 0;
		}
		try {
			$this->refreshReadUrl($now);
			return $this->sendWaiting($now, $seconds);
		} finally {
			$this->locks->releaseLock(self::LOCK, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/** Taskpath may move reading to a host of its own; the connection says where (read_url). */
	private function refreshReadUrl(int $now): void {
		if (!$this->pace->connectionCheckDue($now)) {
			return;
		}
		$this->pace->connectionChecked($now);
		try {
			$this->client->connection();
		} catch (\Exception $e) {
			$this->logger->info('Taskpath: could not ask where to send documents: ' . $e->getMessage(), ['app' => 'taskpath']);
		}
	}

	private function sendWaiting(int $now, int $seconds): int {
		try {
			$waiting = $this->waiting($now);
		} catch (\Exception $e) {
			// Taskpath unreachable while working out what's waiting: an outage, so back off.
			$wait = $this->pace->failed(time(), null);
			$this->logger->warning('Taskpath: couldn\'t ask what is waiting, trying again in ' . $wait . ' s: ' . $e->getMessage(), ['app' => 'taskpath']);
			return 0;
		}
		// The plan's documents are used up (the filings list just said so): nothing is
		// sent, the documents wait in the folder, and the next run asks again (F-026, #9).
		if ($waiting !== [] && $this->connection->allowanceReached($now)) {
			return 0;
		}
		$sent = 0;
		$laterInRow = 0;
		$begun = time();
		foreach ($waiting as ['file' => $file, 'status' => $status]) {
			if (time() - $begun > $seconds) {
				break;
			}
			$fileId = $file->getId();
			if ($status === 'failed') {
				$this->pace->markRetried($fileId);
			}
			try {
				$filing = $this->uploader->send($fileId);
				$this->pace->succeeded();
				$this->pace->answered($fileId);
				if (($filing['status'] ?? null) === 'failed') {
					// Taskpath's answer is final: it couldn't read this file at all.
					$this->pace->markRetried($fileId);
				}
				$laterInRow = 0;
				$sent++;
			} catch (TaskpathException $e) {
				$code = $e->status;
				if (in_array($code, [400, 413], true)) {
					// This version will never be accepted; the others can still go.
					$this->pace->giveUp($fileId, $file->getEtag());
					$this->logger->warning('Taskpath: not sent, Taskpath refused it (' . $code . ')', ['app' => 'taskpath']);
					continue;
				}
				if ($code === 401) {
					break;
				}
				if ($code >= 500 && ++$laterInRow < 2) {
					// Not read now. This one goes to the back; the next may well be read.
					$count = $this->pace->later($fileId, $now);
					$this->logger->info('Taskpath: not read now (' . $code . '), ' . $count . ' time(s) in a row; going on with the next document', ['app' => 'taskpath']);
					continue;
				}
				if ($code >= 500) {
					$this->pace->later($fileId, $now);
				}
				if ($code === 402 && ($e->data['error'] ?? '') === 'allowance_reached') {
					// Used up: remembered, so nothing more is sent until the usage says otherwise.
					$this->connection->rememberAllowance($e->data);
				}
				// Refused for the workspace (402), or "later" twice in a row: wait for everything.
				$wait = $this->pace->failed(time(), $e->retryAfter);
				$this->logger->info('Taskpath: not read now (' . $code . '), trying again in ' . $wait . ' s', ['app' => 'taskpath']);
				break;
			} catch (\Exception $e) {
				$wait = $this->pace->failed(time(), null);
				$this->logger->warning('Taskpath: sending failed, trying again in ' . $wait . ' s: ' . $e->getMessage(), ['app' => 'taskpath']);
				break;
			}
		}
		return $sent;
	}

	/**
	 * The intake folder's documents that Taskpath has no filing for, oldest
	 * first: never seen, back in the folder after being filed (another
	 * version), or not read on the old route (sent once more).
	 *
	 * @return list<array{file: File, status: ?string}>
	 */
	public function waiting(int $now): array {
		$intake = $this->intake();
		if ($intake === null) {
			return [];
		}
		$files = array_values(array_filter($intake->getDirectoryListing(),
			fn ($node) => $node instanceof File && preg_match(self::SKIP, $node->getName()) !== 1));
		// Oldest first, but a document Taskpath couldn't read now goes to the back.
		usort($files, fn (File $a, File $b) => [$this->pace->laterCount($a->getId()) > 0, $a->getMTime()]
			<=> [$this->pace->laterCount($b->getId()) > 0, $b->getMTime()]);
		if ($files === []) {
			return [];
		}

		$recent = [];
		foreach ($this->client->recentFilings() as $filing) {
			$recent[(string)$filing['file_id']] ??= $filing; // newest first
		}
		$lookups = 0;
		$waiting = [];
		foreach ($files as $file) {
			if ($this->pace->gaveUp($file->getId(), $file->getEtag()) || $this->pace->heldBack($file->getId(), $now)) {
				continue;
			}
			$key = (string)$file->getId();
			if (!array_key_exists($key, $recent)) {
				if ($lookups++ >= self::LOOKUPS) {
					continue;
				}
				$recent[$key] = $this->client->filingForFile($key);
			}
			$status = $recent[$key]['status'] ?? null;
			if ($this->needsSending($status, $file, $now)) {
				$waiting[] = ['file' => $file, 'status' => $status];
			}
		}
		return $waiting;
	}

	private function needsSending(?string $status, File $file, int $now): bool {
		return match ($status) {
			null, 'filed' => true,
			// Only Taskpath's reading in the request reads a failed one again.
			'failed' => !$this->pace->onV1($now) && !$this->pace->retried($file->getId()),
			default => false,
		};
	}

	private function intake(): ?Folder {
		$account = $this->connection->filingAccount();
		$intakeId = $this->connection->intakeId();
		if ($account === null || $intakeId === null) {
			return null;
		}
		$folder = $this->root->getUserFolder($account)->getById($intakeId)[0] ?? null;
		return $folder instanceof Folder ? $folder : null;
	}
}
