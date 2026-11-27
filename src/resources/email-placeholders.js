import { __ } from "@wordpress/i18n";
/**
 * ArraySubs Email Placeholders Helper
 *
 * Adds clickable placeholder buttons to WooCommerce email settings page
 * for ArraySubs subscription emails.
 *
 * @package ArraySubs
 * @since 1.0.0
 */

(function () {
  "use strict";

  /**
   * Check if current page is an ArraySubs email settings page
   */
  function isArraySubsEmailPage() {
    const bodyClasses = document.body.className;
    // Check for body class pattern: woocommerce_page_wc-settings-email-arraysubs_*
    return (
      bodyClasses.includes("woocommerce_page_wc-settings") &&
      bodyClasses.includes("arraysubs_")
    );
  }

  /**
   * Extract placeholders from the page's aria-label attributes
   */
  function extractPlaceholdersFromPage() {
    const placeholders = new Set();
    const helpTips = document.querySelectorAll(".woocommerce-help-tip");

    helpTips.forEach(function (tip) {
      const label = tip.getAttribute("aria-label") || "";
      // Match all {placeholder_name} patterns
      const matches = label.match(/\{[a-z_]+\}/g);
      if (matches) {
        matches.forEach(function (match) {
          placeholders.add(match);
        });
      }
    });

    return Array.from(placeholders);
  }

  /**
   * Get placeholder description
   */
  function getPlaceholderDescription(placeholder) {
    const descriptions = {
      "{site_title}": __("Website name", "arraysubs"),
      "{site_address}": __("Website address", "arraysubs"),
      "{site_url}": __("Website URL", "arraysubs"),
      "{store_email}": __("Store email address", "arraysubs"),
      "{customer_name}": __("Customer's full name", "arraysubs"),
      "{customer_first_name}": __("Customer's first name", "arraysubs"),
      "{customer_email}": __("Customer's email address", "arraysubs"),
      "{subscription_id}": __("Subscription ID number", "arraysubs"),
      "{subscription_status}": __("Current subscription status", "arraysubs"),
      "{product_name}": __("Subscription product name", "arraysubs"),
      "{billing_period}": __("Billing period (e.g., 'every month')", "arraysubs"),
      "{next_payment_date}": __("Next payment due date", "arraysubs"),
      "{next_payment_amount}": __("Next payment amount", "arraysubs"),
      "{recurring_amount}": __("Recurring payment amount", "arraysubs"),
      "{last_payment_date}": __("Last successful payment date", "arraysubs"),
      "{last_payment_amount}": __("Last payment amount", "arraysubs"),
      "{trial_end_date}": __("Trial expiration date", "arraysubs"),
      "{expiration_date}": __("Subscription expiration date", "arraysubs"),
      "{my_account_url}": __("Link to My Account page", "arraysubs"),
      "{manage_subscription_url}": __("Link to manage subscription", "arraysubs"),
      "{update_payment_url}": __("Link to update payment method", "arraysubs"),
      "{credit_amount}": __("Store credit amount", "arraysubs"),
      "{new_balance}": __("New credit balance after change", "arraysubs"),
      "{credit_balance}": __("Current store credit balance", "arraysubs"),
      "{credit_source}": __("Source of the credit", "arraysubs"),
      "{order_id}": __("Order ID number", "arraysubs"),
      "{order_url}": __("Link to order details", "arraysubs"),
      "{shop_url}": __("Link to shop page", "arraysubs"),
      "{days_remaining}": __("Days until expiration", "arraysubs"),
      "{skipped_cycles}": __("Number of skipped billing cycles", "arraysubs"),
      "{pause_date}": __("Date subscription was paused", "arraysubs"),
      "{resume_date}": __("Date subscription will resume", "arraysubs"),
    };
    return descriptions[placeholder] || __("Email placeholder", "arraysubs");
  }

  /**
   * Create placeholder button
   */
  function createPlaceholderButton(placeholder) {
    const btn = document.createElement("button");
    btn.type = "button";
    btn.className = "arraysubs-placeholder-btn button button-secondary";
    btn.textContent = placeholder;
    btn.title = getPlaceholderDescription(placeholder);
    btn.style.cssText =
      "margin: 3px; font-size: 12px; padding: 4px 10px; line-height: 1.4;";

    btn.addEventListener("click", function (e) {
      e.preventDefault();

      // Target the additional_content textarea by default, or last focused input
      const targetInput =
        window.arraysubsLastFocusedInput ||
        document.querySelector('textarea[id$="_additional_content"]') ||
        document.querySelector('input[id$="_subject"]');

      if (targetInput) {
        insertAtCursor(targetInput, placeholder);
        targetInput.focus();
      }
    });

    return btn;
  }

  /**
   * Insert text at cursor position
   */
  function insertAtCursor(input, text) {
    const start = input.selectionStart;
    const end = input.selectionEnd;
    const value = input.value;

    input.value = value.substring(0, start) + text + value.substring(end);
    input.selectionStart = input.selectionEnd = start + text.length;

    // Trigger change event
    input.dispatchEvent(new Event("input", { bubbles: true }));
    input.dispatchEvent(new Event("change", { bubbles: true }));
  }

  /**
   * Track last focused input/textarea
   */
  function trackFocusedInputs() {
    const inputs = document.querySelectorAll(
      '.form-table input[type="text"], .form-table textarea',
    );
    inputs.forEach(function (input) {
      input.addEventListener("focus", function () {
        window.arraysubsLastFocusedInput = input;
      });
    });
  }

  /**
   * Create placeholder panel
   */
  function createPlaceholderPanel(placeholders) {
    const container = document.createElement("div");
    container.className = "arraysubs-placeholders-panel";
    container.style.cssText = `
      background: color-mix(in srgb, var(--wp-admin-theme-color) 6%, transparent);
      border: 1px solid #c3c4c7;
      border-left: 4px solid var(--wp-admin-theme-color);
      border-radius: 4px;
      padding: 15px 20px;
      margin: 20px 0;
    `;

    const title = document.createElement("h3");
    title.textContent = __("📋 Available Placeholders", "arraysubs");
    title.style.cssText = "margin: 0 0 8px 0; font-size: 14px; color: #1d2327;";
    container.appendChild(title);

    const description = document.createElement("p");
    description.textContent =
      __("Click a placeholder to insert it into the focused field. Click on Subject, Heading, or Additional Content first.", "arraysubs");
    description.style.cssText =
      "margin: 0 0 12px 0; font-size: 13px; color: #50575e;";
    container.appendChild(description);

    const btnContainer = document.createElement("div");
    btnContainer.style.cssText = "display: flex; flex-wrap: wrap; gap: 4px;";

    placeholders.forEach(function (placeholder) {
      btnContainer.appendChild(createPlaceholderButton(placeholder));
    });

    container.appendChild(btnContainer);

    return container;
  }

  /**
   * Initialize the placeholder helper
   */
  function init() {
    if (!isArraySubsEmailPage()) {
      return;
    }

    // Extract placeholders from the page
    const placeholders = extractPlaceholdersFromPage();

    if (placeholders.length === 0) {
      return;
    }

    // Find the form table to insert before
    const formTable = document.querySelector(".form-table");
    if (!formTable) {
      return;
    }

    // Create and insert placeholder panel
    const panel = createPlaceholderPanel(placeholders);
    formTable.parentNode.insertBefore(panel, formTable);

    // Track focused inputs
    trackFocusedInputs();
  }

  // Initialize when DOM is ready
  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})();
