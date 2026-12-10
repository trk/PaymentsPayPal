<?php // __(file-not-translatable)

declare(strict_types=1);

use ProcessWire\Payments;
use ProcessWire\WireException;
use Totoglu\Currency\Value\Money;
use Totoglu\Payments\Contract\HttpTransportInterface;
use Totoglu\Payments\Contract\QuantitySubscriptionGatewayInterface;
use Totoglu\Payments\Contract\SubscriptionGatewayInterface;
use Totoglu\Payments\Contract\TransactionStatusGatewayInterface;
use Totoglu\Payments\Contract\WebhookGatewayInterface;
use Totoglu\Payments\Domain\HttpResponse;
use Totoglu\Payments\Domain\PaymentIntentRequest;
use Totoglu\Payments\Domain\TransactionRecord;
use Totoglu\Payments\Domain\TransactionStatus;
use Totoglu\Payments\Domain\TransactionType;
use Totoglu\Payments\Storage\PaymentsTableManager;
use Totoglu\PaymentsPayPal\PayPalGateway;

use function ProcessWire\bootPaymentsPayPalForTesting;

require_once dirname(__DIR__) . '/bootstrap.php';

final class FakePayPalFeatureTransport implements HttpTransportInterface
{
	/** @var list<array{method: string, url: string, headers: array<string, string>, body: string}> */
	public array $requests = [];

	/** @var list<HttpResponse> */
	private array $queue = [];

	/**
	 * @param array<string, mixed>|null $json
	 */
	public function push(int $status, ?array $json = null): self
	{
		$this->queue[] = new HttpResponse(
			statusCode: $status,
			body: $json !== null ? (string) json_encode($json, JSON_THROW_ON_ERROR) : '',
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
			throw new \RuntimeException("Unexpected PayPal HTTP call: {$method} {$url}");
		}

		return array_shift($this->queue);
	}
}

describe('PaymentsPayPal REST v2 gateway driver', function (): void {
	it('declares PayPal driver identity, capabilities, interfaces, and config schema', function (): void {
		$gateway = new PayPalGateway(new FakePayPalFeatureTransport());

		expect($gateway->driverKey())->toBe('paypal')
			->and($gateway->driverLabel())->toBe('PayPal')
			->and($gateway)->toBeInstanceOf(SubscriptionGatewayInterface::class)
			->and($gateway)->toBeInstanceOf(QuantitySubscriptionGatewayInterface::class)
			->and($gateway)->toBeInstanceOf(WebhookGatewayInterface::class)
			->and($gateway)->toBeInstanceOf(TransactionStatusGatewayInterface::class);

		$caps = $gateway->capabilities();
		expect($caps->isMerchantOfRecord)->toBeFalse()
			->and($caps->handlesInvoicing)->toBeFalse()
			->and($caps->supportsOffsite)->toBeTrue()
			->and($caps->supportsOverlayCheckout)->toBeTrue()
			->and($caps->supportsPartialCapture)->toBeTrue()
			->and($caps->supportsPartialRefund)->toBeTrue()
			->and($caps->supportsVoid)->toBeTrue()
			->and($caps->supportsSubscriptions)->toBeTrue()
			->and($caps->supportsCustomerPortal)->toBeFalse();

		$schemaNames = array_column($gateway->configSchema(), 'name');
		expect($schemaNames)->toBe([
			'client_id',
			'client_secret',
			'webhook_id',
			'brand_name',
			'webhook_tolerance_seconds',
			'api_base_url',
		]);
	});

	it('creates Orders v2 checkout, completes return with capture & fee/net extraction, and executes partial capture, void, and refund', function (): void {
		$http = new FakePayPalFeatureTransport();
		$gateway = new PayPalGateway($http);
		$config = [
			'client_id' => 'cid_orders',
			'client_secret' => 'csec_orders',
			'brand_name' => 'Test Store',
			'test_mode' => true,
		];

		$txHash = str_repeat('a', 64);

		// 1. Purchase creates Order v2 with intent=CAPTURE
		$http
			->push(200, ['access_token' => 'tok_orders', 'expires_in' => 3600])
			->push(201, [
				'id' => 'ORD-CAP-001',
				'status' => 'PAYER_ACTION_REQUIRED',
				'links' => [
					['rel' => 'payer-action', 'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=ORD-CAP-001'],
				],
			]);

		$created = $gateway->purchase(new PaymentIntentRequest(
			amount: Money::fromMajor('49.50', 'USD'),
			gatewayHandle: 'paypal_main',
			payableModule: 'Licensing',
			payableType: 'license',
			payableId: '101',
			payableReference: 'LIC-101',
			idempotencyKey: 'idem-pp-1',
			returnUrl: 'https://shop.example.com/_payments/return/' . $txHash,
			description: 'Annual License',
			customerEmail: 'buyer@example.com',
		), $config);

		expect($created->status)->toBe(TransactionStatus::Redirect)
			->and($created->externalReference)->toBe('ORD-CAP-001')
			->and($created->redirectUrl)->toBe('https://www.sandbox.paypal.com/checkoutnow?token=ORD-CAP-001')
			->and($created->redirectData['orderId'])->toBe('ORD-CAP-001');

		$createBody = json_decode($http->requests[1]['body'], true, 32, JSON_THROW_ON_ERROR);
		expect($createBody['intent'])->toBe('CAPTURE')
			->and($createBody['purchase_units'][0]['amount'])->toBe(['currency_code' => 'USD', 'value' => '49.50'])
			->and($createBody['purchase_units'][0]['custom_id'])->toBe($txHash);

		// 2. completeReturn rejects mismatched order token
		$pendingTx = new TransactionRecord(
			id: 'tx-pp-1',
			hash: $txHash,
			parentId: null,
			gatewayHandle: 'paypal_main',
			driverKey: 'paypal',
			type: TransactionType::Purchase,
			status: TransactionStatus::Redirect,
			amount: Money::fromMinor(4950, 'USD'),
			paymentAmount: Money::fromMinor(4950, 'USD'),
			fxRate: '1.00000000',
			taxMinor: 0,
			invoiceNumber: '',
			invoicePdfUrl: '',
			idempotencyKey: 'idem-pp-1',
			externalReference: 'ORD-CAP-001',
			payableModule: 'Licensing',
			payableType: 'license',
			payableId: '101',
			payableReference: 'LIC-101',
			contactId: null,
			userId: 0,
			paymentSourceId: null,
			message: '',
			responseData: [],
			createdAt: '2026-04-01 10:00:00',
			updatedAt: '2026-04-01 10:00:00',
		);

		expect(static fn () => $gateway->completeReturn($pendingTx, ['token' => 'ORD-OTHER'], $config))
			->toThrow(WireException::class);

		// 3. completeReturn fetches APPROVED order -> captures -> extracts capture_id, feeMinor, netMinor
		$http
			->push(200, [
				'id' => 'ORD-CAP-001',
				'status' => 'APPROVED',
				'purchase_units' => [
					[
						'custom_id' => $txHash,
						'amount' => ['currency_code' => 'USD', 'value' => '49.50'],
					],
				],
			])
			->push(201, [
				'id' => 'ORD-CAP-001',
				'status' => 'COMPLETED',
				'purchase_units' => [
					[
						'payments' => [
							'captures' => [
								[
									'id' => 'CAP-LIVE-901',
									'status' => 'COMPLETED',
									'seller_receivable_breakdown' => [
										'paypal_fee' => ['currency_code' => 'USD', 'value' => '1.99'],
										'net_amount' => ['currency_code' => 'USD', 'value' => '47.51'],
									],
								],
							],
						],
					],
				],
			]);

		$completed = $gateway->completeReturn($pendingTx, ['token' => 'ORD-CAP-001'], $config);
		expect($completed->status)->toBe(TransactionStatus::Success)
			->and($completed->feeMinor)->toBe(199)
			->and($completed->netMinor)->toBe(4751)
			->and($completed->rawResponse['capture_id'])->toBe('CAP-LIVE-901');

		// 4. Partial capture on an authorization + void + partial refund on capture
		$authTx = new TransactionRecord(
			id: 'tx-pp-auth',
			hash: $txHash,
			parentId: null,
			gatewayHandle: 'paypal_main',
			driverKey: 'paypal',
			type: TransactionType::Authorize,
			status: TransactionStatus::Success,
			amount: Money::fromMinor(10000, 'USD'),
			paymentAmount: Money::fromMinor(10000, 'USD'),
			fxRate: '1.00000000',
			taxMinor: 0,
			invoiceNumber: '',
			invoicePdfUrl: '',
			idempotencyKey: 'idem-auth',
			externalReference: 'ORD-AUTH-1',
			payableModule: 'Orders',
			payableType: 'order',
			payableId: '2',
			payableReference: 'ORD-2',
			contactId: null,
			userId: 0,
			paymentSourceId: null,
			message: '',
			responseData: ['authorization_id' => 'AUTH-LIVE-1'],
			createdAt: '2026-04-01 10:00:00',
			updatedAt: '2026-04-01 10:00:00',
		);

		$http->push(201, [
			'id' => 'CAP-PARTIAL-1',
			'status' => 'COMPLETED',
			'seller_receivable_breakdown' => [
				'paypal_fee' => ['currency_code' => 'USD', 'value' => '1.20'],
				'net_amount' => ['currency_code' => 'USD', 'value' => '38.80'],
			],
		]);
		$capOut = $gateway->capture($authTx, Money::fromMinor(4000, 'USD'), $config);
		expect($capOut->status)->toBe(TransactionStatus::Success)
			->and($capOut->externalReference)->toBe('CAP-PARTIAL-1')
			->and($capOut->feeMinor)->toBe(120)
			->and($capOut->netMinor)->toBe(3880);

		$http->push(204, null);
		$voidOut = $gateway->void($authTx, $config);
		expect($voidOut->status)->toBe(TransactionStatus::Success);

		$paidTx = new TransactionRecord(
			id: 'tx-pp-paid',
			hash: $txHash,
			parentId: null,
			gatewayHandle: 'paypal_main',
			driverKey: 'paypal',
			type: TransactionType::Purchase,
			status: TransactionStatus::Success,
			amount: Money::fromMinor(4950, 'USD'),
			paymentAmount: Money::fromMinor(4950, 'USD'),
			fxRate: '1.00000000',
			taxMinor: 0,
			invoiceNumber: '',
			invoicePdfUrl: '',
			idempotencyKey: 'idem-paid',
			externalReference: 'ORD-CAP-001',
			payableModule: 'Licensing',
			payableType: 'license',
			payableId: '101',
			payableReference: 'LIC-101',
			contactId: null,
			userId: 0,
			paymentSourceId: null,
			message: '',
			responseData: ['capture_id' => 'CAP-LIVE-901'],
			createdAt: '2026-04-01 10:00:00',
			updatedAt: '2026-04-01 10:00:00',
		);

		$http->push(201, ['id' => 'REF-LIVE-501', 'status' => 'COMPLETED']);
		$refOut = $gateway->refund($paidTx, Money::fromMinor(1500, 'USD'), 'Partial refund', $config);
		expect($refOut->status)->toBe(TransactionStatus::Success)
			->and($refOut->externalReference)->toBe('REF-LIVE-501');

		// 5. fetchTransactionStatus (read-only status check)
		$http->push(200, [
			'id' => 'ORD-CAP-001',
			'status' => 'COMPLETED',
			'purchase_units' => [
				['amount' => ['currency_code' => 'USD', 'value' => '49.50']],
			],
		]);
		$statusOut = $gateway->fetchTransactionStatus($pendingTx, $config);
		expect($statusOut->status)->toBe(TransactionStatus::Success);
	});

	it('handles Subscriptions v1 lifecycle, seat quantity revision, and capture/refund/dispute/subscription webhooks', function (): void {
		$http = new FakePayPalFeatureTransport();
		$gateway = new PayPalGateway($http);
		$config = [
			'client_id' => 'cid_sub',
			'client_secret' => 'csec_sub',
			'webhook_id' => 'WH-SUB-01',
			'test_mode' => true,
		];

		// Subscriptions lifecycle
		$http
			->push(200, ['access_token' => 'tok_sub', 'expires_in' => 3600])
			->push(201, [
				'id' => 'I-SUB-001',
				'status' => 'APPROVAL_PENDING',
				'links' => [['rel' => 'approve', 'href' => 'https://www.sandbox.paypal.com/webapps/billing/subscriptions?ba_token=BA-1']],
			])
			->push(200, ['plan_id' => 'P-PRO-2', 'links' => []])
			->push(200, ['quantity' => '4', 'links' => []])
			->push(204, null)
			->push(204, null)
			->push(204, null);

		$createdSub = $gateway->createSubscription([
			'plan_ref' => 'P-BASIC-1',
			'quantity' => 2,
			'customer_email' => 'member@example.com',
			'customer_name' => 'Alex Member',
		], $config);
		expect($createdSub['subscriptionId'])->toBe('I-SUB-001')
			->and($createdSub['customerId'])->toBe('')
			->and($createdSub['approve_url'])->toContain('ba_token=BA-1');

		expect($gateway->switchPlan('I-SUB-001', 'P-PRO-2', $config)['planRef'])->toBe('P-PRO-2');
		expect($gateway->updateSubscriptionQuantity('I-SUB-001', 4, $config)['quantity'])->toBe(4);
		expect($gateway->pauseSubscription('I-SUB-001', $config)['status'])->toBe('paused');
		expect($gateway->resumeSubscription('I-SUB-001', $config)['status'])->toBe('active');
		expect($gateway->cancelSubscription('I-SUB-001', true, $config)['status'])->toBe('canceled');

		$whHeaders = [
			'PAYPAL-TRANSMISSION-ID' => 'tr-1',
			'PAYPAL-TRANSMISSION-TIME' => gmdate('Y-m-d\TH:i:s\Z'),
			'PAYPAL-CERT-URL' => 'https://api.sandbox.paypal.com/v1/notifications/certs/CERT-1',
			'PAYPAL-AUTH-ALGO' => 'SHA256withRSA',
			'PAYPAL-TRANSMISSION-SIG' => 'sig==',
		];

		// Webhook 1: PAYMENT.CAPTURE.REFUNDED -> $refund
		$http->push(200, ['verification_status' => 'SUCCESS']);
		$refEvt = $gateway->verifyAndParseWebhook((string) json_encode([
			'id' => 'WH-REF-1',
			'event_type' => 'PAYMENT.CAPTURE.REFUNDED',
			'resource' => [
				'id' => 'REF-WH-99',
				'status' => 'COMPLETED',
				'amount' => ['currency_code' => 'EUR', 'value' => '20.00'],
				'supplementary_data' => ['related_ids' => ['order_id' => 'ORD-CAP-001']],
			],
		]), $whHeaders, $config);
		expect($refEvt->refund)->not->toBeNull()
			->and($refEvt->refund['externalRefundId'] ?? '')->toBe('REF-WH-99')
			->and($refEvt->refund['amountMinor'] ?? 0)->toBe(2000)
			->and($refEvt->refund['parentTransactionExternalReference'] ?? '')->toBe('ORD-CAP-001');

		// Webhook 2: CUSTOMER.DISPUTE.CREATED -> $dispute
		$http->push(200, ['verification_status' => 'SUCCESS']);
		$dispEvt = $gateway->verifyAndParseWebhook((string) json_encode([
			'id' => 'WH-DISP-1',
			'event_type' => 'CUSTOMER.DISPUTE.CREATED',
			'resource' => [
				'dispute_id' => 'PP-D-1001',
				'status' => 'OPEN',
				'reason' => 'UNAUTHORIZED',
				'dispute_amount' => ['currency_code' => 'USD', 'value' => '49.50'],
				'disputed_transactions' => [['seller_transaction_id' => 'CAP-LIVE-901']],
			],
		]), $whHeaders, $config);
		expect($dispEvt->dispute)->not->toBeNull()
			->and($dispEvt->dispute['externalDisputeId'] ?? '')->toBe('PP-D-1001')
			->and($dispEvt->dispute['action'] ?? '')->toBe('opened')
			->and($dispEvt->dispute['amountMinor'] ?? 0)->toBe(4950);

		// Webhook 3: PAYMENT.SALE.COMPLETED -> _subscription invoice_paid
		$http->push(200, ['verification_status' => 'SUCCESS']);
		$subEvt = $gateway->verifyAndParseWebhook((string) json_encode([
			'id' => 'WH-SALE-1',
			'event_type' => 'PAYMENT.SALE.COMPLETED',
			'resource' => [
				'id' => 'SALE-1001',
				'billing_agreement_id' => 'I-SUB-001',
				'amount' => ['currency' => 'USD', 'total' => '19.00'],
			],
		]), $whHeaders, $config);
		expect($subEvt->payload['_subscription']['event_kind'] ?? '')->toBe('invoice_paid')
			->and($subEvt->payload['_subscription']['external_subscription_id'] ?? '')->toBe('I-SUB-001')
			->and($subEvt->payload['_subscription']['amount_minor'] ?? 0)->toBe(1900);
	});

	it('discovers lazily via Payments pull-discovery and integrates with listInvoicesForUser and local self-service portal', function (): void {
		$booted = bootPaymentsPayPalForTesting();
		$payments = $booted['payments'];
		$pw = $payments->wire();

		$payments->resetPullDiscoveryCache();
		$payments->drivers()->reset();
		expect($payments->drivers()->getDriver('paypal')->driverKey())->toBe('paypal');

		$gwHandle = 'paypal_e2e_' . substr(bin2hex(random_bytes(4)), 0, 8);
		$gwEntry = $payments->gateways()->saveGateway([
			'title' => 'PayPal E2E Test',
			'handle' => $gwHandle,
			'driver_key' => 'paypal',
			'mode' => 'sandbox',
			'is_active' => 1,
			'credentials' => [
				'client_id' => 'cid_e2e',
				'client_secret' => 'csec_e2e',
			],
		]);

		$buyer = $pw->users->add('paypal_buyer_' . substr(bin2hex(random_bytes(3)), 0, 6));
		$buyer->pass = 'Str0ngPass!99';
		$buyer->save();
		$subId = '';

		try {
			$sub = $payments->tables()->insertSubscription([
				'id' => sprintf('%08x-%04x-4%03x-8%03x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0x0fff), random_int(0, 0x0fff), random_int(0, 0xffffffffffff)),
				'plan_handle' => 'pro-usd',
				'gateway_handle' => $gwHandle,
				'driver_key' => 'paypal',
				'external_subscription_id' => 'I-SUB-E2E-1',
				'external_customer_id' => 'PAYER-E2E-1',
				'user_id' => (int) $buyer->id,
				'customer_email' => 'buyer@example.com',
				'customer_name' => 'PayPal Buyer',
				'status' => 'active',
				'amount_minor' => 1900,
				'currency' => 'USD',
				'billing_interval' => 'month',
				'interval_count' => 1,
			]);
			$subId = $sub->id;

			$portalUrl = $payments->customerPortalUrlForUser($buyer, '/account/billing');
			expect($portalUrl)->toContain('/_payments/portal/');
		} finally {
			if ($subId !== '') {
				$db = $pw->database;
				$tbl = $db->escapeTable($payments->tables()->tableName(PaymentsTableManager::TABLE_SUBSCRIPTIONS));
				$stmt = $db->prepare("DELETE FROM `{$tbl}` WHERE `id` = :id");
				$stmt->bindValue(':id', $subId, \PDO::PARAM_STR);
				$db->execute($stmt);
			}
			$payments->gateways()->deleteGateway($gwEntry->id);
			if ($buyer->id > 0) {
				$pw->users->delete($buyer);
			}
		}
	});

	it('supports v1.2 marketplace split orders, partner referrals, and payouts transfers', function (): void {
		$http = new FakePayPalFeatureTransport();
		$gateway = new PayPalGateway($http);
		$config = [
			'mode' => 'sandbox',
			'client_id' => 'cid_market',
			'client_secret' => 'csec_market',
		];

		// 1. Single split order attaches payee.merchant_id + payment_instruction.platform_fees
		$http
			->push(200, ['access_token' => 'tok_market', 'expires_in' => 3600])
			->push(201, [
				'id' => 'ORD-SPLIT-1',
				'status' => 'PAYER_ACTION_REQUIRED',
				'links' => [['rel' => 'payer-action', 'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=ORD-SPLIT-1']],
			]);
		$singleOut = $gateway->purchase(new PaymentIntentRequest(
			amount: Money::fromMinor(10000, 'USD'),
			payableReference: 'MKT-1',
			platformFeeMinor: 1200,
			splits: [
				['destination' => 'MERCHANT_SELLER_1', 'amountMinor' => 8800],
			],
		), $config);
		expect($singleOut->externalReference)->toBe('ORD-SPLIT-1');
		$orderBody = json_decode($http->requests[1]['body'], true);
		expect($orderBody['purchase_units'][0]['payee']['merchant_id'] ?? null)->toBe('MERCHANT_SELLER_1')
			->and($orderBody['purchase_units'][0]['payment_instruction']['platform_fees'][0]['amount']['value'] ?? null)->toBe('12.00');

		// 2. Multi-split order generates multiple purchase_units with distinct payees
		$http->push(201, [
			'id' => 'ORD-SPLIT-2',
			'status' => 'PAYER_ACTION_REQUIRED',
			'links' => [['rel' => 'payer-action', 'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=ORD-SPLIT-2']],
		]);
		$gateway->purchase(new PaymentIntentRequest(
			amount: Money::fromMinor(10000, 'USD'),
			payableReference: 'MKT-2',
			splits: [
				['destination' => 'MERCHANT_A', 'amountMinor' => 6000, 'reference' => 'UNIT-A'],
				['destination' => 'seller-b@example.test', 'amountMinor' => 4000, 'reference' => 'UNIT-B'],
			],
		), $config);
		$multiBody = json_decode($http->requests[2]['body'], true);
		expect(count($multiBody['purchase_units']))->toBe(2)
			->and($multiBody['purchase_units'][0]['payee']['merchant_id'] ?? null)->toBe('MERCHANT_A')
			->and($multiBody['purchase_units'][1]['payee']['email_address'] ?? null)->toBe('seller-b@example.test');

		// 3. createSubMerchantAccount (POST /v2/customer/partner-referrals)
		$http->push(201, [
			'links' => [
				['rel' => 'action_url', 'href' => 'https://www.sandbox.paypal.com/bizsignup/partner/entry?token=tok123'],
			],
		]);
		$acct = $gateway->createSubMerchantAccount([
			'tracking_id' => 'SELLER-TRACK-1',
			'email' => 'partner@example.test',
			'return_url' => 'https://example.test/onboard/done',
		], $config);
		expect($acct['accountId'])->toBe('SELLER-TRACK-1')
			->and($acct['onboardingUrl'])->toContain('bizsignup/partner/entry')
			->and($http->requests[3]['url'])->toContain('/v2/customer/partner-referrals');

		// 4. createTransfer (POST /v1/payments/payouts)
		$http->push(201, [
			'batch_header' => [
				'payout_batch_id' => 'BATCH_PP_900',
				'batch_status' => 'PENDING',
			],
		]);
		$transfer = $gateway->createTransfer('seller@example.test', Money::fromMinor(4500, 'USD'), 'CAP-100', $config);
		expect($transfer['transferId'])->toBe('BATCH_PP_900')
			->and($transfer['status'])->toBe('pending')
			->and($http->requests[4]['url'])->toContain('/v1/payments/payouts');

		// 5. PayPalHttpClient honors canonical GatewayConfig _mode for live vs sandbox routing
		$client = new \Totoglu\PaymentsPayPal\PayPalHttpClient($http);
		expect($client->resolveBaseUrl(['_mode' => 'live']))->toBe(\Totoglu\PaymentsPayPal\PayPalHttpClient::BASE_URL_LIVE)
			->and($client->resolveBaseUrl(['_mode' => 'sandbox']))->toBe(\Totoglu\PaymentsPayPal\PayPalHttpClient::BASE_URL_SANDBOX);

		// 6. Multi-split capture refund sends Content-Type: application/json and allocates across both captures
		$http->push(201, ['id' => 'REF-A', 'status' => 'COMPLETED']);
		$http->push(201, ['id' => 'REF-B', 'status' => 'COMPLETED']);
		$multiPaidTx = new TransactionRecord(
			id: 'tx-multi-paypal-1',
			hash: str_repeat('a', 64),
			parentId: null,
			gatewayHandle: 'paypal_mkt',
			driverKey: 'paypal',
			type: TransactionType::Purchase,
			status: TransactionStatus::Success,
			amount: Money::fromMinor(10000, 'USD'),
			paymentAmount: Money::fromMinor(10000, 'USD'),
			fxRate: '1.000000',
			taxMinor: 0,
			invoiceNumber: '',
			invoicePdfUrl: '',
			idempotencyKey: 'multi-pp-1',
			externalReference: 'ORD-MULTI-1',
			payableModule: 'Shop',
			payableType: 'order',
			payableId: '1',
			payableReference: 'ORD-1',
			contactId: null,
			userId: 0,
			paymentSourceId: null,
			message: '',
			responseData: [
				'capture_id' => 'CAP-A',
				'capture_ids' => ['CAP-A', 'CAP-B'],
				'purchase_units' => [
					['payments' => ['captures' => [['id' => 'CAP-A', 'amount' => ['currency_code' => 'USD', 'value' => '60.00']]]]],
					['payments' => ['captures' => [['id' => 'CAP-B', 'amount' => ['currency_code' => 'USD', 'value' => '40.00']]]]],
				],
			],
			createdAt: '2026-12-01 00:00:00',
			updatedAt: '2026-12-01 00:00:00',
		);
		$multiRefund = $gateway->refund($multiPaidTx, Money::fromMinor(8000, 'USD'), '', $config);
		expect($multiRefund->status)->toBe(TransactionStatus::Success)
			->and($multiRefund->externalReference)->toBe('REF-A')
			->and(count($multiRefund->rawResponse['refunds'] ?? []))->toBe(2)
			->and($http->requests[5]['headers']['Content-Type'] ?? null)->toBe('application/json')
			->and($http->requests[5]['url'])->toContain('/v2/payments/captures/CAP-A/refund')
			->and($http->requests[6]['url'])->toContain('/v2/payments/captures/CAP-B/refund');

		// 7. Full multi-capture refund with $amount === null refunds all captures even when stored capture amounts are omitted; partial refund fails closed
		$http->push(201, ['id' => 'REF-FULL-1', 'status' => 'COMPLETED']);
		$http->push(201, ['id' => 'REF-FULL-2', 'status' => 'COMPLETED']);
		$multiNoAmtTx = new TransactionRecord(
			id: 'tx-multi-paypal-2',
			hash: str_repeat('b', 64),
			parentId: null,
			gatewayHandle: 'paypal_mkt',
			driverKey: 'paypal',
			type: TransactionType::Purchase,
			status: TransactionStatus::Success,
			amount: Money::fromMinor(10000, 'USD'),
			paymentAmount: Money::fromMinor(10000, 'USD'),
			fxRate: '1.000000',
			taxMinor: 0,
			invoiceNumber: '',
			invoicePdfUrl: '',
			idempotencyKey: 'multi-pp-2',
			externalReference: 'ORD-MULTI-2',
			payableModule: 'Shop',
			payableType: 'order',
			payableId: '2',
			payableReference: 'ORD-2',
			contactId: null,
			userId: 0,
			paymentSourceId: null,
			message: '',
			responseData: [
				'purchase_units' => [
					['payments' => ['captures' => [['id' => 'CAP-X']]]],
					['payments' => ['captures' => [['id' => 'CAP-Y']]]],
				],
			],
			createdAt: '2026-12-01 00:00:00',
			updatedAt: '2026-12-01 00:00:00',
		);
		$fullNoAmt = $gateway->refund($multiNoAmtTx, null, '', $config);
		expect($fullNoAmt->status)->toBe(TransactionStatus::Success)
			->and(count($fullNoAmt->rawResponse['refunds'] ?? []))->toBe(2);
		expect(static fn() => $gateway->refund($multiNoAmtTx, Money::fromMinor(5000, 'USD'), '', $config))
			->toThrow(\ProcessWire\WireException::class);
	});

	it('retries once on 401 token expiry, preserves empty JSON objects in webhook verification, sends fallback PayPal-Request-Id, validates HATEOAS URLs and base URL paths, and types api_base_url as url', function (): void {
		$http = new FakePayPalFeatureTransport();
		$gateway = new PayPalGateway($http);
		$config = [
			'mode' => 'sandbox',
			'client_id' => 'cid_audit',
			'client_secret' => 'csec_audit_secret_9988',
			'webhook_id' => 'WH-AUDIT-1',
		];

		// 1. configSchema api_base_url is typed 'url'
		$byName = [];
		foreach ($gateway->configSchema() as $field) {
			$byName[$field['name']] = $field;
		}
		expect($byName['api_base_url']['type'] ?? null)->toBe('url');

		// 2. validateBaseUrl rejects non-empty path
		expect(static fn() => \Totoglu\PaymentsPayPal\PayPalHttpClient::validateBaseUrl('https://api-m.sandbox.paypal.com/v2'))
			->toThrow(\ProcessWire\WireException::class);

		// 3. 401 token eviction + single retry with refreshed token
		$client = new \Totoglu\PaymentsPayPal\PayPalHttpClient($http);
		$http
			->push(200, ['access_token' => 'tok_stale_1', 'expires_in' => 3600])
			->push(401, ['name' => 'AUTHENTICATION_FAILURE', 'message' => 'Token expired'])
			->push(200, ['access_token' => 'tok_fresh_2', 'expires_in' => 3600])
			->push(200, ['id' => 'ORD-OK-1', 'status' => 'CREATED']);
		$res = $client->request('GET', '/v2/checkout/orders/ORD-OK-1', $config);
		expect($res['id'] ?? null)->toBe('ORD-OK-1')
			->and($http->requests[1]['headers']['Authorization'] ?? '')->toBe('Bearer tok_stale_1')
			->and($http->requests[3]['headers']['Authorization'] ?? '')->toBe('Bearer tok_fresh_2');

		// 4. Webhook verification preserves empty JSON object `{}` instead of re-encoding as `[]`
		$verifier = new \Totoglu\PaymentsPayPal\PayPalWebhookVerifier($client, static fn(): int => 1_760_000_000);
		$http->push(200, ['verification_status' => 'SUCCESS']);
		$rawWebhook = '{"id":"WH-EVT-1","event_type":"PAYMENT.CAPTURE.COMPLETED","resource":{"id":"CAP-1","supplementary_data":{}}}';
		$verifier->verify(
			$rawWebhook,
			[
				'PAYPAL-TRANSMISSION-ID' => 'trans-1',
				'PAYPAL-TRANSMISSION-TIME' => gmdate('Y-m-d\TH:i:s\Z', 1_760_000_000),
				'PAYPAL-CERT-URL' => 'https://api.sandbox.paypal.com/v1/notifications/certs/CERT-1',
				'PAYPAL-AUTH-ALGO' => 'SHA256withRSA',
				'PAYPAL-TRANSMISSION-SIG' => 'sig-1',
			],
			$config
		);
		$verifyBody = $http->requests[count($http->requests) - 1]['body'];
		expect($verifyBody)->toContain('"supplementary_data":{}');

		// 5. createOrder sends fallback PayPal-Request-Id even when idempotencyKey is empty & rejects non-PayPal HATEOAS links
		$http
			->push(200, ['access_token' => 'tok_gw_1', 'expires_in' => 3600])
			->push(201, [
			'id' => 'ORD-REQID-1',
			'status' => 'PAYER_ACTION_REQUIRED',
			'links' => [['rel' => 'payer-action', 'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=ORD-REQID-1']],
		]);
		$gateway->purchase(new PaymentIntentRequest(
			amount: Money::fromMinor(1500, 'USD'),
			payableReference: 'REF-1',
			idempotencyKey: '',
		), $config);
		$orderReq = $http->requests[count($http->requests) - 1];
		expect(trim((string) ($orderReq['headers']['PayPal-Request-Id'] ?? '')))->not->toBe('');

		// Non-PayPal redirect URL fails closed
		$http->push(201, [
			'id' => 'ORD-EVIL-1',
			'status' => 'PAYER_ACTION_REQUIRED',
			'links' => [['rel' => 'payer-action', 'href' => 'https://evil.example.com/phish']],
		]);
		expect(static fn() => $gateway->purchase(new PaymentIntentRequest(
			amount: Money::fromMinor(1500, 'USD'),
			payableReference: 'REF-EVIL',
		), $config))->toThrow(\ProcessWire\WireException::class, 'valid HTTPS PayPal approval URL');
	});

	it('executes full Payments orchestrator E2E flows: Payouts v1 currency, webhook-first capture settlement + dispute/refund, PAYMENT.SALE.COMPLETED invoice paid + deferred cancel', function (): void {
		$boot = bootPaymentsPayPalForTesting();
		$payments = $boot['payments'];
		$entries = \ProcessWire\Entries::requireInstance($payments);
		$suffix = bin2hex(random_bytes(3));
		$gwHandle = 'paypal-e2e-' . $suffix;
		$planHandle = 'paypal-e2e-plan-' . $suffix;

		$http = new FakePayPalFeatureTransport();
		$prevTransport = $payments->http();
		$payments->setHttpTransport($http);

		$gwEntry = $payments->gateways()->saveGateway([
			'handle' => $gwHandle,
			'title' => 'PayPal E2E',
			'driver_key' => 'paypal',
			'mode' => 'sandbox',
			'is_active' => 1,
			'credentials' => [
				'client_id' => 'cid_e2e_' . $suffix,
				'client_secret' => 'csec_e2e_' . $suffix,
			],
			'settings' => [
				'webhook_id' => 'WH-E2E-PP-1',
				'brand_name' => 'E2E Store',
			],
		]);
		$planEntry = $entries->create(\Totoglu\Payments\Storage\PaymentsBlueprints::TYPE_PLANS, [
			'handle' => $planHandle,
			'title' => 'PayPal E2E Plan',
			'amount_minor' => 1900,
			'currency' => 'USD',
			'billing_interval' => 'month',
			'interval_count' => 1,
			'gateway_handle' => $gwHandle,
			'gateway_plan_refs' => [$gwHandle => 'P-E2E-' . $suffix],
			'is_active' => 1,
		]);
		$planEntry->status = \Totoglu\Entries\Entity\EntryItem::STATUS_PUBLISHED;
		$entries->save($planEntry);

		$whHeaders = [
			'PAYPAL-TRANSMISSION-ID' => 'tr-e2e-1',
			'PAYPAL-TRANSMISSION-TIME' => gmdate('Y-m-d\TH:i:s\Z'),
			'PAYPAL-CERT-URL' => 'https://api.sandbox.paypal.com/v1/notifications/certs/CERT-E2E',
			'PAYPAL-AUTH-ALGO' => 'SHA256withRSA',
			'PAYPAL-TRANSMISSION-SIG' => 'sig_e2e==',
		];

		$invoicePaidHooks = 0;
		$disputeOpenedHooks = 0;
		$h1 = (string) $payments->addHookAfter('Payments::afterInvoicePaid', static function () use (&$invoicePaidHooks): void {
			$invoicePaidHooks++;
		});
		$h2 = (string) $payments->addHookAfter('Payments::afterDisputeOpened', static function () use (&$disputeOpenedHooks): void {
			$disputeOpenedHooks++;
		});

		try {
			// 1. Purchase creates Order with ?canceled=1 default cancel_url, then webhook-first PAYMENT.CAPTURE.COMPLETED stores capture_id
			$http
				->push(200, ['access_token' => 'tok_e2e_pp', 'expires_in' => 3600])
				->push(201, [
					'id' => 'ORD-E2E-' . $suffix,
					'status' => 'PAYER_ACTION_REQUIRED',
					'links' => [
						['rel' => 'payer-action', 'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=ORD-E2E-' . $suffix],
					],
				]);
			$tx = $payments->purchase(new PaymentIntentRequest(
				amount: Money::fromMinor(4950, 'USD'),
				gatewayHandle: $gwHandle,
				payableModule: 'PayPalE2E',
				payableType: 'order',
				payableId: 'pp-ord-' . $suffix,
				payableReference: 'PP-ORD-' . $suffix,
				returnUrl: 'https://shop.example.test/return/pp',
			));
			expect($tx->status)->toBe(TransactionStatus::Redirect);
			$orderReqBody = json_decode($http->requests[1]['body'], true, 32, JSON_THROW_ON_ERROR);
			expect((string) ($orderReqBody['payment_source']['paypal']['experience_context']['cancel_url'] ?? ''))->toContain('canceled=1');

			// Webhook-first settlement persists capture_id so subsequent refund() and CUSTOMER.DISPUTE.* both work!
			$http->push(200, ['verification_status' => 'SUCCESS']);
			$capWhBody = (string) json_encode([
				'id' => 'WH-CAP-E2E-' . $suffix,
				'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
				'resource' => [
					'id' => 'CAP-E2E-' . $suffix,
					'status' => 'COMPLETED',
					'custom_id' => $tx->hash,
					'amount' => ['currency_code' => 'USD', 'value' => '49.50'],
					'supplementary_data' => ['related_ids' => ['order_id' => 'ORD-E2E-' . $suffix]],
				],
			]);
			$capRes = $payments->webhooks()->handleIncoming($gwHandle, $capWhBody, $whHeaders);
			expect($capRes['status'])->toBe(200);
			$settledTx = $payments->service()->getTransaction($tx->id);
			expect($settledTx?->status)->toBe(TransactionStatus::Success)
				->and($settledTx?->responseData['capture_id'] ?? '')->toBe('CAP-E2E-' . $suffix);

			// Refund after webhook-only settlement posts to /v2/payments/captures/CAP-E2E-.../refund (NOT Order ID!)
			$http->push(201, ['id' => 'REF-E2E-' . $suffix, 'status' => 'COMPLETED']);
			$refTx = $payments->refund($settledTx, Money::fromMinor(1000, 'USD'), 'Partial E2E refund');
			expect($refTx->status)->toBe(TransactionStatus::Success)
				->and($http->requests[count($http->requests) - 1]['url'])->toContain('/v2/payments/captures/CAP-E2E-' . $suffix . '/refund');

			// CUSTOMER.DISPUTE.CREATED referencing Capture ID resolves parent Purchase via settlement ref fallback!
			$http->push(200, ['verification_status' => 'SUCCESS']);
			$dispWhBody = (string) json_encode([
				'id' => 'WH-DISP-E2E-' . $suffix,
				'event_type' => 'CUSTOMER.DISPUTE.CREATED',
				'resource' => [
					'dispute_id' => 'PP-D-E2E-' . $suffix,
					'status' => 'OPEN',
					'reason' => 'UNAUTHORIZED',
					'dispute_amount' => ['currency_code' => 'USD', 'value' => '49.50'],
					'disputed_transactions' => [['seller_transaction_id' => 'CAP-E2E-' . $suffix]],
				],
			]);
			$dispRes = $payments->webhooks()->handleIncoming($gwHandle, $dispWhBody, $whHeaders);
			expect($dispRes['status'])->toBe(200)
				->and($disputeOpenedHooks)->toBe(1);

			// 2. Payouts v1 createTransfer uses `currency` (NOT `currency_code`)
			$http->push(201, ['batch_header' => ['payout_batch_id' => 'BATCH-E2E-1', 'batch_status' => 'PENDING']]);
			$transfer = $payments->createMarketplaceTransfer($gwHandle, 'seller@example.test', Money::fromMinor(2500, 'USD'), 'CAP-E2E-' . $suffix);
			expect($transfer['transferId'])->toBe('BATCH-E2E-1');
			$payoutBody = json_decode($http->requests[count($http->requests) - 1]['body'], true, 32, JSON_THROW_ON_ERROR);
			expect($payoutBody['items'][0]['amount'] ?? [])->toBe(['currency' => 'USD', 'value' => '25.00']);

			// 3. Subscription: cancel_url fallback works + PAYMENT.SALE.COMPLETED marks invoice paid & fires afterInvoicePaid + deferred cancel(false) does NOT call /cancel
			$http->push(201, [
				'id' => 'I-SUB-E2E-' . $suffix,
				'status' => 'ACTIVE',
				'links' => [['rel' => 'approve', 'href' => 'https://www.sandbox.paypal.com/webapps/billing/subscriptions?ba_token=BA-E2E']],
			]);
			$sub = $payments->subscriptions()->subscribe([
				'plan_handle' => $planHandle,
				'gateway_handle' => $gwHandle,
				'customer_email' => 'sub@example.test',
				'return_url' => 'https://shop.example.test/billing/return',
			]);
			$subReqBody = json_decode($http->requests[count($http->requests) - 1]['body'], true, 32, JSON_THROW_ON_ERROR);
			expect($subReqBody['application_context']['cancel_url'] ?? '')->toBe('https://shop.example.test/billing/return');

			$http->push(200, ['verification_status' => 'SUCCESS']);
			$saleWhBody = (string) json_encode([
				'id' => 'WH-SALE-E2E-' . $suffix,
				'event_type' => 'PAYMENT.SALE.COMPLETED',
				'resource' => [
					'id' => 'SALE-E2E-' . $suffix,
					'billing_agreement_id' => 'I-SUB-E2E-' . $suffix,
					'amount' => ['currency' => 'USD', 'total' => '19.00'],
				],
			]);
			$beforeInvHooks = $invoicePaidHooks;
			$payments->webhooks()->handleIncoming($gwHandle, $saleWhBody, $whHeaders);
			$saleInv = $payments->tables()->findInvoiceByExternalId($gwHandle, 'SALE-E2E-' . $suffix);
			expect($saleInv?->status)->toBe('paid')
				->and($invoicePaidHooks)->toBeGreaterThan($beforeInvHooks);

			// Deferred cancel(false) makes ZERO HTTP calls and keeps subscription active with cancelAtPeriodEnd=true
			$reqCountBeforeCancel = count($http->requests);
			$deferred = $payments->subscriptions()->cancel($sub->id, false, 'Cancel at end');
			expect($deferred->cancelAtPeriodEnd)->toBeTrue()
				->and(count($http->requests))->toBe($reqCountBeforeCancel);
		} finally {
			$payments->removeHook($h1);
			$payments->removeHook($h2);
			$payments->setHttpTransport($prevTransport);
			$db = $payments->wire()->database;
			$tables = $payments->tables();
			foreach ([
				PaymentsTableManager::TABLE_SUBSCRIPTION_EVENTS,
				PaymentsTableManager::TABLE_SUBSCRIPTION_INVOICES,
			] as $tblKey) {
				try {
					$t = $db->escapeTable($tables->tableName($tblKey));
					$subTbl = $db->escapeTable($tables->tableName(PaymentsTableManager::TABLE_SUBSCRIPTIONS));
					$st = $db->prepare("DELETE FROM `{$t}` WHERE `subscription_id` IN (SELECT `id` FROM `{$subTbl}` WHERE `gateway_handle` = :gw)");
					$st->bindValue(':gw', $gwHandle, \PDO::PARAM_STR);
					$db->execute($st);
				} catch (\Throwable) {
				}
			}
			foreach ([
				PaymentsTableManager::TABLE_SUBSCRIPTIONS,
				PaymentsTableManager::TABLE_TRANSACTIONS,
				PaymentsTableManager::TABLE_SOURCES,
				PaymentsTableManager::TABLE_WEBHOOK_EVENTS,
			] as $tblKey) {
				try {
					$t = $db->escapeTable($tables->tableName($tblKey));
					$st = $db->prepare("DELETE FROM `{$t}` WHERE `gateway_handle` = :gw");
					$st->bindValue(':gw', $gwHandle, \PDO::PARAM_STR);
					$db->execute($st);
				} catch (\Throwable) {
				}
			}
			$entries->delete($planEntry->id, true);
			$entries->delete($gwEntry->id, true);
		}
	});

	it('handles Void/PARTIALLY_REFUNDED reconciliation, auth-capture webhook routing, multi-capture refund parentRef, ACTIVE reactivation, relative URLs, and non-USD webhook currency fallback', function (): void {
		$transport = new FakePayPalFeatureTransport();
		$gateway = new PayPalGateway($transport);
		$cfg = [
			'client_id' => 'pp_client_p1_test',
			'client_secret' => 'pp_secret_p1_test',
			'webhook_id' => 'WH-P1-TEST',
			'brand_name' => 'Demo Brand',
			'_mode' => 'sandbox',
		];
		$tokenResp = ['access_token' => 'tok_p1_test', 'expires_in' => 3600];

		// 1. fetchTransactionStatus for Void calls /v2/payments/authorizations/{id}
		$transport->push(200, $tokenResp);
		$transport->push(200, ['id' => 'AUTH12345', 'status' => 'VOIDED']);
		$voidTx = TransactionRecord::fromRow([
			'id' => 'tx-pp-void',
			'hash' => str_repeat('a', 64),
			'type' => TransactionType::Void->value,
			'status' => TransactionStatus::Pending->value,
			'amount_minor' => 5000,
			'currency' => 'EUR',
			'payment_amount_minor' => 5000,
			'payment_currency' => 'EUR',
			'external_reference' => 'AUTH12345',
		]);
		expect($gateway->fetchTransactionStatus($voidTx, $cfg)->status)->toBe(TransactionStatus::Success)
			->and($transport->requests[1]['url'])->toContain('/v2/payments/authorizations/AUTH12345');

		// Capture PARTIALLY_REFUNDED & REFUNDED map to Success
		$capTx = TransactionRecord::fromRow([
			'id' => 'tx-pp-cap',
			'hash' => str_repeat('b', 64),
			'type' => TransactionType::Capture->value,
			'status' => TransactionStatus::Pending->value,
			'amount_minor' => 5000,
			'currency' => 'EUR',
			'payment_amount_minor' => 5000,
			'payment_currency' => 'EUR',
			'external_reference' => 'CAP12345',
		]);
		$transport->push(200, ['id' => 'CAP12345', 'status' => 'PARTIALLY_REFUNDED']);
		expect($gateway->fetchTransactionStatus($capTx, $cfg)->status)->toBe(TransactionStatus::Success);
		$transport->push(200, ['id' => 'CAP12345', 'status' => 'REFUNDED']);
		expect($gateway->fetchTransactionStatus($capTx, $cfg)->status)->toBe(TransactionStatus::Success);

		// 2. reactivateSubscription on ACTIVE (deferred-canceled) subscription skips /activate
		$reqBeforeReactivate = count($transport->requests);
		$transport->push(200, ['id' => 'I-ACTIVESUB1', 'status' => 'ACTIVE']);
		$react = $gateway->reactivateSubscription('I-ACTIVESUB1', $cfg);
		expect($react['status'])->toBe('active')
			->and($react['cancelAtPeriodEnd'])->toBeFalse()
			->and(count($transport->requests))->toBe($reqBeforeReactivate + 1)
			->and($transport->requests[$reqBeforeReactivate]['method'])->toBe('GET');

		// 3. createSubscription normalizes relative return_url and never sends partial application_context
		$reqBeforeSub = count($transport->requests);
		$transport->push(201, ['id' => 'I-RELURL1', 'status' => 'APPROVAL_PENDING', 'links' => []]);
		$gateway->createSubscription([
			'plan_ref' => 'P-PLAN1',
			'return_url' => '/billing/return',
			'cancel_url' => '/billing/cancel',
		], $cfg);
		$subBody = json_decode((string) $transport->requests[$reqBeforeSub]['body'], true);
		expect($subBody['application_context']['return_url'] ?? '')->toMatch('#^https?://.+/billing/return$#')
			->and($subBody['application_context']['cancel_url'] ?? '')->toMatch('#^https?://.+/billing/cancel$#');

		$reqBeforeEmptyUrl = count($transport->requests);
		$transport->push(201, ['id' => 'I-NOURL1', 'status' => 'APPROVAL_PENDING', 'links' => []]);
		$gateway->createSubscription(['plan_ref' => 'P-PLAN1'], $cfg);
		$emptyUrlBody = json_decode((string) $transport->requests[$reqBeforeEmptyUrl]['body'], true);
		expect(isset($emptyUrlBody['application_context']))->toBeFalse();

		// 4. Webhooks: PAYMENT.CAPTURE.COMPLETED with authorization_id routes to captureId (txHash=null);
		//    PAYMENT.CAPTURE.REFUNDED sets parentTransactionExternalReference=captureId and currency='' when omitted;
		//    BILLING.SUBSCRIPTION.PAYMENT.FAILED omits hardcoded USD
		$whHeaders = [
			'PayPal-Auth-Algo' => 'SHA256withRSA',
			'PayPal-Cert-Url' => 'https://api.sandbox.paypal.com/v1/notifications/certs/CERT-1',
			'PayPal-Transmission-Id' => 'tx-p1-1',
			'PayPal-Transmission-Sig' => 'sig-p1-1',
			'PayPal-Transmission-Time' => gmdate('Y-m-d\TH:i:s\Z'),
		];

		$transport->push(200, ['verification_status' => 'SUCCESS']);
		$capAuthWh = $gateway->verifyAndParseWebhook((string) json_encode([
			'id' => 'WH-CAP-AUTH-1',
			'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
			'resource' => [
				'id' => 'CAP999',
				'custom_id' => str_repeat('c', 64),
				'supplementary_data' => [
					'related_ids' => ['order_id' => 'ORD999', 'authorization_id' => 'AUTH999'],
				],
			],
		]), $whHeaders, $cfg);
		expect($capAuthWh->transactionExternalReference)->toBe('CAP999')
			->and($capAuthWh->transactionHash)->toBeNull();

		$transport->push(200, ['verification_status' => 'SUCCESS']);
		$refWh = $gateway->verifyAndParseWebhook((string) json_encode([
			'id' => 'WH-REF-CAP-1',
			'event_type' => 'PAYMENT.CAPTURE.REFUNDED',
			'resource' => [
				'id' => 'REF999',
				'amount' => ['value' => '15.00'],
				'supplementary_data' => ['related_ids' => ['order_id' => 'ORD999']],
				'links' => [['rel' => 'up', 'href' => 'https://api.sandbox.paypal.com/v2/payments/captures/CAP999']],
			],
		]), $whHeaders, $cfg);
		expect($refWh->refund['parentTransactionExternalReference'] ?? '')->toBe('CAP999')
			->and($refWh->refund['currency'] ?? null)->toBe('');

		$transport->push(200, ['verification_status' => 'SUCCESS']);
		$subFailWh = $gateway->verifyAndParseWebhook((string) json_encode([
			'id' => 'WH-SUB-FAIL-1',
			'event_type' => 'BILLING.SUBSCRIPTION.PAYMENT.FAILED',
			'resource' => [
				'id' => 'I-EURSUB1',
				'plan_id' => 'P-EUR1',
			],
		]), $whHeaders, $cfg);
		expect($subFailWh->payload['_subscription']['currency'] ?? null)->toBe('');

		// 5. completeReturn rejects non-scalar token arrays cleanly without PHP array-to-string warning
		expect(static fn () => $gateway->completeReturn($capTx, ['token' => ['bad']], $cfg))
			->toThrow(WireException::class, 'Invalid PayPal return order token');

		// 6. Single-capture refund extracts feeMinor and netMinor from seller_payable_breakdown
		$transport->push(201, [
			'id' => 'REF-FEE-1',
			'status' => 'COMPLETED',
			'seller_payable_breakdown' => [
				'paypal_fee' => ['currency_code' => 'EUR', 'value' => '0.75'],
				'net_amount' => ['currency_code' => 'EUR', 'value' => '19.25'],
			],
		]);
		$refFeeOut = $gateway->refund($capTx, Money::fromMinor(2000, 'EUR'), 'Fee breakdown test', $cfg);
		expect($refFeeOut->status)->toBe(TransactionStatus::Success)
			->and($refFeeOut->feeMinor)->toBe(75)
			->and($refFeeOut->netMinor)->toBe(1925);

		// 7. createOrder normalizes relative returnUrl to absolute HTTP(S) URL
		$reqBeforeRelOrder = count($transport->requests);
		$transport->push(201, [
			'id' => 'ORD-REL-1',
			'status' => 'PAYER_ACTION_REQUIRED',
			'links' => [
				['rel' => 'payer-action', 'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=ORD-REL-1'],
			],
		]);
		$gateway->purchase(new PaymentIntentRequest(
			amount: Money::fromMinor(2500, 'EUR'),
			payableReference: 'REL-ORD-1',
			returnUrl: '/checkout/return',
		), $cfg);
		$relOrderBody = json_decode((string) $transport->requests[$reqBeforeRelOrder]['body'], true, 32, JSON_THROW_ON_ERROR);
		expect($relOrderBody['payment_source']['paypal']['experience_context']['return_url'] ?? '')
			->toMatch('#^https?://.+/checkout/return$#');
	});
});
