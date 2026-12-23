<?php

declare(strict_types=1);

namespace OCA\Taskpath\Tests\Unit\Service;

use OCA\Taskpath\Service\Busy;
use OCA\Taskpath\Service\Calls;
use OCA\Taskpath\Service\Connection;
use OCA\Taskpath\Service\Refused;
use OCA\Taskpath\Service\Rows;
use OCA\Taskpath\Service\SpreadsheetWriter;
use OCA\Taskpath\Service\TaskpathClient;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Security\ICrypto;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The writes Taskpath hands over (0074): claimed, carried out as the person it
 * names through their own view of the picked file, and reported as done with
 * the row, busy, or refused in words.
 */
class CallsTest extends TestCase {
	use AppConfigStub;

	private const FILE = 4711;
	private const VALUES = ['date' => '21 December 2026', 'customer' => 'Studio Hout', 'from' => 'inkoop@studiohout.example'];

	private Connection $connection;
	private TaskpathClient&MockObject $client;
	private SpreadsheetWriter&MockObject $writer;
	private IUserSession&MockObject $session;
	/** @var array<string, IUser> by address */
	private array $people = [];
	/** @var array<string, list<\OCP\Files\Node>> what each person sees for the file */
	private array $views = [];
	/** @var list<array{0: int, 1: array}> */
	private array $reports = [];
	/** @var list<?IUser> who was the active user, in order */
	private array $actingAs = [];
	private Calls $calls;

	protected function setUp(): void {
		$this->stored = ['token' => 'encrypted'];
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('decrypt')->willReturn('secret');
		$this->connection = new Connection($this->appConfig($this), $crypto);
		$this->connection->rememberPickedFile('12', 'nextcloud_files', self::FILE);

		$this->client = $this->createMock(TaskpathClient::class);
		$this->client->method('claimCall')->willReturnCallback(fn (int $id): ?array => $this->waiting[$id] ?? null);
		$this->client->method('waitingCalls')->willReturnCallback(fn (): array => array_values($this->waiting));
		$this->client->method('reportCall')->willReturnCallback(function (int $id, array $result): array {
			$this->reports[] = [$id, $result];
			return [];
		});
		$this->writer = $this->createMock(SpreadsheetWriter::class);

		$users = $this->createMock(IUserManager::class);
		$users->method('getByEmail')->willReturnCallback(fn (string $email): array => array_values(array_filter($this->people,
			fn (IUser $user, string $key): bool => explode('#', $key)[0] === $email, ARRAY_FILTER_USE_BOTH)));
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturnCallback(function (string $uid): Folder {
			$folder = $this->createMock(Folder::class);
			$folder->method('getById')->willReturnCallback(fn (int $id): array => $id === self::FILE ? ($this->views[$uid] ?? []) : []);
			return $folder;
		});
		$this->session = $this->createMock(IUserSession::class);
		$this->session->method('getUser')->willReturn(null);
		$this->session->method('setVolatileActiveUser')->willReturnCallback(function (?IUser $user): void {
			$this->actingAs[] = $user;
		});
		$this->calls = new Calls($this->connection, $this->client, $this->writer, $root, $users, $this->session,
			$this->createMock(LoggerInterface::class));

		$this->person('anna', 'Anna de Vries', 'anna@example.org');
		$this->views['anna'] = [$this->sheetFile(true)];
	}

	/** @var array<int, array> */
	private array $waiting = [];

	private function person(string $uid, string $name, string $email, bool $enabled = true, string $key = ''): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$user->method('getDisplayName')->willReturn($name);
		$user->method('isEnabled')->willReturn($enabled);
		return $this->people[$email . $key] = $user;
	}

	private function sheetFile(bool $updatable): File {
		$file = $this->createMock(File::class);
		$file->method('isReadable')->willReturn(true);
		$file->method('isUpdateable')->willReturn($updatable);
		$file->method('getName')->willReturn('Order log.xlsx');
		return $file;
	}

	private function call(array $extra = []): array {
		return $this->waiting[7] = array_merge(['id' => 7, 'state' => 'approved', 'service' => 'nextcloud_files', 'operation' => 'add_row',
			'file' => ['id' => (string)self::FILE, 'name' => 'Order log.xlsx', 'path' => '/Orders/Order log.xlsx'],
			'values' => self::VALUES, 'act_as' => ['name' => 'Anna de Vries', 'email' => 'anna@example.org'], 'by_itself' => false], $extra);
	}

	/** The writer adds or clears on a real sheet; what it was asked is kept. */
	private function sheet(): \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet {
		$sheet = (new Spreadsheet())->getActiveSheet();
		$sheet->fromArray([['Date', 'Customer', 'From'], ['20 December 2026', 'Lamp & Co', 'buy@lamp.example']]);
		$this->writer->method('change')->willReturnCallback(fn (File $file, callable $change, callable $again) => $change(new Rows($sheet)));
		return $sheet;
	}

	private function onlyReport(): array {
		$this->calls->run();
		$this->assertCount(1, $this->reports);
		return $this->reports[0][1];
	}

	public function testAddsTheRowAsThePersonWhoApprovedItAndReportsTheRow(): void {
		$this->call();
		$sheet = $this->sheet();

		$this->assertSame(['ok' => true, 'report' => ['row' => 3]], $this->onlyReport());
		$this->assertSame('Studio Hout', $sheet->getCell('B3')->getValue());
		$this->assertSame([$this->people['anna@example.org'], null], $this->actingAs, 'as Anna, then back to whoever it was');
	}

	public function testUndoClearsTheRowItAdded(): void {
		$sheet = $this->sheet();
		$sheet->fromArray([array_values(self::VALUES)], null, 'A3');
		$this->call(['operation' => 'clear_added_row', 'values' => null, 'kept' => ['row' => 3], 'wrote' => self::VALUES, 'undoes' => 6]);

		$this->assertSame(['ok' => true], $this->onlyReport());
		$this->assertNull($sheet->getCell('B3')->getValue());
	}

	public function testTheFileOpenForEditingIsReportedBusy(): void {
		$this->call();
		$this->writer->method('change')->willThrowException(new Busy('open'));

		$this->assertSame(['ok' => false, 'busy' => true], $this->onlyReport());
	}

	public function testARefusalIsReportedInItsOwnWords(): void {
		$this->call(['values' => ['customer' => 'x', 'deliver_by' => 'soon']]);
		$this->sheet();

		$this->assertSame(['ok' => false, 'error' => 'there\'s no column named deliver_by. Add that column, then try again'], $this->onlyReport());
	}

	public function testAFileNotPickedHereIsNeverWritten(): void {
		$this->call(['file' => ['id' => '999', 'name' => 'Salaries.xlsx']]);
		$this->writer->expects($this->never())->method('change');

		$this->assertSame(['ok' => false, 'error' => 'Salaries.xlsx wasn\'t picked on the Taskpath page in Nextcloud. Pick it there again'], $this->onlyReport());
	}

	public function testSomeoneWhoMayOnlyOpenTheFileIsRefused(): void {
		$this->call();
		$this->views['anna'] = [$this->sheetFile(false)];
		$this->writer->expects($this->never())->method('change');

		$this->assertSame(['ok' => false, 'error' => 'Anna de Vries may open Order log.xlsx but not change it'], $this->onlyReport());
	}

	public function testSomeoneWhoCantSeeTheFileIsRefused(): void {
		$this->call();
		$this->views['anna'] = [];

		$this->assertSame(['ok' => false, 'error' => 'Anna de Vries can\'t open Order log.xlsx in Nextcloud'], $this->onlyReport());
	}

	public function testNoNextcloudUserWithThatAddressIsRefused(): void {
		$this->call(['act_as' => ['name' => 'Bob', 'email' => 'bob@example.org']]);
		$this->writer->expects($this->never())->method('change');

		$this->assertSame(['ok' => false, 'error' => 'There\'s no one person in Nextcloud with the address bob@example.org, so the row can\'t be added as them'],
			$this->onlyReport());
		$this->assertSame([], $this->actingAs);
	}

	public function testTwoUsersWithTheAddressAreToldApartByName(): void {
		$this->person('anna2', 'Anna Jansen', 'anna@example.org', key: '#2');
		$this->views['anna2'] = [$this->sheetFile(true)];
		$this->call();
		$this->sheet();

		$this->assertTrue($this->onlyReport()['ok']);
		$this->assertSame('anna', $this->actingAs[0]?->getUID());
	}

	public function testADisabledUserIsNotWrittenAs(): void {
		$this->people = [];
		$this->person('anna', 'Anna de Vries', 'anna@example.org', enabled: false);
		$this->call();

		$this->assertFalse($this->onlyReport()['ok']);
	}

	public function testAnOperationThisAppDoesntKnowIsRefused(): void {
		$this->call(['operation' => 'delete_file']);

		$this->assertSame(['ok' => false, 'error' => 'The Taskpath app in Nextcloud can\'t do this yet. Update the app, then try again'], $this->onlyReport());
	}

	public function testAWriteAnotherRunClaimedIsLeftAlone(): void {
		$this->client = $this->createMock(TaskpathClient::class);
		$this->client->method('waitingCalls')->willReturn([['id' => 7]]);
		$this->client->method('claimCall')->willReturn(null);
		$this->client->expects($this->never())->method('reportCall');
		$calls = new Calls($this->connection, $this->client, $this->writer, $this->createMock(IRootFolder::class),
			$this->createMock(IUserManager::class), $this->session, $this->createMock(LoggerInterface::class));

		$this->assertSame(0, $calls->run());
	}

	public function testAnUnexpectedErrorIsReportedWithoutItsDetails(): void {
		$this->call();
		$this->writer->method('change')->willThrowException(new \RuntimeException('/var/www/data/anna/files/secret path'));

		$this->assertSame(['ok' => false, 'error' => 'The app couldn\'t write to the file'], $this->onlyReport());
	}

	public function testRefusedIsARefusal(): void {
		$this->call();
		$this->writer->method('change')->willThrowException(new Refused('Order log.xlsx couldn\'t be read as a spreadsheet'));

		$this->assertSame(['ok' => false, 'error' => 'Order log.xlsx couldn\'t be read as a spreadsheet'], $this->onlyReport());
	}

	public function testAWriteWithoutTheFieldsThatHaveNoValueLeavesThoseCellsEmpty(): void {
		$sheet = (new Spreadsheet())->getActiveSheet();
		$sheet->fromArray([['Date', 'Customer', 'Deliver by', 'From']]);
		$this->writer->method('change')->willReturnCallback(fn (File $file, callable $change) => $change(new Rows($sheet)));
		$this->call(['values' => ['date' => '21 December 2026', 'customer' => 'Studio Hout']]);

		$this->assertSame(['ok' => true, 'report' => ['row' => 2]], $this->onlyReport());
		$this->assertSame(['21 December 2026', 'Studio Hout', null, null], $sheet->rangeToArray('A2:D2', null, false, false)[0]);
	}
}
