<?php

use App\Support\Release;

it('serves the public About page with both creators, joint credit and a verifiable version', function () {
    $this->get(route('about'))->assertOk()->assertInertia(fn ($p) => $p->component('about')
        ->has('repositoryUrl')->where('release.version', Release::VERSION));
    $about = file_get_contents(resource_path('js/content/about.ts'));
    expect($about)->toContain('Guilherme Naves de Lima Alves')->toContain('Victor Guerra Martins')->toContain('photo: null');
    $v = $this->getJson(route('version'))->assertOk()->json();
    expect($v['version'])->toBe(Release::VERSION)->and(array_key_exists('commit', $v))->toBeTrue();
});

it('reads the deployed commit from release.json written by deploy.sh', function () {
    $file = storage_path('app/release.json');
    $backup = is_file($file) ? file_get_contents($file) : null;
    file_put_contents($file, json_encode(['commit' => str_repeat('a', 40), 'deployedAt' => '2026-12-01T00:00:00Z']));
    try {
        expect(Release::info())->toMatchArray(['commit' => str_repeat('a', 40), 'dateKind' => 'deployed']);
    } finally {
        $backup === null ? unlink($file) : file_put_contents($file, $backup);
    }
});
