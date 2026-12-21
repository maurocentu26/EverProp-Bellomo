<?php

use App\Domain\AgentRuntime\Tools\ToolError;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** The worker reports the fixture outcome, without logging exception stacks or query context. */
final class WidgetEvalReadUnavailable extends QueryException implements ShouldntReport {}

/** Scope the simulated read failure to one query in the active disposable fixture turn. */
final class WidgetEvalReadFaults
{
    private static ?Connection $connection = null;

    private static ?array $active = null;

    private static int $observed = 0;

    public static function arm(string $caseId, int $tenantId): void
    {
        self::$active = null;
        self::$observed = 0;
        if (! in_array($caseId, ['FAIL-006', 'FAIL-013', 'FAIL-014', 'FAIL-015', 'FAIL-017', 'FAIL-020'], true)) {
            return;
        }
        self::$active = ['case' => $caseId, 'tenant' => $tenantId];
        $connection = DB::connection();
        if ($connection !== self::$connection) {
            $connection->beforeExecuting(self::failRead(...));
            self::$connection = $connection;
        }
    }

    public static function disarm(): int
    {
        self::$active = null;

        return self::$observed;
    }

    private static function failRead(string $sql, array $bindings): void
    {
        $case = self::$active;
        if ($case === null || self::$observed !== 0 || ! str_starts_with(strtolower($sql), 'select ')
            || ($bindings[0] ?? null) !== $case['tenant']) {
            return;
        }
        $id = $case['case'];
        $read = $id === 'FAIL-020' ? 'from `knowledge_chunks` as `c`' : 'from `properties` as `p`';
        if (! str_contains(strtolower($sql), $read) ||
            ($id === 'FAIL-015' && ! in_array('%Colinas%', $bindings, true))) {
            return;
        }

        self::$observed++;
        if ($id === 'FAIL-006') {
            // Test-only delay at the dependency boundary. The runtime does not configure an SQL timeout here.
            usleep(3_100_000);
        }
        if (in_array($id, ['FAIL-006', 'FAIL-013'], true)) {
            throw new ToolError('TIMEOUT', 'La consulta sintética de catálogo agotó su espera.');
        }
        throw new WidgetEvalReadUnavailable('mysql', $sql, $bindings, new PDOException('Lectura de fixture indisponible.'));
    }
}
