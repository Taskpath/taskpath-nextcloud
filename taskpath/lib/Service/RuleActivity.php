<?php

declare(strict_types=1);

namespace OCA\Taskpath\Service;

use OCP\Activity\IManager as Activity;

/**
 * Nextcloud Activity lines for changes to how documents are filed (0057 §8):
 * "Sarah changed where invoices are filed: Invoices/{year} → Bills/{party}".
 * Shown to the filing account and to the person who made the change.
 */
class RuleActivity {
	public const TYPE = 'taskpath_rules';

	public function __construct(
		private Activity $activity,
		private Connection $connection,
		private \OCP\IUserSession $session,
	) {
	}

	public function changed(string $person, string $kind, string $from, string $to): void {
		$this->publish('rule_changed', ['person' => $person, 'kind' => $kind, 'from' => $from, 'to' => $to]);
	}

	public function reset(string $person, string $kind): void {
		$this->publish('rule_reset', ['person' => $person, 'kind' => $kind]);
	}

	private function publish(string $subject, array $parameters): void {
		$affected = array_unique(array_filter([(string)$this->connection->filingAccount(), (string)$this->session->getUser()?->getUID()]));
		foreach ($affected as $uid) {
			try {
				$event = $this->activity->generateEvent();
				$event->setApp('taskpath')->setType(self::TYPE)
					->setAffectedUser($uid)
					->setAuthor((string)$this->session->getUser()?->getUID())
					->setTimestamp(time())
					->setObject('taskpath_rule', 0, $parameters['kind'])
					->setSubject($subject, $parameters);
				$this->activity->publish($event);
			} catch (\Exception) {
				// The activity app may be disabled; the change doesn't depend on it.
			}
		}
	}
}
