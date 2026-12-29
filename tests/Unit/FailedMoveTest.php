<?php

use Cloudinary\Api\Exception\RateLimited;
use craft\elements\Asset;
use craft\errors\FsException;
use Noo\CraftCloudinary\actions\AssetMoveAction;
use Noo\CraftCloudinary\Cloudinary as CloudinaryPlugin;
use Noo\CraftCloudinary\services\SyncGuard;
use Noo\CraftCloudinary\Tests\Support\InMemoryCloudinary;
use Noo\CraftCloudinary\Tests\Support\InMemoryCloudinaryFs;

/**
 * The real move webhook action up to the point where it looks up the Craft
 * asset, which shows whether a notification is applied or skipped.
 */
class LookupRecordingMoveAction extends AssetMoveAction
{
    public array $lookedUp = [];

    protected function volumeSubpath(): string
    {
        return '';
    }

    protected function cloudName(): string
    {
        return '';
    }

    public function queryAsset(string $publicId, ?string $path, string $resourceType): ?Asset
    {
        $this->lookedUp[] = $publicId;

        return null;
    }
}

describe('a folder rename from Craft that fails partway', function() {
    beforeEach(function() {
        $this->previousApp = Craft::$app;

        $this->cloud = new InMemoryCloudinary();
        $this->guard = new SyncGuard();
        $this->fs = new InMemoryCloudinaryFs($this->cloud, $this->guard);

        $app = $this->createMock(\craft\web\Application::class);
        $app->method('getCache')->willReturn(new \yii\caching\ArrayCache());
        $app->loadedModules = [CloudinaryPlugin::class => (object) ['syncGuard' => $this->guard]];
        Craft::$app = $app;

        foreach (['one', 'two', 'three', 'four'] as $name) {
            $this->cloud->put('image', $name, 'old');
        }
        $this->cloud->put('image', 'unrelated', 'other');

        // Cloudinary's hourly Admin API limit is reached at the third file.
        $this->hitRateLimit = function() {
            $updates = 0;
            $this->cloud->beforeCall = function(string $method) use (&$updates) {
                if ($method === 'update' && ++$updates > 2) {
                    throw new RateLimited('Rate limit exceeded');
                }
            };
        };

        // The notifications Cloudinary sends for the files that did move.
        $this->receiveMoveNotifications = function(): array {
            $action = new LookupRecordingMoveAction(7);
            $action->move([
                'one' => ['resource_type' => 'image', 'from_asset_folder' => 'old', 'to_asset_folder' => 'new'],
                'two' => ['resource_type' => 'image', 'from_asset_folder' => 'old', 'to_asset_folder' => 'new'],
            ]);

            return $action->lookedUp;
        };

        $this->folders = fn() => array_map(
            fn(string $name) => $this->cloud->file('image', $name)['asset_folder'],
            ['one' => 'one', 'two' => 'two', 'three' => 'three', 'four' => 'four', 'unrelated' => 'unrelated'],
        );
    });

    afterEach(function() {
        Craft::$app = $this->previousApp;
    });

    it('keeps every file and applies the notifications for the files that moved', function() {
        ($this->hitRateLimit)();

        expect(fn() => $this->fs->renameDirectory('old', 'new'))->toThrow(FsException::class);

        expect(($this->folders)())
            ->toBe(['one' => 'new', 'two' => 'new', 'three' => 'old', 'four' => 'old', 'unrelated' => 'other'])
            ->and($this->cloud->calledMethods())->not->toContain('destroy')
            ->and(($this->receiveMoveNotifications)())->toBe(['one', 'two'])
            ->and($this->guard->wasChangedFromCraft('', 'image:three'))->toBeFalse()
            ->and($this->guard->wasChangedFromCraft('', 'folder:old'))->toBeFalse()
            ->and($this->guard->wasChangedFromCraft('', 'folder:new'))->toBeFalse();
    });

    it('finishes the rename when the editor retries it', function() {
        ($this->hitRateLimit)();
        expect(fn() => $this->fs->renameDirectory('old', 'new'))->toThrow(FsException::class);

        $this->cloud->beforeCall = null;
        $this->fs->renameDirectory('old', 'new');

        expect(($this->folders)())
            ->toBe(['one' => 'new', 'two' => 'new', 'three' => 'new', 'four' => 'new', 'unrelated' => 'other'])
            ->and($this->cloud->calledMethods())->not->toContain('destroy');
    });

    it('still skips the notifications echoing a rename that succeeded', function() {
        $this->fs->renameDirectory('old', 'new');

        expect(($this->folders)())
            ->toBe(['one' => 'new', 'two' => 'new', 'three' => 'new', 'four' => 'new', 'unrelated' => 'other'])
            ->and(($this->receiveMoveNotifications)())->toBe([])
            ->and($this->guard->wasChangedFromCraft('', 'folder:new'))->toBeTrue();
    });

    it('applies the notifications for a single file whose move failed', function() {
        $this->cloud->beforeCall = function(string $method) {
            if ($method === 'update') {
                throw new RateLimited('Rate limit exceeded');
            }
        };

        expect(fn() => $this->fs->renameFile('old/one.jpg', 'new/one.jpg'))->toThrow(FsException::class);

        expect($this->guard->wasChangedFromCraft('', 'image:one'))->toBeFalse()
            ->and($this->cloud->file('image', 'one')['asset_folder'])->toBe('old');
    });
});
