---
paths:
  - 'app/Filament/**'
---

# App Filament

## Pick applications with ApplicationPicker, never a code-only Select
Any form field choosing a CandidateApplication must use App\Filament\Resources\CandidateApplications\Schemas\ApplicationPicker::make() (chain ->required() etc.). Application codes alone aren't recognisable: its options read "name · mobile · APP code · REQ code · stage", search matches candidate name/mobile/code, and options + a validation rule are hierarchy-scoped via CandidateApplicationResource::getEloquentQuery(). Pass modifyOptionsQueryUsing to narrow only the listed options (e.g. InterviewForm lists Active applications) — the rule stays scope-only so editing older records still saves. Server-side lookups in actions should use ApplicationPicker::selectableApplications()->findOrFail().

## Filament closures are injected by parameter NAME — use $query, $data, $record
Filament resolves closure arguments by name. In Tab::modifyQueryUsing(), Filter::query(), TernaryFilter::queries() etc. the builder parameter must be named `$query` (and filter state `$data`). `fn (Builder $q) => ...` silently receives a fresh container-built Builder with no model and fails later with "newQueryWithoutRelationships() on null" inside the table view. Also: Table::defaultSort() does not take a query closure — use a column's ->sortable(query: fn (Builder $query, string $direction) => ...) and defaultSort('that_column').

## Never name a ->state() closure parameter $state
In Filament v5 a `->state(fn ($state) => ...)` (or `fn (array $state)`) closure recurses forever: resolving `$state` calls getState(), which re-evaluates the same closure. The request hangs until PHP dies (seen as a page that never loads, a 75k-frame trace in the server log). In ->state() use `$record` or other utilities; to reformat an existing value use ->formatStateUsing(fn ($state) => ...).

## Filament native tenancy: uploads, uniqueness, Users/Roles scoping
SaaS-1: the panel is ->tenant(Tenant::class, slug) under /admin/{slug}; SetTenantContextFromPanel (persistent) makes the selection the TenantContext, but models/policies enforce the tenant on their own. FileUpload ->directory() must be fn () => TenantStorage::path('area') (arch test). Uniqueness of tenant fields uses ->scopedUnique() (Laravel unique/exists rules bypass scopes); users.email is never validated ->unique() in a form (SaaS-2, S1-01: it would reveal platform identities) — CredentialService handles a taken address silently; people join through InviteMemberAction: an emailed invitation, or a first password the administrator sets (2026-12-19, owner's decision) — both through TenantInvitationService, never a direct create. UserResource and RoleResource set $isScopedToTenant = false and scope explicitly (memberships / Role::forCurrentTenant()) — Filament's scope on Role would corrupt spatie's shared permission cache.

## Every list opens with the newest on top
Owner's requirement (2026-12-21). AppServiceProvider::configureTables() sets `defaultSort(null, 'desc')`: the table's own key, the record added last first. A new list needs no defaultSort. Give it one only for things that happened at a moment (created_at, payment_date, activity_datetime), and then `'desc'`; never a name, a planned date (interview, joining, follow-up) or a column that can be empty, which put a new record in the middle or at the end. A relationship with its own orderBy keeps that order in a relation manager: `->modifyQueryUsing(fn (Builder $query): Builder => $query->reorder())`. Kept on purpose: hiring stages and incentive slabs (steps), leaderboards (rank), calendars and the interview workspace (time of day), dropdowns (by name). NewestFirstListsTest checks every list of the staff panel.
