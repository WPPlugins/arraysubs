/**
 * Condition IDs
 *
 * Conditions and groups are keyed, edited, and removed by their `id`. Rules
 * saved without condition IDs, such as seeded or imported rules, receive them
 * once when they are loaded.
 *
 * @package ArraySubs
 */

/**
 * Create a unique condition or group ID.
 *
 * @param {string} prefix "cond" for a condition, "group" for a group.
 * @return {string} New ID.
 */
export const createConditionId = (prefix = "cond") =>
  `${prefix}_${Date.now()}_${Math.random().toString(36).slice(2, 11)}`;

const addMissingIds = (conditions) =>
  conditions.map((condition) => {
    if (!condition || typeof condition !== "object") {
      return condition;
    }

    const isGroup = condition.type === "group";
    const withId = condition.id
      ? condition
      : { ...condition, id: createConditionId(isGroup ? "group" : "cond") };

    return isGroup && Array.isArray(withId.rules)
      ? { ...withId, rules: addMissingIds(withId.rules) }
      : withId;
  });

/**
 * Give every condition and group in a rule list an ID.
 *
 * Call once where saved rules are loaded, before they are copied for Discard,
 * so the rules shown, edited, saved, and restored keep the same IDs. Only
 * missing IDs are added; every other value is left unchanged.
 *
 * @param {Array} rules Saved rules.
 * @return {Array} Rules whose conditions and groups all have IDs.
 */
export const withConditionIds = (rules) =>
  rules.map((rule) =>
    Array.isArray(rule?.conditions?.rules)
      ? {
          ...rule,
          conditions: {
            ...rule.conditions,
            rules: addMissingIds(rule.conditions.rules),
          },
        }
      : rule,
  );
