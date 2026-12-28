<?php

declare(strict_types=1);

namespace Integrations\Enums;

use Integrations\Exceptions\IdempotencyConflict;

/**
 * Outcome of the prior-attempt lookup that fires when an idempotency-keyed
 * call hits {@see IdempotencyConflict}. Carried on
 * the exception as `$e->priorState` so the catch block can render a
 * branch-specific operator message — recovery means very different things
 * for "the row was reserved but no API request followed" versus "the
 * persisted response_data is unparseable", and the package shouldn't
 * collapse them into a single null sentinel.
 *
 * See `docs/core-concepts/idempotency.md` § "Recovering on conflict".
 */
enum IdempotencyPriorState: string
{
    /**
     * No `integration_requests` row records a call that returned a response for
     * the conflicting key. The upstream call may still have been made: the first
     * request can be running, can have crashed, or can have failed to save its
     * row. The key row can also come from a test fixture or an operator.
     * Recovery is impossible; the key row may need manual removal.
     */
    case NoRow = 'no_row';

    /**
     * The call was made, but the `response_data` of its `integration_requests`
     * row is null or the empty string, so there is nothing to hydrate. Typical
     * sources: a 204 No Content reply, a closure that returned `null`, or a
     * response that could not be read.
     */
    case EmptyBody = 'empty_body';

    /**
     * `response_data` is present but can't be parsed into a JSON object —
     * either invalid JSON, or valid JSON that decodes to a non-array (a
     * bare string / number / boolean). Signals corruption, a legacy schema
     * the persisted payload no longer matches, or an upstream closure that
     * returned an unexpected shape.
     */
    case Unparseable = 'unparseable';

    /**
     * `response_data` decoded cleanly into an array; `$e->priorResponse`
     * holds it and the caller can hydrate / replay.
     */
    case Recovered = 'recovered';
}
