<?php

declare(strict_types=1);

namespace OCA\Taskpath\Controller;

use OCA\Taskpath\AppInfo\Application;
use OCA\Taskpath\Service\Access;
use OCA\Taskpath\Service\ArchiveFinder;
use OCA\Taskpath\Service\Connection;
use OCA\Taskpath\Service\FilingAccount;
use OCA\Taskpath\Service\Pace;
use OCA\Taskpath\Service\Syncer;
use OCA\Taskpath\Service\TaskpathClient;
use OCA\Taskpath\Service\TaskpathException;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;

/**
 * What the Taskpath page shows: the connection's state, the archive it suggests
 * on first run, and the inbox (the documents in the intake folder with their
 * proposals, and what was filed lately). The intake folder is shared (0020):
 * everyone it's shared with gets the page, each seeing what they can open.
 */
class InboxController extends Controller {
	private const MAX_UPLOAD = 25 * 1024 * 1024;

	public function __construct(
		IRequest $request,
		private Connection $connection,
		private TaskpathClient $client,
		private ArchiveFinder $finder,
		private Syncer $syncer,
		private Access $access,
		private FilingAccount $filingAccount,
		private IRootFolder $root,
		private IUserSession $session,
		private IL10N $l,
		private IGroupManager $groups,
		private IURLGenerator $urls,
		private Pace $pace,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function state(): DataResponse {
		$uid = $this->session->getUser()->getUID();
		$account = $this->connection->filingAccount();
		if ($this->connection->isConnected()) {
			try {
				$this->connection->rememberWorkspaceName((string)($this->client->connection()['workspace']['name'] ?? ''));
			} catch (\Exception) {
				// Show the name we have; Taskpath may be briefly unreachable.
			}
		}
		return new DataResponse([
			'connected' => $this->connection->isConnected(),
			'ready' => $this->connection->isReady(),
			'is_admin' => $this->groups->isAdmin($uid),
			// Who set it up and changes the archive: the filing account (0054).
			'is_owner' => $account === null || $account === $uid,
			// Who may choose another archive: the filing account, folder managers and admins (9 Dec).
			'may_choose_archive' => $this->connection->isReady() && $this->filingAccount->mayChooseArchive($uid),
			// Team folders are a Business feature (0054 step 8); the picker says so up front.
			'team_folders' => $this->connection->planAllows('team_folders'),
			'upgrade_url' => $this->connection->upgradeUrl(),
			// The intake folder is shared with this person (0020): they get the page.
			'has_access' => $this->access->intakeFor($uid) !== null,
			'owner' => $this->filingAccount->displayName(),
			'filing_account' => $this->filingAccountState($uid),
			'workspace' => $this->connection->workspace(),
			'workspace_url' => $this->connection->browserLink($this->connection->workspaceUrl() ?: '/dashboard'),
			'intake' => $this->connection->intakePath(),
			'archive' => $this->connection->archivePath(),
			'intake_url' => $this->connection->intakeId()
				? $this->urls->linkToRoute('files.View.showFile', ['fileid' => $this->connection->intakeId()]) : null,
		]);
	}

	/**
	 * The filing account and, when it can't act, why, in plain words (0054).
	 * Those who may change it get to (may_change); the page then offers the picker.
	 */
	private function filingAccountState(string $uid): ?array {
		if (!$this->connection->isReady()) {
			return null;
		}
		$problem = $this->filingAccount->problem();
		return [
			'name' => $this->filingAccount->displayName(),
			'problem' => $problem === '' ? null : $this->filingAccount->explain($problem, $this->l),
			'consequence' => $problem === '' ? null : $this->filingAccount->consequence($this->l),
			'may_change' => $this->filingAccount->mayChange($uid),
		];
	}

	/** "Is this your archive?": the folder that looks most like one, with a few example paths. */
	#[NoAdminRequired]
	public function suggestArchive(): DataResponse {
		$home = $this->root->getUserFolder($this->session->getUser()->getUID());
		return new DataResponse(['suggestion' => $this->finder->suggest($home, $this->connection->intakeId())]);
	}

	/**
	 * The documents in the intake folder, each with its filing (proposal, state),
	 * plus the recent filings and the kinds that earned an offer.
	 */
	#[NoAdminRequired]
	public function list(): DataResponse {
		return $this->guarded(function () {
			$uid = $this->uid();
			$intake = $this->intake();
			try {
				$this->syncer->fileApprovedElsewhere();
			} catch (\Exception) {
				// Filing happens again on the next refresh or by the background job.
			}
			$filings = array_map(function (array $filing) {
				$filing['task_url'] = $this->connection->browserLink($filing['task_url'] ?? null);
				return $filing;
			}, $this->client->recentFilings());
			// Only what this person can open in Files, and they may decide only
			// where they could put the document themselves (0020 §2, §5).
			$filings = array_values(array_filter($filings, fn ($f) => $this->access->canRead($uid, (int)$f['file_id'])));
			$byFile = [];
			foreach ($filings as $filing) {
				$byFile[(string)$filing['file_id']] ??= $filing; // newest first
			}

			$usedUp = $this->connection->allowanceReached();
			$documents = [];
			foreach ($intake->getDirectoryListing() as $node) {
				if (!$node instanceof File || str_starts_with($node->getName(), '.')) {
					continue;
				}
				$filing = $byFile[(string)$node->getId()] ?? null;
				if ($filing !== null && $filing['status'] === 'filed') {
					// Back in the intake folder after being filed: another version, to be read.
					$filing = null;
				}
				// No filing yet: the background job sends it (0052 §1); the page shows it as being read.
				if ($filing !== null && in_array($filing['status'], ['proposed', 'needs_look'], true)) {
					$filing['can_decide'] = $this->access->canDecide($uid, $filing);
				}
				// Whatever its state (skipped, failed, undone): a folder hidden from them stays hidden.
				$filing = $this->access->forViewer($uid, $filing);
				$documents[] = [
					'file' => [
						'id' => $node->getId(),
						'name' => $node->getName(),
						'size' => $node->getSize(),
						'mtime' => $node->getMTime(),
						'url' => $this->urls->linkToRoute('files.View.showFile', ['fileid' => $node->getId()]),
					],
					'filing' => $filing,
					// Taskpath refused this version for good (too large, incomplete): it
					// won't be read, so the page says so instead of "Being read".
					'refused' => $filing === null && $this->pace->gaveUp($node->getId(), $node->getEtag()),
					// Taskpath (or the AI service behind it) answered "later", or couldn't be reached:
					// the document waits and is sent again by itself, so the page says that instead
					// of "Being read" (F-023).
					'later' => $filing === null && ($this->pace->laterCount($node->getId()) > 0 || $this->pace->notBefore() > time()),
					// The plan's documents are used up: it waits here, not sent (F-026, #9).
					'waiting' => $filing === null && $usedUp ? $this->waitingFor($this->connection->allowance() ?? []) : null,
				];
			}
			usort($documents, fn ($a, $b) => $b['file']['mtime'] <=> $a['file']['mtime']);

			$filed = array_values(array_filter($filings, fn ($f) => $f['status'] === 'filed'
				|| (($f['proposal']['undone'] ?? 0) > 0)));
			foreach ($filed as &$item) {
				$item = $this->access->forViewer($uid, $item) ?? $item;
				$item['undoable'] = !empty($item['undoable']) && $this->access->canUndo($uid, $item);
			}
			unset($item);
			$offers = [];
			// Granting autonomy is a decision about every future document of a kind:
			// only those who manage the folder are asked (0054 decision 1).
			if ($this->filingAccount->mayDecideAutomaticFiling($uid)) {
				try {
					foreach ($this->client->autonomy()['kinds'] ?? [] as $kind) {
						if (!empty($kind['offer'])) {
							$offers[] = $kind;
						}
					}
				} catch (TaskpathException) {
					// Offers are a nicety; the inbox works without them.
				}
			}
			return ['documents' => $documents, 'filed' => array_slice($filed, 0, 20), 'offers' => $offers,
				'allowance' => $this->connection->allowance()];
		});
	}

	/** A document dropped on the page: put it in the intake folder; the background job sends it. */
	#[NoAdminRequired]
	public function upload(): DataResponse {
		return $this->guarded(function () {
			$upload = $this->request->getUploadedFile('file');
			if (!is_array($upload) || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
				throw new \RuntimeException('No file received');
			}
			if ($upload['size'] > self::MAX_UPLOAD) {
				throw new \RuntimeException('That file is larger than 25 MB');
			}
			$intake = $this->intake();
			if (!$intake->isCreatable()) {
				throw new \RuntimeException($this->l->t('You can see this intake folder but not add to it'));
			}
			$name = $this->freeName($intake, basename((string)$upload['name']));
			$file = $intake->newFile($name, fopen($upload['tmp_name'], 'r'));
			return ['file_id' => $file->getId(), 'name' => $file->getName(), 'filing' => null];
		});
	}

	/** The intake folder as the person looking at the page sees it. */
	private function intake(): Folder {
		return $this->access->intakeFor($this->uid())
			?? throw new \RuntimeException('The intake folder is missing or no longer shared with you');
	}

	/** Why a document waits instead of being read, for its note on the page (#9). */
	private function waitingFor(array $allowance): array {
		return [
			'reason' => $allowance['error'] ?? 'allowance_reached',
			'plan' => $allowance['plan'] ?? null,
			'resets_at' => $allowance['resets_at'] ?? null,
			'upgrade_url' => $allowance['upgrade_url'] ?? $this->connection->upgradeUrl(),
		];
	}

	private function uid(): string {
		return (string)$this->session->getUser()?->getUID();
	}

	private function freeName(Folder $folder, string $name): string {
		$name = trim(preg_replace('#[/\\\\:*?"<>|\x00-\x1f]#', ' ', $name)) ?: 'document';
		$extension = pathinfo($name, PATHINFO_EXTENSION);
		$base = $extension === '' ? $name : substr($name, 0, -strlen($extension) - 1);
		$candidate = $name;
		for ($i = 2; $folder->nodeExists($candidate); $i++) {
			$candidate = $base . ' (' . $i . ')' . ($extension === '' ? '' : '.' . $extension);
		}
		return $candidate;
	}

	private function guarded(callable $work): DataResponse {
		if (!$this->connection->isReady() || $this->access->intakeFor($this->uid()) === null) {
			return new DataResponse(['error' => $this->l->t('The intake folder isn\'t shared with you')], Http::STATUS_FORBIDDEN);
		}
		try {
			return new DataResponse($work());
		} catch (TaskpathException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_GATEWAY);
		} catch (\RuntimeException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}
}
