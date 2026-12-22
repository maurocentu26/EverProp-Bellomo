<?php

namespace Tests\Feature\AgentRuntime;

use App\Domain\AgentRuntime\Llm\LlmClient;
use App\Domain\AgentRuntime\Tools\ToolContext;
use App\Domain\AgentRuntime\Tools\ToolGateway;
use App\Domain\Inventory\Services\ProjectLanding;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Conversations\ConversationTestSupport;
use Tests\TestCase;

final class WidgetRichProjectsTest extends TestCase
{
    use ConversationTestSupport;

    /** @var list<int> */
    private array $tenants = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['conversations.ai_enabled' => true, 'conversations.web_rate_limit_per_minute' => 10_000]);
    }

    protected function tearDown(): void
    {
        $this->deleteSyntheticTenants($this->tenants);
        parent::tearDown();
    }

    public function test_widget_hydrates_projects_from_public_catalog_on_every_read(): void
    {
        ['tenant' => $tenant, 'integration' => $integration] = $this->tenantWithIntegration('WEB');
        $this->tenants[] = (int) $tenant->id;
        $channel = $this->webChannel($tenant->id, $integration);
        $local = $this->project((int) $tenant->id, 'Los Álamos', 'los-alamos');
        $second = $this->project((int) $tenant->id, 'Las Moras', 'las-moras');
        $other = $this->tenantWithIntegration('WEB')['tenant'];
        $this->tenants[] = (int) $other->id;
        $foreign = $this->project((int) $other->id, 'Finca Ajena', 'finca-ajena');

        $llm = new ScriptedLlm([
            ScriptedLlm::tool('mostrar_proyectos', ['project_ids' => [$local, $second]]),
            ScriptedLlm::text('Acá podés comparar ambos proyectos.'),
        ]);
        $this->app->instance(LlmClient::class, $llm);
        $token = $this->withHeaders($this->tenantHeaders($tenant))->postJson('/api/v1/public/chat/sessions', [
            'widget_id' => $channel['public_id'],
        ])->assertCreated()->json('data.token');
        $this->withToken($token)->postJson('/api/v1/public/chat/messages', [
            'client_message_id' => (string) Str::uuid(), 'text' => 'Compará Los Álamos con Las Moras.',
        ])->assertCreated();

        $first = $this->withToken($token)->getJson('/api/v1/public/chat/messages')->assertOk();
        $first->assertJsonPath('data.0.rich', null)
            ->assertJsonPath('data.1.rich.projects.0.id', $local)
            ->assertJsonPath('data.1.rich.projects.0.path', '/proyectos/los-alamos')
            ->assertJsonPath('data.1.rich.projects.0.area_m2.from', 450)
            ->assertJsonPath('data.1.rich.projects.0.covered_area_m2', 102.5)
            ->assertJsonPath('data.1.rich.projects.0.delivery_month', '2027-06')
            ->assertJsonPath('data.1.rich.projects.0.location.map', null)
            ->assertJsonPath('data.1.rich.projects.0.location.link', 'https://www.google.com/maps/place/Jujuy')
            ->assertJsonPath('data.1.rich.projects.0.location.nearby.0.name', 'Centro de Salud de Prueba')
            ->assertJsonPath('data.1.rich.projects.0.images.0.url', ProjectLanding::ASSET_PREFIX.'alpha.webp')
            ->assertJsonPath('data.1.rich.projects.0.description', null)
            ->assertJsonPath('data.1.rich.projects.1.id', $second)
            ->assertJsonMissing(['id' => $foreign]);
        $this->assertContains('mostrar_proyectos', $llm->calls[0]['tools']);
        $this->assertStringNotContainsString($foreign, $llm->calls[0]['system']);
        $this->assertStringNotContainsString('63000', $first->getContent());

        $landings = DB::table('project_landing')->where('tenant_id', $tenant->id);
        (clone $landings)->where('slug', 'los-alamos')->update(['is_visible' => false]);
        $moras = (clone $landings)->where('slug', 'las-moras');
        $content = json_decode($moras->value('content'), true, flags: JSON_THROW_ON_ERROR);
        $content['lot_size']['from_m2'] = 500;
        $content['maps_url'] = 'https://example.invalid/ubicacion';
        $moras->update(['content' => json_encode($content, JSON_THROW_ON_ERROR)]);
        config(['conversations.web_map_provider' => 'openstreetmap']);

        $this->withToken($token)->getJson('/api/v1/public/chat/messages')->assertOk()
            ->assertJsonCount(1, 'data.1.rich.projects')->assertJsonPath('data.1.rich.projects.0.id', $second)
            ->assertJsonPath('data.1.rich.projects.0.area_m2.from', 500)
            ->assertJsonPath('data.1.rich.projects.0.location.link', null)
            ->assertJsonPath('data.1.rich.projects.0.location.map.lat', -24.25)
            ->assertJsonPath('data.1.rich.projects.0.location.map.lng', -65.28);
    }

    public function test_only_canonical_current_page_hints_in_the_widget_tenant_reach_the_model(): void
    {
        ['tenant' => $tenant, 'integration' => $integration] = $this->tenantWithIntegration('WEB');
        $this->tenants[] = (int) $tenant->id;
        $channel = $this->webChannel($tenant->id, $integration);
        $local = $this->project((int) $tenant->id, 'Los Álamos', 'los-alamos');
        $other = $this->tenantWithIntegration('WEB')['tenant'];
        $this->tenants[] = (int) $other->id;
        $foreign = $this->project((int) $other->id, 'Finca Ajena', 'finca-ajena');

        $llm = new ScriptedLlm([
            ScriptedLlm::text('¿De qué proyecto me hablás?'),
            ScriptedLlm::text('¿De qué proyecto me hablás?'),
            ScriptedLlm::tool('derivar_a_asesor', ['reason' => 'EXPLICIT_REQUEST', 'summary' => 'Consulta de prueba']),
        ]);
        $this->app->instance(LlmClient::class, $llm);
        $token = $this->withHeaders($this->tenantHeaders($tenant))->postJson('/api/v1/public/chat/sessions', [
            'widget_id' => $channel['public_id'],
        ])->assertCreated()->json('data.token');

        foreach ([
            ['page_path' => '/proyectos/los-alamos#Texto fuera del catálogo'],
            ['current_property_id' => $foreign, 'page_path' => '/proyectos/los-alamos'],
            ['page_path' => '/proyectos/los-alamos'],
        ] as $hint) {
            $this->withToken($token)->postJson('/api/v1/public/chat/messages', $hint + [
                'client_message_id' => (string) Str::uuid(), 'text' => '¿Y este?',
            ])->assertCreated();
        }

        $inbound = DB::table('messages')->where('tenant_id', $tenant->id)->where('direction', 'INBOUND')->orderBy('sequence')->pluck('metadata_json');
        $this->assertSame([null, null, ['current_project_id' => $local]], $inbound->map(fn ($json) => json_decode((string) $json, true))->all());
        $this->assertStringNotContainsString('Texto fuera del catálogo', $llm->calls[0]['system']);
        $this->assertStringNotContainsString($foreign, $llm->calls[1]['system']);
        $this->assertStringContainsString('Página actual validada', $llm->calls[2]['system']);
        $this->assertNotContains('derivar_a_asesor', $llm->calls[2]['tools']);
        $this->assertNotContains('solicitar_visita', $llm->calls[2]['tools']);
        $this->assertSame('AI_ACTIVE', DB::table('conversations')->where('tenant_id', $tenant->id)->value('control_state'));
        $this->assertSame(0, DB::table('tool_executions')->where('tenant_id', $tenant->id)->count());
    }

    public function test_project_tool_ignores_unknown_and_foreign_ids_and_rejects_extra_arguments(): void
    {
        $localTenant = $this->tenantWithIntegration('WEB')['tenant'];
        $foreignTenant = $this->tenantWithIntegration('WEB')['tenant'];
        $this->tenants = [(int) $localTenant->id, (int) $foreignTenant->id];
        $local = $this->project((int) $localTenant->id, 'Los Álamos', 'los-alamos');
        $foreign = $this->project((int) $foreignTenant->id, 'Finca Ajena', 'finca-ajena');
        $gateway = app(ToolGateway::class);
        $context = new ToolContext((int) $localTenant->id, 1, 1, 1, 'WEB_CHAT', 1, 1, 1, (string) Str::uuid());

        $test = $gateway->execute($context, 'mostrar_proyectos', ['project_ids' => [$foreign, $local]]);
        $this->assertSame([$local], $test['data']['project_ids']);
        $this->assertSame([$local], $context->richProjectIds);
        $this->assertSame('NOT_FOUND', $gateway->execute($context, 'mostrar_proyectos', ['project_ids' => [$foreign, (string) Str::uuid()]])['error']['code']);
        $this->assertSame('VALIDATION_ERROR', $gateway->execute($context, 'mostrar_proyectos', ['project_ids' => [$local], 'url' => 'https://example.test'])['error']['code']);
        $social = new ToolContext((int) $localTenant->id, 1, 1, 1, 'WHATSAPP', 1, 1, 1, (string) Str::uuid());
        $this->assertSame('FORBIDDEN', $gateway->execute($social, 'mostrar_proyectos', ['project_ids' => [$local]])['error']['code']);
    }

    private function project(int $tenantId, string $name, string $slug): string
    {
        $publicId = (string) Str::uuid();
        $projectId = (int) DB::table('projects')->insertGetId([
            'tenant_id' => $tenantId, 'public_id' => $publicId, 'name' => $name, 'project_type' => 'LAND_DEVELOPMENT',
            'status' => 'UNDER_CONSTRUCTION', 'city' => 'Yala', 'province' => 'Jujuy',
        ]);
        $cover = ProjectLanding::ASSET_PREFIX.'alpha.webp';
        DB::table('project_landing')->insert([
            'tenant_id' => $tenantId, 'project_id' => $projectId, 'slug' => $slug, 'is_visible' => true,
            'content' => json_encode([
                'slogan' => 'Un lugar para vivir.',
                'description' => 'Los lotes disponibles cuestan USD 63000.',
                'features' => ['Espacios verdes'], 'lot_size' => ['from_m2' => 450, 'to_m2' => 650],
                'coordinates' => ['lat' => -24.25, 'lng' => -65.28], 'maps_url' => 'https://www.google.com/maps/place/Jujuy',
                'chat_details' => ['covered_area_m2' => 102.5, 'delivery_month' => '2027-06', 'nearby' => [
                    ['name' => 'Centro de Salud de Prueba', 'category' => 'HEALTHCARE', 'lat' => -24.251, 'lng' => -65.281],
                ]],
                'cover' => ['url' => $cover, 'alt' => 'Vista del proyecto', 'kind' => 'PHOTO'],
                'gallery' => [['url' => 'https://example.test/photo.jpg', 'alt' => 'Foto sin aprobación', 'kind' => 'PHOTO']],
            ], JSON_THROW_ON_ERROR),
        ]);
        DB::table('project_landing_assets')->insert([
            'tenant_id' => $tenantId, 'project_id' => $projectId, 'url' => $cover, 'mime_type' => 'image/webp', 'title' => 'Vista del proyecto',
        ]);

        return $publicId;
    }
}
