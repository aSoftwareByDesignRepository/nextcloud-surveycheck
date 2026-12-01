<?php
/** @var \OCP\IL10N $l */
/** @var array $_ */
declare(strict_types=1);
include __DIR__ . '/guest-shell.php';
?>
<main class="svc-guest" id="main-content">
	<div class="svc-guest-card" role="alert">
		<h1 class="svc-guest-title"><?php p($l->t('This survey is not available')); ?></h1>
		<p class="svc-guest-text"><?php p($l->t('The link is invalid, expired, or the survey has been closed.')); ?></p>
	</div>
</main>
<?php include __DIR__ . '/guest-shell-end.php'; ?>
