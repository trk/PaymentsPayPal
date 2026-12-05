<?php // __(file-not-translatable)

declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

describe('PaymentsPayPal architecture and layering invariants', function (): void {
	it('contains zero prohibited third-party brand analogies or debug placeholders', function (): void {
		$root = dirname(__DIR__, 2);
		$forbidden = [
			'YOOtheme', 'SEOmatic', 'Retour', 'Verbb', 'Formie', 'Directus', 'Statamic',
			'Filament', 'WordPress', 'Laravel', 'Eloquent', 'Artisan', 'Lucide', 'Tabler',
			'shadcn', 'Figma', 'Iconify', 'Shopify', 'Craft', 'Braintree', 'Adyen',
			'Klarna', 'Mollie', 'Stripe', 'Paddle', 'Iyzico', 'TODO', 'FIXME', 'TBD',
		];

		$iter = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
		);

		$violations = [];
		foreach ($iter as $file) {
			if (!$file instanceof SplFileInfo || !$file->isFile()) {
				continue;
			}
			$path = str_replace('\\', '/', $file->getPathname());
			if (
				str_contains($path, '/node_modules/')
				|| str_contains($path, '/vendor/')
				|| str_contains($path, '/tests/Unit/LayeringTest.php')
			) {
				continue;
			}
			$ext = strtolower($file->getExtension());
			if (!in_array($ext, ['php', 'md', 'json', 'neon'], true)) {
				continue;
			}
			$content = file_get_contents($path);
			if (!is_string($content)) {
				continue;
			}
			foreach ($forbidden as $term) {
				if (preg_match('/\b' . preg_quote($term, '/') . '\b/i', $content) === 1) {
					$violations[] = basename($path) . ':' . $term;
				}
			}
		}

		expect($violations)->toBe([]);
	});

	it('prevents sibling module leakage outside Payments contracts', function (): void {
		$root = dirname(__DIR__, 2);
		$multiWordSiblings = [
			'PaymentsStripe', 'PaymentsPaddle', 'PaymentsIyzico',
			'ProcessCommerce', 'ProcessCharter', 'ProcessTour', 'ProcessCampaign',
			'ProcessAccount', 'ProcessHeadless', 'ProcessBlocks', 'ProcessForms',
			'ProcessNavigation', 'ProcessSeo', 'ProcessAi', 'ProcessContacts',
			'ProcessCurrency', 'ProcessPackages', 'ProcessEntries',
		];
		$singleWordSiblings = [
			'Commerce', 'Charter', 'Tour', 'Campaign', 'Account', 'Headless',
			'Blocks', 'Forms', 'Navigation', 'Seo', 'Ai', 'Contacts',
			'Packages', 'Entries', 'React', 'Inertia',
		];

		$iter = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
		);

		$leaks = [];
		foreach ($iter as $file) {
			if (!$file instanceof SplFileInfo || !$file->isFile()) {
				continue;
			}
			$path = str_replace('\\', '/', $file->getPathname());
			if (
				str_contains($path, '/vendor/')
				|| str_contains($path, '/node_modules/')
				|| str_contains($path, '/tests/')
				|| strtolower($file->getExtension()) !== 'php'
			) {
				continue;
			}
			$content = (string) file_get_contents($path);
			foreach ($multiWordSiblings as $mod) {
				if (preg_match('/\b' . preg_quote($mod, '/') . '\b/', $content) === 1) {
					$leaks[] = basename($path) . ' -> ' . $mod;
				}
			}
			foreach ($singleWordSiblings as $mod) {
				$quoted = preg_quote($mod, '/');
				$structuralPattern = '/(?:'
					. 'Totoglu\\\\{1,2}' . $quoted . '\b'
					. '|ProcessWire\\\\' . $quoted . '\b'
					. '|\b(?:new|extends|implements|instanceof)\s+' . $quoted . '\b'
					. '|\b' . $quoted . '::'
					. '|->(?:get|getModule|isInstalled|getModuleInfo|getModuleInfoVerbose|getConfig|getModuleID)\(\s*[\'"]' . $quoted . '[\'"]'
					. '|\b' . $quoted . '\.module\.php'
					. '|\/' . $quoted . '\/'
					. ')/';
				if (preg_match($structuralPattern, $content) === 1) {
					$leaks[] = basename($path) . ' -> ' . $mod;
				}
			}
		}

		expect($leaks)->toBe([]);
	});

	it('enforces canonical composer manifest, pure lazy getModuleInfo, strict types, and non-translatable test headers', function (): void {
		$root = dirname(__DIR__, 2);
		/** @var array{name?: string, require?: array<string, string>} $composer */
		$composer = json_decode((string) file_get_contents($root . '/composer.json'), true, 16, JSON_THROW_ON_ERROR);
		expect($composer['name'] ?? '')->toBe('trk/processwire-payments-paypal')
			->and($composer['require'] ?? [])->toHaveKey('trk/processwire-payments');

		$info = (require dirname(__DIR__, 2) . '/PaymentsPayPal.info.php');
		expect($info['autoload'])->toBeFalse()
			->and($info['singular'])->toBeTrue()
			->and($info['paymentsDriver'])->toBeTrue();

		$iter = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
		);
		foreach ($iter as $file) {
			if (!$file instanceof SplFileInfo || !$file->isFile() || strtolower($file->getExtension()) !== 'php') {
				continue;
			}
			$path = str_replace('\\', '/', $file->getPathname());
			if (str_contains($path, '/vendor/')) {
				continue;
			}
			$content = (string) file_get_contents($path);
			expect(str_contains($content, 'declare(strict_types=1);'))->toBeTrue($path);

			if (str_contains($path, '/tests/')) {
				$firstLine = strtok($content, "\r\n");
				expect($firstLine)->toBe('<?php // __(file-not-translatable)', $path);
			}
		}
	});
});
