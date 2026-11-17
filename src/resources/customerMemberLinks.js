import React from "react";
import { addFilter } from "@wordpress/hooks";
import { __ } from "@wordpress/i18n";

// Addons supply extra customer shortcuts only while their feature is live.
addFilter(
  "woocommerce_admin_report_table",
  "arraysubs/customers-member-details-link",
  (reportTableData) => {
    if (reportTableData.endpoint !== "customers") {
      return reportTableData;
    }

    const usernameIndex = (reportTableData.headers || []).findIndex(
      (header) => header.key === "username",
    );
    if (usernameIndex === -1) {
      return reportTableData;
    }

    const actions = (window.arraySubsCustomers?.actions || []).filter(
      (action) => action.base_url && action.label,
    );

    return {
      ...reportTableData,
      rows: (reportTableData.rows || []).map((row, index) => {
        const item = reportTableData.items?.data?.[index];
        const userId = Number(item?.user_id);
        if (!Number.isInteger(userId) || userId <= 0 || !row?.[usernameIndex] || !actions.length) {
          return row;
        }

        const cell = row[usernameIndex];
        const updatedRow = [...row];
        updatedRow[usernameIndex] = {
          ...cell,
          display: (
            <div>
              <div>{cell.display ?? item.username ?? "—"}</div>
              <div className="row-actions visible">
                {actions.map((action, actionIndex) => (
                  <React.Fragment key={action.key}>
                    {actionIndex > 0 ? " | " : null}
                    <span className={action.key}>
                      <a href={`${action.base_url}${userId}`}>{action.label}</a>
                    </span>
                  </React.Fragment>
                ))}
              </div>
            </div>
          ),
          value: cell.value ?? item.username ?? "",
        };
        return updatedRow;
      }),
    };
  },
);

addFilter(
  "woocommerce_admin_report_table",
  "arraysubs/customers-revenue-and-credit-columns",
  (reportTableData) => {
    if (reportTableData.endpoint !== "customers") {
      return reportTableData;
    }

    // Default every customer column on; WooCommerce still owns saved preferences.
    const headers = (reportTableData.headers || []).map((header) => ({
      ...header,
      hiddenByDefault: false,
    }));
    const rows = (reportTableData.rows || []).map((row) => [...row]);
    const spendIndex = headers.findIndex((header) => header.key === "total_spend");
    let insertIndex = spendIndex === -1 ? headers.length : spendIndex + 1;

    for (const column of window.arraySubsCustomers?.columns || []) {
      const key = `arraysubs_${column.key}`;
      if (headers.some((header) => header.key === key)) {
        continue;
      }
      headers.splice(insertIndex, 0, {
        key,
        label: column.label,
        screenReaderLabel: column.help,
        isNumeric: true,
        isSortable: false,
        required: false,
        hiddenByDefault: false,
      });
      rows.forEach((row, index) => {
        const summary = reportTableData.items?.data?.[index]?.arraysubs_customer_summary;
        const value = summary?.[column.key];
        row.splice(insertIndex, 0, {
          display: (
            <span
              title={column.key === "yrr" && summary?.yrr_mixed_currency
                ? __("A combined YRR is unavailable because active subscriptions use multiple currencies.", "arraysubs")
                : column.help}
              dangerouslySetInnerHTML={{ __html: summary?.[column.formatted] || "—" }}
            />
          ),
          value: typeof value === "number" ? value : "",
        });
      });
      insertIndex++;
    }

    return { ...reportTableData, headers, rows };
  },
  20,
);
