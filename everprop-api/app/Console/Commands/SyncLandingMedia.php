<?php

namespace App\Console\Commands;

use App\Domain\Inventory\Models\Project;
use App\Domain\Inventory\Services\ProjectLanding;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class SyncLandingMedia extends Command
{
    protected $signature = 'everprop:landing-sync-media {manifest : JSON aprobado con tenant_public_id, assets y projects} {--apply : Persistir cambios de multimedia en project_landing}';

    protected $description = 'Sincroniza cover, gallery, documents y videos de proyectos existentes sin alterar textos editoriales ni visibilidad.';

    public function handle(ProjectLanding $landing): int
    {
        $path = $this->argument('manifest');
        $raw = file_get_contents($path);
        $manifest = json_decode($raw === false ? '' : $raw, true, flags: JSON_THROW_ON_ERROR);
        $data = Validator::make($manifest, [
            'tenant_public_id' => ['required', 'uuid'],
            'assets' => ['required', 'array', 'list', 'max:10000'],
            'projects' => ['required', 'array', 'list', 'max:1000'],
            'projects.*' => ['required', 'array'],
            'projects.*.public_id' => ['required', 'uuid', 'distinct'],
        ])->validate();

        $tenant = Tenant::query()->where('public_id', $data['tenant_public_id'])->firstOrFail();
        $updated = 0;

        DB::beginTransaction();
        try {
            $this->call('everprop:landing-assets', ['manifest' => $path]);
            foreach ($manifest['projects'] as $entry) {
                $project = Project::withoutGlobalScopes()
                    ->where('tenant_id', $tenant->id)
                    ->where('public_id', $entry['public_id'])
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->firstOrFail();

                $existing = DB::table('project_landing')
                    ->where('tenant_id', $tenant->id)
                    ->where('project_id', $project->id)
                    ->first();

                if ($existing === null) {
                    throw ValidationException::withMessages([
                        'projects' => "El proyecto {$entry['public_id']} no tiene presentación cargada en project_landing.",
                    ]);
                }

                $patch = array_intersect_key($entry, array_flip(['cover', 'gallery', 'documents', 'videos']));
                $content = $landing->validateMediaSync($project, $patch, $existing);

                DB::table('project_landing')
                    ->where('tenant_id', $tenant->id)
                    ->where('project_id', $project->id)
                    ->update([
                        'content' => json_encode($content, JSON_THROW_ON_ERROR),
                        'updated_at' => now(),
                    ]);
                $updated++;
            }

            if ($this->option('apply')) {
                DB::commit();
            } else {
                DB::rollBack();
            }
        } catch (\Throwable $exception) {
            DB::rollBack();
            throw $exception;
        }

        $this->info(($this->option('apply') ? 'Sincronización aplicada' : 'Simulación sin guardar').": {$updated} proyectos validados.");

        return self::SUCCESS;
    }
}
