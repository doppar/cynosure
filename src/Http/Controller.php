<?php

namespace Doppar\Cynosure\Http;

use Closure;
use Doppar\Cynosure\Storage\MissingTables;
use Doppar\Cynosure\Support\Access;
use Doppar\Cynosure\Support\Monitor;
use Phaseolies\Http\Exceptions\HttpException;
use Phaseolies\Http\Request;
use Phaseolies\Http\Response\JsonResponse;
use Phaseolies\Support\Facades\Log;

abstract class Controller
{
    /**
     * @param Access $access
     */
    public function __construct(protected readonly Access $access)
    {
        if (!$this->isAllowed()) {
            abort(403, 'You are not allowed to open this page.');
        }
    }

    /**
     * Determine if the current user may use this controller
     *
     * @return bool
     */
    protected function isAllowed(): bool
    {
        return $this->access->canView();
    }

    /**
     * Answer with JSON, also when something goes wrong
     *
     * @param Closure(): array<string, mixed> $callback
     * @return JsonResponse
     */
    protected function answer(Closure $callback): JsonResponse
    {
        $headers = ['Cache-Control' => 'no-store, private'];

        try {
            return new JsonResponse($callback(), 200, $headers);
        } catch (HttpException $e) {
            return new JsonResponse(['message' => $e->getMessage()], $e->getStatusCode(), $headers);
        } catch (MissingTables $e) {
            return new JsonResponse(['message' => $e->getMessage()], 503, $headers);
        } catch (\Throwable $e) {
            Log::error('Cynosure request failed: ' . $e->getMessage(), ['exception' => $e]);

            return new JsonResponse(['message' => 'Something went wrong. The log of your application has the details.'], 500, $headers);
        }
    }

    /**
     * Read a short text from the request, or null when it was not sent
     *
     * @param Request $request
     * @param string $key
     * @return string|null
     */
    protected function text(Request $request, string $key): ?string
    {
        $value = $request->input($key);

        return is_scalar($value) && (string) $value !== '' ? mb_substr((string) $value, 0, 191) : null;
    }

    /**
     * Read the queue connection from the request, and refuse one that is not monitored
     *
     * @param Request $request
     * @param Monitor $monitor
     * @return string
     */
    protected function connection(Request $request, Monitor $monitor): string
    {
        $connections = $monitor->connections();
        $connection = $this->text($request, 'connection') ?? $connections[0] ?? null;

        if ($connection === null || !in_array($connection, $connections, true)) {
            throw HttpException::fromStatusCode(422, 'This queue connection is not monitored.');
        }

        return $connection;
    }

    /**
     * Read the id of a failed job from the request
     *
     * @param Request $request
     * @return string
     */
    protected function failedId(Request $request): string
    {
        $id = $this->text($request, 'id');

        if ($id === null || preg_match('/^[\w-]+$/', $id) !== 1) {
            throw HttpException::fromStatusCode(422, 'The id of the failed job is not valid.');
        }

        return $id;
    }
}
