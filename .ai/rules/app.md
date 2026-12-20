---
paths:
  - 'app/**'
---

# App

## Calendar dates are business dates: use MetricPeriod::now(), never now()->toDateString()
DATE columns (offer_date, offer_expiry, expected_doj, actual_doj, opening_date, application_date) and "today" comparisons are read in metrics.business_timezone. now()/today() give the UTC date, a day behind between 00:00 and 05:30 IST. Produce and compare them with MetricPeriod::now()->toDateString() or MetricPeriod::businessDate($instant); filter DATE columns with whereDate(). Tests: build fixtures the same way; pin instants with travelTo, and prove window-safety with TEST_NOW=2026-12-07T21:30:00Z (TestCase pins the clock; travelBack returns to it). Exception: automation daily caps reset at 00:00 UTC by documented rule.

## Names and mobile numbers are put right where they come in: NameInput, MobileInput, NameCase, MobileNumber
Owner's requirement (2026-12-20): every word of a name starts with a capital, the rest is small, and an Indian client's mobile number has ten digits, on every form. A staff form uses Filament\Support\NameInput (a person; `->words()` for a company, job title, school or address, where capitals already typed stay: TCS, HR) and MobileInput, never a plain TextInput. A request or service that takes a name from outside calls NameCase::person() or words() and the rule MobileNumber (`orLandline: true` for a contact who may have a landline). On a candidate's page: `data-case="person"` or `"words"` (resources/js/name-case.js, which must give the same answers as NameCase). Not in the models: the privacy and tenancy tests look for names written in capitals, and would pass without proving anything.
