import { __, _n, sprintf } from "@wordpress/i18n";

export const BILLING_PERIODS = [
	{ value: "day", label: __("Day", "arraysubs") },
	{ value: "week", label: __("Week", "arraysubs") },
	{ value: "month", label: __("Month", "arraysubs") },
	{ value: "year", label: __("Year", "arraysubs") },
];

export const SUBSCRIPTION_MODES = {
	fixed: __("Fixed", "arraysubs"),
	flexible_length: __("Flexible Length", "arraysubs"),
	full_flexible: __("Full Flexible", "arraysubs"),
};

export const MODE_DESCRIPTIONS = {
	fixed: __("Customers subscribe to the exact schedule configured below.", "arraysubs"),
	flexible_length: __("Customers choose how many billing cycles they want, up to the maximum length below.", "arraysubs"),
	full_flexible: __("Customers choose the billing period and the number of billing cycles. The billing interval is fixed at 1.", "arraysubs"),
};

export const normalizeSchedule = (raw, maxInterval = 12, flexibleAvailable = true) => {
	const source = raw && typeof raw === "object" ? raw : {};
	const validPeriods = BILLING_PERIODS.map(({ value }) => value);
	const mode = flexibleAvailable && Object.prototype.hasOwnProperty.call(SUBSCRIPTION_MODES, source.mode) ? source.mode : "fixed";
	let period = validPeriods.includes(source.period) ? source.period : "month";
	const flexiblePeriods = validPeriods.filter((value) =>
		Array.isArray(source.flexible_periods) && source.flexible_periods.includes(value)
	);
	if (!flexiblePeriods.length) flexiblePeriods.push(period);
	if (mode === "full_flexible" && !flexiblePeriods.includes(period)) period = flexiblePeriods[0];
	return {
		mode,
		flexible_periods: flexiblePeriods,
		period,
		interval: mode === "full_flexible" ? 1 : Math.min(maxInterval, Math.max(1, parseInt(source.interval, 10) || 1)),
		length: Math.min(365, Math.max(0, parseInt(source.length, 10) || 0)),
		keep_signup_fees: !!source.keep_signup_fees,
	};
};

/** Every product lookup must use the same schedule, including customer choices. */
export const scheduleScope = (schedule) => JSON.stringify({
	period: schedule.period,
	interval: schedule.interval,
	mode: schedule.mode || "fixed",
	flexible_periods: schedule.flexible_periods || [schedule.period],
});

export const setScheduleQuery = (url, schedule) => {
	url.searchParams.set("period", schedule.period);
	url.searchParams.set("interval", schedule.interval);
	url.searchParams.set("mode", schedule.mode || "fixed");
	url.searchParams.set("flexible_periods", (schedule.flexible_periods || [schedule.period]).join(","));
};

export const scheduleLabel = (schedule) => {
	const label = (value, count = 1) => ({
		day: _n("day", "days", count, "arraysubs"),
		week: _n("week", "weeks", count, "arraysubs"),
		month: _n("month", "months", count, "arraysubs"),
		year: _n("year", "years", count, "arraysubs"),
	}[value] || value);
	if (schedule.mode === "full_flexible") {
		return sprintf(
			/* translators: %s: allowed billing periods, separated by a slash. */
			__("every %s (customer's choice)", "arraysubs"),
			(schedule.flexible_periods || [schedule.period]).map((period) => label(period)).join(" / ")
		);
	}
	return Number(schedule.interval) === 1
		? sprintf(/* translators: %s: billing period. */ __("every %s", "arraysubs"), label(schedule.period))
		: sprintf(/* translators: 1: interval, 2: billing period with the correct plural form. */ __("every %1$d %2$s", "arraysubs"), Number(schedule.interval), label(schedule.period, Number(schedule.interval)));
};

export const scheduleLengthLabel = (schedule) => {
	if (schedule.mode && schedule.mode !== "fixed") {
		return schedule.length > 0
			? sprintf(/* translators: %d: maximum billing cycle count. */ _n("customer chooses up to %d cycle", "customer chooses up to %d cycles", Number(schedule.length), "arraysubs"), schedule.length)
			: __("customer chooses the length", "arraysubs");
	}
	// A schedule that runs until cancelled has no length to show.
	return schedule.length > 0
		? sprintf(/* translators: %d: billing cycle count. */ _n("%d cycle", "%d cycles", Number(schedule.length), "arraysubs"), schedule.length)
		: "";
};
