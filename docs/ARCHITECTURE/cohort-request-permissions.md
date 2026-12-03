# Cohort request permissions

A user's Cohort Discovery access is stored as rows in `cohort_request_has_permissions`, keyed by their `cohort_requests` record. The API exposes them on the user as `cohort_discovery_roles`.

| Permission | Granted by | Removed by |
|---|---|---|
| `cohort` / `GENERAL_ACCESS` | `PUT /api/v1/cohort_requests/{id}` with `request_status = APPROVED` | Any status change to `PENDING`, `REJECTED`, `SUSPENDED` or `BANNED`; deleting the request |
| `cohort` / `BANNED` | `PUT /api/v1/cohort_requests/{id}` with `request_status = BANNED` | Any other status update; deleting the request |
| `SYSTEM_ADMIN` | `POST /api/v1/cohort_requests/{id}/admin` | `DELETE /api/v1/cohort_requests/{id}/admin`; status `PENDING`, `REJECTED`, `SUSPENDED` or `BANNED`; deleting the request |

## Re-saving an approved request

The admin panel sends the full request status every time an admin saves a user's cohort request, for example to approve NHS SDE access or change workgroups. So `request_status = APPROVED` arrives even when the status hasn't changed.

The `APPROVED` branch resets `GENERAL_ACCESS` / `BANNED` but leaves `SYSTEM_ADMIN` alone. Before this fix it deleted every permission row, so saving an approved Cohort Discovery admin silently downgraded them to a standard user. Admin rights are granted and revoked only through the `/admin` endpoints, or revoked by moving the request out of an approved state.

`app:cohort-user-expiry` removes only `GENERAL_ACCESS` when a request expires, so an expired admin keeps `SYSTEM_ADMIN` (it grants nothing while the request is `EXPIRED`) and is an admin again once re-approved. The same applies to `RENEWING` → `APPROVED`.

## Recovering affected users

Users downgraded by the old behaviour do not get their admin rights back automatically. Re-grant them with `POST /api/v1/cohort_requests/{id}/admin` (the "make admin" action in the admin panel).
