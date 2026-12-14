<?php

declare(strict_types=1);

namespace Sidalex\SwooleApp\Classes\Logger;

use Psr\Log\AbstractLogger;

/**
 * The default logger of the application: writes every record with `error_log()`, i.e. to
 * stderr in the CLI, as SwooleApp did before loggers could be configured. Context values are
 * interpolated into `{placeholders}` and the remaining context is appended as JSON.
 *
 * Replace it with any PSR-3 logger: `new Application($config, logger: $logger)` or the
 * `logger` config key.
 */
final class ErrorLogLogger extends AbstractLogger
{
    /**
     * @param \Closure(string): void|null $writer receives the formatted line; defaults to error_log()
     */
    public function __construct(private readonly ?\Closure $writer = null)
    {
    }

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $replace = [];
        foreach ($context as $key => $value) {
            $placeholder = '{' . $key . '}';
            if (str_contains((string) $message, $placeholder) && (is_scalar($value) || $value instanceof \Stringable)) {
                $replace[$placeholder] = (string) $value;
            }
        }
        $line = strtr((string) $message, $replace);

        $rest = array_filter(
            $context,
            static fn(mixed $value, int|string $key): bool => !isset($replace['{' . $key . '}']),
            ARRAY_FILTER_USE_BOTH,
        );
        if (isset($rest['exception']) && $rest['exception'] instanceof \Throwable) {
            $rest['exception'] = $rest['exception']::class . ': ' . $rest['exception']->getMessage();
        }
        if ($rest !== []) {
            $line .= ' ' . json_encode($rest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        }

        $level = is_string($level) ? $level : (is_scalar($level) ? (string) $level : 'log');
        $formatted = sprintf('[SwooleApp] %s: %s', strtoupper($level), $line);

        if ($this->writer !== null) {
            ($this->writer)($formatted);
            return;
        }

        error_log($formatted);
    }
}
