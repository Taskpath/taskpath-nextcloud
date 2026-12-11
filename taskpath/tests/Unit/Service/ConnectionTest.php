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

	public function testReadsGoWhereTaskpathSaysOverHttps(): void {
		$this->connection->rememberReadUrl('https://read.app.taskpath.eu/api/v2/filings/read');
		$this->assertSame('https://read.app.taskpath.eu/api/v2/filings/read', $this->connection->readUrl());
	}

	public function testWithoutAReadUrlReadsGoToTaskpathsOwnV2Route(): void {
		$this->connection->rememberReadUrl('https://read.app.taskpath.eu/api/v2/filings/read');
		$this->connection->rememberReadUrl(null);
		$this->assertSame('https://app.taskpath.eu/api/v2/filings/read', $this->connection->readUrl());
	}

	public function testAPlainHttpReadUrlIsRefusedWhenTaskpathIsHttps(): void {
		$this->connection->rememberReadUrl('http://read.app.taskpath.eu/api/v2/filings/read');
		$this->assertSame('https://app.taskpath.eu/api/v2/filings/read', $this->connection->readUrl());
		$this->connection->rememberReadUrl('read.app.taskpath.eu/api/v2/filings/read');
		$this->assertSame('https://app.taskpath.eu/api/v2/filings/read', $this->connection->readUrl());
	}

	public function testPlainHttpIsFineWhenTaskpathItselfIsHttp(): void {
		$this->stored['server_url'] = 'http://host.docker.internal:3002';
		$this->connection->rememberReadUrl('http://host.docker.internal:3003/api/v2/filings/read');
		$this->assertSame('http://host.docker.internal:3003/api/v2/filings/read', $this->connection->readUrl());
	}

	public function testDisconnectingForgetsTheReadUrl(): void {
		$this->connection->rememberReadUrl('https://read.app.taskpath.eu/api/v2/filings/read');
		$this->connection->forget();
		$this->assertSame('https://app.taskpath.eu/api/v2/filings/read', $this->connection->readUrl());
	}

	public function testWithoutAPlanFromTaskpathNothingIsHeldBack(): void {
		$this->assertTrue($this->connection->planAllows('team_folders'));
		$this->connection->rememberPlan(null);
		$this->assertTrue($this->connection->planAllows('team_folders'));
	}

	public function testTeamFoldersFollowThePlanTaskpathTold(): void {
		$this->connection->rememberPlan(['name' => 'Starter', 'features' => ['autonomy'], 'upgrade_url' => 'https://partner.example/upgrade']);
		$this->assertFalse($this->connection->planAllows('team_folders'));
		$this->assertSame('https://partner.example/upgrade', $this->connection->upgradeUrl());

		$this->connection->rememberPlan(['name' => 'Business', 'features' => ['autonomy', 'team_folders'], 'upgrade_url' => 'https://taskpath.eu/pricing']);
		$this->assertTrue($this->connection->planAllows('team_folders'));
	}

	public function testAnUpgradeLinkThatIsntHttpsIsNotShown(): void {
		$this->connection->rememberPlan(['features' => [], 'upgrade_url' => 'javascript:alert(1)']);
		$this->assertSame('https://taskpath.eu/pricing', $this->connection->upgradeUrl());
	}

	public function testDisconnectingForgetsThePlan(): void {
		$this->connection->rememberPlan(['features' => []]);
		$this->connection->forget();
		$this->assertTrue($this->connection->planAllows('team_folders'));
	}

	public function testARefusedSetupPutsTheEarlierFoldersBack(): void {
		$this->connection->restoreFolders(null, null, '', '');
		$this->assertArrayNotHasKey('archive_path', $this->stored);
	}
	public function testTheAllowanceIsUsedUpUntilItResetsOrIsRaised(): void {
		$this->assertFalse($this->connection->allowanceReached(), 'nothing reported yet');
		$this->connection->rememberAllowance(['plan' => 'trial', 'used' => 100, 'allowance' => 100, 'resets_at' => null, 'upgrade_url' => 'https://taskpath.eu/pricing', 'other' => 'x']);
		$this->assertTrue($this->connection->allowanceReached());
		$this->assertArrayNotHasKey('other', $this->connection->allowance());

		$this->connection->rememberAllowance(['plan' => 'business', 'used' => 100, 'allowance' => null]);
		$this->assertFalse($this->connection->allowanceReached(), 'no limit after the upgrade');

		$this->connection->rememberAllowance(['plan' => 'starter', 'used' => 150, 'allowance' => 150, 'resets_at' => '2026-12-01T00:00:00Z']);
		$this->assertTrue($this->connection->allowanceReached(strtotime('2026-11-30T12:00:00Z')));
		$this->assertFalse($this->connection->allowanceReached(strtotime('2026-12-01T00:00:01Z')), 'the month reset');
	}
}
