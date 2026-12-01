<?php
/**
 * Respondent trust copy (spec §9.4 — "respondent copy is promise-exact").
 *
 * Data-driven on $_['tier']: when the controller passes the survey tier,
 * the matching one-line guarantee renders. Without it (older backends),
 * only the channel-level notes render — never a claim the schema cannot
 * prove. channel: link | invite | code.
 *
 * @var \OCP\IL10N $l
 * @var array $_
 */
declare(strict_types=1);

$tier = (string)($_['tier'] ?? '');
$channel = (string)($_['channel'] ?? 'link');

$lines = [];
if ($tier === 'anonymous') {
	$lines[] = $l->t('This survey is anonymous: nobody — including the people who run this server — can see which answer came from you.');
} elseif ($tier === 'confidential') {
	$lines[] = $l->t('This survey is confidential: the organizers can see that you answered, but your answers are never shown together with your name.');
} elseif ($tier === 'identified') {
	$lines[] = $l->t('This survey is identified: your name is stored with your answers and is visible to the organizers.');
}
if ($channel === 'link') {
	$lines[] = $l->t('You are answering through an open link — anyone who has it can answer. Please do not enter personal details you do not want to share.');
}
// guest.js keeps the pause/resume draft in sessionStorage for EVERY guest
// ballot — the server never sees a draft, so this caveat is honest on all
// tiers (and crucial on anonymous ones).
$lines[] = $l->t('If you pause and come back on this device, your progress is restored from this browser only — it is never stored on the server.');
// §3.2h anti-misuse routing — always honest, always short.
$lines[] = $l->t('This survey is not a whistleblowing channel. To report misconduct with legal protection, please use your organization’s designated reporting channel.');
?>
<aside class="svc-guest-trust" aria-label="<?php p($l->t('How your answers are handled')); ?>">
	<ul class="svc-guest-trust__list">
		<?php foreach ($lines as $line): ?>
			<li class="svc-guest-trust__item"><?php p($line); ?></li>
		<?php endforeach; ?>
	</ul>
</aside>
