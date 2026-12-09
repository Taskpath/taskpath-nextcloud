<?php

declare(strict_types=1);

namespace OCA\Taskpath\Controller;

use OCA\Taskpath\AppInfo\Application;
use OCA\Taskpath\Service\AccessDenied;
use OCA\Taskpath\Service\Connection;
use OCA\Taskpath\Service\FilingAccount;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Picking the filing account (design 0054), from the Taskpath page or the
 * admin page: for the people who manage the folder and this Nextcloud's
 * admins. Everyone who has the folders is listed; those who can't act as the
 * filing account are shown with why, and can't be picked.
 */
class FilingAccountController extends Controller {
	public function __construct(
		IRequest $request,
		private Connection $connection,
		private FilingAccount $filingAccount,
		private IUserSession $session,
		private IL10N $l,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function show(): DataResponse {
		$uid = $this->uid();
		if (!$this->connection->isReady() || !$this->filingAccount->mayChange($uid)) {
			return new DataResponse(['error' => $this->l->t('Only the people who manage this folder can change the filing account')], Http::STATUS_FORBIDDEN);
		}
		$people = array_map(fn (array $person) => [
			'id' => $person['id'],
			'name' => $person['name'],
			'why_not' => $person['problem'] === null ? null : $this->filingAccount->explain($person['problem'], $this->l, $person['name']),
		], $this->filingAccount->candidates());
		return new DataResponse(['current' => $this->filingAccount->uid(), 'people' => $people]);
	}

	#[NoAdminRequired]
	public function change(string $uid = ''): DataResponse {
		if (!$this->connection->isReady()) {
			return new DataResponse(['error' => $this->l->t('Connect first')], Http::STATUS_BAD_REQUEST);
		}
		try {
			$this->filingAccount->change($this->uid(), $uid);
		} catch (AccessDenied) {
			return new DataResponse(['error' => $this->l->t('Only the people who manage this folder can change the filing account')], Http::STATUS_FORBIDDEN);
		} catch (\RuntimeException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_CONFLICT);
		}
		return new DataResponse(['name' => $this->filingAccount->displayName()]);
	}

	private function uid(): string {
		return (string)$this->session->getUser()?->getUID();
	}
}
