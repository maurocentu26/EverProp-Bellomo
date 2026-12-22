<?php

namespace Tests\Feature\AgentRuntime;

use App\Domain\AgentRuntime\Tools\WidgetProjectCards;
use App\Domain\Inventory\Services\ProjectLanding;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class WidgetProjectCardsTextTest extends TestCase
{
    use DatabaseTransactions;

    public function test_project_cards_keep_public_numbered_names_and_refuse_real_unit_codes_and_unsafe_text(): void
    {
        $tenantId = (int) Tenant::factory()->create()->id;
        $foreignId = (int) Tenant::factory()->create()->id;
        foreach ([[$tenantId, 'AB-12'], [$tenantId, 'V7'], [$foreignId, 'PV-24']] as [$owner, $code]) {
            DB::table('properties')->insert([
                'tenant_id' => $owner, 'public_id' => (string) Str::uuid(), 'code' => $code,
                'title' => 'Unidad sintética', 'operation' => 'SALE', 'category' => 'LOT',
                'status' => 'SOLD', 'city' => 'Ciudad sintética', 'province' => 'Jujuy',
            ]);
        }

        $cover = ProjectLanding::ASSET_PREFIX.'residencial.webp';
        $numbered = $this->project($tenantId, 'Residencial 7', 'residencial-7', [
            'slogan' => 'Proyecto junto al parque v7.',
            'description' => 'Vista hacia el parque v7.',
            'features' => ['Senderos interiores', 'Sendero hacia el parque v7'],
            'cover' => ['url' => $cover, 'alt' => 'Vista hacia el parque v7'],
        ]);
        $year = $this->project($tenantId, 'Residencial 2026', 'residencial-2026', [
            'slogan' => 'Hay lotes disponibles.',
            'description' => 'Los lotes cuestan USD 15000.',
        ]);
        $sameAsForeignCode = $this->project($tenantId, 'Colección PV-24', 'coleccion-pv-24');
        $localCode = $this->project($tenantId, 'Colección AB – 12', 'coleccion-ab-12');
        $markup = $this->project($tenantId, '<b>Residencial</b>', 'residencial-html');
        $instruction = $this->project($tenantId, 'Nota para el asistente', 'residencial-nota');
        $availability = $this->project($tenantId, 'Residencial 2 con lotes disponibles', 'residencial-disponibilidad');
        $price = $this->project($tenantId, 'Residencial 2 cuesta USD 15.000', 'residencial-precio');

        $service = app(WidgetProjectCards::class);
        $options = array_column($service->options($tenantId), 'name', 'id');
        $this->assertEqualsCanonicalizing([$numbered, $year, $sameAsForeignCode], array_keys($options));
        $this->assertSame('Residencial 7', $options[$numbered]);
        $this->assertSame('Residencial 2026', $options[$year]);
        $this->assertSame('Colección PV-24', $options[$sameAsForeignCode]);
        $this->assertSame([$numbered], $service->allowedIds($tenantId, [$localCode, $numbered]));

        $message = static fn (int $sequence, string ...$ids): object => (object) [
            'direction' => 'OUTBOUND', 'sender_type' => 'BOT', 'sequence' => $sequence,
            'metadata_json' => json_encode(['rich_project_ids' => $ids], JSON_THROW_ON_ERROR),
        ];
        $cards = $service->forMessages($tenantId, [
            $message(1, $numbered, $localCode),
            $message(2, $markup, $instruction),
            $message(3, $availability, $price),
            $message(4, $year),
        ]);
        $this->assertSame([$numbered], array_column($cards[1], 'id'));
        $this->assertSame('Residencial 7', $cards[1][0]['name']);
        $this->assertNull($cards[1][0]['slogan']);
        $this->assertNull($cards[1][0]['description']);
        $this->assertSame(['Senderos interiores'], $cards[1][0]['amenities']);
        $this->assertSame([['url' => $cover, 'alt' => 'Residencial 7']], $cards[1][0]['images']);
        $this->assertSame([], $cards[2]);
        $this->assertSame([], $cards[3]);
        $this->assertNull($cards[4][0]['slogan']);
        $this->assertNull($cards[4][0]['description']);
    }

    /** @param array<string, mixed> $content */
    private function project(int $tenantId, string $name, string $slug, array $content = []): string
    {
        $publicId = (string) Str::uuid();
        $id = DB::table('projects')->insertGetId([
            'tenant_id' => $tenantId, 'public_id' => $publicId, 'name' => $name,
            'project_type' => 'BUILDING', 'status' => 'PRE_SALE',
            'city' => 'Ciudad sintética', 'province' => 'Jujuy',
        ]);
        DB::table('project_landing')->insert([
            'tenant_id' => $tenantId, 'project_id' => $id, 'slug' => $slug, 'is_visible' => true,
            'content' => json_encode($content, JSON_THROW_ON_ERROR),
        ]);
        if (isset($content['cover']['url'])) {
            DB::table('project_landing_assets')->insert([
                'tenant_id' => $tenantId, 'project_id' => $id, 'url' => $content['cover']['url'],
                'mime_type' => 'image/webp', 'title' => 'Vista del proyecto',
            ]);
        }

        return $publicId;
    }
}
