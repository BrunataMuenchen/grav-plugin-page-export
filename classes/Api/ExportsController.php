<?php

namespace Grav\Plugin\PageExport\Api;

use Grav\Common\Config\Setup;
use Grav\Framework\Psr7\Response;
use Grav\Plugin\Api\Controllers\AbstractApiController;
use Grav\Plugin\Api\Exceptions\ForbiddenException;
use Grav\Plugin\Api\Exceptions\NotFoundException;
use Grav\Plugin\Api\Exceptions\ValidationException;
use Grav\Plugin\PageExport\BackgroundProcess;
use Grav\Plugin\PageExport\GotenbergClient;
use Grav\Plugin\PageExport\JobStore;
use Grav\Plugin\PageExport\PageAccess;
use Grav\Plugin\PageExport\Renderer;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\Process\PhpExecutableFinder;

class ExportsController extends AbstractApiController
{
    public function create(ServerRequestInterface $request): ResponseInterface
    {
        $this->checkCreateRequest($request);
        $cookie = null;
        $user = $this->exportUser($request);
        if ((!$user->authenticated || !$user->authorized || (string) $user->username === '')
            && !$this->guestToken($request)) {
            $cookie = bin2hex(random_bytes(32));
            $request = $request->withCookieParams(array_merge($request->getCookieParams(), ['page_export_owner' => $cookie]));
        }
        $response = $this->createJob($request);
        if ($cookie !== null) {
            $response = $response->withHeader('Set-Cookie', 'page_export_owner=' . $cookie
                . '; Path=/; HttpOnly; SameSite=Strict'
                . ($request->getUri()->getScheme() === 'https' ? '; Secure' : ''));
        }
        return $response;
    }

    private function createJob(ServerRequestInterface $request): ResponseInterface
    {
        $owner = $this->owner($request);
        $body = $request->getAttribute('json_body') ?? $request->getParsedBody();
        $route = is_array($body) ? ($body['route'] ?? null) : null;
        $lang = is_array($body) ? ($body['lang'] ?? '') : '';
        if (!is_string($route) || strlen($route) > 2048
            || !preg_match('~^/(?!/)[^?#\x00-\x20]*$~uD', $route)) {
            throw new ValidationException('Valid page route required');
        }
        return $this->inLanguage($lang, function () use ($request, $owner, $route): ResponseInterface {
            $page = $this->page($request, $route);
            $config = $this->settings();
            try {
                // Validate configuration now, but never connect to Gotenberg in the web request.
                new GotenbergClient($config['gotenberg'] ?? [], 52428800, $config['pdf'] ?? []);
            } catch (\InvalidArgumentException $e) {
                $this->grav['log']->error('Page Export: invalid Gotenberg configuration', ['exception' => $e]);
                return $this->json(['error' => 'Gotenberg is not configured correctly'], 503);
            }
            $previousPage = $this->grav['page'];
            $previousUser = $this->grav['user'];
            $exportUser = $this->exportUser($request);
            try {
                $this->grav['log']->debug('Page Export: rendering HTML snapshot');
                // Shortcodes and page Twig need the authorized page/user, not the API endpoint.
                unset($this->grav['page'], $this->grav['user']);
                $this->grav['page'] = $page;
                $this->grav['user'] = $exportUser;
                $html = (new Renderer($this->grav, (int) ($config['queue']['max_html_bytes'] ?? 10485760)))->render($page);
                $this->grav['log']->debug('Page Export: HTML snapshot rendered; creating queued job', ['html_bytes' => strlen($html)]);
                $filename = trim(preg_replace('/[^a-zA-Z0-9_-]+/', '-', $page->title()), '-') ?: 'seite';
                $job = $this->store()->create(
                    $owner, $page->route(), (string) ($this->grav['language']->getActive() ?: ''),
                    $html, substr($filename, 0, 100) . '.pdf'
                );
                $this->grav['log']->debug('Page Export ' . $job['id'] . ': job queued', [
                    'expires_at' => $job['expires_at'],
                ]);
            } catch (\InvalidArgumentException $e) {
                $this->grav['log']->error('Page Export: invalid PDF configuration', ['exception' => $e]);
                return $this->json(['error' => 'PDF export is not configured correctly'], 503);
            } catch (\LengthException $e) {
                $this->grav['log']->error('Page Export: content exceeds size limit', ['exception' => $e]);
                return $this->json(['error' => $e->getMessage()], 413);
            } catch (\OverflowException $e) {
                $this->grav['log']->error('Page Export: queue admission failed', ['exception' => $e]);
                return $this->json(['error' => $e->getMessage()], 429)->withHeader('Retry-After', '5');
            } catch (\Throwable $e) {
                $this->grav['log']->error('Page Export: job creation failed: ' . $e->getMessage(), ['exception' => $e]);
                throw $e;
            } finally {
                unset($this->grav['page'], $this->grav['user']);
                $this->grav['page'] = $previousPage;
                $this->grav['user'] = $previousUser;
            }
            if (!$this->startWorker($job, $config)) {
                $store = $this->store();
                $failed = $store->locked($job['id'], function () use ($store, $job): ?array {
                    $current = $store->read($job['id']);
                    if (!$current || $current['state'] !== 'queued') {
                        return null;
                    }
                    $current['state'] = 'failed';
                    $current['error'] = 'Export worker could not be started; create a new export';
                    $store->write($current);
                    @unlink($store->path($job['id'], 'index.html'));
                    return $current;
                });
                if ($failed) {
                    return $this->json($this->publicJob($failed), 503);
                }
                // A slow-starting worker may already hold the job lock; never overwrite its state.
            }
            return $this->json($this->publicJob($job), 202)->withHeader('Retry-After', '2');
        });
    }

    public function status(ServerRequestInterface $request): ResponseInterface
    {
        return $this->withJob($request, fn(array $job) => $this->json($this->publicJob($job))
            ->withHeader('Retry-After', '2'));
    }

    public function download(ServerRequestInterface $request): ResponseInterface
    {
        return $this->withJob($request, function (array $job): ResponseInterface {
            if ($job['state'] !== 'ready') {
                return $this->json($this->publicJob($job), $job['state'] === 'failed' ? 409 : 202)
                    ->withHeader('Retry-After', '2');
            }
            $file = @fopen($this->store()->path($job['id'], 'document.pdf'), 'rb');
            if (!$file) {
                $this->grav['log']->error('Page Export ' . $job['id'] . ': PDF is no longer available');
                return $this->json(['error' => 'PDF is no longer available'], 410);
            }
            // The response owns an open handle. Cleanup can safely unlink after expiry on Linux.
            return new Response(200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="' . $job['filename'] . '"',
                'Cache-Control' => 'private, no-store, max-age=0',
                'X-Content-Type-Options' => 'nosniff',
            ], $file);
        });
    }

    private function withJob(ServerRequestInterface $request, callable $callback): ResponseInterface
    {
        $owner = $this->owner($request);
        $id = $request->getAttribute('route_params', [])['id'] ?? '';
        if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) {
            throw new NotFoundException('Export not found');
        }
        $store = $this->store();
        // Do NOT wait for a converting worker's lock in an HTTP request.
        // Atomic JSON replacement lets status readers observe processing immediately.
        $job = $store->read($id);
        if (!$job || !hash_equals($job['owner'], $owner)) {
            throw new NotFoundException('Export not found');
        }
        // A live converting worker holds this lock. An unlocked processing job is orphaned.
        // Also recover a worker that died just after acknowledging startup, before taking the lock.
        $started = $store->path($id, 'worker.started');
        $staleStartup = $job['state'] === 'queued' && is_file($started) && filemtime($started) < time() - 5;
        if ($job['state'] === 'processing' || $staleStartup) {
            $recovered = $store->locked($id, function () use ($store, $id): ?array {
                $current = $store->read($id);
                if (!$current || !in_array($current['state'], ['queued', 'processing'], true)) {
                    return $current;
                }
                $current['state'] = 'failed';
                $current['error'] = 'Export worker interrupted; create a new export';
                $store->write($current);
                @unlink($store->path($id, 'index.html'));
                @unlink($store->path($id, 'document.part'));
                $this->grav['log']->error('Page Export ' . $id . ': worker interrupted; marking job as failed');
                $this->grav['log']->info('Page Export ' . $id . ': job finished', ['state' => 'failed']);
                return $current;
            });
            $job = $recovered ?? $job;
        }
        $this->grav['log']->debug('Page Export ' . $id . ': job status read', ['state' => $job['state']]);
        return $this->inLanguage($job['language'], function () use ($request, $job, $callback): ResponseInterface {
            $this->page($request, $job['route']);
            return $callback($job);
        });
    }

    private function owner(ServerRequestInterface $request): string
    {
        if (!($this->settings()['enabled'] ?? false)) {
            throw new ForbiddenException('Page export is disabled');
        }
        // Enforce key scopes even when the backing account is a super administrator.
        if (!$this->scopeAllows($request, 'api.pages.read')) {
            throw new ForbiddenException('Page read API scope required');
        }
        $user = $this->exportUser($request);
        if ($user->authenticated && $user->authorized && (string) $user->username !== '') {
            return hash('sha256', (string) $user->username);
        }
        $token = $this->guestToken($request);
        if ($token === null) {
            throw new NotFoundException('Export not found');
        }
        return hash('sha256', 'guest:' . $token);
    }

    private function exportUser(ServerRequestInterface $request)
    {
        // Public API routes still resolve optional JWT/key/session authentication.
        return $request->getAttribute('api_user') ?? $this->grav['user'];
    }

    private function guestToken(ServerRequestInterface $request): ?string
    {
        $token = $request->getCookieParams()['page_export_owner'] ?? null;
        return is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token) ? $token : null;
    }

    private function checkCreateRequest(ServerRequestInterface $request): void
    {
        // JSON cannot be submitted by a cross-site HTML form. Also reject
        // cross-origin browser requests, even if API CORS permits that origin.
        $type = strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'))[0]));
        if ($type !== 'application/json') {
            throw new ValidationException('Content-Type application/json required');
        }
        $origin = $request->getHeaderLine('Origin');
        $uri = $request->getUri();
        $expected = $uri->getScheme() . '://' . $uri->getAuthority();
        if (($origin !== '' && strcasecmp($origin, $expected) !== 0)
            || strtolower($request->getHeaderLine('Sec-Fetch-Site')) === 'cross-site') {
            throw new ForbiddenException('Cross-origin export requests are not allowed');
        }
    }

    private function page(ServerRequestInterface $request, string $route)
    {
        $page = $this->resolvePageByRoute($route);
        if (!$page || !$page->published() || !$page->routable()) {
            throw new NotFoundException('Page not found');
        }
        // Export follows frontend access, not backend editing/API permissions.
        $access = new PageAccess($this->grav['config'], $this->grav['login'] ?? null);
        if (!$access->allows($this->exportUser($request), $page)) {
            throw new ForbiddenException('Access to the target page is denied');
        }
        return $page;
    }

    private function inLanguage($lang, callable $callback): ResponseInterface
    {
        $language = $this->grav['language'];
        if (!is_string($lang) || ($lang !== '' && (!$language->enabled() || !$language->validate($lang)))) {
            throw new ValidationException('Invalid language');
        }
        $previous = $language->getActive();
        try {
            if ($lang !== '' && $previous !== $lang) {
                $language->setActive($lang);
                $language->resetFallbackPageExtensions();
                $this->grav['pages']->enablePages();
                $this->grav['pages']->reset();
            }
            return $callback();
        } finally {
            $language->setActive($previous ?: false);
            $language->resetFallbackPageExtensions();
        }
    }

    private function settings(): array
    {
        return (array) $this->grav['config']->get('plugins.page-export', []);
    }

    private function startWorker(array $job, array $config): bool
    {
        try {
            $php = $config['background']['php_binary'] ?? '';
            if ($php === '') {
                $php = (new PhpExecutableFinder())->find(false);
            }
            if (!is_string($php) || $php === '') {
                throw new \RuntimeException('PHP CLI not found; configure background.php_binary');
            }
            $output = $this->grav['locator']->findResource('log://page-export-worker.log', true, true);
            if (!$output) {
                throw new \RuntimeException('Cannot resolve background worker output log');
            }
            $pid = (new BackgroundProcess(GRAV_ROOT, $php, $output, Setup::$environment))->start($job['id']);
            $this->grav['log']->debug('Page Export ' . $job['id'] . ': background CLI worker dispatched', ['pid' => $pid]);
            // A shell PID alone does not prove that PHP/Grav could start.
            // Wait only for bootstrap, never for the PDF conversion.
            $started = $this->store()->path($job['id'], 'worker.started');
            $deadline = microtime(true) + 5;
            do {
                clearstatcache(true, $started);
                if (is_file($started)) {
                    $this->grav['log']->debug('Page Export ' . $job['id'] . ': background CLI worker acknowledged startup');
                    return true;
                }
                usleep(20000);
            } while (microtime(true) < $deadline);
            throw new \RuntimeException('Worker did not acknowledge startup within 5 seconds; see logs/page-export-worker.log');
        } catch (\Throwable $e) {
            $this->grav['log']->error('Page Export ' . $job['id'] . ': background worker launch failed: '
                . $e->getMessage(), ['exception' => $e]);
            return false;
        }
    }

    private function store(): JobStore
    {
        return new JobStore(
            $this->grav['locator']->findResource('user://data', true, true) . '/page-export',
            $this->settings()['queue'] ?? []
        );
    }

    private function publicJob(array $job): array
    {
        return array_intersect_key($job, array_flip(['id', 'state', 'created_at', 'expires_at', 'error']));
    }

    private function json(array $data, int $status = 200): ResponseInterface
    {
        return new Response($status, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ], json_encode($data, JSON_THROW_ON_ERROR));
    }
}
