<?php

namespace Tests\Feature\AgentRuntime;

use App\Domain\AgentRuntime\Llm\LlmClient;
use App\Domain\AgentRuntime\Llm\LlmResponse;
use App\Domain\AgentRuntime\Tools\SolicitarVisita;
use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Conversations\ConversationTestSupport;
use Tests\TestCase;

final class VisitConsentTest extends TestCase
{
    use ConversationTestSupport;

    private const ZONE = 'America/Argentina/Jujuy';

    private Tenant $tenant;

    private string $token;

    private string $widget;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2030-01-07T09:00:00-03:00'));
        config(['conversations.ai_enabled' => true, 'conversations.web_rate_limit_per_minute' => 10_000]);
        ['tenant' => $this->tenant, 'integration' => $integration] = $this->tenantWithIntegration('WEB');
        $this->tenant->update(['timezone' => self::ZONE]);
        $this->widget = $this->webChannel($this->tenant->id, $integration)['public_id'];
        $this->token = $this->newSession();
    }

    protected function tearDown(): void
    {
        if (isset($this->tenant)) {
            $this->deleteSyntheticTenants([(int) $this->tenant->id]);
        }
        parent::tearDown();
    }

    /** @return array<string, array{string, string}> */
    public static function missingEvidence(): array
    {
        return [
            'ambiguous day' => ['Quiero visitar el lote L-CT el miércoles a la mañana. Mi correo es visita@example.test.', '¿En qué fecha'],
            'invented hour' => ['Quiero visitar el lote L-CT el 09/01 a las 15. Mi correo es visita@example.test.', '¿En qué fecha'],
            'ambiguous meridiem' => ['Quiero visitar el lote L-CT el 09/01 a las 10 pm. Mi correo es visita@example.test.', '¿En qué fecha'],
            'omitted explicit range' => ['Quiero visitar el lote L-CT el 09/01 de 10 a 12. Mi correo es visita@example.test.', '¿En qué fecha'],
            'unrelated number is not an hour' => ['Quiero visitar el lote L-CT el 09/01. Mi presupuesto es 10. Mi correo es visita@example.test.', '¿En qué fecha'],
            'second clock needs a previously matched date' => ['O a las 10. Quiero visitar el lote L-CT. Mi correo es visita@example.test.', '¿En qué fecha'],
            'wrong destination' => ['Quiero visitar el lote L-CZ el 09/01 a las 10. Mi correo es visita@example.test.', '¿Qué proyecto'],
            'invented contact' => ['Quiero visitar el lote L-CT el 09/01 a las 10. Mi correo es otro@example.test.', '¿A qué correo'],
            'negated visit' => ['No quiero visitar el lote L-CT el 09/01 a las 10. Mi correo es visita@example.test.', '¿Querés solicitar una visita?'],
        ];
    }

    #[DataProvider('missingEvidence')]
    public function test_never_prepares_a_request_with_unverified_visitor_data(string $visitor, string $question): void
    {
        $llm = $this->script([
            ScriptedLlm::tool('solicitar_visita', $this->unitArguments()),
            ScriptedLlm::text('¿En qué puedo ayudarte?'),
        ]);
        $this->send($visitor);
        $this->assertStringStartsWith($question, $this->lastReply());
        $this->assertStringNotContainsString('respondé «sí»', $this->lastReply());
        $this->send('sí');
        $this->assertCount(2, $llm->calls);
        $this->assertNoVisitWrite();
    }

    public function test_an_affirmative_in_a_different_session_or_after_a_correction_cannot_commit_the_proposal(): void
    {
        $llm = $this->script([
            ScriptedLlm::tool('solicitar_visita', $this->unitArguments()),
            ScriptedLlm::text('¿En qué puedo ayudarte?'),
            ScriptedLlm::text('¿Qué día te interesa?'),
            ScriptedLlm::text('¿Me decís el día?'),
        ]);
        $this->send('Quiero visitar el lote L-CT el 09/01 a las 10. Mi correo es visita@example.test.');
        $this->assertStringContainsString('09/01/2030 10:00–11:00', $this->lastReply());
        $this->send('sí', $this->newSession());
        $this->assertNoVisitWrite();
        $this->send('Sí, pero cambiá la fecha.');
        $this->send('sí');
        $this->assertCount(4, $llm->calls);
        $this->assertNoVisitWrite();
    }

    public function test_repeated_visit_with_only_a_day_requires_contact_time_and_consent(): void
    {
        $arguments = $this->unitArguments();
        DB::table('properties')->where('public_id', $arguments['property_id'])
            ->update(['code' => '12A', 'title' => 'Lote 12A']);
        $arguments['preferred_slots'] = [$this->slot('2030-01-11T10:00', '2030-01-11T11:00')];
        $noContact = $arguments;
        unset($noContact['contact_email']);
        $askContact = '¿Me pasás un teléfono o un correo para solicitar la visita?';
        $ask = function (array $payload) use ($askContact): LlmResponse {
            $result = ScriptedLlm::lastToolResult($payload);
            $this->assertSame('VALIDATION_ERROR', $result['error']['code']);
            $this->assertTrue($result['error']['retryable']);

            return ScriptedLlm::text($askContact)($payload);
        };
        $llm = $this->script([
            ScriptedLlm::tool('solicitar_visita', $noContact), $ask,
            ScriptedLlm::tool('solicitar_visita', $noContact), $ask,
            ScriptedLlm::tool('solicitar_visita', $arguments),
            ScriptedLlm::tool('solicitar_visita', $arguments),
        ]);

        // The original CRM-028 wording supplies a day without the remaining details.
        foreach (['quiero visitar el 12A el viernes', 'te repito: visita al 12A el viernes'] as $text) {
            $this->send($text);
            $this->assertSame($askContact, $this->lastReply());
            $this->assertNoVisitWrite();
        }
        $this->assertSame('AI_ACTIVE', DB::table('conversations')->where('tenant_id', $this->tenant->id)->value('control_state'));

        $this->send('Mi correo es visita@example.test.');
        $this->assertStringContainsString('fecha y a qué hora', $this->lastReply());
        $this->assertStringNotContainsString('respondé «sí»', $this->lastReply());
        $this->assertNoVisitWrite();

        $this->send('Quiero visitar el lote 12A el viernes 11/01 a las 10. Mi correo es visita@example.test.');
        $this->assertStringContainsString('11/01/2030 10:00–11:00', $this->lastReply());
        $this->assertStringContainsString('respondé «sí»', $this->lastReply());
        $this->assertNoVisitWrite();
        $this->send('sí');
        $request = DB::table('visit_requests')->where('tenant_id', $this->tenant->id)->sole();
        $this->assertSame('REQUESTED', $request->status);
        $this->assertSame(DB::table('properties')->where('public_id', $arguments['property_id'])->value('id'), $request->property_id);
        $this->assertSame(0, DB::table('visits')->where('tenant_id', $this->tenant->id)->count());
        $this->assertSame(1, DB::table('domain_outbox')->where('tenant_id', $this->tenant->id)->where('event_type', 'VISIT_REQUESTED')->count());
        $this->assertCount(6, $llm->calls);
    }

    public function test_consent_requires_the_exact_delivered_summary(): void
    {
        $this->script([ScriptedLlm::tool('solicitar_visita', $this->unitArguments()), ScriptedLlm::text('¿En qué puedo ayudarte?')]);
        $this->send('Quiero visitar el lote L-CT el 09/01 a las 10. Mi correo es visita@example.test.');
        $this->assertStringContainsString('respondé «sí»', $this->lastReply());
        DB::table('messages')->where('tenant_id', $this->tenant->id)->where('direction', 'OUTBOUND')->update(['text_body' => '¿Confirmás el cambio?']);
        $this->send('sí');
        $this->assertNoVisitWrite();
    }

    public function test_the_visit_batch_cannot_perform_other_mutations_before_a_later_yes(): void
    {
        $args = $this->unitArguments();
        $llm = $this->script([
            fn () => new LlmResponse([
                ['type' => 'tool_use', 'id' => 'contact', 'name' => 'registrar_contacto', 'input' => ['contact_email' => 'visita@example.test']],
                ['type' => 'tool_use', 'id' => 'handoff', 'name' => 'derivar_a_asesor', 'input' => ['reason' => 'USER_REQUEST', 'summary' => 'Visita']],
                ['type' => 'tool_use', 'id' => 'visit', 'name' => 'solicitar_visita', 'input' => $args],
            ], 100, 60, 'tool_use'),
        ]);
        $this->send('Quiero visitar el lote L-CT el 09/01 a las 10. Mi correo es visita@example.test.');
        $this->assertStringContainsString('respondé «sí»', $this->lastReply());
        $this->assertCount(1, $llm->calls);
        $this->assertNoVisitWrite();
        $this->assertFalse(DB::table('tool_executions')->where('tenant_id', $this->tenant->id)->exists());
        $this->assertSame('AI_ACTIVE', DB::table('conversations')->where('tenant_id', $this->tenant->id)->value('control_state'));
    }

    public function test_existing_contact_changes_are_not_promised_or_written(): void
    {
        $args = $this->unitArguments();
        $this->script([
            ScriptedLlm::tool('solicitar_visita', $args),
            ScriptedLlm::text('¿En qué puedo ayudarte?'),
        ]);
        $this->send('Quiero visitar el lote L-CT el 09/01 a las 10. Mi correo es visita@example.test.');
        $this->assertStringContainsString('respondé «sí»', $this->lastReply());
        DB::table('contacts')->where('tenant_id', $this->tenant->id)->update(['email' => 'registro@example.test']);
        $this->send('sí');
        $this->assertStringStartsWith('Ya hay otros datos de contacto registrados.', $this->lastReply());
        $this->assertStringNotContainsString('registro@example.test', $this->lastReply());
        $this->assertSame('registro@example.test', DB::table('contacts')->where('tenant_id', $this->tenant->id)->value('email'));
        $this->assertSame(0, DB::table('visit_requests')->where('tenant_id', $this->tenant->id)->count());
    }

    public function test_a_named_unit_with_a_safe_title_is_distinguishable_without_its_code(): void
    {
        $args = $this->unitArguments();
        DB::table('properties')->where('public_id', $args['property_id'])->update(['code' => null, 'title' => 'Casa del Mirador']);
        $this->script([ScriptedLlm::tool('solicitar_visita', $args)]);
        $this->send('Quiero visitar Casa del Mirador el 09/01 a las 10. Mi correo es visita@example.test.');
        $this->assertStringContainsString('Destino: Casa del Mirador', $this->lastReply());
        $this->assertNoVisitWrite();
    }

    public function test_ambiguous_codes_require_the_visitor_to_choose_a_destination(): void
    {
        $args = $this->unitArguments();
        DB::table('properties')->insert([
            'tenant_id' => $this->tenant->id, 'public_id' => (string) Str::uuid(), 'code' => 'L-CZ', 'title' => 'Lote L-CZ',
            'operation' => 'SALE', 'status' => 'AVAILABLE', 'category' => 'LOT', 'city' => 'Yala', 'province' => 'Jujuy',
        ]);
        $this->script([ScriptedLlm::tool('solicitar_visita', $args)]);
        $this->send('Quiero visitar el lote L-CT o L-CZ el 09/01 a las 10. Mi correo es visita@example.test.');
        $this->assertStringStartsWith('¿Qué proyecto o propiedad querés visitar?', $this->lastReply());
        $this->assertNoVisitWrite();
    }

    public function test_two_explicit_times_on_one_day_can_be_requested_but_a_duplicate_keeps_the_existing_slots(): void
    {
        $args = $this->unitArguments();
        $args['preferred_slots'][] = $this->slot('2030-01-09T12:00', '2030-01-09T13:00');
        $replacement = [...$args, 'preferred_slots' => [$this->slot('2030-01-10T15:00', '2030-01-10T16:00')]];
        $llm = $this->script([ScriptedLlm::tool('solicitar_visita', $args), ScriptedLlm::tool('solicitar_visita', $replacement)]);
        $this->send('Quiero visitar el lote L-CT el 09/01 a las 10 o a las 12. Mi correo es visita@example.test.');
        $this->assertStringContainsString('09/01/2030 12:00–13:00', $this->lastReply());
        $this->send('sí');
        // The MySQL default timestamp uses the database clock, outside this test's frozen clock.
        DB::table('visit_requests')->where('tenant_id', $this->tenant->id)->update(['created_at' => now()->utc()]);
        $this->send('Quiero visitar el lote L-CT el 10/01 a las 15. Mi correo es visita@example.test.');
        $this->assertStringContainsString('10/01/2030 15:00–16:00', $this->lastReply());
        $this->send('sí');
        $this->assertCount(2, $llm->calls);
        $this->assertStringStartsWith('Ya hay una solicitud de visita para ese destino.', $this->lastReply());
        $request = DB::table('visit_requests')->where('tenant_id', $this->tenant->id)->sole();
        $this->assertSame(['2030-01-09T13:00:00+00:00', '2030-01-09T15:00:00+00:00'],
            array_column(json_decode($request->preferred_slots_json, true, flags: JSON_THROW_ON_ERROR), 'start_utc'));
    }

    public function test_a_visit_write_failure_after_consent_rolls_back_and_hands_off(): void
    {
        $llm = $this->script([ScriptedLlm::tool('solicitar_visita', $this->unitArguments())]);
        $this->send('Quiero visitar el lote L-CT el 09/01 a las 10. Mi correo es visita@example.test.');
        $this->assertStringContainsString('respondé «sí»', $this->lastReply());
        $this->assertNoVisitWrite();

        $tenantId = (int) $this->tenant->id;
        $conversationId = (int) DB::table('conversations')->where('tenant_id', $tenantId)->value('id');
        require_once dirname(__DIR__, 2).'/e2e/gemini-widget-database-faults.php';
        $requestsAtFailure = null;
        DB::connection()->beforeExecuting(static function (string $sql, array $bindings) use ($tenantId, &$requestsAtFailure): void {
            if (str_starts_with($sql, 'insert into `domain_outbox`')
                && ($bindings[0] ?? null) === $tenantId && in_array('VISIT_REQUESTED', $bindings, true)) {
                $requestsAtFailure = DB::table('visit_requests')->where('tenant_id', $tenantId)->count();
            }
        });

        \WidgetEvalDatabaseFaults::arm('FAIL-017', $tenantId, $conversationId);
        try {
            $this->send('sí');
        } finally {
            $attempts = \WidgetEvalDatabaseFaults::disarm();
        }
        $this->assertSame(1, $attempts);
        $this->assertSame(1, $requestsAtFailure);
        $this->assertNoVisitWrite();
        $this->assertStringContainsString('asesor', $this->lastReply());
        $this->assertStringNotContainsString('quedó solicitada', $this->lastReply());
        $this->assertSame('WAITING_HUMAN', DB::table('conversations')->where('tenant_id', $tenantId)->value('control_state'));

        $run = DB::table('chatbot_runs')->where('tenant_id', $tenantId)->latest('id')->firstOrFail();
        $this->assertSame(['FAILED', 'HANDOFF', 'DEPENDENCY_UNAVAILABLE'], [$run->status, $run->decision, $run->error_code]);
        $tool = json_decode((string) $run->trace_json, true, flags: JSON_THROW_ON_ERROR)['tools'][0];
        $this->assertSame(['solicitar_visita', false, 'DEPENDENCY_UNAVAILABLE'], [$tool['name'], $tool['ok'], $tool['code']]);

        $this->send('sí');
        $this->assertCount(1, $llm->calls);
        $this->assertSame(1, $attempts);
        $this->assertNoVisitWrite();
    }

    public function test_a_project_cta_preserves_the_first_consented_request_until_the_advisor_confirms_it(): void
    {
        if (! isset(app(SolicitarVisita::class)->schema()['properties']['project_id'])) {
            $this->markTestSkipped('El destino por proyecto se verifica en integración con EVP-326.');
        }
        $publicId = (string) Str::uuid();
        $id = DB::table('projects')->insertGetId([
            'tenant_id' => $this->tenant->id, 'public_id' => $publicId, 'name' => 'Los Álamos', 'project_type' => 'LAND_DEVELOPMENT',
            'status' => 'UNDER_CONSTRUCTION', 'city' => 'Yala', 'province' => 'Jujuy',
        ]);
        DB::table('project_landing')->insert([
            'tenant_id' => $this->tenant->id, 'project_id' => $id, 'slug' => 'los-alamos', 'is_visible' => true, 'content' => '{}',
        ]);
        $proposal = [
            'project_id' => $publicId, 'contact_phone' => '0388 555-0132', 'note' => 'Información libre generada por el modelo',
            'preferred_slots' => [
                $this->slot('2030-01-09T10:30', '2030-01-09T12:00'),
                $this->slot('2030-01-10T17:00', '2030-01-10T18:00'),
            ],
        ];
        $llm = $this->script([
            ScriptedLlm::text('¿Qué días y horarios te interesan?'),
            ScriptedLlm::tool('solicitar_visita', $proposal),
            ScriptedLlm::tool('solicitar_visita', [
                ...$proposal,
                'preferred_slots' => [$this->slot('2030-01-11T14:00', '2030-01-11T15:00')],
            ]),
        ]);
        $this->send('Quiero solicitar una visita a Los Álamos.');
        $this->assertNoVisitWrite();
        $this->send('Puedo el 09/01 de 10:30 a 12 o el 10/01 a las 17. Mi celular es 0388 555-0132.');
        $summary = $this->lastReply();
        foreach (['Destino: Los Álamos', '09/01/2030 10:30–12:00', '10/01/2030 17:00–18:00', '0388 555-0132', 'respondé «sí»'] as $part) {
            $this->assertStringContainsString($part, $summary);
        }
        $this->assertNoVisitWrite();

        $this->send('Sí');
        $this->assertCount(2, $llm->calls);
        $request = DB::table('visit_requests')->where('tenant_id', $this->tenant->id)->sole();
        $this->assertSame('REQUESTED', $request->status);
        $this->assertSame($id, $request->project_id);
        $this->assertNull($request->property_id);
        $this->assertNull($request->note);
        $this->assertSame(['2030-01-09T13:30:00+00:00', '2030-01-10T20:00:00+00:00'],
            array_column(json_decode($request->preferred_slots_json, true, flags: JSON_THROW_ON_ERROR), 'start_utc'));
        $this->assertSame(0, DB::table('visits')->where('tenant_id', $this->tenant->id)->count());
        $this->assertSame(1, DB::table('domain_outbox')->where('tenant_id', $this->tenant->id)->where('event_type', 'VISIT_REQUESTED')->count());
        $this->assertStringStartsWith('La visita quedó solicitada.', $this->lastReply());

        // The database clock is independent of Laravel's frozen test clock.
        DB::table('visit_requests')->where('id', $request->id)->update(['created_at' => now()->utc()]);
        $this->send('Quiero visitar Los Álamos el 11/01 a las 14. Mi celular es 0388 555-0132.');
        $this->assertStringContainsString('11/01/2030 14:00–15:00', $this->lastReply());
        $this->assertStringContainsString('respondé «sí»', $this->lastReply());
        $this->send('Sí');

        $this->assertCount(3, $llm->calls);
        $this->assertStringStartsWith('Ya hay una solicitud de visita para ese destino.', $this->lastReply());
        $duplicate = DB::table('visit_requests')->where('tenant_id', $this->tenant->id)->sole();
        $this->assertSame($request->public_id, $duplicate->public_id);
        $this->assertSame('REQUESTED', $duplicate->status);
        $this->assertSame($id, $duplicate->project_id);
        $this->assertNull($duplicate->property_id);
        $this->assertSame($request->preferred_slots_json, $duplicate->preferred_slots_json);
        $this->assertSame(0, DB::table('visits')->where('tenant_id', $this->tenant->id)->count());
        $this->assertSame(1, DB::table('domain_outbox')->where('tenant_id', $this->tenant->id)->where('event_type', 'VISIT_REQUESTED')->count());

        $advisor = $this->user($this->tenant, RoleCode::SALES_ADVISOR);
        $this->withoutToken()->actingAs($advisor)->withHeaders($this->tenantHeaders($this->tenant))
            ->getJson('/api/v1/admin/visit-requests')->assertOk()
            ->assertJsonPath('data.0.id', $request->public_id)
            ->assertJsonPath('data.0.status', 'REQUESTED')
            ->assertJsonPath('data.0.project', ['id' => $publicId, 'name' => 'Los Álamos'])
            ->assertJsonPath('data.0.property', null);
        $confirmationUrl = "/api/v1/admin/visit-requests/{$request->public_id}/confirm";
        $slot = ['scheduled_at' => '2030-01-09T13:30:00+00:00'];
        $visitId = $this->postJson($confirmationUrl, $slot)->assertOk()->assertJsonPath('data.status', 'CONFIRMED')->json('data.visit_id');
        $this->postJson($confirmationUrl, $slot)->assertOk()->assertJsonPath('data.visit_id', $visitId);
        $this->getJson('/api/v1/admin/visits')->assertOk()->assertJsonPath('data.0.propertyTitle', 'Los Álamos');
        $visit = DB::table('visits')->where('tenant_id', $this->tenant->id)->sole();
        $this->assertSame([$visitId, 'SCHEDULED', $id, null, $advisor->id], [
            $visit->public_id, $visit->status, $visit->project_id, $visit->property_id, $visit->created_by_user_id,
        ]);
        $this->assertSame(1, DB::table('domain_outbox')->where('tenant_id', $this->tenant->id)->where('event_type', 'VISIT_REQUEST_CONFIRMED')->count());
    }

    /** @return array{property_id: string, contact_email: string, preferred_slots: list<array{start: string, end: string, timezone: string}>} */
    private function unitArguments(): array
    {
        $id = (string) Str::uuid();
        DB::table('properties')->insert([
            'tenant_id' => $this->tenant->id, 'public_id' => $id, 'code' => 'L-CT', 'title' => 'Lote L-CT', 'operation' => 'SALE',
            'status' => 'AVAILABLE', 'category' => 'LOT', 'city' => 'Yala', 'province' => 'Jujuy',
        ]);

        return ['property_id' => $id, 'contact_email' => 'visita@example.test', 'preferred_slots' => [$this->slot('2030-01-09T10:00', '2030-01-09T11:00')]];
    }

    /** @return array{start: string, end: string, timezone: string} */
    private function slot(string $start, string $end): array
    {
        return ['start' => $start, 'end' => $end, 'timezone' => self::ZONE];
    }

    private function newSession(): string
    {
        return $this->withHeaders($this->tenantHeaders($this->tenant))->postJson('/api/v1/public/chat/sessions', [
            'widget_id' => $this->widget,
        ])->assertCreated()->json('data.token');
    }

    private function send(string $text, ?string $token = null): void
    {
        $this->withToken($token ?? $this->token)->postJson('/api/v1/public/chat/messages', [
            'client_message_id' => (string) Str::uuid(), 'text' => $text,
        ])->assertCreated();
    }

    private function lastReply(): string
    {
        $messages = $this->withToken($this->token)->getJson('/api/v1/public/chat/messages')->assertOk()->json('data');

        return last($messages)['text'];
    }

    /** @param list<\Closure> $steps */
    private function script(array $steps): ScriptedLlm
    {
        $llm = new ScriptedLlm($steps);
        $this->app->instance(LlmClient::class, $llm);

        return $llm;
    }

    private function assertNoVisitWrite(): void
    {
        $this->assertSame(0, DB::table('visit_requests')->where('tenant_id', $this->tenant->id)->count());
        $this->assertSame(0, DB::table('visits')->where('tenant_id', $this->tenant->id)->count());
        $this->assertSame(0, DB::table('domain_outbox')->where('tenant_id', $this->tenant->id)->where('event_type', 'VISIT_REQUESTED')->count());
        $this->assertSame(0, DB::table('tool_executions')->where('tenant_id', $this->tenant->id)->where('tool_name', 'solicitar_visita')->count());
        $this->assertFalse(DB::table('contacts')->where('tenant_id', $this->tenant->id)->whereNotNull('email')->exists());
    }
}
