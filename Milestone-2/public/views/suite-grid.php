<?php
/** Shared grid for the suite archive and shortcode. */
if (!defined('ABSPATH')) {
    exit;
}
?>
<div class="bbe-suites" style="--bbe-suite-accent: <?php echo esc_attr($accent); ?>;">
    <?php if (!empty($query->posts)) : ?>
        <div class="bbe-suite-grid">
            <?php foreach ($query->posts as $suite_post) : ?>
                <?php $this->render_card($suite_post); ?>
            <?php endforeach; ?>
        </div>
    <?php else : ?>
        <p class="bbe-suites-empty"><?php esc_html_e('No suites are available right now.', 'bluebird-booking'); ?></p>
    <?php endif; ?>

    <?php if ($pagination) : ?>
        <nav class="bbe-suites-pagination" aria-label="<?php esc_attr_e('Suite pages', 'bluebird-booking'); ?>">
            <?php echo $pagination; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- paginate_links() returns escaped markup. ?>
        </nav>
    <?php endif; ?>
</div>
