import React from "react";
import { __, sprintf } from "@wordpress/i18n";
import { RefreshCw, SquarePen } from "lucide-react";
import { formatMoney } from "@libs/money";
import { getFields, STEP_LABELS, subscriptionModes } from "./fields";
import { STEP_ICONS } from "./ProductStepLayout";

const displayValue = (field, value) => {
  if (value === "" || value == null) return __("Not set", "arraysubs");
  // Amount fields (the only ones with a currency affix) print like the store's
  // prices: position, decimals and separators.
  if (field.prefix || field.suffix) {
    return Number.isFinite(Number(value))
      ? formatMoney(value)
      : `${field.prefix || ""}${value}${field.suffix || ""}`;
  }
  if (typeof value === "boolean")
    return value ? __("Yes", "arraysubs") : __("No", "arraysubs");
  const labels =
    (field.name === "_arraysubs_subscription_mode"
      ? subscriptionModes
      : null) ||
    (Array.isArray(field.data)
      ? Object.fromEntries(field.data.map(({ value, label }) => [value, label]))
      : field.data || {});
  if (Array.isArray(value)) return value.map((v) => labels[v] || v).join(", ");
  return labels[value] || String(value);
};

export default function ProductReview({
  values,
  options,
  type,
  steps,
  sync,
  goToStep,
}) {
  const sectionHeader = (step) => {
    const Icon = STEP_ICONS[step] || RefreshCw;
    return (
      <h3>
        <span>
          <Icon size={20} aria-hidden="true" />
          {STEP_LABELS[step]}
        </span>
        <button
          type="button"
          className="button-link"
          onClick={() => goToStep(step)}
          aria-label={sprintf(
            /* translators: %s: product creation step name. */
            __("Edit %s", "arraysubs"),
            STEP_LABELS[step],
          )}
        >
          <SquarePen size={16} aria-hidden="true" />
          {__("Edit", "arraysubs")}
        </button>
      </h3>
    );
  };
  return (
    <div className="arraysubs-quick-product__review">
      {steps
        .filter((step) => !["type", "review"].includes(step))
        .map((step) => {
          const fields = getFields(step, values, options, type);
          if (!fields.length) return null;
          const items = fields.map((field) => ({
            key: field.name,
            label: field.label,
            value: displayValue(field, values[field.name]),
            wide: field.name === "description",
          }));
          if (step === "billing" && type === "simple") {
            items.push({
              key: "renewal_sync",
              label: __("Renewal sync", "arraysubs"),
              value:
                values._subscription_period === "lifetime"
                  ? __("Lifetime products do not renew.", "arraysubs")
                  : sync.enabled
                  ? __("Custom renewal segment plan enabled.", "arraysubs")
                  : __("Use store-wide renewal settings.", "arraysubs"),
              wide: true,
            });
            if (sync.enabled) {
              items.push(
                ...[
                  ["seg1_end", __("First boundary (day)", "arraysubs")],
                  ["seg2_end", __("Second boundary (day)", "arraysubs")],
                  ["seg1_active", __("Full amount segment", "arraysubs")],
                  ["seg2_active", __("Prorated amount segment", "arraysubs")],
                  [
                    "seg3_active",
                    __("Next billing cycle segment", "arraysubs"),
                  ],
                ].map(([key, label]) => ({
                  key,
                  label,
                  value: displayValue({}, sync[key]),
                })),
              );
            }
          }
          return (
            <section key={step}>
              {sectionHeader(step)}
              <dl>
                {items.map((item) => (
                  <div
                    key={item.key}
                    className={`arraysubs-quick-product__review-item${
                      item.wide
                        ? " arraysubs-quick-product__review-item--wide"
                        : ""
                    }`}
                  >
                    <dt>{item.label}</dt>
                    <dd>{item.value}</dd>
                  </div>
                ))}
              </dl>
            </section>
          );
        })}
    </div>
  );
}
