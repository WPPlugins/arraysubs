/**
 * ConditionBuilder Component
 *
 * Builds condition list with AND/OR logic
 * Supports ONE level of grouping (flat > group, no nested groups)
 *
 * @package ArraySubs
 */

import React from "react";
import { __ } from "@wordpress/i18n";
import { Plus, FolderPlus, Layers, Trash2 } from "lucide-react";
import ConditionRow from "./ConditionRow";
import { createConditionId } from "./conditionIds";
import { normalizeConditionLogic } from "./conditionLogic";

/**
 * ConditionBuilder Component
 *
 * @param {Object} props Component props
 * @param {Object} props.conditions Current conditions object { logic: 'and'|'or', rules: [] }; every rule needs a unique `id`
 * @param {Function} props.onChange Callback when conditions change
 * @param {Array} props.conditionTypes Available condition types
 * @param {boolean} props.isNested Whether this is inside a group (prevents further nesting)
 * @param {Function} props.onRemoveGroup Remove this group from its parent
 */
const ConditionBuilder = ({
  conditions = { logic: "and", rules: [] },
  onChange,
  conditionTypes = [],
  isNested = false,
  onRemoveGroup,
}) => {
  const { rules = [] } = conditions;
  const logic = normalizeConditionLogic(conditions.logic);

  /**
   * Update the logic operator (AND/OR)
   */
  const updateLogic = (newLogic) => {
    onChange({ ...conditions, logic: newLogic });
  };

  /**
   * Add a new condition rule
   */
  const addCondition = () => {
    const firstType = conditionTypes[0];
    const newRule = {
      id: createConditionId("cond"),
      type: firstType?.value || "lifetime_spent",
    };

    // Set default values from the field definitions
    if (firstType?.fields) {
      firstType.fields.forEach((field) => {
        if (field.defaultValue !== undefined) {
          newRule[field.name] = field.defaultValue;
        } else if (field.multiple) {
          newRule[field.name] = [];
        } else {
          newRule[field.name] = "";
        }
      });
    }

    onChange({
      ...conditions,
      rules: [...rules, newRule],
    });
  };

  /**
   * Add a new condition group (only at top level)
   */
  const addGroup = () => {
    if (isNested) return; // Prevent nested groups

    const newGroup = {
      id: createConditionId("group"),
      type: "group",
      logic: "or", // Default to OR for groups (common use case)
      rules: [],
    };

    onChange({
      ...conditions,
      rules: [...rules, newGroup],
    });
  };

  /**
   * Update a specific rule
   */
  const updateRule = (ruleId, updates) => {
    onChange({
      ...conditions,
      rules: rules.map((rule) =>
        rule.id === ruleId ? { ...rule, ...updates } : rule,
      ),
    });
  };

  /**
   * Update a group's conditions
   */
  const updateGroupConditions = (groupId, newConditions) => {
    onChange({
      ...conditions,
      rules: rules.map((rule) =>
        rule.id === groupId ? { ...rule, ...newConditions } : rule,
      ),
    });
  };

  /**
   * Delete a rule
   */
  const deleteRule = (ruleId) => {
    onChange({
      ...conditions,
      rules: rules.filter((rule) => rule.id !== ruleId),
    });
  };

  return (
    <div
      className={`arraysubs-condition-builder${isNested ? " arraysubs-condition-builder--nested" : ""}`}
    >
      <div className="arraysubs-condition-builder__header">
        <div className="arraysubs-condition-builder__heading">
          <span className="arraysubs-condition-builder__title">
            {isNested && <Layers size={15} aria-hidden="true" />}
            {isNested
              ? __("Condition group", "arraysubs")
              : __("Match conditions", "arraysubs")}
          </span>
          <div
            className="arraysubs-condition-builder__logic-toggle"
            role="group"
            aria-label={isNested
              ? __("Group matching", "arraysubs")
              : __("Condition matching", "arraysubs")}
          >
            <button
              type="button"
              aria-pressed={logic === "and"}
              onClick={() => updateLogic("and")}
            >
              {__("All", "arraysubs")}
            </button>
            <button
              type="button"
              aria-pressed={logic === "or"}
              onClick={() => updateLogic("or")}
            >
              {__("Any", "arraysubs")}
            </button>
          </div>
          {isNested && (
            <button
              type="button"
              className="arraysubs-condition-builder__remove-group"
              onClick={onRemoveGroup}
              aria-label={__("Remove group", "arraysubs")}
              title={__("Remove group", "arraysubs")}
            >
              <Trash2 size={16} aria-hidden="true" />
            </button>
          )}
        </div>
        <p className="arraysubs-condition-builder__hint">
          {isNested
            ? logic === "and"
              ? __("Every condition in this group must match.", "arraysubs")
              : __("At least one condition in this group must match.", "arraysubs")
            : logic === "and"
              ? __("Every condition below must match.", "arraysubs")
              : __("At least one condition below must match.", "arraysubs")}
        </p>
      </div>
      {/* Empty state */}
      {rules.length === 0 ? (
        <div className="arraysubs-condition-builder__empty">
          <p>
            {__(
              "Add a condition to choose who qualifies.",
              "arraysubs",
            )}
          </p>
        </div>
      ) : (
        <>
          {/* Condition Rows */}
          <div className="arraysubs-condition-builder__list">
            {rules.map((rule, index) => (
              <div key={rule.id} className="arraysubs-condition-builder__item">
                {/* Logic separator between rules */}
                {index > 0 && (
                  <div className="arraysubs-condition-builder__separator">
                    <span>{logic === "and" ? __("AND", "arraysubs") : __("OR", "arraysubs")}</span>
                  </div>
                )}

                {/* Group or Condition */}
                {rule.type === "group" ? (
                  <div className="arraysubs-condition-builder__group">
                    {/* Nested ConditionBuilder - no further nesting allowed */}
                    <ConditionBuilder
                      conditions={{ logic: rule.logic, rules: rule.rules }}
                      onChange={(newConditions) =>
                        updateGroupConditions(rule.id, newConditions)
                      }
                      conditionTypes={conditionTypes}
                      isNested={true}
                      onRemoveGroup={() => deleteRule(rule.id)}
                    />
                  </div>
                ) : (
                  <ConditionRow
                    rule={rule}
                    conditionTypes={conditionTypes}
                    onChange={(updates) => updateRule(rule.id, updates)}
                    onDelete={() => deleteRule(rule.id)}
                  />
                )}
              </div>
            ))}
          </div>
        </>
      )}

      {/* Add Buttons */}
      <div className="arraysubs-condition-builder__actions">
        <button type="button" onClick={addCondition}>
          <Plus size={15} aria-hidden="true" />
          {__("Add condition", "arraysubs")}
        </button>
        {/* Only show "Add Group" at top level (not nested) */}
        {!isNested && (
          <button
            type="button"
            className="arraysubs-condition-builder__add-group"
            onClick={addGroup}
          >
            <FolderPlus size={15} aria-hidden="true" />
            {__("Add group", "arraysubs")}
          </button>
        )}
      </div>
    </div>
  );
};

export default ConditionBuilder;
