<?php

declare(strict_types=1);

if (PHP_OS_FAMILY !== 'Windows' || PHP_SAPI !== 'cli' || trim((string) fgets(STDIN)) !== 'START') exit(88);
$small = str_repeat('x', 4194304);
echo "READY\n";
fflush(STDOUT);
switch ($argv[1]) {
    case 'normal': echo "OK\n"; exit(0);
    case 'memory': $large = str_repeat('x', 256 * 1024 * 1024); break;
    case 'cpu': while (true) { hash('sha256', $small); }
    case 'close': sleep(20); break;
}
echo "OVERFLOW\n";
exit(88);
