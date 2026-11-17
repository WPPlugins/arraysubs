/**
 * Subscription Box — product edit screen bundle.
 *
 * Mounts the React BoxConfigEditor into the General tab and handles the
 * product-type dropdown quirks for the custom `arraysubs_subscription_box`
 * type (WooCommerce hides the General tab and pricing group for unknown
 * types — force-show the tab, keep pricing hidden since box pricing is
 * driven by the customer's selection).
 */

import { createRoot } from "react-dom/client";
import BoxConfigEditor from "@/components/subscription-box/BoxConfigEditor";
import "@scss/subscription-box/admin.scss";

const BOX_TYPE = "arraysubs_subscription_box";

const parseConfig = (raw) => {
	if (!raw) {
		return null;
	}
	try {
		const parsed = JSON.parse(raw);
		return parsed && typeof parsed === "object" ? parsed : null;
	} catch (error) {
		return null;
	}
};

const mountEditor = () => {
	const container = document.getElementById("arraysubs-subscription-box-root");
	if (!container || container.dataset.initialized === "true") {
		return;
	}
	container.dataset.initialized = "true";

	const root = createRoot(container);
	root.render(
		<BoxConfigEditor
			initialConfig={parseConfig(container.dataset.config)}
			inputSelector="#arraysubs_box_config_input"
		/>
	);
};

const initTypeToggle = ($) => {
	const updateVisibility = () => {
		const productType = $("select#product-type").val();
		const isBox = productType === BOX_TYPE;
		// An element can belong to more than one product type (the Feature
		// Manager tab is shown for simple, variable, boxes and bundles). Only
		// decide for the ones this feature exclusively owns and leave the rest
		// to WooCommerce's own show/hide pass, which already handles the
		// combination.
		const sharedWithCurrentType = ($el) => $el.hasClass(`show_if_${productType}`);

		$(".show_if_arraysubs_subscription_box").each(function () {
			const $el = $(this);
			$el.toggle(isBox || sharedWithCurrentType($el));
		});

		$(".hide_if_arraysubs_subscription_box").each(function () {
			const $el = $(this);

			if (isBox) {
				$el.hide();
				return;
			}

			if (!$el.is('[class*="show_if_"]') || sharedWithCurrentType($el)) {
				$el.show();
			}
		});

		if (isBox) {
			// WooCommerce hides General for unknown types — force it back.
			$("ul.wc-tabs li.general_options").show();
			$("ul.wc-tabs li.general_options a").trigger("click");
			// Pricing is selection-driven; the core pricing group stays hidden.
			$(".options_group.pricing").hide();
		}
	};

	$("body").on("change", "select#product-type", () => {
		// WooCommerce re-shows groups on type change; run after its handler.
		setTimeout(updateVisibility, 10);
	});

	setTimeout(updateVisibility, 100);
};

if (window.jQuery) {
	window.jQuery(() => {
		mountEditor();
		initTypeToggle(window.jQuery);
	});
} else {
	document.addEventListener("DOMContentLoaded", mountEditor);
}
