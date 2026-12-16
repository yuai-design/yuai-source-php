<?php

declare(strict_types=1);

namespace Yuai;

use FFI;
use RuntimeException;

final class Source
{
    /** @var array<string, callable(array<string, mixed>): mixed> */
    public array $queries = [];
    /** @var array<string, callable(array<string, mixed>): mixed> */
    public array $streams = [];
    /** @var array<string, callable(array<string, mixed>): mixed> */
    public array $commands = [];

    public function query(string $name, callable $fn): self
    {
        $this->queries[$name] = $fn;
        return $this;
    }

    public function stream(string $name, callable $fn): self
    {
        $this->streams[$name] = $fn;
        return $this;
    }

    public function command(string $name, callable $fn): self
    {
        $this->commands[$name] = $fn;
        return $this;
    }
}

final class Yuai
{
    private static ?FFI $ffi = null;

    public static function ffi(): FFI
    {
        if (self::$ffi !== null) {
            return self::$ffi;
        }
        $lib = self::findLibrary();
        $cdef = <<<'CDEF'
typedef struct YuaiVmHandle YuaiVmHandle;
uint8_t* yuai_compile(const uint8_t* src_ptr, size_t src_len, size_t* out_len);
YuaiVmHandle* yuai_vm_init_with_target(const uint8_t* bundle_ptr, size_t bundle_len, const char* route_json, const char* target_json, char** out_batch_json);
YuaiVmHandle* yuai_vm_restore(const uint8_t* bundle_ptr, size_t bundle_len, const uint8_t* snap_ptr, size_t snap_len);
char* yuai_vm_dispatch(YuaiVmHandle* vm, const char* input_json);
char* yuai_vm_set_target(YuaiVmHandle* vm, const char* target_json);
char* yuai_vm_tree_json(const YuaiVmHandle* vm);
uint8_t* yuai_vm_snapshot(const YuaiVmHandle* vm, size_t* out_len);
void yuai_vm_free(YuaiVmHandle* vm);
uint8_t* yuai_snapshot_sign(const uint8_t* snap_ptr, size_t snap_len, const uint8_t* secret_ptr, size_t secret_len, size_t* out_len);
uint8_t* yuai_snapshot_verify(const uint8_t* signed_ptr, size_t signed_len, const uint8_t* secret_ptr, size_t secret_len, size_t* out_len);
void yuai_string_free(char* ptr);
void yuai_bytes_free(uint8_t* ptr, size_t len);
CDEF;
        self::$ffi = FFI::cdef($cdef, $lib);
        return self::$ffi;
    }

    private static function findLibrary(): string
    {
        $env = getenv('YUAI_LIB_PATH');
        if ($env !== false && $env !== '') {
            return $env;
        }
        $ext = PHP_OS_FAMILY === 'Darwin' ? 'dylib' : 'so';
        $candidates = [
            dirname(__DIR__, 2) . "/yuai/target/release/libyuai.$ext",
            dirname(__DIR__, 2) . "/yuai/target/debug/libyuai.$ext",
            "libyuai.$ext",
        ];
        foreach ($candidates as $c) {
            if (!str_contains($c, '/') || file_exists($c)) {
                return $c;
            }
        }
        return "libyuai.$ext";
    }

    /** @return array<string, mixed> */
    public static function defaultWebTarget(): array
    {
        return [
            'port' => 'web',
            'form' => 'desktop',
            'scheme' => 'light',
            'width' => 1280,
            'capabilities' => ['hover', 'pointer', 'rich_layout'],
        ];
    }

    public static function toByteBuf(string $bytes): FFI\CData
    {
        $len = strlen($bytes);
        $buf = self::ffi()->new("uint8_t[$len]");
        FFI::memcpy($buf, $bytes, $len);
        return $buf;
    }

    public static function compile(string $source): string
    {
        if ($source === '') {
            throw new RuntimeException('empty source');
        }
        $ffi = self::ffi();
        $buf = self::toByteBuf($source);
        $outLen = $ffi->new('size_t');
        $ptr = $ffi->yuai_compile($buf, strlen($source), FFI::addr($outLen));
        if (FFI::isNull($ptr)) {
            throw new RuntimeException('failed to compile yuai source');
        }
        $res = FFI::string($ptr, (int) $outLen->cdata);
        $ffi->yuai_bytes_free($ptr, (int) $outLen->cdata);
        return $res;
    }

    public static function signSnapshot(string $snapshot, string $secret): string
    {
        if ($snapshot === '' || $secret === '') {
            throw new RuntimeException('snapshot and secret must be non-empty');
        }
        $ffi = self::ffi();
        $sBuf = self::toByteBuf($snapshot);
        $kBuf = self::toByteBuf($secret);
        $outLen = $ffi->new('size_t');
        $ptr = $ffi->yuai_snapshot_sign($sBuf, strlen($snapshot), $kBuf, strlen($secret), FFI::addr($outLen));
        if (FFI::isNull($ptr)) {
            throw new RuntimeException('failed to sign snapshot');
        }
        $res = FFI::string($ptr, (int) $outLen->cdata);
        $ffi->yuai_bytes_free($ptr, (int) $outLen->cdata);
        return $res;
    }

    public static function verifySnapshot(string $signed, string $secret): string
    {
        if ($signed === '' || $secret === '') {
            throw new RuntimeException('signed snapshot and secret must be non-empty');
        }
        $ffi = self::ffi();
        $sBuf = self::toByteBuf($signed);
        $kBuf = self::toByteBuf($secret);
        $outLen = $ffi->new('size_t');
        $ptr = $ffi->yuai_snapshot_verify($sBuf, strlen($signed), $kBuf, strlen($secret), FFI::addr($outLen));
        if (FFI::isNull($ptr)) {
            throw new RuntimeException('invalid or forged snapshot signature');
        }
        $res = FFI::string($ptr, (int) $outLen->cdata);
        $ffi->yuai_bytes_free($ptr, (int) $outLen->cdata);
        return $res;
    }
}

final class Host
{
    private ?FFI\CData $vm = null;
    /** @var array<string, Source> */
    private array $sources;

    /**
     * @param array<string, Source> $sources
     * @param array<string, mixed>|null $route
     * @param array<string, mixed>|null $target
     */
    public function __construct(
        string $bundle,
        array $sources = [],
        ?array $route = null,
        ?array $target = null
    ) {
        if ($bundle === '') {
            throw new RuntimeException('empty bundle');
        }
        $this->sources = $sources;
        $ffi = Yuai::ffi();
        $bBuf = Yuai::toByteBuf($bundle);
        $routeJson = json_encode($route ?? ['path' => '/', 'params' => (object) []], JSON_THROW_ON_ERROR);
        $targetJson = json_encode($target ?? Yuai::defaultWebTarget(), JSON_THROW_ON_ERROR);
        $outBatch = $ffi->new('char*');

        $handle = $ffi->yuai_vm_init_with_target($bBuf, strlen($bundle), $routeJson, $targetJson, FFI::addr($outBatch));
        if (FFI::isNull($handle)) {
            throw new RuntimeException('failed to initialize Yuai VM');
        }
        $this->vm = $handle;
        if (!FFI::isNull($outBatch)) {
            $batchJson = FFI::string($outBatch);
            $ffi->yuai_string_free($outBatch);
            $this->resolveBatch($batchJson);
        }
    }

    public function __destruct()
    {
        $this->close();
    }

    public function close(): void
    {
        if ($this->vm !== null && !FFI::isNull($this->vm)) {
            Yuai::ffi()->yuai_vm_free($this->vm);
            $this->vm = null;
        }
    }

    public function sendUserEvent(int $nodeId, string $event, mixed $payload = null): void
    {
        $this->dispatchMap([
            'type' => 'user_event',
            'node_id' => $nodeId,
            'event' => $event,
            'payload' => $payload,
        ]);
    }

    /** @param array<string, mixed> $target */
    public function setTarget(array $target): void
    {
        if ($this->vm === null) {
            throw new RuntimeException('host closed');
        }
        $ffi = Yuai::ffi();
        $out = $ffi->yuai_vm_set_target($this->vm, json_encode($target, JSON_THROW_ON_ERROR));
        if (!FFI::isNull($out)) {
            $batch = FFI::string($out);
            $ffi->yuai_string_free($out);
            $this->resolveBatch($batch);
        }
    }

    /** @return array<string, mixed> */
    public function treeSnapshot(): array
    {
        if ($this->vm === null) {
            throw new RuntimeException('host closed');
        }
        $ffi = Yuai::ffi();
        $ptr = $ffi->yuai_vm_tree_json($this->vm);
        if (FFI::isNull($ptr)) {
            throw new RuntimeException('failed to read tree_json');
        }
        $raw = FFI::string($ptr);
        $ffi->yuai_string_free($ptr);
        /** @var array<string, mixed> */
        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }

    public function snapshot(): string
    {
        if ($this->vm === null) {
            throw new RuntimeException('host closed');
        }
        $ffi = Yuai::ffi();
        $outLen = $ffi->new('size_t');
        $ptr = $ffi->yuai_vm_snapshot($this->vm, FFI::addr($outLen));
        if (FFI::isNull($ptr)) {
            throw new RuntimeException('failed to create snapshot');
        }
        $res = FFI::string($ptr, (int) $outLen->cdata);
        $ffi->yuai_bytes_free($ptr, (int) $outLen->cdata);
        return $res;
    }

    /** @return array<string, mixed> */
    public function handoff(
        string $secret,
        string $bundleUrl,
        string $bridgeUrl,
        string $mode = 'hydrate'
    ): array {
        $snap = $this->snapshot();
        $signed = Yuai::signSnapshot($snap, $secret);
        return [
            'version' => 1,
            'bundle_url' => $bundleUrl,
            'snapshot' => base64_encode($signed),
            'bridge_url' => $bridgeUrl,
            'mode' => $mode !== '' ? $mode : 'hydrate',
        ];
    }

    /**
     * @param array<mixed> $requestsOrEnvelope
     * @return array{responses: array<int, array<string, mixed>>}
     */
    public function handleBridgeBatch(array $requestsOrEnvelope): array
    {
        $requests = array_key_exists('requests', $requestsOrEnvelope) && is_array($requestsOrEnvelope['requests'])
            ? $requestsOrEnvelope['requests']
            : $requestsOrEnvelope;

        $responses = [];
        foreach ($requests as $req) {
            if (!is_array($req)) {
                continue;
            }
            $op = (string) ($req['op'] ?? '');
            if ($op === 'subscribe' || $op === 'refresh') {
                $sourceName = (string) ($req['source'] ?? '');
                $queryName = (string) ($req['query'] ?? '');
                $demandId = (string) ($req['demand_id'] ?? '');
                $kind = (string) ($req['kind'] ?? '');
                $args = is_array($req['args'] ?? null) ? $req['args'] : [];
                $src = $this->sources[$sourceName] ?? null;
                $fn = null;
                if ($src !== null) {
                    $fn = $kind === 'stream'
                        ? ($src->streams[$queryName] ?? $src->queries[$queryName] ?? null)
                        : ($src->queries[$queryName] ?? $src->streams[$queryName] ?? null);
                }
                if ($fn !== null) {
                    try {
                        $val = $fn($args);
                        $ok = true;
                    } catch (\Throwable $e) {
                        $val = $e->getMessage();
                        $ok = false;
                    }
                } else {
                    $val = "Unbound query {$sourceName}.{$queryName}";
                    $ok = false;
                }
                $responses[] = [
                    'type' => 'data_result',
                    'demand_id' => $demandId,
                    'ok' => $ok,
                    'value' => $val,
                ];
            } elseif ($op === 'command') {
                $sourceName = (string) ($req['source'] ?? '');
                $commandName = (string) ($req['command'] ?? '');
                $commandId = (int) ($req['command_id'] ?? 0);
                $args = is_array($req['args'] ?? null) ? $req['args'] : [];
                $src = $this->sources[$sourceName] ?? null;
                $fn = $src?->commands[$commandName] ?? null;
                if ($fn !== null) {
                    try {
                        $val = $fn($args);
                        $ok = true;
                    } catch (\Throwable $e) {
                        $val = $e->getMessage();
                        $ok = false;
                    }
                } else {
                    $val = "Unbound command {$sourceName}.{$commandName}";
                    $ok = false;
                }
                $responses[] = [
                    'type' => 'command_result',
                    'command_id' => $commandId,
                    'ok' => $ok,
                    'value' => $val,
                ];
            }
        }

        return ['responses' => $responses];
    }

    private function dispatchRaw(string $json): string
    {
        $ffi = Yuai::ffi();
        $ptr = $ffi->yuai_vm_dispatch($this->vm, $json);
        if (FFI::isNull($ptr)) {
            return '';
        }
        $res = FFI::string($ptr);
        $ffi->yuai_string_free($ptr);
        return $res;
    }

    /** @param array<string, mixed> $map */
    private function dispatchMap(array $map): void
    {
        if ($this->vm === null) {
            throw new RuntimeException('host closed');
        }
        $batch = $this->dispatchRaw(json_encode($map, JSON_THROW_ON_ERROR));
        if ($batch !== '') {
            $this->resolveBatch($batch);
        }
    }

    private function resolveBatch(string $initialJson): void
    {
        $current = $initialJson;
        for ($round = 0; $round < 8; $round++) {
            $batch = json_decode($current, true);
            if (!is_array($batch)) {
                break;
            }
            $next = '';

            foreach ($batch['commands'] ?? [] as $cmd) {
                $src = $this->sources[$cmd['source']] ?? null;
                $fn = $src?->commands[$cmd['command']] ?? null;
                if ($fn !== null) {
                    try {
                        $val = $fn($cmd['args'] ?? []);
                        $ok = true;
                    } catch (\Throwable $e) {
                        $val = $e->getMessage();
                        $ok = false;
                    }
                } else {
                    $val = "Unbound command {$cmd['source']}.{$cmd['command']}";
                    $ok = false;
                }
                $next = $this->dispatchRaw(json_encode([
                    'type' => 'command_result',
                    'command_id' => $cmd['command_id'],
                    'ok' => $ok,
                    'value' => $val,
                ], JSON_THROW_ON_ERROR));
            }

            foreach ($batch['demands'] ?? [] as $d) {
                if (!in_array($d['op'] ?? '', ['subscribe', 'refresh'], true)) {
                    continue;
                }
                $src = $this->sources[$d['source']] ?? null;
                if ($src === null) {
                    continue;
                }
                $fn = ($d['kind'] ?? '') === 'stream'
                    ? ($src->streams[$d['query']] ?? $src->queries[$d['query']] ?? null)
                    : ($src->queries[$d['query']] ?? null);
                if ($fn === null) {
                    continue;
                }
                try {
                    $val = $fn($d['args'] ?? []);
                    $ok = true;
                } catch (\Throwable $e) {
                    $val = $e->getMessage();
                    $ok = false;
                }
                $next = $this->dispatchRaw(json_encode([
                    'type' => 'data_result',
                    'demand_id' => $d['demand_id'],
                    'ok' => $ok,
                    'value' => $val,
                ], JSON_THROW_ON_ERROR));
            }

            if ($next === '') {
                break;
            }
            $current = $next;
        }
    }
}
