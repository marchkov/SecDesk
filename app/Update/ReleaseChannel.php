<?php

declare(strict_types=1);

namespace SecDesk\Update;

final class ReleaseChannel
{
    public const ALPHA = 'alpha';
    public const BETA = 'beta';
    public const STABLE = 'stable';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [self::ALPHA, self::BETA, self::STABLE];
    }

    public static function normalize(string $channel): string
    {
        $channel = strtolower(trim($channel));
        return in_array($channel, self::all(), true) ? $channel : self::STABLE;
    }

    /**
     * Channel rank for eligibility: alpha may install alpha/beta/stable; stable only stable.
     */
    public static function allows(string $configured, string $releaseChannel): bool
    {
        $configured = self::normalize($configured);
        $releaseChannel = self::normalize($releaseChannel);
        $rank = [self::STABLE => 3, self::BETA => 2, self::ALPHA => 1];
        return ($rank[$releaseChannel] ?? 99) >= ($rank[$configured] ?? 99);
    }
}
