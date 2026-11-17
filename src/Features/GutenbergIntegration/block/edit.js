/** Authors can edit protected blocks freely; the frontend enforces access. */
import {
  InspectorControls,
  useBlockProps,
  useInnerBlocksProps,
} from "@wordpress/block-editor";
import { useEffect } from "@wordpress/element";
import { PanelBody, Notice, ToggleControl } from "@wordpress/components";
import { __ } from "@wordpress/i18n";
import AccessRuleSections, { AdminAccessSection } from "@/components/ContentGate/AccessRuleSections";
import LegacyAccessNotice from "@/components/ContentGate/LegacyAccessNotice";
import { isLegacyAccess, normalizeAccessRecord } from "@/components/ContentGate/restrictionCompatibility";
import RestrictionMessageField from "@/components/ContentGate/RestrictionMessageField";

const cfg = window.ArraySubsGutenberg || {};
const STATUS_OPTIONS = cfg.statuses || [];
const ROLE_OPTIONS = cfg.roles || [];

export default function Edit({ attributes, setAttributes }) {
  // Parsed blocks already have a version from the raw-attribute parser filter.
  // An inserted block has no saved record: stamp the current format explicitly.
  const explicitOldMode = ["mode", "visShow", "visFallback", "legacy"].some(
    (key) => attributes[key] !== undefined,
  );
  const config = normalizeAccessRecord({
    ...attributes,
    accessVersion: attributes.accessVersion ?? (explicitOldMode ? 1 : 2),
  }, "gutenberg");
  const legacy = isLegacyAccess(config, "gutenberg");
  const enabled = config.enabled;
  const legacyVisibility = legacy && config.legacy.mode === "visibility";

  useEffect(() => {
    if (attributes.accessVersion === undefined) {
      setAttributes({
        accessVersion: config.accessVersion,
        enabled: config.enabled,
        useDefaultMessage: config.useDefaultMessage,
        ...(legacy ? { legacy: config.legacy } : {}),
      });
    }
  }, [attributes.accessVersion, setAttributes, config.accessVersion, config.enabled, config.useDefaultMessage, legacy]);
  const blockProps = useBlockProps({
    className: `arraysubs-restricted-container${enabled ? " is-restricted" : ""}`,
  });
  const { children: innerChildren, ...innerWrapperProps } = useInnerBlocksProps(
    blockProps,
    { templateLock: false },
  );

  return (
    <>
      <InspectorControls>
        <PanelBody title={__("ArraySubs Content Restrictions", "arraysubs")} initialOpen={true}>
          <ToggleControl
            __nextHasNoMarginBottom
            label={__("Restrict access to this content", "arraysubs")}
            help={__("When off, these blocks are shown without this restriction.", "arraysubs")}
            checked={enabled}
            onChange={(value) => setAttributes({ enabled: value })}
          />
        </PanelBody>
        {enabled && (
          <>
            {legacy ? (
              <>
                <LegacyAccessNotice config={config} update={setAttributes} statusOptions={STATUS_OPTIONS} roleOptions={ROLE_OPTIONS} Section={PanelBody} />
                <AdminAccessSection config={config} update={setAttributes} Section={PanelBody} />
              </>
            ) : (
            <AccessRuleSections
              config={config}
              update={setAttributes}
              statusOptions={STATUS_OPTIONS}
              roleOptions={ROLE_OPTIONS}
              Section={PanelBody}
            />
            )}
            <PanelBody title={__("How denied access is handled", "arraysubs")} initialOpen={true}>
              <p className="arraysubs-control-note">
                {__("The protected blocks are replaced with a message.", "arraysubs")}
              </p>
              {legacyVisibility ? (
                <p>{__("The saved visibility fallback is preserved above. Review and convert the access rules to use the shared default/custom message controls.", "arraysubs")}</p>
              ) : (
              <RestrictionMessageField
                config={config}
                update={setAttributes}
                contentGateUrl={cfg.contentGateUrl}
              />
              )}
            </PanelBody>
          </>
        )}
      </InspectorControls>
      <div {...innerWrapperProps}>
        <Notice status="info" isDismissible={false} className="arraysubs-editor-badge">
          {enabled
            ? __("Restricted on the frontend by your access rules. The editor always shows these blocks.", "arraysubs")
            : __("Restriction is off. These blocks are visible to everyone.", "arraysubs")}
        </Notice>
        {innerChildren}
      </div>
    </>
  );
}
