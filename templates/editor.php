<?php
/** @var \OCP\IL10N $l */
/** @var array $_ */
declare(strict_types=1);
$_['pageId'] = 'editor';
$_['pageTitle'] = $l->t('Edit survey');
$_['pageHelp'] = $l->t('Questions, settings and sharing.');
include __DIR__ . '/parts/app-shell-context.php';
include __DIR__ . '/common/page-start.php';
?>
		<div class="svc-editor" data-svc-editor data-svc-survey-id="<?php p((string)$_['surveyId']); ?>">
			<section class="svc-panel" aria-labelledby="svc-ed-title">
				<h2 id="svc-ed-title"><?php p($l->t('Basics')); ?></h2>
				<div class="svc-field">
					<label for="svc-ed-name"><?php p($l->t('Title')); ?></label>
					<input id="svc-ed-name" class="svc-input" type="text" maxlength="255" data-svc-field="title" required>
					<p class="svc-field-error" id="svc-ed-name_error" hidden></p>
				</div>
				<div class="svc-field">
					<label for="svc-ed-desc"><?php p($l->t('Description')); ?></label>
					<textarea id="svc-ed-desc" class="svc-input svc-input--area" rows="3" data-svc-field="description"></textarea>
				</div>
			</section>
			<section class="svc-panel" aria-labelledby="svc-ed-q-title">
				<h2 id="svc-ed-q-title"><?php p($l->t('Questions')); ?></h2>
				<p class="svc-muted"><?php p($l->t('Each question carries its type settings with it — nothing is lost when you save.')); ?></p>
				<ol class="svc-qlist-edit" data-svc-question-list></ol>
				<p>
					<label for="svc-ed-add-type" class="svc-sr-only"><?php p($l->t('Question type')); ?></label>
					<select id="svc-ed-add-type" data-svc-add-type></select>
					<button type="button" class="svc-btn" data-svc-add-question><?php p($l->t('Add question')); ?></button>
				</p>
			</section>
			<section class="svc-panel" aria-labelledby="svc-ed-set-title">
				<h2 id="svc-ed-set-title"><?php p($l->t('Settings')); ?></h2>
				<div data-svc-settings-fields></div>
			</section>
			<section class="svc-panel" aria-labelledby="svc-ed-share-title">
				<h2 id="svc-ed-share-title"><?php p($l->t('Sharing')); ?></h2>
				<div data-svc-sharing></div>
				<div data-svc-acl></div>
			</section>
			<section class="svc-panel" aria-labelledby="svc-ed-trig-title">
				<h2 id="svc-ed-trig-title"><?php p($l->t('Automation triggers')); ?></h2>
				<p class="svc-muted"><?php p($l->t('Send invitations automatically when something happens in another app — for example a resolved ticket.')); ?></p>
				<div data-svc-triggers></div>
			</section>
			<footer class="svc-page-actions" data-svc-page-actions></footer>
		</div>
<?php include __DIR__ . '/common/page-end.php'; ?>
