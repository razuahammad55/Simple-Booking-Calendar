<?php
/** A single suite card. Variables are prepared by BBE_Suite_Listing. */
if (!defined('ABSPATH')) {
    exit;
}
?>
<article class="bbe-suite-card">
    <div class="bbe-suite-media">
        <a class="bbe-suite-image-link" href="<?php echo esc_url($url); ?>" aria-label="<?php echo esc_attr(sprintf(__('Explore %s', 'bluebird-booking'), $title)); ?>">
            <?php if (has_post_thumbnail($post_id)) : ?>
                <?php echo get_the_post_thumbnail($post_id, 'large', array('class' => 'bbe-suite-featured')); ?>
            <?php else : ?>
                <span class="bbe-suite-image-placeholder" aria-hidden="true"></span>
            <?php endif; ?>
        </a>

        <span class="bbe-suite-minimum">
            <svg aria-hidden="true" viewBox="0 0 24 24" fill="none"><path d="M19.4 15.4A8.2 8.2 0 0 1 8.6 4.6a8.2 8.2 0 1 0 10.8 10.8Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><path d="m15.8 5.1.4 1.3 1.3.4-1.3.4-.4 1.3-.4-1.3-1.3-.4 1.3-.4.4-1.3Z" fill="currentColor"/></svg>
            <?php if ($nights) : ?>
                <?php echo esc_html(sprintf(_n('%d-night min', '%d-night min', $nights, 'bluebird-booking'), $nights)); ?>
            <?php else : ?>
                <?php esc_html_e('Minimum stay unavailable', 'bluebird-booking'); ?>
            <?php endif; ?>
        </span>

        <div class="bbe-suite-media-bottom">
            <div class="bbe-suite-price"><span class="bbe-suite-price-value"><?php echo esc_html($rate); ?></span><span class="bbe-suite-price-unit"><?php esc_html_e('/ night', 'bluebird-booking'); ?></span></div>
            <div class="bbe-suite-photos">
                <?php if ($previews) : ?>
                    <span class="bbe-suite-photo-previews" aria-hidden="true">
                        <?php foreach ($previews as $attachment_id) : ?>
                            <?php echo wp_get_attachment_image($attachment_id, 'thumbnail', false, array('alt' => '', 'loading' => 'lazy')); ?>
                        <?php endforeach; ?>
                    </span>
                <?php endif; ?>
                <span><?php echo esc_html(sprintf(_n('%s photo', '%s photos', $photo_count, 'bluebird-booking'), number_format_i18n($photo_count))); ?></span>
            </div>
        </div>
    </div>

    <div class="bbe-suite-card-body">
        <h2 class="bbe-suite-title"><a href="<?php echo esc_url($url); ?>"><?php echo esc_html($title); ?></a></h2>
        <?php if ($description !== '') : ?>
            <p class="bbe-suite-description"><?php echo esc_html($description); ?></p>
        <?php endif; ?>

        <dl class="bbe-suite-metrics">
            <div><dt><?php echo esc_html($property && (int) $property->bedrooms === 1 ? __('Bedroom', 'bluebird-booking') : __('Bedrooms', 'bluebird-booking')); ?></dt><dd><?php echo esc_html($bedrooms); ?></dd></div>
            <div><dt><?php echo esc_html(is_numeric($bathrooms) && (float) $bathrooms === 1.0 ? __('Bath', 'bluebird-booking') : __('Baths', 'bluebird-booking')); ?></dt><dd><?php echo esc_html($bathrooms); ?></dd></div>
            <div><dt><?php esc_html_e('Sq Ft', 'bluebird-booking'); ?></dt><dd><?php echo esc_html($size); ?></dd></div>
            <div><dt><?php esc_html_e('Max Guests', 'bluebird-booking'); ?></dt><dd><?php echo esc_html($guests); ?></dd></div>
        </dl>

        <a class="bbe-suite-explore" href="<?php echo esc_url($url); ?>">
            <span><?php esc_html_e('Explore Suite', 'bluebird-booking'); ?></span>
            <svg aria-hidden="true" viewBox="0 0 24 24" fill="none"><path d="M4 12h15m-6-6 6 6-6 6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
        </a>
    </div>
</article>
