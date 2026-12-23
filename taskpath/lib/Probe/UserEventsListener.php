<?php

declare(strict_types=1);

namespace OCA\Taskpath\Probe;

use OCA\Taskpath\Service\Connection;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Http\Client\IClientService;
use OCP\IGroup;
use OCP\IUser;
use Psr\Log\LoggerInterface;

/**
 * PROBE for design 0083: log every user, group and app event that could end or change a
 * Taskpath session, with its payload, to the test receiver and the Nextcloud log.
 *
 * @template-implements IEventListener<Event>
 */
class UserEventsListener implements IEventListener {
	public function __construct(
		private IClientService $clients,
		private Connection $connection,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		$payload = ['event' => get_class($event)];
		foreach (get_class_methods($event) as $method) {
			if (!str_starts_with($method, 'get') || $method === 'getArguments' || $method === 'getSubject') {
				continue;
			}
			try {
				$ref = new \ReflectionMethod($event, $method);
				if ($ref->getNumberOfRequiredParameters() > 0) {
					continue;
				}
				$payload[$method] = $this->describe($event->$method());
			} catch (\Throwable $e) {
				$payload[$method] = 'error: ' . $e->getMessage();
			}
		}
		$payload['sapi'] = PHP_SAPI;
		$this->logger->warning('taskpath probe 0083 event', ['payload' => $payload]);
		try {
			$this->clients->newClient()->post($this->connection->serverUrl() . '/api/v1/probe/events', [
				'json' => $payload,
				'timeout' => 5,
			]);
		} catch (\Throwable $e) {
			$this->logger->warning('taskpath probe 0083 could not report event', ['exception' => $e]);
		}
	}

	private function describe(mixed $value): mixed {
		if ($value instanceof IUser) {
			return ['uid' => $value->getUID(), 'enabled' => $value->isEnabled(), 'display_name' => $value->getDisplayName()];
		}
		if ($value instanceof IGroup) {
			return ['gid' => $value->getGID()];
		}
		if (is_object($value)) {
			return get_class($value);
		}
		return $value;
	}
}
