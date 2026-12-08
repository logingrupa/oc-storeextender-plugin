<?php

/**
 * Pest's bin/pest only include_once's the autoloader and never defines
 * PHPUNIT_COMPOSER_INSTALL (only bin/worker.php, used by --parallel, does). PHPUnit's
 * SeparateProcessTestRunner reads that constant to tell the isolated child where the
 * autoloader is, so without it every #[RunInSeparateProcess] test in this plugin dies on
 * a missing PHPUnit\TextUI\Configuration\Registry.
 */
if (!defined('PHPUNIT_COMPOSER_INSTALL')) {
    define('PHPUNIT_COMPOSER_INSTALL', dirname(__DIR__, 4).'/vendor/autoload.php');
}

/** October's bootstrap declares TestCase with a plain require, and the root tests/Pest.php has usually loaded it already */
require_once dirname(__DIR__, 4).'/modules/system/tests/bootstrap.php';
