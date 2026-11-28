import { __ } from "@wordpress/i18n";
import { withUtm } from "@libs/url";

export const getProOffer = (placement) => ({
  visible: window.arraySubs?.showProOffer === true,
  // No price or discount amount in any CTA (AGENTS.md, "No Pricing On CTAs").
  title: __("Black Friday · Pro is on sale", "arraysubs"),
  description: __(
    "Get Pro tools for retention offers, subscription bundles, and advanced revenue reports.",
    "arraysubs",
  ),
  action: __("Grab the Deal", "arraysubs"),
  href: withUtm(window.arraySubs.env.websiteUrl, "black-friday", {
    content: placement,
  }),
});
