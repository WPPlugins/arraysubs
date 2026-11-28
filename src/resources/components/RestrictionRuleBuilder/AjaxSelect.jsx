/**
 * AjaxSelect Component
 *
 * A searchable select that fetches options from REST API
 *
 * @package ArraySubs
 */

import React, {
  useState,
  useEffect,
  useLayoutEffect,
  useMemo,
  useRef,
  useCallback,
} from "react";
import { __, sprintf } from "@wordpress/i18n";
import { decodeEntities } from "@wordpress/html-entities";
import { ChevronDown, X, Search, Loader2 } from "lucide-react";
import { buildRestUrl } from "@/libs/url";

/**
 * AjaxSelect Component
 *
 * @param {Object} props Component props
 * @param {*} props.value Current value (array for multiple, string/number for single)
 * @param {Function} props.onChange Callback when value changes
 * @param {string} props.endpoint REST API endpoint for fetching options
 * @param {Array} props.options Optional fixed options instead of a REST endpoint
 * @param {string} props.label Accessible name for the selector
 * @param {string} props.labelledBy ID of the visible field label
 * @param {boolean} props.multiple Whether multiple selection is allowed
 * @param {string} props.placeholder Placeholder text
 * @param {*} props.dependsOnValue Value of the field this depends on
 */
const AjaxSelect = ({
  value,
  onChange,
  endpoint,
  options: staticOptions,
  label,
  labelledBy,
  multiple = false,
  placeholder = __("Select...", "arraysubs"),
  dependsOnValue = null,
}) => {
  const { env } = window.arraySubs || {};
  const localOptions = useMemo(
    () => staticOptions?.map((option) => ({
      value: option.value ?? option,
      label: decodeEntities(String(option.label ?? option)),
    })),
    [staticOptions],
  );

  const [isOpen, setIsOpen] = useState(false);
  const [opensUp, setOpensUp] = useState(false);
  const [menuHeight, setMenuHeight] = useState(null);
  const [searchTerm, setSearchTerm] = useState("");
  const [options, setOptions] = useState([]);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState(null);
  // Resolved labels for values the dropdown has never listed. Saved rules only
  // store ids/slugs, so without this the trigger renders raw ids (e.g. "233").
  const [labels, setLabels] = useState({});

  const wrapperRef = useRef(null);
  const triggerRef = useRef(null);
  const dropdownRef = useRef(null);
  const searchInputRef = useRef(null);
  const abortControllerRef = useRef(null);
  const cacheRef = useRef(new Map());
  // Read the latest labels inside the resolve effect without making `labels` a
  // dependency of it, which would re-run the effect on every resolve.
  const labelsRef = useRef(labels);
  labelsRef.current = labels;

  /**
   * Normalize endpoint config into route type + query params.
   */
  const getEndpointConfig = useCallback(() => {
    const [endpointType = "", endpointQuery = ""] = String(
      endpoint || "",
    ).split("?");
    const params = Object.fromEntries(
      new URLSearchParams(endpointQuery).entries(),
    );

    if (
      dependsOnValue !== null &&
      dependsOnValue !== undefined &&
      dependsOnValue !== ""
    ) {
      if (endpointType === "terms") {
        params.taxonomy = dependsOnValue;
      } else if (endpointType === "variations") {
        params.product_id = dependsOnValue;
      } else {
        params.depends_on = dependsOnValue;
      }
    }

    return {
      endpointType,
      params,
    };
  }, [dependsOnValue, endpoint]);

  /**
   * Request option rows from the shared select-options endpoint.
   *
   * Results are cached per (endpoint + params) so reopening a dropdown or
   * re-resolving the same saved ids does not hit the network again.
   */
  const requestOptions = useCallback(
    async (extraParams = {}, signal = undefined) => {
      const { endpointType, params } = getEndpointConfig();

      if (!endpointType) {
        return [];
      }

      const query = { ...params, ...extraParams };
      const cacheKey = `${endpointType}:${new URLSearchParams(query).toString() || "none"}`;

      if (cacheRef.current.has(cacheKey)) {
        return cacheRef.current.get(cacheKey);
      }

      const url = buildRestUrl(
        env?.apiBaseUrl || "/wp-json",
        "arraysubs/v1/members-access/select-options",
        {
          type: endpointType,
          ...query,
        },
      );

      const response = await fetch(url, {
        headers: {
          "X-WP-Nonce": env?.nonce,
        },
        signal,
      });

      if (!response.ok) {
        // Never cache a failure — a bad nonce or a transient error must not
        // stick as a permanent "No options available" for this query.
        throw new Error(__("Failed to load options", "arraysubs"));
      }

      const data = await response.json();
      const fetchedOptions = data.data || data.options || [];

      const normalized = (
        Array.isArray(fetchedOptions) ? fetchedOptions : []
      ).map((opt) =>
        typeof opt === "object" && opt !== null
          ? {
              value: opt.value ?? opt.id,
              label: decodeEntities(
                String(opt.label ?? opt.name ?? opt.title ?? ""),
              ),
            }
          : { value: opt, label: decodeEntities(String(opt)) },
      );

      cacheRef.current.set(cacheKey, normalized);

      return normalized;
    },
    [env, getEndpointConfig],
  );

  /**
   * Currently selected values, normalized to a flat array.
   */
  const selectedValues = useMemo(() => {
    if (multiple) {
      return Array.isArray(value)
        ? value.filter((v) => v !== "" && v !== null && v !== undefined)
        : [];
    }

    return value !== "" && value !== null && value !== undefined ? [value] : [];
  }, [value, multiple]);

  const selectedKey = selectedValues.map(String).join(",");

  /**
   * Resolve labels for values that were loaded from saved settings.
   *
   * The dropdown only fetches while it is open, so a saved rule would otherwise
   * render its raw ids. The endpoint's `include` parameter returns exactly the
   * requested rows for id-based types (products, variations, terms, posts);
   * slug-based types (roles, taxonomies, post types, features) return their full
   * list and the matching rows are picked out of it.
   */
  useEffect(() => {
    if (localOptions) {
      return undefined;
    }

    const missing = selectedValues.filter(
      (v) => labelsRef.current[String(v)] === undefined,
    );

    if (missing.length === 0) {
      return undefined;
    }

    let cancelled = false;

    requestOptions({ include: missing.map(String).join(",") })
      .then((rows) => {
        if (cancelled || rows.length === 0) {
          return;
        }

        setLabels((prev) => {
          const next = { ...prev };
          rows.forEach((row) => {
            next[String(row.value)] = row.label;
          });
          return next;
        });
      })
      .catch(() => {
        // A failed resolve just leaves the raw value on screen; the dropdown
        // still works and will fill the label in once it lists the option.
      });

    return () => {
      cancelled = true;
    };
    // `labels` is intentionally excluded — it is read through labelsRef so a
    // resolve does not retrigger this effect.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [selectedKey, requestOptions, localOptions]);

  /**
   * Load options when opening, searching, or dependency changes
   */
  useEffect(() => {
    if (!isOpen || localOptions) {
      return undefined;
    }

    let cancelled = false;

    if (abortControllerRef.current) {
      abortControllerRef.current.abort();
    }

    const controller = new AbortController();
    abortControllerRef.current = controller;

    setLoading(true);
    setError(null);

    const timeoutId = window.setTimeout(() => {
      const search = searchTerm.trim();

      requestOptions(search ? { search } : {}, controller.signal)
        .then((rows) => {
          if (cancelled) {
            return;
          }

          setOptions(rows);
          setLoading(false);

          // Listing an option is also the cheapest way to learn its label.
          if (rows.length > 0) {
            setLabels((prev) => {
              const next = { ...prev };
              rows.forEach((row) => {
                next[String(row.value)] = row.label;
              });
              return next;
            });
          }
        })
        .catch((err) => {
          if (cancelled || err.name === "AbortError") {
            return;
          }

          setError(err.message);
          setOptions([]);
          setLoading(false);
        });
    }, 250);

    return () => {
      cancelled = true;
      window.clearTimeout(timeoutId);
    };
  }, [isOpen, searchTerm, requestOptions, localOptions]);

  /**
   * Clear the value when the field this one depends on actually changes.
   *
   * This must not fire on mount: the ref starts at the incoming prop, so the
   * first run is a no-op and a saved selection survives the initial render.
   * Firing on mount used to wipe every dependent selection (taxonomy → terms)
   * and the next save persisted the empty value.
   */
  const previousDependsOnRef = useRef(dependsOnValue);

  useEffect(() => {
    if (previousDependsOnRef.current === dependsOnValue) {
      return;
    }

    previousDependsOnRef.current = dependsOnValue;

    // Options belong to the previous dependency, so drop them too.
    setOptions([]);
    onChange(multiple ? [] : "");
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [dependsOnValue]);

  /**
   * Handle click outside to close dropdown
   */
  useEffect(() => {
    const handleClickOutside = (event) => {
      if (wrapperRef.current && !wrapperRef.current.contains(event.target)) {
        setIsOpen(false);
        setSearchTerm("");
      }
    };

    document.addEventListener("mousedown", handleClickOutside);
    return () => document.removeEventListener("mousedown", handleClickOutside);
  }, []);

  /**
   * Focus search input when opening
   */
  useEffect(() => {
    if (isOpen && searchInputRef.current) {
      searchInputRef.current.focus({ preventScroll: true });
    }
  }, [isOpen]);

  /**
   * Abort any in-flight request on unmount.
   */
  useEffect(() => {
    return () => {
      if (abortControllerRef.current) {
        abortControllerRef.current.abort();
      }
    };
  }, []);

  /**
   * Narrow the listed options by the typed term.
   *
   * Most endpoints already apply `search` server-side, but the small
   * fully-enumerated ones (roles, taxonomies, post types) ignore it and always
   * return their whole list, so the search box needs this to work there.
   */
  const filteredOptions = useMemo(() => {
    const term = searchTerm.trim().toLowerCase();
    const availableOptions = localOptions || options;

    if (!term) {
      return availableOptions;
    }

    return availableOptions.filter((opt) =>
      String(opt.label).toLowerCase().includes(term),
    );
  }, [options, localOptions, searchTerm]);

  // Keep menus inside the visible scroll area, including drawers with a fixed
  // footer. Recheck after results arrive and when a scroll changes the space.
  useLayoutEffect(() => {
    if (!isOpen) return undefined;

    const positionMenu = () => {
      const trigger = triggerRef.current;
      const dropdown = dropdownRef.current;
      if (!trigger || !dropdown) return;

      let top = 0;
      let bottom = window.innerHeight;
      let parent = wrapperRef.current?.parentElement;
      while (parent && parent !== document.body) {
        if (/(auto|scroll|hidden|clip)/.test(getComputedStyle(parent).overflowY)) {
          const bounds = parent.getBoundingClientRect();
          top = Math.max(top, bounds.top + parent.clientTop);
          bottom = Math.min(bottom, bounds.top + parent.clientTop + parent.clientHeight);
        }
        parent = parent.parentElement;
      }

      const bounds = trigger.getBoundingClientRect();
      const below = bottom - bounds.bottom;
      const above = bounds.top - top;
      const search = dropdown.querySelector(".arraysubs-ajax-select__search");
      const list = dropdown.querySelector(".arraysubs-ajax-select__options");
      const listLimit = parseFloat(getComputedStyle(list).maxHeight) || list.scrollHeight;
      const naturalHeight = search.offsetHeight + Math.min(list.scrollHeight, listLimit) + 2;
      const upwards = below < naturalHeight + 4 && above > below;
      setOpensUp(upwards);
      setMenuHeight(Math.max(0, Math.floor((upwards ? above : below) - 8)));
    };

    positionMenu();
    window.addEventListener("resize", positionMenu);
    window.addEventListener("scroll", positionMenu, true);
    return () => {
      window.removeEventListener("resize", positionMenu);
      window.removeEventListener("scroll", positionMenu, true);
    };
  }, [isOpen, loading, filteredOptions.length, selectedKey]);

  /**
   * Get display label for a value
   */
  const getLabel = (val) => {
    const opt = (localOptions || options).find((o) => String(o.value) === String(val));

    return opt?.label || labels[String(val)] || val;
  };

  /**
   * Handle option selection
   */
  const handleSelect = (optValue) => {
    if (multiple) {
      const currentValues = Array.isArray(value) ? value : [];
      const valueStr = String(optValue);

      if (
        currentValues.includes(valueStr) ||
        currentValues.includes(optValue)
      ) {
        // Remove if already selected
        onChange(currentValues.filter((v) => String(v) !== valueStr));
      } else {
        // Add to selection
        onChange([...currentValues, optValue]);
      }
    } else {
      onChange(optValue);
      setIsOpen(false);
      setSearchTerm("");
    }
  };

  /**
   * Remove a selected value (multiple mode)
   */
  const handleRemove = (valToRemove, e) => {
    e.stopPropagation();
    if (multiple && Array.isArray(value)) {
      onChange(value.filter((v) => String(v) !== String(valToRemove)));
    }
  };

  /**
   * Clear all selections
   */
  const handleClear = (e) => {
    e.stopPropagation();
    onChange(multiple ? [] : "");
    setIsOpen(false);
  };

  /**
   * Check if a value is selected
   */
  const isSelected = (optValue) => {
    if (multiple) {
      const currentValues = Array.isArray(value) ? value : [];
      return currentValues.some((v) => String(v) === String(optValue));
    }
    return String(value) === String(optValue);
  };

  /**
   * Check if there's any value selected
   */
  const hasValue = selectedValues.length > 0;

  return (
    <div
      ref={wrapperRef}
      onKeyDown={(event) => {
        if (event.key === "Escape" && isOpen) {
          event.stopPropagation();
          setIsOpen(false);
          setSearchTerm("");
          triggerRef.current?.focus();
        }
      }}
      className={`arraysubs-ajax-select ${
        isOpen ? "arraysubs-ajax-select--open" : ""
      } ${opensUp ? "arraysubs-ajax-select--opens-up" : ""}`}
    >
      {/* Selected Value Display */}
      <div
        ref={triggerRef}
        role="button"
        tabIndex={0}
        aria-label={label || placeholder}
        aria-labelledby={labelledBy}
        aria-expanded={isOpen}
        className="arraysubs-ajax-select__trigger"
        onClick={() => setIsOpen(!isOpen)}
        onKeyDown={(event) => {
          if (event.target === event.currentTarget &&
            ["Enter", " ", "ArrowDown"].includes(event.key)) {
            event.preventDefault();
            setIsOpen(true);
          }
        }}
      >
        <div className="arraysubs-ajax-select__value">
          {multiple && hasValue ? (
            <div className="arraysubs-ajax-select__tags">
              {selectedValues.map((v) => (
                <span key={v} className="arraysubs-ajax-select__tag">
                  {getLabel(v)}
                  <button
                    type="button"
                    className="arraysubs-ajax-select__tag-remove"
                    aria-label={sprintf(/* translators: %s: item name. */ __("Remove %s", "arraysubs"), getLabel(v))}
                    onClick={(e) => handleRemove(v, e)}
                  >
                    <X size={12} />
                  </button>
                </span>
              ))}
            </div>
          ) : !multiple && hasValue ? (
            <span className="arraysubs-ajax-select__single-value">
              {getLabel(value)}
            </span>
          ) : (
            <span className="arraysubs-ajax-select__placeholder">
              {placeholder}
            </span>
          )}
        </div>

        <div className="arraysubs-ajax-select__indicators">
          {hasValue && (
            <button
              type="button"
              className="arraysubs-ajax-select__clear"
              aria-label={__("Clear selection", "arraysubs")}
              onClick={handleClear}
            >
              <X size={14} />
            </button>
          )}
          <ChevronDown
            size={16}
            className={`arraysubs-ajax-select__chevron ${
              isOpen ? "arraysubs-ajax-select__chevron--open" : ""
            }`}
          />
        </div>
      </div>

      {/* Dropdown */}
      {isOpen && (
        <div
          ref={dropdownRef}
          className="arraysubs-ajax-select__dropdown"
          style={{ maxHeight: menuHeight ?? undefined }}
        >
          {/* Search Input */}
          <div className="arraysubs-ajax-select__search">
            <Search size={14} className="arraysubs-ajax-select__search-icon" />
            <input
              ref={searchInputRef}
              type="text"
              value={searchTerm}
              onChange={(e) => setSearchTerm(e.target.value)}
              placeholder={__("Search...", "arraysubs")}
              aria-label={sprintf(/* translators: %s: item type. */ __("Search %s", "arraysubs"), label || placeholder)}
              className="arraysubs-ajax-select__search-input"
            />
          </div>

          {/* Options List */}
          <div className="arraysubs-ajax-select__options">
            {loading ? (
              <div className="arraysubs-ajax-select__loading">
                <Loader2 size={16} className="arraysubs-ajax-select__spinner" />
                {__("Loading...", "arraysubs")}
              </div>
            ) : error ? (
              <div className="arraysubs-ajax-select__error">{error}</div>
            ) : filteredOptions.length === 0 ? (
              <div className="arraysubs-ajax-select__empty">
                {searchTerm
                  ? __("No matching options", "arraysubs")
                  : __("No options available", "arraysubs")}
              </div>
            ) : (
              filteredOptions.map((opt) => (
                <div
                  key={opt.value}
                  role={multiple ? "checkbox" : "button"}
                  tabIndex={0}
                  aria-checked={multiple ? isSelected(opt.value) : undefined}
                  className={`arraysubs-ajax-select__option ${
                    isSelected(opt.value)
                      ? "arraysubs-ajax-select__option--selected"
                      : ""
                  }`}
                  onClick={() => handleSelect(opt.value)}
                  onKeyDown={(event) => {
                    if (event.key === "Enter" || event.key === " ") {
                      event.preventDefault();
                      handleSelect(opt.value);
                    }
                  }}
                >
                  {multiple && (
                    <span className="arraysubs-ajax-select__checkbox">
                      {isSelected(opt.value) && "✓"}
                    </span>
                  )}
                  <span className="arraysubs-ajax-select__option-label">
                    {opt.label}
                  </span>
                </div>
              ))
            )}
          </div>
        </div>
      )}
    </div>
  );
};

export default AjaxSelect;
