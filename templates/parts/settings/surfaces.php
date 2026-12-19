<?php
/**
 * Settings § public surfaces: live links + mass revoke.
 *
 * @var \OCP\IL10N $l
 * @var array $_
 */
?>
<section class="svc-panel" aria-labelledby="svc-set-surfaces-title">
	<h2 id="svc-set-surfaces-title"><?php p($l->t('Public surfaces')); ?></h2>
	<div data-svc-surfaces-list></div>
</section>
<section class="svc-panel" aria-labelledby="svc-set-massrevoke-title">
	<h2 id="svc-set-massrevoke-title"><?php p($l->t('Mass revoke')); ?></h2>
	<p class="svc-muted"><?php p($l->t('Immediately invalidates public links and unused vote codes — e.g. after a link leak.')); ?></p>
	<div data-svc-massrevoke-form></div>
</section>
