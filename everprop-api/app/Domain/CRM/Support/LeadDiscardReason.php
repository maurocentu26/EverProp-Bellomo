<?php

namespace App\Domain\CRM\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * EVP-235: moving a lead into a LOST-category stage needs a reason from a closed list. The readable text goes to
 * leads.lost_reason (current discard) and to a note in the contact history, which survives a reopen.
 */
final class LeadDiscardReason
{
    public const LABELS = [
        'NO_INSTALLMENT' => 'No llega a la cuota',
        'NO_DOWN_PAYMENT' => 'No llega al anticipo',
        'LOCATION' => 'No le gustó la ubicación / el lugar',
        'COMPETITOR' => 'Compró en la competencia',
        'OTHER' => 'Otro',
    ];

    /** @return array<string, string> */
    public static function rules(): array
    {
        return [
            'lost_reason' => 'nullable|string|in:'.implode(',', array_keys(self::LABELS)),
            'lost_reason_detail' => 'nullable|string|max:400',
        ];
    }

    /**
     * Readable reason for leads.lost_reason, or 422 when it is missing.
     *
     * @param  array<string, mixed>  $validated
     */
    public static function resolve(array $validated): string
    {
        $code = $validated['lost_reason'] ?? null;
        if (! is_string($code) || ! isset(self::LABELS[$code])) {
            throw ValidationException::withMessages(['lost_reason' => 'Elegí el motivo del descarte.']);
        }
        if ($code !== 'OTHER') {
            return self::LABELS[$code];
        }
        $detail = trim((string) ($validated['lost_reason_detail'] ?? ''));
        if ($detail === '') {
            throw ValidationException::withMessages(['lost_reason_detail' => 'Escribí el motivo del descarte.']);
        }

        return 'Otro: '.$detail;
    }

    /** History entry: a note, so it never counts as a commercial contact (stage gates, alerts, statistics). */
    public static function record(int $tenantId, int $leadId, int $userId, string $reason, CarbonInterface $now): void
    {
        DB::table('lead_follow_ups')->insert([
            'tenant_id' => $tenantId,
            'public_id' => (string) Str::uuid(),
            'lead_id' => $leadId,
            'user_id' => $userId,
            'type' => 'note',
            'occurred_at' => $now,
            'summary' => 'Lead descartado',
            'result' => 'Motivo: '.$reason,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
