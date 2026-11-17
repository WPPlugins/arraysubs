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

  const { createElement, RawHTML } = element;
  const { decodeEntities } = htmlEntities || {};
  const { __ } = i18n || { __: (text) => text };
  const { sanitizeHTML } = sanitizeApi || { sanitizeHTML: (html) => html };
  const data = settingsApi.getPaymentMethodData("arraysubs_paypal", {});
  const defaultTitle = __("PayPal", "arraysubs");
  const title = decodeEntities
    ? decodeEntities(data?.title || "") || defaultTitle
    : data?.title || defaultTitle;

  // PayPal approval happens on PayPal's own pages: the server returns the
  // approval URL as the checkout redirect and the block follows it. There is
  // nothing to render or intercept here beyond the method's own description,
  // which is why this integration is far smaller than Paddle's overlay one.
  const Content = () =>
    createElement(RawHTML, {
      children: sanitizeHTML(data?.description || ""),
    });

  const Label = (props) => {
    const PaymentMethodLabel = props.components?.PaymentMethodLabel;

    if (PaymentMethodLabel) {
      return createElement(PaymentMethodLabel, { text: title });
    }

    return title;
  };

  registry.registerPaymentMethod({
    name: "arraysubs_paypal",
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
