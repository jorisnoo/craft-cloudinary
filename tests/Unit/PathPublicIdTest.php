<?php

use Cloudinary\Api\Exception\BadRequest;
use Cloudinary\Api\Exception\RateLimited;
use craft\services\Elements;
use craft\services\Volumes;
use Noo\CraftCloudinary\actions\AssetUploadAction;
use Noo\CraftCloudinary\Cloudinary as CloudinaryPlugin;
use Noo\CraftCloudinary\jobs\RemovePathFromCloudinaryPublicId;
use Noo\CraftCloudinary\services\SyncGuard;
use Noo\CraftCloudinary\Tests\Support\InMemoryCloudinary;
use Noo\CraftCloudinary\Tests\Support\InMemoryCloudinaryFs;
use Noo\CraftCloudinary\Tests\Support\StubVolume;
use yii\queue\JobInterface;

class QueueRecordingUploadAction extends AssetUploadAction
{
    public array $jobs = [];

    protected function pushJob(JobInterface $job): void
    {
        $this->jobs[] = $job;
    }

    protected function volumeSubpath(): string
    {
        return '';
    }

    protected function cloudName(): string
    {
        return 'demo';
    }
}

class AssetRecordingRemovePathJob extends RemovePathFromCloudinaryPublicId
{
    public array $createdAssets = [];

    protected function createAsset(string $publicId, array $upload): void
    {
        $this->createdAssets[] = [$publicId, $upload];
    }
}

/**
 * Two uploads made in Cloudinary whose public IDs carry their folder, as an
 * upload preset can produce: "products/photo" and "blog/photo". Craft would
 * address both as "photo".
 */
describe('upload webhooks for public IDs that contain a path', function() {
    beforeEach(function() {
        $this->previousApp = Craft::$app;

        $this->cloud = new InMemoryCloudinary();
        $guard = new SyncGuard();

        $volumes = $this->createMock(Volumes::class);
        $volumes->method('getVolumeById')->willReturn(new StubVolume(new InMemoryCloudinaryFs($this->cloud, $guard)));

        // Any attempt to save an asset fails the test.
        $elements = $this->createMock(Elements::class);
        $elements->expects($this->never())->method('saveElement');

        $app = $this->createMock(\craft\web\Application::class);
        $app->method('getCache')->willReturn(new \yii\caching\ArrayCache());
        $app->method('getVolumes')->willReturn($volumes);
        $app->method('getElements')->willReturn($elements);
        $app->loadedModules = [CloudinaryPlugin::class => (object) ['syncGuard' => $guard]];
        Craft::$app = $app;

        $this->receiveUpload = function(string $publicId, string $folder): AssetRecordingRemovePathJob {
            $this->cloud->put('image', $publicId, $folder, "content of {$publicId}");

            $action = new QueueRecordingUploadAction(7);
            $action->upload($publicId, $folder, 'image', 'photo', 2048, 800, 600, 'jpg', '2026-01-01T00:00:00Z');

            expect($action->jobs)->toHaveCount(1);
            $job = $action->jobs[0];

            return new AssetRecordingRemovePathJob($job->volumeId, $job->publicId, $job->resourceType, $job->upload);
        };
    });

    afterEach(function() {
        Craft::$app = $this->previousApp;
    });

    it('creates the Craft asset only once the path is removed', function() {
        $job = ($this->receiveUpload)('products/photo', 'products');

        expect($job->createdAssets)->toBe([]);

        $job->execute(null);

        expect($this->cloud->file('image', 'photo'))
            ->toMatchArray(['asset_folder' => 'products', 'content' => 'content of products/photo'])
            ->and($this->cloud->file('image', 'products/photo'))->toBeNull()
            ->and($job->createdAssets)->toBe([['photo', [
                'assetFolder' => 'products',
                'displayName' => 'photo',
                'size' => 2048,
                'width' => 800,
                'height' => 600,
                'format' => 'jpg',
                'createdAt' => '2026-01-01T00:00:00Z',
            ]]]);
    });

    it('creates no Craft asset for a second file whose name is taken, and keeps both files', function() {
        ($this->receiveUpload)('products/photo', 'products')->execute(null);
        $job = ($this->receiveUpload)('blog/photo', 'blog');

        // Every retry fails the same way.
        foreach ([1, 2] as $attempt) {
            expect(fn() => $job->execute(null))->toThrow(BadRequest::class, 'already exists');
        }

        expect($job->createdAssets)->toBe([])
            ->and($this->cloud->file('image', 'photo'))
            ->toMatchArray(['asset_folder' => 'products', 'content' => 'content of products/photo'])
            ->and($this->cloud->file('image', 'blog/photo'))
            ->toMatchArray(['asset_folder' => 'blog', 'content' => 'content of blog/photo']);
    });

    it('creates no Craft asset when the file is gone before its path is removed', function() {
        $job = ($this->receiveUpload)('products/photo', 'products');
        unset($this->cloud->files['image:products/photo']);

        $job->execute(null);

        expect($job->createdAssets)->toBe([]);
    });

    it('runs a job that an earlier version queued without upload details', function() {
        $this->cloud->put('image', 'samples/logo', 'samples');

        // Version 2.3.1 stored the job without the "upload" property.
        $stored = serialize(new AssetRecordingRemovePathJob(7, 'samples/logo', 'image'));
        $stored = str_replace('s:6:"upload";N;', '', $stored, $removed);
        $stored = preg_replace_callback('/^(O:\d+:"[^"]+":)(\d+):/', fn(array $m) => $m[1] . ($m[2] - 1) . ':', $stored);
        expect($removed)->toBe(1);

        $job = unserialize($stored);
        $job->execute(null);

        expect($this->cloud->file('image', 'logo'))->not->toBeNull()
            ->and($job->createdAssets)->toBe([]);
    });

    it('only removes the path when the job was queued without upload details', function() {
        $this->cloud->put('image', 'samples/logo', 'samples');
        $job = new AssetRecordingRemovePathJob(7, 'samples/logo', 'image');

        $job->execute(null);

        expect($this->cloud->file('image', 'logo'))->not->toBeNull()
            ->and($job->createdAssets)->toBe([]);
    });

    it('creates the Craft asset in the folder the file was moved to while the job waited', function(bool $reported) {
        $job = ($this->receiveUpload)('blog/photo', 'blog');
        $this->cloud->renameReportsAssetFolder = $reported;
        $this->cloud->adminApi()->update('blog/photo', ['resource_type' => 'image', 'asset_folder' => 'news']);

        $job->execute(null);

        expect($job->createdAssets)->toHaveCount(1)
            ->and($job->createdAssets[0][1])->toMatchArray(['assetFolder' => 'news', 'displayName' => 'photo', 'size' => 2048]);
    })->with([
        'folder in the rename response' => [true],
        'folder fetched afterwards' => [false],
    ]);

    it('creates the Craft asset of a file moved to the root folder there', function() {
        $job = ($this->receiveUpload)('blog/photo', 'blog');
        $this->cloud->adminApi()->update('blog/photo', ['resource_type' => 'image', 'asset_folder' => '']);

        $job->execute(null);

        expect($job->createdAssets[0][1]['assetFolder'])->toBe('');
    });

    it('creates no Craft asset when the folder of the file cannot be verified', function() {
        $job = ($this->receiveUpload)('blog/photo', 'blog');
        $this->cloud->renameReportsAssetFolder = false;
        $this->cloud->beforeCall = function(string $method): void {
            if ($method === 'asset') {
                throw new RateLimited('Rate Limit Exceeded');
            }
        };

        $job->execute(null);

        expect($job->createdAssets)->toBe([])
            ->and($this->cloud->file('image', 'photo'))->not->toBeNull();
    });
});
