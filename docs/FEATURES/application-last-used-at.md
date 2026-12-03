# Integration last used (`applications.last_used_at`)

`applications.last_used_at` records the latest authenticated API call made by an integration (an application calling with `x-application-id` and `x-client-id`). It is null until the integration is first used. It's not shown in the Gateway UI yet.

## How it's set

`JwtMiddleware` (`jwt.verify`) is the only place an integration's credentials are checked, so it records the call there, through `Application::recordUsage()`, straight after the credentials pass:

-   Calls with unknown or invalid credentials aren't recorded, since anyone can send an `x-application-id`.
-   Authenticated calls that are then refused for lack of permissions (`check.access`) are recorded. They still show the integration is in use.
-   Routes without `jwt.verify` don't authenticate integrations, so calls to them aren't recorded.

## Resolution

To avoid a write on every request from busy integrations, `last_used_at` is only rewritten once it is older than `Application::LAST_USED_RESOLUTION_MINUTES` (5). The age check is part of the `UPDATE`'s `WHERE`, so most calls don't read anything first and their update matches no rows. Read it as "used within 5 minutes of this time".

The update uses the query builder (`toBase()`), so it doesn't change `updated_at`, which still means the integration's configuration changed, and it doesn't fire model events or audit logging.

## Data protection

Only a timestamp per integration is stored, with no request details, IPs or user data.

Tests: `tests/Feature/ApplicationLastUsedTest.php`.
