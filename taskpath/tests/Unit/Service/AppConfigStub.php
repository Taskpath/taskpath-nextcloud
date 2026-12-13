<?php

declare(strict_types=1);

namespace OCA\Taskpath\Tests\Unit\Service;

use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/** An IAppConfig mock that keeps values in an array. */
trait AppConfigStub {
	/** @var array<string, mixed> */
	private array $stored = [];

	private function appConfig(TestCase $test): IAppConfig {
		$config = $test->getMockBuilder(IAppConfig::class)->getMock();
		$config->method('getValueString')->willReturnCallback(fn (string $app, string $key, string $default = ''): string => (string)($this->stored[$key] ?? $default));
		$config->method('getValueInt')->willReturnCallback(fn (string $app, string $key, int $default = 0): int => (int)($this->stored[$key] ?? $default));
		$config->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value): bool {
			$this->stored[$key] = $value;
			return true;
		});
		$config->method('setValueInt')->willReturnCallback(function (string $app, string $key, int $value): bool {
			$this->stored[$key] = $value;
			return true;
		});
		$config->method('deleteKey')->willReturnCallback(function (string $app, string $key): void {
			unset($this->stored[$key]);
		});
		return $config;
	}
}
