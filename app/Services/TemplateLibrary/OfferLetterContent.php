<?php

namespace App\Services\TemplateLibrary;

/**
 * Offer letters of the Template Library as rich text with OfferLetterRenderer::MERGE_TAGS, written
 * below as {tag}. They state only what the offer holds (CTC per year, dates, designation) and leave
 * probation, notice and benefits to the company's own policy, which the administrator can spell out
 * after adding the letter.
 */
class OfferLetterContent
{
    private const string OPENING = '<p>Date: {offer_date}<br>Reference: {offer_code}</p><p>Dear {candidate_name},</p>';

    private const string CLOSING = '<h3>Accepting this offer</h3><p>This offer is valid until <strong>{offer_valid_until}</strong>. To accept, please sign and return a copy of this letter before that date. If you have any question, please contact {recruiter_name}.</p><p>We look forward to welcoming you.</p><p>For <strong>{company_name}</strong></p><p>Authorised Signatory</p><hr><p>I have read this letter and accept the offer on these terms.</p><p>Name: {candidate_name}</p><p>Signature: ______________________ &nbsp; Date: ______________</p>';

    /**
     * @return array<int, array{key: string, name: string, use_when: string, body: string}>
     */
    public function all(): array
    {
        return [
            [
                'key' => 'full_time',
                'name' => 'Full-Time Offer Letter',
                'use_when' => 'Use it for permanent employees. Covers role, annual CTC, joining date and conditions.',
                'body' => $this->letter(
                    '<p>We are pleased to offer you the position of <strong>{designation}</strong> in our {department} department at {location}. This letter sets out the main terms of your employment with {company_name}.</p>'
                    .'<h3>Your role and joining date</h3><p>You will join us on <strong>{expected_joining_date}</strong> as a full-time employee.</p>'
                    .$this->compensation()
                    .'<h3>Terms of employment</h3><ul><li><p>Probation, notice period, working hours, leave and benefits follow the company policy that applies to your grade.</p></li><li><p>This offer depends on satisfactory background and reference checks and on the documents you share being correct.</p></li><li><p>You will be asked to sign the company\'s confidentiality and code of conduct documents when you join.</p></li></ul>',
                ),
            ],
            [
                'key' => 'internship',
                'name' => 'Internship Offer Letter',
                'use_when' => 'Use it for interns and trainees on a stipend. Makes clear that it is not permanent employment.',
                'body' => $this->letter(
                    '<p>We are pleased to offer you an internship as <strong>{designation}</strong> in our {department} department at {location}.</p>'
                    .'<h3>Internship period</h3><p>Your internship begins on <strong>{expected_joining_date}</strong>. Its duration will be confirmed to you in writing by the HR team.</p>'
                    .'<h3>Stipend</h3><p>You will be paid a fixed stipend at the rate of <strong>{fixed_salary}</strong> per annum, paid in monthly instalments for the period you work, after the deductions required by law.</p>'
                    .'<h3>Terms of the internship</h3><ul><li><p>This is a training engagement. It does not create permanent employment or a promise of it.</p></li><li><p>You will receive a completion certificate when you finish the internship satisfactorily.</p></li><li><p>You must keep the company\'s information confidential during and after the internship.</p></li></ul>',
                ),
            ],
            [
                'key' => 'fixed_term',
                'name' => 'Fixed-Term Contract Offer Letter',
                'use_when' => 'Use it for project or replacement hiring, where the engagement ends on an agreed date.',
                'body' => $this->letter(
                    '<p>We are pleased to offer you a fixed-term contract as <strong>{designation}</strong> in our {department} department at {location}.</p>'
                    .'<h3>Contract period</h3><p>Your contract begins on <strong>{expected_joining_date}</strong>. The end date is stated in the contract you will sign before joining. The contract ends on that date without further notice, unless both sides agree to extend it in writing.</p>'
                    .$this->compensation()
                    .'<h3>Terms of the contract</h3><ul><li><p>The contract does not create a right to permanent employment.</p></li><li><p>Either side may end the contract early by giving the notice stated in it.</p></li><li><p>This offer depends on satisfactory background checks and on the documents you share being correct.</p></li></ul>',
                ),
            ],
            [
                'key' => 'campus',
                'name' => 'Campus and Fresher Offer Letter',
                'use_when' => 'Use it for graduates hired from campus, before their final results are out.',
                'body' => $this->letter(
                    '<p>Congratulations on being selected from your campus. We are pleased to offer you your first role with us as <strong>{designation}</strong> in our {department} department at {location}.</p>'
                    .'<h3>Your joining date</h3><p>You will join us on <strong>{expected_joining_date}</strong> and begin with an induction and training programme. We will write to you if this date changes.</p>'
                    .$this->compensation()
                    .'<h3>What this offer depends on</h3><ul><li><p>You complete your degree and share your final mark sheets and provisional certificate.</p></li><li><p>The information and documents you shared with us are correct.</p></li><li><p>You complete the training programme satisfactorily.</p></li></ul><p>Probation, notice period, leave and benefits follow the company policy that applies to your grade.</p>',
                ),
            ],
        ];
    }

    private function compensation(): string
    {
        return '<h3>Your compensation</h3><ul><li><p>Total cost to company (CTC): <strong>{offered_ctc}</strong> per annum</p></li><li><p>Fixed pay: {fixed_salary} per annum</p></li><li><p>Variable pay: {variable_salary} per annum</p></li><li><p>One-time joining bonus: {joining_bonus}</p></li></ul><p>Salary is paid monthly, after the deductions required by law.</p>';
    }

    private function letter(string $terms): string
    {
        return (string) preg_replace('/\{([a-z_]+)\}/', '<span data-type="mergeTag" data-id="$1"></span>', self::OPENING.$terms.self::CLOSING);
    }
}
