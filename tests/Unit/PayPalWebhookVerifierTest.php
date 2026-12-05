<?php // __(file-not-translatable)

declare(strict_types=1);

use ProcessWire\WireException;
use Totoglu\Payments\Contract\HttpTransportInterface;
use Totoglu\Payments\Domain\HttpResponse;
use Totoglu\PaymentsPayPal\PayPalHttpClient;
use Totoglu\PaymentsPayPal\PayPalWebhookVerifier;

require_once dirname(__DIR__) . '/bootstrap.php';

final class FakePayPalUnitTransport implements HttpTransportInterface
{
	/** @var list<array{method: string, url: string, headers: array<string, string>, body: string}> */
	public array $requests = [];

	/** @var list<HttpResponse> */
	private array $queue = [];

	/**
	 * @param array<string, mixed> $json
	 */
	public function pushJson(int $status, array $json): self
	{
		$this->queue[] = new HttpResponse(
			statusCode: $status,
			body: (string) json_encode($json, JSON_THROW_ON_ERROR),
			headers: ['content-type' => 'application/json'],
		);

		return $this;
	}

	public function request(
		string $method,
		string $url,
		array $headers = [],
		string $body = '',
		int $timeoutSeconds = 15,
	): HttpResponse {
		$this->requests[] = [
			'method' => $method,
			'url' => $url,
			'headers' => $headers,
			'body' => $body,
		];

		if ($this->queue === []) {
			throw new \RuntimeException("Unexpected HTTP request: {$method} {$url}");
		}

		return array_shift($this->queue);
	}
}

describe('PayPalHttpClient and PayPalWebhookVerifier', function (): void {
	it('caches OAuth 2.0 access tokens across requests and enforces HTTPS base URLs', function (): void {
		$now = 1_750_000_000;
		$transport = new FakePayPalUnitTransport();
		$client = new PayPalHttpClient($transport, static function () use (&$now): int {
			return $now;
		});

		$config = [
			'client_id' => 'cid_test_1',
			'client_secret' => 'csec_test_1',
			'test_mode' => true,
		];

		$transport
			->pushJson(200, ['access_token' => 'tok_cached_1', 'expires_in' => 3600])
			->pushJson(200, ['id' => 'ORD-1'])
			->pushJson(200, ['id' => 'ORD-2']);

		$r1 = $client->request('GET', '/v2/checkout/orders/ORD-1', $config);
		$r2 = $client->request('GET', '/v2/checkout/orders/ORD-2', $config);

		expect($r1['id'])->toBe('ORD-1')
			->and($r2['id'])->toBe('ORD-2')
			->and($transport->requests)->toHaveCount(3)
			->and($transport->requests[0]['url'])->toBe('https://api-m.sandbox.paypal.com/v1/oauth2/token')
			->and($transport->requests[1]['headers']['Authorization'])->toBe('Bearer tok_cached_1')
			->and($transport->requests[2]['headers']['Authorization'])->toBe('Bearer tok_cached_1');

		expect(static fn () => PayPalHttpClient::validateBaseUrl('http://api-m.sandbox.paypal.com'))
			->toThrow(WireException::class);
		expect(static fn () => PayPalHttpClient::validateBaseUrl('https://user:pass@api-m.sandbox.paypal.com'))
			->toThrow(WireException::class);
	});

	it('verifies valid PayPal webhook signatures and rejects spoofed cert URLs, replays, and failed verifications', function (): void {
		$now = 1_750_000_000;
		$nowIso = gmdate('Y-m-d\TH:i:s\Z', $now);

		$transport = new FakePayPalUnitTransport();
		$client = new PayPalHttpClient($transport, static fn (): int => $now);
		$verifier = new PayPalWebhookVerifier($client, static fn (): int => $now);

		$config = [
			'client_id' => 'cid_wh',
			'client_secret' => 'csec_wh',
			'webhook_id' => 'WH-TEST-123',
			'webhook_tolerance_seconds' => 300,
			'test_mode' => true,
		];

		$rawBody = (string) json_encode(['id' => 'WH-EVT-1', 'event_type' => 'PAYMENT.CAPTURE.COMPLETED']);
		$validHeaders = [
			'PAYPAL-TRANSMISSION-ID' => 'trans-001',
			'PAYPAL-TRANSMISSION-TIME' => $nowIso,
			'PAYPAL-CERT-URL' => 'https://api.sandbox.paypal.com/v1/notifications/certs/CERT-1',
			'PAYPAL-AUTH-ALGO' => 'SHA256withRSA',
			'PAYPAL-TRANSMISSION-SIG' => 'base64sig==',
		];

		// 1. Valid verification succeeds
		$transport
			->pushJson(200, ['access_token' => 'tok_wh', 'expires_in' => 3600])
			->pushJson(200, ['verification_status' => 'SUCCESS']);
		$decoded = $verifier->verify($rawBody, $validHeaders, $config);
		expect($decoded['id'])->toBe('WH-EVT-1');

		// 2. Spoofed cert URL rejected before HTTP call
		$spoofHeaders = $validHeaders;
		$spoofHeaders['PAYPAL-CERT-URL'] = 'https://evil.example.com/cert.pem';
		expect(static fn () => $verifier->verify($rawBody, $spoofHeaders, $config))
			->toThrow(WireException::class);

		// 3. Stale timestamp beyond tolerance rejected
		$oldHeaders = $validHeaders;
		$oldHeaders['PAYPAL-TRANSMISSION-TIME'] = gmdate('Y-m-d\TH:i:s\Z', $now - 600);
		expect(static fn () => $verifier->verify($rawBody, $oldHeaders, $config))
			->toThrow(WireException::class);

		// 4. FAILURE status from PayPal verify API rejected
		$transport->pushJson(200, ['verification_status' => 'FAILURE']);
		expect(static fn () => $verifier->verify($rawBody, $validHeaders, $config))
			->toThrow(WireException::class);
	});
});
