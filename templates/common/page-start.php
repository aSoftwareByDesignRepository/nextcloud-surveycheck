<?php
/**
 * SurveyCheck page chrome — design-system Check-family shell.
 * Shared component: apps/_shared/check-shell (synced — do not edit in-app).
 *
 * @var array $_
 * @var \OCP\IL10N $l
 *
 * Expected params:
 *   pageId, pageTitle, pageHelp, pageIcon (IconCatalog name),
 *   roleLabel (scope-strip badge), urls.home (breadcrumb root),
 *   navGroups (list of {label, items}), settingsNav (optional),
 *   clientHints {locale, htmlLang, timezone}, hideScopeStrip (optional)
 */

use OCA\SurveyCheck\Service\IconCatalog;

$pageId = (string)($_['pageId'] ?? 'home');
$pageTitle = (string)($_['pageTitle'] ?? $l->t('SurveyCheck'));
$pageHelp = (string)($_['pageHelp'] ?? '');
$pageIcon = (string)($_['pageIcon'] ?? 'home');
$roleLabel = (string)($_['roleLabel'] ?? $l->t('Member'));
$appTitle = (string)($_['brandTitle'] ?? $l->t('SurveyCheck'));
$urls = $_['urls'] ?? [];
$clientHints = $_['clientHints'] ?? ['locale' => 'en-US', 'htmlLang' => 'en-US', 'timezone' => 'UTC'];
$htmlLang = (string)($clientHints['htmlLang'] ?? 'en-US');
$locale = (string)($clientHints['locale'] ?? $htmlLang);
$timezone = (string)($clientHints['timezone'] ?? 'UTC');
$settingsSection = (string)($_['settingsSection'] ?? '');
$urlsJson = htmlspecialchars(json_encode($urls, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
$glossary = (array)($_['glossary'] ?? []);
$glossaryJson = htmlspecialchars(json_encode($glossary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
$homeUrl = (string)($urls['home'] ?? '#');

include __DIR__ . '/navigation.php';
?>
<div id="app-content" class="svc-app svc-app--<?php p($pageId); ?>"
	lang="<?php p($htmlLang); ?>"
	data-locale="<?php p($locale); ?>"
	data-svc-page="<?php p($pageId); ?>"
	data-svc-timezone="<?php p($timezone); ?>"
	data-svc-settings-section="<?php p($settingsSection); ?>"
	data-svc-urls="<?php print_unescaped($urlsJson); ?>"
	data-svc-glossary="<?php print_unescaped($glossaryJson); ?>">
	<div id="svc-live-region" class="svc-sr-only" role="status" aria-live="polite" aria-atomic="true"></div>
	<div id="svc-alert-region" class="svc-sr-only" role="alert" aria-live="assertive" aria-atomic="true"></div>
	<div id="app-content-wrapper" class="svc-shell">
		<main id="svc-main-content" class="svc-main" tabindex="-1" aria-labelledby="svc-page-title">
			<!-- Page header lives INSIDE <main>: the page title and its actions are
			     main content, and a <header> here is not a banner landmark (no
			     duplicate banner with NC #header). Keeping it inside the main
			     landmark also keeps every node in a landmark (axe region/RGAA
			     9.2.1) without adding a second named landmark. The skip link is
			     the first focusable control of the page body (the nav skip link
			     lives inside #app-navigation). -->
			<div class="svc-page-header" aria-labelledby="svc-page-title">
				<a class="svc-skip-link" href="#svc-main-content"><?php p($l->t('Skip to main content')); ?></a>
				<div class="svc-page-header__top">
					<?php require __DIR__ . '/nav-toggle.php'; ?>
					<nav class="svc-breadcrumb" aria-label="<?php p($l->t('Breadcrumb')); ?>">
						<ol class="svc-breadcrumb__list">
							<li class="svc-breadcrumb__item">
								<a class="svc-breadcrumb__link" href="<?php p($homeUrl); ?>"><?php p($appTitle); ?></a>
							</li>
							<li class="svc-breadcrumb__item svc-breadcrumb__item--current" aria-current="page">
								<span class="svc-breadcrumb__current"><?php p($pageTitle); ?></span>
							</li>
						</ol>
					</nav>
				</div>
				<div class="svc-page-header__main">
					<div class="svc-page-header__icon" aria-hidden="true">
						<?php print_unescaped(IconCatalog::render($pageIcon, 'svc-page-header__icon-svg')); ?>
					</div>
					<div class="svc-page-header__text">
						<h1 id="svc-page-title" class="svc-page-title"><?php p($pageTitle); ?></h1>
						<?php if ($pageHelp !== ''): ?>
							<p class="svc-page-header__lead"><?php p($pageHelp); ?></p>
						<?php endif; ?>
					</div>
					<div id="svc-page-actions" class="svc-page-header__actions">
						<?php foreach (($_['pageActions'] ?? []) as $action): ?>
							<?php
							$aClass = 'svc-btn ' . (!empty($action['danger']) ? 'svc-btn--danger' : (!empty($action['primary']) ? 'svc-btn--primary' : 'svc-btn--secondary'));
							?>
							<?php if (!empty($action['href'])): ?>
								<a class="<?php p($aClass); ?>" href="<?php p($action['href']); ?>"
									<?php if (!empty($action['id'])): ?>id="<?php p($action['id']); ?>"<?php endif; ?>>
									<?php if (!empty($action['icon'])): ?><?php print_unescaped(IconCatalog::render((string)$action['icon'])); ?><?php endif; ?>
									<?php p($action['label']); ?>
								</a>
							<?php else: ?>
								<button type="button" class="<?php p($aClass); ?>"
									<?php if (!empty($action['id'])): ?>id="<?php p($action['id']); ?>"<?php endif; ?>>
									<?php if (!empty($action['icon'])): ?><?php print_unescaped(IconCatalog::render((string)$action['icon'])); ?><?php endif; ?>
									<?php p($action['label']); ?>
								</button>
							<?php endif; ?>
						<?php endforeach; ?>
					</div>
				</div>
				<?php if (empty($_['hideScopeStrip'])): ?>
				<div class="svc-scope-strip" aria-label="<?php p($l->t('Active session context')); ?>">
					<span class="svc-scope-strip__label"><?php p($l->t('Role')); ?></span>
					<span class="svc-badge svc-badge--neutral svc-scope-strip__badge"><?php p($roleLabel); ?></span>
					<span class="svc-scope-strip__sep" aria-hidden="true">·</span>
					<span class="svc-scope-strip__label"><?php p($l->t('Timezone')); ?></span>
					<span class="svc-scope-strip__value"><?php p($timezone); ?></span>
				</div>
				<?php endif; ?>
			</div>
