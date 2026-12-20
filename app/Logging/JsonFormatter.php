<?php

declare(strict_types=1);

namespace App\Logging;

use Monolog\Formatter\JsonFormatter as BaseJsonFormatter;
use Monolog\LogRecord;

class JsonFormatter extends BaseJsonFormatter
{
    public function format(LogRecord $record): string
    {
        $sanitized = new LogRecord(
            $record->datetime,
            $record->channel,
            $record->level,
            $record->message,
            $this->redact($record->context),
            $this->redact($record->extra),
            $record->formatted,
        );

        return parent::format($sanitized);
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private function redact(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->redact($value);

                continue;
            }

            if (is_string($key) && preg_match('/(authorization|signature|secret|password|token|cookie|api[_-]?key)/i', $key) === 1) {
                $data[$key] = '[REDACTED]';
            }
        }

        return $data;
    }
}
