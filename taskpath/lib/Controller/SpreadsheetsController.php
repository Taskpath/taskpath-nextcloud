<?php

declare(strict_types=1);

namespace OCA\Taskpath\Controller;

use OCA\Taskpath\AppInfo\Application;
use OCA\Taskpath\Service\Access;
use OCA\Taskpath\Service\Connection;
use OCA\Taskpath\Service\FilingAccount;
use OCA\Taskpath\Service\Refused;
use OCA\Taskpath\Service\SpreadsheetWriter;
use OCA\Taskpath\Service\TaskpathClient;
use OCA\Taskpath\Service\TaskpathException;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * The spreadsheets jobs add rows to, picked on the Taskpath page (0074
 * question 4): which job needs one, and a person picking it there. Only the
 * people who manage the folder pick (the filing account, folder managers,
 * admins), and only a file they may change themselves. Taskpath is told its
 * id, name and path; the app keeps the id, and writes into no other file.
 */
class SpreadsheetsController extends Controller {
	public function __construct(
		IRequest $request,
		private Connection $connection,
		private TaskpathClient $client,
		private FilingAccount $filingAccount,
		private Access $access,
		private SpreadsheetWriter $writer,
		private IRootFolder $root,
		private IUserSession $session,
		private IL10N $l,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function list(): DataResponse {
		$uid = $this->uid();
		if (!$this->connection->isConnected() || (!$this->mayPick($uid) && $this->access->intakeFor($uid) === null)) {
			return new DataResponse(['error' => $this->l->t('The intake folder isn\'t shared with you')], Http::STATUS_FORBIDDEN);
		}
		return $this->answer(fn () => null);
	}

	#[NoAdminRequired]
	public function pick(int $job, string $service, int $fileId): DataResponse {
		$uid = $this->uid();
		if (!$this->connection->isConnected() || !$this->mayPick($uid)) {
			return new DataResponse(['error' => $this->l->t('Only the people who manage the folder can pick the spreadsheet')], Http::STATUS_FORBIDDEN);
		}
		$file = $this->changeableFor($uid, $fileId);
		if ($file === null) {
			return new DataResponse(['error' => $this->l->t('Pick a spreadsheet you may change')], Http::STATUS_BAD_REQUEST);
		}
		// A workbook it couldn't save as it was (macros, pivot tables, links to other data) is refused now, not at the first row.
		$unkeepable = $this->l->t('This file has macros, pivot tables or links to other data, which Taskpath can\'t keep when it adds a row. Pick a plain spreadsheet.');
		if (SpreadsheetWriter::kind($file->getName()) === null) {
			return new DataResponse(['error' => SpreadsheetWriter::hasMacrosByName($file->getName()) ? $unkeepable : $this->l->t('Pick an .xlsx, .ods or .csv file')],
				Http::STATUS_BAD_REQUEST);
		}
		try {
			$this->writer->check($file);
		} catch (Refused) {
			return new DataResponse(['error' => $unkeepable], Http::STATUS_BAD_REQUEST);
		}
		return $this->answer(function () use ($uid, $job, $service, $file): void {
			$path = (string)$this->root->getUserFolder($uid)->getRelativePath($file->getPath());
			$this->client->pickCallFile($job, $service, ['id' => (string)$file->getId(), 'name' => $file->getName(), 'path' => $path]);
			$this->connection->rememberPickedFile((string)$job, $service, $file->getId());
		});
	}

	/** The jobs that add rows to a spreadsheet here, each with the file picked for it. */
	private function answer(callable $work): DataResponse {
		try {
			$work();
			$jobs = array_values(array_filter($this->client->callFiles(), fn ($each): bool => is_array($each) && ($each['kind'] ?? '') === 'spreadsheet'));
			$jobs = array_map(fn (array $each): array => [
				'job' => (int)($each['job'] ?? 0),
				'name' => (string)($each['name'] ?? ''),
				'service' => (string)($each['service'] ?? ''),
				'file' => is_array($each['file'] ?? null) ? ['name' => (string)($each['file']['name'] ?? ''), 'path' => (string)($each['file']['path'] ?? '')] : null,
				// Picked on another Nextcloud connected to the same workspace: rows go there.
				'here' => !empty($each['here']),
			], $jobs);
			return new DataResponse(['jobs' => $jobs, 'may_pick' => $this->mayPick($this->uid())]);
		} catch (TaskpathException $e) {
			$status = $e->status === Http::STATUS_UNPROCESSABLE_ENTITY ? Http::STATUS_UNPROCESSABLE_ENTITY : Http::STATUS_BAD_GATEWAY;
			return new DataResponse(['error' => $e->getMessage()], $status);
		}
	}

	private function changeableFor(string $uid, int $fileId): ?File {
		try {
			$nodes = $this->root->getUserFolder($uid)->getById($fileId);
		} catch (\Exception) {
			return null;
		}
		foreach ($nodes as $node) {
			if ($node instanceof File && $node->isReadable() && $node->isUpdateable()) {
				return $node;
			}
		}
		return null;
	}

	private function mayPick(string $uid): bool {
		return $uid !== '' && $this->filingAccount->mayChooseArchive($uid);
	}

	private function uid(): string {
		return (string)$this->session->getUser()?->getUID();
	}
}
