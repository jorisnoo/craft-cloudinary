<?php

namespace Noo\CraftCloudinary\services;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Asset;
use craft\helpers\Assets;
use Noo\CraftCloudinary\actions\FolderCreateAction;
use Noo\CraftCloudinary\Cloudinary;
use Noo\CraftCloudinary\exceptions\ReconciliationAbortedException;
use Noo\CraftCloudinary\fs\CloudinaryFs;
use Noo\CraftCloudinary\helpers\AssetFolders;
use Noo\CraftCloudinary\helpers\CloudinaryAssetSearch;
use Noo\CraftCloudinary\helpers\PublicIds;
use Noo\CraftCloudinary\helpers\RawImageDimensions;
use yii\base\Component;

class SyncReconciler extends Component
{
    private const MAX_DELETE_RATIO = 0.10;

    // The Search API index can lag behind uploads, so recently created Craft
    // assets may be missing from the results. Don't delete them. The window
    // is generous on purpose: deleting an asset loses its relations.
    private const DELETE_GRACE_SECONDS = 3600;

    public function reconcile(int $volumeId, bool $dryRun = false, bool $force = false): array
    {
        $volume = Craft::$app->getVolumes()->getVolumeById($volumeId);

        if ($volume === null) {
            throw new \InvalidArgumentException("Volume {$volumeId} not found");
        }

        $fs = $volume->getFs();

        if (!$fs instanceof CloudinaryFs) {
            throw new \InvalidArgumentException("Volume {$volumeId} does not use a Cloudinary filesystem");
        }

        $client = $fs->getClient();

        $cloudinaryAssets = $this->fetchAllCloudinaryAssets($client, $volume->getSubpath(false));
        $craftAssets = $this->fetchAllCraftAssets($volumeId);

        return $this->reconcileAssets($volumeId, $client, $cloudinaryAssets, $craftAssets, $dryRun, $force);
    }

    private function reconcileAssets(int $volumeId, $client, array $cloudinaryAssets, array $craftAssets, bool $dryRun, bool $force): array
    {
        $stats = [
            'failed' => 0,
            'created' => 0,
            'deleted' => 0,
            'updated' => 0,
            'unchanged' => 0,
        ];

        if (count($cloudinaryAssets) === 0 && count($craftAssets) > 0) {
            $message = "Reconciler: aborted for volume {$volumeId}: Cloudinary returned 0 assets but Craft has " . count($craftAssets) . ". Refusing to delete.";
            Cloudinary::log($message, 'error');
            throw new ReconciliationAbortedException(
                $message,
                $volumeId,
                ReconciliationAbortedException::REASON_EMPTY_RESPONSE,
                count($craftAssets),
                count($craftAssets),
            );
        }

        $cloudinaryIndex = [];
        foreach ($cloudinaryAssets as $resource) {
            $key = $this->buildResourceKey($resource);
            $cloudinaryIndex[$key] = $resource;
        }

        // Several Craft assets can point at the same Cloudinary asset, e.g.
        // duplicates created by earlier versions for `.jpeg` uploads. All of
        // them count as present - choosing one to delete could drop the one
        // with relations.
        $craftIndex = [];
        foreach ($craftAssets as $craftAsset) {
            $key = $this->buildCraftAssetKey($craftAsset);
            $craftIndex[$key][] = $craftAsset;
        }

        $toDelete = [];
        $inGracePeriod = 0;
        foreach ($craftIndex as $key => $craftAssetsForKey) {
            if (isset($cloudinaryIndex[$key])) {
                continue;
            }

            foreach ($craftAssetsForKey as $craftAsset) {
                if ($this->isWithinDeleteGracePeriod($craftAsset['dateCreated'] ?? null)) {
                    $inGracePeriod++;
                    continue;
                }

                $toDelete[] = $craftAsset;
            }
        }

        if ($inGracePeriod > 0) {
            Cloudinary::log(sprintf(
                'Reconciler: skipped deleting %d asset(s) created within the last %d seconds - the Search API may not have indexed them yet',
                $inGracePeriod,
                self::DELETE_GRACE_SECONDS,
            ));
        }

        $craftCount = count($craftAssets);
        $deleteRatio = $craftCount > 0 ? count($toDelete) / $craftCount : 0.0;

        if (!$force && $deleteRatio > self::MAX_DELETE_RATIO) {
            $ids = array_column($toDelete, 'id');
            $message = sprintf(
                "Reconciler: aborted for volume %d: would delete %d/%d (%.1f%%) Craft assets, exceeding %.0f%% threshold. Asset IDs: %s",
                $volumeId,
                count($toDelete),
                $craftCount,
                $deleteRatio * 100,
                self::MAX_DELETE_RATIO * 100,
                implode(',', $ids)
            );
            Cloudinary::log($message, 'error');
            throw new ReconciliationAbortedException(
                $message,
                $volumeId,
                ReconciliationAbortedException::REASON_DELETION_RATIO,
                count($toDelete),
                $craftCount,
                $ids,
            );
        }

        // Assets in Cloudinary but not in Craft -> create
        foreach ($cloudinaryIndex as $key => $resource) {
            if (isset($craftIndex[$key])) {
                if (count($craftIndex[$key]) > 1) {
                    Cloudinary::log(sprintf(
                        "Reconciler: Craft assets %s all point at Cloudinary asset '%s' - keeping all of them, remove the duplicates manually",
                        implode(',', array_column($craftIndex[$key], 'id')),
                        $resource['public_id'],
                    ), 'warning');
                }

                foreach ($craftIndex[$key] as $craftAsset) {
                    if ($this->hasMetadataChanged($craftAsset, $resource)) {
                        if ($dryRun || $this->updateCraftAsset($client, $craftAsset, $resource)) {
                            $stats['updated']++;
                        } else {
                            $stats['failed']++;
                            Cloudinary::log("Reconciler: failed to update asset #{$craftAsset['id']}", 'error');
                        }
                    } else {
                        $stats['unchanged']++;
                    }
                }
                continue;
            }

            // In dynamic folders mode, files are addressed by the basename of
            // their path, so Craft can't reach an asset whose public ID
            // contains a path (such as Cloudinary's `samples/*` assets) and
            // its URLs would 404. Existing Craft assets still match above.
            if (PublicIds::hasPath($resource['public_id'])) {
                Cloudinary::log(sprintf(
                    "Reconciler: skipped Cloudinary asset '%s' because its public ID contains a path - run cloudinary/remove-paths-from-public-ids/scan to make it available in Craft",
                    $resource['public_id'],
                ), 'warning');
                continue;
            }

            if ($dryRun || $this->createCraftAsset($client, $volumeId, $resource)) {
                $stats['created']++;
            } else {
                $stats['failed']++;
            }
        }

        // Assets in Craft but not in Cloudinary -> delete
        foreach ($toDelete as $craftAsset) {
            if ($dryRun || $this->deleteCraftAsset($craftAsset['id'])) {
                $stats['deleted']++;
            } else {
                $stats['failed']++;
                Cloudinary::log("Reconciler: failed to delete asset #{$craftAsset['id']}", 'error');
            }
        }

        return $stats;
    }

    private function fetchAllCloudinaryAssets($client, string $volumeSubpath = ''): array
    {
        $assets = [];
        $volumeSubpath = trim($volumeSubpath, '/');

        try {
            $resources = CloudinaryAssetSearch::resources($client, $volumeSubpath, [
                'public_id',
                'asset_folder',
                'display_name',
                'resource_type',
                'format',
                'bytes',
                'width',
                'height',
                'created_at',
            ]);

            foreach ($resources as $resource) {
                $relativeFolder = AssetFolders::relativeToSubpath(
                    $resource['asset_folder'] ?? '',
                    $volumeSubpath,
                );

                if ($relativeFolder === null) {
                    continue;
                }

                $resource['asset_folder'] = $relativeFolder;
                $assets[] = $resource;
            }
        } catch (\Throwable $e) {
            Cloudinary::log(
                "Reconciler: Search API listing failed for volume subpath={$volumeSubpath}: {$e->getMessage()}",
                'error',
            );
            throw $e;
        }

        return $assets;
    }

    private function fetchAllCraftAssets(int $volumeId): array
    {
        return (new Query())
            ->select([
                'assets.id',
                'assets.filename',
                'assets.size',
                'assets.width',
                'assets.height',
                'assets.folderId',
                'elements.dateCreated',
                'folders.path as folderPath',
            ])
            ->from(['assets' => Table::ASSETS])
            ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[assets.id]]')
            ->innerJoin(['folders' => Table::VOLUMEFOLDERS], '[[folders.id]] = [[assets.folderId]]')
            ->where([
                'assets.volumeId' => $volumeId,
                'elements.dateDeleted' => null,
            ])
            ->all();
    }

    private function isWithinDeleteGracePeriod(?string $dateCreated): bool
    {
        if ($dateCreated === null || $dateCreated === '') {
            return false;
        }

        $created = new \DateTimeImmutable($dateCreated, new \DateTimeZone('UTC'));
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return $now->getTimestamp() - $created->getTimestamp() < self::DELETE_GRACE_SECONDS;
    }

    /**
     * Keys on the public ID rather than a filename rebuilt from the format,
     * which wouldn't match Craft's filename when Cloudinary reports a format
     * other than the uploaded extension (`photo.jpeg` has format `jpg`).
     */
    private function buildResourceKey(array $resource): string
    {
        return $this->folderPrefix($resource['asset_folder'] ?? '')
            . PublicIds::keyFromResource($resource['resource_type'], $resource['public_id'], $resource['format'] ?? null);
    }

    private function buildCraftAssetKey(array $craftAsset): string
    {
        return $this->folderPrefix($craftAsset['folderPath'] ?? '')
            . PublicIds::keyFromPath($craftAsset['filename']);
    }

    private function folderPrefix(?string $folderPath): string
    {
        $folderPath = trim((string) $folderPath, '/.');

        return $folderPath === '' ? '' : $folderPath . '/';
    }

    private function hasMetadataChanged(array $craftAsset, array $cloudinaryResource): bool
    {
        $cloudinarySize = $cloudinaryResource['bytes'] ?? null;

        if ($cloudinarySize !== null && (int) $craftAsset['size'] !== $cloudinarySize) {
            return true;
        }

        if ($this->isMissingRawImageDimensions($craftAsset, $cloudinaryResource)) {
            return true;
        }

        if (($cloudinaryResource['resource_type'] ?? '') === 'image') {
            $cloudinaryWidth = $cloudinaryResource['width'] ?? null;
            $cloudinaryHeight = $cloudinaryResource['height'] ?? null;

            if ($cloudinaryWidth !== null && (int) $craftAsset['width'] !== $cloudinaryWidth) {
                return true;
            }

            if ($cloudinaryHeight !== null && (int) $craftAsset['height'] !== $cloudinaryHeight) {
                return true;
            }
        }

        return false;
    }

    /**
     * Cloudinary doesn't report dimensions for raw files, so a raw image
     * without dimensions in Craft gets them read from the file.
     */
    private function isMissingRawImageDimensions(array $craftAsset, array $cloudinaryResource): bool
    {
        return ($cloudinaryResource['resource_type'] ?? '') === 'raw'
            && RawImageDimensions::isReadable($craftAsset['filename'] ?? '')
            && (empty($craftAsset['width']) || empty($craftAsset['height']));
    }

    /**
     * @return array{int, int}|null
     */
    private function fetchRawImageDimensions($client, array $resource): ?array
    {
        return RawImageDimensions::fetch((string) $client->raw($resource['public_id'])->toUrl());
    }

    protected function deleteCraftAsset(int $id): bool
    {
        $asset = Asset::find()->id($id)->one();
        if ($asset === null) {
            return false;
        }

        $asset->keepFileOnDelete = true;

        return Craft::$app->getElements()->deleteElement($asset);
    }

    protected function updateCraftAsset($client, array $craftAsset, array $cloudinaryResource): bool
    {
        $asset = Asset::find()->id($craftAsset['id'])->one();

        if ($asset === null) {
            return false;
        }

        if (isset($cloudinaryResource['bytes'])) {
            $asset->size = $cloudinaryResource['bytes'];
        }

        if (($cloudinaryResource['resource_type'] ?? '') === 'image') {
            if (isset($cloudinaryResource['width'])) {
                $asset->width = $cloudinaryResource['width'];
            }

            if (isset($cloudinaryResource['height'])) {
                $asset->height = $cloudinaryResource['height'];
            }
        }

        if ($this->isMissingRawImageDimensions($craftAsset, $cloudinaryResource)) {
            [$asset->width, $asset->height] = $this->fetchRawImageDimensions($client, $cloudinaryResource) ?? [null, null];
        }

        $asset->setScenario(Asset::SCENARIO_INDEX);
        return Craft::$app->getElements()->saveElement($asset);
    }

    protected function createCraftAsset($client, int $volumeId, array $resource): bool
    {
        $publicId = $resource['public_id'];
        $resourceType = $resource['resource_type'];
        $format = $resource['format'] ?? null;
        $assetFolder = $resource['asset_folder'] ?? '';
        $displayName = $resource['display_name'] ?? basename($publicId);

        $filename = basename($publicId);
        if ($resourceType !== 'raw' && $format) {
            $filename .= ".{$format}";
        }

        $folder = (new FolderCreateAction($volumeId))->firstOrCreate($assetFolder);

        $kind = Assets::getFileKindByExtension($filename);

        $asset = new Asset([
            'volumeId' => $volumeId,
            'folderId' => $folder->id,
            'filename' => $filename,
            'title' => $displayName,
            'kind' => $kind,
            'size' => $resource['bytes'] ?? 0,
            'dateCreated' => $resource['created_at'] ?? null,
            'dateModified' => $resource['created_at'] ?? null,
        ]);

        if ($kind === Asset::KIND_IMAGE) {
            $asset->width = $resource['width'] ?? null;
            $asset->height = $resource['height'] ?? null;
        }

        if ($resourceType === 'raw' && RawImageDimensions::isReadable($filename)) {
            [$asset->width, $asset->height] = $this->fetchRawImageDimensions($client, $resource) ?? [null, null];
        }

        $asset->setScenario(Asset::SCENARIO_INDEX);

        $saved = Craft::$app->getElements()->saveElement($asset);

        if (!$saved) {
            Cloudinary::log("Reconciler: failed to create asset '{$publicId}': " . json_encode($asset->getErrors()), 'error');
        }

        return $saved;
    }
}
