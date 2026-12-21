<?php

/*
 * A forwarder in front of the mock gateway that adds the mock-only header
 * `X-Minos-Mock-Error` the plugin's own requests cannot carry, served by PHP's built-in
 * server for the end-to-end test:
 *
 *   php -S 127.0.0.1:<port> tests/EndToEnd/mock_error_router.php
 *
 * MINOS_E2E_TARGET is the mock's base URL. The code to ask for is read from the file
 * MINOS_E2E_ERROR_FILE on every request (empty or missing: none), so a test can end a refusal
 * by emptying it. Every request is appended to MINOS_E2E_LOG as one JSON line: the path, the
 * code asked for, the status and the `Retry-After` header the mock answered with.
 */

$target = rtrim((string) getenv('MINOS_E2E_TARGET'), '/');
$error_file = (string) getenv('MINOS_E2E_ERROR_FILE');
$code = is_file($error_file) ? trim((string) file_get_contents($error_file)) : '';
$path = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);

$headers = array('Content-Type: application/json', 'Accept: application/json');
$key = isset($_SERVER['HTTP_X_GATEWAY_KEY']) ? (string) $_SERVER['HTTP_X_GATEWAY_KEY'] : '';
if ($key !== '')
{
	$headers[] = 'X-Gateway-Key: ' . $key;
}
if ($code !== '')
{
	$headers[] = 'X-Minos-Mock-Error: ' . $code;
}

$retry_after = '';
$curl = curl_init($target . $path);
curl_setopt_array($curl, array(
	CURLOPT_POST           => true,
	CURLOPT_POSTFIELDS     => (string) file_get_contents('php://input'),
	CURLOPT_HTTPHEADER     => $headers,
	CURLOPT_RETURNTRANSFER => true,
	CURLOPT_TIMEOUT        => 10,
	CURLOPT_HEADERFUNCTION => static function ($curl, $line) use (&$retry_after) {
		if (stripos($line, 'Retry-After:') === 0)
		{
			$retry_after = trim(substr($line, strlen('Retry-After:')));
		}
		return strlen($line);
	},
));
$body = (string) curl_exec($curl);
$status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
curl_close($curl);

file_put_contents((string) getenv('MINOS_E2E_LOG'), json_encode(array(
	'path'        => $path,
	'code'        => $code,
	'status'      => $status,
	'retry_after' => $retry_after,
)) . "\n", FILE_APPEND | LOCK_EX);

http_response_code($status);
header('Content-Type: application/json');
if ($retry_after !== '')
{
	header('Retry-After: ' . $retry_after);
}
echo $body;
return true;
