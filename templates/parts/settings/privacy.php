<?php
/**
 * Settings § privacy: opt-outs, GDPR erasure and the recent audit log.
 *
 * @var \OCP\IL10N $l
 * @var array $_
 */
?>
<section class="svc-panel" aria-labelledby="svc-set-optouts-title">
	<h2 id="svc-set-optouts-title"><?php p($l->t('Opt-outs')); ?></h2>
	<p class="svc-muted"><?php p($l->t('People listed here receive no survey invitations or reminders.')); ?></p>
	<div data-svc-optout-form></div>
	<ul class="svc-card-stack" data-svc-optout-list></ul>
</section>
<section class="svc-panel" aria-labelledby="svc-set-erasure-title">
	<h2 id="svc-set-erasure-title"><?php p($l->t('GDPR erasure')); ?></h2>
	<p class="svc-muted"><?php p($l->t('Erases every trace of an e-mail address or uid from invitations, opt-outs and identified responses. Anonymous responses carry no identity to erase.')); ?></p>
	<div data-svc-erasure-form></div>
</section>
<section class="svc-panel" aria-labelledby="svc-set-audit-title">
	<h2 id="svc-set-audit-title"><?php p($l->t('Audit log (latest entries)')); ?></h2>
	<ul class="svc-card-stack" data-svc-audit-list></ul>
</section>
