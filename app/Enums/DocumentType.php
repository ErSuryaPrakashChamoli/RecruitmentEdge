<?php

namespace App\Enums;

enum DocumentType: string
{
    case Resume = 'resume';
    case IdProof = 'id_proof';
    case AddressProof = 'address_proof';
    case EducationCertificate = 'education_certificate';
    case ExperienceLetter = 'experience_letter';
    case RelievingLetter = 'relieving_letter';
    case SalarySlip = 'salary_slip';
    case BankStatement = 'bank_statement';
    case PreviousOfferLetter = 'previous_offer_letter';
    case OtherPayProof = 'other_pay_proof';
    case PhotoId = 'photo_id';
    case BankDetails = 'bank_details';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Resume => 'Resume',
            self::IdProof => 'ID Proof',
            self::AddressProof => 'Address Proof',
            self::EducationCertificate => 'Education Certificate',
            self::ExperienceLetter => 'Experience Letter',
            self::RelievingLetter => 'Relieving Letter',
            self::SalarySlip => 'Salary Slip',
            self::BankStatement => 'Bank Statement',
            self::PreviousOfferLetter => 'Offer Letter from Last Employer',
            self::OtherPayProof => 'Other Supporting Document',
            self::PhotoId => 'Photo ID',
            self::BankDetails => 'Bank Details',
            self::Other => 'Other',
        };
    }

    /**
     * The papers that show what a candidate earns now: sent with the salary of a candidate who has worked before, and opened
     * by its approvers (SalaryProofs).
     *
     * @return list<self>
     */
    public static function payProofs(): array
    {
        return [self::SalarySlip, self::BankStatement, self::PreviousOfferLetter, self::OtherPayProof];
    }

    public function isPayProof(): bool
    {
        return in_array($this, self::payProofs(), true);
    }
}
