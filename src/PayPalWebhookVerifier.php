<?php

declare(strict_types=1);

namespace Totoglu\PaymentsPayPal;

use ProcessWire\WireException;

/**
 * Verifies inbound PayPal REST webhooks via required transmission headers, cert-URL host pinning,
 * timestamp replay tolerance, and the official `POST /v1/notifications/verify-webhook-signature` API.
 */
final class PayPalWebhookVerifier
{
	public const int DEFAULT_TOLERANCE_SECONDS = 300;
	public const int MAX_PAYLOAD_BYTES = 1_048_576;

	/** @var ?\Closure(): int */
	private readonly ?\Closure $clock;

	/**
	 * @param ?callable(): int $clock
	 */
	public function __construct(
		private readonly PayPalHttpClient $client,
		?callable $clock = null,
	) {
		$this->clock = $clock !== null ? \Closure::fromCallable($clock) : null;
	}

	/**
	 * Verify transmission headers, replay tolerance, and cryptographic signature via PayPal API.
	 *
	 * @param array<string, string> $headers
	 * @param array<string, mixed> $gatewayConfig
	 * @return array<string, mixed> Decoded PayPal webhook event payload
	 * @throws WireException
	 */
	public function verify(string $rawBody, array $headers, array $gatewayConfig): array
	{
		$webhookId = trim((string) ($gatewayConfig['webhook_id'] ?? ''));
		if ($webhookId === '') {
			throw new WireException('PayPal webhook_id is not configured.');
		}

		$norm = [];
		foreach ($headers as $k => $v) {
			$norm[strtolower(trim((string) $k))] = trim((string) $v);
		}

		$transmissionId = $norm['paypal-transmission-id'] ?? '';
		$transmissionTime = $norm['paypal-transmission-time'] ?? '';
		$certUrl = $norm['paypal-cert-url'] ?? '';
		$authAlgo = $norm['paypal-auth-algo'] ?? '';
		$transmissionSig = $norm['paypal-transmission-sig'] ?? '';

		if (
			$transmissionId === ''
			|| $transmissionTime === ''
			|| $certUrl === ''
			|| $authAlgo === ''
			|| $transmissionSig === ''
		) {
			throw new WireException('Missing required PayPal webhook transmission headers.');
		}

		self::assertValidCertUrl($certUrl);

		$rawTolerance = $gatewayConfig['webhook_tolerance_seconds'] ?? null;
		$tolerance = ($rawTolerance === null || $rawTolerance === '' || (int) $rawTolerance <= 0)
			? self::DEFAULT_TOLERANCE_SECONDS
			: (int) $rawTolerance;

		if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?(?:Z|[+-]\d{2}:\d{2})$/', $transmissionTime) !== 1) {
			throw new WireException('Invalid PayPal-Transmission-Time header.');
		}
		try {
			$ts = (new \DateTimeImmutable($transmissionTime))->getTimestamp();
		} catch (\Throwable) {
			throw new WireException('Invalid PayPal-Transmission-Time header.');
		}
		if (abs($this->now() - $ts) > $tolerance) {
			throw new WireException('PayPal webhook transmission timestamp exceeds allowed replay tolerance.');
		}

		if (trim($rawBody) === '') {
			throw new WireException('PayPal webhook JSON payload cannot be empty.');
		}
		if (strlen($rawBody) > self::MAX_PAYLOAD_BYTES) {
			throw new WireException('PayPal webhook payload exceeds maximum allowed size.');
		}

		try {
			$eventObject = json_decode($rawBody, false, 64, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			throw new WireException('Malformed PayPal webhook JSON payload: ' . $e->getMessage(), 0, $e);
		}
		if (!$eventObject instanceof \stdClass) {
			throw new WireException('PayPal webhook JSON payload must decode to an object.');
		}

		$verification = $this->client->request(
			'POST',
			'/v1/notifications/verify-webhook-signature',
			$gatewayConfig,
			[
				'auth_algo' => $authAlgo,
				'cert_url' => $certUrl,
				'transmission_id' => $transmissionId,
				'transmission_sig' => $transmissionSig,
				'transmission_time' => $transmissionTime,
				'webhook_id' => $webhookId,
				'webhook_event' => $eventObject,
			]
		);

		$status = strtoupper(trim((string) ($verification['verification_status'] ?? '')));
		if ($status !== 'SUCCESS') {
			throw new WireException('PayPal webhook signature verification failed.');
		}

		try {
			$decoded = json_decode($rawBody, true, 64, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			throw new WireException('Malformed PayPal webhook JSON payload: ' . $e->getMessage(), 0, $e);
		}
		if (!is_array($decoded)) {
			throw new WireException('PayPal webhook JSON payload must decode to an object.');
		}

		return $decoded;
	}

	/**
	 * Ensure `PAYPAL-CERT-URL` points strictly to HTTPS on `paypal.com` or `*.paypal.com`.
	 *
	 * @throws WireException
	 */
	public static function assertValidCertUrl(string $certUrl): void
	{
		$clean = trim($certUrl);
		if ($clean === '' || preg_match('/[\x00-\x1F\x7F]/', $clean) === 1) {
			throw new WireException('Invalid PayPal-Cert-Url header.');
		}
		$parts = parse_url($clean);
		if (!is_array($parts)) {
			throw new WireException('Invalid PayPal-Cert-Url header.');
		}
		$scheme = strtolower((string) ($parts['scheme'] ?? ''));
		$host = strtolower(trim((string) ($parts['host'] ?? '')));
		$path = (string) ($parts['path'] ?? '');
		$isValidHostname = preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/', $host) === 1;
		$isValidHost = $isValidHostname && ($host === 'paypal.com' || str_ends_with($host, '.paypal.com'));
		$decodedPath = rawurldecode($path);
		$certSuffix = substr($decodedPath, strlen('/v1/notifications/certs/'));
		if (
			$scheme !== 'https'
			|| !$isValidHost
			|| isset($parts['user'])
			|| isset($parts['pass'])
			|| isset($parts['query'])
			|| isset($parts['fragment'])
			|| (isset($parts['port']) && (int) $parts['port'] !== 443)
			|| !str_starts_with($path, '/v1/notifications/certs/')
			|| !str_starts_with($decodedPath, '/v1/notifications/certs/')
			|| $certSuffix === ''
			|| str_contains($path, '..')
			|| str_contains($path, '\\')
			|| str_contains($decodedPath, '..')
			|| str_contains($decodedPath, '\\')
		) {
			throw new WireException('PayPal-Cert-Url must be an HTTPS URL hosted on paypal.com under /v1/notifications/certs/.');
		}
	}

	private function now(): int
	{
		return $this->clock !== null ? ($this->clock)() : time();
	}
}
