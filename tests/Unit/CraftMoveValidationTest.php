<?php

use craft\base\Event;
use craft\base\FieldInterface;
use craft\config\GeneralConfig;
use craft\db\Connection;
use craft\elements\Asset;
use craft\models\VolumeFolder;
use craft\services\Assets;
use craft\services\Config;
use craft\services\Elements;
use craft\services\Volumes;
use Noo\CraftCloudinary\Cloudinary as CloudinaryPlugin;
use Noo\CraftCloudinary\listeners\AssetEventListener;
use Noo\CraftCloudinary\services\SyncGuard;
use Noo\CraftCloudinary\Tests\Support\InMemoryCloudinary;
use Noo\CraftCloudinary\Tests\Support\InMemoryCloudinaryFs;
use Noo\CraftCloudinary\Tests\Support\StubVolume;

/**
 * A real asset that needs no Craft installation: it is built without the
 * element setup and without the custom field behavior, which Craft compiles
 * at runtime. Its rules, validators and events are Craft's own.
 */
class ValidatedAsset extends Asset
{
    public function __construct()
    {
    }

    protected function defineBehaviors(): array
    {
        return [];
    }

    protected function fieldByHandle(string $handle): ?FieldInterface
    {
        return null;
    }
}

/**
 * Runs a move, a rename and an upload through Craft 5's own code up to the
 * point where the file would be written: Assets::moveAsset(),
 * Asset::beforeSave(), Asset::rules(), AssetLocationValidator and
 * Assets::getNameReplacementInFolder(). The plugin's listener is registered
 * the way the plugin registers it.
 *
 * The Craft app around that code is a stand-in: the folders, the volume,
 * the config, the two tables the name check reads, and Cloudinary.
 */
describe('Craft\'s own checks for a move, rename or upload on a Cloudinary volume', function() {
    beforeEach(function() {
        $this->previousApp = Craft::$app;

        $this->cloud = new InMemoryCloudinary();
        $guard = new SyncGuard();
        $volume = new StubVolume(new InMemoryCloudinaryFs($this->cloud, $guard), 'site/');

        $this->folders = [1 => 'a/', 2 => 'b/'];

        // Craft's real service, with only the folder lookup replaced.
        $assets = $this->getMockBuilder(Assets::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getFolderById'])
            ->getMock();
        $this->folder = fn(int $id) => isset($this->folders[$id])
            ? new VolumeFolder(['id' => $id, 'volumeId' => 7, 'path' => $this->folders[$id]])
            : null;
        $assets->method('getFolderById')->willReturnCallback($this->folder);

        // Elements::saveElement() calls beforeSave() and then validate()
        // before it writes anything. Those two steps are all that runs here.
        $elements = $this->createMock(Elements::class);
        $elements->method('saveElement')->willReturnCallback(
            fn(Asset $asset) => $asset->beforeSave($asset->id === null) && $asset->validate(),
        );

        $volumes = $this->createMock(Volumes::class);
        $volumes->method('getVolumeById')->willReturn($volume);

        $config = $this->createMock(Config::class);
        $config->method('getGeneral')->willReturn(new GeneralConfig());

        // The tables Craft's name check searches for assets in the folder.
        $db = new Connection(['dsn' => 'sqlite::memory:']);
        $db->pdo = new PDO('sqlite::memory:');
        $db->pdo->exec('CREATE TABLE elements (id INTEGER PRIMARY KEY, dateDeleted TEXT)');
        $db->pdo->exec('CREATE TABLE assets (id INTEGER PRIMARY KEY, folderId INTEGER, filename TEXT)');

        $app = $this->createMock(\craft\web\Application::class);
        $app->method('getAssets')->willReturn($assets);
        $app->method('getElements')->willReturn($elements);
        $app->method('getVolumes')->willReturn($volumes);
        $app->method('getConfig')->willReturn($config);
        $app->method('getDb')->willReturn($db);
        $app->method('getRequest')->willReturn($this->createMock(\craft\web\Request::class));
        $app->method('getCache')->willReturn(new \yii\caching\ArrayCache());
        $app->loadedModules = [CloudinaryPlugin::class => (object) ['syncGuard' => $guard]];
        Craft::$app = $app;
        $app->method('getI18n')->willReturn(new \yii\i18n\I18N());

        AssetEventListener::register();

        $this->asset = function(string $filename, int $folderId): Asset {
            $asset = new ValidatedAsset();
            $asset->id = 5;
            $asset->setVolumeId(7);
            $asset->folderId = $folderId;
            $asset->folderPath = $this->folders[$folderId];
            $asset->setFilename($filename);
            $asset->title = 'Photo';

            return $asset;
        };
    });

    afterEach(function() {
        Event::offAll();
        Craft::$app = $this->previousApp;
    });

    it('accepts a move to an empty folder under the same name', function() {
        $this->cloud->put('image', 'photo', 'site/a');
        $asset = ($this->asset)('photo.jpg', 1);

        expect(Craft::$app->getAssets()->moveAsset($asset, ($this->folder)(2)))->toBeTrue()
            ->and($asset->getErrors())->toBe([])
            ->and($asset->newLocation)->toBe('{folder:2}photo.jpg')
            ->and($asset->conflictingFilename)->toBeNull()
            ->and($asset->locationError)->toBeNull();
    });

    it('refuses a rename to a name that a file in another folder uses', function() {
        $this->cloud->put('image', 'photo', 'site/a');
        $this->cloud->put('image', 'hero', 'site/b');
        $asset = ($this->asset)('photo.jpg', 1);

        expect(Craft::$app->getAssets()->moveAsset($asset, ($this->folder)(1), 'hero.jpg'))->toBeFalse()
            ->and(array_keys($asset->getErrors()))->toBe(['newLocation'])
            ->and($asset->locationError)->toBe(Asset::ERROR_FILENAME_CONFLICT)
            ->and($asset->conflictingFilename)->toBe('hero.jpg')
            ->and($asset->suggestedFilename)->toMatch('/^hero_\d{4}-\d{2}-\d{2}-\d{6}_[a-z]{4}\.jpg$/');
    });

    it('gives an upload another name when a file in another folder uses the name', function() {
        $this->cloud->put('image', 'photo', 'site/a');

        // What AssetsController::actionUpload() sets before it saves.
        $asset = new ValidatedAsset();
        $asset->tempFilePath = '/tmp/upload.jpg';
        $asset->setFilename('photo.jpg');
        $asset->newFolderId = 2;
        $asset->setVolumeId(7);
        $asset->avoidFilenameConflicts = true;
        $asset->setScenario(Asset::SCENARIO_CREATE);

        expect(Craft::$app->getElements()->saveElement($asset))->toBeTrue()
            ->and($asset->getErrors())->toBe([])
            ->and($asset->conflictingFilename)->toBe('photo.jpg')
            ->and($asset->newLocation)->toMatch('/^\{folder:2\}photo_\d{4}-\d{2}-\d{2}-\d{6}_[a-z]{4}\.jpg$/');
    });

    it('stops tracking the moved file once Craft has validated it', function() {
        $this->cloud->put('image', 'photo', 'site/a');

        Craft::$app->getAssets()->moveAsset(($this->asset)('photo.jpg', 1), ($this->folder)(2));

        // An upload of the same name later in the request is a clash again.
        expect(Craft::$app->getAssets()->getNameReplacementInFolder('photo.jpg', 2))->not->toBe('photo.jpg');
    });
});
