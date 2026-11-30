<?php

namespace Grav\Plugin\Console;

use Grav\Common\Grav;
use Grav\Console\ConsoleCommand;
use Grav\Plugin\PageExport\GotenbergClient;
use Grav\Plugin\PageExport\JobStore;
use Grav\Plugin\PageExport\PdfOptions;
use Grav\Plugin\PageExport\Worker;
use Symfony\Component\Console\Input\InputOption;

class WorkerCommand extends ConsoleCommand
{
    protected function configure(): void
    {
        $this->setName('worker')
            ->setDescription('Process asynchronous PDF exports')
            ->addOption('once', null, InputOption::VALUE_NONE, 'Process at most one job, then exit')
            ->addOption('job', null, InputOption::VALUE_REQUIRED, 'Process only this job, then exit')
            ->addOption('poll', null, InputOption::VALUE_REQUIRED, 'Idle polling interval in seconds', '2');
    }

    protected function serve(): int
    {
        $this->initializeGrav();
        $grav = Grav::instance();
        $log = static function (string $message, string $level = 'error', array $context = []) use ($grav): void {
            $grav['log']->log($level, $message, $context);
        };
        try {
            // bin/plugin may discover commands before enabled plugin autoloaders are registered.
            require_once __DIR__ . '/../classes/JobStore.php';
            require_once __DIR__ . '/../classes/PdfOptions.php';
            require_once __DIR__ . '/../classes/GotenbergClient.php';
            require_once __DIR__ . '/../classes/Worker.php';
            $config = (array) $grav['config']->get('plugins.page-export', []);
            if (!($config['enabled'] ?? false)) {
                $log('Page Export: worker cannot start because the plugin is disabled', 'error');
                $this->output->error('Page Export is disabled');
                return 1;
            }
            $store = new JobStore($grav['locator']->findResource('user://data', true, true) . '/page-export', $config['queue'] ?? []);
            $worker = new Worker(
                $store,
                new GotenbergClient(
                    $config['gotenberg'] ?? [],
                    (int) ($config['queue']['max_pdf_bytes'] ?? 52428800),
                    $config['pdf'] ?? []
                ),
                (new PdfOptions($config['pdf'] ?? []))->landscape()
            );
            $jobId = $this->input->getOption('job');
            if ($jobId !== null && (!is_string($jobId) || !preg_match('/^[a-f0-9]{32}$/D', $jobId))) {
                throw new \InvalidArgumentException('Invalid export job ID');
            }
            $once = $this->input->getOption('once') || $jobId !== null;
            $log('Page Export: worker started', 'debug', ['once' => $once, 'job_id' => $jobId]);
            if ($jobId !== null) {
                $store->acknowledgeWorker($jobId);
            }
            do {
                $worked = $worker->runOnce($log, $jobId);
                if (!$worked && !$once) {
                    sleep(max(1, min(30, (int) $this->input->getOption('poll'))));
                }
            } while (!$once);
            $log('Page Export: worker stopped', 'debug');
            return 0;
        } catch (\Throwable $e) {
            $log('Page Export: worker failed: ' . $e->getMessage(), 'error', ['exception' => $e]);
            $this->output->error('Page Export worker failed; see Grav log for details');
            return 1;
        }
    }
}
