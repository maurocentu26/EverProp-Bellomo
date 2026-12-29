<?php

namespace Tests\Feature\Inventory;

use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Inventory\Services\ProjectLanding;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/** EVP-360: videos and images of the landing's promotion pop-up. */
final class LandingPromotionTest extends TestCase
{
    use DatabaseTransactions;

    private const ADMIN = '/api/v1/admin/web/promotions';

    private const PUBLIC = '/api/v1/public/landing/promotions';

    private function identity(string $role = 'TENANT_ADMIN', ?Tenant $tenant = null): Tenant
    {
        // The router keeps each controller, and its tenant, between the requests of one test.
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        $tenant ??= Tenant::factory()->create();
        $this->actingAs(User::factory()->for($tenant)->create(['role_code' => RoleCode::from($role)->value]));
        $this->withHeaders(['X-Everprop-Tenant' => $tenant->public_id, 'Origin' => 'http://localhost:3000']);

        return $tenant;
    }

    private function project(Tenant $tenant, string $slug, bool $visible = true): object
    {
        $id = DB::table('projects')->insertGetId([
            'tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'name' => 'Inventario '.$slug,
            'project_type' => 'LAND_DEVELOPMENT', 'status' => 'PRE_SALE', 'total_units' => 0, 'city' => 'Jujuy', 'province' => 'Jujuy',
        ]);
        DB::table('project_landing')->insert(['tenant_id' => $tenant->id, 'project_id' => $id, 'slug' => $slug,
            'is_visible' => $visible, 'content' => json_encode(['name' => 'Web '.$slug], JSON_THROW_ON_ERROR)]);

        return DB::table('projects')->find($id);
    }

    private function asset(object $project, string $name, string $mime = 'video/mp4'): string
    {
        $url = ProjectLanding::ASSET_PREFIX.'proyectos/'.$name;
        DB::table('project_landing_assets')->insert(['tenant_id' => $project->tenant_id, 'project_id' => $project->id,
            'url' => $url, 'mime_type' => $mime, 'title' => $name]);

        return $url;
    }

    /** @return array{project_public_id: string, media_url: string, is_active: bool} */
    private function reel(object $project, string $url, bool $active = true): array
    {
        return ['project_public_id' => $project->public_id, 'media_url' => $url, 'is_active' => $active];
    }

    public function test_list_is_saved_whole_in_order_and_only_active_visible_reels_are_public(): void
    {
        $tenant = $this->identity();
        [$a, $b, $hidden] = [$this->project($tenant, 'loteo-a'), $this->project($tenant, 'loteo-b'), $this->project($tenant, 'oculto', false)];
        [$videoA, $videoB, $videoHidden] = [$this->asset($a, 'a.mp4'), $this->asset($b, 'b.mp4'), $this->asset($hidden, 'c.mp4')];
        $this->getJson(self::ADMIN)->assertOk()->assertExactJson(['data' => []]);
        $this->getJson(self::PUBLIC)->assertOk()->assertExactJson(['schema_version' => '1.0', 'data' => []]);

        $this->putJson(self::ADMIN, ['promotions' => [$this->reel($b, $videoB), $this->reel($hidden, $videoHidden), $this->reel($a, $videoA)]])
            ->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('data.0', [
                'project_public_id' => $b->public_id, 'project_name' => 'Web loteo-b', 'project_visible' => true,
                'media_url' => $videoB, 'media_type' => 'video', 'is_active' => true,
            ])->assertJsonPath('data.1.project_visible', false);
        $public = $this->getJson(self::PUBLIC)->assertOk()->assertExactJson(['schema_version' => '1.0', 'data' => [
            ['project_slug' => 'loteo-b', 'video_url' => $videoB], ['project_slug' => 'loteo-a', 'video_url' => $videoA],
        ]]);
        $this->assertStringContainsString('no-store', (string) $public->headers->get('Cache-Control'));

        // Reordered and paused, then a deleted project and an emptied list.
        $this->putJson(self::ADMIN, ['promotions' => [$this->reel($a, $videoA), $this->reel($b, $videoB, false)]])->assertOk();
        $this->getJson(self::PUBLIC)->assertJsonPath('data', [['project_slug' => 'loteo-a', 'video_url' => $videoA]]);
        DB::table('projects')->where('id', $a->id)->update(['deleted_at' => now()]);
        $this->getJson(self::PUBLIC)->assertJsonCount(0, 'data');
        $this->getJson(self::ADMIN)->assertJsonPath('data.0.project_visible', false);
        $this->putJson(self::ADMIN, ['promotions' => []])->assertOk()->assertExactJson(['data' => []]);
    }

    public function test_images_share_the_list_with_videos_and_are_published_apart(): void
    {
        $tenant = $this->identity();
        [$a, $b] = [$this->project($tenant, 'loteo-a'), $this->project($tenant, 'loteo-b')];
        [$image, $video] = [$this->asset($a, 'placa.webp', 'image/webp'), $this->asset($b, 'b.mp4')];

        $this->putJson(self::ADMIN, ['promotions' => [$this->reel($a, $image), $this->reel($b, $video)]])->assertOk()
            ->assertJsonPath('data.0.media_type', 'image')->assertJsonPath('data.0.media_url', $image)->assertJsonPath('data.1.media_type', 'video');
        $this->getJson(self::PUBLIC)->assertOk()->assertExactJson(['schema_version' => '1.0', 'data' => [
            ['project_slug' => 'loteo-a', 'image_url' => $image], ['project_slug' => 'loteo-b', 'video_url' => $video],
        ]]);
        $this->deleteJson('/api/v1/admin/projects/'.$a->public_id.'/landing/media', ['url' => $image])->assertUnprocessable()->assertJsonValidationErrors('url');
    }

    public function test_more_than_three_and_invalid_reels_change_nothing(): void
    {
        $tenant = $this->identity();
        $project = $this->project($tenant, 'loteo-a');
        $other = $this->project($tenant, 'loteo-b');
        $urls = array_map(fn (int $n): string => $this->asset($project, "reel-{$n}.mp4"), [1, 2, 3, 4]);
        $pdf = $this->asset($project, 'plano.pdf', 'application/pdf');
        $this->putJson(self::ADMIN, ['promotions' => [$this->reel($project, $urls[0])]])->assertOk();

        $this->putJson(self::ADMIN, ['promotions' => array_map(fn (string $url): array => $this->reel($project, $url), $urls)])
            ->assertUnprocessable()->assertJsonValidationErrors(['promotions' => 'hasta 3']);
        $this->putJson(self::ADMIN, ['promotions' => [$this->reel($project, $urls[0]), $this->reel($project, $urls[0])]])
            ->assertUnprocessable()->assertJsonValidationErrors('promotions.0.media_url');
        foreach ([$this->reel($project, $pdf), $this->reel($other, $urls[1]), $this->reel($project, ProjectLanding::ASSET_PREFIX.'no-registrado.mp4')] as $bad) {
            $this->putJson(self::ADMIN, ['promotions' => [$bad]])->assertUnprocessable()->assertJsonValidationErrors('promotions.0.media_url');
        }
        $this->putJson(self::ADMIN, [])->assertUnprocessable()->assertJsonValidationErrors('promotions');
        $this->getJson(self::ADMIN)->assertJsonCount(1, 'data')->assertJsonPath('data.0.media_url', $urls[0]);

        // The database holds the limit too.
        $this->expectException(QueryException::class);
        DB::table('landing_promotions')->insert(['tenant_id' => $tenant->id, 'position' => 4, 'updated_at' => now(),
            'asset_id' => DB::table('project_landing_assets')->where('url', $urls[3])->value('id')]);
    }

    public function test_another_tenant_never_reads_nor_changes_the_reels(): void
    {
        $owner = $this->identity();
        $project = $this->project($owner, 'loteo-a');
        $url = $this->asset($project, 'a.mp4');
        $this->putJson(self::ADMIN, ['promotions' => [$this->reel($project, $url)]])->assertOk();

        $this->identity();
        $this->getJson(self::ADMIN)->assertOk()->assertExactJson(['data' => []]);
        $this->getJson(self::PUBLIC)->assertJsonCount(0, 'data');
        $this->putJson(self::ADMIN, ['promotions' => [$this->reel($project, $url)]])->assertUnprocessable();
        $this->putJson(self::ADMIN, ['tenant_id' => $owner->id, 'promotions' => []])->assertUnprocessable()->assertJsonValidationErrors('tenant_id');
        $this->putJson(self::ADMIN, ['promotions' => []])->assertOk();
        $this->assertDatabaseCount('landing_promotions', 1);
        $this->assertDatabaseHas('landing_promotions', ['tenant_id' => $owner->id, 'position' => 1]);
    }

    public function test_changing_the_list_needs_publish_on_every_project_involved(): void
    {
        $tenant = $this->identity();
        [$a, $b] = [$this->project($tenant, 'loteo-a'), $this->project($tenant, 'loteo-b')];
        [$videoA, $videoB] = [$this->asset($a, 'a.mp4'), $this->asset($b, 'b.mp4')];
        $this->putJson(self::ADMIN, ['promotions' => [$this->reel($a, $videoA), $this->reel($b, $videoB)]])->assertOk();

        foreach (['SALES_ADVISOR', 'READ_ONLY'] as $role) {
            $this->identity($role, $tenant);
            $this->putJson(self::ADMIN, ['promotions' => []])->assertForbidden();
        }

        // An administrator limited to one project sees its reel and cannot drop the other one by saving that partial list.
        $this->identity('TENANT_ADMIN', $tenant);
        DB::table('user_inventory_settings')->insert(['tenant_id' => $tenant->id, 'user_id' => auth()->id(), 'workspace_mode' => 'BOTH',
            'visibility_mode' => 'SCOPED', 'can_manage_inventory' => true, 'can_manage_prices' => false, 'can_view_prices' => true]);
        DB::table('user_inventory_scopes')->insert(['tenant_id' => $tenant->id, 'user_id' => auth()->id(), 'scope_type' => 'PROJECT',
            'project_id' => $a->id, 'can_view' => true, 'can_edit' => true]);
        $this->getJson(self::ADMIN)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.media_url', $videoA);
        $this->putJson(self::ADMIN, ['promotions' => [$this->reel($a, $videoA)]])->assertForbidden();
        $this->assertSame(2, DB::table('landing_promotions')->where('tenant_id', $tenant->id)->count());

        $this->app['auth']->forgetGuards();
        $this->putJson(self::ADMIN, ['promotions' => []])->assertUnauthorized();
    }

    public function test_a_video_in_a_promotion_cannot_be_deleted_from_the_project(): void
    {
        $tenant = $this->identity();
        $project = $this->project($tenant, 'loteo-a');
        $url = $this->asset($project, 'a.mp4');
        $media = '/api/v1/admin/projects/'.$project->public_id.'/landing/media';
        $this->putJson(self::ADMIN, ['promotions' => [$this->reel($project, $url, false)]])->assertOk();
        $this->deleteJson($media, ['url' => $url])->assertUnprocessable()->assertJsonValidationErrors('url');
        $this->putJson(self::ADMIN, ['promotions' => []])->assertOk();
        $this->deleteJson($media, ['url' => $url])->assertOk()->assertJsonPath('deleted', true);
    }
}
