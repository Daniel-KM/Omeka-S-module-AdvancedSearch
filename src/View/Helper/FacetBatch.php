<?php declare(strict_types=1);

namespace AdvancedSearch\View\Helper;

use AdvancedSearch\Api\Representation\SearchConfigRepresentation;
use AdvancedSearch\FormAdapter\MainFormAdapter;
use Laminas\View\Helper\AbstractHelper;
use Omeka\Api\Representation\SiteRepresentation;

/**
 * Prepare a facet whose values are loaded by batch.
 *
 * The first batch is kept, with the checked values even when they are not in
 * it, and the next batches are loaded by the script, step by step or by page.
 *
 * The scalar options "batch_options" of the facet, computed by the theme on all
 * values, are passed to the template of the next batches.
 */
class FacetBatch extends AbstractHelper
{
    /**
     * @return array|null The first values of the facet, the attributes of its
     * container and the controls to load the next ones, or null when the facet
     * is not loaded by batch.
     */
    public function __invoke(
        SearchConfigRepresentation $searchConfig,
        string $name,
        array $facetValues,
        array $facetParams,
        array $activeFacets,
        ?SiteRepresentation $site = null
    ): ?array {
        if (!MainFormAdapter::isFacetLoadedByBatch($facetParams)) {
            return null;
        }

        $view = $this->getView();

        $batchSize = MainFormAdapter::facetBatchSize($facetParams);
        $hasMore = count($facetValues) > $batchSize;
        $facetValues = array_slice($facetValues, 0, $batchSize);
        $offset = count($facetValues);

        $loadedValues = array_map('strval', array_column($facetValues, 'value'));
        foreach (array_reverse(array_values((array) ($activeFacets[$name] ?? []))) as $activeValue) {
            if (is_scalar($activeValue) && !in_array((string) $activeValue, $loadedValues, true)) {
                array_unshift($facetValues, ['value' => $activeValue, 'count' => null]);
            }
        }

        $query = $view->params()->fromQuery() ?: [];
        unset($query['page']);
        $site ??= $view->currentSite();
        $batchOptions = array_filter((array) ($facetParams['batch_options'] ?? []), 'is_scalar');
        $url = ($site ? $searchConfig->siteUrl($site->slug()) : $searchConfig->adminSearchUrl())
            . '/facet?' . http_build_query(['facet_name' => $name] + ($batchOptions ? ['facet_options' => $batchOptions] : []) + $query);

        $isPaginated = !empty($facetParams['paginate']);
        $escapeAttr = $view->plugin('escapeHtmlAttr');
        $attributes = sprintf(
            ' data-lazy-url="%1$s" data-offset="%2$d" data-has-more="%3$d" data-step="%4$d" data-paginate="%5$d"',
            $escapeAttr($url),
            $offset,
            $hasMore ? 1 : 0,
            MainFormAdapter::facetBatchStep($facetParams),
            $isPaginated ? 1 : 0
        );

        return [
            'facetValues' => $facetValues,
            'attributes' => $attributes,
            'controls' => $view->partial('search/facet-batch-controls', ['isPaginated' => $isPaginated]),
        ];
    }
}
