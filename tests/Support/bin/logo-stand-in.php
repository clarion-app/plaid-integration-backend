<?php

/*
 * TLS stand-in for a logo CDN (spec 141 research R13). Started by
 * Tests\Support\LogoStandInServer; never run by hand.
 *
 * One process listens on 127.0.0.1 and forks a child per connection, so a slow
 * answer (the concurrency test) never blocks another request. Each child does
 * the TLS handshake with the certificate the test CA signed (or, for the host
 * untrusted.stand-in.test, one nothing trusts), reads one request, answers it
 * as the control file says and exits. The listening process is stopped with
 * SIGTERM; a child also ends when its parent is gone or after 40 seconds.
 *
 * Environment:
 *   LOGO_STANDIN_CONTROL   JSON file: {"paths": {"/x.png": {...behaviour}}, "default": {...behaviour}}
 *   LOGO_STANDIN_LOG       one JSON line per request: {path, query, host, mode, status, at}
 *   LOGO_STANDIN_DIR       holds trusted.pem and untrusted.pem (certificate then key)
 *   LOGO_STANDIN_PORT      the port to listen on (0 = any)
 *   LOGO_STANDIN_PORTFILE  the bound port is written here once listening
 *
 * A behaviour is {"mode": ..., ...options}. Every mode takes `delay` (seconds
 * to wait before answering) and `content_type`.
 *   png, jpeg, gif, webp  a 64x64 picture; `color` [r,g,b] changes the bytes
 *   svg, html             an SVG (with a script) or an HTML page, status 200
 *   polyglot              a valid PNG with HTML appended
 *   big_dimensions        a PNG of 1025 x 4
 *   corrupt               the first half of a PNG
 *   oversized_with_length Content-Length 300000 and that many bytes
 *   oversized_chunked     300000 bytes sent chunked, no Content-Length
 *   gzip                  a PNG gzipped, with Content-Encoding: gzip
 *   status                `status` (404) with a body that echoes a fake secret and the query string
 *   redirect              `status` (302) with `location`; `no_location` leaves the header out
 *   sleep_past_timeout    waits `seconds` (5), then answers a PNG
 *   trickle               a 200 with Content-Length 200 and one byte a second
 */

const SECRET_ECHO = 'STANDIN-LOGO-SECRET-141';

pcntl_async_signals(true);
pcntl_signal(SIGCHLD, SIG_IGN);
pcntl_signal(SIGTERM, static function () {
    exit(0);
});

$dir = (string) getenv('LOGO_STANDIN_DIR');
$context = stream_context_create(['ssl' => [
    'local_cert'        => $dir.'/trusted.pem',
    'SNI_server_certs'  => ['untrusted.stand-in.test' => $dir.'/untrusted.pem'],
    'verify_peer'       => false,
    'allow_self_signed' => true,
]]);

$server = stream_socket_server(
    'tcp://127.0.0.1:'.(int) getenv('LOGO_STANDIN_PORT'),
    $errno,
    $error,
    STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
    $context
);
if ($server === false) {
    fwrite(STDERR, "logo stand-in could not listen: {$error}\n");
    exit(1);
}

$name = stream_socket_get_name($server, false);
file_put_contents((string) getenv('LOGO_STANDIN_PORTFILE'), (string) substr((string) strrchr($name, ':'), 1));

while (true) {
    $connection = @stream_socket_accept($server, 0.2);
    if ($connection === false) {
        continue;
    }

    $pid = pcntl_fork();
    if ($pid === -1) {
        fclose($connection);
        continue;
    }
    if ($pid > 0) {
        fclose($connection);
        continue;
    }

    // The child: let go of the listening socket, so a stopped parent frees the port at once.
    fclose($server);
    pcntl_alarm(40);
    pcntl_signal(SIGALRM, static function () {
        exit(0);
    });
    $parent = posix_getppid();

    try {
        serve($connection, $parent);
    } catch (Throwable) {
        // A client that went away mid-answer is not an error here.
    }
    exit(0);
}

function serve($connection, int $parent): void
{
    stream_set_blocking($connection, true);
    if (!@stream_socket_enable_crypto($connection, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
        return;
    }

    $head = '';
    while (!str_contains($head, "\r\n\r\n") && strlen($head) < 16384) {
        $line = fgets($connection);
        if ($line === false) {
            return;
        }
        $head .= $line;
    }

    $lines = explode("\r\n", $head);
    $parts = explode(' ', $lines[0]);
    $target = $parts[1] ?? '/';
    $path = (string) parse_url($target, PHP_URL_PATH);
    $query = (string) parse_url($target, PHP_URL_QUERY);
    $host = '';
    foreach ($lines as $line) {
        if (stripos($line, 'host:') === 0) {
            $host = strtolower(trim(substr($line, 5)));
        }
    }

    $behaviour = behaviourFor($path);
    $mode = (string) ($behaviour['mode'] ?? 'png');
    $status = defaultStatus($mode, $behaviour);

    log_request($path, $query, $host, $mode, $status);

    nap((float) ($behaviour['delay'] ?? 0), $parent);

    switch ($mode) {
        case 'sleep_past_timeout':
            nap((float) ($behaviour['seconds'] ?? 5), $parent);
            respond($connection, 200, 'image/png', image('png'));
            break;

        case 'trickle':
            fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: image/png\r\nContent-Length: 200\r\nConnection: close\r\n\r\n");
            for ($i = 0; $i < 200; $i++) {
                if (@fwrite($connection, 'x') === false) {
                    return;
                }
                nap(1.0, $parent);
            }
            break;

        case 'oversized_chunked':
            fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: image/png\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n");
            for ($sent = 0; $sent < 300000; $sent += 10000) {
                if (@fwrite($connection, dechex(10000)."\r\n".str_repeat('A', 10000)."\r\n") === false) {
                    return;
                }
            }
            @fwrite($connection, "0\r\n\r\n");
            break;

        case 'oversized_with_length':
            fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: image/png\r\nContent-Length: 300000\r\nConnection: close\r\n\r\n");
            for ($sent = 0; $sent < 300000; $sent += 10000) {
                if (@fwrite($connection, str_repeat('A', 10000)) === false) {
                    return;
                }
            }
            break;

        case 'redirect':
            $extra = isset($behaviour['no_location']) && $behaviour['no_location'] ? [] : ['Location' => (string) ($behaviour['location'] ?? '/')];
            respond($connection, $status, 'text/plain', 'moved', $extra);
            break;

        case 'status':
            respond($connection, $status, 'text/plain', 'Denied for secret '.SECRET_ECHO.' on query '.$query);
            break;

        case 'svg':
            respond($connection, 200, 'image/svg+xml', '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><script>alert(1)</script></svg>');
            break;

        case 'html':
            respond($connection, 200, 'text/html', '<html><body><script>alert(1)</script></body></html>');
            break;

        case 'polyglot':
            respond($connection, 200, (string) ($behaviour['content_type'] ?? 'image/png'), image('png').'<html><script>alert(1)</script></html>');
            break;

        case 'big_dimensions':
            respond($connection, 200, 'image/png', image('png', [255, 255, 255], 1025, 4));
            break;

        case 'corrupt':
            $png = image('png');
            respond($connection, 200, 'image/png', substr($png, 0, intdiv(strlen($png), 2)));
            break;

        case 'gzip':
            respond($connection, 200, 'image/png', gzencode(image('png')), ['Content-Encoding' => 'gzip']);
            break;

        case 'jpeg':
        case 'gif':
        case 'webp':
        case 'png':
        default:
            $format = in_array($mode, ['jpeg', 'gif', 'webp'], true) ? $mode : 'png';
            respond(
                $connection,
                200,
                (string) ($behaviour['content_type'] ?? 'image/'.$format),
                image($format, (array) ($behaviour['color'] ?? [200, 30, 30]))
            );
    }

    fflush($connection);
    @fclose($connection);
}

function behaviourFor(string $path): array
{
    $control = json_decode((string) @file_get_contents((string) getenv('LOGO_STANDIN_CONTROL')), true);
    $control = is_array($control) ? $control : [];

    $behaviour = $control['paths'][$path] ?? $control['default'] ?? ['mode' => 'png'];

    return is_array($behaviour) ? $behaviour : ['mode' => 'png'];
}

function defaultStatus(string $mode, array $behaviour): int
{
    return match ($mode) {
        'status'   => (int) ($behaviour['status'] ?? 404),
        'redirect' => (int) ($behaviour['status'] ?? 302),
        default    => 200,
    };
}

function respond($connection, int $status, string $contentType, string $body, array $headers = []): void
{
    $extra = '';
    foreach ($headers as $name => $value) {
        $extra .= "{$name}: {$value}\r\n";
    }

    @fwrite($connection, "HTTP/1.1 {$status} Stand-in\r\nContent-Type: {$contentType}\r\nContent-Length: ".strlen($body)."\r\n{$extra}Connection: close\r\n\r\n");
    @fwrite($connection, $body);
}

function image(string $format, array $color = [200, 30, 30], int $width = 64, int $height = 64): string
{
    $canvas = imagecreatetruecolor($width, $height);
    imagefilledrectangle($canvas, 0, 0, $width, $height, imagecolorallocate($canvas, ...array_map('intval', $color)));
    imagefilledellipse($canvas, intdiv($width, 2), intdiv($height, 2), max(2, intdiv($width, 2)), max(2, intdiv($height, 2)), imagecolorallocate($canvas, 255, 255, 255));

    ob_start();
    match ($format) {
        'jpeg'  => imagejpeg($canvas, null, 90),
        'gif'   => imagegif($canvas),
        'webp'  => imagewebp($canvas, null, 90),
        default => imagepng($canvas),
    };

    return (string) ob_get_clean();
}

/** Wait, in slices, and leave at once when the listening process is gone. */
function nap(float $seconds, int $parent): void
{
    $until = microtime(true) + $seconds;
    while (microtime(true) < $until) {
        if (posix_getppid() !== $parent) {
            exit(0);
        }
        usleep((int) min(100_000, max(1, ($until - microtime(true)) * 1_000_000)));
    }
}

function log_request(string $path, string $query, string $host, string $mode, int $status): void
{
    $log = (string) getenv('LOGO_STANDIN_LOG');
    if ($log === '') {
        return;
    }

    file_put_contents($log, json_encode([
        'path'   => $path,
        'query'  => $query,
        'host'   => $host,
        'mode'   => $mode,
        'status' => $status,
        'at'     => microtime(true),
    ])."\n", FILE_APPEND | LOCK_EX);
}
