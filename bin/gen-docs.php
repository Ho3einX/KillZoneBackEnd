<?php

declare(strict_types=1);

/**
 * Regenerates api.md and docs/openapi.json from the route table + docs/spec.
 *   php bin/gen-docs.php          write files
 *   php bin/gen-docs.php --check  exit 1 if docs are stale or inconsistent with code
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require __DIR__ . '/lib/ControllerIntrospector.php';
require __DIR__ . '/lib/DocsBuilder.php';

$b = new DocsBuilder($root);
if ($b->problems !== []) {
    fwrite(STDERR, "Documentation problems:\n - " . implode("\n - ", $b->problems) . "\n");
    exit(1);
}
$md = $b->markdown();
$oa = $b->openapiJson();

if (in_array('--check', $argv, true)) {
    $stale = [];
    if (@file_get_contents($root . '/api.md') !== $md) {
        $stale[] = 'api.md';
    }
    if (@file_get_contents($root . '/docs/openapi.json') !== $oa) {
        $stale[] = 'docs/openapi.json';
    }
    if ($stale !== []) {
        fwrite(STDERR, 'Stale: ' . implode(', ', $stale) . " — run php bin/gen-docs.php\n");
        exit(1);
    }
    echo "Docs up to date.\n";
    exit(0);
}

file_put_contents($root . '/api.md', $md);
file_put_contents($root . '/docs/openapi.json', $oa);
echo 'Wrote api.md (' . strlen($md) . " bytes) and docs/openapi.json.\n";
