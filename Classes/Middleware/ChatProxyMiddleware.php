<?php

declare(strict_types=1);

namespace Moinferdi\Chatbot\Middleware;

use Moinferdi\Chatbot\Dto\ChatRequest;
use Moinferdi\Chatbot\Http\SseStream;
use Moinferdi\Chatbot\Service\ChatClient;
use Moinferdi\Chatbot\Service\ConfigurationResolver;
use Moinferdi\Chatbot\Service\ChatbotConfig;
use Moinferdi\Chatbot\Service\RateLimiter;
use Moinferdi\Chatbot\Service\UpstreamException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class ChatProxyMiddleware implements MiddlewareInterface
{
    private const string ENDPOINT_PATH = '/chatbot/api/chat';

    /** Header name for the optional shared secret (Topology B: Nuxt → TYPO3 server-to-server). */
    private const string HEADER_SERVER_SECRET = 'X-Chatbot-Server-Secret';

    public function __construct(
        private readonly ConfigurationResolver $configResolver,
        private readonly ChatClient $chatClient,
        private readonly RateLimiter $rateLimiter,
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly LoggerInterface $logger,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($request->getUri()->getPath() !== self::ENDPOINT_PATH) {
            return $handler->handle($request);
        }

        // ---- CORS preflight (OPTIONS) ----
        if ($request->getMethod() === 'OPTIONS') {
            return $this->handlePreflight($request);
        }

        if ($request->getMethod() !== 'POST') {
            return $this->corsErrorResponse($request, 405, 'Method Not Allowed');
        }

        // ---- Resolve headless settings (allowed origins, server-secret) ----
        $headless = $this->configResolver->resolveHeadlessSettings($request);

        // ---- Topology B: server-to-server with shared secret ----
        if ($headless['requireServerSecret']) {
            $secretHeader = $request->getHeaderLine(self::HEADER_SERVER_SECRET);
            if ($headless['serverSecret'] === '' || $secretHeader !== $headless['serverSecret']) {
                $this->logger->warning('Chatbot: server-secret validation failed');
                return $this->corsErrorResponse($request, 403, 'Forbidden');
            }
        } else {
            // ---- Topology A: browser-direct (validate Origin against allow-list) ----
            $origin = $request->getHeaderLine('Origin');
            if ($origin === '' || !$this->isAllowedOrigin($origin, $headless['origins'])) {
                $this->logger->warning('Chatbot: origin not in allow-list', [
                    'origin' => $origin,
                    'ip' => $this->clientIp(),
                ]);
                return $this->corsErrorResponse($request, 403, 'Forbidden');
            }
        }

        $rawBody = (string) $request->getBody();
        $data = json_decode($rawBody, true);

        if (!is_array($data)) {
            return $this->corsErrorResponse($request, 400, 'Invalid JSON body.');
        }

        try {
            $chatRequest = ChatRequest::fromArray($data);
        } catch (\InvalidArgumentException $e) {
            return $this->corsErrorResponse($request, 400, $e->getMessage());
        }

        $config = $this->configResolver->resolve($request);
        if (!$config->isValid()) {
            return $this->corsErrorResponse($request, 503, 'Chatbot not configured or disabled.');
        }

        if (!str_starts_with(strtolower($config->baseUrl), 'https://')) {
            $this->logger->warning('Chatbot: non-HTTPS upstream blocked');
            return $this->corsErrorResponse($request, 502, 'Chatbot upstream must use HTTPS.');
        }

        // Rate limiting (keyed on real client IP, accounting for reverse proxies).
        $clientIp = $this->clientIp();
        if (!$this->rateLimiter->attempt($clientIp)) {
            $this->logger->warning('Chatbot: rate limit exceeded', ['ip' => $clientIp]);
            return $this->corsErrorResponse($request, 429, 'Too Many Requests', [
                'Retry-After' => (string) $this->rateLimiter->retryAfter($clientIp),
            ]);
        }

        if (!empty($data['stream'])) {
            return $this->addCorsHeaders($request, $this->handleStream($chatRequest, $config));
        }

        return $this->addCorsHeaders($request, $this->handleNonStream($chatRequest, $config));
    }

    // ── CORS helpers ──────────────────────────────────────────────────────

    /**
     * Handle CORS preflight (OPTIONS) request.
     */
    private function handlePreflight(ServerRequestInterface $request): ResponseInterface
    {
        $headless = $this->configResolver->resolveHeadlessSettings($request);
        $origin = $request->getHeaderLine('Origin');

        if ($origin === '' || !$this->isAllowedOrigin($origin, $headless['origins'])) {
            return $this->responseFactory->createResponse(204);
        }

        return $this->responseFactory->createResponse(204)
            ->withHeader('Access-Control-Allow-Origin', $origin)
            ->withHeader('Access-Control-Allow-Methods', 'POST, OPTIONS')
            ->withHeader('Access-Control-Allow-Headers', 'Content-Type, ' . self::HEADER_SERVER_SECRET)
            ->withHeader('Access-Control-Max-Age', '86400');
    }

    /**
     * Add CORS headers to a response (for actual POST responses including errors).
     */
    private function addCorsHeaders(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $origin = $request->getHeaderLine('Origin');
        if ($origin === '') {
            return $response;
        }

        $headless = $this->configResolver->resolveHeadlessSettings($request);
        if ($this->isAllowedOrigin($origin, $headless['origins'])) {
            $response = $response
                ->withHeader('Access-Control-Allow-Origin', $origin)
                ->withHeader('Access-Control-Allow-Methods', 'POST, OPTIONS')
                ->withHeader('Access-Control-Allow-Headers', 'Content-Type, ' . self::HEADER_SERVER_SECRET);
        }

        // Vary on Origin so CDNs/browsers don't serve a cached response
        // with mismatched Access-Control-Allow-Origin to a different requestor.
        $response = $response->withHeader('Vary', 'Origin');

        return $response;
    }

    /**
     * Check if an Origin is in the allowed list. Never allows '*' — always
     * explicit matching.
     *
     * @param list<string> $allowedOrigins
     */
    private function isAllowedOrigin(string $origin, array $allowedOrigins): bool
    {
        // Remove trailing slash for comparison.
        $origin = rtrim($origin, '/');

        foreach ($allowedOrigins as $allowed) {
            $allowed = rtrim($allowed, '/');
            if (strcasecmp($origin, $allowed) === 0) {
                return true;
            }
        }

        return false;
    }

    // ── Error response with CORS headers ──────────────────────────────────

    /**
     * @param array<string, string> $headers Extra response headers
     */
    private function corsErrorResponse(ServerRequestInterface $request, int $status, string $message, array $headers = []): ResponseInterface
    {
        $body = json_encode(['error' => $message], JSON_THROW_ON_ERROR);

        $response = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store');

        foreach ($headers as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        $response->getBody()->write($body);

        return $this->addCorsHeaders($request, $response);
    }

    // ── Client IP (proxy-aware) ───────────────────────────────────────────

    /**
     * Return the real client IP, accounting for reverse proxies.
     *
     * Uses GeneralUtility::getIndpEnv('REMOTE_ADDR') which respects TYPO3's
     * reverseProxyIP / reverseProxyHeaderMultiValue settings. In headless
     * setups TYPO3 typically sits behind nginx, Cloudflare, or a CDN —
     * configure $GLOBALS['TYPO3_CONF_VARS']['SYS']['reverseProxyIP'] accordingly.
     */
    private function clientIp(): string
    {
        $ip = GeneralUtility::getIndpEnv('REMOTE_ADDR');
        return is_string($ip) && $ip !== '' ? $ip : 'unknown';
    }

    // ── Chat handlers ─────────────────────────────────────────────────────

    private function handleNonStream(ChatRequest $chatRequest, ChatbotConfig $config): ResponseInterface
    {
        try {
            $reply = $this->chatClient->complete($chatRequest, $config);
        } catch (UpstreamException $e) {
            $this->logger->error('Chatbot upstream API error', [
                'httpStatus' => $e->httpStatus,
                'detail' => $e->getMessage(),
            ]);
            return $this->errorResponseWithoutCors(502, 'Bad Gateway');
        } catch (\RuntimeException $e) {
            $this->logger->error('Chatbot proxy connection failure', ['error' => $e->getMessage()]);
            return $this->errorResponseWithoutCors(502, 'Bad Gateway');
        }

        $responseBody = json_encode([
            'content' => $reply,
            'role' => 'assistant',
        ], JSON_THROW_ON_ERROR);

        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store');

        $response->getBody()->write($responseBody);

        return $response;
    }

    private function handleStream(ChatRequest $chatRequest, ChatbotConfig $config): ResponseInterface
    {
        return $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', 'text/event-stream')
            ->withHeader('Cache-Control', 'no-cache')
            ->withHeader('Connection', 'keep-alive')
            ->withHeader('X-Accel-Buffering', 'no')
            ->withBody(new SseStream($this->streamFrames($chatRequest, $config)));
    }

    /**
     * @return \Generator<string>
     */
    private function streamFrames(ChatRequest $chatRequest, ChatbotConfig $config): \Generator
    {
        try {
            yield from $this->chatClient->completeStream($chatRequest, $config);
        } catch (UpstreamException $e) {
            $this->logger->error('Chatbot upstream stream error', [
                'httpStatus' => $e->httpStatus,
                'detail' => $e->getMessage(),
            ]);
            yield "event: error\ndata: " . json_encode(['error' => 'Bad Gateway'], JSON_THROW_ON_ERROR) . "\n\n";
        } catch (\Throwable $e) {
            $this->logger->error('Chatbot stream failure', ['error' => $e->getMessage()]);
            yield "event: error\ndata: " . json_encode(['error' => 'Bad Gateway'], JSON_THROW_ON_ERROR) . "\n\n";
        }
    }

    /**
     * Internal error response without CORS headers (used inside handleNonStream
     * / handleStream — CORS headers are added by the caller).
     *
     * @param array<string, string> $headers
     */
    private function errorResponseWithoutCors(int $status, string $message, array $headers = []): ResponseInterface
    {
        $body = json_encode(['error' => $message], JSON_THROW_ON_ERROR);

        $response = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store');

        foreach ($headers as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        $response->getBody()->write($body);

        return $response;
    }
}
