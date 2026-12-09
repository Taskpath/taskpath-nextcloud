<?php

declare(strict_types=1);

namespace OCA\Taskpath\Settings;

use OCA\Taskpath\AppInfo\Application;
use OCA\Taskpath\Service\Connection;
use OCA\Taskpath\Service\FilingAccount;
use OCA\Taskpath\Service\LearnedRules;
use OCA\Taskpath\Service\TaskpathClient;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Settings\ISettings;
use OCP\Util;

class Admin implements ISettings {
	public function __construct(
		private Connection $connection,
		private IUserSession $session,
		private IURLGenerator $urls,
		private IRequest $request,
		private TaskpathClient $client,
		private LearnedRules $rules,
		private FilingAccount $filingAccount,
		private IL10N $l,
	) {
	}

	#[\Override]
	public function getForm(): TemplateResponse {
		Util::addStyle(Application::APP_ID, 'taskpath');
		Util::addTranslations(Application::APP_ID);
		Util::addScript(Application::APP_ID, 'admin');
		$account = $this->connection->filingAccount();
		$uid = (string)$this->session->getUser()?->getUID();
		return new TemplateResponse(Application::APP_ID, 'admin', [
			'connected' => $this->connection->isConnected(),
			'ready' => $this->connection->isReady(),
			// Who may choose another archive: the filing account, folder managers and admins (0054).
			'may_choose_archive' => $account === null || $this->filingAccount->mayChooseArchive($uid),
			'owner' => $this->filingAccount->displayName(),
			'filing_account' => $this->filingAccount(),
			'workspace' => $this->connection->workspace(),
			'workspace_url' => $this->connection->workspaceUrl(),
			'archive' => $this->connection->archivePath(),
			'intake' => $this->connection->intakePath(),
			'intake_url' => $this->connection->intakeId() ? $this->urls->linkToRoute('files.View.showFile', ['fileid' => $this->connection->intakeId()]) : '',
			'status' => (string)$this->request->getParam('taskpath', ''),
			'autonomy' => $this->autonomy(),
			'profile' => $this->profile(),
			// Team folders are a Business feature (0054 step 8).
			'team_folders' => $this->connection->planAllows('team_folders'),
			'upgrade_url' => $this->connection->upgradeUrl(),
		], '');
	}

	/**
	 * The filing account (0054): who it is, what's wrong if anything, and the
	 * people it could be, for those who may change it.
	 */
	private function filingAccount(): array {
		if (!$this->connection->isReady()) {
			return [];
		}
		$problem = $this->filingAccount->problem();
		$uid = (string)$this->session->getUser()?->getUID();
		$mayChange = $this->filingAccount->mayChange($uid);
		return [
			'uid' => $this->filingAccount->uid(),
			'name' => $this->filingAccount->displayName(),
			'problem' => $problem === '' ? '' : $this->filingAccount->explain($problem, $this->l),
			'consequence' => $problem === '' ? '' : $this->filingAccount->consequence($this->l),
			'may_change' => $mayChange,
			'people' => $mayChange ? array_map(fn (array $person) => $person + [
				'why_not' => $person['problem'] === null ? '' : $this->filingAccount->explain($person['problem'], $this->l, $person['name']),
			], $this->filingAccount->candidates()) : [],
		];
	}

	/** What has earned or been granted filing by itself; empty if Taskpath can't be reached. */
	private function autonomy(): array {
		if (!$this->connection->isReady()) {
			return [];
		}
		try {
			return $this->client->autonomy();
		} catch (\Exception) {
			return [];
		}
	}

	private function profile(): array {
		return $this->connection->isReady() ? $this->rules->view() : [];
	}

	#[\Override]
	public function getSection(): string {
		return 'taskpath';
	}

	#[\Override]
	public function getPriority(): int {
		return 10;
	}
}
