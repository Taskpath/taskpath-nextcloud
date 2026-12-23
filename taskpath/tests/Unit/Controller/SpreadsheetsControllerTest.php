<?php

declare(strict_types=1);

namespace OCA\Taskpath\Tests\Unit\Controller;

use OCA\Taskpath\Controller\SpreadsheetsController;
use OCA\Taskpath\Service\Access;
use OCA\Taskpath\Service\Connection;
use OCA\Taskpath\Service\FilingAccount;
use OCA\Taskpath\Service\Refused;
use OCA\Taskpath\Service\SpreadsheetWriter;
use OCA\Taskpath\Service\TaskpathClient;
use OCA\Taskpath\Tests\Unit\Service\AppConfigStub;
use OCP\AppFramework\Http;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Security\ICrypto;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Picking the spreadsheet a job adds rows to, on the Taskpath page (0074
 * question 4): only the people who manage the folder, only a spreadsheet they
 * may change, and the app keeps the file so it writes into no other.
 */
class SpreadsheetsControllerTest extends TestCase {
	use AppConfigStub;

	private Connection $connection;
	private TaskpathClient&MockObject $client;
	private SpreadsheetWriter&MockObject $writer;
	private bool $manages = true;
	/** @var list<\OCP\Files\Node> */
	private array $seen = [];

	private const JOB = ['job' => 12, 'name' => 'Keep the order log in a Nextcloud spreadsheet', 'service' => 'nextcloud_files', 'setting' => 'file',
		'kind' => 'spreadsheet', 'file' => null, 'here' => false];

	protected function setUp(): void {
		$this->stored = ['token' => 'encrypted'];
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('decrypt')->willReturn('secret');
		$this->connection = new Connection($this->appConfig($this), $crypto);
		$this->client = $this->createMock(TaskpathClient::class);
		$this->writer = $this->createMock(SpreadsheetWriter::class);
	}

	private function controller(): SpreadsheetsController {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('anna');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$account = $this->createMock(FilingAccount::class);
		$account->method('mayChooseArchive')->willReturnCallback(fn (): bool => $this->manages);
		$home = $this->createMock(Folder::class);
		$home->method('getById')->willReturnCallback(fn (int $id): array => $id === 4711 ? $this->seen : []);
		$home->method('getRelativePath')->willReturn('/Orders/Order log.xlsx');
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturn($home);
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);
		return new SpreadsheetsController($this->createMock(IRequest::class), $this->connection, $this->client, $account,
			$this->createMock(Access::class), $this->writer, $root, $session, $l);
	}

	private function file(string $name, bool $updatable = true): File {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(4711);
		$file->method('getName')->willReturn($name);
		$file->method('getPath')->willReturn('/anna/files/Orders/' . $name);
		$file->method('isReadable')->willReturn(true);
		$file->method('isUpdateable')->willReturn($updatable);
		return $file;
	}

	public function testListsTheJobsThatAddRowsToASpreadsheet(): void {
		$this->client->method('callFiles')->willReturn([self::JOB, ['job' => 13, 'kind' => 'folder', 'service' => 'x']]);

		$response = $this->controller()->list();

		$this->assertSame(['jobs' => [['job' => 12, 'name' => self::JOB['name'], 'service' => 'nextcloud_files', 'file' => null, 'here' => false]],
			'may_pick' => true], $response->getData());
	}

	public function testAPickedSpreadsheetGoesToTaskpathAndIsKeptHere(): void {
		$this->seen = [$this->file('Order log.xlsx')];
		$this->client->expects($this->once())->method('pickCallFile')
			->with(12, 'nextcloud_files', ['id' => '4711', 'name' => 'Order log.xlsx', 'path' => '/Orders/Order log.xlsx']);
		$this->client->method('callFiles')->willReturn([array_merge(self::JOB, ['file' => ['id' => '4711', 'name' => 'Order log.xlsx', 'path' => '/Orders/Order log.xlsx'], 'here' => true])]);

		$response = $this->controller()->pick(12, 'nextcloud_files', 4711);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['name' => 'Order log.xlsx', 'path' => '/Orders/Order log.xlsx'], $response->getData()['jobs'][0]['file']);
		$this->assertTrue($this->connection->isPickedFile(4711));
	}

	public function testOnlyThePeopleWhoManageTheFolderPick(): void {
		$this->manages = false;
		$this->seen = [$this->file('Order log.xlsx')];
		$this->client->expects($this->never())->method('pickCallFile');

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller()->pick(12, 'nextcloud_files', 4711)->getStatus());
		$this->assertFalse($this->connection->isPickedFile(4711));
	}

	public function testOnlyASpreadsheetTheyMayChange(): void {
		$this->client->expects($this->never())->method('pickCallFile');
		foreach ([[$this->file('Order log.xlsx', false)], [$this->file('notes.txt')], []] as $seen) {
			$this->seen = $seen;
			$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller()->pick(12, 'nextcloud_files', 4711)->getStatus());
		}
		$this->assertFalse($this->connection->isPickedFile(4711));
	}

	public function testAWorkbookItCantKeepIsRefusedWhenPicked(): void {
		$this->client->expects($this->never())->method('pickCallFile');
		$this->writer->method('check')->willThrowException(new Refused('pivot tables'));
		foreach (['Order log.xlsm', 'Order log.xlsx'] as $name) {
			$this->seen = [$this->file($name)];
			$response = $this->controller()->pick(12, 'nextcloud_files', 4711);
			$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
			$this->assertSame('This file has macros, pivot tables or links to other data, which Taskpath can\'t keep when it adds a row. Pick a plain spreadsheet.',
				$response->getData()['error'], $name);
		}
		$this->assertFalse($this->connection->isPickedFile(4711));
	}
}
