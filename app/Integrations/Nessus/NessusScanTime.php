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

    /**
     * Separate an overall scan start from per-host start times.
     * Different hosts may start at different moments. That is not a conflict.
     * Two different times in one host's scan metadata are a conflict.
     *
     * @param list<array{host_key:string,values:list<string>}> $blocks
     * @param array<string, list<string>> $hostStarts already parsed UTC timestamps
     * @return array{
     *   status:string,
     *   utc:?string,
     *   earliest:?string,
     *   latest:?string,
     *   candidates:list<array{utc:?string,raw:string}>,
     *   unrecognized:list<string>,
     *   host_times:array<string, string>
     * }
     */
    public static function conclude(array $blocks, array $hostStarts): array
    {
        $candidates = [];
        $unrecognized = [];
        $byHost = [];
        $conflict = false;
        foreach ($blocks as $block) {
            $hostKey = (string) ($block['host_key'] ?? '');
            $parsed = [];
            $invalid = false;
            foreach ($block['values'] ?? [] as $raw) {
                if (!is_string($raw) || trim($raw) === '') {
                    continue;
                }
                $utc = self::parse($raw);
                $candidates[] = ['utc' => $utc, 'raw' => trim($raw)];
                if ($utc === null) {
                    $invalid = true;
                    $unrecognized[] = trim($raw);
                    continue;
                }
                $parsed[$utc] = $utc;
            }
            if (count($parsed) > 1 || ($invalid && $parsed !== [])) {
                $conflict = true;
            }
            foreach ($parsed as $utc) {
                $byHost[$hostKey][$utc] = $utc;
            }
        }
        foreach ($byHost as $times) {
            if (count($times) > 1) {
                $conflict = true;
            }
        }
        $valid = [];
        foreach ($candidates as $candidate) {
            if (is_string($candidate['utc']) && $candidate['utc'] !== '') {
                $valid[$candidate['utc']] = $candidate['utc'];
            }
        }
        $bounds = self::bounds(array_values($valid));
        if ($conflict) {
            return [
                'status' => 'conflict',
                'utc' => null,
                'earliest' => $bounds['earliest'],
                'latest' => $bounds['latest'],
                'candidates' => self::uniqueCandidates($candidates),
                'unrecognized' => array_values(array_unique($unrecognized)),
                'host_times' => self::hostTimes($byHost, $hostStarts),
            ];
        }
        $unique = [];
        foreach ($byHost as $times) {
            foreach ($times as $utc) {
                $unique[$utc] = $utc;
            }
        }
        $hostTimes = self::hostTimes($byHost, $hostStarts);
        if ($unique === []) {
            $fromHosts = array_values($hostTimes);
            if ($fromHosts === []) {
                return [
                    'status' => 'missing',
                    'utc' => null,
                    'earliest' => null,
                    'latest' => null,
                    'candidates' => self::uniqueCandidates($candidates),
                    'unrecognized' => array_values(array_unique($unrecognized)),
                    'host_times' => [],
                ];
            }
            $hostBounds = self::bounds($fromHosts);

            return [
                'status' => 'derived',
                'utc' => $hostBounds['earliest'],
                'earliest' => $hostBounds['earliest'],
                'latest' => $hostBounds['latest'],
                'candidates' => self::uniqueCandidates($candidates),
                'unrecognized' => array_values(array_unique($unrecognized)),
                'host_times' => $hostTimes,
            ];
        }
        $scanBounds = self::bounds(array_values($unique));
        $status = count($unique) === 1 ? 'detected' : 'derived';

        return [
            'status' => $status,
            'utc' => $scanBounds['earliest'],
            'earliest' => $scanBounds['earliest'],
            'latest' => $scanBounds['latest'],
            'candidates' => self::uniqueCandidates($candidates),
            'unrecognized' => array_values(array_unique($unrecognized)),
            'host_times' => $hostTimes,
        ];
    }

    /**
     * @param list<string> $utcValues
     * @return array{earliest:?string,latest:?string}
     */
    private static function bounds(array $utcValues): array
    {
        $utcValues = array_values(array_filter($utcValues, static fn (string $value): bool => $value !== ''));
        if ($utcValues === []) {
            return ['earliest' => null, 'latest' => null];
        }
        sort($utcValues);

        return ['earliest' => $utcValues[0], 'latest' => $utcValues[count($utcValues) - 1]];
    }

    /**
     * @param array<string, array<string, string>> $byHost
     * @param array<string, list<string>> $hostStarts
     * @return array<string, string>
     */
    private static function hostTimes(array $byHost, array $hostStarts): array
    {
        $times = [];
        foreach ($hostStarts as $hostKey => $values) {
            if (!is_array($values)) {
                continue;
            }
            $clean = [];
            foreach ($values as $value) {
                if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value) === 1) {
                    $clean[$value] = $value;
                }
            }
            if ($clean !== []) {
                $sorted = array_values($clean);
                sort($sorted);
                $times[$hostKey] = $sorted[0];
            }
        }
        foreach ($byHost as $hostKey => $values) {
            if (!isset($times[$hostKey]) && count($values) === 1) {
                $times[$hostKey] = array_values($values)[0];
            }
        }

        return $times;
    }

    /**
     * @param list<array{utc:?string,raw:string}> $candidates
     * @return list<array{utc:?string,raw:string}>
     */
    private static function uniqueCandidates(array $candidates): array
    {
        $unique = [];
        foreach ($candidates as $candidate) {
            $unique[$candidate['raw'] . '|' . (string) $candidate['utc']] = $candidate;
        }

        return array_values($unique);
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
