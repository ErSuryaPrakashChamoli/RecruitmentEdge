<?php

namespace App\Services\Integrations\Humiq;

use App\Enums\DocumentType;
use App\Models\IntegrationDocumentTransfer;

/**
 * One file HumIQ's HR sent back and still waits for: which one, what is wrong with it, and whether its new copy is in RMS.
 */
final readonly class HumiqCorrection
{
    public function __construct(
        public IntegrationDocumentTransfer $request,
        public bool $isReplaced,
    ) {}

    public function document(): string
    {
        return self::documentName((string) $this->request->document_type);
    }

    /**
     * What is wrong and what comes next, in one line.
     */
    public function line(): string
    {
        return "{$this->document()} ({$this->request->file_name}): ".str((string) $this->request->correction)->squish()->finish('.')
            .($this->isReplaced ? ' The new copy is in RMS and goes to HumIQ when the hand-over is sent again.' : ' Upload a new copy.');
    }

    public static function documentName(string $type): string
    {
        return DocumentType::tryFrom($type)?->label() ?? str($type)->replace('_', ' ')->ucfirst()->toString();
    }
}
