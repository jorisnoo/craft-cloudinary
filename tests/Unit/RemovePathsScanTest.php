<?php

use Cloudinary\Api\Exception\BadRequest;
use craft\services\Assets;
use craft\services\Elements;
use craft\services\Volumes;
use Noo\CraftCloudinary\Cloudinary as CloudinaryPlugin;
use Noo\CraftCloudinary\console\controllers\RemovePathsFromPublicIdsController;
use Noo\CraftCloudinary\jobs\RemovePathFromCloudinaryPublicId;
use Noo\CraftCloudinary\services\SyncGuard;
use Noo\CraftCloudinary\Tests\Support\InMemoryCloudinary;
use Noo\CraftCloudinary\Tests\Support\InMemoryCloudinaryFs;
use Noo\CraftCloudinary\Tests\Support\StubVolume;

class ScanRecordingQueue extends \craft\queue\Queue
{
    /** @var RemovePathFromCloudinaryPublicId[] */
    public array $jobs = [];

    public function __construct()
    {
    }

    public function push($job): ?string
    {
        $this->jobs[] = $job;

        return (string) count($this->jobs);
    }
}

class ScanTestJob extends RemovePathFromCloudinaryPublicId
{
    public array $createdAssets = [];

    protected function createAsset(string $publicId, array $upload): void
    {
        $this->createdAssets[] = [$publicId, $upload];
    }
}

describe('cloudinary/remove-paths-from-public-ids/scan', function() {
    beforeEach(function() {
        $this->previousApp = Craft::$app;

        $this->cloud = new InMemoryCloudinary();
        $this->queue = new ScanRecordingQueue();
        $guard = new SyncGuard();

        $volumes = $this->createMock(Volumes::class);
        $volumes->method('getVolumeById')->willReturnCallback(
            fn() => new StubVolume(new InMemoryCloudinaryFs($this->cloud, $guard), $this->subpath),
        );
        $this->subpath = '';

        $db = new \craft\db\Connection(['dsn' => 'sqlite::memory:']);
        $db->pdo = new PDO('sqlite::memory:');
        $db->pdo->exec('CREATE TABLE assets (id INTEGER, volumeId INTEGER, filename TEXT)');
        $db->pdo->exec('CREATE TABLE elements (id INTEGER, dateDeleted TEXT)');

        $app = $this->createMock(\craft\web\Application::class);
        $app->method('getVolumes')->willReturn($volumes);
        $app->method('getCache')->willReturn(new \yii\caching\ArrayCache());
        $app->method('getAssets')->willReturnCallback(fn() => $this->assets);
        $app->method('getElements')->willReturnCallback(fn() => $this->elements);
        $app->method('getQueue')->willReturn($this->queue);
        $app->method('getDb')->willReturn($db);
        $app->loadedModules = [CloudinaryPlugin::class => (object) ['syncGuard' => $guard]];
        Craft::$app = $app;

        $this->addCraftAsset = function(int $id, string $filename, int $volumeId = 7, ?string $dateDeleted = null) use ($db): void {
            $db->pdo->prepare('INSERT INTO assets VALUES (?, ?, ?)')->execute([$id, $volumeId, $filename]);
            $db->pdo->prepare('INSERT INTO elements VALUES (?, ?)')->execute([$id, $dateDeleted]);
        };

        // Runs the scan and returns the jobs it queued.
        $this->scan = function(): array {
            $controller = new RemovePathsFromPublicIdsController('remove-paths-from-public-ids', $this->createMock(\yii\base\Module::class), [
                'request' => new \yii\console\Request(),
                'response' => new \yii\console\Response(),
            ]);
            $controller->actionScan(7);

            return array_map(
                fn(RemovePathFromCloudinaryPublicId $job) => new ScanTestJob($job->volumeId, $job->publicId, $job->resourceType, $job->upload),
                $this->queue->jobs,
            );
        };
    });

    afterEach(function() {
        Craft::$app = $this->previousApp;
    });

    it('creates the Craft asset of a file whose name was taken until the other file was renamed', function() {
        $this->cloud->put('image', 'photo-old', 'products');
        $this->cloud->put('image', 'blog/photo', 'blog', 'blog content');
        ($this->addCraftAsset)(1, 'photo-old.jpg');
        // Neither a trashed asset nor one of another volume is this file's.
        ($this->addCraftAsset)(2, 'photo.jpg', dateDeleted: '2026-01-01 00:00:00');
        ($this->addCraftAsset)(3, 'photo.jpg', volumeId: 8);

        $jobs = ($this->scan)();
        expect($jobs)->toHaveCount(1);
        $jobs[0]->execute(null);

        expect($jobs[0]->createdAssets)->toBe([['photo', [
            'assetFolder' => 'blog',
            'displayName' => 'photo',
            'size' => strlen('blog content'),
            'width' => 800,
            'height' => 600,
            'format' => 'jpg',
            'createdAt' => '2026-01-01T00:00:00Z',
        ]]])
            ->and($this->cloud->file('image', 'photo'))->toMatchArray(['asset_folder' => 'blog', 'content' => 'blog content'])
            ->and($this->cloud->file('image', 'photo-old'))->not->toBeNull();
    });

    it('can be retried after the clash is resolved when the scan ran too early', function() {
        $this->cloud->put('image', 'photo', 'products');
        $this->cloud->put('image', 'blog/photo', 'blog');
        ($this->addCraftAsset)(1, 'photo.jpg');

        $jobs = ($this->scan)();
        expect($jobs)->toHaveCount(1)
            ->and(fn() => $jobs[0]->execute(null))->toThrow(BadRequest::class, 'already exists')
            ->and($jobs[0]->createdAssets)->toBe([]);

        $this->cloud->uploadApi()->rename('photo', 'photo-old', ['resource_type' => 'image']);
        $jobs[0]->execute(null);

        expect($jobs[0]->createdAssets)->toHaveCount(1)
            ->and($jobs[0]->createdAssets[0][1]['assetFolder'])->toBe('blog');
    });

    it('creates no second Craft asset for a file that already has one, whichever folder that is in', function() {
        $this->cloud->put('image', 'blog/photo', 'moved-in-cloudinary');
        // Craft kept the uploaded extension, Cloudinary reports "jpg".
        ($this->addCraftAsset)(1, 'photo.jpeg');

        $jobs = ($this->scan)();
        expect($jobs)->toHaveCount(1);
        $jobs[0]->execute(null);

        expect($jobs[0]->createdAssets)->toBe([])
            ->and($this->cloud->file('image', 'photo'))->not->toBeNull();
    });

    it('creates no Craft asset for a file moved out of the volume while its job waits', function() {
        $this->subpath = 'site';
        $this->cloud->put('image', 'blog/photo', 'site/blog');

        // Neither a folder nor an asset may be created.
        $this->assets = $this->createMock(Assets::class);
        $this->assets->expects($this->never())->method('ensureFolderByFullPathAndVolume');
        $this->elements = $this->createMock(Elements::class);
        $this->elements->expects($this->never())->method('saveElement');

        ($this->scan)();
        expect($this->queue->jobs)->toHaveCount(1)
            ->and($this->queue->jobs[0]->upload)->not->toBeNull();

        $this->cloud->adminApi()->update('blog/photo', ['resource_type' => 'image', 'asset_folder' => 'archive']);

        // The job as queued, with the real upload action.
        $this->queue->jobs[0]->execute(null);

        expect($this->cloud->file('image', 'photo'))->toMatchArray(['asset_folder' => 'archive']);
    });

    it('leaves files without a path in their public ID alone', function() {
        $this->cloud->put('image', 'photo', 'products');

        expect(($this->scan)())->toBe([]);
    });
});
