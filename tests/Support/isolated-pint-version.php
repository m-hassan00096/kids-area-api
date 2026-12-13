<?php

// Read Composer's installed package metadata without loading the PHP 8.3 tooling autoloader.
$metadataPath = dirname(__DIR__, 2).'/tools/pint/vendor/composer/installed.json';

if (! is_readable($metadataPath)) {
    throw new RuntimeException('Isolated Pint installation metadata is missing.');
}

$metadata = file_get_contents($metadataPath);

if ($metadata === false) {
    throw new RuntimeException('Isolated Pint installation metadata cannot be read.');
}

$installed = json_decode($metadata, true, 512, JSON_THROW_ON_ERROR);

foreach ($installed['packages'] ?? [] as $package) {
    if (($package['name'] ?? null) === 'laravel/pint' && is_string($package['version'] ?? null) && $package['version'] !== '') {
        return $package['version'];
    }
}

throw new RuntimeException('Isolated Pint installed version is missing.');
