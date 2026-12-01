<?php

/**
 * Dev helper: print translation keys missing from lang/pt_BR.json and lang/es_419.json.
 * Usage: php tests/Support/i18n-missing.php [--json]
 */
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$missing = [];
foreach (Tests\Support\I18nCatalog::LOCALES as $locale) {
    $missing[$locale] = Tests\Support\I18nCatalog::missing($locale);
}
if (in_array('--json', $argv, true)) {
    echo json_encode(array_values(array_unique(array_merge(...array_values($missing)))), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
echo 'Total keys: '.count(Tests\Support\I18nCatalog::keys()).PHP_EOL;
foreach ($missing as $locale => $list) {
    echo "{$locale}: ".count($list).' missing'.PHP_EOL;
}
