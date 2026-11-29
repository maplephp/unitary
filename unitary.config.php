<?php

/**
 * Default configs, that exists in MaplePHP Unitary
 */
return [
    //'path' => 'app/Libraries/Unitary/tests/unitary-test.php',
    'type' => "cli",
    'helpController' => "\MaplePHP\Unitary\Console\Controllers\HelpController",
    'path' => false, // false|string
    'coverage-path' => false, // Optional source file or directory
    'smart-search' => false, // bool
    'errors-only' => false, // bool
    'verbose' => false, // bool
    'exclude' => false, // false|string (comma-separated paths)
    'discover-pattern' => false, // string|false (paths (`tests/`) and files (`unitary-*.php`).)
    'show' => false,
    'timezone' => 'UTC',
    'locale' => 'en_US',
    'always-show-files' => false,
    'fail-fast' => false, // bool
    //'exit_error_code' => 1, ??
];
