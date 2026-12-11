<?php

declare(strict_types=1);

if (getenv('PROXYMA_DOCKER_RIG') === '1') {
    require dirname(__DIR__, 2).'/scripts/test-preflight.php';
}

// Wire, lock-matrix and recovery fixtures append evidence under build/ (git-ignored); a fresh
// clone has no such directory, and a missing one fails the `pg` group outside the rig.
$build = dirname(__DIR__, 2).'/build';
if (! is_dir($build) && ! mkdir($build, 0o775, true) && ! is_dir($build)) {
    throw new RuntimeException('Cannot create the test evidence directory '.$build);
}

require dirname(__DIR__, 2).'/vendor/autoload.php';
