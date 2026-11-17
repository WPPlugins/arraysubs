import "@scss/store-api/cart-subscription.scss";

const filterRegistry = window.wc?.blocksCheckout?.registerCheckoutFilters;

if (typeof filterRegistry === "function") {
  filterRegistry("arraysubs", {
    // Marks trial lines so the cart can hide the struck-through regular price
    // WooCommerce shows next to a trial's zero price. The price columns keep
    // their amounts; trial details are the line's item data rows.
    cartItemClass(defaultValue, extensions, args) {
      const trialData =
        extensions?.arraysubs_subscription ??
        args?.cartItem?.extensions?.arraysubs_subscription ??
        null;

      return trialData?.has_trial
        ? `${defaultValue} arraysubs-trial-cart-item`.trim()
        : defaultValue;
    },
  });
}
