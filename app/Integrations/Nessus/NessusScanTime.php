<?php

declare(strict_types=1);

namespace SecDesk\Integrations\Nessus;

/**
 * Normalizes Nessus scan-start text to UTC.
 * A numeric UTC offset wins over a timezone abbreviation.
 * Invalid calendar dates are rejected rather than rolled forward.
 */
final class NessusScanTime
{
    /** @var array<string, string> */
    private const ABBREVIATIONS = [
        'EST' => '-05:00',
        'EDT' => '-04:00',
        'CST' => '-06:00',
        'CDT' => '-05:00',
        'MST' => '-07:00',
        'MDT' => '-06:00',
        'PST' => '-08:00',
        'PDT' => '-07:00',
        'UTC' => '+00:00',
        'GMT' => '+00:00',
    ];

    /**
     * @param list<string> $rawValues
     * @return array{utc:?string,conflict:bool}
     */
    public static function resolve(array $rawValues): array
    {
        $parsed = [];
        $failed = false;
        foreach ($rawValues as $raw) {
            $utc = self::parse($raw);
            if ($utc === null) {
                $failed = true;
                continue;
            }
            $parsed[$utc] = $utc;
        }
        if (count($parsed) > 1 || ($failed && $parsed !== [])) {
            return ['utc' => null, 'conflict' => true];
        }
        $only = array_values($parsed);

        return ['utc' => $only[0] ?? null, 'conflict' => false];
    }

    public static function parse(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        $offset = null;
        if (preg_match('/\(\s*UTC\s*([+-])\s*(\d{1,2})(?::?(\d{2}))?\s*\)\s*$/i', $raw, $match) === 1) {
            $hours = (int) $match[2];
            $minutes = isset($match[3]) ? (int) $match[3] : 0;
            if ($hours > 14 || $minutes > 59) {
                return null;
            }
            $offset = sprintf('%s%02d:%02d', $match[1], $hours, $minutes);
            $raw = trim(substr($raw, 0, -strlen($match[0])));
        }
        $abbreviation = null;
        if (preg_match('/\s([A-Z]{2,5})$/', $raw, $match) === 1 && isset(self::ABBREVIATIONS[$match[1]])) {
            $abbreviation = $match[1];
            $raw = trim(substr($raw, 0, -strlen($match[0])));
        }
        if ($offset !== null) {
            $zone = new \DateTimeZone($offset);
        } elseif ($abbreviation !== null) {
            $zone = new \DateTimeZone(self::ABBREVIATIONS[$abbreviation]);
        } else {
            $zone = new \DateTimeZone('UTC');
        }
        $formats = [
            'Y/n/j G:i',
            'Y/n/j G:i:s',
            'Y/m/d H:i',
            'Y/m/d H:i:s',
            'Y-m-d H:i:s',
            'Y-m-d\TH:i:s',
            'D M d H:i:s Y',
            'M d, Y H:i:s',
        ];
        foreach ($formats as $format) {
            $parsed = \DateTimeImmutable::createFromFormat('!' . $format, $raw, $zone);
            $errors = \DateTimeImmutable::getLastErrors();
            if (!$parsed instanceof \DateTimeImmutable) {
                continue;
            }
            if (is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0)) {
                continue;
            }
            if ($parsed->format($format) !== $raw) {
                continue;
            }

            return $parsed->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }

        return null;
    }
}
