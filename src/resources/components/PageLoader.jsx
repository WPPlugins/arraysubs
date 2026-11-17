/**
 * Shared WordPress spinner for admin code and data loading in Free and Pro.
 * Every instance uses the same viewport position, including nested panels.
 *
 * @package ArraySubs
 */
import { createPortal } from "react-dom";
import { __ } from "@wordpress/i18n";
import "./page-loader.scss";

/**
 * @param {Object} props
 * @param {string} [props.label] Accessible status; never displayed visually.
 * @param {string} [props.className] Additional loading-state class.
 */
const PageLoader = ({ label = __("Loading…", "arraysubs"), className = "" }) =>
  createPortal(
    <div
      className={`arraysubs-page-loader ${className}`.trim()}
      role="status"
      aria-live="polite"
    >
      <span className="spinner is-active" aria-hidden="true" />
      <span className="screen-reader-text">{label}</span>
    </div>,
    // Fixed elements inside transformed panels otherwise move with the panel.
    document.body,
  );

export default PageLoader;
