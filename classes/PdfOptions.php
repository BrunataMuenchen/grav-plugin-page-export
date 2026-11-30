<?php

namespace Grav\Plugin\PageExport;

/** Only explicitly configured operator settings are sent to Chromium. */
class PdfOptions
{
    private array $fields = [];

    private const FORMATS = [
        'A0' => [841, 1189], 'A1' => [594, 841], 'A2' => [420, 594],
        'A3' => [297, 420], 'A4' => [210, 297], 'A5' => [148, 210],
        'B4' => [250, 353], 'B5' => [176, 250], 'Letter' => [215.9, 279.4],
        'Legal' => [215.9, 355.6], 'Tabloid' => [279.4, 431.8],
    ];

    public function __construct(array $config = [])
    {
        // Do not use empty(): false and zero are meaningful explicit overrides.
        $config = array_filter($config, static fn($value) => $value !== null && $value !== '');
        if (isset($config['format']) && $config['format'] !== 'custom') {
            if (!is_string($config['format']) || !isset(self::FORMATS[$config['format']])) {
                throw new \InvalidArgumentException('Invalid PDF paper format');
            }
            [$width, $height] = self::FORMATS[$config['format']];
            // Dimensions instead of paperSize also work with Gotenberg 8.
            $this->fields['paperWidth'] = $this->number($width / 25.4);
            $this->fields['paperHeight'] = $this->number($height / 25.4);
        }
        foreach ([
            'width' => 'paperWidth', 'height' => 'paperHeight',
            'margin_top' => 'marginTop', 'margin_right' => 'marginRight',
            'margin_bottom' => 'marginBottom', 'margin_left' => 'marginLeft',
        ] as $key => $field) {
            if (isset($config[$key])) {
                $this->fields[$field] = $this->length($config[$key], $key);
            }
        }
        foreach ([
            'landscape' => 'landscape', 'print_background' => 'printBackground',
            'prefer_css_page_size' => 'preferCssPageSize', 'omit_background' => 'omitBackground',
            'single_page' => 'singlePage', 'native_bookmarks' => 'nativeBookmarks',
            'native_tagged_pdf' => 'nativeTaggedPdf',
            'skip_network_idle_event' => 'skipNetworkIdleEvent',
            'skip_network_almost_idle_event' => 'skipNetworkAlmostIdleEvent',
            'fail_on_resource_loading_failed' => 'failOnResourceLoadingFailed',
            'fail_on_console_exceptions' => 'failOnConsoleExceptions',
        ] as $key => $field) {
            if (isset($config[$key])) {
                if (!is_scalar($config[$key])) {
                    throw new \InvalidArgumentException('Invalid PDF option: ' . $key);
                }
                $value = filter_var($config[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($value === null) {
                    throw new \InvalidArgumentException('Invalid PDF option: ' . $key);
                }
                $this->fields[$field] = $value ? 'true' : 'false';
            }
        }
        if (isset($config['scale'])) {
            $value = $config['scale'];
            if (!is_numeric($value) || !is_finite((float) $value) || $value < 0.1 || $value > 2) {
                throw new \InvalidArgumentException('Invalid PDF scale');
            }
            $this->fields['scale'] = $this->number((float) $value);
        }
        foreach ([
            'native_pages' => 'nativePages', 'emulated_media_type' => 'emulatedMediaType',
            'wait_delay' => 'waitDelay', 'wait_for_selector' => 'waitForSelector',
            'wait_for_expression' => 'waitForExpression', 'wait_for_window_status' => 'waitForWindowStatus',
        ] as $key => $field) {
            if (!isset($config[$key])) {
                continue;
            }
            $value = $config[$key];
            if (!is_string($value) || strlen($value) > 4096 || preg_match('/[\x00-\x1f]/', $value)) {
                throw new \InvalidArgumentException('Invalid PDF option: ' . $key);
            }
            if ($key === 'emulated_media_type' && !in_array($value, ['screen', 'print'], true)) {
                throw new \InvalidArgumentException('Invalid CSS media type');
            }
            if ($key === 'native_pages' && !preg_match('/^\s*[1-9]\d*(?:\s*-\s*[1-9]\d*)?(?:\s*,\s*[1-9]\d*(?:\s*-\s*[1-9]\d*)?)*\s*$/D', $value)) {
                throw new \InvalidArgumentException('Invalid PDF page ranges');
            }
            if ($key === 'wait_delay' && !preg_match('/^(?:\d+(?:\.\d+)?(?:ms|s|m))+$/D', $value)) {
                throw new \InvalidArgumentException('Invalid PDF wait duration');
            }
            $this->fields[$field] = $value;
        }
        foreach ([
            'fail_on_http_status_codes' => 'failOnHttpStatusCodes',
            'fail_on_resource_http_status_codes' => 'failOnResourceHttpStatusCodes',
            'ignore_resource_http_status_domains' => 'ignoreResourceHttpStatusDomains',
            'fail_on_console_message_types' => 'failOnConsoleMessageTypes',
        ] as $key => $field) {
            if (!isset($config[$key]) || $config[$key] === []) {
                continue;
            }
            if (!is_array($config[$key]) || !array_is_list($config[$key]) || count($config[$key]) > 100) {
                throw new \InvalidArgumentException('Invalid PDF list: ' . $key);
            }
            foreach ($config[$key] as $value) {
                if (str_ends_with($key, 'status_codes')) {
                    if (filter_var($value, FILTER_VALIDATE_INT) === false || $value < 100 || $value > 599) {
                        throw new \InvalidArgumentException('Invalid HTTP status code');
                    }
                } elseif (!is_string($value) || $value === '' || strlen($value) > 253
                    || preg_match('/[\x00-\x20]/', $value)) {
                    throw new \InvalidArgumentException('Invalid PDF list entry: ' . $key);
                }
                if ($key === 'fail_on_console_message_types'
                    && !in_array($value, ['log', 'debug', 'info', 'warning', 'error', 'assert'], true)) {
                    throw new \InvalidArgumentException('Invalid console message type');
                }
            }
            $values = str_ends_with($key, 'status_codes') ? array_map('intval', $config[$key]) : $config[$key];
            $this->fields[$field] = json_encode($values, JSON_THROW_ON_ERROR);
        }
        if (isset($config['emulated_media_features']) && $config['emulated_media_features'] !== []) {
            $features = $config['emulated_media_features'];
            if (!is_array($features) || array_is_list($features) || count($features) > 32) {
                throw new \InvalidArgumentException('CSS media features must be a mapping');
            }
            foreach ($features as $key => $value) {
                if (!is_string($key) || !preg_match('/^[a-z-]+$/D', $key)
                    || !is_string($value) || strlen($value) > 128 || preg_match('/[\x00-\x1f]/', $value)) {
                    throw new \InvalidArgumentException('Invalid CSS media feature');
                }
            }
            $this->fields['emulatedMediaFeatures'] = json_encode($features, JSON_THROW_ON_ERROR);
        }
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');
    }

    private function length($value, string $key): string
    {
        // Bare numbers remain millimetres for backwards compatibility.
        if (!is_scalar($value) || !preg_match('/^(\d+(?:\.\d+)?)(mm|cm|in|pt|px|pc)?$/D', (string) $value, $match)) {
            throw new \InvalidArgumentException('Invalid PDF length: ' . $key);
        }
        $factor = match ($match[2] ?? 'mm') {
            'cm' => 10, 'in' => 25.4, 'pt' => 25.4 / 72, 'px' => 25.4 / 96, 'pc' => 25.4 / 6,
            default => 1,
        };
        $mm = (float) $match[1] * $factor;
        if (!is_finite($mm) || $mm > 2000 || (in_array($key, ['width', 'height'], true) && $mm <= 0)) {
            throw new \InvalidArgumentException('Invalid PDF length: ' . $key);
        }
        return $this->number($mm / 25.4);
    }

    public function landscape(): ?bool
    {
        return isset($this->fields['landscape']) ? $this->fields['landscape'] === 'true' : null;
    }

    public function pageCss(): string
    {
        // Never impose an @page rule: it would override optional form parameters.
        return '';
    }

    public function formFields(): array
    {
        return $this->fields;
    }
}
