<?php
/** @var array $_ */
/* PROBE for design 0083. Not product code. */
?>
<div id="app-content" style="padding: 40px">
	<h2>Probe 0083: Open in Taskpath</h2>
	<p>A: a form POST with target=_blank (the click submits it; the new tab gets the auto-submit page).</p>
	<form id="probe-form-a" method="post" action="<?php p($_['open_url']); ?>" target="_blank">
		<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
		<input type="hidden" name="return_to" value="<?php p($_['return_to']); ?>">
		<select name="rp" id="probe-rp">
			<option value="default">default (whatever Nextcloud sends)</option>
			<option value="meta-origin">meta referrer=origin</option>
			<option value="meta-strict-origin">meta referrer=strict-origin</option>
			<option value="meta-no-referrer">meta referrer=no-referrer</option>
			<option value="header-strict-origin-when-cross-origin">header Referrer-Policy: strict-origin-when-cross-origin</option>
			<option value="no-form-action">no form-action allowance</option>
		</select>
		<button id="probe-a" type="submit" class="primary">Open in Taskpath (A)</button>
	</form>
	<p>B: fetch the ticket, then submit a form into a new tab after the await.</p>
	<button id="probe-b" class="primary">Open in Taskpath (B)</button>
	<button id="probe-b-slow">B, with the mint taking 6 seconds</button>
	<p>C: open the tab first on click, fetch, then submit the form into that tab.</p>
	<button id="probe-c" class="primary">Open in Taskpath (C)</button>
	<pre id="probe-log"></pre>
</div>
