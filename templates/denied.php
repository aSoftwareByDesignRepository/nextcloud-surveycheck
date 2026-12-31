<?php
/** @var \OCP\IL10N $l */
/** @var array $_ */
declare(strict_types=1);

// TemplateResponse::RENDER_AS_GUEST supplies the outer Nextcloud document.
// This template must render only the app content root — never a second
// #content — while still carrying enough shell CSS for a themed, centered
// access-denied card.
\OCP\Util::addStyle('surveycheck', 'common/tokens');
\OCP\Util::addStyle('surveycheck', 'common/shell-chrome');
\OCP\Util::addStyle('surveycheck', 'common/surfaces');
\OCP\Util::addStyle('surveycheck', 'app');

$instanceName = trim((string)($_['instanceName'] ?? '')) !== '' ? (string)$_['instanceName'] : 'Nextcloud';
$homeLabel = (string)($_['homeLabel'] ?? $l->t('Back to %s', [$instanceName]));
$homeUrl = (string)($_['homeUrl'] ?? '');
if ($homeUrl === '') {
	try {
		$homeUrl = \OCP\Server::get(\OCP\IURLGenerator::class)->linkToDefaultPageUrl();
	} catch (\Throwable) {
		$homeUrl = '/';
	}
}
?>
<div id="app-content" class="svc-app svc-app--denied">
	<a class="svc-skip-link" href="#svc-denied-main"><?php p($l->t('Skip to main content')); ?></a>
	<main id="svc-denied-main" class="svc-denied" tabindex="-1" aria-labelledby="svc-denied-title">
		<section class="svc-panel svc-denied__card" aria-describedby="svc-denied-message">
			<h1 id="svc-denied-title" class="svc-panel__title"><?php p($_['roleLabel'] ?? $l->t('Access restricted')); ?></h1>
			<p id="svc-denied-message" class="svc-muted" role="alert"><?php p($l->t('Your account does not have access to SurveyCheck. Ask an administrator if you think this is a mistake.')); ?></p>
			<p class="svc-denied__actions">
				<a class="svc-btn svc-btn--primary" href="<?php p($homeUrl); ?>"><?php p($homeLabel); ?></a>
			</p>
		</section>
	</main>
</div>
