<?php

// Run by ApiTestServer with "php -S"

use Symfony\Component\HttpFoundation\Request;
use Test\Michel\AsxBundle\Fixtures\ApiTestKernel;

if ($_SERVER['REQUEST_URI'] === '/bad-gateway') {
    http_response_code(502);
    echo '<h1>Bad gateway</h1>';

    return;
}
if ($_SERVER['REQUEST_URI'] === '/moved') {
    header('Location: /service', true, 307);

    return;
}

require getenv('ASX_TEST_VENDOR').'/autoload.php';

// The bundle itself: always the sources next to these tests
spl_autoload_register(static function (string $class): void {
    foreach (['Test\\Michel\\AsxBundle\\' => dirname(__DIR__), 'Michel\\AsxBundle\\' => dirname(__DIR__, 2).'/src'] as $prefix => $directory) {
        if (str_starts_with($class, $prefix)) {
            $file = $directory.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require $file;
            }

            return;
        }
    }
}, true, true);

// Every IP. Windows does not pass an empty variable to another process
$_SERVER['ASX_TEST_IPS'] = $_ENV['ASX_TEST_IPS'] = '';

$request = Request::createFromGlobals();
$kernel = new ApiTestKernel('test', true);
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
