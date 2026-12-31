<?php
/** Install ONLY on a disposable test site to simulate refused ALTERs. */
if (!defined('BBE_TEST_FIXTURE') || !BBE_TEST_FIXTURE || !defined('BBE_TEST_SUBMISSION_FAULT')) {
    return;
}
add_filter('query', function ($sql) {
    if (preg_match('/^\s*ALTER\s+TABLE\s+.*\bADD\s+COLUMN\s+(submission_ip|submission_device)\b/i', $sql, $match)) {
        if (BBE_TEST_SUBMISSION_FAULT === 'both' || (BBE_TEST_SUBMISSION_FAULT === 'device' && strtolower($match[1]) === 'submission_device')) {
            return 'SELECT * FROM bbe_intentionally_missing_submission_fixture_table';
        }
    }
    return $sql;
}, 1);
