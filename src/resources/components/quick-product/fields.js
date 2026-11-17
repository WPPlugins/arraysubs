import React from "react";
import { __ } from "@wordpress/i18n";
import { BillingModePreview, ScheduleChoicePreview } from "./ProductChoicePreviews";

const required = { required: true, message: __("This field is required.", "arraysubs") };
const positiveAmount = { validator: (_, value) => Number.isFinite(Number(value)) && Number(value) > 0
  ? Promise.resolve() : Promise.reject(new Error(__("Enter an amount greater than zero.", "arraysubs"))) };
const calendarDate = (annual = false) => ({ validator: (_, value) => {
  if (!value) return Promise.resolve();
  const match = String(value).match(annual ? /^(\d{2})-(\d{2})$/ : /^(\d{4})-(\d{2})-(\d{2})$/);
  const [year, month, day] = match ? (annual ? [2024, ...match.slice(1)] : match.slice(1)).map(Number) : [];
  const leap = year % 4 === 0 && (year % 100 !== 0 || year % 400 === 0);
  const days = [31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
  return match && year >= 1 && month >= 1 && month <= 12 && day >= 1 && day <= days[month - 1]
    ? Promise.resolve() : Promise.reject(new Error(__("Enter a valid calendar date in the shown format.", "arraysubs")));
} });
const field = (name, label, kind = "Text", extra = {}) => ({
  name, label, field: kind, "aria-label": label, ...extra,
});
const choice = (name, label, data, extra = {}) => field(name, label, "Select", {
  data, searchable: false, ...extra,
  rules: [required, { validator: (_, value) => Object.prototype.hasOwnProperty.call(data, value)
    ? Promise.resolve() : Promise.reject(new Error(__("Choose an available option.", "arraysubs"))) }, ...(extra.rules || [])],
});
const check = (name, label, extra = {}) => field(name, label, "Checkbox", extra);
const number = (name, label, min = 0, max, extra = {}) => field(name, label, "Number", {
  min, max, step: 1, ...extra,
  rules: [{ validator: (_, value) => {
    if (value === "" || value === undefined || value === null) return Promise.resolve();
    const n = Number(value);
    return Number.isFinite(n) && n >= min && (max === undefined || n <= max) && (extra.step === "any" || Number.isInteger(n))
      ? Promise.resolve() : Promise.reject(new Error(__("Enter a valid number within the allowed range.", "arraysubs")));
  } }, ...(extra.rules || [])],
});
const periods = { day: __("Day", "arraysubs"), week: __("Week", "arraysubs"), month: __("Month", "arraysubs"), year: __("Year", "arraysubs") };

export const STEP_LABELS = {
  type: __("Product type", "arraysubs"), details: __("Product details", "arraysubs"),
  "variable-guide": __("Set up your variable subscription", "arraysubs"),
  billing: __("Recurring billing", "arraysubs"), trial: __("Trial & signup", "arraysubs"),
  membership: __("Fixed Membership", "arraysubs"), shipping: __("Subscription Shipping", "arraysubs"), other: __("Other settings", "arraysubs"), review: __("Review & create", "arraysubs"),
};

export function getFields(step, values, options, type) {
  const caps = options.capabilities || {};
  const currency = options.currency_symbol || window.arraySubs?.env?.currencySymbol || "";
  const currencySide = String(window.arraySubs?.env?.currencyPosition || "left").startsWith("right") ? "suffix" : "prefix";
  const money = (name, label, extra = {}) => number(name, label, 0, undefined, {
    [currencySide]: currency, ...extra, step: "any",
  });
  const simple = type === "simple";
  const lifetime = values._subscription_period === "lifetime";
  const container = type === "box" || type === "bundle";
  const fields = [];
  if (step === "details") {
    fields.push(field("title", __("Product title", "arraysubs"), "Text", { rules: [required, { whitespace: true, message: __("Enter a product title.", "arraysubs") }], maxLength: 200 }),
      field("description", __("Description", "arraysubs"), "TextArea", { rows: 4 }));
    if (!container) fields.push(
      money("regular_price", __("Price", "arraysubs"), { rules: [required, positiveAmount] }),
      money("sale_price", __("Sale price", "arraysubs"), { help: __("Optional. Must be greater than zero and less than the regular price.", "arraysubs"), rules: [{ validator: (_, v) => v === "" || v === undefined || v === null || (Number.isFinite(Number(v)) && Number(v) > 0 && Number(v) < Number(values.regular_price)) ? Promise.resolve() : Promise.reject(new Error(__("Sale price must be greater than zero and lower than the regular price.", "arraysubs"))) }] }),
    );
  }
  if (step === "billing" && simple) {
    const mode = values._arraysubs_subscription_mode;
    const locked = !caps.flexible_subscription;
    fields.push(field("_arraysubs_subscription_mode", __("Subscription type", "arraysubs"), "GridSelect", {
      "aria-label": undefined,
      cols: 3,
      data: Object.entries(subscriptionModes).map(([value, label]) => ({
        value, label: <>{label}{value !== "fixed" && !caps.flexible_subscription && <> <span className="arraysubs-renewal-price-pro-badge">{__("Pro", "arraysubs")}</span></>}</>,
        preview: <BillingModePreview mode={value} />,
        description: modeDescriptions[value],
        disabled: value !== "fixed" && locked,
      })),
      help: lifetime ? __("Lifetime deals do not renew. Choosing a flexible type switches this plan to recurring billing.", "arraysubs")
        : undefined,
    }));
    if (caps.flexible_subscription && mode === "full_flexible") fields.push(field("_arraysubs_flexible_periods", __("Available billing periods", "arraysubs"), "Checkbox", {
      "aria-label": undefined, orientation: "horizontal",
      data: Object.entries(periods).map(([value, label]) => ({ value, label })),
      rules: [{ type: "array", min: 1, required: true, message: __("Choose at least one available billing period.", "arraysubs") }],
      help: __("Customers pick one of these periods at purchase. The billing interval is fixed at 1.", "arraysubs"),
    }));
    const fullFlexible = values._arraysubs_subscription_mode === "full_flexible";
    if (!fullFlexible) fields.push(choice("_subscription_period", __("Billing period", "arraysubs"), { ...periods, ...(mode === "fixed" ? { lifetime: __("Lifetime deal", "arraysubs") } : {}) }, { rules: [required] }));
    if (!lifetime) {
      if (!fullFlexible) fields.push(number("_subscription_interval", __("Billing interval", "arraysubs"), 1, 12, { rules: [required], help: __("Charge every this many periods.", "arraysubs") }));
      if (!values._arraysubs_fixed_end_date_enabled) fields.push(number("_subscription_length", mode === "fixed" ? __("Subscription length", "arraysubs") : __("Maximum length", "arraysubs"), 0, 365, { rules: [required], help: mode === "fixed" ? __("Number of billing cycles. Use 0 for no expiry.", "arraysubs") : __("Customers choose up to this many billing cycles. Use 0 for no configured maximum (up to 365 cycles per purchase).", "arraysubs") }));
      const showRenewalPriceProBadge = !(caps.pro_plugin_active && caps.license_active);
      fields.push(check("_enable_renewal_price", __("Use a different renewal price", "arraysubs"), {
        disabled: !caps.different_renewal_price,
        checkboxLabel: <>{__("Use a different renewal price", "arraysubs")}{showRenewalPriceProBadge && <> <span className="arraysubs-renewal-price-pro-badge">{__("Pro", "arraysubs")}</span></>}</>,
      }));
      if (caps.different_renewal_price && values._enable_renewal_price) fields.push(money("_renewal_price", __("Renewal price", "arraysubs"), { rules: [required, positiveAmount] }), number("_renewal_price_after", __("Apply renewal price after", "arraysubs"), 1, 100000, { rules: [required], help: __("Number of billing periods before the new price applies.", "arraysubs") }));
    }
  }
  if (step === "trial" && simple) {
    if (!lifetime) fields.push(number("_trial_length", __("Trial length", "arraysubs"), 0, 100000, { rules: [required], help: caps.renewal_sync ? __("Use 0 for no trial. Enabling a trial turns off this product’s custom renewal sync.", "arraysubs") : __("Use 0 for no trial.", "arraysubs") }), choice("_trial_period", __("Trial period", "arraysubs"), periods));
    fields.push(money("_signup_fee", __("Signup fee", "arraysubs"), { help: __("Optional one-time fee, charged even when a trial is offered.", "arraysubs") }));
  }
  if (step === "shipping" && simple) {
    fields.push(check("virtual", __("Virtual product — no shipping required", "arraysubs")));
    if (!values.virtual) {
      fields.push(choice("_arraysubs_shipping_type", __("Shipping type", "arraysubs"), {
        recurring: __("Recurring — charge shipping on every renewal", "arraysubs"),
        "one-time": __("One-time — charge shipping on the first order only", "arraysubs"),
      }, {
        disabled: !caps.shipping, field: "GridSelect", cols: 2,
        data: [
          { value: "recurring", label: __("Recurring — charge shipping on every renewal", "arraysubs"), preview: <ScheduleChoicePreview recurring shipping /> },
          { value: "one-time", label: __("One-time — charge shipping on the first order only", "arraysubs"), preview: <ScheduleChoicePreview shipping /> },
        ],
      }),
      money("_arraysubs_initial_shipping_override", __("Initial shipping override", "arraysubs"), {
        disabled: !caps.shipping, help: __("Leave empty or use 0 for WooCommerce shipping calculation.", "arraysubs"),
      }));
      if (values._arraysubs_shipping_type === "recurring") fields.push(money("_arraysubs_renewal_shipping_override", __("Renewal shipping override", "arraysubs"), {
        disabled: !caps.shipping, help: __("Leave empty or use 0 for the same amount as initial shipping.", "arraysubs"),
      }));
    }
  }
  if (step === "membership" && simple && !lifetime) {
    const fixed = values._arraysubs_subscription_mode === "fixed";
    fields.push(check("_arraysubs_fixed_end_date_enabled", __("Use fixed end date", "arraysubs"), {
      disabled: !caps.fixed_period_membership || !fixed,
      help: fixed
        ? __("End this subscription on a fixed calendar date instead of counting billing cycles.", "arraysubs")
        : __("Fixed Membership is available with the Fixed subscription type. Flexible plans end after the number of billing cycles chosen by the customer.", "arraysubs"),
    }));
    if (caps.fixed_period_membership && fixed && values._arraysubs_fixed_end_date_enabled) {
      fields.push(choice("_arraysubs_fixed_end_date_type", __("End date type", "arraysubs"), {
        recurring_annual: __("Recurring annual cutoff (month + day each year)", "arraysubs"),
        absolute: __("Absolute date (specific calendar date)", "arraysubs"),
      }, {
        field: "GridSelect", cols: 2,
        data: [
          { value: "recurring_annual", label: __("Recurring annual cutoff (month + day each year)", "arraysubs"), preview: <ScheduleChoicePreview recurring /> },
          { value: "absolute", label: __("Absolute date (specific calendar date)", "arraysubs"), preview: <ScheduleChoicePreview /> },
        ],
      }));
      if (values._arraysubs_fixed_end_date_type === "recurring_annual") {
        fields.push(choice("annualMonth", __("Annual cutoff month", "arraysubs"), months, { rules: [required] }),
          choice("annualDay", __("Annual cutoff day", "arraysubs"), Object.fromEntries(Array.from({ length: daysInMonth(values.annualMonth) }, (_, i) => [String(i + 1), String(i + 1)])), {
            rules: [required], help: __("The subscription ends on this month and day every year.", "arraysubs"),
          }));
      } else {
        fields.push(field("_arraysubs_fixed_end_date", __("Membership end date", "arraysubs"), "Date", {
          rules: [required, calendarDate()], help: __("The subscription ends on this exact date.", "arraysubs"),
        }));
      }
      fields.push(field("_arraysubs_enrollment_window_start", __("Enrollment opens", "arraysubs"), "Date", {
        rules: [calendarDate()], help: __("Optional. Leave enrollment dates empty to allow purchases anytime.", "arraysubs"),
      }), field("_arraysubs_enrollment_window_end", __("Enrollment closes", "arraysubs"), "Date", {
        min: values._arraysubs_enrollment_window_start || undefined,
        rules: [calendarDate(), { validator: (_, value) => !value || !values._arraysubs_enrollment_window_start || value >= values._arraysubs_enrollment_window_start
          ? Promise.resolve() : Promise.reject(new Error(__("Enrollment must close on or after its opening date.", "arraysubs"))) }],
      }), choice("_arraysubs_fixed_end_renewal", __("At period end", "arraysubs"), {
        expire: __("Expire — customer must repurchase", "arraysubs"),
        renew: __("Renew — automatically start the next period", "arraysubs"),
      }));
    }
  }
  if (step === "other") {
    if (type !== "store_credit") fields.push(check("virtual", __("Virtual product — no shipping required", "arraysubs")));
    if (type === "store_credit") {
      fields.push(choice("_arraysubs_credit_amount_type", __("Credit amount", "arraysubs"), { fixed: __("Fixed amount", "arraysubs"), custom: __("Customer chooses amount", "arraysubs") }));
      if (values._arraysubs_credit_amount_type !== "custom") fields.push(money("_arraysubs_credit_amount", __("Store credit value", "arraysubs"), { rules: [required, positiveAmount] }));
      fields.push(number("_arraysubs_bonus_percentage", __("Bonus credit (%)", "arraysubs"), 0, 100, { step: "any", rules: [required] }));
    }
  }
  return fields;
}

export const initialValues = {
  title: "", description: "", regular_price: "", sale_price: "", virtual: false, annualMonth: "1", annualDay: "1",
  _subscription_period: "month", _subscription_interval: 1, _subscription_length: 0,
  _trial_length: 0, _trial_period: "day", _signup_fee: "", _enable_renewal_price: false,
  _renewal_price: "", _renewal_price_after: 1, _arraysubs_subscription_mode: "fixed", _arraysubs_flexible_periods: ["month"],
  _arraysubs_initial_shipping_override: "", _arraysubs_renewal_shipping_override: "",
  _arraysubs_enrollment_window_start: "", _arraysubs_enrollment_window_end: "",
  _arraysubs_shipping_type: "recurring", _arraysubs_fixed_end_date_enabled: false,
  _arraysubs_fixed_end_date_type: "recurring_annual", _arraysubs_fixed_end_date: "01-01", _arraysubs_fixed_end_renewal: "expire",
  _arraysubs_credit_amount_type: "fixed", _arraysubs_credit_amount: "", _arraysubs_bonus_percentage: 0,
};

export const initialSync = { enabled: false, seg1_end: 0, seg2_end: 0, seg1_active: true, seg2_active: true, seg3_active: true };

export const subscriptionModes = {
  fixed: __("Fixed", "arraysubs"), flexible_length: __("Flexible Length", "arraysubs"), full_flexible: __("Full Flexible", "arraysubs"),
};
const modeDescriptions = {
  fixed: __("Customers subscribe to the exact schedule configured below.", "arraysubs"),
  flexible_length: __("Customers choose how many billing cycles they want, up to the maximum length below.", "arraysubs"),
  full_flexible: __("Customers choose the billing period and the number of billing cycles. The billing interval is fixed at 1.", "arraysubs"),
};
const months = Object.fromEntries([
  __("January", "arraysubs"), __("February", "arraysubs"), __("March", "arraysubs"), __("April", "arraysubs"),
  __("May", "arraysubs"), __("June", "arraysubs"), __("July", "arraysubs"), __("August", "arraysubs"),
  __("September", "arraysubs"), __("October", "arraysubs"), __("November", "arraysubs"), __("December", "arraysubs"),
].map((label, i) => [String(i + 1), label]));
export const daysInMonth = (month) => [31, 29, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31][Number(month) - 1] || 31;
