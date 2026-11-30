<?php

// Local HTTP fixture; not part of the plugin runtime.
if ($_SERVER['REQUEST_URI'] === '/failure/forms/chromium/convert/html') {
    http_response_code(503);
    echo 'unavailable';
    return;
}
if ($_SERVER['REQUEST_URI'] === '/invalid/forms/chromium/convert/html') {
    echo 'not a PDF';
    return;
}
if ($_SERVER['REQUEST_URI'] === '/large/forms/chromium/convert/html') {
    echo '%PDF-' . str_repeat('x', 4096);
    return;
}
if (($_SERVER['PHP_AUTH_USER'] ?? '') !== 'test' || ($_SERVER['PHP_AUTH_PW'] ?? '') !== 'secret') {
    http_response_code(401);
    return;
}
if (str_starts_with($_SERVER['REQUEST_URI'], '/options/')) {
    $expected = [
        'landscape' => 'true', 'scale' => '0.8', 'printBackground' => 'false',
        'preferCssPageSize' => 'false', 'marginTop' => '0',
    ];
    foreach ($expected as $key => $value) {
        if (($_POST[$key] ?? null) !== $value) {
            http_response_code(400);
            return;
        }
    }
    foreach (['paperWidth' => 100, 'paperHeight' => 200, 'marginRight' => 12.5] as $key => $mm) {
        if (!isset($_POST[$key]) || abs((float) $_POST[$key] * 25.4 - $mm) > 0.001) {
            http_response_code(400);
            return;
        }
    }
    if (isset($_POST['marginBottom']) || isset($_POST['marginLeft'])) {
        http_response_code(400);
        return;
    }
} elseif (str_starts_with($_SERVER['REQUEST_URI'], '/extended/')) {
    $expected = [
        'singlePage' => 'true', 'omitBackground' => 'false', 'nativePages' => '1-5, 8',
        'nativeBookmarks' => 'true', 'nativeTaggedPdf' => 'false',
        'emulatedMediaType' => 'screen', 'emulatedMediaFeatures' => '{"prefers-color-scheme":"dark"}',
        'waitDelay' => '500ms', 'waitForSelector' => '#ready', 'waitForExpression' => 'window.ready === true',
        'waitForWindowStatus' => 'ready', 'skipNetworkIdleEvent' => 'false',
        'skipNetworkAlmostIdleEvent' => 'true', 'failOnHttpStatusCodes' => '[499,599]',
        'failOnResourceHttpStatusCodes' => '[404]', 'ignoreResourceHttpStatusDomains' => '["example.org"]',
        'failOnResourceLoadingFailed' => 'true', 'failOnConsoleExceptions' => 'false',
        'failOnConsoleMessageTypes' => '["warning","error"]',
    ];
    ksort($expected);
    ksort($_POST);
    if ($_POST !== $expected) {
        http_response_code(400);
        return;
    }
} elseif ($_POST !== []) {
    http_response_code(400);
    return;
}
if (($_FILES['files']['name'] ?? '') !== 'index.html'
    || !str_contains(file_get_contents($_FILES['files']['tmp_name']), 'Fixture')) {
    http_response_code(400);
    return;
}
header('Content-Type: application/pdf');
echo "%PDF-1.4\nFixture\n%%EOF\n";
