<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Racing surfaces of thoroughbred venues, because the Ladbrokes feed does not give a race's surface
 * (RacingFeeds::surface()). Shown on the form guide as "Surface: …" and sent to the race analysis.
 *
 * Surfaces: turf, dirt, synthetic (Polytrack, Tapeta and other all-weather tracks).
 * A venue with more than one surface lists them all; the race's own surface is then taken from its name
 * when it says so (e.g. "(Turf)", "Hurdle" for jumps), otherwise the page says the venue has both.
 *
 * To add or correct a venue: add the meeting name exactly as the form guide shows it, under its country
 * code as the feed gives it (AUS, NZ, UK, IRE, USA, JPN, HK …). Venues not listed fall back to
 * $countryDefaults, and otherwise show no surface: leave a venue out rather than guess.
 */
class TrackSurfaces extends BaseConfig
{
    /** Countries where thoroughbred racing is on turf unless the meeting name ends in "Synthetic" (e.g. "Devonport Synthetic"). */
    public array $countryDefaults = [
        'AUS' => ['turf'],
        'NZ'  => ['turf'],
    ];

    /** Meeting name suffix that marks a synthetic-track meeting in the countries above. */
    public string $syntheticSuffix = 'Synthetic';

    /** country => meeting name => surfaces the venue races on. */
    public array $venues = [
        'USA' => [
            'Charles Town'     => ['dirt'],
            'Delta Downs'      => ['dirt'],
            'Los Alamitos Qh'  => ['dirt'],
            'Oaklawn Park'     => ['dirt'],
            'Zia Park'         => ['dirt'],
            'Turfway Park'     => ['synthetic'],
            'Belmont Park'     => ['dirt', 'turf'],
            'Evangeline Downs' => ['dirt', 'turf'],
            'Fair Grounds'     => ['dirt', 'turf'],
            'Gulfstream Park'  => ['dirt', 'turf'],
            'Laurel Park'      => ['dirt', 'turf'],
            'Mahoning Valley'  => ['dirt', 'turf'],
            'Parx Racing'      => ['dirt', 'turf'],
            'Penn National'    => ['dirt', 'turf'],
            'Remington Park'   => ['dirt', 'turf'],
            'Sam Houston'      => ['dirt', 'turf'],
            'Tampa Bay Downs'  => ['dirt', 'turf'],
            'Turf Paradise'    => ['dirt', 'turf'],
        ],
        'UK' => [
            'Chelmsford City' => ['synthetic'],
            'Wolverhampton'   => ['synthetic'],
            // All-weather flat racing plus jumps on turf
            'Kempton Park' => ['synthetic', 'turf'],
            'Lingfield'    => ['synthetic', 'turf'],
            'Newcastle'    => ['synthetic', 'turf'],
            'Southwell'    => ['synthetic', 'turf'],
            'Ascot'            => ['turf'],
            'Ayr'              => ['turf'],
            'Catterick Bridge' => ['turf'],
            'Exeter'           => ['turf'],
            'Fakenham'         => ['turf'],
            'Ffos Las'         => ['turf'],
            'Haydock Park'     => ['turf'],
            'Hereford'         => ['turf'],
            'Huntingdon'       => ['turf'],
            'Musselburgh'      => ['turf'],
            'Newbury'          => ['turf'],
            'Sedgefield'       => ['turf'],
            'Taunton'          => ['turf'],
            'Uttoxeter'        => ['turf'],
        ],
        'IRE' => [
            'Dundalk'    => ['synthetic'],
            'Punchestown' => ['turf'],
            'Thurles'    => ['turf'],
        ],
        'HK' => [
            'Happy Valley' => ['turf'],
            'Sha Tin'      => ['turf', 'synthetic'],
        ],
        'JPN' => [
            // JRA courses have turf and dirt; the local (NAR) tracks race on dirt
            'Chukyo'   => ['turf', 'dirt'],
            'Hanshin'  => ['turf', 'dirt'],
            'Nakayama' => ['turf', 'dirt'],
            'Kanazawa' => ['dirt'],
            'Kasamatsu' => ['dirt'],
            'Kawasaki' => ['dirt'],
            'Kochi'    => ['dirt'],
            'Nagoya'   => ['dirt'],
            'Saga'     => ['dirt'],
            'Urawa'    => ['dirt'],
        ],
        'UAE' => [
            'Meydan' => ['dirt', 'turf'],
        ],
    ];
}
