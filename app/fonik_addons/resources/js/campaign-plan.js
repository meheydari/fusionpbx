const campaignForm = document.getElementById('fonik-campaign-form');
const campaignFields = campaignForm.elements;
const campaignQueue = campaignFields.namedItem('queue_number');
const campaignResponders = campaignFields.namedItem('responding_operators');
const campaignRespondersError = document.getElementById('campaign-responders-error');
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
	const importButton = editor.querySelector('[data-import-numbers]');
	const fileInput = editor.querySelector('[data-numbers-file]');
	const error = editor.querySelector('.campaign-number-error');
	const addedNumbers = new Set();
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
		addedNumbers.add(number);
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
			addedNumbers.delete(number);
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
		let skippedDuplicate = false;
		for (const part of parts.filter(Boolean)) {
			const number = part.replace(/[۰-۹٠-٩]/g, (digit) => String(digits.indexOf(digit) % 10));
			if (addedNumbers.has(number)) {
				skippedDuplicate = true;
			} else if (/^09[0-9]{9}$/.test(number)) {
				addNumber(number);
			} else {
				rejected.push(part);
			}
		}
		campaignNumbers.value = [...rejected, draft].filter(Boolean).join(' ');
		error.textContent = rejected.length ? 'هر شماره مقصد باید ۱۱ رقمی باشد و با ۰۹ شروع شود.'
			: skippedDuplicate ? 'شمارهٔ تکراری اضافه نشد.' : '';
		error.hidden = !error.textContent;
		campaignNumbers.setAttribute('aria-invalid', String(rejected.length > 0));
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
	importButton.addEventListener('click', () => fileInput.click());
	fileInput.addEventListener('change', async () => {
		const file = fileInput.files[0];
		if (!file) return;
		const request = new FormData(campaignForm);
		request.set('action', 'import_numbers');
		request.delete(submitted.name);
		request.set('numbers_file', file);
		importButton.disabled = true;
		try {
			const response = await fetch(window.location.href, { method: 'POST', body: request });
			const result = await response.json();
			if (!response.ok) {
				error.textContent = result.error || 'خواندن فایل انجام نشد.';
			} else {
				let duplicates = result.duplicates;
				let added = 0;
				for (const number of result.numbers) {
					if (addedNumbers.has(number)) {
						duplicates++;
					} else {
						addNumber(number);
						added++;
					}
				}
				error.textContent = [
					persianInteger.format(added) + ' شماره اضافه شد.',
					result.invalid ? persianInteger.format(result.invalid) + ' ورودی نامعتبر.' : '',
					duplicates ? persianInteger.format(duplicates) + ' شمارهٔ تکراری.' : '',
				].filter(Boolean).join(' ');
				syncNumbers();
			}
		} catch {
			error.textContent = 'خواندن فایل انجام نشد.';
		} finally {
			error.hidden = false;
			importButton.disabled = false;
			fileInput.value = '';
		}
	});
	campaignForm.addEventListener('submit', (event) => {
		if (importButton.disabled) {
			event.preventDefault();
			return;
		}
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
	const maxDuration = campaignFields.namedItem('max_duration').valueAsNumber;
	const startTime = campaignFields.namedItem('start_datetime').value.split('T')[1];
	const seconds = (value) => value.split(':').reduce((total, part) => total * 60 + Number(part), 0);
	const windowSeconds = startTime && campaignEnd.value
		? seconds(campaignEnd.value + ':00') - seconds(startTime.length === 5 ? startTime + ':00' : startTime)
		: NaN;
	document.getElementById('campaign-operators').textContent = campaignQueue.value ? persianInteger.format(operators) : '—';
	campaignResponders.max = campaignQueue.value ? operators : '';
	const tooManyResponders = Boolean(campaignQueue.value) && responders > operators;
	const respondersError = tooManyResponders
		? 'تعداد اپراتورهای پاسخگو نمی‌تواند بیشتر از ' + persianInteger.format(operators) + ' باشد.'
		: '';
	campaignResponders.setCustomValidity(respondersError);
	campaignResponders.setAttribute('aria-invalid', String(tooManyResponders));
	campaignRespondersError.textContent = respondersError;
	campaignRespondersError.hidden = !respondersError;
	campaignEnd.setCustomValidity(windowSeconds <= 0 ? 'ساعت پایان باید بعد از ساعت شروع و در همان روز باشد.' : '');
	const capacity = windowSeconds > 0 && interval > 0 && maxDuration > 0 && operators > 0 && concurrency > 0
		? Math.floor(windowSeconds / (interval + maxDuration)) * Math.min(operators, concurrency)
		: NaN;
	document.getElementById('campaign-capacity').textContent = Number.isFinite(capacity) ? persianInteger.format(capacity) : '—';
}

function updateCampaignQueue() {
	if (!campaignResponders.value) {
		const operators = Number(campaignQueue.selectedOptions[0]?.dataset.operators ?? 0);
		campaignResponders.value = operators || '';
	}
	updateCampaignCapacity();
}
campaignQueue.addEventListener('change', updateCampaignQueue);
campaignForm.addEventListener('input', updateCampaignCapacity);
setupCampaignNumbers();
updateCampaignQueue();
