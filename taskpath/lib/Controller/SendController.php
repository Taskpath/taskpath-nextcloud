<?php

declare(strict_types=1);

namespace OCA\Taskpath\Controller;

use OCA\Taskpath\AppInfo\Application;
use OCA\Taskpath\Service\Access;
use OCA\Taskpath\Service\Sender;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Sends what's waiting in the intake folder now, instead of on the next
 * background run (which can be minutes away). The page and the Files sidebar
 * ask for it right after a document is dropped, so the proposal shows within
 * seconds. It does what the background job does, for a short while and as the
 * filing account; the job stays the one that makes sure everything is read.
 */
class SendController extends Controller {
	public function __construct(
		IRequest $request,
		private Sender $sender,
		private Access $access,
		private IUserSession $session,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 12, period: 60)]
	public function now(): DataResponse {
		$uid = $this->session->getUser()?->getUID();
		// Only someone the intake folder is shared with can drop a document there.
		if ($uid === null || $this->access->intakeFor($uid) === null) {
			return new DataResponse(['error' => 'Not allowed'], Http::STATUS_FORBIDDEN);
		}
		return new DataResponse(['sent' => $this->sender->run(null, Sender::NOW_SECONDS)]);
	}
}
