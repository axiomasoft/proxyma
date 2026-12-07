<?php

declare(strict_types=1);

use Proxyma\Domain\Catalog\ProxyProtocol;
use Proxyma\Domain\Execution\BinaryBodyArtifact;
use Proxyma\Domain\Execution\PreparedHeaders;
use Proxyma\Domain\Execution\RequestTimeoutPolicy;
use Proxyma\Domain\Execution\ResponseProfile;
use Proxyma\Domain\Execution\TransportFailure;
use Proxyma\Infrastructure\Http\PhysicalHttpTransport;
use Proxyma\Infrastructure\Http\TransportDoctor;
use Proxyma\Tests\Support\CatalogTestCase;
use Proxyma\Tests\Support\ClaimFixtures;
use Proxyma\Tests\Support\DemandFixtures;
use Proxyma\Tests\Support\PhysicalFixtures;
use Proxyma\Tests\Support\QuotaFixtures;
use Proxyma\Tests\Support\ReservationFixtures;
use Psr\Log\AbstractLogger;
use Symfony\Component\Process\Process;

foreach (['CatalogTestCase', 'SelectionFixtures', 'DemandFixtures', 'ReservationFixtures', 'ClaimFixtures', 'QuotaFixtures', 'PhysicalFixtures'] as $file) {
    require_once __DIR__.'/../Support/'.$file.'.php';
}
uses(CatalogTestCase::class, DemandFixtures::class, ReservationFixtures::class, ClaimFixtures::class, QuotaFixtures::class, PhysicalFixtures::class)->group('pg');
beforeEach(function (): void {
    $this->initializePhysicalFixture();
});
afterEach(function (): void {
    $this->socket?->stop();
});

it('реальный dispatch сохраняет pinned IP, Host, SNI, body и headers для каждого протокола', function (string $listener, ?string $proxy): void {
    $prepared = $this->physicalPrepared(listener: $listener, proxyListener: $proxy);
    $capability = $this->physicalCapability($prepared);
    $result = $this->transport->sendOnce($capability);
    expect($result->failure)->toBeNull()->and($result->response?->statusCode)->toBe(200)
        ->and($result->response?->body->bytes())->toBe('fixture-response')
        ->and($result->wireBytes)->toBe(16)->and($result->response?->head->headers)->not->toHaveKey('set-cookie');
    $received = $this->socket->await('origin');
    expect($received)->toHaveCount(1)->and($received[0]['bytes'])->toBeGreaterThan(0)
        ->and($received[0]['body_hash'])->toBe(hash('sha256', 'sealed-body'))->and($received[0]['body_length'])->toBe(11)
        ->and($received[0]['headers']['host'])->toBe('origin.test:'.$this->socket->ports[$listener])
        ->and($received[0]['headers']['authorization'])->toBe('Bearer fixture-provider-secret')
        ->and($received[0]['headers']['x-fixture'])->toBe('sealed')
        ->and($received[0]['headers'])->not->toHaveKey('proxy-authorization');
    if ($listener === 'tls') {
        expect(array_column($this->socket->events('sni'), 'name'))->toContain('origin.test');
    }
    if ($proxy !== null && $proxy !== 'socks') {
        expect($this->socket->events('proxy'))->toHaveCount(1);
        if ($listener === 'tls') {
            expect($this->socket->events('connect')[0]['target'])->toBe('127.0.0.1:'.$this->socket->ports[$listener]);
        } else {
            expect($this->socket->events('proxy')[0]['request'])->toBe('POST http://127.0.0.1:'.$this->socket->ports[$listener].'/ok HTTP/1.1');
        }
    }
    if ($proxy === 'proxy_tls') {
        expect(array_column($this->socket->events('sni'), 'name'))->toContain('proxy.test');
    }
    if ($proxy === 'auth') {
        expect($this->socket->events('proxy')[0]['auth_ok'])->toBeTrue();
    }
    if ($proxy === 'socks') {
        expect($this->socket->events('socks')[0])->toMatchArray(['host' => '127.0.0.1', 'atyp' => 1, 'port' => $this->socket->ports[$listener]]);
    }
    expect(fn () => $this->transport->sendOnce($capability))->toThrow(LogicException::class, 'already consumed');
    expect($this->socket->events('origin'))->toHaveCount(1);
})->with([
    'direct HTTP' => ['http', null], 'direct HTTPS' => ['tls', null],
    'HTTP forwarding' => ['http', 'proxy'], 'HTTP CONNECT' => ['tls', 'proxy'],
    'HTTPS forwarding' => ['http', 'proxy_tls'], 'HTTPS CONNECT' => ['tls', 'proxy_tls'],
    'authenticated forwarding delimiters' => ['http', 'auth'], 'authenticated CONNECT delimiters' => ['tls', 'auth'],
    'SOCKS5 local DNS HTTP' => ['http', 'socks'], 'SOCKS5 local DNS HTTPS' => ['tls', 'socks'],
]);

it('отклоняет плохой CA, hostname и expired certificate до origin bytes', function (string $listener, ?string $proxy, bool $originTrust, bool $proxyTrust): void {
    $prepared = $this->physicalPrepared(listener: $listener, proxyListener: $proxy, trustOrigin: $originTrust, trustProxy: $proxyTrust);
    $result = $this->transport->sendOnce($this->physicalCapability($prepared));
    expect($result->failure)->toBe(TransportFailure::Tls)->and($this->socket->events('origin'))->toBe([])
        ->and($result->response)->toBeNull();
    if ($proxy !== null && ! $proxyTrust) {
        expect($this->socket->events('proxy'))->toBe([]);
    }
})->with([
    'unknown system root' => ['tls', null, false, true], 'untrusted' => ['untrusted', null, true, true],
    'wrong hostname' => ['wrong', null, true, true], 'expired' => ['expired', null, true, true],
    'proxy untrusted' => ['tls', 'proxy_tls', true, false], 'proxy hostname' => ['tls', 'proxy_wrong', true, true],
    'proxy expired' => ['tls', 'proxy_expired', true, true], 'origin through trusted proxy' => ['wrong', 'proxy_tls', true, true],
]);

it('407 не уходит в origin, не повторяет auth и не переключается на direct', function (): void {
    $prepared = $this->physicalPrepared(listener: 'tls', proxyListener: 'auth', password: 'wrong');
    $result = $this->transport->sendOnce($this->physicalCapability($prepared));
    expect($result->failure)->toBe(TransportFailure::ProxyAuth)->and($this->socket->events('proxy'))->toHaveCount(1)
        ->and($this->socket->events('origin'))->toBe([])->and($this->socket->events('connect'))->toBe([]);
});

it('переменные окружения не меняют выбранный direct или proxy route', function (?string $proxy): void {
    $saved = [];
    foreach (['HTTP_PROXY', 'HTTPS_PROXY', 'ALL_PROXY', 'http_proxy', 'https_proxy', 'all_proxy', 'NO_PROXY', 'no_proxy'] as $key) {
        $saved[$key] = getenv($key);
        putenv($key.'='.(str_contains(strtolower($key), 'no_proxy') ? '*' : 'http://127.0.0.1:1'));
    }
    try {
        $prepared = $this->physicalPrepared(listener: 'tls', proxyListener: $proxy);
        $result = $this->transport->sendOnce($this->physicalCapability($prepared));
        expect($result->wasDelivered())->toBeTrue()->and($this->socket->events('origin'))->toHaveCount(1)
            ->and($this->socket->events('proxy'))->toHaveCount(in_array($proxy, ['proxy', 'proxy_tls'], true) ? 1 : 0)
            ->and($this->socket->events('socks'))->toHaveCount($proxy === 'socks' ? 1 : 0);
        if ($proxy === 'socks') {
            expect($this->socket->events('socks')[0])->toMatchArray([
                'host' => '127.0.0.1', 'port' => $this->socket->ports['tls'], 'atyp' => 1,
            ]);
        }
    } finally {
        foreach ($saved as $key => $value) {
            putenv($value === false ? $key : $key.'='.$value);
        }
    }
})->with([null, 'proxy', 'proxy_tls', 'socks']);

it('физический transport не следует redirect и не повторяет HTTP failures', function (string $path, int $status): void {
    $result = $this->transport->sendOnce($this->physicalCapability($this->physicalPrepared($path)));
    expect($result->response?->statusCode)->toBe($status)->and($result->failure)->toBeNull()
        ->and($this->socket->events('origin'))->toHaveCount(1);
})->with([['/redirect', 302], ['/401', 401], ['/403', 403], ['/404', 404], ['/429', 429], ['/503', 503]]);

it('различает timeout, truncation, connect и byte limit без повторного send', function (string $path, TransportFailure $failure): void {
    $prepared = $this->physicalPrepared($path, timeouts: new RequestTimeoutPolicy(200, 200, 1000, 0));
    $transport = new PhysicalHttpTransport($this->transactions->scope, $this->sealer, 128);
    $result = $transport->sendOnce($this->physicalCapability($prepared));
    expect($result->failure)->toBe($failure)->and($this->socket->events('origin'))->toHaveCount(1);
})->with([['/stall', TransportFailure::Timeout], ['/truncated', TransportFailure::Truncated], ['/drop', TransportFailure::Connect], ['/large', TransportFailure::ByteLimit]]);

it('doctor запрещает HTTPS proxy без feature и SOCKS5h до enable', function (): void {
    expect(fn () => TransportDoctor::assertProtocol(ProxyProtocol::Https, 0))->toThrow(LogicException::class, 'lacks HTTPS-proxy')
        ->and(fn () => TransportDoctor::assertProtocol(ProxyProtocol::Socks5h))->toThrow(LogicException::class, 'SOCKS5h');
    TransportDoctor::assertProtocol(ProxyProtocol::Https);
    $this->artisan('proxyma:transport-doctor', ['--protocol' => ['http', 'https', 'socks5']])->assertExitCode(0);
    $this->artisan('proxyma:transport-doctor', ['--protocol' => ['socks5h']])->assertExitCode(1);
    $this->socket->assertNoConnections();
});

it('отказ TCP различает direct и proxy и не переключается на другой адрес', function (bool $proxy): void {
    $prepared = $this->physicalPrepared(listener: $proxy ? 'http' : 'refused', proxyListener: $proxy ? 'refused' : null);
    $result = $this->transport->sendOnce($this->physicalCapability($prepared));
    expect($result->failure)->toBe($proxy ? TransportFailure::ProxyConnect : TransportFailure::Connect)
        ->and($result->curlErrorCode)->toBe(CURLE_COULDNT_CONNECT);
    $this->socket->assertNoConnections();
})->with([true, false]);

it('сохраняет sealed path и query без скрытой нормализации cURL', function (): void {
    $path = '/a/../ok?sig=fixture%2F';
    $result = $this->transport->sendOnce($this->physicalCapability($this->physicalPrepared($path)));
    expect($result->wasDelivered())->toBeTrue()
        ->and($this->socket->events('origin')[0]['request'])->toBe('POST '.$path.' HTTP/1.1');
});

it('directOnly отклоняет proxy маршруты до socket bytes, но пропускает direct маршруты', function (): void {
    $transport = new PhysicalHttpTransport($this->transactions->scope, $this->sealer, directOnly: true);

    $directCap = $this->physicalCapability($this->physicalPrepared(listener: 'http'));
    $directResult = $transport->sendOnce($directCap);
    expect($directResult->wasDelivered())->toBeTrue()
        ->and($directResult->response?->statusCode)->toBe(200)
        ->and($this->socket->events('origin'))->toHaveCount(1);

    $proxyCap = $this->physicalCapability($this->physicalPrepared(listener: 'http', proxyListener: 'proxy'));
    $proxyResult = $transport->sendOnce($proxyCap);
    expect($proxyResult->failure)->toBe(TransportFailure::Cancelled)
        ->and($proxyCap->isConsumed())->toBeTrue()
        ->and($this->socket->events('origin'))->toHaveCount(1)
        ->and($this->socket->events('proxy'))->toBe([]);
});

it('отправляет structured warning в logger и hook при TLS и timeout ошибках без утечки секретов', function (): void {
    $hookWarnings = [];
    $loggerWarnings = [];
    $logger = new class($loggerWarnings) extends AbstractLogger
    {
        /** @param list<array{level: mixed, message: string, context: array<mixed>}> $records */
        public function __construct(public array &$records) {}

        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
        }
    };
    $transport = new PhysicalHttpTransport(
        $this->transactions->scope,
        $this->sealer,
        logger: $logger,
        onTransportWarning: static function (string $message, array $context) use (&$hookWarnings): void {
            $hookWarnings[] = ['message' => $message, 'context' => $context];
            throw new RuntimeException('hook error must not break transport result');
        },
    );

    $tlsResult = $transport->sendOnce($this->physicalCapability($this->physicalPrepared(listener: 'untrusted')));
    $timeoutResult = $transport->sendOnce($this->physicalCapability($this->physicalPrepared('/stall', timeouts: new RequestTimeoutPolicy(200, 150, 1000, 0))));

    expect($tlsResult->failure)->toBe(TransportFailure::Tls)
        ->and($timeoutResult->failure)->toBe(TransportFailure::Timeout)
        ->and($hookWarnings)->toHaveCount(2)
        ->and($loggerWarnings)->toHaveCount(2)
        ->and($loggerWarnings[0]['context']['failure'])->toBe('tls')
        ->and($loggerWarnings[1]['context']['failure'])->toBe('timeout')
        ->and(json_encode($loggerWarnings, JSON_THROW_ON_ERROR))->not->toContain('fixture-provider-secret', 'sealed-body');
});

it('использует tempDir только для binary ответов и не оставляет временных файлов', function (): void {
    $baseDir = sys_get_temp_dir().'/proxyma-transport-tmp-'.bin2hex(random_bytes(6));
    $textDir = $baseDir.'/text';
    $binaryDir = $baseDir.'/binary';

    try {
        $textTransport = new PhysicalHttpTransport($this->transactions->scope, $this->sealer, tempDir: $textDir);
        $textResult = $textTransport->sendOnce($this->physicalCapability(
            $this->physicalPrepared(responseProfile: new ResponseProfile('text')),
        ));
        expect($textResult->wasDelivered())->toBeTrue()
            ->and(is_dir($textDir))->toBeFalse();

        $binaryTransport = new PhysicalHttpTransport($this->transactions->scope, $this->sealer, tempDir: $binaryDir);
        $binaryResult = $binaryTransport->sendOnce($this->physicalCapability(
            $this->physicalPrepared(responseProfile: new ResponseProfile('binary')),
        ));
        expect($binaryResult->wasDelivered())->toBeTrue()
            ->and($binaryResult->response?->body)->toBeInstanceOf(BinaryBodyArtifact::class)
            ->and(is_dir($binaryDir))->toBeTrue();

        /** @var BinaryBodyArtifact $artifact */
        $artifact = $binaryResult->response->body;
        $uri = null;
        $bytes = $artifact->accept(function ($stream) use (&$uri): string {
            $uri = stream_get_meta_data($stream)['uri'] ?? null;

            return (string) stream_get_contents($stream);
        });
        expect($bytes)->toBe('fixture-response')
            ->and($uri)->toStartWith($binaryDir.'/pxm-proc-')
            ->and($uri)->toContain('/pxm-resp-')
            ->and(array_values(array_diff(scandir($binaryDir) ?: [], ['.', '..'])))->toBe([]);
    } finally {
        foreach ([$binaryDir, $textDir, $baseDir] as $dir) {
            if (is_dir($dir)) {
                foreach (glob($dir.'/*') ?: [] as $file) {
                    @unlink($file);
                }
                @rmdir($dir);
            }
        }
    }
});

it('переиспользует keep-alive соединение при совпадающем connectionReuseKey и сбрасывает пул при ошибке', function (): void {
    $statsFile = sys_get_temp_dir().'/proxyma-keepalive-'.bin2hex(random_bytes(6)).'.json';
    $script = <<<'PY'
import json, socket, sys
stats_path = sys.argv[1]
srv = socket.socket()
srv.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
srv.bind(('127.0.0.1', 0))
srv.listen(8)
srv.settimeout(5)
print(srv.getsockname()[1], flush=True)
connections = 0
requests = 0
while requests < 4:
    try:
        conn, _ = srv.accept()
    except TimeoutError:
        break
    connections += 1
    conn.settimeout(2)
    while requests < 4:
        buf = b''
        while b'\r\n\r\n' not in buf:
            chunk = conn.recv(4096)
            if not chunk:
                break
            buf += chunk
        if not buf:
            break
        line = buf.split(b'\r\n', 1)[0].decode('latin1')
        headers_part, _, rest = buf.partition(b'\r\n\r\n')
        cl = 0
        for h in headers_part.decode('latin1').split('\r\n')[1:]:
            if h.lower().startswith('content-length:'):
                cl = int(h.split(':', 1)[1].strip())
        while len(rest) < cl:
            chunk = conn.recv(cl - len(rest))
            if not chunk:
                break
            rest += chunk
        requests += 1
        if '/truncated' in line:
            conn.sendall(b'HTTP/1.1 200 OK\r\nContent-Length: 200\r\n\r\nshort')
            conn.close()
            break
        body = f'ka-{requests}'.encode()
        conn.sendall(f'HTTP/1.1 200 OK\r\nContent-Length: {len(body)}\r\nConnection: keep-alive\r\n\r\n'.encode() + body)
    conn.close()
with open(stats_path, 'w') as fh:
    json.dump({'connections': connections, 'requests': requests}, fh)
PY;
    $proc = new Process(['python3', '-c', $script, $statsFile]);
    $proc->setTimeout(10);
    $proc->start();
    try {
        expect($proc->waitUntil(static fn ($type, $out): bool => trim($out) !== ''))->toBeTrue();
        $port = (int) trim($proc->getOutput());

        $transport = new PhysicalHttpTransport($this->transactions->scope, $this->sealer);
        $poolProp = new ReflectionProperty($transport, 'connections');
        $pool = $poolProp->getValue($transport);

        $firstRes = $transport->sendOnce($this->physicalCapability($this->physicalPrepared('/one', originPort: $port)));
        expect($firstRes->wasDelivered())->toBeTrue()
            ->and($firstRes->response?->body->bytes())->toBe('ka-1')
            ->and($pool->count())->toBe(1);

        // Second request shares the exact same route, origin, IP, and TLS trust (same connectionReuseKey).
        $secondRes = $transport->sendOnce($this->physicalCapability($this->physicalPrepared('/two', originPort: $port)));
        expect($secondRes->wasDelivered())->toBeTrue()
            ->and($secondRes->response?->body->bytes())->toBe('ka-2')
            ->and($pool->count())->toBe(1);

        // Third request hits /truncated -> transport failure must evict & close pooled connection.
        $truncRes = $transport->sendOnce($this->physicalCapability($this->physicalPrepared('/truncated', originPort: $port)));
        expect($truncRes->failure)->toBe(TransportFailure::Truncated)
            ->and($pool->count())->toBe(0);

        // Fourth request opens a fresh connection and succeeds cleanly.
        $fourthRes = $transport->sendOnce($this->physicalCapability($this->physicalPrepared('/four', originPort: $port)));
        expect($fourthRes->wasDelivered())->toBeTrue()
            ->and($fourthRes->response?->body->bytes())->toBe('ka-4')
            ->and($pool->count())->toBe(1);

        $proc->wait();
        $stats = json_decode((string) file_get_contents($statsFile), true, flags: JSON_THROW_ON_ERROR);
        expect($stats['requests'])->toBe(4)
            ->and($stats['connections'])->toBe(2);
    } finally {
        if ($proc->isRunning()) {
            $proc->stop(0.2, 9);
        }
        @unlink($statsFile);
    }
});

it('никогда не повторяет запрос на новом соединении при закрытии переиспользованного keep-alive сокета до ответа', function (): void {
    $statsFile = sys_get_temp_dir().'/proxyma-no-double-send-'.bin2hex(random_bytes(6)).'.json';
    $script = <<<'PY'
import json, socket, sys
stats_path = sys.argv[1]
srv = socket.socket()
srv.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
srv.bind(('127.0.0.1', 0))
srv.listen(8)
srv.settimeout(5)
print(srv.getsockname()[1], flush=True)

requests = []
second_conn_bytes = 0

c1, _ = srv.accept()
c1.settimeout(3)

def read_http_request(conn):
    buf = b''
    while b'\r\n\r\n' not in buf:
        chunk = conn.recv(4096)
        if not chunk:
            return buf
        buf += chunk
    headers_part, _, rest = buf.partition(b'\r\n\r\n')
    cl = 0
    for h in headers_part.decode('latin1').split('\r\n')[1:]:
        if h.lower().startswith('content-length:'):
            cl = int(h.split(':', 1)[1].strip())
    while len(rest) < cl:
        chunk = conn.recv(cl - len(rest))
        if not chunk:
            break
        rest += chunk
    return buf

# 1st request on c1: reply with keep-alive.
r1 = read_http_request(c1)
requests.append(r1.split(b'\r\n', 1)[0].decode('latin1'))
c1.sendall(b'HTTP/1.1 200 OK\r\nContent-Length: 4\r\nConnection: keep-alive\r\n\r\nka-1')

# 2nd request on reused c1: read request and immediately close WITHOUT sending response bytes.
r2 = read_http_request(c1)
if r2:
    requests.append(r2.split(b'\r\n', 1)[0].decode('latin1'))
c1.close()

# If libcurl opens a second connection to retry, verify zero HTTP request bytes are sent on it.
srv.settimeout(0.5)
try:
    c2, _ = srv.accept()
    c2.settimeout(0.5)
    try:
        extra = c2.recv(4096)
        second_conn_bytes = len(extra)
    except TimeoutError:
        pass
    c2.close()
except TimeoutError:
    pass

srv.close()
with open(stats_path, 'w') as fh:
    json.dump({'requests': requests, 'second_conn_bytes': second_conn_bytes}, fh)
PY;
    $proc = new Process(['python3', '-c', $script, $statsFile]);
    $proc->setTimeout(10);
    $proc->start();
    try {
        expect($proc->waitUntil(static fn ($type, $out): bool => trim($out) !== ''))->toBeTrue();
        $port = (int) trim($proc->getOutput());

        $transport = new PhysicalHttpTransport($this->transactions->scope, $this->sealer);
        $pool = (new ReflectionProperty($transport, 'connections'))->getValue($transport);

        $first = $transport->sendOnce($this->physicalCapability($this->physicalPrepared('/first', originPort: $port)));
        expect($first->wasDelivered())->toBeTrue()
            ->and($first->response?->body->bytes())->toBe('ka-1')
            ->and($pool->count())->toBe(1);

        $second = $transport->sendOnce($this->physicalCapability($this->physicalPrepared('/second', originPort: $port)));
        expect($second->wasDelivered())->toBeFalse()
            ->and($second->failure)->toBe(TransportFailure::Connect)
            ->and($pool->count())->toBe(0);

        $proc->wait();
        $stats = json_decode((string) file_get_contents($statsFile), true, flags: JSON_THROW_ON_ERROR);
        expect($stats['requests'])->toBe(['POST /first HTTP/1.1', 'POST /second HTTP/1.1'])
            ->and($stats['second_conn_bytes'])->toBe(0);
    } finally {
        if ($proc->isRunning()) {
            $proc->stop(0.2, 9);
        }
        @unlink($statsFile);
    }
});

it('разделяет keep-alive сокеты при смене или удалении Authorization заголовка', function (): void {
    $statsFile = sys_get_temp_dir().'/proxyma-auth-pool-'.bin2hex(random_bytes(6)).'.json';
    $script = <<<'PY'
import json, socket, sys
stats_path = sys.argv[1]
srv = socket.socket()
srv.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
srv.bind(('127.0.0.1', 0))
srv.listen(8)
srv.settimeout(5)
print(srv.getsockname()[1], flush=True)
connections = 0
requests = 0
while requests < 3:
    try:
        conn, _ = srv.accept()
    except TimeoutError:
        break
    connections += 1
    conn.settimeout(1)
    while requests < 3:
        buf = b''
        try:
            while b'\r\n\r\n' not in buf:
                chunk = conn.recv(4096)
                if not chunk:
                    break
                buf += chunk
        except TimeoutError:
            break
        if not buf:
            break
        headers_part, _, rest = buf.partition(b'\r\n\r\n')
        cl = 0
        for h in headers_part.decode('latin1').split('\r\n')[1:]:
            if h.lower().startswith('content-length:'):
                cl = int(h.split(':', 1)[1].strip())
        while len(rest) < cl:
            chunk = conn.recv(cl - len(rest))
            if not chunk:
                break
            rest += chunk
        requests += 1
        conn.sendall(b'HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: keep-alive\r\n\r\nok')
    conn.close()
srv.close()
with open(stats_path, 'w') as fh:
    json.dump({'connections': connections, 'requests': requests}, fh)
PY;
    $proc = new Process(['python3', '-c', $script, $statsFile]);
    $proc->setTimeout(10);
    $proc->start();
    try {
        expect($proc->waitUntil(static fn ($type, $out): bool => trim($out) !== ''))->toBeTrue();
        $port = (int) trim($proc->getOutput());

        $transport = new PhysicalHttpTransport($this->transactions->scope, $this->sealer);
        $r1 = $transport->sendOnce($this->physicalCapability($this->physicalPrepared(
            '/auth-a',
            originPort: $port,
            headers: new PreparedHeaders(['Authorization' => 'Bearer secret-a']),
        )));
        $r2 = $transport->sendOnce($this->physicalCapability($this->physicalPrepared(
            '/auth-b',
            originPort: $port,
            headers: new PreparedHeaders(['Authorization' => 'Bearer secret-b']),
        )));
        $r3 = $transport->sendOnce($this->physicalCapability($this->physicalPrepared(
            '/anon',
            originPort: $port,
            headers: new PreparedHeaders([]),
        )));
        expect($r1->wasDelivered())->toBeTrue()
            ->and($r2->wasDelivered())->toBeTrue()
            ->and($r3->wasDelivered())->toBeTrue();

        $proc->wait();
        $stats = json_decode((string) file_get_contents($statsFile), true, flags: JSON_THROW_ON_ERROR);
        expect($stats['requests'])->toBe(3)
            ->and($stats['connections'])->toBe(3);
    } finally {
        if ($proc->isRunning()) {
            $proc->stop(0.2, 9);
        }
        @unlink($statsFile);
    }
});
