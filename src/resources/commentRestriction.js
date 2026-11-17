/**
 * Comment Restriction Frontend Entry
 *
 * This entry only imports the SCSS for the comment restriction
 * notice. It produces a CSS file via webpack that is conditionally
 * enqueued on the frontend when comment restriction rules apply
 * to the post being viewed.
 *
 * @package ArraySubs
 * @since 1.13.0
 */

import "@scss/members-access/comment-restriction.scss";
