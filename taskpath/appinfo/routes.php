<?php

declare(strict_types=1);

return [
	'routes' => [
		// The Taskpath page: first run and the inbox.
		['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],
		['name' => 'inbox#state', 'url' => '/api/state', 'verb' => 'GET'],
		['name' => 'inbox#suggestArchive', 'url' => '/api/archive-suggestion', 'verb' => 'GET'],
		['name' => 'inbox#list', 'url' => '/api/inbox', 'verb' => 'GET'],
		// What Taskpath learned, and people changing it (0057).
		['name' => 'rules#show', 'url' => '/api/rules', 'verb' => 'GET'],
		['name' => 'rules#learn', 'url' => '/api/rules/learn', 'verb' => 'POST'],
		['name' => 'rules#change', 'url' => '/api/rules/{type}', 'verb' => 'PATCH'],
		['name' => 'rules#reset', 'url' => '/api/rules/{type}', 'verb' => 'DELETE'],
		['name' => 'inbox#upload', 'url' => '/api/inbox/upload', 'verb' => 'POST'],
		// Send what's waiting now, right after a drop, instead of on the next background run.
		['name' => 'send#now', 'url' => '/api/send', 'verb' => 'POST'],
		// Connecting to Taskpath (admin settings).
		['name' => 'connect#start', 'url' => '/connect/start', 'verb' => 'POST'],
		// Taskpath sends the browser back here; the path is fixed on Taskpath's side.
		['name' => 'connect#callback', 'url' => '/connect', 'verb' => 'GET'],
		['name' => 'connect#setup', 'url' => '/connect/setup', 'verb' => 'POST'],
		['name' => 'connect#disconnect', 'url' => '/connect', 'verb' => 'DELETE'],
		// The filing account background work acts as (0054).
		['name' => 'filing_account#show', 'url' => '/api/filing-account', 'verb' => 'GET'],
		['name' => 'filing_account#change', 'url' => '/api/filing-account', 'verb' => 'POST'],
		// The Files sidebar and notifications.
		['name' => 'filing#show', 'url' => '/filing', 'verb' => 'GET'],
		['name' => 'filing#approve', 'url' => '/filing/{id}/approve', 'verb' => 'POST'],
		['name' => 'filing#skip', 'url' => '/filing/{id}/skip', 'verb' => 'POST'],
		['name' => 'filing#undo', 'url' => '/filing/{id}/undo', 'verb' => 'POST'],
		['name' => 'filing#pick', 'url' => '/filing/pick', 'verb' => 'POST'],
		['name' => 'filing#grant', 'url' => '/autonomy/{type}', 'verb' => 'POST'],
		['name' => 'filing#decline', 'url' => '/autonomy/{type}/decline', 'verb' => 'POST'],
		['name' => 'filing#revoke', 'url' => '/autonomy/{type}', 'verb' => 'DELETE'],
		// PROBE for design 0083 (sign in through Nextcloud). Not product code.
		['name' => 'probe#page', 'url' => '/open', 'verb' => 'GET'],
		['name' => 'probe#open', 'url' => '/open', 'verb' => 'POST'],
		['name' => 'probe#whoami', 'url' => '/probe/whoami', 'verb' => 'GET'],
	],
];
