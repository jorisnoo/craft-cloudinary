<?php

use Noo\CraftCloudinary\helpers\ImageTransforms;

describe('mapModeToCrop', function() {
    it('maps fit with upscale to fit', function() {
        expect(ImageTransforms::mapModeToCrop('fit', true))->toBe('fit');
    });

    it('maps fit without upscale to limit', function() {
        expect(ImageTransforms::mapModeToCrop('fit', false))->toBe('limit');
    });

    it('maps letterbox with upscale to pad', function() {
        expect(ImageTransforms::mapModeToCrop('letterbox', true))->toBe('pad');
    });

    it('maps letterbox without upscale to lpad', function() {
        expect(ImageTransforms::mapModeToCrop('letterbox', false))->toBe('lpad');
    });

    it('maps stretch to scale regardless of upscale', function() {
        expect(ImageTransforms::mapModeToCrop('stretch', true))->toBe('scale');
        expect(ImageTransforms::mapModeToCrop('stretch', false))->toBe('scale');
    });

    it('maps crop to fill', function() {
        expect(ImageTransforms::mapModeToCrop('crop', true))->toBe('fill');
    });

    it('maps unknown modes to fill', function() {
        expect(ImageTransforms::mapModeToCrop('unknown', true))->toBe('fill');
    });
});

describe('isNativeTransform', function() {
    it('returns true for arrays with only native properties', function() {
        expect(ImageTransforms::isNativeTransform([
            'width' => 100,
            'height' => 200,
            'mode' => 'fit',
        ]))->toBeTrue();
    });

    it('returns false for arrays with custom Cloudinary properties', function() {
        expect(ImageTransforms::isNativeTransform([
            'width' => 100,
            'opacity' => 50,
        ]))->toBeFalse();
    });

    it('returns true for an empty array', function() {
        expect(ImageTransforms::isNativeTransform([]))->toBeTrue();
    });

    it('returns true for non-array values', function() {
        expect(ImageTransforms::isNativeTransform('thumb'))->toBeTrue();
        expect(ImageTransforms::isNativeTransform(null))->toBeTrue();
    });

    it('treats format as non-native to allow URL format override', function() {
        expect(ImageTransforms::isNativeTransform([
            'width' => 100,
            'format' => 'webp',
        ]))->toBeFalse();
    });

    it('recognizes all native properties', function() {
        $allNative = [
            'width' => 100,
            'height' => 200,
            'mode' => 'fit',
            'position' => 'center-center',
            'interlace' => 'line',
            'quality' => 80,
            'fill' => '#000000',
            'upscale' => true,
        ];

        expect(ImageTransforms::isNativeTransform($allNative))->toBeTrue();
    });
});

describe('toCloudinaryOptions', function() {
    it('applies Craft\'s default crop mode when a size is given', function() {
        expect(ImageTransforms::toCloudinaryOptions(['width' => 300, 'height' => 300, 'format' => 'webp']))
            ->toBe(['width' => 300, 'height' => 300, 'format' => 'webp', 'crop' => 'fill']);
    });

    it('adds no crop mode without a size', function() {
        expect(ImageTransforms::toCloudinaryOptions(['format' => 'webp', 'opacity' => 50]))
            ->toBe(['format' => 'webp', 'opacity' => 50]);
    });

    it('translates Craft\'s options next to Cloudinary\'s', function() {
        expect(ImageTransforms::toCloudinaryOptions([
            'width' => 300,
            'height' => 200,
            'mode' => 'letterbox',
            'upscale' => false,
            'position' => 'top-center',
            'fill' => '#ff0000',
            'interlace' => 'line',
            'quality' => 75,
            'opacity' => 33,
        ]))->toBe([
            'width' => 300,
            'height' => 200,
            'quality' => 75,
            'opacity' => 33,
            'crop' => 'lpad',
            'gravity' => 'north',
            'flags' => 'progressive',
            'background' => '#ff0000',
        ]);
    });

    it('lets explicit Cloudinary options win over the Craft options they replace', function() {
        expect(ImageTransforms::toCloudinaryOptions([
            'width' => 100,
            'mode' => 'fit',
            'crop' => 'thumb',
            'position' => 'top-left',
            'gravity' => 'face',
            'fill' => '#ff0000',
            'background' => 'auto',
            'interlace' => 'line',
            'flags' => 'lossy',
        ]))->toBe(['width' => 100, 'crop' => 'thumb', 'gravity' => 'face', 'background' => 'auto', 'flags' => 'lossy']);
    });

    it('reads a fill color the way Craft does', function(string $fill, array $expected) {
        expect(ImageTransforms::toCloudinaryOptions(['fill' => $fill, 'format' => 'webp']))
            ->toBe(['format' => 'webp'] + $expected);
    })->with([
        'with #' => ['#ff0000', ['background' => '#ff0000']],
        'without #' => ['ff0000', ['background' => '#ff0000']],
        'short, without #' => ['F00', ['background' => '#ff0000']],
        'transparent' => ['transparent', ['background' => 'transparent']],
        'not a color' => ['nonsense', []],
        'empty' => ['', []],
    ]);

    it('leaves an explicit Cloudinary background as it is', function() {
        expect(ImageTransforms::toCloudinaryOptions(['fill' => 'ff0000', 'background' => 'blurred:400:15']))
            ->toBe(['background' => 'blurred:400:15']);
    });

    it('does not interlace when Craft is told not to', function() {
        expect(ImageTransforms::toCloudinaryOptions(['interlace' => 'none']))->toBe([]);
    });

    it('accepts Cloudinary options in camelCase and in snake_case', function() {
        expect(ImageTransforms::toCloudinaryOptions([
            'crop' => 'fill',
            'aspectRatio' => '16:9',
            'fetchFormat' => 'auto',
            'default_image' => 'placeholder',
            '$myVariable' => 10,
            'transformation' => [['startOffset' => 2], 'named'],
        ]))->toBe([
            'crop' => 'fill',
            'aspect_ratio' => '16:9',
            'fetch_format' => 'auto',
            'default_image' => 'placeholder',
            '$myVariable' => 10,
            'transformation' => [['start_offset' => 2], 'named'],
        ]);
    });

    it('leaves the options the image transformer builds unchanged', function() {
        $options = [
            'width' => 100,
            'height' => null,
            'crop' => 'fit',
            'gravity' => 'center',
            'flags' => null,
            'quality' => null,
            'background' => null,
            'fetch_format' => 'auto',
        ];

        expect(ImageTransforms::toCloudinaryOptions($options))->toBe($options);
    });
});
