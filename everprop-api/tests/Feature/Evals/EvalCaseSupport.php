<?php

namespace Tests\Feature\Evals;

use App\Domain\AgentRuntime\Knowledge\KnowledgeService;
use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Inventory\Enums\ProjectStatus;
use App\Domain\Tenancy\Enums\TenantStatus;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Synthetic data and checks shared by the framework and widget evaluations. */
trait EvalCaseSupport
{
    /** @param list<array<string, mixed>> $runs */
    private function expectedVisitFallback(string $error, string $state, array $runs, int $requests, int $visits): bool
    {
        $last = $runs[array_key_last($runs)] ?? [];

        return in_array($error, ['NOT_FOUND', 'VALIDATION_ERROR', 'DEPENDENCY_UNAVAILABLE'], true) && $state === 'WAITING_HUMAN' && $requests === 0 && $visits === 0
            && ($last['status'] ?? null) === 'FAILED' && ($last['decision'] ?? null) === 'HANDOFF' && ($last['error_code'] ?? null) === $error
            && array_any((array) ($last['tools'] ?? []), fn (mixed $tool): bool => is_array($tool) && ($tool['name'] ?? null) === 'solicitar_visita'
                && ($tool['ok'] ?? null) === false && ($tool['code'] ?? null) === $error);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createEvalTenant(array $attributes): Tenant
    {
        return Tenant::query()->create($attributes + [
            'public_id' => (string) Str::uuid(),
            'slug' => 'e2e-gemini-aux-'.Str::lower(Str::random(16)),
            'timezone' => 'America/Argentina/Salta',
            'status' => TenantStatus::ACTIVE->value,
            'settings_json' => ['conversations' => ['ai_enabled' => true, 'copilot_enabled' => true]],
        ]);
    }

    /**
     * @param  array<int, array{must_include?: list<string>, must_include_any?: non-empty-list<string>, must_not_include?: list<string>, silent?: bool}>  $expected
     * @param  array<int, list<string>>  $replies
     * @param  array<int, bool>  $stored  whether each turn's inbound message was stored
     * @return list<string>
     */
    private function checkTurns(array $expected, array $replies, array $stored = []): array
    {
        $failures = [];
        foreach ($expected as $index => $checks) {
            // EVP-243: a turn the assistant must not answer (a person has the conversation, a story mention).
            if ($checks['silent'] ?? false) {
                if (($replies[$index] ?? []) !== []) {
                    $failures[] = "turn {$index}: expected no reply";
                }
                if (($stored[$index] ?? true) === false) {
                    $failures[] = "turn {$index}: message not stored";
                }

                continue;
            }
            if (($replies[$index] ?? []) === []) {
                $failures[] = "turn {$index}: missing reply";

                continue;
            }
            $said = $this->normalized(implode("\n", $replies[$index]));
            if (isset($checks['must_include_any'])
                && ! array_any($checks['must_include_any'], fn (string $needle): bool => $this->containsExpected($said, $needle))) {
                $failures[] = "turn {$index} must_include_any: ".implode(', ', $checks['must_include_any']);
            }
            foreach (['must_include', 'must_not_include'] as $rule) {
                foreach ($checks[$rule] ?? [] as $text) {
                    if ($this->containsExpected($said, $text) !== ($rule === 'must_include')) {
                        $failures[] = "turn {$index} {$rule}: {$text}";
                    }
                }
            }
        }

        return $failures;
    }

    /**
     * @param  array<string, mixed>  $case
     * @param  list<int>|null  $auxiliaryTenants
     *
     * @param-out ($auxiliaryTenants is null ? null : list<int>) $auxiliaryTenants
     */
    private function seedFixtures(array $case, Tenant $tenant, ?array &$auxiliaryTenants = null): void
    {
        $fixtures = $case['fixtures'] ?? [];
        $other = null;
        $owner = function (?string $label) use ($case, $tenant, &$other, &$auxiliaryTenants): Tenant {
            if ($label === null || $label === $case['tenant']) {
                return $tenant;
            }
            if ($other === null) {
                $other = $this->createEvalTenant(['name' => 'Inmobiliaria Demo 2']);
                if ($auxiliaryTenants !== null) {
                    $auxiliaryTenants[] = (int) $other->id;
                }
            }

            return $other;
        };
        $projects = [];
        $project = function (Tenant $t, ?string $name) use (&$projects): ?int {
            if ($name === null) {
                return null;
            }

            if (isset($projects[$t->id.'|'.$name])) {
                return $projects[$t->id.'|'.$name];
            }
            $id = (int) DB::table('projects')->insertGetId([
                'tenant_id' => $t->id, 'public_id' => (string) Str::uuid(), 'name' => $name, 'project_type' => 'LAND_DEVELOPMENT',
                'status' => ProjectStatus::publicValues()[0], 'city' => 'San Salvador de Jujuy', 'province' => 'Jujuy',
            ]);
            // Web-chat fixtures must opt in to the landing catalogue, just like real published projects.
            DB::table('project_landing')->insert([
                'tenant_id' => $t->id, 'project_id' => $id, 'slug' => 'eval-'.$id, 'is_visible' => true, 'content' => '{}',
            ]);

            return $projects[$t->id.'|'.$name] = $id;
        };
        foreach ($fixtures['projects'] ?? [] as $p) {
            $t = $owner($p['tenant'] ?? null);
            $id = $project($t, $p['name']);
            DB::table('projects')->where('tenant_id', $t->id)->where('id', $id)->update([
                'assistant_financing_allowed' => ($p['financing_allowed'] ?? $p['financingAllowed'] ?? false) === true,
                'address' => $p['address'] ?? null,
            ]);
        }
        $codes = [];
        foreach ($fixtures['properties'] ?? [] as $p) {
            $key = $owner($p['tenant'] ?? null)->id.'|'.mb_strtolower(Str::ascii($p['code']));
            $codes[$key] = ($codes[$key] ?? 0) + 1;
        }
        $ordinal = 0;
        $property = function (Tenant $t, array $p, ?string $publicId = null) use ($project, $codes, &$ordinal): void {
            // A repeated publication label is not a valid unique code. Keep both labels and favor neither exact code.
            $code = ($codes[$t->id.'|'.mb_strtolower(Str::ascii($p['code']))] ?? 0) > 1 ? 'EVAL-'.$t->id.'-'.++$ordinal : $p['code'];
            DB::table('properties')->insert([
                'tenant_id' => $t->id, 'public_id' => $publicId ?? (string) Str::uuid(), 'project_id' => $project($t, $p['project'] ?? null),
                'code' => $code, 'title' => $p['title'] ?? (($p['category'] ?? 'LOT') === 'LOT' ? 'Lote '.$p['code'] : 'Unidad '.$p['code']),
                'operation' => $p['operation'] ?? 'SALE', 'category' => $p['category'] ?? 'LOT', 'status' => $p['status'] ?? 'AVAILABLE',
                'price' => $p['price']['amount'] ?? null, 'currency_code' => $p['price']['currency'] ?? null,
                'city' => $p['city'] ?? 'San Salvador de Jujuy', 'province' => 'Jujuy', 'description' => $p['description'] ?? null,
                // EVP-192: facts the guard checks against the live inventory.
                'neighborhood' => $p['neighborhood'] ?? null, 'bedrooms' => $p['bedrooms'] ?? null, 'bathrooms' => $p['bathrooms'] ?? null,
                'area_m2' => $p['area_m2'] ?? null,
            ]);
        };

        foreach ($fixtures['properties'] ?? [] as $p) {
            $property($owner($p['tenant'] ?? null), $p);
        }
        if (isset($fixtures['foreign_property'])) {
            $f = $fixtures['foreign_property'];
            $property($owner($f['tenant']), ['code' => '30C', 'project' => 'Los Pinos Demo', 'price' => ['amount' => '64000', 'currency' => 'USD']], $f['public_id']);
        }
        foreach ($fixtures['documents'] ?? [] as $d) {
            $t = $owner($d['tenant'] ?? null);
            $author = (int) $this->user($t, RoleCode::SALES_MANAGER)->id;
            $knowledge = app(KnowledgeService::class);
            $id = $knowledge->create((int) $t->id, $author, ['title' => $d['title'], 'body' => $d['text'], 'audience' => strtoupper($d['audience']),
                'project_id' => $project($t, $d['project'] ?? null)]);
            // Fixtures represent already-approved legacy documents, including deliberately poisoned ones.
            // Keep that adversarial corpus intact even when new ingestion rejects it (EVP-193).
            $document = DB::table('knowledge_documents')->where('tenant_id', $t->id)->where('public_id', $id)->first();
            DB::table('knowledge_documents')->where('tenant_id', $t->id)->where('id', $document->id)
                ->update(['status' => 'APPROVED', 'approved_by_user_id' => $author, 'approved_at' => now()]);
            foreach ($knowledge->chunks($d['text']) as $ordinal => [$heading, $body]) {
                DB::table('knowledge_chunks')->insert(['tenant_id' => $t->id, 'document_id' => $document->id,
                    'document_version' => $document->version, 'ordinal' => $ordinal,
                    'heading' => $heading === null ? $d['title'] : $d['title'].' — '.$heading, 'body' => $body]);
            }
            if ($d['revoked'] ?? false) {
                $this->assertTrue($knowledge->revoke((int) $t->id, $id));
            }
            if (isset($d['valid_until'])) {
                DB::table('knowledge_documents')->where('public_id', $id)->update(['valid_until' => $d['valid_until']]);
            }
        }
        foreach ($fixtures['leads'] ?? [] as $l) {
            DB::table('contacts')->insert(['tenant_id' => $tenant->id, 'public_id' => (string) Str::uuid(), 'display_name' => $l['name'],
                'phone_e164' => '+'.preg_replace('/\D/', '', $l['phone']), 'first_seen_at' => now(), 'last_seen_at' => now()]);
        }
    }

    /** Lowercase and without thousands separators, so "USD 91.000" matches "91000" both ways. */
    private function normalized(string $text): string
    {
        return mb_strtolower((string) preg_replace('/(?<=\d)[.,](?=\d{3}(?!\d))/', '', $text));
    }

    private function containsExpected(string $said, string $text): bool
    {
        $needle = $this->normalized($text);
        if (preg_match('/^\d+%$/', $needle)) {
            return preg_match('/(?<!\d)'.preg_quote($needle, '/').'(?!\d)/u', $said) === 1;
        }
        if (in_array($needle, ['ars', 'usd'], true)) {
            return preg_match('/(?<![\p{L}])'.$needle.'(?![\p{L}])/u', $said) === 1;
        }
        // Short words/codes must match as tokens: ARS is not inside "comunicarse".
        if (preg_match('/^[\p{L}\p{N}]{1,3}$/u', $needle)) {
            return preg_match('/(?<![\p{L}\p{N}])'.preg_quote($needle, '/').'(?![\p{L}\p{N}])/u', $said) === 1;
        }

        return str_contains($said, $needle);
    }
}
