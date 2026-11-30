<?php

namespace Grav\Plugin\PageExport;

/** Starts the existing CLI worker detached from the HTTP request (POSIX hosts). */
class BackgroundProcess
{
    public function __construct(
        private string $root,
        private string $php,
        private string $output,
        private ?string $environment = null
    ) {
    }

    public function start(string $id): int
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) {
            throw new \InvalidArgumentException('Invalid export job ID');
        }
        if (PHP_OS_FAMILY === 'Windows' || !is_callable('exec')) {
            throw new \RuntimeException('Background exports require POSIX and enabled exec()');
        }
        if (!is_file($this->php) || !is_executable($this->php)) {
            throw new \RuntimeException('A valid PHP CLI executable is required');
        }
        if (!is_file($this->root . '/bin/plugin')) {
            throw new \RuntimeException('Grav CLI entry point is missing');
        }
        // Check redirection before spawning so a permissions error is not silently lost.
        $handle = @fopen($this->output, 'ab');
        if (!$handle) {
            throw new \RuntimeException('Cannot open background worker output log');
        }
        fclose($handle);
        $args = [$this->php, 'bin/plugin', 'page-export', 'worker', '--once', '--job=' . $id];
        if ($this->environment !== null && $this->environment !== '') {
            $args[] = '--env=' . $this->environment;
        }
        // Redirect all descriptors: the child must not retain the HTTP request's pipes.
        // nohup ignores SIGHUP; the shell exits without waiting for the worker.
        $command = 'cd ' . escapeshellarg($this->root) . ' || exit 1; '
            . 'command -v nohup > /dev/null 2>&1 || exit 1; nohup '
            . implode(' ', array_map('escapeshellarg', $args))
            . ' < /dev/null >> ' . escapeshellarg($this->output) . ' 2>&1 & echo $!';
        $lines = [];
        exec($command, $lines, $status);
        $pid = trim(implode('', $lines));
        if ($status !== 0 || !ctype_digit($pid) || (int) $pid < 1) {
            throw new \RuntimeException('Cannot launch background export worker');
        }
        // A PID confirms dispatch, not successful CLI bootstrap. Bootstrap errors go to $output.
        return (int) $pid;
    }
}
