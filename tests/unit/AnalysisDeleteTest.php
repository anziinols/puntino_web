<?php

use App\Controllers\Analysis;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class AnalysisDeleteTest extends CIUnitTestCase
{
    public function testOnlyUlidsAreAcceptedOnceEach(): void
    {
        $this->assertSame(['01M9YKHSNKGDQKDNDN36KFD13V'], Analysis::ids([
            '01m9ykhsnkgdqkdndn36kfd13v',  // lower case: same id
            '01M9YKHSNKGDQKDNDN36KFD13V',  // duplicate
            "1' OR '1'='1",
            '01M9YKHSNKGDQKDNDN36KFD13',   // too short
            ['nested'],
            42,
        ]));
        $this->assertSame([], Analysis::ids('01M9YKHSNKGDQKDNDN36KFD13V')); // not a list
        $this->assertSame([], Analysis::ids(null));
    }
}
