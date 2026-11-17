import { __, sprintf } from "@wordpress/i18n";

/** Rebuild from live controls on every visit so back/edit never leaves stale details. */
export const renderBoxReview = ($form, formatMoney, uploads) => {
	const $ = jQuery;
	const $review = $form.find(".arraysubs-box-review").empty();

	$form.find(".arraysubs-box-step[data-step-title]").each(function () {
		const $step = $(this);
		const title = $step.attr("data-step-title");
		const $section = $("<section/>").addClass("arraysubs-box-review__step").appendTo($review);
		const $header = $("<div/>").addClass("arraysubs-box-review__header").appendTo($section);
		$("<h3/>").text(title).appendTo($header);
		$("<button/>", { type: "button" })
			.addClass("arraysubs-box-review__edit")
			.attr("data-review-edit", $step.attr("data-step-index"))
			.attr("aria-label", sprintf(/* translators: %s: item name. */ __("Edit %s", "arraysubs"), title))
			.text(__("Edit", "arraysubs"))
			.appendTo($header);
		const $details = $("<dl/>").appendTo($section);

		$step.find(".arraysubs-box-element").each(function () {
			const $element = $(this);
			const type = $element.data("element-type");
			const values = [];
			let emptyText = __("Not provided", "arraysubs");

			if ($element.hasClass("arraysubs-box-element--products")) {
				emptyText = __("No items selected", "arraysubs");
				$element.find(".arraysubs-box-card").each(function () {
					const $card = $(this);
					const qty = parseInt($card.find(".arraysubs-box-qty-input").val(), 10) || 0;
					if (qty > 0) {
						values.push(sprintf(
							/* translators: 1: quantity, 2: product name, 3: line price. */
							__("%1$d × %2$s — %3$s", "arraysubs"),
							qty,
							$card.find(".arraysubs-box-card__name").text().trim(),
							formatMoney(Number($card.data("price")) * qty)
						));
					}
				});
			} else if (type === "checkbox" || type === "multiselect") {
				const $checked = $element.find('input[type="checkbox"]:checked');
				if (type === "checkbox" && !$element.find(".arraysubs-box-choices").length) {
					values.push($checked.length ? __("Yes", "arraysubs") : __("No", "arraysubs"));
				} else {
					$checked.each(function () {
						values.push($(this).closest(".arraysubs-box-choice").find("span").text());
					});
				}
			} else if (type === "select") {
				const $select = $element.find("select");
				if ($select.val()) values.push($select.find(":selected").text());
			} else if (type === "upload") {
				if (uploads[$element.data("element-id")]) {
					values.push($element.find(".arraysubs-box-upload__status").text());
				}
			} else {
				const value = String($element.find(".arraysubs-box-field").val() || "").trim();
				if (value) values.push(value);
			}

			const $row = $("<div/>").addClass("arraysubs-box-review__field").appendTo($details);
			// Text nodes keep user input, filenames and product names out of HTML.
			$("<dt/>").text($element.attr("data-element-label") || "").appendTo($row);
			const $value = $("<dd/>").appendTo($row);
			(values.length ? values : [emptyText]).forEach((value) => {
				$("<div/>").text(value).appendTo($value);
			});
		});
	});
};
