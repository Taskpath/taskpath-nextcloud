<?php

declare(strict_types=1);

namespace OCA\Taskpath\Tests\Unit\Service;

use OCA\Taskpath\Service\Connection;
use OCA\Taskpath\Service\FilingAccount;
use OCA\Taskpath\Service\Pace;
use OCA\Taskpath\Service\Sender;
use OCA\Taskpath\Service\TaskpathClient;
use OCA\Taskpath\Service\TaskpathException;
use OCA\Taskpath\Service\Uploader;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The background job's sending (0052 §1): the intake folder is the queue, one
 * document at a time, oldest first. A "later" for one document sends it to the
 * back; "later" twice in a row, or Taskpath unreachable, stops the run until
 * the pace allows the next.
 */
class SenderTest extends TestCase {
	use AppConfigStub;

	private Pace $pace;
	private TaskpathClient&MockObject $client;
	private Uploader&MockObject $uploader;
	private ILockingProvider&MockObject $locks;
	/** @var list<File> */
	private array $files = [];
	/** @var list<array> */
	private array $filings = [];
	/** @var list<int> */
	private array $sent = [];
	private bool $unreachable = false;
	private bool $accountCanAct = true;
	private bool $usedUp = false;
	private ?array $remembered = null;

	protected function setUp(): void {
		$this->pace = new Pace($this->appConfig($this), fn (int $min, int $max): int => 0);
		$this->client = $this->createMock(TaskpathClient::class);
		$this->client->method('recentFilings')->willReturnCallback(function () {
			if ($this->unreachable) {
				throw new \RuntimeException('cURL error 7: Failed to connect');
			}
			return $this->filings;
		});
		$this->uploader = $this->createMock(Uploader::class);
		$this->locks = $this->createMock(ILockingProvider::class);
	}

	private function sender(): Sender {
		$connection = $this->createMock(Connection::class);
		$connection->method('isReady')->willReturn(true);
		$connection->method('filingAccount')->willReturn('owner');
		$connection->method('intakeId')->willReturn(10);
		$connection->method('allowanceReached')->willReturnCallback(fn (): bool => $this->usedUp);
		$connection->method('rememberAllowance')->willReturnCallback(function (array $a): void {
			$this->remembered = $a;
		});
		$intake = $this->createMock(Folder::class);
		$intake->method('getDirectoryListing')->willReturnCallback(fn () => $this->files);
		$home = $this->createMock(Folder::class);
		$home->method('getById')->with(10)->willReturn([$intake]);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->with('owner')->willReturn($home);
		$account = $this->createMock(FilingAccount::class);
		$account->method('check')->willReturnCallback(fn (): bool => $this->accountCanAct);
		return new Sender($connection, $this->client, $this->uploader, $this->pace, $account, $root, $this->locks, new NullLogger());
	}

	private function file(int $id, string $name, int $mtime): File {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn($id);
		$file->method('getName')->willReturn($name);
		$file->method('getMTime')->willReturn($mtime);
		$file->method('getEtag')->willReturn('e' . $id);
		return $this->files[] = $file;
	}

	private function sends(callable ...$answers): void {
		$this->uploader->method('send')->willReturnCallback(function (int $id) use (&$answers) {
			$this->sent[] = $id;
			$answer = array_shift($answers);
			return $answer === null ? ['status' => 'proposed'] : $answer($id);
		});
	}

	public function testSendsWhatTaskpathHasNoFilingForOldestFirst(): void {
		$this->file(3, 'new.pdf', 300);
		$this->file(1, 'old.pdf', 100);
		$this->file(2, 'proposed.pdf', 200);
		$this->file(4, '.hidden', 50);
		$this->file(5, 'upload.pdf.part', 60);
		$this->filings = [['file_id' => 2, 'status' => 'proposed']];
		$this->client->method('filingForFile')->willReturn(null);
		$this->sends();

		$this->assertSame(2, $this->sender()->run(1000));
		$this->assertSame([1, 3], $this->sent);
	}

	public function testNothingIsSentWhileTheFilingAccountCannotAct(): void {
		$this->file(1, 'waiting.pdf', 100);
		$this->client->method('filingForFile')->willReturn(null);
		$this->sends();
		$this->accountCanAct = false;

		$this->assertSame(0, $this->sender()->run(1000));
		$this->assertSame([], $this->sent, 'it waits in the intake folder');
	}

	public function testOneDocumentReadLaterDoesNotHoldUpTheOthers(): void {
		$this->file(1, 'broken.pdf', 100);
		$this->file(2, 'b.pdf', 200);
		$this->file(3, 'c.pdf', 300);
		$this->client->method('filingForFile')->willReturn(null);
		$this->sends(fn () => throw new TaskpathException('not_read_now', 503, 60));

		$this->assertSame(2, $this->sender()->run(1000));
		$this->assertSame([1, 2, 3], $this->sent);
		$this->assertSame(0, $this->pace->notBefore());
		$this->assertSame(1, $this->pace->laterCount(1));
	}

	public function testADocumentReadLaterGoesToTheBack(): void {
		$this->file(1, 'broken.pdf', 100);
		$this->file(2, 'b.pdf', 200);
		$this->client->method('filingForFile')->willReturn(null);
		$this->pace->later(1, 1000);
		$this->sends();

		$this->sender()->run(1000);
		$this->assertSame([2, 1], $this->sent);
		$this->assertSame(0, $this->pace->laterCount(1), 'answered: its own wait is over');
	}

	public function testLaterAgainAndAgainADocumentWaitsItsOwnBackOff(): void {
		$this->file(1, 'broken.pdf', 100);
		$this->file(2, 'b.pdf', 200);
		$this->client->method('filingForFile')->willReturn(null);
		for ($i = 0; $i < Pace::LATER_SKIP; $i++) {
			$this->pace->later(1, 1000);
		}
		$this->sends();

		$this->assertSame(1, $this->sender()->run(1000));
		$this->assertSame([2], $this->sent);
		$this->assertTrue($this->pace->heldBack(1, 1000));
		$this->assertFalse($this->pace->heldBack(1, 1000 + Pace::MAX_WAIT));
	}

	public function testLaterTwiceInARowWaitsForEverything(): void {
		$this->file(1, 'a.pdf', 100);
		$this->file(2, 'b.pdf', 200);
		$this->file(3, 'c.pdf', 300);
		$this->client->method('filingForFile')->willReturn(null);
		$down = fn () => throw new TaskpathException('not_read_now', 503, 60);
		$this->sends($down, $down);

		$this->assertSame(0, $this->sender()->run(1000));
		$this->assertSame([1, 2], $this->sent);
		$this->assertGreaterThanOrEqual(time() + 60, $this->pace->notBefore());
	}

	public function testNothingIsSentWhileThePlansDocumentsAreUsedUp(): void {
		$this->file(1, 'a.pdf', 100);
		$this->client->method('filingForFile')->willReturn(null);
		$this->usedUp = true;
		$this->sends();

		$this->assertSame(0, $this->sender()->run(1000));
		$this->assertSame([], $this->sent, 'nothing leaves Nextcloud; it waits in the folder');

		$this->usedUp = false;
		$this->assertSame(1, $this->sender()->run(1000), 'once the usage says there are more, it goes by itself');
	}

	public function testARefusalRemembersTheUsageAndWaitsFifteenMinutes(): void {
		$this->file(1, 'a.pdf', 100);
		$this->file(2, 'b.pdf', 200);
		$this->client->method('filingForFile')->willReturn(null);
		$this->sends(fn () => throw new TaskpathException('allowance_reached', 402, 900, [],
			['error' => 'allowance_reached', 'plan' => 'trial', 'used' => 100, 'allowance' => 100]));

		$this->assertSame(0, $this->sender()->run(1000));
		$this->assertSame([1], $this->sent, 'a refusal holds every document back');
		$this->assertSame(100, $this->remembered['allowance'] ?? null);
		$this->assertLessThan(time() + 1000, $this->pace->notBefore(), 'fifteen minutes, not a day');
	}

	public function testTaskpathUnreachableBacksOffInsteadOfFailing(): void {
		$this->file(1, 'a.pdf', 100);
		$this->unreachable = true;
		$this->sends();

		$this->assertSame(0, $this->sender()->run(1000));
		$this->assertSame([], $this->sent);
		$this->assertSame(1, $this->pace->failures());
		$this->assertGreaterThan(0, $this->pace->notBefore());
	}

	public function testAFileTaskpathCouldNotReadAtAllIsNotSentAgain(): void {
		$this->file(1, 'broken.pdf', 100);
		$this->client->method('filingForFile')->willReturn(null);
		$this->sends(fn () => ['status' => 'failed']);

		$this->assertSame(1, $this->sender()->run(1000));
		$this->filings = [['file_id' => 1, 'status' => 'failed']];
		$this->assertSame(0, $this->sender()->run(1000));
		$this->assertSame([1], $this->sent);
	}

	public function testNothingIsSentBeforeThePaceAllows(): void {
		$this->file(1, 'a.pdf', 100);
		$this->pace->failed(1000, 600);
		$this->sends();

		$this->assertSame(0, $this->sender()->run(1100));
		$this->assertSame([], $this->sent);
	}

	public function testARefusedVersionIsSkippedForGoodAndTheRestGoOn(): void {
		$this->file(1, 'huge.pdf', 100);
		$this->file(2, 'b.pdf', 200);
		$this->client->method('filingForFile')->willReturn(null);
		$this->sends(fn () => throw new TaskpathException('too_large', 413));

		$this->assertSame(1, $this->sender()->run(1000));
		$this->assertSame([1, 2], $this->sent);
		$this->assertTrue($this->pace->gaveUp(1, 'e1'));
		$this->assertSame(0, $this->pace->notBefore());
	}

	public function testAFailedReadingIsSentAgainOnce(): void {
		$this->file(1, 'a.pdf', 100);
		$this->filings = [['file_id' => 1, 'status' => 'failed']];
		$this->sends();

		$this->assertSame(1, $this->sender()->run(1000));
		$this->assertSame(0, $this->sender()->run(1000), 'only once');
	}

	public function testAFilingBackInTheIntakeIsAnotherVersionToRead(): void {
		$this->file(1, 'a.pdf', 100);
		$this->filings = [['file_id' => 1, 'status' => 'filed']];
		$this->sends();

		$this->assertSame(1, $this->sender()->run(1000));
	}

	public function testOneRunAtATime(): void {
		$this->file(1, 'a.pdf', 100);
		$this->locks->method('acquireLock')->willThrowException(new LockedException('taskpath/send-documents'));
		$this->sends();

		$this->assertSame(0, $this->sender()->run(1000));
		$this->assertSame([], $this->sent);
	}
}
