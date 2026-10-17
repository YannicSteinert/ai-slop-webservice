<?php

declare(strict_types=1);

namespace bapersbw\Logging;

use Psr\Log\LoggerInterface;

/**
 * Builds the application's PSR-3 loggers ({@see FileLogger}) from config.
 *
 * Each channel ("application", "security", …) writes to its own daily file in
 * the configured directory, kept for `max_files` days:
 *
 *   storage/logs/application-2026-10-16.log   request lifecycle
 *   storage/logs/security-2026-10-16.log      logins, auth failures, denials
 *   storage/logs/error-2026-10-16.log         every ERROR, from any channel
 *
 * If `path` is set (e.g. 'php://stdout' for the console) everything goes to
 * that one stream and no files are written.
 *
 * The rest of the framework depends only on {@see LoggerInterface}, so any
 * PSR-3 logger (syslog, JSON, Monolog, …) can be passed to the Application.
 */
final class LoggerFactory
{
    /**
     * @param array<string, mixed> $config the `logging` config section
     */
    public static function create(array $config = [], string $channel = 'application'): LoggerInterface
    {
        return new FileLogger(
            channel: $channel,
            level: (string) ($config['level'] ?? 'debug'),
            dir: (string) ($config['dir'] ?? (dirname(__DIR__, 2) . '/storage/logs')),
            maxFiles: (int) ($config['max_files'] ?? 14),
            path: (string) ($config['path'] ?? ''),
        );
    }
}
