<?php

declare(strict_types=1);

namespace Tests\Support\E2e;

use App\Console\Commands\Test\StageProcess;

/**
 * An app served by PHP's built-in web server for a test, on a free port of the loopback, started with a
 * command the test builds for the port, and stopped when the test is done with it.
 */
final class ServedApp
{
    /** The loopback both the server and the test use. */
    private const string LOOPBACK = '127.0.0.1';

    /** How long the server may take to answer once started, in seconds. */
    private const float RESPONSE_SECONDS = 30.0;

    /** How often the test asks again while the server starts, in microseconds. */
    private const int LOOK_EVERY = 50_000;

    /**
     * @param  StageProcess  $process  The server.
     * @param  int  $port  Its port.
     */
    private function __construct(private readonly StageProcess $process, private readonly int $port) {}

    /**
     * Start a server.
     *
     * @param  \Closure(string): list<string>  $command  The command, for the address it listens on.
     * @param  string  $directory  Where it runs: the app's public folder.
     * @param  string  $outputFile  Where what it writes is kept.
     */
    public static function start(\Closure $command, string $directory, string $outputFile): self
    {
        $socket = stream_socket_server('tcp://'.self::LOOPBACK.':0');
        if ($socket === false) {
            throw new \RuntimeException('No free port could be found.');
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);

        return new self(StageProcess::start('the app', $command(self::LOOPBACK.':'.$port), $directory, $outputFile), $port);
    }

    /**
     * What the server answers a GET with, asked again until it answers or the time runs out.
     *
     * @param  string  $host  The server's name, sent as the request's Host with the port.
     * @param  string  $path  The address asked.
     * @return array{int, string} The status and the body; 0 and what the server wrote when it never answered.
     */
    public function get(string $host, string $path): array
    {
        $context = stream_context_create(['http' => ['header' => 'Host: '.$host.':'.$this->port, 'ignore_errors' => true, 'timeout' => 10.0]]);
        $deadline = microtime(true) + self::RESPONSE_SECONDS;
        while ($this->process->isRunning() && microtime(true) < $deadline) {
            $body = @file_get_contents('http://'.self::LOOPBACK.':'.$this->port.$path, false, $context);
            $headers = http_get_last_response_headers();
            if ($body !== false && $headers !== null && preg_match('#^HTTP/\S+\s+(\d{3})#', $headers[0] ?? '', $statusLine) === 1) {
                return [(int) $statusLine[1], $body];
            }
            usleep(self::LOOK_EVERY);
        }

        return [0, $this->process->lastLines()];
    }

    /**
     * Stop the server.
     */
    public function stop(): void
    {
        $this->process->stop(5.0);
    }
}
