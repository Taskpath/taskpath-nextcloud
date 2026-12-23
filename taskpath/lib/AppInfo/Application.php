<?php

declare(strict_types=1);

namespace OCA\Taskpath\AppInfo;

use OCA\Files\Event\LoadSidebar;
use OCA\Taskpath\Listener\FileArrivedListener;
use OCA\Taskpath\Listener\LoadSidebarListener;
use OCA\Taskpath\Notification\Notifier;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Files\Events\Node\NodeCreatedEvent;
use OCP\Files\Events\Node\NodeRenamedEvent;

class Application extends App implements IBootstrap {
	public const APP_ID = 'taskpath';

	public function __construct() {
		parent::__construct(self::APP_ID);
	}

	#[\Override]
	public function register(IRegistrationContext $context): void {
		// A file uploaded into, or moved into, the intake folder.
		$context->registerEventListener(NodeCreatedEvent::class, FileArrivedListener::class);
		$context->registerEventListener(NodeRenamedEvent::class, FileArrivedListener::class);
		$context->registerEventListener(LoadSidebar::class, LoadSidebarListener::class);
		$context->registerNotifierService(Notifier::class);
		// PROBE for design 0083: which user events fire, with what payload.
		foreach ([
			\OCP\User\Events\UserChangedEvent::class,
			\OCP\User\Events\BeforeUserDeletedEvent::class,
			\OCP\User\Events\UserDeletedEvent::class,
			\OCP\User\Events\UserLoggedOutEvent::class,
			\OCP\User\Events\BeforeUserLoggedOutEvent::class,
			\OCP\Group\Events\BeforeUserRemovedEvent::class,
			\OCP\Group\Events\UserRemovedEvent::class,
			\OCP\Group\Events\UserAddedEvent::class,
			\OCP\Group\Events\BeforeGroupDeletedEvent::class,
			\OCP\Group\Events\GroupDeletedEvent::class,
			\OCP\Group\Events\SubAdminRemovedEvent::class,
			\OCP\App\Events\AppEnableEvent::class,
			\OCP\App\Events\AppDisableEvent::class,
		] as $event) {
			$context->registerEventListener($event, \OCA\Taskpath\Probe\UserEventsListener::class);
		}
	}

	#[\Override]
	public function boot(IBootContext $context): void {
	}
}
