import { __ } from "@wordpress/i18n";
import { withUtm } from "@libs/url";

export const getProOffer = (placement) => ({
  visible: window.arraySubs?.showProOffer === true,
  title: __("Black Friday · Up to 75% off Pro", "arraysubs"),
  description: __(
    "Get Pro tools for retention offers, subscription bundles, and advanced revenue reports.",
    "arraysubs",
  ),
  action: __("Grab the Deal", "arraysubs"),
  href: withUtm(window.arraySubs.env.websiteUrl, "black-friday", {
    content: placement,
  }),
});
