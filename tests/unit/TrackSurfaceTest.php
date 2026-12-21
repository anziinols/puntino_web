<?php

use App\Libraries\RacingFeeds;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class TrackSurfaceTest extends CIUnitTestCase
{
    public function testSingleSurfaceVenues(): void
    {
        $this->assertSame('Surface: dirt', RacingFeeds::surface('Delta Downs', 'USA', 'Race 7 - Claiming'));
        $this->assertSame('Surface: synthetic', RacingFeeds::surface('wolverhampton', 'UK', 'Handicap'));
    }

    public function testCountryDefaultAndSyntheticMeetings(): void
    {
        $this->assertSame('Surface: turf', RacingFeeds::surface('Randwick', 'AUS', 'Race 1 - Maiden'));
        $this->assertSame('Surface: synthetic', RacingFeeds::surface('Devonport Synthetic', 'AUS', 'Tasmanian Turf Club Hcp'));
    }

    public function testMixedVenueUsesTheRaceNameWhenItSaysSo(): void
    {
        $this->assertSame('Surface: turf', RacingFeeds::surface('Gulfstream Park', 'USA', 'Race 5 - Allowance (Turf)'));
        $this->assertSame('Surface: turf', RacingFeeds::surface('Kempton Park', 'UK', 'Novices Hurdle'));
        $this->assertSame('Surface: synthetic', RacingFeeds::surface('Lingfield', 'UK', 'All-Weather Handicap'));
        $this->assertStringStartsWith('Surface: dirt or turf (the venue has both', RacingFeeds::surface('Fair Grounds', 'USA', 'Race 3 - Claiming'));
        // a surface the venue does not have is not believed
        $this->assertStringStartsWith('Surface: dirt or turf', RacingFeeds::surface('Fair Grounds', 'USA', 'Synthetic Stakes'));
    }

    public function testUnknownVenuesShowNothing(): void
    {
        $this->assertSame('', RacingFeeds::surface('Somewhere Downs', 'USA', 'Turf Sprint'));
        $this->assertSame('', RacingFeeds::surface('Deauville', 'FR', ''));
    }
}
