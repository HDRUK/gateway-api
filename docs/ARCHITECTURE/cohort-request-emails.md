# Cohort request emails

`CohortRequestController::sendEmail()` picks the template from the request's status, or from the NHS SDE status when NHS SDE access has just been approved. It then fills in the same set of placeholders for every template.

## Expiry dates

| Placeholder | Value |
|---|---|
| `[[EXPIRE_DATE]]` | Cohort Discovery expiry: `CohortRequest::calculateTrueExpiry()` |
| `[[NHS_EXPIRY_DATE]]` | NHS SDE expiry: the stored `nhse_sde_request_expire_at` |

`[[EXPIRE_DATE]]` uses `calculateTrueExpiry()`, not the stored `request_expire_at`. That is the same date the access checks (`CohortRequest::grantsAccess()`) enforce: the earlier of the stored expiry and `updated_at` plus `cohort.cohort_access_expiry_time_in_days`.

`request_expire_at` is only written when `request_status` changes. Approving NHS SDE access for a user who is already approved for Cohort Discovery leaves it alone. Older approvals have it set to `null`, so the email showed a blank date (GAT-9953).

`app:cohort-user-expiry` also fills `[[EXPIRE_DATE]]`, from its own computed expiry.

## Placeholder names must match the code

The code replaces placeholders by plain string replacement (`App\Mail\Email`). A placeholder the code doesn't supply is left in the email as literal text. `cohort.request.nhs.approved` used to say `[[EXPIRY_DATE]]` while the code supplied `[[EXPIRE_DATE]]`, so recipients saw `Date of expiry: [[EXPIRY_DATE]]`.

`tests/Feature/CohortRequestTest.php` renders the NHS SDE approval email and asserts that no `[[...]]` placeholder is left unfilled.

## Changing a template

Templates are JSON files in `database/seeders/email-templates/`, loaded into the `email_templates` table by `EmailTemplateSeeder`. The seeder truncates the table and re-inserts every template. Editing a JSON file changes nothing in an existing environment until that seeder runs there.

To ship a template change, add a deployment step that runs `EmailTemplateSeeder` (see `database/deployment-steps/2026_12_17_100132_reseed_email_templates_gat_9953.php`). Deployment steps run once, on container start, after migrations (`docker/start.sh`), so ask DevOps to back up `email_templates` before the release deploys. While the table is empty, `EmailManager` drops any email it is asked to send; it doesn't retry.

Re-seeding also removes the extra copies of `cohort.request.admin.approve` and `cohort.request.admin.remove` that `CohortRequestEmailSeeder` inserts. `EmailManager` takes the first row with a matching identifier, without ordering, so with two copies it isn't guaranteed which one is sent.

Locally, the cached SQLite test database (`php artisan testing:build-template`) is keyed only on migrations. After editing a template, rebuild it with `--force`, or tests keep using the old template.
