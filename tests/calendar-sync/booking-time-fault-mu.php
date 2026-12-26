<?php
/** Install ONLY on a disposable test site to simulate a refused UTC ALTER. */
if (!defined('BBE_TEST_FIXTURE') || !BBE_TEST_FIXTURE || !defined('BBE_TEST_BLOCK_UTC_UPGRADE') || !BBE_TEST_BLOCK_UTC_UPGRADE) {
    return;
}
add_filter('query', function ($sql) {
    if (preg_match('/^\s*ALTER\s+TABLE\s+.*\bADD\s+COLUMN\s+created_at_utc\b/i', $sql)) {
        return 'SELECT * FROM bbe_intentionally_missing_utc_fixture_table';
    }
    return $sql;
}, 1);
