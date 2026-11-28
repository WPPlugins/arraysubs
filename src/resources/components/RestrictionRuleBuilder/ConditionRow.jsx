/**
 * ConditionRow Component
 *
 * A single condition row with type selector and dynamic fields (inline layout)
 *
 * @package ArraySubs
 */

import React, { useId, useMemo } from "react";
import { __ } from "@wordpress/i18n";
import { Trash2 } from "lucide-react";
import AjaxSelect from "./AjaxSelect";

/**
 * ConditionRow Component
 *
 * @param {Object} props Component props
 * @param {Object} props.rule Current rule data
 * @param {Array} props.conditionTypes Available condition types
 * @param {Function} props.onChange Callback when rule changes
 * @param {Function} props.onDelete Callback when rule should be deleted
 */
const ConditionRow = ({ rule, conditionTypes, onChange, onDelete }) => {
  const fieldId = useId();
  /**
   * Get the current condition type definition
   */
  const currentType = useMemo(() => {
    return (
      conditionTypes.find((t) => t.value === rule.type) || conditionTypes[0]
    );
  }, [rule.type, conditionTypes]);
  const visibleFields = (currentType?.fields || []).filter(
    (field) => !field.dependsOn || rule[field.dependsOn],
  );
  const isComplex = visibleFields.length > 2 ||
    visibleFields.filter((field) => field.type === "ajax_select").length > 1;

  /**
   * Handle type change - reset fields to defaults
   */
  const handleTypeChange = (newType) => {
    const typeConfig = conditionTypes.find((t) => t.value === newType);
    const updates = { type: newType };

    // Set default values for the new type's fields
    if (typeConfig?.fields) {
      typeConfig.fields.forEach((field) => {
        if (field.defaultValue !== undefined) {
          updates[field.name] = field.defaultValue;
        } else if (field.multiple) {
          updates[field.name] = [];
        } else {
          updates[field.name] = "";
        }
      });
    }

    onChange(updates);
  };

  /**
   * Handle field value change
   */
  const handleFieldChange = (fieldName, value) => {
    onChange({ [fieldName]: value });
  };

  /**
   * Render a field inside its labeled column.
   */
  const renderField = (field) => {
    const value = rule[field.name];
    const id = `${fieldId}-${field.name}`;

    switch (field.type) {
      case "select":
        return (
          <select
            id={id}
            value={value || field.defaultValue || ""}
            onChange={(e) => handleFieldChange(field.name, e.target.value)}
            className="arraysubs-condition-row__select"
            title={field.label}
          >
            {field.options?.map((opt) => (
              <option key={opt.value || opt} value={opt.value || opt}>
                {opt.label || opt}
              </option>
            ))}
          </select>
        );

      case "multi_select":
        return (
          <div
            key={field.name}
            className="arraysubs-condition-row__ajax-select"
          >
            <AjaxSelect
              multiple
              options={field.options}
              value={Array.isArray(value) ? value : field.defaultValue || []}
              onChange={(newValue) => handleFieldChange(field.name, newValue)}
              label={field.label}
              labelledBy={`${id}-label`}
              placeholder={field.placeholder || field.label}
            />
            {rule.type === "subscription_status" && Array.isArray(value) && value.length === 0 && (
              <p className="arraysubs-rule-field__help">
                {__("Select a status. With none selected, this condition matches no one.", "arraysubs")}
              </p>
            )}
          </div>
        );

      case "number":
        return (
          <div
            key={field.name}
            className="arraysubs-condition-row__number-input"
          >
            {field.prefix && (
              <span className="arraysubs-condition-row__prefix">
                {field.prefix}
              </span>
            )}
            <input
              id={id}
              type="number"
              value={value ?? field.defaultValue ?? ""}
              onChange={(e) =>
                handleFieldChange(field.name, parseFloat(e.target.value) || 0)
              }
              min={field.min}
              max={field.max}
              step={field.step || 1}
              className="arraysubs-condition-row__input"
              title={field.label}
              placeholder={field.placeholder || field.label}
            />
            {field.suffix && (
              <span className="arraysubs-condition-row__suffix">
                {field.suffix}
              </span>
            )}
          </div>
        );

      case "text":
        return (
          <input
            id={id}
            type="text"
            value={value || ""}
            onChange={(e) => handleFieldChange(field.name, e.target.value)}
            placeholder={field.placeholder || field.label}
            className="arraysubs-condition-row__input arraysubs-condition-row__input--text"
            title={field.label}
          />
        );

      case "ajax_select":
        return (
          <div
            key={field.name}
            className="arraysubs-condition-row__ajax-select"
          >
            <AjaxSelect
              value={value}
              onChange={(newValue) => handleFieldChange(field.name, newValue)}
              endpoint={field.endpoint}
              multiple={field.multiple}
              label={field.label}
              labelledBy={`${id}-label`}
              placeholder={field.placeholder || field.label}
              dependsOnValue={field.dependsOn ? rule[field.dependsOn] : null}
            />
          </div>
        );

      default:
        return null;
    }
  };

  return (
    <div className={`arraysubs-condition-row${isComplex ? " arraysubs-condition-row--complex" : ""}`}>
      {/* Type Selector */}
      <div className="arraysubs-condition-row__field arraysubs-condition-row__condition">
        <label className="arraysubs-condition-row__label" htmlFor={`${fieldId}-type`}>
          {__("Condition", "arraysubs")}
        </label>
        <select
          id={`${fieldId}-type`}
          value={rule.type || ""}
          onChange={(e) => handleTypeChange(e.target.value)}
          className="arraysubs-condition-row__type"
        >
          {conditionTypes.map((type) => (
            <option key={type.value} value={type.value}>
              {type.label}
            </option>
          ))}
        </select>
      </div>

      {/* Dynamic Fields */}
      <div className="arraysubs-condition-row__fields">
        {visibleFields.map((field) => {
          const isSelect = ["ajax_select", "multi_select"].includes(field.type);
          const Label = isSelect ? "span" : "label";

          return (
            <div
              key={field.name}
              className={`arraysubs-condition-row__field${isSelect ? " arraysubs-condition-row__field--lookup" : ""}`}
            >
              <Label
                id={`${fieldId}-${field.name}-label`}
                htmlFor={isSelect ? undefined : `${fieldId}-${field.name}`}
                className="arraysubs-condition-row__label"
              >
                {field.label}
              </Label>
              {renderField(field)}
            </div>
          );
        })}
      </div>

      {/* Delete Button */}
      <button
        type="button"
        className="arraysubs-condition-row__delete"
        onClick={onDelete}
        aria-label={__("Remove condition", "arraysubs")}
        title={__("Remove condition", "arraysubs")}
      >
        <Trash2 size={16} aria-hidden="true" />
      </button>
    </div>
  );
};

export default ConditionRow;
