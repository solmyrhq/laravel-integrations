<?php

declare(strict_types=1);

namespace Integrations\Models\Builders;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Integrations\Enums\FailureClass;
use Integrations\Models\IntegrationRequest;

/**
 * @template TModel of \Integrations\Models\IntegrationRequest
 *
 * @extends Builder<TModel>
 */
class IntegrationRequestBuilder extends Builder
{
    public function successful(): static
    {
        $this->where('response_success', true);

        return $this;
    }

    public function failed(): static
    {
        $this->where('response_success', false);

        return $this;
    }

    /**
     * Requests whose upstream call returned a response. They include requests
     * that failed later, for example because the response did not fit its Data
     * class.
     */
    public function withResponse(): static
    {
        $this->where(function (Builder $query): void {
            $query->getQuery()
                ->where('response_success', true)
                ->orWhere('error->'.IntegrationRequest::ERROR_AFTER_RESPONSE, true);
        });

        return $this;
    }

    public function withFailureClass(FailureClass $class): static
    {
        $this->where('failure_class', $class->value);

        return $this;
    }

    public function forEndpoint(string $endpoint): static
    {
        $this->where('endpoint', $endpoint);

        return $this;
    }

    public function recent(int $hours = 24): static
    {
        $this->where('created_at', '>=', now()->subHours($hours));

        return $this;
    }

    public function since(CarbonInterface $since): static
    {
        $this->where('created_at', '>=', $since);

        return $this;
    }
}
