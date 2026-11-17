/**
 * Automatic Payments customer portal controls.
 *
 * Kept in a dedicated entry so mixed-version installs never execute both the
 * legacy Pro handler and the core handler during a rolling plugin update.
 *
 * @package ArraySubs
 */

import "@scss/automatic-payments-portal.scss";
import { buildRestUrl } from "@libs/url";
import {
  confirmDialog,
  portalToast,
  setButtonLoading,
} from "./customer-portal/uiHelpers";

(function ($) {
  "use strict";

  if (typeof window.arraySubsAutoRenew === "undefined") {
    return;
  }

  const { restUrl, nonce, i18n } = window.arraySubsAutoRenew;

  const getApiUrl = (path) =>
    buildRestUrl(restUrl || "", String(path || "").replace(/^\/+/, ""));

  const requestJson = async (url, options = {}) => {
    const headers = new Headers(options.headers || {});
    headers.set("X-WP-Nonce", nonce);

    if (options.body && !headers.has("Content-Type")) {
      headers.set("Content-Type", "application/json");
    }

    const response = await fetch(url, {
      method: options.method || "POST",
      credentials: "same-origin",
      ...options,
      headers,
    });
    const text = await response.text();
    let payload = {};

    if (text) {
      try {
        payload = JSON.parse(text);
      } catch (error) {
        payload = { message: text };
      }
    }

    if (!response.ok) {
      const error = new Error(
        payload?.message || response.statusText || i18n.errorGeneric,
      );
      error.status = response.status;
      error.payload = payload;
      throw error;
    }

    return payload;
  };

  $(document)
    .off("click.arraysubsAutoRenew", ".arraysubs-auto-renew-toggle")
    .on(
      "click.arraysubsAutoRenew",
      ".arraysubs-auto-renew-toggle",
      async function (event) {
        event.preventDefault();

        const $toggle = $(this);

        if (
          $toggle.prop("disabled") ||
          $toggle.hasClass("arraysubs-btn--loading")
        ) {
          return;
        }

        const subscriptionId = $toggle.data("subscription-id");
        const currentlyEnabled = $toggle.data("enabled") === 1;
        const canReenable = $toggle.data("can-reenable") === 1;
        const $statusText = $toggle
          .closest(".arraysubs-auto-renew-toggle-wrapper")
          .find(".arraysubs-auto-renew-toggle__status-text");

        if (!currentlyEnabled && !canReenable) {
          portalToast(i18n.noPaymentMethod, "error");
          return;
        }

        if (currentlyEnabled) {
          const confirmed = await confirmDialog({
            title: i18n.confirmDisableTitle,
            message: i18n.confirmDisable,
            confirmText: i18n.confirmDisableAction,
            cancelText: i18n.cancelAction,
            variant: "warning",
          });

          if (!confirmed) {
            return;
          }
        }

        const enabled = !currentlyEnabled;
        setButtonLoading(
          $toggle,
          true,
          enabled ? i18n.enabling : i18n.disabling,
        );

        try {
          const response = await requestJson(
            getApiUrl(`subscriptions/${subscriptionId}/auto-renew`),
            { body: JSON.stringify({ enabled }) },
          );

          if (!response.success) {
            throw new Error(response.message || i18n.errorGeneric);
          }

          const nextCanReenable = Boolean(response?.data?.can_reenable);

          $toggle
            .data("enabled", enabled ? 1 : 0)
            .data("can-reenable", nextCanReenable ? 1 : 0)
            .attr("aria-pressed", enabled ? "true" : "false")
            .removeClass(
              "arraysubs-auto-renew-toggle--on arraysubs-auto-renew-toggle--off",
            )
            .addClass(
              enabled
                ? "arraysubs-auto-renew-toggle--on"
                : "arraysubs-auto-renew-toggle--off",
            );

          $statusText.text(
            enabled
              ? i18n.enabledText
              : nextCanReenable
              ? i18n.disabledText
              : i18n.disabledNeedsSetupText,
          );

          portalToast(
            enabled ? i18n.enabledToast : i18n.disabledToast,
            "success",
          );
        } catch (error) {
          portalToast(
            error?.payload?.message || error?.message || i18n.errorGeneric,
            "error",
          );
        } finally {
          setButtonLoading($toggle, false);
          $toggle
            .find(".arraysubs-auto-renew-toggle__label")
            .text($toggle.data("enabled") === 1 ? i18n.on : i18n.off);
        }
      },
    );
})(jQuery);
