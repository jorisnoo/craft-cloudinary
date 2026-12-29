# Cloudinary for Craft CMS

This plugin integrates [Cloudinary](https://cloudinary.com/) with [Craft CMS](https://craftcms.com/). Assets can be uploaded from Craft's control panel and then transformed and delivered by Cloudinary, even if stored in a different filesystem. The plugin is compatible with your existing Craft template code and named image transforms.

This is a fork of [thomasvantuycom/craft-cloudinary](https://github.com/thomasvantuycom/craft-cloudinary) with additional features including webhook synchronization, a dedicated log file, and improved error handling. It ships its own Flysystem adapter, based on [thomasvantuycom/flysystem-cloudinary](https://github.com/thomasvantuycom/flysystem-cloudinary), and supports Cloudinary's dynamic folders mode only.

## Version Strategy

| Branch    | Version | Craft CMS |
|-----------|---------|-----------|
| `main`    | 2.x     | 5.x       |
| `craft-4` | 1.x     | 4.x       |

## Requirements

- Craft CMS 5.0.0 or later
- PHP 8.2 or later

## Installation

```bash
composer require jorisnoo/craft-cloudinary
./craft plugin/install cloudinary
```

## Setup

The plugin adds a Cloudinary filesystem type to Craft. It can be used solely as a transform filesystem or as a storage filesystem as well.

To create a new Cloudinary filesystem, visit **Settings** → **Filesystems**, press **New filesystem**, and select "Cloudinary" as the **Filesystem Type**. Configure your Cloud Name, API Key, and API Secret (environment variables are supported).

To start using the filesystem, visit **Settings** → **Assets** → **Volumes**. You can create a new volume using the Cloudinary filesystem for both storage and transforms, or add the Cloudinary filesystem to any existing volume for transforms only. In the latter case, assets with public URLs from any filesystem are transformed by Cloudinary using the [fetch feature](https://cloudinary.com/documentation/fetch_remote_images#fetch_and_deliver_remote_files).

> **Important:** Only one Cloudinary-backed Craft asset volume is supported. Do not configure multiple storage volumes, including volumes separated by Cloudinary subpaths. Cloudinary can still be used as the transform filesystem for other volumes.

### File names

Cloudinary identifies a file by its public ID, which the plugin takes from the filename and not from the folder. Two files in different folders of a Cloudinary volume therefore can't have the same name. When an editor uploads a file or renames one to a name that is used in another folder, Craft reports the name as taken and suggests another one. Choosing "Replace it" never replaces or deletes the file in the other folder: the file keeps its own name instead.

## Image Transformations

The plugin supports all of [Craft's native transform options](https://craftcms.com/docs/5.x/system/image-transforms.html), including mode (fit, letterbox, stretch, crop), position, quality, and format.

You can also use any of [Cloudinary's transformation options](https://cloudinary.com/documentation/transformation_reference#overview) in template transforms:

```twig
{% set thumb = {
  width: 100,
  height: 100,
  quality: 75,
  opacity: 33,
  border: '5px_solid_rgb:999',
} %}

<img src="{{ asset.getUrl(thumb) }}">
```

Cloudinary's options can be written in camelCase (`aspectRatio`, `fetchFormat`) or in Cloudinary's own snake_case (`aspect_ratio`, `fetch_format`).

Craft's options keep working next to Cloudinary's. As in Craft, a transform with a width or height crops to that size unless you set a `mode` or a Cloudinary `crop`. `position` sets the gravity, `fill` the background and `interlace` progressive loading. When you set both, the Cloudinary option (`crop`, `gravity`, `background`, `flags`) wins over the Craft option it replaces.

## Webhook Notifications

The plugin supports real-time synchronization with Cloudinary via webhooks. When assets are uploaded, deleted, renamed, or moved in Cloudinary, the changes are automatically reflected in Craft.

### Setup

Go to your [Cloudinary webhook settings](https://console.cloudinary.com/settings/webhooks) and add a notification URL:

```
https://your-site.com/actions/cloudinary/notifications/process?volume={VOLUME_ID}
```

Replace `{VOLUME_ID}` with your asset volume ID.

> **Important:** Do not move or rename the Cloudinary folder configured as the volume's root subpath. Doing so moves the entire volume outside Craft's configured scope. Moving or renaming folders below that root is supported.

Changes made from Craft also trigger webhooks. Craft updates its own records for those, so webhooks echoing an upload, move, rename or folder change made from Craft in the last 5 minutes are skipped. A change made directly in Cloudinary to the same asset or folder within that window is picked up by the next `cloudinary/sync`.

When a move or folder rename made from Craft fails partway, for example at Cloudinary's hourly Admin API limit, Craft keeps its old records. Webhooks for the files that did move are then applied from that moment on, and the next `cloudinary/sync` moves the remaining assets to where their files are. Craft may then show both the old and the new folder: move the remaining files instead of renaming the folder again.

### Supported notification types

- `upload` — creates assets in Craft
- `delete` — removes assets from Craft
- `rename` — updates filenames
- `move` / `move_or_rename_asset_folder` — moves assets between folders
- `resource_display_name_changed` — updates asset titles
- `create_folder` / `delete_folder` — manages folder structure

Craft can only use files whose public ID has no folder path in it. When a file is uploaded to Cloudinary with such a public ID, for example `blog/photo` from an upload preset that adds the folder, a queue job renames it to `photo` first and the Craft asset is created after that. If another file already has the public ID `photo`, the job fails and no Craft asset is created. To resolve this, rename one of the two files in Cloudinary:

- If you rename the file that has the public ID `photo`, retry the job or run `cloudinary/remove-paths-from-public-ids/scan`. Either one removes the path from `blog/photo` and creates its Craft asset.
- If you rename `blog/photo` itself, retrying the job does nothing, because the file no longer has that public ID. Run `cloudinary/sync` to create its Craft asset. If the new public ID still has a path, such as `blog/photo2`, a queue job removes it first, so run the sync after that job.

If the file is still missing from Craft after either, run `cloudinary/sync`.

### Security

Webhook requests are verified using Cloudinary's HMAC-SHA1 signature (via `X-Cld-Signature` and `X-Cld-Timestamp` headers). Signatures older than 2 hours are rejected.

## Console Commands

```bash
# Reconcile all Cloudinary asset volumes using the Search API
php craft cloudinary/sync

# Scan and fix public IDs that contain folder paths
php craft cloudinary/remove-paths-from-public-ids/scan {volumeId}
```

The sync command auto-detects all Cloudinary volumes and reconciles them with the Cloudinary Search API. It compares metadata (size, dimensions) and creates, updates, moves, or deletes assets as needed. A file that was moved to another folder in Cloudinary keeps its Craft asset, with its ID, relations and field values. Ideal for cron jobs or catching up after missed webhooks.

Craft's built-in Asset Indexes utility also works on Cloudinary volumes and uses the Search API as well (one request per 500 assets, instead of two Admin API calls per folder). Note that the Search index can lag a few seconds behind uploads, so assets uploaded moments before an indexing run may be reported as missing. Prefer `cloudinary/sync`, which guards against this with a grace period and deletion-ratio checks.

## Logging

The plugin logs to `storage/logs/cloudinary.log`. The file is rotated when it reaches 10MB, and up to 30 rotated files are kept.

## Maintainer releases

See [RELEASING.md](RELEASING.md) for versioning, changelog entries and the release command.
