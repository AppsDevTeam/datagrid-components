<?php

declare(strict_types=1);

use Tester\Assert;

require __DIR__ . '/bootstrap.php';

/**
 * Skripty sablon gridu bez jQuery. Fancyadmin od 2.15 jQuery nema a nenastavuje window.$ (fancyadmin 392e0c5),
 * skript gridu pak na kazde strance s gridem spadl na "$ is not defined".
 */

foreach (glob(__DIR__ . '/../src/*/*.latte') ?: [] as $file) {
	$source = (string) file_get_contents($file);
	preg_match_all('~<script\b[^>]*>(.*?)</script>~s', $source, $scripts);

	test(basename($file) . ': skript nepouziva jQuery', function () use ($scripts) {
		foreach ($scripts[1] as $script) {
			Assert::notMatch('~(?<![\w.])(\$|jQuery)\s*\(~', $script);
		}
	});
}
