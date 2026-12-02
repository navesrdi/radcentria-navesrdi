<?php

it('serves the team presentation PDF publicly and inline at /presentation', function () {
    $r = $this->get('/presentation');
    $r->assertOk();
    expect($r->headers->get('Content-Type'))->toContain('application/pdf')
        ->and($r->headers->get('Content-Disposition'))->toContain('inline');
    expect(is_file(public_path('RadCentria_RSNA_2026.pdf')))->toBeTrue();
});
