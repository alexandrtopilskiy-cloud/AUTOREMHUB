# INT-02.8 — Revocation synchronization (v1)

Both systems MUST implement the same contract before enabling delivery.

POST /api/integration/v1/connections/{connectionId}/revoke (logical path; bind to each existing integration route prefix).
Authorization: Bearer <existing directional token>.
No caller-supplied tenant, company or timestamp is trusted.
Authenticate by exact connection ID and incoming token hash, including inactive/revoked rows. This authentication is exclusive to revocation and must never authorize business APIs. Reject invalid credentials without revealing connection existence.
On success atomically set active=false and preserve the first local revoked timestamp. In STO invalidate outstanding pairing codes for the associated company in the same transaction. Return HTTP 200 with connectionId and state=revoked only after commit. Repeated delivery returns the same state. Receiving a revoke must not enqueue a reciprocal revoke.
Local revoke commits before network I/O. Persist delivery intent atomically with local revocation; retry transient failures with bounded exponential backoff and jitter, and expose permanent failures for operator review. Mark delivered only after validating the peer acknowledgement and matching connection ID. Never log tokens.
Keep revocation terminal for the connection ID. Do not reactivate via confirm, pairing replay or delayed messages. Ordinary API authentication remains fail-closed.
Pending pairing recovery: ARH may POST /api/integrations/v1/connections/{connectionId}/recover-revoke to STO using the original ARH-generated pending incoming token as bearer proof. STO compares it against its stored outgoing credential and only revokes the matching connection. No business authorization is granted. Missing remote records are retried within the bounded retry policy; no acknowledgement is assumed. Workers remain disabled by default (ARH_STO_REVOCATION_WORKER=true in ARH; STO_ARH_REVOCATION_WORKER=1 in STO). Enable only after both deployments, migration and endpoint verification.
Tests: both directions, duplicate delivery, wrong token, wrong connection, revoked token rejected by business API, timeout after peer commit, retry after restart, concurrent confirm/revoke, pairing race, tenant isolation.
