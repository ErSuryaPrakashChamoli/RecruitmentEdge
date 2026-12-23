<?php

namespace App\Services\Integrations\Humiq;

use App\Models\HumiqEmployeeLink;
use App\Services\HireSeparationService;
use App\Services\Integrations\Handlers\InvalidPayload;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * HumIQ's separation webhooks (contract 1.4), applied by HumiqLifecycleHandler for an employee RMS handed over. `data`
 * carries the employee (employee_id, employee_code, external_references) and `separation`:
 *
 *   {exit_number, rms_reference, origin (rms|humiq), type, type_label, status, last_working_day,
 *    previous_last_working_day, raised_by, note}
 *
 * - employee.separation_started: HumIQ opened the exit — it approved RMS's separation (rms_reference), or the exit was
 *   raised in HumIQ (a resignation, or by HR): the employment closes on the last working day and the full and final
 *   settlement follows;
 * - employee.separation_rejected: HumIQ's HR did not approve RMS's separation (rms_reference, note);
 * - employee.separation_withdrawn: the exit was withdrawn in HumIQ, the person stays;
 * - employee.separation_date_changed: the last working day moved;
 * - employee.separation_completed: the exit is complete and the employment closed.
 */
final class HumiqSeparations
{
    public function __construct(private readonly HireSeparationService $separations) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function started(HumiqEmployeeLink $link, array $data, Carbon $occurredAt): array
    {
        return $this->separations->startedInHumiq($link, $this->exit($data), $occurredAt);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function rejected(HumiqEmployeeLink $link, array $data, Carbon $occurredAt): array
    {
        $separation = $this->section($data);
        $reference = self::text($separation['rms_reference'] ?? null) ?? throw new InvalidPayload('A refused separation names no RMS reference.');

        return $this->separations->rejectedInHumiq($link, $reference, self::text($separation['note'] ?? null, 500), $occurredAt);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function withdrawn(HumiqEmployeeLink $link, array $data, Carbon $occurredAt): array
    {
        $separation = $this->section($data);
        $number = self::text($separation['exit_number'] ?? null);
        $reference = self::text($separation['rms_reference'] ?? null);

        if ($number === null && $reference === null) {
            throw new InvalidPayload('A withdrawn separation names neither HumIQ\'s exit number nor an RMS reference.');
        }

        return $this->separations->withdrawnInHumiq($link, $number, $reference, $occurredAt);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function dateChanged(HumiqEmployeeLink $link, array $data, Carbon $occurredAt): array
    {
        $exit = $this->exit($data);

        return $this->separations->dateChangedInHumiq($link, $exit['number'], $exit['last_working_day'], $occurredAt);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function completed(HumiqEmployeeLink $link, array $data, Carbon $occurredAt): array
    {
        return $this->separations->completedInHumiq($link, ['completed' => true] + $this->exit($data), $occurredAt);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{number: string, rms_reference: ?string, type: ?string, last_working_day: Carbon, raised_by: ?string, completed: bool}
     */
    private function exit(array $data): array
    {
        $separation = $this->section($data);

        return [
            'number' => self::text($separation['exit_number'] ?? null) ?? throw new InvalidPayload('The separation carries no HumIQ exit number.'),
            'rms_reference' => self::text($separation['rms_reference'] ?? null),
            'type' => self::text($separation['type'] ?? null, 40),
            'last_working_day' => self::date($separation['last_working_day'] ?? null) ?? throw new InvalidPayload('The separation carries no last working day.'),
            'raised_by' => self::text($separation['raised_by'] ?? null, 150),
            'completed' => ($separation['status'] ?? null) === 'completed',
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function section(array $data): array
    {
        return is_array($data['separation'] ?? null) ? $data['separation'] : throw new InvalidPayload('The event carries no separation.');
    }

    private static function text(mixed $value, int $max = 64): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? mb_substr(trim((string) $value), 0, $max) : null;
    }

    private static function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', substr($value, 0, 10)) !== 1) {
            return null;
        }

        try {
            $date = Carbon::createFromFormat('!Y-m-d', substr($value, 0, 10));

            return $date !== false && $date->format('Y-m-d') === substr($value, 0, 10) ? $date : null;
        } catch (Throwable) {
            return null;
        }
    }
}
