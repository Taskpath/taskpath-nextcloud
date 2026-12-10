<?php

declare(strict_types=1);

namespace OCA\Taskpath\Tests\Unit\Service;

use OCA\Taskpath\Service\Filer;
use PHPUnit\Framework\TestCase;

/**
 * Approving a proposal as it is only makes the folders Taskpath announced as new:
 * a folder renamed or deleted while the document waited isn't made again (F-011).
 */
class FilerUnannouncedTest extends TestCase {
	public function testNothingMissingIsFine(): void {
		$this->assertNull(Filer::unannounced('Suppliers/Shannon Copper/2026', [], []));
	}

	public function testAnnouncedNewYearIsFine(): void {
		$this->assertNull(Filer::unannounced('Suppliers/Corrib Timber/2027', ['2027'], ['Suppliers/Corrib Timber/2027']));
	}

	public function testAnnouncedTreeIsFine(): void {
		$this->assertNull(Filer::unannounced('/Invoices/2026/Shannon Copper/', ['2026', 'Shannon Copper'],
			['Invoices/2026', '/Invoices/2026/Shannon Copper']));
	}

	public function testRenamedSupplierFolderIsNamed(): void {
		$this->assertSame('Suppliers/Atlantic Fixings',
			Filer::unannounced('Suppliers/Atlantic Fixings/2026', ['Atlantic Fixings', '2026'], []));
	}

	public function testOnlyTheDeepestAnnouncedIsNotEnough(): void {
		// The year was announced as new, but the supplier folder above it was deleted since.
		$this->assertSame('Suppliers/Western Electrical',
			Filer::unannounced('Suppliers/Western Electrical/2027', ['Western Electrical', '2027'],
				['Suppliers/Western Electrical/2027']));
	}

	public function testFilingByItselfAnnouncesNothing(): void {
		$this->assertSame('Finance/2026/11', Filer::unannounced('Finance/2026/11', ['11'], []));
	}
}
