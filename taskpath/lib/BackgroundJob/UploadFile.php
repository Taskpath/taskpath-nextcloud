<?php

declare(strict_types=1);

namespace OCA\Taskpath\BackgroundJob;

use OCA\Taskpath\Service\Sender;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

/**
 * A nudge when a document lands in the intake folder: send what's waiting on
 * the next background run instead of up to five minutes later. It does the
 * same as SendDocuments, which stays the one that retries; a nudge that finds
 * Taskpath busy simply leaves it to that job. (Before 0.9.0 this job sent one
 * document, once; jobs of that kind still queued do the same as a nudge.)
 */
class UploadFile extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private Sender $sender,
	) {
		parent::__construct($time);
	}

	#[\Override]
	protected function run($argument): void {
		$this->sender->run();
	}
}
