document.addEventListener('DOMContentLoaded', function () {
	var config = plausible_analytics_dashboard_widget;
	var select = document.getElementById('plausible-analytics-widget-period');
	var stats = document.getElementById('plausible-analytics-widget-stats');
	var latest = 0;

	if (!select || !stats) {
		return;
	}

	function showError() {
		var message = document.createElement('p');

		message.textContent = config.error;
		stats.replaceChildren(message);
	}

	function load() {
		var request = ++latest;
		var form = new FormData();

		form.append('action', config.action);
		form.append('_nonce', config.nonce);
		form.append('period', select.value);

		stats.setAttribute('aria-busy', 'true');
		// The numbers on screen belong to the previous period until the response is in.
		if (request > 1) {
			stats.style.opacity = '0.4';
		}

		fetch(ajaxurl, {method: 'POST', body: form})
			.then(function (response) {
				return response.json();
			})
			.catch(function () {
				return {success: false};
			})
			.then(function (response) {
				// Another period was selected in the meantime.
				if (request !== latest) {
					return;
				}

				if (response.success) {
					stats.innerHTML = response.data;
				} else {
					showError();
				}

				stats.removeAttribute('aria-busy');
				stats.style.opacity = '';
			});
	}

	select.addEventListener('change', load);

	load();
});
