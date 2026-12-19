<?php
/** @var \OCP\IL10N $l */
/** @var array $_ */
declare(strict_types=1);
$_['pageId'] = 'surveys';
$_['pageTitle'] = $l->t('Surveys');
$_['pageHelp'] = $l->t('Create surveys, check who answered, and see results.');
$_['urls'] = ['home' => ''];
include __DIR__ . '/parts/app-shell-context.php';
include __DIR__ . '/common/page-start.php';
?>
		<section aria-labelledby="svc-todo-title">
			<h2 id="svc-todo-title"><?php p($l->t('Waiting for your answer')); ?></h2>
			<ul class="svc-card-stack" data-svc-todo-list></ul>
			<p class="svc-empty" data-svc-todo-empty hidden>
				<?php p($l->t('Nothing assigned to you right now. Surveys assigned to you appear here with a due date.')); ?>
			</p>
		</section>
		<section aria-labelledby="svc-mine-title">
			<header class="svc-list-head">
				<h2 id="svc-mine-title" class="svc-list-head__title"><?php p($l->t('Your surveys')); ?></h2>
				<div class="svc-list-head__actions">
					<button type="button" class="svc-btn" data-svc-compare disabled>
						<?php p($l->t('Compare selected')); ?>
					</button>
					<button type="button" class="svc-btn svc-btn--primary" data-svc-new-survey>
						<?php p($l->t('New survey')); ?>
					</button>
				</div>
			</header>
			<div class="svc-quick-filters" data-svc-survey-filters-wrap hidden>
				<span class="svc-quick-filters__label"><?php p($l->t('Show')); ?></span>
				<div class="svc-filter-bar" data-svc-survey-filters role="radiogroup"
					aria-label="<?php p($l->t('Filter surveys')); ?>"></div>
			</div>
			<ul class="svc-card-stack" data-svc-survey-list></ul>
			<p class="svc-empty" data-svc-survey-empty hidden>
				<?php p($l->t('No surveys yet. Create your first one.')); ?>
			</p>
		</section>
<?php include __DIR__ . '/common/page-end.php'; ?>
