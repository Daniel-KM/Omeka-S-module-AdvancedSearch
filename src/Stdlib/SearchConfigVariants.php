<?php declare(strict_types=1);

namespace AdvancedSearch\Stdlib;

use AdvancedSearch\Entity\SearchConfig;
use Doctrine\ORM\EntityManager;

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
     * Update the settings of the variants of a search config with its changes.
     *
     * The entity manager should be flushed after.
     */
    public static function propagateToVariants(EntityManager $entityManager, SearchConfig $searchConfig, array $oldSettings, array $newSettings): void
    {
        if (!$searchConfig->getId() || $oldSettings === $newSettings) {
            return;
        }
        $variants = $entityManager->getRepository(SearchConfig::class)->findBy(['parent' => $searchConfig->getId()]);
        foreach ($variants as $variant) {
            $variant->setSettings(self::propagate($oldSettings, $newSettings, $variant->getSettings() ?: []));
        }
    }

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
                // The order of a selection is an option of the variant too.
                if (in_array($path, self::SELECTION_LISTS, true)
                    && array_values(array_intersect(array_keys($parentValue), array_keys($variantValue)))
                        !== array_values(array_intersect(array_keys($variantValue), array_keys($parentValue)))
                ) {
                    $paths[] = $path;
                }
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
        // The order of a selection follows the parent, unless the variant
        // reordered its items.
        if (in_array($path, self::SELECTION_LISTS, true)
            && self::commonOrder($variant, $old) === self::commonOrder($old, $variant)
        ) {
            $result = self::reorder($result, array_keys($new));
        }
        return $result;
    }

    /**
     * Add an item of a selection of the parent to a variant.
     *
     * The item is inserted after the previous item of the parent in the
     * variant, else first.
     */
    public static function addItem(array $parent, array $variant, string $listPath, string $name): array
    {
        [$main, $sub] = explode('/', $listPath);
        $parentItems = $parent[$main][$sub] ?? [];
        if (!in_array($listPath, self::SELECTION_LISTS, true) || !array_key_exists($name, $parentItems)) {
            return $variant;
        }
        $variantItems = $variant[$main][$sub] ?? [];
        unset($variantItems[$name]);
        $after = null;
        foreach (array_keys($parentItems) as $key) {
            if ((string) $key === $name) {
                break;
            }
            if (array_key_exists($key, $variantItems)) {
                $after = $key;
            }
        }
        $position = $after === null ? 0 : array_search($after, array_keys($variantItems), true) + 1;
        $variant[$main][$sub] = array_slice($variantItems, 0, $position, true)
            + [$name => $parentItems[$name]]
            + array_slice($variantItems, $position, null, true);
        return $variant;
    }

    /**
     * Get the keys of an array that are in another one, in the first order.
     */
    protected static function commonOrder(array $array, array $other): array
    {
        return array_values(array_filter(array_keys($array), fn ($key) => array_key_exists($key, $other)));
    }

    /**
     * Order an array like a list of keys; the other keys follow their previous
     * key.
     */
    protected static function reorder(array $array, array $order): array
    {
        $order = array_values(array_filter($order, fn ($key) => array_key_exists($key, $array)));
        $result = [];
        $previous = null;
        $followers = [];
        foreach (array_keys($array) as $key) {
            if (in_array($key, $order, true)) {
                $previous = $key;
            } else {
                $followers[$previous ?? ''][] = $key;
            }
        }
        foreach ($followers[''] ?? [] as $key) {
            $result[$key] = $array[$key];
        }
        foreach ($order as $key) {
            $result[$key] = $array[$key];
            foreach ($followers[$key] ?? [] as $follower) {
                $result[$follower] = $array[$follower];
            }
        }
        return $result;
    }
}
