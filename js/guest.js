/* SurveyCheck guest — progressive enhancement only. The ballot works
 * fully without JS; this layer adds client-side validation polish,
 * idempotency keys, embed postMessage, and kiosk reset. */
(function () {
	'use strict';

	var ballot = document.querySelector('[data-svc-ballot]');
	var revealSection = null;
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
				if (revealSection) { revealSection(firstBad); }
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

		/* US-003 section pager — progressive. Without this script every
		 * section renders in order; with it, one section per page, an honest
		 * progress indicator, and submit only on the final page. */
		(function sectionPager() {
			function tr(text) {
				return (window.OC && OC.L10N) ? OC.L10N.translate('surveycheck', text) : text;
			}
			function fill(text, values) {
				var i = 0;
				return text.replace(/%s/g, function () { return String(values[i++]); });
			}
			var qlist = ballot.querySelector('.svc-qlist');
			if (!qlist) { return; }
			var items = Array.prototype.filter.call(qlist.children, function (li) {
				return li.classList && li.classList.contains('svc-q');
			});
			var groups = [];
			items.forEach(function (li) {
				var key = li.getAttribute('data-section') || '0';
				var group = null;
				for (var i = 0; i < groups.length; i++) {
					if (groups[i].key === key) { group = groups[i]; break; }
				}
				if (!group) {
					group = { key: key, items: [], title: li.getAttribute('data-section-title') || '', head: null };
					groups.push(group);
				}
				group.items.push(li);
			});
			if (groups.length < 2) { return; }

			groups.forEach(function (g, i) {
				var title = g.title !== '' ? g.title : fill(tr('Section %s'), [i + 1]);
				g.head = document.createElement('li');
				g.head.className = 'svc-ballot__section';
				var h = document.createElement('h2');
				h.textContent = title;
				var sub = document.createElement('p');
				sub.className = 'svc-muted';
				sub.textContent = fill(tr('Section %s of %s'), [i + 1, groups.length]);
				g.head.appendChild(h);
				g.head.appendChild(sub);
				qlist.insertBefore(g.head, g.items[0]);
			});

			var nav = document.createElement('nav');
			nav.className = 'svc-pager';
			nav.setAttribute('aria-label', tr('Sections'));
			var status = document.createElement('span');
			status.className = 'svc-muted';
			status.setAttribute('role', 'status');
			var back = document.createElement('button');
			back.type = 'button';
			back.className = 'svc-btn';
			back.textContent = tr('Back');
			var next = document.createElement('button');
			next.type = 'button';
			next.className = 'svc-btn svc-btn--primary';
			next.textContent = tr('Next section');
			nav.appendChild(status);
			nav.appendChild(back);
			nav.appendChild(next);
			var foot = ballot.querySelector('.svc-ballot__foot');
			if (foot && foot.parentNode === ballot) { ballot.insertBefore(nav, foot); } else { qlist.parentNode.insertBefore(nav, qlist.nextSibling); }
			var submit = foot ? foot.querySelector('button[type="submit"]') : null;

			var current = 0;
			function show(idx, focus) {
				current = Math.max(0, Math.min(idx, groups.length - 1));
				groups.forEach(function (g, i) {
					var visible = i === current;
					g.head.hidden = !visible;
					g.items.forEach(function (li) { li.hidden = !visible; });
				});
				status.textContent = fill(tr('Section %s of %s'), [current + 1, groups.length]);
				back.disabled = current === 0;
				next.hidden = current === groups.length - 1;
				if (submit) { submit.hidden = current !== groups.length - 1; }
				if (focus) {
					var target = groups[current].head.querySelector('h2');
					target.setAttribute('tabindex', '-1');
					target.focus();
				}
			}
			back.addEventListener('click', function () { show(current - 1, true); });
			next.addEventListener('click', function () {
				var bad = null;
				groups[current].items.forEach(function (li) {
					if (!bad) { bad = li.querySelector(':invalid'); }
				});
				if (bad) { bad.reportValidity(); bad.focus(); return; }
				show(current + 1, true);
			});
			revealSection = function (node) {
				for (var i = 0; i < groups.length; i++) {
					if (groups[i].items.indexOf(node) !== -1) { show(i, false); return; }
				}
			};
			show(0, false);
		})();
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
