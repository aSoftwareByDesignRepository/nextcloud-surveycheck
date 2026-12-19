<?php
/** @var \OCP\IL10N $l */
/** @var array $_ */
declare(strict_types=1);
$_['pageId'] = 'participation';
$_['pageTitle'] = $l->t('Participation');
$_['pageHelp'] = $l->t('Who was invited, who answered — without showing what they answered.');
include __DIR__ . '/parts/app-shell-context.php';
include __DIR__ . '/common/page-start.php';
?>
		<div data-svc-participation data-svc-survey-id="<?php p((string)$_['surveyId']); ?>">
			<section class="svc-stat-strip" data-svc-matrix aria-label="<?php p($l->t('Status overview')); ?>"></section>

			<section class="svc-panel" aria-labelledby="svc-part-assign-title">
				<h2 id="svc-part-assign-title"><?php p($l->t('Internal assignments')); ?></h2>
				<p class="svc-muted"><?php p($l->t('Assign this survey to users, groups or teams on this instance. They see it in their SurveyCheck home and get reminders.')); ?></p>
				<div data-svc-assign-form></div>
			</section>

			<section class="svc-panel" aria-labelledby="svc-part-dist-title">
				<h2 id="svc-part-dist-title"><?php p($l->t('Share links')); ?></h2>
				<p class="svc-muted"><?php p($l->t('Anyone with the link can answer. The link URL is shown once at creation.')); ?></p>
				<ul class="svc-card-stack" data-svc-links></ul>
				<p class="svc-muted" data-svc-links-empty hidden><?php p($l->t('No share links yet.')); ?></p>
				<div class="svc-form-row">
					<button type="button" class="svc-btn svc-btn--primary" data-svc-link-create><?php p($l->t('Create share link')); ?></button>
				</div>
			</section>

			<section class="svc-panel" aria-labelledby="svc-part-inv-title">
				<h2 id="svc-part-inv-title"><?php p($l->t('Email invitations')); ?></h2>
				<p class="svc-muted"><?php p($l->t('One address per line, up to 500 per batch. Invited guests get a personal one-time link.')); ?></p>
				<div class="svc-form-grid">
					<div class="svc-field">
						<label for="svc-inv-emails"><?php p($l->t('Recipients')); ?></label>
						<textarea id="svc-inv-emails" name="recipients" class="svc-input" rows="3" data-svc-inv-emails
							placeholder="name@example.org"></textarea>
					</div>
					<div class="svc-field">
						<label for="svc-inv-wave"><?php p($l->t('Wave')); ?></label>
						<select id="svc-inv-wave" class="svc-input" data-svc-inv-wave>
							<option value="full"><?php p($l->t('Full send-out')); ?></option>
							<option value="pilot"><?php p($l->t('Pilot wave (test group first)')); ?></option>
						</select>
					</div>
					<div class="svc-field">
						<label for="svc-inv-sendafter"><?php p($l->t('Send at (optional)')); ?></label>
						<input id="svc-inv-sendafter" class="svc-input" type="datetime-local" data-svc-inv-sendafter>
						<p class="svc-hint"><?php p($l->t('Empty = send immediately. Scheduled send-outs require a license.')); ?></p>
					</div>
					<div class="svc-field svc-field--inline">
						<label class="svc-check">
							<input type="checkbox" data-svc-inv-send checked>
							<span><?php p($l->t('Send invitation emails now')); ?></span>
						</label>
					</div>
					<div class="svc-form-row">
						<button type="button" class="svc-btn svc-btn--primary" data-svc-inv-create><?php p($l->t('Add invitations')); ?></button>
					</div>
				</div>
				<ul class="svc-card-stack" data-svc-invites></ul>
				<p class="svc-muted" data-svc-invites-empty hidden><?php p($l->t('No invitations yet.')); ?></p>
			</section>

			<section class="svc-panel" aria-labelledby="svc-part-codes-title">
				<h2 id="svc-part-codes-title"><?php p($l->t('Voting codes')); ?></h2>
				<p class="svc-muted"><?php p($l->t('Printed codes for the code-entry page. Codes are shown once — copy them now.')); ?></p>
				<div class="svc-form-row">
					<label class="svc-label" for="svc-codes-count"><?php p($l->t('How many codes')); ?></label>
					<input id="svc-codes-count" class="svc-input svc-input--num" type="number" min="1" max="10000" value="10" data-svc-codes-count>
					<button type="button" class="svc-btn svc-btn--secondary" data-svc-codes-mint><?php p($l->t('Mint codes')); ?></button>
				</div>
				<div class="svc-code-output" data-svc-codes-out hidden>
					<div class="svc-field">
						<label for="svc-code-entry-url"><?php p($l->t('Code-entry link')); ?></label>
						<input id="svc-code-entry-url" class="svc-input svc-mono" type="url" data-svc-code-entry-url
							placeholder="https://cloud.example.org/apps/surveycheck/c/…">
						<p class="svc-hint"><?php p($l->t('Voters open this address first, then enter one printed code. It is derived automatically when the share link was created in this browser session; otherwise paste it once here.')); ?></p>
					</div>
					<textarea class="svc-input" rows="6" readonly data-svc-codes-list
						aria-label="<?php p($l->t('Minted voting codes')); ?>"></textarea>
					<div class="svc-form-row">
						<button type="button" class="svc-btn" data-svc-codes-copy><?php p($l->t('Copy codes')); ?></button>
						<button type="button" class="svc-btn" data-svc-codes-print><?php p($l->t('Print codes')); ?></button>
						<button type="button" class="svc-btn svc-btn--danger" data-svc-codes-revoke><?php p($l->t('Revoke this batch')); ?></button>
					</div>
				</div>
			</section>

			<section class="svc-panel" aria-labelledby="svc-part-table-title">
				<h2 id="svc-part-table-title"><?php p($l->t('Participants')); ?></h2>
				<div class="svc-quick-filters" data-svc-matrix-filters-wrap hidden>
					<span class="svc-quick-filters__label"><?php p($l->t('Show')); ?></span>
					<div class="svc-filter-bar" data-svc-matrix-filters role="radiogroup"
						aria-label="<?php p($l->t('Filter participants')); ?>"></div>
				</div>
				<div data-svc-matrix-table></div>
				<p class="svc-muted" data-svc-matrix-empty hidden><?php p($l->t('Nobody yet — share a link or send invitations.')); ?></p>
			</section>
			<footer class="svc-page-actions" data-svc-page-actions></footer>
		</div>
<?php include __DIR__ . '/common/page-end.php'; ?>
