# NHS SDE expiry emails

`app:cohort-user-expiry` runs nightly and checks two kinds of access on each cohort request: Cohort Discovery (`request_expire_at`) and NHS Research SDE (`nhse_sde_request_expire_at`). Each sends its own emails.

| Access | Warning (days before expiry, `cohort.cohort_access_expiry_warning_times_in_days`) | On expiry |
|---|---|---|
| Cohort Discovery | `cohort.discovery.access.will.expire` | `cohort.discovery.access.expired` |
| NHS Research SDE | `cohort.discovery.access.will.expire` (generic, see below) | `cohort.request.nhs.expired` |

Both kinds of access expiring on the same night send both expired emails. `[[EXPIRE_DATE]]` is the expiry date of the access the email is about.

## Still open (GAT-9479)

The NHS SDE warning still uses the generic Cohort Discovery wording. It needs product decisions before it changes:

- Users can't renew NHS SDE access before it expires: a new request is only accepted once the status is empty, `REJECTED` or `EXPIRED`. The proposed wording invites them to renew.
- Whether NHS SDE warnings follow the shared warning days (default 14, 7 and 1) or a schedule of their own.

## Shipping template changes

New or changed templates reach an environment through a deployment step that runs `EmailTemplateSeeder`, which truncates and re-inserts `email_templates`. DevOps back up the table before the release deploys. Locally, rebuild the test database with `php artisan testing:build-template --force` after adding a template; its cache is keyed only on migrations.
