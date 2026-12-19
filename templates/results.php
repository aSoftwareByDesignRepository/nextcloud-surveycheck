<?php
/** @var \OCP\IL10N $l */
/** @var array $_ */
declare(strict_types=1);
$_['pageId'] = 'results';
$_['pageTitle'] = $l->t('Results');
$_['pageHelp'] = $l->t('Aggregated answers — small groups are protected.');
include __DIR__ . '/parts/app-shell-context.php';
include __DIR__ . '/common/page-start.php';
?>
		<div data-svc-results data-svc-survey-id="<?php p((string)$_['surveyId']); ?>">
			<section class="svc-stat-strip" data-svc-turnout aria-label="<?php p($l->t('Participation')); ?>"></section>
			<ol class="svc-qlist" data-svc-results-list></ol>
			<p class="svc-empty" data-svc-results-empty hidden>
				<?php p($l->t('Waiting for the first responses. Aggregates appear here as soon as answers arrive.')); ?>
			</p>
			<section class="svc-section" data-svc-pool hidden
				aria-label="<?php p($l->t('Suggestion pool')); ?>">
				<div class="svc-list-head">
					<h2><?php p($l->t('Suggestion pool')); ?></h2>
				</div>
				<div data-svc-pool-body></div>
			</section>
			<section class="svc-section" data-svc-trend hidden
				aria-label="<?php p($l->t('Trend over earlier runs')); ?>">
				<div class="svc-list-head">
					<h2><?php p($l->t('Trend over earlier runs')); ?></h2>
				</div>
				<div data-svc-trend-table></div>
			</section>
			<footer class="svc-page-actions" data-svc-page-actions></footer>
		</div>
<?php include __DIR__ . '/common/page-end.php'; ?>
