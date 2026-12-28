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
| | `->newerThan($minId, $callback)` | Fetch tickets with ID > `$minId` via Search API. For catching missed items. |
| | `->close($ticketId, $idempotencyKey?)` | Set ticket status to "solved". Returns `?ZendeskTicketData`. |
| | `->reopen($ticketId, $idempotencyKey?)` | Set ticket status to "open". Returns `?ZendeskTicketData`. |
| `$client->comments()` | `->list($ticketId, $callback)` | Iterate comments on a ticket (cursor-paginated). Callback receives `ZendeskCommentData`. |
| | `->newerThan($minId, $callback, $days)` | Find comments with ID > `$minId` across tickets updated in the last `$days` (default 7). For catching missed comments. Callback receives `ZendeskCommentData` and ticket ID. |
| | `->add($ticketId, $comment, $idempotencyKey?)` | Add a public comment. The method returns `?ZendeskCommentData`. If the ticket audit lacks a usable comment ID, it [returns `null`](/adapters/overview#retrying-writes). |
| | `->addInternalNote($ticketId, $note, $idempotencyKey?)` | Add a private note to the ticket. The method returns `?ZendeskCommentData` and follows the [same retry rules as `add()`](#idempotency). |
| `$client->users()` | `->get($userId)` | Get a single user. Returns `?ZendeskUserData`. |
| | `->list($callback?)` | Iterate all users. Returns `Collection<ZendeskUserData>`. |
| `$client->attachments()` | `->download($url)` | Download attachment bytes by content URL as `?string`. With adapters 8.0.0 or later, uses the [shared download checks](/adapters/overview#downloading-files). See [attachment downloads](/adapters/zendesk#attachment-downloads). |
| | `->freshUrl($ticketId, $attachmentId)` | Get a fresh (non-expired) content URL for an attachment. |

All resource methods go through `Integration::request()` / `requestAs()` internally, so every API call is logged, health-tracked, and rate-limited. Retry is handled by the core with method-aware defaults (GET = 3 attempts, non-GET = 1). The Zendesk SDK wraps Guzzle exceptions, which the core detects via exception chain walking and respects `Retry-After` headers automatically.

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

With adapters 8.0.1 or later, `add()` and `addInternalNote()` can build a fallback comment from the ticket audit. The adapter uses the comment ID, the text and visibility you sent, and an empty list of attachments. It uses `0` for a missing or invalid `author_id` or `audit_id`. If it cannot read `created_at`, it uses the current time. The `original` property holds the comment from the audit.

## Data classes

| Class | Description |
|-------|-------------|
| `ZendeskTicketData` | Ticket with status, requester, assignee, custom fields, satisfaction rating, tags. `subject` and `raw_subject` are empty strings for a ticket created from an email with no subject. Stores original API response. |
| `ZendeskCommentData` | The comment includes plain text, HTML, attachments and the channel. The `metadata` array can be empty. Use `hasAttachments()` to check for attachments and `getImageAttachments()` to list images. The `original` property holds the comment data. |
| `ZendeskUserData` | User with role, org, locale, timezone, phone, photo. Handles email fallback for users without emails via `prepareForPipeline()`. Stores original API response. |
| `ZendeskAttachmentData` | Attachment with file name, content type, size, dimensions, malware scan result, thumbnails. |
| `ZendeskCustomFieldData` | Custom field ID + value pair. |
| `ZendeskViaData` | Channel and source info (how the ticket/comment was created). Normalizes integer channel values to strings via `prepareForPipeline()`. |
| `ZendeskSatisfactionRatingData` | Satisfaction survey score. |
| `ZendeskPhotoData` | User profile photo with thumbnails. |
| `ZendeskThumbnailData` | Thumbnail image for attachments/photos. |
| `ZendeskIncrementalTicketResponse` | Typed response for the incremental tickets API. Contains `tickets`, `users`, `next_page`, `count`. Has `nextTimestamp()` for pagination. |
| `ZendeskSearchResponse` | Typed response for the search API. Contains `results` (tickets), `users`, `next_page`. |
| `ZendeskCommentPageResponse` | Typed response for the comments endpoint. Contains `comments` and `meta` (pagination). |
| `ZendeskPaginationMeta` | Cursor pagination metadata with `has_more` and `after_cursor`. |

## Enums

| Enum | Values |
|------|--------|
| `ZendeskStatus` | `New`, `Open`, `Pending`, `Hold`, `Solved`, `Closed`, `Deleted`. Has `isResolved()`, `isDeleted()`, `closedStatuses()`, `openStatuses()` helpers. |
