<?php

namespace App\Libraries\Charts;

/**
 * The states (and the District of Columbia) that the maps can draw, for choosing a "home" state
 * and for zooming a county map to one state. Matches the boundary data in charts-service/data.
 */
class UsStates
{
    const ALL = [
        'AL' => 'Alabama',
        'AK' => 'Alaska',
        'AZ' => 'Arizona',
        'AR' => 'Arkansas',
        'CA' => 'California',
        'CO' => 'Colorado',
        'CT' => 'Connecticut',
        'DE' => 'Delaware',
        'DC' => 'District of Columbia',
        'FL' => 'Florida',
        'GA' => 'Georgia',
        'HI' => 'Hawaii',
        'ID' => 'Idaho',
        'IL' => 'Illinois',
        'IN' => 'Indiana',
        'IA' => 'Iowa',
        'KS' => 'Kansas',
        'KY' => 'Kentucky',
        'LA' => 'Louisiana',
        'ME' => 'Maine',
        'MD' => 'Maryland',
        'MA' => 'Massachusetts',
        'MI' => 'Michigan',
        'MN' => 'Minnesota',
        'MS' => 'Mississippi',
        'MO' => 'Missouri',
        'MT' => 'Montana',
        'NE' => 'Nebraska',
        'NV' => 'Nevada',
        'NH' => 'New Hampshire',
        'NJ' => 'New Jersey',
        'NM' => 'New Mexico',
        'NY' => 'New York',
        'NC' => 'North Carolina',
        'ND' => 'North Dakota',
        'OH' => 'Ohio',
        'OK' => 'Oklahoma',
        'OR' => 'Oregon',
        'PA' => 'Pennsylvania',
        'RI' => 'Rhode Island',
        'SC' => 'South Carolina',
        'SD' => 'South Dakota',
        'TN' => 'Tennessee',
        'TX' => 'Texas',
        'UT' => 'Utah',
        'VT' => 'Vermont',
        'VA' => 'Virginia',
        'WA' => 'Washington',
        'WV' => 'West Virginia',
        'WI' => 'Wisconsin',
        'WY' => 'Wyoming',
    ];

    /**
     * Find a state from a postal code or a name, in any case ("ia", "IA", "Iowa", " iowa ").
     *
     * @param mixed $input
     * @return array|null ['code' => 'IA', 'name' => 'Iowa'], or null when it is not a state
     */
    public static function find($input)
    {
        $v = trim((string) $input);
        if ($v === '') {
            return null;
        }
        $upper = strtoupper($v);
        if (isset(self::ALL[$upper])) {
            return ['code' => $upper, 'name' => self::ALL[$upper]];
        }
        foreach (self::ALL as $code => $name) {
            if (strcasecmp($name, $v) === 0 || ($code === 'DC' && in_array($upper, ['WASHINGTON DC', 'WASHINGTON, DC', 'WASHINGTON D.C.', 'D.C.'], true))) {
                return ['code' => $code, 'name' => $name];
            }
        }
        return null;
    }

    /** The values a data field may hold for a state: its code and its name ("IA,Iowa" as a filter value). */
    public static function values(array $state)
    {
        return [$state['code'], $state['name']];
    }

    /** For the chart builder's state pickers. */
    public static function options()
    {
        $out = [];
        foreach (self::ALL as $code => $name) {
            $out[] = ['code' => $code, 'name' => $name];
        }
        return $out;
    }
}
