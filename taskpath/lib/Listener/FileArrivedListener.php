<?php

declare(strict_types=1);

namespace OCA\Taskpath\Listener;

use OCA\Taskpath\BackgroundJob\UploadFile;
use OCA\Taskpath\Service\Connection;
use OCA\Taskpath\Service\Filer;
use OCA\Taskpath\Service\Sender;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\Node\NodeCreatedEvent;
use OCP\Files\Events\Node\NodeRenamedEvent;
use OCP\Files\File;
use OCP\IUserSession;

/**
 * Notes who put a document in the intake folder (uploaded, synced, or moved in)
 * and nudges the background job that sends it to Taskpath, so the person's
 * upload is never slowed down. Where PHP can hand the response back first
 * (PHP-FPM), it also sends right after this request instead of waiting for
 * the next background run; the page and the Files sidebar ask for the same
 * through /api/send, so on any server the proposal shows within seconds.
 *
 * @template-implements IEventListener<Event>
 */
class FileArrivedListener implements IEventListener {
	public function __construct(
		private Connection $connection,
		private IJobList $jobs,
		private IUserSession $session,
		private Sender $sender,
	) {
	}

	/** One send per request, however many documents arrive in it. */
	private static bool $sendingAfterRequest = false;

	#[\Override]
	public function handle(Event $event): void {
		$node = match (true) {
			$event instanceof NodeCreatedEvent => $event->getNode(),
			$event instanceof NodeRenamedEvent => $event->getTarget(),
			default => null,
		};
		if (!$node instanceof File || !$this->connection->isReady() || preg_match(Sender::SKIP, $node->getName())) {
			return;
		}
		try {
			if ($node->getParent()->getId() !== $this->connection->intakeId()) {
				return;
			}
		} catch (\Exception) {
			return;
		}
		// Moved back by Undo: Taskpath already reopened its proposal.
		if (isset(Filer::$returning[$node->getId()])) {
			return;
		}
		// Whoever's request this is put it here: from Files, the desktop client or the page.
		if (($uid = $this->session->getUser()?->getUID()) !== null) {
			$this->connection->rememberDropper($node->getId(), $uid);
		}
		// One nudge for whatever is waiting; a second document joins the same one.
		$this->jobs->add(UploadFile::class, []);
		$this->sendAfterRequest();
	}

	/**
	 * After the response has gone back to the person (fastcgi_finish_request),
	 * send what's waiting. Without PHP-FPM the request can't let go first, so
	 * nothing happens here and the page, the sidebar or the job sends it.
	 */
	private function sendAfterRequest(): void {
		if (self::$sendingAfterRequest || PHP_SAPI === 'cli' || !function_exists('fastcgi_finish_request')) {
			return;
		}
		self::$sendingAfterRequest = true;
		$sender = $this->sender;
		register_shutdown_function(static function () use ($sender): void {
			fastcgi_finish_request();
			try {
				$sender->run(null, Sender::NOW_SECONDS);
			} catch (\Throwable) {
				// The background job sends it on its next run.
			}
		});
	}
}
