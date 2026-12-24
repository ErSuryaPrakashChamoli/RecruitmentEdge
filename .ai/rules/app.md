---
paths:
  - 'app/**'
---

# App

## Calendar dates are business dates: use MetricPeriod::now(), never now()->toDateString()
DATE columns (offer_date, offer_expiry, expected_doj, actual_doj, opening_date, application_date) and "today" comparisons are read in the client's own timezone (tenants.timezone, through MetricPeriod::timezone(); config metrics.business_timezone only where no client is at work). now()/today() give the UTC date, a day behind between 00:00 and 05:30 IST and a day ahead in the American evening. A DATE column is past or future by its date string (`$offer->offer_expiry->toDateString() < MetricPeriod::now()->toDateString()`), never isPast()/isFuture(). Produce and compare them with MetricPeriod::now()->toDateString() or MetricPeriod::businessDate($instant); filter DATE columns with whereDate(). Tests: build fixtures the same way; pin instants with travelTo, and prove window-safety with TEST_NOW=2026-12-07T21:30:00Z (TestCase pins the clock; travelBack returns to it). Exception: automation daily caps reset at 00:00 UTC by documented rule.

## Nothing is India-only: ask ClientRegion, ClientCurrency, MetricPeriod and PhoneNumber
Clients work in any country; tenants.country, currency and timezone are set when the client is created (ProvisioningRequest derives the last two from the country). Amounts: ClientCurrency::format(), AmountInput for a typed one, `->money()` without a currency (AppServiceProvider sets the client's); never a ₹, 'INR' or en_IN. Platform bills are Billing\Money, with their own currency. Days: MetricPeriod. Phones: PhoneNumber. Papers, addresses, schooling: ClientRegion::isIndia() decides between the Indian fields (PAN, Aadhaar, PIN code, 10th/12th) and the general ones; India's forms stay exactly as they are. Nothing is ever converted between currencies. HumIQ takes Indian statutory numbers only (OnboardingSections::payload() drops the others). Open, owner's decision (OD-18/D-09): interview and follow-up clock times are stored as typed but labelled UTC.

## Names and mobile numbers are put right where they come in: NameInput, MobileInput, NameCase, MobileNumber
Owner's requirement (2026-12-20): every word of a name starts with a capital, the rest is small, and an Indian client's mobile number has ten digits, on every form. A staff form uses Filament\Support\NameInput (a person; `->words()` for a company, job title, school or address, where capitals already typed stay: TCS, HR) and MobileInput, never a plain TextInput. A request or service that takes a name from outside calls NameCase::person() or words() and the rule MobileNumber (`orLandline: true` for a contact who may have a landline). On a candidate's page: `data-case="person"` or `"words"` (resources/js/name-case.js, which must give the same answers as NameCase). Not in the models: the privacy and tenancy tests look for names written in capitals, and would pass without proving anything.

## A time kept in a file is written into it by the app's clock, never read from the file's modification time
A file's lastModified() is the real clock of the disk, while now() is the app's (pinned by TEST_NOW, moved by travel(), or another server's). MaskedResumes compared the two and, with the clock pinned, a copy that failed a minute ago looked hours old (InterviewerResumeTest, 2026-12-23). Its markers now hold now()->getTimestamp() and are read back (writeMarker()/isRecent()). Do the same for any marker or cache file whose age decides something.

## Every class in App\Events uses SerializesModels, even one that carries only ids
tests/Feature/Reliability/QueuePayloadPrivacyTest.php (arch) requires the trait on every App\Events class, so a queued listener never stores a whole model; an ids-only event needs it too. The arch test names only the first class without it, so fixing one can reveal the next: HireSeparationUpdated hid JoiningAssetsChanged (2026-12-23, found by the full suite, not by either feature's own tests). Write a new event as `use Dispatchable, SerializesModels;`, as OfferAccepted does.
