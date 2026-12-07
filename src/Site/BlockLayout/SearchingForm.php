<?php declare(strict_types=1);

namespace AdvancedSearch\Site\BlockLayout;

use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Representation\SitePageBlockRepresentation;
use Omeka\Api\Representation\SitePageRepresentation;
use Omeka\Api\Representation\SiteRepresentation;
use Omeka\Entity\SitePageBlock;
use Omeka\Site\BlockLayout\AbstractBlockLayout;
use Omeka\Site\BlockLayout\TemplateableBlockLayoutInterface;
use Omeka\Stdlib\ErrorStore;

class SearchingForm extends AbstractBlockLayout implements TemplateableBlockLayoutInterface
{
    /**
     * The default partial view script.
     */
    const PARTIAL_NAME = 'common/block-layout/searching-form';

    public function getLabel()
    {
        return 'Search form (module Advanced Search)'; // @translate
    }

    public function onHydrate(SitePageBlock $block, ErrorStore $errorStore): void
    {
        $data = ($block->getData() ?? []) + ['query' => '', 'query_filter' => ''];

        if (empty($data['query'])) {
            $data['query'] = [];
        } elseif (!is_array($data['query'])) {
            $query = [];
            parse_str(ltrim($data['query'], "? \t\n\r\0\x0B"), $query);
            $data['query'] = array_filter($query, fn ($v) => $v !== '' && $v !== [] && $v !== null);
        }

        if (empty($data['query_filter'])) {
            $data['query_filter'] = [];
        } elseif (!is_array($data['query_filter'])) {
            $query = [];
            parse_str(ltrim($data['query_filter'], "? \t\n\r\0\x0B"), $query);
            $data['query_filter'] = array_filter($query, fn ($v) => $v !== '' && $v !== [] && $v !== null);
        }

        // Convert properties string to array.
        if (empty($data['properties'])) {
            $data['properties'] = [];
        } elseif (!is_array($data['properties'])) {
            $data['properties'] = array_filter(array_map('trim', explode("\n", str_replace(["\r\n", "\r"], "\n", $data['properties']))));
        }

        // Convert the lists of facets and filters, with optional labels.
        foreach (['facets', 'filters'] as $key) {
            if (empty($data[$key])) {
                $data[$key] = [];
            } elseif (!is_array($data[$key])) {
                $list = [];
                foreach (array_filter(array_map('trim', explode("\n", str_replace(["\r\n", "\r"], "\n", $data[$key])))) as $line) {
                    [$name, $label] = array_map('trim', explode('=', $line, 2)) + [1 => ''];
                    $list[$name] = $label;
                }
                $data[$key] = $list;
            }
        }

        $block->setData($data);
    }

    public function form(
        PhpRenderer $view,
        SiteRepresentation $site,
        ?SitePageRepresentation $searchConfig = null,
        ?SitePageBlockRepresentation $block = null
    ) {
        // Factory is not used to make rendering simpler.
        $services = $site->getServiceLocator();
        $formElementManager = $services->get('FormElementManager');
        $defaultSettings = $services->get('Config')['advancedsearch']['block_settings']['searchingForm'];
        $blockFieldset = \AdvancedSearch\Form\SearchingFormFieldset::class;

        $data = $block ? ($block->data() ?? []) + $defaultSettings : $defaultSettings;

        $query = $data['query'] ?? '';
        $data['query'] = is_array($query) ? http_build_query($query, '', '&', PHP_QUERY_RFC3986) : $query;
        $queryFilter = $data['query_filter'] ?? '';
        $data['query_filter'] = is_array($queryFilter) ? http_build_query($queryFilter, '', '&', PHP_QUERY_RFC3986) : $queryFilter;

        $dataForm = [];
        foreach ($data as $key => $value) {
            $dataForm['o:block[__blockIndex__][o:data][' . $key . ']'] = $value;
        }

        $fieldset = $formElementManager->get($blockFieldset);
        $fieldset->populateValues($dataForm);

        return $view->formCollection($fieldset);
    }

    public function render(PhpRenderer $view, SitePageBlockRepresentation $block, $templateViewScript = self::PARTIAL_NAME)
    {
        /**
         * @var \AdvancedSearch\Api\Representation\SearchConfigRepresentation $searchConfig
         *
         * @see \AdvancedSearch\View\Helper\GetSearchConfig
         */

        $data = $block->data();
        $site = $block->page()->site();

        $searchConfig = $data['search_config'] ?? null;
        $searchConfigId = empty($searchConfig) || $searchConfig === 'default' ? null : (int) $searchConfig;
        $searchConfig = $view->getSearchConfig($searchConfigId);
        if (!$searchConfig) {
            $view->logger()->err(
                'No search config "{value}" specified for this block or not available for site {site_slug}.', // @translate
                ['value' => $searchConfigId, 'site_slug' => $site->slug()]
            );
            return '';
        }

        // The selection of the block has priority over the one of the site. The
        // search config is shared in the page, so it is cloned.
        $selection = array_filter([
            'facets' => $data['facets'] ?? [],
            'filters' => $data['filters'] ?? [],
        ]);
        if ($selection) {
            $searchConfig = (clone $searchConfig)->setSelection($selection);
        }

        $form = $searchConfig->form();
        if (!$form) {
            $view->logger()->warn(
                'The search config "{search_slug}" has no form associated.', // @translate
                ['search_slug' => $searchConfig->slug()]
            );
            return '';
        }

        // Check if it is an item set redirection.
        $itemSetId = (int) $view->params()->fromRoute('item-set-id');
        // This is just a check: if set, mvc listeners add item_set['id'][].
        // @see \AdvancedSearch\Mvc\MvcListeners::redirectItemSetToSearch()
        // May throw a not found exception.
        // TODO Use site item set ?
        $itemSet = $itemSetId
            ? $view->api()->read('item_sets', ['id' => $itemSetId])->getContent()
            : null;

        $displayResults = !empty($data['display_results']);
        $autoscroll = !empty($data['autoscroll']);

        // Determine the form action URL.
        // When displaying results on the same page with autoscroll enabled,
        // include the fragment so the page scrolls to this block after
        // submission.
        // Use just the fragment (not "?#") so the browser properly handles
        // repeated form submissions with the same parameters.
        $formAction = null;
        if (!$displayResults) {
            $formAction = $searchConfig->siteUrl($site->slug());
        } elseif ($autoscroll) {
            $formAction = '#block-' . $block->id();
        }

        // Generally, the form is rebuild later, but not in all cases.
        if ($formAction) {
            $form->setAttribute('action', $formAction);
        }

        if (empty($data['link'])) {
            $link = [];
        } else {
            $link = explode(' ', $data['link'], 2);
            $link = ['url' => trim($link[0]), 'label' => trim($link[1] ?? '')];
        }

        $properties = $data['properties'] ?? [];

        $vars = [
            'block' => $block,
            'site' => $site,
            'searchConfig' => $searchConfig,
            'itemSet' => $itemSet,
            'request' => null,
            'link' => $link,
            // Returns results on the same page.
            'skipFormAction' => $displayResults,
            'formAction' => $formAction,
            'displayResults' => $displayResults,
            'properties' => $properties,
        ];

        $formAdapter = $searchConfig->formAdapter();

        if ($displayResults) {
            $query = $data['query'] ?? [];
            $filterQuery = $data['query_filter'] ?? [];
            $query += $filterQuery;

            $request = $view->params()->fromQuery();
            $request = $formAdapter->cleanRequest($request);
            $isEmptyRequest = $formAdapter->isEmptyRequest($request);
            if ($isEmptyRequest) {
                // Preserve pagination/sort from the original request so that
                // navigating to ?page=2 (or sort changes) on the default query
                // does not silently fall back to page 1.
                $passthrough = array_intersect_key($request, [
                    'page' => null,
                    'per_page' => null,
                    'limit' => null,
                    'offset' => null,
                    'sort_by' => null,
                    'sort_order' => null,
                    'sort' => null,
                    'resource_type' => null,
                ]);
                $request = $passthrough + $query + ['page' => 1];
            } else {
                $request += $filterQuery;
                if (!$formAdapter->validateRequest($request)) {
                    $request = $query;
                }
            }
            $vars['request'] = $request;

            $response = $formAdapter->toResponse($request, $site);
            if ($response->isSuccess()) {
                $vars['query'] = $response->getQuery();
                $vars['response'] = $response;
                /** @var \Omeka\Mvc\Controller\Plugin\Paginator $paginator */
                $paginator = $block->getServiceLocator()->get('ControllerPluginManager')->get('paginator');
                $paginator(
                    $response->getTotalResults(),
                    $response->getCurrentPage(),
                    $response->getPerPage()
                );
                // Store the browse context in the browser so the resource page
                // block "Resource navigation" (ResourceNav) can display a
                // prev/next navigation on the item page.
                $this->storeResourceNavFromBlock(
                    $view,
                    $block,
                    $site,
                    $searchConfig,
                    $vars['query'],
                    $request
                );
            } else {
                $msg = $response->getMessage();
                if ($msg) {
                    $plugins = $block->getServiceLocator()->get('ControllerPluginManager');
                    $messenger = $plugins->get('messenger');
                    $messenger->addError($msg);
                }
            }
        }

        return $view->partial($templateViewScript, $vars);
    }

    /**
     * Store a "search" browse context in the browser so that the resource page
     * block "ResourceNav" can display a prev/next navigation on the item page.
     * This mirrors the logic of the SearchController listener but works for
     * pages that embed the block "searchingForm".
     */
    protected function storeResourceNavFromBlock(
        PhpRenderer $view,
        SitePageBlockRepresentation $block,
        SiteRepresentation $site,
        \AdvancedSearch\Api\Representation\SearchConfigRepresentation $searchConfig,
        \AdvancedSearch\Query $query,
        array $request
    ): void {
        $services = $block->getServiceLocator();
        $siteSettings = $services->get('Omeka\Settings\Site');
        $limit = (int) $siteSettings->get('advancedsearch_resource_nav_limit', 25);
        if ($limit <= 0) {
            return;
        }
        $enabledTypes = $siteSettings->get('advancedsearch_resource_nav_types', ['search', 'collection', 'selection']);
        if (!is_array($enabledTypes) || !in_array('search', $enabledTypes, true)) {
            return;
        }

        try {
            $clonedQuery = clone $query;
            $clonedQuery->setLimitPage(1, $limit);
            $limitedResponse = $searchConfig->searchEngine()
                ->querier()
                ->setQuery($clonedQuery)
                ->query();
        } catch (\Throwable $e) {
            return;
        }

        $results = $limitedResponse->getResults('items') ?: [];
        $ids = [];
        foreach ($results as $result) {
            if (isset($result['id'])) {
                $ids[] = (int) $result['id'];
            }
        }
        if (!$ids) {
            return;
        }
        $total = (int) ($limitedResponse->getResourceTotalResults('items') ?: count($ids));

        $label = '';
        foreach (['q', 'fulltext_search'] as $k) {
            if (!empty($request[$k]) && is_scalar($request[$k])) {
                $label = trim((string) $request[$k]);
                break;
            }
        }

        $httpRequest = $services->get('Request');
        $url = method_exists($httpRequest, 'getRequestUri')
            ? (string) $httpRequest->getRequestUri()
            : '';

        $payload = [
            'site_id' => $site->id(),
            'type' => 'search',
            'subtype' => '',
            'label' => $label,
            'url' => $url,
            'ids' => $ids,
            'total' => $total,
            'limit' => $limit,
        ];

        $view->storeResourceNav($payload);
    }
}
