<?php

$root = dirname(__DIR__);
require $root.'/vendor/autoload.php';

// The record/error classes of omnea/leela-modules live several to a file, so Composer cannot autoload them.
require $root.'/vendor/omnea/leela-modules/src/Support/Errors.php';
