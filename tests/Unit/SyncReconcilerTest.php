<?php

use Noo\CraftCloudinary\services\SyncReconciler;

describe('SyncReconciler resource key building', function() {
    // Use reflection to test the private buildResourceKey method
    beforeEach(function() {
        $this->reconciler = new SyncReconciler();
        $this->method = new ReflectionMethod(SyncReconciler::class, 'buildResourceKey');
    });

    it('builds key for image with folder', function() {
        $resource = [
            'public_id' => 'hero-banner',
            'resource_type' => 'image',
            'format' => 'jpg',
            'asset_folder' => 'photos',
        ];

        $key = $this->method->invoke($this->reconciler, $resource);

        expect($key)->toBe('photos/image:hero-banner');
    });

    it('builds key for image without folder', function() {
        $resource = [
            'public_id' => 'logo',
            'resource_type' => 'image',
            'format' => 'png',
            'asset_folder' => '',
        ];

        $key = $this->method->invoke($this->reconciler, $resource);

        expect($key)->toBe('image:logo');
    });

    it('builds key for raw resource without format extension', function() {
        $resource = [
            'public_id' => 'document.pdf',
            'resource_type' => 'raw',
            'format' => 'pdf',
            'asset_folder' => 'docs',
        ];

        $key = $this->method->invoke($this->reconciler, $resource);

        expect($key)->toBe('docs/image:document');
    });

    it('builds key for video with nested folder', function() {
        $resource = [
            'public_id' => 'intro',
            'resource_type' => 'video',
            'format' => 'mp4',
            'asset_folder' => 'media/videos',
        ];

        $key = $this->method->invoke($this->reconciler, $resource);

        expect($key)->toBe('media/videos/video:intro');
    });

    it('strips leading/trailing slashes from folder path', function() {
        $resource = [
            'public_id' => 'test',
            'resource_type' => 'image',
            'format' => 'webp',
            'asset_folder' => '/photos/',
        ];

        $key = $this->method->invoke($this->reconciler, $resource);

        expect($key)->toBe('photos/image:test');
    });

    it('uses basename when public_id contains path', function() {
        $resource = [
            'public_id' => 'old/path/image',
            'resource_type' => 'image',
            'format' => 'jpg',
            'asset_folder' => '',
        ];

        $key = $this->method->invoke($this->reconciler, $resource);

        expect($key)->toBe('image:image');
    });
});

describe('SyncReconciler Craft asset keys', function() {
    beforeEach(function() {
        $this->reconciler = new SyncReconciler();
        $this->resourceKey = new ReflectionMethod(SyncReconciler::class, 'buildResourceKey');
        $this->craftKey = new ReflectionMethod(SyncReconciler::class, 'buildCraftAssetKey');
    });

    it('matches a .jpeg asset to the jpg format Cloudinary reports', function() {
        $resource = ['public_id' => 'photo', 'resource_type' => 'image', 'format' => 'jpg', 'asset_folder' => 'photos'];
        $craftAsset = ['filename' => 'photo.jpeg', 'folderPath' => 'photos/'];

        expect($this->craftKey->invoke($this->reconciler, $craftAsset))
            ->toBe($this->resourceKey->invoke($this->reconciler, $resource));
    });

    it('matches root assets', function() {
        $resource = ['public_id' => 'logo', 'resource_type' => 'image', 'format' => 'png', 'asset_folder' => ''];
        $craftAsset = ['filename' => 'logo.png', 'folderPath' => ''];

        expect($this->craftKey->invoke($this->reconciler, $craftAsset))
            ->toBe($this->resourceKey->invoke($this->reconciler, $resource));
    });

    it('keeps uppercase extensions as raw files', function() {
        $resource = ['public_id' => 'scan.JPG', 'resource_type' => 'raw', 'asset_folder' => ''];
        $craftAsset = ['filename' => 'scan.JPG', 'folderPath' => ''];

        expect($this->craftKey->invoke($this->reconciler, $craftAsset))
            ->toBe($this->resourceKey->invoke($this->reconciler, $resource));
    });

    it('matches files uploaded to Cloudinary as raw despite an image extension', function() {
        $resource = ['public_id' => 'document.pdf', 'resource_type' => 'raw', 'format' => 'pdf', 'asset_folder' => ''];
        $craftAsset = ['filename' => 'document.pdf', 'folderPath' => ''];

        expect($this->craftKey->invoke($this->reconciler, $craftAsset))
            ->toBe($this->resourceKey->invoke($this->reconciler, $resource));
    });

    it('does not match assets in another folder', function() {
        $resource = ['public_id' => 'photo', 'resource_type' => 'image', 'format' => 'jpg', 'asset_folder' => 'a'];
        $craftAsset = ['filename' => 'photo.jpg', 'folderPath' => 'b/'];

        expect($this->craftKey->invoke($this->reconciler, $craftAsset))
            ->not->toBe($this->resourceKey->invoke($this->reconciler, $resource));
    });
});

describe('SyncReconciler Cloudinary folder scoping', function() {
    it('uses one paginated prefix search and makes returned folders volume-relative', function() {
        $client = new class() {
            public array $requests = [];

            public function searchApi(): object
            {
                return new class($this) {
                    private string $expression;
                    private array $fields;
                    private int $maxResults;
                    private ?string $nextCursor = null;

                    public function __construct(private object $client)
                    {
                    }

                    public function expression(string $expression): static
                    {
                        $this->expression = $expression;
                        return $this;
                    }

                    public function fields(array $fields): static
                    {
                        $this->fields = $fields;
                        return $this;
                    }

                    public function maxResults(int $maxResults): static
                    {
                        $this->maxResults = $maxResults;
                        return $this;
                    }

                    public function nextCursor(string $nextCursor): static
                    {
                        $this->nextCursor = $nextCursor;
                        return $this;
                    }

                    public function execute(): ArrayObject
                    {
                        $this->client->requests[] = [
                            'expression' => $this->expression,
                            'fields' => $this->fields,
                            'maxResults' => $this->maxResults,
                            'nextCursor' => $this->nextCursor,
                        ];

                        if ($this->nextCursor === null) {
                            return new ArrayObject([
                                'resources' => [[
                                    'public_id' => 'root-image',
                                    'resource_type' => 'image',
                                    'format' => 'jpg',
                                    'asset_folder' => 'volume-a',
                                ]],
                                'next_cursor' => 'page-2',
                            ]);
                        }

                        return new ArrayObject(['resources' => [[
                            'public_id' => 'nested-image',
                            'resource_type' => 'image',
                            'format' => 'jpg',
                            'asset_folder' => 'volume-a/nested',
                        ]]]);
                    }
                };
            }
        };
        $reconciler = new SyncReconciler();
        $method = new ReflectionMethod(SyncReconciler::class, 'fetchAllCloudinaryAssets');

        $assets = $method->invoke($reconciler, $client, '/volume-a/');

        expect(array_column($assets, 'asset_folder'))->toBe(['', 'nested'])
            ->and($client->requests)->toHaveCount(2)
            ->and($client->requests[0]['expression'])
            ->toBe('type:upload AND (asset_folder=volume-a OR asset_folder=volume-a/*)')
            ->and($client->requests[0]['maxResults'])->toBe(500)
            ->and($client->requests[0]['nextCursor'])->toBeNull()
            ->and($client->requests[1]['nextCursor'])->toBe('page-2');
    });
});

describe('SyncReconciler delete grace period', function() {
    beforeEach(function() {
        $this->reconciler = new SyncReconciler();
        $this->method = new ReflectionMethod(SyncReconciler::class, 'isWithinDeleteGracePeriod');
    });

    it('protects assets created within the grace period', function() {
        $recent = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('-5 minutes')
            ->format('Y-m-d H:i:s');

        expect($this->method->invoke($this->reconciler, $recent))->toBeTrue();
    });

    it('allows deleting assets older than the grace period', function() {
        $old = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('-2 hours')
            ->format('Y-m-d H:i:s');

        expect($this->method->invoke($this->reconciler, $old))->toBeFalse();
    });

    it('allows deleting assets without a creation date', function() {
        expect($this->method->invoke($this->reconciler, null))->toBeFalse();
    });
});

describe('SyncReconciler metadata change detection', function() {
    beforeEach(function() {
        $this->reconciler = new SyncReconciler();
        $this->method = new ReflectionMethod(SyncReconciler::class, 'hasMetadataChanged');
    });

    it('detects size changes', function() {
        $craft = ['size' => '1024', 'width' => '800', 'height' => '600'];
        $cloudinary = ['resource_type' => 'image', 'bytes' => 2048, 'width' => 800, 'height' => 600];

        expect($this->method->invoke($this->reconciler, $craft, $cloudinary))->toBeTrue();
    });

    it('detects width changes for images', function() {
        $craft = ['size' => '1024', 'width' => '800', 'height' => '600'];
        $cloudinary = ['resource_type' => 'image', 'bytes' => 1024, 'width' => 1600, 'height' => 600];

        expect($this->method->invoke($this->reconciler, $craft, $cloudinary))->toBeTrue();
    });

    it('detects height changes for images', function() {
        $craft = ['size' => '1024', 'width' => '800', 'height' => '600'];
        $cloudinary = ['resource_type' => 'image', 'bytes' => 1024, 'width' => 800, 'height' => 1200];

        expect($this->method->invoke($this->reconciler, $craft, $cloudinary))->toBeTrue();
    });

    it('ignores width/height changes for non-image resources', function() {
        $craft = ['size' => '1024', 'width' => null, 'height' => null];
        $cloudinary = ['resource_type' => 'video', 'bytes' => 1024, 'width' => 1920, 'height' => 1080];

        expect($this->method->invoke($this->reconciler, $craft, $cloudinary))->toBeFalse();
    });

    it('returns false when nothing changed', function() {
        $craft = ['size' => '1024', 'width' => '800', 'height' => '600'];
        $cloudinary = ['resource_type' => 'image', 'bytes' => 1024, 'width' => 800, 'height' => 600];

        expect($this->method->invoke($this->reconciler, $craft, $cloudinary))->toBeFalse();
    });

    it('detects raw images without dimensions', function() {
        $craft = ['filename' => 'scan.JPG', 'size' => '1024', 'width' => null, 'height' => null];
        $cloudinary = ['resource_type' => 'raw', 'bytes' => 1024];

        expect($this->method->invoke($this->reconciler, $craft, $cloudinary))->toBeTrue();
    });

    it('ignores raw files without readable dimensions', function() {
        $cloudinary = ['resource_type' => 'raw', 'bytes' => 1024];

        foreach (['logo.SVG', 'data.zip'] as $filename) {
            $craft = ['filename' => $filename, 'size' => '1024', 'width' => null, 'height' => null];

            expect($this->method->invoke($this->reconciler, $craft, $cloudinary))->toBeFalse();
        }
    });

    it('handles null cloudinary values', function() {
        $craft = ['size' => '1024', 'width' => '800', 'height' => '600'];
        $cloudinary = [];

        expect($this->method->invoke($this->reconciler, $craft, $cloudinary))->toBeFalse();
    });
});

it('counts only persisted changes and previews without writing', function() {
    $reconciler = new class() extends SyncReconciler {
        public int $writes = 0;

        protected function createCraftAsset($client, int $volumeId, array $resource): bool
        {
            $this->writes++;
            return $resource['public_id'] === 'ok';
        }

        protected function updateCraftAsset($client, array $craftAsset, array $cloudinaryResource): bool
        {
            $this->writes++;
            return false;
        }

        protected function deleteCraftAsset(int $id): bool
        {
            $this->writes++;
            return false;
        }
    };
    $remote = array_map(fn($id) => [
        'resource_type' => 'image', 'public_id' => $id, 'format' => 'jpg', 'bytes' => 2,
    ], ['ok', 'rejected', 'changed']);
    $local = [
        ['id' => 1, 'filename' => 'changed.jpg', 'size' => 1],
        ['id' => 2, 'filename' => 'missing.jpg', 'size' => 1],
    ];
    $method = new ReflectionMethod(SyncReconciler::class, 'reconcileAssets');

    expect($method->invoke($reconciler, 1, null, $remote, $local, true, true))
        ->toMatchArray(['created' => 2, 'updated' => 1, 'deleted' => 1, 'failed' => 0])
        ->and($reconciler->writes)->toBe(0);

    expect($method->invoke($reconciler, 1, null, $remote, $local, false, true))
        ->toMatchArray(['created' => 1, 'updated' => 0, 'deleted' => 0, 'failed' => 3])
        ->and($reconciler->writes)->toBe(4);
});

class MoveTrackingReconciler extends SyncReconciler
{
    public array $created = [];
    public array $moved = [];
    public array $deleted = [];

    protected function createCraftAsset($client, int $volumeId, array $resource): bool
    {
        $this->created[] = $resource['public_id'];
        return true;
    }

    protected function moveCraftAsset($client, int $volumeId, array $craftAsset, array $cloudinaryResource): bool
    {
        $this->moved[$craftAsset['id']] = $cloudinaryResource['asset_folder'];
        return true;
    }

    protected function deleteCraftAsset(int $id): bool
    {
        $this->deleted[] = $id;
        return true;
    }
}

describe('SyncReconciler with files moved in Cloudinary', function() {
    beforeEach(function() {
        $this->reconciler = new MoveTrackingReconciler();
        $this->reconcile = function(array $remote, array $local, bool $dryRun = false, bool $force = false) {
            $method = new ReflectionMethod(SyncReconciler::class, 'reconcileAssets');

            return $method->invoke($this->reconciler, 1, null, $remote, $local, $dryRun, $force);
        };
        $this->remote = fn(string $publicId, string $folder, string $type = 'image', string $format = 'jpg') => [
            'resource_type' => $type, 'public_id' => $publicId, 'format' => $format, 'bytes' => 1, 'asset_folder' => $folder,
        ];
        $this->local = fn(int $id, string $filename, string $folderPath) => [
            'id' => $id, 'filename' => $filename, 'folderPath' => $folderPath, 'size' => 1,
            'dateCreated' => '2020-01-01 00:00:00',
        ];
    });

    it('moves the existing Craft asset instead of deleting and recreating it', function() {
        $remote = [($this->remote)('two', 'archive')];
        $local = [($this->local)(3, 'two.jpg', 'photos/')];
        foreach (range(10, 23) as $id) {
            $remote[] = ($this->remote)("file{$id}", 'photos');
            $local[] = ($this->local)($id, "file{$id}.jpg", 'photos/');
        }

        expect(($this->reconcile)($remote, $local))
            ->toMatchArray(['moved' => 1, 'created' => 0, 'deleted' => 0, 'failed' => 0, 'unchanged' => 14])
            ->and($this->reconciler->moved)->toBe([3 => 'archive'])
            ->and($this->reconciler->created)->toBe([])
            ->and($this->reconciler->deleted)->toBe([]);
    });

    it('matches a moved .jpeg asset to the jpg format Cloudinary reports', function() {
        ($this->reconcile)([($this->remote)('photo', '')], [($this->local)(3, 'photo.jpeg', 'photos/')]);

        expect($this->reconciler->moved)->toBe([3 => ''])
            ->and($this->reconciler->created)->toBe([])
            ->and($this->reconciler->deleted)->toBe([]);
    });

    it('does not count moved files against the deletion limit', function() {
        $remote = [];
        $local = [];
        foreach (range(1, 4) as $id) {
            $remote[] = ($this->remote)("file{$id}", 'new');
            $local[] = ($this->local)($id, "file{$id}.jpg", 'old/');
        }

        expect(($this->reconcile)($remote, $local))->toMatchArray(['moved' => 4, 'deleted' => 0])
            ->and(array_keys($this->reconciler->moved))->toBe([1, 2, 3, 4]);
    });

    it('previews a move without writing', function() {
        expect(($this->reconcile)([($this->remote)('two', 'archive')], [($this->local)(3, 'two.jpg', 'photos/')], dryRun: true))
            ->toMatchArray(['moved' => 1, 'created' => 0, 'deleted' => 0])
            ->and($this->reconciler->moved)->toBe([]);
    });

    it('leaves the Craft assets alone when several of them match the moved file', function() {
        $remote = [($this->remote)('two', 'archive'), ($this->remote)('other', 'photos')];
        $local = [
            ($this->local)(3, 'two.jpg', 'photos/'),
            ($this->local)(4, 'two.jpg', 'drafts/'),
            ($this->local)(5, 'other.jpg', 'photos/'),
        ];

        expect(($this->reconcile)($remote, $local, force: true))
            ->toMatchArray(['moved' => 0, 'created' => 0, 'deleted' => 0, 'failed' => 0, 'unchanged' => 1])
            ->and($this->reconciler->moved)->toBe([])
            ->and($this->reconciler->created)->toBe([])
            ->and($this->reconciler->deleted)->toBe([]);
    });

    it('still deletes and creates assets for different files', function() {
        $remote = [($this->remote)('new', 'archive'), ($this->remote)('kept', 'photos')];
        $local = [($this->local)(3, 'gone.jpg', 'photos/'), ($this->local)(4, 'kept.jpg', 'photos/')];

        expect(($this->reconcile)($remote, $local, force: true))
            ->toMatchArray(['moved' => 0, 'created' => 1, 'deleted' => 1])
            ->and($this->reconciler->created)->toBe(['new'])
            ->and($this->reconciler->deleted)->toBe([3]);
    });

    it('does not match files of another resource type', function() {
        $remote = [($this->remote)('clip', 'archive', 'video', 'mp4'), ($this->remote)('kept', 'photos')];
        $local = [($this->local)(3, 'clip.jpg', 'photos/'), ($this->local)(4, 'kept.jpg', 'photos/')];

        ($this->reconcile)($remote, $local, force: true);

        expect($this->reconciler->moved)->toBe([])
            ->and($this->reconciler->created)->toBe(['clip'])
            ->and($this->reconciler->deleted)->toBe([3]);
    });

    it('does not move a Craft asset to a file whose public ID contains a path', function() {
        $remote = [($this->remote)('blog/photo', 'blog'), ($this->remote)('kept', 'photos')];
        $local = [($this->local)(3, 'photo.jpg', 'products/'), ($this->local)(4, 'kept.jpg', 'photos/')];

        ($this->reconcile)($remote, $local, force: true);

        expect($this->reconciler->moved)->toBe([])
            ->and($this->reconciler->created)->toBe([])
            ->and($this->reconciler->deleted)->toBe([3]);
    });
});
