<?php

namespace App\Enums;

/**
 * What a candidate's documents prove, in the order a recruiter reviews them (DocumentType::category()).
 */
enum DocumentCategory: string
{
    case Identity = 'identity';
    case Address = 'address';
    case Education = 'education';
    case Experience = 'experience';
    case Salary = 'salary';
    case Resume = 'resume';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Identity => 'Identity proof',
            self::Address => 'Address proof',
            self::Education => 'Education',
            self::Experience => 'Experience',
            self::Salary => 'Salary and bank proof',
            self::Resume => 'Resume',
            self::Other => 'Other files',
        };
    }

    /**
     * The document types of this group.
     *
     * @return list<DocumentType>
     */
    public function types(): array
    {
        return array_values(array_filter(DocumentType::cases(), fn (DocumentType $type): bool => $type->category() === $this));
    }

    /**
     * Document types by group, for a choice of type.
     *
     * @return array<string, array<string, string>>
     */
    public static function typeOptions(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $category): array => [$category->label() => collect($category->types())->mapWithKeys(fn (DocumentType $type): array => [$type->value => $type->label()])->all()])
            ->all();
    }
}
