<?php

namespace Noo\CraftCloudinary\Tests\Support;

use Cloudinary\Cloudinary;
use Noo\CraftCloudinary\fs\CloudinaryFs;
use Noo\CraftCloudinary\services\SyncGuard;

/**
 * The real filesystem and adapter, talking to an in-memory Cloudinary.
 */
class InMemoryCloudinaryFs extends CloudinaryFs
{
    public function __construct(
        private readonly InMemoryCloudinary $cloud,
        private readonly SyncGuard $guard,
    ) {
    }

    public function getClient(): Cloudinary
    {
        return $this->cloud;
    }

    protected function syncGuard(): SyncGuard
    {
        return $this->guard;
    }
}
