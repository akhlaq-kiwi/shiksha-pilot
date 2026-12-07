<?php

declare(strict_types=1);

namespace App\Shared\Backup;

use RuntimeException;

/**
 * Minimal streaming .tar.gz writer (POSIX ustar + GNU long names).
 *
 * Pure PHP on top of zlib, so it works where ZipArchive/exec are unavailable
 * (shared hosting). Files are copied in chunks, so memory stays flat however
 * large the archive. Extract with:  tar -xzf archive.tar.gz
 */
class TarGzWriter
{
    private const BLOCK = 512;
    private const CHUNK = 1048576;

    /** @var resource */
    private $gz;
    private int $fileCount = 0;
    private bool $closed = false;

    public function __construct(string $path, int $level = 6)
    {
        $gz = gzopen($path, 'wb' . max(1, min(9, $level)));
        if ($gz === false) {
            throw new RuntimeException('Unable to open archive for writing: ' . $path);
        }
        $this->gz = $gz;
    }

    public function fileCount(): int
    {
        return $this->fileCount;
    }

    /** Add a file from disk under $name (forward-slash relative path). */
    public function addFile(string $sourcePath, string $name): void
    {
        $size = filesize($sourcePath);
        $in   = @fopen($sourcePath, 'rb');
        if ($size === false || $in === false) {
            throw new RuntimeException('Unable to read file for archive: ' . $sourcePath);
        }

        try {
            $this->writeHeader($name, (int)$size, (int)(fileperms($sourcePath) & 0777), (int)filemtime($sourcePath));

            $written = 0;
            while (!feof($in) && $written < $size) {
                $chunk = fread($in, (int)min(self::CHUNK, $size - $written));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $this->write($chunk);
                $written += strlen($chunk);
            }
            if ($written !== $size) {
                throw new RuntimeException('File changed size while archiving: ' . $sourcePath);
            }
            $this->pad($size);
        } finally {
            fclose($in);
        }

        $this->fileCount++;
    }

    /** Add a file whose contents are given as a string. */
    public function addString(string $name, string $contents, int $mode = 0644): void
    {
        $this->writeHeader($name, strlen($contents), $mode, time());
        $this->write($contents);
        $this->pad(strlen($contents));
        $this->fileCount++;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        // End of archive: two zero blocks.
        $this->write(str_repeat("\0", self::BLOCK * 2));
        gzclose($this->gz);
        $this->closed = true;
    }

    public function __destruct()
    {
        if (!$this->closed && is_resource($this->gz)) {
            gzclose($this->gz);
        }
    }

    private function writeHeader(string $name, int $size, int $mode, int $mtime, string $type = '0'): void
    {
        $name = ltrim(str_replace('\\', '/', $name), '/');
        if ($name === '' || str_contains($name, "\0")) {
            throw new RuntimeException('Invalid archive entry name.');
        }

        // GNU long-name extension: a preceding "././@LongLink" entry carries the full path.
        if (strlen($name) > 100) {
            $this->write($this->header('././@LongLink', strlen($name) + 1, 0644, 0, 'L'));
            $this->write($name . "\0");
            $this->pad(strlen($name) + 1);
        }

        $this->write($this->header(substr($name, 0, 100), $size, $mode, $mtime, $type));
    }

    private function header(string $name, int $size, int $mode, int $mtime, string $type): string
    {
        $h = str_pad($name, 100, "\0")
            . $this->octal($mode, 8)
            . $this->octal(0, 8)            // uid
            . $this->octal(0, 8)            // gid
            . $this->octal($size, 12)
            . $this->octal($mtime, 12)
            . '        '                    // checksum placeholder (8 spaces)
            . $type
            . str_repeat("\0", 100)         // linkname
            . "ustar\0" . '00'
            . str_pad('root', 32, "\0")     // uname
            . str_pad('root', 32, "\0")     // gname
            . str_repeat("\0", 8 + 8 + 155) // devmajor, devminor, prefix
            . str_repeat("\0", 12);

        $sum = 0;
        for ($i = 0; $i < self::BLOCK; $i++) {
            $sum += ord($h[$i]);
        }
        $checksum = str_pad(decoct($sum), 6, '0', STR_PAD_LEFT) . "\0 ";

        return substr_replace($h, $checksum, 148, 8);
    }

    private function octal(int $value, int $width): string
    {
        return str_pad(decoct($value), $width - 1, '0', STR_PAD_LEFT) . "\0";
    }

    private function pad(int $size): void
    {
        $rem = $size % self::BLOCK;
        if ($rem !== 0) {
            $this->write(str_repeat("\0", self::BLOCK - $rem));
        }
    }

    private function write(string $data): void
    {
        if (gzwrite($this->gz, $data) === false) {
            throw new RuntimeException('Failed writing to the archive (disk full?).');
        }
    }
}
