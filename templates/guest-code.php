<?php
/** @var \OCP\IL10N $l */
/** @var array $_ */
declare(strict_types=1);
include __DIR__ . '/guest-shell.php';
?>
<main class="svc-guest" id="main-content">
	<form class="svc-guest-card" method="post" action="<?php p($_['submit_url'] ?? ''); ?>" data-svc-ballot
		data-svc-channel="code">
		<h1 class="svc-guest-title"><?php p($l->t('Enter your voting code')); ?></h1>
		<p class="svc-guest-text"><?php p($l->t('The code was handed to you for this survey. It can be used once.')); ?></p>
		<input type="hidden" name="form_token" value="<?php p((string)($_['form_token'] ?? '')); ?>">
		<input type="hidden" name="idem_key" value="">
		<div class="svc-hp" aria-hidden="true">
			<label><?php p($l->t('Website')); ?> <input type="text" name="website" tabindex="-1" autocomplete="off"></label>
		</div>
		<div class="svc-field">
			<label class="svc-label" for="svc-code"><?php p($l->t('Voting code')); ?></label>
			<input id="svc-code" class="svc-input svc-input--code" name="code" type="text"
				autocomplete="off" autocapitalize="none" spellcheck="false"
				required inputmode="text" maxlength="32">
		</div>
		<?php if (!empty($_['allow_change'])): ?>
			<div class="svc-field">
				<label class="svc-label" for="svc-amend-key"><?php p($l->t('Change key (only when changing a response)')); ?></label>
				<input id="svc-amend-key" class="svc-input" name="amend_key" type="text"
					autocomplete="off" autocapitalize="none" spellcheck="false" maxlength="80">
			</div>
		<?php endif; ?>
		<?php
		// the controller does not pass a channel for code entry — pin it so
		// the trust copy never claims this is an open link.
		$_['channel'] = 'code';
		include __DIR__ . '/parts/guest-trust.php';
		?>
		<?php include __DIR__ . '/guest-questions.php'; ?>
		<button class="svc-btn svc-btn--primary svc-btn--lg" type="submit"><?php p($l->t('Submit response')); ?></button>
	</form>
</main>
<?php include __DIR__ . '/guest-shell-end.php'; ?>
