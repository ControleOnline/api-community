# SSO 4/5: tenant users in the central login (api-community#1064)

A user created in a tenant is born in the central login (`auth.controleonline.com`, api-auth). Changes and
deletions follow it, and a reconciliation reports and fixes what was missed. Central model and endpoints:
api-auth `docs/technical/sso-model-and-token.md`.

## Flow
| Tenant write | Queued (`App\Message\CentralIdentitySyncMessage`, transport `async`) | Central call |
| --- | --- | --- |
| `users` created, or `username`/`people` changed | `upsert` | `POST /sso/sync`; unknown (404) and active → `POST /sso/register` |
| `users` deleted | `revoke` | `POST /sso/sync status=revoked` |
| `people.enable` changed | `upsert` of every user of that person | disabled = `revoked`, enabled = restores the previous link status |
| `people_link` created/changed/deleted | `upsert` of the users of that person | roles + operable companies |

- `App\EventListener\CentralIdentitySyncListener` collects the changes and dispatches after the flush. The
  tenant write never waits for, nor fails because of, the central login (a queue error is only logged).
- `App\MessageHandler\CentralIdentitySyncHandler` only does HTTP. Central login down (network/5xx/429) =
  retried by messenger. Refused (401/403/422) = logged, not retried; the reconciliation reports it.
- Idempotent on both sides: a retried message changes nothing.
- A new real e-mail is **invited** by the central login (the mailbox owner sets the password). A tenant
  password is never sent. A user without an e-mail gets a technical e-mail on the auth side.
- The tenant never changes the e-mail of a central identity (ownership not proven). An e-mail changed in the
  tenant shows up as `email_mismatch` (pending review); the person adds the address in `POST /sso/emails`.
- Name: the central model has no name; it stays in the tenant.
- Audit: every central change is recorded in `sso_audit` with actor `tenant:<host>:user:<id>` (or `system`
  / `reconcile`), action, identity and tenant.

## Configuration (server `.env.local`, never in git)
- `SSO_TENANT_KEYS`: JSON `{"<tenant app host>": "<key>"}` or
  `{"<host>": {"key": "<key>", "aliases": ["<other app host of the same database>"]}}`. Same key the
  api-auth server holds for that host in `SSO_SERVICE_KEYS` (≥ 32 bytes). A tenant without a key does not sync.
- `SSO_AUTH_URL`: default `https://auth.controleonline.com` (staging `https://s-auth.controleonline.com`).
- A messenger worker must consume the `async` transport (same as the other `ControleOnline\Message\*`).

## Reconciliation
```
php bin/console sso:users:reconcile --domain=<app host>          # report only, never writes
php bin/console sso:users:reconcile --domain=<app host> --apply  # fix, then report again (exit 1 if divergences remain)
```
- Periodic: register `sso:users:reconcile` (report only) in the cron jobs screen with tenant scope; the cron
  runner passes `--domain` once per tenant database.
- `divergences` (fixed by `--apply`): `missing` (legacy user created straight in the tenant → register),
  `orphan` (link of a deleted user → revoke), `status_mismatch`, `people_mismatch`.
- `pending_review` (a person decides): `review` links, `email_mismatch`, `identity_disabled`.
- `--apply` registers missing users, so their real e-mails get the central invite: run it per tenant in
  the window agreed for the migration (SSO 2/5).
