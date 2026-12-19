(function () {
	'use strict';

	/**
	 * SurveyCheck front-end kernel — shared Check-family layer.
	 * Shared component: apps/_shared/check-shell (synced — do not edit in-app).
	 *
	 * - SVCApi: fetch wrapper around the {success,data|error,fields} envelope
	 * - pickers: accessible combobox with abortable search + removable chips —
	 *   never raw uid input
	 * - dialogs: modal <dialog> with focus trap/restore + explicit confirm flow
	 * - filter panel: canonical §3.6b Apply/Clear wiring, deep-linkable via
	 *   location.search, active-filter chips + clear-all
	 * - helpers: formatting, debounce, element creation, page actions
	 */

	var boot = {};
	try {
		boot = (window.OCP && OCP.InitialState && OCP.InitialState.loadState)
			? OCP.InitialState.loadState('surveycheck', 'boot') : {};
	} catch (e) {
		boot = {};
	}
	var role = (boot && boot.role) || {};

	function t(text, vars) {
		var out = (window.OC && OC.L10N && OC.L10N.translate)
			? OC.L10N.translate('surveycheck', text) : text;
		if (Array.isArray(vars)) {
			// sprintf-style: each array item replaces the next %s in order.
			var i = 0;
			out = out.replace(/%s/g, function () { return String(vars[i++]); });
		} else if (vars) {
			Object.keys(vars).forEach(function (k) {
				out = out.split('{' + k + '}').join(String(vars[k]));
			});
		}
		return out;
	}

	// Plural-aware translate: form selection delegates to
	// OC.L10N.translatePlural (catalog array values keyed by the
	// singular); %d substitution stays at the call site, same
	// .replace pattern as t().
	function n(textSingular, textPlural, count) {
		if (window.OC && OC.L10N && OC.L10N.translatePlural) {
			return OC.L10N.translatePlural('surveycheck', textSingular, textPlural, count, []);
		}
		return count === 1 ? textSingular : textPlural;
	}

	function esc(s) {
		var d = document.createElement('div');
		d.textContent = (s === null || s === undefined) ? '' : String(s);
		return d.innerHTML;
	}

	function el(tag, attrs, children) {
		var node = document.createElement(tag);
		if (attrs) {
			Object.keys(attrs).forEach(function (k) {
				var v = attrs[k];
				// null/false/undefined must NOT become a stringified attribute —
				// setAttribute('selected','null') still marks the option selected
				// (boolean-attribute presence wins). Skip, so `cond ? 'x' : null`
				// call sites behave like real conditionals.
				if (v === null || v === undefined || v === false) return;
				if (k === 'class') node.className = v;
				else if (k === 'text') node.textContent = v;
				else if (k === 'html') node.innerHTML = v;
				else if (k.slice(0, 2) === 'on' && typeof v === 'function') node.addEventListener(k.slice(2).toLowerCase(), v);
				else node.setAttribute(k, v === true ? '' : v);
			});
		}
		(children || []).forEach(function (c) {
			if (c) node.appendChild(typeof c === 'string' ? document.createTextNode(c) : c);
		});
		return node;
	}

	/* ---------- API ---------- */

	function ApiError(payload, status) {
		this.code = (payload && (payload.error_code || payload.error)) || 'SERVER_ERROR';
		this.error = this.code;
		this.message = (payload && (payload.message || (payload.error && payload.error.message))) || t('Unexpected error');
		this.fields = (payload && payload.fields) || {};
		this.status = status || 0;
	}

	function requestToken() {
		if (window.OC && OC.requestToken) return OC.requestToken;
		var meta = document.querySelector('meta[name="requesttoken"]');
		var input = document.getElementById('requesttoken');
		var holder = document.querySelector('[data-requesttoken]');
		return (meta && meta.getAttribute('content')) || (input && input.value)
			|| (holder && holder.getAttribute('data-requesttoken')) || '';
	}

	function appBase() {
		// OC.generateUrl prefixes /index.php when pretty URLs are off
		// (modRewriteWorking=false — typical on shared hosting).
		if (window.OC && typeof OC.generateUrl === 'function') {
			return OC.generateUrl('/apps/surveycheck');
		}
		// Last resort: index.php form routes on every install; webroot
		// still covers subdirectory deployments.
		var webroot = (window.OC && OC.getRootPath) ? OC.getRootPath() : '';
		return webroot + '/index.php/apps/surveycheck';
	}

	function api(path, opts) {
		opts = opts || {};
		var headers = {
			'OCS-APIREQUEST': 'true',
			'Accept': 'application/json',
			'requesttoken': requestToken()
		};
		var init = { method: opts.method || 'GET', headers: headers, credentials: 'same-origin' };
		if (opts.json !== undefined) {
			headers['Content-Type'] = 'application/json';
			init.body = JSON.stringify(opts.json);
		} else if (opts.formData) {
			init.body = opts.formData;
		}
		if (opts.signal) init.signal = opts.signal;

		// Apps expose their JSON API under appBase + apiBase (boot-provided;
		// '/api' matches contractcheck, '/api/v1' privacycheck).
		return fetch(appBase() + (boot.apiBase || '/api') + path, init).then(function (res) {
			return res.json().catch(function () { return {}; }).then(function (body) {
				if (!res.ok || body.success === false || body.ok === false) {
					throw new ApiError(body, res.status);
				}
				// Envelope tolerance: {success,data} is the canonical shape;
				// flat {ok:true,<key>:…} payloads hand the whole body through.
				return body.data !== undefined ? body.data : body;
			});
		});
	}

	/**
	 * download(path, opts) → Promise<Blob> — api()'s sibling for non-JSON
	 * responses (posters, exports). Errors still surface as ApiError.
	 */
	function download(path, opts) {
		opts = opts || {};
		var headers = { 'OCS-APIREQUEST': 'true', 'requesttoken': requestToken() };
		var init = { method: opts.method || 'GET', headers: headers, credentials: 'same-origin' };
		if (opts.json !== undefined) {
			headers['Content-Type'] = 'application/json';
			init.body = JSON.stringify(opts.json);
		}
		return fetch(appBase() + (boot.apiBase || '/api') + path, init).then(function (res) {
			if (!res.ok) {
				return res.json().catch(function () { return {}; })
					.then(function (b) { throw new ApiError(b, res.status); });
			}
			return res.blob();
		});
	}

	function saveBlob(blob, filename) {
		var a = document.createElement('a');
		a.href = URL.createObjectURL(blob);
		a.download = filename;
		document.body.appendChild(a);
		a.click();
		setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 100);
	}

	/* ---------- formatting ---------- */

	function fmtDate(iso) {
		if (!iso) return '—';
		try {
			var d = String(iso).length === 10 ? iso + 'T00:00:00' : iso;
			return new Date(d).toLocaleDateString(undefined, {
				year: 'numeric', month: 'short', day: 'numeric'
			});
		} catch (e) { return iso; }
	}

	function fmtDateTime(iso) {
		if (!iso) return '—';
		try {
			return new Date(iso).toLocaleString(undefined, {
				year: 'numeric', month: 'short', day: 'numeric',
				hour: '2-digit', minute: '2-digit'
			});
		} catch (e) { return iso; }
	}

	// Local calendar day as YYYY-MM-DD for <input type="date"> defaults.
	// (toISOString().slice(0,10) is UTC — off by one for negative offsets.)
	function todayYmd() {
		var d = new Date();
		return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0')
			+ '-' + String(d.getDate()).padStart(2, '0');
	}

	/* ---------- badges ---------- */

	var VARIANTS = ['neutral', 'success', 'warn', 'danger', 'info'];
	// Legacy aliases older callers still pass — normalize instead of
	// silently degrading every status pill to neutral (variant-mismatch
	// defect class: 'muted'/'warning' never styled).
	var VARIANT_ALIASES = { muted: 'neutral', warning: 'warn' };

	function badge(variant, text) {
		if (VARIANT_ALIASES[variant]) variant = VARIANT_ALIASES[variant];
		if (VARIANTS.indexOf(variant) === -1) variant = 'neutral';
		// Design-system badge recipe: pill + leading dot + label. The dot is
		// pure decoration (the label carries the meaning), hence aria-hidden.
		return el('span', { class: 'svc-badge svc-badge--' + variant }, [
			el('span', { class: 'svc-badge__dot', 'aria-hidden': 'true' }),
			el('span', { class: 'svc-badge__label', text: text })
		]);
	}

	/* ---------- misc helpers ---------- */

	function debounce(fn, ms) {
		var h = null;
		return function () {
			var args = arguments, self = this;
			window.clearTimeout(h);
			h = window.setTimeout(function () { fn.apply(self, args); }, ms || 250);
		};
	}

	function toast(kind, msg) {
		if (!window.SVCToasts) return;
		if (kind === 'error') window.SVCToasts.error(msg);
		else if (kind === 'warn') window.SVCToasts.warn(msg);
		else window.SVCToasts.success(msg);
	}

	function handleError(e) {
		// FieldErrors scopes to the open dialog itself; no form arg needed.
		if (e && e.fields && Object.keys(e.fields).length && window.CheckFieldErrors) {
			CheckFieldErrors.markValidationFields(e.fields);
		}
		// §9.2 error-copy contract: when the app ships an error-copy pack
		// (SVCErrorCopy.describe(code) → {sentence, recovery}), known codes
		// render the contracted localized sentence, not the raw message.
		var copy = (e && window.SVCErrorCopy) ? window.SVCErrorCopy.describe(e.code) : null;
		var msg = copy
			? copy.sentence + ' ' + copy.recovery
			: ((e && e.message) ? e.message : t('Something went wrong.'));
		toast('error', msg);
	}

	/**
	 * Accessible searchable picker: input combobox → async result listbox →
	 * removable chips. cfg = { input, results, chips?, hidden?,
	 * search(term, signal)? OR items?, selected?, onChange(ids)?, onPick? ,
	 * single?, minLen?, emptyText?, errorText?, max?, renderItem? }.
	 *
	 * single:true = §3.6.7 single-select combobox (client/entity pickers and
	 * filter fields): the search input itself shows the committed label, the
	 * committed id lives in cfg.hidden (an input[type=hidden] carrying the
	 * serialized name), no chips. cfg.items supplies a local roster —
	 * substring-filtered client-side, no network, minLen 0 so focus/ArrowDown
	 * opens the full list; cfg.search keeps remote-search semantics
	 * (minLen 2). Blur commits: empty text → cleared (onPick(null)),
	 * unmatched text → reverts to the committed label. Escape restores the
	 * committed label; Enter on the input picks the first listed option.
	 */
	function initPicker(cfg) {
		var state = { items: [], aborter: null, selected: cfg.selected || [] };
		var input = cfg.input, results = cfg.results;
		var single = !!cfg.single;
		var minLen = cfg.minLen != null ? cfg.minLen : (single ? 0 : 2);
		var search = cfg.items
			? function (term) {
				var q = (term || '').toLowerCase();
				return Promise.resolve(cfg.items.filter(function (x) {
					return !q || String(x.label).toLowerCase().indexOf(q) !== -1;
				}));
			}
			: cfg.search;
		var suppressUntil = 0;

		/* Commit/clear the single-select value — the one writer for
		   hidden + label + callbacks so every path (pick, clear(), blur)
		   emits the same change. A real 'change' event is dispatched so
		   bound filter forms (CheckViewComponents.bindListFilter) live-apply
		   on commit; 'input' is deliberately NOT fired — it would reopen the
		   listbox through the picker's own input listener. */
		function commit(item) {
			state.selected = item ? [item] : [];
			if (cfg.hidden) cfg.hidden.value = item ? String(item.id) : '';
			input.value = item ? item.label : '';
			renderChips(); emit();
			if (cfg.onPick) cfg.onPick(item || null);
			input.dispatchEvent(new Event('change', { bubbles: true }));
			suppressUntil = Date.now() + 400;
		}

		function renderChips() {
			if (!cfg.chips) return;
			cfg.chips.innerHTML = '';
			state.selected.forEach(function (item) {
				var chip = el('span', { class: 'svc-chip', role: 'listitem' }, [
					el('span', { class: 'svc-chip__label', text: item.label })
				]);
				var b = el('button', {
					type: 'button', class: 'svc-chip__remove',
					'aria-label': t('Remove') + ' ' + item.label
				});
				b.textContent = '×';
				b.addEventListener('click', function () {
					state.selected = state.selected.filter(function (x) { return x.id !== item.id; });
					renderChips(); emit();
				});
				chip.appendChild(b);
				cfg.chips.appendChild(chip);
			});
		}

		function emit() {
			if (cfg.onChange) cfg.onChange(state.selected.map(function (x) { return x.id; }));
		}

		function hideResults() {
			results.innerHTML = '';
			results.hidden = true;
			input.setAttribute('aria-expanded', 'false');
			unanchorResults();
		}

		/* Inside a <dialog> — or any overflow-clipped ancestor like a
		   svc-filter-panel card — the absolute dropdown is cut off: it can
		   only be *scrolled* into view, never shown whole. Render it
		   position:fixed against the viewport instead (escapes every
		   overflow ancestor), anchored to the picker's bottom edge;
		   re-anchor while open on scroll/resize.
		   The dialog ancestor is looked up LAZILY on every anchor: callers
		   routinely init the picker while building the dialog body, before
		   the body sits inside any <dialog> — a captured closest() is null
		   forever and the dropdown stays clipped (MemoCheck refcard picker,
		   owner report 2026-12-11: results sliver behind the dialog buttons).
		   When the space below is too small the list flips above the input
		   instead of overflowing the viewport bottom. */
		var anchored = false;
		var dlgEl = null;
		function inDialog() {
			return !!(input.closest && input.closest('dialog'));
		}
		/* A <dialog> is not the only clipper: any ancestor with non-visible
		   overflow (cards like svc-filter-panel, scroll regions) cuts the
		   absolute dropdown the same way. Only pay the fixed-position cost
		   when the rendered list would actually overflow such an ancestor —
		   a field sitting near a card's bottom edge is the real trigger
		   (owner report 2026-12-17: filter-panel combobox clipped mid-list).
		   Measured while still position:absolute, i.e. before first anchor. */
		function needsAnchor() {
			if (inDialog()) return true;
			if (results.hidden || !results.parentElement) return false;
			var rr = results.getBoundingClientRect();
			var n = results.parentElement;
			while (n && n !== document.body) {
				var cs = getComputedStyle(n);
				if (cs.overflowX !== 'visible' || cs.overflowY !== 'visible') {
					var nr = n.getBoundingClientRect();
					if (rr.bottom > nr.bottom + 1 || rr.top < nr.top - 1 ||
						rr.right > nr.right + 1 || rr.left < nr.left - 1) return true;
				}
				n = n.parentElement;
			}
			return false;
		}
		/* Esc while the listbox is open inside a dialog also fires the
		   dialog's native 'cancel' — a UA-level close that keydown
		   stopPropagation cannot block (cancel doesn't bubble). Veto it
		   while the list is open so the first Escape only dismisses the
		   dropdown; a second Escape closes the dialog as usual. The
		   ancestor is resolved lazily like inDialog(): pickers are routinely
		   built before their host joins a <dialog>. */
		function armCancelVeto() {
			var dlg = input.closest && input.closest('dialog');
			if (!dlg || dlgEl === dlg) return;
			if (dlgEl) dlgEl.removeEventListener('cancel', onDlgCancel);
			dlgEl = dlg;
			dlgEl.addEventListener('cancel', onDlgCancel);
		}
		function onDlgCancel(ev) {
			if (results.hidden) return;
			ev.preventDefault();
			hideResults();
			if (single) { var s = state.selected[0]; input.value = s ? s.label : ''; }
		}
		function anchorResults() {
			if (!results.parentElement) return;
			if (!anchored && !needsAnchor()) return;
			var r = results.parentElement.getBoundingClientRect();
			var below = window.innerHeight - r.bottom - 8;
			var above = r.top - 8;
			results.style.position = 'fixed';
			results.style.left = r.left + 'px';
			results.style.right = 'auto';
			results.style.width = r.width + 'px';
			if (below < 160 && above > below) {
				results.style.top = 'auto';
				results.style.bottom = (window.innerHeight - r.top) + 'px';
				results.style.maxHeight = Math.max(96, above) + 'px';
			} else {
				results.style.bottom = 'auto';
				results.style.top = r.bottom + 'px';
				results.style.maxHeight = Math.max(96, below) + 'px';
			}
			if (!anchored) {
				anchored = true;
				document.addEventListener('scroll', anchorResults, true);
				window.addEventListener('resize', anchorResults);
			}
		}
		function unanchorResults() {
			if (!anchored && results.style.position !== 'fixed') return;
			anchored = false;
			results.style.position = results.style.left = results.style.right =
				results.style.width = results.style.top = results.style.bottom = results.style.maxHeight = '';
			document.removeEventListener('scroll', anchorResults, true);
			window.removeEventListener('resize', anchorResults);
		}
		function showResults() {
			results.hidden = false;
			input.setAttribute('aria-expanded', 'true');
			armCancelVeto();
			anchorResults();
		}

		function choose(item) {
			if (single) {
				commit(item); // commit sets suppressUntil → refocus won't reopen
				hideResults();
				input.focus();
				return;
			}
			if (!state.selected.some(function (x) { return x.id === item.id; })) {
				state.selected.push(item);
				renderChips(); emit();
			}
			input.value = '';
			hideResults();
			input.focus();
		}

		var doSearch = debounce(function () {
			if (single && Date.now() < suppressUntil) return;
			var term = input.value.trim();
			if (term.length < minLen) { hideResults(); return; }
			if (state.aborter) state.aborter.abort();
			state.aborter = new AbortController();
			search(term, state.aborter.signal).then(function (items) {
				state.items = items;
				results.innerHTML = '';
				var pickedId = single && state.selected[0] ? String(state.selected[0].id) : null;
				items.slice(0, 8).forEach(function (item, i) {
					var li = el('li', {
						class: 'svc-picker__result', role: 'option',
						id: input.id + '-opt-' + i,
						'aria-selected': (pickedId !== null && String(item.id) === pickedId) ? 'true' : 'false',
						tabindex: '-1',
						'data-id': String(item.id), text: item.label
					});
					li.addEventListener('mousedown', function (ev) {
						ev.preventDefault();
						choose(item);
					});
					results.appendChild(li);
				});
				if (!items.length) {
					// people-picker contract: an explicit empty state, never a
					// silently-hidden listbox (the DutyCheck/Marie defect class)
					results.appendChild(el('li', {
						class: 'svc-picker__empty', role: 'option',
						'aria-disabled': 'true', tabindex: '-1',
						text: (typeof cfg.emptyText === 'function' ? cfg.emptyText() : cfg.emptyText) || t('No matches')
					}));
				} else if (items.length > 8) {
					results.appendChild(el('li', {
						class: 'svc-picker__empty', role: 'option',
						'aria-disabled': 'true', tabindex: '-1',
						text: t('More matches — keep typing.')
					}));
				}
				showResults();
			}).catch(function (e) {
				if (e && e.name === 'AbortError') return;
				results.innerHTML = '';
				results.appendChild(el('li', {
					class: 'svc-picker__empty', role: 'option',
					'aria-disabled': 'true', tabindex: '-1',
					text: cfg.errorText || t('Search failed')
				}));
				showResults();
			});
		}, 250);

		input.addEventListener('input', doSearch);
		if (single) {
			input.addEventListener('focus', function () {
				if (Date.now() < suppressUntil) return;
				doSearch();
			});
			/* External resets (form reset / filter-chip removal) clear the
			   hidden carrier — keep the picker's committed state in step. */
			input.addEventListener('svc-combo-clear', function () { commit(null); });
			if (input.form) {
				input.form.addEventListener('reset', function () {
					setTimeout(function () { commit(null); }, 0);
				});
			}
			/* Leaving the field commits whatever the text means: empty →
			   cleared filter/no client; unmatched partial text → revert to
			   the committed label (never a half-typed ghost value). Focus
			   moving INTO the listbox (arrows) is not leaving the picker. */
			input.addEventListener('blur', function () {
				setTimeout(function () {
					if (results.contains(document.activeElement)) return;
					hideResults();
					var sel = state.selected[0] || null;
					if (!input.value.trim()) { if (sel) commit(null); return; }
					input.value = sel ? sel.label : '';
				}, 120);
			});
		}
		input.addEventListener('keydown', function (ev) {
			if (ev.key === 'ArrowDown' && results.children.length) {
				ev.preventDefault();
				results.children[0].focus();
			} else if (single && ev.key === 'ArrowDown') {
				ev.preventDefault();
				doSearch(); // closed list → open on ArrowDown (WAI-ARIA combobox)
			} else if (ev.key === 'Escape') {
				if (single) { var s = state.selected[0]; input.value = s ? s.label : ''; }
				/* Escape dismisses the listbox FIRST — inside a dialog it must
				   neither bubble to the dialog's own keydown-close handler nor
				   trigger the native 'cancel' default action (preventDefault on
				   the keydown suppresses cancel in Chromium; onDlgCancel covers
				   engines that still fire it). */
				if (!results.hidden) { ev.preventDefault(); ev.stopPropagation(); }
				hideResults();
			} else if (single && ev.key === 'Enter') {
				var first = results.querySelector('[data-id]');
				if (first) {
					ev.preventDefault();
					var hit = state.items.filter(function (x) { return String(x.id) === first.getAttribute('data-id'); })[0];
					if (hit) choose(hit);
				}
			} else if (!single && ev.key === 'Backspace' && input.value === '' && state.selected.length) {
				state.selected.pop();
				renderChips(); emit();
			}
		});
		results.addEventListener('keydown', function (ev) {
			var cur = document.activeElement;
			var list = Array.prototype.slice.call(results.children);
			var idx = list.indexOf(cur);
			if (ev.key === 'ArrowDown' && idx < list.length - 1) { ev.preventDefault(); list[idx + 1].focus(); }
			else if (ev.key === 'ArrowUp') { ev.preventDefault(); (idx > 0 ? list[idx - 1] : input).focus(); }
			else if (ev.key === 'Enter' && idx >= 0) {
				ev.preventDefault();
				var id = cur.getAttribute('data-id');
				var hit = state.items.filter(function (x) { return String(x.id) === id; })[0];
				if (hit) choose(hit);
			} else if (ev.key === 'Escape') { ev.preventDefault(); ev.stopPropagation(); hideResults(); input.focus(); }
		});
		document.addEventListener('click', function (ev) {
			if (ev.target !== input && !results.contains(ev.target)) hideResults();
		});
		renderChips();
		if (single && state.selected[0]) input.value = state.selected[0].label;
		return {
			getSelected: function () { return state.selected.slice(); },
			setSelected: function (items) {
				if (single) { commit(items && items[0] ? items[0] : null); return; }
				state.selected = items || []; renderChips(); emit();
			},
			clear: function () {
				if (single) { commit(null); return; }
				state.selected = []; renderChips(); emit();
			}
		};
	}

	function busyGuard(btn) {
		if (!btn) return { tryStart: function () { return true; }, end: function () {} };
		var inFlight = false;
		return {
			tryStart: function () {
				if (inFlight) return false;
				inFlight = true;
				btn.disabled = true;
				btn.setAttribute('aria-busy', 'true');
				return true;
			},
			end: function () {
				inFlight = false;
				btn.disabled = false;
				btn.removeAttribute('aria-busy');
			}
		};
	}



	/* ---------- field errors ---------- */

	/**
	 * Mark a control with aria-invalid + an inline .svc-field-error — same
	 * DOM contract as CheckFieldErrors so its input-clear wiring removes it.
	 */
	function markFieldError(input, msg) {
		if (!input) return;
		input.setAttribute('aria-invalid', 'true');
		input.setAttribute('data-svc-invalid', '1');
		var errId = 'svc-field-error-' + (input.name || input.id);
		var err = document.getElementById(errId);
		if (!err) {
			err = el('p', { class: 'svc-field-error', id: errId, 'data-svc-field-error': '1' });
			input.insertAdjacentElement('afterend', err);
		}
		err.textContent = msg;
		if (input.getAttribute('data-svc-prev-describedby') === null) {
			input.setAttribute('data-svc-prev-describedby',
				input.getAttribute('aria-describedby') || '');
		}
		var prev = input.getAttribute('data-svc-prev-describedby') || '';
		input.setAttribute('aria-describedby', (prev ? prev + ' ' : '') + errId);
	}

	function clearFieldError(input) {
		if (!input) return;
		input.removeAttribute('aria-invalid');
		input.removeAttribute('data-svc-invalid');
		var prev = input.getAttribute('data-svc-prev-describedby');
		input.removeAttribute('data-svc-prev-describedby');
		if (prev === null || prev === '') input.removeAttribute('aria-describedby');
		else input.setAttribute('aria-describedby', prev);
		var err = input.parentNode && input.parentNode.querySelector
			? input.parentNode.querySelector('.svc-field-error[data-svc-field-error]')
			: null;
		if (err) err.remove();
	}

	/* ---------- dialogs ---------- */

	var openDialogs = [];
	var dlgSeq = 0;

	function closeDialog(dlg, returnValue) {
		var idx = openDialogs.indexOf(dlg);
		if (idx >= 0) openDialogs.splice(idx, 1);
		if (dlg.open) dlg.close(returnValue);
		dlg.remove();
		// WCAG 2.4.3: return focus to the invoking control after teardown.
		var back = dlg._restoreFocus;
		if (back && document.contains(back) && typeof back.focus === 'function') {
			back.focus();
		}
	}

	/**
	 * openDialog({ title, body, submitLabel, cancelLabel, danger, wide, noDirtyGuard, hideSubmit, onSubmit })
	 * body: Node | HTML string. onSubmit(formData, close) may return a Promise —
	 * rejection keeps the dialog open and reports via handleError.
	 * noDirtyGuard: true suppresses the unsaved-changes prompt on
	 * Escape/Cancel/close (e.g. re-auth prompts with nothing to lose).
	 * hideSubmit: true renders no submit button (read-only/detail dialogs
	 * whose actions fire immediately); the footer is Cancel only and
	 * implicit form submission (Enter in a field) is ignored.
	 * Returns { dialog, body, close, markClean } — markClean() resets the
	 * dirty flag after app code replaces the dialog contents in place
	 * (refresh refill), so the guard never asks about edits that no
	 * longer exist. Typing again re-arms it via the form input listener.
	 */
	function openDialog(cfg) {
		cfg = cfg || {};
		var dlg = el('dialog', { class: 'svc-dialog' + (cfg.wide ? ' svc-dialog--wide' : '') });
		var form = el('form', { method: 'dialog', class: 'svc-dialog__form', novalidate: 'novalidate' });
		var head = el('div', { class: 'svc-dialog__head' });
		// WCAG 4.1.2: the dialog needs an accessible name — aria-labelledby the title.
		var dlgTitleId = 'svc-dlg-title-' + (++dlgSeq);
		var h = el('h2', { class: 'svc-dialog__title', id: dlgTitleId, text: cfg.title || '' });
		dlg.setAttribute('aria-labelledby', dlgTitleId);
		var closeBtn = el('button', {
			type: 'button', class: 'svc-dialog__close', 'aria-label': t('Close')
		});
		closeBtn.textContent = '×';
		head.appendChild(h); head.appendChild(closeBtn);
		var body = el('div', { class: 'svc-dialog__body' });
		if (typeof cfg.body === 'string') body.innerHTML = cfg.body;
		else if (cfg.body) body.appendChild(cfg.body);
		var foot = el('div', { class: 'svc-dialog__actions' });
		var cancel = el('button', { type: 'button', class: 'svc-btn svc-btn--secondary', text: cfg.cancelLabel || t('Cancel') });
		var submit = cfg.hideSubmit ? null : el('button', {
			type: 'submit',
			class: 'svc-btn ' + (cfg.danger ? 'svc-btn--danger' : 'svc-btn--primary'),
			text: cfg.submitLabel || t('Save')
		});
		foot.appendChild(cancel);
		if (submit) foot.appendChild(submit);
		form.appendChild(head); form.appendChild(body); form.appendChild(foot);
		dlg.appendChild(form);
		document.body.appendChild(dlg);

		var api = { dialog: dlg, body: body, close: function (v) { closeDialog(dlg, v); }, markClean: function () { dirty = false; } };
		var guard = busyGuard(submit);
		var submitLabel = submit ? submit.textContent : '';

		// Dirty-close guard: Escape / cancel with unsaved edits asks first.
		// noDirtyGuard opts out entirely (re-auth prompts: nothing to lose).
		var noDirtyGuard = !!cfg.noDirtyGuard;
		var dirty = false;
		form.addEventListener('input', function () { if (!noDirtyGuard) dirty = true; });
		function requestClose(ev) {
			if (ev && ev.preventDefault) ev.preventDefault();
			if (dirty && !noDirtyGuard) {
				// Native window.confirm is banned — stack a real svc-dialog
				// on top; only an explicit Discard closes the dirty form.
				confirmDialog(
					t('Discard changes?'),
					t('You have unsaved changes in this dialog.'),
					{ confirmLabel: t('Discard') }
				).then(function (ok) {
					if (ok) { dirty = false; closeDialog(dlg); }
				});
				return;
			}
			dirty = false;
			closeDialog(dlg);
		}
		closeBtn.addEventListener('click', requestClose);
		cancel.addEventListener('click', requestClose);
		dlg.addEventListener('cancel', requestClose); // Escape intercepted
		// NC's notifications app preventDefault()s the global Escape keydown,
		// which suppresses the native `cancel` event — handle Escape manually.
		dlg.addEventListener('keydown', function (ev) {
			if (ev.key === 'Escape') { ev.preventDefault(); ev.stopPropagation(); requestClose(ev); }
		});

		// Forgiving inline validation: a control is only flagged after the
		// user has touched it — untouched forms stay quiet until submit.
		form.addEventListener('focusout', function (ev) {
			var c = ev.target;
			if (!c || !c.willValidate || c.disabled || !c.validity) return;
			if (c.validity.valid) { clearFieldError(c); return; }
			markFieldError(c, c.validationMessage || t('Invalid value.'));
		});
		form.addEventListener('change', function (ev) {
			var c = ev.target;
			if (c && c.validity && c.validity.valid) clearFieldError(c);
		});
		dlg.addEventListener('close', function () { closeDialog(dlg); });
		dlg._restoreFocus = document.activeElement;

		form.addEventListener('submit', function (ev) {
			ev.preventDefault();
			if (!submit) return; // hideSubmit: implicit Enter submission is a no-op
			// novalidate + method="dialog" suppress native checks — run them
			// manually and reveal invalid controls hidden in closed disclosures.
			var invalid = form.querySelector(':invalid');
			if (invalid) {
				var det = invalid.closest('details.svc-details');
				if (det) det.open = true;
				form.reportValidity();
				return;
			}
			if (cfg.onSubmit) {
				if (!guard.tryStart()) return;
				submit.textContent = t('Saving…');
				Promise.resolve(cfg.onSubmit(new FormData(form), api, form))
					.then(function (keep) {
						submit.textContent = submitLabel;
						guard.end();
						if (keep !== false) { dirty = false; closeDialog(dlg); }
					})
					.catch(function (e) {
						submit.textContent = submitLabel;
						guard.end();
						handleError(e && e.payload ? Object.assign(e, e.payload.fields ? { fields: e.payload.fields } : {}) : e);
					});
			} else {
				dirty = false;
				closeDialog(dlg);
			}
		});

		openDialogs.push(dlg);
		dlg.showModal();
		var first = body.querySelector('input,select,textarea,button') || submit || cancel;
		first.focus();
		if (cfg.onOpen) cfg.onOpen(api);
		return api;
	}

	/**
	 * confirmDialog(title, message, { confirmLabel, danger }) → Promise<bool>
	 */
	function confirmDialog(title, message, opts) {
		opts = opts || {};
		return new Promise(function (resolve) {
			var resolved = false;
			openDialog({
				title: title,
				body: el('p', { class: 'svc-dialog__text', text: message }),
				submitLabel: opts.confirmLabel || t('Confirm'),
				cancelLabel: t('Cancel'),
				danger: opts.danger !== false,
				onSubmit: function () { resolved = true; resolve(true); }
			}).dialog.addEventListener('close', function () {
				if (!resolved) resolve(false);
			});
		});
	}

	/**
	 * inputDialog(title, label, { submitLabel, placeholder, required })
	 *   → Promise<string|null> — the trimmed value, or null on cancel.
	 */
	function inputDialog(title, label, opts) {
		opts = opts || {};
		var input = el('input', {
			class: 'svc-input', type: 'text', name: 'value', maxlength: '200',
			id: 'svc-input-dlg-v',
			placeholder: opts.placeholder || '', autocomplete: 'off'
		});
		if (opts.required !== false) input.required = true;
		return new Promise(function (resolve) {
			var resolved = false;
			openDialog({
				title: title,
				body: el('div', { class: 'svc-field' }, [
					el('label', { class: 'svc-label', text: label, 'for': 'svc-input-dlg-v' }),
					input
				]),
				submitLabel: opts.submitLabel || t('Save'),
				cancelLabel: t('Cancel'),
				danger: false,
				onSubmit: function (fd) {
					var v = String(fd.get('value') || '').trim();
					if (v === '') return false;
					resolved = true;
					resolve(v);
				}
			}).dialog.addEventListener('close', function () {
				if (!resolved) resolve(null);
			});
		});
	}

	/* ---------- page actions ---------- */

	/**
	 * Mount action buttons into the shared page-header actions slot.
	 * defs: [{ id, label, icon?, primary?, danger?, href? (renders <a>), onClick }]
	 */
	function pageActions(defs) {
		var host = document.getElementById('svc-page-actions');
		if (!host) return;
		host.innerHTML = '';
		(defs || []).forEach(function (d) {
			var cls = 'svc-btn ' + (d.danger ? 'svc-btn--danger' : (d.primary ? 'svc-btn--primary' : 'svc-btn--secondary'));
			var node = d.href
				? el('a', { class: cls, href: d.href })
				: el('button', { type: 'button', class: cls, id: d.id || '' });
			if (d.iconHtml) node.innerHTML = d.iconHtml;
			node.appendChild(document.createTextNode(d.label));
			if (d.disabled) { node.setAttribute('disabled', 'disabled'); node.setAttribute('aria-disabled', 'true'); }
			if (!d.href && d.onClick && !d.disabled) node.addEventListener('click', d.onClick);
			host.appendChild(node);
		});
	}

	/* ---------- filter panel (design-system §3.6b recipe A) ---------- */

	/**
	 * Wire a canonical filter panel:
	 *   initFilterPanel({
	 *     form,            // the svc-filter-panel__form
	 *     summary,         // optional region for active-filter chips
	 *     onApply(params), // URLSearchParams → reload list
	 *     deepLink: true   // mirror state into location.search (default true)
	 *   })
	 * Read initial values from location.search so filter links deep-link.
	 */
	function initFilterPanel(cfg) {
		var form = cfg.form;
		// The summary region conventionally lives next to the form inside the
		// filter panel — look there too, not only inside the form itself.
		var summary = cfg.summary || form.querySelector('[data-filter-summary]')
			|| (form.closest('.' + 'svc' + '-filter-panel')
				&& form.closest('.' + 'svc' + '-filter-panel').querySelector('[data-filter-summary]'));
		var deepLink = cfg.deepLink !== false;

		function readParams() {
			var params = new URLSearchParams();
			new FormData(form).forEach(function (v, k) {
				var s = String(v).trim();
				if (s !== '') params.set(k, s);
			});
			return params;
		}

		function applyToControls(params) {
			params.forEach(function (v, k) {
				var c = form.elements.namedItem(k);
				if (c && 'value' in c) c.value = v;
			});
		}

		function labelFor(name, value) {
			var c = form.elements.namedItem(name);
			var label = name;
			var group = c && c.closest('.' + 'svc' + '-filter-field');
			var lbl = group && group.querySelector('.' + 'svc' + '-filter-field__label, label');
			if (lbl) label = lbl.textContent.trim();
			if (c && c.tagName === 'SELECT') {
				var opt = c.querySelector('option[value="' + CSS.escape(value) + '"]');
				if (opt) value = opt.textContent.trim();
			} else if (c && c.type === 'hidden') {
				/* Combobox-backed filter field (initPicker single): the named
				   control is the hidden id carrier — the human label is what
				   the sibling search input displays. */
				var combo = group && group.querySelector('input[role="combobox"]');
				if (combo && combo.value) value = combo.value;
			}
			return label + ': ' + value;
		}

		function renderSummary(params) {
			if (!summary) return;
			summary.innerHTML = '';
			var active = [];
			params.forEach(function (v, k) { active.push([k, v]); });
			summary.hidden = active.length === 0;
			if (!active.length) return;
			summary.appendChild(el('span', {
				class: 'svc-filter-summary__label',
				text: t('Active filters') + ':'
			}));
			active.forEach(function (kv) {
				var chip = el('button', {
					type: 'button', class: 'svc-chip svc-chip--filter',
					'aria-label': t('Remove filter') + ' ' + labelFor(kv[0], kv[1]),
					text: labelFor(kv[0], kv[1]) + ' ×'
				});
				chip.addEventListener('click', function () {
					var c = form.elements.namedItem(kv[0]);
					if (c && 'value' in c) c.value = '';
					// combo-backed field: clear the visible label input too
					// and tell the picker its committed value is gone.
					var g = c && c.closest('.' + 'svc' + '-filter-field');
					var combo = g && g.querySelector('input[role="combobox"]');
					if (combo) { combo.value = ''; combo.dispatchEvent(new Event('svc-combo-clear')); }
					apply();
				});
				summary.appendChild(chip);
			});
			var clearAll = el('button', {
				type: 'button', class: 'svc-btn svc-btn--ghost svc-btn--small',
				text: t('Clear all')
			});
			clearAll.addEventListener('click', reset);
			summary.appendChild(clearAll);
		}

		function syncUrl(params) {
			if (!deepLink) return;
			var qs = params.toString();
			var url = location.pathname + (qs ? '?' + qs : '');
			window.history.replaceState(null, '', url);
		}

		function apply() {
			var params = readParams();
			renderSummary(params);
			syncUrl(params);
			cfg.onApply(params);
		}

		function reset() {
			form.reset();
			apply();
		}


		form.addEventListener('submit', function (ev) { ev.preventDefault(); apply(); });
		var clearBtn = form.querySelector('[data-filter-clear]');
		if (clearBtn) clearBtn.addEventListener('click', reset);

		// Live filtering (§3.6b progressive enhancement): selects/checkboxes
		// apply immediately, text inputs on a short debounce — Apply stays as
		// the explicit commit for keyboard/AT users and no-JS semantics.
		var liveApply = debounce(apply, 350);
		form.addEventListener('input', function (ev) {
			var tg = ev.target;
			if (!tg || !tg.tagName) return;
			if (tg.tagName === 'SELECT' || tg.type === 'checkbox' || tg.type === 'radio') { apply(); return; }
			liveApply();
		});
		form.addEventListener('change', function (ev) {
			var tg = ev.target;
			if (tg && (tg.tagName === 'SELECT' || tg.type === 'checkbox' || tg.type === 'radio')) return;
			apply();
		});

		// Deep-link: seed controls from ?k=v before first load.
		applyToControls(new URLSearchParams(location.search));
		apply();
		return { apply: apply, reset: reset, params: readParams };
	}

	/* ---------- sortable table headers (DS §3.20) ----------
	 * initTableSort({
	 *   table,               // <table> with a thead row
	 *   columns: {1:'client'},       // td index → sort key (only sortable cols)
	 *   types:   {received:'date'},  // 'text' (default) | 'num' | 'date'
	 *   mode: 'client',            // 'client' reorders rows in place;
	 *                              // 'remote' only reports — the host refetches
	 *                              // and re-renders with the new order
	 *   initial: {key:'received', dir:'desc'},
	 *   onSort(key, dir)           // remote: host refires the fetch;
	 *                              // client: optional notify
	 * })
	 * Chrome: <button> inside <th>, aria-sort on the th (the announced state),
	 * a redundant ↑/↓/↕ glyph — never colour alone. Click on the active column
	 * flips direction; click on a new column starts ascending. Rows sort inside
	 * their own tbody; tr carrying a [colspan] cell (group bands, empty states)
	 * never moves. Cell value = td[data-sort-value] | td text. */
	function initTableSort(cfg) {
		var table = cfg && cfg.table;
		if (!table || !table.tHead) return { sort: null, dir: 'asc' };
		var cols = cfg.columns || {};
		var types = cfg.types || {};
		var mode = cfg.mode || 'client';
		var cur = { key: cfg.initial && cfg.initial.key || null,
			dir: (cfg.initial && cfg.initial.dir) === 'desc' ? 'desc' : 'asc' };
		var thByKey = {};
		Array.prototype.forEach.call(table.tHead.rows[0].cells, function (th, i) {
			var key = cols[i];
			if (!key) return;
			thByKey[key] = th;
			var label = th.textContent.trim();
			var btn = el('button', { type: 'button', class: 'svc-sort' });
			while (th.firstChild) btn.appendChild(th.firstChild); // keep sr-only spans
			var arrow = el('span', { class: 'svc-sort__dir', 'aria-hidden': 'true' });
			btn.appendChild(arrow);
			th.appendChild(btn);
			th.__sortKey = key;
			th.__sortBtn = btn;
			th.__sortArrow = arrow;
			th.__sortLabel = label;
			btn.addEventListener('click', function () { activate(key); });
		});
		function cellVal(tr, key) {
			var idx = -1;
			Object.keys(cols).forEach(function (i) { if (cols[i] === key) idx = +i; });
			var tds = tr.querySelectorAll('td');
			var td = tds[idx];
			if (!td) return '';
			var raw = td.getAttribute('data-sort-value') || td.textContent.trim();
			if (types[key] === 'num') return parseFloat(raw.replace(/[^0-9.\-]/g, '')) || 0;
			if (types[key] === 'date') { var ms = Date.parse(raw); return isNaN(ms) ? 0 : ms; }
			return raw;
		}
		function paint() {
			Object.keys(thByKey).forEach(function (key) {
				var th = thByKey[key], active = cur.key === key;
				th.setAttribute('aria-sort', active ? (cur.dir === 'desc' ? 'descending' : 'ascending') : 'none');
				th.__sortArrow.textContent = !active ? '↕' : (cur.dir === 'desc' ? '↓' : '↑');
				th.__sortBtn.setAttribute('aria-label', th.__sortLabel + ' — ' + (!active
					? t('Not sorted — activate to sort')
					: (cur.dir === 'desc' ? t('Sorted descending — activate to reverse') : t('Sorted ascending — activate to reverse'))));
			});
		}
		function reorder() {
			Array.prototype.forEach.call(table.tBodies, function (tb) {
				var rows = Array.prototype.slice.call(tb.children).filter(function (tr) {
					return tr.tagName === 'TR' && !tr.querySelector('[colspan]');
				});
				rows.sort(function (a, b) {
					var va = cellVal(a, cur.key), vb = cellVal(b, cur.key);
					var c = (typeof va === 'number' && typeof vb === 'number')
						? va - vb : String(va).localeCompare(String(vb), undefined, { numeric: true });
					return cur.dir === 'desc' ? -c : c;
				});
				rows.forEach(function (tr) { tb.appendChild(tr); });
			});
		}
		function activate(key) {
			cur = { key: key, dir: (cur.key === key && cur.dir === 'asc') ? 'desc' : 'asc' };
			paint();
			if (mode === 'client') reorder();
			if (cfg.onSort) cfg.onSort(cur.key, cur.dir);
		}
		paint();
		if (mode === 'client' && cur.key) reorder();
		return { get sort() { return cur.key; }, get dir() { return cur.dir; },
			setSort: function (key, dir) { if (thByKey[key]) { cur = { key: key, dir: dir === 'desc' ? 'desc' : 'asc' }; paint(); if (mode === 'client') reorder(); } } };
	}


	function applyAccessibilityPreferences() {
		var prefs = (boot && boot.preferences) || {};
		var root = document.documentElement;
		if (!root || !root.classList) return;
		root.classList.toggle('svc-large-text', prefs.accessibility_large_text === '1');
		root.classList.toggle('svc-reduced-motion', prefs.accessibility_reduced_motion === '1');
	}
	applyAccessibilityPreferences();

	/* ---------- field errors ---------- */
	if (window.CheckFieldErrors) {
		CheckFieldErrors.install({ prefix: 'svc' });
	}
	if (window.CheckFocusPreservation) {
		CheckFocusPreservation.install({ prefix: 'svc' });
	}

	window.SVC = {
		boot: boot,
		role: role,
		t: t,
		// tf: sprintf-substituting translate (farm gate convention — keeps
		// placeholder-style call sites distinct from raw OC.L10N.translate).
		tf: t,
		n: n,
		esc: esc,
		el: el,
		api: api,
		download: download,
		saveBlob: saveBlob,
		appBase: appBase,
		fmtDate: fmtDate,
		fmtDateTime: fmtDateTime,
		todayYmd: todayYmd,
		badge: badge,
		debounce: debounce,
		toast: toast,
		handleError: handleError,
		initPicker: initPicker,
		busyGuard: busyGuard,
		openDialog: openDialog,
		confirmDialog: confirmDialog,
		inputDialog: inputDialog,
		pageActions: pageActions,
		initFilterPanel: initFilterPanel,
		initTableSort: initTableSort,
		applyAccessibilityPreferences: applyAccessibilityPreferences,
		markFieldError: markFieldError,
		clearFieldError: clearFieldError
	};
})();
