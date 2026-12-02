<?php

namespace App\Domain\Facility;

use App\Models\Institution;

/**
 * Where to go on the day of the exam, configured by the institution (`settings.facility`). Demo institutions use
 * clearly SYNTHETIC values: no real building, address or phone number is ever invented, and a map link is offered only
 * for a configured, non-synthetic address.
 */
class FacilityGuide
{
    private const SYNTHETIC = [
        'unit' => 'Imaging Center (synthetic unit)',
        'entrance' => 'Main entrance',
        'reception' => 'Imaging reception, ground floor',
        'waiting' => 'Imaging waiting room (the team will call you)',
        'screening' => 'Nursing screening room, next to the reception',
        'accessibility' => 'Step-free access and an accessible restroom near the reception.',
        'documents' => 'Photo ID, your Imaging Passport (QR or code) and your exam request.',
        'arrive_minutes_before' => 30,
        'companion' => 'One companion may wait with you in the waiting room.',
        'contact' => 'Ask at the imaging reception (demo: no real phone number).',
        'address' => null,
        'synthetic' => true,
    ];

    public static function for(Institution $institution): array
    {
        $cfg = array_merge(self::SYNTHETIC, (array) (($institution->settings ?? [])['facility'] ?? []));
        $synthetic = (bool) ($cfg['synthetic'] ?? false);
        $translate = fn ($v) => is_string($v) && $synthetic ? __($v) : $v;
        $out = array_map($translate, $cfg);
        $out['synthetic'] = $synthetic;
        $out['mapUrl'] = ! $synthetic && ! empty($cfg['address'])
            ? 'https://www.openstreetmap.org/search?query='.rawurlencode((string) $cfg['address']) : null;

        return $out;
    }
}
