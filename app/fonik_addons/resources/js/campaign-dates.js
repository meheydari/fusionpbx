{
	const options = {
		calendar: 'persian',
		timeZone: 'Asia/Tehran',
		year: 'numeric',
		month: '2-digit',
		day: '2-digit',
		hour: '2-digit',
		minute: '2-digit',
		hourCycle: 'h23',
	};
	const minuteFormat = new Intl.DateTimeFormat('fa-IR', options);
	const secondFormat = new Intl.DateTimeFormat('fa-IR', { ...options, second: '2-digit' });

	for (const element of document.querySelectorAll('time[data-campaign-date]')) {
		const date = new Date(element.dateTime);
		if (!Number.isNaN(date.getTime())) {
			const formatter = element.hasAttribute('data-seconds') ? secondFormat : minuteFormat;
			const parts = Object.fromEntries(formatter.formatToParts(date).map(({ type, value }) => [type, value]));
			element.textContent = parts.year + '/' + parts.month + '/' + parts.day + ' '
				+ parts.hour + ':' + parts.minute + (parts.second ? ':' + parts.second : '');
		}
	}

	const startInput = document.querySelector('#fonik-campaign-form input[name="start_datetime"]');
	if (startInput) {
		const dayFormat = new Intl.DateTimeFormat('en-CA', {
			calendar: 'persian', timeZone: 'UTC', year: 'numeric', month: '2-digit', day: '2-digit',
		});
		const dayParts = (date) => Object.fromEntries(dayFormat.formatToParts(date).map(({ type, value }) => [type, value]));
		const dayNumber = ({ year, month, day }) => Number(year) * 10000 + Number(month) * 100 + Number(day);
		const input = document.createElement('input');
		input.type = 'text';
		input.className = 'formfld';
		input.dir = 'ltr';
		input.required = true;
		input.placeholder = '۱۴۰۵/۱۰/۰۷ ۱۰:۰۰';
		input.setAttribute('aria-label', 'تاریخ شمسی و ساعت شروع به وقت تهران');
		if (startInput.value) {
			const [date, time] = startInput.value.split('T');
			const { year, month, day } = dayParts(new Date(date + 'T12:00:00Z'));
			input.value = year + '/' + month + '/' + day + ' ' + time;
		}
		startInput.type = 'hidden';
		startInput.before(input);

		input.addEventListener('input', (event) => {
			if (event.isComposing) return;
			const digits = '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩';
			const match = input.value.trim().replace(/[۰-۹٠-٩]/g, (digit) => digits.indexOf(digit) % 10)
				.match(/^([1-9][0-9]{3})[/-]([0-9]{1,2})[/-]([0-9]{1,2})\s+([01][0-9]|2[0-3]):([0-5][0-9])(?::([0-5][0-9]))?$/);
			startInput.value = '';
			if (match) {
				const [, year, month, day, hour, minute, second = '00'] = match;
				const target = dayNumber({ year, month, day });
				const dayMs = 86400000;
				let low = Date.UTC(Number(year) + 621, 0, 1) / dayMs;
				let high = Date.UTC(Number(year) + 622, 11, 31) / dayMs;
				while (low <= high) {
					const mid = Math.floor((low + high) / 2);
					const date = new Date(mid * dayMs);
					const current = dayNumber(dayParts(date));
					if (current === target) {
						startInput.value = date.toISOString().split('T')[0] + 'T' + hour + ':' + minute + ':' + second;
						break;
					}
					if (current < target) low = mid + 1;
					else high = mid - 1;
				}
			}
			input.setCustomValidity(!startInput.value && input.value ? 'تاریخ شمسی و ساعت را مثل نمونه وارد کنید.' : '');
		});
	}
}
