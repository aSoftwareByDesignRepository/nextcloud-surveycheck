<?php
/**
 * Unsubscribe confirmation (GET is side-effect free).
 *
 * Mail scanners and link previewers fetch every URL in a message; the actual
 * opt-out therefore only happens on the POST this form sends. The page is
 * identical for valid and invalid tokens — no unsubscribe oracle.
 *
 * @var \OCP\IL10N $l
 * @var array $_
 */
declare(strict_types=1);
include __DIR__ . '/guest-shell.php';
$action = $_['urlGenerator']->linkToRoute(
	'surveycheck.public.confirmUnsubscribe',
	['token' => (string)($_['token'] ?? '')]
);
?>
<main class="svc-guest" id="main-content">
	<div class="svc-guest-card">
		<h1 class="svc-guest-title"><?php p($l->t('Unsubscribe from survey invitations?')); ?></h1>
		<p class="svc-guest-text"><?php p($l->t('You will no longer receive survey invitations from this instance. This does not affect any survey you have already opened.')); ?></p>
		<form method="post" action="<?php p($action); ?>">
			<button class="svc-btn svc-btn--primary svc-btn--lg" type="submit"><?php p($l->t('Unsubscribe')); ?></button>
		</form>
	</div>
</main>
<?php include __DIR__ . '/guest-shell-end.php'; ?>
