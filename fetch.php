<?php
// fetch.php - HTML wrapper so scraper-based fetchers can read JSON endpoints
$version = 'MESHDEV-148-1';
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Fetch-Wrapper-Version: ' . $version);

$allowed = [
    'bbb.mesh.net.nz',
    'tinypeople.mesh.net.nz',
    'cd.tinypeople.mesh.net.nz',
    'ps.tinypeople.mesh.net.nz',
    'api.wswr.jkent.tech'
];

$method = $_SERVER['REQUEST_METHOD'];
$input = $method === 'POST' ? $_POST : $_GET;
$url = $input['url'] ?? '';
$params = $method === 'POST' ? ($input['params'] ?? []) : [];
$parts = is_string($url) ? parse_url($url) : false;

if (!in_array($method, ['GET', 'POST'], true)
    || !$parts
    || ($parts['scheme'] ?? '') !== 'https'
    || !in_array($parts['host'] ?? '', $allowed, true)
    || !is_array($params)
    || $method === 'POST' && (isset($parts['query']) || isset($parts['user']) || isset($parts['pass']))
) {
    http_response_code(400);
    echo '<!doctype html><html><head><title>fetch error</title></head><body><h1>fetch error</h1><p>invalid or disallowed url</p></body></html>';
    exit;
}

foreach ($params as $value) {
    if (!is_string($value)) {
        http_response_code(400);
        echo '<!doctype html><html><head><title>fetch error</title></head><body><h1>fetch error</h1><p>invalid parameters</p></body></html>';
        exit;
    }
}

$source = 'https://' . $parts['host']
    . (isset($parts['port']) ? ':' . $parts['port'] : '')
    . ($parts['path'] ?? '');
if ($method === 'POST') {
    $url = $source . ($params ? '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986) : '');
}

$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 20,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; fetch-wrapper)',
]);
$body = curl_exec($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
if ($body === false) {
    error_log('fetch.php: upstream request failed (curl error ' . curl_errno($ch) . ')');
}
$payload = htmlspecialchars($body !== false ? $body : 'curl error: upstream request failed', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

http_response_code($code ?: 502);
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>fetch result</title>
</head>
<body>
<h1>fetch result</h1>
<p>Wrapper version: <?php echo htmlspecialchars($version, ENT_QUOTES, 'UTF-8'); ?></p>
<p>Upstream status: <?php echo (int)$code; ?></p>
<p>Source: <?php echo htmlspecialchars($source, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></p>
<p><?php echo $payload; ?></p>
<pre><?php echo $payload; ?></pre>
</body>
</html>