<?php
/** Automatic public archive for the Suites post type. */
if (!defined('ABSPATH')) {
    exit;
}

// Classic themes have PHP header/footer templates. For block themes, render
// WordPress's template-part blocks before wp_head, as the block canvas does.
// This preserves the theme's wrappers, customizations and enqueued assets.
$block_theme = function_exists('wp_is_block_theme') && wp_is_block_theme();
if ($block_theme) {
    $block_header = bbe()->suite_listing->render_block_theme_part('header');
    $block_footer = bbe()->suite_listing->render_block_theme_part('footer');
    ?>
    <!DOCTYPE html>
    <html <?php language_attributes(); ?>>
    <head>
        <meta charset="<?php bloginfo('charset'); ?>">
        <?php if (false === has_action('wp_head', '_block_template_viewport_meta_tag')) : ?>
            <meta name="viewport" content="width=device-width, initial-scale=1">
        <?php endif; ?>
        <?php wp_head(); ?>
    </head>
    <body <?php body_class(); ?>>
    <?php wp_body_open(); ?>
    <div class="wp-site-blocks">
        <?php echo $block_header; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rendered by WordPress. ?>
    <?php
} else {
    get_header();
}
?>
<main class="bbe-suites-archive" id="main-content">
    <header class="bbe-suites-archive-header">
        <h1><?php echo esc_html(post_type_archive_title('', false)); ?></h1>
    </header>
    <?php
    global $wp_query;
    echo bbe()->suite_listing->render_archive($wp_query); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- output is escaped in the view.
    ?>
</main>
<?php if ($block_theme) : ?>
        <?php echo $block_footer; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rendered by WordPress. ?>
    </div>
    <?php wp_footer(); ?>
    </body>
    </html>
<?php else : ?>
    <?php get_footer(); ?>
<?php endif; ?>
