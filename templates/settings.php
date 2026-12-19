<?php
/** @var \OCP\IL10N $l */
/** @var array $_ */
declare(strict_types=1);

/*
 * Settings dispatcher (SETTINGS-PAGES-STANDARD): one topic per URL. The slug
 * comes from the catalog-backed route requirement; the partial is looked up in
 * a literal map, never concatenated from request text.
 */
$catalog = \OCA\SurveyCheck\Support\SettingsSectionCatalog::class;
$section = (string)($_['settingsSection'] ?? '');
if (!$catalog::isAllowed($section)) {
	$section = $catalog::defaultSection();
}
$_['settingsSection'] = $section;

$sectionCopy = [
	'access' => [$l->t('Access'), $l->t('Who may open SurveyCheck, and who administers it.')],
	'features' => [$l->t('Features'), $l->t('Turn product features on or off. Save after changing something.')],
	'retention' => [$l->t('Data retention'), $l->t('How long responses and invitations are kept.')],
	'admins' => [$l->t('App admins'), $l->t('People who may manage SurveyCheck policy.')],
	'license' => [$l->t('License'), $l->t('Your organisation license for the paid capabilities.')],
	'themes' => [$l->t('Themes'), $l->t('Respondent-facing colors for guest pages, mails and posters.')],
	'surfaces' => [$l->t('Public surfaces'), $l->t('Live links and vote codes — mass revoke when something leaks.')],
	'privacy' => [$l->t('Privacy'), $l->t('Opt-outs, GDPR erasure and the audit log.')],
	'transfer' => [$l->t('Transfer'), $l->t('Move settings and data between instances.')],
	'support' => [$l->t('Support'), $l->t('Ways to support SurveyCheck.')],
];
[$title, $help] = $sectionCopy[$section] ?? [$l->t('Settings'), ''];
$_['pageId'] = 'settings';
$_['pageTitle'] = $title;
$_['pageHelp'] = $help;

// The transfer partial is shared pack markup. Backend controllers may inject
// isSystemAdmin/transferLastReceipt; when they do not, derive only the visual
// Replace-mode affordance here. The transfer API remains the enforcement
// boundary server-side.
if (!array_key_exists('isSystemAdmin', $_)) {
	$_['isSystemAdmin'] = false;
	try {
		$svcUser = \OCP\Server::get(\OCP\IUserSession::class)->getUser();
		$_['isSystemAdmin'] = $svcUser !== null
			&& \OCP\Server::get(\OCP\IGroupManager::class)->isAdmin($svcUser->getUID());
	} catch (\Throwable) {
		$_['isSystemAdmin'] = false;
	}
}
$supportUsLinks = new \OCA\SurveyCheck\Support\SupportUsLinks('SurveyCheck', false, null);

include __DIR__ . '/parts/app-shell-context.php';
include __DIR__ . '/common/page-start.php';
?>
		<div data-svc-settings data-svc-settings-section="<?php p($section); ?>"<?php if (empty($_['svc_admin'])): ?> data-svc-settings-locked="1"<?php endif; ?>>
			<?php if (empty($_['svc_admin'])): ?>
			<section class="svc-panel" aria-labelledby="svc-set-locked-title">
				<h2 id="svc-set-locked-title"><?php p($l->t('Settings restricted')); ?></h2>
				<p class="svc-muted"><?php p($l->t('Only SurveyCheck app administrators can change these settings. Ask a Nextcloud administrator or an existing SurveyCheck app administrator if you need access.')); ?></p>
			</section>
			<?php else: ?>
			<nav class="svc-settings-nav" aria-label="<?php p($l->t('Settings pages')); ?>">
				<?php foreach ((array)($_['settingsPages'] ?? []) as $svcPage): ?>
					<a class="svc-settings-nav__link<?php if (!empty($svcPage['active'])): ?> is-active<?php endif; ?>"
						href="<?php p((string)$svcPage['href']); ?>"
						<?php if (!empty($svcPage['active'])): ?>aria-current="page"<?php endif; ?>><?php p((string)$svcPage['label']); ?></a>
				<?php endforeach; ?>
			</nav>
			<?php include __DIR__ . '/parts/settings/' . $catalog::partialFor($section) . '.php'; ?>
			<?php if (in_array($section, ['access', 'features', 'retention', 'admins'], true)): ?>
			<footer class="svc-page-actions" data-svc-page-actions></footer>
			<?php endif; ?>
			<?php endif; ?>
		</div>
<?php include __DIR__ . '/common/page-end.php'; ?>
