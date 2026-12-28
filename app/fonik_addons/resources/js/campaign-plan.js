const campaignForm = document.getElementById('fonik-campaign-form');
const campaignFields = campaignForm.elements;
const campaignQueue = campaignFields.namedItem('queue_number');
const campaignResponders = campaignFields.namedItem('responding_operators');
const campaignEnd = campaignFields.namedItem('end_time');
const campaignNumbers = campaignFields.namedItem('numbers');
const persianInteger = new Intl.NumberFormat('fa-IR');

function validateCampaignNumbers() {
	const digits = '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩';
	const numbers = campaignNumbers.value
		.replace(/[۰-۹٠-٩]/g, (digit) => String(digits.indexOf(digit) % 10))
		.split(/[\s,،.]+/u)
		.filter(Boolean);
	campaignNumbers.setCustomValidity(campaignNumbers.value !== '' &&
		(numbers.length === 0 || numbers.some((number) => !/^09[0-9]{9}$/.test(number)))
		? 'هر شماره مقصد باید ۱۱ رقمی باشد و با ۰۹ شروع شود.'
		: '');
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
campaignNumbers.addEventListener('input', validateCampaignNumbers);
window.addEventListener('pageshow', validateCampaignNumbers);
validateCampaignNumbers();
updateCampaignCapacity();
