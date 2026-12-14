<?php

namespace Tests\Feature\Conversations;

use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AssistantTestSessionRateLimitTest extends TestCase
{
    use ConversationTestSupport, DatabaseTransactions;

    /** @return array{tenant: Tenant, admin: User, session: string, conversation: int} */
    private function sessionFixture(): array
    {
        Queue::fake();
        $tenant = Tenant::factory()->create();
        $integration = (int) DB::table('integration_connections')->insertGetId([
            'tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(),
            'provider' => 'WEB', 'name' => 'QA', 'status' => 'ACTIVE',
        ]);
        $this->webChannel($tenant->id, $integration);
        $admin = $this->user($tenant, RoleCode::TENANT_ADMIN);
        $response = $this->actingAs($admin)->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/v1/admin/assistant/test-sessions', ['title' => 'Rate limit QA'])
            ->assertCreated();
        $conversation = (int) DB::table('conversations')->where('tenant_id', $tenant->id)
            ->where('public_id', $response->json('data.conversation_id'))->value('id');
        DB::table('messages')->insert([
            'tenant_id' => $tenant->id, 'conversation_id' => $conversation, 'sequence' => 1,
            'direction' => 'OUTBOUND', 'sender_type' => 'BOT', 'message_type' => 'TEXT',
            'text_body' => 'Respuesta ficticia', 'delivery_status' => 'SENT',
            'occurred_at' => now('UTC')->format('Y-m-d H:i:s.v'),
        ]);

        return ['tenant' => $tenant, 'admin' => $admin, 'session' => (string) $response->json('data.id'), 'conversation' => $conversation];
    }

    public function test_allowed_polling_does_not_spend_review_or_finish_budgets(): void
    {
        $f = $this->sessionFixture();
        $path = '/api/v1/admin/assistant/test-sessions/'.$f['session'];
        for ($n = 0; $n < 61; $n++) {
            $this->getJson($path)->assertOk()->assertJsonPath('data.status', 'OPEN');
        }
        // Polling elsewhere in the panel still uses the legacy numeric throttle.
        for ($n = 0; $n < 31; $n++) {
            $this->getJson('/api/v1/admin/conversations')->assertOk();
        }
        $this->getJson('/api/v1/admin/assistant/test-sessions')->assertOk();
        $this->putJson($path.'/messages/1/review', ['rating' => 'GOOD', 'note' => 'Nota conservada'])
            ->assertOk()->assertJsonPath('data.note', 'Nota conservada');
        $this->postJson($path.'/finish', ['closing_note' => 'Cierre después del polling'])
            ->assertOk()->assertJsonPath('data.status', 'FINISHED');
        $this->getJson($path)->assertOk()
            ->assertJsonPath('data.closing_note', 'Cierre después del polling')
            ->assertJsonPath('data.messages.0.review.note', 'Nota conservada');
    }

    public function test_finish_budget_applies_across_sessions_preserves_notes_and_does_not_block_other_users(): void
    {
        $f = $this->sessionFixture();
        $path = '/api/v1/admin/assistant/test-sessions/'.$f['session'];
        $other = (string) $this->postJson('/api/v1/admin/assistant/test-sessions', ['title' => 'Otra sesión'])
            ->assertCreated()->json('data.id');
        for ($n = 0; $n < 30; $n++) {
            $this->postJson($path.'/finish', ['closing_note' => 'Guardada antes del límite'])->assertOk();
        }
        $limited = $this->postJson('/api/v1/admin/assistant/test-sessions/'.$other.'/finish', ['closing_note' => 'No guardar'])
            ->assertStatus(429)->assertHeader('X-RateLimit-Limit', '30');
        $retry = (int) $limited->headers->get('Retry-After');
        $this->assertGreaterThan(0, $retry);
        $this->assertLessThanOrEqual(60, $retry);
        $limited->assertJsonPath('message', "Demasiadas solicitudes. Esperá {$retry} segundos y volvé a intentar.");
        $this->postJson($path.'/finish', ['closing_note' => 'No reemplazar'])->assertStatus(429);
        $this->getJson($path)->assertOk()->assertJsonPath('data.closing_note', 'Guardada antes del límite');
        $this->getJson('/api/v1/admin/assistant/test-sessions/'.$other)->assertOk()->assertJsonPath('data.status', 'OPEN');

        $reviewer = $this->user($f['tenant'], RoleCode::TENANT_ADMIN);
        $this->actingAs($reviewer)->postJson('/api/v1/admin/assistant/test-sessions/'.$other.'/finish', ['closing_note' => 'Otro revisor'])
            ->assertOk();
        $tenantB = Tenant::factory()->create();
        $this->actingAs($this->user($tenantB, RoleCode::TENANT_ADMIN))->withHeaders($this->tenantHeaders($tenantB))
            ->getJson('/api/v1/admin/assistant/test-sessions')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($path)->assertNotFound();
    }

    public function test_review_and_polling_keep_their_own_existing_limits(): void
    {
        $f = $this->sessionFixture();
        $path = '/api/v1/admin/assistant/test-sessions/'.$f['session'];
        for ($n = 0; $n < 60; $n++) {
            $this->putJson($path.'/messages/1/review', ['rating' => 'GOOD', 'note' => 'Calificación guardada'])->assertOk();
        }
        $this->putJson($path.'/messages/1/review', ['rating' => 'BAD', 'note' => 'No guardar'])
            ->assertStatus(429)->assertHeader('X-RateLimit-Limit', '60');
        for ($n = 0; $n < 120; $n++) {
            $this->getJson($path)->assertOk()->assertJsonPath('data.messages.0.review.note', 'Calificación guardada');
        }
        $this->getJson($path)->assertStatus(429)->assertHeader('X-RateLimit-Limit', '120');
        $this->postJson($path.'/finish', ['closing_note' => 'Cierre independiente'])->assertOk();
    }

    public function test_session_creation_and_send_budgets_are_independent_and_keep_their_limits(): void
    {
        $f = $this->sessionFixture();
        // Invalid input still consumes its operation's budget, without calling the model or creating extra sessions.
        for ($n = 1; $n < 30; $n++) {
            $this->postJson('/api/v1/admin/assistant/test-sessions', ['title' => str_repeat('x', 161)])->assertUnprocessable();
        }
        $this->postJson('/api/v1/admin/assistant/test-sessions', ['title' => 'Over budget'])
            ->assertStatus(429)->assertHeader('X-RateLimit-Limit', '30');
        $path = '/api/v1/admin/assistant/test-sessions/'.$f['session'];
        for ($n = 0; $n < 60; $n++) {
            $this->postJson($path.'/messages', [])->assertUnprocessable();
        }
        $this->postJson($path.'/messages', [])->assertStatus(429)->assertHeader('X-RateLimit-Limit', '60');
        for ($n = 0; $n < 60; $n++) {
            $this->getJson('/api/v1/admin/assistant/test-sessions')->assertOk();
        }
        $this->getJson('/api/v1/admin/assistant/test-sessions')->assertStatus(429)->assertHeader('X-RateLimit-Limit', '60');
        $this->postJson($path.'/finish', ['closing_note' => 'Cierre independiente'])->assertOk();
    }
}
