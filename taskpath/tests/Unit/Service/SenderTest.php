<?php

declare(strict_types=1);

namespace OCA\Taskpath\Tests\Unit\Service;

use OCA\Taskpath\Service\Connection;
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
 * document at a time, oldest first, and a "later" stops the run until the
 * pace allows the next.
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

	protected function setUp(): void {
		$this->pace = new Pace($this->appConfig($this), fn (int $min, int $max): int => 0);
		$this->client = $this->createMock(TaskpathClient::class);
		$this->client->method('recentFilings')->willReturnCallback(fn () => $this->filings);
		$this->uploader = $this->createMock(Uploader::class);
		$this->locks = $this->createMock(ILockingProvider::class);
	}

	private function sender(): Sender {
		$connection = $this->createMock(Connection::class);
		$connection->method('isReady')->willReturn(true);
		$connection->method('owner')->willReturn('owner');
		$connection->method('intakeId')->willReturn(10);
		$intake = $this->createMock(Folder::class);
		$intake->method('getDirectoryListing')->willReturnCallback(fn () => $this->files);
		$home = $this->createMock(Folder::class);
		$home->method('getById')->with(10)->willReturn([$intake]);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->with('owner')->willReturn($home);
		return new Sender($connection, $this->client, $this->uploader, $this->pace, $root, $this->locks, new NullLogger());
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

	public function testALaterStopsTheRunAndSetsThePace(): void {
		$this->file(1, 'a.pdf', 100);
		$this->file(2, 'b.pdf', 200);
		$this->client->method('filingForFile')->willReturn(null);
		$this->sends(fn () => throw new TaskpathException('not_read_now', 503, 60));

		$this->assertSame(0, $this->sender()->run(1000));
		$this->assertSame([1], $this->sent, 'one at a time: the next waits for the pace');
		$this->assertGreaterThanOrEqual(time() + 60, $this->pace->notBefore());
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
