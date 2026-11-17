/** Preserve old access decisions until the author explicitly converts them. */
import { hasAccessConditions, withRequiredLogin } from "./accessConditions";
import { normalizeConditionLogic } from "@/components/RestrictionRuleBuilder/conditionLogic";

export const CURRENT_ACCESS_VERSION = 2;
export const LEGACY_ACCESS_VERSION = 1;
const ownsValue = (value, key) =>
  Object.prototype.hasOwnProperty.call(value, key) && value[key] !== undefined;
// PHP truthiness is part of the original per-post contract. In particular,
// the string "false" was true, and empty arrays/decoded objects were false.
const originalBoolean = (value) => {
  if ([false, 0, "0", null, undefined, ""].includes(value)) return false;
  if (Array.isArray(value)) return value.length > 0;
  if (typeof value === "object") return Object.keys(value).length > 0;
  return true;
};
const asBoolean = (value) =>
  typeof value === "string" && value.toLowerCase() === "false"
    ? false : originalBoolean(value);
const optionalFields = ["status", "roles", "products", "variations", "purchased"];

/** Match PHP integer casts when identifying saved format markers. */
export function accessVersionNumber(value) {
  if (typeof value === "string") {
    const match = value.match(/^[\x09-\x0d\x20]*([+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?)/i);
    const number = match ? Number(match[1]) : 0;
    return Number.isFinite(number)
      ? Math.trunc(Math.max(-9223372036854775808, Math.min(9223372036854775807, number))) : 0;
  }
  if (typeof value === "number") {
    if (!Number.isFinite(value)) return 0;
    const modulus = 2n ** 64n;
    let integer = BigInt(Math.trunc(value)) % modulus;
    if (integer >= 2n ** 63n) integer -= modulus;
    if (integer < -(2n ** 63n)) integer += modulus;
    return Number(integer);
  }
  return originalBoolean(value) ? 1 : 0;
}

const originalDefaults = {
  mode: "restrict", visShow: "logged_in", visFallback: "", status: [], roles: [],
  products: [], variations: [], purchased: [], lifetimeSpent: "", condition: "and",
  feature: "", featureMatch: "has", featureValue: "", featureOp: ">=", aggregation: "sum",
  message: "", loginRequired: false, showToAdmins: true,
};
const asList = (value) => {
  if (Array.isArray(value)) return value;
  if (value && typeof value === "object") {
    return Object.keys(value).every((key, index) => key === String(index)) ? Object.values(value) : null;
  }
  if (typeof value === "string") return value.trim() ? value.trim().split(/[\s,]+/) : [];
  return typeof value === "number" || typeof value === "boolean" ? [value] : null;
};
const validOriginalBoolean = (value) => typeof value === "boolean" ||
  (typeof value === "number" && [0, 1].includes(value)) ||
  (typeof value === "string" && ["false", "true", "0", "1"].includes(value.toLowerCase()));

/** Stored records are first canonicalized by PHP, preserving 1.0 versus 1. */
function originalGutenbergRecord(saved) {
  if (!isLegacyAccess(saved, "gutenberg") || accessVersionNumber(saved.accessVersion) === 1 || saved.legacy != null) return saved;
  const next = { ...saved };
  for (const [key, fallback] of Object.entries(originalDefaults)) {
    const value = saved[key];
    let valid;
    if (Array.isArray(fallback)) {
      const values = asList(value);
      valid = values !== null && values.every((item) => ["products", "variations", "purchased"].includes(key)
        ? (typeof item === "number" || typeof item === "string" && /^[\x09-\x0d\x20]*[+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?[\x09-\x0d\x20]*$/i.test(item)) && Number.isFinite(Number(item)) && Number.isInteger(Number(item))
        : typeof item === "string");
    } else {
      valid = typeof fallback === "boolean" ? validOriginalBoolean(value) : typeof value === "string";
    }
    if (!valid) next[key] = fallback;
  }
  next.enabled = true;
  next.loginRequired = originalBoolean(next.loginRequired);
  next.showToAdmins = originalBoolean(next.showToAdmins);
  return next;
}

const originalCsv = (value) => Array.isArray(value) || value && typeof value === "object"
  ? Object.values(value).map(String).filter((item) => item !== "").join(",") : String(value ?? "");
function originalShortcodeAttributes(saved) {
  const feature = String(saved.feature ?? "").trim();
  const amount = String(saved.featureValue ?? "");
  const match = ["min_total", "min_single", "custom"].includes(saved.featureMatch) ? saved.featureMatch : "has";
  let minimum = "", operator = ">=", aggregation = "sum";
  if (feature) {
    minimum = match === "custom" ? amount : ["min_total", "min_single"].includes(match) ? amount || "1" : "1";
    operator = match === "custom" ? saved.featureOp ?? ">=" : ">=";
    aggregation = match === "custom" ? saved.aggregation ?? "sum" : match === "min_single" ? "max" : match === "has" ? "any" : "sum";
  }
  return {
    status: originalCsv(saved.status), products: originalCsv(saved.products), variations: originalCsv(saved.variations),
    purchased: originalCsv(saved.purchased), roles: originalCsv(saved.roles), lifetime_spent: String(saved.lifetimeSpent ?? ""),
    feature, feature_min: minimum, feature_op: operator, aggregation,
    condition: normalizeConditionLogic(saved.condition),
  };
}


export function rawAccessRecord(raw) {
  if (typeof raw === "string") {
    try { raw = raw ? JSON.parse(raw) : {}; } catch { raw = {}; }
  }
  return raw && typeof raw === "object" && !Array.isArray(raw) ? raw : {};
}

export function isLegacyAccess(raw, surface = "post") {
  const saved = rawAccessRecord(raw);
  if (accessVersionNumber(saved.accessVersion) >= CURRENT_ACCESS_VERSION) return false;
  if (accessVersionNumber(saved.accessVersion) === LEGACY_ACCESS_VERSION || saved.legacy != null) return true;
  if (["mode", "visShow", "visFallback"].some((key) => ownsValue(saved, key))) return true;
  if (ownsValue(saved, "useDefaultMessage")) return false;
  if (surface === "gutenberg" && ownsValue(saved, "enabled")) return false;
  return surface !== "post" || Object.keys(saved).some((key) => saved[key] !== undefined);
}

export function legacyAccessDescriptor(raw, surface = "post") {
  const saved = rawAccessRecord(raw);
  const legacy = rawAccessRecord(saved.legacy);
  const mode = legacy.mode ?? saved.mode ?? "restrict";
  const source = legacy.surface ?? surface;
  const descriptor = {
    mode: ["restrict", "visibility", "conditions"].includes(mode) ? mode : "restrict",
    show: (legacy.show ?? saved.visShow) === "logged_out" ? "logged_out" : "logged_in",
    loginOnly: asBoolean(legacy.loginOnly ?? saved.loginRequired ?? false),
    fallback: String(legacy.fallback ?? saved.visFallback ?? ""),
    surface: ["post", "gutenberg", "elementor", "meta"].includes(source) ? source : "post",
  };
  if (legacy.shortcodeAttributes && typeof legacy.shortcodeAttributes === "object" && !Array.isArray(legacy.shortcodeAttributes)) {
    descriptor.shortcodeAttributes = { ...legacy.shortcodeAttributes };
  }
  if (descriptor.mode === "conditions") {
    // This can be an arbitrary nested tree. Keep it intact, including unknown rules.
    descriptor.conditions = legacy.conditions ?? saved.conditions ?? [];
  }
  return descriptor;
}

/** Call before defaults have erased which flags were saved explicitly. */
export function normalizeAccessRecord(raw, surface = "post") {
  const rawSaved = rawAccessRecord(raw);
  const saved = surface === "gutenberg" ? originalGutenbergRecord(rawSaved) : rawSaved;
  const legacy = isLegacyAccess(saved, surface);
  const originalPost = legacy && (saved.legacy?.surface ?? surface) === "post";
  const booleanValue = originalPost ? originalBoolean : asBoolean;
  const config = {
    ...saved,
    accessVersion: legacy ? LEGACY_ACCESS_VERSION : CURRENT_ACCESS_VERSION,
    enabled: ownsValue(saved, "enabled") ? booleanValue(saved.enabled) : surface === "gutenberg",
    useDefaultMessage: ownsValue(saved, "useDefaultMessage")
      ? asBoolean(saved.useDefaultMessage) : !legacy,
    loginRequired: booleanValue(saved.loginRequired),
    showToAdmins: ownsValue(saved, "showToAdmins") ? booleanValue(saved.showToAdmins) : true,
  };
  if (legacy) {
    config.legacy = legacyAccessDescriptor({ ...saved, loginRequired: config.loginRequired }, surface);
    if (surface === "gutenberg" && !config.legacy.shortcodeAttributes) {
      config.legacy.shortcodeAttributes = originalShortcodeAttributes(saved);
    }
    return config;
  }
  return withRequiredLogin(config);
}

/** A reviewed starting point; applying it is an explicit author action. */
export function currentAccessDraft(config) {
  const legacy = legacyAccessDescriptor(config);
  const next = {
    ...config,
    accessVersion: CURRENT_ACCESS_VERSION,
    legacy: undefined,
    mode: undefined,
    visShow: undefined,
    visFallback: undefined,
    conditions: undefined,
  };
  if (legacy.loginOnly || ["visibility", "conditions"].includes(legacy.mode)) {
    optionalFields.forEach((key) => { next[key] = []; });
    next.lifetimeSpent = "";
    next.feature = "";
    next.featureValue = "";
    next.loginRequired = true;
  }
  if (legacy.mode === "visibility" && legacy.fallback) {
    next.message = legacy.fallback;
    next.useDefaultMessage = false;
  }
  return withRequiredLogin(next);
}

export function legacyAccessIsActive(config) {
  const legacy = legacyAccessDescriptor(config);
  return !!config.enabled && (
    ["visibility", "conditions"].includes(legacy.mode) ||
    legacy.loginOnly || hasAccessConditions(config)
  );
}
