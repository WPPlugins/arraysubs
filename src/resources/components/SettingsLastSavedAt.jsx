import React from "react";
import { __, sprintf } from "@wordpress/i18n";
import { useSettingsLastSavedAt } from "@/pages/Settings/settingsHelpers";

/**
 * Resolve the "Updated at" time to show.
 *
 * An explicit `value` (even an empty string) belongs to the record being
 * edited, such as a subscription or a member profile. Without one, the shared
 * settings save time applies.
 *
 * @param {string|undefined} value Formatted time for the edited record.
 * @return {string} Formatted time, or an empty string when none is recorded.
 */
export const useLastSavedAt = (value) => {
  const savedAt = useSettingsLastSavedAt();

  return (value ?? savedAt) || "";
};

/**
 * "Updated at" line. Renders nothing until a save has been recorded.
 */
const SettingsLastSavedAt = ({ value }) => {
  const savedAt = useLastSavedAt(value);

  if (!savedAt) {
    return null;
  }

  return (
    <p className="arraysubs-settings-last-saved" aria-live="polite">
      {sprintf(
        /* translators: %s: last settings save in the WordPress date and time format. */
        __("Updated at: %s", "arraysubs"),
        savedAt,
      )}
    </p>
  );
};

export default SettingsLastSavedAt;
