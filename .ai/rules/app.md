---
paths:
  - 'app/**'
---

# App

## Calendar dates are business dates: use MetricPeriod::now(), never now()->toDateString()
DATE columns (offer_date, offer_expiry, expected_doj, actual_doj, opening_date, application_date) and "today" comparisons are read in metrics.business_timezone. now()/today() give the UTC date, a day behind between 00:00 and 05:30 IST. Produce and compare them with MetricPeriod::now()->toDateString() or MetricPeriod::businessDate($instant); filter DATE columns with whereDate(). Tests: build fixtures the same way; pin instants with travelTo, and prove window-safety with TEST_NOW=2026-12-07T21:30:00Z (TestCase pins the clock; travelBack returns to it). Exception: automation daily caps reset at 00:00 UTC by documented rule.
