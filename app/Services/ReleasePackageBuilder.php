<?php

declare(strict_types=1);

namespace SecDesk\Services;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use ZipArchive;

/**
 * Builds portable SecDesk distribution ZIP archives with forward-slash entry paths.
 */
final class ReleasePackageBuilder
{
    /**
     * @return array{zip:string,sha256_file:string,sha256:string,package:string}
     */
    public function build(string $projectRoot, string $version, string $outputDir): array
    {
        $projectRoot = $this->resolveDirectory($projectRoot, 'project root');
        $outputDir = $this->ensureDirectory($outputDir);

        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9.\-_+]*$/', $version)) {
            throw new RuntimeException('Invalid version string.');
        }

        $packageName = 'SecDesk-' . $version;
        $stageRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'secdesk-package-' . bin2hex(random_bytes(4));
        $stage = $stageRoot . DIRECTORY_SEPARATOR . $packageName;
        $zipPath = $outputDir . DIRECTORY_SEPARATOR . $packageName . '.zip';
        $shaPath = $outputDir . DIRECTORY_SEPARATOR . $packageName . '.zip.sha256';

        try {
            $this->createDirectory($stage);
            $this->mirrorApplication($projectRoot, $stage);
            $this->installProductionVendor($stage);
            $this->assertPackageShape($stage);
            $this->writePortableZip($stageRoot, $packageName, $zipPath);
            $hash = $this->writeChecksum($zipPath, $shaPath, $packageName . '.zip');
            $this->assertZipUsesForwardSlashes($zipPath);

            return [
                'zip' => $zipPath,
                'sha256_file' => $shaPath,
                'sha256' => $hash,
                'package' => $packageName,
            ];
        } finally {
            $this->deleteTree($stageRoot);
        }
    }

    private function mirrorApplication(string $root, string $stage): void
    {
        $directories = ['app', 'bin', 'config', 'database', 'docs', 'lang', 'public', 'resources', 'storage'];
        foreach ($directories as $directory) {
            $this->copyTree(
                $root . DIRECTORY_SEPARATOR . $directory,
                $stage . DIRECTORY_SEPARATOR . $directory,
                static function (string $relativePosix) use ($directory): bool {
                    if ($directory === 'config' && ($relativePosix === 'config.php' || str_ends_with($relativePosix, '/config.php'))) {
                        return false;
                    }
                    if (
                        $directory === 'bin'
                        && in_array($relativePosix, [
                            'build-release-package.php',
                            'uat-prepare-disposable-update.php',
                            'uat-interrupt-apply.php',
                        ], true)
                    ) {
                        return false;
                    }
                    if ($directory === 'storage') {
                        return in_array($relativePosix, [
                            '.htaccess',
                            'database/.gitkeep',
                            'uploads/.gitkeep',
                            'backups/.gitkeep',
                            'logs/.gitkeep',
                            'install/.gitkeep',
                        ], true);
                    }

                    return !self::isExcludedRuntimeArtifact($relativePosix);
                }
            );
        }

        foreach (
            [
                'composer.json',
                'composer.lock',
                'README.md',
                'LICENSE',
                'THIRD_PARTY_NOTICES.md',
                'CHANGELOG.md',
                'STATUS.md',
                'ROADMAP.md',
                'CONTEXT.md',
                'REQUIREMENTS.md',
                'ARCHITECTURE.md',
                'DATABASE.md',
                'SECURITY.md',
                'AGENTS.md',
            ] as $file
        ) {
            $source = $root . DIRECTORY_SEPARATOR . $file;
            if ($file === 'LICENSE' && !is_file($source)) {
                throw new RuntimeException('LICENSE is required in portable release packages.');
            }
            if (is_file($source) && !copy($source, $stage . DIRECTORY_SEPARATOR . $file)) {
                throw new RuntimeException('Unable to copy ' . $file);
            }
        }

        foreach (['database', 'uploads', 'backups', 'logs', 'install'] as $storageDir) {
            $this->createDirectory($stage . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . $storageDir);
            $gitkeep = $stage . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . $storageDir . DIRECTORY_SEPARATOR . '.gitkeep';
            if (!is_file($gitkeep) && file_put_contents($gitkeep, '') === false) {
                throw new RuntimeException('Unable to create storage placeholder: ' . $storageDir);
            }
        }

        $htaccess = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . '.htaccess';
        if (is_file($htaccess) && !copy($htaccess, $stage . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . '.htaccess')) {
            throw new RuntimeException('Unable to copy storage/.htaccess');
        }
    }

    /**
     * @param callable(string): bool $includeRelativePosix
     */
    private function copyTree(string $from, string $to, callable $includeRelativePosix): void
    {
        if (!is_dir($from)) {
            throw new RuntimeException('Missing source directory: ' . $from);
        }
        $this->createDirectory($to);

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );

        /** @var SplFileInfo $item */
        foreach ($iterator as $item) {
            $absolute = $item->getPathname();
            $relative = substr($absolute, strlen($from) + 1);
            $relativePosix = str_replace('\\', '/', $relative);
            if (!$includeRelativePosix($relativePosix)) {
                continue;
            }
            $destination = $to . DIRECTORY_SEPARATOR . $relative;
            if ($item->isDir()) {
                $this->createDirectory($destination);
                continue;
            }
            $this->createDirectory(dirname($destination));
            if (!copy($absolute, $destination)) {
                throw new RuntimeException('Unable to copy file: ' . $relativePosix);
            }
        }
    }

    private static function isExcludedRuntimeArtifact(string $relativePosix): bool
    {
        $base = basename($relativePosix);
        if (in_array($base, ['config.php', 'setup.token', 'installed.lock', 'install.lock', '.user.ini'], true)) {
            return true;
        }
        foreach (['.sqlite', '.sqlite-wal', '.sqlite-shm', '.log', '.tmp', '.temp', '.bak'] as $suffix) {
            if (str_ends_with(strtolower($base), $suffix)) {
                return true;
            }
        }

        return false;
    }

    private function installProductionVendor(string $stage): void
    {
        $command = 'composer install --no-dev --optimize-autoloader --prefer-dist --no-interaction --no-progress';
        $descriptor = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open($command, $descriptor, $pipes, $stage, null);
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start composer install.');
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        if ($code !== 0) {
            throw new RuntimeException('composer install failed (' . $code . '): ' . $stdout . $stderr);
        }

        foreach (['phpunit', 'phpstan', 'squizlabs'] as $forbidden) {
            if (is_dir($stage . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . $forbidden)) {
                throw new RuntimeException('Dev dependency leaked into package vendor/: ' . $forbidden);
            }
        }
        if (!is_file($stage . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php')) {
            throw new RuntimeException('vendor/autoload.php missing after composer install.');
        }
    }

    private function assertPackageShape(string $stage): void
    {
        $required = [
            'app/Application.php',
            'bin/generate-setup-token.php',
            'config/config.example.php',
            'database/sqlite/migrations/001_foundation.php',
            'docs/installation.md',
            'public/index.php',
            'public/assets/js/theme-boot.js',
            'public/assets/vendor/bootstrap/css/bootstrap.min.css',
            'resources/update/recovery-engine.php',
            'resources/update/health-check.php',
            'resources/update/secdesk-health-sudoers.almalinux.example',
            'storage/.htaccess',
            'storage/database/.gitkeep',
            'storage/logs/.gitkeep',
            'storage/install/.gitkeep',
            'vendor/autoload.php',
            'composer.json',
            'composer.lock',
        ];
        foreach ($required as $path) {
            $full = $stage . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
            if (!is_file($full)) {
                throw new RuntimeException('Missing required package path: ' . $path);
            }
        }

        foreach (
            [
                'tests',
                '.github',
                'config/config.php',
                'phpunit.xml',
                'phpstan.neon',
                'phpcs.xml',
                'bin/build-release-package.php',
                'bin/uat-prepare-disposable-update.php',
                'bin/uat-interrupt-apply.php',
                '.git',
            ] as $path
        ) {
            $full = $stage . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
            if (file_exists($full)) {
                throw new RuntimeException('Forbidden path present in package stage: ' . $path);
            }
        }
    }

    private function writePortableZip(string $stageRoot, string $packageName, string $zipPath): void
    {
        if (is_file($zipPath) && !unlink($zipPath)) {
            throw new RuntimeException('Unable to replace existing ZIP: ' . $zipPath);
        }
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('PHP zip extension is required to build release packages.');
        }

        $zip = new ZipArchive();
        $opened = $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if ($opened !== true) {
            throw new RuntimeException('Unable to create ZIP archive: ' . $zipPath);
        }

        $packageRoot = $stageRoot . DIRECTORY_SEPARATOR . $packageName;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($packageRoot, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );

        $zip->addEmptyDir($this->portableEntry($packageName));
        foreach (['storage', 'storage/database', 'storage/uploads', 'storage/backups', 'storage/logs', 'storage/install', 'storage/imports', 'storage/tmp'] as $dir) {
            $zip->addEmptyDir($this->portableEntry($packageName . '/' . $dir));
        }

        /** @var SplFileInfo $item */
        foreach ($iterator as $item) {
            $absolute = $item->getPathname();
            $relative = substr($absolute, strlen($packageRoot) + 1);
            $entry = $this->portableEntry($packageName . '/' . str_replace('\\', '/', $relative));
            if ($item->isDir()) {
                $zip->addEmptyDir($entry);
                continue;
            }
            if (!$zip->addFile($absolute, $entry)) {
                $zip->close();
                throw new RuntimeException('Unable to add ZIP entry: ' . $entry);
            }
        }

        if (!$zip->close()) {
            throw new RuntimeException('Unable to finalize ZIP archive.');
        }
    }

    private function portableEntry(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $normalized = preg_replace('#/+#', '/', $path);
        if (!is_string($normalized) || $normalized === '') {
            throw new RuntimeException('Unable to normalize ZIP entry path.');
        }

        return rtrim($normalized, '/');
    }

    private function writeChecksum(string $zipPath, string $shaPath, string $zipBasename): string
    {
        $hash = hash_file('sha256', $zipPath);
        if ($hash === false) {
            throw new RuntimeException('Unable to hash ZIP archive.');
        }
        if (file_put_contents($shaPath, $hash . '  ' . $zipBasename . "\n") === false) {
            throw new RuntimeException('Unable to write checksum file.');
        }

        return $hash;
    }

    private function assertZipUsesForwardSlashes(string $zipPath): void
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('Unable to reopen ZIP for path verification.');
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (!is_string($name)) {
                continue;
            }
            if (str_contains($name, '\\')) {
                $zip->close();
                throw new RuntimeException('ZIP entry contains backslash: ' . $name);
            }
        }
        $zip->close();
    }

    private function resolveDirectory(string $path, string $label): string
    {
        $resolved = realpath($path);
        if ($resolved === false || !is_dir($resolved)) {
            throw new RuntimeException('Unable to resolve ' . $label . '.');
        }

        return $resolved;
    }

    private function ensureDirectory(string $path): string
    {
        $this->createDirectory($path);
        $resolved = realpath($path);
        if ($resolved === false) {
            throw new RuntimeException('Unable to resolve output directory.');
        }

        return $resolved;
    }

    private function createDirectory(string $path): void
    {
        if (!is_dir($path) && !mkdir($path, 0770, true) && !is_dir($path)) {
            throw new RuntimeException('Unable to create directory: ' . $path);
        }
    }

    private function deleteTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        /** @var SplFileInfo $item */
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($path);
    }
}
