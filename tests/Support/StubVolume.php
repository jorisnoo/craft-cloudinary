<?php

namespace Noo\CraftCloudinary\Tests\Support;

use craft\base\FsInterface;
use craft\models\Volume;

/**
 * A volume with a fixed filesystem and subpath, without a Craft app.
 */
class StubVolume extends Volume
{
    public function __construct(private readonly FsInterface $testFs, private readonly string $testSubpath = '')
    {
        $this->id = 7;
    }

    public function getFs(): FsInterface
    {
        return $this->testFs;
    }

    public function getSubpath(bool $ensureTrailing = true, bool $parse = true): string
    {
        return $this->testSubpath;
    }
}
