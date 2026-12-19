<?php
/**
 * Settings § license: SVC2 license state + key entry.
 *
 * @var \OCP\IL10N $l
 * @var array $_
 */
?>
<section class="svc-panel" aria-labelledby="svc-set-license-title"
	data-svc-license
	data-endpoint-status="/license"
	data-endpoint-apply="/license"
	data-endpoint-clear="/license/clear">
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
