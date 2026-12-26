<?php

namespace Test\Michel\AsxBundle\Fixtures;

use Composer\Autoload\ClassLoader;

// ApiTestKernel served by "php -S" (server.php), on a free port
final class ApiTestServer
{
    public readonly string $url;
    /** @var resource|null */
    private $process;
    private string $log;

    public function __construct()
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $this->url = "http://$address";

        // The dependencies come from the same vendor as in this process
        $vendor = dirname((new \ReflectionClass(ClassLoader::class))->getFileName(), 2);
        $this->log = tempnam(sys_get_temp_dir(), 'asx');
        $output = ['file', $this->log, 'a'];
        $env = ['ASX_TEST_VENDOR' => $vendor] + getenv();
        $env['ASX_TEST_KEY'] = $_SERVER['ASX_TEST_KEY'];
        $this->process = proc_open([PHP_BINARY, '-S', $address, __DIR__.'/server.php'], [1 => $output, 2 => $output], $pipes, null, $env);
        register_shutdown_function($this->stop(...));

        for ($i = 0; $i < 50; $i++) {
            $connection = @stream_socket_client("tcp://$address", $code, $message, 1);
            if ($connection !== false) {
                fclose($connection);

                return;
            }
            usleep(100_000);
        }
        throw new \RuntimeException('The test server did not start');
    }

    public function stop(): void
    {
        if ($this->process === null) {
            return;
        }

        proc_terminate($this->process);
        proc_close($this->process);
        $this->process = null;
        unlink($this->log);
    }
}
