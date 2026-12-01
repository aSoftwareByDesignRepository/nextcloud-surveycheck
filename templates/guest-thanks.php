<?php
/** @var \OCP\IL10N $l */
/** @var array $_ */
declare(strict_types=1);
include __DIR__ . '/guest-shell.php';
if (!empty($_['reset_url'])):
	// NH-21 kiosk reset — browsers honour refresh meta anywhere in the doc.
	?><meta http-equiv="refresh" content="15;url=<?php p($_['reset_url']); ?>"><?php
endif;
?>
<main class="svc-guest" id="main-content">
	<div class="svc-guest-card svc-guest-card--thanks">
		<h1 class="svc-guest-title"><?php p($l->t('Thank you!')); ?></h1>
		<p class="svc-guest-text"><?php
			p(!empty($_['amended'])
				? $l->t('Your updated response has been recorded.')
				: (($_['thank_you'] ?? '') !== '' ? (string)$_['thank_you'] : $l->t('Your response has been recorded.')));
		?></p>
		<?php if (!empty($_['amend_key'])): ?>
			<div class="svc-field">
				<label class="svc-label" for="svc-amend-key-copy"><?php p($l->t('Your change key')); ?></label>
				<input id="svc-amend-key-copy" class="svc-input" type="text" readonly
					value="<?php p((string)$_['amend_key']); ?>">
				<p class="svc-q__help"><?php p($l->t('Save this key now. It is shown once and is required if you want to change your response later.')); ?></p>
			</div>
		<?php endif; ?>
		<?php if (!empty($_['redirect_url'])): ?>
			<p><a class="svc-btn svc-btn--primary" href="<?php p($_['redirect_url']); ?>" rel="noopener"><?php p($l->t('Continue')); ?></a></p>
		<?php endif; ?>
		<?php if (!empty($_['reset_url'])): ?>
			<p class="svc-guest-text"><?php p($l->t('Ready for the next person — this page starts over shortly.')); ?></p>
			<p><a class="svc-btn svc-btn--secondary" href="<?php p($_['reset_url']); ?>"><?php p($l->t('Start now')); ?></a></p>
		<?php endif; ?>
	</div>
</main>
<?php include __DIR__ . '/guest-shell-end.php'; ?>
