/**
 * Re-initialises WP Fusion's tag picker on AJAX-loaded WooCommerce variation rows.
 *
 * WP Fusion's own admin script calls initializeTagsSelect('#wpbody') once on
 * document.ready, which covers server-rendered simple-product fields. It has no
 * handler for WooCommerce's variation events — that lives in the paid WooCommerce
 * integration's separate script, which WP Fusion Lite does not ship — so variation
 * rows fetched after page load would render as raw multi-selects.
 *
 * initializeTagsSelect is a top-level global in WP Fusion's admin script and
 * already no-ops when its own settings object is missing, so calling it blind is
 * safe. The typeof guard covers the case where that script was never enqueued.
 */
(function ($) {
  "use strict";

  function reinit() {
    if (typeof window.initializeTagsSelect === "function") {
      window.initializeTagsSelect("#variable_product_options");
    }
  }

  $(document.body).on(
    "woocommerce_variations_loaded woocommerce_variations_added woocommerce_variations_saved",
    reinit
  );
})(jQuery);
