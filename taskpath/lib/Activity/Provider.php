<?php

declare(strict_types=1);

namespace OCA\Taskpath\Activity;

use OCA\Taskpath\AppInfo\Application;
use OCP\Activity\Exceptions\UnknownActivityException;
use OCP\Activity\IEvent;
use OCP\Activity\IProvider;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;

/** "Filed Invoice.pdf in Administratie/Inkoop/2026 (approved by Anna)". */
class Provider implements IProvider {
	public function __construct(
		private IFactory $l10n,
		private IURLGenerator $urls,
	) {
	}

	#[\Override]
	public function parse($language, IEvent $event, ?IEvent $previousEvent = null): IEvent {
		if ($event->getApp() !== Application::APP_ID) {
			throw new UnknownActivityException();
		}
		$l = $this->l10n->get(Application::APP_ID, $language);
		$p = $event->getSubjectParameters();
		if (in_array($event->getSubject(), ['rule_changed', 'rule_reset'], true)) {
			return $this->rule($event, $l, $p);
		}
		$file = ['type' => 'file', 'id' => (string)$p['file_id'], 'name' => $p['name'], 'path' => $p['path'],
			'link' => $this->urls->linkToRouteAbsolute('files.View.showFile', ['fileid' => $p['file_id']])];
		$subject = match ($event->getSubject()) {
			'filed' => $l->t('Taskpath filed {file} in {folder}, approved by {person}'),
			'filed_itself' => $l->t('Taskpath filed {file} in {folder} by itself (earned for this kind of document)'),
			'undone' => $l->t('{person} undid the filing of {file}; it is back in the intake folder'),
			default => throw new UnknownActivityException(),
		};
		$event->setRichSubject($subject, [
			'file' => $file,
			'folder' => ['type' => 'highlight', 'id' => 'folder', 'name' => $p['folder'] ?: '/'],
			'person' => ['type' => 'highlight', 'id' => 'person', 'name' => $p['person'] ?: $l->t('someone')],
		]);
		$event->setParsedSubject(str_replace(['{file}', '{folder}', '{person}'], [$p['name'], $p['folder'], $p['person']], $subject));
		$event->setIcon($this->urls->getAbsoluteURL($this->urls->imagePath(Application::APP_ID, 'app-dark.svg')));
		$event->setLink($file['link']);
		return $event;
	}

	/** "Sarah changed where Invoice is filed: Invoice/{year} → Bills/{party}" (0057 §8). */
	private function rule(IEvent $event, \OCP\IL10N $l, array $p): IEvent {
		$subject = $event->getSubject() === 'rule_changed'
			? $l->t('{person} changed where {kind} is filed: {from} → {to}')
			: $l->t('{person} put the rule for {kind} back to what Taskpath learned');
		$words = ['person' => $p['person'] ?? '', 'kind' => $p['kind'] ?? '', 'from' => $p['from'] ?? '', 'to' => $p['to'] ?? ''];
		$rich = [];
		foreach ($words as $key => $value) {
			if (str_contains($subject, '{' . $key . '}')) {
				$rich[$key] = ['type' => 'highlight', 'id' => $key, 'name' => $value === '' ? '/' : $value];
			}
		}
		$event->setRichSubject($subject, $rich);
		$event->setParsedSubject(str_replace(array_map(fn ($key) => '{' . $key . '}', array_keys($words)), array_values($words), $subject));
		$event->setIcon($this->urls->getAbsoluteURL($this->urls->imagePath(Application::APP_ID, 'app-dark.svg')));
		$event->setLink($this->urls->linkToRouteAbsolute('taskpath.page.index'));
		return $event;
	}
}
