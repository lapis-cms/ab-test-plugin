<?php

declare(strict_types=1);

namespace Lapis\AbTest\Migrations;

use Override;
use Tempest\Database\MigratesUp;
use Tempest\Database\QueryStatement;
use Tempest\Database\QueryStatements\CompoundStatement;
use Tempest\Database\QueryStatements\CreateTableStatement;
use Tempest\Database\QueryStatements\UniqueStatement;

/**
 * Creates the A/B testing tables: experiments (`ab_experiments`) and per-variant
 * impression/conversion counters (`ab_stats`). Unique constraints are separate
 * statements so SQLite, MySQL, and PostgreSQL all create them inside the compound
 * migration.
 *
 * @internal
 */
final class CreateAbTestTables implements MigratesUp
{
    /** Tempest's name for this migration. */
    public string $name = '2026_12_22_lapis_ab_test_tables';

    /** Builds the `ab_experiments` and `ab_stats` tables and their unique keys. */
    #[Override]
    public function up(): QueryStatement
    {
        return new CompoundStatement(
            new CreateTableStatement('ab_experiments')
                ->primary()
                ->varchar('slug', 80)
                ->varchar('name', 160)
                ->varchar('status', 20, default: 'running')
                ->text('variants')
                ->varchar('winner', 40, nullable: true)
                ->varchar('created_at', 32)
                ->varchar('updated_at', 32),
            new UniqueStatement('ab_experiments', ['slug']),
            new CreateTableStatement('ab_stats')
                ->varchar('experiment_slug', 80)
                ->varchar('variant', 40)
                ->integer('impressions', default: 0)
                ->integer('conversions', default: 0),
            new UniqueStatement('ab_stats', ['experiment_slug', 'variant']),
        );
    }
}
