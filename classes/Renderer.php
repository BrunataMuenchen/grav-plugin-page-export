<?php

namespace Grav\Plugin\PageExport;

class Renderer
{
    public function __construct(private $grav, private int $maxBytes = 10485760)
    {
    }

    public function render($page): string
    {
        $twig = $this->grav['twig'];
        $twig->init();
        $pdf = new PdfOptions((array) $this->grav['config']->get('plugins.page-export.pdf', []));
        $paths = $this->grav['config']->get('plugins.page-export.pdf.stylesheets', []) ?? [];
        if ($paths === '') {
            $paths = [];
        }
        if (!is_array($paths)) {
            throw new \InvalidArgumentException('PDF stylesheets must be a list');
        }
        $styles = (new Stylesheets($this->grav['locator'], $this->maxBytes))->load($paths);
        $content = $this->prepareContent((string) $page->content(), $page);
        $html = $twig->processTemplate('pdf/page.html.twig', [
            'page' => $page,
            'export_content' => $content,
            'export_landscape' => $pdf->landscape() ?? false,
            'export_page_css' => $pdf->pageCss(),
            'export_styles' => $styles,
        ]);
        if (strlen($html) > $this->maxBytes) {
            throw new \LengthException('Export content is too large');
        }
        return $html;
    }

    /** Content must be self-contained: no scripts, network requests or arbitrary local-file reads. */
    public function prepareContent(string $html, $page): string
    {
        if (strlen($html) > $this->maxBytes) {
            throw new \LengthException('Export content is too large');
        }
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        try {
            $dom->loadHTML('<?xml encoding="UTF-8"><html><body>' . $html . '</body></html>', LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new \DOMXPath($dom);
        $imageBudget = $this->maxBytes - strlen($html);
        foreach ($xpath->query('//script|//style|//link|//meta|//base|//iframe|//object|//embed|//svg|//math|//video|//audio|//source|//form') as $node) {
            $node->parentNode->removeChild($node);
        }
        // Preserve each tab's label where the corresponding panel will be printed.
        foreach ($xpath->query('//*[@role="tab"][@aria-controls]') as $tab) {
            $target = $tab->getAttribute('aria-controls');
            foreach ($xpath->query('//*[@role="tabpanel"][@id]') as $panel) {
                if ($panel->getAttribute('id') === $target) {
                    $heading = $dom->createElement('h3');
                    $heading->appendChild($dom->createTextNode($tab->textContent));
                    $panel->insertBefore($heading, $panel->firstChild);
                }
            }
        }
        // Native <details> must also export closed contents, independently of browser defaults.
        foreach (iterator_to_array($xpath->query('//details|//summary')) as $node) {
            $replacement = $dom->createElement($node->tagName === 'details' ? 'div' : 'h3');
            while ($node->firstChild) {
                $replacement->appendChild($node->firstChild);
            }
            $node->parentNode->replaceChild($replacement, $node);
        }
        foreach ($xpath->query('//*') as $node) {
            foreach (iterator_to_array($node->attributes) as $attribute) {
                // Strict allowlist: no inline CSS, event handlers, background URLs, srcsets, etc.
                if (!in_array(strtolower($attribute->name), [
                    'class', 'id', 'title', 'alt', 'href', 'src', 'colspan', 'rowspan',
                ], true)) {
                    $node->removeAttributeNode($attribute);
                }
            }
            if ($node->hasAttribute('href')
                && !preg_match('~^(https?://|mailto:|/|#)~i', $node->getAttribute('href'))) {
                $node->removeAttribute('href');
            }
            if ($node->hasAttribute('src')) {
                $src = $node->tagName === 'img' ? $this->image($node->getAttribute('src'), $page, $imageBudget) : null;
                if ($src === null) {
                    // Make unavailable images explicit rather than silently fetching private URLs.
                    $node->parentNode->replaceChild($dom->createTextNode(
                        '[' . ($node->getAttribute('alt') ?: 'Bild im PDF nicht verfügbar') . ']'
                    ), $node);
                } else {
                    $node->setAttribute('src', $src);
                }
            }
        }
        $body = $dom->getElementsByTagName('body')->item(0);
        $result = '';
        foreach ($body->childNodes as $node) {
            $result .= $dom->saveHTML($node);
            if (strlen($result) > $this->maxBytes) {
                throw new \LengthException('Export content is too large');
            }
        }
        return $result;
    }

    private function image(string $src, $page, int &$budget): ?string
    {
        $parts = parse_url($src);
        if (!$parts || isset($parts['scheme']) || isset($parts['host']) || empty($parts['path'])) {
            // External and inline source images are deliberately not trusted.
            return null;
        }
        $path = rawurldecode($parts['path']);
        if (str_contains($path, "\0")) {
            return null;
        }
        $candidates = [];
        if (!str_starts_with($path, '/')) {
            $candidates[] = $page->path() . '/' . $path;
        } else {
            $base = rtrim((string) $this->grav['uri']->rootUrl(), '/');
            if ($base !== '' && str_starts_with($path, $base . '/')) {
                $path = substr($path, strlen($base));
            }
            $candidates[] = GRAV_ROOT . '/' . ltrim($path, '/');
            $route = rtrim($page->url(), '/') . '/';
            if (str_starts_with($parts['path'], $route)) {
                $candidates[] = $page->path() . '/' . substr($parts['path'], strlen($route));
            }
        }
        $roots = [
            realpath($page->path()),
            $this->grav['locator']->findResource('user://images', true),
            $this->grav['locator']->findResource('user://assets', true),
            $this->grav['locator']->findResource('image://', true),
        ];
        foreach ($candidates as $candidate) {
            $file = realpath($candidate);
            if (!$file || !is_file($file) || filesize($file) > min(5242880, $this->maxBytes)) {
                continue;
            }
            foreach ($roots as $root) {
                $root = $root ? realpath($root) : false;
                // A page may have protected child pages: allow its own files, not descendant directories.
                $allowed = $root && ($root === realpath($page->path())
                    ? dirname($file) === $root
                    : str_starts_with($file, rtrim($root, '/') . '/'));
                if (!$allowed) {
                    continue;
                }
                $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file);
                if (in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)) {
                    if (4 * (int) ceil(filesize($file) / 3) + 64 > $budget) {
                        throw new \LengthException('Export images exceed the content size limit');
                    }
                    $data = 'data:' . $mime . ';base64,' . base64_encode(file_get_contents($file));
                    $budget -= strlen($data);
                    return $data;
                }
            }
        }
        return null;
    }
}
