export const QUICK_PRODUCT_EVENT = "arraysubs:quick-product";
export const QUICK_PRODUCT_CREATED_EVENT = "arraysubs:quick-product-created";

export const openQuickProduct = (options = {}) => {
  window.dispatchEvent(new CustomEvent(QUICK_PRODUCT_EVENT, {
    detail: {
      subscriptionOnly: Boolean(options.subscriptionOnly),
      productType: options.productType,
    },
  }));
};
