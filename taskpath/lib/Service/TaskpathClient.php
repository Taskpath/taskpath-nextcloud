<?php

declare(strict_types=1);

namespace OCA\Taskpath\Service;

use OCA\Taskpath\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;

/**
 * Talks to Taskpath's /api/v1 for this Nextcloud. All traffic is outbound from
 * here; Taskpath never connects to this server.
 */
class TaskpathClient {
	public function __construct(
		private IClientService $clients,
		private Connection $connection,
		private IAppManager $apps,
	) {
	}

	public function exchange(string $code, string $verifier): array {
		$answer = $this->request('POST', '/api/v1/connect/exchange', ['json' => ['code' => $code, 'code_verifier' => $verifier]], auth: false);
		$this->connection->rememberReadUrl($answer['read_url'] ?? null);
		$this->connection->rememberPlan($answer['plan'] ?? null);
		return $answer;
	}

	public function connection(): array {
		$answer = $this->request('GET', '/api/v1/connection', timeout: 5);
		$this->connection->rememberReadUrl($answer['read_url'] ?? null);
		$this->connection->rememberPlan($answer['plan'] ?? null);
		return $answer;
	}

	public function updateConnection(array $settings): array {
		return $this->request('PATCH', '/api/v1/connection', ['json' => $settings]);
	}

	public function disconnect(): void {
		$this->request('DELETE', '/api/v1/connection');
	}

	public function sendSnapshot(array $folders, array $files): array {
		return $this->request('PUT', '/api/v1/filing_profile', ['json' => ['folders' => $folders, 'files' => $files]]);
	}

	/**
	 * Has Taskpath read a document while we wait, without storing it (0052 §1):
	 * the document is the raw body, what we know about it goes in headers. A
	 * "later" (503) or a refusal (402) comes with Retry-After.
	 *
	 * @param resource|string $content
	 */
	public function read(string $fileId, string $etag, string $path, $content, string $mime, ?array $droppedBy = null): array {
		$headers = [
			'Content-Type' => $mime !== '' ? $mime : 'application/octet-stream',
			'X-Taskpath-File-Id' => $fileId,
			'X-Taskpath-Etag' => $etag,
			'X-Taskpath-Path' => rawurlencode($path),
		];
		if ($droppedBy !== null) {
			$headers['X-Taskpath-Dropped-By-Id'] = rawurlencode((string)$droppedBy['id']);
			$headers['X-Taskpath-Dropped-By-Name'] = rawurlencode((string)$droppedBy['name']);
		}
		return $this->request('POST', '/api/v2/filings/read', ['body' => $content], timeout: 120, headers: $headers, url: $this->connection->readUrl());
	}

	/**
	 * The old route (v1): Taskpath stores the upload and reads it later. Only for
	 * a Taskpath that doesn't have /api/v2/filings/read yet.
	 *
	 * @param resource|string $content
	 */
	public function upload(string $fileId, string $etag, string $path, string $name, $content, string $mime, ?array $droppedBy = null): array {
		$parts = [
			['name' => 'file_id', 'contents' => $fileId],
			['name' => 'etag', 'contents' => $etag],
			['name' => 'path', 'contents' => $path],
			['name' => 'file', 'contents' => $content, 'filename' => $name, 'headers' => ['Content-Type' => $mime]],
		];
		if ($droppedBy !== null) {
			$parts[] = ['name' => 'dropped_by[id]', 'contents' => $droppedBy['id']];
			$parts[] = ['name' => 'dropped_by[name]', 'contents' => $droppedBy['name']];
		}
		return $this->request('POST', '/api/v1/filings', ['multipart' => $parts], timeout: 60);
	}

	public function filingForFile(string $fileId): ?array {
		$filings = $this->request('GET', '/api/v1/filings?file_id=' . rawurlencode($fileId))['filings'] ?? [];
		return $filings[0] ?? null;
	}

	/** The recent filings; also remembers the workspace's usage that comes with them. */
	public function recentFilings(): array {
		$answer = $this->request('GET', '/api/v1/filings');
		if (is_array($answer['allowance'] ?? null)) {
			$this->connection->rememberAllowance($answer['allowance']);
		}
		return $answer['filings'] ?? [];
	}

	public function filing(int $id): array {
		return $this->request('GET', '/api/v1/filings/' . $id);
	}

	public function approve(int $id, array $user, ?string $name, ?string $folder): array {
		$body = ['user' => $user];
		if ($name !== null) {
			$body['name'] = $name;
		}
		if ($folder !== null) {
			$body['folder'] = $folder;
		}
		return $this->request('POST', '/api/v1/filings/' . $id . '/approve', ['json' => $body]);
	}

	public function undo(int $id, array $user, ?string $path = null): array {
		$body = ['user' => $user];
		if ($path !== null && str_starts_with($path, '/')) {
			// Where the document is now: the move may have had to pick a free name.
			$body['path'] = $path;
		}
		return $this->request('POST', '/api/v1/filings/' . $id . '/undo', ['json' => $body]);
	}

	public function profile(): array {
		return $this->request('GET', '/api/v1/filing_profile');
	}

	/** A person sets the rule for one kind of document (0057). */
	public function changeRule(string $type, string $folder, string $name, array $user): array {
		return $this->request('PATCH', '/api/v1/filing_profile/rules/' . rawurlencode($type),
			['json' => ['folder' => $folder, 'name' => $name, 'user' => $user]]);
	}

	/** Back to what Taskpath learned for this kind. */
	public function resetRule(string $type, array $user): array {
		return $this->request('DELETE', '/api/v1/filing_profile/rules/' . rawurlencode($type), ['json' => ['user' => $user]]);
	}

	public function autonomy(): array {
		return $this->request('GET', '/api/v1/autonomy');
	}

	public function grantAutonomy(string $type, array $user): array {
		return $this->request('POST', '/api/v1/autonomy', ['json' => ['type' => $type, 'user' => $user]]);
	}

	public function declineAutonomy(string $type): void {
		$this->request('POST', '/api/v1/autonomy/' . rawurlencode($type) . '/decline');
	}

	public function revokeAutonomy(string $type, array $user): void {
		$this->request('DELETE', '/api/v1/autonomy/' . rawurlencode($type), ['json' => ['user' => $user]]);
	}

	public function skip(int $id, array $user): array {
		return $this->request('POST', '/api/v1/filings/' . $id . '/skip', ['json' => ['user' => $user]]);
	}

	public function approvedActions(): array {
		return $this->request('GET', '/api/v1/actions')['actions'] ?? [];
	}

	public function claim(int $actionId): ?array {
		try {
			return $this->request('POST', '/api/v1/actions/' . $actionId . '/claim');
		} catch (TaskpathException $e) {
			if ($e->status === 409) {
				return null;
			}
			throw $e;
		}
	}

	public function reportResult(int $actionId, bool $ok, string $pathOrError, ?array $movedAs = null): array {
		$body = $ok ? ['ok' => true, 'path' => $pathOrError, 'moved_as' => $movedAs] : ['ok' => false, 'error' => $pathOrError];
		return $this->request('POST', '/api/v1/actions/' . $actionId . '/result', ['json' => $body]);
	}

	/**
	 * Writes the jobs hand over to this app (0074 §1): approved in Taskpath or
	 * earned, into a file picked here, not claimed yet.
	 */
	public function waitingCalls(): array {
		return $this->request('GET', '/api/v1/calls')['calls'] ?? [];
	}

	/** Claims one write; null when it isn't this app's to carry out now (already claimed, or taken back). */
	public function claimCall(int $id): ?array {
		try {
			return $this->request('POST', '/api/v1/calls/' . $id . '/claim');
		} catch (TaskpathException $e) {
			if ($e->status === 409 || $e->status === 404) {
				return null;
			}
			throw $e;
		}
	}

	/** Done, with what the app wrote (the row); busy (the file is open, try later); or refused, in words. */
	public function reportCall(int $id, array $result): array {
		return $this->request('POST', '/api/v1/calls/' . $id . '/result', ['json' => $result]);
	}

	/** What each job here needs picked on the Taskpath page, and what is picked now. */
	public function callFiles(): array {
		return $this->request('GET', '/api/v1/calls/files')['files'] ?? [];
	}

	/** A person picked the file a job writes to: its id, its name and its path. */
	public function pickCallFile(int $job, string $service, array $file): array {
		return $this->request('PATCH', '/api/v1/calls/files', ['json' => ['job' => $job, 'service' => $service, 'file' => $file]]);
	}

	/** Who is calling, on every request: which app and its version. */
	public function userAgent(): string {
		return 'Taskpath-Nextcloud/' . $this->apps->getAppVersion(Application::APP_ID);
	}

	/** `$url` replaces server URL + path, for a route Taskpath named itself (read_url). */
	private function request(string $method, string $path, array $options = [], bool $auth = true, int $timeout = 20, array $headers = [], ?string $url = null): array {
		$headers = array_merge($headers, ['Accept' => 'application/json', 'User-Agent' => $this->userAgent()]);
		if ($auth) {
			$token = $this->connection->token();
			if ($token === null) {
				throw new TaskpathException('Not connected to Taskpath', 401);
			}
			$headers['Authorization'] = 'Bearer ' . $token;
		}
		$options = array_merge($options, ['headers' => $headers, 'timeout' => $timeout, 'http_errors' => false]);
		$client = $this->clients->newClient();
		$url ??= $this->connection->serverUrl() . $path;
		$response = match ($method) {
			'GET' => $client->get($url, $options),
			'POST' => $client->post($url, $options),
			'PUT' => $client->put($url, $options),
			'PATCH' => $client->patch($url, $options),
			'DELETE' => $client->delete($url, $options),
		};
		$status = $response->getStatusCode();
		$body = (string)$response->getBody();
		if ($status === 401 && $auth) {
			// Disconnected (or replaced) on Taskpath's side: the token is gone for good,
			// so the page offers to connect again instead of failing on every call.
			$this->connection->forget();
			throw new TaskpathException('Disconnected from Taskpath; connect again', 401);
		}
		if ($status >= 400) {
			$answer = json_decode($body, true);
			$error = is_array($answer) ? ($answer['error'] ?? null) : null;
			$problems = is_array($answer) && is_array($answer['problems'] ?? null) ? $answer['problems'] : [];
			throw new TaskpathException(is_string($error) ? $error : 'Taskpath answered ' . $status, $status, self::retryAfter($response), $problems,
				is_array($answer) ? $answer : []);
		}
		return $body === '' ? [] : (json_decode($body, true) ?? []);
	}

	/** Retry-After in seconds, given as seconds or as an HTTP date; null if absent. */
	public static function retryAfter(IResponse $response): ?int {
		$value = trim($response->getHeader('Retry-After'));
		if ($value === '') {
			return null;
		}
		if (ctype_digit($value)) {
			return (int)$value;
		}
		$at = strtotime($value);
		return $at === false ? null : max(0, $at - time());
	}
}
