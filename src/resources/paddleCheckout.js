(function (window, document) {
  "use strict";

  const state = {
    initializedKey: "",
    pending: null,
    orderPayAutoOpenStarted: false,
    orderPayButton: null,
  };

  const defaultMessages = {
    closed:
      "Payment is not completed. Please complete the Paddle checkout to finish your order.",
    failed: "Paddle checkout could not be opened. Please try again.",
    opening: "Opening secure Paddle checkout…",
    processing:
      "Your Paddle transaction is being processed. This usually takes a few seconds. We will update the order automatically as soon as Paddle confirms the payment.",
  };

  const getConfig = () =>
    window.ArraySubsPaddleConfig || window.ArraySubsProPaddleConfig || {};

  const getMessages = (data = {}) => ({
    ...defaultMessages,
    ...(getConfig().messages || {}),
    ...(data.messages || {}),
  });

  const getEventName = (event) =>
    event?.name || event?.event || event?.type || "";

  const createCheckoutError = (message, code) => {
    const error = new Error(message);
    error.code = code;
    return error;
  };

  const getErrorMessage = (error, fallback) => {
    if (typeof error === "string" && error) {
      return error;
    }

    if (error?.message) {
      return error.message;
    }

    return fallback || defaultMessages.failed;
  };

  const getTransactionId = (data = {}) =>
    data.transactionId || data.transaction_id || data._ptxn || "";

  const buildProcessingReturnUrl = (url, data = {}, event = null) => {
    if (!url) {
      return "";
    }

    try {
      const nextUrl = new URL(url, window.location.href);
      const eventTransactionId =
        event?.data?.transaction_id ||
        event?.data?.transactionId ||
        event?.data?.transaction?.id ||
        "";
      const transactionId = eventTransactionId || getTransactionId(data);

      nextUrl.searchParams.set("arraysubs_paddle_status", "processing");

      if (transactionId) {
        nextUrl.searchParams.set("paddle_transaction_id", transactionId);
      }

      return nextUrl.toString();
    } catch (error) {
      return url;
    }
  };

  const escapeHtml = (value) =>
    String(value)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&#039;");

  const removeEmptyValues = (data) => {
    if (!data || typeof data !== "object" || Array.isArray(data)) {
      return data;
    }

    return Object.entries(data).reduce((result, [key, value]) => {
      const nextValue = removeEmptyValues(value);
      const isEmptyArray = Array.isArray(nextValue) && nextValue.length === 0;
      const isEmptyObject =
        nextValue &&
        typeof nextValue === "object" &&
        !Array.isArray(nextValue) &&
        Object.keys(nextValue).length === 0;

      if (
        nextValue === null ||
        nextValue === undefined ||
        nextValue === "" ||
        isEmptyArray ||
        isEmptyObject
      ) {
        return result;
      }

      result[key] = nextValue;
      return result;
    }, {});
  };

  const rejectPending = (message, code = "paddle_checkout_error") => {
    if (!state.pending) {
      return;
    }

    const pending = state.pending;
    state.pending = null;
    pending.reject(createCheckoutError(message, code));
  };

  const resolvePending = (event) => {
    if (!state.pending) {
      return;
    }

    const pending = state.pending;
    state.pending = null;
    pending.resolve(event);

    if (pending.successUrl) {
      window.location.assign(
        buildProcessingReturnUrl(pending.successUrl, pending.data, event),
      );
    }
  };

  const handlePaddleEvent = (event) => {
    const name = getEventName(event);

    if (name === "checkout.completed") {
      resolvePending(event);
      return;
    }

    if (name === "checkout.closed") {
      rejectPending(
        state.pending?.messages?.closed || defaultMessages.closed,
        "paddle_checkout_closed",
      );
      return;
    }

    if (name === "checkout.error") {
      rejectPending(
        getErrorMessage(event?.error || event, state.pending?.messages?.failed),
        "paddle_checkout_error",
      );
    }
  };

  const initializePaddle = (data = {}) => {
    if (!window.Paddle) {
      throw new Error(defaultMessages.failed);
    }

    const config = getConfig();
    const environment =
      data.environment ||
      data.environment_mode ||
      config.environment ||
      "production";
    const clientToken =
      data.clientToken ||
      data.client_token ||
      config.clientToken ||
      config.client_token ||
      "";
    const messages = getMessages(data);

    if (!clientToken) {
      throw new Error(messages.failed);
    }

    if (environment === "sandbox" && window.Paddle.Environment?.set) {
      window.Paddle.Environment.set("sandbox");
    }

    const key = `${environment}:${clientToken}`;

    if (state.initializedKey === key) {
      return;
    }

    window.Paddle.Initialize({
      token: clientToken,
      checkout: {
        settings: {
          displayMode: "overlay",
          variant: "multi-page",
          ...(config.settings || {}),
          ...(data.settings || {}),
        },
      },
      eventCallback: handlePaddleEvent,
    });

    state.initializedKey = key;
  };

  const buildCheckoutOptions = (data) => {
    const successUrl = data.successUrl || data.success_url || "";
    const settings = {
      displayMode: "overlay",
      variant: "multi-page",
      ...(getConfig().settings || {}),
      ...(data.settings || {}),
    };
    const returnUrl = settings.successUrl || successUrl;

    if (returnUrl) {
      settings.successUrl = buildProcessingReturnUrl(returnUrl, data);
    }

    const transactionId = getTransactionId(data);
    const options = {
      settings,
      customer: data.customer || undefined,
      customData: data.customData || data.custom_data || undefined,
    };

    if (transactionId) {
      options.transactionId = transactionId;
    } else {
      options.items = data.items || [];
    }

    return removeEmptyValues(options);
  };

  const openCheckout = (data) =>
    new Promise((resolve, reject) => {
      try {
        initializePaddle(data);
        const successUrl =
          data.successUrl ||
          data.success_url ||
          data.settings?.successUrl ||
          "";

        state.pending = {
          resolve,
          reject,
          data,
          successUrl,
          messages: getMessages(data),
        };

        window.Paddle.Checkout.open(buildCheckoutOptions(data));

        document.body.dispatchEvent(
          new CustomEvent("arraysubs:paddle:checkout-opened", {
            detail: { data },
          }),
        );
      } catch (error) {
        state.pending = null;
        reject(error);
      }
    });

  const paddleApi = {
    openCheckout,
    getErrorMessage,
    getMessages,
    messages: defaultMessages,
  };

  window.ArraySubsPaddle = paddleApi;
  window.ArraySubsProPaddle = paddleApi;

  const getOrderPayCheckoutData = () => {
    const config = getConfig();
    const data = config.orderPayCheckout;

    if (data === undefined || data === null) {
      return null;
    }

    if (!data || typeof data !== "object" || Array.isArray(data)) {
      throw createCheckoutError(
        defaultMessages.failed,
        "paddle_order_pay_invalid",
      );
    }

    const transactionId = data.transactionId;
    const rawSuccessUrl = data.successUrl || data.settings?.successUrl || "";

    if (
      typeof transactionId !== "string" ||
      transactionId.trim() !== transactionId ||
      !/^txn_[A-Za-z0-9_-]{1,200}$/.test(transactionId) ||
      typeof rawSuccessUrl !== "string" ||
      !rawSuccessUrl
    ) {
      throw createCheckoutError(
        getMessages(data).failed,
        "paddle_order_pay_invalid",
      );
    }

    let successUrl;

    try {
      successUrl = new URL(rawSuccessUrl, window.location.href);
    } catch (error) {
      throw createCheckoutError(
        getMessages(data).failed,
        "paddle_order_pay_invalid",
      );
    }

    if (
      !["http:", "https:"].includes(successUrl.protocol) ||
      successUrl.origin !== window.location.origin
    ) {
      throw createCheckoutError(
        getMessages(data).failed,
        "paddle_order_pay_invalid",
      );
    }

    return {
      transactionId,
      successUrl: successUrl.toString(),
      settings: {
        displayMode: "overlay",
        variant: "multi-page",
        successUrl: successUrl.toString(),
      },
      messages: getMessages(data),
      clientToken: config.clientToken || config.client_token || "",
      environment: config.environment || "production",
    };
  };

  const getOrderPayForm = () =>
    document.body.classList.contains("woocommerce-order-pay")
      ? document.querySelector("form#order_review")
      : null;

  const setOrderPayLoading = (form, loading, message = "") => {
    const button = form.querySelector("#place_order");

    if (button && loading) {
      state.orderPayButton = {
        element: button,
        disabled: button.disabled,
        html: button.innerHTML,
      };
      button.disabled = true;
      button.setAttribute("aria-busy", "true");
      button.textContent = message;
    } else if (state.orderPayButton) {
      const original = state.orderPayButton;
      original.element.disabled = original.disabled;
      original.element.removeAttribute("aria-busy");
      original.element.innerHTML = original.html;
      state.orderPayButton = null;
    }

    form.setAttribute("aria-busy", loading ? "true" : "false");
  };

  const showOrderPayStatus = (form, message, type = "info") => {
    let notice = document.querySelector(".arraysubs-paddle-order-pay-status");

    if (!notice) {
      notice = document.createElement("div");
      notice.className = "arraysubs-paddle-order-pay-status";
      form.parentNode?.insertBefore(notice, form);
    }

    notice.className = `arraysubs-paddle-order-pay-status woocommerce-${type}`;
    notice.setAttribute("role", type === "error" ? "alert" : "status");
    notice.setAttribute("aria-live", type === "error" ? "assertive" : "polite");
    notice.textContent = message;

    if (type === "error") {
      notice.setAttribute("tabindex", "-1");
      notice.focus();
    }
  };

  const bootOrderPayCheckout = () => {
    const form = getOrderPayForm();

    if (!form) {
      return false;
    }

    if (state.orderPayAutoOpenStarted) {
      return true;
    }

    let data;

    try {
      data = getOrderPayCheckoutData();
    } catch (error) {
      showOrderPayStatus(
        form,
        getErrorMessage(error, defaultMessages.failed),
        "error",
      );
      return true;
    }

    if (!data) {
      // Never let a URL-provided `_ptxn` become authoritative on a keyed
      // order-pay page. Only the server-verified payload may initialize or
      // open Paddle for this route.
      return true;
    }

    state.orderPayAutoOpenStarted = true;
    const messages = getMessages(data);
    setOrderPayLoading(form, true, messages.opening || defaultMessages.opening);
    showOrderPayStatus(
      form,
      messages.opening || defaultMessages.opening,
      "info",
    );

    openCheckout(data).catch((error) => {
      setOrderPayLoading(form, false);
      showOrderPayStatus(
        form,
        getErrorMessage(error, messages.failed || defaultMessages.failed),
        "error",
      );
    });

    return true;
  };

  const initializePaymentLinkCheckout = () => {
    const params = new URLSearchParams(window.location.search);

    if (!params.has("_ptxn")) {
      return;
    }

    try {
      initializePaddle(getConfig());
    } catch (error) {
      // The checkout form will show a proper setup error if the shopper submits it.
    }
  };

  const bootClassicCheckout = ($) => {
    if (!bootOrderPayCheckout()) {
      initializePaymentLinkCheckout();
    }

    const bindClassicCheckout = () => {
      const $form = $("form.checkout");

      if (!$form.length || $form.data("arraysubs-paddle-bound")) {
        return;
      }

      $form.data("arraysubs-paddle-bound", true);
      $form.on(
        "checkout_place_order_success",
        (event, result, checkoutForm) => {
          if (!result?.paddle_data) {
            return true;
          }

          const paddleData = result.paddle_data;

          if (checkoutForm?.$checkout_form?.unblock) {
            checkoutForm.$checkout_form.removeClass("processing").unblock();
          }

          if (checkoutForm?.$order_review?.unblock) {
            checkoutForm.$order_review.unblock();
          }

          openCheckout(paddleData).catch((error) => {
            const message = getErrorMessage(
              error,
              paddleData.messages?.failed || defaultMessages.failed,
            );
            const notice = `<div class="woocommerce-error" role="alert">${escapeHtml(
              message,
            )}</div>`;

            if (checkoutForm?.submit_error) {
              checkoutForm.submit_error(notice);
              return;
            }

            $form.prepend(notice);
          });

          // WooCommerce treats false as a failed checkout. A fragment-only
          // redirect accepts its success response without leaving this page.
          result.redirect = `${window.location.href.split("#")[0]}#`;
          return true;
        },
      );
    };

    bindClassicCheckout();
    $(document.body).on("updated_checkout", bindClassicCheckout);
  };

  const bootStandaloneCheckout = () => {
    if (!bootOrderPayCheckout()) {
      initializePaymentLinkCheckout();
    }
  };

  if (window.jQuery) {
    window.jQuery(bootClassicCheckout);
  } else if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", bootStandaloneCheckout);
  } else {
    bootStandaloneCheckout();
  }
})(window, document);
