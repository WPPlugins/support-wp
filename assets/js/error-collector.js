/**
 * Maintenance & Support Utilities - JavaScript error collector.
 *
 * Printed inline at the top of <head> (see SUPPORT_WP_ERRORS::print_js_collector()),
 * so it is in place before any other script runs. Sends uncaught errors and
 * unhandled promise rejections of this website's own scripts to the
 * support-wp REST endpoint, where they are grouped per error.
 *
 * The minified error-collector.min.js is what gets printed. After changing
 * this file, regenerate it with:
 * npx terser@5.36.0 assets/js/error-collector.js --compress --mangle --ecma 5 -o assets/js/error-collector.min.js
 */
(function() {
	'use strict';

	var config = window.supportWpErrors;
	if(!config || !config.endpoint || !window.JSON) { return; }

	var MAX_PER_PAGE = 10;
	var MAX_STACK = 8000;
	var sent = 0;
	var seen = {};

	function isOwnUrl(url) {
		if(!url) { return false; }
		if(/^(chrome|moz|safari|safari-web|ms-browser)-extension:/i.test(url)) { return false; }

		try {
			return new URL(url, location.href).host === location.host;
		} catch(e) {
			return false;
		}
	}

	// once per error and browser session
	function alreadySent(key) {
		if(seen[key]) { return true; }
		seen[key] = true;

		try {
			var stored = JSON.parse(sessionStorage.getItem('supportWpErrors') || '[]');
			if(stored.indexOf(key) !== -1) { return true; }

			stored.push(key);
			sessionStorage.setItem('supportWpErrors', JSON.stringify(stored.slice(-50)));
		} catch(e) {
			// sessionStorage blocked (private mode, iframe): per page only
		}

		return false;
	}

	function send(type, message, filename, lineno, colno, stack) {
		if(sent >= MAX_PER_PAGE) { return; }

		message = String(message || '');
		if(message === '' || /^Script error\.?$/i.test(message)) { return; }

		stack = String(stack || '');

		// only errors that come from the website's own scripts: the file the
		// error was thrown in or, if not given, any frame of the stack
		var own = filename ? isOwnUrl(filename) : false;
		if(!own) {
			var urls = stack.match(/(?:https?|file):\/\/[^\s)]+/g) || [];
			for(var i = 0; i < urls.length; i++) {
				if(isOwnUrl(urls[i])) { own = true; break; }
			}
		}
		if(!own) { return; }

		var key = message.slice(0, 200) + '|' + (filename || '') + '|' + (lineno || 0) + '|' + (colno || 0);
		if(alreadySent(key)) { return; }

		sent++;

		var payload = JSON.stringify({
			type: String(type || 'Error').slice(0, 40),
			message: message.slice(0, 1000),
			filename: String(filename || '').slice(0, 500),
			lineno: lineno || 0,
			colno: colno || 0,
			stack: stack.slice(0, MAX_STACK),
			page: location.pathname,
			context: config.context === 'admin' ? 'admin' : 'frontend'
		});

		try {
			// text/plain: a "simple" request without CORS preflight
			var blob = new Blob([payload], { type: 'text/plain' });
			if(navigator.sendBeacon && navigator.sendBeacon(config.endpoint, blob)) { return; }
		} catch(e) {}

		try {
			fetch(config.endpoint, { method: 'POST', body: payload, keepalive: true, credentials: 'omit', headers: { 'Content-Type': 'text/plain' } });
		} catch(e) {}
	}

	window.addEventListener('error', function(event) {
		// failed resource loads (img, script src) also fire 'error', without a message
		if(!event || !event.message) { return; }

		var error = event.error;
		send(error && error.name, event.message, event.filename, event.lineno, event.colno, error && error.stack);
	});

	window.addEventListener('unhandledrejection', function(event) {
		var reason = event ? event.reason : null;
		if(reason instanceof Error) {
			var file = '';
			var match = String(reason.stack || '').match(/((?:https?|file):\/\/[^\s)]+?):\d+:\d+/);
			if(match) { file = match[1]; }

			send(reason.name, 'Unhandled rejection: ' + reason.message, file, 0, 0, reason.stack);
		} else if(reason !== undefined && reason !== null) {
			var text;
			try { text = typeof reason === 'string' ? reason : JSON.stringify(reason); } catch(e) { text = String(reason); }

			// no stack: assumed to come from this page
			send('UnhandledRejection', 'Unhandled rejection: ' + String(text).slice(0, 500), location.href, 0, 0, '');
		}
	});
})();
