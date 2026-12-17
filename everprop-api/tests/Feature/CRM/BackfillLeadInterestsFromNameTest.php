<?php

namespace Tests\Feature\CRM;

use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use SplTempFileObject;
use Tests\TestCase;

final class BackfillLeadInterestsFromNameTest extends TestCase
{
    use DatabaseTransactions;

    public function test_dry_run_reports_whole_word_matches_with_the_most_specific_project_without_writing(): void
    {
        $tenant = Tenant::factory()->create();
        $this->project($tenant, 'La Arbolada');
        $this->project($tenant, 'La Arbolada 2');
        $this->project($tenant, 'Loteo Los Arenales');
        $long = $this->lead($tenant, 'María - LOTEÓ LA ÁRBOLADA 2');
        $middle = $this->lead($tenant, 'Álvaro / Arenales — Núñez');
        $none = $this->lead($tenant, 'Alberto Arenalesco');

        $rows = $this->runCommand($tenant);

        $this->assertSame(['María - LOTEÓ LA ÁRBOLADA 2', 'La Arbolada 2', 'María', 'CREAR'], $rows[$long->public_id]);
        $this->assertSame(['Álvaro / Arenales — Núñez', 'Loteo Los Arenales', 'Álvaro Núñez', 'CREAR'], $rows[$middle->public_id]);
        $this->assertSame(['Alberto Arenalesco', '', 'Alberto Arenalesco', 'SIN_COINCIDENCIA'], $rows[$none->public_id]);
        $this->assertDatabaseMissing('lead_interests', ['tenant_id' => $tenant->id]);
        $this->assertDatabaseMissing('audit_logs', ['tenant_id' => $tenant->id]);
        $this->assertDatabaseHas('contacts', ['id' => $long->contact_id, 'display_name' => 'María - LOTEÓ LA ÁRBOLADA 2']);
        $this->assertDatabaseHas('leads', ['id' => $long->id, 'title' => 'Interés: María - LOTEÓ LA ÁRBOLADA 2', 'version' => 1]);
    }

    public function test_apply_creates_a_project_only_sale_cleans_names_and_audits_each_change_once(): void
    {
        $tenant = Tenant::factory()->create();
        $project = $this->project($tenant, 'Loteo Los Arenales');
        $new = $this->lead($tenant, 'Ana - Arenales');
        $existing = $this->lead($tenant, 'Beatriz Arenales');
        $empty = $this->lead($tenant, 'Arenales');
        $oneLetter = $this->lead($tenant, "A\u{0301} - Arenales");
        $unchangedTitle = $this->lead($tenant, 'Cristina - Arenales', 'Seguimiento por formulario');
        DB::table('lead_interests')->insert([
            'tenant_id' => $tenant->id, 'lead_id' => $existing->id, 'project_id' => $project,
            'operation' => 'RENT', 'public_id' => (string) Str::uuid(),
        ]);

        $rows = $this->runCommand($tenant, apply: true);

        $this->assertSame('CREAR', $rows[$new->public_id][3]);
        $this->assertSame('YA_TENÍA', $rows[$existing->public_id][3]);
        $this->assertSame('NOMBRE_NO_LIMPIABLE', $rows[$empty->public_id][3]);
        $this->assertSame('NOMBRE_NO_LIMPIABLE', $rows[$oneLetter->public_id][3]);
        $this->assertDatabaseHas('contacts', ['id' => $new->contact_id, 'display_name' => 'Ana', 'first_name' => 'Ana']);
        $this->assertDatabaseHas('contacts', ['id' => $existing->contact_id, 'display_name' => 'Beatriz']);
        $this->assertDatabaseHas('contacts', ['id' => $empty->contact_id, 'display_name' => 'Arenales']);
        $this->assertDatabaseHas('leads', ['id' => $new->id, 'title' => 'Interés: Ana', 'version' => 2]);
        $this->assertDatabaseHas('leads', ['id' => $unchangedTitle->id, 'title' => 'Seguimiento por formulario', 'version' => 2]);
        $this->assertDatabaseHas('lead_interests', [
            'tenant_id' => $tenant->id, 'lead_id' => $new->id, 'project_id' => $project, 'property_id' => null, 'operation' => 'SALE',
        ]);
        $this->assertDatabaseHas('lead_interests', ['lead_id' => $empty->id, 'project_id' => $project, 'operation' => 'SALE']);
        $this->assertDatabaseHas('lead_interests', ['lead_id' => $existing->id, 'project_id' => $project, 'operation' => 'RENT']);
        $this->assertDatabaseMissing('lead_interests', ['lead_id' => $existing->id, 'operation' => 'SALE']);
        $this->assertDatabaseMissing('lead_properties', ['tenant_id' => $tenant->id]);

        $audit = DB::table('audit_logs')->where('tenant_id', $tenant->id)->where('entity_id', $new->id)->first();
        $this->assertSame('SYSTEM', $audit->actor_type);
        $this->assertNull($audit->actor_user_id);
        $this->assertSame('BACKFILL_NAME', $audit->action_code);
        $this->assertSame('Ana - Arenales', json_decode($audit->before_json, true, flags: JSON_THROW_ON_ERROR)['name']);
        $this->assertSame('EVP-305', json_decode($audit->metadata_json, true, flags: JSON_THROW_ON_ERROR)['ticket']);
        $this->assertSame(
            DB::table('lead_interests')->where('lead_id', $new->id)->value('id'),
            json_decode($audit->after_json, true, flags: JSON_THROW_ON_ERROR)['created_interest_id']
        );

        $this->runCommand($tenant, apply: true);

        $this->assertSame(5, DB::table('lead_interests')->where('tenant_id', $tenant->id)->count());
        $this->assertSame(5, DB::table('audit_logs')->where('tenant_id', $tenant->id)->count());
        $this->assertDatabaseHas('leads', ['id' => $new->id, 'version' => 2]);
    }

    public function test_apply_stores_the_first_word_separately_from_the_clean_full_name(): void
    {
        $tenant = Tenant::factory()->create();
        $this->project($tenant, 'Arenales');
        $lead = $this->lead($tenant, "Álvaro\u{00A0}del Valle - Arenales");
        $longFirstName = str_repeat('Á', 125);
        $longLead = $this->lead($tenant, $longFirstName.' Núñez - Arenales');

        $this->runCommand($tenant, apply: true);

        $contact = DB::table('contacts')->where('id', $lead->contact_id)->first(['display_name', 'first_name']);
        $this->assertSame(['display_name' => 'Álvaro del Valle', 'first_name' => 'Álvaro'], (array) $contact);
        $longContact = DB::table('contacts')->where('id', $longLead->contact_id)->first(['display_name', 'first_name']);
        $this->assertSame([
            'display_name' => $longFirstName.' Núñez', 'first_name' => str_repeat('Á', 120),
        ], (array) $longContact);
    }

    public function test_dry_run_matches_a_project_with_or_without_its_leading_el(): void
    {
        $tenant = Tenant::factory()->create();
        $this->project($tenant, 'El Rocío');
        $this->project($tenant, 'Arenales');
        $short = $this->lead($tenant, 'Lucía Del Valle - Rocio');
        $full = $this->lead($tenant, 'Mauro Pérez - EL ROCÍO');
        $particle = $this->lead($tenant, 'Miguel Del Arenales — Valle');
        $otherParticle = $this->lead($tenant, 'Juan El Arenales — Vidal');
        $prefix = $this->lead($tenant, 'Emilia Rocioland');

        $rows = $this->runCommand($tenant);

        $this->assertSame(['Lucía Del Valle - Rocio', 'El Rocío', 'Lucía Del Valle', 'CREAR'], $rows[$short->public_id]);
        $this->assertSame(['Mauro Pérez - EL ROCÍO', 'El Rocío', 'Mauro Pérez', 'CREAR'], $rows[$full->public_id]);
        $this->assertSame(['Miguel Del Arenales — Valle', 'Arenales', 'Miguel Del Valle', 'CREAR'], $rows[$particle->public_id]);
        $this->assertSame(['Juan El Arenales — Vidal', 'Arenales', 'Juan El Vidal', 'CREAR'], $rows[$otherParticle->public_id]);
        $this->assertSame('SIN_COINCIDENCIA', $rows[$prefix->public_id][3]);

        $this->project($tenant, 'Rocío');
        $rows = $this->runCommand($tenant);

        $this->assertSame('AMBIGUO', $rows[$short->public_id][3]);
        $this->assertSame('CREAR', $rows[$full->public_id][3]);
    }

    public function test_rerun_does_not_restore_a_removed_interest_when_a_name_could_not_be_cleaned(): void
    {
        $tenant = Tenant::factory()->create();
        $this->project($tenant, 'Arenales');
        $lead = $this->lead($tenant, 'Arenales');

        $this->runCommand($tenant, apply: true);
        DB::table('lead_interests')->where('tenant_id', $tenant->id)->where('lead_id', $lead->id)->update(['deleted_at' => now()]);
        $rows = $this->runCommand($tenant, apply: true);

        $this->assertSame('YA_TENÍA', $rows[$lead->public_id][3]);
        $this->assertSame(1, DB::table('lead_interests')->where('lead_id', $lead->id)->count());
        $this->assertFalse(DB::table('lead_interests')->where('lead_id', $lead->id)->whereNull('deleted_at')->exists());
        $this->assertSame(1, DB::table('audit_logs')->where('tenant_id', $tenant->id)->count());
        $this->assertDatabaseHas('contacts', ['id' => $lead->contact_id, 'display_name' => 'Arenales']);
    }

    public function test_discarded_or_deleted_interests_are_left_for_manual_review_without_renaming(): void
    {
        $tenant = Tenant::factory()->create();
        $project = $this->project($tenant, 'Arenales');
        $discarded = $this->lead($tenant, 'Ana Arenales');
        $deleted = $this->lead($tenant, 'Julia Arenales');
        foreach ([$discarded->id => ['status' => 'DISCARDED'], $deleted->id => ['deleted_at' => now()]] as $id => $history) {
            DB::table('lead_interests')->insert([
                'tenant_id' => $tenant->id, 'lead_id' => $id, 'project_id' => $project,
                'operation' => 'SALE', 'public_id' => (string) Str::uuid(),
            ] + $history);
        }

        $rows = $this->runCommand($tenant, apply: true);

        $this->assertSame('AMBIGUO', $rows[$discarded->public_id][3]);
        $this->assertSame('AMBIGUO', $rows[$deleted->public_id][3]);
        $this->assertDatabaseHas('contacts', ['id' => $discarded->contact_id, 'display_name' => 'Ana Arenales']);
        $this->assertDatabaseHas('contacts', ['id' => $deleted->contact_id, 'display_name' => 'Julia Arenales']);
        $this->assertSame(2, DB::table('lead_interests')->where('tenant_id', $tenant->id)->count());
        $this->assertDatabaseMissing('audit_logs', ['tenant_id' => $tenant->id]);
    }

    public function test_ambiguous_candidates_shared_contacts_and_other_tenants_are_left_alone(): void
    {
        $tenant = Tenant::factory()->create();
        $other = Tenant::factory()->create();
        $this->project($tenant, 'Las Colinas');
        $this->project($tenant, 'Loteo Colinas');
        $this->project($tenant, 'Valle Verde');
        $this->project($tenant, 'Loteo San Pablo 2');
        $this->project($other, 'Cerro Grande');
        $duplicate = $this->lead($tenant, 'Ana Colinas');
        $distinct = $this->lead($tenant, 'Ana Valle Verde / San Pablo 2');
        $foreignProjectOnly = $this->lead($tenant, 'Ana Cerro Grande');
        $foreignLead = $this->lead($other, 'Ana Valle Verde');
        $deleted = $this->lead($tenant, 'Ana Valle Verde');
        $shared = $this->lead($tenant, 'Julia Valle Verde');
        DB::table('leads')->where('id', $deleted->id)->update(['deleted_at' => now()]);
        DB::table('leads')->insert([
            'tenant_id' => $tenant->id, 'contact_id' => $shared->contact_id, 'stage_id' => $shared->stage_id,
            'public_id' => (string) Str::uuid(), 'is_open' => false, 'title' => 'Seguimiento anterior',
            'source_channel' => 'MANUAL', 'source_kind' => 'PANEL', 'first_touch_at' => now(), 'last_touch_at' => now(),
        ]);

        $rows = $this->runCommand($tenant, apply: true);

        $this->assertSame('AMBIGUO', $rows[$duplicate->public_id][3]);
        $this->assertSame('AMBIGUO', $rows[$distinct->public_id][3]);
        $this->assertSame('AMBIGUO', $rows[$shared->public_id][3]);
        $this->assertSame('SIN_COINCIDENCIA', $rows[$foreignProjectOnly->public_id][3]);
        $this->assertArrayNotHasKey($foreignLead->public_id, $rows);
        $this->assertArrayNotHasKey($deleted->public_id, $rows);
        foreach ([$tenant, $other] as $scope) {
            $this->assertDatabaseMissing('lead_interests', ['tenant_id' => $scope->id]);
            $this->assertDatabaseMissing('audit_logs', ['tenant_id' => $scope->id]);
        }
        $this->assertDatabaseHas('contacts', ['id' => $foreignLead->contact_id, 'display_name' => 'Ana Valle Verde']);
        $this->assertDatabaseHas('contacts', ['id' => $shared->contact_id, 'display_name' => 'Julia Valle Verde']);
    }

    public function test_rerun_does_not_treat_a_name_joined_by_the_first_pass_as_a_new_project(): void
    {
        $tenant = Tenant::factory()->create();
        $this->project($tenant, 'Arenales');
        $this->project($tenant, 'Juan Pérez');
        $lead = $this->lead($tenant, 'Juan - Arenales - Pérez');

        $this->runCommand($tenant, apply: true);
        $this->runCommand($tenant, apply: true);

        $this->assertSame(1, DB::table('lead_interests')->where('lead_id', $lead->id)->count());
        $this->assertDatabaseHas('contacts', ['id' => $lead->contact_id, 'display_name' => 'Juan Pérez']);
    }

    public function test_report_escapes_formulas_and_does_not_include_contact_fields(): void
    {
        $tenant = Tenant::factory()->create();
        $this->project($tenant, 'Loteo Los Arenales');
        $lead = $this->lead($tenant, '=HYPERLINK(C1) Arenales');
        $phoneLabel = $this->lead($tenant, '+54 9 11 1234-5678');
        $emailLabel = $this->lead($tenant, 'arenales@example.invalid');
        DB::table('contacts')->where('id', $lead->contact_id)->update([
            'email' => 'synthetic@example.invalid', 'phone_e164' => '+5491112345678',
        ]);

        $rows = $this->runCommand($tenant);

        $this->assertSame(["'=HYPERLINK(C1) Arenales", 'Loteo Los Arenales', "'=HYPERLINK(C1)", 'CREAR'], $rows[$lead->public_id]);
        $this->assertSame(['[teléfono]', '', '[teléfono]', 'SIN_COINCIDENCIA'], $rows[$phoneLabel->public_id]);
        $this->assertSame(['[correo]', '', '[correo]', 'SIN_COINCIDENCIA'], $rows[$emailLabel->public_id]);
        $this->assertStringNotContainsString('synthetic@example.invalid', Artisan::output());
        $this->assertStringNotContainsString('+5491112345678', Artisan::output());
    }

    public function test_an_audit_failure_rolls_back_the_interest_and_the_name(): void
    {
        $tenant = Tenant::factory()->create();
        $this->project($tenant, 'Arenales');
        $lead = $this->lead($tenant, 'Ana Arenales');
        DB::listen(static function (QueryExecuted $query): void {
            if (str_starts_with($query->sql, 'insert into `audit_logs`')) {
                throw new RuntimeException('Simulated audit write failure');
            }
        });

        try {
            $this->runCommand($tenant, apply: true);
            $this->fail('The audit failure did not propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated audit write failure', $exception->getMessage());
        }

        $this->assertDatabaseMissing('lead_interests', ['tenant_id' => $tenant->id]);
        $this->assertDatabaseMissing('audit_logs', ['tenant_id' => $tenant->id]);
        $this->assertDatabaseHas('contacts', ['id' => $lead->contact_id, 'display_name' => 'Ana Arenales']);
        $this->assertDatabaseHas('leads', ['id' => $lead->id, 'version' => 1]);
    }

    public function test_production_apply_without_an_operator_confirmation_is_refused(): void
    {
        $tenant = Tenant::factory()->create();
        $this->project($tenant, 'Arenales');
        $this->lead($tenant, 'Ana Arenales');
        $this->app->instance('env', 'production');

        $this->assertSame(1, Artisan::call('leads:backfill-interests-from-name', [
            '--tenant' => $tenant->public_id, '--apply' => true, '--no-interaction' => true,
        ]));
        $this->assertDatabaseMissing('lead_interests', ['tenant_id' => $tenant->id]);
        $this->assertDatabaseMissing('audit_logs', ['tenant_id' => $tenant->id]);
    }

    public function test_invalid_tenant_is_rejected_without_a_report(): void
    {
        $this->assertNotSame(0, Artisan::call('leads:backfill-interests-from-name', ['--tenant' => 'not-a-tenant', '--apply' => true]));
        $this->assertStringNotContainsString('nombre_actual', Artisan::output());
    }

    /** @return array<string, list<string>> */
    private function runCommand(Tenant $tenant, bool $apply = false): array
    {
        $this->assertSame(0, Artisan::call('leads:backfill-interests-from-name', [
            '--tenant' => (string) $tenant->id, '--apply' => $apply,
        ]));
        $csv = new SplTempFileObject(-1);
        $csv->fwrite(Artisan::output());
        $csv->rewind();
        $this->assertSame(['lead', 'nombre_actual', 'proyecto', 'nombre_propuesto', 'resultado'], $csv->fgetcsv(',', '"', ''));
        $rows = [];
        while (($row = $csv->fgetcsv(',', '"', '')) !== false && $row !== [null]) {
            $id = array_shift($row);
            $rows[$id] = $row;
        }

        return $rows;
    }

    private function lead(Tenant $tenant, string $name, ?string $title = null): object
    {
        $contactId = DB::table('contacts')->insertGetId([
            'tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'display_name' => $name, 'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);
        $stageId = DB::table('pipeline_stages')->where('tenant_id', $tenant->id)->where('code', 'NEW')->value('id')
            ?? DB::table('pipeline_stages')->insertGetId([
                'tenant_id' => $tenant->id, 'code' => 'NEW', 'name' => 'New', 'category' => 'OPEN', 'position' => 1,
            ]);
        $id = DB::table('leads')->insertGetId([
            'tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'contact_id' => $contactId,
            'stage_id' => $stageId, 'source_channel' => 'MANUAL', 'source_kind' => 'PANEL',
            'title' => $title ?? 'Interés: '.$name, 'first_touch_at' => now(), 'last_touch_at' => now(),
        ]);

        return DB::table('leads')->where('id', $id)->first();
    }

    private function project(Tenant $tenant, string $name): int
    {
        return (int) DB::table('projects')->insertGetId([
            'tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'name' => $name,
            'project_type' => 'BUILDING', 'status' => 'PLANNING', 'city' => 'Salta', 'province' => 'Salta',
        ]);
    }
}
