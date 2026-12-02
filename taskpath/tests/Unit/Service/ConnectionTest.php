<?php

declare(strict_types=1);

namespace OCA\Taskpath\Tests\Unit\Service;

use OCA\Taskpath\Service\Connection;
use OCP\IAppConfig;
use OCP\Security\ICrypto;
use PHPUnit\Framework\TestCase;

/**
 * The address Taskpath is reached on, across the 0.8.0 upgrade: new installs
 * use the new default; connected ones keep the address they connected to
 * until they disconnect.
 */
class ConnectionTest extends TestCase {
	/** @var array<string, mixed> */
	private array $stored = [];
	private Connection $connection;

	protected function setUp(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('hasKey')->willReturnCallback(fn (string $app, string $key): bool => array_key_exists($key, $this->stored));
		$config->method('getValueString')->willReturnCallback(fn (string $app, string $key, string $default = ''): string => (string)($this->stored[$key] ?? $default));
		$config->method('getValueBool')->willReturnCallback(fn (string $app, string $key, bool $default = false): bool => (bool)($this->stored[$key] ?? $default));
		$config->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value): bool {
			$this->stored[$key] = $value;
			return true;
		});
		$config->method('setValueBool')->willReturnCallback(function (string $app, string $key, bool $value): bool {
			$this->stored[$key] = $value;
			return true;
		});
		$config->method('deleteKey')->willReturnCallback(function (string $app, string $key): void {
			unset($this->stored[$key]);
		});
		$this->connection = new Connection($config, $this->createMock(ICrypto::class));
	}

	public function testANewInstallUsesTheNewDefault(): void {
		$this->assertFalse($this->connection->keepPreviousDefault());
		$this->assertSame('https://app.taskpath.eu', $this->connection->url());
	}

	public function testAConnectedInstallKeepsItsAddressUntilItDisconnects(): void {
		$this->stored['token'] = 'encrypted';
		$this->assertTrue($this->connection->keepPreviousDefault());
		$this->assertSame('https://taskpath.eu', $this->connection->url());
		$this->assertFalse($this->connection->keepPreviousDefault(), 'once is enough');

		$this->connection->forget();
		$this->assertSame('https://app.taskpath.eu', $this->connection->url());
	}

	public function testAnAddressAnAdminChoseIsLeftAlone(): void {
		$this->stored['token'] = 'encrypted';
		$this->stored['url'] = 'https://taskpath.partner.example';
		$this->assertFalse($this->connection->keepPreviousDefault());

		$this->connection->forget();
		$this->assertSame('https://taskpath.partner.example', $this->connection->url());
	}
}
