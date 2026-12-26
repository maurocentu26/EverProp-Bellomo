<?php

namespace Tests\Feature;

use App\Domain\Shared\Infrastructure\Database\SchemaContractVerifier;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * EVP-183: the contract must pass on a clean import and on awake-dedication, which also has the inventory FKs
 * (created after the Excel import) and Laravel's cache/session tables (database drivers).
 */
final class SchemaContractVerifierTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertStringContainsString('test', DB::connection()->getDatabaseName());
        config(['session.driver' => 'array', 'cache.default' => 'array']);
    }

    // The inventory FK case lives in Collections\CollectionSchemaTest on develop.

    public function test_contract_passes_without_database_drivers(): void
    {
        foreach ((new SchemaContractVerifier(DB::connection()))->verify() as $name => $check) {
            self::assertTrue($check['passed'], $name);
        }
    }

    public function test_database_session_and_cache_drivers_require_their_tables(): void
    {
        config(['session.driver' => 'database', 'cache.default' => 'database']);
        $result = (new SchemaContractVerifier(DB::connection()))->verify();

        self::assertSame(config('database-contract.tables') + 3, $result['tables']['expected']);
        self::assertContains('sessions', $result['global_tables']['expected']);
        self::assertContains('cache_locks', $result['global_tables']['expected']);
        // The test schema has no such tables, so the contract must flag them as missing.
        self::assertFalse($result['tables']['passed']);
        self::assertFalse($result['global_tables']['passed']);
    }

    /**
     * EVP-357: production moved the cache to redis and kept the old cache tables. A runtime table that exists
     * while its driver is not `database` is a leftover the contract accepts. DDL would commit the test
     * transaction, so an existing global table (`notifications`) stands in for the leftover.
     */
    public function test_leftover_runtime_table_passes_when_its_driver_is_not_database(): void
    {
        $this->declareNotificationsAsRuntimeTable();
        $result = (new SchemaContractVerifier(DB::connection()))->verify();

        self::assertTrue($result['tables']['passed']);
        self::assertTrue($result['global_tables']['passed']);
        self::assertContains('notifications', $result['global_tables']['expected']);
        // Absent leftovers are still not expected: only the ones that exist are accepted.
        self::assertNotContains('cache_locks', $result['global_tables']['expected']);
    }

    public function test_undeclared_global_table_still_fails(): void
    {
        $this->declareNotificationsAsRuntimeTable();
        config(['database-contract.runtime_tables' => ['cache' => 'cache.default']]);
        $result = (new SchemaContractVerifier(DB::connection()))->verify();

        self::assertFalse($result['tables']['passed']);
        self::assertFalse($result['global_tables']['passed']);
        self::assertContains('notifications', $result['global_tables']['actual']);
    }

    /** Moves `notifications` from the forward-created globals to the runtime tables (driver cache.default). */
    private function declareNotificationsAsRuntimeTable(): void
    {
        config([
            'database-contract.tables' => config('database-contract.tables') - 1,
            'database-contract.global_tables' => array_values(array_diff(config('database-contract.global_tables'), ['notifications'])),
            'database-contract.runtime_tables' => ['notifications' => 'cache.default'] + config('database-contract.runtime_tables'),
        ]);
    }
}
