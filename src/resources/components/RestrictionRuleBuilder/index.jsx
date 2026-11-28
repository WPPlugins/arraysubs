/**
 * RestrictionRuleBuilder - Main Component
 *
 * A reusable rule builder component for restriction rules with conditions and actions
 *
 * @package ArraySubs
 */

import React, { useEffect, useState } from "react";
import { createPortal } from "react-dom";
import { __, sprintf } from "@wordpress/i18n";
import { getCurrencyAffix } from "@libs/money";
import {
  DndContext,
  DragOverlay,
  KeyboardSensor,
  PointerSensor,
  closestCenter,
  defaultDropAnimationSideEffects,
  pointerWithin,
  useSensor,
  useSensors,
} from "@dnd-kit/core";
import {
  SortableContext,
  arrayMove,
  sortableKeyboardCoordinates,
  verticalListSortingStrategy,
} from "@dnd-kit/sortable";
import {
  Plus,
  GripVertical,
  ChevronUp,
  ChevronDown,
  ChevronRight,
  Trash2,
  Copy,
} from "lucide-react";
import ConditionBuilder from "./ConditionBuilder";
import ScheduleFields from "./ScheduleFields";
import SortableRule, { ruleSortingTransition } from "./SortableRule";
import RuleFlowEditor from "./RuleFlowEditor";
import { useConfirm } from "@libs/confirm-dialog";
import "./styles.scss";

export { withConditionIds } from "./conditionIds";

const restrictRuleDragToVerticalAxis = ({ transform }) => ({
  ...transform,
  x: 0,
});
const ruleDragModifiers = [restrictRuleDragToVerticalAxis];
const ruleCollisionDetection = (args) => {
  const pointerCollisions = pointerWithin(args);
  return pointerCollisions.length ? pointerCollisions : closestCenter(args);
};
const ruleDropAnimation = {
  ...ruleSortingTransition,
  sideEffects: defaultDropAnimationSideEffects({
    styles: { active: { opacity: "0.35" } },
  }),
};

/**
 * Default condition types available for all tabs
 */
const comparisonOperators = [
  { value: ">=", label: __("At least", "arraysubs") },
  { value: ">", label: __("More than", "arraysubs") },
  { value: "=", label: __("Equal to", "arraysubs") },
  { value: "<", label: __("Less than", "arraysubs") },
  { value: "<=", label: __("At most", "arraysubs") },
];

export const defaultConditionTypes = [
  {
    value: "lifetime_spent",
    label: __("Lifetime Purchase Amount", "arraysubs"),
    fields: [
      {
        name: "operator",
        type: "select",
        label: __("Operator", "arraysubs"),
        options: comparisonOperators,
        defaultValue: ">=",
      },
      {
        name: "amount",
        type: "number",
        label: __("Amount", "arraysubs"),
        // Store currency symbol on WooCommerce's side; read at render time.
        get prefix() {
          return getCurrencyAffix().prefix;
        },
        get suffix() {
          return getCurrencyAffix().suffix;
        },
        defaultValue: 100,
      },
    ],
  },
  {
    value: "purchased_product",
    label: __("Purchased Product", "arraysubs"),
    fields: [
      {
        name: "product_ids",
        type: "ajax_select",
        label: __("Products", "arraysubs"),
        endpoint: "products",
        multiple: true,
        placeholder: __("Search products...", "arraysubs"),
      },
    ],
  },
  {
    value: "purchased_variation",
    label: __("Purchased Variation", "arraysubs"),
    fields: [
      {
        name: "variation_ids",
        type: "ajax_select",
        label: __("Variations", "arraysubs"),
        endpoint: "variations",
        multiple: true,
        placeholder: __("Search variations...", "arraysubs"),
      },
    ],
  },
  {
    value: "purchased_from_group",
    label: __("Purchased from Category/Tag", "arraysubs"),
    fields: [
      {
        name: "taxonomy",
        type: "ajax_select",
        label: __("Taxonomy", "arraysubs"),
        endpoint: "taxonomies",
        placeholder: __("Select taxonomy...", "arraysubs"),
      },
      {
        name: "term_ids",
        type: "ajax_select",
        label: __("Terms", "arraysubs"),
        endpoint: "terms",
        dependsOn: "taxonomy",
        multiple: true,
        placeholder: __("Select terms...", "arraysubs"),
      },
    ],
  },
  {
    value: "subscription_status",
    label: __("Subscription Status", "arraysubs"),
    fields: [
      {
        name: "statuses",
        type: "multi_select",
        label: __("Statuses", "arraysubs"),
        multiple: true,
        defaultValue: ["active", "trial"],
        options: [
          { value: "active", label: __("Active", "arraysubs") },
          { value: "trial", label: __("Trial", "arraysubs") },
          { value: "paused", label: __("Paused", "arraysubs") },
          { value: "on-hold", label: __("On Hold", "arraysubs") },
          { value: "pending", label: __("Pending", "arraysubs") },
          { value: "cancelled", label: __("Cancelled", "arraysubs") },
          { value: "expired", label: __("Expired", "arraysubs") },
        ],
      },
    ],
  },
  {
    value: "has_active_subscription",
    label: __("Has Active Subscription", "arraysubs"),
    fields: [
      {
        name: "product_ids",
        type: "ajax_select",
        label: __("Products", "arraysubs"),
        endpoint: "products?product_type=subscription",
        multiple: true,
        placeholder: __("Any subscription (leave empty)", "arraysubs"),
      },
    ],
  },
  {
    value: "has_subscription_variation",
    label: __("Has Subscription Variation", "arraysubs"),
    fields: [
      {
        name: "variation_ids",
        type: "ajax_select",
        label: __("Variations", "arraysubs"),
        endpoint: "variations?product_type=subscription",
        multiple: true,
        placeholder: __("Search variations...", "arraysubs"),
      },
    ],
  },
  {
    value: "user_login_status",
    label: __("User Login Status", "arraysubs"),
    fields: [
      {
        name: "login_status",
        type: "select",
        label: __("Login status", "arraysubs"),
        options: [
          { value: "logged_in", label: __("Logged in", "arraysubs") },
          { value: "logged_out", label: __("Not logged in", "arraysubs") },
        ],
        defaultValue: "logged_in",
      },
    ],
  },
  {
    value: "has_not_subscription",
    label: __("Has NOT Subscription", "arraysubs"),
    fields: [
      {
        name: "product_ids",
        type: "ajax_select",
        label: __("Products", "arraysubs"),
        endpoint: "products?product_type=subscription",
        multiple: true,
        placeholder: __("Any subscription (leave empty)", "arraysubs"),
      },
    ],
  },
  {
    value: "has_not_subscription_variation",
    label: __("Has NOT Subscription Variation", "arraysubs"),
    fields: [
      {
        name: "variation_ids",
        type: "ajax_select",
        label: __("Variations", "arraysubs"),
        endpoint: "variations?product_type=subscription",
        multiple: true,
        placeholder: __("Search variations...", "arraysubs"),
      },
    ],
  },
  {
    value: "feature_value",
    label: __("Feature Value (Feature Manager)", "arraysubs"),
    fields: [
      {
        name: "feature_key",
        type: "ajax_select",
        label: __("Feature", "arraysubs"),
        endpoint: "features",
        placeholder: __("Select feature...", "arraysubs"),
      },
      {
        name: "operator",
        type: "select",
        label: __("Operator", "arraysubs"),
        options: comparisonOperators,
        defaultValue: ">=",
      },
      {
        name: "value",
        type: "number",
        label: __("Value", "arraysubs"),
        defaultValue: 1,
      },
      {
        name: "aggregation",
        type: "select",
        label: __("Aggregation", "arraysubs"),
        options: [
          { value: "sum", label: __("Sum", "arraysubs") },
          { value: "max", label: __("Max", "arraysubs") },
          { value: "any", label: __("Any", "arraysubs") },
        ],
        defaultValue: "sum",
      },
    ],
  },
  {
    value: "user_role",
    label: __("User Role", "arraysubs"),
    fields: [
      {
        name: "roles",
        type: "ajax_select",
        label: __("Roles", "arraysubs"),
        endpoint: "roles",
        multiple: true,
        placeholder: __("Select roles...", "arraysubs"),
      },
    ],
  },
];

/**
 * RestrictionRuleBuilder Component
 *
 * @param {Object} props Component props
 * @param {Array} props.rules Current rules array; load saved rules through withConditionIds()
 * @param {Function} props.onChange Callback when rules change
 * @param {string} props.ruleType Type of rule (role_mapping, url, cpt, downloads)
 * @param {Array} props.conditionTypes Available condition types
 * @param {Function} props.renderActionFields Render function for action fields
 * @param {Function} props.renderTargetFields Render function for target fields (optional)
 * @param {boolean} props.targetAfterConditions Whether to show target fields after conditions
 * @param {Function} props.getDefaultRule Function that returns default rule object
 * @param {string} props.ruleLabel Label for rules (e.g., "Role Mapping Rule")
 * @param {boolean} props.showSchedule Whether to show schedule/dripping fields (default: false)
 * @param {boolean} props.accessRule Whether actions apply when access is denied
 * @param {boolean} props.flowEditor Use the split rule list and flow editor
 * @param {React.ReactNode} props.sidebarContent Help content above the flow editor's rule list
 */
const RestrictionRuleBuilder = ({
  rules = [],
  onChange,
  ruleType = "role_mapping",
  conditionTypes = defaultConditionTypes,
  renderActionFields,
  renderTargetFields,
  targetAfterConditions = false,
  getDefaultRule,
  ruleLabel = __("Rule", "arraysubs"),
  showSchedule = false,
  accessRule = false,
  flowEditor = false,
  sidebarContent,
}) => {
  // Track collapsed state for each rule
  const [collapsedRules, setCollapsedRules] = useState({});
  const [activeRuleId, setActiveRuleId] = useState(null);
  const [reducedMotion, setReducedMotion] = useState(
    () => window.matchMedia("(prefers-reduced-motion: reduce)").matches,
  );
  const { confirm, confirmDialog } = useConfirm();

  useEffect(() => {
    const preference = window.matchMedia("(prefers-reduced-motion: reduce)");
    const updatePreference = () => setReducedMotion(preference.matches);
    preference.addEventListener("change", updatePreference);
    return () => preference.removeEventListener("change", updatePreference);
  }, []);

  const sensors = useSensors(
    useSensor(PointerSensor, { activationConstraint: { distance: 6 } }),
    useSensor(KeyboardSensor, {
      coordinateGetter: sortableKeyboardCoordinates,
      scrollBehavior: reducedMotion ? "auto" : "smooth",
    }),
  );
  const ruleIds = rules.map((rule) => rule.id);
  const activeRule = rules.find((rule) => rule.id === activeRuleId);
  const getRuleName = (id) =>
    rules.find((rule) => rule.id === id)?.name || ruleLabel;
  const getRulePosition = (id) => ruleIds.indexOf(id) + 1;
  const handleDragEnd = ({ active, over }) => {
    setActiveRuleId(null);
    if (!over || active.id === over.id) return;

    const oldIndex = ruleIds.indexOf(active.id);
    const newIndex = ruleIds.indexOf(over.id);
    if (oldIndex !== -1 && newIndex !== -1) {
      onChange(arrayMove(rules, oldIndex, newIndex));
    }
  };
  const dragAccessibility = {
    screenReaderInstructions: {
      draggable: __(
        "Press Space to pick up a rule. Use the up and down arrow keys to move it, Space to drop it, or Escape to cancel.",
        "arraysubs",
      ),
    },
    announcements: {
      onDragStart: ({ active }) =>
        sprintf(
          /* translators: 1: rule name, 2: current position, 3: total rule count. */ __("Picked up %1$s, position %2$d of %3$d.", "arraysubs"),
          getRuleName(active.id),
          getRulePosition(active.id),
          rules.length,
        ),
      onDragOver: ({ active, over }) =>
        over
          ? sprintf(
              /* translators: 1: rule name, 2: current position, 3: total rule count. */ __("%1$s, position %2$d of %3$d.", "arraysubs"),
              getRuleName(active.id),
              getRulePosition(over.id),
              rules.length,
            )
          : undefined,
      onDragEnd: ({ active, over }) =>
        over
          ? sprintf(
              /* translators: 1: rule name, 2: current position, 3: total rule count. */ __("Dropped %1$s at position %2$d of %3$d.", "arraysubs"),
              getRuleName(active.id),
              getRulePosition(over.id),
              rules.length,
            )
          : __("Reordering cancelled. Rule order unchanged.", "arraysubs"),
      onDragCancel: () =>
        __("Reordering cancelled. Rule order unchanged.", "arraysubs"),
    },
  };

  /**
   * Toggle rule collapsed state
   */
  const toggleCollapsed = (ruleId) => {
    setCollapsedRules((prev) => ({
      ...prev,
      [ruleId]: !prev[ruleId],
    }));
  };

  /**
   * Generate unique rule ID
   */
  const generateRuleId = () =>
    `rule_${Date.now()}_${Math.random().toString(36).substr(2, 9)}`;

  /**
   * Add a new rule
   */
  const addRule = () => {
    const defaultRule = getDefaultRule
      ? getDefaultRule()
      : {
          id: generateRuleId(),
          enabled: true,
          name: `${__("New", "arraysubs")} ${ruleLabel}`,
          conditions: {
            logic: "and",
            rules: [],
          },
        };

    if (!defaultRule.id) {
      defaultRule.id = generateRuleId();
    }

    onChange([...rules, defaultRule]);
    return defaultRule.id;
  };

  /**
   * Update a rule
   */
  const updateRule = (ruleId, updates) => {
    onChange(
      rules.map((rule) =>
        rule.id === ruleId ? { ...rule, ...updates } : rule,
      ),
    );
  };

  /**
   * Delete a rule
   */
  const deleteRule = async (ruleId) => {
    const ok = await confirm({
      title: __("Delete Rule", "arraysubs"),
      message: __("Are you sure you want to delete this rule?", "arraysubs"),
      confirmText: __("Delete", "arraysubs"),
      variant: "danger",
    });
    if (!ok) return;
    onChange(rules.filter((rule) => rule.id !== ruleId));
  };

  /**
   * Duplicate a rule
   */
  const duplicateRule = (rule) => {
    const newRule = {
      ...JSON.parse(JSON.stringify(rule)),
      id: generateRuleId(),
      name: `${rule.name} (${__("Copy", "arraysubs")})`,
    };

    const ruleIndex = rules.findIndex((r) => r.id === rule.id);
    const newRules = [...rules];
    newRules.splice(ruleIndex + 1, 0, newRule);
    onChange(newRules);
    return newRule.id;
  };

  /**
   * Move rule up
   */
  const moveRuleUp = (index) => {
    if (index === 0) return;
    const newRules = [...rules];
    [newRules[index - 1], newRules[index]] = [
      newRules[index],
      newRules[index - 1],
    ];
    onChange(newRules);
  };

  /**
   * Move rule down
   */
  const moveRuleDown = (index) => {
    if (index === rules.length - 1) return;
    const newRules = [...rules];
    [newRules[index], newRules[index + 1]] = [
      newRules[index + 1],
      newRules[index],
    ];
    onChange(newRules);
  };

  /**
   * Toggle rule enabled status
   */
  const toggleRuleEnabled = (ruleId) => {
    updateRule(ruleId, {
      enabled: !rules.find((r) => r.id === ruleId)?.enabled,
    });
  };

  /**
   * Update conditions for a rule
   */
  const updateConditions = (ruleId, conditions) => {
    updateRule(ruleId, { conditions });
  };

  if (flowEditor) {
    return (
      <div className="arraysubs-rule-builder">
        <DndContext
          sensors={sensors}
          collisionDetection={ruleCollisionDetection}
          modifiers={ruleDragModifiers}
          accessibility={dragAccessibility}
          autoScroll={{ acceleration: 5, threshold: { x: 0, y: 0.12 } }}
          onDragStart={({ active }) => setActiveRuleId(active.id)}
          onDragCancel={() => setActiveRuleId(null)}
          onDragEnd={handleDragEnd}
        >
          <RuleFlowEditor
            rules={rules}
            ruleType={ruleType}
            ruleLabel={ruleLabel}
            conditionTypes={conditionTypes}
            sidebarContent={sidebarContent}
            renderTargetFields={renderTargetFields}
            renderActionFields={renderActionFields}
            showSchedule={showSchedule}
            accessRule={accessRule}
            reducedMotion={reducedMotion}
            onAdd={addRule}
            onUpdate={updateRule}
            onDelete={deleteRule}
            onDuplicate={duplicateRule}
            onMoveUp={moveRuleUp}
            onMoveDown={moveRuleDown}
            onToggle={toggleRuleEnabled}
          />
          {createPortal(
            <DragOverlay
              adjustScale={false}
              zIndex={100000}
              dropAnimation={reducedMotion ? null : ruleDropAnimation}
            >
              {activeRule && (
                <div
                  className="arraysubs-rule-builder__drag-preview"
                  aria-hidden="true"
                >
                  <GripVertical size={16} />
                  <strong>{activeRule.name || ruleLabel}</strong>
                  <span>{ruleLabel}</span>
                </div>
              )}
            </DragOverlay>,
            document.body,
          )}
        </DndContext>
        {confirmDialog}
      </div>
    );
  }

  return (
    <div className="arraysubs-rule-builder">
      {/* Rules List */}
      {rules.length > 0 ? (
        <DndContext
          sensors={sensors}
          collisionDetection={ruleCollisionDetection}
          modifiers={ruleDragModifiers}
          accessibility={dragAccessibility}
          autoScroll={{ acceleration: 5, threshold: { x: 0, y: 0.12 } }}
          onDragStart={({ active }) => setActiveRuleId(active.id)}
          onDragCancel={() => setActiveRuleId(null)}
          onDragEnd={handleDragEnd}
        >
          <SortableContext
            items={ruleIds}
            strategy={verticalListSortingStrategy}
          >
            <div className="arraysubs-rule-builder__rules">
              {rules.map((rule, index) => {
                const isCollapsed = collapsedRules[rule.id] ?? false;
                const targetSection = !isCollapsed && renderTargetFields && (
                  <div className="arraysubs-rule-builder__section arraysubs-rule-builder__section--target">
                    <div className="arraysubs-rule-builder__section-header">
                      <span className="arraysubs-rule-builder__section-label">
                        {__("TARGET", "arraysubs")}
                      </span>
                    </div>
                    <div className="arraysubs-rule-builder__section-content">
                      {renderTargetFields(rule, (updates) =>
                        updateRule(rule.id, updates),
                      )}
                    </div>
                  </div>
                );

                return (
                  <SortableRule
                    key={rule.id}
                    id={rule.id}
                    reducedMotion={reducedMotion}
                    className={`arraysubs-rule-builder__rule ${
                      !rule.enabled
                        ? "arraysubs-rule-builder__rule--disabled"
                        : ""
                    } ${
                      isCollapsed
                        ? "arraysubs-rule-builder__rule--collapsed"
                        : ""
                    }`}
                  >
                    {(dragHandleProps) => (
                      <>
                        {/* Rule Header */}
                        <div className="arraysubs-rule-builder__rule-header">
                          <button
                            type="button"
                            className="arraysubs-rule-builder__rule-drag"
                            {...dragHandleProps}
                            disabled={rules.length < 2}
                            aria-label={sprintf(
                              /* translators: %s: rule or item name. */ __("Drag to reorder %s", "arraysubs"),
                              rule.name || ruleLabel,
                            )}
                            title={__(
                              "Drag to reorder. Use Space and arrow keys with a keyboard.",
                              "arraysubs",
                            )}
                          >
                            <GripVertical size={16} aria-hidden="true" />
                          </button>

                          {/* Collapse indicator */}
                          <button
                            type="button"
                            className="arraysubs-rule-builder__collapse-btn"
                            onClick={() => toggleCollapsed(rule.id)}
                            title={
                              isCollapsed
                                ? __("Expand", "arraysubs")
                                : __("Collapse", "arraysubs")
                            }
                          >
                            <ChevronRight
                              size={18}
                              className={`arraysubs-rule-builder__collapse-icon ${
                                !isCollapsed
                                  ? "arraysubs-rule-builder__collapse-icon--expanded"
                                  : ""
                              }`}
                            />
                          </button>

                          <label
                            className="arraysubs-rule-builder__rule-toggle"
                            onClick={(e) => e.stopPropagation()}
                          >
                            <input
                              type="checkbox"
                              checked={rule.enabled !== false}
                              onChange={() => toggleRuleEnabled(rule.id)}
                            />
                            <span className="arraysubs-rule-builder__toggle-slider" />
                          </label>

                          <span className="arraysubs-rule-builder__rule-number">
                            #{index + 1}
                          </span>

                          <div
                            className="arraysubs-rule-builder__rule-info"
                            onClick={(e) => e.stopPropagation()}
                          >
                            <input
                              type="text"
                              className="arraysubs-rule-builder__rule-name"
                              value={rule.name || ""}
                              onChange={(e) =>
                                updateRule(rule.id, { name: e.target.value })
                              }
                              placeholder={__("Rule name", "arraysubs")}
                            />
                          </div>

                          {/* Clickable area to collapse/expand */}
                          <div
                            className="arraysubs-rule-builder__rule-collapse-area"
                            onClick={() => toggleCollapsed(rule.id)}
                            title={
                              isCollapsed
                                ? __("Click to expand", "arraysubs")
                                : __("Click to collapse", "arraysubs")
                            }
                          />

                          <div
                            className="arraysubs-rule-builder__rule-actions"
                            onClick={(e) => e.stopPropagation()}
                          >
                            <button
                              type="button"
                              className="arraysubs-rule-builder__action-btn"
                              onClick={() => moveRuleUp(index)}
                              disabled={index === 0}
                              title={__("Move up", "arraysubs")}
                            >
                              <ChevronUp size={16} />
                            </button>
                            <button
                              type="button"
                              className="arraysubs-rule-builder__action-btn"
                              onClick={() => moveRuleDown(index)}
                              disabled={index === rules.length - 1}
                              title={__("Move down", "arraysubs")}
                            >
                              <ChevronDown size={16} />
                            </button>
                            <button
                              type="button"
                              className="arraysubs-rule-builder__action-btn"
                              onClick={() => duplicateRule(rule)}
                              title={__("Duplicate", "arraysubs")}
                            >
                              <Copy size={16} />
                            </button>
                            <button
                              type="button"
                              className="arraysubs-rule-builder__action-btn arraysubs-rule-builder__action-btn--delete"
                              onClick={() => deleteRule(rule.id)}
                              title={__("Delete", "arraysubs")}
                            >
                              <Trash2 size={16} />
                            </button>
                          </div>
                        </div>

                        {/* Rule Body - collapsible */}
                        {!isCollapsed && (
                          <div className="arraysubs-rule-builder__rule-body">
                            {/* Target Fields (optional - e.g., URL pattern, post type) */}
                            {!targetAfterConditions && targetSection}

                            {/* Conditions (IF) */}
                            <div className="arraysubs-rule-builder__section arraysubs-rule-builder__section--conditions">
                              <div className="arraysubs-rule-builder__section-header">
                                <span className="arraysubs-rule-builder__section-label">
                                  {accessRule
                                    ? __("ALLOW ACCESS", "arraysubs")
                                    : __("IF", "arraysubs")}
                                </span>
                                <span className="arraysubs-rule-builder__section-hint">
                                  {accessRule
                                    ? __(
                                        "When these conditions are met",
                                        "arraysubs",
                                      )
                                    : __(
                                        "User meets these conditions",
                                        "arraysubs",
                                      )}
                                </span>
                              </div>
                              <div className="arraysubs-rule-builder__section-content">
                                <ConditionBuilder
                                  conditions={
                                    rule.conditions || {
                                      logic: "and",
                                      rules: [],
                                    }
                                  }
                                  onChange={(conditions) =>
                                    updateConditions(rule.id, conditions)
                                  }
                                  conditionTypes={conditionTypes}
                                />
                              </div>
                            </div>

                            {targetAfterConditions && targetSection}

                            {/* Actions (THEN) */}
                            {renderActionFields && (
                              <div className="arraysubs-rule-builder__section arraysubs-rule-builder__section--actions">
                                <div className="arraysubs-rule-builder__section-header">
                                  <span className="arraysubs-rule-builder__section-label">
                                    {accessRule
                                      ? __("WHEN DENIED", "arraysubs")
                                      : __("THEN", "arraysubs")}
                                  </span>
                                  <span className="arraysubs-rule-builder__section-hint">
                                    {accessRule
                                      ? __(
                                          "Apply this outcome when access is denied",
                                          "arraysubs",
                                        )
                                      : __("Apply these actions", "arraysubs")}
                                  </span>
                                </div>
                                <div className="arraysubs-rule-builder__section-content">
                                  {renderActionFields(rule, (updates) =>
                                    updateRule(rule.id, updates),
                                  )}
                                </div>
                              </div>
                            )}

                            {/* Schedule (Content Dripping) */}
                            {showSchedule && (
                              <div className="arraysubs-rule-builder__section arraysubs-rule-builder__section--schedule">
                                <div className="arraysubs-rule-builder__section-header">
                                  <span className="arraysubs-rule-builder__section-label">
                                    {__("SCHEDULE", "arraysubs")}
                                  </span>
                                  <span className="arraysubs-rule-builder__section-hint">
                                    {__(
                                      "Delay access after subscription starts",
                                      "arraysubs",
                                    )}
                                  </span>
                                </div>
                                <div className="arraysubs-rule-builder__section-content">
                                  <ScheduleFields
                                    rule={rule}
                                    updateRule={(updates) =>
                                      updateRule(rule.id, updates)
                                    }
                                  />
                                </div>
                              </div>
                            )}
                          </div>
                        )}
                      </>
                    )}
                  </SortableRule>
                );
              })}
            </div>
          </SortableContext>
          {createPortal(
            <DragOverlay
              adjustScale={false}
              style={{ height: "auto" }}
              zIndex={100000}
              transition={(event) =>
                event?.type === "keydown" && !reducedMotion
                  ? `transform ${ruleSortingTransition.duration}ms ${ruleSortingTransition.easing}`
                  : undefined
              }
              dropAnimation={reducedMotion ? null : ruleDropAnimation}
            >
              {activeRule && (
                <div
                  className="arraysubs-rule-builder__drag-preview"
                  aria-hidden="true"
                >
                  <GripVertical size={16} />
                  <strong>{activeRule.name || ruleLabel}</strong>
                  <span>{ruleLabel}</span>
                </div>
              )}
            </DragOverlay>,
            document.body,
          )}
        </DndContext>
      ) : (
        <div className="arraysubs-rule-builder__empty">
          <p>{__("No rules configured yet.", "arraysubs")}</p>
        </div>
      )}

      {/* Add Rule Button */}
      <div className="arraysubs-rule-builder__add">
        <button type="button" className="button" onClick={addRule}>
          <Plus size={16} />
          {__("Add New Rule", "arraysubs")}
        </button>
      </div>

      {confirmDialog}
    </div>
  );
};

export default RestrictionRuleBuilder;
