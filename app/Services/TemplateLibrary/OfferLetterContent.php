<?php

namespace App\Services\TemplateLibrary;

use App\Enums\OfferLetterDesign;
use App\Services\ClientRegion;

/**
 * Offer letters of the Template Library as rich text with OfferLetterRenderer::MERGE_TAGS, written
 * below as {tag}. The short ones state only what the offer holds (CTC per year, dates, designation)
 * and leave probation, notice and benefits to the company's own policy. The full one names them all:
 * its blanks are OfferLetterDetails, filled with the company's usual values after adding the letter,
 * so nothing is promised here that the company has not decided.
 */
class OfferLetterContent
{
    private const string OPENING = '<p>Date: {offer_date}<br>Reference: {offer_code}</p><p>Dear {candidate_name},</p>';

    private const string CLOSING = '<h3>Accepting this offer</h3><p>This offer is valid until <strong>{offer_valid_until}</strong>. To accept, please sign and return a copy of this letter before that date. If you have any question, please contact {recruiter_name}.</p><p>We look forward to welcoming you.</p><p>For <strong>{company_name}</strong></p><p>Authorised Signatory</p><hr><p>I have read this letter and accept the offer on these terms.</p><p>Name: {candidate_name}</p><p>Signature: ______________________ &nbsp; Date: ______________</p>';

    /**
     * @return array<int, array{key: string, name: string, use_when: string, body: string, design?: OfferLetterDesign, footer?: string}>
     */
    public function all(): array
    {
        return [
            [
                'key' => 'full_employment',
                'name' => 'Full Employment Offer Letter',
                'use_when' => 'Use it when the letter has to say everything: 12 sections from duties to notice, both signatures, and Annexure A with every part of the salary.',
                'body' => $this->withTags($this->fullLetter()),
                'design' => OfferLetterDesign::Letterhead,
                'footer' => 'Confidential',
            ],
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

    private function fullLetter(): string
    {
        $section = fn (string $title, string ...$parts): string => "<h3>{$title}</h3>".implode('', array_map(fn (string $part): string => str_starts_with($part, '<') ? $part : "<p>{$part}</p>", $parts));
        $fact = fn (string $name, string $value): string => "<tr><th><p>{$name}</p></th><td><p>{$value}</p></td></tr>";
        $cell = fn (string $name, string $value): string => "<td><p><strong>{$name}:</strong> {$value}</p></td>";
        $points = fn (string ...$points): string => '<ul>'.implode('', array_map(fn (string $point): string => "<li><p>{$point}</p></li>", $points)).'</ul>';

        return '<h1 style="text-align: center">EMPLOYMENT OFFER LETTER</h1><p style="text-align: center">Offer reference: {offer_code}</p>'
            .'<table><tbody>'
            .'<tr>'.$cell('Date of issue', '{offer_date}').$cell('Offer valid until', '{offer_valid_until}').'</tr>'
            .'<tr>'.$cell('Candidate name', '{candidate_name}').$cell('Candidate address', '{candidate_address}').'</tr>'
            .'<tr>'.$cell('Position', '{designation}').$cell('Department', '{department}').'</tr>'
            .'</tbody></table>'
            .'<p>Dear {candidate_name},</p>'
            .'<p>We are pleased to offer you employment with {company_name} (the “Company”) for the position of <strong>{designation}</strong> in the {department} department, subject to the terms and conditions set out in this letter. We believe your skills and experience will be valuable to our team.</p>'
            .$section(
                '1. Position and Employment Details',
                '<table><tbody>'
                .$fact('Designation', '{designation}')
                .$fact('Department / function', '{department}')
                .$fact('Work location', '{work_location}')
                .$fact('Employment type', '{employment_type}')
                .$fact('Reporting to', '{reporting_manager}')
                .$fact('Date of joining', '{expected_joining_date}')
                .$fact('Work arrangement', '{work_arrangement}')
                .'</tbody></table>',
            )
            .$section(
                '2. Compensation and Benefits',
                'Your total annual Cost to Company (CTC) will be <strong>{offered_ctc}</strong> ({offered_ctc_in_words}), subject to applicable statutory deductions and tax.',
                '<table><tbody><tr><th><p>Component</p></th><th><p>Monthly</p></th><th><p>Annual</p></th></tr><tr><td><p><strong>Total CTC</strong></p></td><td><p>{ctc_per_month}</p></td><td><p>{offered_ctc}</p></td></tr></tbody></table>',
                'The detailed monthly and annual salary breakup, including salary components, employer contributions, applicable deductions and estimated net take-home pay, is provided in Annexure A: Salary Structure, which forms an integral part of this offer letter. Salary will be paid through bank transfer after applicable deductions, in accordance with the Company’s payroll cycle and policies.',
            )
            .$section('3. Probation and Confirmation', 'Your initial probation period will be <strong>{probation_period}</strong> from your date of joining. During this period, your performance, conduct, attendance and suitability for the role will be reviewed. The Company may extend the probation period in writing where considered necessary. Confirmation of employment, if applicable, will be communicated to you in writing.')
            .$section('4. Working Hours, Attendance and Holidays', 'Your normal working days will be <strong>{working_days}</strong> and your working hours <strong>{working_hours}</strong>, subject to business requirements and applicable law. You are expected to follow the Company’s attendance, punctuality, leave, holiday, work-from-home and related policies as communicated from time to time. Any overtime or compensatory arrangement, where applicable, will be handled in accordance with Company policy and applicable law.')
            .$section('5. Leave and Other Benefits', 'You will be eligible for leave and other employment benefits in accordance with the Company’s policies as applicable to your grade, location and employment category, and subject to applicable statutory requirements. Details of leave entitlements, insurance or other benefits (if offered) will be shared separately or made available through the HR team.')
            .$section('6. Duties, Conduct and Company Policies', 'You are expected to perform your duties diligently, professionally and in the best interests of the Company; follow lawful and reasonable instructions; maintain accurate work records; and comply with all applicable Company policies, procedures, information-security requirements and workplace standards. You must promptly disclose any actual or potential conflict of interest that may affect your role.')
            .$section('7. Confidentiality, Data Protection and Intellectual Property', 'During and after your employment, you must protect all confidential or proprietary information relating to the Company, its clients, customers, partners, employees and business operations. You must not disclose, copy, misuse or retain such information except as required for authorised work. Any work product, materials, documents, processes or intellectual property created by you in the course of your employment for the Company will be handled in accordance with applicable law and the Company’s policies and agreements. You may be asked to sign a separate confidentiality, data-protection or intellectual-property undertaking.')
            .$section(
                '8. Background Verification and Documents',
                'This offer and your continued employment are subject to satisfactory verification of information and documents provided by you, including identity, address, education, prior employment and references, where applicable and lawful. You must provide the documents requested by HR, which may include:',
                $points(
                    'Government-issued identity and address proof;',
                    (ClientRegion::isIndia() ? 'PAN' : 'Tax').' and bank account details for payroll;',
                    'Educational certificates and relevant professional credentials;',
                    'Previous employment, relieving and experience documents, where applicable;',
                    'Recent photograph and other onboarding forms requested by HR.',
                ),
            )
            .$section('9. Notice Period and Separation', 'After confirmation, either party may terminate employment by giving <strong>{notice_period}</strong> of written notice or salary in lieu of notice, subject to applicable law and the Company’s policies. During probation, the notice period will be <strong>{probation_notice_period}</strong> or as stated in the applicable probation policy. The Company may, where permitted by law and policy, relieve you earlier, adjust notice pay, or waive all or part of the notice period in writing. On separation, you must complete handover formalities and return all Company property, records, devices, access cards, credentials and confidential information.')
            .$section('10. Company Property and Information Security', 'All equipment, documents, files, data, access credentials and other assets provided to you remain the property of the Company or the relevant owner. You must use them only for authorised business purposes, keep them secure and return them promptly when requested or upon separation. You must report any loss, suspected breach or unauthorised access immediately.')
            .$section('11. Accuracy of Information and Changes', 'You confirm that the information and documents submitted by you are true, complete and accurate. Any material misrepresentation, suppression of facts or submission of false documents may result in withdrawal of this offer or disciplinary action, up to and including termination, subject to applicable law. You must inform HR promptly of any change in your contact details or other relevant personal information.')
            .$section(
                '12. Offer Validity and Acceptance',
                'Please accept this offer through the private link in our email, and return a signed copy of this letter, on or before <strong>{offer_valid_until}</strong>. If we do not receive your acceptance by this date, this offer may be treated as withdrawn unless extended by the Company in writing. Your joining is expected on <strong>{expected_joining_date}</strong> at <strong>{reporting_time}</strong>. Please report to: <strong>{reporting_place}</strong>.',
                'This letter sets out the principal terms of your offer. Any additional terms contained in a separate employment agreement, policy or undertaking issued by the Company will apply to the extent communicated to you and consistent with applicable law. Any change to this offer must be made in writing by an authorised representative of the Company.',
            )
            .'<p>We look forward to welcoming you to {company_name} and wish you success in your new role.</p>'
            .'<p>{signatures}</p><p>{salary_annexure}</p>';
    }

    private function letter(string $terms): string
    {
        return $this->withTags(self::OPENING.$terms.self::CLOSING);
    }

    private function withTags(string $body): string
    {
        return (string) preg_replace('/\{([a-z_]+)\}/', '<span data-type="mergeTag" data-id="$1"></span>', $body);
    }
}
