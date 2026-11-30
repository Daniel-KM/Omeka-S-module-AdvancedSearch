<?php declare(strict_types=1);

namespace AdvancedSearch\FormAdapter;

use AdvancedSearch\Querier\Exception\QuerierException;
use AdvancedSearch\Query;
use AdvancedSearch\Response;
use AdvancedSearch\Stdlib\SearchResources;
use Common\Stdlib\PsrMessage;
use Laminas\EventManager\Event;
use Omeka\Api\Representation\SiteRepresentation;
use Omeka\Stdlib\Paginator;

/**
 * Need $this->searchConfig.
 *
 * @todo Clean process; remove many things inside toResponse().
 */
trait TraitFormAdapterClassic
{
    public function renderForm(array $options = []): string
    {
        /**
         * @var \Laminas\Mvc\Controller\PluginManager $plugins
         * @var \Laminas\View\HelperPluginManager $helpers
         * @var \Omeka\Mvc\Status $status
         *
         * @see \AdvancedSearch\Controller\SearchController::searchAction()
         */
        $services = $this->searchConfig->getServiceLocator();
        $plugins = $services->get('ControllerPluginManager');
        $helpers = $services->get('ViewHelperManager');

        $vars = [
            'searchConfig' => $this->searchConfig,
            'site' => $options['site'] ?? $helpers->get('currentSite')(),
            // The form is set via searchConfig.
            'form' => null,
            // Set a default empty query and response to simplify view.
            'query' => new Query,
            'response' => new Response,
            'skipFormAction' => false,
        ];

        $options += [
            'template' => null,
            'skip_form_action' => false,
            'skip_partial_headers' => false,
            'variant' => null,
            'skip_elements' => [],
        ];

        $form = $this->getForm($options);
        if (!$form) {
            return '';
        }

        // A theme may render the main field apart from the filters, for example
        // a quick search in the header and the filters in a panel below it. So
        // the same element is not output twice, that would duplicate ids.
        // The form is shared between the renderings of a page, so it is cloned:
        // removing an element would remove it for the next renderings too.
        if ($options['skip_elements']) {
            $form = clone $form;
            foreach ($options['skip_elements'] as $skipElement) {
                if ($form->has($skipElement)) {
                    $form->remove($skipElement);
                }
            }
        }

        if (!$options['template']) {
            $options['template'] = $this->getFormPartial();
            if (!$options['template']) {
                return '';
            }
        }

        /** @var \Laminas\View\Helper\Partial $partial */
        $partial = $helpers->get('partial');

        // In rare cases, view may be missing.
        $view = $partial->getView();
        if ($view && !$view->resolver($options['template'])) {
            return '';
        }

        if (!$options['skip_partial_headers']) {
            $partialHeaders = $this->getFormPartialHeaders();
            if ($partialHeaders) {
                // No output for this partial.
                $partial($partialHeaders, ['searchConfig' => $this->searchConfig] + $options);
            }
        }

        $vars['skipFormAction'] = !empty($options['skip_form_action']);
        $vars['formAction'] = $options['form_action'] ?? null;
        // If form_action is explicitly provided, always use it.
        // Otherwise, if skip_form_action is true, don't set any action (use current page).
        // Otherwise, use the default search page URL.
        if (!empty($options['form_action'])) {
            $form->setAttribute('action', $options['form_action']);
        } elseif (!$vars['skipFormAction']) {
            $status = $services->get('Omeka\Status');
            $isAdmin = $status->isAdminRequest();
            $formActionUrl = $isAdmin
                ? $this->searchConfig->adminSearchUrl()
                : $this->searchConfig->siteUrl();
            // The search page may have no route in this context, for example an
            // admin page rendered in the layout of a site: keep the form usable
            // and submit it to the current page.
            if ($formActionUrl) {
                $form->setAttribute('action', $formActionUrl);
            }
        }

        if (!empty($options['request'])) {
            $form->setData($options['request']);
            $response = $this->toResponse($options['request'], $vars['site']);
            if (!$response->isSuccess()) {
                $msg = $response->getMessage();
                if ($msg) {
                    $this->messenger()->addError($msg);
                }
                return '';
            }
            $vars['query'] = $response->getQuery();
            $vars['response'] = $response;
        }

        $vars['form'] = $form;

        return $partial($options['template'], $vars + $options);
    }

    public function toQuery(array $request, array $formSettings): Query
    {
        /**
         * @var \AdvancedSearch\Stdlib\SearchResources $searchResources
         */
        $services = $this->searchConfig->getServiceLocator();
        $searchResources = $services->get('AdvancedSearch\SearchResources');

        // TODO Prepare the full query here for simplification.
        $query = new Query;
        $query
            ->setAliases($formSettings['aliases'] ?? [])
            ->setFieldsQueryArgs($formSettings['fields_query_args'] ?? [])
            ->setOption('remove_diacritics', !empty($formSettings['remove_diacritics']))
            ->setOption('default_search_partial_word', (string) ($formSettings['default_search_partial_word'] ?? ''));

        // TODO Manage the "browse_attached_items" / "site_attachments_only".

        // This function fixes some forms that add an array level.
        // This function manages only one level, so check value when needed.
        $flatArray = function ($value): array {
            if (!is_array($value)) {
                return [$value];
            }
            $firstKey = key($value);
            if (is_numeric($firstKey)) {
                return $value;
            }
            return is_array(reset($value)) ? $value[$firstKey] : [$value[$firstKey]];
        };

        $isSimpleList = function ($value): bool {
            if (!is_array($value)) {
                return false;
            }
            foreach ($value as $key => $val) {
                if (!is_numeric($key) || is_array($val)) {
                    return false;
                }
            }
            return true;
        };

        $page = null;
        $perPage = null;
        $limit = null;
        $offset = null;
        $sort = null;
        $sortBy = null;
        $sortOrder = null;

        $request = $this->convertPropertyToFilter($request);
        $request = $searchResources->expandFieldQueryArgs($request);

        foreach ($request as $name => $value) {
            if ($value === '' || $value === [] || $value === null) {
                continue;
            }
            $name = (string) $name;
            switch ($name) {
                case 'q':
                    $query->setQuery($value);
                    continue 2;

                case 'refine':
                    $query->setQueryRefine($value);
                    continue 2;

                case 'rft':
                    // Two values: record only or all (record and full text).
                    // There is only one full text search index in internal
                    // querier, but inversely a specific index for Solr, so it
                    // is managed via a specific filter via the adapter.
                    // TODO Add a specific index for full text in the internal database, so it will be a normal filter.
                    $query->setRecordOrFullText($value);
                    continue 2;

                    // Special fields of the main form and internal adapter are
                    // managed here currently.

                    // Resource name in fact.
                case 'resource_type':
                        if (!is_array($value)) {
                            $value = [$value];
                        }
                        $query->setResourceTypes($value);
                        break;

                case 'id':
                    $valueArray = $flatArray($value);
                    $query->addFilterQuery('id', $valueArray, 'eq');
                    continue 2;

                    // Specific fields.

                case 'has_media':
                case 'has_original':
                case 'has_thumbnails':
                    if (is_string($value) && strlen($value)) {
                        $query->setApiArg($name, (bool) $value);
                    }
                    continue 2;

                case 'is_public':
                case 'is_open':
                    if (is_string($value)
                        && strlen($value)
                        && isset($formSettings['available_fields'][$name]['to'])
                    ) {
                        $query->addFilterQuery($formSettings['available_fields'][$name]['to'], (bool) $value, 'eq');
                    }
                    continue 2;

                case 'site':
                case 'owner':
                case 'class':
                case 'template':
                case 'item_set':
                    if (isset($formSettings['available_fields'][$name]['to'])) {
                        $valueArray = $flatArray($value);
                        $query->addFilterQuery($formSettings['available_fields'][$name]['to'], $valueArray, 'eq');
                    }
                    continue 2;

                case 'access':
                    if (is_string($value)
                        && strlen($value)
                        && isset($formSettings['available_fields'][$name]['to'])
                    ) {
                        $query->addFilterQuery($formSettings['available_fields'][$name]['to'], $value, 'eq');
                    }
                    continue 2;

                case 'filter':
                    // The filters may have been filled during process that does
                    // expand shortcuts and clean args, so check them first.
                    foreach ($value as $key => $filter) {
                        // TODO Check available fields?
                        if (isset($filter['replaced_field'])) {
                            // Other filter keys (except and datatype), that are
                            // not set by end user, are managed via the search
                            // engine (via the name of the field).
                            // TODO Prepare all arguements early in query with filter query.
                            $query->addFilterQuery($filter['replaced_field'], $filter['val'] ?? null, $filter['type'] ?? null, $filter['join'] ?? null);
                            unset($value[$key]);
                        }
                    }

                    // The request filters are the advanced ones in the form settings.
                    // The default query type is "in" (contains).
                    // TODO Clarify the default field joiner an operator between standard fields.
                    $typeDefault = 'in';
                    $joiner = !empty($formSettings['advanced']['field_joiner']);
                    $operator = !empty($formSettings['advanced']['field_operator']);

                    // TODO The filter field can be multiple (as array).

                    // Helper to check if a filter value is non-empty (supports arrays).
                    $hasValue = function ($val): bool {
                        if (is_array($val)) {
                            return (bool) array_filter($val, fn ($v) => is_string($v) && trim($v) !== '');
                        }
                        return is_string($val) && trim($val) !== '';
                    };

                    if (empty($joiner)) {
                        if (empty($operator)) {
                            foreach ($value as $filter) {
                                if (!isset($filter['field'])) {
                                    continue;
                                }
                                // A type without value is set by a link, not by the form.
                                $type = $filter['type'] ?? $typeDefault;
                                if (in_array($type, SearchResources::FIELD_QUERY['value_none'])) {
                                    $query->addFilterQuery($filter['field'], null, $type, $filter['join'] ?? null);
                                } elseif (isset($filter['val']) && $hasValue($filter['val'])) {
                                    $query->addFilterQuery($filter['field'], $filter['val'], $type, $filter['join'] ?? null);
                                }
                            }
                        } else {
                            foreach ($value as $filter) {
                                if (isset($filter['field'])) {
                                    $type = empty($filter['type']) ? $typeDefault : $filter['type'];
                                    if (in_array($type, SearchResources::FIELD_QUERY['value_none'])) {
                                        $query->addFilterQuery($filter['field'], null, $type);
                                    } elseif (isset($filter['val']) && $hasValue($filter['val'])) {
                                        $query->addFilterQuery($filter['field'], $filter['val'], $type);
                                    }
                                }
                            }
                        }
                    } else {
                        if (empty($operator)) {
                            foreach ($value as $filter) {
                                if (!isset($filter['field'])) {
                                    continue;
                                }
                                $type = empty($filter['type']) ? $typeDefault : $filter['type'];
                                $join = isset($filter['join']) && in_array($filter['join'], ['or', 'not']) ? $filter['join'] : 'and';
                                if (in_array($type, SearchResources::FIELD_QUERY['value_none'])) {
                                    $query->addFilterQuery($filter['field'], null, $type, $join);
                                } elseif (isset($filter['val']) && $hasValue($filter['val'])) {
                                    $query->addFilterQuery($filter['field'], $filter['val'], $type, $join);
                                }
                            }
                        } else {
                            foreach ($value as $filter) {
                                if (isset($filter['field'])) {
                                    $type = empty($filter['type']) ? $typeDefault : $filter['type'];
                                    if (in_array($type, SearchResources::FIELD_QUERY['value_none'])) {
                                        $join = isset($filter['join']) && in_array($filter['join'], ['or', 'not']) ? $filter['join'] : 'and';
                                        $query->addFilterQuery($filter['field'], null, $type, $join);
                                    } elseif (isset($filter['val']) && $hasValue($filter['val'])) {
                                        $join = isset($filter['join']) && in_array($filter['join'], ['or', 'not']) ? $filter['join'] : 'and';
                                        $query->addFilterQuery($filter['field'], $filter['val'], $type, $join);
                                    }
                                }
                            }
                        }
                    }
                    continue 2;

                case 'excluded':
                    $excluded = $flatArray($value);
                    $query->setExcludedFields($excluded);
                    continue 2;

                    // TODO Manage the main form to use multiple times the same field. Or force creation of alias (like multifield)?
                    // Standard field, generally a property or an alias/multifield.
                    // The fields cannot be repeated for now: use an alias if needed.
                    // The availability is not checked here, but by the search engine.

                case 'page':
                    $page = (int) $value ?: null;
                    break;
                case 'per_page':
                    $perPage = (int) $value ?: null;
                    break;
                case 'limit':
                    $limit = (int) $value ?: null;
                    break;
                case 'offset':
                    $offset = (int) $value ?: null;
                    break;

                case 'sort':
                    $sort = $value;
                    break;
                case 'sort_by':
                    $sortBy = $value;
                    break;
                case 'sort_order':
                    $sortOrder = $value;
                    break;

                case 'facet':
                    if (!is_array($value)) {
                        continue 2;
                    }
                    foreach (static::normalizeFacetQuery($value) as $facetName => $facetValues) {
                        $firstFacetKey = key($facetValues);
                        if ($firstFacetKey === 'from' || $firstFacetKey === 'to') {
                            // Don't reorder: if user wants something illogic,
                            // return empty.
                            $facetRangeFrom = isset($facetValues['from']) && $facetValues['from'] !== ''
                                ? (string) $facetValues['from']
                                : null;
                            $facetRangeTo = isset($facetValues['to']) && $facetValues['to'] !== ''
                                ? (string) $facetValues['to']
                                : null;
                            // Do not append a range from/to if it is the same
                            // than the default value: it avoids useless active
                            // facets. Of course, the facet range min/max should
                            // be defined.
                            $facetData = $formSettings['facet']['facets'][$facetName] ?? null;
                            if ($facetData) {
                                $min = ($facetData['min'] ?? '') === '' ? null : (string) $facetData['min'];
                                if ($min !== null && $min === $facetRangeFrom) {
                                    $facetRangeFrom = null;
                                }
                                $max = ($facetData['max'] ?? '') === '' ? null : (string) $facetData['max'];
                                if ($max !== null && $max === $facetRangeTo) {
                                    $facetRangeTo = null;
                                }
                            }
                            if ($facetRangeFrom !== null || $facetRangeTo !== null) {
                                $query->addActiveFacetRange($facetName, $facetRangeFrom, $facetRangeTo);
                            }
                        } else {
                            foreach ($facetValues as $facetValue) {
                                $query->addActiveFacet($facetName, $facetValue);
                            }
                        }
                    }
                    break;

                case 'thesaurus':
                    if (is_string($value)
                        || $isSimpleList($value)
                    ) {
                        continue 2;
                    }

                    foreach ($value as $field => $vals) {
                        if (!is_string($vals) && !$isSimpleList($vals)) {
                            continue;
                        }
                        foreach ($flatArray($vals) as $val) {
                            $query->addFilterQuery($field, $val, 'res');
                        }
                    }
                    break;

                default:
                    if (is_scalar($value)
                        || $isSimpleList($value)
                    ) {
                        // Manage simple field "Text", that should not be
                        // "equals" ("eq"), but "contains" ("in"), and that is
                        // managed in the form as a simple filter, not an
                        // advanced filter query.
                        // Other fields are predefined.
                        // TODO Don't check form, but settings['filters'] with field = name and type.
                        // TODO Simplify these checks (or support multi-values anywhere).
                        $valueArray = $flatArray($value);
                        $form = $this->getForm(['skip_values' => true]);
                        if ($form
                            && $form->has($name)
                            && ($element = $form->get($name)) instanceof \Laminas\Form\Element\Text
                        ) {
                            if ($element instanceof \AdvancedSearch\Form\Element\TextExact
                                || $element instanceof \AdvancedSearch\Form\Element\MultiText
                            ) {
                                foreach ($valueArray as $val) {
                                    $query->addFilterQuery($name, $val, 'eq');
                                }
                            } else {
                                // Included \AdvancedSearch\Form\Element\MultiText.
                                foreach ($valueArray as $val) {
                                    $query->addFilterQuery($name, $val);
                                }
                            }
                        } else {
                            // A simple arg (site_id, item set, class…) is a
                            // separate condition, like in the api: in the chain
                            // of the advanced filters, it would be joined with
                            // the first filter, that may be joined with "or".
                            foreach ($valueArray as $val) {
                                $query->addFilter($name, $val);
                            }
                        }
                        continue 2;
                    }

                    // TODO Sub-sub-input key is not managed currently.
                    $firstValue = reset($value);
                    if (is_array($firstValue)) {
                        continue 2;
                    }

                    $firstKey = key($value);
                    switch ($firstKey) {
                        default:
                            $query->addFilterQuery($name, $value, 'eq');
                            continue 3;

                        case 'from':
                        case 'to':
                            $dateFrom = (string) ($value['from'] ?? '');
                            $dateTo = (string) ($value['to'] ?? '');
                            if (strlen($dateFrom) || strlen($dateTo)) {
                                $query->addFilterRange($name, $dateFrom, $dateTo);
                            }
                            continue 3;
                    }
                    continue 2;
            }
        }

        // $page, $perPage, $offset, $limit are null or int, but not settings.
        $formSettings['request']['per_page'] = empty($formSettings['request']['per_page']) ? null : (int) $formSettings['request']['per_page'];
        if ($page || empty($offset)) {
            $page ??= 1;
            $perPage ??= $limit ?? $formSettings['request']['per_page'] ?? \Omeka\Stdlib\Paginator::PER_PAGE;
            $query->setLimitPage($page, $perPage);
        } else {
            $limit ??= $perPage ?? $formSettings['request']['per_page'] ?? \Omeka\Stdlib\Paginator::PER_PAGE;
            $query->setLimitOffset($offset, $perPage);
        }

        if ($sort) {
            $query->setSort($sort);
        } elseif ($sortBy) {
            $query->setSort($sortBy . ($sortOrder ? ' ' . $sortOrder : ''));
        }

        return $query;
    }

    /**
     * Check if the values of a facet are loaded by batch.
     *
     * The trees need all values to build the hierarchy.
     */
    public static function isFacetLoadedByBatch(array $facetConfig): bool
    {
        $type = (string) ($facetConfig['type'] ?? '');
        return $type === 'CheckboxFilter'
            || (!empty($facetConfig['paginate']) && in_array($type, ['', 'Checkbox', 'Link'], true));
    }

    /**
     * Get the number of values displayed at each step or page of a facet.
     */
    public static function facetBatchStep(array $facetConfig): int
    {
        return (int) (empty($facetConfig['paginate']) ? ($facetConfig['more'] ?? 0) : ($facetConfig['per_page'] ?? 0)) ?: 10;
    }

    /**
     * Get the number of values of a facet loaded by batch, a multiple of steps.
     */
    public static function facetBatchSize(array $facetConfig): int
    {
        $step = static::facetBatchStep($facetConfig);
        return (int) (ceil(100 / $step) * $step);
    }

    public function toResponse(array $request, ?SiteRepresentation $site = null): Response
    {
        /**
         * The controller may not be available.
         *
         * @var \Laminas\ServiceManager\ServiceLocatorInterface $services
         * @var \Laminas\Log\Logger $logger
         * @var \Laminas\I18n\Translator\Translator $translator
         * @var \Omeka\Settings\SiteSettings $siteSettings
         * @var \Omeka\Settings\FallbackSettings $fallbackSettings
         * @var \Omeka\Mvc\Controller\Plugin\UserIsAllowed $userIsAllowed
         * @var \AdvancedSearch\FormAdapter\FormAdapterInterface $formAdapter
         * @var \AdvancedSearch\Query $query
         */
        $services = $this->searchConfig->getServiceLocator();
        $plugins = $services->get('ControllerPluginManager');
        $logger = $services->get('Omeka\Logger');
        $translator = $services->get('MvcTranslator');
        $userIsAllowed = $plugins->get('userIsAllowed');
        $fallbackSettings = $services->get('Omeka\Settings\Fallback');
        $siteSettings = $site ? $services->get('Omeka\Settings\Site') : null;

        $response = new Response();

        $formAdapterName = $this->searchConfig->formAdapterName();
        if (!$formAdapterName) {
            $message = new PsrMessage(
                'The search config {search_config} has no form adapter.', // @translate
                ['search_config' => $this->searchConfig->getLabel()]
            );
            $logger->err($message->getMessage(), $message->getContext());
            return $response
                ->setIsSuccess(false)
                ->setMessage($message->setTranslator($translator));
        }

        /** @var \AdvancedSearch\FormAdapter\FormAdapterInterface $formAdapter */
        $formAdapter = $this->searchConfig->formAdapter();
        if (!$formAdapter) {
            $message = new PsrMessage(
                'The search config {search_config} has a unavailable form adapter {form_adapter}.', // @translate
                ['search_config' => $this->searchConfig->getLabel(), 'form_adapter' => $formAdapterName]
            );
            $logger->err($message->getMessage(), $message->getContext());
            return $response
                ->setIsSuccess(false)
                ->setMessage($message->setTranslator($translator));
        }

        $searchConfigSettings = $this->searchConfig->settings();

        $request = $formAdapter->cleanRequest($request);
        $isEmptyRequest = $formAdapter->isEmptyRequest($request);
        if ($isEmptyRequest) {
            // Keep the other arguments of the request (mainly pagination, sort,
            // and facets).
            // TODO Normalize request when the request is empty.
            $request = ['*' => ''] + $request;
        }

        // TODO Prepare the full query here for simplification (or in FormAdapter).
        // TODO Add a way to pass any dynamically configured option to the search engine.
        // TODO All this adaptation of the config for form should be removed or moved to toQuery().

        $searchFormSettings = $searchConfigSettings['form'] ?? [];

        $searchEngine = $this->searchConfig->searchEngine();

        $engineAdapter = $this->searchConfig->engineAdapter();
        if ($engineAdapter) {
            $availableFields = $engineAdapter->getAvailableFields();
            // Include the specific fields to simplify querying with main form.
            $searchFormSettings['available_fields'] = $availableFields;
            $specialFieldsToInputFields = [
                'resource_type' => 'resource_type',
                'is_public' => 'is_public',
                'owner/o:id' => 'owner',
                'site/o:id' => 'site',
                'resource_class/o:id' => 'class',
                'resource_template/o:id' => 'template',
                'item_set/o:id' => 'item_set',
            ];
            foreach ($availableFields as $field) {
                if (!empty($field['from'])
                    && isset($specialFieldsToInputFields[$field['from']])
                    && empty($availableFields[$specialFieldsToInputFields[$field['from']]])
                ) {
                    $searchFormSettings['available_fields'][$specialFieldsToInputFields[$field['from']]] = [
                        'name' => $specialFieldsToInputFields[$field['from']],
                        'to' => $field['name'],
                    ];
                }
            }
        } else {
            $searchFormSettings['available_fields'] = [];
        }

        // TODO Copy the option for per page in the search config form (keeping the default).

        // Specific options. There are options that may change the process to
        // get the query. Anyway, they should be set one time early.

        // Facets are needed to check active facets with range, where the
        // default value should be skipped.
        $searchFormSettings['facet'] = $searchConfigSettings['facet'] ?? [];

        // The settings of the advanced filter are stored with the filter.
        $searchFormSettings['advanced'] = $this->searchConfig->advancedFilterSettings();
        $searchFormSettings['aliases'] = $this->searchConfig->subSetting('index', 'aliases', []);
        $searchFormSettings['fields_query_args'] = $this->searchConfig->subSetting('index', 'query_args', []);

        $searchFormSettings['remove_diacritics'] = (bool) $this->searchConfig->subSetting('q', 'remove_diacritics', false);
        $searchFormSettings['default_search_partial_word'] = (string) $this->searchConfig->subSetting('q', 'default_search_partial_word', '');

        // TODO Add a max per_page.
        $searchConfigSettings['results']['pagination_per_page'] = !empty($searchConfigSettings['results']['pagination_per_page'])
            ? (int) $searchConfigSettings['results']['pagination_per_page']
            : (int) $fallbackSettings->get('pagination_per_page', $site ? ['site', 'global'] : ['global'], Paginator::PER_PAGE);

        // TODO Clarify.
        $searchFormSettings['request']['per_page'] = $searchConfigSettings['results']['pagination_per_page'];

        // This is the main process done by this method.
        $query = $formAdapter->toQuery($request, $searchFormSettings);

        // TODO Should be moved to toQuery().

        // Append hidden query if any (filter, date range filter, filter query).
        $hiddenFilters = $searchConfigSettings['request']['hidden_query_filters'] ?? [];

        // Merge site-level hidden filters keyed by search config slug. This
        // lets a site override or add filters to a search config shared with
        // other sites without impacting them.
        if ($site && $siteSettings) {
            $perConfig = $siteSettings->get('advancedsearch_hidden_query_filters_per_config', [], $site->id());
            $configSlug = $this->searchConfig->slug();
            if (is_array($perConfig) && !empty($perConfig[$configSlug])) {
                $extraFilters = $perConfig[$configSlug];
                if (is_string($extraFilters)) {
                    $parsed = [];
                    parse_str(ltrim($extraFilters, "? \t\n\r\0\x0B"), $parsed);
                    $extraFilters = $parsed;
                }
                if (is_array($extraFilters) && $extraFilters) {
                    $hiddenFilters = $hiddenFilters
                        ? array_merge_recursive($hiddenFilters, $extraFilters)
                        : $extraFilters;
                }
            }
        }

        if ($hiddenFilters) {
            // TODO Convert a generic hidden query filters into a specific one?
            // $hiddenFilters = $formAdapter->toQuery($hiddenFilters, $searchFormSettings);
            $query->setFiltersQueryHidden($hiddenFilters);
        }

        // The section "engine" is filled by the module of the engine of the
        // config (e.g. SearchSolr), through the event of the configure form.
        $fieldBoosts = $this->searchConfig->subSetting('engine', 'field_boosts', []);
        $query->setFieldBoosts($fieldBoosts);
        $query->setMinimumMatch(trim((string) $this->searchConfig->subSetting('engine', 'minimum_match', '')));
        $query->setTieBreaker(trim((string) $this->searchConfig->subSetting('engine', 'tie_breaker', '')));

        // Set query default field if provided
        // $searchConfigSettings['request']['query_default_field'] = 'public_property_values_txt'; // Fake retrieval
        if (!empty($searchConfigSettings['request']['query_default_field'])) {
            $query->setQueryDefaultField(
                $searchConfigSettings['request']['query_default_field']
            );
        }

        // Add global parameters.

        $searchEngineSettings = $searchEngine->settings();

        // Manage rights of resources to search: visibility public/private.

        // For module Access, this is a standard filter.
        // TODO Manage roles from modules and access level from module Access.

        // FIXME Researcher and author may not access all private resources. So index resource owners and roles?
        // Default is public only.
        if ($userIsAllowed('Omeka\Controller\Admin\Index', 'browse')
            || $userIsAllowed(\Omeka\Entity\Resource::class, 'view-all')
        ) {
            $query->setIsPublic(false);
        }

        // A portal site may search in the resources of all sites.
        if ($site && !$this->searchConfig->subSetting('request', 'all_sites')) {
            $query->setSiteId($site->id());
        }

        // Check resources.
        $resourceTypes = $query->getResourceTypes();
        // TODO Check why resources may not be filled.
        $searchEngineSettings['resource_types'] ??= ['resources'];
        if ($resourceTypes) {
            $resourceTypes = array_intersect($resourceTypes, $searchEngineSettings['resource_types']) ?: $searchEngineSettings['resource_types'];
            $query->setResourceTypes($resourceTypes);
        } else {
            $query->setResourceTypes($searchEngineSettings['resource_types']);
        }

        // Check sort.
        // Don't sort if it's already managed by the form, like the api form.
        // TODO Previously: don't sort if it's already managed by the form, like the api form.
        $sort = $query->getSort();
        $sortOptions = $this->getSortOptions();
        if ($sort) {
            if (empty($request['sort']) || !isset($sortOptions[$request['sort']])) {
                reset($sortOptions);
                $sort = key($sortOptions);
                $query->setSort($sort);
            }
        } else {
            reset($sortOptions);
            $sort = key($sortOptions);
            $query->setSort($sort);
        }

        // Set the settings for facets.
        $hasFacets = !empty($searchConfigSettings['facet']['facets']);
        if ($hasFacets) {
            // Set all keys to simplify later process.
            $facetConfigDefault = [
                'field' => null,
                'label' => null,
                'type' => null,
                'order' => null,
                'limit' => 0,
                'languages' => [],
                'data_types' => [],
                'main_types' => [],
                'values' => [],
                // TODO "list" is currently a global setting, because the main query with the internal querier depends on it for all facets.
                // 'list' => null,
                'display_count' => false,
            ];
            if ($this->facetBatch) {
                $searchConfigSettings['facet']['facets'] = array_intersect_key(
                    $searchConfigSettings['facet']['facets'],
                    [$this->facetBatch['name'] => null]
                );
            }
            foreach ($searchConfigSettings['facet']['facets'] as &$facetConfig) {
                // The batch of values of a facet is limited to the maximum.
                if ($this->facetBatch) {
                    $maxValues = (int) ($facetConfig['limit'] ?? 0);
                    $batchLimit = (int) $this->facetBatch['limit'];
                    $facetConfig['limit'] = $maxValues > 0 && ($batchLimit <= 0 || $batchLimit > $maxValues)
                        ? $maxValues
                        : $batchLimit;
                }
                if ($site
                    && !empty($facetConfig['language_site'])
                    && ($facetConfig['language_site'] === 'site'
                        || ($facetConfig['language_site'] === 'site_setting' && $siteSettings->get('filter_locale_values', false, $site->id()))
                    )
                ) {
                    $locale = $siteSettings->get('locale', null, $site->id());
                    if ($locale) {
                        $locales = [
                            $locale,
                            substr($locale, 0, 2),
                            // TODO It should be a null, but $resource->value() requires a string.
                            '',
                        ];
                        $facetConfig['languages'] = array_unique(array_merge($locales, array_values($facetConfig['languages'] ?? [])));
                    }
                }
                $facetConfig += $facetConfigDefault;
            }
            unset($facetConfig);
            $query->setFacets($searchConfigSettings['facet']['facets']);
        }

        // Set form filters configuration for access in the querier.
        if (!empty($searchConfigSettings['form']['filters'])) {
            $query->setFormFilters($searchConfigSettings['form']['filters']);
        }

        $query->setOption('facet_list', $searchConfigSettings['facet']['list'] ?? 'available');

        $eventManager = $services->get('Application')->getEventManager();
        $eventArgs = $eventManager->prepareArgs([
            'request' => $request,
            'query' => $query,
        ]);
        $eventManager->triggerEvent(new Event('search.query.pre', $this->searchConfig, $eventArgs));
        /** @var \AdvancedSearch\Query $query */
        $query = $eventArgs['query'];

        // Send the query to the search engine.

        /** @var \AdvancedSearch\Querier\QuerierInterface $querier */
        $querier = $searchEngine
            ->querier()
            ->setQuery($query);
        try {
            $response = $querier->query();
        } catch (QuerierException $e) {
            $message = new PsrMessage(
                "Query error: {message}\nQuery: {json_query}", // @translate
                ['message' => $e->getMessage(), 'json_query' => json_encode($query->jsonSerialize(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)]
            );
            // The details are logged only: the visitor gets a generic message,
            // without the error of the engine and the full query.
            $logger->err($message->getMessage(), $message->getContext());
            return $response
                ->setIsSuccess(false)
                ->setMessage($translator->translate('An error occurred.')); // @translate
        }

        // Order facet according to settings of the search page.
        if ($hasFacets) {
            $facetCounts = $response->getFacetCounts();
            $facetCounts = array_intersect_key($facetCounts, $searchConfigSettings['facet']['facets']);
            $response->setFacetCounts($facetCounts);
        }

        return $response
            ->setIsSuccess(true)
            ->setQuery($query);
    }

    /**
     * Normalize the sort options of the index.
     */
    protected function getSortOptions(): array
    {
        $sortFieldsSettings = $this->searchConfig->subSetting('results', 'sort_list', []);
        if (empty($sortFieldsSettings)) {
            return [];
        }
        $engineAdapter = $this->searchConfig->engineAdapter();
        if (empty($engineAdapter)) {
            return [];
        }
        $availableSortFields = $engineAdapter->getAvailableSortFields();
        return array_intersect_key($sortFieldsSettings, $availableSortFields);
    }

    /**
     * Convert the core arguments "property" into filters.
     *
     * Links built by the core or by other modules (Reference, etc.) use the
     * standard query, for example when the item browse page is replaced by a
     * search page.
     */
    protected function convertPropertyToFilter(array $request): array
    {
        if (empty($request['property']) || !is_array($request['property'])) {
            return $request;
        }
        foreach ($request['property'] as $row) {
            if (!is_array($row) || empty($row['property'])) {
                continue;
            }
            foreach ((array) $row['property'] as $field) {
                $request['filter'][] = [
                    'join' => $row['joiner'] ?? 'and',
                    'field' => (string) $field,
                    'type' => $row['type'] ?? 'eq',
                    'val' => $row['text'] ?? '',
                ];
            }
        }
        unset($request['property']);
        return $request;
    }
}
