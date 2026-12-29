<?php

namespace Noo\CraftCloudinary\listeners;

use Craft;
use craft\base\Event;
use craft\elements\Asset;
use craft\events\ModelEvent;
use craft\helpers\App;
use craft\helpers\Assets;
use Noo\CraftCloudinary\Cloudinary;
use Noo\CraftCloudinary\fs\CloudinaryFs;
use Noo\CraftCloudinary\helpers\PublicIds;

class AssetEventListener
{
    public static function register(): void
    {
        Event::on(
            Asset::class,
            Asset::EVENT_BEFORE_DELETE,
            [static::class, 'handleBeforeDelete'],
        );

        Event::on(
            Asset::class,
            Asset::EVENT_BEFORE_VALIDATE,
            [static::class, 'handleBeforeValidate'],
        );

        Event::on(
            Asset::class,
            Asset::EVENT_AFTER_VALIDATE,
            [static::class, 'handleAfterValidate'],
        );
    }

    /**
     * Craft validates an asset's new location by asking the filesystem
     * whether the name is taken. Tell the filesystem which file is being
     * moved, see SyncGuard::startRelocating().
     *
     * Yii raises this event with its own ModelEvent, not Craft's subclass.
     */
    public static function handleBeforeValidate(\yii\base\ModelEvent $event): void
    {
        /** @var Asset $asset */
        $asset = $event->sender;

        $syncGuard = Cloudinary::getInstance()->syncGuard;
        $syncGuard->stopRelocating();

        // Uploads and replaced files have new content, so they write a new
        // file instead of moving the existing one.
        if (!$asset->id || !$asset->folderId || $asset->newLocation === null || $asset->tempFilePath !== null) {
            return;
        }

        $volume = $asset->getVolume();
        $fs = $volume->getFs();

        if (!$fs instanceof CloudinaryFs) {
            return;
        }

        // Moving to another volume copies the file and deletes the original.
        [$newFolderId] = Assets::parseFileLocation($asset->newLocation);
        $newFolder = Craft::$app->getAssets()->getFolderById($newFolderId);

        if ($newFolder === null || (int) $newFolder->volumeId !== (int) $volume->id) {
            return;
        }

        $syncGuard->startRelocating(
            App::parseEnv($fs->cloudName),
            $volume->getSubpath() . $asset->folderPath,
            PublicIds::keyFromPath($asset->getFilename()),
        );
    }

    public static function handleAfterValidate(): void
    {
        Cloudinary::getInstance()->syncGuard->stopRelocating();
    }

    public static function handleBeforeDelete(ModelEvent $event): void
    {
        /** @var Asset $asset */
        $asset = $event->sender;

        $syncGuard = Cloudinary::getInstance()->syncGuard;

        // When a webhook-initiated delete triggers Craft's deleteElement(),
        // Craft's afterDelete() would call $volume->deleteFile() which goes
        // through Flysystem back to Cloudinary's destroy API. But the file
        // is already deleted from Cloudinary (that's what triggered the webhook).
        // Setting keepFileOnDelete skips that redundant and potentially failing call.
        if ($syncGuard->isProcessingWebhook()) {
            $asset->keepFileOnDelete = true;
        }
    }
}
