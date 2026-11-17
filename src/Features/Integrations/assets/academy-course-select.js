/**
 * Academy LMS course picker for the ArraySubs subscription product panel.
 *
 * Courses are fetched on demand through admin-ajax so a site with thousands of
 * courses never ships the whole list into the product editor.
 *
 * The selector is scoped by data-integration on purpose: PurchasableAttachment
 * renders the same class for every integration that uses it, and each one has
 * its own admin-ajax action and nonce.
 */
(function ($) {
  "use strict";

  var settings = window.arraySubsAcademyLms || {};
  var i18n = settings.i18n || {};
  var SELECTOR =
    'select.arraysubs-attachment-select[data-integration="academy_lms"]';
  var ENHANCED = "arraysubs-academy-course-select--enhanced";

  function enhancer() {
    if ($.fn.selectWoo) {
      return $.fn.selectWoo;
    }

    if ($.fn.select2) {
      return $.fn.select2;
    }

    return null;
  }

  function buildArgs($element) {
    return {
      width: "100%",
      allowClear: true,
      placeholder: $element.data("placeholder") || i18n.placeholder || "",
      minimumInputLength: 0,
      language: {
        searching: function () {
          return i18n.searching || "";
        },
        noResults: function () {
          return i18n.noResults || "";
        },
      },
      ajax: {
        url: settings.ajaxUrl,
        dataType: "json",
        delay: 300,
        data: function (params) {
          return {
            action: settings.action,
            nonce: settings.nonce,
            term: params.term || "",
            page: params.page || 1,
          };
        },
        processResults: function (response, params) {
          params.page = params.page || 1;

          if (!response || !response.success || !response.data) {
            return { results: [] };
          }

          return {
            results: response.data.results || [],
            pagination: {
              more: !!(
                response.data.pagination && response.data.pagination.more
              ),
            },
          };
        },
        cache: true,
      },
    };
  }

  function init(context) {
    if (!settings.ajaxUrl || !settings.action || !settings.nonce) {
      return;
    }

    $(context || document)
      .find(SELECTOR)
      .not("." + ENHANCED)
      .each(function () {
        var $element = $(this);
        var enhance = enhancer();

        if (!enhance) {
          // No selectWoo/select2 on this screen — the plain multi-select still
          // saves correctly, it just has no search box.
          return;
        }

        $element.addClass(ENHANCED);
        enhance.call($element, buildArgs($element));
      });
  }

  $(function () {
    init();
  });

  // WooCommerce re-renders variation rows over AJAX, which drops any select2
  // instance attached to them.
  $(document.body).on(
    "woocommerce_variations_loaded woocommerce_variations_added woocommerce_variations_saved",
    function () {
      init();
    }
  );
})(jQuery);
