<?php

namespace Database\Seeders;

use App\Domain\Demo\ScenarioFactory;
use App\Enums\Role;
use App\Enums\WorkflowPreset;
use App\Models\Institution;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Synthetic institutions and users only. No real people, no real patient data.
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        $institutions = [
            [
                'name' => 'RadCentria Medical Center',
                'slug' => 'demo-us',
                'country' => 'US',
                'preset' => WorkflowPreset::PhysicianFirst,
                'users' => [
                    [Role::Patient, 'Jordan Sample', null],
                    [Role::Nurse, 'Taylor Reed', 'RN'],
                    [Role::Technologist, 'Sam Rivera', 'CT Technologist'],
                    [Role::Radiologist, 'Dr. Morgan Hale', 'Radiologist'],
                    [Role::Admin, 'Casey Admin', 'Imaging Admin'],
                ],
            ],
            [
                // Second fictitious institution: kept only so multi-institution isolation is exercised (tests, access
                // control). It is never offered on the landing page; same single radiologist-led workflow.
                'name' => 'RadCentria Partner Hospital',
                'slug' => 'demo-sp',
                'country' => 'BR',
                'preset' => WorkflowPreset::PhysicianFirst,
                'users' => [
                    [Role::Patient, 'Maria Exemplo', null],
                    [Role::Nurse, 'Carla Lima', 'RN'],
                    [Role::Technologist, 'Rafael Costa', 'CT Technologist'],
                    [Role::Radiologist, 'Dr. Helena Prado', 'Radiologist'],
                    [Role::Admin, 'Paulo Admin', 'Imaging Admin'],
                ],
            ],
        ];

        foreach ($institutions as $data) {
            $institution = Institution::create([
                'name' => $data['name'],
                'slug' => $data['slug'],
                'country' => $data['country'],
                'preset' => $data['preset'],
                'settings' => [],
            ]);

            foreach ($data['users'] as [$role, $name, $title]) {
                $user = new User([
                    'name' => $name,
                    'title' => $title,
                    'email' => $role->value.'@'.$data['slug'].'.demo.invalid',
                    // Demo users enter only through one-click demo mode; the password is random and unknown.
                    'password' => Str::random(40),
                ]);
                $user->role = $role;
                $user->institution_id = $institution->id;
                $user->is_demo = true;
                $user->email_verified_at = now();
                $user->save();
            }
        }

        $this->call(EvidenceSeeder::class);

        $factory = app(ScenarioFactory::class);
        foreach (Institution::orderBy('id')->get() as $institution) {
            $factory->seedInstitution($institution);
        }
    }
}
