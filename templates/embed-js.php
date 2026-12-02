<?php
declare(strict_types=1);
/** SurveyCheck embed loader — sites include this file as embed.js.
 *  Contract (§10.10): iframe + height/state postMessage. Origin custody
 *  is enforced server-side via frame-ancestors + declared domains. */
?>
(function () {
	'use strict';
	var script = document.currentScript;
	var src = script && script.getAttribute('data-src');
	if (!src) { return; }
	var frame = document.createElement('iframe');
	frame.src = src + (src.indexOf('?') === -1 ? '?' : '&') + 'embed=1';
	frame.setAttribute('title', script.getAttribute('data-title') || 'Survey');
	frame.setAttribute('loading', 'lazy');
	var variant = script.getAttribute('data-variant') === 'tab' ? 'tab' : 'inline';
	var overlay = null;
	if (variant === 'tab') {
		// Floating feedback tab (US-077): fixed side tab opens an overlay,
		// the survey runs inside, closed state never navigates away.
		frame.style.cssText = 'width:100%;height:100%;border:0;display:block;';
		overlay = document.createElement('div');
		overlay.setAttribute('role', 'dialog');
		overlay.setAttribute('aria-modal', 'true');
		overlay.setAttribute('aria-label', frame.getAttribute('title'));
		overlay.style.cssText = 'position:fixed;inset:0;z-index:99999;display:none;' +
			'align-items:center;justify-content:center;' +
			'background:color-mix(in srgb, CanvasText 45%, transparent);';
		var sheet = document.createElement('div');
		sheet.style.cssText = 'background:Canvas;color:CanvasText;width:min(44rem,94vw);max-height:90vh;' +
			'border-radius:12px;overflow:auto;display:flex;flex-direction:column;';
		var close = document.createElement('button');
		close.type = 'button';
		close.textContent = '×';
		close.setAttribute('aria-label', script.getAttribute('data-close-label') || 'Close');
		close.style.cssText = 'align-self:flex-end;min-width:44px;min-height:44px;' +
			'font-size:24px;line-height:1;background:none;border:0;cursor:pointer;';
		sheet.appendChild(close);
		sheet.appendChild(frame);
		frame.style.flex = '1';
		frame.style.minHeight = '320px';
		overlay.appendChild(sheet);
		document.body.appendChild(overlay);
		var tab = document.createElement('button');
		tab.type = 'button';
		tab.textContent = script.getAttribute('data-label') || 'Feedback';
		var left = script.getAttribute('data-side') === 'left';
		tab.style.cssText = 'position:fixed;z-index:99998;top:50%;' +
			(left ? 'left:0;' : 'right:0;') +
			'writing-mode:vertical-rl;padding:16px 10px;min-height:44px;' +
			'border:0;cursor:pointer;font:inherit;color:ButtonText;' +
			'background:ButtonFace;' +
			(left
				? 'transform:translateY(-50%) rotate(180deg);border-radius:0 8px 8px 0;'
				: 'transform:translateY(-50%);border-radius:8px 0 0 8px;');
		function closeOverlay() {
			overlay.style.display = 'none';
			tab.focus();
		}
		close.addEventListener('click', closeOverlay);
		overlay.addEventListener('click', function (ev) {
			if (ev.target === overlay) { closeOverlay(); }
		});
		document.addEventListener('keydown', function (ev) {
			if (ev.key === 'Escape' && overlay.style.display !== 'none') { closeOverlay(); }
		});
		overlay.addEventListener('keydown', function (ev) {
			if (ev.key !== 'Tab') { return; }
			var focusables = [close];
			var first = focusables[0];
			var last = focusables[focusables.length - 1];
			if (ev.shiftKey && document.activeElement === first) {
				ev.preventDefault();
				last.focus();
			} else if (!ev.shiftKey && document.activeElement === last) {
				// Let focus enter the iframe once, then return to close on the next cycle.
				if (ev.target === last) {
					ev.preventDefault();
					frame.focus();
				}
			}
		});
		tab.addEventListener('click', function () {
			overlay.style.display = 'flex';
			close.focus();
		});
		script.parentNode.insertBefore(tab, script.nextSibling);
	} else {
		frame.style.cssText = 'width:100%;border:0;min-height:200px;display:block;';
		frame.setAttribute('scrolling', 'no');
		script.parentNode.insertBefore(frame, script.nextSibling);
	}
	window.addEventListener('message', function (ev) {
		if (!ev.data || typeof ev.data.svc !== 'string') { return; }
		// Origin custody: only accept messages from the survey origin.
		try {
			var surveyOrigin = new URL(src).origin;
			if (ev.origin !== surveyOrigin) { return; }
		} catch (e) { return; }
		if (ev.data.svc === 'svc-height' && typeof ev.data.height === 'number' && variant === 'inline') {
			frame.style.height = Math.max(200, Math.min(ev.data.height, 20000)) + 'px';
		}
		if (ev.data.svc === 'svc-submitted') {
			if (variant === 'tab') { overlay.style.display = 'none'; }
			frame.dispatchEvent(new CustomEvent('svc-submitted', { bubbles: true }));
		}
	});
})();
