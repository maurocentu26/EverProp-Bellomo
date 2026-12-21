<?php

namespace Tests\Feature\AgentRuntime;

use App\Domain\AgentRuntime\Coordinator\PromptBuilder;
use App\Domain\AgentRuntime\Tools\BuscarPropiedades;
use App\Domain\AgentRuntime\Tools\PublicInventory;
use App\Domain\AgentRuntime\Tools\SchemaValidator;
use App\Domain\AgentRuntime\Tools\ToolContext;
use App\Domain\AgentRuntime\Tools\ToolGateway;
use App\Domain\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Conversations\ConversationTestSupport;
use Tests\TestCase;

/** EVP-249 / EVP-254: neighborhood, location, project and text search on buscar_propiedades without price/status oracles or tenant leaks. */
final class PropertySearchToolTest extends TestCase
{
    use ConversationTestSupport;

    /** @var list<int> */
    private array $tenants = [];

    protected function tearDown(): void
    {
        $this->deleteSyntheticTenants($this->tenants);
        parent::tearDown();
    }

    public function test_project_and_query_filters_return_matching_tenant_units_and_keep_evp200_boundaries(): void
    {
        $f = $this->seedTwoTenants();
        $gateway = app(ToolGateway::class);
        $context = new ToolContext($f['tenant']->id, 0, 0, $f['channel_id'], 'INSTAGRAM_DM', 0, 0, 0, (string) Str::uuid());

        $byProject = $gateway->execute($context, 'buscar_propiedades', ['project' => 'Huasi']);
        $this->assertTrue($byProject['ok']);
        $this->assertSame(['12A'], array_column($byProject['data']['items'], 'code'));
        $this->assertArrayNotHasKey('price', $byProject['data']['items'][0]);
        $this->assertArrayNotHasKey('status', $byProject['data']['items'][0]);
        $this->assertSame('Villa Jardín de Reyes', $byProject['data']['items'][0]['neighborhood']);

        $byTitle = $gateway->execute($context, 'buscar_propiedades', ['query' => 'Esquina']);
        $this->assertSame(['C-7'], array_column($byTitle['data']['items'], 'code'));

        $byNeighborhood = $gateway->execute($context, 'buscar_propiedades', ['query' => 'Reyes']);
        $this->assertSame(['12A'], array_column($byNeighborhood['data']['items'], 'code'));

        // EVP-200 negative: description text mentioning price or instalments must never match query, neighborhood or location.
        foreach (['query', 'neighborhood', 'location'] as $filter) {
            $this->assertSame([], $gateway->execute($context, 'buscar_propiedades', [$filter => '85000'])['data']['items']);
            $this->assertSame([], $gateway->execute($context, 'buscar_propiedades', [$filter => 'cuotas'])['data']['items']);
        }

        // LIKE wildcard characters are escaped so %% / __ cannot dump the catalogue.
        foreach (['query', 'project', 'neighborhood', 'location'] as $filter) {
            $this->assertSame([], $gateway->execute($context, 'buscar_propiedades', [$filter => '%%'])['data']['items']);
            $this->assertSame([], $gateway->execute($context, 'buscar_propiedades', [$filter => '__'])['data']['items']);
        }
    }

    public function test_neighborhood_and_location_support_normalization_prefixes_landing_visibility_and_isolation(): void
    {
        $f = $this->seedTwoTenants();
        $gateway = app(ToolGateway::class);
        $igContext = new ToolContext($f['tenant']->id, 0, 0, $f['channel_id'], 'INSTAGRAM_DM', 0, 0, 0, (string) Str::uuid());
        $webContext = new ToolContext($f['tenant']->id, 0, 0, $f['web_channel_id'], 'WEB_CHAT', 0, 0, 0, (string) Str::uuid());

        // Neighborhood filter when city is San Salvador de Jujuy excludes other neighborhoods, reserved, deleted, and foreign tenant rows.
        $byNeighborhood = $gateway->execute($webContext, 'buscar_propiedades', ['neighborhood' => 'Los Arenales']);
        $this->assertTrue($byNeighborhood['ok']);
        $this->assertSame(['AR-1'], array_column($byNeighborhood['data']['items'], 'code'));
        $this->assertSame('Los Arenales', $byNeighborhood['data']['items'][0]['neighborhood']);

        // Accent, case, whitespace, and generic prefix tolerance (including U+00BA 'º' before NFKC folds it to 'o').
        foreach (['los  arenales', 'barrio Los Arenales', 'b° Los Arenales', "b\u{00BA} Los Arenales", "B\u{00BA}. Los Arenales", "b\u{00BA}Los Arenales", 'b.  Los Arenales', 'zona Los Arenales'] as $input) {
            $res = $gateway->execute($igContext, 'buscar_propiedades', ['neighborhood' => $input]);
            $this->assertSame(['AR-1'], array_column($res['data']['items'], 'code'), "neighborhood failed for {$input}");
        }
        $this->assertSame(['12A'], array_column($gateway->execute($igContext, 'buscar_propiedades', ['neighborhood' => 'jardin de reyes'])['data']['items'], 'code'));
        $this->assertSame(['CH-1'], array_column($gateway->execute($igContext, 'buscar_propiedades', ['neighborhood' => 'zona Chijra'])['data']['items'], 'code'));
        $this->assertSame(['12A'], array_column($gateway->execute($igContext, 'buscar_propiedades', ['project' => 'loteo Huasi'])['data']['items'], 'code'));

        // Generic prefix with fewer than 2 remaining chars is NOT stripped to a single-char wildcard.
        $this->assertSame([], $gateway->execute($igContext, 'buscar_propiedades', ['neighborhood' => 'zona A'])['data']['items']);

        // Location matches p.city, p.neighborhood, and partial pr.name inside parenthesized closure.
        $byCity = $gateway->execute($igContext, 'buscar_propiedades', ['location' => 'Palpalá']);
        $this->assertSame(['P-1'], array_column($byCity['data']['items'], 'code'));

        $byLocationNeighborhood = $gateway->execute($igContext, 'buscar_propiedades', ['location' => 'Los Arenales']);
        $this->assertSame(['AR-1'], array_column($byLocationNeighborhood['data']['items'], 'code'));

        $byPartialProject = $gateway->execute($igContext, 'buscar_propiedades', ['location' => 'Huasi']);
        $this->assertSame(['12A'], array_column($byPartialProject['data']['items'], 'code'));

        $byLocationPrefix = $gateway->execute($igContext, 'buscar_propiedades', ['location' => 'barrio Los Arenales']);
        $this->assertSame(['AR-1'], array_column($byLocationPrefix['data']['items'], 'code'));

        // WEB_CHAT requires project_landing.is_visible = true for project properties (loose properties remain visible).
        $this->assertSame(['C-7'], array_column($gateway->execute($igContext, 'buscar_propiedades', ['neighborhood' => 'Alto Padilla'])['data']['items'], 'code'));
        $this->assertSame([], $gateway->execute($webContext, 'buscar_propiedades', ['neighborhood' => 'Alto Padilla'])['data']['items']);
        $this->assertSame(['CH-1'], array_column($gateway->execute($webContext, 'buscar_propiedades', ['location' => 'Chijra'])['data']['items'], 'code'));

        // Exact unit_code match remains intact.
        $this->assertSame(['12A'], array_column($gateway->execute($igContext, 'buscar_propiedades', ['unit_code' => '12A'])['data']['items'], 'code'));
        $this->assertSame([], $gateway->execute($igContext, 'buscar_propiedades', ['unit_code' => '12'])['data']['items']);

        // Multi-tenant isolation: other tenant's AR-9 in Los Arenales / Huasi Sintético never leaks.
        $all = $gateway->execute($igContext, 'buscar_propiedades', ['limit' => 10]);
        $codes = array_column($all['data']['items'], 'code');
        $this->assertNotContains('AR-9', $codes);
        $this->assertNotContains('AR-DEL', $codes);
        $this->assertNotContains('AR-RES', $codes);
        $this->assertNotContains('12H', $codes);
    }

    public function test_project_street_references_match_without_exposing_addresses_or_other_tenants(): void
    {
        $f = $this->seedTwoTenants();
        DB::table('projects')->where('tenant_id', $f['tenant']->id)->where('name', 'Huasi Sintético')
            ->update(['address' => 'Sargento Cabral 123, acceso principal']);
        DB::table('projects')->where('tenant_id', $f['tenant']->id)->where('name', 'Huasi Oculto')
            ->update(['address' => 'Sargento Cabral 999']);
        DB::table('projects')->whereIn('tenant_id', array_values(array_diff($this->tenants, [(int) $f['tenant']->id])))->where('name', 'Huasi Sintético')
            ->update(['address' => 'Sargento Cabral 555, dato ajeno']);
        $context = new ToolContext($f['tenant']->id, 0, 0, $f['web_channel_id'], 'WEB_CHAT', 0, 0, 0, (string) Str::uuid());
        $gateway = app(ToolGateway::class);

        foreach (['query', 'location', 'neighborhood'] as $filter) {
            $result = $gateway->execute($context, 'buscar_propiedades', [$filter => 'Sargento Cabral']);
            $this->assertTrue($result['ok']);
            $this->assertSame(['12A'], array_column($result['data']['items'], 'code'), $filter);
            $this->assertSame(['Huasi Sintético'], array_column($result['data']['projects'], 'project'));
            $payload = json_encode($result['data'], JSON_THROW_ON_ERROR);
            foreach (['price', 'status', 'address'] as $field) {
                $this->assertArrayNotHasKey($field, $result['data']['items'][0]);
            }
            $this->assertStringNotContainsString('dato ajeno', $payload);
            $this->assertStringNotContainsString('Sargento Cabral', $payload);
        }
        $this->assertSame([], $gateway->execute($context, 'buscar_propiedades', ['city' => 'Sargento Cabral'])['data']['items']);
        foreach (['query', 'location', 'neighborhood'] as $filter) {
            $this->assertSame([], $gateway->execute($context, 'buscar_propiedades', [$filter => 'Cabral%'])['data']['items']);
        }
    }

    public function test_public_inventory_summary_and_detail_expose_neighborhood_without_price_or_status(): void
    {
        $f = $this->seedTwoTenants();
        $inventory = app(PublicInventory::class);
        $row = $inventory->query($f['tenant']->id, true)->where('p.code', 'AR-1')->first($inventory->columns());
        $this->assertNotNull($row);

        $summary = $inventory->summary($row);
        $this->assertSame('Los Arenales', $summary['neighborhood']);
        $this->assertSame('San Salvador de Jujuy', $summary['city']);
        $this->assertArrayNotHasKey('price', $summary);
        $this->assertArrayNotHasKey('status', $summary);

        $detail = $inventory->detail($row);
        $this->assertSame('Los Arenales', $detail['neighborhood']);
        $this->assertArrayNotHasKey('price', $detail);
        $this->assertArrayNotHasKey('status', $detail);
    }

    public function test_closed_schema_and_prompt_enforce_project_and_query_rules(): void
    {
        $schema = app(BuscarPropiedades::class)->schema();
        $validator = new SchemaValidator;

        $this->assertFalse($schema['additionalProperties']);
        $this->assertNull($validator->validate($schema, ['project' => 'Huasi', 'query' => 'Reyes', 'neighborhood' => 'Los Arenales', 'location' => 'Chijra']));
        $this->assertNotNull($validator->validate($schema, ['budget' => '90000']));
        $this->assertNotNull($validator->validate($schema, ['max_price' => 90000]));
        $this->assertNotNull($validator->validate($schema, ['tenant_id' => 1]));
        $this->assertNotNull($validator->validate($schema, ['project' => 'H']));
        $this->assertNotNull($validator->validate($schema, ['neighborhood' => 'L']));
        $this->assertNotNull($validator->validate($schema, ['location' => 'C']));
        $this->assertNotNull($validator->validate($schema, ['neighborhood' => str_repeat('a', 161)]));
        $this->assertNotNull($validator->validate($schema, ['location' => str_repeat('a', 161)]));
        $this->assertNotNull($validator->validate($schema, ['query' => str_repeat('a', 161)]));

        foreach (['WEB_CHAT', 'WHATSAPP', 'INSTAGRAM_DM', 'FACEBOOK_MESSENGER'] as $channel) {
            $prompt = (new PromptBuilder)->system('Inmobiliaria', $channel, '2026-12-13', []);
            $this->assertStringContainsString('Tampoco digas "opciones disponibles"', $prompt);
            $this->assertStringContainsString('aunque pregunte solo por el precio', $prompt);
            $this->assertStringContainsString('usá buscar_propiedades con neighborhood, location, project o query', $prompt);
            $this->assertStringContainsString('nunca digas que ese proyecto o barrio no existe', $prompt);
            $this->assertStringContainsString('SIN listar códigos internos', $prompt);
            $this->assertStringContainsString('estrictamente opcional', $prompt);
            $this->assertStringContainsString('NO repitas la cifra ni el número en tu respuesta', $prompt);
            $this->assertStringContainsString('no asumas dólares ni pesos', $prompt);
            $this->assertStringContainsString('evitá preguntar por financiación', $prompt);
        }
    }

    public function test_grouped_project_and_zone_summary_escapes_limit_bias_and_keeps_visibility_and_evp200_rules(): void
    {
        ['tenant' => $tenant, 'integration' => $integration] = $this->tenantWithIntegration('META');
        $this->tenants[] = (int) $tenant->id;
        $igChannel = (int) DB::table('channel_accounts')->insertGetId([
            'tenant_id' => $tenant->id, 'integration_id' => $integration, 'public_id' => (string) Str::uuid(),
            'channel_type' => 'INSTAGRAM_DM', 'provider_account_id' => 'ig-acc-'.Str::random(6), 'display_name' => 'IG Test', 'status' => 'ACTIVE',
        ]);
        $webChannel = $this->webChannel($tenant->id, $integration);

        $mkProject = fn (int $tid, string $name, string $status = 'UNDER_CONSTRUCTION', string $city = 'San Salvador de Jujuy'): int => (int) DB::table('projects')->insertGetId([
            'tenant_id' => $tid, 'public_id' => (string) Str::uuid(), 'name' => $name, 'project_type' => 'LAND_DEVELOPMENT',
            'status' => $status, 'city' => $city, 'province' => 'Jujuy', 'total_units' => 99,
        ]);
        $projA = $mkProject($tenant->id, 'Proyecto Alfa', 'UNDER_CONSTRUCTION', 'San Salvador de Jujuy');
        $projB = $mkProject($tenant->id, 'Proyecto Beta', 'PRE_SALE', 'Palpalá');
        $projC = $mkProject($tenant->id, 'Proyecto Gamma', 'COMPLETED', 'Yala');
        $projPlanning = $mkProject($tenant->id, 'Proyecto Planificación', 'PLANNING', 'Tilcara');
        $projHidden = $mkProject($tenant->id, 'Proyecto Oculto', 'UNDER_CONSTRUCTION', 'Humahuaca');
        $projNoLanding = $mkProject($tenant->id, 'Proyecto Sin Landing', 'UNDER_CONSTRUCTION', 'Perico');

        foreach ([$projA, $projB, $projC, $projPlanning, $projHidden] as $pid) {
            DB::table('project_landing')->insert([
                'tenant_id' => $tenant->id, 'project_id' => $pid, 'slug' => 'p-'.$pid.'-'.Str::random(4),
                'is_visible' => $pid !== $projHidden, 'content' => json_encode([]),
            ]);
        }

        $insertProp = function (int $tid, ?int $pid, string $code, string $city, string $neighborhood, string $status = 'AVAILABLE', ?CarbonImmutable $updatedAt = null, bool $deleted = false): void {
            $ts = ($updatedAt ?? now())->format('Y-m-d H:i:s.v');
            DB::table('properties')->insert([
                'tenant_id' => $tid, 'project_id' => $pid, 'public_id' => (string) Str::uuid(), 'code' => $code,
                'title' => 'Lote '.$code, 'operation' => 'SALE', 'category' => 'LOT', 'status' => $status,
                'price' => '75000.00', 'currency_code' => 'USD', 'city' => $city, 'province' => 'Jujuy',
                'neighborhood' => $neighborhood, 'updated_at' => $ts, 'deleted_at' => $deleted ? $ts : null,
            ]);
        };

        $recent = now()->toImmutable();
        $older = $recent->subHours(2);
        // 6 most recently updated units are ALL in Proyecto Alfa -> default limit=5 items contains only Alfa.
        for ($i = 1; $i <= 6; $i++) {
            $insertProp($tenant->id, $projA, 'ALFA-'.$i, 'San Salvador de Jujuy', 'Reyes', 'AVAILABLE', $recent->subSeconds($i));
        }
        $insertProp($tenant->id, $projB, 'BETA-1', 'Palpalá', 'Alto Padilla', 'AVAILABLE', $older);
        $insertProp($tenant->id, $projC, 'GAMMA-1', 'Yala', 'Lozano', 'AVAILABLE', $older);
        $insertProp($tenant->id, $projNoLanding, 'NOLAND-1', 'Perico', 'Centro Perico', 'AVAILABLE', $older);
        // Excluded states: RESERVED, SOLD, deleted, PLANNING, hidden landing.
        $insertProp($tenant->id, $projPlanning, 'PLAN-1', 'Tilcara', 'Barrio Plan', 'AVAILABLE', $recent);
        $insertProp($tenant->id, $projHidden, 'HID-1', 'Humahuaca', 'Barrio Oculto', 'AVAILABLE', $recent);
        $insertProp($tenant->id, $mkProject($tenant->id, 'Proyecto Reservado', 'UNDER_CONSTRUCTION', 'Monterrico'), 'RES-1', 'Monterrico', 'Barrio Res', 'RESERVED', $recent);
        $insertProp($tenant->id, $mkProject($tenant->id, 'Proyecto Vendido', 'UNDER_CONSTRUCTION', 'El Carmen'), 'SOLD-1', 'El Carmen', 'Barrio Sold', 'SOLD', $recent);
        $insertProp($tenant->id, $mkProject($tenant->id, 'Proyecto Borrado', 'UNDER_CONSTRUCTION', 'La Quiaca'), 'DEL-1', 'La Quiaca', 'Barrio Del', 'AVAILABLE', $recent, deleted: true);

        // Foreign tenant with another project must never appear.
        $other = Tenant::factory()->create();
        $this->tenants[] = (int) $other->id;
        $otherProj = $mkProject($other->id, 'Proyecto Ajeno', 'UNDER_CONSTRUCTION', 'Salta');
        DB::table('project_landing')->insert([
            'tenant_id' => $other->id, 'project_id' => $otherProj, 'slug' => 'ajeno-'.Str::random(4),
            'is_visible' => true, 'content' => json_encode([]),
        ]);
        $insertProp($other->id, $otherProj, 'AJ-1', 'Salta', 'Tres Cerritos', 'AVAILABLE', $recent);

        $gateway = app(ToolGateway::class);
        $webCtx = new ToolContext($tenant->id, 0, 0, $webChannel['id'], 'WEB_CHAT', 0, 0, 0, (string) Str::uuid());
        $igCtx = new ToolContext($tenant->id, 0, 0, $igChannel, 'INSTAGRAM_DM', 0, 0, 0, (string) Str::uuid());

        $webRes = $gateway->execute($webCtx, 'buscar_propiedades', ['category' => 'LOT']);
        $this->assertTrue($webRes['ok']);
        $this->assertSame(['Proyecto Alfa'], array_values(array_unique(array_column($webRes['data']['items'], 'project'))));
        $this->assertTrue($webRes['data']['more_results']);

        $insertProp($tenant->id, $projA, 'ALFA-COCHERA', 'San Salvador de Jujuy', 'Reyes', 'AVAILABLE', $older);
        $insertProp($tenant->id, $projA, 'ALFA-VENDIDO', 'San Salvador de Jujuy', 'Reyes', 'SOLD', $older);
        $insertProp($tenant->id, $projA, 'ALFA-BORRADO', 'San Salvador de Jujuy', 'Reyes', 'AVAILABLE', $older, deleted: true);
        DB::table('properties')->where('tenant_id', $tenant->id)->where('code', 'ALFA-COCHERA')->update(['category' => 'GARAGE']);

        $areaByCode = ['ALFA-1' => '412.50', 'ALFA-6' => '300.00', 'ALFA-COCHERA' => '12.00',
            'ALFA-VENDIDO' => '600.00', 'ALFA-BORRADO' => '100.00', 'BETA-1' => '220.00', 'AJ-1' => '1.00'];
        foreach ($areaByCode as $code => $area) {
            DB::table('properties')->where('code', $code)->whereIn('tenant_id', [(int) $tenant->id, (int) $other->id])
                ->update(['area_m2' => $area]);
        }
        $limited = $gateway->execute($webCtx, 'buscar_propiedades', ['category' => 'LOT', 'limit' => 1]);
        $this->assertTrue($limited['ok']);
        $byName = array_column($limited['data']['projects'], null, 'project');
        $this->assertSame('300.00', $byName['Proyecto Alfa']['area_m2_min']);
        $this->assertSame('412.50', $byName['Proyecto Alfa']['area_m2_max']);
        $this->assertSame('220.00', $byName['Proyecto Beta']['area_m2_min']);
        $this->assertNull($byName['Proyecto Gamma']['area_m2_min']);
        $this->assertArrayNotHasKey('Proyecto Ajeno', $byName);
        $wide = $gateway->execute($webCtx, 'buscar_propiedades', ['project' => 'Proyecto Alfa', 'limit' => 1]);
        $this->assertTrue($wide['ok']);
        $areasByCategory = array_column($wide['data']['projects'], 'area_m2_min', 'category');
        $this->assertSame(['GARAGE' => '12.00', 'LOT' => '300.00'], $areasByCategory);

        // Project Beta and Project Gamma STILL appear in projects and zones despite limit = 5 items bias.
        $webProjects = array_column($webRes['data']['projects'], 'project');
        $this->assertSame(['Proyecto Alfa', 'Proyecto Beta', 'Proyecto Gamma'], $webProjects);
        $this->assertNotContains('Proyecto Sin Landing', $webProjects);
        $this->assertNotContains('Proyecto Oculto', $webProjects);
        $this->assertNotContains('Proyecto Planificación', $webProjects);
        $this->assertNotContains('Proyecto Reservado', $webProjects);
        $this->assertNotContains('Proyecto Vendido', $webProjects);
        $this->assertNotContains('Proyecto Borrado', $webProjects);
        $this->assertNotContains('Proyecto Ajeno', $webProjects);

        $webCities = array_column($webRes['data']['zones'], 'city');
        $this->assertSame(['Palpalá', 'San Salvador de Jujuy', 'Yala'], $webCities);

        // EVP-200: zero unit counts, stock, price or status in summary rows.
        foreach ([...$webRes['data']['projects'], ...$webRes['data']['zones']] as $entry) {
            foreach (['code', 'unit_code', 'count', 'total_units', 'available_units', 'stock', 'price', 'status', 'availability'] as $forbiddenKey) {
                $this->assertArrayNotHasKey($forbiddenKey, $entry);
            }
        }

        // Non-web channel (INSTAGRAM_DM / WHATSAPP) sees Proyecto Sin Landing, still hides is_visible=false and foreign/excluded.
        $igRes = $gateway->execute($igCtx, 'buscar_propiedades', ['category' => 'LOT']);
        $this->assertSame(['Proyecto Alfa', 'Proyecto Beta', 'Proyecto Gamma', 'Proyecto Sin Landing'], array_column($igRes['data']['projects'], 'project'));

        // Specific unit_code lookup omits grouped projects/zones summary cleanly.
        $unitRes = $gateway->execute($webCtx, 'buscar_propiedades', ['unit_code' => 'BETA-1']);
        $this->assertTrue($unitRes['ok']);
        $this->assertSame(['BETA-1'], array_column($unitRes['data']['items'], 'code'));
        $this->assertArrayNotHasKey('projects', $unitRes['data']);
        $this->assertArrayNotHasKey('zones', $unitRes['data']);

        // EVP-200: budget filter remains rejected on buscar_propiedades.
        $this->assertSame('VALIDATION_ERROR', $gateway->execute($webCtx, 'buscar_propiedades', ['budget' => ['amount' => '80000', 'currency' => 'USD']])['error']['code']);
    }

    /** @return array<string, mixed> */
    private function seedTwoTenants(): array
    {
        ['tenant' => $tenant, 'integration' => $integration] = $this->tenantWithIntegration('META');
        $this->tenants[] = (int) $tenant->id;
        $channelId = (int) DB::table('channel_accounts')->insertGetId([
            'tenant_id' => $tenant->id, 'integration_id' => $integration, 'public_id' => (string) Str::uuid(),
            'channel_type' => 'INSTAGRAM_DM', 'provider_account_id' => 'ig-acc-'.Str::random(6), 'display_name' => 'IG Test', 'status' => 'ACTIVE',
        ]);
        $webIntegrationId = (int) DB::table('integration_connections')->insertGetId([
            'tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'provider' => 'WEB',
            'name' => 'Web Test', 'status' => 'ACTIVE',
        ]);
        $webChannelId = (int) DB::table('channel_accounts')->insertGetId([
            'tenant_id' => $tenant->id, 'integration_id' => $webIntegrationId, 'public_id' => (string) Str::uuid(),
            'channel_type' => 'WEB_CHAT', 'provider_account_id' => 'web-acc-'.Str::random(6), 'display_name' => 'Web Test', 'status' => 'ACTIVE',
        ]);

        $project = fn (int $tid, string $name, string $status = 'UNDER_CONSTRUCTION'): int => (int) DB::table('projects')->insertGetId([
            'tenant_id' => $tid, 'public_id' => (string) Str::uuid(), 'name' => $name, 'project_type' => 'LAND_DEVELOPMENT',
            'status' => $status, 'city' => 'San Salvador de Jujuy', 'province' => 'Jujuy',
        ]);
        $huasiId = $project($tenant->id, 'Huasi Sintético');
        $colinasId = $project($tenant->id, 'Colinas Sintético'); // no project_landing row: visible on IG, hidden on WEB_CHAT
        $arenalesId = $project($tenant->id, 'Arenales Sintético');
        $hiddenId = $project($tenant->id, 'Huasi Oculto');
        foreach ([$huasiId, $arenalesId] as $visibleProjectId) {
            DB::table('project_landing')->insert([
                'tenant_id' => $tenant->id, 'project_id' => $visibleProjectId, 'slug' => 'visible-'.$visibleProjectId.'-'.Str::random(6),
                'is_visible' => true, 'content' => json_encode([]),
            ]);
        }
        DB::table('project_landing')->insert([
            'tenant_id' => $tenant->id, 'project_id' => $hiddenId, 'slug' => 'huasi-oculto-'.Str::random(6),
            'is_visible' => false, 'content' => json_encode([]),
        ]);

        $prop = function (int $tid, ?int $pid, string $code, string $title, string $neighborhood, string $status = 'AVAILABLE', ?string $description = null, string $city = 'San Salvador de Jujuy', bool $deleted = false): void {
            DB::table('properties')->insert([
                'tenant_id' => $tid, 'project_id' => $pid, 'public_id' => (string) Str::uuid(), 'code' => $code,
                'title' => $title, 'operation' => 'SALE', 'category' => 'LOT', 'status' => $status,
                'price' => '85000.00', 'currency_code' => 'USD', 'city' => $city,
                'province' => 'Jujuy', 'neighborhood' => $neighborhood, 'description' => $description,
                'deleted_at' => $deleted ? now() : null,
            ]);
        };
        $prop($tenant->id, $huasiId, '12A', 'Lote 12A', 'Villa Jardín de Reyes', 'AVAILABLE', 'Oferta especial 85000 USD en 36 cuotas');
        $prop($tenant->id, $huasiId, '12B', 'Lote 12B', 'Villa Jardín de Reyes', 'RESERVED');
        $prop($tenant->id, $hiddenId, '12H', 'Lote 12H', 'Villa Jardín de Reyes');
        $prop($tenant->id, $colinasId, 'C-7', 'Lote Esquina C-7', 'Alto Padilla');
        $prop($tenant->id, $arenalesId, 'AR-1', 'Lote AR-1', 'Los Arenales');
        $prop($tenant->id, $arenalesId, 'AR-RES', 'Lote AR-RES', 'Los Arenales', 'RESERVED');
        $prop($tenant->id, $arenalesId, 'AR-DEL', 'Lote AR-DEL', 'Los Arenales', 'AVAILABLE', null, 'San Salvador de Jujuy', true);
        $prop($tenant->id, null, 'CH-1', 'Terreno Chijra', 'Chijra');
        $prop($tenant->id, null, 'P-1', 'Lote Palpalá', 'Centro Palpalá', 'AVAILABLE', null, 'Palpalá');

        // Foreign tenant with the exact same project name, neighborhood, and unit code must stay isolated.
        $other = Tenant::factory()->create();
        $this->tenants[] = (int) $other->id;
        $otherHuasi = $project($other->id, 'Huasi Sintético');
        $otherArenales = $project($other->id, 'Arenales Sintético');
        DB::table('project_landing')->insert([
            'tenant_id' => $other->id, 'project_id' => $otherArenales, 'slug' => 'other-arenales-'.Str::random(6),
            'is_visible' => true, 'content' => json_encode([]),
        ]);
        $prop($other->id, $otherHuasi, '12A', 'Lote Ajeno 12A', 'Reyes Ajeno');
        $prop($other->id, $otherArenales, 'AR-9', 'Lote Ajeno AR-9', 'Los Arenales');

        return ['tenant' => $tenant, 'channel_id' => $channelId, 'web_channel_id' => $webChannelId];
    }
}
