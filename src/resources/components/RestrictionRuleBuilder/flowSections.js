import { normalizeConditionLogic } from "./conditionLogic";
import { __, sprintf, _n } from "@wordpress/i18n";
import { Users, Layers, Shield, Clock, Palette } from "lucide-react";

// Presentation only: these labels and summaries never write into a rule.
export const getFlowSections = ({
  ruleType,
  accessRule,
  hasTarget,
  hasAction,
  showSchedule,
}) => {
  const targets = {
    cpt: [
      __("What content will be unlocked", "arraysubs"),
      __("Choose posts, pages, categories, or post types.", "arraysubs"),
    ],
    url: [
      __("Which URLs will be unlocked", "arraysubs"),
      __("Choose URL patterns and any exceptions.", "arraysubs"),
    ],
    ecommerce: [
      __("Which products can be accessed", "arraysubs"),
      __("Choose products, categories, and exceptions.", "arraysubs"),
    ],
    comment: [
      __("Where members can comment", "arraysubs"),
      __("Choose the content covered by this rule.", "arraysubs"),
    ],
    discount: [
      __("Which products get the benefit", "arraysubs"),
      __("Choose products, categories, and exceptions.", "arraysubs"),
    ],
    download: [
      __("Which files become available", "arraysubs"),
      __("Add files and set download limits or expiry.", "arraysubs"),
    ],
    purchase_limit: [
      __("Who and what the limit covers", "arraysubs"),
      __("Choose the audience, products, and exceptions.", "arraysubs"),
    ],
  };
  const actions = {
    cpt: [
      __("How content is protected", "arraysubs"),
      __("Choose what visitors see when access is denied.", "arraysubs"),
    ],
    url: [
      __("How denied access is handled", "arraysubs"),
      __("Show a message, redirect, or return a forbidden error.", "arraysubs"),
    ],
    ecommerce: [
      __("How purchasing is protected", "arraysubs"),
      __("Choose what happens when a customer does not qualify.", "arraysubs"),
    ],
    comment: [
      __("How commenting is protected", "arraysubs"),
      __("Choose the restriction and the message visitors see.", "arraysubs"),
    ],
    discount: [
      __("What benefit members receive", "arraysubs"),
      __("Set the discount, free shipping, and how they apply.", "arraysubs"),
    ],
    download: [
      __("Where customers find their files", "arraysubs"),
      __("Available in My Account while the customer qualifies.", "arraysubs"),
    ],
    purchase_limit: [
      __("How much customers can buy", "arraysubs"),
      __("Set the quantity limit and its message.", "arraysubs"),
    ],
    role_mapping: [
      __("Which roles will change", "arraysubs"),
      __("Choose roles to add or remove and a fallback role.", "arraysubs"),
    ],
    login_limit: [
      __("How many sessions users can keep", "arraysubs"),
      __("Set the maximum number of simultaneous logins.", "arraysubs"),
    ],
    member_styling: [
      __("Which styles are applied", "arraysubs"),
      __("Add body classes, custom CSS, and optional dashboard styling.", "arraysubs"),
    ],
  };
  const sections = [
    {
      id: "conditions",
      label: __("If this", "arraysubs"),
      title:
        ruleType === "member_styling"
          ? __("Who receives these styles", "arraysubs")
          : accessRule
            ? __("Who can access it", "arraysubs")
            : __("Who qualifies", "arraysubs"),
      hint: __("Choose the conditions a user needs to meet.", "arraysubs"),
      icon: Users,
    },
  ];
  if (hasTarget) {
    const [title, hint] = targets[ruleType] || [
      __("What this rule covers", "arraysubs"),
      __("Choose the items covered by this rule.", "arraysubs"),
    ];
    sections.push({
      id: "target",
      label: accessRule
        ? __("Then unlock", "arraysubs")
        : __("For these", "arraysubs"),
      title,
      hint,
      icon: Layers,
    });
  }
  if (hasAction) {
    const [title, hint] = actions[ruleType] || [
      __("What happens next", "arraysubs"),
      __("Choose the outcome for this rule.", "arraysubs"),
    ];
    sections.push({
      id: "actions",
      label: accessRule
        ? __("Otherwise, restrict using", "arraysubs")
        : __("Then apply", "arraysubs"),
      title,
      hint,
      icon: ruleType === "member_styling" ? Palette : Shield,
    });
  }
  if (showSchedule) {
    sections.push({
      id: "schedule",
      label: __("Timing", "arraysubs"),
      title: __("When this rule starts", "arraysubs"),
      hint: __(
        "Optionally delay this rule after a subscription starts.",
        "arraysubs",
      ),
      icon: Clock,
    });
  }
  return sections;
};

export const getSectionSummary = (section, rule, conditionTypes) => {
  if (section === "conditions") {
    const conditions = rule.conditions?.rules || [];
    if (!conditions.length)
      return __("Everyone qualifies. No conditions set.", "arraysubs");
    if (conditions.length === 1 && conditions[0].type !== "group") {
      return (
        conditionTypes.find((type) => type.value === conditions[0].type)
          ?.label || __("1 condition", "arraysubs")
      );
    }
    return sprintf(
      normalizeConditionLogic(rule.conditions?.logic) === "or"
        ? /* translators: %d: condition or group count. */ _n(
            "Match any of %d condition or group",
            "Match any of %d conditions or groups",
            conditions.length,
            "arraysubs",
          )
        : /* translators: %d: condition or group count. */ _n(
            "Match all of %d condition or group",
            "Match all of %d conditions or groups",
            conditions.length,
            "arraysubs",
          ),
      conditions.length,
    );
  }
  if (section === "schedule") {
    if (!rule.schedule_enabled)
      return __("No delay. Applies when conditions match.", "arraysubs");
    const value = Number(rule.schedule_value) || 0;
    const unit = {
      days: /* translators: %d: number of days. */ _n(
        "%d day after subscription starts",
        "%d days after subscription starts",
        value,
        "arraysubs",
      ),
      weeks: /* translators: %d: number of weeks. */ _n(
        "%d week after subscription starts",
        "%d weeks after subscription starts",
        value,
        "arraysubs",
      ),
      months: /* translators: %d: number of months. */ _n(
        "%d month after subscription starts",
        "%d months after subscription starts",
        value,
        "arraysubs",
      ),
    }[rule.schedule_unit || "days"];
    return unit ? sprintf(unit, value) : __("Delay enabled", "arraysubs");
  }
  if (section === "target") {
    if (rule.files)
      return sprintf(
        /* translators: %d: file count. */ _n("%d file", "%d files", rule.files.length, "arraysubs"),
        rule.files.length,
      );
    if (rule.target_type === "specific_posts")
      return sprintf(
        /* translators: %d: selected content count. */ _n(
          "%d selected post or page",
          "%d selected posts or pages",
          (rule.post_ids || []).length,
          "arraysubs",
        ),
        (rule.post_ids || []).length,
      );
    if (rule.target_type === "taxonomy")
      return sprintf(
        /* translators: %d: selected term count. */ _n(
          "%d selected term",
          "%d selected terms",
          (rule.term_ids || []).length,
          "arraysubs",
        ),
        (rule.term_ids || []).length,
      );
    if (rule.post_type)
      return sprintf(/* translators: %s: post type label. */ __("Post type: %s", "arraysubs"), rule.post_type);
    if (rule.pattern) return rule.pattern;
  }
  if (section === "actions") {
    if ("body_classes" in rule || "custom_css" in rule) {
      const classCount = String(rule.body_classes || "")
        .split(/[\s,]+/)
        .filter(Boolean).length;
      const hasCss = !!String(rule.custom_css || "").trim();
      if (classCount) {
        return sprintf(
          hasCss
            ? /* translators: %d: CSS class count. */ _n(
                "%d body class and custom CSS",
                "%d body classes and custom CSS",
                classCount,
                "arraysubs",
              )
            : /* translators: %d: CSS class count. */ _n("%d body class", "%d body classes", classCount, "arraysubs"),
          classCount,
        );
      }
      return hasCss
        ? __("Custom CSS for matching users", "arraysubs")
        : __("No body classes or custom CSS yet.", "arraysubs");
    }
    if (rule.max_sessions != null)
      return sprintf(
        /* translators: %d: session count. */ _n(
          "%d simultaneous session",
          "%d simultaneous sessions",
          Number(rule.max_sessions),
          "arraysubs",
        ),
        rule.max_sessions,
      );
    return {
      redirect: __("Redirect visitors to a URL", "arraysubs"),
      message: __("Show an access message", "arraysubs"),
      403: __("Return a 403 forbidden error", "arraysubs"),
    }[rule.action];
  }
  return null;
};
