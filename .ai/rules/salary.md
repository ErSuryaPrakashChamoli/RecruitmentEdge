---
paths:
  - 'app/Services/Salary/**,app/Models/SalaryStructure.php,app/Models/StatutoryRuleChange.php,config/statutory_rules.php,app/Filament/Resources/SalaryStructures/**,app/Filament/Pages/StatutoryRulesPage.php,app/Filament/Resources/Offers/Schemas/OfferSalaryFields.php'
---

# Salary

## The salary breakup is worked out on the server and frozen at release
2026-12-19 (owner's request): an administrator (settings.manage) makes salary structures; an offer's breakup follows from its CTC.

- `Salary\OfferSalary` is the only way to a breakup, and only OfferService writes `offers.salary_breakup`. Never take a breakup, or an option the structure does not allow, from a form.
- `salary_options` holds what was settled for one person: `amounts` (only components marked `editable`) and `given` (only items left out, as `false`, and only if the structure makes them `optional`).
- Worked out on every save of a draft and once more at the release. After that only a revision that changes something it depends on (`OfferSalary::DEPENDS_ON`) works it out again.
- What the law asks for and was left out is said as a warning (`SalaryBreakup::warnings`), never blocked, and never shown to the candidate.

## RMS calculates as HumIQ does, and HumIQ is never changed for it
2026-12-20 (owner: HumIQ is built and tested, RMS follows its configuration) and 2026-12-21 (owner: "everything built in HumIQ is matching with RMS, RMS has to follow HumIQ"). What was changed in HumIQ the same day the owner asked for: all the company pays by law is part of the CTC there too, the PF charges, ESI and the welfare fund included (`payroll-2.6`, months from December 2026). RMS sends only the CTC, HumIQ splits it again for payroll, so the same structure must give the same amounts in both.

- `SalaryMonth` is HumIQ's settling of a month and `ComponentFormulas` the formula HumIQ's builder writes for each component. Change neither on your own reasoning: `SalaryMatchesHumiqTest` compares them with salaries HumIQ's own code worked out (`tests/Fixtures/humiq/salary-breakups.json`). Never edit those figures by hand; they change only when HumIQ's do, worked out by HumIQ again. `state-levies.json` does the same for the professional tax and the welfare fund of every state.
- A month is a twelfth of the whole CTC in whole rupees, a year is twelve months, so a year can miss the CTC by a few rupees. Parts that come to more than the CTC are paid in full and said as a warning, never cut.
- PF, ESI and gratuity each have their own wages: Basic, DA and the retaining allowance, what the structure counts in full (`pf_wages`), and at least half of the pay.
- What a component counts for is the administrator's choice, as the switches of HumIQ's component list: `not_for` lists what it is left out of (`SalaryCount`: CTC, gross pay, ESI contributions, ESI limit, professional tax, welfare fund, income tax). Always ask `SalaryStructureDefinition::countsFor()`; structures saved before 2026-12-21 have `esi_exempt` instead, which only `notFor()` reads.
- Kinds of component (`SalaryComponentType`): a reimbursement is pay but no wages; a figure (`input`) is typed on the offer and only read by formulas, never paid (row group `SalaryBreakup::FIGURE`, in no table and no sum).
- A monthly component that counts as statutory bonus is taken off the bonus of the year. The bonus percentage is `statutory.bonus.percent` (HumIQ: `payroll.bonus.percent`, one for the company), else the least of the rule.
- Not mirrored, because an offer has no use for them or HumIQ does not tell: whole rupees switched off, rounding per component, deductions as part of the CTC, named parameters (HumIQ's builder writes them out too), approval of a structure's version, `grade_rank` and `employee_category` in formulas.

## What is part of the CTC
2026-12-21 (owner: "add the inside or over CTC choice for statutory bonus and for gratuity and pf employer as well"): per structure the administrator chooses for the company's PF (its administration and insurance charges go with it), gratuity, the statutory bonus and the variable pay: `statutory.{pf,gratuity,bonus,variable}.in_ctc`. Until somebody chooses, PF is part of the CTC and the other three are over it, as in HumIQ; a structure without the entry means that too, so never read a missing one as "over" (`StatutoryItem::isInsideCtc()`). ESI and the labour welfare fund are always part of the CTC (owner, 2026-12-20), like what is taken off the pay (PF, ESI, PT, LWF of the employee): never offer the choice for them (`StatutoryItem::hasCtcChoice()`). Offers released before 2026-12-20 keep the breakup they were released with, PF charges over the CTC.

- HumIQ has the same choices since 2026-12-21 (owner: "add the same choices to humiq as well"): PF and the bonus in its salary structure (`pf_in_ctc`, `bonus_in_ctc` of the version), gratuity a setting of the company. HumIQ does not send RMS what it has, so both are set by hand and the hand-over window names them.
- The statutory bonus goes by Basic and DA alone, its limit of wages included, because HumIQ's bonus runs pay it so; not by the wages of the Labour Codes, which gratuity goes by.
- PF over the CTC: nothing comes off the pay for it, and `pf_employer` is 0 in formulas, as `gratuity_ctc` is. The employee's own share is taken off the pay either way.
- The PF administration and insurance charges alone can be over the CTC (owner, 2026-12-22, as HumIQ's `pf_charges_in_ctc` of the structure version): `statutory.pf.charges_in_ctc`, part of the CTC until somebody chooses. Asked only while the company's PF is part of the CTC; over it, the charges go with it whatever the entry says. Always ask `SalaryTerms::chargesInsideCtc()`. Over the CTC nothing comes off the pay for them, and they are left out of the candidate's letter as before.
- The bonus inside the CTC settles as ESI does: worked out as if due, and dropped when the pay that leaves is above its limit of wages. No formula names it.
- Split or added up, the same parts count. `fixed_salary` is the CTC less the variable pay that is part of it (`SalaryBreakup::fixedPay()`). `gross_monthly` is before the variable pay is taken out.
- The charges and whatever else the formula of the rest does not name come off that component (`SalaryMonth`), as in HumIQ. `pf_charges` is not a name administrators can use either.
- The company's welfare fund works as in HumIQ: a twelfth of the year's share in the state, rounded up to a whole rupee so that nothing is left over the CTC (₹1 to ₹70 a month), comes off the component that takes the rest, or the only one there is; where the CTC is added up it is added. No formula names it: `lwf_employer` is not a name administrators can use. Its row says what is set aside (twelve months of it), its note what is paid and when.
- The variable pay can never be more than the CTC: HumIQ refuses such an offer.

## The administrator decides the split, never the code
2026-12-20 (owner's request, as in HumIQ): what counts as Basic or HRA, every component, what its percentage is taken from (`SalaryCalculation`: CTC, fixed CTC, gross, Basic, other components via `of`), formulas, amounts, limits and variable pay are data of the structure. `% of CTC` is the whole CTC with its variable pay, as HumIQ counts it. `SalaryStructureDefinition::presets()` are only starting points; never compute with a percentage written in code. Where a structure has `variable` components (amounts per year, `VariablePay`), their sum is the offer's `variable_salary`, set by OfferSalary whatever was typed; without one it is typed on the offer.

## A structure without a "rest of the CTC" component adds the CTC up
2026-12-20 (as HumIQ's components mode): `SalaryStructure::addsUp()` is read from the components, there is no column for it: true when nothing needs the CTC, neither a way of working out nor a name in a formula. Where something does, a component has to take the rest: the balance, or a formula from `ctc_monthly`, `ctc_annual` or `gross_monthly` less other components, as in HumIQ (`somethingTakesTheRest()`). HumIQ only warns when none does; RMS refuses it (`ONE_TAKES_THE_REST`). Then the offer's `offered_ctc` is set by `OfferSalary::settle()` from the amounts typed for the person (`salary_options.amounts`), and everything else that is part of the CTC; a typed CTC does not count. Nothing in such a structure may be taken from the CTC (`SalaryCalculation::needsTheCtc()`). `OfferSalary::settle()` calls `OfferCompensation::settle()` itself, after the structure has decided: do not call it before. A released offer keeps its pay until a revision changes something it follows from (`staysAsReleased()`).

## Formulas are HumIQ's
`Salary\FormulaEngine` is HumIQ's engine unchanged (tests mirrored in FormulaEngineTest): change both or neither. `SalaryFormula` is the one list of names, functions and examples, for the check at save, the calculation and the guide on the screen. A component's key is its name in formulas, so it never changes and never equals a name in `SalaryFormula::reserved()`. A formula can name every component but the variable pay, also a deduction or what the company pays. The names about the month (`paid_days`, `years_of_service`) have the value of a full first month on an offer. `company`, `grade` and `level` are HumIQ's codes, from what is chosen on the offer (`OfferSalary::PLACED`): they work the breakup out again while the offer is a draft, not after its release, because they are no terms.

## Statutory rates live in config/statutory_rules.php plus statutory_rule_changes, never in code
The shipped figures come from HumIQ's compliance pack and stay equal to it, also where another source says otherwise (Manipur: marked `open`, the note names the other figures); a client changes theirs in both systems. Meghalaya has no rates in either. Each rule carries `checked` (StatutoryRuleCheck: official text, other sources, not confirmed), optionally `check_note` and `outside` (who it is not due from); set them with every figure you change and move `checked_on`. Never call one legally verified. A change of law is a new row with its own date (`StatutoryRuleChanges`), never an edit of an old one. Professional tax and the labour welfare fund are by state, taken from the work location. A state that levies it without rates on record gives a warning, not zero. All of it is for India only (`ClientRegion::isIndia()`).

## The state is the one the job's city is in
2026-12-21 (owner: "statutory must be taken as per job location applied"; a job in Noida got Karnataka's rules): `IndianStates::ofLocation()` is the only way to the state of a location. A listed city decides, however it is written (`ProfileOptionLists::cityMeant()`), because the state beside it can be left over from an earlier address; an unlisted city, and one that shares its name with a town elsewhere (`SHARED_NAMES`), goes by the state written. Never read `$location->state` for a statutory item.

- What does not fit together (city and state, or a location called Noida with an address in Bengaluru) is said first in the warnings (`IndianStates::doubtAbout()`), never blocked. A name alone never decides the state: a "Delhi office" is often in Gurugram.
- The location form refuses a state the city is not in, and a new city does not keep the state of the old one.
- The breakup keeps the name of its location, so whoever makes the offer sees which place it goes by.

## Offer letters and salary structures are matched to a position with ForPositions
`applies_to` (employment type, department, designation, location): chosen by hand, else the active one whose every criterion fits (most criteria win, then the older one), else the default. Use `templateFor()` / `OfferSalary::structure()`; do not read `defaultTemplate()` for an offer.

## Income tax is an estimate, beside the deductions
`income_tax` (new regime, Income-tax Act 2025) is worked out on the yearly earnings without variable pay and kept as its own row group (`SalaryBreakup::TAX`), never in `deductions()` or `takeHome()`. The candidate's letter shows it only when the structure says so (`statutory.income_tax.in_letter`).

## What was settled for one person is set in HumIQ by hand
HumIQ is sent neither the breakup nor the statutory items (contract 1.3). The hand-over window (`HandOverToHumiqAction::settledForThisPerson()`) therefore tells the approver whether gratuity (HumIQ: a setting of the company), the statutory bonus (HumIQ: its salary structure) or the variable pay (HumIQ: the formula of the rest, `- variable_target_annual / 12`) is part of the CTC and whether the company's PF, or only its charges, is over it (HumIQ: its salary structure), which typed amounts and figures to enter there and which items of `SalaryBreakup::statutoryItems()` the offer does not give. `SalaryTerms::notGiven()` decides: true = in the pay, false = agreed without it, absent = does not arise (ESI above its limit, a state without the tax); gratuity and the statutory bonus are due by law, so a structure that merely does not name them says nothing about them.

## A structure is fixed pay or commission basis
Owner's request (2026-12-24). salary_structures.pay_basis (PayBasis: Fixed, Commission) is set by whoever manages structures and only names the pay: the letter's {pay_basis} and the "Pay" column. The components decide the amounts, so a commission structure works the pay out from inputs the recruiter types (e.g. business per month × commission percent = referral fees, less TDS as a Deduction). A starting point in SalaryStructureDefinition may give its own pay_basis; the TDS rate in the consultant ones is a starting value the administrator sets.
