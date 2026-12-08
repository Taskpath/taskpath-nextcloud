<?php

declare(strict_types=1);

namespace OCA\Taskpath\BackgroundJob;

use OCA\Taskpath\Service\Sender;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Every five minutes: send the intake folder's documents Taskpath hasn't read
 * yet, one at a time, at the pace Taskpath asks for (0052 §1). This is what
 * makes sure every document is read in the end, whatever failed before.
 */
class SendDocuments extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private Sender $sender,
	) {
		parent::__construct($time);
		$this->setInterval(300);
		$this->setTimeSensitivity(IJob::TIME_SENSITIVE);
	}

	#[\Override]
	protected function run($argument): void {
		$this->sender->run();
	}
}
