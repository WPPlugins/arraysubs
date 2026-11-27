/**
 * Default restricted message editors (Settings → Content Gate).
 *
 * Visitors who are not signed in and signed-in visitors without access each get
 * their own default, so a signed-in customer is never asked to sign in.
 *
 * @package ArraySubs
 */

import React, { useEffect, useState } from "react";
import { __ } from "@wordpress/i18n";
import { buildUrl } from "@libs/url";
import RichTextField from "@libs/form-builder/fields/RichText";
import SpinnerButton from "@libs/confirm-dialog/SpinnerButton";
import PageLoader from "../PageLoader";
import { ToastContainer } from "@libs/toast";
import { useToast } from "@libs/toast/useToast";
import { updateSettingsLastSavedAt } from "@/pages/Settings/settingsHelpers";
import { DEFAULT_MESSAGE_SECTION } from "./DefaultMessageHelp";

const EMPTY_MESSAGES = { default_message: "", default_member_message: "" };

const pickMessages = (data = {}) => ({
  default_message: data.default_message || "",
  default_member_message: data.default_member_message || "",
});

const DefaultMessageSettings = () => {
  const { env } = window.arraySubs;
  const [messages, setMessages] = useState(EMPTY_MESSAGES);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [loadFailed, setLoadFailed] = useState(false);
  const { toasts, showToast, removeToast } = useToast();
  const endpoint = buildUrl(
    `${env.apiBaseUrl}arraysubs/v1/members-access/settings`,
    {},
  );

  const setMessage = (key) => (value) =>
    setMessages((current) => ({ ...current, [key]: value }));

  const loadSettings = async () => {
    setLoading(true);
    setLoadFailed(false);
    try {
      const response = await fetch(endpoint, {
        headers: { "X-WP-Nonce": env.nonce },
      });
      if (!response.ok) {
        throw new Error(
          __("Could not load the default messages. Please try again.", "arraysubs"),
        );
      }
      const result = await response.json();
      setMessages(pickMessages(result.data));
    } catch (error) {
      setLoadFailed(true);
      showToast(error.message, "error");
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    loadSettings();
  }, []);

  const saveMessages = async () => {
    if (saving || loading || loadFailed) return;
    const submitted = messages;
    setSaving(true);
    try {
      const response = await fetch(endpoint, {
        method: "POST",
        headers: {
          "X-WP-Nonce": env.nonce,
          "Content-Type": "application/json",
        },
        // Partial update: leave access rules and other settings untouched.
        body: JSON.stringify(submitted),
      });
      const result = await response.json();
      if (!response.ok || !result.success) {
        throw new Error(
          result.message ||
            __("Could not save the default messages. Please try again.", "arraysubs"),
        );
      }
      const saved = pickMessages(result.data);
      // Keep any edits made while the request was in flight.
      setMessages((current) => ({
        default_message:
          current.default_message === submitted.default_message
            ? saved.default_message
            : current.default_message,
        default_member_message:
          current.default_member_message === submitted.default_member_message
            ? saved.default_member_message
            : current.default_member_message,
      }));
      updateSettingsLastSavedAt(result.settings_last_saved_at);
      showToast(__("Default messages saved.", "arraysubs"), "success");
    } catch (error) {
      showToast(error.message, "error");
    } finally {
      setSaving(false);
    }
  };

  const toolbar = "bold italic | bullist numlist | link unlink | removeformat";

  return (
    <section
      id={`arraysubs-content-gate-${DEFAULT_MESSAGE_SECTION}`}
      className="arraysubs-card arraysubs-content-gate__message"
      aria-labelledby="arraysubs-default-message-title"
    >
      <h3 id="arraysubs-default-message-title" className="arraysubs-card__title">
        {__("Default Restricted Message", "arraysubs")}
      </h3>
      <p className="arraysubs-card__description">
        {__(
          "Shown wherever protected content has no message of its own: full page gates, the Restricted Content block, Elementor containers, the restriction shortcode, and Member Access rules. Placeholders: {site_name}, {login_link} (returns to the same page after signing in) and {pricing_link}.",
          "arraysubs",
        )}
      </p>

      {loading ? (
        <PageLoader />
      ) : loadFailed ? (
        <SpinnerButton type="button" onClick={loadSettings} loading={loading}>
          {__("Retry Loading", "arraysubs")}
        </SpinnerButton>
      ) : (
        <>
          <RichTextField
            standalone
            translatable
            label={__("Visitors who are not signed in", "arraysubs")}
            help={__("Leave it empty to use the built-in message.", "arraysubs")}
            value={messages.default_message}
            onChange={setMessage("default_message")}
            height={220}
            toolbar={toolbar}
          />
          <RichTextField
            standalone
            translatable
            label={__("Signed-in customers without access", "arraysubs")}
            help={__(
              "These customers are already signed in, so do not ask them to sign in. Leave it empty to use: “Your account does not include this content yet. Subscribe or upgrade your plan to access it.” A member still waiting for a rule's Timing delay is told when the content unlocks instead.",
              "arraysubs",
            )}
            value={messages.default_member_message}
            onChange={setMessage("default_member_message")}
            height={180}
            toolbar={toolbar}
          />
        </>
      )}

      <div className="arraysubs-content-gate__message-actions">
        <SpinnerButton
          type="button"
          className="button button-primary"
          loading={saving}
          loadingText={__("Saving…", "arraysubs")}
          disabled={loading || loadFailed}
          onClick={saveMessages}
        >
          {__("Save Default Messages", "arraysubs")}
        </SpinnerButton>
        <span className="arraysubs-content-gate__message-hint">
          {__("A custom message on a gate or rule overrides these.", "arraysubs")}
        </span>
      </div>
      <ToastContainer toasts={toasts} removeToast={removeToast} />
    </section>
  );
};

export default DefaultMessageSettings;
