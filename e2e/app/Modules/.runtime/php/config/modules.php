<?php

$config = require __DIR__.'/../vendor/nwidart/laravel-modules/config/config.php';
$config['paths']['modules'] = dirname(__DIR__, 3);

return $config;
