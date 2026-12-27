<?php

declare(strict_types=1);

namespace Integrations\Http;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Integrations\Contracts\HandlesWebhooks;
use Integrations\Events\WebhookReceived;
use Integrations\IntegrationManager;
use Integrations\Jobs\ProcessWebhook;
use Integrations\Models\Integration;
use Integrations\Models\IntegrationWebhook;
use Integrations\Support\Config;
use Integrations\Support\IntegrationContext;
use Throwable;

class WebhookController extends Controller
{
    public function handle(Request $request, string $provider): JsonResponse
    {
        $manager = app(IntegrationManager::class);

        if (! $manager->has($provider)) {
            return new JsonResponse(['error' => 'Unknown provider.'], 404);
        }

        $providerInstance = $manager->provider($provider);

        if (! $providerInstance instanceof HandlesWebhooks) {
            return new JsonResponse(['error' => 'Provider does not handle webhooks.'], 400);
        }

        $integration = Integration::query()
            ->forProvider($provider)
            ->active()
            ->first();

        if ($integration === null) {
            return new JsonResponse(['error' => 'No active integration found.'], 404);
        }

        return $this->processWebhook($integration, $providerInstance, $request, $provider);
    }

    public function handleForIntegration(Request $request, string $provider, int $id): JsonResponse
    {
        $manager = app(IntegrationManager::class);

        if (! $manager->has($provider)) {
            return new JsonResponse(['error' => 'Unknown provider.'], 404);
        }

        $providerInstance = $manager->provider($provider);

        if (! $providerInstance instanceof HandlesWebhooks) {
            return new JsonResponse(['error' => 'Provider does not handle webhooks.'], 400);
        }

        $integration = Integration::find($id);

        if ($integration === null || $integration->provider !== $provider || ! $integration->is_active) {
            return new JsonResponse(['error' => 'Integration not found.'], 404);
        }

        return $this->processWebhook($integration, $providerInstance, $request, $provider);
    }

    private function processWebhook(
        Integration $integration,
        HandlesWebhooks $provider,
        Request $request,
        string $providerKey,
    ): JsonResponse {
        if (! $provider->verifyWebhookSignature($integration, $request)) {
            return new JsonResponse(['error' => 'Invalid signature.'], 403);
        }

        $content = $request->getContent();
        $query = $request->server->getString('QUERY_STRING');

        if (mb_strlen($content, '8bit') + mb_strlen($query, '8bit') > Config::webhookMaxPayloadBytes()) {
            return new JsonResponse(['error' => 'Payload too large.'], 413);
        }

        if ($query === '') {
            $query = null;
        }

        IntegrationContext::push($integration, 'webhook');

        try {
            $method = $request->getRealMethod();
            $deliveryId = $provider->webhookDeliveryId($request) ?? $this->fallbackDeliveryId($method, $query, $content);
            $eventType = $provider->resolveWebhookEvent($request);

            $webhook = new IntegrationWebhook([
                'integration_id' => $integration->id,
                'delivery_id' => $deliveryId,
                'event_type' => $eventType,
                'method' => $method,
                'query' => $query,
                'payload' => $content,
                'headers' => $this->allHeaders($request),
                'status' => 'pending',
            ]);

            if (! $webhook->fitsPhpInputLimits()) {
                return new JsonResponse(['error' => 'Payload exceeds PHP input limits.'], 413);
            }

            try {
                $webhook->save();
            } catch (UniqueConstraintViolationException) {
                return new JsonResponse(['status' => 'duplicate']);
            }

            try {
                WebhookReceived::dispatch($integration, $providerKey);
                ProcessWebhook::dispatch($webhook->id)->onQueue(Config::webhookQueue());
            } catch (Throwable $e) {
                $webhook->refresh();

                if ($webhook->status === 'pending') {
                    $webhook->delete();
                }

                throw $e;
            }

            return new JsonResponse(['status' => 'queued']);
        } finally {
            IntegrationContext::clear();
        }
    }

    /**
     * Resolve and invoke the appropriate webhook handler.
     */
    public static function invokeHandler(
        Integration $integration,
        HandlesWebhooks $provider,
        Request $request,
    ): mixed {
        $eventType = $provider->resolveWebhookEvent($request);
        $handlers = $provider->webhookHandlers();

        if ($eventType !== null && array_key_exists($eventType, $handlers)) {
            $handler = self::resolveHandler($handlers[$eventType]);

            if (is_callable($handler)) {
                return $handler($integration, $request);
            }
        }

        if ($eventType !== null && $handlers !== [] && ! array_key_exists($eventType, $handlers)) {
            return ['status' => 'ignored'];
        }

        return $provider->handleWebhook($integration, $request);
    }

    private static function resolveHandler(mixed $handler): mixed
    {
        if (is_string($handler) && class_exists($handler)) {
            return app($handler);
        }

        if (is_array($handler) && array_key_exists(0, $handler) && array_key_exists(1, $handler) && is_string($handler[0]) && class_exists($handler[0])) {
            return [app($handler[0]), $handler[1]];
        }

        return $handler;
    }

    /**
     * Builds a delivery ID from the method, query string and body, for a provider that supplies none.
     */
    private function fallbackDeliveryId(string $method, ?string $query, string $content): string
    {
        if ($method === 'POST' && $query === null) {
            return hash('xxh128', $content);
        }

        return $method.':'.hash('xxh128', ($query ?? '')."\n".$content);
    }

    /**
     * @return array<string, list<string>>
     */
    private function allHeaders(Request $request): array
    {
        $headers = [];

        $named = array_filter($request->headers->all(), is_string(...), ARRAY_FILTER_USE_KEY);

        foreach ($named as $key => $values) {
            $headers[$key] = array_values(array_filter($values, 'is_string'));
        }

        return $headers;
    }
}
