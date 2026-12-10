<?php

declare(strict_types=1);

namespace OCA\Taskpath\Controller;

use OCA\Taskpath\AppInfo\Application;
use OCA\Taskpath\Service\Connection;
use OCA\Taskpath\Service\FilingAccount;
use OCA\Taskpath\Service\Snapshot;
use OCA\Taskpath\Service\TaskpathClient;
use OCA\Taskpath\Service\TaskpathException;
use OCA\Taskpath\Service\TeamFolders;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\Constants;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Share\IManager as ShareManager;
use OCP\Share\IShare;
use Psr\Log\LoggerInterface;

/**
 * Connecting to Taskpath, for an admin: one button, a browser round trip to
 * approve, then one question (where do documents belong?). Admin-only, like any
 * controller method without #[NoAdminRequired].
 */
class ConnectController extends Controller {
	public function __construct(
		IRequest $request,
		private Connection $connection,
		private FilingAccount $filingAccount,
		private TaskpathClient $client,
		private Snapshot $snapshot,
		private IRootFolder $root,
		private IURLGenerator $urls,
		private IUserSession $session,
		private IL10N $l,
		private ShareManager $shares,
		private TeamFolders $teamFolders,
		private LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** Returns the Taskpath URL the browser should open. */
	public function start(): DataResponse {
		$pairing = $this->connection->startPairing();
		$params = [
			'redirect_uri' => $this->urls->linkToRouteAbsolute('taskpath.connect.callback'),
			'code_challenge' => $pairing['challenge'],
			'code_challenge_method' => 'S256',
			'state' => $pairing['state'],
		];
		$partnerCode = $this->connection->partnerCode();
		if ($partnerCode !== '') {
			$params['partner_code'] = $partnerCode;
		}
		$query = http_build_query($params);
		return new DataResponse(['url' => $this->connection->url() . '/connect/nextcloud?' . $query]);
	}

	/** Taskpath sends the browser back here with a one-time code. */
	#[NoCSRFRequired]
	public function callback(string $code = '', string $state = ''): RedirectResponse {
		// Back to the Taskpath page, where the first run continues.
		$settings = $this->urls->linkToRoute('taskpath.page.index');
		$verifier = $this->connection->finishPairing($state);
		if ($verifier === null || $code === '') {
			return new RedirectResponse($settings . '?taskpath=failed');
		}
		try {
			$answer = $this->client->exchange($code, $verifier);
		} catch (\Exception $e) {
			// Taskpath unreachable, or this server may not connect to it (local address).
			$this->logger->warning('Taskpath: connecting failed: ' . $e->getMessage(), ['app' => 'taskpath']);
			return new RedirectResponse($settings . '?taskpath=failed');
		}
		$this->connection->saveToken($answer['token'], $answer['workspace']['name'] ?? '', $answer['workspace']['url'] ?? '',
			$this->session->getUser()->getUID());
		return new RedirectResponse($settings . '?taskpath=connected');
	}

	/**
	 * "Where do your documents belong?": the archive folder. The intake folder is
	 * created next to it, or inside it when the archive is a team folder itself
	 * (design 0054), then the archive's names go to Taskpath to learn from.
	 * The filing account chooses it, and so may the people who may change the
	 * filing account (folder managers, admins; 9 December 2026), also from the
	 * Taskpath page. The folder has to be in the filing account's view, because
	 * background work runs as that account.
	 */
	#[NoAdminRequired]
	public function setup(string $archive = ''): DataResponse {
		$uid = $this->session->getUser()->getUID();
		if (!$this->connection->isConnected()) {
			return new DataResponse(['error' => $this->l->t('Connect first')], Http::STATUS_BAD_REQUEST);
		}
		if (!$this->filingAccount->mayChooseArchive($uid)) {
			return new DataResponse(['error' => $this->l->t('Only the filing account and the people who manage this folder can choose another archive folder')],
				Http::STATUS_FORBIDDEN);
		}
		$home = $this->root->getUserFolder($uid);
		try {
			$archiveFolder = $home->get(ltrim($archive, '/'));
		} catch (\Exception) {
			$archiveFolder = null;
		}
		if (!$archiveFolder instanceof Folder) {
			return new DataResponse(['error' => $this->l->t('Pick a folder')], Http::STATUS_BAD_REQUEST);
		}
		// Team folders are a Business feature (0054 step 8). Ask Taskpath for the
		// plan first, so an upgrade a moment ago counts.
		$teamFolder = $this->teamFolders->of($archiveFolder);
		if ($teamFolder !== null) {
			try {
				$this->client->connection();
			} catch (\Exception) {
				// Use the plan we were last told; Taskpath checks again below.
			}
			if (!$this->connection->planAllows('team_folders')) {
				return $this->teamFoldersRefused();
			}
		}
		$parent = $this->teamFolders->intakeParent($archiveFolder, $home);
		$asAccount = $uid === $this->connection->filingAccount();
		if (!$asAccount && ($this->filingAccount->folderInView($archiveFolder->getId()) === null
			|| $this->filingAccount->folderInView($parent->getId()) === null)) {
			return new DataResponse(['error' => $this->l->t('The filing account (%1$s) can\'t see this folder. Pick a folder it can see, or change the filing account first.',
				[$this->filingAccount->displayName()])], Http::STATUS_CONFLICT);
		}
		$intakeName = $this->l->t('To file');
		$intake = $parent->nodeExists($intakeName) ? $parent->get($intakeName) : $parent->newFolder($intakeName);
		if (!$intake instanceof Folder) {
			return new DataResponse(['error' => $this->l->t('A file named "%1$s" is in the way', [$intakeName])], Http::STATUS_CONFLICT);
		}

		// A team folder is given to groups, not shared: everyone in them already has
		// the intake folder, so there's nothing to copy (design 0054).
		$sharedWith = $teamFolder === null ? $this->shareLikeArchive($archiveFolder, $intake, $uid) : [];

		// Paths as the filing account sees them: that's whose view background work uses.
		$archivePath = $asAccount ? $home->getRelativePath($archiveFolder->getPath())
			: $this->filingAccount->relativePath($this->filingAccount->folderInView($archiveFolder->getId()) ?? $archiveFolder);
		$intakeInView = $asAccount ? null : $this->filingAccount->folderInView($intake->getId());
		$intakePath = $intakeInView !== null ? $this->filingAccount->relativePath($intakeInView) : $home->getRelativePath($intake->getPath());
		$before = [$this->connection->archiveId(), $this->connection->intakeId(), $this->connection->archivePath(), $this->connection->intakePath()];
		$this->connection->saveFolders($archiveFolder->getId(), $intake->getId(), $archivePath, $intakePath);
		// The filing account is checked against the new folders right away.
		$this->filingAccount->check();
		try {
			$this->client->updateConnection(['archive_path' => $archivePath, 'intake_path' => $intakePath,
				'language' => $this->l->getLanguageCode(), 'team_folder' => $teamFolder !== null]);
			$this->snapshot->send();
		} catch (TaskpathException $e) {
			if ($e->status === Http::STATUS_PAYMENT_REQUIRED && $e->getMessage() === 'plan_feature') {
				$this->connection->restoreFolders(...$before);
				return $this->teamFoldersRefused();
			}
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_GATEWAY);
		}
		return new DataResponse(['archive' => $archivePath, 'intake' => $intakePath, 'shared_with' => $sharedWith,
			// Someone else's folder, shared with you: its shares aren't yours to copy.
			'share_yourself' => $sharedWith === null,
			'team_folder' => $teamFolder === null ? null
				: ['name' => $teamFolder->name, 'groups' => $this->teamFolders->groupNames($teamFolder->id)],
			'intake_url' => $this->urls->linkToRoute('files.View.showFile', ['fileid' => $intake->getId()])]);
	}

	private function teamFoldersRefused(): DataResponse {
		return new DataResponse(['error' => $this->l->t('Team folders are part of the Business plan. Pick a folder in your own files, or upgrade.'),
			'reason' => 'plan_feature', 'upgrade_url' => $this->connection->upgradeUrl()], Http::STATUS_PAYMENT_REQUIRED);
	}

	/**
	 * The intake folder is shared (0020 §1): with the same people and groups as
	 * the archive, so whoever files there can drop documents here. They may add
	 * and change files, not reshare. Returns who it's shared with (display names),
	 * or null when the archive is someone else's and they have to share it.
	 *
	 * @return string[]|null
	 */
	private function shareLikeArchive(Folder $archive, Folder $intake, string $uid): ?array {
		if ($archive->getOwner()?->getUID() !== $uid) {
			return null;
		}
		$names = [];
		foreach ([IShare::TYPE_USER, IShare::TYPE_GROUP] as $type) {
			try {
				$already = array_map(fn (IShare $share) => $share->getSharedWith(), $this->shares->getSharesBy($uid, $type, $intake, false, -1));
				foreach ($this->shares->getSharesBy($uid, $type, $archive, false, -1) as $share) {
					$names[] = $share->getSharedWithDisplayName() ?: $share->getSharedWith();
					if (in_array($share->getSharedWith(), $already, true)) {
						continue;
					}
					$copy = $this->shares->newShare();
					$copy->setNode($intake)->setShareType($type)->setSharedWith($share->getSharedWith())->setSharedBy($uid)
						->setPermissions(Constants::PERMISSION_READ | Constants::PERMISSION_CREATE | Constants::PERMISSION_UPDATE | Constants::PERMISSION_DELETE);
					$this->shares->createShare($copy);
				}
			} catch (\Exception $e) {
				// Sharing may be restricted on this server; the folder still works for its owner.
				$this->logger->warning('Taskpath: could not share the intake folder: ' . $e->getMessage(), ['app' => 'taskpath']);
			}
		}
		return array_values(array_unique($names));
	}

	/** Removes the link both ways; Taskpath deletes what it held for this folder. */
	public function disconnect(): DataResponse {
		try {
			$this->client->disconnect();
		} catch (TaskpathException) {
			// Already gone on Taskpath's side; forget it here anyway.
		}
		$this->connection->forget();
		return new DataResponse([]);
	}
}
