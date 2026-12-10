<?php

declare(strict_types=1);

namespace Totoglu\PaymentsPayPal;

use ProcessWire\Payments;
use ProcessWire\ProcessWire;
use ProcessWire\Wire;
use ProcessWire\WireException;
use Totoglu\Currency\Value\Money;
use Totoglu\Payments\Contract\HttpTransportInterface;
use Totoglu\Payments\Contract\MarketplaceGatewayInterface;
use Totoglu\Payments\Contract\PaymentGatewayInterface;
use Totoglu\Payments\Contract\QuantitySubscriptionGatewayInterface;
use Totoglu\Payments\Contract\SubscriptionGatewayInterface;
use Totoglu\Payments\Contract\TransactionStatusGatewayInterface;
use Totoglu\Payments\Contract\WebhookGatewayInterface;
use Totoglu\Payments\Domain\GatewayCapabilities;
use Totoglu\Payments\Domain\PaymentIntentRequest;
use Totoglu\Payments\Domain\TransactionOutcome;
use Totoglu\Payments\Domain\TransactionRecord;
use Totoglu\Payments\Domain\TransactionStatus;
use Totoglu\Payments\Domain\TransactionType;
use Totoglu\Payments\Domain\WebhookEvent;
use Totoglu\Payments\Http\WireHttpTransport;

/**
 * Pure-PHP PayPal REST v2 payment, hosted/overlay checkout, authorization/capture,
 * refund, subscription, dispute, and webhook driver for `Payments`.
 */
final class PayPalGateway extends Wire implements
	PaymentGatewayInterface,
	SubscriptionGatewayInterface,
	QuantitySubscriptionGatewayInterface,
	MarketplaceGatewayInterface,
	WebhookGatewayInterface,
	TransactionStatusGatewayInterface
{
	/**
	 * Currencies formatted as whole integers (zero decimal places) by PayPal Orders/Payments APIs.
	 *
	 * @var array<string, true>
	 */
	private const array ZERO_DECIMAL_CURRENCIES = [
		'HUF' => true,
		'JPY' => true,
		'TWD' => true,
	];

	private ?PayPalHttpClient $httpClient = null;
	private ?HttpTransportInterface $httpClientTransport = null;
	private ?PayPalWebhookVerifier $webhookVerifier = null;

	public function __construct(
		private readonly ?HttpTransportInterface $httpTransport = null,
		private readonly ?PayPalWebhookVerifier $explicitVerifier = null,
	) {
		parent::__construct();
	}

	public function http(): HttpTransportInterface
	{
		if ($this->httpTransport instanceof HttpTransportInterface) {
			return $this->httpTransport;
		}

		$payments = Payments::instance($this);
		if ($payments instanceof Payments) {
			return $payments->http();
		}

		$transport = new WireHttpTransport();
		if ($this->wire() instanceof ProcessWire) {
			$this->wire($transport);
		}

		return $transport;
	}

	public function driverKey(): string
	{
		return 'paypal';
	}

	public function driverLabel(): string
	{
		return 'PayPal';
	}

	public function capabilities(): GatewayCapabilities
	{
		return new GatewayCapabilities(
			isMerchantOfRecord: false,
			handlesTaxCalculation: false,
			handlesInvoicing: false,
			handlesCurrencyConversion: false,
			supportsOnsite: false,
			supportsOffsite: true,
			supportsOverlayCheckout: true,
			supportsSavedSources: false,
			supportsPartialCapture: true,
			supportsPartialRefund: true,
			supportsVoid: true,
			supportsSubscriptions: true,
			supportsInstallments: false,
			supportsCustomerPortal: false,
			supportsZeroAmount: false,
		);
	}

	/**
	 * @return array<int|string, array<string, mixed>>
	 */
	public function configSchema(): array
	{
		return [
			[
				'name' => 'client_id',
				'type' => 'text',
				'required' => true,
				'label' => 'Client ID',
				'description' => 'PayPal REST App Client ID.',
				'columnWidth' => 50,
			],
			[
				'name' => 'client_secret',
				'type' => 'secret',
				'secret' => true,
				'isSecret' => true,
				'secretMasked' => true,
				'required' => true,
				'label' => 'Client Secret',
				'description' => 'PayPal REST App Secret. Supports $env:VAR references.',
				'columnWidth' => 50,
			],
			[
				'name' => 'webhook_id',
				'type' => 'text',
				'label' => 'Webhook ID',
				'description' => 'PayPal Webhook ID used to verify inbound webhook signatures.',
				'columnWidth' => 50,
			],
			[
				'name' => 'brand_name',
				'type' => 'text',
				'label' => 'Brand Name (Optional)',
				'default' => '',
				'columnWidth' => 50,
			],
			[
				'name' => 'webhook_tolerance_seconds',
				'type' => 'integer',
				'label' => 'Webhook Tolerance (Seconds)',
				'min' => 1,
				'default' => PayPalWebhookVerifier::DEFAULT_TOLERANCE_SECONDS,
				'columnWidth' => 50,
			],
			[
				'name' => 'api_base_url',
				'type' => 'url',
				'label' => 'API Base URL Override (Optional)',
				'default' => '',
				'columnWidth' => 50,
			],
		];
	}

	/**
	 * @param array<string, mixed> $gatewayConfig
	 * @throws WireException
	 */
	public function authorize(PaymentIntentRequest $request, array $gatewayConfig): TransactionOutcome
	{
		return $this->createOrder($request, $gatewayConfig, 'AUTHORIZE');
	}

	/**
	 * @param array<string, mixed> $gatewayConfig
	 * @throws WireException
	 */
	public function purchase(PaymentIntentRequest $request, array $gatewayConfig): TransactionOutcome
	{
		return $this->createOrder($request, $gatewayConfig, 'CAPTURE');
	}

	/**
	 * Capture a previously authorized PayPal payment (full or partial).
	 *
	 * @param array<string, mixed> $gatewayConfig
	 * @throws WireException
	 */
	public function capture(TransactionRecord $authTx, ?Money $amount, array $gatewayConfig): TransactionOutcome
	{
		$authId = $this->resolveAuthorizationId($authTx);
		if ($authId === '') {
			throw new WireException('PayPal capture requires a valid authorization_id.');
		}
		self::assertValidPayPalId($authId, 'Authorization');

		$captureMoney = $amount ?? $authTx->paymentAmount;
		if (strtoupper($captureMoney->currency) !== strtoupper($authTx->paymentAmount->currency)) {
			throw new WireException('PayPal capture currency must match authorization currency.');
		}
		if ($captureMoney->amountMinor <= 0) {
			throw new WireException('PayPal capture amount must be greater than zero.');
		}
		if ($authTx->paymentAmount->amountMinor > 0 && $captureMoney->amountMinor > $authTx->paymentAmount->amountMinor) {
			throw new WireException('PayPal capture amount cannot exceed authorized amount.');
		}

		$isFinal = !empty($gatewayConfig['_final_capture']) || $amount === null || $amount->amountMinor >= $authTx->paymentAmount->amountMinor;

		$payload = [
			'amount' => $this->formatPayPalMoney($captureMoney),
			'final_capture' => $isFinal,
		];

		$reqId = $isFinal
			? 'cap_' . $authId . '_full'
			: 'cap_' . $authId . '_' . $captureMoney->amountMinor . '_' . bin2hex(random_bytes(8));

		$resp = $this->client()->request(
			'POST',
			'/v2/payments/authorizations/' . rawurlencode($authId) . '/capture',
			$gatewayConfig,
			$payload,
			$reqId
		);

		$captureId = trim((string) ($resp['id'] ?? ''));
		$rawStatus = strtoupper(trim((string) ($resp['status'] ?? '')));
		$status = match ($rawStatus) {
			'COMPLETED' => TransactionStatus::Success,
			'PENDING' => TransactionStatus::Pending,
			default => TransactionStatus::Failed,
		};

		[$feeMinor, $netMinor] = $this->extractPayPalFees($resp, $captureMoney->currency, $captureMoney->minorUnits);
		$resp['capture_id'] = $captureId;

		return new TransactionOutcome(
			status: $status,
			externalReference: $captureId !== '' ? $captureId : $authId,
			message: $status === TransactionStatus::Success ? 'PayPal authorization captured.' : "PayPal capture status: {$rawStatus}.",
			settledAmount: $status === TransactionStatus::Success ? $captureMoney : null,
			rawResponse: $resp,
			feeMinor: $feeMinor,
			netMinor: $netMinor,
		);
	}

	/**
	 * Void an uncaptured PayPal authorization (`POST /v2/payments/authorizations/{id}/void`).
	 *
	 * @param array<string, mixed> $gatewayConfig
	 * @throws WireException
	 */
	public function void(TransactionRecord $authTx, array $gatewayConfig): TransactionOutcome
	{
		$authId = $this->resolveAuthorizationId($authTx);
		if ($authId === '') {
			throw new WireException('PayPal void requires a valid authorization_id.');
		}
		self::assertValidPayPalId($authId, 'Authorization');

		$resp = $this->client()->request(
			'POST',
			'/v2/payments/authorizations/' . rawurlencode($authId) . '/void',
			$gatewayConfig,
			null,
			'void_' . $authId
		);

		return new TransactionOutcome(
			status: TransactionStatus::Success,
			externalReference: $authId,
			message: 'PayPal authorization voided.',
			rawResponse: $resp,
		);
	}

	/**
	 * Refund a settled PayPal capture (full or partial via `POST /v2/payments/captures/{id}/refund`).
	 *
	 * @param array<string, mixed> $gatewayConfig
	 * @throws WireException
	 */
	public function refund(TransactionRecord $paidTx, ?Money $amount, string $reason, array $gatewayConfig): TransactionOutcome
	{
		$captures = $this->resolveCapturesForRefund($paidTx);
		if ($captures === []) {
			throw new WireException('PayPal refund requires a settled capture_id.');
		}

		$cleanReason = trim($reason);
		if ($amount instanceof Money) {
			if (strtoupper($amount->currency) !== strtoupper($paidTx->paymentAmount->currency)) {
				throw new WireException('PayPal refund currency must match capture currency.');
			}
			if ($amount->amountMinor <= 0) {
				throw new WireException('PayPal refund amount must be greater than zero.');
			}
			if ($paidTx->paymentAmount->amountMinor > 0 && $amount->amountMinor > $paidTx->paymentAmount->amountMinor) {
				throw new WireException('PayPal refund amount cannot exceed captured amount.');
			}
		}

		if (count($captures) === 1) {
			$captureId = $captures[0]['id'];
			self::assertValidPayPalId($captureId, 'Capture');

			$payload = [];
			if ($amount instanceof Money) {
				$payload['amount'] = $this->formatPayPalMoney($amount);
			}
			if ($cleanReason !== '') {
				$payload['note_to_payer'] = mb_substr($cleanReason, 0, 255, 'UTF-8');
			}

			$reqId = $amount instanceof Money
				? 'ref_' . $captureId . '_' . $amount->amountMinor . '_' . bin2hex(random_bytes(8))
				: 'ref_' . $captureId . '_full';

			$resp = $this->client()->request(
				'POST',
				'/v2/payments/captures/' . rawurlencode($captureId) . '/refund',
				$gatewayConfig,
				$payload,
				$reqId
			);

			$refundId = trim((string) ($resp['id'] ?? ''));
			$rawStatus = strtoupper(trim((string) ($resp['status'] ?? '')));
			$status = match ($rawStatus) {
				'COMPLETED' => TransactionStatus::Success,
				'PENDING' => TransactionStatus::Pending,
				default => TransactionStatus::Failed,
			};

			$refundCurrency = $amount instanceof Money ? $amount->currency : $paidTx->paymentAmount->currency;
			$refundMinorUnits = $amount instanceof Money ? $amount->minorUnits : $paidTx->paymentAmount->minorUnits;
			[$feeMinor, $netMinor] = $this->extractPayPalFees($resp, $refundCurrency, $refundMinorUnits);

			return new TransactionOutcome(
				status: $status,
				externalReference: $refundId !== '' ? $refundId : $captureId,
				message: $status === TransactionStatus::Success ? 'PayPal refund completed.' : "PayPal refund status: {$rawStatus}.",
				settledAmount: $status === TransactionStatus::Success ? ($amount ?? $paidTx->paymentAmount) : null,
				rawResponse: $resp,
				feeMinor: $feeMinor,
				netMinor: $netMinor,
			);
		}

		$currency = strtoupper(trim($paidTx->paymentAmount->currency));
		$minorUnits = $paidTx->paymentAmount->minorUnits;
		$totalCapturedMinor = 0;
		foreach ($captures as $cap) {
			self::assertValidPayPalId($cap['id'], 'Capture');
			if ($cap['currency'] !== '' && strtoupper($cap['currency']) !== $currency) {
				throw new WireException("PayPal multi-capture refund currency mismatch on capture '{$cap['id']}'.");
			}
			if ($amount instanceof Money && $cap['amountMinor'] <= 0) {
				throw new WireException("PayPal partial multi-capture refund requires recorded captured amount on capture '{$cap['id']}'.");
			}
			$totalCapturedMinor += $cap['amountMinor'];
		}

		$isFullMultiRefund = !$amount instanceof Money;
		$targetMinor = $amount instanceof Money ? $amount->amountMinor : $totalCapturedMinor;
		if (!$isFullMultiRefund && $targetMinor > $totalCapturedMinor) {
			throw new WireException('PayPal refund amount cannot exceed total captured split amount.');
		}

		$remaining = $targetMinor;
		$refunds = [];
		$firstRefundId = '';
		$anyFailed = false;
		$anyPending = false;
		$totalFeeMinor = 0;
		$totalNetMinor = 0;

		foreach ($captures as $idx => $cap) {
			if (!$isFullMultiRefund && $remaining <= 0) {
				break;
			}
			if ($isFullMultiRefund) {
				$sliceMinor = $cap['amountMinor'];
				$isFullCapture = true;
			} else {
				$sliceMinor = min($remaining, $cap['amountMinor']);
				if ($sliceMinor <= 0) {
					continue;
				}
				$remaining -= $sliceMinor;
				$isFullCapture = false;
			}

			$slicePayload = [];
			if (!$isFullCapture) {
				$slicePayload['amount'] = $this->formatPayPalMoney(Money::fromMinor($sliceMinor, $currency, $minorUnits));
			}
			if ($cleanReason !== '') {
				$slicePayload['note_to_payer'] = mb_substr($cleanReason, 0, 255, 'UTF-8');
			}

			$reqId = $isFullCapture
				? 'ref_' . $cap['id'] . '_full'
				: 'ref_' . $cap['id'] . '_' . $sliceMinor . '_' . $idx . '_' . bin2hex(random_bytes(6));

			$resp = $this->client()->request(
				'POST',
				'/v2/payments/captures/' . rawurlencode($cap['id']) . '/refund',
				$gatewayConfig,
				$slicePayload,
				$reqId
			);

			$refundId = trim((string) ($resp['id'] ?? ''));
			if ($firstRefundId === '' && $refundId !== '') {
				$firstRefundId = $refundId;
			}
			$rawStatus = strtoupper(trim((string) ($resp['status'] ?? '')));
			if ($rawStatus === 'PENDING') {
				$anyPending = true;
			} elseif ($rawStatus !== 'COMPLETED') {
				$anyFailed = true;
			}
			[$sliceFee, $sliceNet] = $this->extractPayPalFees($resp, $currency, $minorUnits);
			$totalFeeMinor += $sliceFee;
			$totalNetMinor += $sliceNet;
			$refunds[] = [
				'capture_id' => $cap['id'],
				'refund_id' => $refundId,
				'amount_minor' => $sliceMinor,
				'status' => $rawStatus,
				'response' => $resp,
			];
		}

		if ($refunds === [] || (!$isFullMultiRefund && $remaining > 0)) {
			throw new WireException('PayPal multi-capture refund could not allocate the requested refund amount across captures.');
		}

		$status = $anyFailed
			? TransactionStatus::Failed
			: ($anyPending ? TransactionStatus::Pending : TransactionStatus::Success);

		return new TransactionOutcome(
			status: $status,
			externalReference: $firstRefundId !== '' ? $firstRefundId : $captures[0]['id'],
			message: $status === TransactionStatus::Success ? 'PayPal multi-capture refund completed.' : 'PayPal multi-capture refund partially pending or failed.',
			settledAmount: $status === TransactionStatus::Success ? ($amount ?? $paidTx->paymentAmount) : null,
			rawResponse: ['refunds' => $refunds],
			feeMinor: $totalFeeMinor,
			netMinor: $totalNetMinor,
		);
	}

	/**
	 * Complete a PayPal Checkout return (`/_payments/return/{hash}`): validates order ID, hash, currency,
	 * and amount, then captures (for Purchase) or authorizes (for Authorize) approved orders.
	 *
	 * @param array<string, mixed> $requestData
	 * @param array<string, mixed> $gatewayConfig
	 * @throws WireException
	 */
	public function completeReturn(TransactionRecord $tx, array $requestData, array $gatewayConfig): TransactionOutcome
	{
		$extRef = trim($tx->externalReference);
		$rawReqOrderId = $requestData['token'] ?? ($requestData['order_id'] ?? '');
		if ($rawReqOrderId !== '' && !is_scalar($rawReqOrderId)) {
			throw new WireException('Invalid PayPal return order token.');
		}
		$reqOrderId = trim((string) $rawReqOrderId);

		if ($extRef !== '' && $reqOrderId !== '' && $reqOrderId !== $extRef) {
			throw new WireException('Return PayPal order token does not match transaction reference.');
		}

		$orderId = $extRef !== '' ? $extRef : $reqOrderId;
		if ($orderId === '') {
			throw new WireException('PayPal order ID is required to complete checkout return.');
		}
		self::assertValidPayPalId($orderId, 'Order');

		if (!empty($requestData['canceled']) || !empty($requestData['cancelled'])) {
			return new TransactionOutcome(
				status: TransactionStatus::Canceled,
				externalReference: $orderId,
				message: 'PayPal checkout was canceled by customer.',
				rawResponse: ['order_id' => $orderId, 'canceled' => true],
			);
		}

		$order = $this->client()->request('GET', '/v2/checkout/orders/' . rawurlencode($orderId), $gatewayConfig);
		$this->assertOrderMatchesTransaction($order, $orderId, $tx);

		$orderStatus = strtoupper(trim((string) ($order['status'] ?? '')));
		if ($orderStatus === 'VOIDED') {
			return new TransactionOutcome(
				status: TransactionStatus::Canceled,
				externalReference: $orderId,
				message: 'PayPal order was voided.',
				rawResponse: $order,
			);
		}

		if ($orderStatus === 'APPROVED') {
			$action = $tx->type === TransactionType::Authorize ? 'authorize' : 'capture';
			$order = $this->client()->request(
				'POST',
				'/v2/checkout/orders/' . rawurlencode($orderId) . '/' . $action,
				$gatewayConfig,
				[],
				'ord_' . $action . '_' . $orderId
			);
			$orderStatus = strtoupper(trim((string) ($order['status'] ?? '')));
		}

		return $this->mapOrderToOutcome($order, $orderId, $tx, $orderStatus);
	}

	/**
	 * Read-only remote status lookup (`GET /v2/checkout/orders/{id}`) for stale transaction reconciliation.
	 *
	 * @param array<string, mixed> $gatewayConfig
	 * @throws WireException
	 */
	public function fetchTransactionStatus(TransactionRecord $tx, array $gatewayConfig): TransactionOutcome
	{
		$extId = trim($tx->externalReference);
		if ($extId === '') {
			throw new WireException('PayPal status check requires a valid externalReference.');
		}
		self::assertValidPayPalId($extId, 'Transaction');

		if ($tx->type === TransactionType::Void) {
			$auth = $this->client()->request('GET', '/v2/payments/authorizations/' . rawurlencode($extId), $gatewayConfig);
			$authStatus = strtoupper(trim((string) ($auth['status'] ?? '')));
			$mapped = match ($authStatus) {
				'VOIDED' => TransactionStatus::Success,
				'CAPTURED', 'PARTIALLY_CAPTURED', 'DENIED', 'EXPIRED' => TransactionStatus::Failed,
				default => TransactionStatus::Pending,
			};

			return new TransactionOutcome(
				status: $mapped,
				externalReference: (string) ($auth['id'] ?? $extId),
				message: 'PayPal authorization void status: ' . ($authStatus !== '' ? $authStatus : 'PENDING') . '.',
				rawResponse: $auth,
			);
		}

		if ($tx->type === TransactionType::Capture) {
			$cap = $this->client()->request('GET', '/v2/payments/captures/' . rawurlencode($extId), $gatewayConfig);
			$capStatus = strtoupper(trim((string) ($cap['status'] ?? '')));
			$mapped = match ($capStatus) {
				'COMPLETED', 'PARTIALLY_REFUNDED', 'REFUNDED' => TransactionStatus::Success,
				'DECLINED', 'FAILED' => TransactionStatus::Failed,
				default => TransactionStatus::Pending,
			};
			[$feeMinor, $netMinor] = $this->extractPayPalFees($cap, $tx->paymentAmount->currency, $tx->paymentAmount->minorUnits);

			return new TransactionOutcome(
				status: $mapped,
				externalReference: (string) ($cap['id'] ?? $extId),
				message: 'PayPal capture status: ' . ($capStatus !== '' ? $capStatus : 'PENDING') . '.',
				settledAmount: $mapped === TransactionStatus::Success ? $tx->paymentAmount : null,
				rawResponse: $cap,
				feeMinor: $feeMinor,
				netMinor: $netMinor,
			);
		}

		if ($tx->type === TransactionType::Refund) {
			$ref = $this->client()->request('GET', '/v2/payments/refunds/' . rawurlencode($extId), $gatewayConfig);
			$refStatus = strtoupper(trim((string) ($ref['status'] ?? '')));
			$mapped = match ($refStatus) {
				'COMPLETED' => TransactionStatus::Success,
				'FAILED' => TransactionStatus::Failed,
				'CANCELLED' => TransactionStatus::Canceled,
				default => TransactionStatus::Pending,
			};

			return new TransactionOutcome(
				status: $mapped,
				externalReference: (string) ($ref['id'] ?? $extId),
				message: 'PayPal refund status: ' . ($refStatus !== '' ? $refStatus : 'PENDING') . '.',
				settledAmount: $mapped === TransactionStatus::Success ? $tx->paymentAmount : null,
				rawResponse: $ref,
			);
		}

		$order = $this->client()->request('GET', '/v2/checkout/orders/' . rawurlencode($extId), $gatewayConfig);
		$orderStatus = strtoupper(trim((string) ($order['status'] ?? '')));
		if ($orderStatus === 'COMPLETED') {
			$this->assertOrderMatchesTransaction($order, $extId, $tx);
		}

		return $this->mapOrderToOutcome($order, $extId, $tx, $orderStatus);
	}

	/**
	 * Create a PayPal Billing Subscription (`POST /v1/billing/subscriptions`).
	 *
	 * @param array<string, mixed> $payload
	 * @param array<string, mixed> $gatewayConfig
	 * @return array<string, mixed>
	 * @throws WireException
	 */
	public function createSubscription(array $payload, array $gatewayConfig): array
	{
		$planId = trim((string) ($payload['plan_ref'] ?? ($payload['plan_id'] ?? '')));
		if ($planId === '') {
			throw new WireException('PayPal subscription requires plan_ref (PayPal Billing Plan ID).');
		}

		$body = [
			'plan_id' => $planId,
			'quantity' => (string) max(1, (int) ($payload['quantity'] ?? 1)),
		];

		$customId = trim((string) ($payload['custom_id'] ?? ($payload['subscription_id'] ?? '')));
		if ($customId !== '') {
			$body['custom_id'] = substr($customId, 0, 127);
		}

		$email = trim((string) ($payload['customer_email'] ?? ''));
		$name = trim((string) ($payload['customer_name'] ?? ''));
		if ($email !== '' || $name !== '') {
			$subscriber = [];
			if ($email !== '') {
				$subscriber['email_address'] = $email;
			}
			if ($name !== '') {
				[$given, $surname] = self::splitName($name);
				$subscriber['name'] = ['given_name' => $given, 'surname' => $surname];
			}
			$body['subscriber'] = $subscriber;
		}

		$returnUrl = $this->normalizeHttpUrl(trim((string) ($payload['return_url'] ?? '')));
		$rawCancel = trim((string) ($payload['cancel_url'] ?? ''));
		$cancelUrl = $rawCancel !== '' ? $this->normalizeHttpUrl($rawCancel) : '';
		if ($cancelUrl === '') {
			$cancelUrl = $returnUrl;
		}
		$brandName = trim((string) ($gatewayConfig['brand_name'] ?? ''));
		if ($returnUrl !== '' && $cancelUrl !== '') {
			$appCtx = [
				'return_url' => $returnUrl,
				'cancel_url' => $cancelUrl,
			];
			if ($brandName !== '') {
				$appCtx['brand_name'] = $brandName;
			}
			$body['application_context'] = $appCtx;
		}

		$data = $this->client()->request(
			'POST',
			'/v1/billing/subscriptions',
			$gatewayConfig,
			$body,
			trim((string) ($payload['idempotency_key'] ?? ''))
		);

		$subId = trim((string) ($data['id'] ?? ''));
		if ($subId === '') {
			throw new WireException('PayPal subscription response did not include an id.');
		}

		$approveUrl = self::sanitizePayPalRedirectUrl(self::extractHateoasLink($data, ['approve']));

		return [
			'subscriptionId' => $subId,
			'customerId' => trim((string) ($data['subscriber']['payer_id'] ?? '')),
			'status' => self::mapPayPalSubscriptionStatus((string) ($data['status'] ?? 'APPROVAL_PENDING')),
			'approve_url' => $approveUrl,
			'redirectUrl' => $approveUrl,
			'raw' => $data,
		];
	}

	/**
	 * Switch subscription plan (`POST /v1/billing/subscriptions/{id}/revise`).
	 *
	 * @param array<string, mixed> $gatewayConfig
	 * @return array<string, mixed>
	 * @throws WireException
	 */
	public function switchPlan(string $subscriptionExternalId, string $newPlanRef, array $gatewayConfig): array
	{
		$subId = trim($subscriptionExternalId);
		$planId = trim($newPlanRef);
		if ($subId === '' || $planId === '') {
			throw new WireException('PayPal switchPlan requires both subscriptionExternalId and newPlanRef.');
		}
		self::assertValidPayPalId($subId, 'Subscription');

		$data = $this->client()->request(
			'POST',
			'/v1/billing/subscriptions/' . rawurlencode($subId) . '/revise',
			$gatewayConfig,
			['plan_id' => $planId]
		);

		return [
			'subscriptionId' => $subId,
			'planRef' => $planId,
			'status' => 'active',
			'approve_url' => self::sanitizePayPalRedirectUrl(self::extractHateoasLink($data, ['approve'])),
			'raw' => $data,
		];
	}

	/**
	 * Update seat/unit quantity on a PayPal subscription (`POST /v1/billing/subscriptions/{id}/revise`).
	 *
	 * @param array<string, mixed> $gatewayConfig
	 * @return array<string, mixed>
	 * @throws WireException
	 */
	public function updateSubscriptionQuantity(string $subscriptionExternalId, int $quantity, array $gatewayConfig): array
	{
		$subId = trim($subscriptionExternalId);
		if ($subId === '' || $quantity < 1) {
			throw new WireException('PayPal updateSubscriptionQuantity requires subscriptionExternalId and quantity >= 1.');
		}
		self::assertValidPayPalId($subId, 'Subscription');

		$data = $this->client()->request(
			'POST',
			'/v1/billing/subscriptions/' . rawurlencode($subId) . '/revise',
			$gatewayConfig,
			['quantity' => (string) $quantity]
		);

		return [
			'subscriptionId' => $subId,
			'quantity' => $quantity,
			'status' => 'active',
			'approve_url' => self::sanitizePayPalRedirectUrl(self::extractHateoasLink($data, ['approve'])),
			'raw' => $data,
		];
	}

	/**
	 * @param array<string, mixed> $gatewayConfig
	 * @return array<string, mixed>
	 * @throws WireException
	 */
	public function pauseSubscription(string $subscriptionExternalId, array $gatewayConfig): array
	{
		$subId = trim($subscriptionExternalId);
		self::assertValidPayPalId($subId, 'Subscription');

		$this->client()->request(
			'POST',
			'/v1/billing/subscriptions/' . rawurlencode($subId) . '/suspend',
			$gatewayConfig,
			['reason' => 'Paused by merchant or subscriber.']
		);

		return ['subscriptionId' => $subId, 'status' => 'paused'];
	}

	/**
	 * @param array<string, mixed> $gatewayConfig
	 * @return array<string, mixed>
	 * @throws WireException
	 */
	public function resumeSubscription(string $subscriptionExternalId, array $gatewayConfig): array
	{
		$subId = trim($subscriptionExternalId);
		self::assertValidPayPalId($subId, 'Subscription');

		$this->client()->request(
			'POST',
			'/v1/billing/subscriptions/' . rawurlencode($subId) . '/activate',
			$gatewayConfig,
			['reason' => 'Resumed by merchant or subscriber.']
		);

		return ['subscriptionId' => $subId, 'status' => 'active'];
	}

	/**
	 * @param array<string, mixed> $gatewayConfig
	 * @return array<string, mixed>
	 * @throws WireException
	 */
	public function cancelSubscription(string $subscriptionExternalId, bool $immediately, array $gatewayConfig): array
	{
		$subId = trim($subscriptionExternalId);
		self::assertValidPayPalId($subId, 'Subscription');

		if (!$immediately) {
			return [
				'subscriptionId' => $subId,
				'status' => 'active',
				'cancelAtPeriodEnd' => true,
				'deferred' => true,
			];
		}

		$this->client()->request(
			'POST',
			'/v1/billing/subscriptions/' . rawurlencode($subId) . '/cancel',
			$gatewayConfig,
			['reason' => 'Canceled immediately.']
		);

		return ['subscriptionId' => $subId, 'status' => 'canceled', 'cancelAtPeriodEnd' => false];
	}

	/**
	 * @param array<string, mixed> $gatewayConfig
	 * @return array<string, mixed>
	 * @throws WireException
	 */
	public function reactivateSubscription(string $subscriptionExternalId, array $gatewayConfig): array
	{
		$subId = trim($subscriptionExternalId);
		self::assertValidPayPalId($subId, 'Subscription');

		$resp = $this->client()->request(
			'GET',
			'/v1/billing/subscriptions/' . rawurlencode($subId),
			$gatewayConfig
		);
		$remoteStatus = strtoupper(trim((string) ($resp['status'] ?? '')));
		if ($remoteStatus === 'ACTIVE') {
			return [
				'subscriptionId' => $subId,
				'status' => 'active',
				'cancelAtPeriodEnd' => false,
				'raw' => $resp,
			];
		}
		if ($remoteStatus === 'SUSPENDED') {
			return $this->resumeSubscription($subId, $gatewayConfig);
		}

		throw new WireException("PayPal subscription '{$subId}' cannot be reactivated from status '{$remoteStatus}'.");
	}

	/**
	 * @param array<string, mixed> $gatewayConfig
	 * @throws WireException
	 */
	public function customerPortalUrl(string $customerExternalId, string $returnUrl, array $gatewayConfig): string
	{
		throw new WireException('PayPal does not expose a hosted billing portal session API; Payments uses its signed local self-service portal.');
	}

	/**
	 * Create a PayPal Partner Referral onboarding link (`POST /v2/customer/partner-referrals`).
	 *
	 * @param array<string, mixed> $payload
	 * @param array<string, mixed> $gatewayConfig
	 * @return array<string, mixed>
	 * @throws WireException
	 */
	public function createSubMerchantAccount(array $payload, array $gatewayConfig): array
	{
		$trackingId = trim((string) ($payload['tracking_id'] ?? ($payload['external_id'] ?? ('ref_' . bin2hex(random_bytes(8))))));
		$body = [
			'tracking_id' => substr($trackingId, 0, 127),
			'operations' => [
				[
					'operation' => 'API_INTEGRATION',
					'api_integration_preference' => [
						'rest_api_integration' => [
							'integration_method' => 'PAYPAL',
							'integration_type' => 'THIRD_PARTY',
							'third_party_details' => [
								'features' => ['PAYMENT', 'REFUND'],
							],
						],
					],
				],
			],
			'products' => ['EXPRESS_CHECKOUT'],
			'legal_consents' => [
				[
					'type' => 'SHARE_DATA_CONSENT',
					'granted' => true,
				],
			],
		];

		$email = trim((string) ($payload['email'] ?? ''));
		if ($email !== '') {
			$body['email'] = $email;
		}
		$returnUrl = $this->normalizeHttpUrl(trim((string) ($payload['return_url'] ?? '')));
		if ($returnUrl !== '') {
			$body['partner_config_override'] = [
				'return_url' => $returnUrl,
			];
		}

		$partnerReqId = trim((string) ($payload['idempotency_key'] ?? ''));
		if ($partnerReqId === '') {
			$partnerReqId = 'partner_' . $trackingId;
		}
		$resp = $this->client()->request(
			'POST',
			'/v2/customer/partner-referrals',
			$gatewayConfig,
			$body,
			$partnerReqId
		);

		$actionUrl = self::sanitizePayPalRedirectUrl(self::extractHateoasLink($resp, ['action_url']));

		return [
			'accountId' => $trackingId,
			'status' => 'pending_onboarding',
			'onboardingUrl' => $actionUrl,
			'raw' => $resp,
		];
	}

	/**
	 * Send a marketplace payout transfer via PayPal Payouts (`POST /v1/payments/payouts`).
	 *
	 * @param array<string, mixed> $gatewayConfig
	 * @param array<string, mixed> $metadata
	 * @return array<string, mixed>
	 * @throws WireException
	 */
	public function createTransfer(
		string $destinationAccountId,
		Money $amount,
		string $sourceTransactionRef,
		array $gatewayConfig,
		array $metadata = [],
	): array {
		$dest = trim($destinationAccountId);
		if ($dest === '') {
			throw new WireException('PayPal createTransfer requires a destinationAccountId (PayPal email or merchant ID).');
		}
		if ($amount->amountMinor <= 0) {
			throw new WireException('PayPal createTransfer amount must be strictly positive.');
		}

		$batchId = trim((string) ($metadata['idempotency_key'] ?? ($metadata['sender_batch_id'] ?? ('batch_' . bin2hex(random_bytes(8))))));
		$emailSubject = trim((string) ($metadata['email_subject'] ?? 'You have received a payout'));
		$senderItemId = trim($sourceTransactionRef) !== ''
			? substr(trim($sourceTransactionRef), 0, 63)
			: ('item_' . bin2hex(random_bytes(6)));
		$note = mb_substr(trim((string) ($metadata['note'] ?? 'Marketplace payout')), 0, 1000, 'UTF-8');

		$payoutMoney = $this->formatPayPalMoney($amount);
		$body = [
			'sender_batch_header' => [
				'sender_batch_id' => substr($batchId, 0, 127),
				'email_subject' => mb_substr($emailSubject, 0, 255, 'UTF-8'),
			],
			'items' => [
				[
					'recipient_type' => str_contains($dest, '@') ? 'EMAIL' : 'PAYPAL_ID',
					'amount' => [
						'currency' => $payoutMoney['currency_code'],
						'value' => $payoutMoney['value'],
					],
					'receiver' => $dest,
					'sender_item_id' => $senderItemId,
					'note' => $note,
				],
			],
		];

		$transferReqId = trim((string) ($metadata['idempotency_key'] ?? ''));
		if ($transferReqId === '') {
			$transferReqId = $batchId;
		}
		$resp = $this->client()->request(
			'POST',
			'/v1/payments/payouts',
			$gatewayConfig,
			$body,
			$transferReqId
		);

		$batchHeader = is_array($resp['batch_header'] ?? null) ? $resp['batch_header'] : [];
		$payoutBatchId = trim((string) ($batchHeader['payout_batch_id'] ?? $batchId));
		$batchStatus = strtolower(trim((string) ($batchHeader['batch_status'] ?? 'pending')));

		return [
			'transferId' => $payoutBatchId,
			'destination' => $dest,
			'amountMinor' => $amount->amountMinor,
			'currency' => $amount->currency,
			'status' => $batchStatus !== '' ? $batchStatus : 'pending',
			'raw' => $resp,
		];
	}

	/**
	 * Verify and normalize an inbound PayPal REST webhook event.
	 *
	 * @param array<string, string> $headers
	 * @param array<string, mixed> $gatewayConfig
	 * @throws WireException
	 */
	public function verifyAndParseWebhook(string $rawBody, array $headers, array $gatewayConfig): WebhookEvent
	{
		$decoded = $this->verifier()->verify($rawBody, $headers, $gatewayConfig);

		$eventId = trim((string) ($decoded['id'] ?? ''));
		$eventType = strtoupper(trim((string) ($decoded['event_type'] ?? '')));
		if ($eventId === '' || $eventType === '') {
			throw new WireException('PayPal webhook payload requires non-empty id and event_type.');
		}

		$resource = is_array($decoded['resource'] ?? null) ? $decoded['resource'] : [];
		$customId = trim((string) ($resource['custom_id'] ?? ''));
		if ($customId === '' && is_array($resource['purchase_units'][0] ?? null)) {
			$customId = trim((string) ($resource['purchase_units'][0]['custom_id'] ?? ''));
		}
		$txHash = preg_match('/^[a-f0-9]{64}$/i', $customId) === 1 ? strtolower($customId) : null;

		$txExternalRef = null;
		$newStatus = null;
		$feeMinor = 0;
		$netMinor = 0;
		$refundMeta = null;
		$disputeMeta = null;
		$message = trim((string) ($decoded['summary'] ?? ''));

		if (str_starts_with($eventType, 'CUSTOMER.DISPUTE.')) {
			$disputeId = trim((string) ($resource['dispute_id'] ?? ($resource['id'] ?? '')));
			$disputedTxs = is_array($resource['disputed_transactions'] ?? null) ? $resource['disputed_transactions'] : [];
			$firstDisputed = is_array($disputedTxs[0] ?? null) ? $disputedTxs[0] : [];
			$parentRef = trim((string) ($firstDisputed['seller_transaction_id'] ?? ($firstDisputed['buyer_transaction_id'] ?? '')));
			$txExternalRef = $parentRef !== '' ? $parentRef : null;

			$disputeAmount = is_array($resource['dispute_amount'] ?? null) ? $resource['dispute_amount'] : [];
			$rawDisputeCurrency = strtoupper(trim((string) ($disputeAmount['currency_code'] ?? '')));
			$currency = preg_match('/^[A-Z]{3}$/', $rawDisputeCurrency) === 1 ? $rawDisputeCurrency : '';
			$amountMinor = $this->parsePayPalMoneyMinor($disputeAmount['value'] ?? null, $currency !== '' ? $currency : 'USD');
			$reason = trim((string) ($resource['reason'] ?? ''));
			$rawStatus = strtoupper(trim((string) ($resource['status'] ?? '')));
			$outcomeCode = strtoupper(trim((string) ($resource['dispute_outcome']['outcome_code'] ?? '')));

			$action = match ($eventType) {
				'CUSTOMER.DISPUTE.CREATED' => 'opened',
				'CUSTOMER.DISPUTE.RESOLVED' => match (true) {
					str_contains($outcomeCode, 'SELLER_FAVOUR') || str_contains($outcomeCode, 'CANCELED_BY_BUYER') => 'won',
					str_contains($outcomeCode, 'BUYER_FAVOUR') => 'lost',
					default => 'closed',
				},
				default => 'updated',
			};

			$disputeMeta = [
				'externalDisputeId' => $disputeId !== '' ? $disputeId : $eventId,
				'action' => $action,
				'amountMinor' => $amountMinor,
				'currency' => $currency,
				'reason' => $reason !== '' ? $reason : $outcomeCode,
				'status' => strtolower($rawStatus),
				'parentTransactionExternalReference' => $parentRef,
			];
		} elseif ($eventType === 'PAYMENT.CAPTURE.REFUNDED' || $eventType === 'PAYMENT.CAPTURE.REVERSED') {
			$refundId = trim((string) ($resource['id'] ?? ''));
			$parentCaptureId = self::extractCaptureIdFromLinks($resource);
			$orderId = trim((string) ($resource['supplementary_data']['related_ids']['order_id'] ?? ''));
			$parentRef = $parentCaptureId !== '' ? $parentCaptureId : $orderId;
			$txExternalRef = $orderId !== '' ? $orderId : ($parentCaptureId !== '' ? $parentCaptureId : ($refundId !== '' ? $refundId : null));

			$amtObj = is_array($resource['amount'] ?? null) ? $resource['amount'] : [];
			$rawRefCurrency = strtoupper(trim((string) ($amtObj['currency_code'] ?? '')));
			$currency = preg_match('/^[A-Z]{3}$/', $rawRefCurrency) === 1 ? $rawRefCurrency : '';
			$amountMinor = $this->parsePayPalMoneyMinor($amtObj['value'] ?? null, $currency !== '' ? $currency : 'USD');

			if ($amountMinor > 0) {
				$refundMeta = [
					'externalRefundId' => $refundId !== '' ? $refundId : $eventId,
					'amountMinor' => $amountMinor,
					'currency' => $currency,
					'reason' => trim((string) ($resource['note_to_payer'] ?? ($eventType === 'PAYMENT.CAPTURE.REVERSED' ? 'PayPal capture reversed' : 'PayPal refund'))),
					'status' => strtolower(trim((string) ($resource['status'] ?? 'completed'))),
					'parentTransactionExternalReference' => $parentRef,
				];
			}
		} elseif (str_starts_with($eventType, 'PAYMENT.CAPTURE.')) {
			$captureId = trim((string) ($resource['id'] ?? ''));
			$orderId = trim((string) ($resource['supplementary_data']['related_ids']['order_id'] ?? ''));
			$authId = trim((string) ($resource['supplementary_data']['related_ids']['authorization_id'] ?? ''));
			if ($authId === '' && is_array($resource['links'] ?? null)) {
				foreach ($resource['links'] as $link) {
					if (is_array($link) && strtolower((string) ($link['rel'] ?? '')) === 'up') {
						$href = (string) ($link['href'] ?? '');
						if (str_contains($href, '/authorizations/')) {
							$authId = 'auth';
							break;
						}
					}
				}
			}
			if ($authId !== '' && $captureId !== '') {
				$txExternalRef = $captureId;
				$txHash = null;
			} else {
				$txExternalRef = $orderId !== '' ? $orderId : ($captureId !== '' ? $captureId : null);
			}

			$newStatus = match ($eventType) {
				'PAYMENT.CAPTURE.COMPLETED' => TransactionStatus::Success,
				'PAYMENT.CAPTURE.DENIED', 'PAYMENT.CAPTURE.DECLINED' => TransactionStatus::Failed,
				'PAYMENT.CAPTURE.PENDING' => TransactionStatus::Pending,
				default => null,
			};

			if ($captureId !== '') {
				$decoded['_settlement_meta'] = ['capture_id' => $captureId];
			}

			$currency = strtoupper(trim((string) ($resource['amount']['currency_code'] ?? 'USD')));
			$minorUnits = Money::zero(preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : 'USD')->minorUnits;
			[$feeMinor, $netMinor] = $this->extractPayPalFees($resource, $currency, $minorUnits);
		} elseif (str_starts_with($eventType, 'CHECKOUT.ORDER.')) {
			$orderId = trim((string) ($resource['id'] ?? ''));
			$txExternalRef = $orderId !== '' ? $orderId : null;
			$newStatus = match ($eventType) {
				'CHECKOUT.ORDER.COMPLETED' => self::inferOrderWebhookStatus($resource),
				'CHECKOUT.ORDER.VOIDED' => TransactionStatus::Canceled,
				default => TransactionStatus::Pending,
			};
			$firstUnit = is_array($resource['purchase_units'][0] ?? null) ? $resource['purchase_units'][0] : [];
			$firstCap = is_array($firstUnit['payments']['captures'][0] ?? null) ? $firstUnit['payments']['captures'][0] : null;
			$firstAuth = is_array($firstUnit['payments']['authorizations'][0] ?? null) ? $firstUnit['payments']['authorizations'][0] : null;
			$settlementMeta = [];
			if ($firstCap !== null && is_string($firstCap['id'] ?? null) && trim($firstCap['id']) !== '') {
				$settlementMeta['capture_id'] = trim($firstCap['id']);
				$capCurr = strtoupper(trim((string) ($firstCap['amount']['currency_code'] ?? 'USD')));
				$capScale = Money::zero(preg_match('/^[A-Z]{3}$/', $capCurr) === 1 ? $capCurr : 'USD')->minorUnits;
				[$feeMinor, $netMinor] = $this->extractPayPalFees($firstCap, $capCurr, $capScale);
			}
			if ($firstAuth !== null && is_string($firstAuth['id'] ?? null) && trim($firstAuth['id']) !== '') {
				$settlementMeta['authorization_id'] = trim($firstAuth['id']);
			}
			if ($settlementMeta !== []) {
				$decoded['_settlement_meta'] = $settlementMeta;
			}
		} elseif ($eventType === 'PAYMENT.AUTHORIZATION.VOIDED') {
			$authId = trim((string) ($resource['id'] ?? ''));
			$orderId = trim((string) ($resource['supplementary_data']['related_ids']['order_id'] ?? ''));
			$txExternalRef = $orderId !== '' ? $orderId : ($authId !== '' ? $authId : null);
			$newStatus = TransactionStatus::Canceled;
		} elseif (str_starts_with($eventType, 'BILLING.SUBSCRIPTION.') || $eventType === 'PAYMENT.SALE.COMPLETED') {
			$subId = $eventType === 'PAYMENT.SALE.COMPLETED'
				? trim((string) ($resource['billing_agreement_id'] ?? ''))
				: trim((string) ($resource['id'] ?? ''));

			if ($subId !== '') {
				$decoded['_subscription'] = $this->buildSubscriptionWebhookPayload($eventType, $resource, $subId);
			}
			if ($eventType === 'PAYMENT.SALE.COMPLETED') {
				$saleId = trim((string) ($resource['id'] ?? ''));
				$txExternalRef = $saleId !== '' ? $saleId : null;
				$newStatus = TransactionStatus::Success;
			}
		}

		return new WebhookEvent(
			externalEventId: $eventId,
			eventType: strtolower($eventType),
			transactionExternalReference: $txExternalRef,
			transactionHash: $txHash,
			newStatus: $newStatus,
			message: $message,
			payload: $decoded,
			feeMinor: $feeMinor,
			netMinor: $netMinor,
			refund: $refundMeta,
			dispute: $disputeMeta,
		);
	}

	/**
	 * @param array<string, mixed> $gatewayConfig
	 * @throws WireException
	 */
	private function createOrder(
		PaymentIntentRequest $request,
		array $gatewayConfig,
		string $intent,
	): TransactionOutcome {
		if ($request->amount->amountMinor <= 0) {
			throw new WireException('PayPal order amount must be greater than zero.');
		}

		$txHash = $this->extractTxHash($request);
		$refId = $request->payableReference !== '' ? $request->payableReference : ($request->payableId !== '' ? $request->payableId : 'default');

		$purchaseUnits = $this->buildOrderPurchaseUnits($request, $refId, $txHash);

		$experience = [
			'user_action' => 'PAY_NOW',
		];
		$brandName = trim((string) ($gatewayConfig['brand_name'] ?? ''));
		if ($brandName !== '') {
			$experience['brand_name'] = mb_substr($brandName, 0, 127, 'UTF-8');
		}
		$cleanReturnUrl = $this->normalizeHttpUrl($request->returnUrl);
		if ($cleanReturnUrl !== '') {
			$experience['return_url'] = $cleanReturnUrl;
		}
		$cleanCancelUrl = $this->normalizeHttpUrl($request->cancelUrl);
		if ($cleanCancelUrl === '' && $cleanReturnUrl !== '') {
			$sep = str_contains($cleanReturnUrl, '?') ? '&' : '?';
			$cleanCancelUrl = $cleanReturnUrl . $sep . 'canceled=1';
		}
		if ($cleanCancelUrl !== '') {
			$experience['cancel_url'] = $cleanCancelUrl;
		}

		$payload = [
			'intent' => $intent,
			'purchase_units' => $purchaseUnits,
			'payment_source' => [
				'paypal' => [
					'experience_context' => $experience,
				],
			],
		];

		if ($request->customerEmail !== '') {
			$payload['payment_source']['paypal']['email_address'] = trim($request->customerEmail);
		}

		$orderRequestId = trim($request->idempotencyKey);
		if ($orderRequestId === '') {
			$orderRequestId = $txHash !== '' ? 'ord_' . $txHash : 'ord_' . bin2hex(random_bytes(12));
		}

		$order = $this->client()->request(
			'POST',
			'/v2/checkout/orders',
			$gatewayConfig,
			$payload,
			$orderRequestId
		);

		$orderId = trim((string) ($order['id'] ?? ''));
		if ($orderId === '') {
			throw new WireException('PayPal order response did not include an order ID.');
		}

		$approveUrl = self::sanitizePayPalRedirectUrl(self::extractHateoasLink($order, ['payer-action', 'approve']));
		if ($approveUrl === '') {
			throw new WireException('PayPal order response did not include a valid HTTPS PayPal approval URL.');
		}

		return new TransactionOutcome(
			status: TransactionStatus::Redirect,
			externalReference: $orderId,
			message: 'Redirecting to PayPal Checkout.',
			redirectUrl: $approveUrl,
			redirectMethod: 'GET',
			redirectData: [
				'orderId' => $orderId,
				'clientId' => trim((string) ($gatewayConfig['client_id'] ?? '')),
				'intent' => strtolower($intent),
				'currency' => $request->amount->currency,
			],
			rawResponse: $order,
		);
	}

	/**
	 * Build PayPal Orders v2 `purchase_units`, attaching marketplace `payee` and
	 * `payment_instruction.platform_fees` when `$request->splits` are supplied.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function buildOrderPurchaseUnits(PaymentIntentRequest $request, string $refId, string $txHash): array
	{
		if ($request->platformFeeMinor < 0 || ($request->platformFeeMinor > 0 && $request->platformFeeMinor >= $request->amount->amountMinor)) {
			throw new WireException('PayPal platformFeeMinor must be non-negative and less than total order amount.');
		}

		$validSplits = [];
		foreach ($request->splits as $split) {
			$dest = trim((string) ($split['destination'] ?? ($split['destinationAccountId'] ?? '')));
			if ($dest !== '') {
				$splitAmt = (int) ($split['amountMinor'] ?? 0);
				if ($splitAmt < 0) {
					throw new WireException('PayPal split amountMinor cannot be negative.');
				}
				$validSplits[] = [
					'destination' => $dest,
					'amountMinor' => $splitAmt,
					'reference' => trim((string) ($split['reference'] ?? '')),
				];
			}
		}

		$buildPayee = static fn(string $dest): array => str_contains($dest, '@')
			? ['email_address' => $dest]
			: ['merchant_id' => $dest];

		if (count($validSplits) <= 1) {
			if (
				count($validSplits) === 1
				&& $validSplits[0]['amountMinor'] > 0
				&& $validSplits[0]['amountMinor'] !== $request->amount->amountMinor
				&& $validSplits[0]['amountMinor'] !== ($request->amount->amountMinor - $request->platformFeeMinor)
			) {
				throw new WireException('PayPal single-split amountMinor must match total order amount or net amount after platformFeeMinor.');
			}
			$unit = [
				'reference_id' => substr($refId, 0, 256),
				'amount' => $this->formatPayPalMoney($request->amount),
			];
			if ($request->description !== '') {
				$unit['description'] = mb_substr(trim($request->description), 0, 127, 'UTF-8');
			}
			if ($txHash !== '') {
				$unit['custom_id'] = substr($txHash, 0, 127);
			}
			if (count($validSplits) === 1) {
				$unit['payee'] = $buildPayee($validSplits[0]['destination']);
				if ($request->platformFeeMinor > 0) {
					$unit['payment_instruction'] = [
						'disbursement_mode' => 'INSTANT',
						'platform_fees' => [
							[
								'amount' => $this->formatPayPalMoney(
									Money::fromMinor($request->platformFeeMinor, $request->amount->currency, $request->amount->minorUnits)
								),
							],
						],
					];
				}
			}

			return [$unit];
		}

		$splitCount = count($validSplits);
		$explicitSum = 0;
		$hasExplicit = false;
		$hasImplicit = false;
		foreach ($validSplits as $split) {
			if ($split['amountMinor'] > 0) {
				$hasExplicit = true;
				$explicitSum += $split['amountMinor'];
			} else {
				$hasImplicit = true;
			}
		}

		$unitAmounts = [];
		if ($hasExplicit && !$hasImplicit) {
			if ($explicitSum !== $request->amount->amountMinor) {
				throw new WireException('Sum of PayPal marketplace split amounts must equal total order amount.');
			}
			foreach ($validSplits as $split) {
				$unitAmounts[] = $split['amountMinor'];
			}
		} elseif (!$hasExplicit) {
			$allocated = $request->amount->allocate(array_fill(0, $splitCount, 1));
			foreach ($allocated as $m) {
				$unitAmounts[] = $m->amountMinor;
			}
		} else {
			if ($explicitSum >= $request->amount->amountMinor) {
				throw new WireException('Explicit PayPal marketplace split amounts exceed total order amount.');
			}
			$implicitCount = 0;
			foreach ($validSplits as $split) {
				if ($split['amountMinor'] === 0) {
					$implicitCount++;
				}
			}
			$remMoney = Money::fromMinor($request->amount->amountMinor - $explicitSum, $request->amount->currency, $request->amount->minorUnits);
			$remAllocated = $remMoney->allocate(array_fill(0, $implicitCount, 1));
			$remIdx = 0;
			foreach ($validSplits as $split) {
				$unitAmounts[] = $split['amountMinor'] > 0
					? $split['amountMinor']
					: $remAllocated[$remIdx++]->amountMinor;
			}
		}

		$allocatedFees = [];
		if ($request->platformFeeMinor > 0) {
			$feeMoney = Money::fromMinor($request->platformFeeMinor, $request->amount->currency, $request->amount->minorUnits);
			$allocatedFees = $feeMoney->allocate($unitAmounts);
		}

		$units = [];
		foreach ($validSplits as $idx => $split) {
			$unitMinor = $unitAmounts[$idx];
			if ($unitMinor <= 0) {
				throw new WireException('Each PayPal marketplace purchase unit must have a positive amount.');
			}
			$unitFeeMinor = isset($allocatedFees[$idx]) ? $allocatedFees[$idx]->amountMinor : 0;
			if ($unitFeeMinor >= $unitMinor) {
				throw new WireException('PayPal platform fee for a purchase unit cannot equal or exceed unit amount.');
			}

			$unitRef = $split['reference'] !== '' ? $split['reference'] : ($refId . '-' . ($idx + 1));
			$unit = [
				'reference_id' => substr($unitRef, 0, 256),
				'amount' => $this->formatPayPalMoney(
					Money::fromMinor($unitMinor, $request->amount->currency, $request->amount->minorUnits)
				),
				'payee' => $buildPayee($split['destination']),
			];
			if ($idx === 0) {
				if ($request->description !== '') {
					$unit['description'] = mb_substr(trim($request->description), 0, 127, 'UTF-8');
				}
				if ($txHash !== '') {
					$unit['custom_id'] = substr($txHash, 0, 127);
				}
			}
			if ($unitFeeMinor > 0) {
				$unit['payment_instruction'] = [
					'disbursement_mode' => 'INSTANT',
					'platform_fees' => [
						[
							'amount' => $this->formatPayPalMoney(
								Money::fromMinor($unitFeeMinor, $request->amount->currency, $request->amount->minorUnits)
							),
						],
					],
				];
			}

			$units[] = $unit;
		}

		return $units;
	}

	/**
	 * @param array<string, mixed> $order
	 * @throws WireException
	 */
	private function assertOrderMatchesTransaction(array $order, string $expectedOrderId, TransactionRecord $tx): void
	{
		$returnedId = trim((string) ($order['id'] ?? ''));
		if ($returnedId !== '' && $returnedId !== $expectedOrderId) {
			throw new WireException('Retrieved PayPal order ID does not match transaction reference.');
		}

		$units = is_array($order['purchase_units'] ?? null) ? $order['purchase_units'] : [];
		if ($units === []) {
			throw new WireException('PayPal order response is missing purchase_units.');
		}

		$expectedCurrency = strtoupper(trim($tx->paymentAmount->currency));
		$totalOrderMinor = 0;
		$foundCustomId = '';

		foreach ($units as $unit) {
			if (!is_array($unit)) {
				continue;
			}
			$unitCustomId = trim((string) ($unit['custom_id'] ?? ''));
			if ($unitCustomId !== '' && $foundCustomId === '') {
				$foundCustomId = $unitCustomId;
			}

			$amtObj = is_array($unit['amount'] ?? null) ? $unit['amount'] : [];
			$orderCurrency = strtoupper(trim((string) ($amtObj['currency_code'] ?? '')));
			if ($orderCurrency === '' || $orderCurrency !== $expectedCurrency) {
				throw new WireException("PayPal order currency '{$orderCurrency}' does not match expected '{$expectedCurrency}'.");
			}

			$unitMinor = $this->parsePayPalMoneyMinorStrict($amtObj['value'] ?? null, $expectedCurrency, $tx->paymentAmount->minorUnits);
			if ($unitMinor <= 0) {
				throw new WireException('PayPal order purchase unit amount is missing or invalid.');
			}
			$totalOrderMinor += $unitMinor;
		}

		if ($foundCustomId !== '' && $tx->hash !== '' && !hash_equals(strtolower($tx->hash), strtolower($foundCustomId))) {
			throw new WireException('PayPal order custom_id hash metadata mismatch.');
		}

		if ($tx->paymentAmount->amountMinor > 0 && $totalOrderMinor < $tx->paymentAmount->amountMinor) {
			throw new WireException('PayPal order amount is less than expected transaction amount.');
		}
	}

	/**
	 * @param array<string, mixed> $order
	 */
	private function mapOrderToOutcome(
		array $order,
		string $orderId,
		TransactionRecord $tx,
		string $orderStatus,
	): TransactionOutcome {
		$units = is_array($order['purchase_units'] ?? null) ? $order['purchase_units'] : [];
		$captureIds = [];
		$authIds = [];
		$feeMinor = 0;
		$netMinor = 0;
		$hasDeclinedCapture = false;
		$hasPendingCapture = false;
		$hasVoidedAuth = false;

		foreach ($units as $unit) {
			if (!is_array($unit)) {
				continue;
			}
			$paymentsBlock = is_array($unit['payments'] ?? null) ? $unit['payments'] : [];
			$captures = is_array($paymentsBlock['captures'] ?? null) ? $paymentsBlock['captures'] : [];
			$authorizations = is_array($paymentsBlock['authorizations'] ?? null) ? $paymentsBlock['authorizations'] : [];

			foreach ($captures as $cap) {
				if (!is_array($cap)) {
					continue;
				}
				$cid = trim((string) ($cap['id'] ?? ''));
				if ($cid !== '') {
					$captureIds[] = $cid;
				}
				[$cFee, $cNet] = $this->extractPayPalFees($cap, $tx->paymentAmount->currency, $tx->paymentAmount->minorUnits);
				$feeMinor += $cFee;
				$netMinor += $cNet;

				$capStatus = strtoupper(trim((string) ($cap['status'] ?? '')));
				if (in_array($capStatus, ['DECLINED', 'FAILED'], true)) {
					$hasDeclinedCapture = true;
				} elseif ($capStatus === 'PENDING') {
					$hasPendingCapture = true;
				}
			}

			foreach ($authorizations as $auth) {
				if (!is_array($auth)) {
					continue;
				}
				$aid = trim((string) ($auth['id'] ?? ''));
				if ($aid !== '') {
					$authIds[] = $aid;
				}
				$authStatus = strtoupper(trim((string) ($auth['status'] ?? '')));
				if (in_array($authStatus, ['DENIED', 'EXPIRED', 'FAILED'], true)) {
					$hasDeclinedCapture = true;
				} elseif ($authStatus === 'VOIDED') {
					$hasVoidedAuth = true;
				} elseif ($authStatus === 'PENDING') {
					$hasPendingCapture = true;
				}
			}
		}

		$captureId = $captureIds[0] ?? '';
		$authId = $authIds[0] ?? '';

		$enriched = $order;
		$enriched['order_id'] = $orderId;
		if ($captureId !== '') {
			$enriched['capture_id'] = $captureId;
		}
		if (count($captureIds) > 1) {
			$enriched['capture_ids'] = $captureIds;
		}
		if ($authId !== '') {
			$enriched['authorization_id'] = $authId;
		}

		$status = match ($orderStatus) {
			'COMPLETED' => TransactionStatus::Success,
			'VOIDED' => TransactionStatus::Canceled,
			default => TransactionStatus::Pending,
		};

		if ($hasDeclinedCapture) {
			$status = TransactionStatus::Failed;
		} elseif ($hasVoidedAuth && $captureIds === []) {
			$status = TransactionStatus::Canceled;
		} elseif ($hasPendingCapture) {
			$status = TransactionStatus::Pending;
		}

		return new TransactionOutcome(
			status: $status,
			externalReference: $orderId,
			message: match ($status) {
				TransactionStatus::Success => $authId !== '' && $captureId === '' ? 'PayPal authorization completed.' : 'PayPal order completed.',
				TransactionStatus::Canceled => 'PayPal order canceled.',
				TransactionStatus::Failed => 'PayPal payment declined.',
				default => 'PayPal order awaiting completion.',
			},
			settledAmount: $status === TransactionStatus::Success ? $tx->paymentAmount : null,
			rawResponse: $enriched,
			feeMinor: $feeMinor,
			netMinor: $netMinor,
		);
	}

	/**
	 * @param array<string, mixed> $resource
	 * @return array<string, mixed>
	 */
	private function buildSubscriptionWebhookPayload(string $eventType, array $resource, string $subId): array
	{
		$status = match ($eventType) {
			'BILLING.SUBSCRIPTION.ACTIVATED', 'PAYMENT.SALE.COMPLETED' => 'active',
			'BILLING.SUBSCRIPTION.SUSPENDED' => 'paused',
			'BILLING.SUBSCRIPTION.CANCELLED' => 'canceled',
			'BILLING.SUBSCRIPTION.EXPIRED' => 'expired',
			'BILLING.SUBSCRIPTION.PAYMENT.FAILED' => 'past_due',
			default => self::mapPayPalSubscriptionStatus((string) ($resource['status'] ?? 'active')),
		};

		$eventKind = match ($eventType) {
			'PAYMENT.SALE.COMPLETED' => 'invoice_paid',
			'BILLING.SUBSCRIPTION.PAYMENT.FAILED' => 'invoice_payment_failed',
			'BILLING.SUBSCRIPTION.CANCELLED' => 'canceled',
			'BILLING.SUBSCRIPTION.SUSPENDED' => 'paused',
			'BILLING.SUBSCRIPTION.ACTIVATED' => 'activated',
			default => 'updated',
		};

		$amtObj = is_array($resource['amount'] ?? null)
			? $resource['amount']
			: (is_array($resource['billing_info']['last_payment']['amount'] ?? null) ? $resource['billing_info']['last_payment']['amount'] : []);
		$rawSubCurrency = strtoupper(trim((string) ($amtObj['currency_code'] ?? ($amtObj['currency'] ?? ''))));
		$currency = preg_match('/^[A-Z]{3}$/', $rawSubCurrency) === 1 ? $rawSubCurrency : '';
		$rawVal = $amtObj['value'] ?? ($amtObj['total'] ?? null);
		$amountMinor = $this->parsePayPalMoneyMinor($rawVal, $currency !== '' ? $currency : 'USD');

		$invoiceStatus = match ($eventType) {
			'PAYMENT.SALE.COMPLETED' => 'paid',
			'BILLING.SUBSCRIPTION.PAYMENT.FAILED' => 'failed',
			default => '',
		};

		$customSubId = trim((string) ($resource['custom_id'] ?? ''));
		$periodStart = trim((string) ($resource['billing_info']['last_payment']['time'] ?? ($resource['start_time'] ?? '')));
		$periodEnd = trim((string) ($resource['billing_info']['next_billing_time'] ?? ''));

		$subPayload = [
			'event_kind' => $eventKind,
			'external_subscription_id' => $subId,
			'external_customer_id' => trim((string) ($resource['subscriber']['payer_id'] ?? '')),
			'status' => $status,
			'invoice_status' => $invoiceStatus,
			'plan_ref' => trim((string) ($resource['plan_id'] ?? '')),
			'amount_minor' => $amountMinor,
			'currency' => $currency,
			'tax_minor' => 0,
			'invoice_id' => $eventType === 'PAYMENT.SALE.COMPLETED' ? trim((string) ($resource['id'] ?? '')) : '',
			'invoice_number' => '',
			'invoice_pdf_url' => '',
		];
		if ($customSubId !== '') {
			$subPayload['subscription_id'] = $customSubId;
		}
		if ($periodStart !== '') {
			$subPayload['current_period_start'] = $periodStart;
		}
		if ($periodEnd !== '') {
			$subPayload['current_period_end'] = $periodEnd;
		}

		return $subPayload;
	}

	/**
	 * @return array{currency_code: string, value: string}
	 */
	private function formatPayPalMoney(Money $money): array
	{
		$currency = strtoupper(trim($money->currency));
		if (isset(self::ZERO_DECIMAL_CURRENCIES[$currency])) {
			if ($money->minorUnits > 0) {
				$factor = 10 ** $money->minorUnits;
				if (($money->amountMinor % $factor) !== 0) {
					throw new WireException("PayPal zero-decimal currency '{$currency}' does not support fractional sub-units.");
				}
				$whole = (string) intdiv($money->amountMinor, $factor);
			} else {
				$whole = (string) $money->amountMinor;
			}

			return [
				'currency_code' => $currency,
				'value' => $whole,
			];
		}

		return [
			'currency_code' => $currency,
			'value' => $money->toMajorString(),
		];
	}

	/**
	 * @param array<string, mixed> $captureObj
	 * @return array{0: int, 1: int}
	 */
	private function extractPayPalFees(array $captureObj, string $currency, int $minorUnits): array
	{
		$breakdown = is_array($captureObj['seller_receivable_breakdown'] ?? null)
			? $captureObj['seller_receivable_breakdown']
			: (is_array($captureObj['seller_payable_breakdown'] ?? null) ? $captureObj['seller_payable_breakdown'] : null);
		if ($breakdown === null) {
			return [0, 0];
		}

		$expectedCurrency = strtoupper(trim($currency));
		$feeObj = is_array($breakdown['paypal_fee'] ?? null) ? $breakdown['paypal_fee'] : [];
		$netObj = is_array($breakdown['net_amount'] ?? null) ? $breakdown['net_amount'] : [];

		$feeCurrency = strtoupper(trim((string) ($feeObj['currency_code'] ?? '')));
		$netCurrency = strtoupper(trim((string) ($netObj['currency_code'] ?? '')));

		$feeMinor = ($feeCurrency === '' || $feeCurrency === $expectedCurrency)
			? $this->parsePayPalMoneyMinor($feeObj['value'] ?? null, $currency, $minorUnits)
			: 0;
		$netMinor = ($netCurrency === '' || $netCurrency === $expectedCurrency)
			? $this->parsePayPalMoneyMinor($netObj['value'] ?? null, $currency, $minorUnits)
			: 0;

		return [$feeMinor, $netMinor];
	}

	private function parsePayPalMoneyMinor(mixed $value, string $currency, ?int $minorUnits = null): int
	{
		try {
			return $this->parsePayPalMoneyMinorStrict($value, $currency, $minorUnits);
		} catch (WireException) {
			return 0;
		}
	}

	/**
	 * @throws WireException
	 */
	private function parsePayPalMoneyMinorStrict(mixed $value, string $currency, ?int $minorUnits = null): int
	{
		if (!is_string($value) && !is_int($value) && !is_float($value)) {
			throw new WireException('PayPal monetary value is missing or non-scalar.');
		}
		$clean = trim((string) $value);
		if ($clean === '' || !is_numeric($clean)) {
			throw new WireException('PayPal monetary value is not numeric.');
		}
		$normCurr = preg_match('/^[A-Z]{3}$/', strtoupper(trim($currency))) === 1 ? strtoupper(trim($currency)) : 'USD';
		$scale = $minorUnits ?? Money::zero($normCurr)->minorUnits;
		if ($scale === 0 && preg_match('/^(-?\d+)\.0+$/', $clean, $m) === 1) {
			$clean = $m[1];
		}
		try {
			return max(0, Money::fromMajor($clean, $normCurr, $minorUnits)->amountMinor);
		} catch (\InvalidArgumentException|\OverflowException $e) {
			throw new WireException('Invalid PayPal monetary value: ' . $e->getMessage(), 0, $e);
		}
	}

	private function resolveAuthorizationId(TransactionRecord $tx): string
	{
		$candidates = [
			$tx->responseData['authorization_id'] ?? null,
			$tx->externalReference,
		];
		foreach ($candidates as $cand) {
			if (is_string($cand) && trim($cand) !== '') {
				return trim($cand);
			}
		}

		return '';
	}

	/**
	 * Resolve all captured payment slices for a settled transaction (supports multi-split marketplace orders).
	 *
	 * @return list<array{id: string, amountMinor: int, currency: string}>
	 */
	private function resolveCapturesForRefund(TransactionRecord $tx): array
	{
		$captures = [];
		$defaultCurrency = $tx->paymentAmount->currency;
		$defaultMinorUnits = $tx->paymentAmount->minorUnits;
		$units = is_array($tx->responseData['purchase_units'] ?? null) ? $tx->responseData['purchase_units'] : [];
		foreach ($units as $unit) {
			if (!is_array($unit)) {
				continue;
			}
			$payments = is_array($unit['payments'] ?? null) ? $unit['payments'] : [];
			$unitCaptures = is_array($payments['captures'] ?? null) ? $payments['captures'] : [];
			foreach ($unitCaptures as $cap) {
				if (!is_array($cap)) {
					continue;
				}
				$capId = trim((string) ($cap['id'] ?? ''));
				if ($capId === '') {
					continue;
				}
				$capAmtObj = is_array($cap['amount'] ?? null) ? $cap['amount'] : [];
				$capCurr = strtoupper(trim((string) ($capAmtObj['currency_code'] ?? $defaultCurrency)));
				$capMinorUnits = $capCurr === strtoupper($defaultCurrency) ? $defaultMinorUnits : null;
				$capMinor = $this->parsePayPalMoneyMinor($capAmtObj['value'] ?? null, $capCurr, $capMinorUnits);
				$captures[] = [
					'id' => $capId,
					'amountMinor' => $capMinor,
					'currency' => $capCurr,
				];
			}
		}

		if ($captures !== []) {
			return $captures;
		}

		$singleId = $this->resolveCaptureId($tx);
		if ($singleId === '') {
			return [];
		}

		return [[
			'id' => $singleId,
			'amountMinor' => $tx->paymentAmount->amountMinor,
			'currency' => $defaultCurrency,
		]];
	}

	private function resolveCaptureId(TransactionRecord $tx): string
	{
		$candidates = [
			$tx->responseData['capture_id'] ?? null,
			$tx->externalReference,
		];
		foreach ($candidates as $cand) {
			if (is_string($cand) && trim($cand) !== '') {
				return trim($cand);
			}
		}

		return '';
	}

	private function extractTxHash(PaymentIntentRequest $request): string
	{
		$metaHash = trim((string) ($request->metadata['tx_hash'] ?? ''));
		if ($metaHash !== '') {
			return $metaHash;
		}
		if (preg_match('#/_payments/return/([a-f0-9]{64})\b#i', $request->returnUrl, $m) === 1) {
			return strtolower($m[1]);
		}

		return '';
	}

	/**
	 * @param array<string, mixed> $obj
	 * @param list<string> $rels
	 */
	private static function extractHateoasLink(array $obj, array $rels): string
	{
		$links = is_array($obj['links'] ?? null) ? $obj['links'] : [];
		foreach ($rels as $targetRel) {
			foreach ($links as $link) {
				if (!is_array($link)) {
					continue;
				}
				if (strtolower(trim((string) ($link['rel'] ?? ''))) === $targetRel) {
					$href = trim((string) ($link['href'] ?? ''));
					if ($href !== '') {
						return $href;
					}
				}
			}
		}

		return '';
	}

	/**
	 * Ensure browser redirect / approval / onboarding HATEOAS links use HTTPS on `paypal.com` or `*.paypal.com`.
	 */
	private static function sanitizePayPalRedirectUrl(string $raw): string
	{
		$clean = trim($raw);
		if ($clean === '' || preg_match('/[\x00-\x1F\x7F]/', $clean) === 1) {
			return '';
		}
		$parts = parse_url($clean);
		if (!is_array($parts)) {
			return '';
		}
		$scheme = strtolower((string) ($parts['scheme'] ?? ''));
		$host = strtolower(trim((string) ($parts['host'] ?? '')));
		$isValidHostname = preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/', $host) === 1;
		$isPayPalHost = $isValidHostname && ($host === 'paypal.com' || str_ends_with($host, '.paypal.com'));
		if (
			$scheme !== 'https'
			|| !$isPayPalHost
			|| isset($parts['user'])
			|| isset($parts['pass'])
			|| (isset($parts['port']) && (int) $parts['port'] !== 443)
		) {
			return '';
		}

		return $clean;
	}

	/**
	 * @param array<string, mixed> $resource
	 */
	private static function extractCaptureIdFromLinks(array $resource): string
	{
		$upHref = self::extractHateoasLink($resource, ['up']);
		if ($upHref !== '' && preg_match('#/captures/([A-Za-z0-9_-]{4,64})#', $upHref, $m) === 1) {
			return $m[1];
		}

		return '';
	}

	private static function mapPayPalSubscriptionStatus(string $raw): string
	{
		return match (strtoupper(trim($raw))) {
			'ACTIVE' => 'active',
			'SUSPENDED' => 'paused',
			'CANCELLED' => 'canceled',
			'EXPIRED' => 'expired',
			default => 'incomplete',
		};
	}

	/**
	 * @return array{0: string, 1: string}
	 */
	private static function splitName(string $fullName): array
	{
		$parts = preg_split('/\s+/', trim($fullName), 2) ?: [];
		$given = trim((string) ($parts[0] ?? 'Customer'));
		$surname = trim((string) ($parts[1] ?? 'User'));

		return [$given !== '' ? $given : 'Customer', $surname !== '' ? $surname : 'User'];
	}

	/**
	 * @throws WireException
	 */
	private static function assertValidPayPalId(string $id, string $label): void
	{
		if (preg_match('/^[A-Za-z0-9_-]{3,128}$/', trim($id)) !== 1) {
			throw new WireException("Invalid PayPal {$label} identifier.");
		}
	}

	/**
	 * Infer transaction status for `CHECKOUT.ORDER.COMPLETED` webhooks by inspecting embedded capture/authorization statuses.
	 *
	 * @param array<string, mixed> $resource
	 */
	private static function inferOrderWebhookStatus(array $resource): TransactionStatus
	{
		$units = is_array($resource['purchase_units'] ?? null) ? $resource['purchase_units'] : [];
		$hasPending = false;
		$hasVoided = false;
		$hasCaptures = false;
		foreach ($units as $unit) {
			if (!is_array($unit)) {
				continue;
			}
			$payments = is_array($unit['payments'] ?? null) ? $unit['payments'] : [];
			foreach ((is_array($payments['captures'] ?? null) ? $payments['captures'] : []) as $cap) {
				if (!is_array($cap)) {
					continue;
				}
				$hasCaptures = true;
				$st = strtoupper(trim((string) ($cap['status'] ?? '')));
				if (in_array($st, ['DECLINED', 'FAILED'], true)) {
					return TransactionStatus::Failed;
				}
				if ($st === 'PENDING') {
					$hasPending = true;
				}
			}
			foreach ((is_array($payments['authorizations'] ?? null) ? $payments['authorizations'] : []) as $auth) {
				if (!is_array($auth)) {
					continue;
				}
				$st = strtoupper(trim((string) ($auth['status'] ?? '')));
				if (in_array($st, ['DENIED', 'EXPIRED', 'FAILED'], true)) {
					return TransactionStatus::Failed;
				}
				if ($st === 'VOIDED') {
					$hasVoided = true;
				} elseif ($st === 'PENDING') {
					$hasPending = true;
				}
			}
		}

		if ($hasVoided && !$hasCaptures) {
			return TransactionStatus::Canceled;
		}
		if ($hasPending) {
			return TransactionStatus::Pending;
		}

		return TransactionStatus::Success;
	}

	private function normalizeHttpUrl(string $rawUrl): string
	{
		$clean = trim($rawUrl);
		if ($clean === '') {
			return '';
		}
		if (str_starts_with($clean, '/') && !str_starts_with($clean, '//')) {
			$root = $this->wire() instanceof ProcessWire
				? rtrim((string) $this->wire()->config->urls->httpRoot, '/')
				: '';
			if ($root === '' || !preg_match('#^https?://#i', $root)) {
				$host = $this->wire() instanceof ProcessWire
					? trim((string) $this->wire()->config->httpHost)
					: '';
				$root = 'https://' . ($host !== '' ? $host : 'localhost');
			}
			$clean = $root . $clean;
		}

		return self::sanitizeHttpUrl($clean);
	}

	private static function sanitizeHttpUrl(string $rawUrl): string
	{
		$clean = trim($rawUrl);
		if ($clean === '' || preg_match('/[\x00-\x1F\x7F]/', $clean) === 1) {
			return '';
		}
		$parts = parse_url($clean);
		$scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
		if (!is_array($parts) || !in_array($scheme, ['https', 'http'], true) || trim((string) ($parts['host'] ?? '')) === '') {
			return '';
		}

		return $clean;
	}

	private function client(): PayPalHttpClient
	{
		$transport = $this->http();
		if ($this->httpClient === null || $this->httpClientTransport !== $transport) {
			$this->httpClient = new PayPalHttpClient($transport);
			$this->httpClientTransport = $transport;
			$this->webhookVerifier = null;
		}

		return $this->httpClient;
	}

	private function verifier(): PayPalWebhookVerifier
	{
		if ($this->explicitVerifier !== null) {
			return $this->explicitVerifier;
		}
		if ($this->webhookVerifier === null) {
			$this->webhookVerifier = new PayPalWebhookVerifier($this->client());
		}

		return $this->webhookVerifier;
	}
}
