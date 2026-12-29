<?php

namespace Noo\CraftCloudinary\Tests\Support;

use Cloudinary\Api\Admin\AdminApi;
use Cloudinary\Api\ApiResponse;
use Cloudinary\Api\Exception\BadRequest;
use Cloudinary\Api\Exception\NotFound;
use Cloudinary\Api\Search\SearchApi;
use Cloudinary\Api\Upload\UploadApi;
use Cloudinary\Cloudinary;

/**
 * An in-memory stand-in for a Cloudinary account in dynamic folders mode.
 *
 * Like Cloudinary, it identifies a file by resource type and public ID
 * across the whole account, and keeps the asset folder as a separate
 * attribute. Tests can therefore check which files survive an operation.
 */
class InMemoryCloudinary extends Cloudinary
{
    /**
     * @var array<string, array> files by "resource_type:public_id"
     */
    public array $files = [];

    /**
     * @var array<string, true> asset folders by path
     */
    public array $folders = [];

    /**
     * @var array<int, array> every API call as [method, ...arguments]
     */
    public array $calls = [];

    /**
     * Called before every API call with the method name and its arguments.
     * Throw from it to simulate a failing request.
     */
    public ?\Closure $beforeCall = null;

    /**
     * Whether explicit() responses carry the asset folder.
     */
    public bool $explicitReportsAssetFolder = true;

    /**
     * Whether rename() responses carry the asset folder.
     */
    public bool $renameReportsAssetFolder = true;

    private InMemoryUploadApi $upload;
    private InMemoryAdminApi $admin;

    public function __construct()
    {
        parent::__construct([
            'cloud' => ['cloud_name' => 'demo', 'api_key' => 'key', 'api_secret' => 'secret'],
            'url' => ['analytics' => false, 'forceVersion' => false],
        ]);

        $this->upload = new InMemoryUploadApi($this);
        $this->admin = new InMemoryAdminApi($this);
    }

    public function uploadApi(): UploadApi
    {
        return $this->upload;
    }

    public function adminApi(): AdminApi
    {
        return $this->admin;
    }

    public function searchApi(): SearchApi
    {
        return new InMemorySearchApi($this);
    }

    public function put(string $resourceType, string $publicId, string $assetFolder = '', string $content = 'original', string $format = 'jpg'): void
    {
        $this->files["{$resourceType}:{$publicId}"] = [
            'public_id' => $publicId,
            'resource_type' => $resourceType,
            'type' => 'upload',
            'format' => $format,
            'asset_folder' => $assetFolder,
            'display_name' => basename($publicId),
            'bytes' => strlen($content),
            'width' => 800,
            'height' => 600,
            'created_at' => '2026-01-01T00:00:00Z',
            'content' => $content,
        ];

        $this->addFolder($assetFolder);
    }

    public function file(string $resourceType, string $publicId): ?array
    {
        return $this->files["{$resourceType}:{$publicId}"] ?? null;
    }

    public function addFolder(string $path): void
    {
        while ($path !== '' && $path !== '.') {
            $this->folders[$path] = true;
            $path = dirname($path);
        }
    }

    /**
     * @return string[] the methods of the recorded calls
     */
    public function calledMethods(): array
    {
        return array_column($this->calls, 0);
    }

    public function record(string $method, mixed ...$arguments): void
    {
        $this->calls[] = [$method, ...$arguments];

        if ($this->beforeCall !== null) {
            ($this->beforeCall)($method, ...$arguments);
        }
    }
}

class InMemoryUploadApi extends UploadApi
{
    public function __construct(private readonly InMemoryCloudinary $cloud)
    {
    }

    public function upload(mixed $file, array $options = []): ApiResponse
    {
        $this->cloud->record('upload', $file, $options);

        $key = "{$options['resource_type']}:{$options['public_id']}";
        $existing = $this->cloud->files[$key] ?? null;

        if ($existing !== null && empty($options['overwrite'])) {
            return new ApiResponse($existing + ['existing' => true], []);
        }

        $content = is_resource($file) ? stream_get_contents($file) : (string) $file;

        $this->cloud->put(
            $options['resource_type'],
            $options['public_id'],
            $options['asset_folder'] ?? ($existing['asset_folder'] ?? ''),
            $content,
        );

        return new ApiResponse($this->cloud->files[$key], []);
    }

    public function explicit(string $publicId, array $options = []): mixed
    {
        $this->cloud->record('explicit', $publicId, $options);

        $file = $this->cloud->file($options['resource_type'], $publicId)
            ?? throw new NotFound("Resource not found - {$publicId}");

        if (!$this->cloud->explicitReportsAssetFolder) {
            unset($file['asset_folder']);
        }

        return new ApiResponse($file, []);
    }

    public function destroy(string $publicId, array $options = []): ApiResponse
    {
        $this->cloud->record('destroy', $publicId, $options);

        $key = "{$options['resource_type']}:{$publicId}";
        $found = isset($this->cloud->files[$key]);
        unset($this->cloud->files[$key]);

        return new ApiResponse(['result' => $found ? 'ok' : 'not found'], []);
    }

    public function rename(string $fromPublicId, string $toPublicId, array $options = []): mixed
    {
        $this->cloud->record('rename', $fromPublicId, $toPublicId, $options);

        $resourceType = $options['resource_type'];
        $file = $this->cloud->file($resourceType, $fromPublicId)
            ?? throw new NotFound("Resource not found - {$fromPublicId}");

        if ($this->cloud->file($resourceType, $toPublicId) !== null && empty($options['overwrite'])) {
            throw new BadRequest("to_public_id({$toPublicId}) already exists");
        }

        unset($this->cloud->files["{$resourceType}:{$fromPublicId}"]);
        $file['public_id'] = $toPublicId;
        $this->cloud->files["{$resourceType}:{$toPublicId}"] = $file;

        if (!$this->cloud->renameReportsAssetFolder) {
            unset($file['asset_folder']);
        }

        return new ApiResponse($file, []);
    }
}

/**
 * Finds every file, whatever the expression, with only the requested fields.
 */
class InMemorySearchApi extends SearchApi
{
    private array $requestedFields = [];

    public function __construct(private readonly InMemoryCloudinary $cloud)
    {
    }

    public function fields(array|string $fields): static
    {
        $this->requestedFields = (array) $fields;

        return $this;
    }

    public function execute(): ApiResponse
    {
        $this->cloud->record('search', $this->requestedFields);

        return new ApiResponse([
            'resources' => array_map(
                fn(array $file) => array_intersect_key($file, array_flip($this->requestedFields)),
                array_values($this->cloud->files),
            ),
        ], []);
    }
}

class InMemoryAdminApi extends AdminApi
{
    public function __construct(private readonly InMemoryCloudinary $cloud)
    {
    }

    public function asset(string $publicId, array $options = []): ApiResponse
    {
        $this->cloud->record('asset', $publicId, $options);

        return new ApiResponse(
            $this->cloud->file($options['resource_type'], $publicId)
                ?? throw new NotFound("Resource not found - {$publicId}"),
            [],
        );
    }

    public function update(array|string $publicId, array $options = []): ApiResponse
    {
        $this->cloud->record('update', $publicId, $options);

        $key = "{$options['resource_type']}:{$publicId}";

        if (!isset($this->cloud->files[$key])) {
            throw new NotFound("Resource not found - {$publicId}");
        }

        if (array_key_exists('asset_folder', $options)) {
            $this->cloud->files[$key]['asset_folder'] = $options['asset_folder'];
            $this->cloud->addFolder($options['asset_folder']);
        }

        return new ApiResponse($this->cloud->files[$key], []);
    }

    public function assetsByAssetFolder(string $assetFolder, array $options = []): ApiResponse
    {
        $this->cloud->record('assetsByAssetFolder', $assetFolder, $options);

        return new ApiResponse([
            'resources' => array_values(array_filter(
                $this->cloud->files,
                static fn(array $file) => $file['asset_folder'] === $assetFolder,
            )),
        ], []);
    }

    public function rootFolders(array $options = []): ApiResponse
    {
        $this->cloud->record('rootFolders', $options);

        return $this->folderListing('');
    }

    public function subFolders(string $ofFolderPath, array $options = []): ApiResponse
    {
        $this->cloud->record('subFolders', $ofFolderPath, $options);

        if (!isset($this->cloud->folders[$ofFolderPath])) {
            throw new NotFound("Can't find folder with path {$ofFolderPath}");
        }

        return $this->folderListing($ofFolderPath);
    }

    public function createFolder(string $path): ApiResponse
    {
        $this->cloud->record('createFolder', $path);
        $this->cloud->addFolder($path);

        return new ApiResponse(['success' => true], []);
    }

    public function deleteFolder(string $path): ApiResponse
    {
        $this->cloud->record('deleteFolder', $path);

        foreach ($this->cloud->files as $file) {
            if ($file['asset_folder'] === $path || str_starts_with($file['asset_folder'], "{$path}/")) {
                throw new BadRequest('Folder is not empty');
            }
        }

        foreach (array_keys($this->cloud->folders) as $folder) {
            if ($folder === $path || str_starts_with($folder, "{$path}/")) {
                unset($this->cloud->folders[$folder]);
            }
        }

        return new ApiResponse(['deleted' => [$path]], []);
    }

    private function folderListing(string $parent): ApiResponse
    {
        $folders = [];

        foreach (array_keys($this->cloud->folders) as $path) {
            $dirname = dirname($path);

            if (($dirname === '.' ? '' : $dirname) === $parent) {
                $folders[] = ['name' => basename($path), 'path' => $path];
            }
        }

        return new ApiResponse(['folders' => $folders], []);
    }
}
