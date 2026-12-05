<?php

namespace Tests\Support;

use Symfony\Component\Process\Process;

/**
 * A TLS server on a free local port, standing in for Plaid's logo CDN
 * (spec 141 research R13). It answers as tests/Support/bin/logo-stand-in.php
 * says, driven by a JSON control file with one behaviour per path, and logs
 * every request. Its certificate comes from a test CA made at run time with
 * ext-openssl; a second certificate nothing trusts is served for
 * untrusted.stand-in.test (the tls_failed case).
 *
 * The server never sees a request meant for a real host: a test binds
 * StandInLogoHttp, which sends the socket here with CURLOPT_CONNECT_TO while
 * curl still verifies the certificate for the real host name.
 *
 * stop() ends the process; restart() brings it back on the same port, which is
 * how a test makes the node offline and online again. Stop it in tearDown
 * (Tests\TestCase::startLogoStandIn() does), even on failure.
 */
final class LogoStandInServer
{
    public const HOST = 'logos.stand-in.test';
    public const REDIRECT_HOST = 'redirect.stand-in.test';
    public const UNTRUSTED_HOST = 'untrusted.stand-in.test';

    private ?Process $process = null;

    /** @var array<string, array> */
    private array $paths = [];

    private array $default = ['mode' => 'png'];

    public int $port = 0;

    private function __construct(
        public readonly string $dir,
        private string $controlPath,
        private string $logPath,
        private string $portPath,
    ) {
    }

    public static function start(): self
    {
        $dir = sys_get_temp_dir().'/logo-stand-in-'.bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        self::makeCertificates($dir);

        $server = new self($dir, $dir.'/control.json', $dir.'/requests.log', $dir.'/port');
        $server->writeControl();
        touch($server->logPath);
        $server->port = $server->launch(0);

        return $server;
    }

    /** The path of the CA certificate the client must verify with. */
    public function caPath(): string
    {
        return $this->dir.'/ca.pem';
    }

    /** The address a test gives a transaction for $path on $host. */
    public function url(string $path, string $host = self::HOST): string
    {
        return 'https://'.$host.$path;
    }

    /** How $path is answered from now on. */
    public function script(string $path, array $behaviour): self
    {
        $this->paths[$path] = $behaviour;
        $this->writeControl();

        return $this;
    }

    /** How every path without its own behaviour is answered. */
    public function scriptDefault(array $behaviour): self
    {
        $this->default = $behaviour;
        $this->writeControl();

        return $this;
    }

    /** @return list<array{path: string, query: string, host: string, mode: string, status: int, at: float}> */
    public function requests(): array
    {
        clearstatcache(true, $this->logPath);
        $lines = is_file($this->logPath) ? file($this->logPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];

        return array_map(fn (string $line) => json_decode($line, true), $lines ?: []);
    }

    public function requestCount(?string $path = null): int
    {
        $requests = $this->requests();

        return $path === null ? count($requests) : count(array_filter($requests, fn (array $r) => $r['path'] === $path));
    }

    /** @return list<string> the paths requested, in order */
    public function paths(): array
    {
        return array_map(fn (array $r) => $r['path'], $this->requests());
    }

    public function isRunning(): bool
    {
        return $this->process !== null && $this->process->isRunning();
    }

    /** Stop answering: the port refuses connections until restart(). */
    public function stop(): void
    {
        if ($this->process !== null) {
            $this->process->stop(2);
            $this->process = null;
        }
    }

    /** Listen again on the same port. */
    public function restart(): void
    {
        $this->stop();
        $this->port = $this->launch($this->port);
    }

    /** Stop for good: the process, then every file. */
    public function destroy(): void
    {
        $this->stop();
        if (is_dir($this->dir)) {
            array_map('unlink', glob($this->dir.'/*') ?: []);
            @rmdir($this->dir);
        }
    }

    public function __destruct()
    {
        $this->stop();
    }

    private function launch(int $port): int
    {
        @unlink($this->portPath);

        $this->process = new Process(
            [PHP_BINARY, __DIR__.'/bin/logo-stand-in.php'],
            null,
            [
                'LOGO_STANDIN_CONTROL'  => $this->controlPath,
                'LOGO_STANDIN_LOG'      => $this->logPath,
                'LOGO_STANDIN_DIR'      => $this->dir,
                'LOGO_STANDIN_PORT'     => (string) $port,
                'LOGO_STANDIN_PORTFILE' => $this->portPath,
            ],
        );
        $this->process->start();

        for ($i = 0; $i < 200; $i++) {
            clearstatcache(true, $this->portPath);
            if (is_file($this->portPath) && trim((string) file_get_contents($this->portPath)) !== '') {
                return (int) file_get_contents($this->portPath);
            }
            if (!$this->process->isRunning()) {
                break;
            }
            usleep(50_000);
        }

        $output = $this->process->getErrorOutput();
        $this->stop();
        throw new \RuntimeException('The logo stand-in server did not start listening. '.$output);
    }

    private function writeControl(): void
    {
        $tmp = $this->controlPath.'.tmp';
        file_put_contents($tmp, json_encode(['paths' => (object) $this->paths, 'default' => $this->default]));
        rename($tmp, $this->controlPath);
    }

    /** A test CA, a certificate it signed for the stand-in hosts, and a self-signed one nothing trusts. */
    private static function makeCertificates(string $dir): void
    {
        $config = $dir.'/openssl.cnf';
        file_put_contents($config, <<<'CNF'
[req]
distinguished_name = dn
prompt = no
[dn]
CN = Clarion logo test
[v3_ca]
basicConstraints = critical,CA:TRUE
keyUsage = critical,keyCertSign,cRLSign
subjectKeyIdentifier = hash
[v3_server]
basicConstraints = CA:FALSE
keyUsage = digitalSignature,keyEncipherment
extendedKeyUsage = serverAuth
subjectAltName = @alt_trusted
[v3_untrusted]
basicConstraints = CA:FALSE
keyUsage = digitalSignature,keyEncipherment
extendedKeyUsage = serverAuth
subjectAltName = @alt_untrusted
[alt_trusted]
DNS.1 = logos.stand-in.test
DNS.2 = redirect.stand-in.test
DNS.3 = *.stand-in.test
[alt_untrusted]
DNS.1 = untrusted.stand-in.test
CNF);

        $options = ['config' => $config, 'digest_alg' => 'sha256', 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];

        $caKey = openssl_pkey_new($options);
        $caCsr = openssl_csr_new(['commonName' => 'Clarion logo test CA'], $caKey, $options);
        $ca = openssl_csr_sign($caCsr, null, $caKey, 2, $options + ['x509_extensions' => 'v3_ca']);

        $serverKey = openssl_pkey_new($options);
        $serverCsr = openssl_csr_new(['commonName' => self::HOST], $serverKey, $options);
        $server = openssl_csr_sign($serverCsr, $ca, $caKey, 2, $options + ['x509_extensions' => 'v3_server']);

        $strangerKey = openssl_pkey_new($options);
        $strangerCsr = openssl_csr_new(['commonName' => self::UNTRUSTED_HOST], $strangerKey, $options);
        $stranger = openssl_csr_sign($strangerCsr, null, $strangerKey, 2, $options + ['x509_extensions' => 'v3_untrusted']);

        openssl_x509_export($ca, $caPem);
        openssl_x509_export($server, $serverPem);
        openssl_pkey_export($serverKey, $serverKeyPem, null, $options);
        openssl_x509_export($stranger, $strangerPem);
        openssl_pkey_export($strangerKey, $strangerKeyPem, null, $options);

        file_put_contents($dir.'/ca.pem', $caPem);
        file_put_contents($dir.'/trusted.pem', $serverPem.$serverKeyPem);
        file_put_contents($dir.'/untrusted.pem', $strangerPem.$strangerKeyPem);
    }
}
