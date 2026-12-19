<?php
/** @var \OCP\IL10N $l */
/** @var array $_ */
declare(strict_types=1);
$_['pageId'] = 'moderation';
$_['pageTitle'] = $l->t('Moderation');
$surveyTitle = trim((string)($_['surveyTitle'] ?? ''));
$_['pageHelp'] = $surveyTitle !== ''
	? $l->t('Approve, reject or merge suggested options for “%s”.', [$surveyTitle])
	: $l->t('Approve, reject or merge suggested options.');
include __DIR__ . '/parts/app-shell-context.php';
include __DIR__ . '/common/page-start.php';
?>
		<div data-svc-moderation data-svc-survey-id="<?php p((string)$_['surveyId']); ?>">
			<ul class="svc-card-stack" data-svc-mod-queue></ul>
			<p class="svc-empty" data-svc-mod-empty hidden><?php p($l->t('Nothing to review — the queue is empty.')); ?></p>
		</div>
<?php include __DIR__ . '/common/page-end.php'; ?>
