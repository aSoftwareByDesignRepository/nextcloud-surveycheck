<?php
/** @var \OCP\IL10N $l */
/** @var array $_ */
declare(strict_types=1);
$code = (string)($_['error_code'] ?? '');
$msg = match ($code) {
	'already_answered' => $l->t('Your response has already been recorded.'),
	'closed', 'not_open' => $l->t('This survey is not accepting responses right now.'),
	'code_invalid' => $l->t('This code is invalid or has already been used.'),
	default => $l->t('Something went wrong. Please try again.'),
};
include __DIR__ . '/guest-shell.php';
?>
<main class="svc-guest" id="main-content">
	<div class="svc-guest-card" role="alert">
		<h1 class="svc-guest-title"><?php p($l->t('Cannot submit your response')); ?></h1>
		<p class="svc-guest-text"><?php p($msg); ?></p>
	</div>
</main>
<?php include __DIR__ . '/guest-shell-end.php'; ?>
