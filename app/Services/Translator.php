<?php

declare(strict_types=1);

namespace SecDesk\Services;

final class Translator
{
    /** @var array<string, string> */
    private array $lines;

    /**
     * @param array<string, string> $lines
     */
    public function __construct(private string $locale, array $lines)
    {
        $this->lines = $lines;
    }

    public static function load(string $root, string $locale): self
    {
        $locale = in_array($locale, ['cs', 'en'], true) ? $locale : 'cs';
        $path = $root . '/lang/' . $locale . '.php';
        /** @var mixed $lines */
        $lines = is_file($path) ? require $path : [];
        if (!is_array($lines)) {
            $lines = [];
        }
        /** @var array<string, string> $normalized */
        $normalized = [];
        foreach ($lines as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $normalized[$key] = $value;
            }
        }
        return new self($locale, $normalized);
    }

    public function locale(): string
    {
        return $this->locale;
    }

    /**
     * @param array<string, scalar|null> $replace
     */
    public function get(string $key, array $replace = []): string
    {
        $text = $this->lines[$key] ?? $key;
        $keys = array_keys($replace);
        usort($keys, static fn (string $left, string $right): int => strlen($right) <=> strlen($left));
        foreach ($keys as $search) {
            $text = str_replace(':' . $search, (string) $replace[$search], $text);
        }
        return $text;
    }
}
