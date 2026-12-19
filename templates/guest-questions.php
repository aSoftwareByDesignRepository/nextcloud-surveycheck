<?php
/**
 * Shared ballot question list — used by guest-ballot (link/invite) and
 * guest-code (voting-code entry renders the ballot in the same form so
 * the voter enters code + answers in one step, NN-17 uniform outcome).
 *
 * Params: questions[]
 * @var \OCP\IL10N $l
 * @var array $_
 */
$questions = (array)($_['questions'] ?? []);
$req = $l->t('(required)');
// Section grouping for the US-003 pager: guest.js enhances this into one
// section per page; without JS every section renders in order.
$sectionSeq = 0;
$lastSectionKey = null;
?>
		<ol class="svc-qlist">
			<?php foreach ($questions as $q):
				$qid = (int)$q['id']; $type = (string)$q['type']; $pl = (array)$q['payload'];
				$initial = (array)($_['initial_answers'][$qid] ?? []);
				$required = !empty($q['required']);
				$sectionKey = (string)($q['section'] ?? '0');
				if ($sectionKey !== $lastSectionKey) { $sectionSeq++; $lastSectionKey = $sectionKey; } ?>
			<li class="svc-q" id="q_<?php p($qid); ?>" data-svc-qtype="<?php p($type); ?>"
				data-section="<?php p((string)$sectionSeq); ?>"
				data-section-title="<?php p((string)($q['section_title'] ?? '')); ?>">
				<?php if ($type === 'info'): ?>
					<div class="svc-q__info"><?php print_unescaped((string)($q['info_html'] ?? '')); ?></div>
					<?php continue; ?>
				<?php endif; ?>

				<fieldset class="svc-q__body">
					<legend class="svc-q__title">
						<span class="svc-q__text"><?php p((string)$q['title']); ?></span>
						<?php if ($required): ?><span class="svc-q__req" aria-hidden="true"><?php p($req); ?></span><?php endif; ?>
					</legend>
					<?php if ((string)($q['help'] ?? '') !== ''): ?>
						<p class="svc-q__help" id="q_<?php p($qid); ?>_help"><?php p((string)$q['help']); ?></p>
					<?php endif; ?>

					<?php if ($type === 'single'): ?>
						<?php if (($pl['render'] ?? 'radio') === 'dropdown'): ?>
							<select class="svc-input" name="answers[<?php p($qid); ?>][option_id]" aria-label="<?php p((string)$q['title']); ?>" <?php echo $required ? 'required' : ''; ?>>
								<option value=""><?php p($l->t('Please choose')); ?></option>
								<?php foreach ((array)$pl['options'] as $o): ?>
									<option value="<?php p((string)$o['id']); ?>" <?php echo ($initial['option_id'] ?? null) === (string)$o['id'] ? 'selected' : ''; ?>><?php p((string)$o['text']); ?></option>
								<?php endforeach; ?>
							</select>
						<?php else: ?>
							<div class="svc-choices" role="radiogroup">
								<?php foreach ((array)$pl['options'] as $o): ?>
								<label class="svc-choice">
									<input type="radio" name="answers[<?php p($qid); ?>][option_id]"
										value="<?php p((string)$o['id']); ?>" <?php echo ($initial['option_id'] ?? null) === (string)$o['id'] ? 'checked' : ''; ?> <?php echo $required ? 'required' : ''; ?>>
									<span class="svc-choice__label"><?php p((string)$o['text']); ?></span>
								</label>
								<?php endforeach; ?>
							</div>
						<?php endif; ?>
						<?php if (!empty($pl['other_free_text'])): ?>
							<input class="svc-input" type="text" name="answers[<?php p($qid); ?>][other]"
								aria-label="<?php p($l->t('Other (please specify)')); ?>"
								placeholder="<?php p($l->t('Other (please specify)')); ?>" maxlength="500">
						<?php endif; ?>

					<?php elseif ($type === 'multi'): ?>
						<div class="svc-choices">
							<?php foreach ((array)$pl['options'] as $o): ?>
							<label class="svc-choice">
								<input type="checkbox" name="answers[<?php p($qid); ?>][option_ids][]"
									value="<?php p((string)$o['id']); ?>" <?php echo in_array((string)$o['id'], (array)($initial['option_ids'] ?? []), true) ? 'checked' : ''; ?>>
								<span class="svc-choice__label"><?php p((string)$o['text']); ?></span>
							</label>
							<?php endforeach; ?>
						</div>

					<?php elseif ($type === 'rating' || $type === 'nps'): ?>
						<?php $min = $type === 'nps' ? 0 : (int)($pl['min'] ?? 1);
							$max = $type === 'nps' ? 10 : (int)($pl['max'] ?? 5); ?>
						<div class="svc-scale" role="radiogroup" aria-label="<?php p((string)$q['title']); ?>">
							<?php for ($i = $min; $i <= $max; $i++): ?>
							<label class="svc-scale__item">
								<input type="radio" name="answers[<?php p($qid); ?>][value]"
									value="<?php p($i); ?>" <?php echo $required ? 'required' : ''; ?>>
								<span class="svc-scale__num"><?php p($i); ?></span>
							</label>
							<?php endfor; ?>
						</div>
						<?php $low = (string)($pl['labels']['low'] ?? $pl['labels']['detractor'] ?? '');
							$high = (string)($pl['labels']['high'] ?? $pl['labels']['promoter'] ?? '');
							if ($low !== '' || $high !== ''): ?>
						<div class="svc-scale__labels">
							<span><?php p($low); ?></span><span><?php p($high); ?></span>
						</div>
						<?php endif; ?>

					<?php elseif ($type === 'likert'): ?>
						<div class="svc-likert-wrap">
							<table class="svc-table svc-table--responsive svc-likert">
								<thead><tr>
									<th scope="col"><span class="svc-sr-only"><?php p($l->t('Statement')); ?></span></th>
									<?php foreach ((array)$pl['scale'] as $s): ?>
										<th scope="col" class="svc-likert__col"><?php p((string)$s['text']); ?></th>
									<?php endforeach; ?>
								</tr></thead>
								<tbody>
								<?php foreach ((array)$pl['rows'] as $r): ?>
									<tr>
										<th scope="row" class="svc-likert__row"><?php p((string)$r['text']); ?></th>
										<?php foreach ((array)$pl['scale'] as $s): ?>
										<td class="svc-likert__cell" data-label="<?php p((string)$s['text']); ?>">
											<label class="svc-likert__pick">
												<input type="radio"
													name="answers[<?php p($qid); ?>][rows][<?php p((string)$r['id']); ?>]"
													value="<?php p((string)$s['id']); ?>" required>
												<span class="svc-sr-only"><?php p((string)$s['text']); ?></span>
											</label>
										</td>
										<?php endforeach; ?>
									</tr>
								<?php endforeach; ?>
								</tbody>
							</table>
						</div>

					<?php elseif ($type === 'text_short'): ?>
						<input class="svc-input" type="text" name="answers[<?php p($qid); ?>][text]"
							aria-label="<?php p((string)$q['title']); ?>"
							maxlength="<?php p((string)($pl['max_len'] ?? 500)); ?>"
							placeholder="<?php p((string)($pl['placeholder'] ?? '')); ?>"
							<?php echo $required ? 'required' : ''; ?>>

					<?php elseif ($type === 'text_long'): ?>
						<textarea class="svc-input svc-input--area" name="answers[<?php p($qid); ?>][text]"
							aria-label="<?php p((string)$q['title']); ?>"
							maxlength="<?php p((string)($pl['max_len'] ?? 5000)); ?>" rows="5"
							<?php echo $required ? 'required' : ''; ?>></textarea>

					<?php elseif ($type === 'date'): ?>
						<input class="svc-input" type="<?php echo !empty($pl['include_time']) ? 'datetime-local' : 'date'; ?>"
							aria-label="<?php p((string)$q['title']); ?>"
							name="answers[<?php p($qid); ?>][date]"
							<?php if (isset($pl['min_date'])): ?> min="<?php p($pl['min_date']); ?>"<?php endif; ?>
							<?php if (isset($pl['max_date'])): ?> max="<?php p($pl['max_date']); ?>"<?php endif; ?>
							<?php echo $required ? 'required' : ''; ?>>

					<?php elseif ($type === 'suggest_choice'): ?>
						<?php $suggestCfg = (array)($pl['suggest'] ?? []);
							$singlePick = (string)($suggestCfg['vote_mode'] ?? 'multi') === 'single'; ?>
						<p class="svc-q__help"><?php p($singlePick ? $l->t('Choose one option.') : $l->t('Choose one or more options.')); ?></p>
						<div class="svc-choices"
							data-svc-suggest-choice="1"
							data-svc-vote-mode="<?php p($singlePick ? 'single' : 'multi'); ?>"
							data-svc-required="<?php echo $required ? '1' : '0'; ?>"
							data-svc-error-single="<?php p($l->t('Choose exactly one option.')); ?>"
							data-svc-error-multi="<?php p($l->t('Choose at least one option.')); ?>">
							<?php foreach ((array)($q['approved_options'] ?? []) as $o): ?>
							<label class="svc-choice">
								<input type="<?php echo $singlePick ? 'radio' : 'checkbox'; ?>" name="answers[<?php p($qid); ?>][option_ids][]"
									value="<?php p((string)$o['id']); ?>" <?php echo in_array((string)$o['id'], (array)($initial['option_ids'] ?? []), true) ? 'checked' : ''; ?> <?php echo $singlePick && $required ? 'required' : ''; ?>>
								<span class="svc-choice__label"><?php p((string)$o['text']); ?>
									<?php if (!empty($o['organizer_set'])): ?>
										<small class="svc-choice__seed">(<?php p($l->t('Set by the organizer')); ?>)</small>
									<?php endif; ?>
								</span>
							</label>
							<?php endforeach; ?>
						</div>

					<?php elseif ($type === 'suggest_schedule'): ?>
						<div class="svc-likert-wrap">
							<table class="svc-table svc-table--responsive svc-likert">
								<thead><tr>
									<th scope="col"><?php p($l->t('Option')); ?></th>
									<th scope="col" class="svc-likert__col"><?php p($l->t('Yes')); ?></th>
									<th scope="col" class="svc-likert__col"><?php p($l->t('If needed')); ?></th>
									<th scope="col" class="svc-likert__col"><?php p($l->t('No')); ?></th>
								</tr></thead>
								<tbody>
								<?php foreach ((array)($q['approved_options'] ?? []) as $o): ?>
									<tr>
										<th scope="row" class="svc-likert__row">
											<?php p((string)($o['date'] ?? $o['text'])); ?>
											<?php if (!empty($o['organizer_set'])): ?>
												<small class="svc-choice__seed">(<?php p($l->t('Set by the organizer')); ?>)</small>
											<?php endif; ?>
										</th>
										<?php foreach (['yes', 'ifneeded', 'no'] as $state): ?>
										<td class="svc-likert__cell" data-label="<?php p($state === 'yes' ? $l->t('Yes') : ($state === 'ifneeded' ? $l->t('If needed') : $l->t('No'))); ?>">
											<label class="svc-likert__pick">
												<input type="radio"
													name="answers[<?php p($qid); ?>][votes][<?php p((string)$o['id']); ?>]"
													value="<?php p($state); ?>" required>
												<span class="svc-sr-only"><?php p($l->t(ucfirst($state === 'ifneeded' ? 'If needed' : $state))); ?></span>
											</label>
										</td>
										<?php endforeach; ?>
									</tr>
								<?php endforeach; ?>
								</tbody>
							</table>
						</div>

					<?php elseif ($type === 'consent'): ?>
						<label class="svc-choice svc-choice--consent">
							<input type="checkbox" name="answers[<?php p($qid); ?>][accepted]" value="1" required>
							<span class="svc-choice__label"><?php p((string)($pl['text'] ?? '')); ?></span>
						</label>
					<?php endif; ?>

					<p class="svc-field-error" id="q_<?php p($qid); ?>_error" hidden></p>
				</fieldset>
			</li>
			<?php endforeach; ?>
		</ol>
