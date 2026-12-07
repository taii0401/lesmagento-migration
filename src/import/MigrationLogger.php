<?php

declare(strict_types=1);

class MigrationLogger
{
    private string $logFile;

    public function __construct()
    {
        $logDir = __DIR__ . '/logs';

        if (!is_dir($logDir) &&
            !mkdir($logDir, 0700, true) &&
            !is_dir($logDir)) {
            throw new RuntimeException(
                'Cannot create log directory'
            );
        }

        $this->logFile = $logDir
            . '/migration_'
            . date('Y-m-d')
            . '.log';
    }

    public function skip(
        string $type,
        string $identifier,
        string $reason = 'Already exists'
    ): void {
        $this->write('SKIP', $type, $identifier, $reason);
    }

    public function insert(
        string $type,
        string $identifier,
        string $message
    ): void {
        $this->write('INSERT', $type, $identifier, $message);
    }

    public function update(
        string $type,
        string $identifier,
        string $message
    ): void {
        $this->write('UPDATE', $type, $identifier, $message);
    }

    public function error(
        string $type,
        string $identifier,
        string $message
    ): void {
        $this->write('ERROR', $type, $identifier, $message);
    }

    private function write(
        string $level,
        string $type,
        string $identifier,
        string $message
    ): void {
        $timestamp = date('Y-m-d H:i:s');

        $values = array_map(
            static fn(string $value): string =>
                str_replace(["\r", "\n"], ' ', $value),
            [$type, $identifier, $message]
        );

        $line = sprintf(
            "[%s] [%s] [%s] [%s] %s\n",
            $timestamp,
            $level,
            $values[0],
            $values[1],
            $values[2]
        );

        if (file_put_contents(
            $this->logFile,
            $line,
            FILE_APPEND | LOCK_EX
        ) === false) {
            throw new RuntimeException(
                'Cannot write migration log'
            );
        }

        chmod($this->logFile, 0600);
    }
}