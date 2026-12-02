<?php
// Live check of Marie's protocol recommendation (isolated eval DB, synthetic seed, paid call within the authorized budget).
// Usage: DB_DATABASE="$PWD/database/eval.sqlite" php scripts/protorec-live.php [locale]
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['cache.default' => 'array']);
app()->setLocale(App\Support\Locale::SUPPORTED[$argv[1] ?? 'en'] ?? 'en');
$rad = App\Models\User::where('role', 'radiologist')->where('is_demo', true)->orderBy('id')->firstOrFail();
foreach (App\Models\ImagingCase::where('institution_id', $rad->institution_id)->whereIn('scenario', ['hero', 'routine', 'mri_example', 'worked_example'])->orderBy('id')->get() as $case) {
    $t = microtime(true);
    $r = app(App\Domain\Protocols\ProtocolRecommender::class)->for($case, $rad);
    printf("%s case %d [%s] %.1fs origin=%s status=%s rec=%s\n  why: %s\n  factors: %s\n  safety: %s\n  pending: %d\n",
        $case->scenario, $case->id, $case->modality, microtime(true) - $t, $r['origin'], $r['status'], $r['recommended']['code'] ?? 'none',
        $r['rationale'], implode(' | ', $r['factors']), implode(' | ', $r['safety']), count($r['pending']));
}
