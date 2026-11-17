import { __ } from "@wordpress/i18n";
import { legacyAccessDescriptor } from "./restrictionCompatibility";

export default function legacyAccessSummary(config) {
  const legacy = legacyAccessDescriptor(config);
  if (legacy.loginOnly) {
    return __("Logged-in users only. Other saved conditions are ignored by the original login-only rule.", "arraysubs");
  }
  if (legacy.mode === "visibility") {
    return legacy.show === "logged_out"
      ? __("Logged-out visitors only. The original visibility rule and fallback are preserved.", "arraysubs")
      : __("Logged-in users only. The original visibility rule and fallback are preserved.", "arraysubs");
  }
  if (legacy.mode === "conditions") {
    return __("The original condition tree is preserved, including its nested groups and match logic.", "arraysubs");
  }
  return __("The original subscription, purchase, role, and feature conditions are preserved with their original match logic.", "arraysubs");
}
