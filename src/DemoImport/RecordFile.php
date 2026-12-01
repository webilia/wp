<?php
namespace Webilia\WP\DemoImport;

/** Seekable private spool: one data record per line, with no header in the offset. */
class RecordFile
{
    /**
     * @param resource $stream
     * @param array<mixed> $record
     * @return void
     */
    public static function append($stream, array $record): void
    {
        $line = base64_encode(serialize($record)) . "\n";
        if (fwrite($stream, $line) !== strlen($line)) throw new \RuntimeException('Could not write import records.');
    }

    /**
     * @param resource $stream
     * @return array<mixed>
     */
    public static function read($stream): array
    {
        $line = fgets($stream);
        $raw = is_string($line) ? base64_decode(trim($line), true) : false;
        $record = is_string($raw) ? @unserialize($raw, ['allowed_classes' => false]) : false;
        if (!is_array($record)) throw new \RuntimeException('Import records are missing or damaged. Discard this session and start again.');
        return $record;
    }
}
