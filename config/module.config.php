<?php declare(strict_types=1);

namespace AdvancedSearch;

/**
 * The constant is not available during upgrade.
 *
 * @see \AdvancedSearch\Stdlib\SearchResources::FIELD_QUERY['labels']
 * @see \AdvancedSearch\Stdlib\SearchResources::filterTypesDisplayed()
 */
$displayedFilterTypes = [
    'eq', 'in',
    'sw', 'ew',
    'near', 'ma',
    'lt', 'lte', 'gte', 'gt', '<', '≤', '≥', '>',
    'yreq', 'yrgte', 'yrlte', 'yrgt', 'yrlt',
    'res', 'resq', 'lex', 'lres', 'lkq',
    'ex', 'exs', 'exm',
    'dtp', 'tp', 'tpl', 'tpr', 'tpu',
    'dup', 'dupv', 'dupr', 'dupu',
    't', 'l', 'tl',
];

/**
 * The types displayed by default in the sites, simpler than admin side.
 *
 * @see \AdvancedSearch\Stdlib\SearchResources::FIELD_QUERY['default']
 */
$defaultFilterTypes = [
    'eq', 'in',
    'sw', 'ew',
    'lt', 'lte', 'gte', 'gt',
    'yreq', 'yrgte', 'yrlte',
    'ex',
];

$defaultAutosuggestBlacklist = [
    'dcterms:abstract',
    'dcterms:bibliographicCitation',
    'dcterms:description',
    'dcterms:extent',
    'dcterms:tableOfContents',
    'bibo:abstract',
    'bibo:content',
    'curation:data',
    'curation:note',
    'extracttext:extracted_text',
];

return [
    'api_adapters' => [
        'invokables' => [
            'search_configs' => Api\Adapter\SearchConfigAdapter::class,
            'search_engines' => Api\Adapter\SearchEngineAdapter::class,
            'search_suggesters' => Api\Adapter\SearchSuggesterAdapter::class,
        ],
    ],
    'entity_manager' => [
        'functions' => [
            'string' => [
                'advancedsearch_resource_title' => Doctrine\ResourceTitle::class,
            ],
        ],
        'mapping_classes_paths' => [
            dirname(__DIR__) . '/src/Entity',
        ],
        'proxy_paths' => [
            dirname(__DIR__) . '/data/doctrine-proxies',
        ],
    ],
    'service_manager' => [
        'invokables' => [
            Mvc\MvcListeners::class => Mvc\MvcListeners::class,
        ],
        'factories' => [
            'AdvancedSearch\EngineAdapterManager' => Service\EngineAdapter\ManagerFactory::class,
            'AdvancedSearch\FormAdapterManager' => Service\FormAdapter\ManagerFactory::class,
            'AdvancedSearch\SearchResources' => Service\Stdlib\SearchResourcesFactory::class,
        ],
        'delegators' => [
            'Omeka\ApiManager' => [
                __NAMESPACE__ => Service\Delegator\ApiManagerDelegatorFactory::class,
            ],
            'Omeka\FulltextSearch' => [
                __NAMESPACE__ => Service\Delegator\FulltextSearchDelegatorFactory::class,
            ],
        ],
    ],
    'listeners' => [
        Mvc\MvcListeners::class,
    ],
    'view_manager' => [
        'template_path_stack' => [
            dirname(__DIR__) . '/view',
        ],
        // View "search" is kept to simplify migration.
        'controller_map' => [
            Controller\SearchController::class => 'search',
        ],
        'strategies' => [
            'ViewJsonStrategy',
        ],
    ],
    'view_helpers' => [
        'invokables' => [
            'facetActives' => View\Helper\FacetActives::class,
            'facetBatch' => View\Helper\FacetBatch::class,
            'facetCheckboxes' => View\Helper\FacetCheckboxes::class,
            'facetCheckboxesFilter' => View\Helper\FacetCheckboxesFilter::class,
            'facetCheckboxesTree' => View\Helper\FacetCheckboxesTree::class,
            'facetElements' => View\Helper\FacetElements::class,
            'facetLinks' => View\Helper\FacetLinks::class,
            'facetLinksTree' => View\Helper\FacetLinksTree::class,
            'facetRangeDouble' => View\Helper\FacetRangeDouble::class,
            'facetSelect' => View\Helper\FacetSelect::class,
            'facetSelectRange' => View\Helper\FacetSelectRange::class,
            'formMultiText' => Form\View\Helper\FormMultiText::class,
            'formRangeDouble' => Form\View\Helper\FormRangeDouble::class,
            'getSearchConfig' => View\Helper\GetSearchConfig::class,
            'hiddenInputsFromFilteredQuery' => View\Helper\HiddenInputsFromFilteredQuery::class,
            'searchFilters' => View\Helper\SearchFilters::class,
            'searchingFilters' => View\Helper\SearchingFilters::class,
            'searchQuickReplacement' => View\Helper\SearchQuickReplacement::class,
            'searchingForm' => View\Helper\SearchingForm::class,
            'searchingUrl' => View\Helper\SearchingUrl::class,
            'searchingValue' => View\Helper\SearchingValue::class,
            'searchPaginationPerPageSelector' => View\Helper\SearchPaginationPerPageSelector::class,
            'searchSortSelector' => View\Helper\SearchSortSelector::class,
            'storeResourceNav' => View\Helper\StoreResourceNav::class,
        ],
        'factories' => [
            'apiSearch' => Service\ViewHelper\ApiSearchFactory::class,
            'apiSearchOne' => Service\ViewHelper\ApiSearchOneFactory::class,
            'escapeValueOrGetHtml' => Service\ViewHelper\EscapeValueOrGetHtmlFactory::class,
            'fieldSelect' => Service\ViewHelper\FieldSelectFactory::class,
            'paginationSearch' => Service\ViewHelper\PaginationSearchFactory::class,
            'queryInput' => Service\ViewHelper\QueryInputFactory::class,
            'searchEngineConfirm' => Service\ViewHelper\SearchEngineConfirmFactory::class,
            'searchResources' => Service\ViewHelper\SearchResourcesFactory::class,
            'searchSuggesterConfirm' => Service\ViewHelper\SearchSuggesterConfirmFactory::class,
        ],
        'delegators' => [
            \Omeka\Form\View\Helper\FormQuery::class => [
                Service\ViewHelper\FormQueryDelegatorFactory::class,
            ],
            'Laminas\Form\View\Helper\FormElement' => [
                Service\Delegator\FormElementDelegatorFactory::class,
            ],
            \Omeka\View\Helper\UserBar::class => [
                Service\ViewHelper\UserBarDelegatorFactory::class,
            ],
        ],
        'aliases' => [
            // Deprecated.
            'searchConfigCurrent' => View\Helper\GetSearchConfig::class,
        ],
    ],
    'block_layouts' => [
        'invokables' => [
            'searchingForm' => Site\BlockLayout\SearchingForm::class,
        ],
    ],
    'resource_page_block_layouts' => [
        'invokables' => [
            'searchingForm' => Site\ResourcePageBlockLayout\SearchingForm::class,
            'resourceNav' => Site\ResourcePageBlockLayout\ResourceNav::class,
        ],
    ],
    'block_templates' => [
        'browsePreview' => [
            'browse-preview-resource-nav' => 'Advanced Search: Browse preview with resource navigation', // @translate
        ],
    ],
    'form_elements' => [
        'invokables' => [
            Form\Element\MultiText::class => Form\Element\MultiText::class,
            Form\Element\TextExact::class => Form\Element\TextExact::class,
        ],
        'factories' => [
            Form\Admin\SearchConfigConfigureForm::class => Service\Form\SearchConfigConfigureFormFactory::class,
            Form\Admin\SearchConfigFacetFieldset::class => \Common\Service\Form\GenericFormFactory::class,
            Form\Admin\SearchConfigFilterFieldset::class => \Common\Service\Form\GenericFormFactory::class,
            Form\Admin\SearchConfigSettingsFieldset::class => Service\Form\SearchConfigSettingsFieldsetFactory::class,
            Form\Admin\SearchConfigSitesFieldset::class => Service\Form\SearchConfigSitesFieldsetFactory::class,
            Form\Admin\SearchConfigForm::class => Service\Form\SearchConfigFormFactory::class,
            Form\Admin\SearchConfigImportForm::class => \Common\Service\Form\GenericFormFactory::class,
            Form\Admin\SearchEngineConfigureForm::class => \Common\Service\Form\GenericFormFactory::class,
            Form\Admin\SearchEngineForm::class => Service\Form\SearchEngineFormFactory::class,
            Form\Admin\SearchSuggesterForm::class => Service\Form\SearchSuggesterFormFactory::class,
            Form\Element\FieldSelect::class => Service\Form\Element\FieldSelectFactory::class,
            Form\Element\SearchConfigSelect::class => Service\Form\Element\SearchConfigSelectFactory::class,
            Form\SearchFilter\Advanced::class => Service\Form\SearchFilterAdvancedFactory::class,
            Form\MainSearchForm::class => Service\Form\MainSearchFormFactory::class,
            Form\SearchingFormFieldset::class => Service\Form\SearchingFormFieldsetFactory::class,
            Form\SettingsFieldset::class => Service\Form\SettingsFieldsetFactory::class,
            Form\SiteSettingsFieldset::class => Service\Form\SiteSettingsFieldsetFactory::class,
            // These three elements are overridden from core in order to be able to fix prepend value "0".
            Form\Element\ItemSetSelect::class => Service\Form\Element\ItemSetSelectFactory::class,
            Form\Element\ResourceTemplateSelect::class => Service\Form\Element\ResourceTemplateSelectFactory::class,
            Form\Element\SiteSelect::class => Service\Form\Element\SiteSelectFactory::class,
        ],
        'aliases' => [
            \Omeka\Form\Element\ItemSetSelect::class => Form\Element\ItemSetSelect::class,
            \Omeka\Form\Element\ResourceTemplateSelect::class => Form\Element\ResourceTemplateSelect::class,
            \Omeka\Form\Element\SiteSelect::class => Form\Element\SiteSelect::class,
        ],
    ],
    'navigation_links' => [
        'invokables' => [
            'searchingPage' => Site\Navigation\Link\SearchingPage::class,
        ],
    ],
    'controllers' => [
        'invokables' => [
            Controller\Admin\IndexController::class => Controller\Admin\IndexController::class,
            Controller\ResourceNavController::class => Controller\ResourceNavController::class,
            Controller\SearchController::class => Controller\SearchController::class,
        ],
        'factories' => [
            Controller\Admin\SearchConfigController::class => Service\Controller\Admin\SearchConfigControllerFactory::class,
            Controller\Admin\SearchEngineController::class => Service\Controller\Admin\SearchEngineControllerFactory::class,
            Controller\Admin\SearchSuggesterController::class => Service\Controller\Admin\SearchSuggesterControllerFactory::class,
        ],
    ],
    'controller_plugins' => [
        'factories' => [
            'apiSearch' => Service\ControllerPlugin\ApiSearchFactory::class,
            'apiSearchOne' => Service\ControllerPlugin\ApiSearchOneFactory::class,
            'listJobStatusesByIds' => Service\ControllerPlugin\ListJobStatusesByIdsFactory::class,
            'searchResources' => Service\ControllerPlugin\SearchResourcesFactory::class,
        ],
    ],
    'router' => [
        'routes' => [
            'site' => [
                'child_routes' => [
                    // Render the block "resourceNav" for the context of the
                    // browser. See asset/js/browse-context.js.
                    'resource-nav' => [
                        'type' => \Laminas\Router\Http\Segment::class,
                        'options' => [
                            'route' => '/resource-nav/:id',
                            'constraints' => [
                                'id' => '\d+',
                            ],
                            'defaults' => [
                                '__NAMESPACE__' => 'AdvancedSearch\Controller',
                                'controller' => Controller\ResourceNavController::class,
                                'action' => 'index',
                            ],
                        ],
                    ],
                ],
            ],
            // TODO Include site routes here, not during bootstrap.
            'admin' => [
                'child_routes' => [
                    'search-manager' => [
                        'type' => \Laminas\Router\Http\Literal::class,
                        'options' => [
                            'route' => '/search-manager',
                            'defaults' => [
                                '__NAMESPACE__' => 'AdvancedSearch\Controller\Admin',
                                'controller' => Controller\Admin\IndexController::class,
                                'action' => 'browse',
                            ],
                        ],
                        'may_terminate' => true,
                        'child_routes' => [
                            'engine' => [
                                'type' => \Laminas\Router\Http\Segment::class,
                                'options' => [
                                    'route' => '/engine/:action',
                                    'constraints' => [
                                        'action' => '[a-zA-Z][a-zA-Z0-9_-]*',
                                    ],
                                    'defaults' => [
                                        '__NAMESPACE__' => 'AdvancedSearch\Controller\Admin',
                                        'controller' => Controller\Admin\SearchEngineController::class,
                                    ],
                                ],
                            ],
                            'engine-id' => [
                                'type' => \Laminas\Router\Http\Segment::class,
                                'options' => [
                                    'route' => '/engine/:id[/:action]',
                                    'constraints' => [
                                        'id' => '\d+',
                                        'action' => '[a-zA-Z][a-zA-Z0-9_-]*',
                                    ],
                                    'defaults' => [
                                        '__NAMESPACE__' => 'AdvancedSearch\Controller\Admin',
                                        'controller' => Controller\Admin\SearchEngineController::class,
                                        'action' => 'show',
                                    ],
                                ],
                            ],
                            'config' => [
                                'type' => \Laminas\Router\Http\Segment::class,
                                'options' => [
                                    'route' => '/config/:action',
                                    'constraints' => [
                                        'action' => '[a-zA-Z][a-zA-Z0-9_-]*',
                                    ],
                                    'defaults' => [
                                        '__NAMESPACE__' => 'AdvancedSearch\Controller\Admin',
                                        'controller' => Controller\Admin\SearchConfigController::class,
                                    ],
                                ],
                            ],
                            'config-id' => [
                                'type' => \Laminas\Router\Http\Segment::class,
                                'options' => [
                                    'route' => '/config/:id[/:action]',
                                    'constraints' => [
                                        'id' => '\d+',
                                        'action' => '[a-zA-Z][a-zA-Z0-9_-]*',
                                    ],
                                    'defaults' => [
                                        '__NAMESPACE__' => 'AdvancedSearch\Controller\Admin',
                                        'controller' => Controller\Admin\SearchConfigController::class,
                                        'action' => 'show',
                                    ],
                                ],
                            ],
                            'suggester' => [
                                'type' => \Laminas\Router\Http\Segment::class,
                                'options' => [
                                    'route' => '/suggester/:action',
                                    'constraints' => [
                                        'action' => '[a-zA-Z][a-zA-Z0-9_-]*',
                                    ],
                                    'defaults' => [
                                        '__NAMESPACE__' => 'AdvancedSearch\Controller\Admin',
                                        'controller' => Controller\Admin\SearchSuggesterController::class,
                                    ],
                                ],
                            ],
                            'suggester-id' => [
                                'type' => \Laminas\Router\Http\Segment::class,
                                'options' => [
                                    'route' => '/suggester/:id[/:action]',
                                    'constraints' => [
                                        'id' => '\d+',
                                        'action' => '[a-zA-Z][a-zA-Z0-9_-]*',
                                    ],
                                    'defaults' => [
                                        '__NAMESPACE__' => 'AdvancedSearch\Controller\Admin',
                                        'controller' => Controller\Admin\SearchSuggesterController::class,
                                        'action' => 'show',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
    'translator' => [
        'translation_file_patterns' => [
            [
                'type' => 'gettext',
                'base_dir' => dirname(__DIR__) . '/language',
                'pattern' => '%s.mo',
                'text_domain' => null,
            ],
        ],
    ],
    'navigation' => [
        'AdminModule' => [
            'advanced-search' => [
                'label' => 'Search manager', // @translate
                'route' => 'admin/search-manager',
                'resource' => Controller\Admin\IndexController::class,
                'privilege' => 'browse',
                'class' => 'o-icon-search',
                'pages' => [
                    [
                        'route' => 'admin/search-manager/engine',
                        'visible' => false,
                        'pages' => [
                            [
                                'route' => 'admin/search-manager/engine-id',
                                'visible' => false,
                            ],
                        ],
                    ],
                    [
                        'route' => 'admin/search-manager/config',
                        'visible' => false,
                        'pages' => [
                            [
                                'route' => 'admin/search-manager/config-id',
                                'visible' => false,
                            ],
                        ],
                    ],
                    [
                        'route' => 'admin/search-manager/suggester',
                        'visible' => false,
                        'pages' => [
                            [
                                'route' => 'admin/search-manager/suggester-id',
                                'visible' => false,
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
    'assets' => [
        // Override internals assets. Only for Omeka assets: modules can use another filename.
        'internals' => [
            'js/global.js' => 'AdvancedSearch',
            'js/query-form.js' => 'AdvancedSearch',
        ],
    ],
    'js_translate_strings' => [
        'Advanced search', // @translate
        'Automatic mapping of empty values', // @translate
        'Available', // @translate
        'Collapse all', // @translate
        'Enabled', // @translate
        'Expand all', // @translate
        'Find', // @translate
        'Find resources…', // @translate
        'Processing…', // @translate
        'Search', // @translate
        'See less', // @translate
        'See more', // @translate
        'Try to map automatically the metadata and the properties that are not mapped yet with the fields of the index', // @translate
        '[Edit below]', // @translate
        // Numeric data types used in the labels of sort fields.
        'duration', // @translate
        'integer', // @translate
        'interval', // @translate
        'timestamp', // @translate
    ],
    'advanced_search_engine_adapters' => [
        'factories' => [
            'internal' => Service\EngineAdapter\InternalFactory::class,
        ],
    ],
    'advanced_search_form_adapters' => [
        'invokables' => [
            'main' => FormAdapter\MainFormAdapter::class,
        ],
        'factories' => [
        ],
    ],
    'advancedsearch' => [
        'settings' => [
            'advancedsearch_search_fields' => [
                // Any resource type.
                'common/advanced-search/sort',
                'common/advanced-search/fulltext',
                'common/advanced-search/properties',
                'common/advanced-search/filters',
                'common/advanced-search/resource-class',
                'common/advanced-search/resource-template',
                // Items.
                'common/advanced-search/item-sets',
                'common/advanced-search/site',
                'common/advanced-search/has-media',
                'common/advanced-search/media-types',
                // Media
                'common/advanced-search/media-type',
                // Item sets.
                // Other common.
                'common/advanced-search/owner',
                'common/advanced-search/visibility-radio',
                'common/advanced-search/ids',
                // Modules.
                'common/advanced-search/item-set-is-dynamic',
                'common/advanced-search/data-type-geography',
                'common/numeric-data-types-advanced-search',
            ],
            'advancedsearch_filter_types' => $displayedFilterTypes,
            'advancedsearch_filter_value_autosuggest_whitelist' => ['all'],
            'advancedsearch_filter_value_autosuggest_blacklist' => $defaultAutosuggestBlacklist,
            'advancedsearch_filter_joiner_not' => true,
            'advancedsearch_fulltextsearch_alto' => false,
            'advancedsearch_main_config' => 1,
            'advancedsearch_admin_config' => null,
            'advancedsearch_main_config_replace_quick' => false,
            'advancedsearch_main_config_advanced_link' => 'dialog',
            'advancedsearch_api_config' => '',
            'advancedsearch_sort_alphabets' => [],
            'advancedsearch_sort_ignore' => '',
            'advancedsearch_engine_fallback' => false,
            // Hidden value, storing the last failure of each external engine.
            'advancedsearch_engine_fallback_last' => [],
            // Hidden value.
            'advancedsearch_all_configs' => [1 => 'find'],
            'advancedsearch_cron_index' => false,
            // Hidden value, storing last processed cron time.
            'advancedsearch_cron_last' => null,
        ],
        'site_settings' => [
            // See the full list below.
            'advancedsearch_search_fields' => [
                // Any resource type.
                'common/advanced-search/sort',
                'common/advanced-search/fulltext',
                // 'common/advanced-search/properties',
                'common/advanced-search/filters',
                'common/advanced-search/resource-class',
                // Items.
                'common/advanced-search/item-sets',
                'common/advanced-search/has-media',
                'common/advanced-search/media-types',
                // Media
                'common/advanced-search/media-type',
                // Item sets.
                // Other common.
                'common/advanced-search/resource-template-restrict',
                'common/advanced-search/ids',
                // Modules.
                'common/advanced-search/data-type-geography',
                'common/numeric-data-types-advanced-search',
            ],
            'advancedsearch_filter_types' => $defaultFilterTypes,
            'advancedsearch_filter_value_autosuggest_whitelist' => ['all'],
            'advancedsearch_filter_value_autosuggest_blacklist' => $defaultAutosuggestBlacklist,
            'advancedsearch_filter_joiner_not' => true,
            'advancedsearch_configs' => [1],
            'advancedsearch_main_config' => 1,
            'advancedsearch_main_config_replace_quick' => false,
            'advancedsearch_main_config_advanced_link' => 'dialog',
            'advancedsearch_items_config' => 1,
            'advancedsearch_items_template_form' => null,
            'advancedsearch_media_config' => 1,
            'advancedsearch_media_template_form' => null,
            'advancedsearch_item_sets_config' => 1,
            'advancedsearch_item_sets_template_form' => null,
            'advancedsearch_item_sets_scope' => 0,
            'advancedsearch_item_sets_browse_config' => '',
            'advancedsearch_item_sets_browse_page' => '',
            'advancedsearch_items_browse_config' => '',
            'advancedsearch_resource_nav_types' => [
                'search',
                'collection',
                'selection',
                'series',
                'featured',
            ],
            'advancedsearch_resource_nav_limit' => 25,
            'advancedsearch_resource_nav_fallback_item_set' => '',
            'advancedsearch_resource_nav_display' => [
                'type_label',
                'context_label',
                'position',
            ],
            // Hidden options.
            // This option is a merge of the previous ones for simplicity.
            'advancedsearch_item_sets_redirects' => ['default' => 'browse'],
            // The old options are not removed for now for compatibility with old themes (search, links).
        ],
        'block_settings' => [
            'searchingForm' => [
                'search_config' => null,
                'display_results' => true,
                'properties' => [],
                'autoscroll' => false,
                'query' => [],
                'query_filter' => [],
                'link' => '',
            ],
        ],
        // This list of templates for advanced search form comes from view/common/advanced-search.
        // The partials that are not set in merged Config (included config/local.config.php)
        // are not managed by this module. Other modules can complete it.
        // The keys "admin_site" and "default_site" mean available on admin or
        // site by default. Any partial can be displayed.
        'search_fields' => [
            // Any resource type.
            'common/advanced-search/sort' => [
                'label' => 'Sort', // @translate
            ],
            'common/advanced-search/sort-improved' => [
                'module' => 'AdvancedSearch',
                'label' => 'Sort *', // @translate
                'default_admin' => false,
                'default_site' => false,
                'improve' => 'common/advanced-search/sort',
            ],
            'common/advanced-search/fulltext' => [
                'label' => 'Full text', // @translate
            ],
            'common/advanced-search/properties' => [
                'label' => 'Properties', // @translate
            ],
            /*
            'common/advanced-search/properties-improved' => [
                'module' => 'AdvancedSearch',
                'label' => 'Properties *', // @translate
                'default_admin' => false,
                'default_site' => false,
                'improve' => 'common/advanced-search/properties',
            ],
            */
            'common/advanced-search/filters' => [
                'module' => 'AdvancedSearch',
                'label' => 'Filters', // @translate
            ],
            'common/advanced-search/resource-class' => [
                'label' => 'Classes', // @translate
            ],
            'common/advanced-search/resource-class-improved' => [
                'module' => 'AdvancedSearch',
                'label' => 'Classes *', // @translate
                'default_admin' => false,
                'default_site' => false,
                'improve' => 'common/advanced-search/resource-class',
            ],
            'common/advanced-search/resource-template' => [
                'label' => 'Templates', // @translate
                'default_site' => false,
            ],
            'common/advanced-search/resource-template-improved' => [
                'module' => 'AdvancedSearch',
                'label' => 'Templates *', // @translate
                'default_admin' => false,
                'default_site' => false,
                'improve' => 'common/advanced-search/resource-template',
            ],
            // Warning: this partial is managed separately by a core option.
            'common/advanced-search/resource-template-restrict' => [
                'label' => 'Templates (specific option "restricted")', // @translate
                'default_admin' => false,
                'default_site' => false,
            ],

            // Items.
            'common/advanced-search/item-sets' => [
                'label' => 'Item sets', // @translate
                'resource_type' => ['items'],
            ],
            'common/advanced-search/item-sets-improved' => [
                'module' => 'AdvancedSearch',
                'label' => 'Item sets *', // @translate
                'resource_type' => ['items'],
                'default_site' => false,
                'improve' => 'common/advanced-search/item-sets',
            ],
            'common/advanced-search/site' => [
                'label' => 'default_site', // @translate
                'resource_type' => ['items', 'item_sets'],
                'default_site' => false,
            ],
            'common/advanced-search/site-improved' => [
                'module' => 'AdvancedSearch',
                'label' => 'Site *', // @translate
                'resource_type' => ['items', 'item_sets'],
                'default_admin' => false,
                'default_site' => false,
                'improve' => 'common/advanced-search/site',
            ],
            'common/advanced-search/has-media' => [
                'label' => 'Has media (select)', // @translate
                'resource_type' => ['items'],
                'default_admin' => false,
                'default_site' => false,
            ],
            'common/advanced-search/has-media-radio' => [
                'module' => 'AdvancedSearch',
                'label' => 'Has media (radio)', // @translate
                'resource_type' => ['items'],
            ],
            'common/advanced-search/media-types' => [
                'module' => 'AdvancedSearch',
                'label' => 'Media types', // @translate
                'resource_type' => ['items'],
            ],

            // Medias.
            'common/advanced-search/media-type' => [
                'label' => 'Media type (single)', // @translate
                'resource_type' => ['media'],
            ],
            'common/advanced-search/media-type-improved' => [
                'module' => 'AdvancedSearch',
                'label' => 'Media types *', // @translate
                'resource_type' => ['media'],
                'default_admin' => false,
                'default_site' => false,
                'improve' => 'common/advanced-search/media-type',
            ],

            // Item sets.

            // Other common.
            'common/advanced-search/owner' => [
                'label' => 'Owner', // @translate
                'default_site' => false,
            ],
            'common/advanced-search/owner-improved' => [
                'module' => 'AdvancedSearch',
                'label' => 'Owner *', // @translate
                'default_admin' => false,
                'default_site' => false,
                'improve' => 'common/advanced-search/owner',
            ],
            // Visibility filter was included in Omeka S v4.0.
            'common/advanced-search/visibility' => [
                'label' => 'Visibility (select)', // @translate
                'default_admin' => false,
                'default_site' => false,
            ],
            'common/advanced-search/visibility-radio' => [
                'module' => 'AdvancedSearch',
                'label' => 'Visibility (radio)', // @translate
                'default_site' => false,
            ],
            'common/advanced-search/ids' => [
                'label' => 'Id', // @translate
            ],

            // Common for this module.
            'common/advanced-search/date-time' => [
                'module' => 'AdvancedSearch',
                'label' => 'Date time', // @translate
                'default_site' => false,
            ],
            'common/advanced-search/has-original' => [
                'module' => 'AdvancedSearch',
                'label' => 'Has original file', // @translate
                'default_site' => false,
            ],
            'common/advanced-search/has-thumbnails' => [
                'module' => 'AdvancedSearch',
                'label' => 'Has thumbnails', // @translate
                'default_site' => false,
            ],
            'common/advanced-search/has-asset' => [
                'module' => 'AdvancedSearch',
                'label' => 'Has asset as thumbnail', // @translate
                'default_site' => false,
            ],
            'common/advanced-search/asset' => [
                'module' => 'AdvancedSearch',
                'label' => 'Has a specific asset', // @translate
                'default_site' => false,
            ],

            // From module Access.
            'common/advanced-search/access' => [
                'module' => 'Access',
                'label' => 'Access', // @translate
                'resource_type' => ['item_sets', 'items', 'media'],
                'default_admin' => true,
                'default_site' => false,
            ],

            // From module Data Type EDTF.
            'common/data-type-edtf-advanced-search' => [
                'module' => 'DataTypeEdtf',
                'label' => 'Extended date time format', // @translate
                'resource_type' => ['item_sets', 'items', 'media'],
            ],

            // From module Data Type Geometry.
            'common/advanced-search/data-type-geography' => [
                'module' => 'DataTypeGeometry',
                'label' => 'Geography', // @translate
            ],

            // From module Dynamic Item Sets.
            'common/advanced-search/item-set-is-dynamic' => [
                'module' => 'Dynamic Item Sets',
                'label' => 'Is dynamic item set', // @translate
                'default_site' => false,
                'resource_type' => ['item_sets'],
            ],

            // From module Folksonomy.
            'common/tag-advanced-search' => [
                'module' => 'Folksonomy',
                'label' => 'Tags', // @translate
                'resource_type' => ['items', 'item_sets', 'media'],
            ],

            // From module Numeric Data Type.
            // The partial is used only in search items, but data are available
            // anywhere.
            'common/numeric-data-types-advanced-search' => [
                'module' => 'NumericDataTypes',
                'label' => 'Numeric', // @translate
                'resource_type' => ['items'],
            ],

            // From module Oai-Pmh Harvester.
            'common/advanced-search/harvests' => [
                'module' => 'OaiPmhHarvester',
                'label' => 'OAI-PMH harvests', // @translate
                'resource_type' => ['items'],
                'default_admin' => true,
                'default_site' => false,
            ],

            // From module Selection.
            'common/advanced-search/selections' => [
                'module' => 'Selection',
                'label' => 'Selections', // @translate
                'resource_type' => ['item_sets', 'items', 'media'],
                'default_admin' => true,
                'default_site' => false,
            ],

            // From module 🖒.
            'common/advanced-search/🖒' => [
                'module' => '🖒',
                'label' => '🖒', // @translate
                'resource_type' => ['item_sets', 'items', 'media'],
                'default_admin' => true,
                'default_site' => true,
            ],
        ],
    ],
    // Cron tasks registered with the EasyAdmin/Cron module.
    'cron_tasks' => [
        'search_index' => [
            'label' => 'Reindex search engines', // @translate
            'module' => 'AdvancedSearch',
            'task_type' => 'job',
            'frequencies' => ['hourly', 'daily', 'weekly'],
            'default_frequency' => 'daily',
        ],
    ],
    // Rules of the background jobs for the module Job Queue, used only when it
    // is installed: merge the jobs dispatched again before they start and limit
    // the number of heavy jobs running at the same time.
    'jobqueue' => [
        'jobs' => [
            'AdvancedSearch\Job\IndexSearch' => [
                'group' => 'index',
                'group_all' => 'default',
                'merge' => ['resource_ids'],
            ],
        ],
    ],
];
