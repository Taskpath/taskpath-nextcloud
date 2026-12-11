<?php

declare(strict_types=1);

namespace OCA\Taskpath\Service;

class TaskpathException extends \RuntimeException {
	public function __construct(
		string $message,
		public readonly int $status = 0,
		/** Seconds Taskpath asked us to wait before trying again (Retry-After), if it said. */
		public readonly ?int $retryAfter = null,
		/** What Taskpath said was wrong, per field, when it refused a change (0057). */
		public readonly array $problems = [],
		/** The rest of Taskpath's answer, e.g. the usage with a 402 (allowance_reached). */
		public readonly array $data = [],
	) {
		parent::__construct($message, $status);
	}
}
