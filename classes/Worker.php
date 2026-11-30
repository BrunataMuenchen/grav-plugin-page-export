<?php

namespace Grav\Plugin\PageExport;

class Worker
{
    public function __construct(private JobStore $store, private GotenbergClient $client, private ?bool $landscape = null)
    {
    }

    /**
     * Returns immediately if there is no available work. Only the background processor waits for Gotenberg.
     * The optional logger receives message, PSR log level and context.
     */
    public function runOnce(?callable $log = null, ?string $jobId = null): bool
    {
        $this->store->cleanup();
        $ids = $jobId !== null ? [$jobId] : $this->store->ids();
        if ($log) {
            $log('Page Export: scanning queue', 'debug', ['jobs' => count($ids)]);
        }
        foreach ($ids as $id) {
            $processed = $this->store->locked($id, function () use ($id, $log): bool {
                $job = $this->store->read($id);
                if (!$job || !in_array($job['state'], ['queued', 'processing'], true)) {
                    if ($log) {
                        $log('Page Export ' . $id . ': skipping unavailable or completed job', 'debug');
                    }
                    return false;
                }
                // A processing job without its lock means a previous worker died.
                // Fail rather than silently submitting the same snapshot again.
                if ($job['state'] === 'processing') {
                    if ($log) {
                        $log('Page Export ' . $id . ': worker interrupted; marking job as failed', 'error');
                    }
                    $job['state'] = 'failed';
                    $job['error'] = 'Export worker interrupted; create a new export';
                    $this->store->write($job);
                    @unlink($this->store->path($id, 'index.html'));
                    @unlink($this->store->path($id, 'document.part'));
                    if ($log) {
                        $log('Page Export ' . $id . ': job finished', 'info', ['state' => 'failed']);
                    }
                    return true;
                }
                if ($log) {
                    $log('Page Export ' . $id . ': job started', 'info');
                }
                $job['state'] = 'processing';
                $this->store->write($job);
                try {
                    if ($log) {
                        $log('Page Export ' . $id . ': submitting HTML to Gotenberg', 'debug');
                    }
                    $this->client->convert(
                        $this->store->path($id, 'index.html'),
                        $this->store->path($id, 'document.part'),
                        $this->landscape
                    );
                    if ($this->store->read($id) === null) {
                        throw new \RuntimeException('Export expired during conversion');
                    }
                    if (!rename($this->store->path($id, 'document.part'), $this->store->path($id, 'document.pdf'))) {
                        throw new \RuntimeException('Cannot publish PDF');
                    }
                    $job['state'] = 'ready';
                    if ($log) {
                        $log('Page Export ' . $id . ': PDF published', 'debug');
                    }
                } catch (\Throwable $e) {
                    $job['state'] = 'failed';
                    $job['error'] = 'PDF conversion failed; create a new export';
                    if ($log) {
                        $log('Page Export ' . $id . ': ' . $e->getMessage(), 'error', ['exception' => $e]);
                    }
                } finally {
                    @unlink($this->store->path($id, 'index.html'));
                    @unlink($this->store->path($id, 'document.part'));
                }
                $this->store->write($job);
                if ($log) {
                    $log('Page Export ' . $id . ': job finished', 'info', ['state' => $job['state']]);
                }
                return true;
            });
            if ($processed) {
                return true;
            }
            if ($processed === null && $log) {
                $log('Page Export ' . $id . ': lock unavailable; skipping job', 'debug');
            }
        }
        return false;
    }
}
