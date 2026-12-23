<?php

declare(strict_types=1);

use SymSvel\Module\Documents\Image\DarwinAddressSpace;

require dirname(__DIR__,2).'/src/Image/DarwinAddressSpace.php';
if (PHP_OS_FAMILY !== 'Darwin' || PHP_SAPI !== 'cli') exit(90);
$budget = 64 * 1024 * 1024;
echo json_encode(posix_getrlimit(POSIX_RLIMIT_AS)), PHP_EOL;
$cap = DarwinAddressSpace::install($budget);
echo 'CAP=', $cap, PHP_EOL;
$small = str_repeat('x', 4 * 1024 * 1024);
echo 'READY=', strlen($small), PHP_EOL;
if (($argv[1] ?? '') === 'overflow') {
    $oversize = str_repeat('y', 128 * 1024 * 1024);
    echo 'OVERFLOW=', strlen($oversize), PHP_EOL;
}
