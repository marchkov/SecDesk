<?php

declare(strict_types=1);

namespace SecDesk\Support;

use DateTimeImmutable;
use DateTimeZone;
use SecDesk\Services\Import\ImportException;

/**
 * Converts operator-entered local dates to UTC and back.
 * Database values stay UTC. Invalid and ambiguous local times are rejected.
 */
final class AppTime
{
    public const DEFAULT_ZONE = 'Europe/Prague';

    public static function normalizeZone(?string $timezone): string
    {
        $timezone = trim((string) $timezone);
        if ($timezone !== '' && in_array($timezone, timezone_identifiers_list(), true)) {
            return $timezone;
        }

        return self::DEFAULT_ZONE;
    }

    public static function toUtc(string $date, string $time, string $timezone): string
    {
        $date = trim($date);
        $time = trim($time);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1 || preg_match('/^\d{2}:\d{2}$/', $time) !== 1) {
            throw new ImportException('missing_time', 'Enter a scan date and time.');
        }
        $zone = new DateTimeZone(self::normalizeZone($timezone));
        $wall = $date . ' ' . $time;
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $wall, $zone);
        $errors = DateTimeImmutable::getLastErrors();
        if (
            !$parsed instanceof DateTimeImmutable
            || (is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0))
        ) {
            throw new ImportException('invalid_time', 'That date does not exist.');
        }
        if ($parsed->format('Y-m-d H:i') !== $wall) {
            throw new ImportException('invalid_time', 'That local time does not exist.');
        }
        if (self::isAmbiguous($parsed, $wall, $zone)) {
            throw new ImportException('ambiguous_time', 'That local time occurs twice. Choose the other offset explicitly by adjusting the clock.');
        }

        return $parsed->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * Normalize a UTC datetime string from either engine.
     * MariaDB DATETIME(6) may return fractional seconds; SQLite stores whole seconds as TEXT.
     */
    public static function normalizeUtc(?string $utc): ?string
    {
        if ($utc === null) {
            return null;
        }
        $utc = trim($utc);
        if (preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})(?:\.\d+)?$/', $utc, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    /**
     * @return array{date:string,time:string}
     */
    public static function fromUtc(?string $utc, string $timezone): array
    {
        $utc = self::normalizeUtc($utc);
        if ($utc === null) {
            return ['date' => '', 'time' => ''];
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $utc, new DateTimeZone('UTC'));
        if (!$parsed instanceof DateTimeImmutable) {
            return ['date' => '', 'time' => ''];
        }
        $local = $parsed->setTimezone(new DateTimeZone(self::normalizeZone($timezone)));

        return ['date' => $local->format('Y-m-d'), 'time' => $local->format('H:i')];
    }

    /**
     * Human-readable local time. Storage, filters, and exports keep the UTC value.
     */
    public static function present(?string $utc, ?string $timezone = null): string
    {
        $local = self::fromUtc($utc, self::normalizeZone($timezone));
        if ($local['date'] === '' || $local['time'] === '') {
            return '';
        }

        return $local['date'] . ' ' . $local['time'];
    }

    private static function isAmbiguous(DateTimeImmutable $parsed, string $wall, DateTimeZone $zone): bool
    {
        $offsets = [];
        $utc = $parsed->setTimezone(new DateTimeZone('UTC'));
        for ($hour = -14; $hour <= 14; $hour++) {
            $candidate = $utc->modify(($hour >= 0 ? '+' : '') . $hour . ' hours')->setTimezone($zone);
            if ($candidate->format('Y-m-d H:i') === $wall) {
                $offsets[$candidate->format('P')] = true;
            }
        }

        return count($offsets) > 1;
    }
}
