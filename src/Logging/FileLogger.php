<?php

declare(strict_types=1);

namespace bapersbw\Logging;

use DateTimeImmutable;
use Psr\Log\AbstractLogger;
use Psr\Log\InvalidArgumentException;
use Psr\Log\LogLevel;
use Stringable;

/**
 * A small PSR-3 logger writing one line per record:
 *
 *   [2026-10-16T12:56:54.123456+00:00] security.INFO: Login succeeded via ldap {"request_id":"4e48…"}
 *
 * `{placeholders}` in the message are filled from the context (and those keys
 * dropped from the JSON). Control characters in messages are escaped, so a
 * logged value can't forge extra log lines or terminal escapes.
 *
 * Records go to `{dir}/{channel}-YYYY-MM-DD.log`; ERROR and worse are copied
 * to `{dir}/error-YYYY-MM-DD.log`. Files older than `max_files` days are
 * deleted (0 = keep all), so the logs can't fill the disk (BSI CON.10.A17).
 * With `path` set (e.g. php://stderr) everything goes to that one stream.
 */
final class FileLogger extends AbstractLogger
{
    private const LEVELS = [
        LogLevel::DEBUG => 0, LogLevel::INFO => 1, LogLevel::NOTICE => 2, LogLevel::WARNING => 3,
        LogLevel::ERROR => 4, LogLevel::CRITICAL => 5, LogLevel::ALERT => 6, LogLevel::EMERGENCY => 7,
    ];

    private readonly int $threshold;

    /** @var array<string, true> files already pruned by this process */
    private static array $pruned = [];

    public function __construct(
        private readonly string $channel,
        string $level = LogLevel::DEBUG,
        private readonly string $dir = '',
        private readonly int $maxFiles = 14,
        private readonly string $path = '',
    ) {
        $this->threshold = self::LEVELS[strtolower($level)] ?? throw new InvalidArgumentException("Unknown log level [$level].");
    }

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $rank = self::LEVELS[$level] ?? throw new InvalidArgumentException("Unknown log level [$level].");
        if ($rank < $this->threshold) {
            return;
        }

        $line = $this->format((string) $level, (string) $message, $context);

        if ($this->path !== '') {
            file_put_contents($this->path, $line, FILE_APPEND);

            return;
        }

        $this->write($this->channel, $line);
        if ($rank >= self::LEVELS[LogLevel::ERROR]) {
            $this->write('error', $line);
        }
    }

    /** @param array<string, mixed> $context */
    private function format(string $level, string $message, array $context): string
    {
        $message = preg_replace_callback('/\{([A-Za-z0-9_.]+)\}/', static function (array $m) use (&$context): string {
            if (!array_key_exists($m[1], $context)) {
                return $m[0];
            }
            $value = $context[$m[1]];
            unset($context[$m[1]]);

            return match (true) {
                $value === null => 'null',
                is_bool($value) => $value ? 'true' : 'false',
                is_scalar($value), $value instanceof Stringable => (string) $value,
                default => (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            };
        }, $message) ?? $message;

        $json = $context === [] ? '' : ' ' . json_encode(
            $context,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR,
        );

        return sprintf(
            "[%s] %s.%s: %s%s\n",
            (new DateTimeImmutable())->format('Y-m-d\TH:i:s.uP'),
            $this->channel,
            strtoupper($level),
            addcslashes($message, "\0..\37\177"), // \n, \t, ESC, … written as escapes
            $json,
        );
    }

    private function write(string $name, string $line): void
    {
        $file = rtrim($this->dir, '/\\') . '/' . $name . '-' . date('Y-m-d') . '.log';
        file_put_contents($file, $line, FILE_APPEND | LOCK_EX);

        if ($this->maxFiles > 0 && !isset(self::$pruned[$file])) {
            self::$pruned[$file] = true;
            $old = glob(rtrim($this->dir, '/\\') . '/' . $name . '-????-??-??.log') ?: [];
            rsort($old); // newest first (ISO dates sort lexically)
            foreach (array_slice($old, $this->maxFiles) as $stale) {
                @unlink($stale);
            }
        }
    }
}
