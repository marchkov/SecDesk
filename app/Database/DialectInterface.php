<?php

declare(strict_types=1);

namespace SecDesk\Database;

interface DialectInterface
{
    public function name(): string;

    public function quoteIdentifier(string $identifier): string;

    public function booleanLiteral(bool $value): string;

    public function createMigrationsTableSql(): string;
}
