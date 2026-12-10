<?php

declare(strict_types=1);

namespace Totoglu\PaymentsPayPal;

use ProcessWire\WireException;
use Totoglu\Payments\Contract\HttpTransportInterface;

/**
 * Pure-PHP PayPal REST v2 HTTP client with OAuth 2.0 Client Credentials token caching,
 * `PayPal-Request-Id` idempotency, HTTPS base-URL validation, and structured error extraction.
 */
final class PayPalHttpClient
{
	public const string BASE_URL_LIVE = 'https://api-m.paypal.com';
	public const string BASE_URL_SANDBOX = 'https://api-m.sandbox.paypal.com';

	/** @var ?\Closure(): int */
	private readonly ?\Closure $clock;

	/** @var array<string, array{token: string, expiresAt: int}> */
	private array $tokenCache = [];

	/**
	 * @param ?callable(): int $clock
	 */
	public function __construct(
		private readonly HttpTransportInterface $transport,
		?callable $clock = null,
	) {
		$this->clock = $clock !== null ? \Closure::fromCallable($clock) : null;
	}

	/**
	 * Resolve and validate the HTTPS PayPal REST base URL for the active gateway mode.
	 *
	 * @param array<string, mixed> $gatewayConfig
	 * @throws WireException
	 */
	public function resolveBaseUrl(array $gatewayConfig): string
	{
		$override = trim((string) ($gatewayConfig['api_base_url'] ?? ''));
		if ($override !== '') {
			return self::validateBaseUrl($override);
		}

		$mode = strtolower(trim((string) ($gatewayConfig['_mode'] ?? ($gatewayConfig['mode'] ?? 'sandbox'))));
		$isLive = $mode === 'live' && empty($gatewayConfig['test_mode']);

		return $isLive ? self::BASE_URL_LIVE : self::BASE_URL_SANDBOX;
	}

	/**
	 * Validate that an API base URL uses HTTPS on `paypal.com` / `*.paypal.com` without embedded credentials.
	 *
	 * @throws WireException
	 */
	public static function validateBaseUrl(string $rawUrl): string
	{
		$clean = rtrim(trim($rawUrl), '/');
		if ($clean === '' || preg_match('/[\x00-\x1F\x7F]/', $clean) === 1) {
			throw new WireException('PayPal API base URL contains invalid characters.');
		}
		$parts = parse_url($clean);
		$host = is_array($parts) ? strtolower(trim((string) ($parts['host'] ?? ''))) : '';
		$isValidHostname = preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/', $host) === 1;
		$isPayPalHost = $isValidHostname && ($host === 'paypal.com' || str_ends_with($host, '.paypal.com'));
		if (
			!is_array($parts)
			|| strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
			|| !$isPayPalHost
			|| isset($parts['user'])
			|| isset($parts['pass'])
			|| isset($parts['query'])
			|| isset($parts['fragment'])
			|| (isset($parts['path']) && trim((string) $parts['path'], '/') !== '')
			|| (isset($parts['port']) && (int) $parts['port'] !== 443)
		) {
			throw new WireException('PayPal API base URL must be a valid HTTPS URL hosted on paypal.com without embedded credentials or path suffix.');
		}

		return $clean;
	}

	/**
	 * Clear cached OAuth 2.0 bearer tokens.
	 */
	public function clearTokenCache(): void
	{
		$this->tokenCache = [];
	}

	/**
	 * Obtain (or reuse a cached) OAuth 2.0 Client Credentials access token (`POST /v1/oauth2/token`).
	 *
	 * @param array<string, mixed> $gatewayConfig
	 * @throws WireException
	 */
	public function obtainAccessToken(array $gatewayConfig, int $timeoutSeconds = 15, bool $forceRefresh = false): string
	{
		$clientId = trim((string) ($gatewayConfig['client_id'] ?? ''));
		$clientSecret = trim((string) ($gatewayConfig['client_secret'] ?? ''));
		if ($clientId === '' || $clientSecret === '') {
			throw new WireException('PayPal client_id and client_secret are required.');
		}

		$baseUrl = $this->resolveBaseUrl($gatewayConfig);
		$cacheKey = self::cacheKey($baseUrl, $clientId, $clientSecret);
		$now = $this->now();

		if (!$forceRefresh && isset($this->tokenCache[$cacheKey]) && $this->tokenCache[$cacheKey]['expiresAt'] > $now) {
			return $this->tokenCache[$cacheKey]['token'];
		}

		try {
			$response = $this->transport->request(
				'POST',
				$baseUrl . '/v1/oauth2/token',
				[
					'Authorization' => 'Basic ' . base64_encode($clientId . ':' . $clientSecret),
					'Content-Type' => 'application/x-www-form-urlencoded',
					'Accept' => 'application/json',
				],
				'grant_type=client_credentials',
				$timeoutSeconds
			);
		} catch (\Throwable $e) {
			$scrubbed = self::scrubSecrets($e->getMessage(), $clientId, $clientSecret);
			throw new WireException('PayPal OAuth transport error: ' . $scrubbed, 0, $scrubbed === $e->getMessage() ? $e : null);
		}

		$decoded = $this->decodeJsonObject($response->body, $response->isSuccess());
		if (!$response->isSuccess()) {
			throw new WireException(self::scrubSecrets(
				self::extractErrorMessage($decoded, $response->statusCode, 'PayPal OAuth token request failed.'),
				$clientId,
				$clientSecret
			));
		}

		$token = trim((string) ($decoded['access_token'] ?? ''));
		if ($token === '') {
			throw new WireException('PayPal OAuth token response did not include an access_token.');
		}

		$rawExpiresIn = (int) ($decoded['expires_in'] ?? 32400);
		$expiresIn = $rawExpiresIn <= 0 ? 32400 : min($rawExpiresIn, 32400);
		if ($expiresIn > 60) {
			$this->tokenCache[$cacheKey] = [
				'token' => $token,
				'expiresAt' => $now + ($expiresIn - 60),
			];
		} else {
			unset($this->tokenCache[$cacheKey]);
		}

		return $token;
	}

	/**
	 * Execute an authenticated PayPal REST v1/v2 JSON request.
	 *
	 * @param array<string, mixed> $gatewayConfig
	 * @param ?array<string, mixed> $payload
	 * @return array<string, mixed>
	 * @throws WireException
	 */
	public function request(
		string $method,
		string $path,
		array $gatewayConfig,
		?array $payload = null,
		string $requestId = '',
		int $timeoutSeconds = 20,
	): array {
		$normMethod = strtoupper(trim($method));
		$baseUrl = $this->resolveBaseUrl($gatewayConfig);
		$clientId = trim((string) ($gatewayConfig['client_id'] ?? ''));
		$clientSecret = trim((string) ($gatewayConfig['client_secret'] ?? ''));
		$token = $this->obtainAccessToken($gatewayConfig, min($timeoutSeconds, 15));

		$url = $baseUrl . '/' . ltrim($path, '/');
		$headers = [
			'Authorization' => 'Bearer ' . $token,
			'Accept' => 'application/json',
		];

		$body = '';
		if (in_array($normMethod, ['POST', 'PUT', 'PATCH'], true)) {
			$headers['Content-Type'] = 'application/json';
		}
		if ($payload !== null) {
			$headers['Content-Type'] = 'application/json';
			try {
				$body = $payload === []
					? '{}'
					: json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
			} catch (\JsonException $e) {
				throw new WireException('Failed to encode PayPal JSON payload: ' . $e->getMessage(), 0, $e);
			}
		}

		$cleanReqId = preg_replace('/[\x00-\x1F\x7F]+/', '', trim($requestId));
		$cleanReqId = is_string($cleanReqId) ? trim($cleanReqId) : '';
		if ($cleanReqId !== '' && in_array($normMethod, ['POST', 'PATCH'], true)) {
			$headers['PayPal-Request-Id'] = substr($cleanReqId, 0, 108);
		}

		try {
			$response = $this->transport->request($normMethod, $url, $headers, $body, $timeoutSeconds);
		} catch (\Throwable $e) {
			$scrubbed = self::scrubSecrets($e->getMessage(), $clientId, $clientSecret, $token);
			throw new WireException('PayPal API transport error: ' . $scrubbed, 0, $scrubbed === $e->getMessage() ? $e : null);
		}

		if ($response->statusCode === 401) {
			$cacheKey = self::cacheKey($baseUrl, $clientId, $clientSecret);
			unset($this->tokenCache[$cacheKey]);
			$token = $this->obtainAccessToken($gatewayConfig, min($timeoutSeconds, 15), true);
			$headers['Authorization'] = 'Bearer ' . $token;
			try {
				$response = $this->transport->request($normMethod, $url, $headers, $body, $timeoutSeconds);
			} catch (\Throwable $e) {
				$scrubbed = self::scrubSecrets($e->getMessage(), $clientId, $clientSecret, $token);
				throw new WireException('PayPal API transport error: ' . $scrubbed, 0, $scrubbed === $e->getMessage() ? $e : null);
			}
		}

		if ($response->statusCode === 204 || trim($response->body) === '') {
			if (!$response->isSuccess()) {
				throw new WireException(sprintf('PayPal API error (HTTP %d).', $response->statusCode));
			}

			return [];
		}

		$decoded = $this->decodeJsonObject($response->body, $response->isSuccess());
		if (!$response->isSuccess()) {
			throw new WireException(self::scrubSecrets(
				self::extractErrorMessage($decoded, $response->statusCode, 'PayPal API request failed.'),
				$clientId,
				$clientSecret,
				$token
			));
		}

		return $decoded;
	}

	private static function cacheKey(string $baseUrl, string $clientId, string $clientSecret): string
	{
		return $baseUrl . '|' . hash('sha256', $clientId . "\0" . $clientSecret);
	}

	private static function scrubSecrets(string $message, string $clientId, string $clientSecret, string $accessToken = ''): string
	{
		$scrubbed = $message;
		if ($clientSecret !== '') {
			$scrubbed = str_replace($clientSecret, '[REDACTED]', $scrubbed);
			$encodedSecret = rawurlencode($clientSecret);
			if ($encodedSecret !== $clientSecret) {
				$scrubbed = str_replace($encodedSecret, '[REDACTED]', $scrubbed);
			}
			if ($clientId !== '') {
				$scrubbed = str_replace(base64_encode($clientId . ':' . $clientSecret), '[REDACTED]', $scrubbed);
			}
		}
		if ($accessToken !== '') {
			$scrubbed = str_replace($accessToken, '[REDACTED]', $scrubbed);
		}
		$replaced = preg_replace('/\b(?:Bearer|Basic)\s+\S+/i', '[REDACTED]', $scrubbed);

		return is_string($replaced) ? $replaced : $scrubbed;
	}

	/**
	 * Extract a concise human-readable error message from a PayPal error response.
	 *
	 * @param array<string, mixed> $decoded
	 */
	public static function extractErrorMessage(array $decoded, int $httpStatus, string $fallback): string
	{
		$details = is_array($decoded['details'] ?? null) ? $decoded['details'] : [];
		$firstDetail = is_array($details[0] ?? null) ? $details[0] : [];
		$issue = trim((string) ($firstDetail['issue'] ?? ($decoded['name'] ?? ($decoded['error'] ?? ''))));
		$desc = trim((string) ($firstDetail['description'] ?? ($decoded['message'] ?? ($decoded['error_description'] ?? ''))));
		$debugId = trim((string) ($decoded['debug_id'] ?? ''));

		$core = $desc !== '' ? $desc : $fallback;
		if ($issue !== '') {
			$core = "[{$issue}] {$core}";
		}
		if ($debugId !== '') {
			$core .= " (debug_id: {$debugId})";
		}

		return sprintf('PayPal API error (HTTP %d): %s', $httpStatus, $core);
	}

	/**
	 * @return array<string, mixed>
	 * @throws WireException
	 */
	private function decodeJsonObject(string $rawBody, bool $strict = false): array
	{
		if (trim($rawBody) === '') {
			return [];
		}
		try {
			$decoded = json_decode($rawBody, true, 64, JSON_THROW_ON_ERROR);
			if (!is_array($decoded)) {
				if ($strict) {
					throw new WireException('PayPal API returned a non-object JSON payload.');
				}

				return [];
			}

			return $decoded;
		} catch (\JsonException $e) {
			if ($strict) {
				throw new WireException('PayPal API returned malformed JSON: ' . $e->getMessage(), 0, $e);
			}

			return [];
		}
	}

	private function now(): int
	{
		return $this->clock !== null ? ($this->clock)() : time();
	}
}
