<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Tests\Fixtures\Infrastructure\Audit;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The audit table of the suites, built by the package's own migration stub,
 * and its rows with the JSON columns decoded.
 */
final class AuditLogTable
{
    public static function migration(): Migration
    {
        /** @var Migration */
        return require dirname(__DIR__, 4).'/database/migrations/create_audit_log_table.php.stub';
    }

    /**
     * Runs the migration on the given connection, as the migrator does: with
     * that connection as the default for the duration of up().
     */
    public static function create(?string $connection = null): void
    {
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection($connection ?? $default);

        try {
            self::migration()->up();
        } finally {
            DB::setDefaultConnection($default);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function rows(?string $connection = null): array
    {
        return DB::connection($connection)->table('audit_log')->orderBy('id')->get()
            ->map(function (object $row): array {
                $row = (array) $row;

                foreach (['payload', 'changes', 'context'] as $column) {
                    $row[$column] = is_string($row[$column]) ? json_decode($row[$column], true, flags: JSON_THROW_ON_ERROR) : null;
                }

                return $row;
            })
            ->values()
            ->all();
    }
}
