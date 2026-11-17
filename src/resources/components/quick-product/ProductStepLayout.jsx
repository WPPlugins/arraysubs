import React from "react";
import { __ } from "@wordpress/i18n";
import {
  CalendarDays,
  CreditCard,
  FileText,
  Gift,
  GitBranch,
  LayoutGrid,
  ListChecks,
  Settings2,
  Truck,
} from "lucide-react";
import FormBuilder from "@libs/form-builder";
import { STEP_LABELS } from "./fields";

export const STEP_ICONS = {
  type: LayoutGrid,
  details: FileText,
  billing: CreditCard,
  trial: Gift,
  membership: CalendarDays,
  shipping: Truck,
  other: Settings2,
  "variable-guide": GitBranch,
  review: ListChecks,
};

const descriptions = {
  type: __("Choose the kind of product you want to offer.", "arraysubs"),
  details: __(
    "Give your product a name, describe what is included, and set its price.",
    "arraysubs",
  ),
  billing: __(
    "Choose who sets the schedule and how often customers pay.",
    "arraysubs",
  ),
  trial: __("Set the trial period and any one-time signup fee.", "arraysubs"),
  membership: __(
    "Set a shared end date and choose when customers can enroll.",
    "arraysubs",
  ),
  shipping: __(
    "Choose how deliveries are charged for physical products.",
    "arraysubs",
  ),
  other: __("Finish the settings for this product.", "arraysubs"),
  "variable-guide": __(
    "Follow these steps in the WooCommerce product editor.",
    "arraysubs",
  ),
  review: __(
    "Review your product details before publishing it to your shop.",
    "arraysubs",
  ),
};

export function ProductStepHeader({ step, container }) {
  const Icon = STEP_ICONS[step] || FileText;
  return (
    <div className="arraysubs-quick-product__step-header">
      <span className="arraysubs-quick-product__step-icon" aria-hidden="true">
        <Icon size={25} strokeWidth={1.8} />
      </span>
      <div>
        <h2 tabIndex={-1}>{STEP_LABELS[step]}</h2>
        <p>
          {container && step === "details"
            ? __(
                "Name your product and describe what customers will receive.",
                "arraysubs",
              )
            : descriptions[step]}
        </p>
      </div>
    </div>
  );
}

const groups = {
  details: [
    {
      id: "description",
      plain: true,
      fields: ["title", "description"],
      columns: 1,
    },
    { id: "price", fields: ["regular_price", "sale_price"] },
  ],
  billing: [
    {
      id: "mode",
      plain: true,
      fields: ["_arraysubs_subscription_mode", "_arraysubs_flexible_periods"],
      columns: 1,
    },
    {
      id: "schedule",
      fields: [
        "_subscription_period",
        "_subscription_interval",
        "_subscription_length",
      ],
      columns: 3,
    },
    { id: "renewal-toggle", fields: ["_enable_renewal_price"], columns: 1 },
    { id: "renewal-price", fields: ["_renewal_price", "_renewal_price_after"] },
  ],
  trial: [
    {
      id: "trial",
      fields: ["_trial_length", "_trial_period", "_signup_fee"],
      columns: 3,
    },
  ],
  membership: [
    {
      id: "membership-toggle",
      fields: ["_arraysubs_fixed_end_date_enabled"],
      columns: 1,
    },
    {
      id: "cutoff-type",
      plain: true,
      fields: ["_arraysubs_fixed_end_date_type"],
      columns: 1,
    },
    {
      id: "cutoff",
      fields: ["annualMonth", "annualDay", "_arraysubs_fixed_end_date"],
    },
    {
      id: "enrollment",
      fields: [
        "_arraysubs_enrollment_window_start",
        "_arraysubs_enrollment_window_end",
        "_arraysubs_fixed_end_renewal",
      ],
      columns: 3,
    },
  ],
  shipping: [
    { id: "virtual", fields: ["virtual"], columns: 1 },
    {
      id: "shipping-type",
      plain: true,
      fields: ["_arraysubs_shipping_type"],
      columns: 1,
    },
    {
      id: "shipping-price",
      fields: [
        "_arraysubs_initial_shipping_override",
        "_arraysubs_renewal_shipping_override",
      ],
    },
  ],
  other: [
    {
      id: "other",
      fields: ["virtual", "_arraysubs_credit_amount_type"],
      columns: 1,
    },
    {
      id: "credit",
      fields: ["_arraysubs_credit_amount", "_arraysubs_bonus_percentage"],
    },
  ],
};

export function ProductFields({ step, fields, form }) {
  const assigned = new Set(
    (groups[step] || []).flatMap((group) => group.fields),
  );
  const layout = [
    ...(groups[step] || []),
    {
      id: "remaining",
      fields: fields
        .filter((field) => !assigned.has(field.name))
        .map((field) => field.name),
    },
  ];

  return (
    <div className="arraysubs-quick-product__fields">
      {layout.map((group) => {
        const items = fields.filter((field) =>
          group.fields.includes(field.name),
        );
        if (!items.length) return null;
        const columns = Math.min(group.columns || 2, items.length);
        return (
          <div
            key={group.id}
            className={`arraysubs-quick-product__field-section${
              group.plain
                ? " arraysubs-quick-product__field-section--plain"
                : ""
            }`}
          >
            <FormBuilder
              form={form}
              formItems={[
                {
                  field: "AutoGrid",
                  className: `arraysubs-quick-product__field-grid arraysubs-quick-product__field-grid--columns-${columns}`,
                  style: {
                    "--quick-product-columns": columns,
                    gridTemplateColumns:
                      "repeat(var(--quick-product-columns), minmax(0, 1fr))",
                  },
                  children: items,
                },
              ]}
            />
          </div>
        );
      })}
    </div>
  );
}
