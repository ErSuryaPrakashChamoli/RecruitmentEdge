<?php

namespace App\Services\TemplateLibrary;

use App\Enums\CommunicationChannel;
use App\Services\ClientRegion;

/**
 * Candidate messages of the Template Library, in the order a candidate meets them. Wording only:
 * CommunicationTemplateService validates and stores it.
 *
 * Writing rules:
 * - Only TemplateRenderer::VARIABLES, and only variables the moment has a value for: a message with
 *   an unfilled variable is refused at send time (no interview details after a no-show, nothing
 *   about a position when re-engaging a talent pool). A message the application sends by itself
 *   never names the recruiter: for a careers-page applicant that may only be the requisition's
 *   manager or creator (CareerApplicationService), not someone who will write to them.
 * - Keys starting with `joining` or `onboarding` are the ones still sent after a candidate joined
 *   (SendTimeGuard::POST_HIRE_KEY_PREFIXES).
 * - Nothing a candidate cannot do: the portal confirms interviews and takes documents, it does not
 *   show offers.
 */
class MessageTemplateContent
{
    private const string SIGN_OFF = "\n\nWarm regards,\n{{recruiter.name}}\n{{company.name}}";

    private const string TEAM_SIGN_OFF = "\n\nWarm regards,\nTalent Acquisition Team\n{{company.name}}";

    /**
     * `automatic` messages are sent by the application itself once they are Active; the others are
     * sent by a recruiter or an automation rule.
     *
     * @return array<int, array{key: string, name: string, use_when: string, automatic: bool, channels: array<int, CommunicationChannel>, subject: string, body: string, short: string}>
     */
    public function all(): array
    {
        $everywhere = [CommunicationChannel::Email, CommunicationChannel::WhatsApp, CommunicationChannel::Sms];
        $emailAndWhatsApp = [CommunicationChannel::Email, CommunicationChannel::WhatsApp];
        [$identityPapers, $identityShort] = ClientRegion::isIndia() ? ['PAN card and Aadhaar card', 'PAN, Aadhaar'] : ['passport or national ID card', 'passport or national ID'];

        return [
            [
                'key' => 'application_received',
                'name' => 'Application received',
                'use_when' => 'Use it to thank every applicant and give them a reference number.',
                'automatic' => true,
                'channels' => $everywhere,
                'subject' => 'We have received your application for {{requisition.title}}',
                'body' => "Dear {{candidate.first_name}},\n\nThank you for applying for the {{requisition.title}} role at {{company.name}}. We have received your application. Your reference number is {{application.reference}}.\n\nOur recruitment team is reviewing your profile and will contact you about the next step. You can follow your application here: {{links.portal}}".self::TEAM_SIGN_OFF,
                'short' => 'Hi {{candidate.first_name}}, thank you for applying for {{requisition.title}} at {{company.name}}. Your reference is {{application.reference}}. Follow your application: {{links.portal}}',
            ],
            [
                'key' => 'application_shortlisted',
                'name' => 'Shortlisted: next steps',
                'use_when' => 'Use it when you shortlist someone and have not fixed the interview yet.',
                'automatic' => false,
                'channels' => $everywhere,
                'subject' => 'You are shortlisted for {{requisition.title}}',
                'body' => "Dear {{candidate.first_name}},\n\nGood news. Your profile has been shortlisted for the {{requisition.title}} role at {{company.name}}.\n\nI will contact you shortly to fix an interview. If some days or times suit you better, please let me know in advance.\n\nYour reference number is {{application.reference}}.".self::SIGN_OFF,
                'short' => 'Hi {{candidate.first_name}}, good news. You are shortlisted for {{requisition.title}} at {{company.name}}. {{recruiter.name}} will contact you shortly to fix the interview.',
            ],
            [
                'key' => 'candidate_checkin',
                'name' => 'Candidate check-in',
                'use_when' => 'Use it when a candidate has gone quiet. The "Candidate No Response Follow-up" automation sends this message.',
                'automatic' => false,
                'channels' => $emailAndWhatsApp,
                'subject' => 'Are you still interested in {{requisition.title}}?',
                'body' => "Dear {{candidate.first_name}},\n\nI wanted to check in about your application for the {{requisition.title}} role at {{company.name}}. Are you still interested?\n\nA one-line reply is enough. If your plans have changed, that is perfectly fine, please just let me know.".self::SIGN_OFF,
                'short' => 'Hi {{candidate.first_name}}, are you still interested in the {{requisition.title}} role at {{company.name}}? A quick reply to {{recruiter.name}} is enough.',
            ],
            [
                'key' => 'interview_scheduled',
                'name' => 'Interview invitation',
                'use_when' => 'Use it for every interview, in person or by video. The venue or the meeting link is filled in for you.',
                'automatic' => true,
                'channels' => $everywhere,
                'subject' => 'Interview for {{requisition.title}} on {{interview.date}}',
                'body' => "Dear {{candidate.first_name}},\n\nWe are pleased to invite you to interview for the {{requisition.title}} role at {{company.name}}.\n\nRound: {{interview.round}}\nDate: {{interview.date}}\nTime: {{interview.time}}\nMode: {{interview.mode}}\nVenue or link: {{interview.location}}\n\nPlease confirm that you can attend, or ask for another time, here: {{links.portal}}".self::TEAM_SIGN_OFF,
                'short' => 'Hi {{candidate.first_name}}, your {{requisition.title}} interview is on {{interview.date}} at {{interview.time}} ({{interview.mode}}). Venue or link: {{interview.location}}. Please confirm: {{links.portal}}',
            ],
            [
                'key' => 'interview_instructions_in_person',
                'name' => 'How to prepare: in-person interview',
                'use_when' => 'Use it after the invitation, so the candidate knows what to carry and when to arrive.',
                'automatic' => false,
                'channels' => $emailAndWhatsApp,
                'subject' => 'Preparing for your interview on {{interview.date}}',
                'body' => "Dear {{candidate.first_name}},\n\nWe look forward to meeting you on {{interview.date}} at {{interview.time}} for the {{requisition.title}} role.\n\nVenue: {{interview.location}}\n\nTo help the day go smoothly, please:\n- arrive 15 minutes early\n- carry a copy of your latest resume and a government photo ID\n- keep your education and experience certificates handy\n\nIf you are running late or cannot come, please inform me as early as you can.".self::SIGN_OFF,
                'short' => 'Hi {{candidate.first_name}}, for your interview on {{interview.date}} at {{interview.time}} ({{interview.location}}), please arrive 15 minutes early with your resume and a photo ID. Running late? Please inform {{recruiter.name}}.',
            ],
            [
                'key' => 'interview_instructions_video',
                'name' => 'How to prepare: video interview',
                'use_when' => 'Use it after the invitation, so the candidate tests the link before the call.',
                'automatic' => false,
                'channels' => $emailAndWhatsApp,
                'subject' => 'Joining your video interview on {{interview.date}}',
                'body' => "Dear {{candidate.first_name}},\n\nYour video interview for the {{requisition.title}} role is on {{interview.date}} at {{interview.time}}.\n\nMeeting link: {{interview.location}}\n\nA few tips for a smooth call:\n- join from a quiet, well-lit place with a stable connection\n- test your camera, microphone and the link 10 minutes before\n- keep your resume open in front of you\n\nIf the link does not work, please contact me straight away.".self::SIGN_OFF,
                'short' => 'Hi {{candidate.first_name}}, your video interview is on {{interview.date}} at {{interview.time}}. Link: {{interview.location}}. Please test your camera and mic 10 minutes before.',
            ],
            [
                'key' => 'interview_reminder',
                'name' => 'Interview reminder',
                'use_when' => 'Use it to reduce no-shows. It goes out shortly before the interview.',
                'automatic' => true,
                'channels' => $everywhere,
                'subject' => 'Reminder: your interview is on {{interview.date}} at {{interview.time}}',
                'body' => "Dear {{candidate.first_name}},\n\nThis is a reminder of your interview for the {{requisition.title}} role.\n\nDate: {{interview.date}}\nTime: {{interview.time}}\nVenue or link: {{interview.location}}\n\nIf you have not confirmed yet, please do so here: {{links.portal}}".self::TEAM_SIGN_OFF,
                'short' => 'Reminder from {{company.name}}: your {{requisition.title}} interview is on {{interview.date}} at {{interview.time}}. Venue or link: {{interview.location}}',
            ],
            [
                'key' => 'interview_rescheduled',
                'name' => 'Interview rescheduled',
                'use_when' => 'Use it to tell the candidate the new date and time when an interview moves.',
                'automatic' => true,
                'channels' => $everywhere,
                'subject' => 'Your interview has moved to {{interview.date}}',
                'body' => "Dear {{candidate.first_name}},\n\nYour interview for the {{requisition.title}} role has a new time.\n\nDate: {{interview.date}}\nTime: {{interview.time}}\nVenue or link: {{interview.location}}\n\nWe are sorry for the change. Please confirm the new time here: {{links.portal}}".self::TEAM_SIGN_OFF,
                'short' => 'Hi {{candidate.first_name}}, your {{requisition.title}} interview has moved to {{interview.date}} at {{interview.time}}. Venue or link: {{interview.location}}. Please confirm: {{links.portal}}',
            ],
            [
                'key' => 'interview_cancelled',
                'name' => 'Interview cancelled',
                'use_when' => 'Use it so that nobody travels for an interview that is not happening.',
                'automatic' => true,
                'channels' => $everywhere,
                'subject' => 'Your interview on {{interview.date}} is cancelled',
                'body' => "Dear {{candidate.first_name}},\n\nWe are sorry to inform you that your interview for the {{requisition.title}} role on {{interview.date}} at {{interview.time}} has been cancelled.\n\nOur recruitment team will contact you about the next step. Thank you for your understanding.".self::TEAM_SIGN_OFF,
                'short' => 'Hi {{candidate.first_name}}, your {{requisition.title}} interview on {{interview.date}} is cancelled. We are sorry. Our recruitment team will contact you about the next step.',
            ],
            [
                'key' => 'interview_no_show_followup',
                'name' => 'Missed interview',
                'use_when' => 'Use it when a candidate did not turn up and you want to give them one more chance.',
                'automatic' => false,
                'channels' => $emailAndWhatsApp,
                'subject' => 'We missed you at your interview for {{requisition.title}}',
                'body' => "Dear {{candidate.first_name}},\n\nWe were expecting you at your interview for the {{requisition.title}} role and could not reach you. We hope all is well.\n\nIf you are still interested, please contact me within two working days and I will try to arrange another time.".self::SIGN_OFF,
                'short' => 'Hi {{candidate.first_name}}, we missed you at your {{requisition.title}} interview. Still interested? Please contact {{recruiter.name}} within two working days to fix another time.',
            ],
            [
                'key' => 'application_on_hold',
                'name' => 'Application on hold',
                'use_when' => 'Use it when a decision is taking longer than expected, so good candidates do not lose interest.',
                'automatic' => false,
                'channels' => $emailAndWhatsApp,
                'subject' => 'An update on your application for {{requisition.title}}',
                'body' => "Dear {{candidate.first_name}},\n\nThank you for your patience. Your application for the {{requisition.title}} role is on hold for the moment while we complete an internal decision.\n\nYou are still being considered and there is nothing you need to do now. I will write to you as soon as there is news.".self::SIGN_OFF,
                'short' => 'Hi {{candidate.first_name}}, your application for {{requisition.title}} is on hold for the moment. You are still being considered. {{recruiter.name}} will update you soon.',
            ],
            [
                'key' => 'application_not_shortlisted',
                'name' => 'Not selected',
                'use_when' => 'Use it when you close an application. It is polite, clear and leaves the door open.',
                'automatic' => false,
                'channels' => $emailAndWhatsApp,
                'subject' => 'Your application for {{requisition.title}}',
                'body' => "Dear {{candidate.first_name}},\n\nThank you for your interest in the {{requisition.title}} role at {{company.name}} and for the time you gave us.\n\nAfter careful consideration, we will not be taking your application forward for this position. We know this is disappointing news.\n\nYou are welcome to apply again when another role suits your experience. We wish you every success.".self::TEAM_SIGN_OFF,
                'short' => 'Hi {{candidate.first_name}}, thank you for your interest in {{requisition.title}} at {{company.name}}. We will not be taking your application forward this time. You are welcome to apply again. We wish you every success.',
            ],
            [
                'key' => 'candidate_selected',
                'name' => 'Selected: offer coming',
                'use_when' => 'Use it as soon as a candidate is selected, while the offer is being prepared.',
                'automatic' => false,
                'channels' => $everywhere,
                'subject' => 'Congratulations, you are selected for {{requisition.title}}',
                'body' => "Dear {{candidate.first_name}},\n\nCongratulations! You have been selected for the {{requisition.title}} role at {{company.name}}.\n\nWe are preparing your offer now. I will call you to discuss the details and may ask for a few documents, such as your latest payslips.\n\nWe look forward to working with you.".self::SIGN_OFF,
                'short' => 'Congratulations {{candidate.first_name}}! You are selected for {{requisition.title}} at {{company.name}}. We are preparing your offer and {{recruiter.name}} will call you shortly.',
            ],
            [
                'key' => 'offer_released',
                'name' => 'Offer released',
                'use_when' => 'Use it to announce the offer. The recruiter shares the letter itself.',
                'automatic' => true,
                'channels' => $everywhere,
                'subject' => 'Your offer from {{company.name}}',
                'body' => "Dear {{candidate.first_name}},\n\nCongratulations! Your offer for the {{requisition.title}} role at {{company.name}} has been released.\n\nYour recruiter will share the offer letter with you and go through the details. Please read it carefully and ask about anything that is not clear.".self::TEAM_SIGN_OFF,
                'short' => 'Congratulations {{candidate.first_name}}! Your offer for {{requisition.title}} at {{company.name}} has been released. Your recruiter will share the letter and the details.',
            ],
            [
                'key' => 'offer_expiry_reminder',
                'name' => 'Offer reminder',
                'use_when' => 'Use it a day or two before an offer expires, when the candidate has not decided.',
                'automatic' => false,
                'channels' => $everywhere,
                'subject' => 'Your offer for {{requisition.title}} is waiting for your reply',
                'body' => "Dear {{candidate.first_name}},\n\nYour offer for the {{requisition.title}} role at {{company.name}} is still waiting for your decision and will expire soon. The last date is mentioned in your offer letter.\n\nIf something is holding you back, please tell me. I will be glad to help.".self::SIGN_OFF,
                'short' => 'Hi {{candidate.first_name}}, your offer for {{requisition.title}} at {{company.name}} expires soon. Any questions? Please contact {{recruiter.name}}.',
            ],
            [
                'key' => 'offer_accepted_welcome',
                'name' => 'Offer accepted: welcome',
                'use_when' => 'Use it right after a candidate accepts. A warm message here helps people turn up on day one.',
                'automatic' => false,
                'channels' => $emailAndWhatsApp,
                'subject' => 'Welcome to {{company.name}}',
                'body' => "Dear {{candidate.first_name}},\n\nThank you for accepting our offer for the {{requisition.title}} role. We are delighted to have you with us.\n\nYour joining date is {{offer.joining_date}}. Until then I am your point of contact, so please write to me with any question, big or small.".self::SIGN_OFF,
                'short' => 'Hi {{candidate.first_name}}, thank you for accepting our offer. We look forward to welcoming you to {{company.name}} on {{offer.joining_date}}. Any questions? Please contact {{recruiter.name}}.',
            ],
            [
                'key' => 'joining_document_request',
                'name' => 'Documents needed',
                'use_when' => 'Use it after the offer is accepted, to collect joining documents before day one.',
                'automatic' => false,
                'channels' => $emailAndWhatsApp,
                'subject' => 'Documents we need before you join',
                'body' => "Dear {{candidate.first_name}},\n\nTo complete your joining formalities, please keep clear copies of these documents ready:\n- {$identityPapers}\n- education certificates and mark sheets\n- relieving or experience letters from previous employers\n- last three months' payslips, if you are employed\n- a cancelled cheque or bank passbook page\n- a recent passport-size photograph\n\nYou can upload them under Documents here: {{links.portal}}".self::SIGN_OFF,
                'short' => 'Hi {{candidate.first_name}}, please upload your joining documents ({$identityShort}, education and relieving letters, payslips, bank proof, photo) here: {{links.portal}}',
            ],
            [
                'key' => 'joining_reminder',
                'name' => 'Joining reminder',
                'use_when' => 'Use it to remind a new joiner just before day one.',
                'automatic' => true,
                'channels' => $everywhere,
                'subject' => 'See you on {{joining.date}}',
                'body' => "Dear {{candidate.first_name}},\n\nWe look forward to welcoming you to {{company.name}} as {{requisition.title}} on {{joining.date}}.\n\nPlease carry your original documents and a photo ID. If anything has changed, please inform your recruiter today.".self::TEAM_SIGN_OFF,
                'short' => 'Hi {{candidate.first_name}}, we look forward to welcoming you to {{company.name}} on {{joining.date}}. Please carry your original documents. If anything has changed, inform your recruiter today.',
            ],
            [
                'key' => 'onboarding_welcome',
                'name' => 'Joined: welcome and HumIQ onboarding',
                'use_when' => 'Use it on the joining day. Change the HumIQ line if you use another HR system.',
                'automatic' => false,
                'channels' => $emailAndWhatsApp,
                'subject' => 'Welcome aboard, {{candidate.first_name}}',
                'body' => "Dear {{candidate.first_name}},\n\nWelcome to {{company.name}}! We are happy to have you with us as {{requisition.title}}.\n\nYour recruitment is complete. From today, your employee profile, attendance, leave and payroll are handled in HumIQ, our HR system. The HR team will share your login details with you.\n\nWe wish you a great start.".self::SIGN_OFF,
                'short' => 'Welcome to {{company.name}}, {{candidate.first_name}}! From today your employee profile, attendance, leave and payroll are in HumIQ. HR will share your login details.',
            ],
            [
                'key' => 'talent_pool_reengagement',
                'name' => 'Talent pool: new openings',
                'use_when' => 'Use it to write to good people you met earlier, when you start hiring again.',
                'automatic' => false,
                'channels' => $emailAndWhatsApp,
                'subject' => '{{company.name}} is hiring again',
                'body' => "Dear {{candidate.first_name}},\n\nWe were impressed by your profile when we last spoke, and we are hiring again at {{company.name}}.\n\nIf you are open to a new role, please reply with your current location, notice period and the kind of work you are looking for. We will match you with a suitable opening.".self::TEAM_SIGN_OFF,
                'short' => 'Hi {{candidate.first_name}}, {{company.name}} is hiring again and we remember your profile. Open to a new role? Please reply with your location and notice period.',
            ],
        ];
    }
}
