<?php declare(strict_types=1);

/*
 * Copyright BibLibre, 2016-2017
 * Copyright Daniel Berthereau, 2017-2026
 *
 * This software is governed by the CeCILL license under French law and abiding
 * by the rules of distribution of free software.  You can use, modify and/ or
 * redistribute the software under the terms of the CeCILL license as circulated
 * by CEA, CNRS and INRIA at the following URL "http://www.cecill.info".
 *
 * As a counterpart to the access to the source code and rights to copy, modify
 * and redistribute granted by the license, users are provided only with a
 * limited warranty and the software's author, the holder of the economic
 * rights, and the successive licensors have only limited liability.
 *
 * In this respect, the user's attention is drawn to the risks associated with
 * loading, using, modifying and/or developing or reproducing the software by
 * the user in light of its specific status of free software, that may mean that
 * it is complicated to manipulate, and that also therefore means that it is
 * reserved for developers and experienced professionals having in-depth
 * computer knowledge. Users are therefore encouraged to load and test the
 * software's suitability as regards their requirements in conditions enabling
 * the security of their systems and/or data to be ensured and, more generally,
 * to use and operate it in the same conditions as regards security.
 *
 * The fact that you are presently reading this means that you have had
 * knowledge of the CeCILL license and that you accept its terms.
 */

namespace AdvancedSearch\Controller;

use AdvancedSearch\Api\Representation\SearchConfigRepresentation;
use AdvancedSearch\Query;
use AdvancedSearch\Response;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\JsonModel;
use Laminas\View\Model\ViewModel;

class SearchController extends AbstractActionController
{
    /**
     * @throws \Omeka\Api\Exception\NotFoundException for item set.
     */
    public function searchAction()
    {
        /**
         * The config is required, else there is no form.
         * @todo Make the config and  the form independant (or noop form).
         *
         * @var \AdvancedSearch\Api\Representation\SearchConfigRepresentation $searchConfig
         * @see \AdvancedSearch\View\Helper\GetSearchConfig
         */

        $params = $this->params();
        $isSiteRequest = $this->status()->isSiteRequest();
        $site = $isSiteRequest ? $this->currentSite() : null;
        $searchConfigId = (int) $params->fromRoute('id');
        $searchConfig = $this->viewHelpers()->get('getSearchConfig')($searchConfigId);
        if ($searchConfig === null) {
            if ($isSiteRequest) {
                $this->logger()->err(
                    'The search engine {search_slug} is not available in site {site_slug}. Check site settings or search config.', // @translate
                    ['search_slug' => $params->fromRoute('search-slug'), 'site_slug' => $site->slug()]
                );
            } else {
                $this->logger()->err(
                    'The search engine {search_slug} is not available for admin. Check main settings or search config.', // @translate
                    ['search_slug' => $params->fromRoute('search-slug')]
                );
            }
            return $this->notFoundAction();
        }

        if ($isSiteRequest) {
            // Check if it is an item set redirection.
            $itemSetId = (int) $params->fromRoute('item-set-id');
            // This is just a check: if set, mvc listeners add item_set['id'][].
            // @see \AdvancedSearch\Mvc\MvcListeners::redirectItemSetToSearch()
            // May throw a not found exception.
            // TODO Use site item set ?
            $itemSet = $itemSetId
                ? $this->api()->read('item_sets', ['id' => $itemSetId])->getContent()
                : null;
        } else {
            $itemSet = null;
            $itemSetId = null;
        }

        // TODO Factorize with rss output below.
        /** @see \AdvancedSearch\FormAdapter\AbstractFormAdapter::renderForm() */
        $view = new ViewModel([
            'site' => $site,
            // The form is set via searchConfig.
            'searchConfig' => $searchConfig,
            'itemSet' => $itemSet,
            // Set a default empty query and response to simplify view.
            // They will be filled in formAdapter.
            'query' => new Query,
            'response' => new Response,
        ]);

        $template = $isSiteRequest ? $searchConfig->subSetting('results', 'template') : null;
        if ($template) {
            $view->setTemplate($template);
        }

        $request = $params->fromQuery();

        // Persist per_page choice across the session.
        $session = new \Laminas\Session\Container('AdvancedSearch');
        if (!empty($request['per_page']) && is_numeric($request['per_page'])) {
            $session->perPage = (int) $request['per_page'];
        } elseif (!isset($request['per_page']) && !empty($session->perPage)) {
            $request['per_page'] = $session->perPage;
        }

        // On an item set page, only one item set can be used and the page
        // should limit results to it.
        // With the module Advanced Search, the name of the arg was "item_set".
        if ($itemSet
            // Avoid to duplicate arg for item set, that has a default alias.
            && (empty($request['item_set_id'])
                || (is_numeric($request['item_set_id']) && (int) $request['item_set_id'] !== $itemSetId)
            )
        ) {
            $request['item_set'] = $itemSetId;
        }

        // The form may be empty for a direct query.
        $formAdapter = $searchConfig->formAdapter();
        $hasForm = $formAdapter ? (bool) $formAdapter->getFormClass() : false;
        $isJsonQuery = !$hasForm;

        // If wanted, only the csrf is needed and checked, if any.
        if (!$formAdapter->validateRequest($request)) {
            return $view;
        }

        // Check if the query is empty and use the default query in that case.
        // So the default query is used only on the search config.
        $request = $this->defaultRequest($searchConfig, $formAdapter->cleanRequest($request));
        if ($request === null) {
            if ($isJsonQuery) {
                return new JsonModel([
                    'status' => 'fail',
                    'data' => [
                        'query' => $this->translate('No query.'), // @translate
                    ],
                ]);
            }
            return $view;
        }

        // Get the response.
        $response = $formAdapter->toResponse($request, $site);

        if (!$response->isSuccess()) {
            $this->getResponse()->setStatusCode(\Laminas\Http\Response::STATUS_CODE_500);
            $msg = $response->getMessage();
            if ($isJsonQuery) {
                return new JsonModel([
                    'status' => 'error',
                    'message' => $this->translate($msg ?: 'An error occurred.'), // @translate
                ]);
            }
            if ($msg) {
                $this->messenger()->addError($msg);
            }
            return $view;
        }

        // Warning: The service Paginator is not a shared service: each instance
        // is a new one. Furthermore, the delegator SitePaginatorFactory is not
        // declared in the main config and only used in Omeka MvcListeners().

        /** @see \Omeka\Mvc\Controller\Plugin\Paginator */
        $this->paginator(
            $response->getTotalResults(),
            $response->getCurrentPage(),
            $response->getPerPage()
        );

        if ($isJsonQuery) {
            $searchEngineSettings = $searchConfig->searchEngine()->settings();
            $result = [];
            foreach ($searchEngineSettings['resource_types'] as $resourceType) {
                $result[$resourceType] = $response->getResults($resourceType);
            }
            return new JsonModel($result);
        }

        $vars = [
            'searchConfig' => $searchConfig,
            'itemSet' => $itemSet,
            'site' => $site,
            'query' => $response->getQuery(),
            'response' => $response,
        ];

        return $view
            ->setVariables($vars, true);
    }

    /**
     * Use the default query of the search config when the request is empty.
     *
     * @return array|null Null when there is no default query.
     */
    protected function defaultRequest(SearchConfigRepresentation $searchConfig, array $request): ?array
    {
        $formAdapter = $searchConfig->formAdapter();
        if (!$formAdapter->isEmptyRequest($request)) {
            return $request;
        }
        $defaultResults = $searchConfig->subSetting('request', 'default_results') ?: 'default';
        switch ($defaultResults) {
            case 'none':
                $defaultQuery = '';
                $defaultQueryPost = '';
                break;
            case 'query':
                $defaultQuery = $searchConfig->subSetting('request', 'default_query') ?: '';
                $defaultQueryPost = $searchConfig->subSetting('request', 'default_query_post') ?: '';
                break;
            case 'default':
            default:
                // "*" means the default query managed by the search engine.
                $defaultQuery = '*';
                $defaultQueryPost = $searchConfig->subSetting('request', 'default_query_post') ?: '';
                break;
        }
        if ($defaultQuery === '' && $defaultQueryPost === '') {
            return null;
        }

        $parsedQuery = [];
        if ($defaultQuery) {
            parse_str($defaultQuery, $parsedQuery);
        }
        $parsedQueryPost = [];
        if ($defaultQueryPost) {
            parse_str($defaultQueryPost, $parsedQueryPost);
        }
        // Keep the other arguments of the request (mainly pagination, sort,
        // and facets), but append default args if not set in request.
        // It allows user to sort the default query.
        return $parsedQuery + $request + $parsedQueryPost;
    }

    /**
     * Get a batch of values of a facet, for the current query.
     *
     * The query is the one of the search page, so the counts are the same. The
     * filter applies to the labels displayed, without case nor diacritics. The
     * items are rendered by the template of the facet.
     */
    public function facetAction()
    {
        if (!$this->getRequest()->isXmlHttpRequest()) {
            return new JsonModel([
                'status' => 'error',
                'message' => $this->translate('This action requires an ajax request.'), // @translate
            ]);
        }

        $params = $this->params();
        $searchConfig = $this->viewHelpers()->get('getSearchConfig')((int) $params->fromRoute('id'));
        $name = (string) $params->fromQuery('facet_name');
        $facetConfig = $searchConfig ? ($searchConfig->subSetting('facet', 'facets', [])[$name] ?? null) : null;
        $formAdapter = $searchConfig ? $searchConfig->formAdapter() : null;
        if (!$facetConfig
            || !$formAdapter instanceof \AdvancedSearch\FormAdapter\MainFormAdapter
            || !\AdvancedSearch\FormAdapter\MainFormAdapter::isFacetLoadedByBatch($facetConfig)
        ) {
            return new JsonModel([
                'status' => 'fail',
                'data' => [
                    'facet' => $this->translate('This facet is not available.'), // @translate
                ],
            ]);
        }

        $offset = max(0, (int) $params->fromQuery('facet_offset'));
        $contains = trim((string) $params->fromQuery('facet_contains'));
        $batchSize = \AdvancedSearch\FormAdapter\MainFormAdapter::facetBatchSize($facetConfig);

        $pageQuery = $params->fromQuery();
        $batchOptions = array_filter((array) ($pageQuery['facet_options'] ?? []), 'is_scalar');
        unset($pageQuery['facet_name'], $pageQuery['facet_offset'], $pageQuery['facet_contains'], $pageQuery['facet_options'], $pageQuery['page']);
        $request = $this->defaultRequest($searchConfig, $formAdapter->cleanRequest($pageQuery));
        if ($request === null) {
            return new JsonModel(['status' => 'success', 'data' => ['html' => '', 'offset' => 0, 'has_more' => false]]);
        }

        // To filter values requires all of them, else only the next batch.
        $formAdapter->setFacetBatch(['name' => $name, 'limit' => $contains === '' ? $offset + $batchSize + 1 : 0]);
        $site = $this->status()->isSiteRequest() ? $this->currentSite() : null;
        $response = $formAdapter->toResponse($request, $site);
        $formAdapter->setFacetBatch(null);
        if (!$response->isSuccess()) {
            $this->getResponse()->setStatusCode(\Laminas\Http\Response::STATUS_CODE_500);
            return new JsonModel([
                'status' => 'error',
                'message' => $this->translate('An error occurred.'), // @translate
            ]);
        }

        // The links of the values are the ones of the search page.
        $facetOptions = [
            'route' => preg_replace('~/facet$~', '', (string) $this->getEvent()->getRouteMatch()->getMatchedRouteName()),
            'query' => $pageQuery,
            'batch_options' => $batchOptions,
        ] + $facetConfig + ['mode' => $searchConfig->subSetting('facet', 'mode')];
        $values = $response->getFacetCounts()[$name] ?? [];
        if ($contains !== '') {
            $normalize = function (string $string): string {
                static $transliterator;
                $transliterator ??= class_exists('Transliterator', false)
                    ? \Transliterator::create('NFD; [:Nonspacing Mark:] Remove; NFC; Lower()')
                    : false;
                return $transliterator ? (string) $transliterator->transliterate($string) : mb_strtolower($string);
            };
            $needle = $normalize($contains);
            // A theme may display the prefix common to the values only once
            // (option "common_prefix"), so it is not searched.
            $commonPrefix = (string) ($batchOptions['common_prefix'] ?? '');
            $displayed = fn (string $text): string => $commonPrefix !== '' && mb_strpos($text, $commonPrefix) === 0
                ? mb_substr($text, mb_strlen($commonPrefix))
                : $text;
            // Only the values that may match are prepared: an id or an uri has
            // a label that differs from the value.
            $values = array_values(array_filter($values, fn ($value) => is_numeric($value['value'])
                || preg_match('~^https?://~', (string) $value['value'])
                || mb_strpos($normalize($displayed((string) $value['value'])), $needle) !== false));
        }
        // The helper prepares the labels and the partial renders the items, so
        // a theme can override it.
        [$helperName, $partial] = [
            'CheckboxFilter' => ['facetCheckboxesFilter', 'search/facet-checkboxes-filter'],
            'Link' => ['facetLinks', 'search/facet-links'],
        ][$facetConfig['type'] ?? ''] ?? ['facetCheckboxes', 'search/facet-checkboxes'];
        $data = $this->viewHelpers()->get($helperName)($name, $values, $facetOptions, true);

        $facetValues = $data['facetValues'];
        if ($contains !== '') {
            $facetValues = array_values(array_filter($facetValues, fn ($facetValue) => mb_strpos($normalize($displayed((string) $facetValue['label'])), $needle) !== false));
        }
        $batch = array_slice($facetValues, $offset, $batchSize);

        $html = $this->viewHelpers()->get('partial')($partial, [
            'facetValues' => $batch,
        ] + $data);

        return new JsonModel([
            'status' => 'success',
            'data' => [
                'html' => $html,
                'offset' => $offset + count($batch),
                'has_more' => count($facetValues) > $offset + count($batch),
            ],
        ]);
    }

    /**
     * Render the search form alone, without running any query.
     *
     * The form is loaded on demand, generally inside a dialog opened from the
     * quick search of the layout: it avoids to output the full form, that may
     * be very large, in each page of the site.
     */
    public function formAction()
    {
        $searchConfigId = (int) $this->params()->fromRoute('id');

        /** @var \AdvancedSearch\Api\Representation\SearchConfigRepresentation $searchConfig */
        $searchConfig = $this->viewHelpers()->get('getSearchConfig')($searchConfigId);
        if ($searchConfig === null) {
            return $this->notFoundAction();
        }

        $view = new ViewModel([
            'searchConfig' => $searchConfig,
        ]);

        return $view
            ->setTemplate('search/form')
            ->setTerminal(true);
    }

    public function suggestAction()
    {
        if (!$this->getRequest()->isXmlHttpRequest()) {
            return new JsonModel([
                'status' => 'error',
                'message' => $this->translate('This action requires an ajax request.'), // @translate
            ]);
        }

        $params = $this->params();

        // Some search engines may use trailing spaces, so keep them.
        $q = (string) $params->fromQuery('q');
        if (!strlen($q)) {
            return new JsonModel([
                'status' => 'success',
                'data' => [
                    'query' => '',
                    'suggestions' => [],
                ],
            ]);
        }

        $searchConfigId = (int) $params->fromRoute('id');

        $isSiteRequest = $this->status()->isSiteRequest();
        if ($isSiteRequest) {
            $site = $this->currentSite();
            $siteSettings = $this->siteSettings();
            $siteSearchConfigs = $siteSettings->get('advancedsearch_configs', []);
            if (!in_array($searchConfigId, $siteSearchConfigs)) {
                return new JsonModel([
                    'status' => 'error',
                    'message' => $this->translate('Not a search page for this site.'), // @translate
                ]);
            }
            // TODO Manage item set redirection.
        } else {
            $site = null;
        }

        /** @var \AdvancedSearch\Api\Representation\SearchConfigRepresentation $searchConfig */
        try {
            $searchConfig = $this->api()->read('search_configs', $searchConfigId)->getContent();
        } catch (\Omeka\Api\Exception\NotFoundException $e) {
            return new JsonModel([
                'status' => 'error',
                'message' => $this->translate('The seach engine is not available.'), // @translate
            ]);
        }

        $field = $params->fromQuery('field');
        $mode = $params->fromQuery('mode');

        // Mode "values": return field values with prefix filtering
        // for autocompletion on advanced filter inputs.
        if ($mode === 'values' && $field) {
            return $this->fieldValues($searchConfig, $field, $q, $isSiteRequest, $site);
        }

        $response = $searchConfig->suggest($q, $field, $site);

        if (!$response) {
            $this->getResponse()->setStatusCode(\Laminas\Http\Response::STATUS_CODE_500);
            return new JsonModel([
                'status' => 'error',
                'message' => $this->translate('An error occurred.'), // @translate
            ]);
        }

        if (!$response->isSuccess()) {
            $this->getResponse()->setStatusCode(\Laminas\Http\Response::STATUS_CODE_500);
            return new JsonModel([
                'status' => 'error',
                'message' => $response->getMessage(),
            ]);
        }

        /** @see \AdvancedSearch\Response $response */
        return new JsonModel([
            'status' => 'success',
            'data' => [
                'query' => $q,
                'suggestions' => $response->getSuggestions(),
            ],
        ]);
    }

    /**
     * Return distinct values for a field via the search engine querier.
     */
    protected function fieldValues(
        SearchConfigRepresentation $searchConfig,
        string $field,
        string $q,
        bool $isSiteRequest,
        ?\Omeka\Api\Representation\SiteRepresentation $site
    ): JsonModel {
        $querier = $searchConfig->searchEngine()->querier();

        $query = new Query();
        $query->setIsPublic($isSiteRequest);
        if ($site && !$searchConfig->subSetting('request', 'all_sites')) {
            $query->setSiteId($site->id());
        }
        $aliases = $searchConfig->advancedFilterSettings()['fields'] ?? [];
        $query->setAliases($aliases);
        $querier->setQuery($query);

        $prefix = strlen($q) ? $q : null;
        try {
            $values = $querier->queryValues($field, $prefix, 25);
        } catch (\Throwable $e) {
            return new JsonModel([
                'status' => 'error',
                'message' => $e->getMessage(),
            ]);
        }

        $values = array_values($values);

        return new JsonModel([
            'status' => 'success',
            'data' => [
                'query' => $q,
                'suggestions' => array_map(fn ($v) =>
                    ['value' => $v, 'data' => $v], $values),
            ],
        ]);
    }

}
