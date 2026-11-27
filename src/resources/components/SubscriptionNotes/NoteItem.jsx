import React from "react";
import { __ } from "@wordpress/i18n";
import { Lock, User, Bot, Cog, Shield, CreditCard, Trash2 } from "lucide-react";
import { getDisplayDate } from "@/libs/dateTime";
import SpinnerButton from "@libs/confirm-dialog/SpinnerButton";

/**
 * Note Item Component
 *
 * Displays a single subscription note with metadata and actions.
 *
 * @param {Object} props Component props
 * @param {Object} props.note The note object
 * @param {Function} props.onDelete Handler for deleting the note
 */
const NoteItem = ({ note, onDelete, deleting }) => {
  const isSystem = note.is_system;
  // Only "customer" notes are shown to the customer and only "private" notes
  // are admin-authored hidden notes. Every other stored type (scheduled_job,
  // portal_action_failure, future audit types) is an internal system log.
  const visibility =
    note.note_type === "customer" || note.note_type === "private"
      ? note.note_type
      : "system";
  const actorRole = note.author_role || (isSystem ? "system" : "customer");
  // Internal logs triggered by a customer (e.g. portal_action_failure) keep the
  // customer as the actor, but must not borrow the green Customer badge, which
  // reads as customer visibility. Show the neutral System badge instead and
  // keep the customer's name as plain author text.
  const isCustomerTriggeredLog =
    visibility === "system" && actorRole === "customer";
  const authorRole = isCustomerTriggeredLog ? "system" : actorRole;
  const authorLabel = isCustomerTriggeredLog
    ? __("System", "arraysubs")
    : note.author_label || __("System", "arraysubs");
  const showAuthorName =
    note.author_name &&
    note.author_name !== authorLabel &&
    authorRole !== "admin";

  /**
   * Get the appropriate icon for note visibility
   */
  const getTypeIcon = () => {
    switch (visibility) {
      case "customer":
        return <User size={14} />;
      case "private":
        return <Lock size={14} />;
      default:
        return <Cog size={14} />;
    }
  };

  /**
   * Get the visibility label
   */
  const getTypeLabel = () => {
    switch (visibility) {
      case "customer":
        return __("Customer", "arraysubs");
      case "private":
        return __("Private", "arraysubs");
      default:
        return __("System", "arraysubs");
    }
  };

  /**
   * Get the author badge icon.
   */
  const getAuthorIcon = () => {
    switch (authorRole) {
      case "gateway":
        return <CreditCard size={14} />;
      case "admin":
        return <Shield size={14} />;
      case "customer":
        return <User size={14} />;
      default:
        return <Bot size={14} />;
    }
  };

  return (
    <article
      className={`arraysubs-note-item ${
        isSystem || visibility === "system" ? "arraysubs-note-item--system" : ""
      } ${visibility !== "system" ? `arraysubs-note-item--${visibility}` : ""}`}
    >
      <header className="arraysubs-note-item__header">
        <div className="arraysubs-note-item__meta">
          <span
            className={`arraysubs-note-item__author-badge arraysubs-note-item__author-badge--${authorRole}`}
          >
            {getAuthorIcon()}
            {authorLabel}
          </span>

          {showAuthorName && (
            <span className="arraysubs-note-item__author-name">
              {note.author_name}
            </span>
          )}

          <span className="arraysubs-note-item__date">
            {getDisplayDate(note.date_display, note.date_gmt || note.date)}
          </span>
        </div>

        <div className="arraysubs-note-item__actions">
          <span
            className={`arraysubs-note-item__type arraysubs-note-item__type--${visibility}`}
          >
            {getTypeIcon()}
            {getTypeLabel()}
          </span>
          <SpinnerButton
            type="button"
            className="arraysubs-note-item__delete"
            loading={deleting}
            loadingText={__("Deleting…", "arraysubs")}
            onClick={() => onDelete(note.id)}
            title={__("Delete note", "arraysubs")}
          >
            <Trash2 size={14} />
            <span>{__("Delete", "arraysubs")}</span>
          </SpinnerButton>
        </div>
      </header>

      <div
        className="arraysubs-note-item__content"
        dangerouslySetInnerHTML={{ __html: note.content }}
      />
    </article>
  );
};

export default NoteItem;
