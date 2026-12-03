# Collaborative onboarding: server-owned fields

A share link (`POST /v2/teams/{teamId}/datasets/share-tokens`) creates a draft dataset that an anonymous collaborator fills in through `PUT /v2/collab/{token}`. The collaborator never sees some fields, so the API sets them instead of trusting the submission. Without them, the team can't make the draft active, however much of the visible form is filled in.

Both endpoints build these fields with `App\Http\Traits\CollabMetadataSeed`:

| Field                                  | Value                                                         | When                                           |
| -------------------------------------- | ------------------------------------------------------------- | ---------------------------------------------- |
| `version`, `revisions`                 | `1.0.0`, with a revision pointing at the dataset page         | Link creation and every save                   |
| `issued`                               | First save time, then kept                                    | Link creation, then kept on every save         |
| `modified`                             | Now                                                           | Link creation and every save                   |
| `summary.dataCustodian.identifier`     | Team `pid`                                                    | Link creation and every save                   |
| `summary.dataCustodian.name`           | Team name                                                     | Link creation and every save                   |
| `summary.dataCustodian.contactPoint`   | Team `contact_point`, or the link creator's email if it's empty | Link creation and every save                 |

On save, a field is only set when the submitted schema has that path (see `JsonSchema::hasPath`).

## Custodian contact point

`summary.dataCustodian.contactPoint` is required by the schema but hidden on the onboarding form, so if it were left empty the team's form would flag "Summary" as invalid with nothing visible to fix. This used to happen for any team without a `contact_point`.

The team's own contact point is used first, so a shared inbox set on the team still wins. If the team has none, the email of the user who created the share link (`dataset_share_tokens.created_by`) is used. The person who created the link owns the draft. Because this is set on every save, existing drafts pick it up the next time the collaborator saves.

The value becomes part of the published metadata once the dataset is made active, so the creator's email will be publicly visible when the team has no contact point of its own. This matches the standard create flow, where the web defaults the custodian contact point to the signed-in user's email.

Tests: `tests/Feature/V2/DatasetShareTokenTest.php` and `tests/Feature/V2/DatasetCollabTest.php` (`*_contact_point` tests).
