<?php
/** Test-only page-builder simulation; never install on a production site. */
if (!defined('BBE_TEST_FIXTURE') || !BBE_TEST_FIXTURE) {
    return;
}
add_filter('the_content', function ($content) {
    if (is_page('dynamic-grid') && in_the_loop() && is_main_query()) {
        return $content . '[bluebird_suites]';
    }
    return $content;
}, 5);

// Simulate an early theme/archive customization. The plugin must still show
// nine suites and calculate pagination, without touching unrelated queries.
add_action('pre_get_posts', function ($query) {
    if (defined('BBE_POST_TYPE') && $query->is_main_query() && $query->is_post_type_archive(BBE_POST_TYPE) && !$query->is_feed() && !$query->is_search()) {
        $query->set('posts_per_archive_page', 4);
        $query->set('nopaging', true);
        $query->set('no_found_rows', true);
    }
}, 5);
