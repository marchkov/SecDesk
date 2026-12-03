<?php

/**
 * Build a disposable SQLite SecDesk install + signed synthetic next-version update package for UAT.
 *
 * Output (default ./var/uat-disposable/):
 *   install/   — SQLite application at 0.1.0-alpha.3
 *   release/   — signed 0.1.0-alpha.4 offline inbox layout
 *   keys/      — public key only (private key never written)
 *
 * Usage: php bin/uat-prepare-disposable-update.php [output-dir]
 */

declare(strict_types=1);

use SecDesk\Auth\PasswordHasher;
use SecDesk\Database\ConnectionFactory;
use SecDesk\Database\MigrationManager;
use SecDesk\Services\ConfigWriter;
use SecDesk\Services\InstallerService;
use SecDesk\Update\ReleaseChannel;
use SecDesk\Update\ReleaseManifest;
use SecDesk\Update\UpdateServiceFactory;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}
if (!extension_loaded('sodium') || !extension_loaded('zip')) {
    fwrite(STDERR, "ext-sodium and ext-zip are required.\n");
    exit(1);
}

$out = $argv[1] ?? ($root . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'uat-disposable');
$fromVersion = '0.1.0-alpha.3';
$toVersion = '0.1.0-alpha.4';

$mk = static function (string $dir): void {
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException('Unable to create ' . $dir);
    }
};

foreach ([$out, $out . '/install', $out . '/release', $out . '/keys'] as $dir) {
    $mk($dir);
}

$install = $out . '/install';
$copyTree = static function (string $from, string $to) use ($mk): void {
    $mk($to);
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($it as $item) {
        $dest = $to . '/' . str_replace('\\', '/', $it->getSubPathName());
        if ($item->isDir()) {
            $mk($dest);
            continue;
        }
        $mk(dirname($dest));
        if (!copy($item->getPathname(), $dest)) {
            throw new RuntimeException('copy failed: ' . $dest);
        }
    }
};

foreach (['app', 'bin', 'config', 'database', 'docs', 'lang', 'public', 'resources'] as $dir) {
    $copyTree($root . '/' . $dir, $install . '/' . $dir);
}
foreach (
    [
        'composer.json', 'composer.lock', 'CHANGELOG.md', 'README.md', 'LICENSE',
        'ARCHITECTURE.md', 'REQUIREMENTS.md', 'SECURITY.md', 'DATABASE.md',
        'CONTEXT.md', 'AGENTS.md', 'STATUS.md', 'ROADMAP.md',
    ] as $file
) {
    if (is_file($root . '/' . $file)) {
        copy($root . '/' . $file, $install . '/' . $file);
    }
}
if (is_dir($install . '/vendor')) {
    // replace incomplete
}
$copyTree($root . '/vendor', $install . '/vendor');

foreach (
    [
        'storage/database', 'storage/logs', 'storage/uploads', 'storage/backups',
        'storage/install', 'storage/updates/inbox/import', 'var/secdesk-update',
    ] as $dir
) {
    $mk($install . '/' . $dir);
}

putenv('SECDESK_ALLOW_INSECURE_INSTALL=1');
$installer = new InstallerService(
    $install,
    new ConnectionFactory(),
    MigrationManager::fromProjectRoot($install),
    new PasswordHasher(),
    new ConfigWriter($install . '/config/config.php'),
);
$token = $installer->generateSetupToken();
$hasher = new PasswordHasher();
$installer->finalize([
    'step' => 8,
    'database' => [
        'driver' => 'sqlite',
        'sqlite' => ['path' => $install . '/storage/database/app.sqlite'],
        'mariadb' => [
            'host' => '127.0.0.1', 'port' => 3306, 'database' => 'secdesk_uat',
            'username' => 'secdesk_uat', 'password' => '', 'charset' => 'utf8mb4',
        ],
    ],
    'admin' => [
        'username' => 'UatAdmin',
        'display_name' => 'UAT Admin',
        'password_hash' => $hasher->hash('UatAdminPassword12!'),
    ],
    'app' => ['locale' => 'cs', 'timezone' => 'UTC', 'theme' => 'dark', 'url' => 'http://127.0.0.1'],
], true);

/** @var array<string, mixed> $config */
$config = require $install . '/config/config.php';
$processUser = 'www-data';
if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
    $processUser = (string) (posix_getpwuid(posix_geteuid())['name'] ?? 'www-data');
}
// Respect explicit identities; never silently prefer nobody over the process user.
$envDeploy = getenv('SECDESK_UAT_DEPLOY_USER');
$envRuntime = getenv('SECDESK_UAT_RUNTIME_USER');
$deployUser = (is_string($envDeploy) && $envDeploy !== '') ? $envDeploy : $processUser;
$runtimeUser = (is_string($envRuntime) && $envRuntime !== '') ? $envRuntime : $deployUser;
if (function_exists('posix_getpwnam')) {
    if (!is_array(@posix_getpwnam($deployUser))) {
        throw new RuntimeException('SECDESK_UAT_DEPLOY_USER does not resolve: ' . $deployUser);
    }
    if (!is_array(@posix_getpwnam($runtimeUser))) {
        throw new RuntimeException('SECDESK_UAT_RUNTIME_USER does not resolve: ' . $runtimeUser);
    }
}
$envRunner = getenv('SECDESK_HEALTH_CHECK_RUNNER');
$healthRunner = (is_string($envRunner) && $envRunner !== '') ? $envRunner : null;
$envAllowSudo = getenv('SECDESK_HEALTH_CHECK_ALLOW_SUDO');
$allowSudo = is_string($envAllowSudo)
    && ($envAllowSudo === '1' || strcasecmp($envAllowSudo, 'true') === 0);
$envPhp = getenv('SECDESK_HEALTH_CHECK_PHP');
$healthPhp = (is_string($envPhp) && $envPhp !== '') ? $envPhp : null;
$config['app']['version'] = $fromVersion;
$config['update'] = [
    'channel' => 'alpha',
    'online_enabled' => false,
    'public_key_path' => $install . '/config/keys/secdesk-release.pub',
    'privileged_root' => $install . '/var/secdesk-update',
    'drain_seconds' => 5,
    'runtime_user' => $runtimeUser,
    'deploy_user' => $deployUser,
    'health_check_runner' => $healthRunner,
    'health_check_allow_sudo' => $allowSudo,
    'health_check_php' => $healthPhp,
];
file_put_contents($install . '/config/config.php', '<?php return ' . var_export($config, true) . ';');

$pdo = (new ConnectionFactory())->createFromConfig($config);
$schema = MigrationManager::fromProjectRoot($install)->currentVersion($pdo);
$factory = new UpdateServiceFactory($install, $config, $pdo);
$factory->provisionPrivilegedWorkspace();

$keypair = sodium_crypto_sign_keypair();
$secret = sodium_crypto_sign_secretkey($keypair);
$public = sodium_crypto_sign_publickey($keypair);
$mk($install . '/config/keys');
file_put_contents($install . '/config/keys/secdesk-release.pub', base64_encode($public) . "\n");
file_put_contents($out . '/keys/secdesk-release.pub', base64_encode($public) . "\n");
file_put_contents($out . '/keys/README.txt', "Public key only. Private key was never written to disk.\n");

$files = [
    'CHANGELOG.md' => "# {$toVersion}\n\nuat-synthetic\n",
    'docs/UPDATE_MARKER.txt' => "updated-to-{$toVersion}\n",
    'resources/update/.uat-release-marker' => "uat-{$toVersion}\n",
    'config/config.example.php' => "<?php\nreturn ['app'=>['version'=>'{$toVersion}'],'update'=>['channel'=>'alpha','privileged_root'=>__DIR__.'/../var/secdesk-update','drain_seconds'=>5]];\n",
];
$prefix = 'SecDesk-' . $toVersion . '/';
$zipPath = $out . '/release/SecDesk-' . $toVersion . '.zip';
$zip = new ZipArchive();
if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    throw new RuntimeException('Unable to create UAT zip');
}
$hashes = [];
foreach ($files as $relative => $contents) {
    $zip->addFromString($prefix . $relative, $contents);
    $hashes[$relative] = hash('sha256', $contents);
}
$zip->close();
$packageHash = hash_file('sha256', $zipPath);
if (!is_string($packageHash)) {
    throw new RuntimeException('Unable to hash UAT package');
}
$manifest = new ReleaseManifest(
    appId: ReleaseManifest::APP_ID,
    version: $toVersion,
    channel: ReleaseChannel::ALPHA,
    packageSha256: $packageHash,
    schemaVersion: max(5, $schema),
    files: $hashes,
    compatibility: ['min_php' => '8.4.0', 'extensions' => ['sodium', 'zip']],
    createdAt: gmdate('c'),
);
$canonical = $manifest->canonicalJson();
$signature = sodium_crypto_sign_detached($canonical, $secret);
file_put_contents($out . '/release/manifest.json', $canonical);
file_put_contents($out . '/release/manifest.json.sig', base64_encode($signature));

// Seed offline inbox layout expected by OfflinePackageProvider.
$inbox = $install . '/storage/updates/inbox/import/' . $toVersion;
$mk($inbox);
copy($zipPath, $inbox . '/SecDesk-' . $toVersion . '.zip');
copy($out . '/release/manifest.json', $inbox . '/manifest.json');
copy($out . '/release/manifest.json.sig', $inbox . '/manifest.json.sig');

$runnerNote = $healthRunner ?? '(none — required when deploy != runtime)';
$readme = <<<TXT
SecDesk disposable updater UAT fixture
Install: {$install}
From: {$fromVersion}  To: {$toVersion}
Deploy user: {$deployUser}
Runtime user: {$runtimeUser}
Health runner: {$runnerNote}
Admin: UatAdmin / UatAdminPassword12!
Setup token: {$token}

Successful offline upgrade
--------------------------
# Host must provide update.health_check_runner when deploy != runtime (see docs/updater-uat.md)
cd {$install}
php bin/update.php provision
php bin/update.php prepare --version={$toVersion} --offline
php bin/update.php apply --plan=\$PLAN_ID
php bin/update.php status
# Expect docs/UPDATE_MARKER.txt and resources/update/.uat-release-marker

Forced failure + recovery
-------------------------
# Build/import a health-failure bundle (Application constructor throws), then:
php bin/update.php prepare --version=<fail-version> --offline
php bin/update.php apply --plan=\$PLAN_ID
# Expect: Update failed and was rolled back
# Confirm Application.php + config app.version restored
php bin/update.php recover
# After a successful update, manual rollback requires:
php bin/update.php rollback --confirm
# Expect markers gone; resources/update/recovery-engine.php + health-check.php kept
# See docs/updater-uat.md for automatic rollback + crash-recovery procedures

MariaDB
-------
MariaDB apply/rollback disabled unless SECDESK_ALLOW_MARIADB_UPDATE=1.

Dispose
-------
rm -rf {$out}
TXT;
file_put_contents($out . '/README.txt', $readme);

fwrite(STDOUT, json_encode([
    'install' => $install,
    'release_dir' => $out . '/release',
    'inbox' => $inbox,
    'from_version' => $fromVersion,
    'to_version' => $toVersion,
    'readme' => $out . '/README.txt',
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
exit(0);
