/**
 * Content gate guide content: one entry per way to protect content, plus the
 * shortcode and PHP examples. Rendered as pages by ContentGateGuide under the
 * Shortcodes menu and summarised on the Content Gate settings page.
 *
 * @package ArraySubs
 */

import { __ } from "@wordpress/i18n";
import {
  Blocks,
  Braces,
  FileCode2,
  LayoutTemplate,
  ShieldCheck,
} from "lucide-react";
import elementorContentRestrictionImage from "../../images/elementor-content-restriction.webp";
import gutenbergContentRestrictionImage from "../../images/gutenberg-content-restriction.webp";
import fullPageGatePanelImage from "../../images/full-page-gate-panel.png";
import fullPageGateModalImage from "../../images/full-page-gate-modal.png";

export const CONTENT_GATE_GUIDE_ID = "arraysubs-content-gate-guide";
export const SHORTCODES_ROUTE = "/shortcodes";

const guideRoutes = {
  shortcode: SHORTCODES_ROUTE,
  "full-page": `${SHORTCODES_ROUTE}/full-page`,
  gutenberg: `${SHORTCODES_ROUTE}/gutenberg`,
  elementor: `${SHORTCODES_ROUTE}/elementor`,
  programmatic: `${SHORTCODES_ROUTE}/php`,
};

/** Get the dedicated page for a content gate guide section. */
export const getGuideRoute = (sectionId) =>
  guideRoutes[sectionId] || SHORTCODES_ROUTE;

const shortcodeExamples = [
  {
    title: __("Active or trialing subscribers", "arraysubs"),
    code: `[arraysubs_restrict status="active,trial" message="Please subscribe to view this lesson."]
Premium lesson content.
[/arraysubs_restrict]`,
  },
  {
    title: __("Specific subscription products", "arraysubs"),
    code: `[arraysubs_restrict products="123,456" condition="or" message="This is available with selected plans."]
Plan-specific content.
[/arraysubs_restrict]`,
  },
  {
    title: __("Plan feature amount", "arraysubs"),
    code: `[arraysubs_restrict feature="seats" feature_min="5" aggregation="sum"]
Team plan content for customers with at least 5 seats.
[/arraysubs_restrict]`,
  },
];

const phpExamples = [
  {
    title: __("Use the shortcode contract in PHP", "arraysubs"),
    code: `<?php
// Prepare the HTML first; the shortcode decides whether this visitor can see it.
$premium_html = '<section class="premium-resource">Premium resource content.</section>';

// Keep the protected HTML inside the gate and sanitize it before rendering.
echo do_shortcode(
    '[arraysubs_restrict status="active,trial" message="Please subscribe to view this resource."]' .
    wp_kses_post($premium_html) .
    '[/arraysubs_restrict]'
);`,
  },
  {
    title: __("Use helper conditions before rendering", "arraysubs"),
    code: `<?php
// Withhold the protected output if the access helper is unavailable.
if (!function_exists('arraysubs_user_meets_conditions')) {
    return;
}

// Require active/trial status AND an access-granting subscription to product 123.
// Replace 123 with your own subscription product ID.
$conditions = [
    'logic' => 'and',
    'rules' => [
        [
            'type' => 'subscription_status',
            'statuses' => ['active', 'trial'],
        ],
        [
            'type' => 'has_active_subscription',
            'product_ids' => [123],
        ],
    ],
];

// Check the signed-in visitor; sanitize the saved message shown when access is denied.
if (is_user_logged_in() && arraysubs_user_meets_conditions(get_current_user_id(), $conditions)) {
    echo '<section class="premium-resource">Premium resource content.</section>';
} else {
    echo '<div class="arraysubs-restricted-content">' .
        wp_kses_post(wpautop(arraysubs_resolve_restricted_message())) .
        '</div>';
}`,
  },
  {
    title: __("Check access for the current post", "arraysubs"),
    code: `<?php
// Use this post's saved rules before rendering its main content.
if (function_exists('arraysubs_current_user_can_access') && arraysubs_current_user_can_access(get_the_ID())) {
    the_content();
} elseif (function_exists('arraysubs_get_restricted_message')) {
    // Show the gate's saved message, allowing only safe HTML.
    echo wp_kses_post(arraysubs_get_restricted_message(get_the_ID()));
}`,
  },
];

/**
 * Guide sections in display order. `where` is the short "find it here" line
 * used by the Content Gate settings overview.
 */
export const guideSections = [
  {
    id: "shortcode",
    title: __("Shortcode", "arraysubs"),
    eyebrow: __("Inline content", "arraysubs"),
    icon: Braces,
    summary: __(
      "Wrap content in [arraysubs_restrict] anywhere WordPress shortcodes run: classic editor content, builder text widgets, reusable blocks, templates, and do_shortcode() output.",
      "arraysubs",
    ),
    where: __("Any shortcode-enabled content", "arraysubs"),
    overview: __(
      "Wrap inline content in [arraysubs_restrict] with the rules as attributes.",
      "arraysubs",
    ),
    supports: [
      __(
        "Attributes: status, products, variations, purchased, lifetime_spent, feature, feature_min, feature_op, aggregation, roles, condition, message, redirect, login_required, show_to_admins, and access_version.",
        "arraysubs",
      ),
      __(
        'condition="and" requires every rule to match; condition="or" lets any one rule grant access. Original shortcodes retain the login-only override. Add access_version="2" to use login as a prerequisite.',
        "arraysubs",
      ),
      __(
        "Use message for inline denied copy. Use redirect only when the whole page should move.",
        "arraysubs",
      ),
    ],
    steps: [
      __(
        "Decide what qualifies the visitor: subscription status, product, variation, role, purchase, lifetime spend, or plan feature.",
        "arraysubs",
      ),
      __(
        "Wrap the protected content in [arraysubs_restrict] and add only the attributes you need.",
        "arraysubs",
      ),
      __(
        "Add message when this block needs its own denied copy. Otherwise the default message is shown.",
        "arraysubs",
      ),
      __(
        "Test as an admin, a logged-out visitor, and a customer who should pass the rules.",
        "arraysubs",
      ),
    ],
    note: __(
      'Admins see restricted shortcode content by default. Set show_to_admins="false" to test the customer-facing gate exactly.',
      "arraysubs",
    ),
    examples: {
      title: __("Shortcode examples", "arraysubs"),
      description: __(
        "Replace IDs, feature names, and messages with your own values.",
        "arraysubs",
      ),
      items: shortcodeExamples,
    },
  },
  {
    id: "full-page",
    title: __("Full Page Access Gate", "arraysubs"),
    eyebrow: __("Pages, posts & custom post types", "arraysubs"),
    icon: ShieldCheck,
    summary: __(
      "Protect a whole page, post, or public custom post type item from its WordPress editor with Access Restriction.",
      "arraysubs",
    ),
    where: __("Editor sidebar → Access Restriction", "arraysubs"),
    overview: __(
      "Protect a whole page, post, or custom post type item, with a message or redirect.",
      "arraysubs",
    ),
    supports: [
      __(
        "Block editor document settings and the classic editor. Public custom post types with an editing screen are supported; media attachments are not.",
        "arraysubs",
      ),
      __(
        "Grant access by subscription status, subscription products or variations, purchased products, user roles, or minimum lifetime spend. Match all (AND) or any (OR). Plan feature checks need ArraySubs Pro.",
        "arraysubs",
      ),
      __(
        "Logged-in users can be the only requirement. Adding any access condition automatically requires login; login stays outside the ALL/ANY match logic.",
        "arraysubs",
      ),
      __(
        "When access is denied, replace the main content with a message or redirect to a published page or custom URL.",
        "arraysubs",
      ),
    ],
    steps: [
      __(
        "Enable Members Access in ArraySubs settings, then edit the page, post, or custom post type item.",
        "arraysubs",
      ),
      __(
        "Block editor: open Settings, select the document tab, and expand Access Restriction. Classic editor: find the ArraySubs Access Restriction box. Click Configure restriction.",
        "arraysubs",
      ),
      __(
        "Previously saved rules retain their original behavior until you review and choose Use current access rules. For a new restriction, turn on Restrict access to this content. Under Who can access it, enable Logged-in users or choose the conditions that grant access. Login turns on automatically while any condition has a value.",
        "arraysubs",
      ),
      __(
        "Under How denied access is handled, show a message or redirect to a page or URL. Turn on Use custom message to write your own message. When off, or when custom text is empty, the default message is shown. Message placeholders: {site_name}, {login_link}, and {pricing_link}.",
        "arraysubs",
      ),
      __(
        "Match Logic applies only to the selected conditions: ALL (AND) or ANY (OR). Being logged in never satisfies another condition. Always Show To Admins lets administrators through regardless of the selected conditions.",
        "arraysubs",
      ),
      __(
        "Click Apply, then Save, Update, or Publish the page. Apply alone does not save the page; Cancel discards the dialog's changes.",
        "arraysubs",
      ),
      __(
        "Check the page as a logged-out visitor, a denied customer, and an eligible member.",
        "arraysubs",
      ),
    ],
    note: __(
      "Enable Logged-in users or select at least one condition to restrict access. An enabled gate with neither stays public, and other Member Access rules still apply. An active page gate takes priority over overlapping Shop Access, URL, Post Types, and Comments rules. Review overlaps under Audits → Access-Rule Conflicts.",
      "arraysubs",
    ),
    screenshots: [
      {
        src: fullPageGatePanelImage,
        alt: __(
          "Access Restriction in the WordPress document sidebar, with the Configure restriction button.",
          "arraysubs",
        ),
        width: 560,
        height: 338,
        compact: true,
        placement: "supports",
        caption: __(
          "Open Access Restriction in the editor sidebar to configure the full page gate.",
          "arraysubs",
        ),
      },
      {
        src: fullPageGateModalImage,
        alt: __(
          "Full page Access Restriction dialog with an Active subscription rule, a custom denied message, login and administrator controls, and the Apply button.",
          "arraysubs",
        ),
        width: 960,
        height: 1738,
        maxWidth: 680,
        caption: __(
          "Example: allow active subscribers and show denied visitors a message. Click Apply, then save the page.",
          "arraysubs",
        ),
      },
    ],
  },
  {
    id: "gutenberg",
    title: __("Gutenberg", "arraysubs"),
    eyebrow: __("Block editor", "arraysubs"),
    icon: Blocks,
    summary: __(
      "Add the Restricted Content block and move the blocks you want to protect inside it.",
      "arraysubs",
    ),
    where: __("Block inserter → Restricted Content", "arraysubs"),
    overview: __(
      "Protect blocks inside a Restricted Content block.",
      "arraysubs",
    ),
    supports: [
      __(
        "Inner blocks stay editable in the editor. The gate applies when the page renders.",
        "arraysubs",
      ),
      __(
        "Same rules as the shortcode: status, products, variations, purchases, roles, lifetime spend, plan features, match logic, and denied messages.",
        "arraysubs",
      ),
      __(
        "A login prerequisite, an administrator bypass, and a choice of the shared default or a custom denied message.",
        "arraysubs",
      ),
    ],
    steps: [
      __(
        "Open the post or page in the block editor and add the Restricted Content block.",
        "arraysubs",
      ),
      __("Move the blocks you want to protect inside it.", "arraysubs"),
      __(
        "In the block sidebar, enable the gate. Under Who can access it, require login or select conditions, then choose Match Logic, the administrator bypass, and the denied message.",
        "arraysubs",
      ),
      __(
        "Preview as a logged-out visitor and as an eligible member.",
        "arraysubs",
      ),
    ],
    note: __(
      "The block does not hide content in the editor, so authors can still edit protected blocks. Previously saved rules retain their behavior until you explicitly choose Use current access rules.",
      "arraysubs",
    ),
    screenshots: [
      {
        src: gutenbergContentRestrictionImage,
        alt: __(
          "Gutenberg Content Restrictions settings showing subscription, role, purchase, and plan feature rules.",
          "arraysubs",
        ),
        width: 1620,
        height: 717,
      },
    ],
  },
  {
    id: "elementor",
    title: __("Elementor", "arraysubs"),
    eyebrow: __("Page builder", "arraysubs"),
    icon: LayoutTemplate,
    summary: __(
      "Gate an Elementor Container from its Advanced tab. No code needed.",
      "arraysubs",
    ),
    where: __("Advanced tab → ArraySubs Content Restrictions", "arraysubs"),
    overview: __(
      "Protect an Elementor container from its Advanced tab.",
      "arraysubs",
    ),
    supports: [
      __("Flexbox and Grid containers.", "arraysubs"),
      __(
        "Subscription status, subscription products or variations, purchased products, roles, lifetime spend, and plan features.",
        "arraysubs",
      ),
      __(
        "A login prerequisite, an administrator bypass, and a choice of the shared default or a custom denied message.",
        "arraysubs",
      ),
    ],
    steps: [
      __(
        "Edit the page with Elementor and select the Container that wraps the content.",
        "arraysubs",
      ),
      __("Open Advanced → ArraySubs Content Restrictions.", "arraysubs"),
      __(
        "Turn on Enable Restriction. Under Who can access it, require login or choose conditions; login turns on automatically while any condition has a value.",
        "arraysubs",
      ),
      __(
        "Choose Match Logic, the administrator bypass, and the default or custom denied message, then save the page.",
        "arraysubs",
      ),
    ],
    note: __(
      "Container gates protect part of a page. Previously saved rules retain their behavior until you explicitly choose Use current access rules. To protect the whole page or redirect visitors, use the Full Page Access Gate.",
      "arraysubs",
    ),
    screenshots: [
      {
        src: elementorContentRestrictionImage,
        alt: __(
          "Elementor Content Restrictions settings showing subscription, role, purchase, and plan feature rules.",
          "arraysubs",
        ),
        width: 1460,
        height: 717,
      },
    ],
  },
  {
    id: "programmatic",
    title: __("PHP", "arraysubs"),
    eyebrow: __("Templates & custom code", "arraysubs"),
    icon: FileCode2,
    summary: __(
      "Gate custom PHP output with the shortcode contract or the Members Access helper functions.",
      "arraysubs",
    ),
    where: __("Theme templates and plugin code", "arraysubs"),
    overview: __(
      "Gate template output with do_shortcode() or the helper functions.",
      "arraysubs",
    ),
    supports: [
      __(
        "do_shortcode() follows the same attributes editors and builders use.",
        "arraysubs",
      ),
      __(
        "arraysubs_user_meets_conditions() checks a custom condition array before rendering.",
        "arraysubs",
      ),
      __(
        "arraysubs_current_user_can_access() and arraysubs_get_restricted_message() check a post that already has Members Access rules.",
        "arraysubs",
      ),
    ],
    steps: [
      __("Confirm Members Access is enabled.", "arraysubs"),
      __(
        "Use do_shortcode() for simple inline gates, or the helpers for custom template logic.",
        "arraysubs",
      ),
      __(
        "Keep protected HTML out of the response unless the visitor passes, and escape any fallback output.",
        "arraysubs",
      ),
      __("Test with logged-out, denied, and allowed users.", "arraysubs"),
    ],
    note: __(
      "Programmatic gates run wherever your PHP runs. Keep checks close to the output they protect.",
      "arraysubs",
    ),
    examples: {
      title: __("PHP examples", "arraysubs"),
      description: __(
        "Patterns for theme templates, plugin views, and custom integrations.",
        "arraysubs",
      ),
      items: phpExamples,
      single: true,
    },
  },
];
