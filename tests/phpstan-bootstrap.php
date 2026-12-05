<?php // __(file-not-translatable)

declare(strict_types=1);

$paymentsPhpstanBootstrap = dirname(__DIR__, 2) . '/Payments/tests/phpstan-bootstrap.php';
if (is_file($paymentsPhpstanBootstrap)) {
	require_once $paymentsPhpstanBootstrap;
}

if (isset($classLoader) && $classLoader instanceof \ProcessWire\WireClassLoader) {
	$classLoader->addNamespace('Totoglu\\PaymentsPayPal', dirname(__DIR__) . '/src/');
}

$paypalModuleFile = dirname(__DIR__) . '/PaymentsPayPal.module.php';
if (is_file($paypalModuleFile) && !class_exists(\ProcessWire\PaymentsPayPal::class, false)) {
	require_once $paypalModuleFile;
}
