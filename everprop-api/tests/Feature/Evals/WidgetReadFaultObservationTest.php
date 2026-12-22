<?php

namespace Tests\Feature\Evals;

use App\Domain\AgentRuntime\Llm\LlmClient;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use WidgetEvalDatabaseFaults;

final class WidgetReadFaultObservationTest extends TestCase
{
    public function test_it_records_zero_failures_and_preserves_an_observed_fault_on_repeat(): void
    {
        require_once dirname(__DIR__, 2).'/e2e/gemini-widget-database-faults.php';

        $this->app->instance('env', 'local');
        config(['services.gemini.railway_environment' => null]);
        $provider = $this->createMock(LlmClient::class);
        $provider->expects(self::exactly(2))->method('provider')->willReturn('gemini');
        $provider->expects(self::exactly(2))->method('model')->willReturn('gemini-3.1-flash-lite');
        $this->app->instance(LlmClient::class, $provider);

        $tenant = (new Tenant)->forceFill(['id' => 1, 'slug' => 'e2e-gemini-read-fault']);
        $connection = $this->createStub(Connection::class);
        DB::shouldReceive('connection')->twice()->andReturn($connection);
        $row = $this->createMock(Builder::class);
        $row->method('where')->willReturnSelf();
        $row->expects(self::once())->method('update')->with([
            'settings_json->gemini_widget_eval->read_fault' => ['conversation' => 12, 'sequence' => 3, 'failures' => 0],
        ])->willReturn(1);
        DB::shouldReceive('table')->once()->with('tenants')->andReturn($row);

        $this->assertSame('REPLIED', WidgetEvalDatabaseFaults::observeReadFailure($tenant, 12, 3, 'FAIL-015', fn () => 'REPLIED'));

        $tenant->forceFill(['settings_json' => ['gemini_widget_eval' => ['read_fault' => ['conversation' => 12, 'sequence' => 3, 'failures' => 1]]]]);
        $this->assertSame('SKIPPED_DUPLICATE', WidgetEvalDatabaseFaults::observeReadFailure($tenant, 12, 3, 'FAIL-015', fn () => 'SKIPPED_DUPLICATE'));
    }
}
