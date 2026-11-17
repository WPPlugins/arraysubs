/** Conditions are evaluated after the independent login prerequisite. */
export const hasAccessConditions = (config = {}) =>
  ["status", "roles", "products", "variations", "purchased"].some(
    (key) => Array.isArray(config[key]) && config[key].length > 0,
  ) ||
  String(config.lifetimeSpent ?? "").trim() !== "" ||
  String(config.feature ?? "").trim() !== "";

/** Keep login required whenever a rule needs a known customer. */
export const withRequiredLogin = (config = {}) => ({
  ...config,
  loginRequired: hasAccessConditions(config) || !!config.loginRequired,
});
