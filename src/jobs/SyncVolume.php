<?php

namespace Noo\CraftCloudinary\jobs;

use Craft;
use craft\queue\BaseJob;
use Noo\CraftCloudinary\Cloudinary;

class SyncVolume extends BaseJob
{
    public function __construct(
        public int $volumeId,
        public bool $force = false,
    ) {
        parent::__construct();
    }

    public function execute($queue): void
    {
        $stats = Cloudinary::getInstance()->syncReconciler->reconcile($this->volumeId, false, $this->force);
        if ($stats['failed'] > 0) {
            throw new \RuntimeException("Cloudinary volume #{$this->volumeId} had {$stats['failed']} failed operation(s). Check the logs for details.");
        }
    }

    public function getDescription(): string
    {
        $volume = Craft::$app->getVolumes()->getVolumeById($this->volumeId);
        $name = $volume->name ?? "#{$this->volumeId}";
        $suffix = $this->force ? ' [forced]' : '';

        return "Syncing Cloudinary volume \"{$name}\"{$suffix}";
    }
}
