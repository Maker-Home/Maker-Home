<?php

declare(strict_types=1);

namespace Tests\Support\Hooks;

/**
 * A listener of a test's own for calls out over HTTPS: a child PHP process bound to a free port on the
 * loopback address, answering every connection in the way the test chose, with a certificate for a host
 * name, issued by an authority the test makes and may trust. Each request it reads is written to its
 * output as one line of JSON (the request line, the headers, the body and the number of the connection
 * it came by, from 1), which {@see requests()} reads.
 *
 * The ways it answers: `accept` (202, empty), `redirect` (302 to itself, then 200), `large` (200 with a
 * declared length past any small limit), `largeError` (the same at 500), `largeUnsized` (200, chunked,
 * no declared length), `silent` (reads the request and never answers), `body` (200 with the body the
 * test gave, as JSON), `gzipBody` (the same, compressed, with `Content-Encoding: gzip`, whatever the
 * request asked for) and `keepAlive` (the same as `body`, keeping the connection open for the next
 * request until the caller closes it or is idle for a few seconds). Its files are in the run's
 * own temp directory, and its port is the one the system gave it: nothing is shared by name.
 *
 * A test calls it by the name `localhost`, which names both loopback addresses, and a client tries
 * `::1` first. The system gives a port that is free on 127.0.0.1 alone, and another process on the
 * machine may be listening on the same port at `::1`, where the call would reach that process and fail.
 * So the port is also held at `::1`, bound and not listening, which refuses the client there at once and
 * sends it to the listener; a port another process holds at `::1` is given back and another taken. The
 * closed ports ({@see closedPort()}) are held the same way at both addresses, so nothing can listen on
 * one while a test calls it.
 */
final class TlsListener
{
    /** The bytes the large answers carry. */
    public const int LARGE_BYTES = 8192;

    /** The listener's own code, run with `php -r`. */
    private const string CODE = <<<'PHP'
        [, $cert, $key, $mode] = $argv;
        $given = isset($argv[4]) ? (string) file_get_contents($argv[4]) : '';
        $context = stream_context_create(['ssl' => ['local_cert' => $cert, 'local_pk' => $key]]);
        $probe = @stream_socket_server('tcp://[::1]:0', $errno, $error, STREAM_SERVER_BIND);
        $sixHere = $probe !== false;
        if ($sixHere) { fclose($probe); }
        for ($tries = 0; ; $tries++) {
            $server = stream_socket_server('tls://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
            if ($server === false || $tries === 100) { exit(1); }
            $name = (string) stream_socket_get_name($server, false);
            $port = (int) substr($name, strrpos($name, ':') + 1);
            $heldAtSix = $sixHere ? @stream_socket_server("tcp://[::1]:{$port}", $errno, $error, STREAM_SERVER_BIND) : null;
            if ($heldAtSix !== false) { break; }
            fclose($server);
        }
        fwrite(STDOUT, $port."\n");
        $seen = 0;
        $connections = 0;
        while (true) {
            $connection = @stream_socket_accept($server, -1);
            if ($connection === false) { continue; }
            $connections++;
            if ($mode === 'keepAlive') { stream_set_timeout($connection, 3); }
            do {
            $head = '';
            while (! str_contains($head, "\r\n\r\n")) { $line = fgets($connection); if ($line === false) { break; } $head .= $line; }
            if (trim($head) === '') { break; }
            $length = preg_match('/^content-length:\s*(\d+)/mi', $head, $match) === 1 ? (int) $match[1] : 0;
            $body = $length > 0 ? (string) stream_get_contents($connection, $length) : '';
            $lines = explode("\r\n", trim($head));
            $headers = [];
            foreach (array_slice($lines, 1) as $header) { [$field, $value] = array_pad(explode(':', $header, 2), 2, ''); $headers[strtolower(trim($field))] = trim($value); }
            fwrite(STDOUT, json_encode(['line' => $lines[0], 'headers' => $headers, 'body' => $body, 'connection' => $connections])."\n");
            $seen++;
            $large = str_repeat('x', 8192);
            $answer = match (true) {
                $mode === 'redirect' && $seen === 1 => "HTTP/1.1 302 Found\r\nLocation: /elsewhere\r\nContent-Length: 0\r\nConnection: close\r\n\r\n",
                $mode === 'large' => "HTTP/1.1 200 OK\r\nContent-Length: 8192\r\nConnection: close\r\n\r\n".$large,
                $mode === 'largeError' => "HTTP/1.1 500 Internal Server Error\r\nContent-Length: 8192\r\nConnection: close\r\n\r\n".$large,
                $mode === 'largeUnsized' => "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n".dechex(8192)."\r\n".$large."\r\n0\r\n\r\n",
                $mode === 'silent' => null,
                $mode === 'body' => "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: ".strlen($given)."\r\nConnection: close\r\n\r\n".$given,
                $mode === 'gzipBody' => "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Encoding: gzip\r\nContent-Length: ".strlen((string) gzencode($given))."\r\nConnection: close\r\n\r\n".gzencode($given),
                $mode === 'keepAlive' => "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: ".strlen($given)."\r\n\r\n".$given,
                $mode === 'redirect' => "HTTP/1.1 200 OK\r\nContent-Length: 0\r\nConnection: close\r\n\r\n",
                default => "HTTP/1.1 202 Accepted\r\nContent-Length: 0\r\nConnection: close\r\n\r\n",
            };
            if ($answer === null) { while (! feof($connection) && @fread($connection, 1024) !== false) { } } else { @fwrite($connection, $answer); }
            } while ($mode === 'keepAlive' && ! feof($connection));
            @fclose($connection);
        }
        PHP;

    /** @var list<resource> The sockets that hold each closed port at both loopback addresses, for the life of the process. */
    private static array $heldClosed = [];

    /** Whether this machine has the loopback address `::1`; null until it is asked. */
    private static ?bool $sixHere = null;

    /** The output read so far that is not yet a whole line. */
    private string $pending = '';

    /**
     * @param  resource  $process  The child process.
     * @param  resource  $output  Its output, past the line that gave the port.
     * @param  int  $port  The port it listens on.
     */
    private function __construct(
        private readonly mixed $process,
        private readonly mixed $output,
        public readonly int $port,
    ) {}

    /**
     * Start one, answering the way given, with a certificate of the given pair.
     *
     * @param  array{authority: string, authorityKey: string, cert: string, key: string}  $certificate  The files of its certificate and key.
     * @param  string  $mode  How it answers (see the class header).
     * @param  string  $body  The body the `body` mode answers with.
     *
     * @throws \RuntimeException When the child cannot be started or gives no port.
     */
    public static function start(array $certificate, string $mode, string $body = ''): self
    {
        $process = proc_open([PHP_BINARY, '-d', 'xdebug.mode=off', '-r', self::CODE, '--', $certificate['cert'], $certificate['key'], $mode, self::file($body)], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (! is_resource($process)) {
            throw new \RuntimeException('The listener did not start.');
        }
        $port = fgets($pipes[1]);
        if ($port === false || ! ctype_digit(trim($port))) {
            throw new \RuntimeException('The listener gave no port: '.stream_get_contents($pipes[2]));
        }
        stream_set_blocking($pipes[1], false);

        return new self($process, $pipes[1], (int) trim($port));
    }

    /**
     * A certificate for a host name, as files in the run's temp directory, issued by the authority given
     * or by a new one.
     *
     * @param  string  $host  The host name the certificate is for.
     * @param  ?array{authority: string, authorityKey: string, cert: string, key: string}  $by  A pair
     *                                                                                          {@see issue()} made, whose authority issues this one; a new authority when null.
     * @return array{authority: string, authorityKey: string, cert: string, key: string} The authority's
     *                                                                                   certificate and key, and the host's certificate and key.
     *
     * @throws \RuntimeException When OpenSSL cannot make them.
     */
    public static function issue(string $host, ?array $by = null): array
    {
        $config = self::file("[req]\ndistinguished_name = dn\n[dn]\n[authority]\nbasicConstraints = critical, CA:TRUE\nkeyUsage = critical, keyCertSign, cRLSign\nsubjectKeyIdentifier = hash\n[leaf]\nbasicConstraints = CA:FALSE\nkeyUsage = critical, digitalSignature\nextendedKeyUsage = serverAuth\nsubjectAltName = DNS:{$host}\n");
        $options = ['config' => $config, 'digest_alg' => 'sha256', 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048];
        if ($by === null) {
            $authorityKey = self::key($options);
            $authorityRequest = openssl_csr_new(['commonName' => 'Test authority'], $authorityKey, $options);
            if (! $authorityRequest instanceof \OpenSSLCertificateSigningRequest) {
                throw new \RuntimeException('OpenSSL made no request.');
            }
            $authority = openssl_csr_sign($authorityRequest, null, $authorityKey, 2, [...$options, 'x509_extensions' => 'authority'], random_int(1, PHP_INT_MAX));
            if ($authority === false || ! openssl_x509_export($authority, $authorityText) || ! openssl_pkey_export($authorityKey, $authorityKeyText, null, $options)) {
                throw new \RuntimeException('OpenSSL made no authority.');
            }
            $by = ['authority' => self::file($authorityText), 'authorityKey' => self::file($authorityKeyText)];
        }
        $leafKey = self::key($options);
        $leafRequest = openssl_csr_new(['commonName' => $host], $leafKey, $options);
        if (! $leafRequest instanceof \OpenSSLCertificateSigningRequest) {
            throw new \RuntimeException('OpenSSL made no request.');
        }
        $leaf = openssl_csr_sign($leafRequest, 'file://'.$by['authority'], 'file://'.$by['authorityKey'], 2, [...$options, 'x509_extensions' => 'leaf'], random_int(1, PHP_INT_MAX));
        if ($leaf === false || ! openssl_x509_export($leaf, $leafText) || ! openssl_pkey_export($leafKey, $keyText, null, $options)) {
            throw new \RuntimeException('OpenSSL could not write the certificate.');
        }

        return ['authority' => $by['authority'], 'authorityKey' => $by['authorityKey'], 'cert' => self::file($leafText), 'key' => self::file($keyText)];
    }

    /**
     * A port nothing listens on: one the system gave, held at both loopback addresses, bound and not
     * listening, for the life of the process, so a call to it is refused at once and nothing else can take
     * it while the test calls it.
     *
     * @throws \RuntimeException When the system gives none.
     */
    public static function closedPort(): int
    {
        if (self::$sixHere === null) {
            $probe = @stream_socket_server('tcp://[::1]:0', $errno, $error, STREAM_SERVER_BIND);
            self::$sixHere = $probe !== false;
            if ($probe !== false) {
                fclose($probe);
            }
        }
        for ($tries = 0; $tries < 100; $tries++) {
            $atFour = stream_socket_server('tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
            if ($atFour === false) {
                throw new \RuntimeException('No free port.');
            }
            $name = (string) stream_socket_get_name($atFour, false);
            $port = (int) substr($name, (int) strrpos($name, ':') + 1);
            $atSix = self::$sixHere ? @stream_socket_server("tcp://[::1]:{$port}", $errno, $error, STREAM_SERVER_BIND) : null;
            if ($atSix === false) {
                fclose($atFour);

                continue;
            }
            self::$heldClosed = [...self::$heldClosed, $atFour, ...($atSix === null ? [] : [$atSix])];

            return $port;
        }

        throw new \RuntimeException('No port is free at both loopback addresses.');
    }

    /**
     * The requests it has read so far, in order.
     *
     * @return list<array{line: string, headers: array<string, string>, body: string, connection: int}>
     */
    public function requests(): array
    {
        $this->pending .= (string) stream_get_contents($this->output);
        $requests = [];
        foreach (explode("\n", $this->pending) as $line) {
            $request = json_decode($line, true);
            if (is_array($request) && is_string($request['line'] ?? null) && is_array($request['headers'] ?? null) && is_string($request['body'] ?? null) && is_int($request['connection'] ?? null)) {
                /** @var array<string, string> $headers */
                $headers = $request['headers'];
                $requests[] = ['line' => $request['line'], 'headers' => $headers, 'body' => $request['body'], 'connection' => $request['connection']];
            }
        }

        return $requests;
    }

    /**
     * End the child.
     */
    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
    }

    /**
     * A new RSA key.
     *
     * @param  array<string, mixed>  $options  OpenSSL's options.
     *
     * @throws \RuntimeException When OpenSSL makes none.
     */
    private static function key(array $options): \OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new($options);
        if ($key === false) {
            throw new \RuntimeException('OpenSSL made no key.');
        }

        return $key;
    }

    /**
     * A file of the run's own temp directory holding the text.
     *
     * @param  string  $text  What it holds.
     *
     * @throws \RuntimeException When it cannot be written.
     */
    private static function file(string $text): string
    {
        $path = tempnam(sys_get_temp_dir(), 'mhTls');
        if ($path === false || file_put_contents($path, $text) === false) {
            throw new \RuntimeException('The temp directory cannot be written.');
        }

        return $path;
    }
}
