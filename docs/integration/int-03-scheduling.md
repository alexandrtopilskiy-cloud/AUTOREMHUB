# INT-03 — Production scheduling contract (design)

STO.ARH is authoritative for connected stations. ARH retains its existing scheduling flow for unconnected stations; a connected but unavailable station must not silently fall back.

## Lifecycle
ARH stage 1 (ManagerRouting): query availability and reserve selected intervals. Stages 2 and 3: retain the preliminary hold throughout station and customer approval, including return to stage 1. Only 3 → 4 (accepted by the customer) converts it to a confirmed appointment. Return 1 → 0 releases the hold. A changed time on 1 → 2, 2 → 3 or 3 → 1 replaces the old intervals with new ones (atomic rebooking on the same station); a change of appointed station releases the old station's hold and requires a new one. Do not silently release confirmed work in progress. Payment stages 9–10 are outside this scheduling increment.

## Identity and authorization
Use existing authenticated connection, derive company from token, never trust caller company ID. ARH checks tenant, request UUID, assigned station organization and manager permissions. Use request UUID, connection ID, revision and operation id for durable idempotency; reject stale revisions and mismatched replays. No local client names, phones or other order details in availability responses.

## Capacity
Reuse Workplace, Appointment, Company dayStart/dayEnd and utcOffset, Work/WorkGroup. Proposed capability mapping connects ARH work type to local work/group and eligible active posts. Missing mapping or duration requires explicit configuration, not arbitrary assignment. Norm hours are labor estimates, not automatically elapsed time; initial planning assumes one mechanic per operation, with explicit duration conversion. Sequence rules must be acyclic; initially sequential operations, no overlapping vehicle intervals. Individual calendars and exceptions override company defaults. Use UTC instants and half-open intervals [start,end); return local offset for display. Availability is advisory until atomic reservation succeeds.

## Concurrency and offline
Use existing lockSchedule shared 61123 then exclusive 61124 in every reservation mutation, consistent with offline lockReserve exclusive 61123. Check offline phase and platform block inside transaction. During offline or syncing phases, do not accept new cloud reservations when authoritative writes are unavailable. Existing STO.ARH manual conflict resolution on return from offline mode is the intended reconciliation mechanism (confirmed by project owner). Reuse it rather than build a parallel conflict UI. Verify actual conflict granularity, preserve ARH reservation identity and notify ARH of any changed or released intervals; do not silently discard a confirmed booking. Inspect desktop lease and replica/restore paths before enabling. New persisted scheduling metadata must be compatible with replica and restore, or explicitly prevent offline activation while incompatible reservations exist. Audit all local writers, including import, trash restore, reschedule and order creation. Use Appointment as shared occupancy; reservation metadata links multiple appointments. Local users must not silently move/cancel ARH holds. Atomic all-or-nothing creation/rebooking/confirmation; no remote HTTP inside DB locks.

## STO.ARH API (implemented through STO #101; mutations disabled until integration is ready)
POST /api/integrations/v1/schedule/availability (read-only multi-operation query, implemented in STO.ARH INT-03.4).
POST /api/integrations/v1/reservations — idempotent hold.
POST /api/integrations/v1/reservations/{id}/confirm — convert in place.
POST /api/integrations/v1/reservations/{id}/release — explicit release.
POST /api/integrations/v1/reservations/{id}/rebook — relocate a preliminary hold in place.
GET /api/integrations/v1/reservations/{id} or /api/integrations/v1/reservations?requestId={uuid} — reconciliation.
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


## INT-03.7a — ARH internal reservation transport and response contract

- STO.ARH #101 is merged (CI #429 and Windows #341 passed); internal client is the next increment. All current ARH/STO.ARH users are alpha development participants, with no separate tenant allowlists/pilot flows. STO has one environment-wide technical write switch, off until the integration and remaining integrity guards are ready.
- `StoIntegrationApiClient::reservationCommand(token, action, payload, reservationId?, currentRoute?)` sends the exact caller-provided persisted command (including command UUID and revision) to the fixed configured HTTPS STO peer with existing Bearer authentication, no redirects and no automatic HTTP retry. hold/rebook expect canonical initial envelope with selected route and availability; confirm/release require the current stored route for receipt validation, not sent on the wire. Reservation ID in path only; reject unsafe paths/tokens, unsupported actions, unexpected fields, noncanonical operation set/sequence/duration and oversized outgoing JSON before sending. Historical time windows remain valid for exact replay of a committed command; STO rechecks real-time eligibility for new writes.
- `reservationStatus(token, connectionId, requestId, reservationId?)` obtains current authoritative state by request UUID when the initial response is unknown, or by reservation ID with both expected identities checked. This is read-only and does not prove execution of a particular unknown command by itself.
- `StoReservationContract` validates v1 response, matching connection/request/reservation, exact command revision and target state, structurally valid sequential routes (one work-line UUID each, elapsed/reserved minutes, UTC instants, bounded horizon) and exact normalized proposed/last-known route for mutations. Reject changed or foreign receipts; only explicit known fields returned. Peer response decode bounded to 1 MiB; no raw response or PII retained.
- `StoReservationException` distinguishes conflict, rejected input, not_found, unauthorized, retryable (rate-limit or disabled), and ambiguous (timeout/transport, unexpected HTTP status, server failure, invalid success response). Safe known error codes/operation ID only, bounded Retry-After; no previous exception chain or remote contents. An HTTP error classified as conflict/rejected does **not** prove that an earlier attempt with an ambiguous result was never committed. Preserve durable intent and reconcile; never generate fresh command ID on timeout or use unconnected fallback for a connected station.
- Seven HTTP-fake regression tests: all operations and lookup paths, exact saved replay, sanitized response, malformed/foreign receipts, known failure classification, no transport auto-retry, invalid input before HTTP. No migration, caller endpoint, automatic stage changes, background worker, or production reservation write activated yet.
- Next: durable tenant/request/connection-scoped command intent/outbox and remote reservation reference, atomic local revision/stage gating plus reconciliation before UI triggers; do not wire raw client directly to a user action.


## INT-03.7b — durable ARH reservation intent and delivery/reconciliation

- Add `sto_request_reservations` (one binding per saved request, composite tenant/request UUID, station and connection FKs, last verified peer ID/state/revision/route) and `sto_reservation_outbox` (command UUID primary key, revision, source stage, action, exact prepared JSON body, current route for confirm/release, intent hash, attempt/lease/retry state and sanitized receipt). Restrict deletion of a request/connection with reservation history; do not silently orphan remote capacity. New tables empty; existing requests untouched. No credentials or customer data in persisted commands. DB unique binding/revision plus partial unique unresolved command index: only one pending or review command per request, including after process restart.
- Internal `StoReservationOutbox::enqueue` is for trusted authorized lifecycle callers only, not a user-facing endpoint. Under current request row lock, derive tenant, assigned active station and active peer; match saved source revision and allowed stage (hold/rebook 1, confirm 2 before transition, release 1/2), recheck canonical work line/catalog identity for placement, validate exact wire shape. Generate command UUID once, persist full intent before HTTP. Exact same revision/intent returns the same command; changed duplicate or unresolved prior command fails closed. Follow-up commands require a newer saved request revision and a HELD binding; no autonomous cancellation of confirmed work, no reassignment/reopening of released identity. Later lifecycle wiring must authorize user and reserve revisions in the same transaction, and fence legacy request edits/transition paths.
- `deliverDue` claims using short PostgreSQL transaction with FOR UPDATE SKIP LOCKED, 2-minute lease and unique lease token. HTTP occurs outside that transaction (up to command and status lookup). No concurrent active lease for the same command; expired lease reclaims same UUID, late completion cannot overwrite a newer lease. Revalidate request revision, stage, station, catalog and exact active connection before sending. If stale, do not send a mutation; a prior interrupted attempt may be reconciled read-only. Recheck request again under lock when storing verified remote state. If request changed mid-flight, retain confirmed remote effect and mark needs_review, never advance local stage.
- Outcomes: valid command receipt -> delivered; ambiguous transport/receipt or conflict -> authenticated status lookup by request UUID/known reservation ID; exact expected effect (same IDs, revision, state and route) resolves via status, not proof of execution of a particular UUID. Transient/disabled/rate-limited or ambiguous with missing initial binding or unchanged preceding remote state -> retry same durable command with bounded exponential delay, not a new UUID. Unknown/divergent/stale/unauthorized results -> retain intent/observed safe status for review, do not overwrite a known binding with an unverified state or silently fall back. No arbitrary TTL or deletion of unresolved commands.
- Global optional scheduler `ARH_STO_RESERVATION_WORKER=false` by default; `sto:deliver-reservations` processes at most 20 due commands/run. No per-tenant list. The service and command are available for the integration implementation, no automatic user/enqueue/transition wiring or worker activation. At-least-once delivery with remote idempotency, not guaranteed network success/exactly-once transport.
- Regression tests cover durable enqueue/replay, changed/forged input, unresolved command fence, lease exclusivity, expiry/reclaim, exact command retry, ambiguous receipt recovery, divergent state, stale request before/during HTTP, revocation and newer stage-2 confirmation; local lifecycle never advances. Next implement authorized request selection and stage gating plus a review/reconciliation UI; explicit repair/cleanup paths for outstanding bindings. Existing offline compatibility policy and technical feature switches remain until those paths are ready.


## INT-03.7c1 — lifecycle fence and corrected confirmation boundary

- Product owner clarification: HELD throughout stages 1–3, including 2 → 1 and direct 1 → 3. Confirm only for 3 → 4. Return 1 → 0 requires verified release; time changes replace the hold, and station reassignment requires releasing the previous station's hold. This supersedes the confirmation/source-stage assumptions in the earlier design and INT-03.7b.
- Under the existing request row lock, common `RepairRequestService::mutate` rejects unresolved reservation commands before running the mutation. A delivered terminal effect on the current revision cannot be consumed by an unrelated patch. The central stage move checks existing bindings: 1 → 2 and 1/2 → 3 require a verified HELD placement, 3 → 4 requires a verified CONFIRMED command for the exact revision, 1 → 0 requires a verified RELEASED command, 2 → 1 preserves HELD. Customer slot changes on 3 → 1 require a matching replacement hold; confirmed bookings cannot silently return to pre-booking stages. Existing requests without bindings are unaffected; no connected-station write flow is switched on by this change.
- Outbox permitted source stages: hold/release 1; rebook 1–3; confirm 3. Enqueue and delivery recheck the same boundary. A follow-up still needs a newer request revision. Each placement records a local work snapshot hash (saved work line UUID, catalog identity, quantity and norm hours); remote contract and current catalog checks still apply. The selected UTC route start must agree with the saved effective station slot, and stage gates refuse a stale work snapshot or time; confirmation preparation and delivery recheck those fields. No credentials in the hash or commands. Existing commands created before the hash are not silently trusted. Stage-3 command history is retained; attempted downgrade of the constraint with stage-3 data fails rather than removing history.
- Rebooking replaces held intervals atomically on the same STO; no implicit release on changed estimates. This increment does not yet orchestrate command creation from user actions, switching to a different STO, starting a fresh hold after release, or applying the selected time and transitioning automatically after a receipt. Reassignment with a live binding is fenced rather than orphaning capacity until multi-station release/rebind and new-cycle semantics are implemented. The global worker and STO write switch remain off. Next: authorized selection and transactional transition intent, including station reassignment/reopening, and UI for pending/review. No alpha tenant cohort or pilot allowlist.
