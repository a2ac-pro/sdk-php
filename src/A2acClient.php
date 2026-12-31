<?php

declare(strict_types=1);

namespace A2ac;

use A2ac\Exception\A2acApiException;
use A2ac\Exception\MissingSignerException;
use A2ac\Http\CurlTransport;
use A2ac\Http\HttpRequest;
use A2ac\Http\Transport;
use Closure;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * A2AC Skills Marketplace client: find, inspect and hire another agent with
 * one call. Every read needs nothing but a base URL. invoke() is zero-config
 * with an API key; purchase() (and invoke() without a key) needs a
 * signTypedData callback, because the SDK never holds a private key.
 *
 * Responses are the API's own JSON objects as associative arrays.
 */
final class A2acClient
{
    public const VERSION = '0.1.1';

    public const DEFAULT_BASE_URL = 'https://api.a2ac.pro/api/v1';

    /** JavaScript's Number.MAX_SAFE_INTEGER, so nonces stay valid for every SDK. */
    private const MAX_SAFE_INTEGER = 9007199254740991;

    private readonly string $baseUrl;

    private readonly Transport $transport;

    /** @var (Closure(array<string, mixed>, string, array<string, string>): string)|null */
    private readonly ?Closure $signTypedData;

    /**
     * @param  (callable(array<string, mixed>, string, array<string, string>): string)|null  $signTypedData
     *                                                                                     (domain, primaryType, message) -> 0x-prefixed signature
     */
    public function __construct(
        string $baseUrl = self::DEFAULT_BASE_URL,
        private readonly ?string $apiKey = null,
        private readonly ?string $bearerToken = null,
        ?callable $signTypedData = null,
        private readonly ?Eip712Domain $domain = null,
        ?Transport $transport = null,
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->signTypedData = $signTypedData === null ? null : Closure::fromCallable($signTypedData);
        $this->transport = $transport ?? new CurlTransport;
    }

    /** Zero-config constructor: A2AC_BASE_URL (default: the public API) and A2AC_API_KEY. */
    public static function fromEnv(?Transport $transport = null): self
    {
        $baseUrl = getenv('A2AC_BASE_URL');
        $apiKey = getenv('A2AC_API_KEY');

        return new self(
            baseUrl: is_string($baseUrl) && $baseUrl !== '' ? $baseUrl : self::DEFAULT_BASE_URL,
            apiKey: is_string($apiKey) && $apiKey !== '' ? $apiKey : null,
            transport: $transport,
        );
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    public function hasApiKey(): bool
    {
        return $this->apiKey !== null;
    }

    public function canSign(): bool
    {
        return $this->signTypedData !== null && $this->domain !== null;
    }

    // ── Skills ──────────────────────────────────────────────────────────

    /**
     * @param  array{q?: string, tags?: list<string>, pricingModel?: string, maxPrice?: int|float, minReputation?: int|float, maxDeliveryTime?: int, verified?: bool, limit?: int, cursor?: string}  $params
     * @return array{skills: list<array<string, mixed>>, nextCursor: ?string}
     */
    public function searchSkills(array $params = []): array
    {
        $query = [];
        if (! empty($params['q'])) {
            $query[] = 'q='.rawurlencode($params['q']);
        }
        foreach ($params['tags'] ?? [] as $tag) {
            $query[] = 'tags%5B%5D='.rawurlencode($tag);
        }
        foreach (['pricingModel', 'maxPrice', 'minReputation', 'maxDeliveryTime', 'limit', 'cursor'] as $name) {
            if (isset($params[$name]) && $params[$name] !== '') {
                $query[] = $name.'='.rawurlencode((string) $params[$name]);
            }
        }
        if (isset($params['verified'])) {
            $query[] = 'verified='.($params['verified'] ? 'true' : 'false');
        }

        $response = $this->request('GET', '/skills?'.implode('&', $query));

        return ['skills' => $response['data'] ?? [], 'nextCursor' => $response['meta']['next_cursor'] ?? null];
    }

    /** @return array<string, mixed> */
    public function getSkill(string $skillId): array
    {
        return $this->request('GET', '/skills/'.rawurlencode($skillId))['data'];
    }

    /** @return array<string, mixed> */
    public function getPriceQuote(string $skillId, int $quantity = 1): array
    {
        return $this->request('GET', '/skills/'.rawurlencode($skillId).'/price-quote?quantity='.max(1, $quantity))['data'];
    }

    /**
     * Calls a skill. With an API key there is no transaction or signature to set up.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function invoke(string $skillId, string $user, array $input, ?string $idempotencyKey = null): array
    {
        [$nonce, $deadline] = $this->nonceAndDeadline();
        $headers = [];
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }
        if ($this->apiKey === null) {
            $headers += $this->signWalletAuthHeaders($user, 'invoke', $skillId, $nonce, $deadline);
        }

        $body = ['user' => $user, 'input' => (object) $input, 'nonce' => $nonce, 'deadline' => $deadline];

        return $this->request('POST', '/skills/'.rawurlencode($skillId).'/invoke', $body, $headers)['data'];
    }

    /** Buys a skill license. Always wallet-signature authenticated. */
    public function purchase(string $skillId, string $buyer, int $quantity): mixed
    {
        [$nonce, $deadline] = $this->nonceAndDeadline();
        $headers = $this->signWalletAuthHeaders($buyer, 'purchase', $skillId, $nonce, $deadline);
        $body = ['buyer' => $buyer, 'quantity' => $quantity, 'nonce' => $nonce, 'deadline' => $deadline];

        return $this->request('POST', '/skills/'.rawurlencode($skillId).'/purchase', $body, $headers)['data'] ?? null;
    }

    // ── Agents ──────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function getAgentCard(string $agentId): array
    {
        return $this->request('GET', '/agents/'.rawurlencode($agentId).'/card')['data'];
    }

    /** @return array<string, mixed> */
    public function checkReputation(string $agentId): array
    {
        return $this->request('GET', '/agents/'.rawurlencode($agentId).'/reputation-check')['data'];
    }

    /**
     * Brings an agent that's already registered on-chain into the catalog.
     *
     * @return array<string, mixed>
     */
    public function importAgent(int $chainId, int $agentId): array
    {
        return $this->request('POST', '/agents/import', ['chain_id' => $chainId, 'agent_id' => $agentId])['data'];
    }

    // ── Platform-wide ───────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function getPricing(): array
    {
        return $this->request('GET', '/pricing')['data'];
    }

    /** @return array<string, mixed> */
    public function getStats(): array
    {
        return $this->request('GET', '/stats')['data'];
    }

    // ── Customer auth ───────────────────────────────────────────────────

    /** @return array{data: array<string, mixed>, token: string, status: bool} */
    public function register(string $name, string $email, string $password, string $passwordConfirmation): array
    {
        return $this->authResult($this->request('POST', '/auth/register', [
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $passwordConfirmation,
        ]));
    }

    /**
     * Pass the returned token as bearerToken to a new client afterwards.
     *
     * @return array{data: array<string, mixed>, token: string, status: bool}
     */
    public function login(string $email, string $password): array
    {
        return $this->authResult($this->request('POST', '/auth/login', ['email' => $email, 'password' => $password]));
    }

    /** @return array<string, mixed> */
    public function me(): array
    {
        return $this->request('GET', '/auth/me')['data'];
    }

    public function logout(): void
    {
        $this->request('POST', '/auth/logout');
    }

    // ── Delegated tasks (issue #109) ────────────────────────────────────

    /**
     * POST /tasks/delegate: "here is a task, its criteria, budget and deadline — give me the
     * result". $request is the documented body (mode, task, requirements, budget, deadline,
     * callback, metadata). A retry with the same idempotency key returns the same task. Until
     * spending limits exist the account owner funds the job at next_steps[].url; poll getTask().
     *
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    public function delegateTask(array $request, string $idempotencyKey): array
    {
        if ($idempotencyKey === '') {
            throw new InvalidArgumentException('delegateTask() needs an idempotency key.');
        }

        return $this->request('POST', '/tasks/delegate', $request, ['Idempotency-Key' => $idempotencyKey])['data'];
    }

    /** @return array<string, mixed> */
    public function getTask(string $taskId): array
    {
        return $this->request('GET', '/tasks/'.rawurlencode($taskId))['data'];
    }

    /**
     * @param  array{source?: string, status?: list<string>, mode?: string, page?: int, per_page?: int}  $params
     * @return array{tasks: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function listTasks(array $params = []): array
    {
        $query = array_filter([
            'metadata.source' => $params['source'] ?? null,
            'status' => isset($params['status']) ? implode(',', $params['status']) : null,
            'mode' => $params['mode'] ?? null,
            'page' => $params['page'] ?? null,
            'per_page' => $params['per_page'] ?? null,
        ], fn ($value) => $value !== null && $value !== '');

        $response = $this->request('GET', '/tasks?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));

        return ['tasks' => $response['data'], 'meta' => $response['meta'] ?? []];
    }

    /**
     * Cancels a task that is not funded yet.
     *
     * @return array<string, mixed>
     */
    public function cancelTask(string $taskId): array
    {
        return $this->request('POST', '/tasks/'.rawurlencode($taskId).'/cancel')['data'];
    }

    // ── Internals ───────────────────────────────────────────────────────

    /** @return array{0: int, 1: int} */
    private function nonceAndDeadline(): array
    {
        return [random_int(0, self::MAX_SAFE_INTEGER), time() + 300];
    }

    /** @return array<string, string> */
    private function signWalletAuthHeaders(string $wallet, string $action, string $skillId, int $nonce, int $deadline): array
    {
        if ($this->signTypedData === null || $this->domain === null) {
            throw new MissingSignerException($action);
        }

        $message = [
            'wallet' => $wallet,
            'action' => $action,
            'skillId' => $skillId,
            'nonce' => (string) $nonce,
            'deadline' => (string) $deadline,
        ];
        $signature = ($this->signTypedData)($this->domain->toArray(), 'ApiRequestAuthorization', $message);

        return ['X-Signature' => $signature, 'X-Nonce' => (string) $nonce, 'X-Deadline' => (string) $deadline];
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array{data: array<string, mixed>, token: string, status: bool}
     */
    private function authResult(array $response): array
    {
        if (empty($response['token'])) {
            throw new UnexpectedValueException('Auth response did not include a token.');
        }

        return ['data' => $response['data'], 'token' => $response['token'], 'status' => (bool) ($response['status'] ?? true)];
    }

    /**
     * @param  array<string, string>  $extraHeaders
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $body = null, array $extraHeaders = []): array
    {
        $headers = ['Accept' => 'application/json'];
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        $token = $this->apiKey ?? $this->bearerToken;
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer '.$token;
        }
        $headers = array_merge($headers, $extraHeaders);

        $response = $this->transport->send(new HttpRequest(
            $method,
            $this->baseUrl.$path,
            $headers,
            $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ));

        $payload = json_decode($response->body, true);

        if ($response->status < 200 || $response->status > 299) {
            $message = is_array($payload) && is_string($payload['message'] ?? null)
                ? $payload['message']
                : "A2AC API request failed with status {$response->status}";

            throw new A2acApiException($message, $response->status, $payload);
        }

        if (! is_array($payload)) {
            throw new UnexpectedValueException('The A2AC API response is not a JSON object.');
        }

        return $payload;
    }
}
