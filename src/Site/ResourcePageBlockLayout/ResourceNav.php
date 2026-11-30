<?php declare(strict_types=1);

namespace AdvancedSearch\Site\ResourcePageBlockLayout;

use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Representation\AbstractResourceEntityRepresentation;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Site\ResourcePageBlockLayout\ResourcePageBlockLayoutInterface;

/**
 * Display a prev/next navigation on the item page within the context of the
 * last browse: search results, item set or user selection.
 *
 * Context is read first from URL query parameters (for shared/pasted links),
 * then from the session (populated by listeners during browse). The block
 * loops over the bounded list of ids stored for the context.
 */
class ResourceNav implements ResourcePageBlockLayoutInterface
{
    public function getLabel(): string
    {
        return 'Resource navigation'; // @translate
    }

    public function getCompatibleResourceNames(): array
    {
        return [
            'items',
        ];
    }

    public function render(PhpRenderer $view, AbstractResourceEntityRepresentation $resource): string
    {
        if (!$resource instanceof ItemRepresentation) {
            return '';
        }

        $site = $view->currentSite();
        if (!$site) {
            return '';
        }

        $plugins = $view->getHelperPluginManager();
        $siteSetting = $plugins->get('siteSetting');

        $limit = (int) $siteSetting('advancedsearch_resource_nav_limit', 25);
        if ($limit <= 0) {
            return '';
        }

        $enabledTypes = $siteSetting('advancedsearch_resource_nav_types', ['search', 'collection', 'selection', 'series', 'featured']);
        if (!is_array($enabledTypes) || !$enabledTypes) {
            return '';
        }

        // A context set in the url (shared link to a collection or a
        // selection) is rendered directly, and the param is propagated to the
        // prev/next links.
        $propagateQuery = [];
        $data = $this->contextFromQuery($view, $site, $limit, $enabledTypes, $propagateQuery);
        if ($data) {
            return $this->renderContext($view, $resource, $data, $propagateQuery);
        }

        // Else the context of the last browse is kept by the browser, so no
        // session is created: the block is replaced via the endpoint when the
        // current item is part of it. Meanwhile and without matching context,
        // an item set of the item may be used as fallback, according to a site
        // setting that is either empty (disabled), the string "first" (first
        // item set) or a property term used to sort the item sets.
        $html = '';
        $fallbackMode = $siteSetting('advancedsearch_resource_nav_fallback_item_set', '');
        $fallbackMode = is_scalar($fallbackMode) ? (string) $fallbackMode : '';
        if ($fallbackMode !== '' && in_array('collection', $enabledTypes, true)) {
            $data = $this->contextFromFallbackItemSet($view, $site, $limit, $resource, $fallbackMode);
            $html = $data ? $this->renderContext($view, $resource, $data) : '';
        }

        // The prefix of the site is forced, because the url helper of the
        // module CleanUrl removes it for the main site, and the route requires
        // it.
        $endpoint = $view->basePath('s/' . rawurlencode($site->slug()) . '/resource-nav/' . $resource->id());
        $view->headScript()->appendFile($view->assetUrl('js/browse-context.js', 'AdvancedSearch', true));
        $escapeAttr = $plugins->get('escapeHtmlAttr');
        return sprintf(
            '<div class="resource-nav-browse-context" data-browse-context-endpoint="%1$s" data-browse-context-require="ids" data-site="%2$s" data-resource-name="items" data-resource-id="%3$s">%4$s</div>',
            $escapeAttr($endpoint),
            $escapeAttr($site->slug()),
            $resource->id(),
            $html
        );
    }

    /**
     * Render the navigation of an item within a context (list of item ids).
     */
    public function renderContext(PhpRenderer $view, ItemRepresentation $resource, array $data, array $propagateQuery = []): string
    {
        if (empty($data['ids'])) {
            return '';
        }

        $plugins = $view->getHelperPluginManager();
        $siteSetting = $plugins->get('siteSetting');

        $ids = array_map('intval', $data['ids']);
        $itemId = $resource->id();
        $index = array_search($itemId, $ids, true);
        if ($index === false) {
            return '';
        }

        $total = count($ids);

        $api = $plugins->get('api');
        $prev = null;
        $next = null;
        if ($total > 1) {
            $prevIdx = ($index - 1 + $total) % $total;
            $nextIdx = ($index + 1) % $total;
            try {
                $prev = $api->read('items', $ids[$prevIdx])->getContent();
            } catch (\Throwable $e) {
            }
            try {
                $next = $api->read('items', $ids[$nextIdx])->getContent();
            } catch (\Throwable $e) {
            }
        }

        // Skip if another resource navigation block already rendered.
        $placeholder = $view->placeholder('resourcePageNavRendered');
        if ((string) $placeholder === '1') {
            return '';
        }
        $placeholder->set('1');

        // Propagate share-link query params to prev/next URLs so that the
        // context is preserved when navigating from item to item.
        $prevUrl = $prev ? $this->buildItemUrl($prev, $propagateQuery) : '';
        $nextUrl = $next ? $this->buildItemUrl($next, $propagateQuery) : '';

        $display = $siteSetting('advancedsearch_resource_nav_display', ['type_label', 'context_label', 'position']);
        if (!is_array($display)) {
            $display = ['type_label', 'context_label', 'position'];
        }

        return $view->partial('common/resource-page-block-layout/resource-nav', [
            'resource' => $resource,
            'type' => (string) ($data['type'] ?? ''),
            'subtype' => (string) ($data['subtype'] ?? ''),
            'label' => (string) ($data['label'] ?? ''),
            'contextUrl' => (string) ($data['url'] ?? ''),
            'position' => $index + 1,
            'total' => $total,
            'totalResults' => (int) ($data['total'] ?? $total),
            'limit' => (int) ($data['limit'] ?? $total),
            'prev' => $prev,
            'next' => $next,
            'prevUrl' => $prevUrl,
            'nextUrl' => $nextUrl,
            'showLabel' => !empty($data['show_label']),
            'itemSetId' => isset($data['item_set_id']) ? (int) $data['item_set_id'] : null,
            'selectionId' => isset($data['selection_id']) ? (int) $data['selection_id'] : null,
            'itemSet' => $data['item_set'] ?? null,
            'selection' => $data['selection'] ?? null,
            'display' => $display,
        ]);
    }

    protected function buildItemUrl(\Omeka\Api\Representation\ItemRepresentation $item, array $queryParams): string
    {
        $url = $item->siteUrl();
        if (!$queryParams) {
            return $url;
        }
        return $url . (strpos($url, '?') === false ? '?' : '&') . http_build_query($queryParams);
    }

    /**
     * Build a "collection" context by picking one of the item's item sets,
     * according to the fallback mode:
     * - "first": first item set returned by the item
     * - a property term (ex: "dcterms:title"): sort item sets by the value of
     *   this property (ascending, case-insensitive) and pick the first with
     *   a non-empty value; return null if none has a value.
     */
    protected function contextFromFallbackItemSet(
        PhpRenderer $view,
        \Omeka\Api\Representation\SiteRepresentation $site,
        int $limit,
        ItemRepresentation $item,
        string $mode
    ): ?array {
        $itemSets = $item->itemSets();
        if (!$itemSets) {
            return null;
        }

        /** @var \Omeka\Api\Representation\ItemSetRepresentation|null $itemSet */
        $itemSet = null;
        if ($mode === 'first') {
            $itemSet = reset($itemSets) ?: null;
        } else {
            // Sort item sets by the value of the given property; skip those
            // without a value for that property.
            $candidates = [];
            foreach ($itemSets as $is) {
                $val = $is->value($mode);
                if ($val === null) {
                    continue;
                }
                $raw = trim((string) $val);
                if ($raw === '') {
                    continue;
                }
                $candidates[] = [$raw, $is];
            }
            if (!$candidates) {
                return null;
            }
            usort($candidates, function ($a, $b) {
                return strcasecmp($a[0], $b[0]);
            });
            $itemSet = $candidates[0][1];
        }

        if (!$itemSet) {
            return null;
        }

        $api = $view->getHelperPluginManager()->get('api');
        $apiResponse = $api->search('items', [
            'item_set_id' => $itemSet->id(),
            'site_id' => $site->id(),
            'limit' => $limit,
            'offset' => 0,
            'return_scalar' => 'id',
        ]);
        $ids = array_values(array_map('intval', $apiResponse->getContent() ?: []));
        if (!$ids) {
            return null;
        }

        return [
            'site_id' => $site->id(),
            'type' => 'collection',
            'subtype' => '',
            'label' => $itemSet->displayTitle(),
            'url' => $itemSet->siteUrl(),
            'ids' => $ids,
            'total' => (int) $apiResponse->getTotalResults(),
            'limit' => $limit,
            'item_set_id' => (int) $itemSet->id(),
            'item_set' => $itemSet,
        ];
    }

    /**
     * Rebuild navigation context from URL query parameters.
     *
     * Supported params:
     * - ?resource_nav_item_set=ID
     * - ?resource_nav_selection=ID
     * - ?resource_nav_block_id=BLOCK_ID
     *   Rebuilds context from a page block's query (typically a browse preview
     *   block, e.g. the "À la une" slider on the home page). The block id
     *   carries the page reference implicitly via $block->page().
     */
    protected function contextFromQuery(
        PhpRenderer $view,
        \Omeka\Api\Representation\SiteRepresentation $site,
        int $limit,
        array $enabledTypes,
        array &$propagateQuery
    ): ?array {
        $params = $view->params();
        $itemSetId = (int) $params->fromQuery('resource_nav_item_set');
        $selectionId = (int) $params->fromQuery('resource_nav_selection');
        $pageBlockId = (int) $params->fromQuery('resource_nav_block_id');
        $from = (string) $params->fromQuery('from');

        if (!$itemSetId && !$selectionId && !$pageBlockId) {
            return null;
        }

        if ($pageBlockId) {
            return $this->contextFromPageBlock($view, $site, $limit, $enabledTypes, $pageBlockId, $from, $propagateQuery);
        }

        $api = $view->getHelperPluginManager()->get('api');

        if ($itemSetId && in_array('collection', $enabledTypes, true)) {
            $propagateQuery['resource_nav_item_set'] = $itemSetId;
            try {
                /** @var \Omeka\Api\Representation\ItemSetRepresentation $itemSet */
                $itemSet = $api->read('item_sets', $itemSetId)->getContent();
            } catch (\Throwable $e) {
                return null;
            }
            $apiResponse = $api->search('items', [
                'item_set_id' => $itemSetId,
                'site_id' => $site->id(),
                'limit' => $limit,
                'offset' => 0,
                'return_scalar' => 'id',
            ]);
            $rawContent = $apiResponse->getContent() ?: [];
            $ids = array_values(array_map('intval', $rawContent));
            if (!$ids) {
                return null;
            }
            return [
                'site_id' => $site->id(),
                'type' => 'collection',
                'subtype' => '',
                'label' => $itemSet->displayTitle(),
                'url' => $itemSet->siteUrl(),
                'ids' => $ids,
                'total' => (int) $apiResponse->getTotalResults(),
                'limit' => $limit,
                'item_set_id' => $itemSetId,
                'item_set' => $itemSet,
            ];
        }

        if ($selectionId && in_array('selection', $enabledTypes, true)) {
            $propagateQuery['resource_nav_selection'] = $selectionId;
            try {
                $selection = $api->read('selections', $selectionId)->getContent();
            } catch (\Throwable $e) {
                return null;
            }
            $srResponse = $api->search('selection_resources', [
                'selection_id' => $selectionId,
                'limit' => $limit,
                'offset' => 0,
                'sort_by' => 'id',
                'sort_order' => 'asc',
            ]);
            $selectionResources = $srResponse->getContent() ?: [];
            $ids = [];
            foreach ($selectionResources as $sr) {
                $resource = $sr->resource();
                if ($resource && $resource->resourceName() === 'items') {
                    $ids[] = (int) $resource->id();
                }
            }
            if (!$ids) {
                return null;
            }
            return [
                'site_id' => $site->id(),
                'type' => 'selection',
                'subtype' => '',
                'label' => method_exists($selection, 'displayTitle') ? (string) $selection->displayTitle() : '',
                'url' => method_exists($selection, 'siteUrl') ? (string) $selection->siteUrl() : '',
                'ids' => $ids,
                'total' => (int) $srResponse->getTotalResults(),
                'limit' => $limit,
                'selection' => $selection,
            ];
        }

        return null;
    }

    /**
     * Rebuild navigation context from a page block (typically a browse preview
     * block such as the "À la une" slider on the home page). Replays the
     * block's stored query against the API to reproduce the same item list.
     */
    protected function contextFromPageBlock(
        PhpRenderer $view,
        \Omeka\Api\Representation\SiteRepresentation $site,
        int $limit,
        array $enabledTypes,
        int $pageBlockId,
        string $from,
        array &$propagateQuery
    ): ?array {
        $type = ($from === 'featured' && in_array('featured', $enabledTypes, true))
            ? 'featured'
            : 'series';
        if (!in_array($type, $enabledTypes, true)) {
            return null;
        }

        $plugins = $view->getHelperPluginManager();
        $api = $plugins->get('api');
        $services = $plugins->getServiceLocator();
        try {
            $entityManager = $services->get('Omeka\EntityManager');
            $blockEntity = $entityManager->find(\Omeka\Entity\SitePageBlock::class, $pageBlockId);
            if (!$blockEntity) {
                return null;
            }
            $pageId = (int) $blockEntity->getPage()->getId();
            /** @var \Omeka\Api\Representation\SitePageRepresentation $page */
            $page = $api->read('site_pages', $pageId)->getContent();
        } catch (\Throwable $e) {
            return null;
        }
        if ((int) $page->site()->id() !== (int) $site->id()) {
            return null;
        }
        $block = null;
        foreach ($page->blocks() as $b) {
            if ((int) $b->id() === $pageBlockId) {
                $block = $b;
                break;
            }
        }
        if (!$block) {
            return null;
        }

        $resourceType = $block->dataValue('resource_type', 'items');
        if ($resourceType !== 'items') {
            return null;
        }
        $rawQuery = (string) $block->dataValue('query', '');
        $query = [];
        parse_str($rawQuery, $query);
        $blockLimit = (int) $block->dataValue('limit', $limit);
        if ($blockLimit <= 0 || $blockLimit > $limit) {
            $blockLimit = $limit;
        }
        $query['site_id'] = $site->id();
        $query['limit'] = $blockLimit;
        $query['offset'] = 0;
        $query['return_scalar'] = 'id';
        if (!isset($query['sort_by'])) {
            $query['sort_by'] = 'created';
        }
        if (!isset($query['sort_order'])) {
            $query['sort_order'] = 'desc';
        }

        try {
            $apiResponse = $api->search('items', $query);
        } catch (\Throwable $e) {
            return null;
        }
        $ids = array_values(array_map('intval', $apiResponse->getContent() ?: []));
        if (!$ids) {
            return null;
        }

        $propagateQuery['resource_nav_block_id'] = $pageBlockId;
        if ($from !== '') {
            $propagateQuery['from'] = $from;
        }

        $label = (string) $block->dataValue('heading', '');
        if ($label === '') {
            $label = $type === 'featured'
                ? (string) $view->translate('Featured') // @translate
                : (string) $page->title();
        }

        return [
            'site_id' => $site->id(),
            'type' => $type,
            'subtype' => '',
            'label' => $label,
            'url' => $page->siteUrl(),
            'ids' => $ids,
            'total' => (int) $apiResponse->getTotalResults(),
            'limit' => $blockLimit,
        ];
    }
}
