<?php

declare(strict_types=1);

namespace OCA\Taskpath\Controller;

use OCA\Taskpath\AppInfo\Application;
use OCA\Taskpath\Service\Connection;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Util;

/**
 * PROBE for design 0083 (sign in to Taskpath through Nextcloud). Not product code.
 *
 * GET  /open          a Nextcloud page with "Open in Taskpath" buttons (three ways to open the tab)
 * POST /open          mints a ticket at the test receiver, server to server, and answers with
 *                     a page that auto-submits the ticket to the receiver's /nextcloud/sign_in
 * GET  /probe/whoami  what the app can read about the session user
 */
class ProbeController extends Controller {
	public function __construct(
		IRequest $request,
		private IUserSession $session,
		private IGroupManager $groups,
		private IAppManager $apps,
		private IConfig $config,
		private IClientService $clients,
		private Connection $connection,
		private IURLGenerator $urls,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function page(string $return_to = '/'): TemplateResponse {
		Util::addScript(Application::APP_ID, 'probe-open');
		$out = new TemplateResponse(Application::APP_ID, 'probe-page', [
			'return_to' => $return_to,
			'open_url' => $this->urls->linkToRoute('taskpath.probe.open'),
		]);
		// Variants B and C submit the form from this page, so it needs the allowance too.
		$csp = new ContentSecurityPolicy();
		$csp->addAllowedFormActionDomain($this->connection->url());
		$out->setContentSecurityPolicy($csp);
		return $out;
	}

	/** Who is signed in, read the way the real mint would read it. */
	private function claims(): array {
		$user = $this->session->getUser();
		return [
			'id' => $user->getUID(),
			'name' => $user->getDisplayName(),
			'email' => $user->getEMailAddress(),
			'enabled' => $user->isEnabled(),
			'admin' => $this->groups->isAdmin($user->getUID()),
			'app_enabled_for_user' => $this->apps->isEnabledForUser(Application::APP_ID, $user),
			'groups' => $this->groups->getUserGroupIds($user),
		];
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function whoami(): DataResponse {
		return new DataResponse([
			'instance_id' => $this->config->getSystemValueString('instanceid', ''),
			'user' => $this->claims(),
			'app_enabled_groups' => $this->config->getAppValue(Application::APP_ID, 'enabled', ''),
			'version' => $this->config->getSystemValueString('version', ''),
		]);
	}

	/**
	 * The click. CSRF is required (no #[NoCSRFRequired]); the ticket is for the session
	 * user only. Variants for the probe: rp (referrer policy of the form page), format.
	 */
	#[NoAdminRequired]
	public function open(string $return_to = '/', string $rp = 'default', string $format = 'html', int $delay = 0) {
		$claims = $this->claims();
		$body = [
			'user' => $claims,
			'instance_id' => $this->config->getSystemValueString('instanceid', ''),
			'nonce' => bin2hex(random_bytes(32)),
			'return_to' => $return_to,
			'variant' => ['rp' => $rp, 'format' => $format, 'delay' => $delay, 'nc' => $this->config->getSystemValueString('version', '')],
		];
		$response = $this->clients->newClient()->post($this->connection->serverUrl() . '/api/v1/sign_in_tickets', [
			'json' => $body,
			'headers' => ['Authorization' => 'Bearer probe-token'],
			'timeout' => 10,
		]);
		$ticket = json_decode((string)$response->getBody(), true)['ticket'];
		$action = $this->connection->url() . '/nextcloud/sign_in';

		if ($format === 'json') {
			$out = new DataResponse(['action' => $action, 'ticket' => $ticket]);
			$out->addHeader('Cache-Control', 'no-store');
			return $out;
		}

		$out = new TemplateResponse(Application::APP_ID, 'probe-form', [
			'action' => $action,
			'ticket' => $ticket,
			'meta_referrer' => str_starts_with($rp, 'meta-') ? substr($rp, 5) : null,
		], TemplateResponse::RENDER_AS_BLANK);
		$csp = new ContentSecurityPolicy();
		// Nextcloud's default CSP has form-action 'self'; without this the submit is blocked.
		if ($rp !== 'no-form-action') {
			$csp->addAllowedFormActionDomain($this->connection->url());
		}
		$out->setContentSecurityPolicy($csp);
		$out->addHeader('Cache-Control', 'no-store');
		if (str_starts_with($rp, 'header-')) {
			$out->addHeader('Referrer-Policy', substr($rp, 7));
		}
		return $out;
	}
}
