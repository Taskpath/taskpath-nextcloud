<?php

declare(strict_types=1);

namespace OCA\Taskpath\Service;

class TaskpathException extends \RuntimeException {
	public function __construct(
		string $message,
		public readonly int $status = 0,
		/** Seconds Taskpath asked us to wait before trying again (Retry-After), if it said. */
		public readonly ?int $retryAfter = null,
	) {
		parent::__construct($message, $status);
	}
}
