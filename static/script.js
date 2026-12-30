'use strict';

// Check the AI settings without reloading the page. Without this script the button submits the form.
document.addEventListener('click', async function (ev) {
	const button = ev.target.closest('button[name="stt_action"][value="check"]');
	if (!button || !window.fetch) {
		return;
	}
	ev.preventDefault();
	const form = button.form;
	const results = form.querySelectorAll('.stt-check');
	const show = function (text) {
		results.forEach(function (result) { result.textContent = ''; });
		const line = document.createElement('p');
		line.textContent = text;
		results[0].append(line);
	};
	const data = new FormData(form);
	data.set('stt_action', 'check');
	data.set('ajax', '1');
	button.disabled = true;
	show(button.dataset.wait);
	try {
		const response = await fetch(form.action, { method: 'POST', body: data, credentials: 'same-origin' });
		const page = new DOMParser().parseFromString(await response.text(), 'text/html');
		const answers = page.querySelectorAll('.stt-check');
		if (!response.ok || answers.length !== results.length) {
			throw new Error('Unexpected answer');
		}
		results.forEach(function (result, i) { result.replaceChildren(...answers[i].childNodes); });
	} catch (e) {
		show(button.dataset.error);
	} finally {
		button.disabled = false;
	}
});
