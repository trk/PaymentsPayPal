<?php // __(file-not-translatable)

declare(strict_types=1);

namespace ProcessWire;

$projectRoot = dirname(__DIR__, 4);
if (is_file($projectRoot . '/vendor/autoload.php')) {
	require_once $projectRoot . '/vendor/autoload.php';
}

spl_autoload_register(static function (string $class): void {
	$prefix = 'Totoglu\\PaymentsPayPal\\';
	if (!str_starts_with($class, $prefix)) {
		return;
	}
	$relative = substr($class, strlen($prefix));
	$file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', $relative) . '.php';
	if (is_file($file)) {
		require_once $file;
	}
});

$bootstrapPw = ProcessWire::getCurrentInstance();
if ($bootstrapPw instanceof ProcessWire) {
	$loader = $bootstrapPw->classLoader;
	$loader->addNamespace('Totoglu\\PaymentsPayPal', dirname(__DIR__) . '/src/');

	$moduleRoot = dirname(__DIR__, 2);
	$depMap = [
		'Totoglu\\Inertia' => $moduleRoot . '/Inertia/src/',
		'Totoglu\\React' => $moduleRoot . '/React/src/',
		'Totoglu\\Entries' => $moduleRoot . '/Entries/src/',
		'Totoglu\\Contacts' => $moduleRoot . '/Contacts/src/',
		'Totoglu\\Currency' => $moduleRoot . '/Currency/src/',
		'Totoglu\\Payments' => $moduleRoot . '/Payments/src/',
	];
	foreach ($depMap as $ns => $dir) {
		if (is_dir($dir)) {
			$loader->addNamespace($ns, $dir);
		}
	}

	foreach ([
		$moduleRoot . '/Inertia/Inertia.module.php',
		$moduleRoot . '/React/React.module.php',
		$moduleRoot . '/Entries/EntriesField.php',
		$moduleRoot . '/Entries/Entries.module.php',
		$moduleRoot . '/Contacts/Contacts.module.php',
		$moduleRoot . '/Currency/Currency.module.php',
		$moduleRoot . '/Payments/Payments.module.php',
		dirname(__DIR__) . '/PaymentsPayPal.module.php',
	] as $modFile) {
		if (is_file($modFile)) {
			require_once $modFile;
		}
	}
}

/**
 * Boot Payments and PaymentsPayPal for Pest unit and feature tests.
 *
 * @return array{payments: Payments, paypal: PaymentsPayPal}
 */
function bootPaymentsPayPalForTesting(): array
{
	$pw = ProcessWire::getCurrentInstance();
	if (!$pw instanceof ProcessWire) {
		throw new \RuntimeException('ProcessWire instance is not booted.');
	}

	$modules = $pw->modules;
	foreach (['Inertia', 'React', 'Entries', 'Contacts', 'Currency', 'Payments'] as $dep) {
		if (!$modules->isInstalled($dep)) {
			if (!$modules->isInstallable($dep)) {
				$modules->resetCache();
			}
			$modules->install($dep);
		}
		$modules->get($dep);
	}

	$payments = Payments::instance($pw);
	if (!$payments instanceof Payments) {
		throw new \RuntimeException('Payments module failed to load.');
	}
	$payments->init();
	$payments->tables()->ensureTables();

	$entries = $modules->get('Entries');
	if ($entries instanceof Entries) {
		\Totoglu\Payments\Storage\PaymentsBlueprints::register($entries, true);
		\Totoglu\Payments\Storage\PaymentsBlueprints::seedDefaults($entries);
	}

	if (!$modules->isInstalled('PaymentsPayPal')) {
		if (!$modules->isInstallable('PaymentsPayPal')) {
			$modules->resetCache();
		}
		$modules->install('PaymentsPayPal');
	}

	$paypal = $modules->get('PaymentsPayPal');
	if (!$paypal instanceof PaymentsPayPal) {
		throw new \RuntimeException('PaymentsPayPal module failed to load.');
	}
	$paypal->init();

	if (!$payments->drivers()->hasDriver('paypal')) {
		$payments->drivers()->reset();
	}

	return [
		'payments' => $payments,
		'paypal' => $paypal,
	];
}
