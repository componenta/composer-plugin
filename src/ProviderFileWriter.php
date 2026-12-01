<?php

declare(strict_types=1);

namespace Componenta\ComposerPlugin;

use Componenta\Stdlib\Exception\FileWriteExceptionInterface;
use Componenta\Stdlib\FileWriteLock;
use Componenta\Stdlib\FileWriter;
use RuntimeException;

final readonly class ProviderFileWriter
{
    /**
     * @param list<class-string> $providers
     */
    public function write(string $file, array $providers): bool
    {
        if ($file === '' || str_contains($file, "\0") || preg_match('~\A[a-z][a-z0-9+.-]*://~i', $file) === 1) {
            throw new RuntimeException('Provider file must be a local filesystem path.');
        }

        $contents = (new ProviderFileRenderer())->render($providers);
        $directory = dirname($file);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException(sprintf('Unable to create directory "%s".', $directory));
        }

        clearstatcache(true, $file);
        if (is_link($file) || (file_exists($file) && !is_file($file))) {
            throw new RuntimeException(sprintf('Provider file "%s" must be a regular file, not a link or directory.', $file));
        }

        $mode = 0666 & ~umask();
        if (is_file($file)) {
            $previous = @file_get_contents($file);
            if ($previous === false) {
                throw new RuntimeException(sprintf('Unable to read provider file "%s".', $file));
            }

            if ($previous === $contents) {
                return false;
            }

            $permissions = @fileperms($file);
            if ($permissions === false) {
                throw new RuntimeException(sprintf('Unable to read permissions of "%s".', $file));
            }

            $mode = $permissions & 0777;
        }

        $directory = realpath($directory);
        if ($directory === false) {
            throw new RuntimeException(sprintf('Unable to resolve directory for "%s".', $file));
        }
        if (!is_writable($directory)) {
            throw new RuntimeException(sprintf('Unable to write to directory "%s".', $directory));
        }

        $this->publish($directory, $file, $contents, $mode);

        clearstatcache(true, $file);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }

        return true;
    }

    private function publish(string $directory, string $file, string $contents, int $mode): void
    {
        $tmp = @tempnam($directory, '.componenta-providers-');
        if ($tmp === false) {
            throw new RuntimeException(sprintf('Unable to create temporary file for "%s".', $file));
        }

        try {
            // tempnam() may fall back to the system temporary directory.
            if (realpath(dirname($tmp)) !== $directory) {
                throw new RuntimeException(sprintf('Temporary file for "%s" is outside the destination directory.', $file));
            }

            try {
                // This empty staging file belongs to this publication alone.
                FileWriter::append($tmp, $contents, FileWriteLock::None);
            } catch (FileWriteExceptionInterface $error) {
                throw new RuntimeException(sprintf('Unable to write complete temporary file for "%s".', $file), previous: $error);
            }
            if (@filesize($tmp) !== strlen($contents)) {
                throw new RuntimeException(sprintf('Unable to write complete temporary file for "%s".', $file));
            }

            // tempnam provides private staging on POSIX. Apply the final mode,
            // including the Windows read-only flag, after the complete write.
            if (!@chmod($tmp, $mode)) {
                throw new RuntimeException(sprintf('Unable to set permissions for "%s".', $file));
            }

            if (!@rename($tmp, $file)) {
                throw new RuntimeException(sprintf('Unable to replace "%s".', $file));
            }
        } finally {
            if (is_file($tmp) && !@unlink($tmp)
                && DIRECTORY_SEPARATOR === '\\' && !is_link($tmp) && @chmod($tmp, 0666)) {
                // A failed Windows rename can leave our staging file read-only.
                @unlink($tmp);
            }
        }
    }
}
