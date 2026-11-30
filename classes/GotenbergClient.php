<?php

namespace Grav\Plugin\PageExport;

class GotenbergClient
{
    private PdfOptions $pdf;

    public function __construct(private array $config, private int $maxBytes = 52428800, array $pdf = [])
    {
        $url = $config['url'] ?? '';
        $parts = parse_url($url);
        if (!$parts || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment']) || preg_match('/[\x00-\x20]/', $url)) {
            throw new \InvalidArgumentException('Invalid Gotenberg URL');
        }
        $this->pdf = new PdfOptions($pdf);
    }

    public function convert(string $htmlPath, string $outputPath, ?bool $landscape = null): void
    {
        $fields = $this->pdf->formFields();
        if ($landscape !== null) {
            $fields['landscape'] = $landscape ? 'true' : 'false';
        }
        $fields['files'] = new \CURLFile($htmlPath, 'text/html', 'index.html');
        $output = fopen($outputPath, 'wb');
        if (!$output) {
            throw new \RuntimeException('Cannot open PDF output');
        }
        chmod($outputPath, 0600);
        $curl = curl_init(rtrim($this->config['url'], '/') . '/forms/chromium/convert/html');
        $bytes = 0;
        try {
            curl_setopt_array($curl, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $fields,
                CURLOPT_CONNECTTIMEOUT => max(1, min(30, (int) ($this->config['connect_timeout'] ?? 5))),
                CURLOPT_TIMEOUT => max(1, min(300, (int) ($this->config['timeout'] ?? 60))),
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_WRITEFUNCTION => function ($handle, string $chunk) use ($output, &$bytes): int {
                    $bytes += strlen($chunk);
                    return $bytes > $this->maxBytes ? 0 : (int) fwrite($output, $chunk);
                },
            ]);
            if (($this->config['username'] ?? '') !== '') {
                curl_setopt($curl, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
                curl_setopt($curl, CURLOPT_USERPWD, $this->config['username'] . ':' . ($this->config['password'] ?? ''));
            }
            $ok = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($ok === false || $status !== 200) {
                // Do not leak URLs, credentials, Gotenberg error bodies or document content.
                throw new \RuntimeException('Gotenberg conversion failed (HTTP ' . $status . ', cURL ' . curl_errno($curl) . ')');
            }
        } finally {
            curl_close($curl);
            fclose($output);
        }
        $input = fopen($outputPath, 'rb');
        $signature = $input ? fread($input, 5) : '';
        if ($input) {
            fclose($input);
        }
        if ($signature !== '%PDF-') {
            throw new \RuntimeException('Gotenberg did not return a PDF');
        }
    }
}
