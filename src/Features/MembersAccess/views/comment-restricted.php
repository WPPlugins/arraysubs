<?php

/**
 * Comment Restriction Template
 *
 * Override: your-theme/arraysubs/members-access/comment-restricted.php
 *
 * Replaces hidden comments, or preserves read-only WooCommerce reviews.
 * The notice markup is prepared by
 * CommentRestriction and stored on the service before WordPress requires this
 * file from inside comments_template(), where local variables from the filter
 * callback are not in scope.
 *
 * @package ArraySubs\Features\MembersAccess\views
 * @since 1.13.0
 */

defined('ABSPATH') || exit;

$arraysubs_comment_notice    = (string) \ArraySubs\Features\MembersAccess\Services\CommentRestriction::$view_notice;
$arraysubs_show_comment_form = (bool) \ArraySubs\Features\MembersAccess\Services\CommentRestriction::$view_show_comment_form;
$arraysubs_show_reviews      = (bool) \ArraySubs\Features\MembersAccess\Services\CommentRestriction::$view_show_reviews;

if ('' === $arraysubs_comment_notice) {
    return;
}
?>

<?php if ($arraysubs_show_reviews) : ?>
<div id="reviews" class="woocommerce-Reviews">
<?php endif; ?>
<div id="comments" class="comments-area arraysubs-comment-restricted-area">
    <?php if ($arraysubs_show_reviews && have_comments()) : ?>
        <ol class="commentlist">
            <?php wp_list_comments(apply_filters('woocommerce_product_review_list_args', array('callback' => 'woocommerce_comments'))); ?>
        </ol>
        <?php if (get_comment_pages_count() > 1 && get_option('page_comments')) : ?>
            <nav class="woocommerce-pagination">
                <?php paginate_comments_links(apply_filters('woocommerce_comment_pagination_args', array('type' => 'list'))); ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
    <?php echo wp_kses_post($arraysubs_comment_notice); ?>

    <?php
    // In hide_comments mode only the existing comments are hidden — posting
    // stays open, so the theme's comment form is still rendered here.
    if ($arraysubs_show_comment_form) {
        comment_form();
    }
    ?>
</div>
<?php if ($arraysubs_show_reviews) : ?>
</div>
<?php endif; ?>
