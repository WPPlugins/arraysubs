import React, { useRef, useState } from "react";
import { __ } from "@wordpress/i18n";
import {
  ArrowRight,
  BookOpenText,
  Box,
  ExternalLink,
  GitBranch,
  Layers,
  LockKeyhole,
  Package,
  Wallet,
} from "lucide-react";
import { buildUrl } from "@libs/url";
import { documentationUrl } from "@libs/documentation";
import { ProductTypePreview } from "./ProductChoicePreviews";

const icons = {
  simple: Package,
  variable: GitBranch,
  box: Box,
  bundle: Layers,
  store_credit: Wallet,
};
const descriptions = {
  simple: __("A product or membership with recurring payments.", "arraysubs"),
  variable: __(
    "Offer variations with their own prices and recurring billing schedules.",
    "arraysubs",
  ),
  box: __(
    "Let customers build a box from products in your store.",
    "arraysubs",
  ),
  bundle: __(
    "Sell a curated collection of products as one subscription.",
    "arraysubs",
  ),
  store_credit: __(
    "Sell credit customers can spend in your store.",
    "arraysubs",
  ),
};

export function getTypeRequirements(option) {
  const requirements = [...(option.requirements || [])];
  if (
    option.value === "bundle" &&
    option.available &&
    !window.arraySubsProductEditors?.bundle
  ) {
    requirements.push("bundle_editor");
  }
  if (option.available === false && !requirements.length)
    requirements.push("unavailable");
  return requirements;
}

export default function ProductTypePicker({ options, type, onChange }) {
  const simpleInput = useRef(null);
  const simpleCard = useRef(null);
  const [highlight, setHighlight] = useState(0);
  const adminUrl =
    window.arraySubs?.env?.wpAdminUrl || `${window.location.origin}/wp-admin/`;
  const pageUrl = (route) =>
    `${buildUrl(`${adminUrl}admin.php`, {
      page: "arraysubs-mainadmin",
    })}#${route}`;
  const requirements = {
    pro: {
      text: __("Available with ArraySubs Pro.", "arraysubs"),
      label: __("Explore ArraySubs Pro", "arraysubs"),
      href: window.arraySubs?.env?.websiteUrl,
    },
    subscription_product: {
      text: __(
        "Add a simple subscription with recurring billing and the same price at each renewal.",
        "arraysubs",
      ),
      label: __("Start with a simple subscription", "arraysubs"),
      onClick: () => {
        onChange("simple");
        setHighlight((previous) => previous + 1);
        simpleInput.current?.focus({ preventScroll: true });
        simpleCard.current?.scrollIntoView({
          block: "nearest",
          behavior: window.matchMedia("(prefers-reduced-motion: reduce)")
            .matches
            ? "instant"
            : "smooth",
        });
      },
    },
    regular_product: {
      text: __(
        "Add a regular (non-subscription) product customers can buy.",
        "arraysubs",
      ),
      label: __("Add a regular product", "arraysubs"),
      href: buildUrl(`${adminUrl}post-new.php`, { post_type: "product" }),
    },
    store_credit_settings: {
      text: __(
        "Turn on Credit Purchases in the Store Credit settings to sell store credit.",
        "arraysubs",
      ),
      label: __("Open store credit settings", "arraysubs"),
      href: pageUrl("/store-credit/settings"),
    },
  };
  const reloadRequirement = {
    text: __(
      "The tools for this product type are not ready yet. Reload this page to try again.",
      "arraysubs",
    ),
    label: __("Reload this page", "arraysubs"),
    onClick: () => window.location.reload(),
  };

  return (
    <div className="arraysubs-quick-product__type-picker">
      <div
        className={`arraysubs-quick-product__types arraysubs-quick-product__types--count-${options.length}`}
        role="radiogroup"
        aria-label={__("Product type", "arraysubs")}
      >
        {options.map((option) => {
          const missing = getTypeRequirements(option);
          const disabled = missing.length > 0;
          const Icon = icons[option.value] || Package;
          const id = `arraysubs-quick-product-type-${option.value}`;
          return (
            <div
              key={option.value}
              ref={option.value === "simple" ? simpleCard : undefined}
              className={`arraysubs-quick-product__type${
                type === option.value && !disabled ? " is-selected" : ""
              }${disabled ? " is-disabled" : ""}`}
            >
              {option.value === "simple" && highlight > 0 && (
                <span
                  key={highlight}
                  className="arraysubs-quick-product__type-highlight"
                  aria-hidden="true"
                />
              )}
              <label
                className="arraysubs-quick-product__type-main"
                htmlFor={id}
              >
                <input
                  id={id}
                  ref={option.value === "simple" ? simpleInput : undefined}
                  type="radio"
                  name="quick-product-type"
                  value={option.value}
                  checked={type === option.value && !disabled}
                  disabled={disabled}
                  aria-labelledby={`${id}-label`}
                  aria-describedby={`${id}-description${
                    disabled ? ` ${id}-requirements` : ""
                  }`}
                  onChange={() => {
                    if (!disabled) onChange(option.value);
                  }}
                />
                <span
                  className="arraysubs-quick-product__type-preview"
                  aria-hidden="true"
                >
                  <ProductTypePreview type={option.value} />
                </span>
                <span className="arraysubs-quick-product__type-copy">
                  <span className="arraysubs-quick-product__type-heading">
                    <Icon size={19} aria-hidden="true" />
                    <strong id={`${id}-label`}>{option.label}</strong>
                    {disabled && (
                      <span className="arraysubs-quick-product__type-status">
                        <LockKeyhole size={12} aria-hidden="true" />
                        {missing.includes("pro")
                          ? __("Pro", "arraysubs")
                          : __("Setup needed", "arraysubs")}
                      </span>
                    )}
                  </span>
                  <span
                    id={`${id}-description`}
                    className="arraysubs-quick-product__type-description"
                  >
                    {descriptions[option.value]}
                  </span>
                </span>
              </label>
            </div>
          );
        })}
        <a
          className="arraysubs-quick-product__type-doc"
          href={documentationUrl(
            "products/create-a-plan-with-the-plan-wizard/",
          )}
          target="_blank"
          rel="noopener noreferrer"
        >
          <span
            className="arraysubs-quick-product__type-doc-preview"
            aria-hidden="true"
          >
            <BookOpenText size={70} strokeWidth={1.25} />
          </span>
          <span className="arraysubs-quick-product__type-copy">
            <span className="arraysubs-quick-product__type-heading">
              <strong>{__("Need help choosing?", "arraysubs")}</strong>
            </span>
            <span className="arraysubs-quick-product__type-description">
              {__(
                "Compare product types and follow the step-by-step setup guide.",
                "arraysubs",
              )}
            </span>
            <span className="arraysubs-quick-product__type-doc-action">
              {__("Read the guide", "arraysubs")}
              <ExternalLink size={15} aria-hidden="true" />
              <span className="screen-reader-text">
                {__("(opens in a new tab)", "arraysubs")}
              </span>
            </span>
          </span>
        </a>
      </div>
      {options.some((option) => getTypeRequirements(option).length > 0) && (
        <div className="arraysubs-quick-product__type-requirements">
          {options.map((option) => {
            const missing = getTypeRequirements(option);
            if (!missing.length) return null;
            const needsProduct =
              missing.includes("subscription_product") ||
              missing.includes("regular_product");
            return (
              <section
                key={option.value}
                className="arraysubs-quick-product__requirements"
                id={`arraysubs-quick-product-type-${option.value}-requirements`}
              >
                <h3>
                  <LockKeyhole size={16} aria-hidden="true" />
                  {option.label}
                </h3>
                <span className="screen-reader-text">
                  {__("To unlock this option:", "arraysubs")}
                </span>
                <ul role="list">
                  {missing.map((key) => {
                    const requirement = requirements[key] || reloadRequirement;
                    return (
                      <li key={key}>
                        <span>{requirement.text}</span>
                        {requirement.href ? (
                          <a
                            href={requirement.href}
                            target="_blank"
                            rel="noopener noreferrer"
                          >
                            <span>
                              {requirement.label}
                              <span className="screen-reader-text">
                                {" "}
                                {__("(opens in a new tab)", "arraysubs")}
                              </span>
                            </span>
                            <ArrowRight size={14} aria-hidden="true" />
                          </a>
                        ) : (
                          <button
                            type="button"
                            className="button-link"
                            onClick={requirement.onClick}
                          >
                            <span>{requirement.label}</span>
                            <ArrowRight size={14} aria-hidden="true" />
                          </button>
                        )}
                      </li>
                    );
                  })}
                </ul>
                {needsProduct && (
                  <p>
                    {__(
                      "Products must be published, priced above zero, and in stock or on backorder.",
                      "arraysubs",
                    )}
                  </p>
                )}
              </section>
            );
          })}
        </div>
      )}
    </div>
  );
}
