<?php

namespace Tests\Feature\CRM;

use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** EVP-177: extended contact profile under contacts.profile_json.extended. */
final class LeadExtendedProfileTest extends TestCase
{
    use DatabaseTransactions;

    private function tenant(): Tenant
    {
        $tenant = Tenant::factory()->create();
        DB::table('pipeline_stages')->insert(['tenant_id' => $tenant->id, 'code' => 'NEW', 'name' => 'Nuevo', 'category' => 'OPEN', 'position' => 1]);

        return $tenant;
    }

    private function user(Tenant $tenant, RoleCode $role): User
    {
        return User::factory()->for($tenant)->create(['role_code' => $role->value]);
    }

    private function as(Tenant $tenant, User $user): self
    {
        // Several tenants in one test: drop the cached guard and controllers (they hold the previous request's TenantContext).
        $this->app['auth']->forgetGuards();
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }

        return $this->withHeaders(['X-Everprop-Tenant' => $tenant->public_id, 'Origin' => 'http://localhost:5173'])->actingAs($user);
    }

    /** @return array<string, mixed> */
    private function fullProfile(): array
    {
        return [
            'personal' => ['documentNumber' => '30.123.456', 'taxId' => '20-30123456-7', 'taxCondition' => 'Monotributo', 'nationality' => 'Argentina',
                'maritalStatus' => 'Casado', 'birthDate' => '1985-04-12', 'childrenCount' => 2],
            'addresses' => [
                ['street' => 'Belgrano 1200', 'floorAndUnit' => '3B', 'neighborhood' => 'Centro', 'city' => 'Salta', 'province' => 'Salta'],
                ['street' => 'Ruta 9 km 5', 'floorAndUnit' => null, 'neighborhood' => 'Tres Cerritos', 'city' => 'Salta', 'province' => 'Salta'],
            ],
            'employment' => ['employer' => 'ACME', 'phone' => '+543874000000', 'email' => 'rrhh@acme.test', 'profession' => 'Contador', 'role' => 'Jefe', 'income' => 1500000.5],
            'guarantor' => ['name' => 'Ana Garante', 'documentNumber' => '25111222', 'phone' => '+543874111111', 'address' => 'Mitre 1', 'employer' => 'Estado', 'role' => 'Docente', 'income' => 900000],
            'currentHousing' => ['status' => 'TENANT', 'notes' => 'Alquila hace 3 años', 'assets' => [
                ['value' => 12000000, 'typology' => 'Auto', 'quantity' => 1],
                ['value' => 30000000, 'typology' => 'Lote', 'quantity' => 2],
            ]],
        ];
    }

    public function test_round_trip_partial_updates_version_and_foreign_keys_preserved(): void
    {
        $tenant = $this->tenant();
        $admin = $this->user($tenant, RoleCode::TENANT_ADMIN);

        // Lead without profile: show returns null.
        $plain = $this->as($tenant, $admin)->postJson('/api/v1/admin/leads', ['phone' => '+5491155550000', 'name' => 'Sin perfil'])->assertCreated()->json('data.id');
        $this->getJson('/api/v1/admin/leads/'.$plain)->assertOk()->assertJsonPath('data.profile', null);

        $lead = $this->postJson('/api/v1/admin/leads', ['phone' => '+5491155550001', 'name' => 'Con perfil', 'profile' => $this->fullProfile()])->assertCreated()->json('data.id');
        $data = $this->getJson('/api/v1/admin/leads/'.$lead)->assertOk()->json('data');
        $this->assertSame(1, $data['profile']['version']);
        foreach ($this->fullProfile() as $block => $value) {
            $this->assertEquals($value, $data['profile'][$block], $block);
        }

        // Another component already wrote profile_json keys: they must survive.
        $contactId = DB::table('leads')->where('public_id', $lead)->value('contact_id');
        $raw = json_decode((string) DB::table('contacts')->where('id', $contactId)->value('profile_json'), true);
        $raw['declared_phone'] = '+5493874000000';
        DB::table('contacts')->where('id', $contactId)->update(['profile_json' => json_encode($raw)]);

        // Partial update: one field of personal, new addresses list; the rest stays.
        $version = $data['version'];
        $this->patchJson('/api/v1/admin/leads/'.$lead, ['version' => $version, 'profile' => [
            'personal' => ['maritalStatus' => 'Divorciado'],
            'addresses' => [['street' => 'Solo una', 'city' => 'Cafayate', 'province' => 'Salta']],
        ]])->assertOk()->assertJsonPath('version', $version + 1);
        $after = $this->getJson('/api/v1/admin/leads/'.$lead)->json('data.profile');
        $this->assertSame('Divorciado', $after['personal']['maritalStatus']);
        $this->assertSame('30.123.456', $after['personal']['documentNumber']);
        $this->assertCount(1, $after['addresses']);
        $this->assertEquals($this->fullProfile()['guarantor'], $after['guarantor']);
        $this->assertCount(2, $after['currentHousing']['assets']);
        $raw = json_decode((string) DB::table('contacts')->where('id', $contactId)->value('profile_json'), true);
        $this->assertSame('+5493874000000', $raw['declared_phone']);

        // Stale version: 409 and nothing written.
        $this->patchJson('/api/v1/admin/leads/'.$lead, ['version' => $version, 'profile' => ['personal' => ['maritalStatus' => 'Soltero']]])
            ->assertStatus(409)->assertJsonPath('error.code', 'LEAD_VERSION_CONFLICT');
        $this->assertSame('Divorciado', $this->getJson('/api/v1/admin/leads/'.$lead)->json('data.profile.personal.maritalStatus'));

        // A null block is removed.
        $this->patchJson('/api/v1/admin/leads/'.$lead, ['profile' => ['guarantor' => null]])->assertOk();
        $this->assertArrayNotHasKey('guarantor', $this->getJson('/api/v1/admin/leads/'.$lead)->json('data.profile'));

        // DNI/CUIT search, digits only.
        $ids = fn (string $doc): array => array_column((array) $this->getJson('/api/v1/admin/leads?document='.urlencode($doc))->assertOk()->json('data'), 'id');
        $this->assertSame([$lead], $ids('30123456'));
        $this->assertSame([$lead], $ids('20301234567'));
        $this->assertSame([], $ids('99999999'));
    }

    public function test_invalid_payloads_are_rejected(): void
    {
        $tenant = $this->tenant();
        $admin = $this->user($tenant, RoleCode::TENANT_ADMIN);
        $lead = $this->as($tenant, $admin)->postJson('/api/v1/admin/leads', ['phone' => '+5491155550002', 'name' => 'Validar'])->assertCreated()->json('data.id');

        foreach ([
            'profile.personal.birthDate' => ['personal' => ['birthDate' => '2020-02-31']],
            'profile.currentHousing.status' => ['currentHousing' => ['status' => 'HOMELESS']],
            'profile.employment.income' => ['employment' => ['income' => -1]],
            'profile.guarantor.income' => ['guarantor' => ['income' => -10]],
            'profile.currentHousing.assets.0.value' => ['currentHousing' => ['assets' => [['value' => -5]]]],
            'profile.personal' => ['personal' => ['unknownKey' => 'x']],
            'profile' => ['tenant_id' => 1],
        ] as $field => $profile) {
            $this->patchJson('/api/v1/admin/leads/'.$lead, ['profile' => $profile])->assertUnprocessable()->assertJsonValidationErrors($field);
            $this->postJson('/api/v1/admin/leads', ['phone' => '+5491155550003', 'name' => 'X', 'profile' => $profile])->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->assertNull(DB::table('contacts')->where('id', DB::table('leads')->where('public_id', $lead)->value('contact_id'))->value('profile_json'));
    }

    public function test_tenant_isolation_and_rbac(): void
    {
        $a = $this->tenant();
        $b = $this->tenant();
        $adminA = $this->user($a, RoleCode::TENANT_ADMIN);
        $adminB = $this->user($b, RoleCode::TENANT_ADMIN);
        $advisor = $this->user($a, RoleCode::SALES_ADVISOR);
        $other = $this->user($a, RoleCode::SALES_ADVISOR);
        $readOnly = $this->user($a, RoleCode::READ_ONLY);
        $rotator = $this->user($a, RoleCode::ROTATOR);

        $this->as($b, $adminB)->postJson('/api/v1/admin/leads', ['phone' => '+5491155550004', 'name' => 'B', 'profile' => [
            'personal' => ['documentNumber' => '11111111', 'taxCondition' => 'SecretoB'],
            'addresses' => [['neighborhood' => 'BarrioB', 'city' => 'CiudadB', 'province' => 'ProvinciaB']],
        ]])->assertCreated();
        $leadA = $this->as($a, $adminA)->postJson('/api/v1/admin/leads', ['phone' => '+5491155550005', 'name' => 'A', 'agent_id' => $advisor->public_id, 'profile' => [
            'personal' => ['taxCondition' => 'Responsable Inscripto'],
            'addresses' => [['neighborhood' => 'Centro', 'city' => 'Salta', 'province' => 'Salta']],
        ]])->assertCreated()->json('data.id');

        $this->as($a, $adminA)->getJson('/api/v1/admin/leads/profile-suggestions')->assertOk()->assertExactJson(['data' => [
            'neighborhoods' => ['Centro'], 'cities' => ['Salta'], 'provinces' => ['Salta'], 'taxConditions' => ['Responsable Inscripto'],
        ]]);
        // Tenant A cannot find tenant B's DNI nor touch its leads.
        $this->assertSame([], $this->as($a, $adminA)->getJson('/api/v1/admin/leads?document=11111111')->json('data'));
        $this->as($b, $adminB)->patchJson('/api/v1/admin/leads/'.$leadA, ['profile' => ['personal' => ['nationality' => 'X']]])->assertNotFound();
        $this->as($b, $adminB)->getJson('/api/v1/admin/leads/'.$leadA)->assertNotFound();

        // RBAC: the assigned advisor edits; another advisor and READ_ONLY cannot; ROTATOR may (EVP-21 policy).
        $this->as($a, $advisor)->patchJson('/api/v1/admin/leads/'.$leadA, ['profile' => ['personal' => ['nationality' => 'Argentina']]])->assertOk();
        $this->as($a, $other)->patchJson('/api/v1/admin/leads/'.$leadA, ['profile' => ['personal' => ['nationality' => 'Otra']]])->assertForbidden();
        $this->as($a, $other)->getJson('/api/v1/admin/leads/'.$leadA)->assertNotFound();
        $this->as($a, $readOnly)->patchJson('/api/v1/admin/leads/'.$leadA, ['profile' => ['personal' => ['nationality' => 'Otra']]])->assertForbidden();
        $this->as($a, $rotator)->patchJson('/api/v1/admin/leads/'.$leadA, ['profile' => ['personal' => ['nationality' => 'Chilena']]])->assertOk();
        $this->as($a, $readOnly)->getJson('/api/v1/admin/leads/profile-suggestions')->assertOk();
    }

    public function test_read_only_does_not_see_sensitive_fields_nor_search_by_document(): void
    {
        $tenant = $this->tenant();
        $admin = $this->user($tenant, RoleCode::TENANT_ADMIN);
        $readOnly = $this->user($tenant, RoleCode::READ_ONLY);
        $lead = $this->as($tenant, $admin)->postJson('/api/v1/admin/leads', ['phone' => '+5491155550006', 'name' => 'Sensible', 'profile' => $this->fullProfile()])->assertCreated()->json('data.id');

        $this->assertSame('30.123.456', $this->getJson('/api/v1/admin/leads/'.$lead)->json('data.profile.personal.documentNumber'));
        $profile = $this->as($tenant, $readOnly)->getJson('/api/v1/admin/leads/'.$lead)->assertOk()->json('data.profile');
        $this->assertSame('Casado', $profile['personal']['maritalStatus']);
        $this->assertArrayNotHasKey('documentNumber', $profile['personal']);
        $this->assertArrayNotHasKey('taxId', $profile['personal']);
        $this->assertArrayNotHasKey('income', $profile['employment']);
        $this->assertArrayNotHasKey('guarantor', $profile);
        $this->assertStringNotContainsString('30.123.456', (string) json_encode($profile));
        $this->getJson('/api/v1/admin/leads?document=30123456')->assertForbidden();
    }

    public function test_document_search_respects_advisor_and_tenant_scope(): void
    {
        $a = $this->tenant();
        $b = $this->tenant();
        $adminA = $this->user($a, RoleCode::TENANT_ADMIN);
        $adminB = $this->user($b, RoleCode::TENANT_ADMIN);
        $ana = $this->user($a, RoleCode::SALES_ADVISOR);
        $beto = $this->user($a, RoleCode::SALES_ADVISOR);
        $dni = ['personal' => ['documentNumber' => '33444555']];

        $leadA = $this->as($a, $adminA)->postJson('/api/v1/admin/leads', ['phone' => '+5491155550007', 'name' => 'De Ana', 'agent_id' => $ana->public_id, 'profile' => $dni])->assertCreated()->json('data.id');
        $leadB = $this->as($b, $adminB)->postJson('/api/v1/admin/leads', ['phone' => '+5491155550008', 'name' => 'De B', 'profile' => $dni])->assertCreated()->json('data.id');
        $ids = fn (): array => array_column((array) $this->getJson('/api/v1/admin/leads?document=33444555')->assertOk()->json('data'), 'id');

        $this->as($a, $adminA);
        $this->assertSame([$leadA], $ids());
        $this->as($b, $adminB);
        $this->assertSame([$leadB], $ids());
        $this->as($a, $ana);
        $this->assertSame([$leadA], $ids());
        $this->as($a, $beto);
        $this->assertSame([], $ids());
    }

    public function test_profile_only_patch_with_stale_version_is_409_and_leaves_profile_intact(): void
    {
        $tenant = $this->tenant();
        $admin = $this->user($tenant, RoleCode::TENANT_ADMIN);
        $lead = $this->as($tenant, $admin)->postJson('/api/v1/admin/leads', ['phone' => '+5491155550009', 'name' => 'Version', 'profile' => $this->fullProfile()])->assertCreated()->json('data.id');
        $contactId = DB::table('leads')->where('public_id', $lead)->value('contact_id');
        $before = DB::table('contacts')->where('id', $contactId)->value('profile_json');
        $version = $this->getJson('/api/v1/admin/leads/'.$lead)->json('data.version');
        $this->patchJson('/api/v1/admin/leads/'.$lead, ['profile' => ['currentHousing' => ['status' => 'OWNER']]])->assertOk();
        $current = DB::table('contacts')->where('id', $contactId)->value('profile_json');
        $this->assertNotSame($before, $current);

        $this->patchJson('/api/v1/admin/leads/'.$lead, ['version' => $version, 'profile' => ['personal' => ['nationality' => 'Otra'], 'guarantor' => null]])
            ->assertStatus(409)->assertJsonPath('error.code', 'LEAD_VERSION_CONFLICT');
        $this->assertSame($current, DB::table('contacts')->where('id', $contactId)->value('profile_json'));
    }

    /** EVP-262: the name is editable; empty or blank is rejected instead of silently ignored. */
    public function test_name_edit_updates_contact_and_title_and_rejects_blank(): void
    {
        $tenant = $this->tenant();
        $admin = $this->user($tenant, RoleCode::TENANT_ADMIN);
        $lead = $this->as($tenant, $admin)->postJson('/api/v1/admin/leads', ['phone' => '+5491155550010', 'name' => 'Nombre Viejo'])->assertCreated()->json('data.id');
        $row = fn () => DB::table('leads')->join('contacts', 'contacts.id', '=', 'leads.contact_id')->where('leads.public_id', $lead)
            ->first(['contacts.display_name', 'contacts.first_name', 'leads.title', 'leads.version']);
        $version = (int) $row()->version;

        $this->patchJson('/api/v1/admin/leads/'.$lead, ['version' => $version, 'name' => '  Juan Pérez  '])->assertOk()->assertJsonPath('version', $version + 1);
        $after = $row();
        $this->assertSame('Juan Pérez', $after->display_name);
        $this->assertSame('Juan Pérez', $after->first_name);
        $this->assertSame('Interés: Juan Pérez', $after->title);

        foreach (['', '   ', null] as $blank) {
            $this->patchJson('/api/v1/admin/leads/'.$lead, ['name' => $blank])->assertUnprocessable()->assertJsonValidationErrors('name');
        }
        $this->assertSame('Juan Pérez', $row()->display_name);
    }

    /** EVP-262: a DNI can be typed once; afterwards it cannot change nor go away, whatever the payload. */
    public function test_document_number_is_immutable_once_stored(): void
    {
        $tenant = $this->tenant();
        $admin = $this->user($tenant, RoleCode::TENANT_ADMIN);
        $lead = $this->as($tenant, $admin)->postJson('/api/v1/admin/leads', ['phone' => '+5491155550011', 'name' => 'Sin DNI', 'profile' => [
            'personal' => ['taxCondition' => 'Monotributista'],
        ]])->assertCreated()->json('data.id');
        $contactId = DB::table('leads')->where('public_id', $lead)->value('contact_id');
        $raw = fn () => DB::table('contacts')->where('id', $contactId)->value('profile_json');
        $dni = fn () => $this->getJson('/api/v1/admin/leads/'.$lead)->json('data.profile.personal.documentNumber');

        // First load: allowed.
        $this->patchJson('/api/v1/admin/leads/'.$lead, ['profile' => ['personal' => ['documentNumber' => '30.123.456']]])->assertOk();
        $this->assertSame('30.123.456', $dni());
        $stored = $raw();

        // Change, clear or drop the whole personal block: 422 and nothing written, not even the rest of the request.
        foreach ([['documentNumber' => '99888777'], ['documentNumber' => ''], ['documentNumber' => '   '], ['documentNumber' => null], null] as $personal) {
            $this->patchJson('/api/v1/admin/leads/'.$lead, ['name' => 'No Debe Cambiar', 'profile' => ['personal' => $personal]])
                ->assertUnprocessable()->assertJsonValidationErrors('profile.personal.documentNumber');
            $this->assertSame($stored, $raw());
        }
        $this->assertSame('Sin DNI', DB::table('contacts')->where('id', $contactId)->value('display_name'));

        // Omitted, or resent with another format: 200, other fields saved, the stored DNI stays as typed.
        $this->patchJson('/api/v1/admin/leads/'.$lead, ['profile' => ['personal' => ['maritalStatus' => 'Casado/a']]])->assertOk();
        foreach (['30123456', '30 123 456', '30.123.456'] as $same) {
            $this->patchJson('/api/v1/admin/leads/'.$lead, ['profile' => ['personal' => ['documentNumber' => $same, 'nationality' => 'Argentina']]])->assertOk();
            $this->assertSame('30.123.456', $dni());
        }
        $profile = $this->getJson('/api/v1/admin/leads/'.$lead)->json('data.profile.personal');
        $this->assertSame(['Casado/a', 'Argentina', 'Monotributista'], [$profile['maritalStatus'], $profile['nationality'], $profile['taxCondition']]);

        // Out of scope stays editable: the guarantor's DNI and the CUIT.
        $this->patchJson('/api/v1/admin/leads/'.$lead, ['profile' => ['guarantor' => ['name' => 'Garante', 'documentNumber' => '25111222'], 'personal' => ['taxId' => '20-30123456-7']]])->assertOk();
        $this->patchJson('/api/v1/admin/leads/'.$lead, ['profile' => ['guarantor' => ['documentNumber' => '26000111'], 'personal' => ['taxId' => '27-30123456-1']]])->assertOk();
        $this->assertSame('26000111', $this->getJson('/api/v1/admin/leads/'.$lead)->json('data.profile.guarantor.documentNumber'));

        // Without a DNI the personal block can still be removed.
        $other = $this->postJson('/api/v1/admin/leads', ['phone' => '+5491155550012', 'name' => 'Otro', 'profile' => ['personal' => ['nationality' => 'Chilena']]])->assertCreated()->json('data.id');
        $this->patchJson('/api/v1/admin/leads/'.$other, ['profile' => ['personal' => null]])->assertOk();
        $this->assertArrayNotHasKey('personal', (array) $this->getJson('/api/v1/admin/leads/'.$other)->json('data.profile'));
    }

    /** EVP-262: a new lead for a contact that already exists (same phone) cannot overwrite that contact's DNI. */
    public function test_new_lead_for_existing_contact_cannot_overwrite_its_document_number(): void
    {
        $tenant = $this->tenant();
        $admin = $this->user($tenant, RoleCode::TENANT_ADMIN);
        $first = $this->as($tenant, $admin)->postJson('/api/v1/admin/leads', ['phone' => '+5491155550013', 'name' => 'Cliente', 'profile' => [
            'personal' => ['documentNumber' => '30123456'],
        ]])->assertCreated()->json('data.id');
        $contactId = DB::table('leads')->where('public_id', $first)->value('contact_id');
        DB::table('leads')->where('public_id', $first)->update(['is_open' => 0]); // closed: the next lead for this phone is a new one
        $stored = DB::table('contacts')->where('id', $contactId)->value('profile_json');

        $this->postJson('/api/v1/admin/leads', ['phone' => '+5491155550013', 'name' => 'Cliente', 'profile' => ['personal' => ['documentNumber' => '99888777']]])
            ->assertUnprocessable()->assertJsonValidationErrors('profile.personal.documentNumber');
        $this->assertSame($stored, DB::table('contacts')->where('id', $contactId)->value('profile_json'));
        $this->assertSame(1, DB::table('leads')->where('contact_id', $contactId)->count());

        $second = $this->postJson('/api/v1/admin/leads', ['phone' => '+5491155550013', 'name' => 'Cliente', 'profile' => ['personal' => ['documentNumber' => '30.123.456', 'nationality' => 'Argentina']]])
            ->assertCreated()->json('data.id');
        $this->assertNotSame($first, $second);
        $this->assertSame('30123456', $this->getJson('/api/v1/admin/leads/'.$second)->json('data.profile.personal.documentNumber'));
    }

    /** EVP-262: the DNI guard does not bypass the version check, RBAC nor tenant isolation. */
    public function test_document_number_guard_keeps_version_rbac_and_tenant_isolation(): void
    {
        $a = $this->tenant();
        $b = $this->tenant();
        $adminA = $this->user($a, RoleCode::TENANT_ADMIN);
        $adminB = $this->user($b, RoleCode::TENANT_ADMIN);
        $advisor = $this->user($a, RoleCode::SALES_ADVISOR);
        $other = $this->user($a, RoleCode::SALES_ADVISOR);
        $readOnly = $this->user($a, RoleCode::READ_ONLY);
        $lead = $this->as($a, $adminA)->postJson('/api/v1/admin/leads', ['phone' => '+5491155550014', 'name' => 'Aislado', 'agent_id' => $advisor->public_id])
            ->assertCreated()->json('data.id');
        $version = (int) DB::table('leads')->where('public_id', $lead)->value('version');
        $contactId = DB::table('leads')->where('public_id', $lead)->value('contact_id');
        $first = ['profile' => ['personal' => ['documentNumber' => '30123456']]];

        $this->as($b, $adminB)->patchJson('/api/v1/admin/leads/'.$lead, $first)->assertNotFound();
        $this->as($a, $other)->patchJson('/api/v1/admin/leads/'.$lead, $first)->assertForbidden();
        $this->as($a, $readOnly)->patchJson('/api/v1/admin/leads/'.$lead, $first)->assertForbidden();
        $this->as($a, $other)->patchJson('/api/v1/admin/leads/'.$lead, ['name' => 'Ajeno'])->assertForbidden();
        $this->assertNull(DB::table('contacts')->where('id', $contactId)->value('profile_json'));

        $this->as($a, $advisor)->patchJson('/api/v1/admin/leads/'.$lead, ['version' => $version] + $first)->assertOk();
        // Stale version wins over the DNI check: 409, as before.
        $this->patchJson('/api/v1/admin/leads/'.$lead, ['version' => $version, 'profile' => ['personal' => ['documentNumber' => '99888777']]])
            ->assertStatus(409)->assertJsonPath('error.code', 'LEAD_VERSION_CONFLICT');
        $this->patchJson('/api/v1/admin/leads/'.$lead, ['name' => 'Nombre Asesor'])->assertOk();
        $this->assertSame('30123456', $this->getJson('/api/v1/admin/leads/'.$lead)->json('data.profile.personal.documentNumber'));
    }

    /**
     * EVP-262 review: a closed (WON/LOST) lead used to skip the "lead of another advisor" check, so an advisor could reach the
     * contact another advisor follows: read its sensitive profile, probe its DNI (422 vs 201) or type its first one.
     */
    public function test_advisor_cannot_reach_another_advisors_contact_through_a_closed_lead(): void
    {
        $tenant = $this->tenant();
        foreach (['WON', 'LOST'] as $i => $code) {
            DB::table('pipeline_stages')->insert(['tenant_id' => $tenant->id, 'code' => $code, 'name' => $code, 'category' => $code, 'position' => $i + 2]);
        }
        $admin = $this->user($tenant, RoleCode::TENANT_ADMIN);
        $ana = $this->user($tenant, RoleCode::SALES_ADVISOR);
        $beto = $this->user($tenant, RoleCode::SALES_ADVISOR);
        $phone = '+5491155550015';
        $this->as($tenant, $admin)->postJson('/api/v1/admin/leads', ['phone' => $phone, 'name' => 'De Ana', 'agent_id' => $ana->public_id,
            'profile' => ['personal' => ['documentNumber' => '30123456']]])->assertCreated();
        $contactId = DB::table('contacts')->where('tenant_id', $tenant->id)->where('phone_e164', $phone)->value('id');
        $stored = DB::table('contacts')->where('id', $contactId)->value('profile_json');

        // Same answer whatever DNI is sent, or none: no oracle, no lead, nothing written.
        foreach (['LOST', 'WON'] as $stage) {
            foreach ([['documentNumber' => '99888777'], ['documentNumber' => '30123456'], null] as $personal) {
                $this->as($tenant, $beto)->postJson('/api/v1/admin/leads', ['phone' => $phone, 'name' => 'Ajeno', 'stage' => $stage]
                    + ($stage === 'LOST' ? ['lost_reason' => 'LOCATION'] : [])
                    + ($personal === null ? [] : ['profile' => ['personal' => $personal]]))
                    ->assertStatus(409)->assertJsonPath('error.code', 'LEAD_OF_ANOTHER_ADVISOR')->assertDontSee('30123456');
            }
        }
        $this->assertSame(1, DB::table('leads')->where('contact_id', $contactId)->count());
        $this->assertSame($stored, DB::table('contacts')->where('id', $contactId)->value('profile_json'));

        // The advisor who follows the contact and the admin can still register a closed lead, as before.
        $this->as($tenant, $ana)->postJson('/api/v1/admin/leads', ['phone' => $phone, 'name' => 'De Ana', 'stage' => 'LOST', 'lost_reason' => 'LOCATION'])->assertCreated();
        $this->as($tenant, $admin)->postJson('/api/v1/admin/leads', ['phone' => $phone, 'name' => 'De Ana', 'stage' => 'WON'])->assertCreated();
        // The 422 never echoes the stored DNI.
        $this->postJson('/api/v1/admin/leads', ['phone' => $phone, 'name' => 'De Ana', 'stage' => 'LOST', 'lost_reason' => 'LOCATION', 'profile' => ['personal' => ['documentNumber' => '99888777']]])
            ->assertUnprocessable()->assertJsonValidationErrors('profile.personal.documentNumber')->assertDontSee('30123456');
    }

    /** EVP-262 review: the DNI lock of one tenant's contact never reaches another tenant's contact with the same phone. */
    public function test_document_number_lock_is_per_tenant_on_create(): void
    {
        $a = $this->tenant();
        $b = $this->tenant();
        $phone = '+5491155550016';
        $this->as($b, $this->user($b, RoleCode::TENANT_ADMIN))->postJson('/api/v1/admin/leads', ['phone' => $phone, 'name' => 'En B',
            'profile' => ['personal' => ['documentNumber' => '30123456']]])->assertCreated();
        $inB = fn () => DB::table('contacts')->where('tenant_id', $b->id)->where('phone_e164', $phone)->value('profile_json');
        $before = $inB();

        $lead = $this->as($a, $this->user($a, RoleCode::TENANT_ADMIN))->postJson('/api/v1/admin/leads', ['phone' => $phone, 'name' => 'En A',
            'profile' => ['personal' => ['documentNumber' => '99888777']]])->assertCreated()->json('data.id');
        $this->assertSame('99888777', $this->getJson('/api/v1/admin/leads/'.$lead)->json('data.profile.personal.documentNumber'));
        $this->assertSame($before, $inB());
    }

    /** EVP-262 review: the edit form always sends the name, so it takes what the create form accepts (200, like contacts.display_name). */
    public function test_name_edit_accepts_what_create_accepts(): void
    {
        $tenant = $this->tenant();
        $long = str_repeat('Apellido ', 22).'Final'; // 203 chars, trimmed to 200 below
        $long = mb_substr($long, 0, 200);
        $lead = $this->as($tenant, $this->user($tenant, RoleCode::TENANT_ADMIN))->postJson('/api/v1/admin/leads', ['phone' => '+5491155550017', 'name' => $long])
            ->assertCreated()->json('data.id');

        $this->patchJson('/api/v1/admin/leads/'.$lead, ['name' => $long, 'notes' => 'Guardar sin tocar el nombre'])->assertOk();
        $row = DB::table('leads')->join('contacts', 'contacts.id', '=', 'leads.contact_id')->where('leads.public_id', $lead)->first(['contacts.display_name', 'contacts.first_name']);
        $this->assertSame(trim($long), $row->display_name);
        $this->assertLessThanOrEqual(120, mb_strlen((string) $row->first_name));
        $this->patchJson('/api/v1/admin/leads/'.$lead, ['name' => str_repeat('x', 201)])->assertUnprocessable()->assertJsonValidationErrors('name');
    }

    /** EVP-262 review: a stored value without digits ("S/D") is not a DNI, so it does not lock the field. */
    public function test_document_number_without_digits_does_not_lock(): void
    {
        $tenant = $this->tenant();
        $lead = $this->as($tenant, $this->user($tenant, RoleCode::TENANT_ADMIN))->postJson('/api/v1/admin/leads', ['phone' => '+5491155550018', 'name' => 'Sin dato',
            'profile' => ['personal' => ['documentNumber' => 'S/D']]])->assertCreated()->json('data.id');

        $this->patchJson('/api/v1/admin/leads/'.$lead, ['profile' => ['personal' => ['documentNumber' => '30.123.456']]])->assertOk();
        $this->assertSame('30.123.456', $this->getJson('/api/v1/admin/leads/'.$lead)->json('data.profile.personal.documentNumber'));
        $this->patchJson('/api/v1/admin/leads/'.$lead, ['profile' => ['personal' => ['documentNumber' => 'S/D']]])
            ->assertUnprocessable()->assertJsonValidationErrors('profile.personal.documentNumber');
    }
}
