<?php
/** @var \OCP\IL10N $l */
/** @var array $_ */
declare(strict_types=1);
$_['pageId'] = 'answer';
$_['pageTitle'] = $l->t('Answer the survey');
include __DIR__ . '/parts/app-shell-context.php';
include __DIR__ . '/common/page-start.php';
?>
		<div data-svc-answer data-svc-participation-id="<?php p((string)$_['participationId']); ?>">
			<p class="svc-hint"><?php p($l->t('Loading…')); ?></p>
		</div>
<?php include __DIR__ . '/common/page-end.php'; ?>
