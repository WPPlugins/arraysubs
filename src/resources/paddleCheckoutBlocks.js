(function (window) {
  "use strict";

  const registry = window.wc?.wcBlocksRegistry;
  const settingsApi = window.wc?.wcSettings;
  const sanitizeApi = window.wc?.sanitize;
  const element = window.wp?.element;
  const htmlEntities = window.wp?.htmlEntities;
  const i18n = window.wp?.i18n;

  if (
    !registry?.registerPaymentMethod ||
    !settingsApi?.getPaymentMethodData ||
    !element
  ) {
    return;
  }

  const { createElement, RawHTML, useEffect } = element;
  const { decodeEntities } = htmlEntities || {};
  const { __ } = i18n || { __: (text) => text };
  const { sanitizeHTML } = sanitizeApi || { sanitizeHTML: (html) => html };
  const data = settingsApi.getPaymentMethodData("arraysubs_paddle", {});
  const defaultTitle = __("Paddle", "arraysubs");
  const title = decodeEntities
    ? decodeEntities(data?.title || "") || defaultTitle
    : data?.title || defaultTitle;
  const responseTypes = {
    SUCCESS: "success",
    ERROR: "error",
    FAILURE: "failure",
  };

  const getResponseType = (emitResponse, key) =>
    emitResponse?.responseTypes?.[key] || responseTypes[key];

  const getNoticeContext = (emitResponse) =>
    emitResponse?.noticeContexts?.PAYMENTS ||
    emitResponse?.noticeContexts?.CHECKOUT;

  const parsePaddleData = (paymentDetails) => {
    const raw = paymentDetails?.paddle_data || paymentDetails?.paddleData;

    if (!raw) {
      return null;
    }

    if (typeof raw === "object") {
      return raw;
    }

    try {
      return JSON.parse(raw);
    } catch (error) {
      return null;
    }
  };

  const getPaymentDetails = (response) =>
    response?.paymentResult?.paymentDetails ||
    response?.processingResponse?.paymentDetails ||
    response?.payment_result?.payment_details ||
    {};

  const Content = (props) => {
    const { eventRegistration, emitResponse } = props;

    useEffect(() => {
      if (!eventRegistration?.onCheckoutSuccess) {
        return undefined;
      }

      return eventRegistration.onCheckoutSuccess(async (response) => {
        const paymentDetails = getPaymentDetails(response);
        const paddleData = parsePaddleData(paymentDetails);

        if (!paddleData) {
          if (paymentDetails?.gateway !== "arraysubs_paddle") {
            return true;
          }

          return {
            type: getResponseType(emitResponse, "ERROR"),
            message: __(
              "Paddle checkout setup failed. Please try again.",
              "arraysubs",
            ),
            messageContext: getNoticeContext(emitResponse),
            retry: true,
          };
        }

        const paddleApi = window.ArraySubsPaddle || window.ArraySubsProPaddle;

        if (!paddleApi?.openCheckout) {
          return {
            type: getResponseType(emitResponse, "ERROR"),
            message: __(
              "Paddle checkout could not be opened. Please try again.",
              "arraysubs",
            ),
            messageContext: getNoticeContext(emitResponse),
            retry: true,
          };
        }

        try {
          await paddleApi.openCheckout(paddleData);

          return {
            type: getResponseType(emitResponse, "SUCCESS"),
          };
        } catch (error) {
          const isIncompletePayment = error?.code === "paddle_checkout_closed";
          const messages =
            paddleApi.getMessages?.(paddleData) || paddleData.messages || {};

          return {
            type: getResponseType(
              emitResponse,
              isIncompletePayment ? "FAILURE" : "ERROR",
            ),
            message: paddleApi.getErrorMessage(
              error,
              (isIncompletePayment ? messages.closed : messages.failed) ||
                (isIncompletePayment
                  ? __(
                      "Payment is not completed. Please complete the Paddle checkout to finish your order.",
                      "arraysubs",
                    )
                  : __(
                      "Paddle checkout could not be opened. Please try again.",
                      "arraysubs",
                    )),
            ),
            messageContext: getNoticeContext(emitResponse),
            retry: true,
          };
        }
      });
    }, [eventRegistration, emitResponse]);

    return createElement(RawHTML, {
      children: sanitizeHTML(data?.description || ""),
    });
  };

  const Label = (props) => {
    const PaymentMethodLabel = props.components?.PaymentMethodLabel;

    if (PaymentMethodLabel) {
      return createElement(PaymentMethodLabel, { text: title });
    }

    return title;
  };

  registry.registerPaymentMethod({
    name: "arraysubs_paddle",
    label: createElement(Label, {}),
    content: createElement(Content, {}),
    edit: createElement(Content, {}),
    canMakePayment: () => data?.enabled !== false,
    ariaLabel: title,
    supports: {
      features: data?.supports || ["products"],
    },
  });
})(window);
