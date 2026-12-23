<?php

/*
 * phpunit.xml forces DB_DATABASE=mailinfra_test. Set MI_TEST_DB to another database whose name ends in
 * "_test" to run a second test process at the same time without the two wiping each other's tables.
 */
$db = getenv('MI_TEST_DB');
if (is_string($db) && $db !== '') {
    if (! preg_match('/^[a-z0-9_]+_test$/', $db)) {
        fwrite(STDERR, "MI_TEST_DB must end in _test\n");
        exit(1);
    }
    putenv("DB_DATABASE={$db}");
    $_ENV['DB_DATABASE'] = $db;
    $_SERVER['DB_DATABASE'] = $db;
}

/*
 * The dev container sets QUEUE_CONNECTION and CACHE_STORE for the running app. Laravel reads $_SERVER before
 * $_ENV, and phpunit.xml only sets $_ENV, so pin the test values here as well: jobs run inline, cache in memory.
 */
foreach (['QUEUE_CONNECTION' => 'sync', 'CACHE_STORE' => 'array'] as $key => $value) {
    putenv("{$key}={$value}");
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}

require __DIR__.'/../vendor/autoload.php';
