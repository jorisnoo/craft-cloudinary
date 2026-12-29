<?php

namespace Noo\CraftCloudinary\helpers;

use craft\models\ImageTransform;
use craft\validators\ColorValidator;
use Noo\CraftCloudinary\Cloudinary;
use ReflectionClass;

class ImageTransforms
{
    public static function mapModeToCrop(string $mode, bool $upscale): string
    {
        return match ($mode) {
            'fit' => $upscale ? 'fit' : 'limit',
            'letterbox' => $upscale ? 'pad' : 'lpad',
            'stretch' => 'scale',
            default => 'fill',
        };
    }

    public static function mapPositionToGravity(string $position): string
    {
        return match ($position) {
            'top-left' => 'north_west',
            'top-center' => 'north',
            'top-right' => 'north_east',
            'center-left' => 'west',
            'center-right' => 'east',
            'bottom-left' => 'south_west',
            'bottom-center' => 'south',
            'bottom-right' => 'south_east',
            default => 'center',
        };
    }

    /**
     * Turns a transform array from a template into the options the
     * Cloudinary SDK understands.
     *
     * Such an array can mix Craft's options with Cloudinary's, and name
     * Cloudinary's in camelCase. The SDK only knows its own snake_case
     * names and drops everything else without a warning, so Craft's
     * options are translated first. An explicit Cloudinary option wins
     * over the Craft option that maps to it.
     */
    public static function toCloudinaryOptions(array $transform): array
    {
        $options = self::snakeCaseKeys($transform);

        $mode = $options['mode'] ?? null;
        $upscale = $options['upscale'] ?? true;
        $position = $options['position'] ?? null;
        $interlace = $options['interlace'] ?? null;
        $fill = $options['fill'] ?? null;
        unset($options['mode'], $options['upscale'], $options['position'], $options['interlace'], $options['fill']);

        // Craft crops to the given size unless told otherwise. Without a
        // crop mode Cloudinary would stretch the image instead.
        if ($mode === null && (isset($options['width']) || isset($options['height']))) {
            $mode = 'crop';
        }

        if ($mode !== null) {
            $options['crop'] ??= self::mapModeToCrop($mode, (bool) $upscale);
        }

        if ($position !== null) {
            $options['gravity'] ??= self::mapPositionToGravity($position);
        }

        if ($interlace !== null && $interlace !== 'none') {
            $options['flags'] ??= 'progressive';
        }

        $background = self::normalizeFill($fill);

        if ($background !== null) {
            $options['background'] ??= $background;
        }

        return $options;
    }

    /**
     * Applies Craft's own rules for a fill color, as it does for transforms
     * with only Craft options: the `#` is optional, and a value that isn't a
     * hex color or `transparent` is ignored. Cloudinary would read a color
     * without `#` as a color name and refuse the whole image.
     */
    private static function normalizeFill(mixed $fill): ?string
    {
        if (empty($fill)) {
            return null;
        }

        $color = ColorValidator::normalizeColor($fill);

        if (!(new ColorValidator())->validate($color)) {
            Cloudinary::log("Ignored invalid transform fill: {$fill}", 'warning');

            return null;
        }

        return $color;
    }

    /**
     * Variables (`$name`) keep their names. A chain of transformations is
     * converted step by step.
     */
    private static function snakeCaseKeys(array $options): array
    {
        $result = [];

        foreach ($options as $name => $value) {
            if (is_string($name) && !str_starts_with($name, '$')) {
                $name = strtolower(preg_replace('/(?<=[a-z0-9])[A-Z]/', '_$0', $name));
            }

            if ($name === 'transformation' && is_array($value)) {
                $value = array_is_list($value)
                    ? array_map(static fn($step) => is_array($step) ? self::snakeCaseKeys($step) : $step, $value)
                    : self::snakeCaseKeys($value);
            }

            $result[$name] = $value;
        }

        return $result;
    }

    public static function isNativeTransform(mixed $transform): bool
    {
        if (is_array($transform)) {
            $nativeProperties = array_map(
                fn(\ReflectionProperty $property) => $property->getName(),
                (new ReflectionClass(ImageTransform::class))->getProperties(\ReflectionProperty::IS_PUBLIC),
            );

            // Exclude format so Cloudinary handles format conversion via URL
            $nativeProperties = array_diff($nativeProperties, ['format']);

            foreach ($transform as $key => $value) {
                if (!in_array($key, $nativeProperties, true)) {
                    return false;
                }
            }
        }

        return true;
    }
}
