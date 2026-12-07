<?php

declare(strict_types=1);

use Proxyma\Application\Execution\ResponseDecoder;
use Proxyma\Domain\Execution\BinaryBodyArtifact;
use Proxyma\Domain\Execution\ContentHash;
use Proxyma\Domain\Execution\DecodedTextBody;
use Proxyma\Domain\Execution\ResponseBody;
use Proxyma\Domain\Execution\ResponseProfile;
use Proxyma\Infrastructure\Http\ResponseReader;

require_once __DIR__.'/../Support/ResponseFixtures.php';

it('ограничивает wire и распакованное тело независимо', function (): void {
    $reader = new ResponseReader(new ResponseProfile('raw', 5, 100, 100), responseScope());
    expect(fn () => $reader->write('123456'))->toThrow(LengthException::class);
    $reader->close();
    $reader = new ResponseReader(new ResponseProfile('raw', 100, 10, 100), responseScope(), 'gzip');
    expect(fn () => $reader->write(gzencode(str_repeat('x', 100))))->toThrow(LengthException::class);
    $reader->close();
    $reader = new ResponseReader(new ResponseProfile, responseScope(), 'gzip');
    $reader->write(substr(gzencode('text'), 0, -2));
    expect(fn (): ResponseBody => $reader->finish())->toThrow(LogicException::class);
    $reader->close();
    expect(fn (): ResponseReader => new ResponseReader(new ResponseProfile, responseScope(), 'br'))->toThrow(LogicException::class);
});

it('собирает разбитый gzip и учитывает каждый предел', function (): void {
    $wire = gzencode('Привет');
    $reader = new ResponseReader(new ResponseProfile, responseScope(), 'gzip');
    foreach (str_split($wire, 3) as $chunk) {
        $reader->write($chunk);
    }
    expect($reader->finish()->bytes())->toBe('Привет')
        ->and($reader->wireBytes())->toBe(strlen($wire))
        ->and($reader->decodedBytes())->toBe(strlen('Привет'));
    $reader->close();
});

it('binary artifact содержит распакованные bytes и hash без смешения с wire accounting', function (): void {
    $content = "%PDF-1.4\n".str_repeat('local fixture', 128);
    $wire = gzencode($content);
    $reader = new ResponseReader(new ResponseProfile('binary', 65536, 65536, 65536), responseScope(), 'gzip');
    foreach (str_split($wire, 3) as $chunk) {
        $reader->write($chunk);
    }
    $artifact = $reader->finish();
    expect($reader->wireBytes())->toBe(strlen($wire))
        ->and($reader->decodedBytes())->toBe(strlen($content))
        ->and($artifact->contentHash()->hex)->toBe(hash('sha256', $content));
    $artifact->accept(function ($stream, $length) use ($content): void {
        expect($length)->toBe(strlen($content))->and(stream_get_contents($stream))->toBe($content);
    });
});

it('binary ceiling допускает конечный Agelto download profile без расширения text buffering', function (): void {
    expect((new ResponseProfile('binary', 268435456, 268435456, 268435456))->maxEntityBytes)->toBe(268435456)
        ->and(fn (): ResponseProfile => new ResponseProfile('binary', 268435457, 268435456, 268435456))->toThrow(InvalidArgumentException::class)
        ->and(fn (): ResponseProfile => new ResponseProfile('raw', 67108865, 67108865, 67108865))->toThrow(InvalidArgumentException::class);
});

it('декодирует BOM, header, HTML meta и CSV default без подмены bytes', function (): void {
    $decoder = new ResponseDecoder;
    $profile = new ResponseProfile('text', charsetDefault: 'Windows-1251');
    $text = 'Привет';
    expect($decoder->decode("\xEF\xBB\xBF".$text, 'text/plain; charset=Windows-1251', $profile)->text)->toBe($text)
        ->and($decoder->decode(mb_convert_encoding($text, 'Windows-1251'), 'text/csv', $profile)->text)->toBe($text);
    $html = '<meta charset="Windows-1251">'.$text;
    expect($decoder->decode(mb_convert_encoding($html, 'Windows-1251'), 'text/html', $profile)->text)->toBe($html)
        ->and(fn (): DecodedTextBody => $decoder->decode("\xff", 'text/plain; charset=UTF-8', $profile))->toThrow(LogicException::class)
        ->and(fn (): DecodedTextBody => $decoder->decode('YWJj', 'text/plain; charset=BASE64', $profile))->toThrow(LogicException::class)
        ->and(fn (): DecodedTextBody => $decoder->decode(str_repeat("\xcf", 6), null, new ResponseProfile('text', maxTextBytes: 10, charsetDefault: 'Windows-1251')))->toThrow(LengthException::class);
});

it('нормализует x-gzip и составные identity заголовки, отклоняя цепочки и неподдерживаемые кодировки', function (): void {
    $payload = 'Привет x-gzip';
    $wire = gzencode($payload);
    foreach (['x-gzip', ' X-GZIP ', 'identity, x-gzip', 'gzip, identity'] as $encoding) {
        $reader = new ResponseReader(new ResponseProfile, responseScope(), $encoding);
        $reader->write($wire);
        expect($reader->finish()->bytes())->toBe($payload)
            ->and($reader->wireBytes())->toBe(strlen($wire))
            ->and($reader->decodedBytes())->toBe(strlen($payload));
        $reader->close();
    }

    $plain = new ResponseReader(new ResponseProfile, responseScope(), 'identity, IDENTITY');
    $plain->write('plain');
    expect($plain->finish()->bytes())->toBe('plain');
    $plain->close();

    foreach (['br', 'zstd', 'gzip, br', 'gzip, gzip', 'deflate, gzip'] as $unsupported) {
        expect(fn (): ResponseReader => new ResponseReader(new ResponseProfile, responseScope(), $unsupported))
            ->toThrow(LogicException::class, 'Unsupported content encoding');
    }
});

it('пишет несжатый поток без нарезки с pre-check wireBytes и лениво создаёт tempDir только для binary', function (): void {
    $baseDir = sys_get_temp_dir().'/proxyma-reader-test-'.bin2hex(random_bytes(6));
    $textDir = $baseDir.'/text-unused';
    $rawDir = $baseDir.'/raw-unused';
    $binaryDir = $baseDir.'/binary-used';
    $oversizedDir = $baseDir.'/oversized-unused';

    try {
        // 1. text и raw профили никогда не создают tempDir и не открывают tmpfile().
        foreach (['text' => $textDir, 'raw' => $rawDir] as $kind => $dir) {
            $reader = new ResponseReader(new ResponseProfile($kind, 65_536, 65_536, 65_536), responseScope(), '', $dir);
            $chunk = str_repeat('abcdefgh', 1024); // 8 KiB single chunk (> 512 bytes)
            $reader->write($chunk);
            $streamProp = new ReflectionProperty($reader, 'stream');
            expect($streamProp->getValue($reader))->toBeNull()
                ->and(is_dir($dir))->toBeFalse()
                ->and($reader->finish()->bytes())->toBe($chunk)
                ->and(is_dir($dir))->toBeFalse();
            $reader->close();
        }

        // 2. Pre-check wireBytes отклоняет слишком большой несжатый чанк ДО создания файла и записи.
        $oversized = new ResponseReader(new ResponseProfile('binary', 1024, 65_536, 65_536), responseScope(), '', $oversizedDir);
        expect(fn () => $oversized->write(str_repeat('Z', 2048)))->toThrow(LengthException::class, 'Wire byte limit');
        expect(is_dir($oversizedDir))->toBeFalse()
            ->and((new ReflectionProperty($oversized, 'stream'))->getValue($oversized))->toBeNull();
        $oversized->close();

        // 3. Binary профиль лениво создаёт temp file внутри $tempDir и не оставляет файлов после accept/close.
        $binary = new ResponseReader(new ResponseProfile('binary', 65_536, 65_536, 65_536), responseScope(), '', $binaryDir);
        expect(is_dir($binaryDir))->toBeFalse();
        $payload = random_bytes(16_384);
        $binary->write($payload);
        expect(is_dir($binaryDir))->toBeTrue();
        $artifact = $binary->finish();
        $binary->close();

        $capturedUri = null;
        $received = $artifact->accept(function ($stream, int $length) use (&$capturedUri): string {
            $capturedUri = stream_get_meta_data($stream)['uri'] ?? null;

            return (string) stream_get_contents($stream);
        });
        expect($received)->toBe($payload)
            ->and($capturedUri)->toStartWith($binaryDir.'/pxm-proc-')
            ->and($capturedUri)->toContain('/pxm-resp-')
            ->and(array_values(array_diff(scandir($binaryDir) ?: [], ['.', '..'])))->toBe([]);

        // 4. Ошибка сжатого binary потока освобождает fd и не оставляет мусор в $tempDir.
        $broken = new ResponseReader(new ResponseProfile('binary', 65_536, 65_536, 65_536), responseScope(), 'gzip', $binaryDir);
        $broken->write(substr(gzencode(str_repeat('b', 4096)), 0, -4));
        $stream = (new ReflectionProperty($broken, 'stream'))->getValue($broken);
        expect(is_resource($stream))->toBeTrue();
        expect(fn (): ResponseBody => $broken->finish())->toThrow(LogicException::class, 'Truncated compressed response');
        $broken->close();
        expect(is_resource($stream))->toBeFalse()
            ->and(array_values(array_diff(scandir($binaryDir) ?: [], ['.', '..'])))->toBe([]);

        expect(fn (): ResponseReader => new ResponseReader(new ResponseProfile('binary'), responseScope(), '', ''))
            ->toThrow(LogicException::class, 'sink directory');
    } finally {
        foreach ([$binaryDir, $textDir, $rawDir, $oversizedDir, $baseDir] as $dir) {
            if (is_dir($dir)) {
                foreach (glob($dir.'/*') ?: [] as $file) {
                    @unlink($file);
                }
                @rmdir($dir);
            }
        }
    }
});

it('передаёт владение fallback temp файлом в BinaryBodyArtifact и удаляет его после close и destruct', function (): void {
    $dir = sys_get_temp_dir().'/proxyma-fallback-cleanup-'.bin2hex(random_bytes(6));
    mkdir($dir, 0700, true);

    try {
        // 1. ResponseReader with unlink failure transfers fallback path to BinaryBodyArtifact; close() unlinks after fclose().
        $reader = new ResponseReader(
            new ResponseProfile('binary', 65_536, 65_536, 65_536),
            responseScope(),
            '',
            $dir,
            unlinker: static fn (string $path): bool => false,
        );
        $reader->write('binary-payload');
        $artifact = $reader->finish();
        $reader->close();

        $entries = array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
        expect($entries)->toHaveCount(1)
            ->and($entries[0])->toStartWith('pxm-proc-');
        $subDir = $dir.'/'.$entries[0];
        $files = array_values(array_diff(scandir($subDir) ?: [], ['.', '..']));
        expect($files)->toHaveCount(1);
        $fallbackFile = $subDir.'/'.$files[0];
        expect(is_file($fallbackFile))->toBeTrue();

        $artifact->close();
        expect(is_file($fallbackFile))->toBeFalse()
            ->and(is_dir($subDir))->toBeFalse()
            ->and(array_values(array_diff(scandir($dir) ?: [], ['.', '..'])))->toBe([]);

        // 2. __destruct() on BinaryBodyArtifact also unlinks cleanupPath after closing the stream.
        $manualPath = $dir.'/manual-fallback.bin';
        file_put_contents($manualPath, 'destruct-test');
        $stream = fopen($manualPath, 'r+b');
        expect($stream)->not->toBeFalse();
        $destructArtifact = new BinaryBodyArtifact($stream, 13, ContentHash::of('destruct-test'), responseScope(), $manualPath);
        unset($destructArtifact);
        gc_collect_cycles();
        expect(is_file($manualPath))->toBeFalse();
    } finally {
        foreach (glob($dir.'/pxm-proc-*/*') ?: [] as $file) {
            @unlink($file);
        }
        foreach (glob($dir.'/pxm-proc-*') ?: [] as $sub) {
            @rmdir($sub);
        }
        foreach (glob($dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }
});

it('создаёт приватный 0700 каталог и 0600 временный файл независимо от umask и отклоняет сбой chmod до записи', function (): void {
    $dir = sys_get_temp_dir().'/proxyma-perms-test-'.bin2hex(random_bytes(6));
    mkdir($dir, 0755, true);
    $previousUmask = umask(0000);

    try {
        // 1. Even under umask(0000), private subdir is 0700 and temp file is 0600.
        $reader = new ResponseReader(
            new ResponseProfile('binary', 65_536, 65_536, 65_536),
            responseScope(),
            '',
            $dir,
            unlinker: static fn (string $path): bool => false,
        );
        $reader->write('secret-binary');
        $artifact = $reader->finish();
        $entries = array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
        $subDir = $dir.'/'.$entries[0];
        $files = array_values(array_diff(scandir($subDir) ?: [], ['.', '..']));
        $filePath = $subDir.'/'.$files[0];

        clearstatcache(true, $subDir);
        clearstatcache(true, $filePath);
        expect(fileperms($subDir) & 0777)->toBe(0700)
            ->and(fileperms($filePath) & 0777)->toBe(0600);
        $artifact->close();
        $reader->close();

        // 2. Failure to establish 0700 on subdir aborts before creating or writing any response file.
        $failDirMode = new ResponseReader(
            new ResponseProfile('binary', 65_536, 65_536, 65_536),
            responseScope(),
            '',
            $dir,
            chmodder: static fn (string $path, int $mode): bool => $mode === 0700 ? false : @chmod($path, $mode),
        );
        expect(fn () => $failDirMode->write('must-not-write'))->toThrow(LogicException::class, 'private response sink directory');
        $failDirMode->close();
        expect(array_values(array_diff(scandir($dir) ?: [], ['.', '..'])))->toBe([]);

        // 3. Failure to establish 0600 on temp file aborts before writing any response bytes and cleans up.
        $failFileMode = new ResponseReader(
            new ResponseProfile('binary', 65_536, 65_536, 65_536),
            responseScope(),
            '',
            $dir,
            chmodder: static fn (string $path, int $mode): bool => $mode === 0600 ? false : @chmod($path, $mode),
        );
        expect(fn () => $failFileMode->write('must-not-write'))->toThrow(LogicException::class, 'response sink permissions');
        $failFileMode->close();
        expect(array_values(array_diff(scandir($dir) ?: [], ['.', '..'])))->toBe([]);

        // 4. fstat() on the open file descriptor catches a TOCTOU swap where the pathname looks 0600 but the open fd is not.
        $toctouSwap = new ResponseReader(
            new ResponseProfile('binary', 65_536, 65_536, 65_536),
            responseScope(),
            '',
            $dir,
            chmodder: static function (string $path, int $mode): bool {
                if ($mode === 0600) {
                    @unlink($path);
                    file_put_contents($path, '');
                }

                return @chmod($path, $mode);
            },
        );
        expect(fn () => $toctouSwap->write('must-not-write'))->toThrow(LogicException::class, 'file descriptor');
        $toctouSwap->close();
        expect(array_values(array_diff(scandir($dir) ?: [], ['.', '..'])))->toBe([]);
    } finally {
        umask($previousUmask);
        foreach (glob($dir.'/pxm-proc-*/*') ?: [] as $file) {
            @unlink($file);
        }
        foreach (glob($dir.'/pxm-proc-*') ?: [] as $sub) {
            @rmdir($sub);
        }
        foreach (glob($dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }
});

it('отклоняет небезопасный tempDir без sticky bit, принимает sticky tempDir и очищает fallback path после chdir()', function (): void {
    $root = sys_get_temp_dir().'/proxyma-safe-base-'.bin2hex(random_bytes(6));
    $unsafeDir = $root.'/unsafe-0777';
    $stickyDir = $root.'/sticky-1777';
    $relName = 'rel-fallback-'.bin2hex(random_bytes(4));
    $absRelDir = $root.'/'.$relName;
    mkdir($unsafeDir, 0777, true);
    mkdir($stickyDir, 0777, true);
    mkdir($absRelDir, 0700, true);
    chmod($unsafeDir, 0777);
    chmod($stickyDir, 01777);
    $originalCwd = getcwd() ?: sys_get_temp_dir();

    try {
        // 1. World/group-writable tempDir without sticky bit is rejected before creating pxm-proc-*.
        $unsafeReader = new ResponseReader(new ResponseProfile('binary', 65_536, 65_536, 65_536), responseScope(), '', $unsafeDir);
        expect(fn () => $unsafeReader->write('must-not-write'))->toThrow(LogicException::class, 'permissions are unsafe');
        $unsafeReader->close();
        expect(array_values(array_diff(scandir($unsafeDir) ?: [], ['.', '..'])))->toBe([]);

        // 2. Shared writable tempDir WITH sticky bit (01777) is accepted.
        $stickyReader = new ResponseReader(new ResponseProfile('binary', 65_536, 65_536, 65_536), responseScope(), '', $stickyDir);
        $stickyReader->write('sticky-ok');
        $stickyArtifact = $stickyReader->finish();
        $stickyReader->close();
        expect($stickyArtifact->accept(static fn ($stream): string => (string) stream_get_contents($stream)))->toBe('sticky-ok')
            ->and(array_values(array_diff(scandir($stickyDir) ?: [], ['.', '..'])))->toBe([]);

        // 3. Relative tempDir is resolved via realpath() so fallback cleanup still works after chdir().
        chdir($root);
        $relReader = new ResponseReader(
            new ResponseProfile('binary', 65_536, 65_536, 65_536),
            responseScope(),
            '',
            $relName,
            unlinker: static fn (string $path): bool => false,
        );
        $relReader->write('chdir-fallback');
        $relArtifact = $relReader->finish();
        $relReader->close();

        $subDirs = array_values(array_diff(scandir($absRelDir) ?: [], ['.', '..']));
        expect($subDirs)->toHaveCount(1);

        chdir(sys_get_temp_dir());
        $relArtifact->close();
        expect(array_values(array_diff(scandir($absRelDir) ?: [], ['.', '..'])))->toBe([]);
    } finally {
        chdir($originalCwd);
        foreach ([$unsafeDir, $stickyDir, $absRelDir, $root] as $d) {
            if (is_dir($d)) {
                foreach (glob($d.'/pxm-proc-*/*') ?: [] as $f) {
                    @unlink($f);
                }
                foreach (glob($d.'/pxm-proc-*') ?: [] as $sub) {
                    @rmdir($sub);
                }
                foreach (glob($d.'/*') ?: [] as $f) {
                    @unlink($f);
                }
                @rmdir($d);
            }
        }
    }
});
