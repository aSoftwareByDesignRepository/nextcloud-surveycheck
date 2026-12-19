<?php
/**
 * Settings § themes: org theme management.
 *
 * @var \OCP\IL10N $l
 * @var array $_
 */
?>
<section class="svc-panel" aria-labelledby="svc-set-themes-title">
	<h2 id="svc-set-themes-title"><?php p($l->t('Guest page themes')); ?></h2>
	<p class="svc-muted"><?php p($l->t('Colors of the respondent-facing pages, invitation mails and posters. Custom themes must pass the accessibility contrast check.')); ?></p>
	<div data-svc-themes></div>
</section>
