/* SurveyCheck guest — progressive enhancement only. The ballot works
 * fully without JS; this layer adds client-side validation polish,
 * idempotency keys, embed postMessage, and kiosk reset. */
(function () {
	'use strict';

	var ballot = document.querySelector('[data-svc-ballot]');
	if (ballot) {
		// Idempotency key — retry-safe submit identity (§10.4).
		var idem = ballot.querySelector('input[name="idem_key"]');
		if (idem && idem.value === '') {
			idem.value = 'g-' + Date.now().toString(36) + '-' +
				Math.random().toString(36).slice(2, 14);
		}

		// Field-error surfacing on invalid submits. The form carries novalidate
		// so this progressive layer, not the browser bubble, owns the inline
		// message; it must therefore prevent the invalid POST explicitly.
		ballot.addEventListener('submit', function (ev) {
			ballot.querySelectorAll('.svc-field-error').forEach(function (el) {
				el.hidden = true;
				el.textContent = '';
			});
			ballot.querySelectorAll('[aria-invalid="true"]').forEach(function (el) {
				el.removeAttribute('aria-invalid');
			});
			var firstBad = null;
			ballot.querySelectorAll('li.svc-q').forEach(function (q) {
				var bad = q.querySelector(':invalid');
				var message = bad ? (bad.validationMessage || 'Required') : '';
				var badInputs = bad ? [bad] : [];
				var choiceGroup = q.querySelector('[data-svc-suggest-choice="1"]');
				if (!bad && choiceGroup) {
					var inputs = Array.prototype.slice.call(choiceGroup.querySelectorAll('input[type="checkbox"], input[type="radio"]'));
					var checked = inputs.filter(function (input) { return input.checked; });
					var required = choiceGroup.getAttribute('data-svc-required') === '1';
					var mode = choiceGroup.getAttribute('data-svc-vote-mode');
					if (mode === 'single' && ((required && checked.length === 0) || checked.length > 1)) {
						message = choiceGroup.getAttribute('data-svc-error-single') || 'Choose exactly one option.';
						badInputs = inputs;
					} else if (mode === 'multi' && required && checked.length === 0) {
						message = choiceGroup.getAttribute('data-svc-error-multi') || 'Choose at least one option.';
						badInputs = inputs;
					}
				}
				if (message !== '') {
					var err = q.querySelector('.svc-field-error');
					if (err) {
						err.hidden = false;
						err.textContent = message;
					}
					badInputs.forEach(function (input) {
						input.setAttribute('aria-invalid', 'true');
					});
					if (!firstBad) { firstBad = q; }
				}
			});
			if (firstBad) {
				ev.preventDefault();
				firstBad.scrollIntoView({ block: 'center', behavior: 'smooth' });
			} else {
				// UX-4 honest submit: disable + busy state while the POST runs;
				// the idem_key dedupes retries server-side regardless.
				var submit = ballot.querySelector('button[type="submit"]');
				if (submit) {
					submit.disabled = true;
					submit.setAttribute('aria-busy', 'true');
					submit.dataset.svcLabel = submit.textContent;
					submit.textContent = submit.dataset.svcLabel + '…';
				}
			}
		});

		/* US-023 pause/resume — browser-only draft (sessionStorage), keyed by
		 * this ballot's submit URL. Never sent to the server; anonymous
		 * answers stay unlinked. Cleared on successful submit navigation. */
		var draftKey = 'svc-gdraft-' + (ballot.getAttribute('action') || location.pathname);
		var fields = ballot.querySelectorAll('input[name^="answers["], textarea[name^="answers["], select[name^="answers["]');
		try {
			var saved = JSON.parse(sessionStorage.getItem(draftKey) || 'null');
			var prefilled = ballot.querySelector('input[name^="answers["]:checked') !== null
				|| Array.prototype.some.call(fields, function (f) {
					return f.type !== 'checkbox' && f.type !== 'radio' && f.value !== '';
				});
			if (saved && !prefilled) {
				fields.forEach(function (f) {
					var v = saved[f.name];
					if (v === undefined) { return; }
					if (f.name.slice(-2) === '[]') {
						f.checked = v.indexOf(f.value) !== -1;
					} else if (f.type === 'checkbox' || f.type === 'radio') {
						f.checked = v === f.value;
					} else {
						f.value = v;
					}
				});
			}
		} catch (e) { /* private mode / storage denied */ }
		ballot.addEventListener('change', function () {
			var data = {};
			fields.forEach(function (f) {
				var isList = f.name.slice(-2) === '[]';
				if (f.type === 'checkbox' || f.type === 'radio') {
					if (!f.checked) { return; }
					if (isList) {
						(data[f.name] = data[f.name] || []).push(f.value);
					} else {
						data[f.name] = f.value;
					}
				} else if (f.value !== '') {
					data[f.name] = f.value;
				}
			});
			try { sessionStorage.setItem(draftKey, JSON.stringify(data)); } catch (e) { /* noop */ }
		});
		ballot.addEventListener('submit', function (ev) {
			if (ev.defaultPrevented) { return; }
			try { sessionStorage.removeItem(draftKey); } catch (e) { /* noop */ }
		});
	}

	// Embed contract (§10.10): report height + submit state to parent —
	// the PARENT enforces origin custody; we just emit.
	if (window.parent !== window && /[?&]embed=1/.test(location.search)) {
		var post = function (type, data) {
			window.parent.postMessage(Object.assign({ svc: type }, data || {}), '*');
		};
		var report = function () {
			post('svc-height', { height: document.documentElement.scrollHeight });
		};
		report();
		if (window.ResizeObserver) {
			new ResizeObserver(report).observe(document.body);
		}
		var form = document.querySelector('form');
		if (form) {
			form.addEventListener('submit', function (ev) {
				if (!ev.defaultPrevented) { post('svc-submitting'); }
			});
		}
	}
})();
