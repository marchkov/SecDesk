<?php

declare(strict_types=1);

namespace SecDesk\Update;

use RuntimeException;

/**
 * Capture and restore POSIX ownership, modes (incl. setgid), and ACLs for updater paths.
 * Failures are never ignored.
 */
final class FilesystemMetadata
{
    /** @var list<string> */
    private const CODE_TOP = [
        'app', 'bin', 'public', 'vendor', 'database', 'docs', 'lang', 'resources', 'config',
    ];

    /**
     * @param array<string, mixed> $config Reserved for future path-policy hooks (unused).
     * @return array<string, array{mode:int,uid:?int,gid:?int,acl:?string,is_dir:bool}>
     */
    public function captureProject(string $projectRoot, array $config = []): array
    {
        unset($config);
        $out = [];
        foreach (self::CODE_TOP as $top) {
            $absolute = $projectRoot . '/' . $top;
            if ($top === 'vendor') {
                // Harness may symlink/junction vendor — skip (not a production layout).
                if (is_link($absolute) || !is_dir($absolute)) {
                    continue;
                }
                // Full vendor trees are huge; capture the directory + autoload entrypoints only.
                // Restored vendor files without map entries get dual-identity defaults (0640 + runtime group).
                $out['vendor'] = $this->captureOne($absolute, true);
                foreach (['vendor/autoload.php', 'vendor/composer/autoload_real.php'] as $rel) {
                    $path = $projectRoot . '/' . $rel;
                    if (is_file($path) && !is_link($path)) {
                        $out[$rel] = $this->captureOne($path, false);
                    }
                }
                continue;
            }
            if (is_dir($absolute) || is_file($absolute)) {
                $this->capturePathRecursive($projectRoot, $absolute, $out);
            }
        }
        foreach (
            [
                'composer.json', 'composer.lock', 'CHANGELOG.md', 'README.md', 'LICENSE',
                'THIRD_PARTY_NOTICES.md',
                'ARCHITECTURE.md', 'REQUIREMENTS.md', 'SECURITY.md', 'DATABASE.md',
                'CONTEXT.md', 'AGENTS.md', 'STATUS.md', 'ROADMAP.md',
            ] as $file
        ) {
            $absolute = $projectRoot . '/' . $file;
            if (is_file($absolute) && !is_link($absolute)) {
                $rel = $file;
                $out[$rel] = $this->captureOne($absolute, false);
            }
        }
        $storage = $projectRoot . '/storage';
        if (is_dir($storage)) {
            $this->capturePathRecursive($projectRoot, $storage, $out, true);
        }
        return $out;
    }

    /**
     * @return array{mode:int,uid:?int,gid:?int,acl:?string,is_dir:bool}|null
     */
    public function captureEntry(string $absolutePath): ?array
    {
        if (!file_exists($absolutePath) || is_link($absolutePath)) {
            return null;
        }
        return $this->captureOne($absolutePath, is_dir($absolutePath));
    }

    /**
     * @param array<string, array{mode:int,uid:?int,gid:?int,acl:?string,is_dir:bool}> $map
     */
    public function applyMap(string $projectRoot, array $map, bool $failClosed = true): void
    {
        // Directories first (parents before children by path length).
        $dirs = [];
        $files = [];
        foreach ($map as $relative => $info) {
            if (!is_string($relative) || $relative === '' || !is_array($info)) {
                continue;
            }
            if (!empty($info['is_dir'])) {
                $dirs[$relative] = $info;
            } else {
                $files[$relative] = $info;
            }
        }
        uksort($dirs, static fn (string $a, string $b): int => strlen($a) <=> strlen($b));
        foreach ($dirs as $relative => $info) {
            $this->applyOne($projectRoot . '/' . $relative, $info, $failClosed);
        }
        foreach ($files as $relative => $info) {
            $path = $projectRoot . '/' . $relative;
            if (!is_file($path)) {
                continue;
            }
            $this->applyOne($path, $info, $failClosed);
        }
    }

    /**
     * Dual-identity defaults when no captured metadata exists for a restored path.
     *
     * @param array<string, mixed> $config
     */
    public function applyDualIdentityDefaults(string $projectRoot, string $relative, array $config): void
    {
        $path = $projectRoot . '/' . $relative;
        if (!file_exists($path) || is_link($path)) {
            return;
        }
        $this->applyDualIdentityDefaultsForAbsolute($path, $relative, $config);
    }

    /**
     * Directories created during apply must be traversable by the runtime user.
     * mkdir() applies the process umask, so a new tree can be mode 0700 while
     * replaced files were chmod'd to 0640. Repair that, then copy the parent
     * SELinux label when enforcing. Do not chmod a directory that already has
     * the dual-identity mode and group; that would disturb ACLs such as Caddy
     * on public/.
     *
     * @param array<string, mixed> $config
     */
    public function ensureRuntimeDirectory(string $absolutePath, string $relative, array $config): void
    {
        if (PHP_OS_FAMILY !== 'Windows' && $this->directoryNeedsRepair($absolutePath, $relative, $config)) {
            $this->applyDualIdentityDefaultsForAbsolute($absolutePath, $relative, $config);
        }
        $this->inheritSecurityContext($absolutePath);
    }

    /**
     * Match the parent directory's SELinux label. No-op without SELinux.
     * A failure is fatal only while enforcing, so an upgraded tree cannot
     * report success while PHP-FPM is still denied the new files.
     */
    public function inheritSecurityContext(string $path): void
    {
        if (PHP_OS_FAMILY === 'Windows' || !is_dir('/sys/fs/selinux')) {
            return;
        }
        $parent = dirname($path);
        if ($parent === $path || !file_exists($parent) || !file_exists($path) || is_link($path)) {
            return;
        }
        $chcon = is_executable('/usr/bin/chcon') ? '/usr/bin/chcon' : '';
        if ($chcon === '') {
            if ($this->selinuxEnforcing()) {
                throw new RuntimeException('SELinux is enforcing and chcon is unavailable for ' . $path);
            }
            return;
        }
        $command = $chcon . ' --reference=' . escapeshellarg($parent) . ' ' . escapeshellarg($path) . ' 2>&1';
        $output = [];
        $code = 1;
        exec($command, $output, $code);
        if ($code !== 0 && $this->selinuxEnforcing()) {
            throw new RuntimeException('Unable to match the parent SELinux label for ' . $path);
        }
    }

    /**
     * Apply dual-identity mode/group to an absolute path using the final relative layout rules.
     *
     * @param array<string, mixed> $config
     */
    public function applyDualIdentityDefaultsForAbsolute(string $absolutePath, string $relative, array $config): void
    {
        if (!file_exists($absolutePath) || is_link($absolutePath)) {
            return;
        }
        $runtimeGid = $this->runtimeGid($config);
        $isDir = is_dir($absolutePath);
        $posix = str_replace('\\', '/', $relative);
        if ($posix === 'config/config.php' || str_starts_with($posix, 'config/')) {
            $mode = $isDir ? 02750 : 0640;
        } elseif (str_starts_with($posix, 'storage/')) {
            $mode = $isDir ? 02770 : 0660;
        } else {
            $mode = $isDir ? 0750 : 0640;
        }
        $this->chmodStrict($absolutePath, $mode);
        if ($runtimeGid !== null) {
            $this->chgrpStrict($absolutePath, $runtimeGid);
        }
    }

    /**
     * After package install: ensure managed destinations are runtime-group-readable.
     *
     * @param array<string, mixed> $config
     */
    public function hardenInstalledPath(string $projectRoot, string $absolutePath, array $config): void
    {
        $root = rtrim(str_replace('\\', '/', $projectRoot), '/');
        $abs = str_replace('\\', '/', $absolutePath);
        if (!str_starts_with($abs, $root . '/') && $abs !== $root) {
            return;
        }
        $relative = ltrim(substr($abs, strlen($root)), '/');
        if ($relative === '') {
            return;
        }
        // Prefer preserving existing metadata if already correct; else defaults.
        if (is_file($absolutePath) || is_dir($absolutePath)) {
            $this->applyDualIdentityDefaults($projectRoot, $relative, $config);
        }
    }

    /**
     * @param array<string, array{mode:int,uid:?int,gid:?int,acl:?string,is_dir:bool}> $out
     */
    private function capturePathRecursive(
        string $projectRoot,
        string $absolute,
        array &$out,
        bool $storagePolicy = false,
    ): void {
        if (is_link($absolute)) {
            return;
        }
        $root = rtrim(str_replace('\\', '/', $projectRoot), '/');
        $abs = str_replace('\\', '/', $absolute);
        $relative = ltrim(substr($abs, strlen($root)), '/');
        if ($relative === '') {
            return;
        }
        if ($storagePolicy && is_file($absolute)) {
            $under = str_starts_with($relative, 'storage/')
                ? substr($relative, strlen('storage/'))
                : $relative;
            if (StorageBackupPolicy::isEphemeralRelative($under)) {
                return;
            }
        }
        if (is_dir($absolute)) {
            if ($storagePolicy) {
                $under = str_starts_with($relative, 'storage/')
                    ? substr($relative, strlen('storage/'))
                    : $relative;
                $top = explode('/', $under, 2)[0];
                if (in_array($top, StorageBackupPolicy::EPHEMERAL_TOP_LEVEL, true) && $under === $top) {
                    return;
                }
            }
            $out[$relative] = $this->captureOne($absolute, true);
            $entries = @scandir($absolute);
            if (!is_array($entries)) {
                return;
            }
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $this->capturePathRecursive($projectRoot, $absolute . '/' . $entry, $out, $storagePolicy);
            }
            return;
        }
        if (is_file($absolute)) {
            $out[$relative] = $this->captureOne($absolute, false);
        }
    }

    /**
     * @return array{mode:int,uid:?int,gid:?int,acl:?string,is_dir:bool}
     */
    private function captureOne(string $path, bool $isDir): array
    {
        $perms = fileperms($path);
        if ($perms === false) {
            throw new RuntimeException('Unable to read permissions for metadata capture: ' . $path);
        }
        $uid = function_exists('fileowner') ? @fileowner($path) : null;
        $gid = function_exists('filegroup') ? @filegroup($path) : null;
        return [
            'mode' => $perms & 07777,
            'uid' => is_int($uid) ? $uid : null,
            'gid' => is_int($gid) ? $gid : null,
            'acl' => $this->captureAcl($path),
            'is_dir' => $isDir,
        ];
    }

    /**
     * @param array{mode?:int,uid?:?int,gid?:?int,acl?:?string,is_dir?:bool} $info
     */
    private function applyOne(string $path, array $info, bool $failClosed): void
    {
        if (!file_exists($path) || is_link($path)) {
            return;
        }
        if (isset($info['mode']) && is_int($info['mode'])) {
            $this->chmodStrict($path, $info['mode'] & 07777);
        }
        if (PHP_OS_FAMILY === 'Windows') {
            return;
        }
        // Prefer group restore (deploy typically cannot chown to other uids without root).
        if (isset($info['gid']) && is_int($info['gid'])) {
            $this->chgrpStrict($path, $info['gid']);
        }
        if (isset($info['uid']) && is_int($info['uid']) && function_exists('posix_geteuid')) {
            $euid = (int) posix_geteuid();
            if ($euid === 0 || $euid === $info['uid']) {
                if (function_exists('chown')) {
                    $ok = @chown($path, $info['uid']);
                    if (!$ok && $failClosed && $euid === 0) {
                        throw new RuntimeException('chown failed for ' . $path);
                    }
                }
            }
        }
        if (isset($info['acl']) && is_string($info['acl']) && $info['acl'] !== '') {
            $this->restoreAcl($path, $info['acl']);
        }
    }

    private function chmodStrict(string $path, int $mode): void
    {
        clearstatcache(true, $path);
        $perms = fileperms($path);
        if ($perms !== false && (($perms & 07777) === ($mode & 07777))) {
            return;
        }
        if (!@chmod($path, $mode)) {
            throw new RuntimeException(
                'chmod(' . sprintf('%04o', $mode) . ') failed for ' . $path
            );
        }
        clearstatcache(true, $path);
        $perms = fileperms($path);
        if ($perms === false || (($perms & 07777) !== ($mode & 07777))) {
            // Some filesystems mask setgid; still require matching access bits.
            $got = $perms !== false ? ($perms & 0777) : -1;
            $want = $mode & 0777;
            if ($got !== $want) {
                throw new RuntimeException(
                    'chmod verification failed for ' . $path
                    . ' (want ' . sprintf('%04o', $mode) . ', got '
                    . ($perms !== false ? sprintf('%04o', $perms & 07777) : 'unknown') . ')'
                );
            }
        }
    }

    private function chgrpStrict(string $path, int $gid): void
    {
        if (!function_exists('chgrp')) {
            throw new RuntimeException('chgrp unavailable; cannot restore group for ' . $path);
        }
        clearstatcache(true, $path);
        $current = @filegroup($path);
        if (is_int($current) && $current === $gid) {
            return;
        }
        if (!@chgrp($path, $gid)) {
            throw new RuntimeException('chgrp failed for ' . $path . ' (gid=' . $gid . ')');
        }
        clearstatcache(true, $path);
        $got = @filegroup($path);
        if (!is_int($got) || $got !== $gid) {
            throw new RuntimeException(
                'chgrp verification failed for ' . $path . ' (want gid=' . $gid
                . ', got ' . (is_int($got) ? (string) $got : 'unknown') . ')'
            );
        }
    }

    private function captureAcl(string $path): ?string
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return null;
        }
        $lines = [];
        $code = 1;
        exec('getfacl -p ' . escapeshellarg($path) . ' 2>/dev/null', $lines, $code);
        if ($code !== 0 || $lines === []) {
            return null;
        }
        $text = implode("\n", $lines);
        // Skip trivial ACL-less captures (only base owner/group/other).
        if (
            !str_contains($text, 'user:')
            && !str_contains($text, 'group:')
            && !str_contains($text, 'default:')
        ) {
            return null;
        }
        // Only store when named user/group ACL entries exist beyond owner/group/other.
        $named = false;
        foreach ($lines as $line) {
            $line = trim($line);
            if (preg_match('/^(user|group):[^:]+:/', $line) === 1) {
                $named = true;
                break;
            }
            if (str_starts_with($line, 'default:')) {
                $named = true;
                break;
            }
        }
        return $named ? $text . "\n" : null;
    }

    private function restoreAcl(string $path, string $aclText): void
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open(['setfacl', '--set-file=-', $path], $descriptors, $pipes);
        if (!is_resource($proc)) {
            throw new RuntimeException('Unable to start setfacl for ' . $path);
        }
        fwrite($pipes[0], $aclText);
        fclose($pipes[0]);
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0) {
            throw new RuntimeException('setfacl failed for ' . $path . ': ' . trim($stderr));
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    /**
     * @param array<string, mixed> $config
     */
    private function directoryNeedsRepair(string $absolutePath, string $relative, array $config): bool
    {
        if (!is_dir($absolutePath) || is_link($absolutePath)) {
            return false;
        }
        $perms = fileperms($absolutePath);
        if ($perms === false) {
            return true;
        }
        $posix = str_replace('\\', '/', $relative);
        $want = str_starts_with($posix, 'storage/') ? 0770 : 0750;
        if (($perms & 0777) !== $want) {
            return true;
        }
        $gid = $this->runtimeGid($config);
        if ($gid === null || !function_exists('filegroup')) {
            return false;
        }
        $current = @filegroup($absolutePath);
        return !is_int($current) || $current !== $gid;
    }

    private function selinuxEnforcing(): bool
    {
        $getenforce = is_executable('/usr/sbin/getenforce') ? '/usr/sbin/getenforce' : '';
        if ($getenforce === '') {
            return false;
        }
        $output = [];
        $code = 1;
        exec($getenforce . ' 2>/dev/null', $output, $code);
        return $code === 0 && isset($output[0]) && strcasecmp(trim($output[0]), 'Enforcing') === 0;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function runtimeGid(array $config): ?int
    {
        if (!function_exists('posix_getpwnam')) {
            return null;
        }
        $name = $config['update']['runtime_user'] ?? null;
        if (!is_string($name) || $name === '') {
            return null;
        }
        $pw = posix_getpwnam($name);
        return is_array($pw) ? (int) $pw['gid'] : null;
    }
}
