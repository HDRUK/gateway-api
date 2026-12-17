# Alias Reply Scanner (ARS)

Links email replies back to enquiry threads (general, feasibility and DAR dialogue) so that conversations can happen over plain email.

## Moving parts

| Piece | Role |
|---|---|
| `App\Services\AliasReplyScannerService` | IMAP read, filtering, alias extraction, storing replies, relaying them |
| `App\Jobs\AliasReplyScannerJob` | Scheduled entry point (`routes/api.scheduler.php` → `/alias_reply_scanner`) |
| `App\Console\Commands\AliasReplyScanner` | Same flow, as `php artisan app:alias-reply-scanner` |
| `App\Http\Traits\EnquiriesTrait::sendEmail` | Sends the *first* email of a thread |
| `App\Services\EmailManager` → `SendEmailJob` → `App\Mail\Email` | Templated outbound mail |

## Flow

1. A thread is created with a `unique_key`. Every email for that thread goes out:
   - **From** one fixed address: `ARS_FROM_ADDRESS`, falling back to `MAIL_FROM_ADDRESS`.
   - **Reply-To** `<ARS_IMAP_USERNAME local part>+<unique_key>@<domain>`.
   - With `X-Auto-Response-Suppress: All`, so Exchange/Outlook do not send out-of-office or other automatic replies.
2. A recipient replies; the reply lands in the ARS IMAP inbox addressed to the `+<unique_key>` address.
3. The scanner reads the inbox, drops automated mail (see below), extracts the key from the `To` address (`getAlias`), finds the thread, stores the reply as an `EnquiryMessage`, and **relays** it to everyone on the thread (custodian team users, team notification emails and the enquirer), except the sender.
4. Processed messages are deleted from the inbox.

## Why a fixed From address

Previously the From address *was* the `+<unique_key>` alias, so every thread came from a different sender. Recipient organisations could not safe-sender the Gateway: Outlook's Safe Senders match on From, so each thread needed its own entry. That pushed teams away from shared mailboxes and towards auto-forwarding to one person (raised by SAIL). The alias now lives in Reply-To, which mail clients use when replying, so the scanner still receives replies.

## Automated-mail filtering

The scanner relays everything it accepts, so machine-generated mail must be dropped, or a team alias pointing at a helpdesk loops with the scanner (ack → relay → ack …). A message is treated as automated and ignored if it has:

- `Auto-Submitted` set to anything other than `no`
- `X-Autoreply` or `X-Autorespond`
- `Precedence: bulk`, `junk` or `auto_reply`
- an out-of-office style subject (`out of office`, `automatic reply`, `auto-reply`, …)

`X-Auto-Response-Suppress` on an *inbound* message is deliberately **not** treated as automated: Outlook/Exchange add it to ordinary user-sent mail.

## Configuration

| Env | Purpose |
|---|---|
| `ARS_IMAP_*` | IMAP connection for the reply inbox; `ARS_IMAP_USERNAME` also forms the Reply-To alias |
| `ARS_FROM_ADDRESS` | Stable sender for thread emails. Optional; defaults to `MAIL_FROM_ADDRESS` |

The From domain must be covered by the sending service's SPF/DKIM. Replies sent to the From address (by a client that ignores Reply-To) are **not** scanned.

## Known limitations

- Relayed emails carry no `In-Reply-To`/`References` headers and use a fresh template subject, so helpdesk systems may open a new ticket per relayed reply instead of threading them.
- Messages filtered as automated are not deleted from the inbox and are re-read on each run.
- `getAlias` assumes a single address in `To`.

## Tests

- `tests/Unit/AliasReplyScannerTest.php`: alias extraction, thread lookup, storage
- `tests/Unit/AliasReplyScannerAddressingTest.php`: fixed From and alias Reply-To for both send paths
- `tests/Unit/AliasReplyScannerFilteringTest.php`: automated-mail filtering
- `tests/Unit/EmailManagerTest.php`: Reply-To and auto-response header plumbing
