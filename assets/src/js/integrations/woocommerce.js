/**
 * Plausible Analytics
 *
 * WooCommerce integration JS.
 */
const {fetch: originalFetch} = window;

window.fetch = (...args) => {
	let [resource, config] = args;

	if (config === undefined || config.body === undefined) {
		return originalFetch(resource, config);
	}

	let data;

	try {
		data = JSON.parse(config.body);
	} catch (e) {
		return originalFetch(resource, config);
	}

	if (data === null || typeof data !== 'object' || !Array.isArray(data.requests)) {
		return originalFetch(resource, config);
	}

	// Only same-origin requests (i.e. the WooCommerce Store API) get the current page's URL.
	try {
		// Reads .url instead of using instanceof, so Request objects from other frames are recognised too.
		let url = new URL(resource !== null && typeof resource === 'object' && typeof resource.url === 'string' ? resource.url : String(resource), document.baseURI);

		if (url.origin !== window.location.origin) {
			return originalFetch(resource, config);
		}
	} catch (e) {
		return originalFetch(resource, config);
	}

	data.requests.forEach(function (request) {
		if (!request || typeof request.path !== 'string' || !request.path.includes('cart/add-item') || typeof request.body !== 'object' || request.body === null) {
			return;
		}

		request.body._wp_http_referer = window.location.href;
	});

	config.body = JSON.stringify(data);

	return originalFetch(resource, config);
};
