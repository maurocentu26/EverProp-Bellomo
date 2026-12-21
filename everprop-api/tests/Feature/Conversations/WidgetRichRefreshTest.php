<?php

namespace Tests\Feature\Conversations;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class WidgetRichRefreshTest extends TestCase
{
    use ConversationTestSupport, DatabaseTransactions;

    public function test_incremental_widget_poll_revokes_only_the_selected_cards_in_its_conversation(): void
    {
        config([
            'conversations.ai_enabled' => false,
            'conversations.web_rate_limit_per_minute' => 10_000,
            'conversations.web_read_rate_limit_per_minute' => 10_000,
        ]);
        ['tenant' => $tenant, 'integration' => $integration] = $this->tenantWithIntegration('WEB');
        $channel = $this->webChannel($tenant->id, $integration);
        $this->withHeaders($this->tenantHeaders($tenant));
        $start = fn () => $this->postJson('/api/v1/public/chat/sessions', ['widget_id' => $channel['public_id']])->assertCreated();
        $own = $start();
        $other = $start();
        $conversation = (int) DB::table('public_chat_sessions')->where('tenant_id', $tenant->id)
            ->where('public_id', $own->json('data.session_id'))->value('conversation_id');
        $otherConversation = (int) DB::table('public_chat_sessions')->where('tenant_id', $tenant->id)
            ->where('public_id', $other->json('data.session_id'))->value('conversation_id');

        $projectPublicId = (string) Str::uuid();
        $project = DB::table('projects')->insertGetId(['tenant_id' => $tenant->id, 'public_id' => $projectPublicId,
            'name' => 'Mirador del Norte', 'project_type' => 'LAND_DEVELOPMENT', 'status' => 'UNDER_CONSTRUCTION',
            'city' => 'Yala', 'province' => 'Jujuy']);
        DB::table('project_landing')->insert(['tenant_id' => $tenant->id, 'project_id' => $project,
            'slug' => 'mirador-del-norte', 'is_visible' => true, 'content' => '{}']);
        $message = [
            'tenant_id' => $tenant->id, 'channel_account_id' => $channel['id'], 'conversation_id' => $conversation,
            'direction' => 'OUTBOUND', 'sender_type' => 'BOT', 'message_type' => 'TEXT', 'text_body' => 'Conocé el proyecto.',
            'metadata_json' => json_encode(['rich_project_ids' => [$projectPublicId]], JSON_THROW_ON_ERROR),
            'delivery_status' => 'SENT', 'occurred_at' => now('UTC'),
        ];
        DB::table('messages')->insert([
            ['sequence' => 1] + $message,
            ['sequence' => 2, 'metadata_json' => null, 'text_body' => 'Un mensaje nuevo.'] + $message,
            ['sequence' => 3, 'delivery_status' => 'QUEUED'] + $message,
            ['sequence' => 4, 'conversation_id' => $otherConversation] + $message,
        ]);

        $this->withToken($own->json('data.token'));
        $this->getJson('/api/v1/public/chat/messages')->assertOk()
            ->assertJsonPath('data.0.rich.projects.0.id', $projectPublicId);
        $query = '/api/v1/public/chat/messages?'.http_build_query(['after' => 1, 'rich_sequences' => [1, 3, 4]]);
        $this->getJson($query)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.sequence', 2)->assertJsonPath('next_after', 2)
            ->assertJsonCount(3, 'rich_updates')->assertJsonPath('rich_updates.0.rich.projects.0.id', $projectPublicId)
            ->assertJsonPath('rich_updates.1', ['sequence' => 3, 'rich' => null])
            ->assertJsonPath('rich_updates.2', ['sequence' => 4, 'rich' => null]);

        DB::table('project_landing')->where('tenant_id', $tenant->id)->where('project_id', $project)->update(['is_visible' => false]);
        $this->getJson('/api/v1/public/chat/messages?after=2&rich_sequences%5B%5D=1')->assertOk()
            ->assertJsonPath('next_after', 2)->assertJsonCount(0, 'data')
            ->assertJsonPath('rich_updates', [['sequence' => 1, 'rich' => null]]);

        $tooMany = '/api/v1/public/chat/messages?'.http_build_query(['rich_sequences' => range(1, 21)]);
        $this->getJson($tooMany)->assertUnprocessable()->assertJsonValidationErrors('rich_sequences');
    }
}
