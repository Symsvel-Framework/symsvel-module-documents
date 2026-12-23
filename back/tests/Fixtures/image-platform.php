<?php

declare(strict_types=1);

// CI only. Each limit is lowered in a fresh CLI process, never in the test runner.
if (PHP_SAPI !== 'cli' || getenv('SYMSVEL_IMAGE_PLATFORM_CI') !== '1') {
    exit(90);
}
$limits = ['AS' => 1073741824, 'CPU' => 30, 'FSIZE' => 1048576, 'CORE' => 0];
if (isset($argv[1])) {
    $key = $argv[1];
    if (!isset($limits[$key]) || !defined('POSIX_RLIMIT_'.$key)
        || !function_exists('posix_getrlimit') || !function_exists('posix_setrlimit')) {
        exit(2);
    }
    $resource = constant('POSIX_RLIMIT_'.$key);
    $prior = posix_getrlimit($resource);
    if (!is_array($prior) || count($prior) !== 2) exit(3);
    $cap = $limits[$key];
    foreach ($prior as $v) {
        if ($v === 'unlimited') continue;
        if (!is_int($v) || $v < 0) exit(3);
        $cap = min($cap, $v);
    }
    if ($key !== 'CORE' && $cap === 0) exit(3);
    if (!@posix_setrlimit($resource, $cap, $cap)) exit(4);
    exit(posix_getrlimit($resource) === [$cap, $cap] ? 0 : 5);
}

$result = ['platform' => PHP_OS_FAMILY, 'php' => PHP_VERSION];
foreach (['pcntl_alarm','pcntl_signal','pcntl_signal_get_handler','pcntl_sigprocmask','imagecreatefromstring','imagecreatetruecolor','finfo_open'] as $name) {
    $result[$name] = function_exists($name);
}
foreach (array_keys($limits) as $key) {
    $child = proc_open([PHP_BINARY, __FILE__, $key], [], $pipes);
    if (!is_resource($child)) exit(1);
    $result[$key] = proc_close($child);
}
echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
foreach ($result as $name => $value) {
    if (isset($limits[$name]) && (!in_array($value, [0,2,3,4,5], true) || (PHP_OS_FAMILY === 'Linux' && $value !== 0))) exit(1);
    if (PHP_OS_FAMILY === 'Linux' && $value === false) exit(1);
}
