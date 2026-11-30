<?php

// Minimal API-contract stubs keep tests independent of an installed Grav/API package.
namespace Psr\Http\Message {
    interface ServerRequestInterface {}
    interface ResponseInterface {}
}
namespace Grav\Common\Config {
    class Setup
    {
        public static ?string $environment = 'fixture.example';
    }
}
namespace Grav\Common {
    class Grav
    {
        public static $instance;
        public static function instance() { return self::$instance; }
    }
    class Plugin
    {
        public function __construct(protected $grav) {}
    }
    class Utils
    {
        public static function isPositive($value): bool
        {
            return in_array($value, [true, 1, '1', 'true', 'on', 'yes'], true);
        }
    }
}
namespace RocketTheme\Toolbox\Event {
    class Event extends \ArrayObject {}
}
namespace Grav\Common\Data {
    class Data
    {
        public function __construct(private array $values = []) {}
        public function toArray(): array { return $this->values; }
        public function get($key, $default = null) { return $this->values[$key] ?? $default; }
    }
}
namespace Grav\Framework\Psr7 {
    class Response implements \Psr\Http\Message\ResponseInterface
    {
        public function __construct(public int $status = 200, public array $headers = [], public mixed $body = null) {}
        public function withHeader($name, $value): self
        {
            $new = clone $this;
            $new->headers[$name] = $value;
            return $new;
        }
    }
}
namespace Grav\Plugin\Api\Exceptions {
    class ForbiddenException extends \RuntimeException {}
    class NotFoundException extends \RuntimeException {}
    class ValidationException extends \RuntimeException {}
}
namespace Grav\Plugin\Api\Controllers {
    class AbstractApiController
    {
        public function __construct(protected $grav) {}
        protected function getUser($request) { return $request->user; }
        protected function scopeAllows($request, $permission) { return $request->scoped; }
        protected function requirePermission($request, $permission)
        {
            if (!$request->allowed || !$request->scoped) {
                throw new \Grav\Plugin\Api\Exceptions\ForbiddenException();
            }
        }
        protected function resolvePageByRoute($route) { return $route === '/fixture' ? $this->grav['fixture'] : null; }
        protected function authorizePageAction($request, $page, $action, $permission)
        {
            if (!$page->canRead) {
                throw new \Grav\Plugin\Api\Exceptions\ForbiddenException();
            }
        }
    }
}
namespace {
    use Grav\Plugin\PageExport\JobStore;
    use Grav\Plugin\PageExport\GotenbergClient;
    use Grav\Plugin\PageExport\Worker;
    use Grav\Plugin\PageExport\Renderer;
    use Grav\Plugin\PageExport\PageAccess;
    use Grav\Plugin\PageExport\Api\ExportsController;
    use Grav\Plugin\Api\Exceptions\ForbiddenException;
    use Grav\Plugin\Api\Exceptions\NotFoundException;
    use Grav\Plugin\Api\Exceptions\ValidationException;

    foreach (['JobStore', 'PdfOptions', 'Stylesheets', 'GotenbergClient', 'Worker', 'BackgroundProcess', 'Renderer', 'PageAccess', 'Api/ExportsController'] as $class) {
        require_once __DIR__ . '/../classes/' . $class . '.php';
    }
    require_once __DIR__ . '/../page-export.php';
    function check(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }
    function raises(string $class, callable $callback): void
    {
        try {
            $callback();
        } catch (\Throwable $e) {
            check($e instanceof $class, 'Expected ' . $class . ', got ' . get_class($e) . ': ' . $e->getMessage());
            return;
        }
        throw new \RuntimeException('Expected exception: ' . $class);
    }
    function removeFixture(string $path): void
    {
        foreach (scandir($path) as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $file = $path . '/' . $name;
            is_dir($file) && !is_link($file) ? removeFixture($file) : unlink($file);
        }
        rmdir($path);
    }
    class Settings
    {
        public function __construct(public array $values) {}
        public function get($key, $default = null)
        {
            $value = $this->values;
            foreach (explode('.', $key) as $part) {
                if (!is_array($value) || !array_key_exists($part, $value)) {
                    return $default;
                }
                $value = $value[$part];
            }
            return $value;
        }
    }
    class User
    {
        public string $username = 'alice';
        public bool $authenticated = true;
        public bool $authorized = true;
        public array $permissions = [];
        public function authorize(string $permission): ?bool { return $this->permissions[$permission] ?? null; }
    }
    class Request implements \Psr\Http\Message\ServerRequestInterface
    {
        public object $user;
        public bool $allowed = true;
        public bool $scoped = true;
        public array $cookies = [];
        public array $headers = ['Content-Type' => 'application/json'];
        public function __construct(public array $attributes = [])
        {
            $this->user = new User();
        }
        public function getAttribute($name, $default = null) {
            return $name === 'api_user' ? ($this->user->authenticated ? $this->user : null) : ($this->attributes[$name] ?? $default);
        }
        public function getParsedBody() { return $this->attributes['json_body'] ?? null; }
        public function getCookieParams() { return $this->cookies; }
        public function withCookieParams($cookies) { $new = clone $this; $new->cookies = $cookies; return $new; }
        public function getHeaderLine($name) { return $this->headers[$name] ?? ''; }
        public function getUri() { return new class {
            public function getScheme() { return 'https'; }
            public function getAuthority() { return 'fixture.example'; }
        }; }
    }
    class Page
    {
        public bool $canRead = true;
        public bool $isPublished = true;
        public array $headers = [];
        public ?self $parentPage = null;
        public function __construct(private string $directory) {}
        public function title() { return 'Fixture'; }
        public function route() { return '/fixture'; }
        public function url() { return '/fixture'; }
        public function path() { return $this->directory; }
        public function content() { return '<p>Fixture</p>'; }
        public function published() { return $this->isPublished; }
        public function routable() { return true; }
        public function header() { return (object) $this->headers; }
        public function parent() { return $this->parentPage; }
    }
    class FixtureTwig
    {
        public array $vars = [];
        public function init() {}
        public function processTemplate($template, $vars) {
            $this->vars = $vars;
            return '<html><style>' . $vars['export_page_css'] . $vars['export_styles'] . '</style>'
                . $vars['export_content'] . '</html>';
        }
    }
    class FixtureLanguage
    {
        private $active = 'de';
        public function getActive() { return $this->active; }
        public function enabled() { return true; }
        public function validate($language) { return in_array($language, ['de', 'en']); }
        public function setActive($language) { $this->active = $language; }
        public function resetFallbackPageExtensions() {}
    }
    class FakeClient extends GotenbergClient
    {
        public int $calls = 0;
        public ?bool $lastLandscape = true;
        public bool $fail = false;
        public $during;
        public function __construct() {}
        public function convert(string $htmlPath, string $outputPath, ?bool $landscape = null): void
        {
            $this->calls++;
            $this->lastLandscape = $landscape;
            if ($this->during) {
                ($this->during)();
            }
            if ($this->fail) {
                throw new \RuntimeException('fixture failure');
            }
            file_put_contents($outputPath, '%PDF-Fixture');
        }
    }
    class FixtureLogger
    {
        public array $records = [];
        public function log(string $level, string $message, array $context = []): void
        {
            $this->records[] = compact('level', 'message', 'context');
        }
        public function debug(string $message, array $context = []): void { $this->log('debug', $message, $context); }
        public function error(string $message, array $context = []): void { $this->log('error', $message, $context); }
        public function info(string $message, array $context = []): void { $this->log('info', $message, $context); }
        public function has(string $level, string $message): bool
        {
            foreach ($this->records as $record) {
                if ($record['level'] === $level && str_contains($record['message'], $message)) {
                    return true;
                }
            }
            return false;
        }
    }

    $root = sys_get_temp_dir() . '/page-export-test-' . bin2hex(random_bytes(8));
    mkdir($root, 0700);
    define('GRAV_ROOT', $root);
    $server = null;
    try {
        $store = new JobStore($root . '/spool', ['max_jobs_per_user' => 2, 'max_jobs' => 3, 'max_html_bytes' => 100]);
        raises(\InvalidArgumentException::class, fn() => $store->read('../bad'));
        raises(\LengthException::class, fn() => $store->create('alice', '/fixture', 'de', str_repeat('x', 101), 'f.pdf'));
        $first = $store->create('alice', '/fixture', 'de', '<p>Fixture</p>', 'f.pdf');
        $second = $store->create('alice', '/fixture', 'de', '<p>Fixture</p>', 'f.pdf');
        check($first['id'] !== $second['id'], 'Repeated export must never reuse a cached job');
        raises(\OverflowException::class, fn() => $store->create('alice', '/', '', 'x', 'f.pdf'));
        $third = $store->create('bob', '/', '', 'x', 'f.pdf');
        raises(\OverflowException::class, fn() => $store->create('carol', '/', '', 'x', 'f.pdf'));
        $queueLock = fopen($root . '/spool/queue.lock', 'c');
        flock($queueLock, LOCK_EX);
        $start = microtime(true);
        raises(\OverflowException::class, fn() => $store->create('carol', '/', '', 'x', 'f.pdf'));
        check(microtime(true) - $start < 0.5, 'Queue admission must not block');
        fclose($queueLock);
        $client = new FakeClient();
        $client->during = function () use ($store, $first): void {
            check($store->read($first['id'])['state'] === 'processing', 'Status must be readable during conversion');
            check($store->locked($first['id'], fn() => true) === null, 'Concurrent workers must not acquire same job');
        };
        // Select the first job explicitly: IDs have no chronological ordering.
        $store->locked($second['id'], function () use ($store, $client, $first, $third): void {
            $store->locked($third['id'], function () use ($store, $client, $first): void {
                check((new Worker($store, $client))->runOnce(), 'Worker should process an available job');
                check($store->read($first['id'])['state'] === 'ready', 'Ready state');
            });
        });
        check($client->calls === 1, 'Exactly one conversion');
        check(!is_file($store->path($first['id'], 'index.html')), 'Delete input after conversion');
        $client->during = null;
        $targetStore = new JobStore($root . '/target-spool');
        $untouched = $targetStore->create('alice', '/', '', 'fixture', 'f.pdf');
        $target = $targetStore->create('alice', '/', '', 'fixture', 'f.pdf');
        (new Worker($targetStore, $client))->runOnce(null, $target['id']);
        check($targetStore->read($target['id'])['state'] === 'ready', 'Targeted worker converts requested job');
        check($targetStore->read($untouched['id'])['state'] === 'queued', 'Targeted worker never takes another job');
        $logger = new FixtureLogger();
        $log = fn(string $message, string $level, array $context = []) => $logger->log($level, $message, $context);
        $loggedStore = new JobStore($root . '/logged-spool');
        $loggedJob = $loggedStore->create('alice', '/fixture', 'de', 'fixture', 'f.pdf');
        (new Worker($loggedStore, $client))->runOnce($log);
        check($logger->has('info', $loggedJob['id'] . ': job started'), 'Job start logged at info');
        check($logger->has('info', $loggedJob['id'] . ': job finished'), 'Job finish logged at info');
        check($logger->has('debug', 'submitting HTML to Gotenberg'), 'Conversion step logged at debug');
        check(!$logger->has('error', 'Page Export'), 'Successful conversion has no error logs');
        $client->fail = true;
        $store->locked($third['id'], fn() => (new Worker($store, $client))->runOnce($log));
        check($store->read($second['id'])['state'] === 'failed', 'Failure state');
        check($logger->has('error', $second['id'] . ': fixture failure'), 'Conversion exception logged at error with job ID');
        check($logger->has('info', $second['id'] . ': job finished'), 'Failed job finish logged at info');
        $interrupted = $store->read($third['id']);
        $interrupted['state'] = 'processing';
        $store->write($interrupted);
        (new Worker($store, $client))->runOnce($log);
        check($store->read($third['id'])['state'] === 'failed', 'Interrupted job recovery');
        check($logger->has('error', $third['id'] . ': worker interrupted'), 'Interrupted job logged at error');
        foreach ($store->ids() as $id) {
            $job = $store->read($id);
            $job['expires_at'] = time() - 1;
            $store->write($job);
        }
        check($store->read($first['id']) === null, 'Expired jobs unavailable immediately');
        $store->cleanup();
        check($store->ids() === [], 'Expiry must remove all job files');
        echo "OK queue, limits, nonblocking locks, worker, failures, expiry\n";

        mkdir($root . '/page');
        mkdir($root . '/page/private');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aGfcAAAAASUVORK5CYII=');
        file_put_contents($root . '/page/pixel.png', $png);
        file_put_contents($root . '/page/private/secret.png', $png);
        $locator = new class($root) {
            public function __construct(private $root) {}
            public function findResource($uri, ...$unused)
            {
                return match ($uri) {
                    'user://data' => $this->root . '/data',
                    'log://page-export-worker.log' => $this->root . '/worker.log',
                    'user://assets' => $this->root . '/assets',
                    'user://assets/first.css' => $this->root . '/assets/first.css',
                    'user://assets/second.css' => $this->root . '/assets/second.css',
                    'user://assets/escape.css' => $this->root . '/assets/escape.css',
                    'user://assets/not-css.png' => $this->root . '/page/pixel.png',
                    default => false,
                };
            }
        };
        mkdir($root . '/bin');
        file_put_contents($root . '/bin/plugin', <<<'PHP'
<?php
file_put_contents(__DIR__ . '/../cli-args.json', json_encode($argv));
foreach ($argv as $arg) {
    if (preg_match('/^--job=([a-f0-9]{32})$/D', $arg, $match)) {
        file_put_contents(__DIR__ . '/../data/page-export/' . $match[1] . '/worker.started', (string) getmypid());
    }
}
PHP
        );
        $config = new Settings(['plugins' => ['page-export' => [
            'enabled' => true, 'gotenberg' => ['url' => 'http://127.0.0.1:1'],
            'background' => ['php_binary' => PHP_BINARY],
            'queue' => ['max_jobs_per_user' => 10],
        ]]]);
        $page = new Page($root . '/page');
        $grav = new \ArrayObject([
            'config' => $config, 'fixture' => $page, 'page' => (object) ['endpoint' => true],
            'user' => (object) ['username' => 'previous'], 'twig' => new FixtureTwig(),
            'locator' => $locator, 'language' => new FixtureLanguage(),
            'log' => $logger,
            'uri' => new class { public function rootUrl() { return ''; } },
            'pages' => new class { public function enablePages() {} public function reset() {} },
        ]);
        \Grav\Common\Grav::$instance = $grav;
        $events = \Grav\Plugin\PageExportPlugin::getSubscribedEvents();
        check(!isset($events['onSchedulerInitialized']) && !isset($events['onShutdown']), 'No scheduler or shutdown hook');
        $publicRoutes = new \RocketTheme\Toolbox\Event\Event([
            'api_base' => '/custom/v2', 'exact' => ['/existing'], 'prefixes' => [],
        ]);
        (new \Grav\Plugin\PageExportPlugin($grav))->onApiCollectPublicRoutes($publicRoutes);
        check(in_array('POST /custom/v2/page-export', $publicRoutes['exact'], true), 'Public creation with configured API prefix');
        check(in_array('GET /custom/v2/page-export/jobs/', $publicRoutes['prefixes'], true), 'Public status/download routes');
        check(in_array('/existing', $publicRoutes['exact'], true), 'Preserve other public routes');
        $renderer = new Renderer($grav);
        $html = $renderer->prepareContent('<script>fetch("http://internal")</script>'
            . '<img src="pixel.png" onerror="bad()" style="background:url(http://internal)">'
            . '<img src="private/secret.png" alt="private"><img src="https://internal/x" alt="external">'
            . '<button role="tab" aria-controls="p1">Tab One</button>'
            . '<div role="tabpanel" id="p1" hidden>Panel</div><details><summary>Closed</summary>Secret text</details>'
            . '<a href="javascript:bad()">Unsafe</a><iframe src="http://internal"></iframe>', $page);
        check(!str_contains($html, '<script') && !str_contains($html, 'onerror')
            && !str_contains($html, 'http://internal') && !str_contains($html, 'style=')
            && !str_contains($html, 'javascript:') && !str_contains($html, '<iframe'), 'Active resources removed');
        check(substr_count($html, 'data:image/png;base64,') === 1, 'Only authorized local image embedded');
        check(str_contains($html, '[private]') && str_contains($html, '[external]'), 'Unavailable images visible');
        check(str_contains($html, '<h3>Tab One</h3>') && !str_contains($html, ' hidden')
            && !str_contains($html, '<details'), 'All tab/detail contents visible');
        raises(\LengthException::class, fn() => (new Renderer($grav, 10))->prepareContent(str_repeat('x', 11), $page));
        raises(\LengthException::class, fn() => (new Renderer($grav, 200))->prepareContent(
            '<img src="pixel.png"><img src="pixel.png">', $page
        ));
        echo "OK self-contained HTML, media boundaries, tabs, details, size limits\n";

        $options = new \Grav\Plugin\PageExport\PdfOptions();
        check($options->formFields() === [] && $options->pageCss() === '' && $options->landscape() === null,
            'Unconfigured options impose neither request fields nor CSS defaults');
        check($client->lastLandscape === null, 'Worker must not force a landscape default');
        $emptyOptions = new \Grav\Plugin\PageExport\PdfOptions([
            'format' => '', 'width' => null, 'height' => '', 'landscape' => '', 'scale' => null,
            'print_background' => '', 'stylesheets' => [], 'fail_on_http_status_codes' => [],
        ]);
        check($emptyOptions->formFields() === [], 'Blank admin fields omitted');
        $falseOptions = new \Grav\Plugin\PageExport\PdfOptions(['landscape' => 'false', 'print_background' => false, 'margin_top' => 0]);
        check($falseOptions->formFields() === ['marginTop' => '0', 'landscape' => 'false', 'printBackground' => 'false'],
            'Explicit false and zero must survive');
        foreach (['A0' => [841, 1189], 'B4' => [250, 353], 'Tabloid' => [279.4, 431.8],
            'A3' => [297, 420], 'A5' => [148, 210], 'Letter' => [215.9, 279.4], 'Legal' => [215.9, 355.6]] as $format => $size) {
            $fields = (new \Grav\Plugin\PageExport\PdfOptions(['format' => $format]))->formFields();
            check(abs((float) $fields['paperWidth'] * 25.4 - $size[0]) < 0.001
                && abs((float) $fields['paperHeight'] * 25.4 - $size[1]) < 0.001, 'Paper format ' . $format);
        }
        $customPdf = [
            'format' => 'custom', 'width' => 100, 'height' => 200, 'landscape' => true,
            'margin_top' => 0, 'margin_right' => 12.5, 'scale' => 0.8,
            'print_background' => false, 'prefer_css_page_size' => false,
        ];
        $options = new \Grav\Plugin\PageExport\PdfOptions($customPdf);
        check($options->formFields()['landscape'] === 'true' && !isset($options->formFields()['marginBottom']),
            'Only explicitly configured settings sent');
        foreach (['25.4mm', '2.54cm', '1in', '72pt', '96px', '6pc', 25.4] as $length) {
            check((new \Grav\Plugin\PageExport\PdfOptions(['width' => $length]))->formFields() === ['paperWidth' => '1'],
                'Length units and partial dimensions');
        }
        $extendedPdf = [
            'single_page' => true, 'omit_background' => 'false', 'native_pages' => '1-5, 8',
            'native_bookmarks' => true, 'native_tagged_pdf' => false,
            'emulated_media_type' => 'screen', 'emulated_media_features' => ['prefers-color-scheme' => 'dark'],
            'wait_delay' => '500ms', 'wait_for_selector' => '#ready', 'wait_for_expression' => 'window.ready === true',
            'wait_for_window_status' => 'ready', 'skip_network_idle_event' => false,
            'skip_network_almost_idle_event' => true, 'fail_on_http_status_codes' => ['499', 599],
            'fail_on_resource_http_status_codes' => [404], 'ignore_resource_http_status_domains' => ['example.org'],
            'fail_on_resource_loading_failed' => true, 'fail_on_console_exceptions' => false,
            'fail_on_console_message_types' => ['warning', 'error'],
        ];
        $extendedFields = (new \Grav\Plugin\PageExport\PdfOptions($extendedPdf))->formFields();
        check(count($extendedFields) === count($extendedPdf), 'Every extended setting mapped');
        check($extendedFields['emulatedMediaFeatures'] === '{"prefers-color-scheme":"dark"}'
            && $extendedFields['failOnHttpStatusCodes'] === '[499,599]', 'Structured fields encoded as JSON');
        check((new \Grav\Plugin\PageExport\PdfOptions(['cookies' => [['name' => 'secret']], 'downloadFrom' => 'http://internal',
            'stages' => [['op' => 'split']], 'files' => '/etc/passwd']))->formFields() === [],
            'No arbitrary network, file or response-type overrides');
        foreach ([['format' => 'invalid'], ['width' => -1], ['height' => 0], ['scale' => 3],
            ['scale' => 'bad'], ['margin_left' => -1], ['print_background' => 'invalid'],
            ['width' => '1foo'], ['height' => '99999in'], ['landscape' => []],
            ['native_pages' => '0-2'], ['emulated_media_type' => 'speech'], ['wait_delay' => 'forever'],
            ['wait_for_selector' => "a\nb"], ['fail_on_http_status_codes' => [99]],
            ['fail_on_resource_http_status_codes' => '404'], ['fail_on_console_message_types' => ['bad']],
            ['emulated_media_features' => ['dark']], ['emulated_media_features' => ['bad' => []]]] as $invalid) {
            raises(\InvalidArgumentException::class, fn() => new \Grav\Plugin\PageExport\PdfOptions($invalid));
        }
        mkdir($root . '/assets');
        file_put_contents($root . '/assets/first.css', 'h1 { color: red; }');
        file_put_contents($root . '/assets/second.css', 'h1 { color: blue; } /* </style><script>bad()</script> */');
        symlink($root . '/page/pixel.png', $root . '/assets/escape.css');
        $styles = new \Grav\Plugin\PageExport\Stylesheets($locator, 4096);
        $css = $styles->load(['user://assets/first.css', 'user://assets/second.css']);
        check(strpos($css, 'red') < strpos($css, 'blue') && !str_contains($css, '<'), 'CSS order and safe style embedding');
        foreach (['https://internal/style.css', 'file:///etc/passwd', 'user://assets/escape.css',
            'user://assets/missing.css', 'user://assets/not-css.png', 'user://config/secrets.yaml'] as $invalid) {
            raises(\InvalidArgumentException::class, fn() => $styles->load([$invalid]));
        }
        raises(\LengthException::class, fn() => (new \Grav\Plugin\PageExport\Stylesheets($locator, 10))
            ->load(['user://assets/first.css']));
        $config->values['plugins']['page-export']['pdf'] = $customPdf + ['stylesheets' => ['user://assets/first.css']];
        $rendered = $renderer->render($page);
        check(str_contains($rendered, 'color: red') && !str_contains($rendered, '@page'), 'CSS embedded without imposing a page rule');
        check($grav['twig']->vars['export_landscape'] === true, 'Legacy landscape template variable preserved');
        raises(\LengthException::class, fn() => (new Renderer($grav, strlen($rendered) - 1))->render($page));
        unset($config->values['plugins']['page-export']['pdf']);
        check(!str_contains($renderer->render($page), '@page'), 'Default HTML does not override Gotenberg defaults');
        echo "OK optional PDF parameters, explicit false/zero, units, extended Chromium fields, CSS and limits\n";

        $controller = new ExportsController($grav);
        $access = new PageAccess($config);
        $aclUser = new User();
        check($access->allows($aclUser, $page), 'Page without ACL is accessible');
        foreach ([
            ['site.wiki' => true],
            ['site' => ['wiki' => true]],
            ['site.wiki'],
        ] as $rules) {
            $page->headers = ['access' => $rules];
            $aclUser->permissions = [];
            check(!$access->allows($aclUser, $page), 'Missing permission denies every supported ACL form');
            $aclUser->permissions = ['site.wiki' => true];
            check($access->allows($aclUser, $page), 'Granted permission allows every supported ACL form');
        }
        $page->headers = ['access' => ['site.wiki' => true, 'site.alternative' => true]];
        $aclUser->permissions = ['site.wiki' => false, 'site.alternative' => true];
        check($access->allows($aclUser, $page), 'ACL rules use OR, not AND');
        $page->headers = ['access' => ['site.wiki' => false]];
        $aclUser->permissions = [];
        check(!$access->allows($aclUser, $page), 'Undefined is not an explicit false grant');
        $aclUser->permissions = ['site.wiki' => false];
        check($access->allows($aclUser, $page), 'Explicit false rule matches explicit false permission');
        $aclUser->authorized = false;
        check(!$access->allows($aclUser, $page), 'Incomplete 2FA denies protected page');
        $aclUser->authorized = true;
        $parent = new Page($root . '/page');
        $parent->headers = ['access' => ['site.parent' => true]];
        $page->parentPage = $parent;
        $page->headers = ['login' => ['parent_acl' => true]];
        check(!$access->allows($aclUser, $page), 'Parent header ACL inherited when configured');
        $page->headers['access'] = ['site.wiki' => false];
        check($access->allows($aclUser, $page), 'Own ACL replaces inherited ACL');
        $config->values['plugins']['login']['parent_acl'] = true;
        $page->headers = [];
        check(!$access->allows($aclUser, $page), 'Global parent ACL setting respected');
        $page->headers = ['login' => ['parent_acl' => false]];
        check($access->allows($aclUser, $page), 'Page may override global parent ACL setting');
        unset($config->values['plugins']['login']);
        $page->headers = ['access' => ['site.wiki' => true]];
        $deniedRequest = new Request(['json_body' => ['route' => '/fixture']]);
        raises(ForbiddenException::class, fn() => $controller->create($deniedRequest));
        check((new JobStore($root . '/data/page-export'))->ids() === [], 'Denied export never creates a snapshot/job');
        $page->headers = [];
        $page->parentPage = null;
        echo "OK header ACL forms, OR/false semantics, 2FA, inheritance, denied job creation\n";

        $request = new Request(['json_body' => ['route' => '/fixture', 'lang' => 'en']]);
        $originalPage = $grav['page'];
        $response = $controller->create($request);
        check($response->status === 202, 'POST queues even with unreachable Gotenberg');
        check($grav['page'] === $originalPage && $grav['user']->username === 'previous'
            && $grav['language']->getActive() === 'de', 'Restore render/language context');
        $job = json_decode($response->body, true);
        $args = json_decode(file_get_contents($root . '/cli-args.json'), true);
        check(array_slice($args, 1, 3) === ['page-export', 'worker', '--once'], 'Launch existing CLI command');
        check(in_array('--job=' . $job['id'], $args, true), 'Dispatch exact job ID');
        check(in_array('--env=fixture.example', $args, true), 'Preserve Grav environment');
        check($logger->has('debug', $job['id'] . ': background CLI worker acknowledged startup'), 'Require CLI startup acknowledgement');
        check($logger->has('debug', $job['id'] . ': job queued'), 'API logs queued job with ID');
        $validUrl = $config->values['plugins']['page-export']['gotenberg']['url'];
        $config->values['plugins']['page-export']['gotenberg']['url'] = 'file:///invalid';
        check($controller->create($request)->status === 503, 'Invalid configuration rejected');
        check($logger->has('error', 'invalid Gotenberg configuration'), 'API configuration error logged');
        $config->values['plugins']['page-export']['gotenberg']['url'] = $validUrl;
        $config->values['plugins']['page-export']['background']['php_binary'] = '/missing/php';
        $failedResponse = $controller->create($request);
        check($failedResponse->status === 503, 'Launch failure returns service unavailable');
        $failedJob = json_decode($failedResponse->body, true);
        check($failedJob['state'] === 'failed', 'Launch failure must not leave a queued job');
        check($logger->has('error', $failedJob['id'] . ': background worker launch failed'), 'Launch failure logged with job ID');
        $config->values['plugins']['page-export']['background']['php_binary'] = PHP_BINARY;
        $entryPoint = file_get_contents($root . '/bin/plugin');
        file_put_contents($root . '/bin/plugin', '<?php fwrite(STDERR, "fixture bootstrap failure\n"); exit(1);');
        $bootstrapResponse = $controller->create($request);
        check($bootstrapResponse->status === 503, 'Unacknowledged CLI bootstrap returns 503');
        check(json_decode($bootstrapResponse->body, true)['state'] === 'failed', 'Bootstrap failure does not strand queued job');
        check(str_contains(file_get_contents($root . '/worker.log'), 'fixture bootstrap failure'), 'Capture early CLI stderr');
        file_put_contents($root . '/bin/plugin', $entryPoint);
        // This dispatch fixture only acknowledges startup; conversion is exercised below.
        touch($root . '/data/page-export/' . $job['id'] . '/worker.started');
        $request->attributes = ['route_params' => ['id' => $job['id']]];
        check($controller->status($request)->status === 200, 'Read owned job');
        check($controller->download($request)->status === 202, 'Early download must not block');
        $request->user->username = 'bob';
        raises(NotFoundException::class, fn() => $controller->status($request));
        $request->user->username = 'alice';
        $request->scoped = false;
        raises(ForbiddenException::class, fn() => $controller->status($request));
        $request->scoped = true;
        $page->headers = ['access' => ['site.wiki' => true]];
        raises(ForbiddenException::class, fn() => $controller->download($request));
        $page->headers = [];
        $page->isPublished = false;
        raises(NotFoundException::class, fn() => $controller->status($request));
        $page->isPublished = true;
        raises(ValidationException::class, fn() => $controller->create(new Request(['json_body' => ['route' => '//evil']])));
        raises(ValidationException::class, fn() => $controller->create(new Request(['json_body' => ['route' => '/fixture', 'lang' => 'xx']])));
        $apiStore = new JobStore($root . '/data/page-export');
        $apiClient = new FakeClient();
        $apiClient->during = function () use ($controller, $request): void {
            $start = microtime(true);
            $response = $controller->status($request);
            check(json_decode($response->body, true)['state'] === 'processing', 'API can poll while worker holds lock');
            check($controller->download($request)->status === 202, 'API must not wait for active worker');
            check(microtime(true) - $start < 0.5, 'Polling/download is nonblocking');
        };
        (new Worker($apiStore, $apiClient))->runOnce();
        $response = $controller->download($request);
        check($response->status === 200 && $response->headers['Content-Type'] === 'application/pdf', 'Download PDF');
        check(str_contains($response->headers['Cache-Control'], 'no-store'), 'No browser/proxy cache');
        check(stream_get_contents($response->body) === '%PDF-Fixture', 'PDF response body');
        fclose($response->body);
        $page->headers = ['access' => ['site.wiki' => true]];
        raises(ForbiddenException::class, fn() => $controller->status($request));
        raises(ForbiddenException::class, fn() => $controller->download($request));
        $request->user->permissions['site.wiki'] = true;
        check($controller->status($request)->status === 200, 'Header grant permits status');
        $request->user->permissions['site.wiki'] = false;
        raises(ForbiddenException::class, fn() => $controller->download($request));
        $page->headers = [];
        $orphan = $apiStore->create('unused', '/fixture', 'de', 'fixture', 'f.pdf');
        $orphan['owner'] = hash('sha256', 'alice');
        $orphan['state'] = 'processing';
        $apiStore->write($orphan);
        $orphanRequest = new Request(['route_params' => ['id' => $orphan['id']]]);
        $orphanResponse = $controller->status($orphanRequest);
        check(json_decode($orphanResponse->body, true)['state'] === 'failed', 'Status detects interrupted unlocked worker');
        check($logger->has('error', $orphan['id'] . ': worker interrupted'), 'Interrupted process is logged');
        $grav['login'] = new class($request->user) {
            public bool $allow = false;
            public function __construct(private $expectedUser) {}
            public function isUserAuthorizedForPage($user, $page, $options): bool
            {
                check($user === $this->expectedUser, 'Native Login checks API user, not session user');
                check($options->get('parent_acl') === true, 'Native Login receives merged page options');
                return $this->allow;
            }
        };
        $page->headers = ['login' => ['parent_acl' => true]];
        raises(ForbiddenException::class, fn() => $controller->status($request));
        raises(ForbiddenException::class, fn() => $controller->download($request));
        $grav['login']->allow = true;
        check($controller->status($request)->status === 200, 'Native Login authorization accepted');
        unset($grav['login']);
        $page->headers = [];
        $config->values['plugins']['page-export']['enabled'] = false;
        raises(ForbiddenException::class, fn() => $controller->status($request));
        $config->values['plugins']['page-export']['enabled'] = true;
        echo "OK API queue/status/download, owners, scopes, revoked permissions, context restoration\n";

        $frontend = new Request(['json_body' => ['route' => '/fixture']]);
        $frontend->allowed = false;
        $page->canRead = false;
        check($controller->create($frontend)->status === 202, 'Frontend login needs no backend API permissions');
        $page->canRead = true;
        $guest = new Request(['json_body' => ['route' => '/fixture']]);
        $guest->user->authenticated = false;
        $guest->user->authorized = false;
        $guest->user->username = '';
        $grav['user'] = $guest->user;
        $guestResponse = $controller->create($guest);
        check($guestResponse->status === 202, 'Anonymous export without opt-in');
        check(str_contains($guestResponse->headers['Set-Cookie'], 'HttpOnly; SameSite=Strict; Secure'), 'Secure private guest cookie');
        preg_match('/page_export_owner=([a-f0-9]{64})/', $guestResponse->headers['Set-Cookie'], $match);
        $guestJob = json_decode($guestResponse->body, true);
        $guest->attributes = ['route_params' => ['id' => $guestJob['id']]];
        raises(NotFoundException::class, fn() => $controller->status($guest));
        $guest->cookies = ['page_export_owner' => $match[1]];
        check($controller->status($guest)->status === 200, 'Guest can poll own job');
        $apiClient->during = null;
        (new Worker($apiStore, $apiClient))->runOnce(null, $guestJob['id']);
        $pdf = $controller->download($guest);
        check($pdf->status === 200, 'Guest can download PDF');
        fclose($pdf->body);
        $otherGuest = clone $guest;
        $otherGuest->cookies = ['page_export_owner' => str_repeat('a', 64)];
        raises(NotFoundException::class, fn() => $controller->download($otherGuest));
        $page->headers = ['access' => ['site.wiki' => true]];
        raises(ForbiddenException::class, fn() => $controller->status($guest));
        raises(ForbiddenException::class, fn() => $controller->download($guest));
        $guest->attributes = ['json_body' => ['route' => '/fixture']];
        raises(ForbiddenException::class, fn() => $controller->create($guest));
        $page->headers = [];
        $guest->headers['Origin'] = 'https://attacker.example';
        raises(ForbiddenException::class, fn() => $controller->create($guest));
        unset($guest->headers['Origin']);
        $guest->headers['Sec-Fetch-Site'] = 'cross-site';
        raises(ForbiddenException::class, fn() => $controller->create($guest));
        unset($guest->headers['Sec-Fetch-Site']);
        $guest->headers['Content-Type'] = 'text/plain';
        raises(ValidationException::class, fn() => $controller->create($guest));
        echo "OK frontend users without API rights, anonymous exports, cookie ownership, ACL rechecks, CSRF protection\n";

        // Actual cURL/multipart test against a local fake Gotenberg HTTP process.
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $server = proc_open([PHP_BINARY, '-S', $address, __DIR__ . '/gotenberg-router.php'], [
            0 => ['file', '/dev/null', 'r'], 1 => ['file', $root . '/server.log', 'a'], 2 => ['file', $root . '/server.log', 'a'],
        ], $pipes);
        check(is_resource($server), 'Start HTTP fixture');
        $ready = false;
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $connection = @stream_socket_client('tcp://' . $address, $errno, $error, 0.1);
            if ($connection) {
                fclose($connection);
                $ready = true;
                break;
            }
            usleep(20000);
        }
        check($ready, 'HTTP fixture ready');
        file_put_contents($root . '/index.html', '<p>Fixture</p>');
        $httpConfig = ['url' => 'http://' . $address, 'username' => 'test', 'password' => 'secret'];
        (new GotenbergClient($httpConfig))->convert($root . '/index.html', $root . '/document.pdf');
        check(str_starts_with(file_get_contents($root . '/document.pdf'), '%PDF-'), 'Multipart conversion');
        (new GotenbergClient(array_replace($httpConfig, ['url' => 'http://' . $address . '/options']), 52428800, $customPdf))
            ->convert($root . '/index.html', $root . '/document.pdf');
        (new GotenbergClient(array_replace($httpConfig, ['url' => 'http://' . $address . '/extended']), 52428800, $extendedPdf))
            ->convert($root . '/index.html', $root . '/document.pdf');
        (new GotenbergClient($httpConfig, 52428800, ['landscape' => '', 'scale' => null, 'print_background' => '']))
            ->convert($root . '/index.html', $root . '/document.pdf');
        foreach (['failure', 'invalid'] as $path) {
            raises(\RuntimeException::class, fn() => (new GotenbergClient(['url' => 'http://' . $address . '/' . $path]))
                ->convert($root . '/index.html', $root . '/document.pdf'));
        }
        raises(\RuntimeException::class, fn() => (new GotenbergClient(['url' => 'http://' . $address . '/large'], 100))
            ->convert($root . '/index.html', $root . '/document.pdf'));
        foreach (['file:///etc/passwd', 'http://user:pass@host', 'https://host/?token=secret'] as $url) {
            raises(\InvalidArgumentException::class, fn() => new GotenbergClient(['url' => $url]));
        }
        echo "OK immediate CLI dispatch, startup acknowledgement, environment, targeted jobs, launch failures\n";
        echo "OK Gotenberg multipart/basic auth, upstream failures, invalid PDF, size and URL limits\n";
        $detachedRoot = $root . "/detached ' fixture";
        mkdir($detachedRoot);
        mkdir($detachedRoot . '/bin');
        file_put_contents($detachedRoot . '/bin/plugin', <<<'PHP'
<?php
file_put_contents(__DIR__ . '/../args.json', json_encode($argv));
fwrite(STDERR, "detached stderr fixture\n");
usleep(700000);
file_put_contents(__DIR__ . '/../done', 'done');
PHP
        );
        $environment = "host'; echo unsafe";
        $start = microtime(true);
        $pid = (new \Grav\Plugin\PageExport\BackgroundProcess(
            $detachedRoot, PHP_BINARY, $detachedRoot . '/output.log', $environment
        ))->start(str_repeat('a', 32));
        check($pid > 0 && microtime(true) - $start < 0.5, 'Detached launcher never waits for conversion');
        $deadline = microtime(true) + 3;
        do {
            clearstatcache();
            if (is_file($detachedRoot . '/done')) {
                break;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        check(is_file($detachedRoot . '/done'), 'Detached process completes after launcher returns');
        $detachedArgs = json_decode(file_get_contents($detachedRoot . '/args.json'), true);
        check(in_array('--env=' . $environment, $detachedArgs, true), 'Shell metacharacters remain a single argument');
        check(str_contains(file_get_contents($detachedRoot . '/output.log'), 'detached stderr fixture'), 'Detached stderr redirected');
        raises(\InvalidArgumentException::class, fn() => (new \Grav\Plugin\PageExport\BackgroundProcess(
            $detachedRoot, PHP_BINARY, $detachedRoot . '/output.log'
        ))->start('../invalid'));
        echo "OK detached execution, shell escaping, stderr redirection, bootstrap failures, orphan recovery\n";
        echo "All tests passed.\n";
    } finally {
        if (is_resource($server)) {
            proc_terminate($server);
            proc_close($server);
        }
        removeFixture($root);
    }
}
