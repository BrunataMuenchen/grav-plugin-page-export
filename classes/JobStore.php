<?php

namespace Grav\Plugin\PageExport;

/** Short-lived spool, never a reusable page/PDF cache. Local filesystem only. */
class JobStore
{
    public function __construct(private string $directory, private array $options = [])
    {
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create export spool');
        }
    }

    public function path(string $id, string $file): string
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)
            || !in_array($file, ['job.json', 'index.html', 'document.pdf', 'document.part', 'lock', 'worker.started'], true)) {
            throw new \InvalidArgumentException('Invalid job path');
        }
        return $this->directory . '/' . $id . '/' . $file;
    }

    public function create(string $owner, string $route, string $language, string $html, string $filename): array
    {
        if (strlen($html) > (int) ($this->options['max_html_bytes'] ?? 10485760)) {
            throw new \LengthException('Export content is too large');
        }
        $lock = fopen($this->directory . '/queue.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            if ($lock) {
                fclose($lock);
            }
            throw new \OverflowException('Export queue is busy; try again');
        }
        try {
            $this->cleanup();
            $jobs = $this->ids();
            $owned = 0;
            foreach ($jobs as $id) {
                $job = $this->read($id);
                $owned += ($job['owner'] ?? null) === $owner ? 1 : 0;
            }
            if (count($jobs) >= (int) ($this->options['max_jobs'] ?? 100)
                || $owned >= (int) ($this->options['max_jobs_per_user'] ?? 5)) {
                throw new \OverflowException('Export queue limit reached');
            }
            $id = bin2hex(random_bytes(16));
            $job = [
                'id' => $id, 'owner' => $owner, 'route' => $route, 'language' => $language,
                'filename' => $filename, 'state' => 'queued', 'created_at' => time(),
                'expires_at' => time() + max(60, min(3600, (int) ($this->options['ttl'] ?? 900))),
            ];
            $pending = $this->directory . '/.pending-' . $id;
            if (!mkdir($pending, 0700)) {
                throw new \RuntimeException('Cannot create export job');
            }
            try {
                $this->writeFile($pending . '/index.html', $html);
                $this->writeFile($pending . '/job.json', json_encode($job, JSON_THROW_ON_ERROR));
                if (!rename($pending, dirname($this->path($id, 'job.json')))) {
                    throw new \RuntimeException('Cannot publish export job');
                }
            } finally {
                if (is_dir($pending)) {
                    @unlink($pending . '/index.html');
                    @unlink($pending . '/job.json');
                    rmdir($pending);
                }
            }
            return $job;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function ids(): array
    {
        $paths = glob($this->directory . '/*/job.json') ?: [];
        // Approximate FIFO; directory names are intentionally random, not chronological.
        usort($paths, static fn($a, $b) => (@filemtime($a) ?: 0) <=> (@filemtime($b) ?: 0));
        return array_map(static fn($path) => basename(dirname($path)), $paths);
    }

    public function read(string $id): ?array
    {
        $path = $this->path($id, 'job.json');
        if (!is_file($path)) {
            return null;
        }
        $content = @file_get_contents($path);
        if ($content === false) {
            return null; // Concurrent expiry cleanup.
        }
        $job = json_decode($content, true, 32, JSON_THROW_ON_ERROR);
        return $job['expires_at'] > time() ? $job : null;
    }

    public function write(array $job): void
    {
        $path = $this->path($job['id'], 'job.json');
        $this->writeFile($path . '.tmp', json_encode($job, JSON_THROW_ON_ERROR));
        if (!rename($path . '.tmp', $path)) {
            throw new \RuntimeException('Cannot publish export state');
        }
    }

    /** Handshake: the detached CLI process has bootstrapped and initialized its worker. */
    public function acknowledgeWorker(string $id): void
    {
        $this->writeFile($this->path($id, 'worker.started'), (string) getmypid());
    }

    /** Callback holds a per-job lock, so parallel workers never convert the same job. */
    public function locked(string $id, callable $callback): mixed
    {
        $path = $this->path($id, 'lock');
        if (!is_dir(dirname($path))) {
            return null;
        }
        $lock = @fopen($path, 'c');
        if (!$lock) {
            return null;
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return null;
        }
        try {
            return $callback();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function cleanup(): void
    {
        // Recover inputs left by a process killed before atomic queue publication.
        foreach (glob($this->directory . '/.pending-*', GLOB_ONLYDIR) ?: [] as $pending) {
            if (preg_match('/^\\.pending-[a-f0-9]{32}$/D', basename($pending))
                && filemtime($pending) < time() - 3600) {
                @unlink($pending . '/index.html');
                @unlink($pending . '/job.json');
                @rmdir($pending);
            }
        }
        foreach ($this->ids() as $id) {
            $this->locked($id, function () use ($id): void {
                if ($this->read($id) !== null) {
                    return;
                }
                foreach (glob(dirname($this->path($id, 'job.json')) . '/*') ?: [] as $file) {
                    unlink($file);
                }
                rmdir(dirname($this->path($id, 'job.json')));
            });
        }
    }

    private function writeFile(string $path, string $content): void
    {
        if (file_put_contents($path, $content) !== strlen($content)) {
            throw new \RuntimeException('Cannot write export spool');
        }
        chmod($path, 0600);
    }
}
