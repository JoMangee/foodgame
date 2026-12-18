<?php

if (($argv[1] ?? '') === 'child') {
    $request = json_decode(stream_get_contents(STDIN), true);
    $_SERVER['REQUEST_METHOD'] = $request['method'];
    $_GET = $request['get'] ?? [];
    $_POST = $request['post'] ?? [];
    $GLOBALS['upstream_url'] = null;
    $GLOBALS['fail_upstream'] = $request['fail'] ?? false;
    $GLOBALS['upstream_status'] = $request['upstream_status'] ?? 200;
    $GLOBALS['curl_options'] = [];

    foreach (['CURLOPT_RETURNTRANSFER', 'CURLOPT_CONNECTTIMEOUT', 'CURLOPT_TIMEOUT', 'CURLOPT_FOLLOWLOCATION',
              'CURLOPT_SSL_VERIFYPEER', 'CURLOPT_USERAGENT', 'CURLINFO_HTTP_CODE'] as $index => $constant) {
        define($constant, $index);
    }
    function curl_init($url) { $GLOBALS['upstream_url'] = $url; return true; }
    function curl_setopt_array($ch, $options) { $GLOBALS['curl_options'] = $options; return true; }
    function curl_exec($ch) { return $GLOBALS['fail_upstream'] ? false : '{"ok":true}'; }
    function curl_getinfo($ch, $option) { return $GLOBALS['fail_upstream'] ? 0 : $GLOBALS['upstream_status']; }
    function curl_errno($ch) { return 7; }
    function curl_error($ch) { return 'Could not connect to ' . $GLOBALS['upstream_url'] . ' <timeout>'; }

    register_shutdown_function(function () {
        echo "\n--TEST-METADATA--", json_encode([
            'status' => http_response_code(),
            'url' => $GLOBALS['upstream_url'],
            'connect_timeout' => $GLOBALS['curl_options'][CURLOPT_CONNECTTIMEOUT] ?? null,
            'timeout' => $GLOBALS['curl_options'][CURLOPT_TIMEOUT] ?? null,
        ]);
    });
    require __DIR__ . '/../fetch.php';
    exit;
}

function request($input)
{
    $process = proc_open([PHP_BINARY, '-n', __FILE__, 'child'], [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start test process');
    }
    fwrite($pipes[0], json_encode($input));
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || !str_contains($output, "\n--TEST-METADATA--")) {
        throw new RuntimeException("Test process failed: $error");
    }
    [$body, $metadata] = explode("\n--TEST-METADATA--", $output, 2);
    return [json_decode($metadata, true), $body, $error];
}

function check($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$target = 'https://cd.tinypeople.mesh.net.nz/v1/events/today';
[$result, $body] = request(['method' => 'POST', 'post' => [
    'url' => $target,
    'params' => ['action' => 'today', 'key_id' => 'id+1', 'digest' => 'secret&value'],
]]);
check($result['status'] === 200, 'POST should return HTTP 200');
check($result['connect_timeout'] === 5 && $result['timeout'] === 20, 'Connection and total timeouts should be bounded');
check($result['url'] === $target . '?action=today&key_id=id%2B1&digest=secret%26value', 'POST should encode each upstream parameter');
check(!str_contains($body, 'secret') && !str_contains($body, 'id+1'), 'POST source should not expose parameters');
check(str_contains($body, '{&quot;ok&quot;:true}'), 'POST should return the escaped upstream body');
check(substr_count($body, '{&quot;ok&quot;:true}') === 1, 'Upstream body should appear exactly once');
check(preg_match('~<pre>(.*?)</pre>~s', $body, $matches) === 1
    && json_decode(html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true) === ['ok' => true],
    'Extracted upstream payload should parse as one JSON document');
check(str_contains($body, 'Wrapper version: MESHDEV-148-3'), 'Result should identify the deployed wrapper version');

[$result, $body] = request(['method' => 'GET', 'get' => ['url' => $target . '?digest=legacy-secret']]);
check($result['url'] === $target . '?digest=legacy-secret', 'Legacy GET should preserve the upstream URL');
check(!str_contains($body, 'legacy-secret'), 'Legacy GET source should not expose its query');
check(substr_count($body, '{&quot;ok&quot;:true}') === 1, 'Legacy GET should return the upstream body exactly once');

foreach ([
    ['method' => 'POST', 'post' => ['url' => $target . '?digest=secret']],
    ['method' => 'POST', 'post' => ['url' => 'https://user:secret@cd.tinypeople.mesh.net.nz/']],
    ['method' => 'POST', 'post' => ['url' => $target, 'params' => ['digest' => ['nested']]]],
    ['method' => 'POST', 'post' => ['url' => 'https://example.com/']],
    ['method' => 'GET', 'get' => ['url' => ['invalid']]],
    ['method' => 'PUT', 'get' => ['url' => $target]],
] as $invalid) {
    [$result, $body] = request($invalid);
    check($result['status'] === 200 && $result['url'] === null && str_contains($body, 'fetch error'),
        'Invalid request should report an error without fetching');
}

foreach ([404, 500] as $status) {
    [$result, $body] = request(['method' => 'GET', 'get' => ['url' => $target], 'upstream_status' => $status]);
    check($result['status'] === 200 && str_contains($body, 'Upstream status: ' . $status)
        && str_contains($body, '{&quot;ok&quot;:true}'), 'Upstream HTTP errors should be readable');
}

[$result, $body, $error] = request(['method' => 'POST', 'post' => [
    'url' => $target, 'params' => ['digest' => 'secret'],
], 'fail' => true]);
check($result['status'] === 200 && str_contains($body, 'Upstream status: 0')
    && str_contains($body, 'curl error 7: Could not connect to ')
    && str_contains($body, '&lt;timeout&gt;'), 'cURL errors should be readable and HTML escaped');
check(!str_contains($body, 'secret'), 'cURL errors should not expose the upstream URL query');
check(str_contains($error, 'curl error 7'), 'Upstream errors should be logged');

echo "fetch tests passed\n";
