<?php

declare(strict_types=1);

namespace OCA\Taskpath\Service;

/**
 * The file is open for editing, or changed while the app was writing: nothing
 * was written, and Taskpath hands the write over again later (0074 §2).
 */
class Busy extends \RuntimeException {
}
