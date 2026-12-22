<?php

namespace Utils;

use FQL\Utils\HeaderNames;
use PHPUnit\Framework\TestCase;

class HeaderNamesTest extends TestCase
{
    public function testUniqueNamesStayAsTheyAre(): void
    {
        $this->assertSame(['id', 'name', 'price'], HeaderNames::unique(['id', 'name', 'price']));
        $this->assertSame([], HeaderNames::unique([]));
    }

    public function testALaterOccurrenceGetsTheLowestFreeSuffix(): void
    {
        $this->assertSame(['id', 'name', 'name_2', 'name_3'], HeaderNames::unique(['id', 'name', 'name', 'name']));
    }

    public function testANameWrittenInTheFileIsNeverRenamed(): void
    {
        $this->assertSame(['a', 'a_3', 'a_2'], HeaderNames::unique(['a', 'a', 'a_2']));
        $this->assertSame(['a_2', 'a', 'a_3'], HeaderNames::unique(['a_2', 'a', 'a']));
    }

    public function testRepeatedEmptyNames(): void
    {
        $this->assertSame(['id', '', '_2'], HeaderNames::unique(['id', '', '']));
    }
}
