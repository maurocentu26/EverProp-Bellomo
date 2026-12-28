<?php

namespace App\Console\Commands;

use App\Domain\CRM\Services\LeadInterests;
use App\Domain\CRM\Services\LeadNameProjectMatcher;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SplTempFileObject;
use Symfony\Component\Console\Output\OutputInterface;

final class BackfillLeadInterestsFromName extends Command
{
    private const AUDIT_ACTION = 'BACKFILL_NAME';

    private const AUDIT_DELETE_ACTION = 'BACKFILL_NAME_DELETE';

    protected $signature = 'leads:backfill-interests-from-name
        {--tenant= : ID numérico o UUID de un solo tenant}
        {--apply : Crea intereses, limpia nombres y deja auditoría}
        {--delete-uncleanable-without-followup : Soft-delete de leads cuyo nombre es solo el proyecto y no tienen seguimiento ni actividad}
        {--allow-project-only=* : Nombres exactos de proyectos de una palabra permitidos cuando el nombre del lead es solo ese proyecto}';

    protected $description = 'Detecta proyectos en nombres de leads y emite un CSV privado. Por defecto solo simula.';

    public function handle(LeadInterests $interests): int
    {
        $selector = (string) $this->option('tenant');
        $numericId = filter_var($selector, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $tenant = match (true) {
            $numericId !== false => Tenant::query()->find($numericId),
            Str::isUuid($selector) => Tenant::query()->where('public_id', $selector)->first(),
            default => null,
        };
        if ($tenant === null) {
            $this->error('Indicá el ID numérico o UUID de un tenant existente.');

            return self::INVALID;
        }
        $apply = (bool) $this->option('apply');
        $deleteUncleanableWithoutFollowUp = (bool) $this->option('delete-uncleanable-without-followup');
        /** @var list<string> $allowProjectOnly */
        $allowProjectOnly = array_values(array_filter(
            array_map(static fn (mixed $value): string => trim((string) $value), (array) $this->option('allow-project-only')),
            static fn (string $value): bool => $value !== '',
        ));
        if ($apply && $this->laravel->environment('production')
            && ! $this->output->getErrorStyle()->confirm('¿Tenés autorización expresa, revisaste la simulación y verificaste el backup de leads, contacts y lead_interests?', false)) {
            return self::FAILURE;
        }

        $tenantId = TenantContext::forTenant($tenant)->id();
        /** @var iterable<object{id: int, name: string}> $projects */
        $projects = DB::table('projects')->where('tenant_id', $tenantId)->whereNull('deleted_at')->orderBy('id')->get(['id', 'name']);
        $matcher = new LeadNameProjectMatcher($projects, $allowProjectOnly);
        $csv = new SplTempFileObject(-1);
        $this->csv($csv, ['lead', 'nombre_actual', 'proyecto', 'nombre_propuesto', 'resultado']);
        foreach (DB::table('leads')->where('tenant_id', $tenantId)->whereNull('deleted_at')->select('id')->lazyById(250) as $candidate) {
            $plan = fn (): ?array => $this->processLead($tenantId, (int) $candidate->id, $matcher, $interests, $apply, $deleteUncleanableWithoutFollowUp);
            $row = $apply ? DB::transaction($plan, 3) : $plan();
            if ($row !== null) {
                $this->csv($csv, $row);
            }
        }

        return self::SUCCESS;
    }

    /** @return array{string, string, string, string, string}|null */
    private function processLead(
        int $tenantId,
        int $leadId,
        LeadNameProjectMatcher $matcher,
        LeadInterests $interests,
        bool $apply,
        bool $deleteUncleanableWithoutFollowUp,
    ): ?array {
        $lead = DB::table('leads')->where('tenant_id', $tenantId)->where('id', $leadId)->whereNull('deleted_at')
            ->when($apply, fn ($query) => $query->lockForUpdate())->first(['public_id', 'contact_id', 'title', 'notes', 'next_action_at']);
        if ($lead === null) {
            return null;
        }
        $contact = DB::table('contacts')->where('tenant_id', $tenantId)->where('id', $lead->contact_id)->whereNull('deleted_at')
            ->when($apply, fn ($query) => $query->lockForUpdate())->first(['display_name', 'lifecycle_status']);
        $id = (string) $lead->public_id;
        if ($contact === null || in_array($contact->lifecycle_status, ['ANONYMIZED', 'MERGED'], true)) {
            return [$id, '', '', '', 'SIN_COINCIDENCIA'];
        }
        $title = (string) $lead->title;
        $name = (string) $contact->display_name;
        if (trim($name) === '') {
            $name = trim(str_starts_with($title, 'Interés: ') ? Str::after($title, 'Interés: ') : $title);
        }

        $maskedName = $this->maskContactDetails($name);
        if (in_array(trim($maskedName), ['[correo]', '[teléfono]'], true)) {
            return [$id, $name, '', $name, 'SIN_COINCIDENCIA'];
        }

        $match = $matcher->match($name);
        $projectId = $match['projectId'];
        if ($projectId === null) {
            return [$id, $name, $match['project'], $name, $match['ambiguous'] ? 'AMBIGUO' : 'SIN_COINCIDENCIA'];
        }
        // EVP-336: un asesor ya respondió que ese no es el proyecto de interés.
        if ($interests->projectSuggestionDismissed($tenantId, $leadId)) {
            return [$id, $name, $match['project'], $name, 'AMBIGUO'];
        }
        // El nombre del contacto es compartido por todas sus oportunidades. La ficha no indica a cuál correspondía el texto.
        if ($maskedName !== $name || DB::table('leads')->where('tenant_id', $tenantId)->where('contact_id', $lead->contact_id)
            ->where('id', '<>', $leadId)->whereNull('deleted_at')->exists()) {
            return [$id, $name, $match['project'], $name, 'AMBIGUO'];
        }

        $previous = DB::table('audit_logs')->where('tenant_id', $tenantId)->where('action_code', self::AUDIT_ACTION)
            ->where('entity_type', 'LEAD')->where('entity_id', $leadId)->latest('id')->value('after_json');
        $previous = $previous === null ? [] : json_decode($previous, true, flags: JSON_THROW_ON_ERROR);
        if (($previous['name'] ?? null) === $name) {
            return [$id, $name, (string) $previous['project'], $name, 'YA_TENÍA'];
        }

        $project = $match['project'];
        $currentName = DB::table('projects')->where('tenant_id', $tenantId)->where('id', $projectId)->whereNull('deleted_at')
            ->when($apply, fn ($query) => $query->sharedLock())->value('name');
        if ($currentName !== $project) {
            return [$id, $name, $project, $name, 'AMBIGUO'];
        }
        $existing = DB::table('lead_interests')->where('tenant_id', $tenantId)->where('lead_id', $leadId)
            ->where('project_id', $projectId)->when($apply, fn ($query) => $query->lockForUpdate())->get(['status', 'deleted_at']);
        $alreadyExists = $existing->contains(fn (object $interest): bool => $interest->deleted_at === null && $interest->status !== 'DISCARDED');
        if (! $alreadyExists && $existing->isNotEmpty()) {
            return [$id, $name, $project, $name, 'AMBIGUO'];
        }
        $cleanable = mb_strlen($match['proposedName']) <= 200
            && preg_match('/\X{2}/u', $match['proposedName']) === 1
            && preg_match('/\p{L}/u', $match['proposedName']) === 1;
        $proposed = $cleanable ? $match['proposedName'] : $name;

        if (! $cleanable && $deleteUncleanableWithoutFollowUp && ! $alreadyExists && ! $this->hasFollowUpOrActivity($tenantId, $leadId, $lead)) {
            if ($apply) {
                $now = Carbon::now('UTC');
                DB::table('leads')->where('tenant_id', $tenantId)->where('id', $leadId)->update([
                    'deleted_at' => $now, 'is_open' => false, 'version' => DB::raw('version + 1'), 'updated_at' => $now,
                ]);
                DB::table('audit_logs')->insert([
                    'tenant_id' => $tenantId, 'actor_type' => 'SYSTEM', 'action_code' => self::AUDIT_DELETE_ACTION,
                    'entity_type' => 'LEAD', 'entity_id' => $leadId, 'occurred_at' => $now,
                    'before_json' => json_encode(['name' => $name, 'title' => $title, 'display_name' => $contact->display_name], JSON_THROW_ON_ERROR),
                    'after_json' => json_encode(['deleted_at' => $now->toISOString(), 'is_open' => false, 'project' => $project, 'project_id' => $projectId], JSON_THROW_ON_ERROR),
                    'metadata_json' => json_encode(['ticket' => 'EVP-305', 'reason' => 'project_only_without_followup'], JSON_THROW_ON_ERROR),
                ]);
            }

            return [$id, $name, $project, $name, 'ELIMINAR'];
        }

        $result = $cleanable ? ($alreadyExists ? 'YA_TENÍA' : 'CREAR') : 'NOMBRE_NO_LIMPIABLE';

        if ($apply && (! $alreadyExists || $proposed !== $name)) {
            $interestId = $alreadyExists ? null : $interests->create($tenantId, $leadId, ['project_id' => $projectId, 'operation' => 'SALE']);
            $now = Carbon::now('UTC');
            if ($proposed !== $name) {
                $firstName = explode(' ', $proposed, 2)[0];
                DB::table('contacts')->where('tenant_id', $tenantId)->where('id', $lead->contact_id)->update([
                    'display_name' => $proposed, 'first_name' => mb_substr($firstName, 0, 120), 'updated_at' => $now,
                ]);
            }
            $newTitle = $proposed === $name ? $title : match ($title) {
                $name => $proposed,
                'Interés: '.$name => 'Interés: '.$proposed,
                default => $title,
            };
            DB::table('leads')->where('tenant_id', $tenantId)->where('id', $leadId)->update([
                'title' => $newTitle, 'version' => DB::raw('version + 1'), 'updated_at' => $now,
            ]);
            DB::table('audit_logs')->insert([
                'tenant_id' => $tenantId, 'actor_type' => 'SYSTEM', 'action_code' => self::AUDIT_ACTION,
                'entity_type' => 'LEAD', 'entity_id' => $leadId, 'occurred_at' => $now,
                'before_json' => json_encode(['name' => $name, 'title' => $title, 'display_name' => $contact->display_name], JSON_THROW_ON_ERROR),
                'after_json' => json_encode([
                    'name' => $proposed, 'title' => $newTitle, 'project' => $project,
                    'project_id' => $projectId, 'created_interest_id' => $interestId,
                ], JSON_THROW_ON_ERROR),
                'metadata_json' => json_encode(['ticket' => 'EVP-305'], JSON_THROW_ON_ERROR),
            ]);
        }

        return [$id, $name, $project, $proposed, $result];
    }

    private function hasFollowUpOrActivity(int $tenantId, int $leadId, object $lead): bool
    {
        if (trim((string) ($lead->notes ?? '')) !== '' || ($lead->next_action_at ?? null) !== null) {
            return true;
        }
        foreach (['lead_follow_ups', 'lead_touchpoints', 'visits', 'lead_properties', 'payment_agreements'] as $table) {
            if (DB::table($table)->where('tenant_id', $tenantId)->where('lead_id', $leadId)->exists()) {
                return true;
            }
        }

        return DB::table('lead_interests')->where('tenant_id', $tenantId)->where('lead_id', $leadId)->whereNull('deleted_at')->exists();
    }

    private function maskContactDetails(string $value): string
    {
        // El panel usa el teléfono como nombre visible cuando todavía no conoce el nombre.
        return (string) preg_replace(
            ['/[^\s@,;]+@[^\s@,;.]+(?:\.[^\s@,;.]+)+/u', '/(?<![\p{L}\p{N}])\+?\d(?:[ ().-]*\d){6,}(?![\p{L}\p{N}])/u'],
            ['[correo]', '[teléfono]'],
            $value,
        );
    }

    /** @param array{string, string, string, string, string} $fields */
    private function csv(SplTempFileObject $csv, array $fields): void
    {
        $fields[1] = $this->maskContactDetails($fields[1]);
        $fields[3] = $this->maskContactDetails($fields[3]);
        $fields = array_map(static fn (string $value): string => preg_match('/^[\s\p{Z}]*[=+\-@＝＋－＠]/u', $value) === 1
            ? "'".$value : $value, $fields);
        $csv->rewind();
        $length = $csv->fputcsv($fields, ',', '"', '');
        if ($length === false || $length === 0) {
            throw new \RuntimeException('No se pudo generar la fila CSV.');
        }
        $csv->rewind();
        $line = $csv->fread($length);
        if ($line === false || strlen($line) !== $length) {
            throw new \RuntimeException('No se pudo leer la fila CSV.');
        }
        $this->output->write($line, false, OutputInterface::OUTPUT_RAW);
    }
}
