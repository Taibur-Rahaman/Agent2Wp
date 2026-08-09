<?php

/**
 * WordPress global constants stubs for static analysis.
 * These are always defined by WordPress before plugin code runs.
 */

define('ABSPATH', '/');
define('WP_CONTENT_DIR', '/wp-content');
define('WP_PLUGIN_DIR', '/wp-content/plugins');
define('WPINC', 'wp-includes');

// Time constants (wp-includes/default-constants.php).
define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);
define('WEEK_IN_SECONDS', 604800);
define('MONTH_IN_SECONDS', 2592000);
define('YEAR_IN_SECONDS', 31536000);

// wpdb output formats (wp-includes/wp-db.php).
define('OBJECT', 'OBJECT');
define('OBJECT_K', 'OBJECT_K');
define('ARRAY_A', 'ARRAY_A');
define('ARRAY_N', 'ARRAY_N');
