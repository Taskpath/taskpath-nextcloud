<?php
/** @var array $_ */
/* PROBE for design 0083: the page the app answers the click with. Not product code. */
?>
<?php if ($_['meta_referrer'] !== null): ?>
<meta name="referrer" content="<?php p($_['meta_referrer']); ?>">
<?php endif; ?>
<form id="taskpath-sign-in" method="post" action="<?php p($_['action']); ?>">
	<input type="hidden" name="ticket" value="<?php p($_['ticket']); ?>">
	<noscript><button type="submit">Continue to Taskpath</button></noscript>
</form>
<script nonce="<?php p($_['cspNonce']); ?>">document.getElementById('taskpath-sign-in').submit();</script>
