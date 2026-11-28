/**
 * Subscription Box — storefront builder.
 *
 * Drives the overlay wizard rendered by views/box-builder.php: step
 * navigation, quantity steppers, live pricing (tiers/freebies hint),
 * per-element validation, upload handling, and the AJAX add-to-cart.
 * The server independently re-validates everything and is the price
 * authority — client math is display-only.
 */

import "@scss/subscription-box/frontend.scss";
import { _n } from "@wordpress/i18n";
import { renderBoxReview } from "./subscription-box/review";
import { setButtonLoading } from "./customer-portal/uiHelpers";

function createBoxBuilder($overlay, cfg) {
	"use strict";
	const $ = window.jQuery;
	const $form = $overlay.find(".arraysubs-box-form");

	const $steps = $form.find(".arraysubs-box-step");
	const $prev = $form.find(".arraysubs-box-prev");
	const $next = $form.find(".arraysubs-box-next");
	const $submit = $form.find(".arraysubs-box-submit");
	const $notice = $form.find(".arraysubs-box-notice");
	const $totalAmount = $form.find("[data-box-total]");
	const $totalSubtotal = $form.find(".arraysubs-box-totals__subtotal");
	const $hint = $form.find("[data-box-hint]");

	let currentStep = 0;
	const uploads = {}; // element_id => signed token from the upload endpoint
	const pendingUploads = {}; // element_id => true while an upload is in flight
	const uploadAttempts = {}; // element_id => id of the latest file change

	// -------------------------------------------------------------------
	// Money formatting (mirrors wc_price with localized separators)
	// -------------------------------------------------------------------
	const formatMoney = (amount) => {
		const c = cfg.currency;
		const fixed = Number(amount).toFixed(c.decimals);
		const [intPart, decPart] = fixed.split(".");
		const grouped = intPart.replace(/\B(?=(\d{3})+(?!\d))/g, c.thousandSep);
		const number = decPart !== undefined ? grouped + c.decimalSep + decPart : grouped;
		return c.format
			.replace("%1$s", c.symbol)
			.replace("%2$s", number);
	};

	const sprintf = (template, ...args) => {
		let i = 0;
		return template
			.replace(/%(\d+)\$[sd]/g, (m, n) => String(args[Number(n) - 1]))
			.replace(/%%/g, "\u0000")
			.replace(/%[sd]/g, () => String(args[i++]))
			.replace(/\u0000/g, "%");
	};

	// -------------------------------------------------------------------
	// Selection + pricing
	// -------------------------------------------------------------------
	const collectSelection = () => {
		const selections = {};
		let subtotal = 0;
		let count = 0;

		$form.find(".arraysubs-box-element--products").each(function () {
			const $element = $(this);
			const elementId = $element.data("element-id");
			const rows = [];

			$element.find(".arraysubs-box-card").each(function () {
				const $card = $(this);
				const qty = parseInt($card.find(".arraysubs-box-qty-input").val(), 10) || 0;
				if (qty > 0) {
					rows.push({ product_id: Number($card.data("product-id")), qty });
					subtotal += Number($card.data("price")) * qty;
					count += qty;
				}
			});

			if (rows.length) {
				selections[elementId] = rows;
			}
		});

		return { selections, subtotal, count };
	};

	const findRange = (basisValue) => {
		const d = cfg.discounts;
		let index = 0;
		(d.boundaries || []).forEach((boundary) => {
			if (basisValue >= Number(boundary)) {
				index += 1;
			}
		});
		return { index, range: (d.ranges || [])[index] || null };
	};

	const updateTotals = () => {
		const { subtotal, count } = collectSelection();
		const isCount = cfg.discounts.basis === "total_count";
		const basisValue = isCount ? count : subtotal;
		const { index, range } = findRange(basisValue);

		let discountValue = 0;
		if (range && range.discount && range.discount.type === "fixed") {
			discountValue = Math.min(subtotal, Number(range.discount.amount));
		} else if (range && range.discount && range.discount.type === "percent") {
			discountValue = (subtotal * Number(range.discount.amount)) / 100;
		}

		const total = Math.max(0, subtotal - discountValue);

		$totalAmount.text(formatMoney(total));
		if (discountValue > 0) {
			$totalSubtotal.text(formatMoney(subtotal)).prop("hidden", false);
		} else {
			$totalSubtotal.prop("hidden", true);
		}

		// Hint line: current savings/freebies, then the next tier teaser.
		const hints = [];
		if (discountValue > 0) {
			hints.push(sprintf(cfg.i18n.discountHint, formatMoney(discountValue)));
		}
		if (range && Array.isArray(range.freebies) && range.freebies.length) {
			const names = range.freebies
				.map((id) => cfg.freebieNames[id])
				.filter(Boolean)
				.join(", ");
			if (names) {
				hints.push(sprintf(cfg.i18n.freebieHint, names));
			}
		}

		const boundaries = cfg.discounts.boundaries || [];
		if (index < boundaries.length) {
			const nextRange = (cfg.discounts.ranges || [])[index + 1];
			const gap = Number(boundaries[index]) - basisValue;
			if (nextRange && gap > 0) {
				const perks = [];
				if (nextRange.discount && nextRange.discount.type === "percent" && nextRange.discount.amount > 0) {
					perks.push(sprintf(cfg.i18n.percentOff, nextRange.discount.amount));
				}
				if (nextRange.discount && nextRange.discount.type === "fixed" && nextRange.discount.amount > 0) {
					perks.push(sprintf(cfg.i18n.amountOff, formatMoney(nextRange.discount.amount)));
				}
				const freebies = (nextRange.freebies || [])
					.map((id) => cfg.freebieNames[id])
					.filter(Boolean);
				if (freebies.length) {
					perks.push(freebies.join(", "));
				}
				if (perks.length) {
					hints.push(
						isCount
							? sprintf(/* translators: 1: item count, 2: unlocked benefits. */ _n("Add %1$d more item to unlock: %2$s", "Add %1$d more items to unlock: %2$s", Math.ceil(gap), "arraysubs"), Math.ceil(gap), perks.join(" + "))
							: sprintf(cfg.i18n.nextTierValue, formatMoney(gap), perks.join(" + "))
					);
				}
			}
		}

		// Build with text nodes so product/freebie names can never inject markup.
		$hint.empty();
		hints.forEach((h) => $("<span/>").text(h).appendTo($hint));
	};

	// -------------------------------------------------------------------
	// Notices + loading
	// -------------------------------------------------------------------
	let noticeTimer = null;
	// Step index whose item-count rule the notice currently reports, so the
	// notice can go away as soon as the customer fixes the selection.
	let countNoticeStep = null;
	const hideNotice = () => {
		clearTimeout(noticeTimer);
		countNoticeStep = null;
		$notice.prop("hidden", true);
	};
	const showNotice = (message, stepIndex = null) => {
		$notice.text(message).prop("hidden", false);
		countNoticeStep = stepIndex;
		clearTimeout(noticeTimer);
		noticeTimer = setTimeout(hideNotice, 6000);
	};

	// -------------------------------------------------------------------
	// Step navigation + validation
	// -------------------------------------------------------------------
	const showStep = (index) => {
		currentStep = index;
		$steps.removeClass("is-active").filter(`[data-step-index="${index}"]`).addClass("is-active");

		// Chips reflect progress: done (behind), active (current), upcoming.
		$form
			.closest(".arraysubs-box-modal")
			.find(".arraysubs-box-chip")
			.each(function () {
				const chipIndex = Number($(this).data("step-chip"));
				$(this)
					.toggleClass("is-active", chipIndex === index)
					.toggleClass("is-done", chipIndex < index)
					.attr("aria-current", chipIndex === index ? "step" : null);
				if (chipIndex === index) {
					this.scrollIntoView({ block: "nearest", inline: "nearest" });
				}
			});

		$prev.prop("hidden", index === 0);
		const isLast = index === $steps.length - 1;
		if (isLast) {
			renderBoxReview($form, formatMoney, uploads);
		}
		$next.prop("hidden", isLast);
		$submit.prop("hidden", !isLast);
		hideNotice();

		const $body = $form.find(".arraysubs-box-modal__body");
		$body.scrollTop(0);
	};

	// Item-count rule of one product/categories element: the message to show,
	// or "" when the selection fits.
	const productElementError = ($element) => {
		const min = parseInt($element.data("min"), 10) || 0;
		const max = parseInt($element.data("max"), 10) || 0;
		let qty = 0;
		$element.find(".arraysubs-box-qty-input").each(function () {
			qty += parseInt($(this).val(), 10) || 0;
		});
		if (min > 0 && qty < min) {
			return sprintf(/* translators: %d: minimum item count. */ _n("Please select at least %d item in this step.", "Please select at least %d items in this step.", min, "arraysubs"), min);
		}
		if (max > 0 && qty > max) {
			return sprintf(/* translators: %d: maximum item count. */ _n("You can select at most %d item in this step.", "You can select at most %d items in this step.", max, "arraysubs"), max);
		}
		return "";
	};

	const inputHasValue = ($element, type, elementId) => {
		if (type === "text" || type === "textarea") {
			return String($element.find(".arraysubs-box-field").val() || "").trim() !== "";
		}
		if (type === "select") {
			return String($element.find("select").val() || "") !== "";
		}
		if (type === "checkbox" || type === "multiselect") {
			return $element.find('input[type="checkbox"]:checked').length > 0;
		}
		if (type === "upload") {
			return !!uploads[elementId];
		}
		return true;
	};

	// Inputs checked by Next/submit at least once; from then on they are
	// re-checked on every edit, so an error never outlives its cause.
	const checkedInputs = new Set();

	// Required check + in-flight upload guard for one input element. A live
	// check (while the customer edits) counts a file still uploading as an
	// answer, so its error clears instead of switching to "Uploading…".
	const validateInputElement = ($element, { live = false } = {}) => {
		const required = String($element.data("required")) === "1";
		const type = $element.data("element-type");
		const elementId = $element.data("element-id");
		const uploading = type === "upload" && !!pendingUploads[elementId];

		let message = "";
		if (uploading && !live) {
			// Block progressing/submitting while a file is still uploading.
			message = cfg.i18n.uploading;
		} else if (required && !uploading && !inputHasValue($element, type, elementId)) {
			message = cfg.i18n.required;
		}

		checkedInputs.add(elementId);
		$element.find(".arraysubs-box-element__error").text(message).prop("hidden", message === "");
		return message === "";
	};

	const revalidateInput = ($element) => {
		if ($element.length && checkedInputs.has($element.data("element-id"))) {
			validateInputElement($element, { live: true });
		}
	};

	// First item-count problem of a step's product/categories elements, or "".
	const stepCountError = (index) =>
		$steps
			.filter(`[data-step-index="${index}"]`)
			.find(".arraysubs-box-element--products")
			.toArray()
			.map((element) => productElementError($(element)))
			.find((message) => message !== "") || "";

	// Keep the item-count notice in step with the selection: hide it once the
	// step fits, or show the rule that still fails.
	const refreshCountNotice = () => {
		if (countNoticeStep === null) {
			return;
		}
		const message = stepCountError(countNoticeStep);
		if (message === "") {
			hideNotice();
		} else {
			$notice.text(message);
		}
	};

	const validateStep = (index) => {
		const $step = $steps.filter(`[data-step-index="${index}"]`);

		// Product/categories elements: min/max totals, first problem only.
		const productError = stepCountError(index);
		if (productError) {
			showNotice(productError, index);
			return false;
		}

		// Input elements: every field is checked so no earlier error is left over.
		let valid = true;
		$step.find(".arraysubs-box-element--input").each(function () {
			if (!validateInputElement($(this))) {
				valid = false;
			}
		});

		return valid;
	};

	// -------------------------------------------------------------------
	// Payload collection
	// -------------------------------------------------------------------
	const collectInputs = () => {
		const inputs = {};

		$form.find(".arraysubs-box-element--input").each(function () {
			const $element = $(this);
			const type = $element.data("element-type");
			const elementId = $element.data("element-id");

			if (type === "text" || type === "textarea") {
				inputs[elementId] = String($element.find(".arraysubs-box-field").val() || "");
			} else if (type === "select") {
				inputs[elementId] = String($element.find("select").val() || "");
			} else if (type === "checkbox") {
				const $checked = $element.find('input[type="checkbox"]:checked');
				const isSingle = $element.find(".arraysubs-box-choices").length === 0;
				if (isSingle) {
					inputs[elementId] = $checked.length ? "yes" : "";
				} else {
					inputs[elementId] = $checked.map(function () {
						return String($(this).val());
					}).get();
				}
			} else if (type === "multiselect") {
				inputs[elementId] = $element.find('input[type="checkbox"]:checked').map(function () {
					return String($(this).val());
				}).get();
			} else if (type === "upload" && uploads[elementId]) {
				inputs[elementId] = uploads[elementId];
			}
		});

		return inputs;
	};

	// -------------------------------------------------------------------
	// Events
	// -------------------------------------------------------------------
	let opener = null;
	const openOverlay = (trigger) => {
		opener = trigger;
		$overlay.appendTo(document.body);
		$overlay.addClass("is-open").attr("aria-hidden", "false");
		$("body").addClass("arraysubs-box-no-scroll");
		showStep(0);
		updateTotals();
		$overlay.trigger("arraysubs:box:opened");
		$overlay.find(".arraysubs-box-modal__close").trigger("focus");
	};

	const closeOverlay = () => {
		$overlay.removeClass("is-open").attr("aria-hidden", "true");
		$("body").removeClass("arraysubs-box-no-scroll");
		opener?.focus();
	};

	$overlay.on("click", function (event) {
		if (event.target === this) {
			closeOverlay();
		}
	});
	$overlay.find(".arraysubs-box-modal__close").on("click", closeOverlay);
	$overlay.on("keydown", (event) => {
		if (event.key === "Escape") {
			closeOverlay();
		}
		if (event.key === "Tab") {
			const $focusable = $overlay.find('a[href], button, input, select, textarea, [tabindex="0"]').filter(":visible:not(:disabled)");
			const first = $focusable[0];
			const last = $focusable[$focusable.length - 1];
			if (event.shiftKey && event.target === first) {
				event.preventDefault();
				last?.focus();
			} else if (!event.shiftKey && event.target === last) {
				event.preventDefault();
				first?.focus();
			}
		}
	});

	// Quantity steppers.
	const selectionChanged = () => {
		updateTotals();
		refreshCountNotice();
	};

	$form.on("click", ".arraysubs-box-qty-plus", function () {
		const $card = $(this).closest(".arraysubs-box-card");
		const $input = $card.find(".arraysubs-box-qty-input");
		const max = parseInt($card.data("max"), 10) || 99;
		const next = (parseInt($input.val(), 10) || 0) + 1;
		if (next > max) {
			showNotice(sprintf(cfg.i18n.maxQty, max));
			return;
		}
		$input.val(next).prop("hidden", false);
		$card.find(".arraysubs-box-qty-minus").prop("hidden", false);
		$card.addClass("is-selected");
		selectionChanged();
	});

	$form.on("click", ".arraysubs-box-qty-minus", function () {
		const $card = $(this).closest(".arraysubs-box-card");
		const $input = $card.find(".arraysubs-box-qty-input");
		const next = Math.max(0, (parseInt($input.val(), 10) || 0) - 1);
		$input.val(next);
		if (next === 0) {
			$input.prop("hidden", true);
			$card.find(".arraysubs-box-qty-minus").prop("hidden", true);
			$card.removeClass("is-selected");
		}
		selectionChanged();
	});

	$form.on("change", ".arraysubs-box-qty-input", function () {
		const $card = $(this).closest(".arraysubs-box-card");
		const max = parseInt($card.data("max"), 10) || 99;
		let value = parseInt($(this).val(), 10) || 0;
		value = Math.max(0, Math.min(value, max));
		$(this).val(value);
		if (value === 0) {
			$(this).prop("hidden", true);
			$card.find(".arraysubs-box-qty-minus").prop("hidden", true);
			$card.removeClass("is-selected");
		}
		selectionChanged();
	});

	// Uploads: send immediately, keep the signed token for the payload.
	$form.on("change", ".arraysubs-box-upload__input", function () {
		const input = this;
		const $element = $(input).closest(".arraysubs-box-element--input");
		const $upload = $(input).closest(".arraysubs-box-upload");
		const $status = $upload.find(".arraysubs-box-upload__status");
		const elementId = $element.data("element-id");
		const file = input.files && input.files[0];

		// Every change supersedes an upload still in flight for this field, so
		// a late response can never restore a file the field no longer shows.
		const attempt = (uploadAttempts[elementId] || 0) + 1;
		uploadAttempts[elementId] = attempt;
		const isLatest = () => uploadAttempts[elementId] === attempt;

		if (!file) {
			delete uploads[elementId];
			delete pendingUploads[elementId];
			$status.text("");
			revalidateInput($element);
			return;
		}

		const maxMb = parseInt($upload.data("max-mb"), 10) || 5;
		if (file.size > maxMb * 1024 * 1024) {
			// The field is emptied, so an earlier upload must not be sent either.
			delete uploads[elementId];
			delete pendingUploads[elementId];
			$status.text("");
			showNotice(sprintf(cfg.i18n.fileTooLarge, maxMb));
			input.value = "";
			revalidateInput($element);
			return;
		}

		const data = new FormData();
		data.append("action", "arraysubs_box_upload");
		data.append("nonce", cfg.nonce);
		data.append("product_id", cfg.productId);
		data.append("element_id", elementId);
		data.append("file", file);

		delete uploads[elementId];
		pendingUploads[elementId] = true;
		$status.text(cfg.i18n.uploading);
		revalidateInput($element);

		$.ajax({
			url: cfg.ajaxUrl,
			method: "POST",
			data,
			processData: false,
			contentType: false,
		})
			.done((response) => {
				if (!isLatest()) {
					return;
				}
				if (response && response.success && response.data && response.data.token) {
					uploads[elementId] = response.data.token;
					$status.text(response.data.name);
				} else {
					const message =
						response && response.data && response.data.message
							? response.data.message
							: cfg.i18n.uploadFailed;
					$status.text("");
					showNotice(message);
					input.value = "";
				}
			})
			.fail(() => {
				if (!isLatest()) {
					return;
				}
				$status.text("");
				showNotice(cfg.i18n.uploadFailed);
				input.value = "";
			})
			.always(() => {
				if (!isLatest()) {
					return;
				}
				delete pendingUploads[elementId];
				revalidateInput($element);
			});
	});

	// Text, textarea, select and checkbox answers: re-check on every edit once
	// Next has checked the field (uploads re-check from the handler above).
	$form.on("input change", ".arraysubs-box-element--input :input:not(.arraysubs-box-upload__input)", function () {
		revalidateInput($(this).closest(".arraysubs-box-element--input"));
	});

	// Navigation.
	$form.on("click", "[data-review-edit]", function () {
		showStep(Number($(this).attr("data-review-edit")));
	});
	$prev.on("click", () => showStep(Math.max(0, currentStep - 1)));
	$next.on("click", () => {
		if (validateStep(currentStep)) {
			showStep(Math.min($steps.length - 1, currentStep + 1));
		}
	});

	// Submit → AJAX add to cart.
	$form.on("submit", function (event) {
		event.preventDefault();
		if ($submit.prop("disabled")) {
			return;
		}
		// Enter in an earlier field must go through the review, just like Next.
		if (currentStep < $steps.length - 1) {
			$next.trigger("click");
			return;
		}

		for (let i = 0; i <= currentStep; i++) {
			if (!validateStep(i)) {
				showStep(i);
				validateStep(i);
				return;
			}
		}

		const { selections, subtotal } = collectSelection();
		if (subtotal <= 0 || Object.keys(selections).length === 0) {
			showNotice(cfg.i18n.emptyBox);
			return;
		}

		if (!$form[0].reportValidity()) {
			return;
		}

		setButtonLoading($submit, true, cfg.i18n.adding);

		$.post(cfg.ajaxUrl, {
			...Object.fromEntries($form.serializeArray().map(({ name, value }) => [name, value])),
			action: "arraysubs_box_add_to_cart",
			nonce: cfg.nonce,
			product_id: cfg.productId,
			payload: JSON.stringify({ selections, inputs: collectInputs() }),
		})
			.done((response) => {
				if (response && response.success && response.data && response.data.redirect_url) {
					window.location.href = response.data.redirect_url;
					return;
				}
				setButtonLoading($submit, false);
				const message =
					response && response.data && response.data.message
						? response.data.message
						: cfg.i18n.genericError;
				showNotice(message);
			})
			.fail((xhr) => {
				setButtonLoading($submit, false);
				const message =
					xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message
						? xhr.responseJSON.data.message
						: cfg.i18n.genericError;
				showNotice(message);
			});
	});

	updateTotals();
	return openOverlay;
}

// Delegation also covers WooCommerce Product Collection pagination. Capture
// the click before its product-navigation handler can follow the fallback URL.
document.addEventListener("click", (event) => {
	const trigger = event.target.closest("[data-arraysubs-box-open]");
	if (!trigger || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
		return;
	}
	const overlay = document.getElementById(trigger.dataset.arraysubsBoxOpen);
	if (!overlay) {
		return;
	}
	event.preventDefault();
	event.stopImmediatePropagation();
	const $overlay = window.jQuery(overlay);
	let open = $overlay.data("boxBuilder");
	if (!open) {
		open = createBoxBuilder($overlay, JSON.parse(overlay.dataset.boxConfig));
		$overlay.data("boxBuilder", open);
	}
	open(trigger);
}, true);
