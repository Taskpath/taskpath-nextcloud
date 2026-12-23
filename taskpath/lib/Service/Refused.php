<?php

declare(strict_types=1);

namespace OCA\Taskpath\Service;

/** A write the app won't carry out, with the reason in words for the card in Taskpath. */
class Refused extends \RuntimeException {
}
