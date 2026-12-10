<?php

declare(strict_types=1);

namespace OCA\Taskpath\Service;

use OCA\Taskpath\AppInfo\Application;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Notification\IManager as Notifications;
use OCP\Share\IManager as Shares;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * The filing account (design 0054): the member background work acts as, since
 * there is no person to act as for sending, the archive's names and automatic
 * filing. Before each run it's checked: does it still see the intake folder and
 * the archive, and may it add to the archive? If not, background work waits,
 * both sides say so once, and a person picks another account. The app never
 * switches by itself: that would change whose name is on "moved by" without
 * anyone choosing it.
 */
class FilingAccount {
	public const NO_ACCOUNT = 'no_account';
	public const GONE = 'gone';
	public const NO_INTAKE = 'no_intake';
	public const NO_ARCHIVE = 'no_archive';
	public const READ_ONLY = 'read_only';

	/** People offered in the picker, and told when it breaks. */
	private const MAX_PEOPLE = 200;
	private const MAX_TOLD = 20;
	private const TEAM_FOLDER_MOUNT = 'OCA\GroupFolders\Mount\GroupMountPoint';
	private const TEAM_FOLDER_MANAGER = 'OCA\GroupFolders\Folder\FolderManager';

	public function __construct(
		private Connection $connection,
		private IRootFolder $root,
		private IUserManager $users,
		private IGroupManager $groups,
		private IUserMountCache $mounts,
		private Notifications $notifications,
		private TaskpathClient $client,
		private IFactory $l10n,
		private ContainerInterface $container,
		private LoggerInterface $logger,
		private TeamFolders $teamFolders,
		private Shares $shares,
	) {
	}

	public function uid(): ?string {
		return $this->connection->filingAccount();
	}

	public function displayName(?string $uid = null): string {
		$uid ??= $this->uid();
		if ($uid === null) {
			return '';
		}
		return $this->users->get($uid)?->getDisplayName() ?: $uid;
	}

	/** What would stop this person from being the filing account, or null if nothing. */
	public function problemFor(string $uid): ?string {
		$user = $this->users->get($uid);
		if ($user === null || !$user->isEnabled()) {
			return self::GONE;
		}
		$intake = array_filter($this->nodesFor($uid, $this->connection->intakeId()),
			fn (Node $node) => $node instanceof Folder && $node->isReadable());
		if ($intake === []) {
			return self::NO_INTAKE;
		}
		$archive = array_filter($this->nodesFor($uid, $this->connection->archiveId()), fn (Node $node) => $node instanceof Folder);
		if ($archive === []) {
			return self::NO_ARCHIVE;
		}
		foreach ($archive as $folder) {
			if ($folder->isCreatable()) {
				return null;
			}
		}
		return self::READ_ONLY;
	}

	/** What was found wrong last time, or '' (see check()). */
	public function problem(): string {
		return $this->connection->filingAccountProblem();
	}

	/**
	 * Before background work: is the filing account still fit? Each time the
	 * answer changes, the change is kept, people who may fix it are told (once
	 * per break, in Nextcloud), and Taskpath hears it (it shows a banner and
	 * mails the workspace's admins). True when background work may go on.
	 */
	public function check(): bool {
		if (!$this->connection->isReady()) {
			return false;
		}
		$uid = $this->uid();
		$problem = $uid === null ? self::NO_ACCOUNT : ($this->problemFor($uid) ?? '');
		$previous = $this->connection->filingAccountProblem();
		if ($problem !== $previous) {
			$this->connection->saveFilingAccountProblem($problem);
			if ($problem === '') {
				$this->dismiss();
				$this->logger->info('Taskpath: the filing account can act again; background work goes on', ['app' => 'taskpath']);
			} elseif ($previous === '') {
				// A new break: told once. A different reason within the same break isn't news.
				$this->notify();
				$this->logger->warning('Taskpath: background work paused, the filing account ' . ($uid ?? '(none)') . ' can\'t act: ' . $problem, ['app' => 'taskpath']);
			}
		}
		$this->report($problem);
		return $problem === '';
	}

	/**
	 * Who may pick the filing account: the people who manage the team folder
	 * (its "manage advanced permissions" right, decision 1), the owner of a
	 * folder of their own, and this Nextcloud's admins, who hold the connection.
	 */
	public function mayChange(string $uid): bool {
		return $this->groups->isAdmin($uid) || $this->managesArchive($uid);
	}

	/**
	 * Who may choose another archive folder (Joachim, 9 December 2026): the
	 * filing account itself, and the same people who may change the filing
	 * account (folder managers, the owner of a folder of their own, admins).
	 */
	public function mayChooseArchive(string $uid): bool {
		return $uid === $this->uid() || $this->mayChange($uid);
	}

	/**
	 * The folder with this id as the filing account sees it, or null when it
	 * doesn't see it. Background work runs as the filing account, so a new
	 * archive has to be in its view.
	 */
	public function folderInView(int $id): ?Folder {
		$uid = $this->uid();
		if ($uid === null) {
			return null;
		}
		foreach ($this->nodesFor($uid, $id) as $node) {
			if ($node instanceof Folder) {
				return $node;
			}
		}
		return null;
	}

	/** A path relative to the filing account's files, as Taskpath records it. */
	public function relativePath(Folder $folder): string {
		$uid = (string)$this->uid();
		return (string)$this->root->getUserFolder($uid)->getRelativePath($folder->getPath());
	}

	/**
	 * Who may switch automatic filing on or off (0054 decision 1): whoever
	 * manages the folder, and the filing account itself.
	 */
	public function mayDecideAutomaticFiling(string $uid): bool {
		return $uid === $this->uid() || $this->managesArchive($uid);
	}

	/**
	 * The people who could be the filing account: everyone with the intake
	 * folder or the archive in their files, each with what stops them, if
	 * anything. Those who can't are shown but can't be picked.
	 *
	 * @return list<array{id: string, name: string, problem: ?string}>
	 */
	public function candidates(): array {
		$people = [];
		foreach ($this->people() as $user) {
			$people[] = ['id' => $user->getUID(), 'name' => $user->getDisplayName() ?: $user->getUID(),
				'problem' => $this->problemFor($user->getUID())];
		}
		usort($people, fn (array $a, array $b) => [$a['problem'] !== null, strtolower($a['name'])]
			<=> [$b['problem'] !== null, strtolower($b['name'])]);
		return $people;
	}

	/** A person picks the new filing account; background work resumes on its next run. */
	public function change(string $actor, string $uid): void {
		if (!$this->mayChange($actor)) {
			throw new AccessDenied('Only the people who manage this folder can change the filing account');
		}
		$problem = $this->problemFor($uid);
		if ($problem !== null) {
			throw new \RuntimeException($this->explain($problem, $this->l10n->get(Application::APP_ID), $this->displayName($uid)));
		}
		$this->connection->saveFilingAccount($uid);
		$this->check();
	}

	/** The problem in plain words, for the page, the admin page, the notification and Taskpath. */
	public function explain(string $problem, IL10N $l, ?string $name = null): string {
		$name ??= $this->displayName();
		return match ($problem) {
			self::NO_ACCOUNT => $l->t('No filing account is set.'),
			self::GONE => $l->t('The filing account %1$s no longer exists or is disabled.', [$name]),
			self::NO_INTAKE => $l->t('The filing account %1$s can no longer see the intake folder %2$s.', [$name, ltrim($this->connection->intakePath(), '/')]),
			self::NO_ARCHIVE => $l->t('The filing account %1$s can no longer see the archive %2$s.', [$name, ltrim($this->connection->archivePath(), '/')]),
			self::READ_ONLY => $l->t('The filing account %1$s can no longer add to the archive %2$s.', [$name, ltrim($this->connection->archivePath(), '/')]),
			default => '',
		};
	}

	/** What stopped and what still works, after explain(). */
	public function consequence(IL10N $l): string {
		return $l->t('New documents aren\'t sent to Taskpath and nothing is filed automatically until someone picks another filing account. Nothing is lost: documents wait in the intake folder, and approving by hand still works.');
	}

	/**
	 * The state Taskpath shows and mails about, sent once per change. Taskpath gets the filing
	 * account's name only, never the names of the people who can fix it: they are told here, in
	 * Nextcloud.
	 */
	private function report(string $problem): void {
		$state = $problem === '' ? 'ok' : 'needs_attention';
		$told = $state . ($problem === '' ? '' : ':' . $problem) . ':' . (string)$this->uid();
		if ($this->connection->filingAccountReported() === $told) {
			return;
		}
		$l = $this->l10n->get(Application::APP_ID, 'en');
		$update = ['filing_account' => $state, 'filing_account_name' => $this->displayName()];
		if ($problem !== '') {
			$update['filing_account_reason'] = $this->explain($problem, $l) . ' ' . $this->consequence($l);
		}
		try {
			$this->client->updateConnection($update);
			$this->connection->saveFilingAccountReported($told);
		} catch (\Exception $e) {
			// Told again on the next run.
			$this->logger->info('Taskpath: could not tell Taskpath about the filing account: ' . $e->getMessage(), ['app' => 'taskpath']);
		}
	}

	private function notify(): void {
		foreach ($this->told() as $user) {
			try {
				$notification = $this->notifications->createNotification();
				$notification->setApp(Application::APP_ID)
					->setUser($user->getUID())
					->setDateTime(new \DateTime())
					->setObject('filing_account', 'paused')
					->setSubject('filing_account', ['name' => $this->displayName()]);
				$this->notifications->notify($notification);
			} catch (\Exception $e) {
				$this->logger->warning('Taskpath: could not notify about the filing account: ' . $e->getMessage(), ['app' => 'taskpath']);
			}
		}
	}

	private function dismiss(): void {
		$notification = $this->notifications->createNotification();
		$notification->setApp(Application::APP_ID)->setObject('filing_account', 'paused');
		$this->notifications->markProcessed($notification);
	}

	/**
	 * Who is told it broke: the people who manage the folder. If nobody does
	 * (a team folder without managers, say), this Nextcloud's admins.
	 *
	 * @return list<IUser>
	 */
	private function told(): array {
		$managers = array_values(array_filter($this->people(), fn (IUser $user) => $this->managesArchive($user->getUID())));
		if ($managers === []) {
			$managers = array_values(array_filter($this->groups->get('admin')?->getUsers() ?? [], fn (IUser $user) => $user->isEnabled()));
		}
		return array_slice($managers, 0, self::MAX_TOLD);
	}

	/**
	 * Everyone with the archive or the intake folder in their files. Nextcloud
	 * records a person's folders only once they have used Files, so a colleague
	 * who never opened them is added from who the folders are given to: the
	 * team folder's groups, or the shares of a folder of someone's own.
	 *
	 * @return list<IUser>
	 */
	private function people(): array {
		$people = [];
		foreach ([$this->connection->archiveId(), $this->connection->intakeId()] as $id) {
			if ($id === null) {
				continue;
			}
			try {
				foreach ($this->mounts->getMountsForFileId($id) as $mount) {
					$people[$mount->getUser()->getUID()] = $mount->getUser();
				}
			} catch (\Exception $e) {
				$this->logger->info('Taskpath: could not list who has the folder: ' . $e->getMessage(), ['app' => 'taskpath']);
			}
		}
		foreach ($this->givenTo(array_keys($people)) as $user) {
			$people[$user->getUID()] ??= $user;
		}
		$people = array_filter($people, fn (IUser $user) => $user->isEnabled());
		return array_slice(array_values($people), 0, self::MAX_PEOPLE);
	}

	/**
	 * Who the folders are given to, seen from someone who has them (the filing
	 * account first). Asks no more than MAX_PEOPLE per group, so a big instance
	 * isn't walked in full.
	 *
	 * @param list<string> $known
	 * @return list<IUser>
	 */
	private function givenTo(array $known): array {
		$found = [];
		foreach ([$this->connection->archiveId(), $this->connection->intakeId()] as $id) {
			$node = $this->anchor($id, $known);
			if ($node === null) {
				continue;
			}
			try {
				$teamFolder = $this->teamFolders->of($node);
				$uids = $teamFolder !== null
					? $this->teamFolders->memberIds($teamFolder->id, self::MAX_PEOPLE)
					: array_values($this->shares->getAccessList($node, true, false)['users'] ?? []);
			} catch (\Throwable $e) {
				$this->logger->info('Taskpath: could not ask who the folder is given to: ' . $e->getMessage(), ['app' => 'taskpath']);
				continue;
			}
			foreach ($uids as $uid) {
				$user = $this->users->get((string)$uid);
				if ($user !== null) {
					$found[] = $user;
				}
			}
		}
		return $found;
	}

	/** @param list<string> $known */
	private function anchor(?int $id, array $known): ?Node {
		$uids = array_values(array_unique(array_filter([$this->uid(), ...$known])));
		foreach (array_slice($uids, 0, 5) as $uid) {
			foreach ($this->nodesFor($uid, $id) as $node) {
				if ($node instanceof Folder) {
					return $node;
				}
			}
		}
		return null;
	}

	/** Manages the archive: the team folder's advanced permissions, or the owner of their own folder. */
	private function managesArchive(string $uid): bool {
		$user = $this->users->get($uid);
		if ($user === null) {
			return false;
		}
		foreach ($this->nodesFor($uid, $this->connection->archiveId()) as $archive) {
			$mount = $archive->getMountPoint();
			if (is_a($mount, self::TEAM_FOLDER_MOUNT) && method_exists($mount, 'getFolderId')) {
				if ($this->managesTeamFolder((int)$mount->getFolderId(), $user)) {
					return true;
				}
				continue;
			}
			if ($archive->getOwner()?->getUID() === $uid) {
				return true;
			}
		}
		return false;
	}

	/** Team folders is another app: asked through it when it's there, never required. */
	private function managesTeamFolder(int $folderId, IUser $user): bool {
		try {
			if (!class_exists(self::TEAM_FOLDER_MANAGER)) {
				return false;
			}
			$manager = $this->container->get(self::TEAM_FOLDER_MANAGER);
			return method_exists($manager, 'canManageACL') && (bool)$manager->canManageACL($folderId, $user);
		} catch (\Throwable $e) {
			$this->logger->info('Taskpath: could not ask Team folders who manages it: ' . $e->getMessage(), ['app' => 'taskpath']);
			return false;
		}
	}

	/** @return Node[] */
	private function nodesFor(string $uid, ?int $id): array {
		if (!$id) {
			return [];
		}
		try {
			return $this->root->getUserFolder($uid)->getById($id);
		} catch (\Exception) {
			return [];
		}
	}
}
