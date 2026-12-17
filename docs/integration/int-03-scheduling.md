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
POST /api/integrations/v1/schedule/availability (read-only multi-operation query, implemented in STO.ARH INT-03.4).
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


## INT-03.5a — ARH server-side availability preview

Companion STO.ARH #96. New authenticated `POST /api/requests/{uuid}/sto-availability`, limited to active УК users with requests.manage and their saved stage-1 request. No UI, state transition, holds, or scheduling fallback activation yet.

```json
{
  "revision": 3,
  "from": "2027-01-15T06:00:00.000Z",
  "to": "2027-01-16T18:00:00.000Z",
  "limit": 10,
  "operations": [
    {"operationId": "request-work-uuid", "durationMinutes": 45, "dependsOn": []}
  ]
}
```

- Request UUID, revision, assigned active station organization, tenant and connection are resolved server-side. Only a station with no connection row returns `state:unconnected`, without HTTP; pending, revoked, cancelling, blocked or unreachable connections fail explicitly. The response is a preview, not authorization for a legacy booking; the later booking path must validate connectivity again.
- Exactly every saved request work line (UUID) requires explicit integer elapsed minutes for the whole line, including quantity. No automatic norm-hour conversion. The browser may not choose work type, group, station, tenant, connection or credentials. Active/non-archived ARH catalog rows provide exact work type ID and group pair. Dependencies must identify saved lines and be acyclic; input line order follows persisted order. Automatic technological-rule configuration/duration UI remains a subsequent increment.
- Body and peer response bounds, same fixed HTTPS base URL/auth and no redirects. Validate version, matching connection, UTC horizon, advisory status, increasing complete routes, per-operation uniqueness/duration/rounded grid, dependency ordering, non-overlap; return only known fields. Remote authorization/transport failure is not the manager's authentication failure. Known station/configuration errors retain explicit safe status; other failures do not expose remote contents.
- Rebuild authorization, station, connection, revision and canonical work snapshot after HTTP; discard stale preview. No locks across remote HTTP. No database or lifecycle mutations. Real paired-site acceptance and reservation revalidation remain required.
- Rollout: deploy STO.ARH #96 before ARH preview. Next: atomic reservation, local writer/replica compatibility and stage-1 UI; no activation until both implementations verified.
