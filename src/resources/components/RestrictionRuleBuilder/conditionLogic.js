/** Normalize the shared membership rule contract (field visibility is separate). */
export const normalizeConditionLogic = (value) =>
  typeof value === "string" && value.trim().toLowerCase() === "or" ? "or" : "and";
