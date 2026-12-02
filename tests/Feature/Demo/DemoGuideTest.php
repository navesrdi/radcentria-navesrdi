<?php

use App\Models\Institution;

beforeEach(fn () => seedDemo());

it('shares a guided demo that follows the visitor sandbox case', function () {
    $inst = Institution::where('slug', 'demo-us')->first();
    $this->post(route('demo.sandbox'), ['institution_id' => $inst->id])->assertRedirect();

    $this->get(route('home'))->assertInertia(fn ($p) => $p
        ->where('demoGuide.institution.name', 'RadCentria Medical Center')
        ->where('demoGuide.otherInstitution', null) // no second workflow example is offered
        ->where('demoGuide.steps.0.done', true)   // sandbox created
        ->where('demoGuide.steps.1.done', false)  // patient step is current
        ->where('demoGuide.current', 1)
        ->has('demoGuide.steps', 7));
});

it('uses the radiologist-led steps in every institution', function () {
    $sp = Institution::where('slug', 'demo-sp')->first();
    $this->post(route('demo.sandbox'), ['institution_id' => $sp->id]);
    $this->get(route('home'))->assertInertia(fn ($p) => $p->has('demoGuide.steps', 7)->where('demoGuide.steps.3.key', 'rad-assign'));
});

it('uses the radiologist-led steps for the demo institution', function () {
    $us = Institution::where('slug', 'demo-us')->first();
    $this->post(route('demo.sandbox'), ['institution_id' => $us->id]);
    $this->get(route('home'))->assertInertia(fn ($p) => $p->has('demoGuide.steps', 7)->where('demoGuide.steps.3.key', 'rad-assign'));
});

it('only follows whitelisted deep links on demo entry', function () {
    $nurse = demoUser('demo-sp', 'nurse');
    $this->post(route('demo.enter', $nurse), ['redirect' => '/passport/scan'])->assertRedirect('/passport/scan');
    $this->post(route('demo.enter', $nurse), ['redirect' => 'https://evil.example/phish'])->assertRedirect(route('dashboard'));
    $this->post(route('demo.enter', $nurse), ['redirect' => '//evil.example'])->assertRedirect(route('dashboard'));
});

it('is absent when demo mode is off', function () {
    config(['radcentria.demo_mode' => false]);
    $this->get(route('home'))->assertInertia(fn ($p) => $p->where('demoGuide', null));
});
