<?php

declare(strict_types=1);

namespace OCA\Taskpath\Migration;

use OCA\Taskpath\Service\Connection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * New installs connect to app.taskpath.eu from 0.8.0. One that was already
 * connected keeps the address it connected to, until it's disconnected.
 */
class KeepConnectedAddress implements IRepairStep {
	public function __construct(
		private Connection $connection,
	) {
	}

	#[\Override]
	public function getName(): string {
		return 'Keep the Taskpath address an already connected install uses';
	}

	#[\Override]
	public function run(IOutput $output): void {
		if ($this->connection->keepPreviousDefault()) {
			$output->info('Taskpath stays connected to ' . Connection::PREVIOUS_DEFAULT_URL);
		}
	}
}
