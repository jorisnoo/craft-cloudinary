<?php

namespace Noo\CraftCloudinary\jobs;

use Cloudinary\Api\Exception\NotFound;
use Craft;
use craft\queue\BaseJob;
use Noo\CraftCloudinary\actions\AssetUploadAction;
use Noo\CraftCloudinary\Cloudinary as CloudinaryPlugin;
use Noo\CraftCloudinary\fs\CloudinaryFs;

class RemovePathFromCloudinaryPublicId extends BaseJob
{
    /**
     * The details of the file from the upload webhook or the scan, when its
     * Craft asset is to be created once the path is removed. The keys are
     * the parameters of AssetUploadAction::upload().
     *
     * Declared with a default, unlike the promoted properties: a job that
     * was queued by an earlier version is restored without it.
     */
    public ?array $upload = null;

    public function __construct(
        public int $volumeId,
        public string $publicId,
        public string $resourceType,
        ?array $upload = null,
    ) {
        $this->upload = $upload;

        parent::__construct();
    }

    public function getDescription(): string
    {
        return 'Remove path from a cloudinary public ids';
    }

    /**
     * Synchronising the assets using the cli command
     */
    public function execute($queue): void
    {
        $volume = Craft::$app->getVolumes()->getVolumeById($this->volumeId);
        $newPublicId = basename($this->publicId);

        if ($newPublicId === $this->publicId) {
            return;
        }

        if (!$volume) {
            throw new NotFound('Volume not found');
        }

        $fs = $volume->getFs();

        if (!$fs instanceof CloudinaryFs) {
            throw new \InvalidArgumentException("Volume {$this->volumeId} does not use a Cloudinary filesystem");
        }

        $client = $fs->getClient();

        CloudinaryPlugin::log("Renaming public_id from '{$this->publicId}' to '$newPublicId'");

        try {
            $client->uploadApi()->rename($this->publicId, $newPublicId, [
                "resource_type" => $this->resourceType,
                'invalidate' => true,
                // Public IDs are unique across the whole account. Another
                // file with this public ID must not be replaced.
                'overwrite' => false,
            ]);
        } catch (NotFound $e) {
            CloudinaryPlugin::log("Renaming failed. Asset with public_id '{$this->publicId}' not found. If it was renamed in Cloudinary, run cloudinary/sync to make it available in Craft.");
            return;
        } catch (\Throwable $e) {
            CloudinaryPlugin::log(
                "Renaming public_id '{$this->publicId}' to '{$newPublicId}' failed: {$e->getMessage()}. Craft can't use the file until its public ID has no path - if another file uses '{$newPublicId}', rename one of the two in Cloudinary and run cloudinary/remove-paths-from-public-ids/scan, then cloudinary/sync.",
                'error',
            );
            throw $e;
        }

        if ($this->upload !== null) {
            $this->createAsset($newPublicId, $this->upload);
        }
    }

    protected function createAsset(string $publicId, array $upload): void
    {
        (new AssetUploadAction($this->volumeId))->upload(
            publicId: $publicId,
            assetFolder: $upload['assetFolder'],
            resourceType: $this->resourceType,
            displayName: $upload['displayName'],
            size: $upload['size'],
            width: $upload['width'] ?? null,
            height: $upload['height'] ?? null,
            format: $upload['format'] ?? null,
            createdAt: $upload['createdAt'] ?? null,
        );
    }
}
