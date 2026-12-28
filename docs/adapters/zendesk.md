---
description: "Sync Zendesk tickets through the Incremental Tickets API. Each ticket's sync event includes the requester's user data when available."
---

# Zendesk adapter

Wraps the [zendesk/zendesk_api_client_php](https://github.com/zendesk/zendesk_api_client_php) SDK. Focused on tickets, users, and comments.

Part of the [`pocketarc/laravel-integrations-adapters`](https://github.com/solmyrhq/laravel-integrations-adapters) package.

## Installation

```bash
composer require pocketarc/laravel-integrations-adapters
```

If you use adapters 8, follow the [upgrade guide for adapters 9](/about/upgrade-guide#adapters-8-to-9).

## Setup

```php
// config/integrations.php
'providers' => [
    'zendesk' => \Integrations\Adapters\Zendesk\ZendeskProvider::class,
],
```

```php
$integration = Integration::create([
    'provider' => 'zendesk',
    'name' => 'Production Zendesk',
    'credentials' => ['email' => 'admin@acme.com', 'token' => 'your-api-token'],
    'metadata' => ['subdomain' => 'acme'],
]);
```

| Credentials | Metadata |
|-------------|----------|
| `email` (string) - Zendesk admin email | `subdomain` (string) - Zendesk subdomain |
| `token` (string) - API token | `custom_domain` (?string) - full base URL including scheme, e.g. `https://support.acme.com` |

The health check appends `/api/v2/users/me.json` to `custom_domain` if set, otherwise uses `https://{subdomain}.zendesk.com`.

## Resources

```php
$client = new ZendeskClient($integration);
```

| Resource | Method | Description |
|----------|--------|-------------|
| `$client->tickets()` | `->get($ticketId)` | Get a single ticket. Returns `?ZendeskTicketData`. |
| | `->list($callback)` | Iterate all tickets via the SDK iterator. |
| | `->since($since, $callback)` | Incremental ticket export with sideloaded users. Callback receives `ZendeskTicketData` and `?ZendeskUserData`. |
| | `->newerThan($minId, $callback)` | The adapter [scans ticket IDs](#ticket-id-scans) above `$minId` in ascending order. The callback receives each ticket and its requester, or `null` for an unknown requester. |
| | `->close($ticketId, $idempotencyKey?)` | Set ticket status to "solved". Returns `?ZendeskTicketData`. |
| | `->reopen($ticketId, $idempotencyKey?)` | Set ticket status to "open". Returns `?ZendeskTicketData`. |
| `$client->comments()` | `->list($ticketId, $callback)` | The adapter [pages through the ticket's comments](#cursor-pagination). The callback receives each `ZendeskCommentData` object. |
| | `->newerThan($minCommentId, $callback, $lookbackDays = 7)` | The adapter [searches tickets](#comment-searches) updated in the last `$lookbackDays` days. For each comment with an ID above `$minCommentId`, the callback receives `ZendeskCommentData` and the ticket ID. |
| | `->add($ticketId, $comment, $idempotencyKey?)` | Add a public comment. The method returns `?ZendeskCommentData`. If the ticket audit lacks a usable comment ID, it [returns `null`](/adapters/overview#retrying-writes). |
| | `->addInternalNote($ticketId, $note, $idempotencyKey?)` | Add a private note to the ticket. The method returns `?ZendeskCommentData` and follows the [same retry rules as `add()`](#idempotency). |
| `$client->users()` | `->get($userId)` | Get a single user. Returns `?ZendeskUserData`. |
| | `->list($callback?)` | Iterate all users. Returns `Collection<ZendeskUserData>`. |
| `$client->attachments()` | `->download($url)` | Download attachment bytes by content URL as `?string`. With adapters 8.0.0 or later, uses the [shared download checks](/adapters/overview#downloading-files). See [attachment downloads](/adapters/zendesk#attachment-downloads). |
| | `->freshUrl($ticketId, $attachmentId)` | The adapter searches the ticket's comments for a fresh attachment URL. It returns `null` if it finds no match. See [cursor pagination](#cursor-pagination) for incomplete results. |

The core package logs each request, tracks the integration's health and applies its rate limit. By default, all Zendesk requests for one integration share a limit of 100 requests per minute. The core package allows three attempts for GET requests and one for other methods by default. It checks the exceptions that the Zendesk SDK wraps and honours `Retry-After` headers.

### Ticket ID scans

`tickets()->newerThan()` makes two requests to set the upper bound for the scan.

1. The adapter requests `tickets.json?sort=-id` for the highest ticket ID that Zendesk lists. Zendesk leaves archived tickets out of this list.
2. The adapter requests `search.json` for the indexed ticket with the most recent creation date. Zendesk can take a few minutes to index new tickets.

The adapter uses the higher of the two IDs as the upper bound. It requests `tickets/show_many.json` for each batch of 100 consecutive IDs above `$minId`. It keeps going through gaps until it reaches the upper bound. From there, it stops at the first batch with no tickets. If there are no new tickets, the adapter makes three requests in total.

The scan can miss an archived ticket beyond the upper bound if at least 100 consecutive IDs before it have no ticket. This can happen if someone imported the ticket with an old creation date or Zendesk has yet to index it. A later call finds the ticket once Zendesk lists a ticket with a higher ID.

If a request fails, the method throws. The callback has already received tickets from earlier batches. To resume, pass the highest ID you processed as `$minId`. Zendesk can assign an ID before the ticket exists. To catch tickets that appear later with lower IDs, start a little earlier and skip tickets you already have.

### Comment searches

`comments()->newerThan()` requests `search/export` to find recently updated tickets. The export returns `results` and `meta` and can cover more than 1,000 tickets. The adapter reads every page of the export first. It then requests each page of comments for each distinct ticket.

### Cursor pagination

When Zendesk sets `has_more` to `true`, it must send a new cursor in `after_cursor`. The adapter treats the results as incomplete if Zendesk omits the cursor, sends `null` or a blank string, or repeats a cursor already used to request a page in the same sequence.

`comments()->list()` and `comments()->newerThan()` throw a `RuntimeException` in these cases. If `attachments()->freshUrl()` needs another page, it throws the exception only when `app.debug` is `true`. Otherwise, it logs and reports the exception and returns `null`.

If you handle pages yourself, call `ZendeskPaginationMeta::nextCursor($usedCursors)`. Pass `[]` for the first page. For each later page, pass a list of all the cursors you used to request that page and the preceding pages. The method returns the next cursor or `null` on the last page. It throws a `RuntimeException` if the results are incomplete.

## Attachment downloads

Since adapters 8.0.0, `attachments()->download($url)` uses `Integrations\Adapters\Http\PublicUrlFetcher`, outside the Zendesk SDK. It adds no credentials or headers of its own. Any application default headers follow the [shared header rules](/adapters/overview#headers-and-credentials).

See the [shared download reference](/adapters/overview#downloading-files) for URL checks, redirects, size limits, exceptions and HTTP client options. For HTTP and DNS fakes, see [testing downloads](/testing/testing#testing-downloads).

## Authenticated identity

`ZendeskProvider` implements [`IdentifiesAuthenticatedUser`](/reference/contracts#identifiesauthenticateduser). [`$integration->authenticatedUser()`](/features/authenticated-identity) calls `GET /users/me.json` and maps the agent onto the provider-agnostic `AuthenticatedUser`:

```php
$me = $integration->authenticatedUser(cacheFor: now()->addDay());
$me->id;        // Zendesk user id
$me->email;     // also surfaced as the username
```

## Sync

::: warning Zendesk Incremental API access is ending for third-party integrations
Zendesk started rolling out this change on 2 December 2026. The rollout pauses from 17 December 2026 to 4 January 2027 and is due to complete on 19 January 2027. The scheduled sync and `$client->tickets()->since()` call `/api/v2/incremental/tickets`, which Zendesk is restricting. A customer's own internal integrations keep access. An account admin can request a 60-day extension for a partner. Read the [Zendesk announcement](https://support.zendesk.com/hc/en-us/articles/11249701485338-Announcing-end-of-availability-of-Incremental-APIs-for-third-party-developers).
:::

The adapter syncs tickets via the Zendesk Incremental Tickets API (`$client->tickets()->since()`). For each ticket it calls `$session->dispatch()` with a `ZendeskTicketSynced` event carrying the ticket data and the requester's user data (sideloaded). The framework wraps each one in a queued job, runs your listeners, and advances `sync_cursor` once every ticket's job has succeeded. Listeners for `ZendeskTicketSynced` must not implement `ShouldQueue` (see [Scheduled syncs](/features/scheduled-syncs) for the per-item model).

First sync (null cursor) fetches all tickets from timestamp 0. Set `sync_cursor` on the integration to control the starting point:

```php
$integration->updateSyncCursor('2024-05-01T00:00:00+00:00');
```

Every incremental sync subtracts a 1-hour buffer from the cursor to catch tickets updated between runs. The framework's cursor advance is monotonic, so re-presenting items inside that window can't regress progress. Consumers should still use [`upsertByExternalId()`](/features/id-mapping#upsert-by-external-id) in their listeners since overlap is expected.

Defaults: 5-minute sync interval, a 100-requests/minute rate limit, enforced as a sliding window.

## Provider request IDs

Zendesk emits an `X-Zendesk-Request-Id` header that's useful when filing support tickets, but the Zendesk PHP SDK doesn't expose response headers to callers. `integration_requests.provider_request_id` stays `null` for Zendesk calls until the SDK gains accessor support or we fork it.

## Idempotency

You can pass `$idempotencyKey` when you close or reopen a ticket, add a comment or add an internal note. Use a separate key for each comment or note, even on the same ticket. If the audit lacks a usable comment ID, the package keeps the key. [Reuse that key on retries](/adapters/overview#retrying-writes).

In adapters 9.0.0 and later, `add()` and `addInternalNote()` preserve the comment event's `author_id`. If Zendesk sends `author_id: null`, the returned comment keeps `null`. The adapter uses the audit's author only when the event omits `author_id`.

Since adapters 8.0.1, both methods can build a [fallback comment](/adapters/overview#retrying-writes) from the ticket audit. The adapter uses the comment ID, the text and visibility you sent, and an empty list of attachments. In adapters 9.0.0 and later, it uses `null` for an unknown author and `0` for an unknown audit ID. If it cannot read `created_at`, it uses the current time. The `original` property holds the comment from the audit.

## Data classes

| Class | Description |
|-------|-------------|
| `ZendeskTicketData` | Zendesk must include `group_id`, `custom_status_id`, `requester_id`, `submitter_id`, `subject` and `raw_subject`. It can send `null` for any of them. It can send empty strings for `subject`, `raw_subject` and `description`. The `original` property holds the ticket data. |
| `ZendeskCommentData` | When Zendesk lists comments, it must include `author_id`, even if the value is `null`. It must also include `body`, `html_body` and `plain_body`. Each can be an empty string. The `metadata` array can be empty. Use `hasAttachments()` to check for attachments and `getImageAttachments()` to list images. The `original` property holds the comment data. |
| `ZendeskUserData` | User with role, org, locale, timezone, phone, photo. Handles email fallback for users without emails via `prepareForPipeline()`. Stores original API response. |
| `ZendeskAttachmentData` | Attachment with file name, content type, size, dimensions, malware scan result, thumbnails. |
| `ZendeskCustomFieldData` | Custom field ID + value pair. |
| `ZendeskViaData` | Channel and source info (how the ticket/comment was created). Normalizes integer channel values to strings via `prepareForPipeline()`. |
| `ZendeskSatisfactionRatingData` | Satisfaction survey score. |
| `ZendeskPhotoData` | Zendesk must include `width` and `height` for each profile photo. It can send `null` for either dimension. |
| `ZendeskThumbnailData` | Zendesk must include `width` and `height` for each thumbnail. It can send `null` for either dimension. |
| `ZendeskIncrementalTicketResponse` | Typed response for the incremental tickets API. Contains `tickets`, `users`, `next_page`, `count`. Has `nextTimestamp()` for pagination. |
| `ZendeskTicketListResponse` | The adapter reads full tickets from `tickets` and their users from `users` in `tickets/show_many.json`. |
| `ZendeskTicketIdData` | This class holds a single ticket ID in `id`. |
| `ZendeskTicketIdListResponse` | The adapter reads ticket IDs from `tickets` in `tickets.json?sort=-id`. |
| `ZendeskTicketIdSearchResponse` | This class reads only `results` from `search.json`. Each result holds a ticket ID. |
| `ZendeskTicketIdExportResponse` | This class reads ticket IDs from `results` and pagination details from `meta` in `search/export`. |
| `ZendeskCommentPageResponse` | Each page contains `comments` and `meta`. |
| `ZendeskPaginationMeta` | This class holds `has_more` and `after_cursor`. See [cursor pagination](#cursor-pagination) for `nextCursor($usedCursors)`. |

## Enums

| Enum | Values |
|------|--------|
| `ZendeskStatus` | `New`, `Open`, `Pending`, `Hold`, `Solved`, `Closed`, `Deleted`. Has `isResolved()`, `isDeleted()`, `closedStatuses()`, `openStatuses()` helpers. |
