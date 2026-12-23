<?php

declare(strict_types=1);

namespace OCA\Taskpath\Service;

use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Carries out the writes a job hands over to this app (0074 §1, §2): a row
 * added to a spreadsheet picked on the Taskpath page, or that row cleared
 * again for an Undo. Each is done as the person Taskpath names (who approved
 * it, or who let the job add rows by itself), through their own view of the
 * file, so Nextcloud's permissions decide once more. Only a file picked on
 * this page is ever written to, and only that file.
 *
 * Each write is claimed, then reported: done (with the row), busy (the file
 * is open for editing: Taskpath hands it over again later) or refused, in words.
 */
class Calls {
	/** The operations this app carries out, by service. */
	private const OPERATIONS = ['nextcloud_files' => ['add_row', 'clear_added_row']];

	public function __construct(
		private Connection $connection,
		private TaskpathClient $client,
		private SpreadsheetWriter $writer,
		private IRootFolder $root,
		private IUserManager $users,
		private IUserSession $session,
		private LoggerInterface $logger,
	) {
	}

	/** Every write waiting for this app, one after the other. Returns how many were reported. */
	public function run(): int {
		if (!$this->connection->isConnected()) {
			return 0;
		}
		$reported = 0;
		try {
			foreach ($this->client->waitingCalls() as $call) {
				$claimed = $this->client->claimCall((int)($call['id'] ?? 0));
				if ($claimed === null) {
					continue; // another run has it, or it was taken back
				}
				$this->client->reportCall((int)$claimed['id'], $this->carryOut($claimed));
				$reported++;
			}
		} catch (TaskpathException $e) {
			// Taskpath unreachable or disconnected: what was claimed comes back on its side.
			$this->logger->warning('Taskpath: writes failed: ' . $e->getMessage(), ['app' => 'taskpath']);
		}
		return $reported;
	}

	/**
	 * One claimed write, as the report Taskpath takes: { ok: true, report: { row } },
	 * { ok: false, busy: true } or { ok: false, error }.
	 *
	 * @return array<string, mixed>
	 */
	public function carryOut(array $call): array {
		try {
			return ['ok' => true] + $this->write($call);
		} catch (Busy) {
			return ['ok' => false, 'busy' => true];
		} catch (Refused $e) {
			return ['ok' => false, 'error' => $e->getMessage()];
		} catch (\Throwable $e) {
			$this->logger->warning('Taskpath: a write failed: ' . $e->getMessage(), ['app' => 'taskpath', 'exception' => $e]);
			return ['ok' => false, 'error' => 'The app couldn\'t write to the file'];
		}
	}

	/** @return array<string, mixed> what goes with ok: true */
	private function write(array $call): array {
		$service = (string)($call['service'] ?? '');
		$operation = (string)($call['operation'] ?? '');
		if (!in_array($operation, self::OPERATIONS[$service] ?? [], true)) {
			throw new Refused('The Taskpath app in Nextcloud can\'t do this yet. Update the app, then try again');
		}
		$fileId = (int)($call['file']['id'] ?? 0);
		$fileName = (string)($call['file']['name'] ?? 'the spreadsheet');
		if (!$this->connection->isPickedFile($fileId)) {
			throw new Refused(sprintf('%s wasn\'t picked on the Taskpath page in Nextcloud. Pick it there again', $fileName));
		}
		$person = $this->person($call['act_as'] ?? null);
		$uid = $person->getUID();
		$file = $this->fileFor($uid, $fileId, $fileName, $person->getDisplayName());

		// As that person, also for the file's history and Activity, whoever's request this runs in.
		$previous = $this->session->getUser();
		$this->session->setVolatileActiveUser($person);
		try {
			$again = fn (): ?File => $this->writableFor($uid, $fileId);
			if ($operation === 'add_row') {
				$values = $call['values'] ?? null;
				if (!is_array($values) || $values === []) {
					throw new Refused('There are no values to add');
				}
				$row = $this->writer->change($file, fn (Rows $rows): int => $rows->add($values), $again);
				return ['report' => ['row' => $row]];
			}
			$row = (int)($call['kept']['row'] ?? 0);
			$wrote = $call['wrote'] ?? null;
			if ($row < 2 || !is_array($wrote)) {
				throw new Refused('Taskpath didn\'t say which row was added');
			}
			$this->writer->change($file, function (Rows $rows) use ($row, $wrote): void {
				$rows->clear($row, $wrote);
			}, $again);
			return [];
		} finally {
			$this->session->setVolatileActiveUser($previous);
		}
	}

	/**
	 * The person to write as, found among this Nextcloud's users by the address
	 * Taskpath gave. Two users with that address: the one with that name, or none.
	 */
	private function person(mixed $actAs): IUser {
		$email = is_array($actAs) ? trim((string)($actAs['email'] ?? '')) : '';
		$name = is_array($actAs) ? trim((string)($actAs['name'] ?? '')) : '';
		if ($email === '') {
			throw new Refused('Taskpath didn\'t say who approved it');
		}
		$found = array_values(array_filter($this->users->getByEmail($email), fn (IUser $user): bool => $user->isEnabled()));
		if (count($found) > 1) {
			$found = array_values(array_filter($found, fn (IUser $user): bool => $name !== '' && $user->getDisplayName() === $name));
		}
		if (count($found) !== 1) {
			throw new Refused(sprintf('There\'s no one person in Nextcloud with the address %s, so the row can\'t be added as them', $email));
		}
		return $found[0];
	}

	private function fileFor(string $uid, int $fileId, string $fileName, string $name): File {
		$file = $this->writableFor($uid, $fileId);
		if ($file !== null) {
			return $file;
		}
		$seen = $this->nodesFor($uid, $fileId) !== [];
		throw new Refused($seen
			? sprintf('%s may open %s but not change it', $name, $fileName)
			: sprintf('%s can\'t open %s in Nextcloud', $name, $fileName));
	}

	/** The file as this person sees it, where they may also change it. */
	private function writableFor(string $uid, int $fileId): ?File {
		foreach ($this->nodesFor($uid, $fileId) as $node) {
			if ($node instanceof File && $node->isReadable() && $node->isUpdateable()) {
				return $node;
			}
		}
		return null;
	}

	/** @return \OCP\Files\Node[] */
	private function nodesFor(string $uid, int $fileId): array {
		try {
			return $this->root->getUserFolder($uid)->getById($fileId);
		} catch (\Exception) {
			return [];
		}
	}
}
