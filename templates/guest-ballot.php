<?php
/**
 * Guest ballot — fully server-rendered (no-JS capable).
 *
 * Params: survey_title, survey_description, questions[], form_token,
 * channel, embed, kiosk
 *
 * @var \OCP\IL10N $l
 * @var array $_
 */
declare(strict_types=1);
include __DIR__ . '/guest-shell.php';
$questions = (array)($_['questions'] ?? []);
$req = $l->t('(required)');
?>
<main class="svc-guest" id="main-content">
	<form class="svc-ballot" method="post" action="<?php p((string)($_["submit_url"] ?? "")); ?>" novalidate data-svc-ballot
		data-svc-channel="<?php p((string)($_['channel'] ?? 'link')); ?>">
		<header class="svc-ballot__head">
			<h1 class="svc-guest-title"><?php p((string)($_['survey_title'] ?? '')); ?></h1>
			<?php if ((string)($_['survey_description'] ?? '') !== ''): ?>
				<p class="svc-guest-text"><?php p((string)$_['survey_description']); ?></p>
			<?php endif; ?>
			<?php if (!empty($_['prefilled_vote'])): ?>
				<p class="svc-q__help"><?php p($l->t('Your answer is selected but has not been sent. Review it, then submit your response.')); ?></p>
			<?php endif; ?>
		</header>

		<input type="hidden" name="form_token" value="<?php p((string)($_['form_token'] ?? '')); ?>">
		<input type="hidden" name="idem_key" value="">
		<?php if (!empty($_['needs_amend_key'])): ?>
			<div class="svc-field">
				<label class="svc-label" for="svc-amend-key"><?php p($l->t('Change key')); ?></label>
				<input id="svc-amend-key" class="svc-input" name="amend_key" type="text"
					autocomplete="off" autocapitalize="none" spellcheck="false" required maxlength="80">
				<p class="svc-q__help"><?php p($l->t('Enter the change key shown after your first submission to update your response.')); ?></p>
			</div>
		<?php endif; ?>
		<div class="svc-hp" aria-hidden="true">
			<label><?php p($l->t('Website')); ?> <input type="text" name="website" tabindex="-1" autocomplete="off"></label>
		</div>

		<?php include __DIR__ . '/parts/guest-trust.php'; ?>

		<?php include __DIR__ . '/guest-questions.php'; ?>

		<div class="svc-ballot__foot">
			<button class="svc-btn svc-btn--primary svc-btn--lg" type="submit"><?php p($l->t('Submit response')); ?></button>
			<?php if (!empty($_['kiosk'])): ?>
				<p class="svc-q__help"><?php p($l->t('This device resets for the next person after you submit.')); ?></p>
			<?php endif; ?>
		</div>
	</form>

	<?php
	// Suggestion forms — one per suggest_* question whose 'who' policy
	// admits this channel (open link needs 'open'; invite needs
	// 'invited'|'open'). Kept outside the ballot <form> (no nested forms).
	$suggestable = [];
	$channel = (string)($_['channel'] ?? 'link');
	foreach ($questions as $q) {
		if (!in_array((string)$q['type'], ['suggest_choice', 'suggest_schedule'], true)) {
			continue;
		}
		$who = (string)(((array)$q['payload'])['suggest']['who'] ?? 'internal');
		$ok = $channel === 'link' ? $who === 'open' : in_array($who, ['invited', 'open'], true);
		if ($ok && (string)($_['suggest_url'] ?? '') !== '') {
			$suggestable[] = $q;
		}
	}
	?>
	<?php foreach ($suggestable as $q): ?>
		<section class="svc-suggest" aria-labelledby="svc-suggest-h-<?php p((int)$q['id']); ?>">
			<h2 id="svc-suggest-h-<?php p((int)$q['id']); ?>" class="svc-suggest__h">
				<?php p($l->t('Suggest an option for “%s”', [(string)$q['title']])); ?>
			</h2>
			<form method="post" action="<?php p((string)$_['suggest_url']); ?>" class="svc-suggest__form">
				<input type="hidden" name="form_token" value="<?php p((string)($_['suggest_token'] ?? '')); ?>">
				<input type="hidden" name="question_id" value="<?php p((int)$q['id']); ?>">
				<div class="svc-hp" aria-hidden="true">
					<label><?php p($l->t('Website')); ?> <input type="text" name="website" tabindex="-1" autocomplete="off"></label>
				</div>
				<label class="svc-suggest__label" for="svc-suggest-t-<?php p((int)$q['id']); ?>">
					<?php p($l->t('Your suggestion')); ?>
				</label>
				<div class="svc-suggest__row">
					<input type="text" id="svc-suggest-t-<?php p((int)$q['id']); ?>" name="text"
						maxlength="<?php p((int)(((array)$q['payload'])['suggest']['max_len'] ?? 120)); ?>" required>
					<?php if ((string)$q['type'] === 'suggest_schedule'): ?>
						<label class="svc-suggest__label" for="svc-suggest-d-<?php p((int)$q['id']); ?>">
							<span class="svc-sr-only"><?php p($l->t('Date')); ?></span>
							<input type="date" id="svc-suggest-d-<?php p((int)$q['id']); ?>" name="date" required>
						</label>
					<?php endif; ?>
					<button type="submit" class="svc-btn svc-btn--secondary"><?php p($l->t('Send suggestion')); ?></button>
				</div>
				<p class="svc-q__help"><?php p($l->t('Suggestions are reviewed before they appear on the ballot.')); ?></p>
			</form>
		</section>
	<?php endforeach; ?>
</main>
<?php include __DIR__ . '/guest-shell-end.php'; ?>
