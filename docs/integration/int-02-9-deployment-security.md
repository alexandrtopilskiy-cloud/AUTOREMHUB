# INT-02.9 — ARH / STO.ARH deployment and security runbook

Status: pre-production checklist; CI success is not production acceptance.

## Configuration

ARH server shared API .env:
- ARH_BOOTSTRAP_TOKEN: shared with STO only, generated from 32 random bytes (openssl rand -hex 32).
- STO_INTEGRATION_BASE_URL=https://sto.autoremhub.ru/api/integrations/v1
- ARH_STO_REVOCATION_WORKER=false
- Preserve existing APP_KEY.

STO server .env:
- ARH_BOOTSTRAP_TOKEN: same value as ARH.
- ARH_PAIRING_SECRET: independently generated random secret (openssl rand -hex 32).
- ARH_INTEGRATION_BASE_URL=https://autoremhub.ru/api/integrations/v1
- STO_ARH_REVOCATION_WORKER=0
- Preserve existing ENCRYPTION_SECRET.

Never commit or log secrets, Authorization headers, pairing codes or exchange response bodies. Use restricted server files. Do not rotate encryption keys or pairing secret without a separate migration/recovery plan. Endpoint configuration is administrator-trusted; use only verified peer HTTPS origins. Redirects are forbidden.

## Release gates

1. Confirm both draft PR heads pass CI; verify actual production auto-deploy settings before merge. Obtain release approval.
2. Back up both databases and verify recovery procedure; record current revisions. Keep both workers disabled and do not initiate pairing during rollout.
3. Deploy STO first, verify Prisma migrations and application health. Deploy ARH second, verify Laravel migrations and application health. Follow each repository DEPLOY.md. ARH config changes require config:cache; STO environment changes require container recreation.
4. Verify actual reverse proxy routes and HTTPS certificates; check unauthenticated integration calls return 401 (or 429 under limit), never HTML or redirects. Verify request body middleware accepts revocation POSTs.
5. On isolated staging/test organizations, exercise pairing, ping, tenant isolation, local revoke in both directions, duplicate delivery, wrong token, lost exchange response, retry after restart. Revocation is terminal; use separate test organizations for each direction.
6. Verify Laravel scheduler is actually running and STO instrumentation is active in server runtime. Enable ARH_STO_REVOCATION_WORKER=true and STO_ARH_REVOCATION_WORKER=1 only after peer compatibility and operational approval. Check outbox acknowledgements and permanent failures; never infer delivery from local revocation alone.

## Traffic and operations

ARH route throttles: ping and incoming revoke 60/min; local connect/revoke 5/min (plus applicable global limits).
STO process-local fixed windows: exchange 30/min, confirm 60/min, ping/revoke 120/min each, recovery 60/min. HTTP 429 includes Retry-After. These are aggregate per-operation budgets, reset on restart and not shared across replicas. They can deny legitimate requests under abusive traffic. Verify trusted proxy configuration and deploy an appropriate upstream per-source limit before production exposure; do not trust arbitrary forwarded headers. Tune using staging load tests.
Monitor outbox pending age, attempts, failed and delivered timestamps, and error codes without credentials. A permanent failure needs operator review; do not reactivate a revoked connection. No automatic operator replay UI is implemented.

## Rollback

Disable both workers first, refresh configuration/recreate containers as applicable, and suspend new pairing. Record pending and failed outbox rows. Roll back application revisions using each repository deployment procedure only after checking schema compatibility. Do not drop integration tables or restore stale connection state as a routine rollback: that can lose revocation intent or resurrect credentials. If database restoration is unavoidable, isolate integration traffic and reconcile revocations before reopening. Preserve keys and backups securely.

## Acceptance record (operator to complete)

- [ ] Both current CI heads green
- [ ] Actual deployment configuration and release approval verified
- [ ] Backups and migration results verified
- [ ] Proxy limits and TLS verified
- [ ] Staging bidirectional protocol tests passed
- [ ] Scheduler and worker runtime verified
- [ ] Outbox monitoring and rollback procedure verified
- [ ] Production enablement approved
