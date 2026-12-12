<?php

declare(strict_types=1);

namespace OCA\Taskpath\Tests\Unit\Controller;

use OCA\Taskpath\Controller\SendController;
use OCA\Taskpath\Service\Access;
use OCA\Taskpath\Service\Sender;
use OCP\AppFramework\Http;
use OCP\Files\Folder;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * Sending right after a drop: only for someone the intake folder is shared
 * with, and only a short run, so the background job stays the one that
 * makes sure everything is read.
 */
class SendControllerTest extends TestCase {
	private function controller(?Folder $intake, Sender $sender): SendController {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('carol');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$access = $this->createMock(Access::class);
		$access->method('intakeFor')->with('carol')->willReturn($intake);
		return new SendController($this->createMock(IRequest::class), $sender, $access, $session);
	}

	public function testSendsWhatIsWaitingForSomeoneWithTheIntakeFolder(): void {
		$sender = $this->createMock(Sender::class);
		$sender->expects($this->once())->method('run')->with(null, Sender::NOW_SECONDS)->willReturn(1);

		$response = $this->controller($this->createMock(Folder::class), $sender)->now();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['sent' => 1], $response->getData());
	}

	public function testRefusesSomeoneWithoutTheIntakeFolder(): void {
		$sender = $this->createMock(Sender::class);
		$sender->expects($this->never())->method('run');

		$response = $this->controller(null, $sender)->now();

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	public function testARunAfterADropIsShorterThanTheBackgroundJobs(): void {
		$this->assertLessThan(Sender::RUN_SECONDS, Sender::NOW_SECONDS);
	}
}
