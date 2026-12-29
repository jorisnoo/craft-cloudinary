<?php

use craft\base\FsInterface;
use craft\elements\Asset;
use craft\errors\FsException;
use craft\models\Volume;
use craft\models\VolumeFolder;
use craft\services\Assets;
use League\Flysystem\Config;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToWriteFile;
use Noo\CraftCloudinary\Cloudinary as CloudinaryPlugin;
use Noo\CraftCloudinary\fs\CloudinaryAdapter;
use Noo\CraftCloudinary\listeners\AssetEventListener;
use Noo\CraftCloudinary\services\SyncGuard;
use Noo\CraftCloudinary\Tests\Support\InMemoryCloudinary;
use Noo\CraftCloudinary\Tests\Support\InMemoryCloudinaryFs;
use yii\base\ModelEvent;

beforeEach(function() {
    $this->previousApp = Craft::$app;
});

afterEach(function() {
    Craft::$app = $this->previousApp;
});

describe('CloudinaryAdapter with same-named files in different folders', function() {
    beforeEach(function() {
        $this->cloud = new InMemoryCloudinary();
        $this->cloud->put('image', 'photo', 'products');
        $this->cloud->put('image', 'unrelated', 'blog');
        $this->adapter = new CloudinaryAdapter($this->cloud);
    });

    it('finds a file only in the folder it is stored in', function() {
        expect($this->adapter->fileExists('products/photo.jpg'))->toBeTrue()
            ->and($this->adapter->fileExists('blog/photo.jpg'))->toBeFalse()
            ->and($this->adapter->fileExists('photo.jpg'))->toBeFalse()
            ->and($this->adapter->fileExists('blog/missing.jpg'))->toBeFalse();
    });

    it('does not delete the file of another folder', function() {
        $this->adapter->delete('blog/photo.jpg');

        expect($this->cloud->file('image', 'photo'))->not->toBeNull()
            ->and($this->cloud->file('image', 'unrelated'))->not->toBeNull()
            ->and($this->cloud->calledMethods())->not->toContain('destroy');
    });

    it('deletes the file stored at the path and nothing else', function() {
        $this->adapter->delete('products/photo.jpg');

        expect($this->cloud->file('image', 'photo'))->toBeNull()
            ->and($this->cloud->file('image', 'unrelated'))->not->toBeNull();
    });

    it('treats deleting a missing file as done', function() {
        $this->adapter->delete('blog/missing.jpg');

        expect($this->cloud->calledMethods())->not->toContain('destroy');
    });

    it('refuses to write over the file of another folder', function() {
        expect(fn() => $this->adapter->write('blog/photo.jpg', 'new', new Config()))
            ->toThrow(UnableToWriteFile::class, "already used by a file in the folder 'products'");

        expect($this->cloud->file('image', 'photo'))
            ->toMatchArray(['asset_folder' => 'products', 'content' => 'original'])
            ->and($this->cloud->calledMethods())->not->toContain('upload');
    });

    it('replaces the file stored at the path', function() {
        $this->adapter->write('products/photo.jpg', 'new', new Config());

        expect($this->cloud->file('image', 'photo'))
            ->toMatchArray(['asset_folder' => 'products', 'content' => 'new']);
    });

    it('never overwrites when it creates a file', function() {
        $this->adapter->write('blog/fresh.jpg', 'new', new Config());

        $upload = array_values(array_filter($this->cloud->calls, fn(array $call) => $call[0] === 'upload'))[0];

        expect($upload[2]['overwrite'])->toBeFalse()
            ->and($this->cloud->file('image', 'fresh'))
            ->toMatchArray(['asset_folder' => 'blog', 'content' => 'new']);
    });

    it('keeps both files when a deleted folder holds a file whose public ID contains a path', function() {
        // Craft addresses files by the last part of their path, so this
        // file and the one in "products" look the same to it.
        $this->cloud->put('image', 'blog/photo', 'blog');

        expect(fn() => $this->adapter->deleteDirectory('blog'))->toThrow(UnableToDeleteDirectory::class);

        expect($this->cloud->file('image', 'photo'))->not->toBeNull()
            ->and($this->cloud->file('image', 'blog/photo'))->not->toBeNull()
            ->and($this->cloud->file('image', 'unrelated'))->toBeNull();
    });

    it('asks the Admin API for the folder when the Upload API leaves it out', function() {
        $this->cloud->explicitReportsAssetFolder = false;

        expect($this->adapter->fileExists('products/photo.jpg'))->toBeTrue()
            ->and($this->adapter->fileExists('blog/photo.jpg'))->toBeFalse();

        $this->adapter->delete('blog/photo.jpg');

        expect($this->cloud->file('image', 'photo'))->not->toBeNull();
    });
});

class PreservationTestVolume extends Volume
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

class PreservationTestAsset extends Asset
{
    public function __construct(private readonly Volume $testVolume, private readonly string $testFilename)
    {
    }

    public function getVolume(): Volume
    {
        return $this->testVolume;
    }

    public function getFilename(bool $withExtension = true): string
    {
        return $this->testFilename;
    }
}

/**
 * Makes the calls Craft 5.12 makes on a volume's filesystem when an editor
 * moves, uploads or replaces a file, with the plugin's real listener,
 * filesystem and adapter on an in-memory Cloudinary.
 *
 * It covers the case the findings are about: no other Craft asset has the
 * name in the target folder, so Craft relies on the filesystem alone.
 */
class CraftVolumeHarness
{
    public InMemoryCloudinary $cloud;
    public SyncGuard $guard;
    public InMemoryCloudinaryFs $fs;
    public Volume $volume;

    /**
     * @var array<int, string> Craft folder paths by folder ID
     */
    public array $folders = [];

    public function __construct(private readonly string $subpath = '')
    {
        $this->cloud = new InMemoryCloudinary();
        $this->guard = new SyncGuard();
        $this->fs = new InMemoryCloudinaryFs($this->cloud, $this->guard);
        $this->volume = new PreservationTestVolume($this->fs, $subpath);

        $assets = test()->createMock(Assets::class);
        $assets->method('getFolderById')->willReturnCallback(
            fn(int $id) => isset($this->folders[$id])
                ? new VolumeFolder(['id' => $id, 'volumeId' => 7, 'path' => $this->folders[$id]])
                : null,
        );

        $app = test()->createMock(\craft\web\Application::class);
        $app->method('getCache')->willReturn(new \yii\caching\ArrayCache());
        $app->method('getAssets')->willReturn($assets);
        $app->loadedModules = [CloudinaryPlugin::class => (object) ['syncGuard' => $this->guard]];
        Craft::$app = $app;
    }

    /**
     * AssetsController::actionMoveAsset(): "Replace it" sends force.
     */
    public function moveAssetAction(string $from, string $to, bool $force = false): bool
    {
        if ($this->moveAsset($from, $to)) {
            return true;
        }

        if (!$force) {
            return false;
        }

        $this->fs->deleteFile($this->subpath . $to);

        return $this->moveAsset($from, $to);
    }

    /**
     * AssetsController::actionUpload(): Craft picks another name by itself
     * when the name is taken.
     *
     * @return string the path the file was stored at
     */
    public function uploadAction(string $path, string $content): string
    {
        if ($this->nameIsTaken($this->asset(null, $path), $path)) {
            $path = preg_replace('/\.(\w+)$/', '_2026-01-01-000000_abcd.$1', $path);
        }

        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $content);
        rewind($stream);

        $this->fs->writeFileFromStream($this->subpath . $path, $stream);

        return $path;
    }

    /**
     * AssetsController::actionReplaceFile() for "Replace it" after an
     * upload: clear the wanted name, then rename the uploaded file to it.
     */
    public function replaceFileAction(string $uploaded, string $target): bool
    {
        $this->fs->deleteFile($this->subpath . $target);

        return $this->moveAsset($uploaded, $target);
    }

    /**
     * Assets::moveAsset(): validate the new location, then Asset::_relocateFile().
     */
    private function moveAsset(string $from, string $to): bool
    {
        if ($this->nameIsTaken($this->asset(1, $from, $to), $to)) {
            return false;
        }

        $this->fs->renameFile($this->subpath . $from, $this->subpath . $to);

        return true;
    }

    /**
     * Asset::validate() with AssetLocationValidator, which asks
     * Assets::getNameReplacementInFolder() whether the name is free.
     */
    private function nameIsTaken(Asset $asset, string $path): bool
    {
        AssetEventListener::handleBeforeValidate(new ModelEvent(['sender' => $asset]));

        try {
            return $this->fs->fileExists($this->subpath . $path);
        } finally {
            AssetEventListener::handleAfterValidate();
        }
    }

    private function asset(?int $id, string $path, ?string $newPath = null): Asset
    {
        $asset = new PreservationTestAsset($this->volume, basename($path));
        $asset->id = $id;

        if ($id === null) {
            $asset->tempFilePath = '/tmp/upload';
            $asset->newLocation = '{folder:' . $this->folderId($path) . '}' . basename($path);

            return $asset;
        }

        $asset->folderId = $this->folderId($path);
        $asset->folderPath = $this->folders[$asset->folderId];
        $asset->newLocation = '{folder:' . $this->folderId($newPath) . '}' . basename($newPath);

        return $asset;
    }

    private function folderId(string $path): int
    {
        $dirname = dirname($path);
        $folderPath = $dirname === '.' ? '' : "{$dirname}/";
        $id = array_search($folderPath, $this->folders, true);

        if ($id === false) {
            $id = count($this->folders) + 1;
            $this->folders[$id] = $folderPath;
        }

        return $id;
    }
}

describe('Craft file operations on a Cloudinary volume', function() {
    beforeEach(function() {
        $this->craft = new CraftVolumeHarness();
        $this->cloud = $this->craft->cloud;
    });

    it('moves a file to an empty folder without a name clash', function() {
        $this->cloud->put('image', 'photo', 'a');

        expect($this->craft->moveAssetAction('a/photo.jpg', 'b/photo.jpg'))->toBeTrue()
            ->and($this->cloud->file('image', 'photo'))
            ->toMatchArray(['asset_folder' => 'b', 'content' => 'original'])
            ->and($this->cloud->calledMethods())->not->toContain('destroy');
    });

    it('moves every file of a folder that Craft moves with force', function() {
        $this->cloud->put('image', 'one', 'photos');
        $this->cloud->put('image', 'two', 'photos');
        $this->cloud->put('image', 'unrelated', 'archive');

        // Craft\helpers\Assets::fileTransferList() sends each file with force.
        foreach (['one', 'two'] as $name) {
            expect($this->craft->moveAssetAction("photos/{$name}.jpg", "archive/photos/{$name}.jpg", force: true))->toBeTrue();
        }

        expect($this->cloud->file('image', 'one'))->toMatchArray(['asset_folder' => 'archive/photos', 'content' => 'original'])
            ->and($this->cloud->file('image', 'two'))->toMatchArray(['asset_folder' => 'archive/photos', 'content' => 'original'])
            ->and($this->cloud->file('image', 'unrelated'))->toMatchArray(['asset_folder' => 'archive'])
            ->and($this->cloud->calledMethods())->not->toContain('destroy');
    });

    it('moves a file inside a volume subpath', function() {
        $craft = new CraftVolumeHarness('site/');
        $craft->cloud->put('image', 'photo', 'site/a');

        expect($craft->moveAssetAction('a/photo.jpg', 'b/photo.jpg', force: true))->toBeTrue()
            ->and($craft->cloud->file('image', 'photo'))->toMatchArray(['asset_folder' => 'site/b']);
    });

    it('keeps the file where it was when the move fails', function() {
        $this->cloud->put('image', 'photo', 'a');
        $this->cloud->beforeCall = function(string $method) {
            if ($method === 'update') {
                throw new \Cloudinary\Api\Exception\RateLimited('Rate limit exceeded');
            }
        };

        expect(fn() => $this->craft->moveAssetAction('a/photo.jpg', 'b/photo.jpg', force: true))
            ->toThrow(FsException::class);

        expect($this->cloud->file('image', 'photo'))->toMatchArray(['asset_folder' => 'a', 'content' => 'original'])
            ->and($this->cloud->calledMethods())->not->toContain('destroy');
    });

    it('reports a clash and keeps both files when a rename wants a name used in another folder', function() {
        $this->cloud->put('image', 'photo', 'a');
        $this->cloud->put('image', 'hero', 'z', 'other');

        expect($this->craft->moveAssetAction('a/photo.jpg', 'a/hero.jpg', force: true))->toBeFalse()
            ->and($this->cloud->file('image', 'photo'))->toMatchArray(['asset_folder' => 'a', 'content' => 'original'])
            ->and($this->cloud->file('image', 'hero'))->toMatchArray(['asset_folder' => 'z', 'content' => 'other'])
            ->and($this->cloud->calledMethods())->not->toContain('destroy');
    });

    it('still reports a clash when another file moved to the old folder of a finished move', function() {
        $this->cloud->put('image', 'photo', 'a');
        $this->craft->moveAssetAction('a/photo.jpg', 'b/photo.jpg');

        expect($this->craft->uploadAction('a/photo.jpg', 'new'))->toBe('a/photo_2026-01-01-000000_abcd.jpg')
            ->and($this->cloud->file('image', 'photo'))->toMatchArray(['asset_folder' => 'b', 'content' => 'original']);
    });

    it('uploads under another name when a file in another folder has the name', function() {
        $this->cloud->put('image', 'one', 'photos');

        $stored = $this->craft->uploadAction('archive/one.jpg', 'new');

        expect($stored)->toBe('archive/one_2026-01-01-000000_abcd.jpg')
            ->and($this->cloud->file('image', 'one'))->toMatchArray(['asset_folder' => 'photos', 'content' => 'original'])
            ->and($this->cloud->file('image', 'one_2026-01-01-000000_abcd'))->toMatchArray(['asset_folder' => 'archive', 'content' => 'new']);
    });

    it('keeps the file of the other folder when the editor chooses "Replace it" after an upload', function() {
        $this->cloud->put('image', 'one', 'photos');
        $stored = $this->craft->uploadAction('archive/one.jpg', 'new');

        expect($this->craft->replaceFileAction($stored, 'archive/one.jpg'))->toBeFalse()
            ->and($this->cloud->file('image', 'one'))->toMatchArray(['asset_folder' => 'photos', 'content' => 'original'])
            ->and($this->cloud->file('image', 'one_2026-01-01-000000_abcd'))->toMatchArray(['asset_folder' => 'archive', 'content' => 'new'])
            ->and($this->cloud->calledMethods())->not->toContain('destroy');
    });

    it('replaces a file of the same folder that Craft has no asset for', function() {
        $this->cloud->put('image', 'one', 'archive');
        $this->cloud->put('image', 'unrelated', 'photos');
        $stored = $this->craft->uploadAction('archive/one.jpg', 'new');

        expect($this->craft->replaceFileAction($stored, 'archive/one.jpg'))->toBeTrue()
            ->and($this->cloud->file('image', 'one'))->toMatchArray(['asset_folder' => 'archive', 'content' => 'new'])
            ->and($this->cloud->file('image', 'one_2026-01-01-000000_abcd'))->toBeNull()
            ->and($this->cloud->file('image', 'unrelated'))->not->toBeNull();
    });
});

describe('AssetEventListener relocation tracking', function() {
    beforeEach(function() {
        $this->craft = new CraftVolumeHarness('site/');
        $this->craft->folders = [1 => 'a/', 2 => 'b/'];

        $this->asset = new PreservationTestAsset($this->craft->volume, 'photo.jpeg');
        $this->asset->id = 5;
        $this->asset->folderId = 1;
        $this->asset->folderPath = 'a/';
        $this->asset->newLocation = '{folder:2}photo.jpeg';

        $this->relocating = fn() => $this->craft->guard->isRelocating('', 'site/a', 'image:photo');
    });

    it('tracks a file moved inside the volume until validation ends', function() {
        AssetEventListener::handleBeforeValidate(new ModelEvent(['sender' => $this->asset]));
        expect(($this->relocating)())->toBeTrue();

        AssetEventListener::handleAfterValidate();
        expect(($this->relocating)())->toBeFalse();
    });

    it('does not track uploads and replaced files', function() {
        $this->asset->tempFilePath = '/tmp/upload';
        AssetEventListener::handleBeforeValidate(new ModelEvent(['sender' => $this->asset]));
        expect(($this->relocating)())->toBeFalse();

        $this->asset->tempFilePath = null;
        $this->asset->id = null;
        AssetEventListener::handleBeforeValidate(new ModelEvent(['sender' => $this->asset]));
        expect(($this->relocating)())->toBeFalse();
    });

    it('does not track a move to another volume', function() {
        $this->craft->folders[3] = 'elsewhere/';
        $assets = test()->createMock(Assets::class);
        $assets->method('getFolderById')->willReturn(new VolumeFolder(['id' => 3, 'volumeId' => 8, 'path' => 'b/']));
        $app = test()->createMock(\craft\web\Application::class);
        $app->method('getAssets')->willReturn($assets);
        $app->loadedModules = Craft::$app->loadedModules;
        Craft::$app = $app;

        AssetEventListener::handleBeforeValidate(new ModelEvent(['sender' => $this->asset]));

        expect(($this->relocating)())->toBeFalse();
    });

    it('does not track files of other filesystems', function() {
        $asset = new PreservationTestAsset(new PreservationTestVolume(test()->createMock(FsInterface::class)), 'photo.jpeg');
        $asset->id = 5;
        $asset->folderId = 1;
        $asset->folderPath = 'a/';
        $asset->newLocation = '{folder:2}photo.jpeg';

        AssetEventListener::handleBeforeValidate(new ModelEvent(['sender' => $asset]));

        expect($this->craft->guard->isRelocating('', 'a', 'image:photo'))->toBeFalse();
    });

    it('forgets the previous file when the next asset is validated', function() {
        AssetEventListener::handleBeforeValidate(new ModelEvent(['sender' => $this->asset]));

        $this->asset->newLocation = null;
        AssetEventListener::handleBeforeValidate(new ModelEvent(['sender' => $this->asset]));

        expect(($this->relocating)())->toBeFalse();
    });
});
