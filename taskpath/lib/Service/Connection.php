<?php

declare(strict_types=1);

namespace OCA\Taskpath\Service;

use OCA\Taskpath\AppInfo\Application;
use OCP\IAppConfig;
use OCP\Security\ICrypto;

/**
 * What this Nextcloud knows about its link to Taskpath: the API token (encrypted),
 * the filing account background work acts as (design 0054), and which folders.
 * One connection per instance.
 */
class Connection {
	public const DEFAULT_URL = 'https://app.taskpath.eu';
	/** The default before 0.8.0, where installs connected until then stay. */
	public const PREVIOUS_DEFAULT_URL = 'https://taskpath.eu';

	public function __construct(
		private IAppConfig $config,
		private ICrypto $crypto,
	) {
	}

	/** Where people's browsers reach Taskpath. */
	public function url(): string {
		return rtrim($this->config->getValueString(Application::APP_ID, 'url', self::DEFAULT_URL), '/');
	}

	/** Where this server reaches Taskpath; differs only in local development. */
	public function serverUrl(): string {
		$server = $this->config->getValueString(Application::APP_ID, 'server_url', '');
		return $server !== '' ? rtrim($server, '/') : $this->url();
	}

	/**
	 * A code the provider that runs this Nextcloud set for all its instances
	 * (occ config:app:set taskpath partner_code --value=CODE). Sent along when
	 * connecting, so the workspace counts for that provider. Disconnecting keeps it.
	 */
	public function partnerCode(): string {
		$code = trim($this->config->getValueString(Application::APP_ID, 'partner_code', ''));
		return preg_match('/^[A-Za-z0-9-]{4,40}$/', $code) === 1 ? $code : '';
	}

	public function isConnected(): bool {
		return $this->token() !== null;
	}

	public function isReady(): bool {
		return $this->isConnected() && $this->intakeId() !== null && $this->archiveId() !== null;
	}

	public function token(): ?string {
		$stored = $this->config->getValueString(Application::APP_ID, 'token', '');
		if ($stored === '') {
			return null;
		}
		try {
			return $this->crypto->decrypt($stored);
		} catch (\Exception) {
			return null;
		}
	}

	public function saveToken(string $token, string $workspace, string $workspaceUrl, string $filingAccount): void {
		$this->config->setValueString(Application::APP_ID, 'token', $this->crypto->encrypt($token), sensitive: true);
		$this->config->setValueString(Application::APP_ID, 'workspace', $workspace);
		$this->config->setValueString(Application::APP_ID, 'workspace_url', $workspaceUrl);
		$this->saveFilingAccount($filingAccount);
	}

	/**
	 * The member background work acts as (design 0054): sending, the archive's
	 * names, automatic filing. The person who connects, until someone picks
	 * another. Stored under its old name, 'owner', so installs keep theirs.
	 */
	public function saveFilingAccount(string $uid): void {
		$this->config->setValueString(Application::APP_ID, 'owner', $uid);
	}

	public function saveFolders(int $archiveId, int $intakeId, string $archivePath, string $intakePath): void {
		$this->config->setValueInt(Application::APP_ID, 'archive_id', $archiveId);
		$this->config->setValueInt(Application::APP_ID, 'intake_id', $intakeId);
		$this->config->setValueString(Application::APP_ID, 'archive_path', $archivePath);
		$this->config->setValueString(Application::APP_ID, 'intake_path', $intakePath);
	}

	/**
	 * On upgrade: an install connected before the default address changed, that
	 * never chose an address itself, keeps the one it connected to. Marked, so
	 * disconnecting clears it and connecting again uses the new default.
	 */
	public function keepPreviousDefault(): bool {
		if (!$this->config->hasKey(Application::APP_ID, 'token') || $this->config->hasKey(Application::APP_ID, 'url')) {
			return false;
		}
		$this->config->setValueString(Application::APP_ID, 'url', self::PREVIOUS_DEFAULT_URL);
		$this->config->setValueBool(Application::APP_ID, 'url_kept', true);
		return true;
	}

	public function forget(): void {
		if ($this->config->getValueBool(Application::APP_ID, 'url_kept')) {
			$this->config->deleteKey(Application::APP_ID, 'url');
			$this->config->deleteKey(Application::APP_ID, 'url_kept');
		}
		foreach (['token', 'workspace', 'workspace_url', 'owner', 'archive_id', 'intake_id', 'archive_path',
			'intake_path', 'pkce_verifier', 'pkce_state', 'notified', 'droppers', 'read_url', 'plan',
			'filing_account_problem', 'filing_account_reported', 'allowance', 'made_folders', 'picked_files'] as $key) {
			$this->config->deleteKey(Application::APP_ID, $key);
		}
	}

	/** How many filings' new folders are kept for Undo; far more than are undone in time. */
	private const MADE_FOLDERS_KEPT = 200;

	/**
	 * The folders a filing made for a document (ids, from the top), so Undo can
	 * remove them again while they're empty. No folders forgets the document.
	 *
	 * @param int[] $folderIds
	 */
	public function rememberMadeFolders(int $fileId, array $folderIds): void {
		$all = $this->allMadeFolders();
		unset($all[(string)$fileId]);
		if ($folderIds !== []) {
			$all[(string)$fileId] = array_values(array_map('intval', $folderIds));
		}
		$all = array_slice($all, -self::MADE_FOLDERS_KEPT, null, true);
		if ($all === []) {
			$this->config->deleteKey(Application::APP_ID, 'made_folders');
		} else {
			$this->config->setValueString(Application::APP_ID, 'made_folders', (string)json_encode((object)$all));
		}
	}

	/** @return int[] the folders the last filing of this document made, from the top */
	public function madeFolders(int $fileId): array {
		return array_values(array_map('intval', (array)($this->allMadeFolders()[(string)$fileId] ?? [])));
	}

	/** @return array<string, mixed> */
	private function allMadeFolders(): array {
		$stored = json_decode($this->config->getValueString(Application::APP_ID, 'made_folders', ''), true);
		return is_array($stored) ? $stored : [];
	}

	/**
	 * A spreadsheet a person picked here for a job's writes (0074 question 4),
	 * by job and service. Kept here as well as in Taskpath: the app writes only
	 * into a file picked on this page, whatever it is handed.
	 */
	public function rememberPickedFile(string $job, string $service, int $fileId): void {
		$all = $this->pickedFiles();
		$all[$job . ':' . $service] = $fileId;
		$this->config->setValueString(Application::APP_ID, 'picked_files', (string)json_encode((object)$all));
	}

	/** @return array<string, int> "job:service" => file id */
	public function pickedFiles(): array {
		$stored = json_decode($this->config->getValueString(Application::APP_ID, 'picked_files', ''), true);
		return is_array($stored) ? array_map('intval', $stored) : [];
	}

	public function isPickedFile(int $fileId): bool {
		return $fileId > 0 && in_array($fileId, $this->pickedFiles(), true);
	}

	/**
	 * Where documents go to be read (0052 §1): Taskpath names it when connecting
	 * and with the connection, because reading may run on a host of its own. An
	 * older Taskpath names none; then it's this server's own v2 route.
	 */
	public function rememberReadUrl(mixed $url): void {
		if (is_string($url) && $this->acceptableReadUrl($url)) {
			$this->config->setValueString(Application::APP_ID, 'read_url', $url);
		} else {
			$this->config->deleteKey(Application::APP_ID, 'read_url');
		}
	}

	/**
	 * The workspace's plan as Taskpath last told it (0054 step 8): which features
	 * it has and where to upgrade. An older Taskpath tells none; then nothing is
	 * held back here, and Taskpath decides.
	 */
	public function rememberPlan(mixed $plan): void {
		if (is_array($plan) && is_array($plan['features'] ?? null)) {
			$this->config->setValueString(Application::APP_ID, 'plan', (string)json_encode([
				'name' => (string)($plan['name'] ?? ''),
				'features' => array_values(array_filter($plan['features'], 'is_string')),
				'upgrade_url' => is_string($plan['upgrade_url'] ?? null) ? $plan['upgrade_url'] : '',
			]));
		} else {
			$this->config->deleteKey(Application::APP_ID, 'plan');
		}
	}

	public function planAllows(string $feature): bool {
		$plan = $this->plan();
		return $plan === null || in_array($feature, $plan['features'], true);
	}

	/**
	 * The workspace's document allowance as Taskpath last reported it, with the
	 * filings list or a refusal: { plan, used, allowance (null: no limit),
	 * resets_at, upgrade_url, error }. From app PR #9 (0024 §4, §7).
	 */
	public function allowance(): ?array {
		$stored = json_decode($this->config->getValueString(Application::APP_ID, 'allowance', ''), true);
		return is_array($stored) ? $stored : null;
	}

	public function rememberAllowance(array $allowance): void {
		$keep = array_intersect_key($allowance, array_flip(['plan', 'used', 'allowance', 'resets_at', 'upgrade_url', 'error']));
		$this->config->setValueString(Application::APP_ID, 'allowance', (string)json_encode($keep));
	}

	/**
	 * Used up, as far as this server knows, and not reset since. New documents then
	 * wait in the intake folder and nothing is sent; the filings list brings the
	 * usage on every send run and page refresh, so they flow by themselves once the
	 * period resets or the plan changes (F-026, Joachim 11 Dec 2026).
	 */
	public function allowanceReached(?int $now = null): bool {
		$a = $this->allowance();
		if ($a === null || !isset($a['allowance'])) {
			return false;
		}
		$reset = isset($a['resets_at']) ? strtotime((string)$a['resets_at']) : false;
		if ($reset !== false && $reset <= ($now ?? time())) {
			return false;
		}
		return (int)($a['used'] ?? 0) >= (int)$a['allowance'];
	}

	/** Where to upgrade: the partner's page or Taskpath's pricing, as Taskpath said. */
	public function upgradeUrl(): string {
		$url = $this->plan()['upgrade_url'] ?? '';
		return is_string($url) && str_starts_with($url, 'https://') ? $url : 'https://taskpath.eu/pricing';
	}

	/** @return array{name: string, features: string[], upgrade_url: string}|null */
	private function plan(): ?array {
		$plan = json_decode($this->config->getValueString(Application::APP_ID, 'plan', ''), true);
		return is_array($plan) && is_array($plan['features'] ?? null) ? $plan : null;
	}

	/** Puts back the folders from before a setup Taskpath refused; none when there were none. */
	public function restoreFolders(?int $archiveId, ?int $intakeId, string $archivePath, string $intakePath): void {
		if ($archiveId === null || $intakeId === null) {
			foreach (['archive_id', 'intake_id', 'archive_path', 'intake_path'] as $key) {
				$this->config->deleteKey(Application::APP_ID, $key);
			}
			return;
		}
		$this->saveFolders($archiveId, $intakeId, $archivePath, $intakePath);
	}

	public function readUrl(): string {
		$stored = $this->config->getValueString(Application::APP_ID, 'read_url', '');
		return $stored !== '' && $this->acceptableReadUrl($stored) ? $stored : $this->serverUrl() . '/api/v2/filings/read';
	}

	/** The token goes along, so only over https; plain http only when Taskpath itself is (local development). */
	private function acceptableReadUrl(string $url): bool {
		$host = parse_url($url, PHP_URL_HOST);
		if (!is_string($host) || $host === '') {
			return false;
		}
		$scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
		return $scheme === 'https'
			|| ($scheme === 'http' && strtolower((string)parse_url($this->serverUrl(), PHP_URL_SCHEME)) === 'http');
	}

	/** The workspace may be renamed in Taskpath; keep the copy shown here current. */
	public function rememberWorkspaceName(string $name): void {
		if ($name !== '' && $name !== $this->workspace()) {
			$this->config->setValueString(Application::APP_ID, 'workspace', $name);
		}
	}

	/**
	 * A Taskpath page for the browser. Taskpath builds its links from the address the
	 * server reached it on, which can differ from the one people use (as in Docker).
	 */
	public function browserLink(?string $taskpathUrl): ?string {
		$path = $taskpathUrl ? parse_url($taskpathUrl, PHP_URL_PATH) : null;
		if (!is_string($path) || !str_starts_with($path, '/')) {
			return null;
		}
		$query = parse_url((string)$taskpathUrl, PHP_URL_QUERY);
		return $this->url() . $path . ($query ? '?' . $query : '');
	}

	public function filingAccount(): ?string {
		return $this->config->getValueString(Application::APP_ID, 'owner', '') ?: null;
	}

	/**
	 * What's wrong with the filing account, as FilingAccount found it last
	 * ('' when nothing is). Kept so the page, the admin page and the
	 * notification say the same, and so each break is told once.
	 */
	public function filingAccountProblem(): string {
		return $this->config->getValueString(Application::APP_ID, 'filing_account_problem', '');
	}

	public function saveFilingAccountProblem(string $problem): void {
		$this->config->setValueString(Application::APP_ID, 'filing_account_problem', $problem);
	}

	/** The state Taskpath last heard ('ok' or 'needs_attention'), so it's told only of changes. */
	public function filingAccountReported(): string {
		return $this->config->getValueString(Application::APP_ID, 'filing_account_reported', '');
	}

	public function saveFilingAccountReported(string $state): void {
		$this->config->setValueString(Application::APP_ID, 'filing_account_reported', $state);
	}

	public function workspace(): string {
		return $this->config->getValueString(Application::APP_ID, 'workspace', '');
	}

	public function workspaceUrl(): string {
		return $this->config->getValueString(Application::APP_ID, 'workspace_url', '');
	}

	public function intakeId(): ?int {
		return $this->config->getValueInt(Application::APP_ID, 'intake_id', 0) ?: null;
	}

	public function archiveId(): ?int {
		return $this->config->getValueInt(Application::APP_ID, 'archive_id', 0) ?: null;
	}

	public function intakePath(): string {
		return $this->config->getValueString(Application::APP_ID, 'intake_path', '');
	}

	public function archivePath(): string {
		return $this->config->getValueString(Application::APP_ID, 'archive_path', '');
	}

	/** PKCE: the verifier and state for a connect flow in progress. */
	public function startPairing(): array {
		$verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
		$state = bin2hex(random_bytes(16));
		$this->config->setValueString(Application::APP_ID, 'pkce_verifier', $verifier, sensitive: true);
		$this->config->setValueString(Application::APP_ID, 'pkce_state', $state);
		$challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
		return ['state' => $state, 'challenge' => $challenge];
	}

	/** The verifier if the state matches the flow we started, once. */
	public function finishPairing(string $state): ?string {
		$expected = $this->config->getValueString(Application::APP_ID, 'pkce_state', '');
		$verifier = $this->config->getValueString(Application::APP_ID, 'pkce_verifier', '');
		$this->config->deleteKey(Application::APP_ID, 'pkce_state');
		$this->config->deleteKey(Application::APP_ID, 'pkce_verifier');
		if ($expected === '' || !hash_equals($expected, $state)) {
			return null;
		}
		return $verifier;
	}

	/**
	 * Who put a document in the intake folder (0020 §6), noted when it arrives,
	 * read when it's sent to Taskpath (which may happen in another request).
	 */
	public function rememberDropper(int $fileId, string $uid): void {
		$droppers = $this->droppers();
		unset($droppers[(string)$fileId]);
		$droppers[(string)$fileId] = $uid;
		$this->config->setValueString(Application::APP_ID, 'droppers', json_encode(array_slice($droppers, -500, null, true)));
	}

	public function dropper(int $fileId): ?string {
		return $this->droppers()[(string)$fileId] ?? null;
	}

	private function droppers(): array {
		return json_decode($this->config->getValueString(Application::APP_ID, 'droppers', '{}'), true) ?: [];
	}

	/** Filing ids we've already notified about, so each proposal notifies once. */
	public function notified(): array {
		return json_decode($this->config->getValueString(Application::APP_ID, 'notified', '[]'), true) ?: [];
	}

	public function markNotified(array $ids): void {
		$this->config->setValueString(Application::APP_ID, 'notified', json_encode(array_slice(array_values(array_unique($ids)), -500)));
	}
}
