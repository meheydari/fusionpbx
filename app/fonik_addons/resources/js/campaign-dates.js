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
	const endInput = document.querySelector('#fonik-campaign-form input[name="end_time"]');
	if (startInput) {
		const dayFormat = new Intl.DateTimeFormat('en-CA', {
			calendar: 'persian', timeZone: 'UTC', year: 'numeric', month: '2-digit', day: '2-digit',
		});
		const dayParts = (date) => Object.fromEntries(dayFormat.formatToParts(date).map(({ type, value }) => [type, value]));
		const dayMs = 86400000;
		const monthFormat = new Intl.DateTimeFormat('fa-IR', { calendar: 'persian', timeZone: 'UTC', month: 'long', year: 'numeric' });
		const dayLabels = new Intl.NumberFormat('fa-IR');
		const persianDigits = (value) => value.replace(/[0-9]/g, (digit) => '۰۱۲۳۴۵۶۷۸۹'[digit]);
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
			input.value = persianDigits(year + '/' + month + '/' + day + ' ' + time);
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
		const dialog = document.createElement('dialog');
		dialog.className = 'campaign-picker';
		dialog.dir = 'rtl';
		if (typeof dialog.showModal === 'function') {
			const title = document.createElement('h2');
			title.id = 'campaign-picker-title';
			dialog.setAttribute('aria-labelledby', title.id);
			const button = (label, action) => {
				const control = document.createElement('button');
				control.type = 'button';
				control.className = 'btn btn-default';
				control.textContent = label;
				control.addEventListener('click', action);
				return control;
			};
			const calendar = document.createElement('section');
			const navigation = document.createElement('div');
			navigation.className = 'campaign-picker-navigation';
			const month = document.createElement('strong');
			month.setAttribute('aria-live', 'polite');
			const grid = document.createElement('div');
			grid.className = 'campaign-picker-grid';
			let monthStart;
			let selectedDay;
			let activeField;
			let previousTime;

			function renderCalendar(day) {
				const info = dayParts(new Date(day));
				monthStart = day - (Number(info.day) - 1) * dayMs;
				month.textContent = monthFormat.format(day);
				grid.replaceChildren();
				for (const weekday of ['ش', 'ی', 'د', 'س', 'چ', 'پ', 'ج']) {
					const label = document.createElement('span');
					label.textContent = weekday;
					grid.append(label);
				}
				const offset = (new Date(monthStart).getUTCDay() + 1) % 7;
				for (let i = 0; i < offset; i++) grid.append(document.createElement('span'));
				for (let date = monthStart; dayParts(new Date(date)).month === info.month; date += dayMs) {
					const dayButton = button(dayLabels.format(dayParts(new Date(date)).day), () => {
						selectedDay = date;
						grid.querySelector('[aria-pressed="true"]')?.setAttribute('aria-pressed', 'false');
						dayButton.setAttribute('aria-pressed', 'true');
					});
					dayButton.setAttribute('aria-pressed', String(date === selectedDay));
					grid.append(dayButton);
				}
			}

			const navigate = (label, name, date) => {
				const control = button(label, () => renderCalendar(date()));
				control.setAttribute('aria-label', name);
				return control;
			};
			navigation.append(
				navigate('‹', 'ماه قبل', () => monthStart - dayMs),
				month,
				navigate('›', 'ماه بعد', () => {
					let day = monthStart + 28 * dayMs;
					while (dayParts(new Date(day)).day !== '01') day += dayMs;
					return day;
				})
			);
			calendar.append(navigation, grid);
			const time = document.createElement('div');
			time.className = 'campaign-picker-time';
			const timeSelect = (label, count) => {
				const group = document.createElement('label');
				const select = document.createElement('select');
				select.className = 'formfld';
				for (let digit = 0; digit < count; digit++) {
					const value = String(digit).padStart(2, '0');
					select.add(new Option(persianDigits(value), value));
				}
				group.append(label, select);
				time.append(group);
				return select;
			};
			const hours = timeSelect('ساعت', 24);
			const minutes = timeSelect('دقیقه', 60);
			const actions = document.createElement('div');
			actions.className = 'campaign-picker-actions';
			actions.append(button('انصراف', () => dialog.close()), button('انتخاب', () => {
				const value = hours.value + ':' + minutes.value;
				if (activeField === input) {
					const { year, month, day } = dayParts(new Date(selectedDay));
					const seconds = value === previousTime.slice(0, 5) ? previousTime.slice(5) : '';
					input.value = persianDigits(year + '/' + month + '/' + day + ' ' + value + seconds);
				} else {
					endInput.value = value;
				}
				activeField.dispatchEvent(new Event('input', { bubbles: true }));
				dialog.close();
			}));
			dialog.append(title, calendar, time, actions);
			document.body.append(dialog);

			function openPicker(field) {
				if (dialog.open) return;
				activeField = field;
				const isStart = field === input;
				const [date, startTime] = startInput.value.split('T');
				const today = new Date().toLocaleDateString('sv-SE', { timeZone: 'Asia/Tehran', calendar: 'gregory' });
				selectedDay = Date.parse((date || today) + 'T12:00:00Z');
				previousTime = (isStart ? startTime : endInput.value) || '';
				hours.value = previousTime.slice(0, 2) || '00';
				minutes.value = previousTime.slice(3, 5) || '00';
				title.textContent = isStart ? 'زمان شروع (تهران)' : 'ساعت پایان کار (تهران)';
				calendar.hidden = !isStart;
				if (isStart) renderCalendar(selectedDay);
				dialog.showModal();
			}

			for (const field of [input, endInput]) {
				field.setAttribute('aria-haspopup', 'dialog');
				field.addEventListener('click', (event) => {
					event.preventDefault();
					openPicker(field);
				});
				field.addEventListener('keydown', (event) => {
					if (event.key === 'Enter' || (event.altKey && event.key === 'ArrowDown')) {
						event.preventDefault();
						openPicker(field);
					}
				});
			}
			endInput.classList.add('campaign-time-picker-field');
		}
	}
}
