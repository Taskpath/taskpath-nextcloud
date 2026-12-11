<?php

declare(strict_types=1);

namespace OCA\Taskpath\Service;

use OCA\Taskpath\AppInfo\Application;
use OCP\IAppConfig;

/**
 * How this Nextcloud paces sending documents to Taskpath (0052 §1). Taskpath
 * reads a document while we wait and keeps nothing, so when it can't read now
 * the document simply stays in the intake folder and is sent again later. This
 * remembers, between background runs, when "later" is: what Taskpath asked for
 * (Retry-After), or else an exponential back-off with jitter.
 */
class Pace {
	public const MIN_WAIT = 30;
	public const MAX_WAIT = 3600;
	/** How long to keep using the old route after Taskpath said it has no v2. */
	public const V1_FOR = 86400;
	/** After this many "later"s in a row, a document waits its own back-off. */
	public const LATER_SKIP = 3;
	private const KEEP = 500;

	/** @var \Closure(int, int): int */
	private \Closure $random;

	/** @param null|\Closure(int, int): int $random for tests */
	public function __construct(
		private IAppConfig $config,
		?\Closure $random = null,
	) {
		$this->random = $random ?? random_int(...);
	}

	/** Nothing is sent before this moment (a Unix time). */
	public function notBefore(): int {
		return $this->config->getValueInt(Application::APP_ID, 'send_not_before', 0);
	}

	public function failures(): int {
		return $this->config->getValueInt(Application::APP_ID, 'send_failures', 0);
	}

	public function succeeded(): void {
		$this->config->setValueInt(Application::APP_ID, 'send_failures', 0);
		$this->config->setValueInt(Application::APP_ID, 'send_not_before', 0);
		$this->config->setValueString(Application::APP_ID, 'send_refused', '');
	}

	/**
	 * Taskpath refused the workspace (402): its plan's documents are used up.
	 * The page says so, with the upgrade link, until a document is read again
	 * (F-026, Joachim 11 Dec 2026).
	 */
	public function refused(string $why): void {
		$this->config->setValueString(Application::APP_ID, 'send_refused', $why !== '' ? $why : 'allowance_reached');
	}

	/** Why Taskpath refuses the workspace now, or null. */
	public function refusal(): ?string {
		$why = $this->config->getValueString(Application::APP_ID, 'send_refused', '');
		return $why !== '' ? $why : null;
	}

	/**
	 * Wait before the next try: what Taskpath asked for (never less), or 30 s
	 * doubling per failure up to an hour. Jitter spreads Nextclouds that failed
	 * at the same moment.
	 */
	public function failed(int $now, ?int $retryAfter): int {
		$failures = $this->failures() + 1;
		$this->config->setValueInt(Application::APP_ID, 'send_failures', $failures);
		if ($retryAfter !== null) {
			$wait = $retryAfter + ($this->random)(0, intdiv($retryAfter, 10));
		} else {
			$base = min(self::MAX_WAIT, self::MIN_WAIT << min($failures - 1, 12));
			$wait = min(self::MAX_WAIT, $base + ($this->random)(0, intdiv($base, 2)));
		}
		$this->config->setValueInt(Application::APP_ID, 'send_not_before', $now + $wait);
		return $wait;
	}

	/** Taskpath answered that it has no /api/v2 yet: use the old route for a day. */
	public function useV1(int $now): void {
		$this->config->setValueInt(Application::APP_ID, 'v1_until', $now + self::V1_FOR);
	}

	public function onV1(int $now): bool {
		return $now < $this->config->getValueInt(Application::APP_ID, 'v1_until', 0);
	}

	/** Where to send readings is asked again once a day, also when nobody opens the page. */
	public function connectionCheckDue(int $now): bool {
		$checked = $this->config->getValueInt(Application::APP_ID, 'connection_checked', 0);
		return $checked === 0 || $now >= $checked + self::V1_FOR;
	}

	public function connectionChecked(int $now): void {
		$this->config->setValueInt(Application::APP_ID, 'connection_checked', $now);
	}

	/**
	 * Taskpath answered "later" for this one document. It goes to the back of
	 * the queue; after LATER_SKIP of those in a row it also waits its own
	 * back-off, so one document Taskpath can't read now doesn't hold up the
	 * others. Returns how many "later"s in a row it has had.
	 */
	public function later(int $fileId, int $now): int {
		$waits = $this->waits();
		$count = ($waits[(string)$fileId][0] ?? 0) + 1;
		$until = 0;
		if ($count >= self::LATER_SKIP) {
			$base = min(self::MAX_WAIT, self::MIN_WAIT << min($count - self::LATER_SKIP, 12));
			$until = $now + min(self::MAX_WAIT, $base + ($this->random)(0, intdiv($base, 2)));
		}
		unset($waits[(string)$fileId]);
		$waits[(string)$fileId] = [$count, $until];
		$this->config->setValueString(Application::APP_ID, 'send_later', json_encode(array_slice($waits, -self::KEEP, null, true)));
		return $count;
	}

	/** How many "later"s in a row this document has had. */
	public function laterCount(int $fileId): int {
		return $this->waits()[(string)$fileId][0] ?? 0;
	}

	/** Still waiting out its own back-off. */
	public function heldBack(int $fileId, int $now): bool {
		return $now < ($this->waits()[(string)$fileId][1] ?? 0);
	}

	/** Taskpath answered for this document: its own back-off is over. */
	public function answered(int $fileId): void {
		$waits = $this->waits();
		if (array_key_exists((string)$fileId, $waits)) {
			unset($waits[(string)$fileId]);
			$this->config->setValueString(Application::APP_ID, 'send_later', json_encode($waits));
		}
	}

	/** @return array<string, array{0: int, 1: int}> */
	private function waits(): array {
		$waits = json_decode($this->config->getValueString(Application::APP_ID, 'send_later', '{}'), true);
		if (!is_array($waits)) {
			return [];
		}
		$clean = [];
		foreach ($waits as $id => $wait) {
			if (is_array($wait) && count($wait) === 2) {
				$clean[(string)$id] = [(int)$wait[0], (int)$wait[1]];
			}
		}
		return $clean;
	}

	/** A version Taskpath refused for good (too large, incomplete): not sent again. */
	public function giveUp(int $fileId, string $etag): void {
		$this->remember('unsendable', $fileId . ':' . $etag);
	}

	public function gaveUp(int $fileId, string $etag): bool {
		return in_array($fileId . ':' . $etag, $this->list('unsendable'), true);
	}

	/**
	 * A document Taskpath couldn't read on the old route is sent once more, to
	 * be read from scratch; if that fails too, it stays with a person.
	 */
	public function retried(int $fileId): bool {
		return in_array((string)$fileId, $this->list('retried'), true);
	}

	public function markRetried(int $fileId): void {
		$this->remember('retried', (string)$fileId);
	}

	private function remember(string $key, string $value): void {
		$values = array_values(array_diff($this->list($key), [$value]));
		$values[] = $value;
		$this->config->setValueString(Application::APP_ID, $key, json_encode(array_slice($values, -self::KEEP)));
	}

	/** @return list<string> */
	private function list(string $key): array {
		$values = json_decode($this->config->getValueString(Application::APP_ID, $key, '[]'), true);
		return is_array($values) ? array_values(array_map('strval', $values)) : [];
	}
}
