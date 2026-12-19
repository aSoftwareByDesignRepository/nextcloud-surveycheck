/* SurveyCheck page hydration — mounts per-page behavior on the synced
 * kernel (window.SVC). Server templates render the skeleton + landmarks;
 * this fills content via the JSON API. */
(function () {
	'use strict';
	if (!window.SVC) { return; }
	var root = document.getElementById('app-content');
	if (!root) { return; }
	var page = root.getAttribute('data-svc-page');
	var S = window.SVC;
	var t = S.t;

	function fail(e) { S.handleError ? S.handleError(e) : S.toast('error', (e && e.message) || t('Error')); }

	/* The synced config-transfer pack expects the family API/Messaging
	 * globals. SurveyCheck's kernel is window.SVC, so provide the narrow
	 * transfer-only bridge here (pages.js is registered before transfer.js
	 * on the settings page). Paths intentionally include /api because that
	 * is the synced pack contract. */
	(function installTransferBridge() {
		function requestToken() {
			if (window.OC && OC.requestToken) { return OC.requestToken; }
			if (window.oc_requestToken) { return window.oc_requestToken; }
			var meta = document.querySelector('meta[name="requesttoken"]');
			var input = document.getElementById('requesttoken');
			var holder = document.querySelector('[data-requesttoken]');
			var token = (meta && meta.getAttribute('content')) || (input && input.value)
				|| (holder && holder.getAttribute('data-requesttoken')) || '';
			if (window.OC && !OC.requestToken && token !== '') {
				try { OC.requestToken = token; } catch (e) { /* read-only OC shim — direct calls use token */ }
			}
			return token;
		}
		requestToken();
		function parse(resp) {
			return resp.json().catch(function () { return null; }).then(function (j) {
				if (!resp.ok || (j && (j.ok === false || j.success === false))) {
					var errObj = j && j.error;
					var ctx = (j && (j.context !== undefined ? j.context : j.data)) || {};
					throw {
						code: (errObj && (errObj.code || errObj)) || 'SERVER_ERROR',
						context: (ctx && typeof ctx === 'object') ? ctx : {}
					};
				}
				return j && Object.prototype.hasOwnProperty.call(j, 'data') ? j.data : j;
			});
		}
		function url(path) {
			return S.appBase() + path;
		}
		window.SurveyCheckApi = {
			url: url,
			get: function (path, params) {
				var u = url(path);
				if (params) {
					var q = Object.keys(params)
						.filter(function (k) { return params[k] !== undefined && params[k] !== null; })
						.map(function (k) { return encodeURIComponent(k) + '=' + encodeURIComponent(params[k]); })
						.join('&');
					if (q) { u += '?' + q; }
				}
				return fetch(u, { credentials: 'same-origin' }).then(parse);
			},
			post: function (path, body) {
				return fetch(url(path), {
					method: 'POST', credentials: 'same-origin',
					headers: { 'Content-Type': 'application/json', requesttoken: requestToken() },
					body: JSON.stringify(body || {})
				}).then(parse);
			},
			upload: function (path, file, extra) {
				var fd = new FormData();
				fd.append('file', file);
				if (extra) {
					Object.keys(extra).forEach(function (k) { fd.append(k, extra[k]); });
				}
				return fetch(url(path), {
					method: 'POST', credentials: 'same-origin',
					headers: { requesttoken: requestToken() },
					body: fd
				}).then(parse);
			}
		};
		function mirrorLive(text) {
			var live = document.getElementById('svc-transfer-result-live');
			if (live) { live.textContent = text; }
		}
		window.SurveyCheckMessaging = {
			alert: function (text) {
				mirrorLive(text);
				if (S.toast) { S.toast('error', text); }
			},
			polite: function (text) {
				mirrorLive(text);
				if (S.toast) { S.toast('success', text); }
			}
		};
	})();


	/* ---------- directory picker (NC core collaborator search) ----------
	 * Users/groups/circles come from the core OCS autocomplete endpoint —
	 * a real directory picker, never raw uid typing. */
	var dirSeq = 0;
	function directorySearch(term, signal, sources) {
		var typeMap = { users: 0, groups: 1, circles: 7 };
		var qs = '?search=' + encodeURIComponent(term)
			+ '&itemType=svc&itemId=0&limit=8'
			+ (sources || ['users', 'groups']).map(function (s) {
				return '&shareTypes[]=' + typeMap[s];
			}).join('');
		var root = (window.OC && OC.getRootPath) ? OC.getRootPath() : '';
		return fetch(root + '/ocs/v2.php/core/autocomplete/get' + qs, {
			headers: { 'OCS-APIREQUEST': 'true', 'Accept': 'application/json' },
			credentials: 'same-origin', signal: signal
		}).then(function (res) {
			return res.json().catch(function () { return {}; });
		}).then(function (body) {
			var rows = ((body.ocs || {}).data) || [];
			return rows.map(function (row) {
				var type = row.source === 'users' ? 'user' : (row.source === 'groups' ? 'group' : 'circle');
				return {
					// picker dedupes on id — prefix the type so a group gid
					// can never shadow a user uid with the same string
					id: type + ':' + row.id,
					rawId: String(row.id),
					type: type,
					source: row.source,
					label: row.label + (row.subline ? ' · ' + row.subline : '')
				};
			});
		});
	}

	/**
	 * directoryPicker(labelText, sources) → { node, picker, onPick }.
	 * Chips stage the selection; onPick fires per chosen item.
	 */
	function directoryPicker(labelText, sources) {
		var inputId = 'svc-dir-' + (++dirSeq);
		var input = S.el('input', {
			'class': 'svc-input', type: 'search', id: inputId,
			role: 'combobox', 'aria-expanded': 'false', 'aria-autocomplete': 'list',
			'aria-controls': inputId + '-results', autocomplete: 'off',
			placeholder: t('Type a name…')
		});
		var results = S.el('ul', {
			'class': 'svc-picker__results', role: 'listbox',
			id: inputId + '-results', hidden: true
		});
		var chips = S.el('div', { 'class': 'svc-picker__chips', role: 'list' });
		var node = S.el('div', { 'class': 'svc-picker svc-field' }, [
			S.el('label', { 'class': 'svc-label', 'for': inputId, text: labelText }),
			chips, input, results
		]);
		var pickCbs = [];
		var picker = S.initPicker({
			input: input, results: results, chips: chips,
			search: function (term, signal) { return directorySearch(term, signal, sources); },
			onChange: function () {
				var sel = picker.getSelected();
				if (sel.length) {
					pickCbs.forEach(function (cb) { cb(sel[sel.length - 1]); });
				}
			}
		});
		return {
			node: node,
			picker: picker,
			onPick: function (cb) { pickCbs.push(cb); }
		};
	}

	function aggregateLabel(q, id) {
		var labels = q.option_labels || {};
		return labels[String(id)] || String(id);
	}

	function appendTable(body, headings, rows) {
		var thead = S.el('thead', {}, [S.el('tr', {}, headings.map(function (h) {
			return S.el('th', { scope: 'col', text: h });
		}))]);
		var tbody = S.el('tbody', {}, rows.map(function (row) {
			return S.el('tr', {}, row.map(function (cell, i) {
				return S.el(i === 0 ? 'th' : 'td', i === 0
					? { scope: 'row', text: String(cell) }
					: { 'data-cell': headings[i], text: String(cell) });
			}));
		}));
		body.appendChild(S.el('table', { 'class': 'svc-table svc-table--cards' }, [thead, tbody]));
	}

	function renderAggregate(q, body) {
		var a = q.aggregate || {};
		if (Array.isArray(a.texts)) {
			body.appendChild(S.el('p', { 'class': 'svc-muted', text: t('%s responses', [a.count || a.texts.length]) }));
			body.appendChild(S.el('ul', { 'class': 'svc-card-stack' }, a.texts.slice(0, 10).map(function (text) {
				return S.el('li', { 'class': 'svc-entity-card' }, [S.el('p', { text: text })]);
			})));
			return;
		}
		if (a.counts && typeof a.counts === 'object') {
			var rows = Object.keys(a.counts).map(function (id) {
				return [aggregateLabel(q, id), a.counts[id], ((a.pct || {})[id] !== undefined ? (a.pct[id] + '%') : '–')];
			});
			appendTable(body, [t('Answer'), t('Votes'), t('Share')], rows);
			if (Array.isArray(a.others) && a.others.length) {
				body.appendChild(S.el('p', { 'class': 'svc-muted', text: t('Other answers: %s', [a.others.length]) }));
			}
			return;
		}
		if (a.tally && typeof a.tally === 'object') {
			if (a.winner_option_id) {
				body.appendChild(S.el('p', { 'class': 'svc-result__winner', text:
					t('Winner: %s', [aggregateLabel(q, a.winner_option_id)]) }));
			}
			appendTable(body, [t('Option'), t('Yes'), t('If needed'), t('No'), t('Score')], Object.keys(a.tally).map(function (id) {
				var tally = a.tally[id] || {};
				return [aggregateLabel(q, id), tally.yes || 0, tally.ifneeded || 0, tally.no || 0,
					(a.scores || {})[id] !== undefined ? a.scores[id] : '–'];
			}));
			return;
		}
		if (a.matrix && typeof a.matrix === 'object') {
			appendTable(body, [t('Statement'), t('Mean'), t('Answers')], Object.keys(a.matrix).map(function (rowId) {
				var row = a.matrix[rowId] || {};
				var count = 0;
				Object.values(row.counts || {}).forEach(function (n) { count += n; });
				return [aggregateLabel(q, rowId), row.mean === null || row.mean === undefined ? '–' : row.mean, count];
			}));
			return;
		}
		if (a.histogram && typeof a.histogram === 'object') {
			var summary = [];
			if (typeof a.n === 'number') { summary.push(t('%s responses', [a.n])); }
			if (typeof a.mean === 'number') { summary.push(t('mean %s', [a.mean])); }
			if (typeof a.median === 'number') { summary.push(t('median %s', [a.median])); }
			if (typeof a.nps === 'number') { summary.push(t('NPS %s', [a.nps])); }
			if (summary.length) {
				body.appendChild(S.el('p', { 'class': 'svc-muted', text: summary.join(' · ') }));
			}
			appendTable(body, [t('Value'), t('Responses')], Object.keys(a.histogram).map(function (key) {
				return [key, a.histogram[key]];
			}));
			return;
		}
		if (typeof a.granted === 'number' && typeof a.count === 'number') {
			var pct = a.count > 0 ? Math.round(100 * a.granted / a.count) : 0;
			body.appendChild(S.el('p', { text: t('%s of %s consented (%s%)', [a.granted, a.count, pct]) }));
			return;
		}
		if (typeof a.count === 'number' || typeof a.n === 'number') {
			body.appendChild(S.el('p', { 'class': 'svc-muted', text: t('%s responses', [a.count || a.n || 0]) }));
		}
	}

	/** Inline error state with an honest retry for list surfaces (§9.3). */
	function retryPanel(host, message) {
		if (!host) { return; }
		host.innerHTML = '';
		host.appendChild(S.el('li', { 'class': 'svc-empty' }, [
			S.el('span', { text: message }),
			S.el('button', {
				'class': 'svc-btn svc-btn--secondary', type: 'button',
				onclick: function () { location.reload(); }
			}, [t('Retry')])
		]));
	}

	/* Shared human labels for stored enum values. Unknown values fall through
	   verbatim so a new backend state stays visible instead of silently blank. */
	function refTypeLabel(v) {
		var map = { assign: t('Assignment'), invite: t('Invitation'), open: t('Open link'), code: t('Voting code') };
		return map[v] || v || '—';
	}
	function waveText(v) {
		var map = { pilot: t('Pilot'), full: t('Full') };
		return map[v] || v || '—';
	}
	function surveyStatusLabel(v) {
		var map = { draft: t('Draft'), scheduled: t('Scheduled'), open: t('Open'), closed: t('Closed'), archived: t('Archived') };
		return map[v] || v || '—';
	}
	function participationStatusLabel(v) {
		var map = {
			pending: t('Pending'), sent: t('Sent'), answered: t('Answered'),
			declined: t('Declined'), send_failed: t('Send failed'), bounced: t('Bounced'),
			unsubscribed: t('Unsubscribed'), unused: t('Unused'), used: t('Used'), revoked: t('Revoked')
		};
		return map[v] || v || '—';
	}
	function poolStatusLabel(v) {
		var map = { pending: t('Awaiting review'), approved: t('Approved'), removed: t('Removed'), merged: t('Merged') };
		return map[v] || v || '—';
	}

	var PAGES = {
		surveys: function () {
			var todoList = document.querySelector('[data-svc-todo-list]');
			var mineList = document.querySelector('[data-svc-survey-list]');
			var empty = document.querySelector('[data-svc-survey-empty]');

			function badge(status) {
				var map = { draft: 'muted', scheduled: 'info', open: 'success', closed: 'warning', archived: 'muted' };
				return S.badge(map[status] || 'muted', surveyStatusLabel(status));
			}

			Promise.all([S.api('/my'), S.api('/surveys')]).then(function (rs) {
				var my = rs[0] || {}, mine = rs[1] || {};
				var todoEmpty = document.querySelector('[data-svc-todo-empty]');
				if (todoEmpty) { todoEmpty.hidden = (my.surveys || []).length !== 0; }
				(my.surveys || []).forEach(function (s) {
					var a = S.el('a', { 'class': 'svc-entity-card__link', href: S.appBase() + '/answer/' + s.participation_id },
						[S.el('strong', { text: s.title }), S.el('span', {
							'class': 'svc-muted',
							text: s.due_at ? ' · ' + t('Due') + ' ' + S.fmtDate(s.due_at) : ''
						})]);
					todoList.appendChild(S.el('li', { 'class': 'svc-entity-card' }, [a]));
				});
				var rows = mine.surveys || [];
				var compareBtn = document.querySelector('[data-svc-compare]');
				var filterWrap = document.querySelector('[data-svc-survey-filters-wrap]');
				var filterBar = document.querySelector('[data-svc-survey-filters]');
				var statusFilter = 'all';
				var selected = {};
				function refreshCompare() {
					if (compareBtn) { compareBtn.disabled = Object.keys(selected).length < 2; }
				}
				/* §9.1: the list is a recipe-B quick-filter surface (the synced
				   view-components pillGroup owns roving tabindex + arrow keys).
				   One filter mechanism replaces the old archived checkbox. */
				function buildFilterPills() {
					if (!filterBar) { return; }
					var counts = { all: rows.length };
					rows.forEach(function (s) { counts[s.status] = (counts[s.status] || 0) + 1; });
					[['all', t('All')], ['open', t('Open')], ['draft', t('Draft')],
						['scheduled', t('Scheduled')], ['closed', t('Closed')],
						['archived', t('Archived')]].forEach(function (pair) {
						if (pair[0] !== 'all' && !counts[pair[0]]) { return; }
						filterBar.appendChild(S.el('button', {
							type: 'button', 'class': 'svc-filter', 'data-value': pair[0],
							'aria-pressed': pair[0] === 'all' ? 'true' : 'false'
						}, [pair[1] + ' (' + counts[pair[0]] + ')']));
					});
					if (filterWrap) { filterWrap.hidden = rows.length < 2; }
					if (window.CheckViewComponents && typeof window.CheckViewComponents.pillGroup === 'function') {
						window.CheckViewComponents.pillGroup(filterBar, function (value) {
							statusFilter = value || 'all';
							renderRows();
						});
					} else {
						filterBar.addEventListener('click', function (ev) {
							var b = ev.target.closest('button[data-value]');
							if (!b) { return; }
							statusFilter = b.getAttribute('data-value');
							Array.prototype.forEach.call(filterBar.querySelectorAll('button'), function (x) {
								x.setAttribute('aria-pressed', x === b ? 'true' : 'false');
							});
							renderRows();
						});
					}
				}
				function renderRows() {
					mineList.innerHTML = '';
					var visible = rows.filter(function (s) {
						return statusFilter === 'all' || s.status === statusFilter;
					});
					if (empty) {
						empty.hidden = visible.length !== 0;
						if (visible.length === 0) {
							empty.textContent = rows.length === 0
								? t('No surveys yet. Create your first one.')
								: t('No surveys match this filter.');
						}
					}
					visible.forEach(function (s) {
						var cb = S.el('input', { type: 'checkbox', 'class': 'svc-compare',
							value: String(s.id), checked: selected[String(s.id)] === true,
							'aria-label': t('Select %s for comparison', [s.title]) });
						cb.addEventListener('change', function () {
							if (cb.checked) { selected[String(s.id)] = true; }
							else { delete selected[String(s.id)]; }
							refreshCompare();
						});
						var card = S.el('li', { 'class': 'svc-entity-card' }, [
							S.el('div', { 'class': 'svc-entity-card__main' }, [
								S.el('a', { 'class': 'svc-entity-card__title', href: S.appBase() + '/surveys/' + s.id + '/edit', text: s.title }),
								S.el('span', { 'class': 'svc-muted', text: s.response_count + ' ' + t('responses') })
							]),
							S.el('div', { 'class': 'svc-entity-card__meta' }, [cb, badge(s.status)])
						]);
						mineList.appendChild(card);
					});
					refreshCompare();
				}
				buildFilterPills();
				renderRows();
				if (compareBtn) {
					compareBtn.addEventListener('click', function () {
						var ids = Object.keys(selected);
						if (ids.length < 2) { return; }
						var body = S.el('div', {});
						body.appendChild(S.el('p', { 'class': 'svc-muted', text: t('Loading…') }));
						S.openDialog({ title: t('Compare surveys'), body: body, wide: true, submitLabel: t('Done') });
						S.api('/aggregate?ids=' + ids.join(',')).then(function (r) {
							body.innerHTML = '';
							(((r.aggregate || {}).questions) || []).forEach(function (q) {
								var card2 = S.el('div', { 'class': 'svc-result__body' });
								if (q.suppressed) {
									card2.appendChild(S.el('p', { 'class': 'svc-muted',
										text: t('Too few responses to show results safely (needs at least 5).') }));
								} else {
									renderAggregate(q, card2);
								}
								body.appendChild(S.el('section', {}, [S.el('h3', { text: q.title }), card2]));
							});
						}).catch(function (e) {
							body.innerHTML = '';
							body.appendChild(S.el('p', { 'class': 'svc-muted',
								text: (e && e.message) || t('Error') }));
						});
					});
				}
			}).catch(function (e) {
				fail(e);
				retryPanel(mineList, t('Couldn’t load your surveys.'))
			});

			var btn = document.querySelector('[data-svc-new-survey]');
			if (btn) {
				btn.addEventListener('click', function () {
					var TEMPLATE_NAMES = {
						enps: t('Employee NPS (eNPS)'),
						csat: t('Customer satisfaction (CSAT)'),
						nps: t('Net Promoter Score (NPS)'),
						'event-feedback': t('Event feedback'),
						'onboarding-pulse': t('Onboarding pulse'),
						exit: t('Exit survey'),
						'scheduling-poll': t('Scheduling poll'),
						'suggestion-box': t('Suggestion box')
					};
					S.api('/templates').then(function (r) {
						var templates = r.templates || [];
						var sel = S.el('select', { 'class': 'svc-input', name: 'template_key', id: 'svc-new-tpl' }, [
							S.el('option', { value: '', text: t('Blank survey') })
						]);
						templates.forEach(function (tpl) {
							sel.appendChild(S.el('option', {
								value: tpl.key,
								text: TEMPLATE_NAMES[tpl.key] || tpl.name
							}));
						});
						var title = S.el('input', {
							'class': 'svc-input', type: 'text', name: 'title',
							id: 'svc-new-title', required: true, maxlength: '200'
						});
						sel.addEventListener('change', function () {
							var opt = sel.options[sel.selectedIndex];
							if (opt && opt.value !== '') { title.value = opt.text; }
						});
						var dlg = S.openDialog({
							title: t('New survey'),
							body: S.el('div', { 'class': 'svc-form-grid' }, [
								S.el('div', { 'class': 'svc-field' }, [
									S.el('label', { 'class': 'svc-label', 'for': 'svc-new-tpl', text: t('Start from') }),
									sel
								]),
								S.el('div', { 'class': 'svc-field' }, [
									S.el('label', { 'class': 'svc-label', 'for': 'svc-new-title', text: t('Survey title') }),
									title
								])
							]),
							submitLabel: t('Create'),
							onSubmit: function (fd) {
								var v = String(fd.get('title') || '').trim();
								if (v === '') {
									S.markFieldError(title, t('Enter a survey title'));
									title.focus();
									return false;
								}
								var payload = { title: v };
								var tk = String(fd.get('template_key') || '');
								if (tk !== '') { payload.template_key = tk; }
								return S.api('/surveys', { method: 'POST', json: payload }).then(function (r) {
									location.href = S.appBase() + '/surveys/' + r.survey.id + '/edit';
								});
							}
						});
					}).catch(fail);
				});
			}
		},

		editor: function () {
			var mount = document.querySelector('[data-svc-editor]');
			var id = mount.getAttribute('data-svc-survey-id');
			var addType = mount.querySelector('[data-svc-add-type]');
			var TYPES = [
				['single', t('Single choice')], ['multi', t('Multiple choice')],
				['rating', t('Rating')], ['nps', t('NPS (0–10)')],
				['likert', t('Likert scale')], ['text_short', t('Short text')],
				['text_long', t('Long text')], ['date', t('Date')],
				['suggest_choice', t('Suggestion poll')],
				['suggest_schedule', t('Scheduling poll')],
				['info', t('Info text')], ['consent', t('Consent')]
			];
			var TYPE_LABELS = {};
			TYPES.forEach(function (ty) {
				TYPE_LABELS[ty[0]] = ty[1];
				addType.appendChild(S.el('option', { value: ty[0], text: ty[1] }));
			});
			var questions = [];
			var currentSurvey = null;
			var previewSeq = 0;

			/* UX-5 forgiving authoring: drafts autosave. Never for a published
			 * survey (that would clone on every keystroke) and never while a
			 * previous save is in flight (last write wins, no interleaving). */
			var autosaveTimer = null;
			var autosaveBusy = false;
			var autosavePending = false;
			var autosaveStatus = S.el('span', {
				'class': 'svc-muted svc-autosave-status', role: 'status', 'aria-live': 'polite'
			});
			function autosaveEligible() {
				return currentSurvey !== null && currentSurvey.status === 'draft'
					&& !((currentSurvey.response_count || 0) > 0);
			}
			function scheduleAutosave() {
				if (!autosaveEligible()) { return; }
				autosaveStatus.textContent = t('Unsaved changes…');
				window.clearTimeout(autosaveTimer);
				autosaveTimer = window.setTimeout(runAutosave, 1500);
			}
			function runAutosave() {
				if (autosaveBusy) { autosavePending = true; return; }
				if (!autosaveEligible()) { return; }
				autosaveBusy = true;
				autosaveStatus.textContent = t('Saving…');
				saveAll({ silent: true, quiet: true }).then(function (res) {
					autosaveBusy = false;
					if (res === 'saved') { autosaveStatus.textContent = t('Saved automatically'); }
					else if (res === 'invalid') { autosaveStatus.textContent = t('Not saved yet'); }
					else if (res !== 'cloned') { autosaveStatus.textContent = t('Automatic save failed — use Save.'); }
					if (autosavePending) { autosavePending = false; runAutosave(); }
				});
			}

			/* NN-04 clone-on-edit handoff: saveQuestions may legally return a
			 * new draft id. The redirect target uses this one-shot notice to
			 * make the version split explicit instead of looking like a lost edit. */
			try {
				var cloneNoticeKey = 'svc_clone_notice_' + id;
				if (sessionStorage.getItem(cloneNoticeKey) === '1') {
					sessionStorage.removeItem(cloneNoticeKey);
					mount.insertAdjacentElement('afterbegin', S.el('div', {
						'class': 'svc-panel svc-clone-notice', role: 'status'
					}, [
						S.el('h2', { text: t('New draft version created') }),
						S.el('p', { 'class': 'svc-muted', text: t('The original survey already had responses, so your question edits were moved into this new draft. The original survey and its responses are unchanged.') })
					]));
				}
			} catch (e) { /* sessionStorage can be unavailable in hardened browsers */ }

			function defaultPayload(type) {
				switch (type) {
					case 'single': return { options: [{ id: 'o1', text: t('Option 1') }, { id: 'o2', text: t('Option 2') }], other_free_text: false, render: 'radio' };
					case 'multi': return { options: [{ id: 'o1', text: t('Option 1') }, { id: 'o2', text: t('Option 2') }], min: 0, max: 2 };
					case 'rating': return { min: 1, max: 5, render: 'stars', labels: { low: '', high: '' } };
					case 'nps': return { labels: { detractor: '', promoter: '' } };
					case 'likert': return {
						rows: [{ id: 'r0', text: t('Statement') }],
						scale: [{ id: 's0', text: t('Disagree'), weight: 0 }, { id: 's1', text: t('Neutral'), weight: 1 }, { id: 's2', text: t('Agree'), weight: 2 }]
					};
					case 'text_short': return { max_len: 500, placeholder: '' };
					case 'text_long': return { max_len: 5000 };
					case 'date': return { include_time: false };
					case 'suggest_choice': return { suggest: { who: 'open', moderation: 'pre', vote_mode: 'single', max_per_respondent: 3, max_len: 120, show_suggester: 'tier', seed_options: [], pin_seed: true } };
					case 'suggest_schedule': return { suggest: { who: 'open', moderation: 'pre', vote_mode: 'three_state', max_per_respondent: 3, max_len: 120, show_suggester: 'tier', seed_options: [], pin_seed: true } };
					case 'info': return { markdown: '' };
					case 'consent': return { text: t('I agree to participate.') };
				}
				return {};
			}

			function normalizeQuestion(q) {
				return {
					id: q.id || null,
					type: q.type || 'text_short',
					title: q.title || '',
					required: !!q.required,
					help_text: q.help_text !== undefined ? (q.help_text || '') : (q.help || ''),
					section: typeof q.section === 'number' ? q.section : parseInt(q.section || '0', 10) || 0,
					section_title: q.section_title || '',
					demographic: !!q.demographic,
					// deep-copy the payload so editors mutate a working copy —
					// untouched keys round-trip verbatim into the save body.
					payload: JSON.parse(JSON.stringify(q.payload || {}))
				};
			}

			/* ---------- small form builders ---------- */

			function fieldWrap(labelText, input, hintText) {
				var wrap = S.el('div', { 'class': 'svc-field' }, [
					S.el('label', { 'for': input.id, text: labelText }),
					input
				]);
				if (hintText) {
					var hint = S.el('p', { 'class': 'svc-field__hint svc-hint', id: input.id + '_hint', text: hintText });
					input.setAttribute('aria-describedby', hint.id);
					wrap.appendChild(hint);
				}
				return wrap;
			}

			var uidSeq = 0;
			function inputNum(idPfx, value, attrs) {
				return S.el('input', Object.assign({
					'class': 'svc-input svc-input--num', type: 'number',
					id: idPfx + '-' + (++uidSeq),
					value: value === null || value === undefined ? '' : String(value)
				}, attrs || {}));
			}
			function inputText(idPfx, value, attrs) {
				return S.el('input', Object.assign({
					'class': 'svc-input', type: 'text',
					id: idPfx + '-' + (++uidSeq),
					value: value || ''
				}, attrs || {}));
			}
			function checkbox(idPfx, checked, onchange) {
				var cb = S.el('input', { type: 'checkbox', id: idPfx + '-' + (++uidSeq), checked: checked ? 'checked' : null });
				if (onchange) { cb.addEventListener('change', function () { onchange(cb.checked); }); }
				return cb;
			}
			function checkRow(idPfx, labelText, checked, onchange, hintText) {
				var cb = checkbox(idPfx, checked, onchange);
				var lab = S.el('label', { 'class': 'svc-choice svc-qedit__check', 'for': cb.id }, [
					cb,
					S.el('span', { 'class': 'svc-choice__label', text: labelText })
				]);
				var wrap = S.el('div', { 'class': 'svc-field svc-field--inline' }, [lab]);
				if (hintText) {
					wrap.appendChild(S.el('p', { 'class': 'svc-hint', text: hintText }));
				}
				return wrap;
			}
			function selectField(idPfx, options, current, onchange) {
				var sel = S.el('select', { 'class': 'svc-input', id: idPfx + '-' + (++uidSeq) });
				options.forEach(function (o) {
					sel.appendChild(S.el('option', { value: o[0], text: o[1], selected: o[0] === current || null }));
				});
				if (onchange) { sel.addEventListener('change', function () { onchange(sel.value); }); }
				return sel;
			}

			/**
			 * Editor for a list of {id, text} rows (options, likert rows/scale).
			 * Structural edits (add/remove) re-render only this sub-list via
			 * refresh() — the rest of the card keeps its focus state.
			 */
			function rowsEditor(list, opts) {
				opts = opts || {};
				var host = S.el('div', { 'class': 'svc-qedit__rows' });
				function refresh() {
					host.innerHTML = '';
					list.forEach(function (row, ri) {
						var txt = inputText('svc-row-text', row.text, {
							'aria-label': (opts.rowLabel || t('Option')) + ' ' + (ri + 1)
						});
						txt.addEventListener('input', function () { row.text = txt.value; });
						var rowEl = S.el('div', { 'class': 'svc-qedit__rowline' }, [txt]);
						if (opts.weight) {
							var w = inputNum('svc-row-weight', row.weight === undefined ? ri : row.weight, {
								'aria-label': t('Weight'), step: '1'
							});
							w.addEventListener('input', function () { row.weight = parseInt(w.value, 10) || 0; });
							rowEl.appendChild(w);
						}
						rowEl.appendChild(S.el('button', {
							'class': 'svc-btn svc-btn--icon svc-btn--small', type: 'button',
							'aria-label': t('Remove') + ' ' + (opts.rowLabel || t('Option')) + ' ' + (ri + 1),
							onclick: function () { list.splice(ri, 1); refresh(); }
						}, ['×']));
						host.appendChild(rowEl);
					});
					host.appendChild(S.el('button', {
						'class': 'svc-btn svc-btn--small', type: 'button',
						onclick: function () {
							var base = opts.idPrefix || 'o';
							var n = list.length;
							while (list.some(function (r) { return r.id === base + n; })) { n++; }
							var row = { id: base + n, text: '' };
							if (opts.weight) { row.weight = list.length; }
							list.push(row);
							refresh();
							var inputs = host.querySelectorAll('input[type="text"]');
							if (inputs.length) { inputs[inputs.length - 1].focus(); }
						}
					}, [opts.addLabel || t('Add option')]));
				}
				refresh();
				return host;
			}

			/* ---------- type-specific payload editors ---------- */

			function payloadEditor(q) {
				var p = q.payload;
				var host = S.el('div', { 'class': 'svc-qedit__payload' });
				var grid = S.el('div', { 'class': 'svc-form-grid svc-qedit__grid' });

				if (q.type === 'single' || q.type === 'multi') {
					p.options = Array.isArray(p.options) ? p.options : [];
					grid.appendChild(S.el('h3', { 'class': 'svc-qedit__sub', text: t('Options') }));
					grid.appendChild(rowsEditor(p.options, { idPrefix: 'o' }));
					if (q.type === 'single') {
						grid.appendChild(fieldWrap(t('Display as'), selectField('svc-pay-render', [
							['radio', t('Radio buttons')],
							['dropdown', t('Dropdown')]
						], p.render || 'radio', function (v) { p.render = v; })));
						grid.appendChild(checkRow('svc-pay-other', t('Allow “Other” free text'), p.other_free_text === true,
							function (v) { p.other_free_text = v; }));
					} else {
						var minIn = inputNum('svc-pay-min', p.min === undefined ? 0 : p.min, { min: '0', step: '1' });
						minIn.addEventListener('input', function () { p.min = parseInt(minIn.value, 10) || 0; });
						grid.appendChild(fieldWrap(t('Minimum selections'), minIn));
						var maxIn = inputNum('svc-pay-max', p.max === undefined ? p.options.length : p.max, { min: '1', step: '1' });
						maxIn.addEventListener('input', function () { p.max = parseInt(maxIn.value, 10) || 1; });
						grid.appendChild(fieldWrap(t('Maximum selections'), maxIn));
					}
				} else if (q.type === 'rating') {
					p.labels = p.labels || {};
					grid.appendChild(fieldWrap(t('Scale maximum'), selectField('svc-pay-max', [
						['5', '5'], ['7', '7'], ['10', '10']
					], String(p.max || 5), function (v) { p.max = parseInt(v, 10); p.min = p.min === undefined ? 1 : p.min; })));
					grid.appendChild(fieldWrap(t('Display as'), selectField('svc-pay-render', [
						['stars', t('Stars')], ['numbers', t('Numbers')]
					], p.render || 'stars', function (v) { p.render = v; })));
					var low = inputText('svc-pay-low', p.labels.low || '', { maxlength: '80' });
					low.addEventListener('input', function () { p.labels.low = low.value; });
					grid.appendChild(fieldWrap(t('Label for the low end'), low));
					var high = inputText('svc-pay-high', p.labels.high || '', { maxlength: '80' });
					high.addEventListener('input', function () { p.labels.high = high.value; });
					grid.appendChild(fieldWrap(t('Label for the high end'), high));
				} else if (q.type === 'nps') {
					p.labels = p.labels || {};
					var det = inputText('svc-pay-det', p.labels.detractor || '', { maxlength: '80' });
					det.addEventListener('input', function () { p.labels.detractor = det.value; });
					grid.appendChild(fieldWrap(t('Label for 0 (detractors)'), det));
					var pro = inputText('svc-pay-pro', p.labels.promoter || '', { maxlength: '80' });
					pro.addEventListener('input', function () { p.labels.promoter = pro.value; });
					grid.appendChild(fieldWrap(t('Label for 10 (promoters)'), pro));
				} else if (q.type === 'likert') {
					p.rows = Array.isArray(p.rows) ? p.rows : [];
					p.scale = Array.isArray(p.scale) ? p.scale : [];
					grid.appendChild(S.el('h3', { 'class': 'svc-qedit__sub', text: t('Statements (rows)') }));
					grid.appendChild(rowsEditor(p.rows, { idPrefix: 'r', rowLabel: t('Statement'), addLabel: t('Add statement') }));
					grid.appendChild(S.el('h3', { 'class': 'svc-qedit__sub', text: t('Scale') }));
					grid.appendChild(rowsEditor(p.scale, { idPrefix: 's', rowLabel: t('Scale step'), addLabel: t('Add scale step'), weight: true }));
				} else if (q.type === 'text_short' || q.type === 'text_long') {
					var cap = q.type === 'text_short' ? 500 : 5000;
					var floor = q.type === 'text_short' ? 10 : 100;
					var ml = inputNum('svc-pay-maxlen', p.max_len || cap, { min: String(floor), max: String(cap), step: '1' });
					ml.addEventListener('input', function () { p.max_len = parseInt(ml.value, 10) || cap; });
					grid.appendChild(fieldWrap(t('Maximum length (characters)'), ml));
					if (q.type === 'text_short') {
						var ph = inputText('svc-pay-ph', p.placeholder || '', { maxlength: '120' });
						ph.addEventListener('input', function () { p.placeholder = ph.value; });
						grid.appendChild(fieldWrap(t('Placeholder'), ph));
					}
				} else if (q.type === 'date') {
					grid.appendChild(checkRow('svc-pay-time', t('Include time of day'), p.include_time === true,
						function (v) { p.include_time = v; }));
					var mind = inputText('svc-pay-mind', p.min_date || '', { type: 'date', 'aria-label': t('Earliest allowed date') });
					mind.type = 'date';
					mind.addEventListener('input', function () {
						if (mind.value) { p.min_date = mind.value; } else { delete p.min_date; }
					});
					grid.appendChild(fieldWrap(t('Earliest allowed date'), mind));
					var maxd = inputText('svc-pay-maxd', p.max_date || '', { 'aria-label': t('Latest allowed date') });
					maxd.type = 'date';
					maxd.addEventListener('input', function () {
						if (maxd.value) { p.max_date = maxd.value; } else { delete p.max_date; }
					});
					grid.appendChild(fieldWrap(t('Latest allowed date'), maxd));
				} else if (q.type === 'suggest_choice' || q.type === 'suggest_schedule') {
					p.suggest = p.suggest || {};
					var sg = p.suggest;
					grid.appendChild(fieldWrap(t('Who may suggest options'), selectField('svc-sg-who', [
						['internal', t('Internal users only')],
						['invited', t('Invited guests and internal users')],
						['open', t('Everyone, including open links')]
					], sg.who || 'internal', function (v) { sg.who = v; })));
					grid.appendChild(fieldWrap(t('Moderation'), selectField('svc-sg-mod', [
						['pre', t('Review before publishing (pre-moderation)')],
						['post', t('Publish immediately, remove later (post-moderation)')]
					], sg.moderation || 'post', function (v) { sg.moderation = v; },
						q.type === 'suggest_choice' ? null : null)));
					if (q.type === 'suggest_choice') {
						grid.appendChild(fieldWrap(t('Voting mode'), selectField('svc-sg-vote', [
							['single', t('Pick one')],
							['multi', t('Pick several')]
						], sg.vote_mode || 'single', function (v) { sg.vote_mode = v; })));
					}
					var mpr = inputNum('svc-sg-mpr', sg.max_per_respondent || 3, { min: '1', max: '10', step: '1' });
					mpr.addEventListener('input', function () { sg.max_per_respondent = parseInt(mpr.value, 10) || 3; });
					grid.appendChild(fieldWrap(t('Maximum suggestions per person'), mpr));
					var mlx = inputNum('svc-sg-mlx', sg.max_len || 120, { min: '10', max: '255', step: '1' });
					mlx.addEventListener('input', function () { sg.max_len = parseInt(mlx.value, 10) || 120; });
					grid.appendChild(fieldWrap(t('Maximum suggestion length'), mlx));
					grid.appendChild(fieldWrap(t('Show who suggested'), selectField('svc-sg-show', [
						['tier', t('Follow the survey anonymity tier')],
						['never', t('Never show the suggester')]
					], sg.show_suggester || 'tier', function (v) { sg.show_suggester = v; })));
					grid.appendChild(checkRow('svc-sg-pin', t('Pin seed options to the top'), sg.pin_seed !== false,
						function (v) { sg.pin_seed = v; }));
					var seeds = S.el('textarea', {
						'class': 'svc-input svc-input--area', rows: '3',
						id: 'svc-sg-seeds-' + (++uidSeq)
					});
					seeds.value = (Array.isArray(sg.seed_options) ? sg.seed_options : []).join('\n');
					seeds.addEventListener('input', function () {
						sg.seed_options = seeds.value.split('\n').map(function (x) { return x.trim(); })
							.filter(function (x) { return x !== ''; });
					});
					grid.appendChild(fieldWrap(t('Seed options (one per line)'), seeds,
						t('Options you provide up front — respondents can add more.')));
				} else if (q.type === 'info') {
					var md = S.el('textarea', {
						'class': 'svc-input svc-input--area', rows: '5',
						id: 'svc-pay-md-' + (++uidSeq)
					});
					md.value = p.markdown || '';
					md.addEventListener('input', function () { p.markdown = md.value; });
					grid.appendChild(fieldWrap(t('Info text (markdown subset)'), md,
						t('Shown as formatted text — no answer is collected.')));
				} else if (q.type === 'consent') {
					var ct = inputText('svc-pay-consent', p.text || '', { maxlength: '500' });
					ct.addEventListener('input', function () { p.text = ct.value; });
					grid.appendChild(fieldWrap(t('Consent text'), ct,
						t('The respondent must tick this before submitting.')));
				}
				host.appendChild(grid);
				return host;
			}

			/* ---------- question card ---------- */

			function renderQuestion(q, i) {
				var li = S.el('li', { 'class': 'svc-qedit svc-entity-card' });

				/* head: order, type, structural actions */
				var head = S.el('div', { 'class': 'svc-qedit__head' }, [
					S.el('span', { 'class': 'svc-qedit__ord', text: 'Q' + (i + 1) }),
					S.badge('neutral', TYPE_LABELS[q.type] || q.type)
				]);
				var actions = S.el('div', { 'class': 'svc-qedit__actions' });
				actions.appendChild(S.el('button', {
					'class': 'svc-btn svc-btn--icon svc-btn--small', type: 'button',
					'aria-label': t('Move question up'), disabled: i === 0 || null,
					onclick: function () {
						questions.splice(i, 1);
						questions.splice(i - 1, 0, q);
						renderAll();
					}
				}, ['↑']));
				actions.appendChild(S.el('button', {
					'class': 'svc-btn svc-btn--icon svc-btn--small', type: 'button',
					'aria-label': t('Move question down'), disabled: i === questions.length - 1 || null,
					onclick: function () {
						questions.splice(i, 1);
						questions.splice(i + 1, 0, q);
						renderAll();
					}
				}, ['↓']));
				actions.appendChild(S.el('button', {
					'class': 'svc-btn svc-btn--small', type: 'button',
					onclick: function () {
						var copy = JSON.parse(JSON.stringify(q));
						copy.title = q.title === '' ? '' : q.title + ' ' + t('(copy)');
						questions.splice(i + 1, 0, copy);
						renderAll();
					}
				}, [t('Duplicate')]));
				head.appendChild(actions);
				li.appendChild(head);

				/* title */
				var titleIn = inputText('svc-q-title', q.title, {
					'aria-label': t('Question %s').replace('%s', String(i + 1)),
					maxlength: '500'
				});
				titleIn.addEventListener('input', function () { q.title = titleIn.value; });
				li.appendChild(fieldWrap(t('Question'), titleIn));

				/* help text */
				var helpIn = inputText('svc-q-help', q.help_text || '', { maxlength: '1000' });
				helpIn.addEventListener('input', function () { q.help_text = helpIn.value; });
				li.appendChild(fieldWrap(t('Help text (optional)'), helpIn,
					t('Small print under the question — explain what you mean and why you ask.')));

				if (q.type !== 'info' && q.type !== 'consent') {
					li.appendChild(checkRow('svc-q-req', t('Required — the respondent must answer'), q.required,
						function (v) { q.required = v; }));
				}
				if (q.type === 'consent') {
					li.appendChild(S.el('p', { 'class': 'svc-hint', text: t('Consent questions are always required.') }));
				}

				/* payload editor */
				li.appendChild(payloadEditor(q));

				/* advanced: section grouping + demographic flag */
				var det = S.el('details', { 'class': 'svc-qedit__advanced' });
				det.appendChild(S.el('summary', { text: t('Advanced') }));
				var advGrid = S.el('div', { 'class': 'svc-form-grid svc-qedit__grid' });
				var secIn = inputNum('svc-q-section', q.section || 0, { min: '0', step: '1' });
				secIn.addEventListener('input', function () { q.section = parseInt(secIn.value, 10) || 0; });
				advGrid.appendChild(fieldWrap(t('Section number'), secIn,
					t('Questions with the same section number form one page — 0 = no sections.')));
				var secT = inputText('svc-q-sectitle', q.section_title || '', { maxlength: '120' });
				secT.addEventListener('input', function () { q.section_title = secT.value; });
				advGrid.appendChild(fieldWrap(t('Section title'), secT,
					t('Shown as the heading of that section.')));
				if (q.type === 'single' || q.type === 'multi') {
					advGrid.appendChild(checkRow('svc-q-demo', t('Demographic question'), q.demographic,
						function (v) { q.demographic = v; },
						t('Results can be sliced by this answer — pick only neutral groupings.')));
				}
				det.appendChild(advGrid);
				// Destructive action lives in the disclosure, never in the card head
				// (UX-8: one dominant action per screen; secondary in More options).
				det.appendChild(S.el('div', { 'class': 'svc-qedit__danger' }, [
					S.el('button', {
						'class': 'svc-btn svc-btn--danger svc-btn--small', type: 'button',
						onclick: function () {
							S.confirmDialog(t('Remove question?'),
								t('“%s” will be removed from this survey. Answers already given for it stay in the results.',
									[q.title || t('Question %s', [i + 1])]),
								{ confirmLabel: t('Remove') }).then(function (ok) {
								if (ok) { questions.splice(i, 1); renderAll(); }
							});
						}
					}, [t('Remove question')])
				]));
				li.appendChild(det);

				return li;
			}

			function renderAll() {
				var list = mount.querySelector('[data-svc-question-list]');
				list.innerHTML = '';
				questions.forEach(function (q, i) { list.appendChild(renderQuestion(q, i)); });
			}

			S.api('/surveys/' + id).then(function (r) {
				var s = r.survey;
				currentSurvey = s;
				mount.querySelector('[data-svc-field="title"]').value = s.title || '';
				mount.querySelector('[data-svc-field="description"]').value = s.description || '';
				(s.questions || []).forEach(function (q) {
					questions.push(normalizeQuestion(q));
				});
				renderAll();
				renderStatus(s);
				renderSettings(s);
				renderSharing(s);
				renderAcl(s);
				renderTriggers(s);
			}).catch(fail);

			function settingField(labelText, input, helpText) {
				var wrap = S.el('div', { 'class': 'svc-field' }, [
					S.el('label', { 'for': input.id, text: labelText }),
					input,
					S.el('p', { 'class': 'svc-field-error', id: input.id + '_error', hidden: true })
				]);
				if (helpText) {
					wrap.appendChild(S.el('p', { 'class': 'svc-q__help svc-hint', text: helpText }));
				}
				return wrap;
			}

			function selectInput(id, options, current) {
				var sel = S.el('select', { 'class': 'svc-input', id: id });
				options.forEach(function (o) {
					sel.appendChild(S.el('option', { value: o[0], text: o[1], selected: o[0] === current || null }));
				});
				return sel;
			}

			function toLocalInput(iso) {
				if (!iso) { return ''; }
				var d = new Date(iso);
				if (isNaN(d.getTime())) { return ''; }
				var p = function (n) { return String(n).padStart(2, '0'); };
				return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate())
					+ 'T' + p(d.getHours()) + ':' + p(d.getMinutes());
			}

			function fromLocalInput(v) {
				if (!v) { return null; }
				var d = new Date(v);
				return isNaN(d.getTime()) ? null : d.toISOString();
			}

			var settingEls = {};
			function renderSettings(s) {
				var host = mount.querySelector('[data-svc-settings-fields]');
				host.innerHTML = '';
				var frozen = (s.response_count || 0) > 0;
				var grid = S.el('div', { 'class': 'svc-form-grid' });
				var lockedHint = frozen ? t('Locked — this survey already has responses.') : null;

				settingEls.tier = selectInput('svc-ed-tier', [
					['anonymous', t('Anonymous — identity is never recorded')],
					['confidential', t('Confidential — identity stored, hidden from results')],
					['identified', t('Identified — name shown with the answer')]
				], s.tier);
				settingEls.tier.disabled = !!frozen;
				grid.appendChild(settingField(t('Anonymity'), settingEls.tier,
					lockedHint || t('Cannot be relaxed once responses exist — tightening is still possible.')));

				settingEls.results_visibility = selectInput('svc-ed-visibility', [
					['owner', t('Owner only')],
					['managers', t('Owner and managers')],
					['participants', t('Everyone who answered')],
					['instance', t('Everyone on this instance')]
				], s.results_visibility);
				grid.appendChild(settingField(t('Who can see results'), settingEls.results_visibility,
					frozen
						? t('Widening re-announces the change to all participants; narrowing is no longer possible.')
						: t('Choose carefully — you cannot narrow this once responses exist.')));

				settingEls.allow_change = S.el('input', { id: 'svc-ed-allowchange', type: 'checkbox' });
				settingEls.allow_change.checked = !!s.allow_change;
				settingEls.allow_change.disabled = !!frozen;
				grid.appendChild(settingField(t('Allow changing answers'), settingEls.allow_change,
					lockedHint || t('Respondents may amend their submitted vote until the survey closes.')));

				settingEls.one_response = S.el('input', { id: 'svc-ed-oneresponse', type: 'checkbox' });
				settingEls.one_response.checked = !!s.one_response;
				settingEls.one_response.disabled = !!frozen;
				grid.appendChild(settingField(t('One response per person'), settingEls.one_response,
					lockedHint || t('A ballot link can only be answered once.')));

				settingEls.opens_at = S.el('input', { id: 'svc-ed-opens', 'class': 'svc-input', type: 'datetime-local' });
				settingEls.opens_at.value = toLocalInput(s.opens_at);
				grid.appendChild(settingField(t('Opens at'), settingEls.opens_at,
					t('Empty = opens immediately on publish.')));

				settingEls.closes_at = S.el('input', { id: 'svc-ed-closes', 'class': 'svc-input', type: 'datetime-local' });
				settingEls.closes_at.value = toLocalInput(s.closes_at);
				grid.appendChild(settingField(t('Closes at'), settingEls.closes_at,
					t('Empty = stays open until you close it manually.')));

				settingEls.scheduled_send_at = S.el('input', { id: 'svc-ed-schedsend', 'class': 'svc-input', type: 'datetime-local' });
				settingEls.scheduled_send_at.value = toLocalInput(s.scheduled_send_at);
				grid.appendChild(settingField(t('Scheduled send-out'), settingEls.scheduled_send_at,
					t('Empty = invitations go out when you send them. Set a time to queue the send-out.')));

				settingEls.quorum_count = S.el('input', { id: 'svc-ed-quorum', 'class': 'svc-input', type: 'number', min: '1', step: '1' });
				settingEls.quorum_count.value = s.quorum_count === null || s.quorum_count === undefined ? '' : String(s.quorum_count);
				grid.appendChild(settingField(t('Quorum (responses needed)'), settingEls.quorum_count,
					t('The survey closes itself once this many people answered. For votes and polls.')));

				settingEls.quorum_pct = S.el('input', { id: 'svc-ed-quorumpct', 'class': 'svc-input', type: 'number', min: '1', max: '100', step: '1' });
				settingEls.quorum_pct.value = s.quorum_pct === null || s.quorum_pct === undefined ? '' : String(s.quorum_pct);
				grid.appendChild(settingField(t('Quorum (percent of invited)'), settingEls.quorum_pct,
					t('Alternative quorum as a share of invited participants (1–100).')));

				settingEls.thank_you_text = S.el('input', { id: 'svc-ed-thanks', 'class': 'svc-input', type: 'text', maxlength: '2000' });
				settingEls.thank_you_text.value = s.thank_you_text || '';
				grid.appendChild(settingField(t('Thank-you message'), settingEls.thank_you_text,
					t('Shown after a response is submitted.')));

				settingEls.redirect_url = S.el('input', { id: 'svc-ed-redirect', 'class': 'svc-input', type: 'url', placeholder: 'https://…' });
				settingEls.redirect_url.value = s.redirect_url || '';
				grid.appendChild(settingField(t('Redirect after submit'), settingEls.redirect_url,
					t('Optional https address the respondent can continue to.')));

				settingEls.send_copy = S.el('input', { id: 'svc-ed-sendcopy', type: 'checkbox' });
				settingEls.send_copy.checked = !!s.send_copy;
				var sendCopyHint = S.el('p', { 'class': 'svc-q__help svc-hint', id: 'svc-ed-sendcopy-help' });
				function syncSendCopy() {
					var anon = settingEls.tier.value === 'anonymous';
					settingEls.send_copy.disabled = anon;
					if (anon) { settingEls.send_copy.checked = false; }
					sendCopyHint.textContent = anon
						? t('Unavailable for anonymous surveys — there is no identity to send a copy to.')
						: t('The respondent receives their own answers by e-mail after submitting (identified or confidential surveys only).');
				}
				settingEls.tier.addEventListener('change', syncSendCopy);
				syncSendCopy();
				grid.appendChild(S.el('div', { 'class': 'svc-field' }, [
					S.el('label', { 'for': 'svc-ed-sendcopy', text: t('E-mail the respondent a copy of their answers') }),
					settingEls.send_copy,
					sendCopyHint
				]));

				settingEls.ai_allowed = S.el('input', { id: 'svc-ed-aiallowed', type: 'checkbox' });
				settingEls.ai_allowed.checked = !!s.ai_allowed;
				grid.appendChild(settingField(t('Allow AI assistance'), settingEls.ai_allowed,
					t('AI summaries and clustering may process the responses of this survey. Off by default.')));

				/* theme picker — org themes load async; default = inherit. */
				settingEls.theme_id = S.el('select', { id: 'svc-ed-theme', 'class': 'svc-input' });
				settingEls.theme_id.appendChild(S.el('option', {
					value: '', text: t('Default (instance theme)'),
					selected: s.theme_id === null || s.theme_id === undefined || null
				}));
				grid.appendChild(settingField(t('Guest page theme'), settingEls.theme_id,
					t('Colors of the respondent-facing pages, mails and posters. Manage themes in the settings.')));
				S.api('/themes').then(function (tr) {
					(tr.themes || []).forEach(function (th) {
						settingEls.theme_id.appendChild(S.el('option', {
							value: String(th.id), text: th.name,
							selected: String(s.theme_id) === String(th.id) || null
						}));
					});
				}).catch(function () { /* themes are additive — the picker stays usable without them */ });

				host.appendChild(grid);
			}

			function renderSharing(s) {
				var host = mount.querySelector('[data-svc-sharing]');
				host.innerHTML = '';
				if (s.status === 'draft') {
					host.appendChild(S.el('p', { 'class': 'svc-muted', text: t('Share links, invitations and vote codes become available after publishing — manage them on the participation page.') }));
					return;
				}
				var strip = S.el('div', { 'class': 'svc-entity-card' }, [
					S.el('p', { 'class': 'svc-entity-card__body', text: t('Share links, e-mail invitations and voting codes are managed on the participation page.') }),
					S.el('div', { 'class': 'svc-entity-card__actions' }, [
						S.el('a', { 'class': 'svc-btn svc-btn--primary', href: S.appBase() + '/surveys/' + id + '/participation' }, [t('Manage distribution')])
					])
				]);
				host.appendChild(strip);
			}

			/* ---------- per-survey ACL (spec §3.2d) ---------- */
			function renderAcl(s) {
				var host = mount.querySelector('[data-svc-acl]');
				if (!host) { return; }
				host.innerHTML = '';
				S.api('/surveys/' + id + '/acl').then(function (r) {
					var grants = (r.grants || []).map(function (g) {
						return { type: g.type, id: g.id, level: g.level, label: g.id };
					});
					host.appendChild(S.el('h3', { 'class': 'svc-qedit__sub', text: t('Collaboration') }));
					host.appendChild(S.el('p', { 'class': 'svc-muted',
						text: t('Give people, groups or teams access to this survey — viewers read results, managers edit and publish.') }));

					var listEl = S.el('ul', { 'class': 'svc-card-stack' });
					host.appendChild(listEl);
					var LEVEL_LABELS = {
						viewer: t('Viewer — sees results'),
						analyst: t('Analyst — results and exports'),
						moderator: t('Moderator — suggestion queue'),
						manager: t('Manager — full edit access')
					};

					function persist() {
						return S.api('/surveys/' + id + '/acl', { method: 'PUT', json: {
							grants: grants.map(function (g) { return { type: g.type, id: g.id, level: g.level }; })
						} }).catch(fail);
					}

					function renderGrants() {
						listEl.innerHTML = '';
						if (!grants.length) {
							listEl.appendChild(S.el('li', { 'class': 'svc-muted', text: t('Only you can manage this survey right now.') }));
						}
						grants.forEach(function (g, gi) {
							var lvl = selectField('svc-acl-lvl', [
								['viewer', LEVEL_LABELS.viewer],
								['analyst', LEVEL_LABELS.analyst],
								['moderator', LEVEL_LABELS.moderator],
								['manager', LEVEL_LABELS.manager]
							], g.level, function (v) { g.level = v; persist(); });
							lvl.setAttribute('aria-label', t('Access level for %s').replace('%s', g.label));
							listEl.appendChild(S.el('li', { 'class': 'svc-entity-card' }, [
								S.el('div', { 'class': 'svc-entity-card__main' }, [
									S.el('span', { text: g.label + ' ' }),
									S.badge(g.type === 'user' ? 'info' : 'neutral', g.type === 'user' ? t('User') : (g.type === 'group' ? t('Group') : t('Team')))
								]),
								S.el('div', { 'class': 'svc-entity-card__actions' }, [
									lvl,
									S.el('button', {
										'class': 'svc-btn svc-btn--danger svc-btn--small', type: 'button',
										onclick: function () { grants.splice(gi, 1); renderGrants(); persist(); }
									}, [t('Remove')])
								])
							]));
						});
					}
					renderGrants();

					var pickerWrap = directoryPicker(t('Add user, group or team'), ['users', 'groups', 'circles']);
						host.appendChild(pickerWrap.node);
					pickerWrap.onPick(function (item) {
						var type = item.type === 'user' ? 'user' : (item.type === 'group' ? 'group' : 'circle');
						// the chip is only a staging artifact — the grant row
						// below is the real representation, so clear the staging
						pickerWrap.picker.clear();
						if (grants.some(function (g) { return g.type === type && g.id === item.rawId; })) { return; }
						grants.push({ type: type, id: item.rawId, level: 'viewer', label: item.label });
						renderGrants();
						persist();
					});
				}).catch(function () {
					// license_required / not owner — collaboration is a licensed,
					// owner-level feature; say so instead of hiding the gap.
					host.appendChild(S.el('p', { 'class': 'svc-muted',
						text: t('Collaboration sharing requires a SurveyCheck license and owner access.') }));
				});
			}

			/* ---------- automation triggers ---------- */
			function renderTriggers() {
				var host = mount.querySelector('[data-svc-triggers]');
				if (!host) { return; }
				host.innerHTML = '';
				S.api('/triggers?survey_id=' + encodeURIComponent(id)).then(function (r) {
					var rows = r.triggers || [];
					if (!rows.length) {
						host.appendChild(S.el('p', { 'class': 'svc-muted', text: t('No triggers yet.') }));
					}
					var ul = S.el('ul', { 'class': 'svc-card-stack' });
					host.appendChild(ul);
					rows.forEach(function (tr) {
						ul.appendChild(S.el('li', { 'class': 'svc-entity-card' }, [
							S.el('div', { 'class': 'svc-entity-card__main' }, [
								S.el('strong', { text: tr.source }),
								S.badge(tr.status === 'active' ? 'success' : 'muted', tr.status)
							]),
							S.el('p', { 'class': 'svc-muted', text:
								t('Resolver') + ': ' + tr.resolver
								+ (tr.last_fired ? ' · ' + t('Last fired') + ' ' + S.fmtDateTime(tr.last_fired) : '') }),
							tr.status === 'active' ? S.el('div', { 'class': 'svc-entity-card__actions' }, [
								S.el('button', {
									'class': 'svc-btn svc-btn--danger svc-btn--small', type: 'button',
									onclick: function () {
										S.confirmDialog(t('Disable trigger'),
											t('No new automatic invitations will be sent. Existing invitations stay valid.'))
											.then(function (ok) {
												if (!ok) { return; }
												S.api('/triggers/' + tr.id, { method: 'DELETE' })
													.then(function () { renderTriggers(); }).catch(fail);
											});
									}
								}, [t('Disable')])
							]) : null
						]));
					});

					host.appendChild(S.el('button', {
						'class': 'svc-btn', type: 'button',
						onclick: openCreate
					}, [t('Add trigger')]));

					function openCreate() {
						var srcApp = inputText('svc-tr-srcapp', 'ticketcheck', { required: 'required', maxlength: '64' });
						var srcEvent = inputText('svc-tr-srcev', 'ticket_resolved', { required: 'required', maxlength: '128' });
						var resolver = selectField('svc-tr-resolver', [
							['ticketcheck.ticket_resolved.csat', t('TicketCheck — resolved ticket → customer e-mail')]
						], 'ticketcheck.ticket_resolved.csat', null);
						var dlg = S.openDialog({
							title: t('Add trigger'),
							body: S.el('div', { 'class': 'svc-form-grid' }, [
								S.el('p', { 'class': 'svc-muted',
									text: t('The trigger listens for an event in another app and sends a survey invitation to the resolved audience.') }),
								fieldWrap(t('Source app'), srcApp),
								fieldWrap(t('Source event'), srcEvent),
								fieldWrap(t('Audience resolver'), resolver)
							]),
							submitLabel: t('Create'),
							onSubmit: function () {
								if (srcApp.value.trim() === '') {
									S.markFieldError(srcApp, t('Enter the source app'));
									srcApp.focus();
									return false;
								}
								if (srcEvent.value.trim() === '') {
									S.markFieldError(srcEvent, t('Enter the source event'));
									srcEvent.focus();
									return false;
								}
								return S.api('/triggers', { method: 'POST', json: {
									survey_id: parseInt(id, 10),
									source_app: srcApp.value.trim(),
									source_event: srcEvent.value.trim(),
									resolver: resolver.value,
									config: {}
								} }).then(function () { renderTriggers(); });
							}
						});
						}
				}).catch(function () {
					host.appendChild(S.el('p', { 'class': 'svc-muted',
						text: t('Automation triggers require a SurveyCheck license.') }));
				});
			}

			function collectSettings() {
				var numOrNull = function (v) { return v === '' ? null : parseInt(v, 10); };
				return {
					tier: settingEls.tier.value,
					results_visibility: settingEls.results_visibility.value,
					allow_change: settingEls.allow_change.checked,
					one_response: settingEls.one_response.checked,
					opens_at: fromLocalInput(settingEls.opens_at.value),
					closes_at: fromLocalInput(settingEls.closes_at.value),
					scheduled_send_at: fromLocalInput(settingEls.scheduled_send_at.value),
					quorum_count: numOrNull(settingEls.quorum_count.value),
					quorum_pct: numOrNull(settingEls.quorum_pct.value),
					thank_you_text: settingEls.thank_you_text.value.trim() || null,
					redirect_url: settingEls.redirect_url.value.trim() || null,
					send_copy: settingEls.send_copy.checked,
					ai_allowed: settingEls.ai_allowed.checked,
					theme_id: settingEls.theme_id.value === '' ? null : parseInt(settingEls.theme_id.value, 10)
				};
			}

			/* ---------- respondent preview (US-006) ----------
			 * The API returns the real question rows and approved pools. This
			 * renderer only approximates the surrounding chrome; it never uses
			 * fixture questions and never creates a participation. */
			function previewModeLabel(mode) {
				if (mode === 'invited') { return t('Invited guest'); }
				if (mode === 'open') { return t('Open link'); }
				return t('Internal respondent');
			}

			function previewChoice(type, name, value, labelText) {
				return S.el('label', { 'class': 'svc-choice' }, [
					S.el('input', { type: type, name: name, value: value }),
					S.el('span', { 'class': 'svc-choice__label', text: labelText })
				]);
			}

			function previewEmpty(text) {
				return S.el('p', { 'class': 'svc-hint', text: text });
			}

			function renderPreviewQuestion(q, mode) {
				var payload = q.payload || {};
				var li = S.el('li', { 'class': 'svc-q', 'data-svc-qtype': q.type || '' });
				if (q.type === 'info') {
					li.appendChild(S.el('div', {
						'class': 'svc-q__info',
						text: payload.markdown || q.title || ''
					}));
					return li;
				}

				var fs = S.el('fieldset', { 'class': 'svc-q__body', disabled: true });
				fs.appendChild(S.el('legend', { 'class': 'svc-q__title' }, [
					S.el('span', { 'class': 'svc-q__text', text: q.title || '' }),
					q.required ? S.el('span', { 'class': 'svc-q__req', text: ' ' + t('(required)') }) : null
				]));
				if (q.help) {
					fs.appendChild(S.el('p', { 'class': 'svc-q__help', text: q.help }));
				}
				var qname = 'preview_' + q.id;

				if (q.type === 'single') {
					var singleOptions = Array.isArray(payload.options) ? payload.options : [];
					if ((payload.render || 'radio') === 'dropdown') {
						var sel = S.el('select', { 'class': 'svc-input', name: qname });
						sel.appendChild(S.el('option', { value: '', text: t('Please choose') }));
						singleOptions.forEach(function (o) {
							sel.appendChild(S.el('option', { value: String(o.id), text: o.text || '' }));
						});
						fs.appendChild(sel);
					} else if (singleOptions.length) {
						var singleWrap = S.el('div', { 'class': 'svc-choices', role: 'radiogroup' });
						singleOptions.forEach(function (o) {
							singleWrap.appendChild(previewChoice('radio', qname, String(o.id), o.text || ''));
						});
						fs.appendChild(singleWrap);
					} else {
						fs.appendChild(previewEmpty(t('No options yet.')));
					}
					if (payload.other_free_text) {
						fs.appendChild(S.el('input', {
							'class': 'svc-input', type: 'text', name: qname + '_other',
							placeholder: t('Other (please specify)'), maxlength: '500'
						}));
					}
				} else if (q.type === 'multi') {
					var multiOptions = Array.isArray(payload.options) ? payload.options : [];
					if (multiOptions.length) {
						var multiWrap = S.el('div', { 'class': 'svc-choices' });
						multiOptions.forEach(function (o) {
							multiWrap.appendChild(previewChoice('checkbox', qname, String(o.id), o.text || ''));
						});
						fs.appendChild(multiWrap);
					} else {
						fs.appendChild(previewEmpty(t('No options yet.')));
					}
				} else if (q.type === 'rating' || q.type === 'nps') {
					var min = q.type === 'nps' ? 0 : (parseInt(payload.min, 10) || 1);
					var max = q.type === 'nps' ? 10 : (parseInt(payload.max, 10) || 5);
					var scale = S.el('div', { 'class': 'svc-scale', role: 'radiogroup' });
					for (var sn = min; sn <= max; sn++) {
						scale.appendChild(S.el('label', { 'class': 'svc-scale__item' }, [
							S.el('input', { type: 'radio', name: qname, value: String(sn) }),
							S.el('span', { 'class': 'svc-scale__num', text: String(sn) })
						]));
					}
					fs.appendChild(scale);
					var labels = payload.labels || {};
					var low = labels.low || labels.detractor || '';
					var high = labels.high || labels.promoter || '';
					if (low !== '' || high !== '') {
						fs.appendChild(S.el('div', { 'class': 'svc-scale__labels' }, [
							S.el('span', { text: low }), S.el('span', { text: high })
						]));
					}
				} else if (q.type === 'likert') {
					var rows = Array.isArray(payload.rows) ? payload.rows : [];
					var scaleSteps = Array.isArray(payload.scale) ? payload.scale : [];
					if (!rows.length || !scaleSteps.length) {
						fs.appendChild(previewEmpty(t('The Likert rows or scale are incomplete.')));
					} else {
						var thead = S.el('thead', {}, [S.el('tr', {},
							[S.el('th', { scope: 'col' }, [S.el('span', { 'class': 'svc-sr-only', text: t('Statement') })])]
								.concat(scaleSteps.map(function (s) {
									return S.el('th', { scope: 'col', 'class': 'svc-likert__col', text: s.text || '' });
								})))]);
						var tbody = S.el('tbody', {}, rows.map(function (row) {
							return S.el('tr', {},
								[S.el('th', { scope: 'row', 'class': 'svc-likert__row', text: row.text || '' })]
									.concat(scaleSteps.map(function (s) {
										return S.el('td', { 'class': 'svc-likert__cell', 'data-label': s.text || '' }, [
											S.el('label', { 'class': 'svc-likert__pick' }, [
												S.el('input', {
													type: 'radio', name: qname + '_' + row.id,
													value: String(s.id)
												}),
												S.el('span', { 'class': 'svc-sr-only', text: s.text || '' })
											])
										]);
									})));
						}));
						fs.appendChild(S.el('div', { 'class': 'svc-likert-wrap' }, [
							S.el('table', { 'class': 'svc-table svc-table--responsive svc-likert' }, [thead, tbody])
						]));
					}
				} else if (q.type === 'text_short') {
					fs.appendChild(S.el('input', {
						'class': 'svc-input', type: 'text', name: qname,
						maxlength: String(payload.max_len || 500), placeholder: payload.placeholder || ''
					}));
				} else if (q.type === 'text_long') {
					fs.appendChild(S.el('textarea', {
						'class': 'svc-input svc-input--area', name: qname,
						maxlength: String(payload.max_len || 5000), rows: '5'
					}));
				} else if (q.type === 'date') {
					fs.appendChild(S.el('input', {
						'class': 'svc-input', type: payload.include_time ? 'datetime-local' : 'date', name: qname
					}));
				} else if (q.type === 'suggest_choice') {
					var approved = Array.isArray(q.approved_options) ? q.approved_options : [];
					if (approved.length) {
						var suggestedWrap = S.el('div', { 'class': 'svc-choices' });
						approved.forEach(function (o) {
							suggestedWrap.appendChild(previewChoice('checkbox', qname, String(o.id), o.text || ''));
						});
						fs.appendChild(suggestedWrap);
					} else {
						fs.appendChild(previewEmpty(t('No approved suggestions yet.')));
					}
				} else if (q.type === 'suggest_schedule') {
					var sched = Array.isArray(q.approved_options) ? q.approved_options : [];
					if (!sched.length) {
						fs.appendChild(previewEmpty(t('No approved schedule options yet.')));
					} else {
						var states = [['yes', t('Yes')], ['ifneeded', t('If needed')], ['no', t('No')]];
						var schedHead = S.el('thead', {}, [S.el('tr', {},
							[S.el('th', { scope: 'col', text: t('Option') })]
								.concat(states.map(function (st) {
									return S.el('th', { scope: 'col', 'class': 'svc-likert__col', text: st[1] });
								})))]);
						var schedBody = S.el('tbody', {}, sched.map(function (o) {
							var label = (o.date_value ? o.date_value + ' ' : '') + (o.text || '');
							return S.el('tr', {},
								[S.el('th', { scope: 'row', 'class': 'svc-likert__row', text: label })]
									.concat(states.map(function (st) {
										return S.el('td', { 'class': 'svc-likert__cell', 'data-label': st[1] }, [
											S.el('label', { 'class': 'svc-likert__pick' }, [
												S.el('input', {
													type: 'radio', name: qname + '_' + o.id,
													value: st[0]
												}),
												S.el('span', { 'class': 'svc-sr-only', text: st[1] })
											])
										]);
									})));
						}));
						fs.appendChild(S.el('div', { 'class': 'svc-likert-wrap' }, [
							S.el('table', { 'class': 'svc-table svc-table--responsive svc-likert' }, [schedHead, schedBody])
						]));
					}
				} else if (q.type === 'consent') {
					fs.appendChild(S.el('label', { 'class': 'svc-choice svc-choice--consent' }, [
						S.el('input', { type: 'checkbox', name: qname, value: '1' }),
						S.el('span', { 'class': 'svc-choice__label', text: payload.text || t('I consent') })
					]));
				} else {
					fs.appendChild(previewEmpty(t('This question type cannot be previewed here.')));
				}
				li.appendChild(fs);

				if (q.type === 'suggest_choice' || q.type === 'suggest_schedule') {
					var suggest = payload.suggest || {};
					var who = suggest.who || 'internal';
					var canSuggest = mode === 'open'
						? who === 'open'
						: (mode === 'invited' ? (who === 'invited' || who === 'open') : true);
					if (canSuggest) {
						li.appendChild(S.el('div', { 'class': 'svc-preview-suggest' }, [
							S.el('input', {
								'class': 'svc-input', type: 'text', disabled: true,
								placeholder: t('Your suggestion'), maxlength: String(suggest.max_len || 120)
							}),
							S.el('button', { 'class': 'svc-btn svc-btn--secondary', type: 'button', disabled: true }, [t('Send suggestion')]),
							S.el('p', { 'class': 'svc-q__help', text: t('Suggestions are reviewed before they appear on the ballot.') })
						]));
					}
				}
				return li;
			}

			/* Theme tokens the guest stylesheet consumes; the preview reuses the
			   exact same custom-property names so there is one theming code path. */
			var PREVIEW_THEME_KEYS = ['bg', 'surface', 'text', 'muted', 'primary', 'on_primary',
				'border', 'accent', 'danger', 'danger_text', 'radius'];
			var previewObjectUrls = [];
			var previewExtraSeq = 0;

			function revokePreviewUrls() {
				previewObjectUrls.forEach(function (u) {
					try { URL.revokeObjectURL(u); } catch (e) { /* already gone */ }
				});
				previewObjectUrls = [];
			}

			function applyPreviewTheme(ballot, theme) {
				var tokens = (theme && theme.tokens) || {};
				PREVIEW_THEME_KEYS.forEach(function (k) {
					var v = tokens[k];
					if (typeof v !== 'string' || v === '') { return; }
					if (k === 'radius') {
						if (!/^\d{1,2}px$/.test(v)) { return; }
					} else if (!/^#[0-9a-fA-F]{6}$/.test(v)) {
						return; // only the validated token shapes ever reach CSS
					}
					ballot.style.setProperty('--svc-' + k.replace(/_/g, '-'), v);
				});
			}

			function previewExtraSection(title, hint) {
				var id = 'svc-preview-extra-' + (++previewExtraSeq);
				var sec = S.el('section', { 'class': 'svc-preview-extra', 'aria-labelledby': id }, [
					S.el('h3', { 'class': 'svc-preview-extra__title', id: id, text: title })
				]);
				if (hint) {
					sec.appendChild(S.el('p', { 'class': 'svc-hint', text: hint }));
				}
				return sec;
			}

			function appendMailPreview(frame, mail) {
				var sec = previewExtraSection(
					t('Invitation e-mail'),
					t('Rendered by the real mail composer. Links are inactive in this preview.'));
				var iframe = S.el('iframe', {
					'class': 'svc-preview-mail', title: t('Invitation e-mail preview'),
					sandbox: 'allow-same-origin', referrerpolicy: 'no-referrer',
					'data-svc-preview-mail': '1'
				});
				iframe.srcdoc = String(mail.html || '');
				iframe.addEventListener('load', function () {
					try {
						var doc = iframe.contentDocument;
						if (!doc) { return; }
						Array.prototype.forEach.call(doc.querySelectorAll('a'), function (a) {
							a.addEventListener('click', function (ev) { ev.preventDefault(); });
						});
						Array.prototype.forEach.call(doc.querySelectorAll('form'), function (f) {
							f.addEventListener('submit', function (ev) { ev.preventDefault(); });
						});
					} catch (e) { /* srcdoc is same-origin; nothing to neutralize otherwise */ }
				});
				sec.appendChild(iframe);
				frame.appendChild(sec);
			}

			function appendReportPreview(frame, report) {
				var sec = previewExtraSection(
					t('Board report'),
					t('The actual PDF the export produces, rendered with this survey’s theme.'));
				if (!report || !report.available) {
					sec.appendChild(S.el('p', { 'class': 'svc-muted', 'data-svc-preview-report-unavailable': '1',
						text: t('Board reports are a licensed feature. The preview shows the same gate as the export.') }));
					frame.appendChild(sec);
					return;
				}
				try {
					var raw = atob(String(report.pdf_base64 || ''));
					var bytes = new Uint8Array(raw.length);
					for (var i = 0; i < raw.length; i++) { bytes[i] = raw.charCodeAt(i); }
					var url = URL.createObjectURL(new Blob([bytes], { type: 'application/pdf' }));
					previewObjectUrls.push(url);
					sec.appendChild(S.el('iframe', {
						'class': 'svc-preview-report', title: t('Board report preview'),
						src: url, 'data-svc-preview-report': '1'
					}));
				} catch (e) {
					sec.appendChild(S.el('p', { 'class': 'svc-muted',
						text: t('The report preview could not be rendered.') }));
				}
				frame.appendChild(sec);
			}

			function renderPreview(frame, p) {
				var mode = p.mode || 'internal';
				var chrome = p.chrome === 'guest' ? 'guest' : 'app';
				revokePreviewUrls();
				frame.innerHTML = '';
				frame.className = 'svc-preview-frame svc-preview-frame--' + chrome;
				if (!p.available) {
					frame.appendChild(S.el('p', { 'class': 'svc-preview-unavailable', role: 'status',
						text: t('This respondent mode is unavailable on this instance. The read-only rendering below is only a design preview.') }));
				}
				var shell = S.el('div', { 'class': 'svc-preview-chrome svc-preview-chrome--' + chrome });
				shell.appendChild(S.el('div', { 'class': 'svc-preview-chrome__bar' }, [
					S.badge(chrome === 'guest' ? 'info' : 'success', chrome === 'guest' ? t('Guest page') : t('In-app page')),
					S.el('span', { 'class': 'svc-muted', text: previewModeLabel(mode) + ' · ' + t('read-only preview') })
				]));
				var ballot = S.el('div', { 'class': 'svc-ballot svc-preview-ballot' });
				if (chrome === 'guest') {
					// §10.9: themes apply to the respondent surface only. The
					// surrounding preview chrome stays in-app and unthemed.
					applyPreviewTheme(ballot, p.theme);
					ballot.classList.add('svc-preview-ballot--themed');
				}
				var survey = p.survey || {};
				ballot.appendChild(S.el(chrome === 'guest' ? 'h1' : 'h2', {
					'class': chrome === 'guest' ? 'svc-guest-title' : '',
					text: survey.title || ''
				}));
				if (survey.description) {
					ballot.appendChild(S.el('p', {
						'class': chrome === 'guest' ? 'svc-guest-text' : 'svc-muted',
						text: survey.description
					}));
				}
				var previewQs = p.questions || [];
				var previewGroups = [];
				var previewLastKey = null;
				previewQs.forEach(function (q) {
					var key = String(q.section === undefined || q.section === null ? 0 : q.section);
					if (key !== previewLastKey) {
						previewGroups.push({ title: q.section_title || '', items: [] });
						previewLastKey = key;
					}
					previewGroups[previewGroups.length - 1].items.push(q);
				});
				var previewTitled = previewGroups.some(function (g) { return String(g.title).trim() !== ''; });
				if (!previewQs.length) {
					ballot.appendChild(S.el('ol', { 'class': 'svc-qlist' }, [
						S.el('li', { 'class': 'svc-muted', text: t('No questions yet.') })
					]));
				} else if (previewGroups.length > 1 || previewTitled) {
					// US-003 parity: the preview mirrors the paged ballot.
					var previewPages = [];
					previewGroups.forEach(function (g, gi) {
						var pageEl = S.el('section', { 'class': 'svc-ballot__page' });
						pageEl.appendChild(S.el('header', { 'class': 'svc-ballot__section' }, [
							S.el('h3', { text: g.title || t('Section %s', [gi + 1]) }),
							S.el('p', { 'class': 'svc-muted', text: t('Section %s of %s', [gi + 1, previewGroups.length]) })
						]));
						var ol = S.el('ol', { 'class': 'svc-qlist' });
						g.items.forEach(function (q) { ol.appendChild(renderPreviewQuestion(q, mode)); });
						pageEl.appendChild(ol);
						ballot.appendChild(pageEl);
						previewPages.push(pageEl);
					});
					if (previewPages.length > 1) {
						var pIdx = 0;
						var pStatus = S.el('span', { 'class': 'svc-muted', role: 'status' });
						var pBack = S.el('button', { 'class': 'svc-btn', type: 'button' }, [t('Back')]);
						var pNext = S.el('button', { 'class': 'svc-btn svc-btn--primary', type: 'button' }, [t('Next section')]);
						var pager = S.el('nav', { 'class': 'svc-pager', 'aria-label': t('Sections') }, [pStatus, pBack, pNext]);
						function showPreviewPage(i, focus) {
							pIdx = Math.max(0, Math.min(i, previewPages.length - 1));
							previewPages.forEach(function (pg, k) { pg.hidden = k !== pIdx; });
							pStatus.textContent = t('Section %s of %s', [pIdx + 1, previewPages.length]);
							pBack.disabled = pIdx === 0;
							pNext.hidden = pIdx === previewPages.length - 1;
							if (focus) {
								var h = previewPages[pIdx].querySelector('h3');
								h.setAttribute('tabindex', '-1');
								h.focus();
							}
						}
						pBack.addEventListener('click', function () { showPreviewPage(pIdx - 1, true); });
						pNext.addEventListener('click', function () { showPreviewPage(pIdx + 1, true); });
						ballot.appendChild(pager);
						showPreviewPage(0, false);
					}
				} else {
					var list = S.el('ol', { 'class': 'svc-qlist' });
					previewQs.forEach(function (q) {
						list.appendChild(renderPreviewQuestion(q, mode));
					});
					ballot.appendChild(list);
				}
				ballot.appendChild(S.el('div', { 'class': 'svc-ballot__foot svc-preview-ballot__foot' }, [
					S.el('button', {
						'class': 'svc-btn svc-btn--primary svc-btn--lg', type: 'button', disabled: true
					}, [t('Submit response')]),
					S.el('p', { 'class': 'svc-hint', text: t('Preview only — answers cannot be entered or submitted here.') })
				]));
				shell.appendChild(ballot);
				frame.appendChild(shell);
				// US-072 AC-2: the same preview pipeline also renders the mail and
				// the board report in the selected theme (server-produced, real
				// renderers; read-only by construction).
				if (p.mail && p.mail.html) {
					appendMailPreview(frame, p.mail);
				}
				if (p.report) {
					appendReportPreview(frame, p.report);
				}
			}

			function openPreview() {
				var selectedMode = 'internal';
				var modeButtons = {};
				var modeOrder = ['internal', 'invited', 'open'];
				var frame = S.el('div', { 'class': 'svc-preview-frame', 'aria-live': 'polite' }, [
					S.el('p', { 'class': 'svc-muted', text: t('Loading preview…') })
				]);
				var picker = S.el('div', {
					'class': 'svc-preview-modes', role: 'radiogroup', 'aria-label': t('Respondent mode')
				});

				function selectMode(mode, focus) {
					selectedMode = mode;
					modeOrder.forEach(function (m) {
						var btn = modeButtons[m];
						btn.setAttribute('aria-checked', m === mode ? 'true' : 'false');
						btn.tabIndex = m === mode ? 0 : -1;
					});
					if (focus) { modeButtons[mode].focus(); }
					loadMode(mode);
				}

				function moveMode(delta) {
					var idx = modeOrder.indexOf(selectedMode);
					var next = modeOrder[(idx + delta + modeOrder.length) % modeOrder.length];
					selectMode(next, true);
				}

				modeOrder.forEach(function (mode) {
					var state = S.el('span', { 'class': 'svc-preview-mode__state' });
					var btn = S.el('button', {
						'class': 'svc-preview-mode', type: 'button', role: 'radio',
						'aria-checked': mode === selectedMode ? 'true' : 'false',
						tabindex: mode === selectedMode ? '0' : '-1'
					}, [
						S.el('span', { 'class': 'svc-preview-mode__label', text: previewModeLabel(mode) }),
						state
					]);
					btn.addEventListener('click', function () { selectMode(mode, false); });
					btn.addEventListener('keydown', function (ev) {
						if (ev.key === 'ArrowRight' || ev.key === 'ArrowDown') {
							ev.preventDefault(); moveMode(1);
						} else if (ev.key === 'ArrowLeft' || ev.key === 'ArrowUp') {
							ev.preventDefault(); moveMode(-1);
						}
					});
					modeButtons[mode] = btn;
					btn._stateNode = state;
					picker.appendChild(btn);
				});

				function updateAvailability(map) {
					modeOrder.forEach(function (mode) {
						var available = map[mode] !== false;
						modeButtons[mode].classList.toggle('svc-preview-mode--unavailable', !available);
						modeButtons[mode]._stateNode.textContent = available ? '' : t('Unavailable on this instance');
					});
				}

				function loadMode(mode) {
					var seq = ++previewSeq;
					frame.innerHTML = '';
					frame.appendChild(S.el('p', { 'class': 'svc-muted', text: t('Loading preview…') }));
					S.api('/surveys/' + id + '/preview?mode=' + encodeURIComponent(mode)).then(function (r) {
						if (seq !== previewSeq) { return; }
						var p = r.preview || {};
						updateAvailability(p.modes || {});
						renderPreview(frame, p);
					}).catch(function (e) {
						if (seq !== previewSeq) { return; }
						frame.innerHTML = '';
						frame.appendChild(S.el('p', { 'class': 'svc-preview-unavailable', role: 'alert',
							text: (e && e.message) || t('The preview could not be loaded.') }));
					});
				}

				var dlgApi = S.openDialog({
					title: t('Preview as respondent'),
					wide: true,
					body: S.el('div', { 'class': 'svc-preview-dialog' }, [
						S.el('p', { 'class': 'svc-muted',
							text: t('Choose the respondent mode. Questions and approved suggestions come from the saved survey; nothing can be submitted.') }),
						picker,
						frame
					]),
					submitLabel: t('Done'),
					onSubmit: function () {}
				});
				dlgApi.dialog.addEventListener('close', revokePreviewUrls);
				loadMode(selectedMode);
			}

			/* ---------- publish confirmation + post-publish distribution ---------- */
			function tierLabel(v) {
				if (v === 'anonymous') { return t('Anonymous — identity is never recorded'); }
				if (v === 'identified') { return t('Identified — name shown with the answer'); }
				return t('Confidential — identity stored, hidden from results');
			}

			function visibilityLabel(v) {
				if (v === 'managers') { return t('Owner and managers'); }
				if (v === 'participants') { return t('Everyone who answered'); }
				if (v === 'instance') { return t('Everyone on this instance'); }
				return t('Owner only');
			}

			function yesNo(v) { return v ? t('Yes') : t('No'); }

			function summaryRow(label, value) {
				return [
					S.el('dt', { text: label }),
					S.el('dd', { text: value })
				];
			}

			function openPublishNextSteps() {
				S.openDialog({
					title: t('Survey published'),
					body: S.el('div', { 'class': 'svc-form-grid' }, [
						S.el('p', { text: t('The survey is open. You can now assign internal respondents, send invitations, or create share links.') }),
						S.el('p', { 'class': 'svc-muted', text: t('If you share later, the Participation page remains available from the editor and survey list.') })
					]),
					submitLabel: t('Manage distribution'),
					cancelLabel: t('Share later'),
					onSubmit: function () {
						location.href = S.appBase() + '/surveys/' + id + '/participation';
					}
				});
			}

			function openPublishConfirm(s) {
				var rows = [];
				rows = rows.concat(summaryRow(t('Anonymity'), tierLabel(s.tier)));
				rows = rows.concat(summaryRow(t('Results visible to'), visibilityLabel(s.results_visibility)));
				rows = rows.concat(summaryRow(t('Opens'), s.opens_at ? S.fmtDateTime(s.opens_at) : t('Immediately on publish')));
				rows = rows.concat(summaryRow(t('Closes'), s.closes_at ? S.fmtDateTime(s.closes_at) : t('Only when you close it')));
				rows = rows.concat(summaryRow(t('One response per person'), yesNo(!!s.one_response)));
				rows = rows.concat(summaryRow(t('Allow changing answers'), yesNo(!!s.allow_change)));
				S.openDialog({
					title: t('Publish survey?'),
					body: S.el('div', { 'class': 'svc-form-grid' }, [
						S.el('p', { text: t('Publishing opens this survey for the distribution channels you create. Check the irreversible privacy settings before continuing.') }),
						S.el('dl', { 'class': 'svc-publish-summary' }, rows),
						S.el('div', { 'class': 'svc-publish-warning' }, [
							S.el('strong', { text: t('What happens after the first response?') }),
							S.el('ul', {}, [
								S.el('li', { text: t('Anonymity cannot be relaxed and results visibility cannot be narrowed.') }),
								S.el('li', { text: t('One-response and answer-changing rules lock in.') }),
								S.el('li', { text: t('Editing questions creates a separate draft version instead of changing live ballots.') })
							])
						])
					]),
					submitLabel: t('Publish survey'),
					cancelLabel: t('Cancel'),
					onSubmit: function () {
						return S.api('/surveys/' + id + '/publish', { method: 'POST' }).then(function () {
							s.status = 'open';
							currentSurvey = s;
							renderStatus(s);
							renderSharing(s);
							S.toast('success', t('Survey published'));
							window.setTimeout(openPublishNextSteps, 0);
						});
					}
				});
			}

			function renderStatus(s) {
				var actions = mount.querySelector('[data-svc-page-actions]');
				actions.innerHTML = '';
				var save = S.el('button', {
					'class': 'svc-btn svc-btn--primary', type: 'button',
					onclick: function () {
						window.clearTimeout(autosaveTimer);
						saveAll();
					}
				}, [t('Save')]);
				actions.insertBefore(autosaveStatus, actions.firstChild);
				actions.appendChild(save);
				actions.appendChild(S.el('button', {
					'class': 'svc-btn', type: 'button',
					onclick: openPreview
				}, [t('Preview')]));
				if (s.status === 'draft') {
					actions.appendChild(S.el('button', {
						'class': 'svc-btn', type: 'button',
						onclick: function () {
							if (!questions.length) {
								S.openDialog({
									title: t('Add a question first'),
									body: S.el('p', { 'class': 'svc-muted',
										text: t('A survey needs at least one question before it can be published.') }),
									submitLabel: t('Understood'),
									onSubmit: function () {}
								});
								return;
							}
							saveAll({ silent: true }).then(function (result) {
								if (result === 'saved' && currentSurvey) {
									openPublishConfirm(currentSurvey);
								}
							});
						}
					}, [t('Publish')]));
				} else if (s.status === 'open') {
					actions.appendChild(S.el('button', {
						'class': 'svc-btn svc-btn--danger', type: 'button',
						onclick: function () {
							S.confirmDialog(t('Close survey'), t('No new responses can be submitted. Results stay available.'))
								.then(function (ok) {
									if (!ok) { return; }
									S.api('/surveys/' + id + '/close', { method: 'POST' }).then(function () { location.reload(); }).catch(fail);
								});
						}
					}, [t('Close survey')]));
				} else if (s.status === 'closed') {
					actions.appendChild(S.el('button', {
						'class': 'svc-btn', type: 'button',
						onclick: function () {
							S.confirmDialog(t('Reopen survey'), t('New responses can be submitted again.'))
								.then(function (ok) {
									if (!ok) { return; }
									S.api('/surveys/' + id + '/reopen', { method: 'POST' }).then(function () { location.reload(); }).catch(fail);
								});
						}
					}, [t('Reopen')]));
					actions.appendChild(S.el('button', {
						'class': 'svc-btn', type: 'button',
						onclick: function () {
							S.confirmDialog(
								t('Archive survey'),
								t('Archiving is terminal: the survey leaves the active list and cannot be reopened. Results and exports stay available; duplicate it if you need another run.'),
								{ confirmLabel: t('Archive'), danger: true }
							).then(function (ok) {
								if (!ok) { return; }
								S.api('/surveys/' + id + '/archive', { method: 'POST' }).then(function () {
									s.status = 'archived';
									currentSurvey = s;
									renderStatus(s);
									renderSharing(s);
									S.toast('success', t('Survey archived'));
								}).catch(fail);
							});
						}
					}, [t('Archive')]));
				}
				actions.appendChild(S.el('button', {
					'class': 'svc-btn', type: 'button',
					onclick: function () {
						S.api('/surveys/' + id + '/duplicate', { method: 'POST' }).then(function (r) {
							var nid = r.survey && r.survey.id ? r.survey.id : null;
							if (nid) { location.href = S.appBase() + '/surveys/' + nid + '/edit'; }
							else { location.reload(); }
						}).catch(fail);
					}
				}, [t('Duplicate survey')]));
				actions.appendChild(S.el('a', { 'class': 'svc-btn', href: S.appBase() + '/surveys/' + id + '/results' }, [t('Results')]));
				actions.appendChild(S.el('a', { 'class': 'svc-btn', href: S.appBase() + '/surveys/' + id + '/participation' }, [t('Participation')]));
				actions.appendChild(S.el('a', { 'class': 'svc-btn', href: S.appBase() + '/surveys/' + id + '/moderation' }, [t('Moderation')]));
				actions.appendChild(S.el('button', {
					'class': 'svc-btn svc-btn--danger', type: 'button',
					onclick: function () {
						S.confirmDialog(t('Delete survey'),
							t('The survey and all its responses are erased. This cannot be undone.'),
							{ confirmLabel: t('Delete'), danger: true })
							.then(function (ok) {
								if (!ok) { return; }
								S.api('/surveys/' + id, { method: 'DELETE' })
									.then(function () { location.href = S.appBase() + '/surveys'; })
									.catch(fail);
							});
					}
				}, [t('Delete')]));
			}

			/**
			 * Client-side pre-flight (UX-5): collect every blocking problem in
			 * ONE list before the save round-trip — never a per-field parade.
			 */
			function preflight() {
				var problems = [];
				// Mirrors SurveyService::MAX_QUESTIONS_PER_SURVEY.
				if (questions.length > 300) {
					problems.push(t('This survey has more than %s questions. Split it into several surveys.', [300]));
				}
				questions.forEach(function (q, i) {
					var label = t('Question %s').replace('%s', String(i + 1));
					if (q.type !== 'info' && (q.title || '').trim() === '') {
						problems.push(label + ': ' + t('the question text is empty'));
					}
					if ((q.type === 'single' || q.type === 'multi')
						&& (!Array.isArray(q.payload.options) || q.payload.options.length === 0)) {
						problems.push(label + ': ' + t('needs at least one option'));
					}
					if ((q.type === 'single' || q.type === 'multi') && Array.isArray(q.payload.options)
						&& q.payload.options.some(function (o) { return (o.text || '').trim() === ''; })) {
						problems.push(label + ': ' + t('has an empty option'));
					}
					if (q.type === 'likert') {
						if (!Array.isArray(q.payload.rows) || q.payload.rows.length === 0) {
							problems.push(label + ': ' + t('needs at least one statement'));
						}
						if (!Array.isArray(q.payload.scale) || q.payload.scale.length < 2) {
							problems.push(label + ': ' + t('needs at least two scale steps'));
						}
					}
				});
				return problems;
			}

			function saveAll(opts) {
				var silent = !!(opts && opts.silent);
				var quiet = !!(opts && opts.quiet);
				var problems = preflight();
				if (problems.length) {
					if (quiet) { return Promise.resolve('invalid'); }
					var ul = S.el('ul', {}, problems.map(function (p) {
						return S.el('li', { text: p });
					}));
					S.openDialog({
						title: t('Please fix these first'),
						body: S.el('div', {}, [
							S.el('p', { 'class': 'svc-muted', text: t('The survey cannot be saved like this:') }),
							ul
						]),
						submitLabel: t('Understood'),
						onSubmit: function () {}
					});
					return Promise.resolve('invalid');
				}
				var payload = Object.assign(collectSettings(), {
					title: mount.querySelector('[data-svc-field="title"]').value,
					description: mount.querySelector('[data-svc-field="description"]').value
				});
				var send = function (p) {
					return S.api('/surveys/' + id, { method: 'PUT', json: p }).catch(function (e) {
						// Widening results visibility on a responded survey
						// re-announces it — the server demands an explicit ack.
						if (e && e.error === 'widen_requires_reannounce') {
							return S.confirmDialog(
								t('Re-announce results visibility?'),
								t('Everyone who answered will be told that more people can now see the results.')
							).then(function (ok) {
								if (!ok) { throw { handled: true }; }
								return send(Object.assign({}, p, { widen_ack: true }));
							});
						}
						throw e;
					});
				};
				var questionDefs = questions.map(function (q) {
					return {
						id: q.id || null,
						type: q.type,
						title: q.title,
						required: q.required === true,
						help_text: q.help_text || null,
						section: q.section || 0,
						section_title: q.section_title || null,
						demographic: q.demographic === true,
						payload: q.payload
					};
				});
				return send(payload).then(function (r) {
					if (r && r.survey) { currentSurvey = r.survey; }
					return S.api('/surveys/' + id + '/questions', { method: 'PUT', json: { questions: questionDefs } });
				}).then(function (r) {
					var currentId = parseInt(id, 10);
					var savedId = r && r.survey_id ? parseInt(r.survey_id, 10) : currentId;
					if (savedId !== currentId) {
						// NN-04: the live survey kept its ballots; the edit landed
						// on a draft clone. Send the author to the survey they now own.
						try { sessionStorage.setItem('svc_clone_notice_' + savedId, '1'); } catch (e) { /* optional notice only */ }
						location.href = S.appBase() + '/surveys/' + savedId + '/edit';
						return 'cloned';
					}
					if (!silent) { S.toast('success', t('Saved')); }
					return 'saved';
				}).catch(function (e) {
					if (!e || !e.handled) { fail(e); }
					return 'failed';
				});
			}

			mount.addEventListener('input', scheduleAutosave);
			mount.addEventListener('change', scheduleAutosave);

			mount.querySelector('[data-svc-add-question]').addEventListener('click', function () {
				var ty = addType.value;
				questions.push({
					title: '', type: ty, required: ty === 'consent',
					help_text: '', section: 0, section_title: '', demographic: false,
					payload: defaultPayload(ty)
				});
				renderAll();
				var items = mount.querySelectorAll('.svc-qedit');
				if (items.length) {
					var last = items[items.length - 1];
					last.scrollIntoView({ block: 'center' });
					var inp = last.querySelector('input[type="text"]');
					if (inp) { inp.focus(); }
				}
			});
		},

		results: function () {
			var mount = document.querySelector('[data-svc-results]');
			var id = mount.getAttribute('data-svc-survey-id');
			var demoQuestions = null;

			function renderResults(r) {
				var res = r.results || {};
				var strip = mount.querySelector('[data-svc-turnout]');
				var resultsEmpty = mount.querySelector('[data-svc-results-empty]');
				if (resultsEmpty) {
					var answeredSoFar = ((res.turnout || {}).answered) || res.n || 0;
					resultsEmpty.hidden = answeredSoFar !== 0;
				}
				/* US-046 slice picker — one demographic axis at a time. */
				if (!demoQuestions && res.demographic_questions) {
					demoQuestions = res.demographic_questions;
					var picker = S.el('div', { 'class': 'svc-form-row' });
					var sel = S.el('select', { 'class': 'svc-input', 'data-svc-slice': '1',
						id: 'svc-slice-' + id, 'aria-label': t('Slice by group') });
					picker.appendChild(S.el('label', { 'class': 'svc-label',
						'for': 'svc-slice-' + id, text: t('Slice by group') }));
					sel.appendChild(S.el('option', { value: '' }, [t('All responses')]));
					demoQuestions.forEach(function (d) {
						(d.options || []).forEach(function (o) {
							sel.appendChild(S.el('option',
								{ value: d.id + '|' + o.id }, [d.title + ': ' + o.text]));
						});
					});
					picker.appendChild(sel);
					sel.addEventListener('change', function () {
						var parts = sel.value ? sel.value.split('|') : [];
						load(parts.length === 2 ? parts[0] : null,
							parts.length === 2 ? parts[1] : null);
					});
					strip.parentNode.insertBefore(picker, strip);
				}
				var sliceInfo = mount.querySelector('[data-svc-slice-info]');
				if (sliceInfo) { sliceInfo.remove(); }
				if (res.slice) {
					var sel2 = mount.querySelector('[data-svc-slice]');
					if (sel2) { sel2.value = res.slice.question_id + '|' + res.slice.option_id; }
					mount.querySelector('[data-svc-turnout]').insertAdjacentElement('afterend',
						S.el('p', { 'class': 'svc-hint', 'data-svc-slice-info': '1',
							text: res.n === null
								? t('Showing only the group "%s".', [res.slice.question_title])
								: t('Showing only the group "%s" (%s responses).', [res.slice.question_title, res.n]) }));
				}
				strip.innerHTML = '';
				var to = res.turnout || {};
				[['Invited', to.assigned], ['Answered', to.answered],
					['Pending', to.pending], ['Declined', to.declined],
					['Turnout', to.participation_pct !== null && to.participation_pct !== undefined ? to.participation_pct + '%' : null],
					['Quorum', to.quorum_met === null || to.quorum_met === undefined ? null : (to.quorum_met ? t('Met') : t('Not met'))]
				].forEach(function (pair) {
					if (pair[1] === null || pair[1] === undefined) { return; }
					strip.appendChild(S.el('article', { 'class': 'svc-stat-tile' }, [
						S.el('span', { 'class': 'svc-stat-tile__label', text: t(pair[0]) }),
						S.el('span', { 'class': 'svc-stat-tile__value', text: String(pair[1]) })]));
				});
				if (!mount.querySelector('[data-svc-poll-note]')) {
					strip.insertAdjacentElement('afterend', S.el('p', {
						'class': 'svc-hint', 'data-svc-poll-note': '1',
						text: t('Results refresh automatically while this page stays open.')
					}));
				}
				var list = mount.querySelector('[data-svc-results-list]');
				list.innerHTML = '';
				(res.questions || []).forEach(function (q) {
					var body = S.el('div', { 'class': 'svc-result__body' });
					if (q.suppressed) {
						body.appendChild(S.el('p', { 'class': 'svc-muted', text: t('Too few responses to show results safely (needs at least 5).') }));
					} else {
						renderAggregate(q, body);
					}
					list.appendChild(S.el('li', { 'class': 'svc-entity-card' }, [
						S.el('h3', { text: q.title }), body]));
				});
				/* US-044 trend: one column per earlier run + this run. */
				mount.querySelector('[data-svc-trend]').hidden = true;
				mount.querySelector('[data-svc-trend-table]').innerHTML = '';
				var runs = ((r.trend || {}).runs) || [];
				if (runs.length) {
					var selfRows = {};
					(res.questions || []).forEach(function (q) {
						selfRows[q.title + '|' + q.type] = q.suppressed
							? { suppressed: true } : { suppressed: false, aggregate: q.aggregate };
					});
					var cols = runs.map(function (run) {
						return { title: run.title, rows: run.rows || {} };
					});
					cols.push({ title: t('This run'), rows: selfRows });
					var keys = [];
					cols.forEach(function (c) {
						Object.keys(c.rows).forEach(function (k) {
							if (keys.indexOf(k) === -1) { keys.push(k); }
						});
					});
					mount.querySelector('[data-svc-trend]').hidden = keys.length === 0;
					if (keys.length) {
						var thead = S.el('thead', {}, [S.el('tr', {},
							[S.el('th', { scope: 'col', text: t('Question') })]
								.concat(cols.map(function (c) {
									return S.el('th', { scope: 'col', text: c.title });
								})))]);
						var suppressedAny = false;
						var tbody = S.el('tbody', {}, keys.map(function (k) {
							return S.el('tr', {},
								[S.el('th', { scope: 'row', text: k.split('|')[0] })]
									.concat(cols.map(function (c) {
										var cell = c.rows[k];
										var txt = '–';
										if (cell) {
											if (cell.suppressed) {
												txt = t('Too few');
												suppressedAny = true;
											} else {
												var a = cell.aggregate || {};
												if (typeof a.mean === 'number') { txt = String(a.mean); }
												else if (typeof a.nps === 'number') { txt = String(a.nps); }
												else if (a.pct) {
													var best = 0;
													Object.keys(a.pct).forEach(function (o) { best = Math.max(best, a.pct[o]); });
													txt = best + '%';
												} else if (typeof a.granted === 'number' && a.count) {
													txt = Math.round(100 * a.granted / a.count) + '%';
												}
											}
										}
										return S.el('td', { 'data-cell': c.title, text: txt });
									})));
						}));
						mount.querySelector('[data-svc-trend-table]').appendChild(
							S.el('table', { 'class': 'svc-table svc-table--cards' }, [thead, tbody]));
						if (suppressedAny) {
							mount.querySelector('[data-svc-trend-table]').appendChild(
								S.el('p', { 'class': 'svc-hint',
									text: t('“Too few” means fewer than 5 responses — the value is hidden so nobody can be identified.') }));
						}
					}
				}
			}
			/* US-040: results stay live while the page is open. Polling is
			 * skipped while the tab is hidden or a dialog is open, so a
			 * moderator's in-flight action is never clobbered by a refresh. */
			var pollTimer = null;
			var pollMs = 30000;
			function schedulePoll() {
				if (pollTimer) { window.clearTimeout(pollTimer); }
				pollTimer = window.setTimeout(function () {
					if (document.visibilityState !== 'visible'
						|| document.querySelector('dialog[open]')) {
						schedulePoll();
						return;
					}
					var sel = mount.querySelector('[data-svc-slice]');
					var parts = sel && sel.value ? sel.value.split('|') : [];
					load(parts.length === 2 ? parts[0] : null,
						parts.length === 2 ? parts[1] : null, true);
				}, pollMs);
			}
			function load(sliceQ, sliceO, silent) {
				var url = '/surveys/' + id + '/results';
				if (sliceQ !== null && sliceO !== null) {
					url += '?slice_q=' + encodeURIComponent(sliceQ)
						+ '&slice_o=' + encodeURIComponent(sliceO);
				}
				S.api(url).then(function (r) {
					renderResults(r);
					schedulePoll();
				}).catch(function (e) {
					if (!silent) {
						fail(e);
						retryPanel(mount.querySelector('[data-svc-results-list]'),
							t('Couldn’t load the results.'));
					}
					schedulePoll();
				});
			}
			load(null, null);
			/* US-047 pool summary — manager-level funnel + per-option votes. */
			S.api('/surveys/' + id + '/pool').then(function (r) {
				var qs = ((r.pool || {}).questions) || [];
				if (!qs.length) { return; }
				var sec = mount.querySelector('[data-svc-pool]');
				sec.hidden = false;
				var body = mount.querySelector('[data-svc-pool-body]');
				qs.forEach(function (q) {
					var f = q.funnel || {};
					var card = S.el('article', { 'class': 'svc-entity-card' }, [
						S.el('h3', { text: q.title }),
						S.el('p', { 'class': 'svc-muted', text:
							t('Options: %s · Awaiting review: %s · Approved: %s · Removed: %s · Merged: %s',
								[f.suggested || 0, f.pending || 0, f.approved || 0, f.removed || 0, f.merged || 0]) })]);
					if (q.votes_suppressed) {
						card.appendChild(S.el('p', { 'class': 'svc-hint', 'data-svc-votes-floor': '1',
							text: t('Votes are hidden until at least 5 people have answered this question.') }));
					}
					if ((q.options || []).length) {
						var thead = S.el('thead', {}, [S.el('tr', {},
							[t('Option'), t('Source'), t('Status'), t('Votes'), t('Suggested by')].map(function (h) {
								return S.el('th', { scope: 'col', text: h });
							}))]);
						var tbody = S.el('tbody', {}, q.options.map(function (o) {
							return S.el('tr', {}, [
								S.el('td', { 'data-cell': t('Option'), text: o.date_value ? o.date_value + ' ' + o.text : o.text }),
								S.el('td', { 'data-cell': t('Source'), text: o.source === 'seed' ? t('Organizer') : (o.source === 'suggested' ? t('Suggested') : o.source) }),
								S.el('td', { 'data-cell': t('Status') }, [S.badge(o.status === 'approved' ? 'success' : (o.status === 'pending' ? 'warning' : 'muted'), poolStatusLabel(o.status))]),
								S.el('td', { 'data-cell': t('Votes'), text: o.votes === null || o.votes === undefined ? '–' : String(o.votes) }),
								S.el('td', { 'data-cell': t('Suggested by'), text: o.suggester || '–' })]);
						}));
						card.appendChild(S.el('table', { 'class': 'svc-table svc-table--cards' }, [thead, tbody]));
					}
					body.appendChild(card);
				});
			}).catch(function () { /* pool is manager-only — non-managers get no section */ });
			var actions = mount.querySelector('[data-svc-page-actions]');
			['csv', 'ods', 'pdf'].forEach(function (fmt) {
				actions.appendChild(S.el('a', {
					'class': 'svc-btn',
					href: S.appBase() + '/api/surveys/' + id + '/export/' + fmt
				}, [fmt.toUpperCase()]));
			});
			/* US close-the-loop: publish what the org decided based on the
			 * results — participants see that answering had an effect. */
			actions.appendChild(S.el('button', {
				'class': 'svc-btn svc-btn--primary', type: 'button',
				onclick: function () {
					var body = S.el('textarea', {
						'class': 'svc-input svc-input--area', rows: '6',
						id: 'svc-outcome-body', required: 'required', maxlength: '10000'
					});
					S.openDialog({
						title: t('Publish outcome'),
						body: S.el('div', { 'class': 'svc-form-grid' }, [
							S.el('p', { 'class': 'svc-muted',
								text: t('Tell the participants what you decided or changed because of their answers. The outcome is shared with everyone who may see results.') }),
							S.el('div', { 'class': 'svc-field' }, [
								S.el('label', { 'for': 'svc-outcome-body', text: t('Outcome text') }),
								body
							])
						]),
						submitLabel: t('Publish'),
						onSubmit: function () {
							if (body.value.trim() === '') {
								S.markFieldError(body, t('Write the outcome first'));
								body.focus();
								return false;
							}
							return S.api('/surveys/' + id + '/outcome', {
								method: 'POST', json: { body: body.value.trim() }
							}).then(function () {
								S.toast('success', t('Outcome published'));
							});
						}
					});
				}
			}, [t('Publish outcome')]));
		},

		participation: function () {
			var mount = document.querySelector('[data-svc-participation]');
			var id = mount.getAttribute('data-svc-survey-id');
			var api = '/surveys/' + id;

			/* US-042 manual reminders — one click, but honest about lifecycle
			 * state and about recipients suppressed by the same-day/max ladder. */
			(function () {
				var actions = mount.querySelector('[data-svc-page-actions]');
				if (!actions) { return; }
				var btn = S.el('button', {
					'class': 'svc-btn svc-btn--primary', type: 'button', disabled: true,
					'aria-describedby': 'svc-reminder-state'
				}, [t('Send reminders')]);
				var state = S.el('p', {
					'class': 'svc-hint svc-reminder-state', id: 'svc-reminder-state',
					text: t('Checking whether reminders can be sent…')
				});
				var result = S.el('p', {
					'class': 'svc-hint svc-reminder-result', role: 'status', 'aria-live': 'polite'
				});
				actions.appendChild(btn);
				actions.appendChild(S.el('div', { 'class': 'svc-reminder-copy' }, [state, result]));

				function countsText(r) {
					return t('Reminders: %s enqueued · %s skipped', [r.enqueued || 0, r.skipped || 0]);
				}

				function refreshState() {
					return S.api(api).then(function (r) {
						var status = ((r.survey || {}).status) || '';
						btn.disabled = status !== 'open';
						state.textContent = status === 'open'
							? t('Sends one reminder to pending respondents who have not reached the reminder limit.')
							: t('Reminders are only available while the survey is open. Current status: %s', [status || t('unknown')]);
						return status;
					}).catch(function () {
						btn.disabled = true;
						state.textContent = t('The survey status could not be loaded, so reminders are unavailable.');
						return '';
					});
				}

				btn.addEventListener('click', function () {
					if (btn.disabled) { return; }
					btn.disabled = true;
					btn.setAttribute('aria-busy', 'true');
					result.textContent = t('Sending reminders…');
					S.api(api + '/reminders', { method: 'POST' }).then(function (r) {
						var text = countsText(r);
						if ((r.recipients || 0) === 0) {
							text = t('No pending respondents need a reminder right now.') + ' ' + text;
						}
						result.textContent = text;
						S.toast('success', text);
					}).catch(function (e) {
						result.textContent = '';
						fail(e);
					}).then(function () {
						btn.removeAttribute('aria-busy');
						refreshState();
					});
				});
				refreshState();
			})();

			function tile(label, value) {
				return S.el('article', { 'class': 'svc-stat-tile' }, [
					S.el('span', { 'class': 'svc-stat-tile__label', text: label }),
					S.el('span', { 'class': 'svc-stat-tile__value', text: String(value) })]);
			}

			function badgeFor(status) {
				var map = { pending: 'muted', sent: 'info', answered: 'success',
					declined: 'warning', send_failed: 'danger', bounced: 'danger',
					unsubscribed: 'muted', unused: 'muted', used: 'success', revoked: 'danger' };
				return S.badge(map[status] || 'muted', participationStatusLabel(status));
			}

			/* ---- internal assignments: user/group/team picker, due date, wave ---- */
			(function () {
				var host = mount.querySelector('[data-svc-assign-form]');
				if (!host) { return; }
				var pickerWrap = directoryPicker(t('Users, groups or teams'), ['users', 'groups', 'circles']);
				var dueId = 'svc-assign-due';
				var due = S.el('input', { 'class': 'svc-input', type: 'datetime-local', id: dueId });
				var waveId = 'svc-assign-wave';
				var wave = S.el('select', { 'class': 'svc-input', id: waveId }, [
					S.el('option', { value: 'full', text: t('Full send-out') }),
					S.el('option', { value: 'pilot', text: t('Pilot wave (test group first)') })
				]);
				var submit = S.el('button', { 'class': 'svc-btn svc-btn--primary', type: 'button' }, [t('Assign')]);
				var form = S.el('div', { 'class': 'svc-form-grid' }, [
					pickerWrap.node,
					S.el('div', { 'class': 'svc-field' }, [
						S.el('label', { 'for': dueId, text: t('Due date (optional)') }),
						due,
						S.el('p', { 'class': 'svc-hint', text: t('Shown to respondents; reminders go out before this date.') })
					]),
					S.el('div', { 'class': 'svc-field' }, [
						S.el('label', { 'for': waveId, text: t('Wave') }),
						wave,
						S.el('p', { 'class': 'svc-hint', text: t('Pilot waves require a license — test with a small group first.') })
					]),
					S.el('div', { 'class': 'svc-form-row' }, [submit])
				]);
				host.appendChild(form);
				submit.addEventListener('click', function () {
					var sel = pickerWrap.picker.getSelected();
					if (!sel.length) {
						S.toast('error', t('Pick at least one user, group or team.'));
						return;
					}
					var targets = sel.map(function (item) {
						return { type: item.type, id: item.rawId };
					});
					var body = { targets: targets, wave: wave.value };
					if (due.value) {
						var d = new Date(due.value);
						if (!isNaN(d.getTime())) { body.due_at = d.toISOString(); }
					}
					submit.disabled = true;
					S.api(api + '/assignments', { method: 'POST', json: body })
						.then(function (r) {
							pickerWrap.picker.clear();
							due.value = '';
							S.toast('success', t('Assignments created') + ' (' + (r.created || 0)
								+ ((r.deduped || 0) ? ' · ' + t('already assigned') + ' ' + r.deduped : '') + ')');
							location.reload();
						})
						.catch(function (e) {
							submit.disabled = false;
							fail(e);
						});
				});
			})();

			/* ---- turnout tiles + matrix ---- */
			S.api(api + '/participation').then(function (r) {
				var strip = mount.querySelector('[data-svc-matrix]');
				var to = r.turnout || {};
				strip.appendChild(tile(t('Invited'), to.assigned || 0));
				strip.appendChild(tile(t('Answered'), to.answered || 0));
				strip.appendChild(tile(t('Pending'), to.pending || 0));
				strip.appendChild(tile(t('Declined'), to.declined || 0));
				if (to.participation_pct !== null && to.participation_pct !== undefined) {
					strip.appendChild(tile(t('Turnout'), to.participation_pct + '%'));
				}
				if (to.quorum_met !== null && to.quorum_met !== undefined) {
					strip.appendChild(tile(t('Quorum'), to.quorum_met ? t('Met') : t('Not met')));
				}
				var rows = r.matrix || [];
				var matrixHost = mount.querySelector('[data-svc-matrix-table]');
				var matrixEmpty = mount.querySelector('[data-svc-matrix-empty]');
				var matrixFiltersWrap = mount.querySelector('[data-svc-matrix-filters-wrap]');
				var matrixFilters = mount.querySelector('[data-svc-matrix-filters]');
				var matrixFilter = 'all';
				function matrixStatusLabel(v) {
					var map = { pending: t('Pending'), answered: t('Answered'), declined: t('Declined'), expired: t('Expired') };
					return map[v] || participationStatusLabel(v);
				}
				function paintMatrix() {
					matrixHost.innerHTML = '';
					var visible = rows.filter(function (m) {
						return matrixFilter === 'all' || (m.status || 'pending') === matrixFilter;
					});
					if (matrixEmpty) {
						matrixEmpty.hidden = visible.length !== 0;
						matrixEmpty.textContent = rows.length === 0
							? t('Nobody yet — share a link or send invitations.')
							: t('No participants match this filter.');
					}
					if (!visible.length) { return; }
					var head = ['Channel', 'Participant', 'Status', 'Wave', 'Invited', 'Answered', 'Reminders'];
					var thead = S.el('thead', {}, [S.el('tr', {}, head.map(function (h) {
						return S.el('th', { scope: 'col', text: t(h) });
					}))]);
					var tbody = S.el('tbody', {}, visible.map(function (m) {
						return S.el('tr', {}, [
							S.el('td', { 'data-label': t('Channel'), text: refTypeLabel(m.channel) }),
							S.el('td', { 'data-label': t('Participant'), text: m.uid || t('Guest') }),
							S.el('td', { 'data-label': t('Status') }, [badgeFor(m.status || 'pending')]),
							S.el('td', { 'data-label': t('Wave'), text: waveText(m.wave) }),
							S.el('td', { 'data-label': t('Invited'), text: S.fmtDateTime(m.invited_at) }),
							S.el('td', { 'data-label': t('Answered'), text: S.fmtDateTime(m.answered_at) }),
							S.el('td', { 'data-label': t('Reminders'), text: String(m.reminded_count || 0) })]);
					}));
					matrixHost.appendChild(S.el('div', { 'class': 'table-container' }, [
						S.el('table', { 'class': 'table svc-table svc-table--responsive' }, [thead, tbody])]));
				}
				// Recipe B (same synced pillGroup as the surveys list); only
				// statuses that actually occur get a pill.
				var counts = { all: rows.length };
				rows.forEach(function (m) { var st = m.status || 'pending'; counts[st] = (counts[st] || 0) + 1; });
				if (matrixFilters) {
					[['all', t('All')], ['pending', t('Pending')], ['answered', t('Answered')],
						['declined', t('Declined')], ['expired', t('Expired')]].forEach(function (pair) {
						if (pair[0] !== 'all' && !counts[pair[0]]) { return; }
						matrixFilters.appendChild(S.el('button', {
							type: 'button', 'class': 'svc-filter', 'data-value': pair[0],
							'aria-pressed': pair[0] === 'all' ? 'true' : 'false'
						}, [pair[1] + ' (' + counts[pair[0]] + ')']));
					});
					if (matrixFiltersWrap) { matrixFiltersWrap.hidden = rows.length < 2; }
					if (window.CheckViewComponents && typeof window.CheckViewComponents.pillGroup === 'function') {
						window.CheckViewComponents.pillGroup(matrixFilters, function (value) {
							matrixFilter = value || 'all';
							paintMatrix();
						});
					}
				}
				paintMatrix();
			}).catch(fail);

			/* ---- share links ---- */
			var linksUl = mount.querySelector('[data-svc-links]');
			var linksEmpty = mount.querySelector('[data-svc-links-empty]');
			function linkUrlKey(linkId) { return 'svc_link_url_' + id + '_' + linkId; }

			function loadLinks() {
				linksUl.innerHTML = '';
				S.api(api + '/sharelinks').then(function (r) {
					var links = r.links || [];
					linksEmpty.hidden = links.length !== 0;
					links.forEach(function (l) {
						var url = sessionStorage.getItem(linkUrlKey(l.id));
						var actions = [S.el('button', {
							'class': 'svc-btn svc-btn--danger', type: 'button',
							onclick: function () { revokeLink(l); }
						}, [t('Revoke')])];
						if (url && !l.revoked) {
							actions.unshift(S.el('button', {
								'class': 'svc-btn', type: 'button',
								onclick: function () { poster(l, url); }
							}, [t('QR poster')]));
							if ((l.allowed_domains || []).length > 0) {
								actions.unshift(S.el('button', {
									'class': 'svc-btn', type: 'button',
									onclick: function () { embedSnippet(url); }
								}, [t('Embed')]));
							}
						}
						linksUl.appendChild(S.el('li', { 'class': 'svc-entity-card' }, [
							S.el('p', {}, [
								S.el('strong', { text: l.label || t('Share link') }), ' ',
								l.revoked ? badgeFor('revoked') : S.badge(l.kiosk ? 'info' : 'success', l.kiosk ? t('Kiosk') : t('Active'))
							]),
							S.el('p', { 'class': 'svc-muted', text: t('Created') + ' ' + S.fmtDateTime(l.created_at)
								+ (l.expires_at ? ' · ' + t('Expires') + ' ' + S.fmtDateTime(l.expires_at) : '') }),
							url ? S.el('p', { 'class': 'svc-muted svc-mono', text: url }) : null,
							S.el('div', { 'class': 'svc-entity-card__actions' }, actions)]));
					});
				}).catch(fail);
			}

			function embedSnippet(url) {
				var base = location.origin + S.appBase() + '/embed.js';
				function snippet(variant) {
					var attrs = variant === 'tab' ? ' data-variant="tab" data-label="Feedback"' : '';
					return '<script src="' + base + '" data-src="' + url + '"' + attrs + ' async><\/script>';
				}
				function snippetRow(label, code) {
					var ta = S.el('textarea', {
						'class': 'svc-input', readonly: true, rows: '3',
						'aria-label': label
					});
					ta.value = code;
					var copyBtn = S.el('button', {
						'class': 'svc-btn svc-btn--secondary', type: 'button',
						text: t('Copy'),
						onclick: function () {
							ta.select();
							navigator.clipboard.writeText(ta.value).then(function () {
								S.toast('success', t('Copied'));
							}).catch(function () { ta.select(); });
						}
					});
					return S.el('div', { 'class': 'svc-field' }, [
						S.el('label', { 'class': 'svc-label', text: label }),
						ta, copyBtn
					]);
				}
				S.openDialog({
					title: t('Embed this survey'),
					wide: true,
					body: S.el('div', { 'class': 'svc-form-grid' }, [
						S.el('p', { 'class': 'svc-muted', text: t('Paste one of these snippets into your website. The survey only loads on the domains you allowed.') }),
						snippetRow(t('Inline embed'), snippet('inline')),
						snippetRow(t('Floating feedback tab'), snippet('tab'))
					]),
					submitLabel: t('Done')
				});
			}

			function poster(l, url) {
				S.download(api + '/sharelinks/' + l.id + '/qr', { method: 'POST', json: { url: url } })
					.then(function (blob) { S.saveBlob(blob, 'surveycheck-' + id + '-poster.svg'); })
					.catch(fail);
			}

			function revokeLink(l) {
				S.confirmDialog(t('Revoke share link'),
					t('The link stops working immediately. Guests already on the page can finish, nobody new can start.'))
					.then(function (ok) {
						if (!ok) return;
						S.api(api + '/sharelinks/' + l.id, { method: 'DELETE' }).then(loadLinks).catch(fail);
					});
			}

			mount.querySelector('[data-svc-link-create]').addEventListener('click', function () {
				var grid = S.el('div', { 'class': 'svc-form-grid' }, [
					S.el('div', { 'class': 'svc-field' }, [
						S.el('label', { 'class': 'svc-label', 'for': 'svc-link-label', text: t('Label (optional)') }),
						S.el('input', { 'class': 'svc-input', type: 'text', id: 'svc-link-label',
							name: 'label', maxlength: '120', placeholder: t('e.g. Poster in the lobby') })
					]),
					S.el('div', { 'class': 'svc-field' }, [
						S.el('label', { 'class': 'svc-label', 'for': 'svc-link-expires', text: t('Expires at (optional)') }),
						S.el('input', { 'class': 'svc-input', type: 'datetime-local', id: 'svc-link-expires', name: 'expires_at' }),
						S.el('p', { 'class': 'svc-hint', text: t('Empty = the link never expires.') })
					]),
					S.el('div', { 'class': 'svc-field svc-field--inline' }, [
						S.el('label', { 'class': 'svc-choice' }, [
							S.el('input', { type: 'checkbox', name: 'kiosk', value: '1' }),
							S.el('span', { 'class': 'svc-choice__label', text: t('Kiosk mode — the page resets for the next person after each submit') })
						])
					]),
					S.el('div', { 'class': 'svc-field' }, [
						S.el('label', { 'class': 'svc-label', 'for': 'svc-link-domains', text: t('Allowed embed domains (optional)') }),
						S.el('input', { 'class': 'svc-input', type: 'text', id: 'svc-link-domains', name: 'allowed_domains',
							placeholder: 'example.org, www.example.org' }),
						S.el('p', { 'class': 'svc-hint', text: t('Comma-separated hostnames. Only these sites may embed this survey. Embeds require a license.') })
					])
				]);
				S.openDialog({
					title: t('Create share link'),
					body: grid,
					submitLabel: t('Create'),
					onSubmit: function (fd) {
						var body = { label: String(fd.get('label') || '').trim() };
						var exp = String(fd.get('expires_at') || '').trim();
						if (exp !== '') {
							var d = new Date(exp);
							if (!isNaN(d.getTime())) { body.expires_at = d.toISOString(); }
						}
						if (fd.get('kiosk')) { body.kiosk = true; }
						var domains = String(fd.get('allowed_domains') || '')
							.split(',').map(function (x) { return x.trim(); })
							.filter(function (x) { return x !== ''; });
						if (domains.length) { body.allowed_domains = domains; }
						return S.api(api + '/sharelinks', { method: 'POST', json: body })
							.then(function (r) {
								sessionStorage.setItem(linkUrlKey(r.link_id), r.url);
								showLinkOnce(r.url);
								loadLinks();
							});
					}
				});
			});
			loadLinks();

			function showLinkOnce(url) {
				var codeUrl = url.replace(/\/s\/([^/]+)$/, '/c/$1');
				S.openDialog({
					title: t('Share link created'),
					body: S.el('div', {}, [
						S.el('p', { 'class': 'svc-dialog__text', text: t('Copy the link now — it is only shown once.') }),
						S.el('label', { 'class': 'svc-label', 'for': 'svc-created-link-url', text: t('Share link URL') }),
						S.el('input', { 'class': 'svc-input svc-mono', type: 'text', readonly: true,
							id: 'svc-created-link-url', value: url, onclick: function () { this.select(); } }),
						S.el('label', { 'class': 'svc-label', 'for': 'svc-created-code-url', text: t('Voting-code entry URL') }),
						S.el('input', { 'class': 'svc-input svc-mono', type: 'text', readonly: true,
							id: 'svc-created-code-url', value: codeUrl, onclick: function () { this.select(); } }),
						S.el('p', { 'class': 'svc-hint', text: t('Use the second address on printed voting-code slips.') })
					]),
					submitLabel: t('Done'),
					onSubmit: function () {}
				});
			}

			/* ---- invitations ---- */
			var invUl = mount.querySelector('[data-svc-invites]');
			var invEmpty = mount.querySelector('[data-svc-invites-empty]');
			function loadInvites() {
				invUl.innerHTML = '';
				S.api(api + '/invitations').then(function (r) {
					var invs = r.invitations || [];
					invEmpty.hidden = invs.length !== 0;
					invs.forEach(function (i) {
						invUl.appendChild(S.el('li', { 'class': 'svc-entity-card' }, [
							S.el('p', {}, [S.el('strong', { text: i.email }), ' ', badgeFor(i.status)]),
							S.el('p', { 'class': 'svc-muted', text:
								(i.sent_at ? t('Sent') + ' ' + S.fmtDateTime(i.sent_at) : t('Not sent yet'))
								+ (i.wave ? ' · ' + t('Wave') + ': ' + waveText(i.wave) : '')
								+ (i.answered_at ? ' · ' + t('Answered') + ' ' + S.fmtDateTime(i.answered_at) : '') })]));
					});
				}).catch(fail);
			}

			mount.querySelector('[data-svc-inv-create]').addEventListener('click', function () {
				var emails = mount.querySelector('[data-svc-inv-emails]').value
					.split(/[\n,;]+/).map(function (e) { return e.trim(); })
					.filter(function (e) { return e !== ''; });
				var bad = emails.filter(function (e) { return !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(e); });
				if (emails.length === 0 || bad.length) {
					S.markFieldError(mount.querySelector('[data-svc-inv-emails]'),
						emails.length === 0 ? t('Enter at least one address')
							: t('Invalid address') + ': ' + bad[0]);
					return;
				}
				S.clearFieldError(mount.querySelector('[data-svc-inv-emails]'));
				var send = mount.querySelector('[data-svc-inv-send]').checked;
				var waveEl = mount.querySelector('[data-svc-inv-wave]');
				var afterEl = mount.querySelector('[data-svc-inv-sendafter]');
				var invBody = {
					recipients: emails.map(function (e) { return { email: e }; }),
					send: send,
					wave: waveEl ? waveEl.value : 'full'
				};
				if (afterEl && afterEl.value) {
					var ad = new Date(afterEl.value);
					if (!isNaN(ad.getTime())) { invBody.send_after = ad.toISOString(); }
				}
				S.api(api + '/invitations', { method: 'POST', json: invBody })
					.then(function (r) {
						mount.querySelector('[data-svc-inv-emails]').value = '';
						S.toast('success', t('Invitations added') + ' (' + (r.created || 0) +
							((r.deduped || r.suppressed || r.invalid)
								? ' · ' + t('skipped') + ' ' + ((r.deduped || 0) + (r.suppressed || 0) + (r.invalid || 0)) : '') + ')');
						loadInvites();
					}).catch(fail);
			});
			loadInvites();

			/* ---- voting codes ---- */
			var codesOut = mount.querySelector('[data-svc-codes-out]');
			var codesList = mount.querySelector('[data-svc-codes-list]');
			var codeEntryInput = mount.querySelector('[data-svc-code-entry-url]');
			var lastBatch = null;
			var lastCodes = [];
			var mintedBefore = false;
			var codesNote = S.el('p', {
				'class': 'svc-hint', 'data-svc-codes-note': '1', role: 'status', hidden: true
			});
			if (codesOut && codesOut.parentNode) { codesOut.insertAdjacentElement('afterend', codesNote); }
			var slipHost = S.el('div', { 'data-svc-code-slips': '', 'class': 'svc-print-only', 'aria-hidden': 'true' });
			mount.appendChild(slipHost);
			function deriveCodeEntryUrl() {
				var prefix = linkUrlKey(id + '_');
				for (var i = 0; i < sessionStorage.length; i++) {
					var key = sessionStorage.key(i);
					if (key && key.indexOf(prefix) === 0) {
						var url = sessionStorage.getItem(key) || '';
						var codeUrl = url.replace(/\/s\/([^/]+)$/, '/c/$1');
						if (codeUrl !== url) { return codeUrl; }
					}
				}
				return '';
			}
			function syncCodeEntryUrl() {
				if (codeEntryInput.value === '') { codeEntryInput.value = deriveCodeEntryUrl(); }
			}
			function renderCodeSlips(entryUrl) {
				slipHost.innerHTML = '';
				lastCodes.forEach(function (code) {
					slipHost.appendChild(S.el('article', { 'class': 'svc-code-slip' }, [
						S.el('h2', { text: t('Survey voting code') }),
						S.el('p', { 'class': 'svc-code-slip__step', text: t('1. Open the code-entry page:') }),
						S.el('p', { 'class': 'svc-code-slip__url', text: entryUrl }),
						S.el('p', { 'class': 'svc-code-slip__step', text: t('2. Enter this single-use code:') }),
						S.el('p', { 'class': 'svc-code-slip__code', text: code }),
						S.el('p', { 'class': 'svc-code-slip__small', text: t('Keep this slip private. The code can be used once.') })
					]));
				});
			}
			mount.querySelector('[data-svc-codes-mint]').addEventListener('click', function () {
				var count = parseInt(mount.querySelector('[data-svc-codes-count]').value, 10);
				if (!(count >= 1 && count <= 10000)) { S.toast('error', t('Pick a count between 1 and 10,000')); return; }
				S.api(api + '/votecodes', { method: 'POST', json: { count: count } })
					.then(function (r) {
						// Edge 44 / US-060 AC-2: regenerating mints a NEW batch;
						// codes already handed out stay valid. Say so visibly.
						if (lastBatch !== null) { mintedBefore = true; }
						lastBatch = r.batch_id;
						lastCodes = r.codes || [];
						codesList.value = lastCodes.join('\n');
						codesOut.hidden = false;
						if (mintedBefore) {
							codesNote.hidden = false;
							codesNote.textContent = t('Earlier batches stay valid: minting a new batch never invalidates codes already distributed. Revoke them from the public-surface dashboard if needed.');
						}
						syncCodeEntryUrl();
						S.toast('success', t('Codes minted — copy them now, they are shown only once'));
					}).catch(fail);
			});
			mount.querySelector('[data-svc-codes-copy]').addEventListener('click', function () {
				codesList.select();
				(navigator.clipboard ? navigator.clipboard.writeText(codesList.value)
					: Promise.reject()).then(function () {
						S.toast('success', t('Copied'));
					}).catch(function () { document.execCommand('copy'); S.toast('success', t('Copied')); });
			});
			mount.querySelector('[data-svc-codes-print]').addEventListener('click', function () {
				var entryUrl = codeEntryInput.value.trim();
				if (!/^https:\/\//.test(entryUrl)) {
					S.markFieldError(codeEntryInput, t('Paste the https code-entry link before printing.'));
					codeEntryInput.focus();
					return;
				}
				S.clearFieldError(codeEntryInput);
				renderCodeSlips(entryUrl);
				document.body.classList.add('svc-print-codes');
				window.print();
				window.setTimeout(function () { document.body.classList.remove('svc-print-codes'); }, 500);
			});
			mount.querySelector('[data-svc-codes-revoke]').addEventListener('click', function () {
				if (!lastBatch) return;
				S.confirmDialog(t('Revoke this batch'),
					t('All codes from this batch stop working immediately.'), { confirmLabel: t('Revoke') })
					.then(function (ok) {
						if (!ok) return;
						S.api(api + '/votecodes/' + lastBatch, { method: 'DELETE' })
							.then(function () { codesOut.hidden = true; codesList.value = ''; lastBatch = null; })
							.catch(fail);
					});
			});
		},

		moderation: function () {
			var mount = document.querySelector('[data-svc-moderation]');
			var id = mount.getAttribute('data-svc-survey-id');
			var list = mount.querySelector('[data-svc-mod-queue]');
			var empty = mount.querySelector('[data-svc-mod-empty]');
			function load() {
				list.innerHTML = '';
				S.api('/surveys/' + id + '/moderation').then(function (r) {
					var q = r.queue || [];
					empty.hidden = q.length !== 0;
					q.forEach(function (o) {
						var mergeSel = S.el('select', { 'class': 'svc-input', 'aria-label': t('Merge into option') });
						mergeSel.appendChild(S.el('option', { value: '', text: t('Merge into…') }));
						(r.approved || []).filter(function (a) { return a.question_id === o.question_id; }).forEach(function (a) {
							mergeSel.appendChild(S.el('option', { value: String(a.id), text: a.text || ('#' + a.id) }));
						});
						var metaBits = [];
						if (o.question) { metaBits.push(t('Question: %s', [o.question])); }
						if (o.suggested_at) { metaBits.push(t('Suggested %s', [S.fmtDateTime(o.suggested_at)])); }
						var li = S.el('li', { 'class': 'svc-entity-card' }, [
							S.el('p', { text: o.text || '' }),
							metaBits.length ? S.el('p', { 'class': 'svc-entity-card__meta svc-muted',
								text: metaBits.join(' · ') }) : null,
							S.el('div', { 'class': 'svc-entity-card__actions' }, [
								S.el('button', { 'class': 'svc-btn svc-btn--primary', type: 'button', onclick: function () { act(o.id, 'approve'); } }, [t('Approve')]),
								S.el('button', { 'class': 'svc-btn', type: 'button', onclick: function () { act(o.id, 'reject'); } }, [t('Reject')]),
								mergeSel,
								S.el('button', { 'class': 'svc-btn', type: 'button', onclick: function () {
									if (mergeSel.value === '') { fail({ error: t('Pick the option to merge into first.') }); return; }
									act(o.id, 'merge', parseInt(mergeSel.value, 10));
								} }, [t('Merge')])
							])]);
						list.appendChild(li);
					});
				}).catch(fail);
			}
			function act(optionId, action, mergeTarget) {
				var body = { action: action };
				if (mergeTarget) { body.merge_target = mergeTarget; }
				S.api('/surveys/' + id + '/moderation/' + optionId, { method: 'POST', json: body }).then(load).catch(fail);
			}
			load();
		},

		answer: function () {
			var mount = document.querySelector('[data-svc-answer]');
			var pid = mount.getAttribute('data-svc-participation-id');
			mount.innerHTML = '';
			S.api('/answer/' + pid).then(function (r) {
				var a = r.answer || {};
				var survey = a.survey || {};
				var questions = Array.isArray(a.questions) ? a.questions : [];
				var answerable = questions.filter(function (q) { return q.type !== 'info'; });
				var form = S.el('form', { 'class': 'svc-ballot', novalidate: 'novalidate' });
				var head = S.el('header', { 'class': 'svc-ballot__head' }, [
					S.el('h2', { text: survey.title || t('Survey') })
				]);
				if (survey.description) {
					head.appendChild(S.el('p', { 'class': 'svc-muted', text: survey.description }));
				}
				if (a.status === 'answered' && survey.allow_change) {
					head.appendChild(S.el('p', { 'class': 'svc-q__help', role: 'status',
						text: t('You already answered. You can review and send a changed response while this survey is open.') }));
				}
				form.appendChild(head);

				var formError = S.el('div', { 'class': 'svc-field-error', role: 'alert', hidden: true });
				form.appendChild(formError);

				var progressBar = null;
				var progressText = null;
				if (answerable.length > 0) {
					progressBar = S.el('progress', {
						max: String(answerable.length), value: '0',
						'aria-label': t('Answer progress')
					});
					progressText = S.el('span', { 'class': 'svc-muted' });
					form.appendChild(S.el('div', { 'class': 'svc-ballot__progress' }, [
						S.el('span', { 'class': 'svc-label', text: t('Progress') + ': ' }),
						progressBar,
						progressText
					]));
				}

				var bodies = {};
				var errorEls = {};
				var choicePools = {};
				var scheduleBodies = {};
				var sectionKeys = [];
				questions.forEach(function (q) {
					var key = String(q.section === undefined || q.section === null ? 0 : q.section);
					if (sectionKeys.indexOf(key) === -1) { sectionKeys.push(key); }
				});
				var showSections = sectionKeys.length > 1 || questions.some(function (q) {
					return q.section_title && String(q.section_title).trim() !== '';
				});

				function choiceInput(type, name, value, required) {
					return S.el('input', {
						type: type, name: name, value: String(value),
						required: required ? 'required' : null
					});
				}

				function helpId(q) {
					return 'q_' + q.id + '_help';
				}

				function applyHelpDescription(fs, q) {
					if (!q.help) { return; }
					Array.prototype.forEach.call(fs.querySelectorAll('input,select,textarea'), function (control) {
						control.setAttribute('aria-describedby', helpId(q));
					});
				}

				function errorId(q) {
					return 'q_' + q.id + '_error';
				}

				function controlsFor(q) {
					var body = bodies[q.id];
					return body ? Array.prototype.slice.call(body.querySelectorAll('input,select,textarea')) : [];
				}

				function clearQuestionError(q) {
					var err = errorEls[q.id];
					if (err) {
						err.hidden = true;
						err.textContent = '';
					}
					controlsFor(q).forEach(function (control) {
						control.removeAttribute('aria-invalid');
						var described = control.getAttribute('aria-describedby') || '';
						var rest = described.split(/\s+/).filter(function (part) {
							return part !== '' && part !== errorId(q);
						});
						if (rest.length) { control.setAttribute('aria-describedby', rest.join(' ')); }
						else { control.removeAttribute('aria-describedby'); }
					});
				}

				function setQuestionError(q, message) {
					var err = errorEls[q.id];
					if (!err) { return; }
					err.textContent = message;
					err.hidden = false;
					var controls = controlsFor(q);
					controls.forEach(function (control) {
						control.setAttribute('aria-invalid', 'true');
						var described = control.getAttribute('aria-describedby') || '';
						if (described.split(/\s+/).indexOf(errorId(q)) === -1) {
							control.setAttribute('aria-describedby', (described ? described + ' ' : '') + errorId(q));
						}
					});
					if (controls[0]) {
						try { controls[0].focus({ preventScroll: false }); } catch (e) { /* older browsers */ }
					}
				}

				function clearAllQuestionErrors() {
					questions.forEach(function (q) {
						if (q.type !== 'info') { clearQuestionError(q); }
					});
					formError.hidden = true;
					formError.textContent = '';
				}

				function errorCopy(code) {
					var copy = {
						required: t('This question requires an answer.'),
						answer_required: t('Enter an answer.'),
						option_invalid: t('Choose one of the offered options.'),
						count_out_of_bounds: t('Check the number of selected options.'),
						exactly_one_required: t('Choose exactly one option.'),
						invalid_int: t('Enter a whole number.'),
						value_out_of_range: t('Choose a value inside the configured scale.'),
						likert_row_unanswered: t('Answer every row in this question.'),
						vote_incomplete: t('Answer every scheduling option.'),
						state_invalid: t('Choose Yes, If needed, or No.'),
						date_invalid: t('Enter a valid date.'),
						date_out_of_bounds: t('Choose a date inside the allowed range.'),
						consent_required: t('Confirm the consent statement.'),
						other_not_allowed: t('Free text is not enabled for this question.')
					};
					return copy[code] || code || t('Check this answer.');
				}

				function seedNote(o) {
					if (!o || (!o.seed && !o.pinned)) { return null; }
					return S.el('span', { 'class': 'svc-muted', text: ' · ' + t('organizer option') });
				}

				function addChoiceOption(q, o) {
					var pool = choicePools[q.id];
					if (!pool) { return; }
					var mode = ((q.payload || {}).suggest || {}).vote_mode || 'multi';
					var inputType = q.type === 'multi' || mode !== 'single' ? 'checkbox' : 'radio';
					pool.appendChild(S.el('label', { 'class': 'svc-choice' }, [
						choiceInput(inputType, 'a_' + q.id, o.id, false),
						S.el('span', { 'class': 'svc-choice__label', text: o.text || '' }),
						seedNote(o)
					]));
				}

				function scheduleStateCell(q, o, state, stateLabel) {
					return S.el('td', { 'class': 'svc-likert__cell', 'data-label': stateLabel }, [
						S.el('label', { 'class': 'svc-likert__pick' }, [
							choiceInput('radio', 'a_' + q.id + '_' + o.id, state, q.required),
							S.el('span', { 'class': 'svc-sr-only', text: stateLabel })
						])
					]);
				}

				function addScheduleOption(q, o) {
					var tbody = scheduleBodies[q.id];
					if (!tbody) { return; }
					var row = S.el('tr', {}, [
						S.el('th', { scope: 'row', 'class': 'svc-likert__row' }, [
							document.createTextNode(o.date || o.text || ''),
							seedNote(o)
						]),
						scheduleStateCell(q, o, 'yes', t('Yes')),
						scheduleStateCell(q, o, 'ifneeded', t('If needed')),
						scheduleStateCell(q, o, 'no', t('No'))
					]);
					tbody.appendChild(row);
				}

				function renderSuggestSchedule(q, fs) {
					var wrap = S.el('div', { 'class': 'svc-likert-wrap' });
					var table = S.el('table', { 'class': 'svc-table svc-table--responsive svc-likert' });
					var thead = S.el('thead', {}, [
						S.el('tr', {}, [
							S.el('th', { scope: 'col', text: t('Option') }),
							S.el('th', { scope: 'col', 'class': 'svc-likert__col', text: t('Yes') }),
							S.el('th', { scope: 'col', 'class': 'svc-likert__col', text: t('If needed') }),
							S.el('th', { scope: 'col', 'class': 'svc-likert__col', text: t('No') })
						])
					]);
					var tbody = S.el('tbody');
					scheduleBodies[q.id] = tbody;
					(q.approved_options || []).forEach(function (o) { addScheduleOption(q, o); });
					table.appendChild(thead);
					table.appendChild(tbody);
					wrap.appendChild(table);
					fs.appendChild(wrap);
				}

				function renderQuestion(q) {
					var li = S.el('li', { 'class': 'svc-q', id: 'q_' + q.id, 'data-svc-qtype': q.type });
					if (q.type === 'info') {
						var info = q.info_html
							? S.el('div', { 'class': 'svc-q__info', html: q.info_html })
							: S.el('div', { 'class': 'svc-q__info', text: (q.payload && q.payload.markdown) || q.title || '' });
						li.appendChild(info);
						return li;
					}

					var fs = S.el('fieldset', { 'class': 'svc-q__body' });
					bodies[q.id] = fs;
					fs.appendChild(S.el('legend', { 'class': 'svc-q__title' }, [
						S.el('span', { 'class': 'svc-q__text', text: q.title || '' }),
						q.required ? S.el('span', { 'class': 'svc-q__req', text: ' ' + t('(required)') }) : null
					]));
					if (q.help) {
						fs.appendChild(S.el('p', { 'class': 'svc-q__help', id: helpId(q), text: q.help }));
					}
					var payload = q.payload || {};
					var options = Array.isArray(payload.options) ? payload.options : [];

					if (q.type === 'single') {
						if ((payload.render || 'radio') === 'dropdown') {
							var sel = S.el('select', { 'class': 'svc-input', name: 'a_' + q.id,
								'aria-label': q.title || t('Answer') });
							sel.appendChild(S.el('option', { value: '', text: t('Please choose') }));
							options.forEach(function (o) {
								sel.appendChild(S.el('option', { value: String(o.id), text: o.text || '' }));
							});
							fs.appendChild(sel);
						} else {
							var radioWrap = S.el('div', { 'class': 'svc-choices', role: 'radiogroup' });
							options.forEach(function (o) {
								radioWrap.appendChild(S.el('label', { 'class': 'svc-choice' }, [
									choiceInput('radio', 'a_' + q.id, o.id, q.required),
									S.el('span', { 'class': 'svc-choice__label', text: o.text || '' })
								]));
							});
							fs.appendChild(radioWrap);
						}
						if (payload.other_free_text === true) {
							fs.appendChild(S.el('input', {
								'class': 'svc-input', type: 'text', name: 'a_' + q.id + '_other',
								placeholder: t('Other (please specify)'), maxlength: '500',
								'aria-label': t('Other (please specify)')
							}));
						}
					} else if (q.type === 'multi') {
						var multiWrap = S.el('div', { 'class': 'svc-choices' });
						options.forEach(function (o) {
							multiWrap.appendChild(S.el('label', { 'class': 'svc-choice' }, [
								choiceInput('checkbox', 'a_' + q.id, o.id, false),
								S.el('span', { 'class': 'svc-choice__label', text: o.text || '' })
							]));
						});
						fs.appendChild(multiWrap);
						var minMax = [];
						if ((payload.min || 0) > 0) { minMax.push(t('at least') + ' ' + payload.min); }
						if (payload.max !== undefined) { minMax.push(t('at most') + ' ' + payload.max); }
						if (minMax.length) {
							fs.appendChild(S.el('p', { 'class': 'svc-q__help', text: t('Choose') + ' ' + minMax.join(' ' + t('and') + ' ') + '.' }));
						}
					} else if (q.type === 'rating' || q.type === 'nps') {
						var scaleMin = q.type === 'nps' ? 0 : parseInt(payload.min || 1, 10);
						var scaleMax = q.type === 'nps' ? 10 : parseInt(payload.max || 5, 10);
						var scale = S.el('div', { 'class': 'svc-scale', role: 'radiogroup' });
						for (var sn = scaleMin; sn <= scaleMax; sn++) {
							scale.appendChild(S.el('label', { 'class': 'svc-scale__item' }, [
								choiceInput('radio', 'a_' + q.id, sn, q.required),
								S.el('span', { 'class': 'svc-scale__num', text: String(sn) })
							]));
						}
						fs.appendChild(scale);
						var labels = payload.labels || {};
						var low = labels.low || labels.detractor || '';
						var high = labels.high || labels.promoter || '';
						if (low !== '' || high !== '') {
							fs.appendChild(S.el('div', { 'class': 'svc-scale__labels' }, [
								S.el('span', { text: low }), S.el('span', { text: high })
							]));
						}
					} else if (q.type === 'likert') {
						var rows = Array.isArray(payload.rows) ? payload.rows : [];
						var lscale = Array.isArray(payload.scale) ? payload.scale : [];
						var lwrap = S.el('div', { 'class': 'svc-likert-wrap' });
						var ltable = S.el('table', { 'class': 'svc-table svc-table--responsive svc-likert' });
						var lheadRow = S.el('tr', {}, [S.el('th', { scope: 'col' }, [S.el('span', { 'class': 'svc-sr-only', text: t('Statement') })])]);
						lscale.forEach(function (s) {
							lheadRow.appendChild(S.el('th', { scope: 'col', 'class': 'svc-likert__col', text: s.text || '' }));
						});
						ltable.appendChild(S.el('thead', {}, [lheadRow]));
						var lbody = S.el('tbody');
						rows.forEach(function (rowDef) {
							var tr = S.el('tr', {}, [S.el('th', { scope: 'row', 'class': 'svc-likert__row', text: rowDef.text || '' })]);
							lscale.forEach(function (col) {
								tr.appendChild(S.el('td', { 'class': 'svc-likert__cell', 'data-label': col.text || '' }, [
									S.el('label', { 'class': 'svc-likert__pick' }, [
										choiceInput('radio', 'a_' + q.id + '_' + rowDef.id, col.id, q.required),
										S.el('span', { 'class': 'svc-sr-only', text: col.text || '' })
									])
								]));
							});
							lbody.appendChild(tr);
						});
						ltable.appendChild(lbody);
						lwrap.appendChild(ltable);
						fs.appendChild(lwrap);
					} else if (q.type === 'text_short') {
						fs.appendChild(S.el('input', {
							'class': 'svc-input', type: 'text', name: 'a_' + q.id,
							'aria-label': q.title || t('Answer'),
							maxlength: String(payload.max_len || 500),
							placeholder: payload.placeholder || ''
						}));
					} else if (q.type === 'text_long') {
						fs.appendChild(S.el('textarea', {
							'class': 'svc-input svc-input--area', name: 'a_' + q.id,
							'aria-label': q.title || t('Answer'),
							maxlength: String(payload.max_len || 5000), rows: '5'
						}));
					} else if (q.type === 'date') {
						var withTime = payload.include_time === true;
						var attrs = {
							'class': 'svc-input', type: withTime ? 'datetime-local' : 'date', name: 'a_' + q.id
						};
						if (payload.min_date) { attrs.min = withTime ? payload.min_date + 'T00:00' : payload.min_date; }
						if (payload.max_date) { attrs.max = withTime ? payload.max_date + 'T23:59' : payload.max_date; }
						attrs['aria-label'] = q.title || t('Answer');
						var dateInput = S.el('input', attrs);
						var blocked = payload.blocked_dates || payload.blocked || [];
						if (Array.isArray(blocked) && blocked.length) {
							dateInput.setAttribute('data-svc-blocked-dates', JSON.stringify(blocked));
							fs.appendChild(S.el('p', { 'class': 'svc-q__help', text: t('Some dates are unavailable.') }));
						}
						fs.appendChild(dateInput);
					} else if (q.type === 'suggest_choice') {
						var suggestWrap = S.el('div', { 'class': 'svc-choices' });
						choicePools[q.id] = suggestWrap;
						(q.approved_options || []).forEach(function (o) { addChoiceOption(q, o); });
						fs.appendChild(suggestWrap);
					} else if (q.type === 'suggest_schedule') {
						renderSuggestSchedule(q, fs);
					} else if (q.type === 'consent') {
						fs.appendChild(S.el('label', { 'class': 'svc-choice svc-choice--consent' }, [
							choiceInput('checkbox', 'a_' + q.id, '1', q.required),
							S.el('span', { 'class': 'svc-choice__label', text: payload.text || t('I consent') })
						]));
					}

					var err = S.el('p', { 'class': 'svc-field-error', id: errorId(q), hidden: true });
					errorEls[q.id] = err;
					fs.appendChild(err);
					applyHelpDescription(fs, q);
					fs.addEventListener('input', function () { clearQuestionError(q); updateProgress(); });
					fs.addEventListener('change', function () { clearQuestionError(q); updateProgress(); });
					li.appendChild(fs);
					if ((q.type === 'suggest_choice' || q.type === 'suggest_schedule') && q.can_suggest !== false) {
						li.appendChild(renderSuggestionBox(q));
					}
					return li;
				}

				function renderSuggestionBox(q) {
					var cfg = ((q.payload || {}).suggest || {});
					var input = S.el('input', {
						'class': 'svc-input', type: 'text',
						id: 'svc-suggest-text-' + q.id,
						maxlength: String(cfg.max_len || 120),
						autocomplete: 'off'
					});
					var dateInput = null;
					var fields = [
						S.el('label', { 'class': 'svc-label', 'for': input.id, text: t('Your suggestion') }),
						input
					];
					if (q.type === 'suggest_schedule') {
						dateInput = S.el('input', {
							'class': 'svc-input', type: 'date',
							id: 'svc-suggest-date-' + q.id,
							'aria-label': t('Suggested date'), required: 'required'
						});
						fields.push(S.el('label', { 'class': 'svc-label', 'for': dateInput.id, text: t('Suggested date') }));
						fields.push(dateInput);
					}
					var err = S.el('p', { 'class': 'svc-field-error', hidden: true });
					var status = S.el('p', { 'class': 'svc-q__help', role: 'status',
						text: cfg.moderation === 'pre'
							? t('Suggestions are reviewed before they appear on the ballot.')
							: t('Suggestions appear on the ballot immediately and can be moderated later.') });
					var ownWrap = S.el('div', { 'class': 'svc-suggest-own', hidden: true });

					function ownStatusBadge(state) {
						return S.badge(state === 'approved' ? 'success' : 'warn',
							state === 'approved' ? t('On the ballot') : t('Waiting for review'));
					}

					function approvedIndex(q, optionId) {
						return (q.approved_options || []).findIndex(function (o) { return String(o.id) === String(optionId); });
					}

					function syncApprovedOption(q, option) {
						q.approved_options = q.approved_options || [];
						var idx = approvedIndex(q, option.id);
						if (option.status === 'approved') {
							if (idx === -1) { q.approved_options.push(option); idx = approvedIndex(q, option.id); }
							else { q.approved_options[idx] = option; }
							if (q.type === 'suggest_choice') {
								var input = form.querySelector('input[name="a_' + q.id + '"][value="' + option.id + '"]');
								var choice = input && input.closest('label');
								if (choice) {
									var label = choice.querySelector('.svc-choice__label');
									if (label) { label.textContent = option.text || ''; }
								} else {
									addChoiceOption(q, option);
								}
							} else if (q.type === 'suggest_schedule') {
								var radio = form.querySelector('input[name="a_' + q.id + '_' + option.id + '"]');
								var row = radio && radio.closest('tr');
								if (row) {
									var head = row.querySelector('th');
									if (head) { head.firstChild.textContent = option.date || option.text || ''; }
								} else {
									addScheduleOption(q, option);
								}
							}
							return;
						}
						if (idx !== -1) { q.approved_options.splice(idx, 1); }
						var picked = q.type === 'suggest_schedule'
							? form.querySelector('input[name="a_' + q.id + '_' + option.id + '"]')
							: form.querySelector('input[name="a_' + q.id + '"][value="' + option.id + '"]');
						var rowOrChoice = picked && picked.closest(q.type === 'suggest_schedule' ? 'tr' : 'label');
						if (rowOrChoice) { rowOrChoice.remove(); }
					}

					function openOwnSuggestionEditor(q, own, renderOwnList) {
						var textId = 'svc-own-edit-text-' + own.id;
						var dateId = 'svc-own-edit-date-' + own.id;
						var textInput = S.el('input', {
							class: 'svc-input', type: 'text', id: textId, name: 'text',
							maxlength: String(cfg.max_len || 120), required: 'required', value: own.text || ''
						});
						var fields = [
							S.el('label', { class: 'svc-label', 'for': textId, text: t('Suggestion') }),
							textInput
						];
						if (q.type === 'suggest_schedule') {
							var dateInput = S.el('input', {
								class: 'svc-input', type: 'date', id: dateId, name: 'date',
								required: 'required', value: own.date || ''
							});
							fields.push(S.el('label', { class: 'svc-label', 'for': dateId, text: t('Suggested date') }));
							fields.push(dateInput);
						}
						S.openDialog({
							title: t('Edit suggestion'),
							body: S.el('div', { class: 'svc-field' }, fields),
							submitLabel: t('Save'),
							onSubmit: function (fd) {
								var body = { text: String(fd.get('text') || '').trim() };
								if (q.type === 'suggest_schedule') { body.date = String(fd.get('date') || ''); }
								return S.api('/surveys/' + survey.id + '/options/' + own.id, { method: 'PUT', json: body })
									.then(function (resp) {
										var updated = resp.option || {};
										own.text = updated.text || body.text;
										own.date = updated.date || body.date;
										own.status = updated.status || own.status;
										syncApprovedOption(q, {
											id: own.id, text: own.text, date: own.date,
											status: own.status, seed: false, pinned: false
										});
										renderOwnList();
										S.toast('success', t('Suggestion updated.'));
									});
							}
						});
					}

					function renderOwnList() {
						ownWrap.innerHTML = '';
						var ownRows = Array.isArray(q.own_suggestions) ? q.own_suggestions.filter(function (o) {
							return o && (o.status === 'pending' || o.status === 'approved');
						}) : [];
						if (!ownRows.length) {
							ownWrap.hidden = true;
							return;
						}
						ownWrap.hidden = false;
						ownWrap.appendChild(S.el('h3', { class: 'svc-suggest__h', text: t('Your suggestions') }));
						var ul = S.el('ul', { class: 'svc-card-stack' });
						ownRows.forEach(function (own) {
							var editBtn = S.el('button', { class: 'svc-btn svc-btn--secondary', type: 'button' }, [t('Edit')]);
							var withdrawBtn = S.el('button', { class: 'svc-btn svc-btn--danger', type: 'button' }, [t('Withdraw')]);
							editBtn.addEventListener('click', function () {
								openOwnSuggestionEditor(q, own, renderOwnList);
							});
							withdrawBtn.addEventListener('click', function () {
								S.confirmDialog(t('Withdraw suggestion?'),
									t('The suggestion is kept for audit history but disappears from the ballot.'))
									.then(function (ok) {
										if (!ok) { return; }
										S.api('/surveys/' + survey.id + '/options/' + own.id + '/withdraw', { method: 'POST' })
											.then(function () {
												own.status = 'withdrawn';
												syncApprovedOption(q, {
													id: own.id, text: own.text, date: own.date,
													status: 'withdrawn', seed: false, pinned: false
												});
												renderOwnList();
												S.toast('success', t('Suggestion withdrawn.'));
											})
											.catch(fail);
									});
							});
							ul.appendChild(S.el('li', { class: 'svc-entity-card' }, [
								S.el('div', { class: 'svc-entity-card__main' }, [
									S.el('div', { class: 'svc-entity-card__title', text: q.type === 'suggest_schedule' ? (own.date || own.text || '') : (own.text || '') }),
									q.type === 'suggest_schedule' && own.text ? S.el('div', { class: 'svc-muted', text: own.text }) : null,
									ownStatusBadge(own.status)
								]),
								S.el('div', { class: 'svc-entity-card__actions' }, [editBtn, withdrawBtn])
							]));
						});
						ownWrap.appendChild(ul);
					}
					renderOwnList();

					var btn = S.el('button', { 'class': 'svc-btn svc-btn--secondary', type: 'button' }, [t('Send suggestion')]);
					btn.addEventListener('click', function () {
						var text = input.value.trim();
						err.hidden = true;
						err.textContent = '';
						input.removeAttribute('aria-invalid');
						if (text === '') {
							err.textContent = t('Enter your suggestion first.');
							err.hidden = false;
							input.setAttribute('aria-invalid', 'true');
							input.focus();
							return;
						}
						if (dateInput && dateInput.value === '') {
							err.textContent = t('Choose a date for your suggestion.');
							err.hidden = false;
							dateInput.setAttribute('aria-invalid', 'true');
							dateInput.focus();
							return;
						}
						if (dateInput) { dateInput.removeAttribute('aria-invalid'); }
						btn.disabled = true;
						btn.setAttribute('aria-busy', 'true');
						var body = { question_id: q.id, text: text };
						if (dateInput && dateInput.value) { body.date = dateInput.value; }
						S.api('/answer/' + pid + '/suggest', { method: 'POST', json: body })
							.then(function (resp) {
								var suggestion = resp.suggestion || {};
								if (survey.tier !== 'anonymous') {
									q.own_suggestions = q.own_suggestions || [];
									q.own_suggestions.push({
										id: suggestion.id,
										status: suggestion.status,
										text: suggestion.text,
										date: suggestion.date
									});
									renderOwnList();
								}
								input.value = '';
								if (dateInput) { dateInput.value = ''; }
								if (suggestion.status === 'approved') {
									var opt = {
										id: suggestion.id,
										text: suggestion.text,
										date: suggestion.date,
										seed: false,
										pinned: false
									};
									q.approved_options = q.approved_options || [];
									q.approved_options.push(opt);
									if (q.type === 'suggest_choice') { addChoiceOption(q, opt); }
									else { addScheduleOption(q, opt); }
									status.textContent = t('Suggestion added. You can now vote on it.');
								} else {
									status.textContent = t('Suggestion sent for review. It appears after approval.');
								}
							})
							.catch(function (e) {
								if (e && e.fields && (e.fields.suggestion || e.fields.text)) {
									err.textContent = errorCopy(e.fields.suggestion || e.fields.text);
									err.hidden = false;
									input.setAttribute('aria-invalid', 'true');
									input.focus();
								} else {
									fail(e);
								}
							})
							.finally(function () {
								btn.disabled = false;
								btn.removeAttribute('aria-busy');
							});
					});
					fields.push(err);
					fields.push(S.el('div', { 'class': 'svc-page-actions' }, [btn]));
					fields.push(status);
					fields.push(ownWrap);
					return S.el('section', { 'class': 'svc-suggest' }, fields);
				}

				/* US-003: sections are pages, not just headings. Every section
				 * stays in the DOM (answers and drafts keep working across
				 * pages); only the active page is visible. Without sections
				 * the ballot renders as one continuous list. */
				var sectionPageOf = {};
				var sectionPages = [];
				if (showSections) {
					var lastSectionKey = null;
					questions.forEach(function (q) {
						var key = String(q.section === undefined || q.section === null ? 0 : q.section);
						if (key !== lastSectionKey) {
							var num = sectionPages.length + 1;
							var title = q.section_title && String(q.section_title).trim() !== ''
								? q.section_title
								: t('Section %s', [num]);
							var pageEl = S.el('section', {
								'class': 'svc-ballot__page',
								'aria-labelledby': 'svc-sec-h-' + num
							});
							pageEl.appendChild(S.el('header', { 'class': 'svc-ballot__section' }, [
								S.el('h2', { id: 'svc-sec-h-' + num, text: title }),
								S.el('p', { 'class': 'svc-muted', text: t('Section %s of %s', [num, sectionKeys.length]) })
							]));
							sectionPages.push({ el: pageEl, list: S.el('ol', { 'class': 'svc-qlist' }), questions: [] });
							pageEl.appendChild(sectionPages[sectionPages.length - 1].list);
							form.appendChild(pageEl);
							lastSectionKey = key;
						}
						var page = sectionPages[sectionPages.length - 1];
						page.questions.push(q);
						sectionPageOf[q.id] = sectionPages.length - 1;
						page.list.appendChild(renderQuestion(q));
					});
				} else {
					var plainList = S.el('ol', { 'class': 'svc-qlist' });
					questions.forEach(function (q) { plainList.appendChild(renderQuestion(q)); });
					form.appendChild(plainList);
				}

				var idem = 'i-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 14);
				var draftKey = 'svc-draft-' + pid;
				var anonymous = survey.tier === 'anonymous';

				function selectedValues(q) {
					return Array.prototype.map.call(
						form.querySelectorAll('input[name="a_' + q.id + '"]:checked'),
						function (c) { return c.value; });
				}

				function collectCellMap(q) {
					var cells = {};
					Array.prototype.forEach.call(
						form.querySelectorAll('input[name^="a_' + q.id + '_"]:checked'),
						function (c) {
							if (c.name.substring(('a_' + q.id + '_').length) !== 'other') {
								cells[c.name.substring(('a_' + q.id + '_').length)] = c.value;
							}
						});
					return cells;
				}

				function collectOne(q) {
					if (q.type === 'multi' || q.type === 'suggest_choice') {
						var ids = selectedValues(q);
						return ids.length ? { option_ids: ids } : null;
					}
					if (q.type === 'suggest_schedule' || q.type === 'likert') {
						var cells = collectCellMap(q);
						if (!Object.keys(cells).length) { return null; }
						var out = {};
						out[q.type === 'likert' ? 'rows' : 'votes'] = cells;
						return out;
					}
					if (q.type === 'single') {
						var other = form.querySelector('[name="a_' + q.id + '_other"]');
						if (other && other.value.trim() !== '') { return { other: other.value.trim() }; }
						var control = form.querySelector('[name="a_' + q.id + '"]');
						var picked = control && control.tagName === 'SELECT'
							? control.value
							: (form.querySelector('input[name="a_' + q.id + '"]:checked') || {}).value;
						return picked ? { option_id: picked } : null;
					}
					if (q.type === 'rating' || q.type === 'nps') {
						var rc = form.querySelector('input[name="a_' + q.id + '"]:checked');
						return rc ? { value: parseInt(rc.value, 10) } : null;
					}
					if (q.type === 'consent') {
						var cc = form.querySelector('input[name="a_' + q.id + '"]:checked');
						return cc ? { accepted: true } : null;
					}
					var inp = form.querySelector('[name="a_' + q.id + '"]');
					if (inp && inp.value !== '') {
						return q.type === 'date' ? { date: inp.value } : { text: inp.value };
					}
					return null;
				}

				function collect() {
					var answers = {};
					answerable.forEach(function (q) {
						var one = collectOne(q);
						if (one !== null) { answers[q.id] = one; }
					});
					return answers;
				}

				function complete(q, value) {
					var payload = q.payload || {};
					if (!value) { return false; }
					if (q.type === 'multi') {
						return (value.option_ids || []).length >= Math.max(1, parseInt(payload.min || 0, 10));
					}
					if (q.type === 'likert') {
						return Object.keys(value.rows || {}).length === ((payload.rows || []).length);
					}
					if (q.type === 'suggest_schedule') {
						return Object.keys(value.votes || {}).length === ((q.approved_options || []).length);
					}
					return true;
				}

				function updateProgress() {
					if (!progressBar || !progressText) { return; }
					var done = 0;
					answerable.forEach(function (q) {
						if (complete(q, collectOne(q))) { done++; }
					});
					progressBar.value = String(done);
					progressText.textContent = ' ' + done + ' / ' + answerable.length + ' ' + t('questions answered');
				}

				function mark(name, value) {
					var inp = form.querySelector('input[name="' + name + '"][value="' + value + '"]');
					if (inp) { inp.checked = true; }
				}

				function questionProblem(q) {
					var payload = q.payload || {};
					var value = collectOne(q);
					if (!value) { return q.required ? errorCopy('required') : null; }
					if (q.type === 'multi') {
						var n = (value.option_ids || []).length;
						var min = parseInt(payload.min || 0, 10);
						var max = parseInt(payload.max === undefined ? 999 : payload.max, 10);
						if (n < min || n > max) {
							return min > 0 && n < min
								? t('Choose at least %s options.', [min])
								: t('Choose at most %s options.', [max]);
						}
						return null;
					}
					if (q.type === 'suggest_choice') {
						var mode = ((payload.suggest || {}).vote_mode || 'multi');
						var count = (value.option_ids || []).length;
						return mode === 'single' && count !== 1 ? errorCopy('exactly_one_required') : null;
					}
					if (q.type === 'suggest_schedule') {
						var need = (q.approved_options || []).length;
						return Object.keys(value.votes || {}).length !== need ? errorCopy('vote_incomplete') : null;
					}
					if (q.type === 'likert') {
						var rows = (payload.rows || []).length;
						return Object.keys(value.rows || {}).length !== rows ? errorCopy('likert_row_unanswered') : null;
					}
					if (q.type === 'date') {
						var day = String(value.date || '').substring(0, 10);
						if (payload.min_date && day < payload.min_date || payload.max_date && day > payload.max_date) {
							return errorCopy('date_out_of_bounds');
						}
						var blockedInput = form.querySelector('[name="a_' + q.id + '"]');
						var blocked = [];
						try { blocked = JSON.parse((blockedInput && blockedInput.getAttribute('data-svc-blocked-dates')) || '[]'); } catch (e) { blocked = []; }
						if (blocked.indexOf(day) !== -1) {
							return t('This date is unavailable. Choose another date.');
						}
					}
					return null;
				}

				function validateQuestions(list) {
					var firstBad = null;
					list.forEach(function (q) {
						if (q.type === 'info') { return; }
						var message = questionProblem(q);
						if (message) {
							setQuestionError(q, message);
							if (!firstBad) { firstBad = q; }
						}
					});
					return firstBad;
				}

				function validateClient() {
					clearAllQuestionErrors();
					var firstBad = validateQuestions(answerable);
					if (firstBad && sectionPageOf[firstBad.id] !== undefined) {
						showSectionPage(sectionPageOf[firstBad.id], true);
					}
					return firstBad === null;
				}

				/* US-023 pause/resume — server draft (non-anonymous) or
				 * browser-only draft (anonymous tier never touches the server). */
				var saved = a.draft;
				if (!saved && anonymous) {
					try { saved = JSON.parse(sessionStorage.getItem(draftKey) || 'null'); } catch (e) { saved = null; }
				}
				if (saved) {
					answerable.forEach(function (q) {
						var v = saved[q.id];
						if (!v) { return; }
						if (q.type === 'multi' || q.type === 'suggest_choice') {
							(v.option_ids || []).forEach(function (id) { mark('a_' + q.id, id); });
						} else if (q.type === 'single') {
							if (v.other) {
								var other = form.querySelector('[name="a_' + q.id + '_other"]');
								if (other) { other.value = v.other; }
							} else {
								var sel = form.querySelector('select[name="a_' + q.id + '"]');
								if (sel) { sel.value = v.option_id || ''; }
								else { mark('a_' + q.id, v.option_id); }
							}
						} else if (q.type === 'suggest_schedule' || q.type === 'likert') {
							var cells = v[q.type === 'likert' ? 'rows' : 'votes'] || {};
							Object.keys(cells).forEach(function (rowId) {
								mark('a_' + q.id + '_' + rowId, cells[rowId]);
							});
						} else if (q.type === 'rating' || q.type === 'nps') {
							mark('a_' + q.id, v.value);
						} else if (q.type === 'consent') {
							var cc = form.querySelector('input[name="a_' + q.id + '"]');
							if (cc) { cc.checked = v.accepted === true; }
						} else {
							var inp = form.querySelector('[name="a_' + q.id + '"]');
							if (inp) { inp.value = v[q.type === 'date' ? 'date' : 'text'] || ''; }
						}
					});
				}

				var amendInput = null;
				if (anonymous && survey.allow_change && a.status === 'answered') {
					var amendField = S.el('div', { 'class': 'svc-field' });
					amendInput = S.el('input', { 'class': 'svc-input', id: 'svc-amend-key', type: 'text',
						autocomplete: 'off', autocapitalize: 'none', spellcheck: 'false', required: 'required', maxlength: '80' });
					amendField.appendChild(S.el('label', { 'class': 'svc-label', 'for': 'svc-amend-key', text: t('Change key') }));
					amendField.appendChild(amendInput);
					amendField.appendChild(S.el('p', { 'class': 'svc-hint',
						text: t('Enter the change key shown after your first submission to update your response.') }));
					form.appendChild(amendField);
				}

				function showEndState(title, message) {
					mount.innerHTML = '';
					mount.appendChild(S.el('div', { 'class': 'svc-entity-card' }, [
						S.el('h2', { text: title }),
						S.el('p', { text: message })
					]));
				}

				function handleSubmitFailure(e) {
					var mapped = false;
					clearAllQuestionErrors();
					if (e && e.fields) {
						Object.keys(e.fields).forEach(function (key) {
							var match = /^q_(\d+)$/.exec(key);
							if (!match) { return; }
							var q = answerable.filter(function (item) { return String(item.id) === match[1]; })[0];
							if (q) {
								setQuestionError(q, errorCopy(e.fields[key]));
								mapped = true;
							}
						});
					}
					if (!mapped) {
						formError.textContent = (e && e.message) || t('The response could not be sent. Check the highlighted fields and try again.');
						formError.hidden = false;
					}
					S.toast('error', (e && e.message) || t('The response could not be sent.'));
				}

				var actions = S.el('div', { 'class': 'svc-page-actions' });
				actions.appendChild(S.el('button', { 'class': 'svc-btn svc-btn--primary svc-btn--lg', type: 'submit' }, [t('Submit response')]));
				if (anonymous) {
					form.addEventListener('change', function () {
						try { sessionStorage.setItem(draftKey, JSON.stringify(collect())); } catch (e) { /* storage full/denied */ }
					});
					actions.appendChild(S.el('p', { 'class': 'svc-hint',
						text: t('Your progress is kept in this browser only.') }));
				} else {
					var draftBtn = S.el('button', { 'class': 'svc-btn', type: 'button' }, [t('Save draft')]);
					draftBtn.addEventListener('click', function () {
						S.api('/answer/' + pid + '/draft', { method: 'PUT', json: { answers: collect() } })
							.then(function () { S.toast('success', t('Draft saved.')); })
							.catch(fail);
					});
					actions.appendChild(draftBtn);
				}
				if (a.status === 'pending') {
					var declineBtn = S.el('button', { 'class': 'svc-btn', type: 'button' }, [t('Decline to participate')]);
					declineBtn.addEventListener('click', function () {
						S.confirmDialog(t('Decline participation?'),
							t('The survey owner can see that you declined. You can still answer later while the survey is open.'),
							{ confirmLabel: t('Decline') })
							.then(function (ok) {
								if (!ok) { return; }
								declineBtn.disabled = true;
								S.api('/answer/' + pid + '/decline', { method: 'POST', json: {} })
									.then(function (resp) {
										if (resp && resp.declined) {
											try { sessionStorage.removeItem(draftKey); } catch (e) { /* noop */ }
											showEndState(t('Participation declined'), t('Thank you. Your decision has been recorded.'));
										} else {
											showEndState(t('Ballot unavailable'), t('This ballot is no longer pending. Reload the page if you want to check its current state.'));
										}
									})
									.catch(function (e) {
										declineBtn.disabled = false;
										fail(e);
									});
							});
					});
					actions.appendChild(declineBtn);
				}
				form.appendChild(actions);

				/* ---------- section pager (US-003) ---------- */
				var pageIndex = 0;
				var pagerBack = null;
				var pagerNext = null;
				var pagerStatus = null;
				var submitAction = actions.querySelector('button[type="submit"]');
				function showSectionPage(idx, focus) {
					if (!sectionPages.length) { return; }
					pageIndex = Math.max(0, Math.min(idx, sectionPages.length - 1));
					sectionPages.forEach(function (pg, i) { pg.el.hidden = i !== pageIndex; });
					if (pagerStatus) {
						pagerStatus.textContent = t('Section %s of %s', [pageIndex + 1, sectionPages.length]);
					}
					if (pagerBack) { pagerBack.disabled = pageIndex === 0; }
					if (pagerNext) { pagerNext.hidden = pageIndex === sectionPages.length - 1; }
					if (submitAction) { submitAction.hidden = pageIndex !== sectionPages.length - 1; }
					if (focus) {
						var target = sectionPages[pageIndex].el.querySelector('[aria-invalid="true"]')
							|| sectionPages[pageIndex].el.querySelector('h2');
						if (target) {
							target.setAttribute('tabindex', '-1');
							try { target.focus({ preventScroll: false }); } catch (e) { target.focus(); }
						}
					}
				}
				if (sectionPages.length > 1) {
					var pager = S.el('nav', { 'class': 'svc-pager', 'aria-label': t('Sections') });
					pagerStatus = S.el('span', { 'class': 'svc-muted', role: 'status', 'aria-live': 'polite' });
					pagerBack = S.el('button', { 'class': 'svc-btn', type: 'button' }, [t('Back')]);
					pagerNext = S.el('button', { 'class': 'svc-btn svc-btn--primary', type: 'button' }, [t('Next section')]);
					pagerBack.addEventListener('click', function () { showSectionPage(pageIndex - 1, true); });
					pagerNext.addEventListener('click', function () {
						var bad = validateQuestions(sectionPages[pageIndex].questions);
						if (bad) {
							showSectionPage(sectionPageOf[bad.id] === undefined ? pageIndex : sectionPageOf[bad.id], true);
							return;
						}
						showSectionPage(pageIndex + 1, true);
					});
					pager.appendChild(pagerStatus);
					pager.appendChild(pagerBack);
					pager.appendChild(pagerNext);
					form.insertBefore(pager, actions);
					showSectionPage(0, false);
				}
				form.addEventListener('submit', function (ev) {
					ev.preventDefault();
					if (!validateClient()) { return; }
					// UX-4 honest submit: disable + busy while in flight; failure
					// re-enables with answers intact (form is never torn down).
					var submitBtn = actions.querySelector('button[type="submit"]');
					if (submitBtn) {
						submitBtn.disabled = true;
						submitBtn.setAttribute('aria-busy', 'true');
						submitBtn.textContent = t('Sending…');
					}
					var payload = { answers: collect(), idem_key: idem };
					if (amendInput) { payload.amend_key = amendInput.value.trim(); }
					S.api('/answer/' + pid + '/submit', { method: 'POST', json: payload })
						.then(function (resp) {
							try { sessionStorage.removeItem(draftKey); } catch (e) { /* noop */ }
							mount.innerHTML = '';
							var card = S.el('div', { 'class': 'svc-entity-card' });
							card.appendChild(S.el('p', { text: t('Thank you — your response has been recorded.') }));
							if (resp && resp.amend_key) {
								card.appendChild(S.el('label', { 'class': 'svc-label', 'for': 'svc-amend-key-copy', text: t('Your change key') }));
								card.appendChild(S.el('input', { 'class': 'svc-input', id: 'svc-amend-key-copy', type: 'text',
									readonly: 'readonly', value: resp.amend_key }));
								card.appendChild(S.el('p', { 'class': 'svc-hint',
									text: t('Save this key now. It is shown once and is required if you want to change your response later.') }));
							}
							/* US-024: live results after submitting, only when
							 * the survey's visibility setting lets this person in. */
							if (survey.may_view_results === true) {
								card.appendChild(S.el('div', { 'class': 'svc-entity-card__actions' }, [
									S.el('a', { 'class': 'svc-btn svc-btn--primary svc-btn--lg',
										href: S.appBase() + '/surveys/' + survey.id + '/results' },
										[t('See the results')])
								]));
							}
							mount.appendChild(card);
						}).catch(function (e) {
							if (submitBtn) {
								submitBtn.disabled = false;
								submitBtn.removeAttribute('aria-busy');
								submitBtn.textContent = t('Submit response');
							}
							handleSubmitFailure(e);
						});
				});
				updateProgress();
				mount.appendChild(form);
			}).catch(fail);
		},

		settings: function () {
			var mount = document.querySelector('[data-svc-settings]');
			if (!mount || mount.hasAttribute('data-svc-settings-locked')) { return; }
			var actions = mount.querySelector('[data-svc-page-actions]');
			var state = null;
			var directoryPickers = {};
			var surfaceRows = [];
			S.api('/admin/settings').then(function (r) {
				state = r.settings;
				renderAccess(state.access);
				renderFlags(state.flags);
				renderRetention(state.retention);
				renderAdmins(state.admins);
				if (actions && mount.querySelector('[data-svc-access-fields], [data-svc-flag-fields], [data-svc-retention-fields], [data-svc-admin-fields]')) {
					var save = S.el('button', { 'class': 'svc-btn svc-btn--primary', type: 'button' }, [t('Save settings')]);
					save.addEventListener('click', saveAll);
					actions.appendChild(save);
				}
			}).catch(fail);

			if (mount.querySelector('[data-svc-surfaces-list]')) {
				S.api('/admin/surfaces').then(function (r) {
					var list = mount.querySelector('[data-svc-surfaces-list]');
					surfaceRows = r.surfaces || [];
					populateMassRevokeOptions();
					surfaceRows.forEach(function (s) {
						list.appendChild(S.el('div', { 'class': 'svc-entity-card' }, [
							S.el('strong', { text: s.label || ('Link #' + s.id) }),
							S.el('span', { 'class': 'svc-muted', text: ' · survey ' + s.survey_id + (s.embeddable ? ' · embed' : '') })]));
					});
				}).catch(fail);
			}

			renderOptouts();
			renderErasure();
			renderMassRevoke();
			renderLicense();
			renderThemes();

			/* ---------- license surface ----------
			 * Endpoint-driven: the panel reads its REST endpoints from data
			 * attributes on the section. When the admin license API is not
			 * present in this build, the panel says so honestly instead of
			 * faking a state. Contract (family-canonical):
			 *   GET    {status}   → {license|null, seats?{used,limit}}
			 *   POST   {apply}    {license_key}
			 *   POST   {clear}    (or DELETE {clear})
			 */
			function renderLicense() {
				var panel = mount.querySelector('[data-svc-license]');
				if (!panel) { return; }
				var epStatus = panel.getAttribute('data-endpoint-status');
				var epApply = panel.getAttribute('data-endpoint-apply');
				var epClear = panel.getAttribute('data-endpoint-clear');
				var statusHost = panel.querySelector('[data-svc-license-status]');
				var form = panel.querySelector('[data-svc-license-form]');
				var keyInput = panel.querySelector('[data-svc-license-key]');
				var applyBtn = panel.querySelector('[data-svc-license-apply]');
				var clearBtn = panel.querySelector('[data-svc-license-clear]');
				var state = { available: false };

				function renderStatus(data) {
					statusHost.innerHTML = '';
					var lic = data ? data.license : null;
					var strip = S.el('section', { 'class': 'svc-stat-strip' });
					var active = lic && lic.active === true;
					strip.appendChild(S.el('article', { 'class': 'svc-stat-tile' }, [
						S.el('span', { 'class': 'svc-stat-tile__label', text: t('Status') }),
						S.el('span', { 'class': 'svc-stat-tile__value' }, [
							S.badge(lic ? (active ? 'success' : 'warn') : 'neutral',
								lic ? (active ? t('Active') : t('Expired or invalid')) : t('No license'))
						])
					]));
					if (lic && lic.validUntil) {
						strip.appendChild(S.el('article', { 'class': 'svc-stat-tile' }, [
							S.el('span', { 'class': 'svc-stat-tile__label', text: t('Valid until') }),
							S.el('span', { 'class': 'svc-stat-tile__value', text: S.fmtDate(lic.validUntil) })
						]));
					}
					if (lic && lic.customerId) {
						strip.appendChild(S.el('article', { 'class': 'svc-stat-tile' }, [
							S.el('span', { 'class': 'svc-stat-tile__label', text: t('Customer') }),
							S.el('span', { 'class': 'svc-stat-tile__value', text: lic.customerId })
						]));
					}
					var seats = data && data.seats ? data.seats
						: (lic && typeof lic.seats === 'number' ? { used: null, limit: lic.seats } : null);
					if (seats && typeof seats.limit === 'number' && seats.limit > 0) {
						var pct = typeof seats.used === 'number'
							? Math.min(100, Math.round(100 * seats.used / seats.limit)) : 0;
						var meterTile = S.el('article', { 'class': 'svc-stat-tile' }, [
							S.el('span', { 'class': 'svc-stat-tile__label', text: t('Author/manager seats') }),
							S.el('span', { 'class': 'svc-stat-tile__value',
								text: (typeof seats.used === 'number' ? seats.used : '–') + ' / ' + seats.limit }),
							S.el('div', {
								'class': 'svc-meter', role: 'meter',
								'aria-valuemin': '0', 'aria-valuemax': String(seats.limit),
								'aria-valuenow': String(typeof seats.used === 'number' ? seats.used : 0),
								'aria-label': t('Seats in use')
							}, [S.el('div', { 'class': 'svc-meter__fill', style: 'width:' + pct + '%' })])
						]);
						strip.appendChild(meterTile);
					}
					statusHost.appendChild(strip);
					clearBtn.hidden = !lic;
				}

				S.api(epStatus).then(function (data) {
					state.available = true;
					form.hidden = false;
					renderStatus(data);
				}).catch(function () {
					statusHost.innerHTML = '';
					statusHost.appendChild(S.el('p', { 'class': 'svc-muted',
						text: t('The license management API is not available in this build yet. Licenses can already be required by feature gates; applying keys here activates once the endpoint ships.') }));
				});

				applyBtn.addEventListener('click', function () {
					var key = keyInput.value.trim();
					if (key === '') {
						S.markFieldError(keyInput, t('Paste the license key first.'));
						return;
					}
					S.clearFieldError(keyInput);
					applyBtn.disabled = true;
					S.api(epApply, { method: 'POST', json: { license_key: key } })
						.then(function () {
							keyInput.value = '';
							S.toast('success', t('License applied'));
							return S.api(epStatus).then(renderStatus);
						})
						.catch(function (e) {
							if (e && e.status === 404) {
								S.toast('error', t('The license API is not available in this build yet.'));
							} else { fail(e); }
						})
						.then(function () { applyBtn.disabled = false; });
				});
				clearBtn.addEventListener('click', function () {
					S.confirmDialog(t('Remove license'),
						t('Paid features switch off immediately. No data is lost.'))
						.then(function (ok) {
							if (!ok) { return; }
							S.api(epClear, { method: 'POST', json: {} })
								.then(function () {
									S.toast('success', t('License removed'));
									return S.api(epStatus).then(renderStatus);
								})
								.catch(function () {
									// some backends expose DELETE instead of POST-clear
									S.api(epClear, { method: 'DELETE' })
										.then(function () {
											S.toast('success', t('License removed'));
											return S.api(epStatus).then(renderStatus);
										})
										.catch(fail);
								});
						});
				});
			}

			/* ---------- org themes ---------- */
			function renderThemes() {
				var host = mount.querySelector('[data-svc-themes]');
				if (!host) { return; }
				host.innerHTML = '';
				var COLOR_KEYS = [
					['bg', t('Page background')], ['surface', t('Card surface')],
					['text', t('Text')], ['muted', t('Muted text')],
					['primary', t('Primary buttons')], ['on_primary', t('Text on primary')],
					['border', t('Borders')], ['accent', t('Accent')],
					['danger', t('Danger')], ['danger_text', t('Text on danger')]
				];
				var PRESET_NAMES = {
					cloud: t('Nextcloud Cloud'), forest: t('Forest'), slate: t('Slate'),
					sun: t('Sun'), night: t('Night (high-contrast dark)'),
					paper: t('Paper (print-first)'), berry: t('Berry')
				};
				/* token defaults mirror the server-side cloud preset — the
				 * server re-validates everything, these are only form seeds */
				var PRESETS = {
					cloud: { bg: '#f5f7fa', surface: '#ffffff', text: '#1f2937', muted: '#57606a', primary: '#00679e', on_primary: '#ffffff', border: '#d0d7de', accent: '#00679e', danger: '#cf222e', danger_text: '#ffffff', radius: '10px', font: 'system' },
					forest: { bg: '#f2f6f2', surface: '#ffffff', text: '#1a2e1a', muted: '#4a5d4a', primary: '#1b5e20', on_primary: '#ffffff', border: '#cfd8cf', accent: '#1b5e20', danger: '#b71c1c', danger_text: '#ffffff', radius: '10px', font: 'system' },
					slate: { bg: '#f1f5f9', surface: '#ffffff', text: '#0f172a', muted: '#475569', primary: '#334155', on_primary: '#ffffff', border: '#cbd5e1', accent: '#334155', danger: '#b91c1c', danger_text: '#ffffff', radius: '8px', font: 'system' },
					sun: { bg: '#fffbf0', surface: '#ffffff', text: '#292524', muted: '#57534e', primary: '#92400e', on_primary: '#ffffff', border: '#e7e0cf', accent: '#92400e', danger: '#b91c1c', danger_text: '#ffffff', radius: '12px', font: 'system' },
					night: { bg: '#0b1220', surface: '#131c30', text: '#f4f7fb', muted: '#b8c4d6', primary: '#7ab3ff', on_primary: '#0b1220', border: '#2a3a57', accent: '#7ab3ff', danger: '#ff8a8a', danger_text: '#0b1220', radius: '10px', font: 'system' },
					paper: { bg: '#ffffff', surface: '#ffffff', text: '#111111', muted: '#444444', primary: '#1a1a1a', on_primary: '#ffffff', border: '#999999', accent: '#1a1a1a', danger: '#8b0000', danger_text: '#ffffff', radius: '2px', font: 'serif' },
					berry: { bg: '#faf5f8', surface: '#ffffff', text: '#2b1a26', muted: '#635060', primary: '#8e1065', on_primary: '#ffffff', border: '#e3cfdd', accent: '#8e1065', danger: '#b91c1c', danger_text: '#ffffff', radius: '14px', font: 'system' }
				};

				function load() {
					host.innerHTML = '';
					S.api('/themes').then(function (r) {
						var themes = r.themes || [];
						var ul = S.el('ul', { 'class': 'svc-card-stack' });
						if (!themes.length) {
							host.appendChild(S.el('p', { 'class': 'svc-muted',
								text: t('No custom themes yet — guest pages use the instance theme.') }));
						}
						themes.forEach(function (th) {
							var swatches = S.el('span', { 'class': 'svc-theme-swatches', 'aria-hidden': 'true' });
							['primary', 'accent', 'surface', 'text'].forEach(function (k) {
								if (th.tokens && th.tokens[k]) {
									swatches.appendChild(S.el('span', {
										'class': 'svc-theme-swatch',
										style: 'background:' + th.tokens[k]
									}));
								}
							});
							ul.appendChild(S.el('li', { 'class': 'svc-entity-card' }, [
								S.el('div', { 'class': 'svc-entity-card__main' }, [
									S.el('strong', { text: th.name }), swatches
								]),
								S.el('div', { 'class': 'svc-entity-card__actions' }, [
									S.el('button', {
										'class': 'svc-btn svc-btn--small', type: 'button',
										onclick: function () { openEditor(th); }
									}, [t('Edit')]),
									S.el('button', {
										'class': 'svc-btn svc-btn--danger svc-btn--small', type: 'button',
										onclick: function () {
											S.confirmDialog(t('Delete theme'),
												t('Surveys using it fall back to the instance theme.'))
												.then(function (ok) {
													if (!ok) { return; }
													S.api('/themes/' + th.id, { method: 'DELETE' }).then(load).catch(fail);
												});
										}
									}, [t('Delete')])
								])
							]));
						});
						host.appendChild(ul);
						host.appendChild(S.el('button', {
							'class': 'svc-btn', type: 'button',
							onclick: function () { openEditor(null); }
						}, [t('New theme')]));
					}).catch(function () {
						host.appendChild(S.el('p', { 'class': 'svc-muted',
							text: t('Themes could not be loaded.') }));
					});
				}

				function openEditor(theme) {
					var isNew = theme === null;
					var tokens = Object.assign({}, PRESETS.cloud, isNew ? {} : (theme.tokens || {}));
					var grid = S.el('div', { 'class': 'svc-form-grid' });
					var nameIn = S.el('input', {
						'class': 'svc-input', type: 'text', id: 'svc-theme-name',
						maxlength: '128', required: 'required',
						value: isNew ? '' : theme.name
					});
					grid.appendChild(S.el('div', { 'class': 'svc-field' }, [
						S.el('label', { 'for': 'svc-theme-name', text: t('Theme name') }), nameIn
					]));
					var presetSel = S.el('select', { 'class': 'svc-input', id: 'svc-theme-preset' });
					presetSel.appendChild(S.el('option', { value: '', text: t('Start from preset…') }));
					Object.keys(PRESETS).forEach(function (k) {
						presetSel.appendChild(S.el('option', { value: k, text: PRESET_NAMES[k] || k }));
					});
					grid.appendChild(S.el('div', { 'class': 'svc-field' }, [
						S.el('label', { 'for': 'svc-theme-preset', text: t('Preset') }), presetSel,
						S.el('p', { 'class': 'svc-hint', text: t(' picking a preset fills the colors below — adjust them after.') })
					]));
					var colorInputs = {};
					var colorGrid = S.el('div', { 'class': 'svc-theme-colors' });
					COLOR_KEYS.forEach(function (pair) {
						var key = pair[0];
						var inp = S.el('input', {
							type: 'color', id: 'svc-theme-c-' + key,
							'class': 'svc-theme-color-input',
							value: /^#[0-9a-fA-F]{6}$/.test(tokens[key] || '') ? tokens[key] : '#ffffff'
						});
						inp.addEventListener('input', function () { tokens[key] = inp.value; });
						colorInputs[key] = inp;
						colorGrid.appendChild(S.el('label', { 'class': 'svc-theme-color', 'for': 'svc-theme-c-' + key }, [
							inp,
							S.el('span', { 'class': 'svc-theme-color__label', text: pair[1] })
						]));
					});
					grid.appendChild(colorGrid);
					var fontSel = S.el('select', { 'class': 'svc-input', id: 'svc-theme-font' }, [
						S.el('option', { value: 'system', text: t('System font'), selected: tokens.font === 'system' || null }),
						S.el('option', { value: 'serif', text: t('Serif'), selected: tokens.font === 'serif' || null }),
						S.el('option', { value: 'mono', text: t('Monospace'), selected: tokens.font === 'mono' || null })
					]);
					fontSel.addEventListener('change', function () { tokens.font = fontSel.value; });
					grid.appendChild(S.el('div', { 'class': 'svc-field' }, [
						S.el('label', { 'for': 'svc-theme-font', text: t('Font') }), fontSel
					]));
					var radiusIn = S.el('input', {
						'class': 'svc-input svc-input--num', type: 'number', id: 'svc-theme-radius',
						min: '0', max: '99', step: '1', value: String(parseInt(tokens.radius, 10) || 10)
					});
					radiusIn.addEventListener('input', function () {
						tokens.radius = (parseInt(radiusIn.value, 10) || 0) + 'px';
					});
					grid.appendChild(S.el('div', { 'class': 'svc-field' }, [
						S.el('label', { 'for': 'svc-theme-radius', text: t('Corner radius (px)') }), radiusIn
					]));
					presetSel.addEventListener('change', function () {
						var pre = PRESETS[presetSel.value];
						if (!pre) { return; }
						Object.keys(pre).forEach(function (k) { tokens[k] = pre[k]; });
						COLOR_KEYS.forEach(function (pair) {
							if (colorInputs[pair[0]]) { colorInputs[pair[0]].value = pre[pair[0]]; }
						});
						fontSel.value = pre.font;
						radiusIn.value = String(parseInt(pre.radius, 10) || 10);
					});
					S.openDialog({
						title: isNew ? t('New theme') : t('Edit theme'),
						wide: true,
						body: grid,
						submitLabel: isNew ? t('Create') : t('Save'),
						onSubmit: function () {
							if (nameIn.value.trim() === '') {
								S.markFieldError(nameIn, t('Enter a theme name'));
								nameIn.focus();
								return false;
							}
							var req = isNew
								? S.api('/themes', { method: 'POST', json: { name: nameIn.value.trim(), tokens: tokens } })
								: S.api('/themes/' + theme.id, { method: 'PUT', json: { name: nameIn.value.trim(), tokens: tokens } });
							return req.then(load);
						}
					});
				}
				load();
			}
			if (mount.querySelector('[data-svc-audit-list]')) {
				S.api('/admin/audit', { method: 'GET' }).then(function (r) {
					var list = mount.querySelector('[data-svc-audit-list]');
					(r.events || []).forEach(function (ev) {
						list.appendChild(S.el('li', { 'class': 'svc-entity-card' }, [
							S.el('strong', { text: ev.action || '' }),
							S.el('span', { 'class': 'svc-muted', text: ' · ' + (ev.actor_uid || 'system') + ' · ' + (ev.created_at || '') })]));
					});
				}).catch(fail);
			}

			function renderOptouts() {
				var form = mount.querySelector('[data-svc-optout-form]');
				var list = mount.querySelector('[data-svc-optout-list]');
				if (!form || !list) { return; }
				form.appendChild(S.el('div', { 'class': 'svc-field' }, [
					S.el('label', { 'for': 'svc-optout-email', text: t('E-mail address') }),
					S.el('input', { id: 'svc-optout-email', name: 'email', 'class': 'svc-input', type: 'email', required: 'required', autocomplete: 'off' })]));
				form.appendChild(S.el('button', { 'class': 'svc-btn', type: 'button', onclick: function () {
					var email = document.getElementById('svc-optout-email').value.trim();
					if (email === '') { return; }
					S.api('/admin/optouts', { method: 'POST', json: { email: email, scope: 'instance' } })
						.then(loadOptouts).catch(fail);
				} }, [t('Add opt-out')]));
				loadOptouts();
				function loadOptouts() {
					list.innerHTML = '';
					S.api('/admin/optouts').then(function (r) {
						(r.rows || []).forEach(function (o) {
							list.appendChild(S.el('li', { 'class': 'svc-entity-card' }, [
								S.el('span', { text: '#' + o.id + ' · ' + (o.scope || '') + ' · ' + (o.created_at || '') }),
								S.el('button', { 'class': 'svc-btn', type: 'button', onclick: function () {
									S.api('/admin/optouts/' + o.id, { method: 'DELETE' }).then(loadOptouts).catch(fail);
								} }, [t('Release')])]));
						});
					}).catch(fail);
				}
			}

			function renderErasure() {
				var form = mount.querySelector('[data-svc-erasure-form]');
				if (!form) { return; }
				form.appendChild(S.el('div', { 'class': 'svc-field' }, [
					S.el('label', { 'for': 'svc-erasure-identity', text: t('E-mail address or uid') }),
					S.el('input', { id: 'svc-erasure-identity', name: 'identity', 'class': 'svc-input', type: 'text', required: 'required', autocomplete: 'off' })]));
				form.appendChild(S.el('button', { 'class': 'svc-btn svc-btn--danger', type: 'button', onclick: function () {
					var identity = document.getElementById('svc-erasure-identity').value.trim();
					if (identity === '') { return; }
					S.confirmDialog(t('GDPR erasure'), t('Erase all data for %s? This cannot be undone.').replace('%s', identity)).then(function (ok) {
						if (!ok) { return; }
						S.api('/admin/erasure', { method: 'POST', json: { identity: identity } })
							.then(function (r) {
								var n = ((r.report || {}).erased || []).length;
								S.toast('success', t('Erased (%s records touched)').replace('%s', String(n)));
							}).catch(fail);
					});
				} }, [t('Erase identity')]));
			}

			function renderMassRevoke() {
				var form = mount.querySelector('[data-svc-massrevoke-form]');
				if (!form) { return; }
				var select = S.el('select', { id: 'svc-massrevoke-survey', 'class': 'svc-input', name: 'survey_id' }, [
					S.el('option', { value: '', text: t('All public surfaces on this instance') })
				]);
				var hint = S.el('p', { 'class': 'svc-hint', id: 'svc-massrevoke-survey-hint',
					text: t('Choose a survey with a live public link. Revoking also invalidates its unused vote codes.') });
				select.setAttribute('aria-describedby', 'svc-massrevoke-survey-hint');
				form.appendChild(S.el('div', { 'class': 'svc-field' }, [
					S.el('label', { 'for': 'svc-massrevoke-survey', text: t('Scope') }), select, hint]));
				form.appendChild(S.el('button', { 'class': 'svc-btn svc-btn--danger', type: 'button', onclick: function () {
					var raw = select.value.trim();
					var selected = select.options[select.selectedIndex];
					var label = selected ? selected.textContent : raw;
					S.confirmDialog(t('Mass revoke'), raw === ''
						? t('Revoke EVERY public link and every unused vote code on this instance?')
						: t('Revoke all public links and unused vote codes for %s?', [label])).then(function (ok) {
						if (!ok) { return; }
						var body = raw === '' ? {} : { survey_id: parseInt(raw, 10) };
						S.api('/admin/surfaces/revoke', { method: 'POST', json: body })
							.then(function (r) {
								S.toast('success', t('Revoked %s public links or vote codes', [String(r.revoked || 0)]));
								select.value = '';
							}).catch(fail);
					});
				} }, [t('Revoke public access')]));
			}

			function populateMassRevokeOptions() {
				var select = document.getElementById('svc-massrevoke-survey');
				if (!select) { return; }
				while (select.options.length > 1) { select.remove(1); }
				var seen = {};
				surfaceRows.forEach(function (surface) {
					var surveyId = parseInt(surface.survey_id, 10);
					if (!(surveyId > 0) || seen[surveyId]) { return; }
					seen[surveyId] = true;
					var label = String(surface.label || '').trim();
					if (label === '') { label = t('Public link') + ' #' + surface.id; }
					select.appendChild(S.el('option', {
						value: String(surveyId),
						text: label + ' · ' + t('survey') + ' ' + surveyId
					}));
				});
			}

			function normalizeDirectoryItems(rows) {
				if (!Array.isArray(rows)) { return []; }
				return rows.map(function (item) {
					if (typeof item === 'string') {
						return item === '' ? null : { id: item, label: item };
					}
					if (!item || typeof item !== 'object') { return null; }
					var id = item.id || item.userId || item.uid || item.gid || item.value || '';
					var label = item.label || item.displayName || item.display_name || item.name || id;
					id = String(id).trim();
					return id === '' ? null : { id: id, label: String(label || id) };
				}).filter(function (item) { return item !== null; });
			}

			function searchDirectory(kind) {
				var source = kind === 'groups' ? 'groups' : 'users';
				return function (term, signal) {
					return directorySearch(term, signal, [source])
						.then(function (rows) {
							return normalizeDirectoryItems(rows.map(function (row) {
								return { id: row.rawId, label: row.label };
							}));
						});
				};
			}

			function pickerField(key, label, selectedIds, kind, hintText) {
				var base = 'svc-' + key;
				var inputId = base + '-input';
				var resultsId = base + '-results';
				var chipsId = base + '-chips';
				var hintId = base + '-hint';
				var chips = S.el('div', { 'class': 'svc-picker__chips', id: chipsId, role: 'list', 'aria-live': 'polite' });
				var input = S.el('input', {
					'class': 'svc-input svc-picker__input', type: 'text', id: inputId,
					name: key + 'Search', role: 'combobox', 'aria-expanded': 'false',
					'aria-autocomplete': 'list', 'aria-controls': resultsId,
					'aria-describedby': hintId,
					placeholder: kind === 'groups' ? t('Search groups…') : t('Search people…'),
					autocomplete: 'off'
				});
				var results = S.el('ul', { 'class': 'svc-picker__results', id: resultsId, role: 'listbox', hidden: 'hidden' });
				var picker = S.el('div', { 'class': 'svc-picker', id: base + '-picker' }, [chips, input, results]);
				var selected = (selectedIds || []).map(function (id) { return { id: String(id), label: String(id) }; });
				directoryPickers[key] = S.initPicker({
					input: input,
					results: results,
					chips: chips,
					selected: selected,
					search: searchDirectory(kind),
					emptyText: t('No matches'),
					errorText: t('Search failed')
				});
				return S.el('div', { 'class': 'svc-field' }, [
					S.el('label', { 'for': inputId, text: label }),
					picker,
					S.el('p', { 'class': 'svc-hint', id: hintId, text: hintText })
				]);
			}

			function pickerIds(key) {
				var picker = directoryPickers[key];
				return picker ? picker.getSelected().map(function (item) { return item.id; }) : [];
			}

			function renderAccess(a) {
				var box = mount.querySelector('[data-svc-access-fields]');
				if (!box) { return; }
				var select = S.el('select', { id: 'svc-access-mode', 'class': 'svc-input', name: 'access_mode' });
				[['open', t('Everyone (open)')], ['restricted', t('Restricted')]].forEach(function (o) {
					select.appendChild(S.el('option', { value: o[0], text: o[1], selected: a.mode === o[0] ? 'selected' : null }));
				});
				box.appendChild(S.el('div', { 'class': 'svc-field' }, [
					S.el('label', { 'for': 'svc-access-mode', text: t('Access mode') }), select,
					S.el('p', { 'class': 'svc-hint', text: t('Restricted means only the people and groups below — plus app admins — can open SurveyCheck.') })
				]));
				box.appendChild(pickerField('access-groups', t('Allowed groups'), a.groups || [], 'groups',
					t('Search and pick groups. Used only when access is restricted.')));
				box.appendChild(pickerField('access-users', t('Allowed users'), a.users || [], 'users',
					t('Search and pick people. Used only when access is restricted.')));
			}

			function renderFlags(flags) {
				var box = mount.querySelector('[data-svc-flag-fields]');
				if (!box) { return; }
				var copy = {
					public_links: [t('Public survey links'), t('Allow answer links that people can open without a Nextcloud login.')],
					identified_mode: [t('Identified responses'), t('Allow surveys that record which Nextcloud account or invitee answered.')],
					external_invites: [t('External invitations'), t('Allow invitations to e-mail addresses outside this Nextcloud.')],
					guest_page_branding: [t('Branding on public pages'), t('Show the organisation and survey branding on respondent-facing pages.')],
					embeds: [t('Website embeds'), t('Allow public surveys to be embedded on approved websites.')],
					ai_enabled: [t('AI assistance'), t('Allow AI-assisted survey features where the license and per-survey consent also allow them.')],
					custom_themes: [t('Custom themes'), t('Allow survey owners to choose custom respondent-page themes.')],
					nojs_enabled: [t('No-JavaScript fallback'), t('Keep a usable respondent form for browsers without JavaScript.')]
				};
				Object.keys(flags).forEach(function (k) {
					var meta = copy[k] || [k.replace(/_/g, ' '), t('Instance-wide SurveyCheck feature.')];
					var inputId = 'svc-flag-' + k.replace(/[^a-z0-9_-]/gi, '-');
					box.appendChild(S.el('div', { 'class': 'svc-switch-field' }, [
						S.el('input', {
							'class': 'svc-switch-field__input', id: inputId, type: 'checkbox',
							'data-svc-flag': k, checked: flags[k] ? 'checked' : null
						}),
						S.el('label', { 'class': 'svc-switch-field__label', 'for': inputId }, [
							S.el('span', { 'class': 'svc-switch-field__track', 'aria-hidden': 'true' }),
							S.el('span', { 'class': 'svc-switch-field__text' }, [
								document.createTextNode(meta[0]),
								S.el('span', { 'class': 'svc-switch-field__hint', text: meta[1] })
							])
						])
					]));
				});
			}

			function renderRetention(r) {
				var box = mount.querySelector('[data-svc-retention-fields]');
				if (!box) { return; }
				box.appendChild(field('svc-retention-months', t('Delete data older than (months, 0 = keep)'), String(r.months), 'number'));
			}
			function renderAdmins(admins) {
				var box = mount.querySelector('[data-svc-admin-fields]');
				if (!box) { return; }
				box.appendChild(pickerField('admins', t('App administrators'), admins || [], 'users',
					t('Search and pick people who may manage SurveyCheck policy. Nextcloud system administrators always have access.')));
			}
			function field(id, label, value, type) {
				var input = S.el('input', { id: id, 'class': 'svc-input', type: type || 'text', value: value });
				if ((type || '') === 'number') {
					input.setAttribute('min', '0');
					input.setAttribute('inputmode', 'numeric');
				}
				return S.el('div', { 'class': 'svc-field' }, [
					S.el('label', { 'for': id, text: label }),
					input]);
			}
			function saveAll() {
				// Save is scoped to what this page shows: the API accepts each
				// block independently, so an unrendered section is never written
				// (an empty flags map would otherwise turn every feature off).
				var body = {};
				var flagInputs = mount.querySelectorAll('[data-svc-flag]');
				if (flagInputs.length) {
					var flags = {};
					flagInputs.forEach(function (c) {
						flags[c.getAttribute('data-svc-flag')] = c.checked;
					});
					body.flags = flags;
				}
				var accessMode = document.getElementById('svc-access-mode');
				if (accessMode) {
					body.access = {
						mode: accessMode.value,
						groups: pickerIds('access-groups'),
						users: pickerIds('access-users')
					};
				}
				var retention = document.getElementById('svc-retention-months');
				if (retention) {
					body.retention_months = parseInt(retention.value, 10) || 0;
				}
				if (mount.querySelector('[data-svc-admin-fields]')) {
					body.admins = pickerIds('admins');
				}
				var saveButton = actions ? actions.querySelector('button') : null;
				if (saveButton && saveButton.disabled) { return; }
				if (saveButton) {
					saveButton.disabled = true;
					saveButton.setAttribute('aria-busy', 'true');
				}
				S.api('/admin/settings', { method: 'POST', json: body }).then(function () {
					S.toast('success', t('Saved'));
				}).catch(fail).finally(function () {
					if (saveButton) {
						saveButton.disabled = false;
						saveButton.removeAttribute('aria-busy');
					}
				});
			}

		}
	};

	if (PAGES[page]) { PAGES[page](); }
})();
