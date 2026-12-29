<?php

namespace Noo\CraftCloudinary\console\controllers;

use Cloudinary\Api\Exception\NotFound;
use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\Queue;
use Noo\CraftCloudinary\Cloudinary;
use Noo\CraftCloudinary\fs\CloudinaryFs;
use Noo\CraftCloudinary\helpers\CloudinaryAssetSearch;
use Noo\CraftCloudinary\helpers\PublicIds;
use Noo\CraftCloudinary\jobs\RemovePathFromCloudinaryPublicId;
use yii\console\Controller;

class RemovePathsFromPublicIdsController extends Controller
{
    public function actionScan($volumeId): void
    {
        $volume = Craft::$app->getVolumes()->getVolumeById($volumeId);

        if (!$volume) {
            throw new NotFound('Volume not found');
        }

        $fs = $volume->getFs();

        if (!$fs instanceof CloudinaryFs) {
            throw new \InvalidArgumentException("Volume {$volumeId} does not use a Cloudinary filesystem");
        }

        $resources = iterator_to_array(CloudinaryAssetSearch::resources(
            $fs->getClient(),
            $volume->getSubpath(false),
            [
                'public_id',
                'asset_folder',
                'display_name',
                'resource_type',
                'format',
                'bytes',
                'width',
                'height',
                'created_at',
            ],
        ), false);

        // The names Craft has an asset for, without those that belong to
        // another file whose public ID has no path.
        $craftAssetKeys = $this->craftAssetKeys((int) $volumeId);

        foreach ($resources as $resource) {
            if (!PublicIds::hasPath($resource['public_id'])) {
                unset($craftAssetKeys[$this->resourceKey($resource)]);
            }
        }

        foreach ($resources as $resource) {
            $publicId = $resource['public_id'];

            if (!PublicIds::hasPath($publicId)) {
                continue;
            }

            // The upload webhook creates no Craft asset for such a file, so
            // the job has to do it once the path is removed. When Craft does
            // have an asset for it, only the path is removed: that asset may
            // still be in the file's old folder, and with a second one in the
            // new folder cloudinary/sync would delete it instead of moving it.
            $hasCraftAsset = isset($craftAssetKeys[$this->resourceKey($resource)]);

            Cloudinary::log("Dispatching job to remove path from public_id {$publicId}");
            Queue::push(new RemovePathFromCloudinaryPublicId(
                $volumeId,
                $publicId,
                $resource['resource_type'],
                $hasCraftAsset ? null : [
                    'assetFolder' => $resource['asset_folder'] ?? '',
                    'displayName' => $resource['display_name'] ?? basename($publicId),
                    'size' => $resource['bytes'] ?? 0,
                    'width' => $resource['width'] ?? null,
                    'height' => $resource['height'] ?? null,
                    'format' => $resource['format'] ?? null,
                    'createdAt' => $resource['created_at'] ?? null,
                ],
            ));
        }
    }

    private function resourceKey(array $resource): string
    {
        return PublicIds::keyFromResource(
            $resource['resource_type'],
            $resource['public_id'],
            $resource['format'] ?? null,
        );
    }

    /**
     * The keys (see PublicIds::key()) of the volume's Craft assets.
     *
     * @return array<string, true>
     */
    private function craftAssetKeys(int $volumeId): array
    {
        $filenames = (new Query())
            ->select(['assets.filename'])
            ->from(['assets' => Table::ASSETS])
            ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[assets.id]]')
            ->where([
                'assets.volumeId' => $volumeId,
                'elements.dateDeleted' => null,
            ])
            ->column();

        return array_fill_keys(array_map(PublicIds::keyFromPath(...), $filenames), true);
    }
}
