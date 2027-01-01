<?php

declare(strict_types=1);

// Redacts the file named by argv[1] into argv[2] and prints the seconds it took.
// Run in a child so pcre.jit can be set before any pattern is compiled: PHP caches
// a compiled pattern, and with it the JIT choice, for the life of the process.

require dirname(__DIR__, 2).'/vendor/autoload.php';

$message = (string) file_get_contents($argv[1]);
$started = microtime(true);
file_put_contents($argv[2], FancyGit\Error\GitException::redact($message));
echo microtime(true) - $started;
