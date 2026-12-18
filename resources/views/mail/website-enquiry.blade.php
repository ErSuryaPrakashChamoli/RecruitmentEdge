<x-mail::message>
# New website enquiry

@if ($enquiry)
**Name:** {{ $enquiry->name }}  
**E-mail:** {{ $enquiry->email }}  
@if ($enquiry->company)
**Company:** {{ $enquiry->company }}  
@endif
@if ($enquiry->job_title)
**Job title:** {{ $enquiry->job_title }}  
@endif
@if ($enquiry->phone)
**Phone:** {{ $enquiry->phone }}  
@endif
@if ($enquiry->team_size)
**Team size:** {{ \App\Services\Website\WebsiteEnquiryService::TEAM_SIZES[$enquiry->team_size] ?? $enquiry->team_size }}  
@endif
**Sent from:** {{ $enquiry->source_path ?? '—' }}  
**Received:** {{ $enquiry->created_at?->toDayDateTimeString() }}

@if ($enquiry->message)
{{ $enquiry->message }}
@endif
@else
This enquiry has since been deleted.
@endif

Work it in the platform panel's Website → Enquiries.

{{ \App\Services\Branding::platformName() }}
</x-mail::message>
