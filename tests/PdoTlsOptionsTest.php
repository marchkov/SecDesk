<?php

declare(strict_types=1);

namespace SecDesk\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use SecDesk\Database\ConnectionFactory;

final class PdoTlsOptionsTest extends TestCase
{
    public function testMergePdoOptionsPreservesIntegerAttributeKeys(): void
    {
        $base = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];
        $overlay = [
            PDO::MYSQL_ATTR_SSL_CA => '/tmp/ca.pem',
            PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true,
        ];

        $merged = ConnectionFactory::mergePdoOptions($base, $overlay);

        $this->assertSame(PDO::ERRMODE_EXCEPTION, $merged[PDO::ATTR_ERRMODE]);
        $this->assertSame(PDO::FETCH_ASSOC, $merged[PDO::ATTR_DEFAULT_FETCH_MODE]);
        $this->assertFalse($merged[PDO::ATTR_EMULATE_PREPARES]);
        $this->assertSame('/tmp/ca.pem', $merged[PDO::MYSQL_ATTR_SSL_CA]);
        $this->assertTrue($merged[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT]);

        // Demonstrate array_merge reindexes integer keys and corrupts ATTR_* mapping.
        $broken = array_merge($base, $overlay);
        $this->assertNotSame(PDO::ERRMODE_EXCEPTION, $broken[PDO::ATTR_ERRMODE] ?? null);
    }

    public function testRemoteMariadbRejectsMissingCaFile(): void
    {
        $factory = new ConnectionFactory();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('ssl_ca');
        $factory->createMariadb([
            'host' => 'db.example.internal',
            'port' => 3306,
            'database' => 'secdesk_test',
            'username' => 'secdesk_test',
            'password' => '',
            'charset' => 'utf8mb4',
            'ssl_verify' => true,
        ]);
    }

    public function testRemoteMariadbRejectsInvalidCaPath(): void
    {
        $factory = new ConnectionFactory();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('ssl_ca file does not exist');
        $factory->createMariadb([
            'host' => 'db.example.internal',
            'port' => 3306,
            'database' => 'secdesk_test',
            'username' => 'secdesk_test',
            'password' => '',
            'charset' => 'utf8mb4',
            'ssl_ca' => sys_get_temp_dir() . '/secdesk-missing-ca-' . bin2hex(random_bytes(4)) . '.pem',
            'ssl_verify' => true,
        ]);
    }

    public function testRemoteMariadbRejectsInvalidCaContentsForServerIdentity(): void
    {
        $ca = sys_get_temp_dir() . '/secdesk-bad-ca-' . bin2hex(random_bytes(4)) . '.pem';
        // Deliberately invalid PEM so certificate verification / identity checks cannot succeed.
        file_put_contents($ca, "-----BEGIN CERTIFICATE-----\nNOTAREALCERT\n-----END CERTIFICATE-----\n");
        $factory = new ConnectionFactory();
        try {
            $this->expectException(\RuntimeException::class);
            // 127.0.0.2 is treated as remote (not in local allowlist) so TLS verify is mandatory.
            $factory->createMariadb([
                'host' => '127.0.0.2',
                'port' => 3306,
                'database' => 'secdesk_test',
                'username' => 'secdesk_test',
                'password' => '',
                'charset' => 'utf8mb4',
                'ssl_ca' => $ca,
                'ssl_verify' => true,
            ]);
        } finally {
            @unlink($ca);
        }
    }

    public function testRemoteMariadbRejectsSslVerifyDisabled(): void
    {
        $ca = sys_get_temp_dir() . '/secdesk-ca-' . bin2hex(random_bytes(4)) . '.pem';
        file_put_contents($ca, "NOT A CERTIFICATE\n");
        $factory = new ConnectionFactory();
        try {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('ssl_verify=true');
            $factory->createMariadb([
                'host' => 'db.example.internal',
                'port' => 3306,
                'database' => 'secdesk_test',
                'username' => 'secdesk_test',
                'password' => '',
                'charset' => 'utf8mb4',
                'ssl_ca' => $ca,
                'ssl_verify' => false,
            ]);
        } finally {
            @unlink($ca);
        }
    }
}
