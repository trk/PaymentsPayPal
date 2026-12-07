<?php

declare(strict_types=1);

namespace ProcessWire;

return [
	'title' => 'Payments — PayPal REST v2 Driver',
	'version' => 11,
	'summary' => 'Standalone PayPal REST v2 payment, hosted/overlay checkout, partial capture/refund, subscription, dispute, and webhook driver for Payments.',
	'href' => 'https://github.com/trk/PaymentsPayPal',
	'author' => 'İskender Totoğlu',
	'icon' => 'credit-card',
	'autoload' => false,
	'singular' => true,
	'permanent' => false,
	'paymentsDriver' => true,
	'requires' => [
		'PHP>=8.4',
		'ProcessWire>=3.0.271',
		'Payments',
	],
];
