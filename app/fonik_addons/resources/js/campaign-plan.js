const campaignForm = document.getElementById('fonik-campaign-form');
const campaignFields = campaignForm.elements;
const campaignQueue = campaignFields.namedItem('queue_number');
const campaignResponders = campaignFields.namedItem('responding_operators');
const campaignEnd = campaignFields.namedItem('end_time');
const campaignNumbers = campaignFields.namedItem('numbers');
const persianInteger = new Intl.NumberFormat('fa-IR');

function setupCampaignNumbers() {
	const digits = '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩';
	const separators = /[\s,،.]+/u;
	const editor = campaignNumbers.closest('.campaign-number-editor');
	const tags = editor.querySelector('.campaign-number-tags');
	const toolbar = editor.querySelector('.campaign-number-toolbar');
	const add = editor.querySelector('[data-add-numbers]');
	const error = editor.querySelector('.campaign-number-error');
	const submitted = document.createElement('input');
	submitted.type = 'hidden';
	submitted.name = campaignNumbers.name;
	campaignNumbers.removeAttribute('name');
	campaignNumbers.required = false;
	campaignNumbers.after(submitted);
	toolbar.hidden = false;

	function syncNumbers() {
		tags.hidden = tags.children.length === 0;
		submitted.value = Array.from(tags.children, (tag) => tag.dataset.number).join('\n');
		add.disabled = campaignNumbers.value.trim() === '';
	}

	function addNumber(number) {
		const tag = document.createElement('li');
		tag.dataset.number = number;
		const label = document.createElement('bdi');
		label.textContent = number.replace(/[0-9]/g, (digit) => digits[Number(digit)]);
		const remove = document.createElement('button');
		remove.type = 'button';
		remove.textContent = '×';
		remove.setAttribute('aria-label', 'حذف شماره ' + label.textContent);
		remove.addEventListener('click', () => {
			const next = tag.nextElementSibling || tag.previousElementSibling;
			tag.remove();
			syncNumbers();
			(next?.querySelector('button') || campaignNumbers).focus();
		});
		tag.append(label, remove);
		tags.append(tag);
	}

	function commitNumbers(includeLast) {
		const parts = campaignNumbers.value.split(separators);
		const draft = includeLast ? '' : parts.pop();
		const rejected = [];
		for (const part of parts.filter(Boolean)) {
			const number = part.replace(/[۰-۹٠-٩]/g, (digit) => String(digits.indexOf(digit) % 10));
			if (/^09[0-9]{9}$/.test(number)) {
				addNumber(number);
			} else {
				rejected.push(part);
			}
		}
		campaignNumbers.value = [...rejected, draft].filter(Boolean).join(' ');
		error.textContent = rejected.length ? 'هر شماره مقصد باید ۱۱ رقمی باشد و با ۰۹ شروع شود.' : '';
		error.hidden = !error.textContent;
		campaignNumbers.setAttribute('aria-invalid', String(!error.hidden));
		syncNumbers();
		return rejected.length === 0;
	}

	campaignNumbers.addEventListener('input', (event) => {
		if (!event.isComposing && (event.inputType === 'insertFromPaste' || /[\s,،.]$/u.test(campaignNumbers.value))) {
			commitNumbers(event.inputType === 'insertFromPaste');
		} else {
			syncNumbers();
		}
	});
	campaignNumbers.addEventListener('keydown', (event) => {
		if (!event.isComposing && event.key === 'Enter') {
			event.preventDefault();
			commitNumbers(true);
		}
	});
	add.addEventListener('click', () => {
		commitNumbers(true);
		campaignNumbers.focus();
	});
	campaignForm.addEventListener('submit', (event) => {
		const valid = commitNumbers(true);
		if (!valid || !submitted.value) {
			event.preventDefault();
			if (valid) {
				error.textContent = 'حداقل یک شماره مقصد وارد کنید.';
				error.hidden = false;
				campaignNumbers.setAttribute('aria-invalid', 'true');
			}
			campaignNumbers.focus();
		}
	});
	commitNumbers(true);
}

function updateCampaignCapacity() {
	const operators = Number(campaignQueue.selectedOptions[0]?.dataset.operators ?? 0);
	const responders = campaignResponders.valueAsNumber;
	const concurrency = campaignFields.namedItem('concurrency').valueAsNumber;
	const interval = campaignFields.namedItem('interval').valueAsNumber;
	const startTime = campaignFields.namedItem('start_datetime').value.split('T')[1];
	const seconds = (value) => value.split(':').reduce((total, part) => total * 60 + Number(part), 0);
	const windowSeconds = startTime && campaignEnd.value
		? seconds(campaignEnd.value + ':00') - seconds(startTime.length === 5 ? startTime + ':00' : startTime)
		: NaN;
	document.getElementById('campaign-operators').textContent = campaignQueue.value ? persianInteger.format(operators) : '—';
	campaignResponders.max = operators || '';
	campaignEnd.setCustomValidity(windowSeconds <= 0 ? 'ساعت پایان باید بعد از ساعت شروع و در همان روز باشد.' : '');
	const capacity = windowSeconds > 0 && interval > 0 && responders > 0 && responders <= operators && concurrency > 0
		? Math.floor(windowSeconds / interval) * Math.min(responders, concurrency)
		: NaN;
	document.getElementById('campaign-capacity').textContent = Number.isFinite(capacity) ? persianInteger.format(capacity) : '—';
}

campaignQueue.addEventListener('change', () => {
	campaignResponders.value = campaignQueue.selectedOptions[0]?.dataset.operators || '';
	updateCampaignCapacity();
});
campaignForm.addEventListener('input', updateCampaignCapacity);
setupCampaignNumbers();
updateCampaignCapacity();
