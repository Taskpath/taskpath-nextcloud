<?php

declare(strict_types=1);

namespace OCA\Taskpath\Tests\Unit\Service;

use OCA\Taskpath\Service\Connection;
use OCA\Taskpath\Service\TaskpathClient;
use OCA\Taskpath\Service\TaskpathException;
use OCP\App\IAppManager;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\TestCase;

/** Reading a document in the request (0052 §1): what goes over the wire. */
class TaskpathClientTest extends TestCase {
	/** @var array{url: string, options: array} */
	private array $posted = ['url' => '', 'options' => []];

	private Connection&\PHPUnit\Framework\MockObject\MockObject $connection;

	private function client(int $status, string $body, array $responseHeaders = []): TaskpathClient {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getBody')->willReturn($body);
		$response->method('getHeader')->willReturnCallback(fn (string $key): string => $responseHeaders[$key] ?? '');
		$http = $this->createMock(IClient::class);
		$http->method('post')->willReturnCallback(function (string $url, array $options) use ($response) {
			$this->posted = ['url' => $url, 'options' => $options];
			return $response;
		});
		$http->method('get')->willReturn($response);
		$http->method('patch')->willReturnCallback(function (string $url, array $options) use ($response) {
			$this->posted = ['url' => $url, 'options' => $options];
			return $response;
		});
		$clients = $this->createMock(IClientService::class);
		$clients->method('newClient')->willReturn($http);
		$connection = $this->connection = $this->createMock(Connection::class);
		$connection->method('token')->willReturn('secret');
		$connection->method('serverUrl')->willReturn('https://app.taskpath.eu');
		$connection->method('readUrl')->willReturn('https://read.app.taskpath.eu/api/v2/filings/read');
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getAppVersion')->with('taskpath')->willReturn('0.9.0');
		return new TaskpathClient($clients, $connection, $apps);
	}

	public function testSendsTheDocumentAsTheBodyWithWhatWeKnowInHeaders(): void {
		$filing = $this->client(200, '{"id":5,"status":"proposed"}')
			->read('42', 'etag1', 'Intake/Factuur mei+juni.pdf', 'PDF-BYTES', 'application/pdf', ['id' => 'anna', 'name' => 'Anna de Vries']);

		$this->assertSame(['id' => 5, 'status' => 'proposed'], $filing);
		$this->assertSame('https://read.app.taskpath.eu/api/v2/filings/read', $this->posted['url'], 'where the connection says, with the same token');
		$options = $this->posted['options'];
		$this->assertSame('PDF-BYTES', $options['body']);
		$this->assertSame(120, $options['timeout']);
		$headers = $options['headers'];
		$this->assertSame('application/pdf', $headers['Content-Type']);
		$this->assertSame('42', $headers['X-Taskpath-File-Id']);
		$this->assertSame('etag1', $headers['X-Taskpath-Etag']);
		$this->assertSame('Intake%2FFactuur%20mei%2Bjuni.pdf', $headers['X-Taskpath-Path']);
		$this->assertSame('anna', $headers['X-Taskpath-Dropped-By-Id']);
		$this->assertSame('Anna%20de%20Vries', $headers['X-Taskpath-Dropped-By-Name']);
		$this->assertSame('Bearer secret', $headers['Authorization']);
		$this->assertSame('Taskpath-Nextcloud/0.9.0', $headers['User-Agent']);
	}

	public function testALaterCarriesRetryAfter(): void {
		try {
			$this->client(503, '{"error":"not_read_now"}', ['Retry-After' => '60'])->read('42', 'e', 'p.pdf', 'x', 'application/pdf');
			$this->fail('expected a TaskpathException');
		} catch (TaskpathException $e) {
			$this->assertSame(503, $e->status);
			$this->assertSame(60, $e->retryAfter);
		}
	}

	public function testARefusalWithoutAnErrorFieldStillCarriesRetryAfter(): void {
		try {
			$this->client(402, '{"reason":"allowance","resets_at":"2027-01-01T00:00:00Z"}', ['Retry-After' => '3600'])->read('42', 'e', 'p.pdf', 'x', 'application/pdf');
			$this->fail('expected a TaskpathException');
		} catch (TaskpathException $e) {
			$this->assertSame(402, $e->status);
			$this->assertSame(3600, $e->retryAfter);
		}
	}

	public function testTheConnectionTellsWhereToSendReadings(): void {
		$client = $this->client(200, '{"workspace":{"name":"Acme"},"read_url":"https://read.app.taskpath.eu/api/v2/filings/read"}');
		$this->connection->expects($this->once())->method('rememberReadUrl')->with('https://read.app.taskpath.eu/api/v2/filings/read');
		$client->connection();
	}

	public function testConnectingTellsWhereToSendReadings(): void {
		$client = $this->client(200, '{"token":"t","read_url":"https://read.app.taskpath.eu/api/v2/filings/read"}');
		$this->connection->expects($this->once())->method('rememberReadUrl')->with('https://read.app.taskpath.eu/api/v2/filings/read');
		$client->exchange('code', 'verifier');
	}

	public function testTheConnectionTellsThePlan(): void {
		$client = $this->client(200, '{"workspace":{"name":"Acme"},"plan":{"key":"starter","features":["autonomy"]}}');
		$this->connection->expects($this->once())->method('rememberPlan')->with(['key' => 'starter', 'features' => ['autonomy']]);
		$client->connection();
	}

	public function testConnectingTellsThePlan(): void {
		$client = $this->client(200, '{"token":"t","plan":{"key":"trial","features":["team_folders"]}}');
		$this->connection->expects($this->once())->method('rememberPlan')->with(['key' => 'trial', 'features' => ['team_folders']]);
		$client->exchange('code', 'verifier');
	}

	public function testAnOlderTaskpathNamesNoReadUrl(): void {
		$client = $this->client(200, '{"workspace":{"name":"Acme"}}');
		$this->connection->expects($this->once())->method('rememberReadUrl')->with(null);
		$client->connection();
	}

	public function testARuleIsSentForItsKindWithWhoChangedIt(): void {
		$this->client(200, '{"rules":[]}')->changeRule('credit note', 'Bills/{year}', '{date} {party}', ['id' => 'sarah', 'name' => 'Sarah']);

		$this->assertSame('https://app.taskpath.eu/api/v1/filing_profile/rules/credit%20note', $this->posted['url']);
		$this->assertSame(['folder' => 'Bills/{year}', 'name' => '{date} {party}', 'user' => ['id' => 'sarah', 'name' => 'Sarah']],
			$this->posted['options']['json']);
	}

	public function testUndoSaysWhereTheDocumentIsNow(): void {
		$this->client(200, '{"id":7}')->undo(7, ['id' => 'anna', 'name' => 'Anna'], '/To file/invoice (2).pdf');
		$this->assertSame('https://app.taskpath.eu/api/v1/filings/7/undo', $this->posted['url']);
		$this->assertSame(['user' => ['id' => 'anna', 'name' => 'Anna'], 'path' => '/To file/invoice (2).pdf'], $this->posted['options']['json']);

		$this->client(200, '{"id":7}')->undo(7, ['id' => 'anna', 'name' => 'Anna'], 'invoice.pdf');
		$this->assertSame(['user' => ['id' => 'anna', 'name' => 'Anna']], $this->posted['options']['json'], 'a bare name is no path');
	}

	public function testARefusedRuleCarriesWhatWasWrongPerField(): void {
		try {
			$this->client(422, '{"error":"invalid_rule","problems":{"folder":["must be inside the archive"]}}')
				->changeRule('invoice', '../x', '{date}', ['id' => 'sarah', 'name' => 'Sarah']);
			$this->fail('expected a TaskpathException');
		} catch (TaskpathException $e) {
			$this->assertSame(422, $e->status);
			$this->assertSame('invalid_rule', $e->getMessage());
			$this->assertSame(['folder' => ['must be inside the archive']], $e->problems);
		}
	}

	public function testAWriteIsClaimedThenReportedWithItsRow(): void {
		$client = $this->client(200, '{"id":7,"operation":"add_row"}');
		$this->assertSame(['id' => 7, 'operation' => 'add_row'], $client->claimCall(7));
		$this->assertSame('https://app.taskpath.eu/api/v1/calls/7/claim', $this->posted['url']);

		$client->reportCall(7, ['ok' => true, 'report' => ['row' => 3]]);
		$this->assertSame('https://app.taskpath.eu/api/v1/calls/7/result', $this->posted['url']);
		$this->assertSame(['ok' => true, 'report' => ['row' => 3]], $this->posted['options']['json']);
	}

	public function testAWriteThatIsntThisAppsToClaimNowIsNull(): void {
		$this->assertNull($this->client(409, '{"error":"not_claimable","state":"executing"}')->claimCall(7));
		$this->assertNull($this->client(404, '{"error":"not_found"}')->claimCall(7));
	}

	public function testAPickedSpreadsheetIsSentWithItsJobAndService(): void {
		$this->client(200, '{"job":12,"here":true}')->pickCallFile(12, 'nextcloud_files', ['id' => '4711', 'name' => 'Order log.xlsx', 'path' => '/Orders/Order log.xlsx']);
		$this->assertSame('https://app.taskpath.eu/api/v1/calls/files', $this->posted['url']);
		$this->assertSame(['job' => 12, 'service' => 'nextcloud_files', 'file' => ['id' => '4711', 'name' => 'Order log.xlsx', 'path' => '/Orders/Order log.xlsx']],
			$this->posted['options']['json']);
	}
}
