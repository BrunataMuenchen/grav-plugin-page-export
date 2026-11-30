<?php

namespace Grav\Plugin;

use Composer\Autoload\ClassLoader;
use Grav\Common\Plugin;
use RocketTheme\Toolbox\Event\Event;

class PageExportPlugin extends Plugin
{
    public static function getSubscribedEvents(): array
    {
        return [
            'onApiRegisterRoutes' => ['onApiRegisterRoutes', 0],
            'onApiCollectPublicRoutes' => ['onApiCollectPublicRoutes', 0],
            'onTwigTemplatePaths' => ['onTwigTemplatePaths', 0],
        ];
    }

    public function autoload(): ClassLoader
    {
        $loader = new ClassLoader();
        $loader->addPsr4('Grav\\Plugin\\PageExport\\', __DIR__ . '/classes');
        $loader->register();
        return $loader;
    }

    public function onApiRegisterRoutes(Event $event): void
    {
        $controller = \Grav\Plugin\PageExport\Api\ExportsController::class;
        $routes = $event['routes'];
        $routes->post('/page-export', [$controller, 'create']);
        $routes->get('/page-export/jobs/{id}', [$controller, 'status']);
        $routes->get('/page-export/jobs/{id}/pdf', [$controller, 'download']);
    }

    public function onTwigTemplatePaths(): void
    {
        $this->grav['twig']->twig_paths[] = __DIR__ . '/templates';
    }

    public function onApiCollectPublicRoutes(Event $event): void
    {
        $base = $event['api_base'];
        $event['exact'] = array_merge((array) $event['exact'], ['POST ' . $base . '/page-export']);
        $event['prefixes'] = array_merge((array) $event['prefixes'], ['GET ' . $base . '/page-export/jobs/']);
    }
}
