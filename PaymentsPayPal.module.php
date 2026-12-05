<?php

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\Payments\Service\DriverRegistry;
use Totoglu\PaymentsPayPal\PayPalGateway;

class PaymentsPayPal extends WireData implements Module
{
	private bool $hookRegistered = false;

	private ?PayPalGateway $gateway = null;

	public function __construct()
	{
		parent::__construct();
		if ($this->wire() !== null) {
			$this->registerNamespaces();
		}
	}

	public function wired(): void
	{
		parent::wired();
		$this->registerNamespaces();
	}

	public function init(): void
	{
		$this->registerNamespaces();
		if ($this->hookRegistered) {
			return;
		}
		$this->hookRegistered = true;

		$this->addHookAfter('Payments::registerDrivers', function (HookEvent $event): void {
			$registry = $event->arguments(0);
			if ($registry instanceof DriverRegistry) {
				$registry->registerDriver($this->gateway());
			}
		});
	}

	public function gateway(): PayPalGateway
	{
		if ($this->gateway === null) {
			$this->registerNamespaces();
			$gateway = new PayPalGateway();
			$this->wire($gateway);
			$this->gateway = $gateway;
		}

		return $this->gateway;
	}

	private function registerNamespaces(): void
	{
		$this->wire()->classLoader->addNamespace('Totoglu\\PaymentsPayPal', __DIR__ . '/src/');
	}
}
