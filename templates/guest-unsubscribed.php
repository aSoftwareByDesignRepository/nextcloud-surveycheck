<?php
/** @var \OCP\IL10N $l */
/** @var array $_ */
declare(strict_types=1);
include __DIR__ . '/guest-shell.php';
?>
<main class="svc-guest" id="main-content">
	<div class="svc-guest-card">
		<h1 class="svc-guest-title"><?php p($l->t('You are unsubscribed')); ?></h1>
		<p class="svc-guest-text"><?php p($l->t('You will no longer receive survey invitations from this instance.')); ?></p>
	</div>
</main>
<?php include __DIR__ . '/guest-shell-end.php'; ?>
