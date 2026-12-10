<?php

declare(strict_types=1);

namespace OCA\Taskpath\Activity;

use OCA\Taskpath\Service\RuleActivity;
use OCP\Activity\ActivitySettings;
use OCP\IL10N;

/** "How documents are filed was changed", next to the filing entries (0057 §8). */
class RulesSetting extends ActivitySettings {
	public function __construct(
		private IL10N $l,
	) {
	}

	#[\Override]
	public function getIdentifier(): string {
		return RuleActivity::TYPE;
	}

	#[\Override]
	public function getName(): string {
		return $this->l->t('Someone changed how Taskpath files a kind of document');
	}

	#[\Override]
	public function getGroupIdentifier(): string {
		return 'files';
	}

	#[\Override]
	public function getGroupName(): string {
		return $this->l->t('Files');
	}

	#[\Override]
	public function getPriority(): int {
		return 61;
	}

	#[\Override]
	public function canChangeStream(): bool {
		return true;
	}

	#[\Override]
	public function isDefaultEnabledStream(): bool {
		return true;
	}

	#[\Override]
	public function canChangeMail(): bool {
		return true;
	}

	#[\Override]
	public function isDefaultEnabledMail(): bool {
		return false;
	}
}
