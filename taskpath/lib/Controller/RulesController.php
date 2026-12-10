<?php

declare(strict_types=1);

namespace OCA\Taskpath\Controller;

use OCA\Taskpath\AppInfo\Application;
use OCA\Taskpath\Service\Access;
use OCA\Taskpath\Service\Connection;
use OCA\Taskpath\Service\FilingAccount;
use OCA\Taskpath\Service\LearnedRules;
use OCA\Taskpath\Service\RuleActivity;
use OCA\Taskpath\Service\Snapshot;
use OCA\Taskpath\Service\TaskpathClient;
use OCA\Taskpath\Service\TaskpathException;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * What Taskpath learned about filing, and people changing it (design 0057):
 * the rule per kind of document, set by hand, put back to what was learned,
 * or learned again from the archive's names. Only the people who may choose
 * the archive may change the rules (0054): admins, the archive's folder
 * managers and the filing account. Everyone with the intake folder sees them,
 * except a rule into a folder hidden from them.
 */
class RulesController extends Controller {
	public function __construct(
		IRequest $request,
		private Connection $connection,
		private LearnedRules $rules,
		private TaskpathClient $client,
		private Snapshot $snapshot,
		private FilingAccount $filingAccount,
		private Access $access,
		private RuleActivity $activity,
		private IUserSession $session,
		private IL10N $l,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function show(): DataResponse {
		$uid = $this->uid();
		if (!$this->connection->isReady() || (!$this->mayEdit($uid) && $this->access->intakeFor($uid) === null)) {
			return new DataResponse(['error' => $this->l->t('The intake folder isn\'t shared with you')], Http::STATUS_FORBIDDEN);
		}
		return $this->answer(fn () => null);
	}

	#[NoAdminRequired]
	public function change(string $type, string $folder = '', string $name = ''): DataResponse {
		return $this->editing(function (array $person) use ($type, $folder, $name): void {
			$before = $this->ruleOf($type);
			$this->client->changeRule($type, $folder, $name, $person);
			$this->activity->changed($person['name'], $before['label'] ?? $type, $before['folder'] ?? '', $this->ruleOf($type)['folder'] ?? $folder);
		});
	}

	#[NoAdminRequired]
	public function reset(string $type): DataResponse {
		return $this->editing(function (array $person) use ($type): void {
			$label = $this->ruleOf($type)['label'] ?? $type;
			$this->client->resetRule($type, $person);
			$this->activity->reset($person['name'], $label);
		});
	}

	/** Learn again from the archive's names; rules people set stay (0057 §2). */
	#[NoAdminRequired]
	public function learn(): DataResponse {
		return $this->editing(function (): void {
			$this->snapshot->send();
		});
	}

	private function editing(callable $work): DataResponse {
		$uid = $this->uid();
		if (!$this->connection->isReady() || !$this->mayEdit($uid)) {
			return new DataResponse(['error' => $this->l->t('Only the people who manage the archive folder can change how documents are filed')],
				Http::STATUS_FORBIDDEN);
		}
		$user = $this->session->getUser();
		return $this->answer(fn () => $work(['id' => $uid, 'name' => $user?->getDisplayName() ?: $uid]));
	}

	private function answer(callable $work): DataResponse {
		try {
			$work();
			return new DataResponse($this->visible($this->rules->view()) + ['may_edit' => $this->mayEdit($this->uid())]);
		} catch (TaskpathException $e) {
			$status = $e->status === Http::STATUS_UNPROCESSABLE_ENTITY ? Http::STATUS_UNPROCESSABLE_ENTITY : Http::STATUS_BAD_GATEWAY;
			return new DataResponse(['error' => $e->getMessage(), 'problems' => $e->problems], $status);
		}
	}

	/**
	 * The rules as this person may see them: a rule into a folder hidden from
	 * them (team folder ACL, or an archive they only share the intake folder of)
	 * is left out, so its folder's name isn't shown (hardening F-020).
	 */
	private function visible(array $view): array {
		$uid = $this->uid();
		if (isset($view['rules'])) {
			$view['rules'] = array_values(array_filter($view['rules'], fn (array $rule): bool
				=> $this->access->seesRule($uid, (string)($rule['pattern']['folder'] ?? $rule['folder'] ?? ''))
				&& $this->access->seesRule($uid, (string)($rule['learned']['folder'] ?? ''))));
		}
		return $view;
	}

	/** The rule as people read it, for the Activity line. */
	private function ruleOf(string $type): array {
		foreach ($this->rules->view()['rules'] ?? [] as $rule) {
			if ($rule['type'] === $type) {
				return $rule;
			}
		}
		return [];
	}

	private function mayEdit(string $uid): bool {
		return $this->filingAccount->mayChooseArchive($uid);
	}

	private function uid(): string {
		return (string)$this->session->getUser()?->getUID();
	}
}
