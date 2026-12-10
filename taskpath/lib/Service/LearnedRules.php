<?php

declare(strict_types=1);

namespace OCA\Taskpath\Service;

use OCP\IL10N;

/**
 * The filing rules Taskpath learned, as people read them: placeholders in
 * words ({jaar}, {relatie}), the organisation's own word for each kind, and
 * which rules are defaults or follow another kind's rule.
 */
class LearnedRules {
	public function __construct(
		private TaskpathClient $client,
		private IL10N $l,
	) {
	}

	public function view(): array {
		try {
			/** @var array{source?: string, rules?: array<array-key, array<string, mixed>>} $profile */
			$profile = $this->client->profile();
		} catch (\Exception) {
			return [];
		}
		if (($profile['source'] ?? '') === 'learning') {
			return ['source' => 'learning', 'rules' => []];
		}
		$words = [
			'party' => $this->l->t('party'), 'year' => $this->l->t('year'), 'month' => $this->l->t('month'),
			'yyyy-mm' => $this->l->t('year-month'), 'date' => $this->l->t('date'), 'reference' => $this->l->t('number'),
			'original' => $this->l->t('original name'),
		];
		$readable = function (string $pattern, string $label) use ($words): string {
			return preg_replace_callback('/\{([^}]+)\}/', fn ($m) => $m[1] === 'label' ? $label : '{' . ($words[$m[1]] ?? $m[1]) . '}', $pattern) ?? $pattern;
		};
		$granted = $this->grantedKinds();
		$rules = array_map(function ($rule) use ($readable, $profile, $granted) {
			$label = (string)$rule['label'];
			$setBy = is_array($rule['set_by'] ?? null) ? $rule['set_by'] : null;
			$learned = is_array($rule['learned'] ?? null) ? $rule['learned'] : null;
			return [
				'type' => (string)($rule['type'] ?? ''),
				'label' => $label,
				'folder' => $readable((string)$rule['folder'], $label),
				'name' => $readable((string)$rule['name'], $label),
				// The rule as Taskpath stores it, for editing (0057).
				'pattern' => ['folder' => (string)$rule['folder'], 'name' => (string)$rule['name']],
				'default' => $setBy === null && (!empty($rule['default']) || ($profile['source'] ?? '') === 'default'),
				'derived' => !empty($rule['derived']),
				'set_by' => $setBy === null ? null : ['name' => (string)($setBy['name'] ?? ''), 'at' => (string)($setBy['at'] ?? '')],
				'learned' => $learned === null ? null : [
					'folder' => $readable((string)($learned['folder'] ?? ''), $label),
					'name' => $readable((string)($learned['name'] ?? ''), $label),
				],
				// Changing the rule withdraws filing by itself (0057 §6); the editor says so first.
				'files_itself' => in_array($rule['type'] ?? '', $granted, true),
			];
		}, array_values(array_filter($profile['rules'] ?? [], fn ($rule) => ($rule['type'] ?? '') !== 'other')));
		usort($rules, fn ($a, $b) => $a['default'] <=> $b['default']);
		return ['source' => $profile['source'] ?? 'default', 'rules' => $rules];
	}

	/** @return list<string> the kinds that file by themselves now */
	private function grantedKinds(): array {
		try {
			$kinds = $this->client->autonomy()['kinds'] ?? [];
		} catch (\Exception) {
			return [];
		}
		return array_values(array_map(fn ($kind) => (string)$kind['type'], array_filter($kinds, fn ($kind) => !empty($kind['granted']))));
	}
}
