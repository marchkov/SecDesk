<?php

declare(strict_types=1);

namespace SecDesk\Services;

use RuntimeException;

final class ConfigWriter
{
    public function __construct(private readonly string $configPath)
    {
    }

    /**
     * @param array<string, mixed> $config
     */
    public function writeAtomically(array $config): void
    {
        $directory = dirname($this->configPath);
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create config directory.');
        }

        $export = var_export($config, true);
        $contents = "<?php\n\ndeclare(strict_types=1);\n\nreturn " . $export . ";\n";
        $temp = $this->configPath . '.' . bin2hex(random_bytes(8)) . '.tmp';
        if (file_put_contents($temp, $contents, LOCK_EX) === false) {
            throw new RuntimeException('Unable to write temporary config file.');
        }
        if (function_exists('chmod')) {
            @chmod($temp, 0640);
        }
        if (!rename($temp, $this->configPath)) {
            @unlink($temp);
            throw new RuntimeException('Unable to finalize config file.');
        }
        if (function_exists('chmod')) {
            @chmod($this->configPath, 0640);
        }
    }
}
