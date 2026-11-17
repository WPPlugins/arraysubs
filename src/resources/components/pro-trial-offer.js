import { __ } from "@wordpress/i18n";
import { buildUrl, withUtm } from "@libs/url";

export const getProTrialOffer = () => ({
  visible: window.arraySubs?.easySetup?.showProTrial === true,
  title: __("Unlock more ways to grow — try Pro free", "arraysubs"),
  description: __(
    "Discover Pro tools to keep more subscribers and grow recurring revenue. Get your free trial license today — no credit card required.",
    "arraysubs",
  ),
  action: __("Get free Pro trial", "arraysubs"),
  href: withUtm(
    buildUrl("https://user-portal.arrayhash.com/checkout/personal/", {
      trial: "free",
      ref: "arraysubs",
    }),
    "pro-trial",
  ),
});
