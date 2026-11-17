import { __ } from "@wordpress/i18n";
import "@scss/admin/stripe-settings.scss";

const getStripeSettingsConfig = () =>
  window.arraySubsStripeSettings || window.arraySubsProStripeSettings || {};

const findStripeSettingsHeader = (title) =>
  Array.from(document.querySelectorAll("h2.wc-admin-header")).find((heading) =>
    heading.textContent.replace(/\s+/g, " ").trim().endsWith(title),
  );

const findNativeStripeTabs = () =>
  document.querySelector(
    "#wc-stripe-account-settings-container .components-tab-panel__tabs",
  );

// Whether the live URL is WooCommerce Stripe's methods/settings panel, where
// the native React tab bar (and therefore our injected tab) belongs.
const isStripePanelUrl = () => {
  const params = new URLSearchParams(window.location.search);

  if (
    params.get("page") !== "wc-settings" ||
    params.get("tab") !== "checkout" ||
    params.get("section") !== "stripe"
  ) {
    return false;
  }

  const panel = params.get("panel") || "methods";

  return panel === "methods" || panel === "settings";
};

// The server-rendered ArraySubs Config settings page (section=arraysubs_stripe)
// carries its own tab nav; the "Stripe ←" header is decorated there.
const isArraySubsConfigPage = () =>
  Boolean(document.querySelector(".arraysubspro-stripe-settings-tabs"));

const insertStripeSettingsHeader = () => {
  const config = getStripeSettingsConfig();
  const title = config.title || "Stripe";
  const returnUrl =
    config.returnUrl || "admin.php?page=wc-settings&tab=checkout";
  const returnLabel = config.returnLabel || __("Return to payments", "arraysubs");
  const wrap =
    document.querySelector(".woocommerce_page_wc-settings .wrap") ||
    document.querySelector(".wrap");
  const tabs = document.querySelector(".arraysubspro-stripe-settings-tabs");
  const mainForm = document.querySelector("form#mainform");
  const existingHeader = findStripeSettingsHeader(title);

  if (
    !wrap ||
    (existingHeader &&
      !existingHeader.classList.contains("arraysubspro-stripe-settings-header"))
  ) {
    return;
  }

  const heading = existingHeader || document.createElement("h2");
  heading.className = "wc-admin-header arraysubspro-stripe-settings-header";

  if (!existingHeader) {
    const small = document.createElement("small");
    const link = document.createElement("a");
    link.href = returnUrl;
    link.setAttribute("aria-label", returnLabel);

    const icon = document.createElement("span");
    icon.className = "dashicons dashicons-arrow-left-alt2";
    icon.setAttribute("aria-hidden", "true");

    link.appendChild(icon);
    small.appendChild(link);
    heading.appendChild(small);
    heading.appendChild(document.createTextNode(title));
  }

  if (tabs && tabs.parentNode) {
    tabs.parentNode.insertBefore(heading, tabs);
    return;
  }

  if (mainForm) {
    mainForm.insertBefore(heading, mainForm.firstChild);
    return;
  }

  wrap.insertBefore(heading, wrap.firstChild);
};

const insertArraySubsConfigTab = () => {
  const config = getStripeSettingsConfig();
  const tabs = findNativeStripeTabs();
  const label = config.arraysubsConfigLabel || __("ArraySubs Config", "arraysubs");

  if (
    !tabs ||
    Array.from(tabs.querySelectorAll("a, button, span")).some(
      (item) =>
        item.classList.contains("arraysubspro-stripe-settings-native-tab") ||
        item.textContent.trim() === label,
    )
  ) {
    return false;
  }

  const tab = document.createElement("a");
  tab.className =
    "components-button components-tab-panel__tabs-item is-next-40px-default-size arraysubspro-stripe-settings-native-tab";
  tab.href =
    config.arraysubsConfigUrl ||
    "admin.php?page=wc-settings&tab=checkout&section=arraysubs_stripe";
  tab.textContent = label;
  tab.setAttribute("role", "tab");
  tab.setAttribute("aria-selected", "false");

  tabs.appendChild(tab);
  return true;
};

// Reconcile the page decorations with the current view. Runs on load, on
// every WooCommerce client-side navigation, and whenever the Stripe React
// panel re-renders — so it stays correct without a full reload. It is a
// no-op on unrelated Checkout sections (e.g. the payments list) and each
// insert is idempotent, so repeated calls are safe.
const syncStripeSettings = () => {
  const onStripePanel = isStripePanelUrl();

  if (onStripePanel || isArraySubsConfigPage()) {
    insertStripeSettingsHeader();
  }

  if (onStripePanel) {
    insertArraySubsConfigTab();
  }
};

let syncScheduled = false;

const scheduleSync = () => {
  if (syncScheduled) {
    return;
  }

  syncScheduled = true;
  window.requestAnimationFrame(() => {
    syncScheduled = false;
    syncStripeSettings();
  });
};

// React re-renders the Stripe panel (and its tab bar) after client-side
// navigation, so a persistent, debounced observer keeps the tab in place.
const observeStripeSettings = () => {
  const observer = new MutationObserver(scheduleSync);

  observer.observe(document.body, { childList: true, subtree: true });
};

// WooCommerce settings navigation uses the History API without a full page
// load, so patch it (plus popstate) to re-sync on every route change.
const observeNavigation = () => {
  const notify = () =>
    window.dispatchEvent(new Event("arraysubspro:locationchange"));

  ["pushState", "replaceState"].forEach((method) => {
    const original = window.history[method];

    if (typeof original !== "function" || original.arraysubsPatched) {
      return;
    }

    const patched = function patchedHistoryMethod(...args) {
      const result = original.apply(this, args);
      notify();
      return result;
    };

    patched.arraysubsPatched = true;
    window.history[method] = patched;
  });

  window.addEventListener("popstate", notify);
  window.addEventListener("arraysubspro:locationchange", scheduleSync);
};

const runStripeSettingsEnhancements = () => {
  observeNavigation();
  observeStripeSettings();
  syncStripeSettings();
};

if (document.readyState === "loading") {
  document.addEventListener("DOMContentLoaded", runStripeSettingsEnhancements);
} else {
  runStripeSettingsEnhancements();
}
