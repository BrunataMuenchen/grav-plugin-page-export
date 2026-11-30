<?php

namespace Grav\Plugin\PageExport;

/** Embed trusted local operator CSS; never download stylesheets in the web request. */
class Stylesheets
{
    public function __construct(private $locator, private int $maxBytes)
    {
    }

    public function load(array $paths): string
    {
        $css = '';
        foreach ($paths as $path) {
            if (!is_string($path) || !preg_match('~^(theme|user|plugin)://~', $path)
                || str_contains($path, "\0")) {
                throw new \InvalidArgumentException('PDF stylesheets require local Grav resource paths');
            }
            $resolved = $this->locator->findResource($path, true);
            $file = $resolved ? realpath($resolved) : false;
            $allowed = false;
            foreach (['user://themes', 'user://plugins', 'user://assets', 'theme://', 'plugin://'] as $uri) {
                $root = $this->locator->findResource($uri, true);
                $root = $root ? realpath($root) : false;
                if ($file && $root && str_starts_with($file, rtrim($root, '/') . '/')) {
                    $allowed = true;
                    break;
                }
            }
            if (!$allowed || !is_file($file) || !is_readable($file) || strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'css') {
                throw new \InvalidArgumentException('PDF stylesheet is missing or outside permitted asset directories');
            }
            $remaining = $this->maxBytes - strlen($css);
            $content = file_get_contents($file, false, null, 0, max(1, $remaining + 1));
            if ($content === false) {
                throw new \InvalidArgumentException('Cannot read PDF stylesheet');
            }
            // Prevent a CSS string/comment containing </style> from escaping the style element.
            $css .= str_replace('<', '\\3c ', $content) . "\n";
            if (strlen($css) > $this->maxBytes) {
                throw new \LengthException('Export stylesheets exceed the content size limit');
            }
        }
        return $css;
    }
}
