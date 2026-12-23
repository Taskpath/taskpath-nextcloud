<?php

declare(strict_types=1);

namespace OCA\Taskpath\BackgroundJob;

use OCA\Taskpath\Service\Calls;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Every minute: the rows Taskpath handed over to this app (0074), added to the
 * spreadsheet picked on the Taskpath page, or cleared again for an Undo.
 */
class WriteRows extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private Calls $calls,
	) {
		parent::__construct($time);
		$this->setInterval(60);
		$this->setTimeSensitivity(IJob::TIME_SENSITIVE);
	}

	#[\Override]
	protected function run($argument): void {
		$this->calls->run();
	}
}
