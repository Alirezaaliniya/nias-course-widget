<?php
/**
 * Removes unused fonts from the mPDF ttfonts directory after composer install/update.
 * The plugin only uses the bundled Vazir fonts (assets/fonts), so only the DejaVu
 * fallback fonts are kept from mPDF's default set.
 */

$dir = dirname(__DIR__) . '/vendor/mpdf/mpdf/ttfonts';

$keep = [
	'DejaVuSans.ttf',
	'DejaVuSans-Bold.ttf',
	'DejaVuinfo.txt',
];

if (!is_dir($dir)) {
	fwrite(STDOUT, "prune-mpdf-fonts: directory not found, skipping.\n");
	exit(0);
}

$removed = 0;
foreach (new DirectoryIterator($dir) as $file) {
	if ($file->isDot() || !$file->isFile()) {
		continue;
	}
	if (in_array($file->getFilename(), $keep, true)) {
		continue;
	}
	if (@unlink($file->getPathname())) {
		$removed++;
	}
}

fwrite(STDOUT, "prune-mpdf-fonts: removed {$removed} unused file(s) from vendor/mpdf/mpdf/ttfonts.\n");

// Remove Khmer, Thai and Lao line-breaking dictionaries (not used for Persian/English PDFs).
$dataDir = dirname(__DIR__) . '/vendor/mpdf/mpdf/data';
foreach (['linebrdictK.dat', 'linebrdictT.dat', 'linebrdictL.dat'] as $dict) {
	$p = $dataDir . '/' . $dict;
	if (is_file($p)) {
		@unlink($p);
	}
}
