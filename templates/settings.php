<?php
/** @var \OCP\IL10N $l */
/** @var array $_ */
declare(strict_types=1);
$_['pageId'] = 'settings';
$_['pageTitle'] = $l->t('SurveyCheck settings');
$_['settingsSection'] = 'surveycheck';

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
		<div data-svc-settings<?php if (empty($_['svc_admin'])): ?> data-svc-settings-locked="1"<?php endif; ?>>
			<?php if (empty($_['svc_admin'])): ?>
			<section class="svc-panel" aria-labelledby="svc-set-locked-title">
				<h2 id="svc-set-locked-title"><?php p($l->t('Settings restricted')); ?></h2>
				<p class="svc-muted"><?php p($l->t('Only SurveyCheck app administrators can change these settings. Ask a Nextcloud administrator or an existing SurveyCheck app administrator if you need access.')); ?></p>
			</section>
			<?php else: ?>
			<section class="svc-panel" aria-labelledby="svc-set-license-title"
				data-svc-license
				data-endpoint-status="/admin/license"
				data-endpoint-apply="/admin/license"
				data-endpoint-clear="/admin/license/clear">
				<h2 id="svc-set-license-title"><?php p($l->t('License')); ?></h2>
				<div data-svc-license-status>
					<p class="svc-muted"><?php p($l->t('Loading license status…')); ?></p>
				</div>
				<div class="svc-form-grid" data-svc-license-form hidden>
					<div class="svc-field">
						<label for="svc-license-key"><?php p($l->t('License key')); ?></label>
						<textarea id="svc-license-key" class="svc-input svc-input--area svc-mono" rows="4"
							data-svc-license-key spellcheck="false" autocomplete="off"
							aria-describedby="svc-license-key-hint"></textarea>
						<p class="svc-hint" id="svc-license-key-hint"><?php p($l->t('Format: SVC2 followed by a signed payload. One key per organisation.')); ?></p>
					</div>
					<div class="svc-form-row">
						<button type="button" class="svc-btn svc-btn--primary" data-svc-license-apply><?php p($l->t('Apply license')); ?></button>
						<button type="button" class="svc-btn svc-btn--danger" data-svc-license-clear hidden><?php p($l->t('Remove license')); ?></button>
					</div>
				</div>
			</section>

			<section class="svc-panel" aria-labelledby="svc-set-themes-title">
				<h2 id="svc-set-themes-title"><?php p($l->t('Guest page themes')); ?></h2>
				<p class="svc-muted"><?php p($l->t('Colors of the respondent-facing pages, invitation mails and posters. Custom themes must pass the accessibility contrast check.')); ?></p>
				<div data-svc-themes></div>
			</section>

			<section class="svc-panel" aria-labelledby="svc-set-access-title">
				<h2 id="svc-set-access-title"><?php p($l->t('Who can use SurveyCheck')); ?></h2>
				<div data-svc-access-fields></div>
			</section>
			<section class="svc-panel" aria-labelledby="svc-set-flags-title">
				<h2 id="svc-set-flags-title"><?php p($l->t('Features')); ?></h2>
				<div data-svc-flag-fields></div>
			</section>
			<section class="svc-panel" aria-labelledby="svc-set-retention-title">
				<h2 id="svc-set-retention-title"><?php p($l->t('Data retention')); ?></h2>
				<div data-svc-retention-fields></div>
			</section>
			<section class="svc-panel" aria-labelledby="svc-set-admins-title">
				<h2 id="svc-set-admins-title"><?php p($l->t('App admins')); ?></h2>
				<div data-svc-admin-fields></div>
			</section>
			<section class="svc-panel" aria-labelledby="svc-set-surfaces-title">
				<h2 id="svc-set-surfaces-title"><?php p($l->t('Public surfaces')); ?></h2>
				<div data-svc-surfaces-list></div>
			</section>
			<section class="svc-panel" aria-labelledby="svc-set-optouts-title">
				<h2 id="svc-set-optouts-title"><?php p($l->t('Opt-outs')); ?></h2>
				<p class="svc-muted"><?php p($l->t('People listed here receive no survey invitations or reminders.')); ?></p>
				<div data-svc-optout-form></div>
				<ul class="svc-card-stack" data-svc-optout-list></ul>
			</section>
			<section class="svc-panel" aria-labelledby="svc-set-erasure-title">
				<h2 id="svc-set-erasure-title"><?php p($l->t('GDPR erasure')); ?></h2>
				<p class="svc-muted"><?php p($l->t('Erases every trace of an e-mail address or uid from invitations, opt-outs and identified responses. Anonymous responses carry no identity to erase.')); ?></p>
				<div data-svc-erasure-form></div>
			</section>
			<section class="svc-panel" aria-labelledby="svc-set-massrevoke-title">
				<h2 id="svc-set-massrevoke-title"><?php p($l->t('Mass revoke')); ?></h2>
				<p class="svc-muted"><?php p($l->t('Immediately invalidates public links and unused vote codes — e.g. after a link leak.')); ?></p>
				<div data-svc-massrevoke-form></div>
			</section>
			<?php include __DIR__ . '/parts/settings/transfer.php'; ?>
			<section class="svc-panel" aria-labelledby="svc-set-audit-title">
				<h2 id="svc-set-audit-title"><?php p($l->t('Audit log (latest entries)')); ?></h2>
				<ul class="svc-card-stack" data-svc-audit-list></ul>
			</section>
			<?php include __DIR__ . '/parts/support-us-section.php'; ?>
			<footer class="svc-page-actions" data-svc-page-actions></footer>
			<?php endif; ?>
		</div>
<?php include __DIR__ . '/common/page-end.php'; ?>
