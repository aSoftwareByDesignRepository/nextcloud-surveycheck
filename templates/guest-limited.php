<?php
/** @var \OCP\IL10N $l */
/** @var array $_ */
declare(strict_types=1);
include __DIR__ . '/guest-shell.php';
?>
<main class="svc-guest" id="main-content">
	<div class="svc-guest-card" role="alert">
		<h1 class="svc-guest-title"><?php p($l->t('Please wait a moment')); ?></h1>
		<p class="svc-guest-text"><?php p($l->t('Too many requests. Try again in a little while.')); ?></p>
	</div>
</main>
<?php include __DIR__ . '/guest-shell-end.php'; ?>
