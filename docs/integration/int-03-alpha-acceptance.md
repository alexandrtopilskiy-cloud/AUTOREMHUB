# Paired ARH ↔ STO.ARH alpha acceptance

This is an execution checklist, not evidence that checks already passed. Use matching merged revisions on both systems. Alpha means all participants with existing ARH/STO.ARH accounts belong to development; use their ordinary workflow and roles. No separate alpha role or alternate application scenario. Use controlled, identifiable repair requests and record evidence without client data or credentials. Do not write to real unrelated reservations.

## Before activating reservation writes

- Record ARH and STO.ARH main SHA, full CI results and deployment identifiers, backup/restore point and migration status. Review the existing deployment and connection checks (`deploy/check-sto-integration.sh` on ARH and `deploy/check-arh-integration.sh` on STO.ARH). Verify actual scheduler/worker execution, TLS and connection identity; neither script proves business integration.
- Confirm tenant, connected station and original pairing, verify other tenants cannot view or mutate the request, and verify genuinely unconnected station still uses legacy ARH.
- Configure approved `ARH_STO_TECH_RULES_JSON` rules for the tenant, current catalog and STO post eligibility/mapping, calendars and schedule capacity. For the first hold ARH derives minutes from saved norm-hours × quantity × 60 (ceil fractional minutes); STO rounds each operation up to 15 minutes. Without configured rules, saved row order is sequential. Check technology order is server-derived. Record any missing real mappings as blockers, not passing defaults.
- Keep writes off until the paired deployment and readiness checklist are verified. Enable only under operator-approved change control with the existing `STO_ARH_RESERVATION_WRITES=1`, `ARH_STO_RESERVATION_FLOW=true` and `ARH_STO_RESERVATION_WORKER=true` flags after confirming the deployed release reads them; no flags changed by this PR. No reset of outstanding journals; reconcile outstanding holds before switching writes off; stopping further writes is not proof that existing reservations are released.

## End-to-end checks

| Scenario | Expected evidence |
| --- | --- |
| Stage 1 UK sends the request to STO | Existing desired visit and works; no duplicate plan. Exact preferred time is selected automatically, otherwise UK chooses an alternative. Eligible posts, exact HELD receipt and blocked capacity; ARH remains stage 1 until verified hold, then normal transition to stage 2. |
| Stage 1→2→3 ordinary approval | Same HELD reservation until final acceptance, no release on reversal 2→1 or 3→2 or 3→1 by itself. |
| Time correction in 1, 2 and 3 | Old slot remains authoritative until verified atomic rebook; new route HELD, old capacity released after success; failed/conflicting move preserves old hold. |
| Competing requests | No double booking; loser sees a conflict or no availability without premature stage advance. |
| Return 1→0 | Only exact release permits draft; no residual capacity, old history retained. |
| Station change in 1 | Original reserve releases before assignment changes; new connected station needs fresh hold; unconnected destination retains ordinary mechanism. |
| Final approval 3→4 | Exactly one CONFIRMED booking; ordinary ARH transition and history committed only after verified receipt. |
| Peer timeout or lost response | GET reconciliation; no automatic browser replay; exact effect can be locally acknowledged only through protected operator workflow. Mismatch remains needs_review; verify no blind retry or force reset. |
| Access controls | УК, assigned СТО and customer perform only their authorized stage actions; foreign tenant/station denied; no tokens or internal payloads in browser output. |
| Unconnected SТО | Existing ARH workflow unchanged; no mandatory peer calls. |
| Local production/accounting, parts, payment | Verify separately against agreed scope: mechanics/time entry local to STO, payment confirmation 9–10, no invented synchronization of stock or closed-order corrections. Record unimplemented items; do not mark as passed on reservation evidence. |

## Results and stopping criteria

For each scenario capture anonymized request identifier, both deployment SHAs, original and final stage/revision, reservation state, schedule evidence, actor role and result (pass/fail/blocked). Record defect, CI/job links and reproduction when applicable. Stop on cross-tenant exposure, double booking, unexpected stage advancement, lost capacity, inconsistent financial/production records or unresolved critical error. Investigate both journals; use the existing exact-status diagnostic and only explicitly authorized recovery. No database edits to bypass needs_review. Acceptance requires every agreed in-scope scenario to pass, unresolved limitations explicitly accepted and a separate decision to release. CI success alone is not alpha acceptance.
