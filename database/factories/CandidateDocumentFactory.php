<?php

namespace Database\Factories;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Models\Candidate;
use App\Models\CandidateDocument;
use App\Models\CandidateJoining;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CandidateDocument>
 */
class CandidateDocumentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'candidate_joining_id' => CandidateJoining::factory(),
            'document_type' => fake()->randomElement(DocumentType::cases()),
            'status' => DocumentStatus::Pending,
        ];
    }

    /**
     * The candidate's salary slip: the proof of pay that the salary of somebody who has worked before goes for approval with.
     */
    public function payProof(?Candidate $candidate = null): static
    {
        return $this->forCandidate($candidate)->state([
            'document_type' => DocumentType::SalarySlip,
            'file_path' => 'candidate-documents/salary-slip.pdf',
            'status' => DocumentStatus::Submitted,
        ]);
    }

    /**
     * A candidate-level document attached before any joining record exists.
     */
    public function forCandidate(?Candidate $candidate = null): static
    {
        return $this->state(fn (): array => [
            'candidate_joining_id' => null,
            'candidate_id' => $candidate?->id ?? Candidate::factory(),
        ]);
    }
}
