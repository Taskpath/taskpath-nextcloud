<?php

declare(strict_types=1);

namespace OCA\Taskpath\Tests\Unit\Service;

use OCA\Taskpath\Service\Pace;
use PHPUnit\Framework\TestCase;

/**
 * Sending again after Taskpath couldn't read (0052 §1): what Taskpath asked
 * for, else 30 s doubling up to an hour, with jitter; reset by a success.
 */
class PaceTest extends TestCase {
	use AppConfigStub;

	private function pace(?\Closure $random = null): Pace {
		return new Pace($this->appConfig($this), $random ?? fn (int $min, int $max): int => 0);
	}

	public function testBacksOffExponentiallyUpToAnHour(): void {
		$pace = $this->pace();
		$waits = [];
		for ($i = 0; $i < 9; $i++) {
			$waits[] = $pace->failed(1000, null);
		}
		$this->assertSame([30, 60, 120, 240, 480, 960, 1920, 3600, 3600], $waits);
		$this->assertSame(1000 + 3600, $pace->notBefore());
	}

	public function testHonoursRetryAfterNeverLess(): void {
		$pace = $this->pace(fn (int $min, int $max): int => $max);
		$this->assertSame(66, $pace->failed(1000, 60), 'Retry-After plus at most a tenth of jitter');
		$this->assertSame(1066, $pace->notBefore());
	}

	public function testJitterStaysWithinHalfTheWaitAndTheHour(): void {
		$pace = $this->pace(fn (int $min, int $max): int => $max);
		$this->assertSame(45, $pace->failed(0, null));
		for ($i = 0; $i < 10; $i++) {
			$wait = $pace->failed(0, null);
		}
		$this->assertSame(3600, $wait);
	}

	public function testASuccessResetsThePace(): void {
		$pace = $this->pace();
		$pace->failed(1000, null);
		$pace->failed(1000, null);
		$pace->succeeded();
		$this->assertSame(0, $pace->notBefore());
		$this->assertSame(30, $pace->failed(2000, null));
	}

	public function testTheOldRouteIsUsedForADayAfterA404(): void {
		$pace = $this->pace();
		$this->assertFalse($pace->onV1(1000));
		$pace->useV1(1000);
		$this->assertTrue($pace->onV1(1000 + 86399));
		$this->assertFalse($pace->onV1(1000 + 86400));
	}

	public function testRemembersRefusedVersionsAndRetries(): void {
		$pace = $this->pace();
		$pace->giveUp(7, 'abc');
		$this->assertTrue($pace->gaveUp(7, 'abc'));
		$this->assertFalse($pace->gaveUp(7, 'def'), 'a new version may be sent');
		$this->assertFalse($pace->retried(7));
		$pace->markRetried(7);
		$this->assertTrue($pace->retried(7));
	}

	public function testAsksWhereToSendReadingsOnceADay(): void {
		$pace = $this->pace();
		$this->assertTrue($pace->connectionCheckDue(1000));
		$pace->connectionChecked(1000);
		$this->assertFalse($pace->connectionCheckDue(1000 + 86399));
		$this->assertTrue($pace->connectionCheckDue(1000 + 86400));
	}
	public function testARefusalIsRememberedUntilADocumentIsReadAgain(): void {
		$pace = $this->pace();
		$this->assertNull($pace->refusal());
		$pace->refused('allowance_reached');
		$this->assertSame('allowance_reached', $pace->refusal());
		$pace->refused('');
		$this->assertSame('allowance_reached', $pace->refusal(), 'an empty reason still means refused');
		$pace->succeeded();
		$this->assertNull($pace->refusal(), 'read again: the plan allows documents again');
	}
}
