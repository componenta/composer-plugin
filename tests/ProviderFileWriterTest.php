<?php

declare(strict_types=1);

use Componenta\ComposerPlugin\ProviderFileWriter;
use PHPUnit\Framework\Assert;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir() . '/componenta-writer-' . bin2hex(random_bytes(8));
    mkdir($this->directory, 0700);
});

afterEach(function (): void {
    foreach (scandir($this->directory) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $this->directory . DIRECTORY_SEPARATOR . $entry;
        if (is_dir($path) && !is_link($path)) {
            rmdir($path);
        } else {
            unlink($path);
        }
    }
    rmdir($this->directory);
});

it('preserves existing permission bits when replacing a provider file', function (): void {
    if (PHP_OS_FAMILY === 'Windows') {
        Assert::markTestSkipped('POSIX permission bits');
    }

    $file = $this->directory . '/providers.php';
    file_put_contents($file, '<?php return [];');
    chmod($file, 0640);

    expect((new ProviderFileWriter())->write($file, ['Example\\Provider']))->toBeTrue();
    clearstatcache(true, $file);
    expect(fileperms($file) & 0777)->toBe(0640)
        ->and(require $file)->toBe(['Example\\Provider']);
});

it('uses the process umask for a newly generated file', function (): void {
    if (PHP_OS_FAMILY === 'Windows') {
        Assert::markTestSkipped('POSIX permission bits');
    }

    $file = $this->directory . '/providers.php';
    $old = umask(0027);
    try {
        expect((new ProviderFileWriter())->write($file, []))->toBeTrue();
        clearstatcache(true, $file);
        expect(fileperms($file) & 0777)->toBe(0640);
    } finally {
        umask($old);
    }
});

it('does not replace symbolic links or modify their targets', function (): void {
    if (PHP_OS_FAMILY === 'Windows') {
        Assert::markTestSkipped('Symlink privileges vary on Windows');
    }

    $target = $this->directory . '/target.php';
    $file = $this->directory . '/providers.php';
    file_put_contents($target, 'original');
    symlink($target, $file);

    expect(fn() => (new ProviderFileWriter())->write($file, []))->toThrow(RuntimeException::class);
    expect(is_link($file))->toBeTrue()
        ->and(file_get_contents($target))->toBe('original');
});

it('replaces the generated file without changing another name for its old contents', function (): void {
    $original = $this->directory . '/previous.php';
    $file = $this->directory . '/providers.php';
    file_put_contents($original, '<?php return ["old"];');
    if (!@link($original, $file)) {
        Assert::markTestSkipped('The fixture filesystem does not support hard links.');
    }

    expect((new ProviderFileWriter())->write($file, ['Example\Provider']))->toBeTrue()
        ->and(require $file)->toBe(['Example\Provider'])
        ->and(require $original)->toBe(['old']);
});

it('rejects a directory as the output file', function (): void {
    $file = $this->directory . '/providers.php';
    mkdir($file);
    expect(fn() => (new ProviderFileWriter())->write($file, []))->toThrow(RuntimeException::class);
    expect(is_dir($file))->toBeTrue();
});

it('does not touch an existing file when provider validation fails', function (): void {
    $file = $this->directory . '/providers.php';
    file_put_contents($file, 'original');

    expect(fn() => (new ProviderFileWriter())->write($file, ['invalid name']))
        ->toThrow(UnexpectedValueException::class);
    expect(file_get_contents($file))->toBe('original')
        ->and(scandir($this->directory))->toBe(['.', '..', 'providers.php']);
});

it('rejects stream wrappers before any file operation', function (): void {
    expect(fn() => (new ProviderFileWriter())->write('php://memory', []))
        ->toThrow(RuntimeException::class, 'local filesystem path');
});

it('preserves the previous file when its directory cannot accept a temporary file', function (): void {
    if (PHP_OS_FAMILY === 'Windows') {
        Assert::markTestSkipped('POSIX permission bits');
    }

    $file = $this->directory . '/providers.php';
    file_put_contents($file, 'original');
    chmod($this->directory, 0500);

    try {
        clearstatcache(true, $this->directory);
        if (is_writable($this->directory)) {
            Assert::markTestSkipped('The effective user can write despite the directory permissions.');
        }
        expect(fn() => (new ProviderFileWriter())->write($file, ['Example\\Provider']))
            ->toThrow(RuntimeException::class, 'Unable to write to directory');
        expect(file_get_contents($file))->toBe('original')
            ->and(scandir($this->directory))->toBe(['.', '..', 'providers.php']);
    } finally {
        chmod($this->directory, 0700);
    }
});

it('rejects a dangling symbolic link without creating its target', function (): void {
    if (PHP_OS_FAMILY === 'Windows') {
        Assert::markTestSkipped('Symlink privileges vary on Windows');
    }

    $target = $this->directory . '/missing.php';
    $file = $this->directory . '/providers.php';
    symlink($target, $file);

    expect(fn() => (new ProviderFileWriter())->write($file, []))->toThrow(RuntimeException::class);
    expect(is_link($file))->toBeTrue()
        ->and(file_exists($target))->toBeFalse();
});

it('publishes a complete manifest without in-place truncation or locking', function (string $unavailableFunction): void {
    $file = $this->directory . '/providers.php';
    $script = <<<'PHP'
require $argv[1];
if (function_exists($argv[3])) {
    throw new RuntimeException('The test function is still available.');
}
$writer = new Componenta\ComposerPlugin\ProviderFileWriter();
if (!$writer->write($argv[2], ['Example\\Provider']) || $writer->write($argv[2], ['Example\\Provider'])) {
    throw new RuntimeException('Unexpected provider publication result.');
}
PHP;
    new Process([
        PHP_BINARY,
        '-n',
        '-d',
        'disable_functions=' . $unavailableFunction,
        '-r',
        $script,
        dirname(__DIR__) . '/vendor/autoload.php',
        $file,
        $unavailableFunction,
    ])->mustRun();

    expect(require $file)->toBe(['Example\\Provider']);
})->with(['ftruncate', 'flock']);

it('cleans up staging after a read-only Windows manifest cannot be replaced', function (): void {
    if (PHP_OS_FAMILY !== 'Windows') {
        Assert::markTestSkipped('Windows read-only attribute');
    }

    $file = $this->directory . '/providers.php';
    file_put_contents($file, 'original');
    chmod($file, 0444);

    try {
        $script = <<<'PHP'
require $argv[1];
try {
    (new Componenta\ComposerPlugin\ProviderFileWriter())->write($argv[2], ['Example\\Provider']);
} catch (RuntimeException $error) {
    echo $error->getMessage();
    return;
}
throw new RuntimeException('The read-only manifest was replaced.');
PHP;
        $process = new Process([PHP_BINARY, '-n', '-r', $script, dirname(__DIR__) . '/vendor/autoload.php', $file]);
        $process->mustRun();

        expect($process->getOutput())->toStartWith('Unable to replace')
            ->and($process->getErrorOutput())->toBe('')
            ->and(file_get_contents($file))->toBe('original')
            ->and(scandir($this->directory))->toBe(['.', '..', 'providers.php']);
    } finally {
        chmod($file, 0666);
        foreach (scandir($this->directory) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..' && $entry !== 'providers.php') {
                chmod($this->directory . DIRECTORY_SEPARATOR . $entry, 0666);
            }
        }
    }
});
