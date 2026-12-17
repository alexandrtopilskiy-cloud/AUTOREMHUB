# INT-03 — Production scheduling contract (design)

STO.ARH is authoritative for connected stations. ARH retains its existing scheduling flow for unconnected stations; a connected but unavailable station must not silently fall back.

## Lifecycle
ARH stage 1 (ManagerRouting): query availability and reserve selected intervals. Stage 2: hold until approval. Entry to stage 3 (CustomerApproval): convert hold to confirmed appointment, without releasing capacity. Cancellation, reassignment and backward transitions require explicit reconciliation; do not silently release confirmed work in progress. Payment stages 9–10 are outside this scheduling increment.

## Identity and authorization
Use existing authenticated connection, derive company from token, never trust caller company ID. ARH checks tenant, request UUID, assigned station organization and manager permissions. Use request UUID, connection ID, revision and operation id for durable idempotency; reject stale revisions and mismatched replays. No local client names, phones or other order details in availability responses.

## Capacity
Reuse Workplace, Appointment, Company dayStart/dayEnd and utcOffset, Work/WorkGroup. Proposed capability mapping connects ARH work type to local work/group and eligible active posts. Missing mapping or duration requires explicit configuration, not arbitrary assignment. Norm hours are labor estimates, not automatically elapsed time; initial planning assumes one mechanic per operation, with explicit duration conversion. Sequence rules must be acyclic; initially sequential operations, no overlapping vehicle intervals. Individual calendars and exceptions override company defaults. Use UTC instants and half-open intervals [start,end); return local offset for display. Availability is advisory until atomic reservation succeeds.

## Concurrency and offline
Use existing lockSchedule shared 61123 then exclusive 61124 in every reservation mutation, consistent with offline lockReserve exclusive 61123. Check offline phase and platform block inside transaction. During offline or syncing phases, do not accept new cloud reservations when authoritative writes are unavailable. Existing STO.ARH manual conflict resolution on return from offline mode is the intended reconciliation mechanism (confirmed by project owner). Reuse it rather than build a parallel conflict UI. Verify actual conflict granularity, preserve ARH reservation identity and notify ARH of any changed or released intervals; do not silently discard a confirmed booking. Inspect desktop lease and replica/restore paths before enabling. New persisted scheduling metadata must be compatible with replica and restore, or explicitly prevent offline activation while incompatible reservations exist. Audit all local writers, including import, trash restore, reschedule and order creation. Use Appointment as shared occupancy; reservation metadata links multiple appointments. Local users must not silently move/cancel ARH holds. Atomic all-or-nothing creation/rebooking/confirmation; no remote HTTP inside DB locks.

## Proposed API (not yet implemented)
GET /api/integrations/v1/schedule/availability (bounded horizon, work requirements, no customer PII; method/payload to finalize).
POST /api/integrations/v1/reservations — idempotent hold.
POST /api/integrations/v1/reservations/{id}/confirm — convert in place.
POST /api/integrations/v1/reservations/{id}/release — explicit release.
GET /api/integrations/v1/reservations/{id} — reconciliation.
Use durable ARH intent/outbox and reconciliation for ambiguous responses; no distributed transaction assumption. Conflict returns 409; no silent fallback. Holds have no arbitrary TTL per agreed approval policy; stale holds surfaced for review.

## Delivery gates
1. Capability mapping and calendars, UI and tenant checks.
2. Pure interval and sequence calculation, tests.
3. Read-only availability endpoint.
4. Atomic reservations, local writer guards, offline compatibility, concurrency tests.
5. ARH stage integration, UI, reconciliation and rollout.
No production feature activation before both sides and offline compatibility are verified.


## Group-level configuration (INT-03.3a)

Authenticated read-only `GET /api/integrations/v1/catalog/work-groups` lists distinct exact `(groupCode, groupName)` pairs of active, non-archived work types for the connection tenant, max 500, no silent truncation. Group code alone is not unique (e.g. legacy LG). Existing paginated `/catalog/work-types` accepts optional paired `groupCode`, `groupName` filters for individual exceptions, preserving its unfiltered contract. STO.ARH loads groups automatically, suggests exact unambiguous normalized-name matches with existing local groups, and persists selected mappings after explicit bulk save. Saved individual work-type mappings override group mappings. Deploy this catalog endpoint before the STO configuration UI; no booking or production activation from this increment.
