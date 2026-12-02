<?php

declare(strict_types=1);

namespace SecDesk\Update;

/**
 * Semver-ish comparator that understands SecDesk pre-release tags (alpha/beta).
 */
final class VersionComparator
{
    public function compare(string $left, string $right): int
    {
        $a = $this->parse($left);
        $b = $this->parse($right);
        for ($i = 0; $i < 3; $i++) {
            if ($a['core'][$i] !== $b['core'][$i]) {
                return $a['core'][$i] <=> $b['core'][$i];
            }
        }
        // Release without pre-release outranks pre-release of same core.
        if ($a['pre'] === null && $b['pre'] === null) {
            return 0;
        }
        if ($a['pre'] === null) {
            return 1;
        }
        if ($b['pre'] === null) {
            return -1;
        }
        if ($a['pre']['label'] !== $b['pre']['label']) {
            return $a['pre']['label'] <=> $b['pre']['label'];
        }
        return $a['pre']['num'] <=> $b['pre']['num'];
    }

    public function isNewer(string $candidate, string $installed): bool
    {
        return $this->compare($candidate, $installed) > 0;
    }

    public function isSame(string $left, string $right): bool
    {
        return $this->compare($left, $right) === 0;
    }

    /**
     * @return array{core:list<int>,pre:?array{label:string,num:int}}
     */
    private function parse(string $version): array
    {
        $version = strtolower(trim($version));
        $version = ltrim($version, 'v');
        if (
            $version === '' || !preg_match(
                '/^(\d+)\.(\d+)\.(\d+)(?:-([a-z]+)\.(\d+))?$/',
                $version,
                $m
            )
        ) {
            throw new \InvalidArgumentException('Unsupported version string: ' . $version);
        }
        $pre = null;
        if (isset($m[4], $m[5]) && $m[4] !== '') {
            $pre = ['label' => $m[4], 'num' => (int) $m[5]];
        }
        return [
            'core' => [(int) $m[1], (int) $m[2], (int) $m[3]],
            'pre' => $pre,
        ];
    }
}
