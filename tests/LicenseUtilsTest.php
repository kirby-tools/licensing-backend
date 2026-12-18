<?php

declare(strict_types = 1);

use KirbyTools\Licensing\LicenseUtils;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(LicenseUtils::class)]
final class LicenseUtilsTest extends TestCase
{
    #[Test]
    public function toCompatibleVersions_spans_the_lowest_to_the_highest_major(): void
    {
        $this->assertEquals('v1', LicenseUtils::toCompatibleVersions('^1'));

        $this->assertEquals("v1\u{2013}v2", LicenseUtils::toCompatibleVersions('^1 || ^2'));

        $this->assertEquals("v1\u{2013}v3", LicenseUtils::toCompatibleVersions('^1 || ^2 || ^3'));
    }

    #[Test]
    public function toGeneration_reads_KT12_as_generation_12(): void
    {
        $this->assertSame(12, LicenseUtils::toGeneration('KT12-ABC123-DEF456'));
    }
}
