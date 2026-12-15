# ARH ↔ STO.ARH integration — agreed requirements v1

## Ownership
ARH owns repair lifecycle, approved commercial lines and UK–STO settlement. STO.ARH owns resource availability, local mechanic assignments and actual time. No direct cross-database access. Unconnected stations retain the existing ARH flow.

## Lifecycle
1: UK selects a complete route; reserve all segments atomically.
2: retain reservation during approval, without automatic expiry.
3: confirm booking; release on refusal or station replacement.
4: expected parts delivery and actual receipt; distinguish ownership, partial receipts and discrepancies.
5: create exactly one linked work order, display local number/ARH number, UK is client. Commercial fields are externally managed.
6: close order, account for actual consumption only; do not duplicate stock movements.
7–8: synchronize documents and settlement.
9: register payment only after ARH confirms payment to STO, not on entry to stage 9.
10: reconcile confirmed payment and complete synchronization.
Reverse transitions require explicit compensating operations, never silent deletion.

## Scheduling
Map exact work code before group fallback. Configurable technological dependencies; reject cycles and unmapped work. One vehicle cannot occupy multiple posts simultaneously. Use existing STO schedule lock and check all segments in one transaction. Revalidate availability at reservation. Preserve previous booking on failed replacement. No automatic reserve expiration; alert on aging reservations.

## Parts
Included in current implementation scope. Expected delivery is not actual receipt. Separate UK-owned supplied parts, STO-owned stock and customer-owned parts. Preserve external line identity and ownership. Partial receipt, discrepancy, consumption and return require explicit quantities and idempotent movements. Exact accounting mapping requires validation against both stock services before posting.

## Transport
Versioned /api/integrations/v1, server credentials scoped to linked organizations, transactional outbox/inbox, immutable revision snapshots, operation IDs and idempotency. No customer PII in availability responses. Reconcile uncertain outcomes before retry. No secrets in repository.

## Implementation order
INT-02 connection and authorization; INT-03 scheduling; INT-04 ARH routing UI; INT-05 orders and local production; INT-06 payments and parts; INT-07 integration tests and deployment.
All changes on feature/arh-sto-integration; no production deployment or main merge without review.
