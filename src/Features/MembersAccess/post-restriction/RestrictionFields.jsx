/** Per-post content access rules and whole-page denial behavior. */
import {
  Notice,
  SelectControl,
  TextControl,
  ToggleControl,
} from "@wordpress/components";
import { __ } from "@wordpress/i18n";
import { AsyncIdCombobox } from "@libs/access-controls";
import AccessRuleSections, {
  AccessSection,
  AdminAccessSection,
} from "@/components/ContentGate/AccessRuleSections";
import LegacyAccessNotice from "@/components/ContentGate/LegacyAccessNotice";
import { isLegacyAccess } from "@/components/ContentGate/restrictionCompatibility";
import RestrictionMessageField from "@/components/ContentGate/RestrictionMessageField";
import {
  CONTENT_GATE_URL,
  DEFAULT_MESSAGE,
  ROLE_OPTIONS,
  STATUS_OPTIONS,
  warningFor,
} from "./config";

function DeniedSection({ config, set, update }) {
  return (
    <AccessSection
      title={__("How denied access is handled", "arraysubs")}
      className="arraysubs-restriction-fields__section--denied"
    >
      <SelectControl
        __next40pxDefaultSize
        __nextHasNoMarginBottom
        label={__("What Should Happen", "arraysubs")}
        value={config.deniedAction}
        help={config.deniedAction === "redirect"
          ? __("The visitor is sent to the destination below.", "arraysubs")
          : __("The visitor stays on this page and the content is replaced with a message.", "arraysubs")}
        options={[
          { label: __("Show a message instead of the content", "arraysubs"), value: "message" },
          { label: __("Redirect to another page", "arraysubs"), value: "redirect" },
        ]}
        onChange={set("deniedAction")}
      />
      {config.deniedAction === "message" && (
        <RestrictionMessageField
          config={config}
          update={update}
          contentGateUrl={CONTENT_GATE_URL}
          placeholder={DEFAULT_MESSAGE}
        />
      )}
      {config.deniedAction === "redirect" && (
        <>
          <SelectControl
            __next40pxDefaultSize
            __nextHasNoMarginBottom
            label={__("Redirect Destination", "arraysubs")}
            value={config.redirectType}
            options={[
              { label: __("A page on this site", "arraysubs"), value: "page" },
              { label: __("A custom URL", "arraysubs"), value: "url" },
            ]}
            onChange={set("redirectType")}
          />
          {config.redirectType === "page" && (
            <AsyncIdCombobox
              label={__("Page", "arraysubs")}
              help={__("Search published pages and choose where denied visitors land.", "arraysubs")}
              type="posts"
              query={{ post_type: "page" }}
              value={config.redirectPageId}
              onChange={(id, label) => update({ redirectPageId: id, redirectPageLabel: label })}
              onResolveLabel={(label) => {
                if (label && label !== config.redirectPageLabel) {
                  update({ redirectPageLabel: label });
                }
              }}
            />
          )}
          {config.redirectType === "url" && (
            <TextControl
              __next40pxDefaultSize
              __nextHasNoMarginBottom
              type="url"
              label={__("Redirect URL", "arraysubs")}
              help={__("Full URL including https://. Internal and external addresses both work.", "arraysubs")}
              value={config.redirectUrl}
              placeholder="https://example.com/pricing"
              onChange={set("redirectUrl")}
            />
          )}
        </>
      )}
    </AccessSection>
  );
}

export default function RestrictionFields({ config, update }) {
  const set = (key) => (value) => update({ [key]: value });
  const warning = warningFor(config);

  return (
    <div className="arraysubs-restriction-fields">
      <ToggleControl
        __nextHasNoMarginBottom
        label={__("Restrict access to this content", "arraysubs")}
        help={__("When off, the settings below are ignored and Members Access rules apply.", "arraysubs")}
        checked={!!config.enabled}
        onChange={set("enabled")}
      />
      {!!warning && (
        <Notice status="warning" isDismissible={false}>{warning}</Notice>
      )}
      {!!config.enabled && (
        <>
          <Notice status="info" isDismissible={false}>
            {__("This restriction has the highest priority for this content. While active, it overrides Shop Access, URL, Post Types, and Comments rules, including their denied actions and archive behavior. URL and Post Types overlaps are listed under Audits → Access-Rule Conflicts.", "arraysubs")}
          </Notice>
          {isLegacyAccess(config) ? (
            <>
              <LegacyAccessNotice config={config} update={update} statusOptions={STATUS_OPTIONS} roleOptions={ROLE_OPTIONS} />
              <AdminAccessSection config={config} update={update} />
            </>
          ) : (
          <AccessRuleSections
            config={config}
            update={update}
            statusOptions={STATUS_OPTIONS}
            roleOptions={ROLE_OPTIONS}
          />
          )}
          <DeniedSection config={config} set={set} update={update} />
        </>
      )}
    </div>
  );
}
