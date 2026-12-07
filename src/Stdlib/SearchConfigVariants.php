<?php declare(strict_types=1);

namespace AdvancedSearch\Stdlib;

/**
 * Report the changes of a search config to its variants.
 *
 * A variant stores all its settings. An option of the variant that is still
 * equal to the previous value of the parent was not customized, so it follows
 * the new value of the parent. The customized options are kept.
 *
 * The facets, the filters and the sorts of a variant are a selection: a new
 * item of the parent is not added to a customized list.
 */
class SearchConfigVariants
{
    /**
     * Lists of items selected by a variant.
     */
    const SELECTION_LISTS = [
        'facet/facets',
        'form/filters',
        'results/sort_list',
    ];

    /**
     * Update the settings of a variant with the changes of its parent.
     */
    public static function propagate(array $oldParent, array $newParent, array $variant): array
    {
        return self::propagateValue($oldParent, $newParent, $variant, '');
    }

    /**
     * Compare two settings and list the paths of the options that differ.
     *
     * @return string[] Paths like "facet/facets/categorie/label".
     */
    public static function differences(array $parent, array $variant, string $prefix = ''): array
    {
        $paths = [];
        foreach (array_keys($parent + $variant) as $key) {
            $path = $prefix === '' ? (string) $key : $prefix . '/' . $key;
            $parentValue = $parent[$key] ?? null;
            $variantValue = $variant[$key] ?? null;
            if ($parentValue === $variantValue) {
                continue;
            }
            if (is_array($parentValue) && is_array($variantValue)
                && !array_is_list($parentValue) && !array_is_list($variantValue)
            ) {
                $paths = array_merge($paths, self::differences($parentValue, $variantValue, $path));
            } else {
                $paths[] = $path;
            }
        }
        return $paths;
    }

    /**
     * @param mixed $old
     * @param mixed $new
     * @param mixed $variant
     * @return mixed
     */
    protected static function propagateValue($old, $new, $variant, string $path)
    {
        // Not customized: follow the parent.
        if ($variant === $old) {
            return $new;
        }
        // Customized value or list: kept.
        if (!is_array($old) || !is_array($new) || !is_array($variant)
            || array_is_list($old) || array_is_list($new) || array_is_list($variant)
        ) {
            return $variant;
        }
        $result = $variant;
        foreach (array_keys($old + $new) as $key) {
            $inOld = array_key_exists($key, $old);
            $inNew = array_key_exists($key, $new);
            $inVariant = array_key_exists($key, $variant);
            if (!$inVariant) {
                // A new option of the parent is added; an option removed by the
                // variant is kept removed.
                if (!$inOld && $inNew && !in_array($path, self::SELECTION_LISTS, true)) {
                    $result[$key] = $new[$key];
                }
                continue;
            }
            if (!$inNew) {
                // An option removed from the parent is removed when it was not
                // customized.
                if ($inOld && $variant[$key] === $old[$key]) {
                    unset($result[$key]);
                }
                continue;
            }
            $result[$key] = self::propagateValue($old[$key] ?? null, $new[$key], $variant[$key], $path === '' ? (string) $key : $path . '/' . $key);
        }
        return $result;
    }
}
