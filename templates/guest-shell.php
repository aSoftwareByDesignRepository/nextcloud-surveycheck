<?php
/**
 * SurveyCheck guest shell — themed standalone page chrome.
 * Params: theme {source, tokens}, survey_title?, org_name?, branding
 *
 * @var \OCP\IL10N $l
 * @var array $_
 */
declare(strict_types=1);

$tokens = (array)($_['theme']['tokens'] ?? []);
$css = '';
foreach ($tokens as $k => $v) {
	$css .= '--svc-' . str_replace('_', '-', (string)$k) . ':' . preg_replace('/[^#0-9a-zA-Z().,%\s-]/', '', (string)$v) . ';';
}
?>
<div class="svc-guest-root" style="<?php p($css); ?>">
	<header class="svc-guest-header">
		<div class="svc-guest-header__inner">
			<span class="svc-guest-brand">
				<?php if (($_['org_name'] ?? '') !== ''): ?>
					<span class="svc-guest-org"><?php p((string)$_['org_name']); ?></span>
				<?php endif; ?>
				<?php if (!empty($_['branding'])): ?>
					<span class="svc-guest-appname">SurveyCheck</span>
				<?php endif; ?>
			</span>
		</div>
	</header>
