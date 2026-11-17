jQuery(($) => {
  const subscriptionInfoContainer = $(".arraysubs-variable-subscription-info");

  if (!subscriptionInfoContainer.length) {
    return;
  }

  const i18n = window.arraySubsVariableProduct?.i18n || {};

  const formatString = (template, ...args) => {
    let formatted = template || "";
    args.forEach((arg, index) => {
      formatted = formatted.replace(
        new RegExp(`%${index + 1}\\$[sd]`, "g"),
        String(arg),
      );
    });
    return formatted;
  };

  const renderRenewalHtml = (data) => {
    if (
      !data.enable_different_renewal_price ||
      !data.different_renewal_price
    ) {
      return "";
    }

    if (data.different_renewal_price_after > 1) {
      return formatString(
        i18n.renewalAfterN,
        data.different_renewal_price_html,
        data.billing_schedule,
        data.different_renewal_price_after,
      );
    }

    return formatString(
      i18n.renewalAfterFirst,
      data.different_renewal_price_html,
      data.billing_schedule,
    );
  };

  $("form.variations_form").on("found_variation", (event, variation) => {
    if (!variation.arraysubs_is_subscription || !variation.arraysubs_data) {
      subscriptionInfoContainer.hide().empty();
      return;
    }

    const data = variation.arraysubs_data;
    const terms = [];
    // A trial that changes to another plan when it ends never renews the
    // plan being tried; the length shown is the plan it changes to.
    const downgrade = data.trial_downgrade || null;
    const lengthData = downgrade || data;
    const renewalHtml = downgrade ? "" : renderRenewalHtml(data);

    if (renewalHtml) {
      terms.push(`<p class="subscription-renewal-price">${renewalHtml}</p>`);
    }

    if (data.signup_fee > 0) {
      terms.push(
        `<p class="subscription-signup-fee">${formatString(
          i18n.signupFee,
          data.signup_fee_html,
        )}</p>`,
      );
    }

    if (downgrade) {
      terms.push(
        `<p class="subscription-trial">${formatString(
          i18n.trialDowngradeInfo,
          data.trial_length,
          data.trial_period,
          downgrade.plan_html,
        )}</p>`,
      );
    } else if (data.period !== "lifetime" && data.trial_length > 0) {
      terms.push(
        `<p class="subscription-trial">${formatString(
          i18n.trialInfo,
          data.trial_length,
          data.trial_period,
        )}</p>`,
      );
    }

    if (
      lengthData.show_configured_length !== false &&
      lengthData.period !== "lifetime" &&
      lengthData.length > 0
    ) {
      const totalPeriods = lengthData.length * lengthData.interval;
      const period = `${lengthData.period}${totalPeriods > 1 ? "s" : ""}`;
      terms.push(
        `<p class="subscription-length">${formatString(
          i18n.subscriptionLength,
          totalPeriods,
          period,
        )}</p>`,
      );
    }

    if (!terms.length) {
      subscriptionInfoContainer.hide().empty();
      return;
    }

    subscriptionInfoContainer
      .html(
        `<div class="arraysubs-product-info"><div class="subscription-terms">${terms.join("")}</div></div>`,
      )
      .show();
  });

  $("form.variations_form").on("reset_data", () => {
    subscriptionInfoContainer.hide().empty();
  });
});
