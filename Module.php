<?php declare(strict_types=1);

/**
 * Advanced Search
 *
 * Improve search with new fields, auto-suggest, filters, facets, specific pages, etc.
 *
 * @copyright BibLibre, 2016-2017
 * @copyright Daniel Berthereau, 2017-2026
 * @license http://www.cecill.info/licences/Licence_CeCILL_V2.1-en.txt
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
namespace AdvancedSearch;

// Common may be installed but not registered in autoloader, in particular
// during upgrade. So dynamically register all classes of the module.
if (!defined('COMMON_PSR4_FALLBACK')) {
    foreach ([
        OMEKA_PATH . '/modules/Common/src',
        OMEKA_PATH . '/composer-addons/modules/Common/src',
        dirname(__DIR__) . '/Common/src',
    ] as $commonSrc) {
        if (file_exists($commonSrc . '/TraitModule.php')) {
            define('COMMON_PSR4_FALLBACK', $commonSrc);
            spl_autoload_register(static function ($class): void {
                if (str_starts_with($class, 'Common\\')) {
                    $file = COMMON_PSR4_FALLBACK . '/' . strtr(substr($class, 7), '\\', '/') . '.php';
                    if (file_exists($file)) {
                        require_once $file;
                    }
                }
            });
            break;
        }
    }
}

use AdvancedSearch\Api\Representation\SearchEngineRepresentation;
use Common\Stdlib\PsrMessage;
use Common\TraitModule;
use Laminas\EventManager\Event;
use Laminas\EventManager\SharedEventManagerInterface;
use Laminas\Mvc\MvcEvent;
use Omeka\Module\AbstractModule;

class Module extends AbstractModule
{
    use TraitModule;

    const NAMESPACE = __NAMESPACE__;

    /**
     * @var bool
     */
    protected $isBatchUpdate;

    /**
     * Cache of indexable search engine ids by resource type for the request.
     *
     * @var array<string, int[]>
     */
    protected $indexableSearchEngineIds = [];

    public function getServiceConfig(): array
    {
        // During upgrade of Common, the service EasyMeta is not available.
        // So load it in any case, else the module AdvancedSearch should be
        // disabled directly in database or filesystem to fix upgrade.
        // It allows to finish the upgrade.
        // Similarly, protect navigation against missing routes during upgrade.
        $config = $this->getNavigationProtectionServiceConfig();

        // The autoloader is checked first: it uses the directory of Common set
        // by Omeka, while the directory of this module may be a symbolic link,
        // so another copy of Common would be loaded.
        if (!class_exists('Common\Stdlib\EasyMeta')) {
            require_once dirname(__DIR__) . '/Common/src/Stdlib/EasyMeta.php';
            require_once dirname(__DIR__) . '/Common/src/Service/Stdlib/EasyMetaFactory.php';
        }
        $config['factories']['Common\EasyMeta'] = \Common\Service\Stdlib\EasyMetaFactory::class;

        return $config;
    }

    public function onBootstrap(MvcEvent $event): void
    {
        parent::onBootstrap($event);

        $this->addAclRules();
        $this->addRoutes();
    }

    protected function preInstall(): void
    {
        $services = $this->getServiceLocator();
        $translator = $services->get('MvcTranslator');

        $errors = [];

        if (PHP_VERSION_ID < 80100) {
            $errors[] = (string) new \Omeka\Stdlib\Message(
                $translator->translate('The module %1$s requires PHP %2$s or later.'), // @translate
                'AdvancedSearch', '8.1'
            );
        }

        if (!method_exists($this, 'checkModuleActiveVersion') || !$this->checkModuleActiveVersion('Common', '3.4.97')) {
            $errors[] = (string) new \Omeka\Stdlib\Message(
                $translator->translate('The module %1$s should be upgraded to version %2$s or later.'), // @translate
                'Common', '3.4.97'
            );
        }

        if ($errors) {
            throw new \Omeka\Module\Exception\ModuleCannotInstallException(implode("\n", $errors));
        }
    }

    /**
     * Check if a module is installed, active or not.
     *
     * The module manager returns a module for any directory it finds, so the
     * sole presence of a module says nothing: an archive that was unzipped and
     * never installed, or a module with a broken ini, is returned like an
     * installed one. Only the state tells that the module was really installed,
     * so that its tables, its settings and its data are there, whether it is
     * currently enabled or not.
     *
     * @todo Remove this method once Common 3.4.91, that provides it, is required.
     */
    protected function isModuleInstalled(string $module): bool
    {
        /** @var \Omeka\Module\Manager $moduleManager */
        $moduleManager = $this->getServiceLocator()->get('Omeka\ModuleManager');
        $module = $moduleManager->getModule($module);
        return $module
            && in_array($module->getState(), [
                \Omeka\Module\Manager::STATE_ACTIVE,
                \Omeka\Module\Manager::STATE_NOT_ACTIVE,
                \Omeka\Module\Manager::STATE_NEEDS_UPGRADE,
            ], true);
    }

    protected function postInstall(): void
    {
        $services = $this->getServiceLocator();
        /** @var \Omeka\Module\Manager $moduleManager */
        $moduleManager = $services->get('Omeka\ModuleManager');
        $messenger = $services->get('ControllerPluginManager')->get('messenger');

        if (!$this->isModuleActive('Reference')) {
            $messenger->addWarning('The module Reference is required to use the facets with the default internal adapter, but not for the Solr adapter.'); // @translate
        } elseif (!$this->isModuleVersionAtLeast('Reference', '3.4.58')) {
            $messenger->addWarning(new PsrMessage(
                'The module {module} should be upgraded to version {version} or later.', // @translate
                ['module' => 'Reference', 'version' => '3.4.58']
            ));
        }

        // The module is automatically disabled when Search is uninstalled.
        $module = $moduleManager->getModule('SearchSolr');
        if ($module && in_array($module->getState(), [
            \Omeka\Module\Manager::STATE_ACTIVE,
            \Omeka\Module\Manager::STATE_NOT_ACTIVE,
            \Omeka\Module\Manager::STATE_NEEDS_UPGRADE,
        ])) {
            $version = $module->getIni('version');
            if (version_compare($version, '3.5.62', '<')) {
                $messenger->addWarning(new PsrMessage(
                    'The module {module} should be upgraded to version {version} or later.', // @translate
                    ['module' => 'SearchSolr', 'version' => '3.5.62']
                ));
            } elseif ($module->getState() !== \Omeka\Module\Manager::STATE_ACTIVE) {
                $messenger->addNotice(new PsrMessage(
                    'The module {module} can be reenabled.', // @translate
                    ['module' => 'SearchSolr']
                ));
            }
        }

        $this->installResources();
    }

    public function attachListeners(SharedEventManagerInterface $sharedEventManager): void
    {
        // Handle cron reindexation: use EasyAdmin/Cron module if available,
        // otherwise run independently via view.layout trigger.
        if (class_exists('EasyAdmin\Job\CronTasks', false)
            || class_exists('Cron\Job\CronTasks', false)
        ) {
            $sharedEventManager->attach(
                \EasyAdmin\Job\CronTasks::class,
                'easyadmin.cron.execute',
                [$this, 'handleCronExecute']
            );
        } else {
            // Handle cron reindexation independently when EasyAdmin/Cron
            // module is not installed. Triggered on admin page load.
            $sharedEventManager->attach(
                '*',
                'view.layout',
                [$this, 'handleCron']
            );
        }

        $sharedEventManager->attach(
            '*',
            'view.layout',
            [$this, 'addHeaders']
        );

        // Warn the administrators when an external engine is unavailable.
        $controllers = [
            Controller\Admin\IndexController::class,
            Controller\Admin\SearchConfigController::class,
            Controller\Admin\SearchEngineController::class,
            Controller\Admin\SearchSuggesterController::class,
            'SearchSolr\Controller\Admin\CoreController',
        ];
        foreach ($controllers as $controller) {
            $sharedEventManager->attach(
                $controller,
                MvcEvent::EVENT_DISPATCH,
                [$this, 'warnEngineFailures'],
                10
            );
        }

        /** @see \AdvancedSearch\Api\ManagerDelegator::search() */
        $adapters = [
            \Omeka\Api\Adapter\ItemAdapter::class,
            \Omeka\Api\Adapter\ItemSetAdapter::class,
            \Omeka\Api\Adapter\MediaAdapter::class,
            \Omeka\Api\Adapter\ResourceAdapter::class,
            // Annotation is not supported any more for now, but all features
            // are included directly inside the module.
            // \Annotate\Api\Adapter\AnnotationAdapter::class,
            // \Generateur\Api\Adapter\GenerationAdapter::class,
        ];
        foreach ($adapters as $adapter) {
            // Improve search by property: remove properties from query, process
            // normally, then process properties normally in api.search.query.
            // This process is required because it is not possible to override
            // the method buildPropertyQuery() in AbstractResourceEntityAdapter.
            // The point is the same to search resource without template, class,
            // item set, site and owner.
            // Because this event does not apply when initialize = false, the
            // api manager has a delegator that does the same.
            // TODO Use a single event but with another priority?
            $sharedEventManager->attach(
                $adapter,
                'api.search.pre',
                [$this, 'startOverrideQuery'],
                // Let any other module, except core, to search properties.
                -200
            );
            // Add the search query filters for resources.
            $sharedEventManager->attach(
                $adapter,
                'api.search.query',
                [$this, 'endOverrideQuery'],
                // Process before any other module in order to reset query.
                +200
            );
            // Sort by values after all filters. The count is fixed by the api
            // manager delegator.
            $sharedEventManager->attach(
                $adapter,
                'api.search.query',
                [$this, 'sortQueryByValues'],
                -10000
            );
        }

        // Manage exception for full text search with resource adapter.
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ResourceAdapter::class,
            'api.search.query',
            [$this, 'overrideQueryResourceFullText'],
            // Process after Omeka\Module.
            -10
        );

        $sharedEventManager->attach(
            \Omeka\Form\Element\PropertySelect::class,
            'form.vocab_member_select.query',
            [$this, 'onFormVocabMemberSelectQuery']
        );
        $sharedEventManager->attach(
            \Omeka\Form\Element\ResourceClassSelect::class,
            'form.vocab_member_select.query',
            [$this, 'onFormVocabMemberSelectQuery']
        );

        $controllers = [
            'Omeka\Controller\Admin\Item',
            'Omeka\Controller\Admin\ItemSet',
            'Omeka\Controller\Admin\Media',
            'Omeka\Controller\Admin\Query',
            'Omeka\Controller\Site\Item',
            'Omeka\Controller\Site\ItemSet',
            'Omeka\Controller\Site\Media',
            // TODO Add user.
        ];
        foreach ($controllers as $controller) {
            // Specify fields to filter from the advanced search form.
            // Let other modules append partial first.
            $sharedEventManager->attach(
                $controller,
                'view.advanced_search',
                [$this, 'handleViewAdvancedSearch'],
                -100
            );
        }

        // The search pages use the core process to display used filters.
        $sharedEventManager->attach(
            \AdvancedSearch\Controller\SearchController::class,
            'view.search.filters',
            [$this, 'filterSearchFilters']
        );

        // Append json-ld when enabled.
        $sharedEventManager->attach(
            \AdvancedSearch\Controller\SearchController::class,
            'view.browse.after',
            [$this, 'appendBrowseAfter']
        );

        // Store the last browse context in session for prev/next navigation
        // on the item page via the resource page block "resourceNav".
        $sharedEventManager->attach(
            \AdvancedSearch\Controller\SearchController::class,
            'view.browse.after',
            [$this, 'storeResourceNavFromSearch']
        );
        $sharedEventManager->attach(
            \Omeka\Controller\Site\Item::class,
            'view.browse.after',
            [$this, 'storeResourceNavFromBrowse']
        );
        if (class_exists(\Selection\Controller\Site\SelectionController::class, false)) {
            // Require selection show template to trigger view.browse.after.
            $sharedEventManager->attach(
                \Selection\Controller\Site\SelectionController::class,
                'view.browse.after',
                [$this, 'storeResourceNavFromSelection']
            );
        }

        // Listeners for the indexing of items, item sets and media.
        // Let other modules to update data before indexing.

        // See the fix for issue before 3.4.7 for Omeka < 4.1.
        // Nevertheless, batch process with "remove" or "append" is not indexed.

        // Items.
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ItemAdapter::class,
            'api.create.post',
            [$this, 'updateSearchEngine'],
            -100
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ItemAdapter::class,
            'api.update.post',
            [$this, 'updateSearchEngine'],
            -100
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ItemAdapter::class,
            'api.delete.post',
            [$this, 'updateSearchEngine'],
            -100
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ItemAdapter::class,
            'api.batch_update.pre',
            [$this, 'preBatchUpdateSearchEngine'],
            -100
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ItemAdapter::class,
            'api.batch_update.post',
            [$this, 'postBatchUpdateSearchEngine'],
            -100
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ItemAdapter::class,
            'api.batch_create.post',
            [$this, 'postBatchCreateSearchEngine'],
            -100
        );

        // Item sets.
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ItemSetAdapter::class,
            'api.create.post',
            [$this, 'updateSearchEngine'],
            -100
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ItemSetAdapter::class,
            'api.update.post',
            [$this, 'updateSearchEngine'],
            -100
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ItemSetAdapter::class,
            'api.delete.post',
            [$this, 'updateSearchEngine'],
            -100
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ItemSetAdapter::class,
            'api.batch_update.pre',
            [$this, 'preBatchUpdateSearchEngine'],
            -100
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ItemSetAdapter::class,
            'api.batch_update.post',
            [$this, 'postBatchUpdateSearchEngine'],
            -100
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ItemSetAdapter::class,
            'api.batch_create.post',
            [$this, 'postBatchCreateSearchEngine'],
            -100
        );

        // Medias. A media created with its item has no event, but a media
        // created alone (api, import) has one.
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\MediaAdapter::class,
            'api.create.post',
            [$this, 'updateSearchEngineMedia'],
            -100
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\MediaAdapter::class,
            'api.update.post',
            [$this, 'updateSearchEngineMedia'],
            -100
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\MediaAdapter::class,
            'api.delete.pre',
            [$this, 'preUpdateSearchEngineMedia'],
            -100
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\MediaAdapter::class,
            'api.delete.post',
            [$this, 'updateSearchEngineMedia'],
            -100
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\MediaAdapter::class,
            'api.batch_update.pre',
            [$this, 'preBatchUpdateSearchEngine'],
            -100
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\MediaAdapter::class,
            'api.batch_update.post',
            [$this, 'postBatchUpdateSearchEngine'],
            -100
        );

        // Annotations.
        $sharedEventManager->attach(
            \Annotate\Api\Adapter\AnnotationAdapter::class,
            'api.create.post',
            [$this, 'updateSearchEngine'],
            -100
        );
        $sharedEventManager->attach(
            \Annotate\Api\Adapter\AnnotationAdapter::class,
            'api.update.post',
            [$this, 'updateSearchEngine'],
            -100
        );
        $sharedEventManager->attach(
            \Annotate\Api\Adapter\AnnotationAdapter::class,
            'api.delete.post',
            [$this, 'updateSearchEngine'],
            -100
        );
        $sharedEventManager->attach(
            \Annotate\Api\Adapter\AnnotationAdapter::class,
            'api.batch_update.pre',
            [$this, 'preBatchUpdateSearchEngine'],
            -100
        );
        $sharedEventManager->attach(
            \Annotate\Api\Adapter\AnnotationAdapter::class,
            'api.batch_update.post',
            [$this, 'postBatchUpdateSearchEngine'],
            -100
        );
        $sharedEventManager->attach(
            \Annotate\Api\Adapter\AnnotationAdapter::class,
            'api.batch_create.post',
            [$this, 'postBatchCreateSearchEngine'],
            -100
        );

        // Specific resource types of modules: concepts and digital objects.
        foreach ([
            \Thesaurus\Api\Adapter\ConceptAdapter::class,
            \DigitalObject\Api\Adapter\DigitalObjectAdapter::class,
        ] as $adapter) {
            foreach ([
                'api.create.post' => 'updateSearchEngine',
                'api.update.post' => 'updateSearchEngine',
                'api.delete.post' => 'updateSearchEngine',
                'api.batch_update.pre' => 'preBatchUpdateSearchEngine',
                'api.batch_update.post' => 'postBatchUpdateSearchEngine',
                'api.batch_create.post' => 'postBatchCreateSearchEngine',
            ] as $eventName => $method) {
                $sharedEventManager->attach(
                    $adapter,
                    $eventName,
                    [$this, $method],
                    -100
                );
            }
        }

        // Listeners for sites.

        $sharedEventManager->attach(
            \Omeka\Api\Adapter\SiteAdapter::class,
            'api.create.post',
            [$this, 'addSearchConfigToSite']
        );

        // Keep main setting "advancedsearch_all_configs" in sync with the
        // search_config table without requiring a visit to the search manager.
        $sharedEventManager->attach(
            \AdvancedSearch\Api\Adapter\SearchConfigAdapter::class,
            'api.create.post',
            [$this, 'refreshSearchConfigsList']
        );
        $sharedEventManager->attach(
            \AdvancedSearch\Api\Adapter\SearchConfigAdapter::class,
            'api.update.post',
            [$this, 'refreshSearchConfigsList']
        );
        $sharedEventManager->attach(
            \AdvancedSearch\Api\Adapter\SearchConfigAdapter::class,
            'api.delete.post',
            [$this, 'refreshSearchConfigsList']
        );

        // Listeners for configs.

        $sharedEventManager->attach(
            \Omeka\Form\SettingForm::class,
            'form.add_elements',
            [$this, 'handleMainSettings']
        );
        $sharedEventManager->attach(
            \Omeka\Form\SiteSettingsForm::class,
            'form.add_elements',
            [$this, 'handleSiteSettings']
        );
        $sharedEventManager->attach(
            \Omeka\Form\SiteSettingsForm::class,
            'form.add_input_filters',
            [$this, 'handleSiteSettingsInputFilter']
        );

        // Listeners to close the rest api to non-admin users.

        // The search config and the related resources are needed by the public
        // front-end, so they are readable via the internal api. But they are
        // administrative resources: their settings describe the internal index,
        // the aliases and the hidden filters, so they are not published via the
        // rest api, that is available to anonymous visitors by default.
        foreach ([
            \AdvancedSearch\Api\Adapter\SearchConfigAdapter::class,
            \AdvancedSearch\Api\Adapter\SearchEngineAdapter::class,
            \AdvancedSearch\Api\Adapter\SearchSuggesterAdapter::class,
        ] as $adapter) {
            foreach (['api.search.pre', 'api.read.pre'] as $event) {
                $sharedEventManager->attach($adapter, $event, [$this, 'denyRestApiToNonAdmin']);
            }
        }
    }

    /**
     * Forbid the rest api to non-admin users, but keep the internal api.
     *
     * The check is done on the adapter and not on the controller or the route,
     * because only the adapter throws the exception inside the api action, so
     * the error is rendered as a json 403 and not as a html 500.
     */
    public function denyRestApiToNonAdmin(Event $event): void
    {
        $services = $this->getServiceLocator();
        if (!$services->get('Omeka\Status')->isApiRequest()) {
            return;
        }

        // During a rest api request on any resource, the module may read the
        // search config internally, so check the requested resource, else the
        // rest api would be broken for all resources.
        $resourceName = $event->getTarget()->getResourceName();
        $routeMatch = $services->get('Application')->getMvcEvent()->getRouteMatch();
        if (!$routeMatch || $routeMatch->getParam('resource') !== $resourceName) {
            return;
        }

        $user = $services->get('Omeka\AuthenticationService')->getIdentity();
        if ($user && $services->get('Omeka\Acl')->isAdminRole($user->getRole())) {
            return;
        }

        throw new \Omeka\Api\Exception\PermissionDeniedException(
            (string) new PsrMessage(
                'The resource "{resource}" is not available through the rest api.', // @translate
                ['resource' => $resourceName]
            )
        );
    }

    protected function addAclRules(): void
    {
        /** @var \Omeka\Permissions\Acl $acl */
        $acl = $this->getServiceLocator()->get('Omeka\Acl');

        // Since Omeka 1.4, modules are ordered, so Guest comes after Access.
        // See \Guest\Module::onBootstrap(). Manage other roles too: contributor, etc.
        /** @see https://github.com/omeka/omeka-s/pull/2241 */
        if (class_exists('Guest\Module', false) || class_exists('GuestRole\Module', false)) {
            if (!$acl->hasRole('guest')) {
                $acl->addRole('guest');
            }
        }
        if (class_exists('GuestPrivate\Module', false)) {
            if (!$acl->hasRole('guest_private')) {
                $acl->addRole('guest_private');
            }
            if (!$acl->hasRole('guest_private_site')) {
                $acl->addRole('guest_private_site');
            }
        }

        $acl
            // All can search and suggest, only admins can admin.
            ->allow(
                null,
                [
                    \AdvancedSearch\Controller\ResourceNavController::class,
                    \AdvancedSearch\Controller\SearchController::class,
                ]
            )
            // To search require read/search access to adapter.
            ->allow(
                null,
                [
                    \AdvancedSearch\Api\Adapter\SearchConfigAdapter::class,
                    \AdvancedSearch\Api\Adapter\SearchEngineAdapter::class,
                    \AdvancedSearch\Api\Adapter\SearchSuggesterAdapter::class,
                ],
                ['read', 'search']
            )
            // To search require read access to entities.
            ->allow(
                null,
                [
                    \AdvancedSearch\Entity\SearchConfig::class,
                    \AdvancedSearch\Entity\SearchEngine::class,
                    \AdvancedSearch\Entity\SearchSuggester::class,
                ],
                ['read']
            );

        // The users who can update a site can edit the variants of the search
        // pages used by this site, but not the parents. The role "site_admin"
        // is already allowed to manage everything.
        $backendRoles = array_intersect(
            ['editor', 'reviewer', 'author', 'researcher'],
            $acl->getRoles()
        );
        $acl
            ->allow(
                $backendRoles,
                [\AdvancedSearch\Controller\Admin\SearchConfigController::class],
                ['edit', 'add-parent-item']
            )
            ->allow(
                $backendRoles,
                [\AdvancedSearch\Api\Adapter\SearchConfigAdapter::class],
                ['update']
            )
            ->allow(
                $backendRoles,
                [\AdvancedSearch\Entity\SearchConfig::class],
                ['update'],
                new \AdvancedSearch\Permissions\Assertion\CanEditVariantAssertion(
                    $this->getServiceLocator()->get('Omeka\EntityManager')
                )
            );
    }

    protected function addRoutes(): void
    {
        $services = $this->getServiceLocator();

        /** @var \Omeka\Mvc\Status $status */
        $status = $services->get('Omeka\Status');
        $isApiRequest = $status->isApiRequest();
        if ($isApiRequest) {
            return;
        }

        $router = $services->get('Router');
        if (!$router instanceof \Laminas\Router\Http\TreeRouteStack) {
            return;
        }

        // Avoid issue when upgrading Common.
        if (!$services->has('Common\EasyMeta')) {
            return;
        }

        $settings = $services->get('Omeka\Settings');
        $searchConfigs = $settings->get('advancedsearch_all_configs', []);

        // A specific check to manage site admin or public site.
        // The site slug is required to build public routes in background job.
        // The default site is not available when module Common is upgrading.
        $siteSlug = $status->getRouteParam('site-slug');
        if (!$siteSlug) {
            $helpers = $services->get('ViewHelperManager');
            $siteSlug = $helpers->has('defaultSite')
                ? $helpers->get('defaultSite')('slug')
                : null;
        }

        // The search routes are all literal an contains all data.
        // They are all built early. Check is done in controller.

        // To avoid collision with module Search, the routes use the slug.
        // The search slug is stored in options to simplify checks.
        // TODO Where is it used? So keep it for now.

        $isAdminRequest = $status->isAdminRequest();
        if ($isAdminRequest) {
            $baseRoutes = ['search-admin-page-'];
            // Quick check if this is a site admin page. The list is required to
            // create the navigation.
            if ($siteSlug) {
                $baseRoutes[] = 'search-page-';
            }
            foreach ($baseRoutes as $baseRoute) foreach ($searchConfigs as $searchConfigId => $searchConfigSlug) {
                $router->addRoute(
                    $baseRoute . $searchConfigSlug,
                    [
                        'type' => \Laminas\Router\Http\Segment::class,
                        'options' => [
                            'route' => '/admin/' . $searchConfigSlug,
                            'defaults' => [
                                '__NAMESPACE__' => 'AdvancedSearch\Controller',
                                '__ADMIN__' => true,
                                'controller' => \AdvancedSearch\Controller\SearchController::class,
                                'action' => 'search',
                                'id' => $searchConfigId,
                                'page-slug' => $searchConfigSlug,
                                'search-slug' => $searchConfigSlug,
                            ],
                        ],
                        'may_terminate' => true,
                        'child_routes' => [
                            'suggest' => [
                                'type' => \Laminas\Router\Http\Literal::class,
                                'options' => [
                                    'route' => '/suggest',
                                    'defaults' => [
                                        '__NAMESPACE__' => 'AdvancedSearch\Controller',
                                        '__ADMIN__' => true,
                                        'controller' => \AdvancedSearch\Controller\SearchController::class,
                                        'action' => 'suggest',
                                        'id' => $searchConfigId,
                                        'page-slug' => $searchConfigSlug,
                                        'search-slug' => $searchConfigSlug,
                                    ],
                                ],
                            ],
                            'facet' => [
                                'type' => \Laminas\Router\Http\Literal::class,
                                'options' => [
                                    'route' => '/facet',
                                    'defaults' => [
                                        '__NAMESPACE__' => 'AdvancedSearch\Controller',
                                        '__ADMIN__' => true,
                                        'controller' => \AdvancedSearch\Controller\SearchController::class,
                                        'action' => 'facet',
                                        'id' => $searchConfigId,
                                        'page-slug' => $searchConfigSlug,
                                        'search-slug' => $searchConfigSlug,
                                    ],
                                ],
                            ],
                            'form' => [
                                'type' => \Laminas\Router\Http\Literal::class,
                                'options' => [
                                    'route' => '/form',
                                    'defaults' => [
                                        '__NAMESPACE__' => 'AdvancedSearch\Controller',
                                        '__ADMIN__' => true,
                                        'controller' => \AdvancedSearch\Controller\SearchController::class,
                                        'action' => 'form',
                                        'id' => $searchConfigId,
                                        'page-slug' => $searchConfigSlug,
                                        'search-slug' => $searchConfigSlug,
                                    ],
                                ],
                            ],
                        ],
                    ]
                );
            }
            return;
        }

        if (!$siteSlug) {
            return;
        }

        // Use of the api requires to check authentication and roles, but roles
        // are not yet all loaded (guest, annotator, etc.).
        // Anyway, it's just a route and a check is done in the controller.
        /** @var \Doctrine\ORM\EntityManager $entityManager */
        $entityManager = $services->get('Omeka\EntityManager');
        $site = $entityManager
            ->getRepository(\Omeka\Entity\Site::class)
            ->findOneBy(['slug' => $siteSlug]);
        if (!$site) {
            return;
        }

        /** @var \Omeka\Settings\SiteSettings $siteSettings */
        $siteSettings = $services->get('Omeka\Settings\Site');
        // The site settings is not set yet, so set it.
        $siteSettings->setTargetId($site->getId());
        $siteSearchConfigs = $siteSettings->get('advancedsearch_configs', []);
        $siteSearchConfigs = array_intersect_key($searchConfigs, array_flip($siteSearchConfigs));

        $feedModule = $services->get('Omeka\ModuleManager')
            ->getModule('Feed');
        $hasFeed = $feedModule
            && $feedModule->getState() === \Omeka\Module\Manager::STATE_ACTIVE;

        foreach ($siteSearchConfigs as $searchConfigId => $searchConfigSlug) {
            $childRoutes = [
                'suggest' => [
                    'type' => \Laminas\Router\Http\Literal::class,
                    'options' => [
                        'route' => '/suggest',
                        'defaults' => [
                            '__NAMESPACE__' => 'AdvancedSearch\Controller',
                            '__SITE__' => true,
                            'controller' => \AdvancedSearch\Controller\SearchController::class,
                            'action' => 'suggest',
                            'id' => $searchConfigId,
                            'page-slug' => $searchConfigSlug,
                            'search-slug' => $searchConfigSlug,
                        ],
                    ],
                ],
                'facet' => [
                    'type' => \Laminas\Router\Http\Literal::class,
                    'options' => [
                        'route' => '/facet',
                        'defaults' => [
                            '__NAMESPACE__' => 'AdvancedSearch\Controller',
                            '__SITE__' => true,
                            'controller' => \AdvancedSearch\Controller\SearchController::class,
                            'action' => 'facet',
                            'id' => $searchConfigId,
                            'page-slug' => $searchConfigSlug,
                            'search-slug' => $searchConfigSlug,
                        ],
                    ],
                ],
                'form' => [
                    'type' => \Laminas\Router\Http\Literal::class,
                    'options' => [
                        'route' => '/form',
                        'defaults' => [
                            '__NAMESPACE__' => 'AdvancedSearch\Controller',
                            '__SITE__' => true,
                            'controller' => \AdvancedSearch\Controller\SearchController::class,
                            'action' => 'form',
                            'id' => $searchConfigId,
                            'page-slug' => $searchConfigSlug,
                            'search-slug' => $searchConfigSlug,
                        ],
                    ],
                ],
            ];

            if ($hasFeed) {
                $childRoutes['atom'] = [
                    'type' => \Laminas\Router\Http\Literal::class,
                    'options' => [
                        'route' => '/atom',
                        'defaults' => [
                            '__NAMESPACE__' => 'Feed\Controller',
                            '__SITE__' => true,
                            'controller' => 'Feed\Controller\Feed',
                            'action' => 'rss',
                            'feed' => 'atom',
                            'search_config_id' => $searchConfigId,
                        ],
                    ],
                ];
                $childRoutes['rss'] = [
                    'type' => \Laminas\Router\Http\Literal::class,
                    'options' => [
                        'route' => '/rss',
                        'defaults' => [
                            '__NAMESPACE__' => 'Feed\Controller',
                            '__SITE__' => true,
                            'controller' => 'Feed\Controller\Feed',
                            'action' => 'rss',
                            'feed' => 'rss',
                            'search_config_id' => $searchConfigId,
                        ],
                    ],
                ];
            }

            $router->addRoute(
                'search-page-' . $searchConfigSlug,
                [
                    'type' => \Laminas\Router\Http\Segment::class,
                    'options' => [
                        'route' => '/s/:site-slug/' . $searchConfigSlug,
                        'defaults' => [
                            '__NAMESPACE__' => 'AdvancedSearch\Controller',
                            '__SITE__' => true,
                            'controller' => \AdvancedSearch\Controller\SearchController::class,
                            'action' => 'search',
                            'id' => $searchConfigId,
                            'page-slug' => $searchConfigSlug,
                            'search-slug' => $searchConfigSlug,
                        ],
                    ],
                    'may_terminate' => true,
                    'child_routes' => $childRoutes,
                ]
            );
        }
    }

    public function handleSiteSettings(Event $event): void
    {
        $this->handleAnySettings($event, 'site_settings');
        $this->finalizeSiteSettings();
    }

    /**
     * Normalize the per-site hidden query filters when the site settings form
     * is submitted, so the stored value is already in the flat shape consumed
     * by both InternalQuerier and SolariumQuerier. The textarea element parses
     * each "slug = url-query" line into an array, which may still contain the
     * legacy "property[N][property|type|text]" / "filter[N][field|type|val]"
     * keys; convert them once at save-time instead of at every request.
     */
    public function handleSiteSettingsInputFilter(Event $event): void
    {
        $inputFilter = $event->getParam('inputFilter');
        if (!$inputFilter) {
            return;
        }
        $name = 'advancedsearch_hidden_query_filters_per_config';
        if (!$inputFilter->has($name)) {
            return;
        }
        $inputFilter->get($name)->getFilterChain()->attach(
            new \Laminas\Filter\Callback([
                'callback' => function ($value) {
                    if (!is_array($value) || !$value) {
                        return $value;
                    }
                    foreach ($value as $slug => $filters) {
                        if (is_array($filters) && $filters) {
                            $value[$slug] = \AdvancedSearch\Stdlib\SearchResources::normalizeHiddenQueryFilters($filters);
                        }
                    }
                    return $value;
                },
            ])
        );
    }

    protected function finalizeSiteSettings(): void
    {
        // The redirections are stored as a single map "item set id => mode",
        // so an item set cannot be set to two modes at the same time, unlike
        // the four lists used until version 3.4.64.

        $services = $this->getServiceLocator();
        $siteSettings = $services->get('Omeka\Settings\Site');

        $redirects = $siteSettings->get('advancedsearch_item_sets_redirects') ?: [];
        if (!is_array($redirects)) {
            $redirects = [];
        }

        // Keep only real item set ids and the key "default", and a mode that
        // is a keyword or the slug or the url of a page.
        $result = [];
        foreach ($redirects as $key => $mode) {
            $mode = trim((string) $mode);
            $key = trim((string) $key);
            if ($mode === '' || ($key !== 'default' && !(int) $key)) {
                continue;
            }
            $result[$key === 'default' ? 'default' : (int) $key] = $mode;
        }

        $result = ['default' => $result['default'] ?? 'browse'] + $result;

        $siteSettings->set('advancedsearch_item_sets_redirects', $result);
    }

    /**
     * Clean useless fields and store some keys to process them one time only.
     *
     * @see \AdvancedSearch\Api\ManagerDelegator::search()
     * @see \AdvancedSearch\Stdlib\SearchResources::startOverrideQuery()
     */
    public function startOverrideQuery(Event $event): void
    {
        /** @var \Omeka\Api\Request $request */
        $request = $event->getParam('request');

        // Don't override for api index search.
        if ($request->getOption('is_index_search')) {
            return;
        }

        /** @see \AdvancedSearch\Stdlib\SearchResources::startOverrideRequest() */
        $this->getServiceLocator()->get('AdvancedSearch\SearchResources')
            ->startOverrideRequest($request);
    }

    /**
     * Reset original fields and process search after core.
     *
     * This method also handles the case when `initialize=false` is passed,
     * which skips the `api.search.pre` event where `startOverrideQuery` runs.
     * In that case, we apply the override here before processing.
     *
     * @see \AdvancedSearch\Stdlib\SearchResources::endOverrideQuery()
     */
    public function endOverrideQuery(Event $event): void
    {
        /** @var \Omeka\Api\Request $request */
        $request = $event->getParam('request');

        // Don't override for api index search.
        if ($request->getOption('is_index_search')) {
            return;
        }

        $qb = $event->getParam('queryBuilder');
        $adapter = $event->getTarget();

        $searchResources = $this->getServiceLocator()->get('AdvancedSearch\SearchResources');

        // Handle case when `initialize=false` was passed, which skips the
        // `api.search.pre` event. In that case, startOverrideRequest was not
        // called, so we need to do it here before endOverrideRequest.
        // @see \AdvancedSearch\Stdlib\SearchResources::startOverrideRequest()
        if ($request->getOption('override') === null) {
            $searchResources->startOverrideRequest($request);
        }

        $searchResources
            ->endOverrideRequest($request)
            ->setAdapter($adapter)
            // Process the query for overridden keys.
            ->buildInitialQuery($qb, $request->getContent());
    }

    /**
     * @see \AdvancedSearch\Stdlib\SearchResources::sortQueryByValues()
     */
    public function sortQueryByValues(Event $event): void
    {
        /** @var \Omeka\Api\Request $request */
        $request = $event->getParam('request');
        if ($request->getOption('is_index_search')) {
            return;
        }
        $this->getServiceLocator()->get('AdvancedSearch\SearchResources')
            ->sortQueryByValues($event->getParam('queryBuilder'), $request, $event->getTarget());
    }

    /**
     * Override fulltext for type "resources". The adapter must be set first.
     *
     * This method is set separately because it should be passed after
     * \Omeka\Module.
     *
     * @see \Omeka\Module::searchFullText()
     */
    public function overrideQueryResourceFullText(Event $event): void
    {
        /** @var \Omeka\Api\Request $request */
        $request = $event->getParam('request');

        // Don't override for api index search.
        if ($request->getOption('is_index_search')) {
            return;
        }

        $qb = $event->getParam('queryBuilder');
        $adapter = $event->getTarget();

        /** @see \AdvancedSearch\Stdlib\SearchResources::searchResourcesFullText() */
        $this->getServiceLocator()->get('AdvancedSearch\SearchResources')
            ->setAdapter($adapter)
            ->searchResourcesFullText($qb, $request->getContent());
    }

    public function onFormVocabMemberSelectQuery(Event $event): void
    {
        $selectElement = $event->getTarget();
        if ($selectElement->getOption('used_terms')) {
            $query = $event->getParam('query', []);
            $query['used'] = true;
            $event->setParam('query', $query);
        }
    }

    /**
     * Display the advanced search form via partial for sites.
     *
     * @param Event $event
     */
    public function handleViewAdvancedSearch(Event $event): void
    {
        $view = $event->getTarget();

        $services = $this->getServiceLocator();
        $plugins = $view->getHelperPluginManager();
        $status = $services->get('Omeka\Status');
        $config = $services->get('Config');
        $assetUrl = $plugins->get('assetUrl');
        $headLink = $plugins->get('headLink');
        $headScript = $plugins->get('headScript');
        $searchFields = $config['advancedsearch']['search_fields'];

        // Include chosen-select in sites.
        $isSite = $status->isSiteRequest();
        if ($isSite) {
            $headLink
                ->prependStylesheet($assetUrl('vendor/chosen-js/chosen.css', 'Omeka'));
            $headScript
                ->appendFile($assetUrl('vendor/chosen-js/chosen.jquery.js', 'Omeka'), 'text/javascript', ['defer' => 'defer']);
        }

        $headLink
            ->appendStylesheet($assetUrl('css/advanced-search-form.css', 'AdvancedSearch', true));

        // Load autocomplete JS/CSS when filter autosuggest is enabled.
        $settingHelper = $isSite ? 'siteSetting' : 'setting';
        if ($plugins->get($settingHelper)('advancedsearch_filter_value_autosuggest_whitelist')) {
            $headLink
                ->appendStylesheet($assetUrl('css/common-autocomplete.css', 'Common'));
            $headScript
                ->appendFile($assetUrl('vendor/jquery-autocomplete/jquery.autocomplete.min.js', 'Common'), 'text/javascript', ['defer' => 'defer']);
        }

        $headScript
            ->appendFile($assetUrl('js/advanced-search-form.js', 'AdvancedSearch', true), 'text/javascript', ['defer' => 'defer']);

        // Adapted from application/view/common/advanced-search.phtml.
        /** @see application/view/common/advanced-search.phtml */

        $partials = $event->getParam('partials', []);
        $resourceType = $event->getParam('resourceType');

        $resourceNames = [
            'item' => 'items',
            'media' => 'media',
            'item-set' => 'item_sets',
            'value-annotation' => 'value_annotations',
            'annotation' => 'annotations',
            'resource' => 'resources',
        ];
        $resourceName = $resourceNames[$resourceType] ?? $resourceType;

        // List partials for the current resource type with AdvancedSearch.
        // The list is reordered below.
        $improveds = [];
        foreach ($searchFields as $partial => $searchFieldData) {
            if (isset($searchFieldData['module'])
                && $searchFieldData['module'] === 'AdvancedSearch'
                && (empty($searchFieldData['resource_type']) || in_array($resourceName, $searchFieldData['resource_type']))
            ) {
                $partials[] = $partial;
            }
            if (!empty($searchFieldData['improve'])) {
                $improveds[$partial] = $searchFieldData['improve'];
            }
        }

        $partials = array_unique($partials);

        // Check improved/deprecated features.
        $isSite = $status->isSiteRequest();
        if ($isSite) {
            $siteSettings = $services->get('Omeka\Settings\Site');
            $selectedSearchFields = $siteSettings->get('advancedsearch_search_fields', array_keys(array_filter($searchFields, fn ($v) => !isset($v['site']) || $v['site']))) ?: [];
        } else {
            $settings = $services->get('Omeka\Settings');
            $selectedSearchFields = $settings->get('advancedsearch_search_fields', array_keys($searchFields)) ?: [];
        }

        // Manage core option to restrict list of resource templates.
        if ($isSite) {
            if ($siteSettings->get('search_restrict_templates')) {
                if (($key = array_search('common/advanced-search/resource-template', $partials)) !== false) {
                    $partials[$key] = 'common/advanced-search/resource-template-restrict';
                }
                if (($key = array_search('common/advanced-search/resource-template-improved', $partials)) !== false) {
                    $partials[$key] = 'common/advanced-search/resource-template-restrict';
                }
            } elseif (($key = array_search('common/advanced-search/resource-template-restrict', $partials)) !== false) {
                unset($partials[$key]);
            }
        } elseif (($key = array_search('common/advanced-search/resource-template-restrict', $partials)) !== false) {
            unset($partials[$key]);
        }

        // Reorder, deduplicate the list and filter with selected list.
        $partials = array_values(array_intersect(array_keys($searchFields), array_unique($partials), $selectedSearchFields));

        // Avoid duplicates on improved partials: keep improved partials only.
        foreach ($improveds as $improved => $base) {
            if (($key = array_search($base, $partials)) !== false
                && array_search($improved, $partials) !== false
            ) {
                unset($partials[$key]);
            }
        }

        // Clean query early to avoid issues and deprecation notices.
        // In particular, some arguments support array, but only one in form.
        $query = $event->getParam('query', []);
        if ($query) {
            if (!empty($query['property'])) {
                if (in_array('common/advanced-search/properties', $partials)) {
                    foreach ($query['property'] as $propertyField) {
                        // TODO Clean joiner and type for property.
                        if (isset($propertyField['property']) && is_array($propertyField['property'])) {
                            $propertyField['property'] = count($propertyField['property']) === 1 ? reset($propertyField['property']) : '';
                        }
                        if (isset($propertyField['text']) && is_array($propertyField['text'])) {
                            $propertyField['text'] = count($propertyField['text']) === 1 ? reset($propertyField['text']) : '';
                        }
                    }
                }
            }
            if (in_array('common/advanced-search/media-type-improved', $partials) && array_key_exists('media_type', $query) && !is_array($query['media_type'])) {
                $query['media_type'] = (array) $query['media_type'];
            } elseif (in_array('common/advanced-search/media-type', $partials) && array_key_exists('media_type', $query) && is_array($query['media_type'])) {
                $query['media_type'] = $query['media_type'] ? reset($query['media_type']) : '';
            }
            if (array_key_exists('owner_id', $query) && is_array($query['owner_id'])) {
                $query['owner_id'] = $query['owner_id'] ? (int) reset($query['owner_id']) : '';
            }
            if (array_key_exists('site_id', $query) && is_array($query['site_id'])) {
                $query['site_id'] = $query['site_id'] ? (int) reset($query['site_id']) : '';
            }
            if (array_key_exists('asset_id', $query) && is_array($query['asset_id'])) {
                $query['asset_id'] = $query['asset_id'] ? (int) reset($query['asset_id']) : '';
            }
        }
        $event->setParam('query', $query);

        $event->setParam('partials', $partials);
    }

    /**
     * Filter search filters.
     *
     * The search filter helper is overridden in order to manage improved
     * filters (url) and new filters. Furthermore, the event manage the specific
     * arguments of the advanced search.
     * This process allows to manage filtering for standard browse, filtering by
     * other modules and filtering for advanced search.
     *
     * @see \Omeka\View\Helper\SearchFilters
     * @see \AdvancedSearch\View\Helper\SearchFilters
     * @see \AdvancedSearch\View\Helper\SearchingFilters
     */
    public function filterSearchFilters(Event $event): void
    {
        $query = $event->getParam('query', []);
        if (empty($query)) {
            return;
        }

        /** @var \AdvancedSearch\Api\Representation\SearchConfigRepresentation $searchConfig */
        $searchConfig = $query['__searchConfig'] ?? null;
        if (!$searchConfig) {
            return;
        }

        $view = $event->getTarget();
        $filters = $event->getParam('filters');

        $filters = $view->searchingFilters()
            ->filterSearchingFilters($searchConfig, $query, $filters);

        $event->setParam('filters', $filters);
    }

    public function preBatchUpdateSearchEngine(Event $event): void
    {
        $this->isBatchUpdate = true;
    }

    /**
     * Update multiple resources after a batch process.
     *
     * @fixme Indexation when there is process "remove" or "append".
     */
    public function postBatchUpdateSearchEngine(Event $event): void
    {
        if (!$this->isBatchUpdate) {
            return;
        }

        /**
         * @var \Omeka\Api\Request $request
         * @var \Omeka\Api\Response $response
         */
        $request = $event->getParam('request');

        // Unlike module Bulk Edit, "append" was used, because a hidden element
        // was added to manage indexation at the end.
        // Nevertheless, it makes "remove" and "append" not indexed.
        // This process avoids doctrine issue on properties, reloaded to check
        // resource templates in the core.
        $collectionAction = $request->getOption('collectionAction', 'replace');
        if ($collectionAction !== 'replace') {
            return;
        }

        /**
         * @var \Omeka\Api\Request $request
         * @var \Omeka\Api\Response $response
         * @var string $resourceType
         */
        $request = $event->getParam('request');
        $response = $event->getParam('response');
        $resourceIds = $request->getIds();
        $resourceType = $request->getResource();

        $resourceIds = array_values(array_filter(array_map('intval', $resourceIds)));
        if ($resourceIds) {
            $this->runJobIndexSearch($resourceType, $resourceIds);
        }

        $this->isBatchUpdate = false;
    }

    /**
     * Index multiple resources created through a batch create.
     *
     * The core batchCreate() runs sub-creates with "finalize" disabled, so the
     * per-resource "api.create.post" event is not triggered: this listener is
     * required to index resources imported via api->batchCreate (e.g. CSV
     * Import). Indexation is deferred to a single job (see deferIndexResource).
     */
    public function postBatchCreateSearchEngine(Event $event): void
    {
        /**
         * @var \Omeka\Api\Request $request
         * @var \Omeka\Api\Response $response
         * @var string $resourceType
         */
        $request = $event->getParam('request');
        $response = $event->getParam('response');
        $resourceType = $request->getResource();

        $content = $response->getContent();
        if (!is_array($content)) {
            return;
        }
        foreach ($content as $resource) {
            if (is_object($resource)) {
                $resourceId = method_exists($resource, 'id')
                    ? (int) $resource->id()
                    : (method_exists($resource, 'getId') ? (int) $resource->getId() : 0);
            } else {
                $resourceId = (int) $resource;
            }
            if ($resourceId) {
                $this->deferIndexResource($resourceType, $resourceId);
            }
        }
    }

    /**
     * Store bounded list of the first search ids in the browser.
     *
     * It allows the resource page block "resourceNav" to display a prev/next
     * navigation within the last search results on the item page.
     *
     * Called on the AdvancedSearch search page (Solr, Internal, …).
     */
    public function storeResourceNavFromSearch(Event $event): void
    {
        $services = $this->getServiceLocator();
        if (!$services->get('Omeka\Status')->isSiteRequest()) {
            return;
        }

        [$siteSettings, $limit, $enabledTypes] = $this->resourceNavContext();
        if (!$limit) {
            return;
        }

        /**
         * @var \AdvancedSearch\Response $response
         * @var \AdvancedSearch\Query $query
         * @var \AdvancedSearch\Api\Representation\SearchConfigRepresentation $searchConfig
         * @var \Omeka\Api\Representation\SiteRepresentation $site
         */
        $view = $event->getTarget();
        $response = $view->response ?? null;
        $query = $view->query ?? null;
        $searchConfig = $view->searchConfig ?? null;
        $site = $view->site ?? null;
        if (!$response || !$query || !$searchConfig || !$site) {
            return;
        }

        // Detect if the current search page is actually an item set browse
        // redirected here by AdvancedSearch MvcListeners::redirectItemSet().
        $mvcEvent = $services->get('Application')->getMvcEvent();
        $routeMatch = $mvcEvent->getRouteMatch();
        $redirectedFromItemSet = $routeMatch
            && $routeMatch->getParam('redirected') === 'item-set';
        $redirectedItemSetId = $redirectedFromItemSet
            ? (int) $routeMatch->getParam('item-set-id')
            : 0;

        $targetType = $redirectedItemSetId ? 'collection' : 'search';
        if (!in_array($targetType, $enabledTypes, true)) {
            return;
        }

        $request = $services->get('Request');
        $httpQuery = method_exists($request, 'getQuery') ? $request->getQuery()->toArray() : [];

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

        if ($targetType === 'collection') {
            // Fetch the item set to get its title and URL; themes remain
            // responsible for any site-specific display rule.
            $label = '';
            $contextUrl = $request->getRequestUri();
            try {
                /** @var \Omeka\Api\Representation\ItemSetRepresentation $itemSet */
                $itemSet = $services->get('Omeka\ApiManager')
                    ->read('item_sets', $redirectedItemSetId)
                    ->getContent();
                $label = (string) $itemSet->displayTitle();
                $contextUrl = $itemSet->siteUrl();
            } catch (\Throwable $e) {
            }
            $view->storeResourceNav([
                'site_id' => $site->id(),
                'type' => 'collection',
                'subtype' => '',
                'label' => $label,
                'url' => $contextUrl,
                'ids' => $ids,
                'total' => $total,
                'limit' => $limit,
                'item_set_id' => $redirectedItemSetId,
            ]);
            return;
        }

        $label = '';
        foreach (['q', 'fulltext_search'] as $k) {
            if (!empty($httpQuery[$k]) && is_scalar($httpQuery[$k])) {
                $label = trim((string) $httpQuery[$k]);
                break;
            }
        }

        $view->storeResourceNav([
            'site_id' => $site->id(),
            'type' => 'search',
            'subtype' => '',
            'label' => $label,
            'url' => $request->getRequestUri(),
            'ids' => $ids,
            'total' => $total,
            'limit' => $limit,
        ]);
    }

    /**
     * Store browse context (item set or general browse) from Omeka core.
     *
     * The item browse controller is used for item set. Only item set contexts
     * are stored; general browses without filter are ignored.
     */
    public function storeResourceNavFromBrowse(Event $event): void
    {
        $services = $this->getServiceLocator();
        if (!$services->get('Omeka\Status')->isSiteRequest()) {
            return;
        }

        [$siteSettings, $limit, $enabledTypes] = $this->resourceNavContext();
        if (!$limit || !in_array('collection', $enabledTypes, true)) {
            return;
        }

        $view = $event->getTarget();

        /** @var \Omeka\Api\Representation\SiteRepresentation|null $site */
        $site = $view->site ?? null;
        if (!$site) {
            $site = $services->get('ControllerPluginManager')->get('currentSite')();
        }
        if (!$site) {
            return;
        }

        // Only store when an item set is displayed (item-set/show context).
        /** @var \Omeka\Api\Representation\ItemSetRepresentation|null $itemSet */
        $itemSet = $view->itemSet ?? null;
        if (!$itemSet) {
            return;
        }

        $request = $services->get('Request');
        $httpQuery = method_exists($request, 'getQuery') ? $request->getQuery()->toArray() : [];

        $apiQuery = $httpQuery;
        $apiQuery['site_id'] = $site->id();
        $apiQuery['item_set_id'] = $itemSet->id();
        $apiQuery['limit'] = $limit;
        $apiQuery['offset'] = 0;
        unset($apiQuery['page'], $apiQuery['per_page']);

        try {
            /** @var \Omeka\Api\Manager $api */
            $api = $services->get('Omeka\ApiManager');
            $apiResponse = $api->search('items', $apiQuery, ['returnScalar' => 'id']);
            $ids = array_values(array_map('intval', $apiResponse->getContent() ?: []));
            $total = (int) $apiResponse->getTotalResults();
        } catch (\Throwable $e) {
            return;
        }
        if (!$ids) {
            return;
        }

        $view->storeResourceNav([
            'site_id' => $site->id(),
            'type' => 'collection',
            'subtype' => '',
            'label' => $itemSet->displayTitle(),
            'url' => $itemSet->siteUrl(),
            'ids' => $ids,
            'total' => $total,
            'limit' => $limit,
            'item_set_id' => $itemSet->id(),
        ]);
    }

    /**
     * Store selection show context, triggered from selection show template.
     */
    public function storeResourceNavFromSelection(Event $event): void
    {
        $services = $this->getServiceLocator();
        if (!$services->get('Omeka\Status')->isSiteRequest()) {
            return;
        }

        [$siteSettings, $limit, $enabledTypes] = $this->resourceNavContext();
        if (!$limit || !in_array('selection', $enabledTypes, true)) {
            return;
        }

        $view = $event->getTarget();

        /** @var \Selection\Api\Representation\SelectionRepresentation|null $selection */
        $selection = $view->selection ?? null;
        if (!$selection) {
            return;
        }

        $selectionId = (int) $selection->id();

        // Visibility: public+validated, or owned by the current user, or user
        // with view-all permission. Match the SelectionController rules.
        $auth = $services->get('Omeka\AuthenticationService');
        $user = $auth->hasIdentity() ? $auth->getIdentity() : null;
        $acl = $services->get('Omeka\Acl');
        $canViewAll = $user && class_exists(\Selection\Entity\Selection::class, false)
            && $acl->userIsAllowed(\Selection\Entity\Selection::class, 'view-all');
        if (!$canViewAll) {
            $isOwner = $user
                && method_exists($selection, 'owner')
                && $selection->owner()
                && $selection->owner()->id() === $user->getId();
            $isPublicAndValidated = method_exists($selection, 'isPublicAndValidated')
                ? (bool) $selection->isPublicAndValidated()
                : false;
            if (!$isOwner && !$isPublicAndValidated) {
                return;
            }
        }

        $site = $view->site ?? null;
        if (!$site) {
            $site = $services->get('ControllerPluginManager')->get('currentSite')();
        }
        if (!$site) {
            return;
        }

        /** @var \Omeka\Api\Manager $api */
        $api = $services->get('Omeka\ApiManager');
        try {
            $srResponse = $api->search('selection_resources', [
                'selection_id' => $selectionId,
                'limit' => $limit,
                'offset' => 0,
                'sort_by' => 'id',
                'sort_order' => 'asc',
            ]);
            $selectionResources = $srResponse->getContent() ?: [];
            $total = (int) $srResponse->getTotalResults();
        } catch (\Throwable $e) {
            return;
        }

        $ids = [];
        foreach ($selectionResources as $sr) {
            $resource = method_exists($sr, 'resource') ? $sr->resource() : null;
            if ($resource && $resource->resourceName() === 'items') {
                $ids[] = (int) $resource->id();
            }
        }
        if (!$ids) {
            return;
        }

        $request = $services->get('Request');
        $url = method_exists($request, 'getRequestUri') ? $request->getRequestUri() : '';

        $view->storeResourceNav([
            'site_id' => $site->id(),
            'type' => 'selection',
            'subtype' => '',
            'label' => method_exists($selection, 'displayTitle')
                ? (string) $selection->displayTitle()
                : (method_exists($selection, 'label') ? (string) $selection->label() : ''),
            'url' => $url,
            'ids' => $ids,
            'total' => $total,
            'limit' => $limit,
            'selection_id' => $selectionId,
        ]);
    }

    /**
     * @return array{0: \Omeka\Settings\SiteSettings, 1: int, 2: array}
     */
    protected function resourceNavContext(): array
    {
        $services = $this->getServiceLocator();
        $siteSettings = $services->get('Omeka\Settings\Site');
        $limit = (int) $siteSettings->get('advancedsearch_resource_nav_limit', 25);
        $enabledTypes = $siteSettings->get('advancedsearch_resource_nav_types', ['search', 'collection', 'selection']);
        if (!is_array($enabledTypes)) {
            $enabledTypes = [];
        }
        return [$siteSettings, $limit, $enabledTypes];
    }

    public function appendBrowseAfter(Event $event): void
    {
        /**
         * @var \Omeka\Mvc\Status $status
         */
        $services = $this->getServiceLocator();
        $status = $services->get('Omeka\Status');
        if (($status->isAdminRequest() && !$services->get('Omeka\Settings')->get('disable_jsonld_embed'))
            || ($status->isSiteRequest() && !$services->get('Omeka\Settings\Site')->get('disable_jsonld_embed'))
        ) {
            /**
             * @var \AdvancedSearch\Response $response
             * @var \Omeka\Api\Representation\AbstractResourceEntityRepresentation $resource
             */
            $view = $event->getTarget();
            $response = $view->response;
            foreach ($response->getResources(null, true) as $resource) {
                echo $resource->embeddedJsonLd();
            }
        }
    }

    /**
     * Adapted:
     * @see \AdvancedSearch\Controller\Admin\SearchEngineController::indexAction()
     * @see \AdvancedSearch\Module::runJobIndexSearch()
     */
    protected function runJobIndexSearch(string $resourceType, array $ids): void
    {
        $services = $this->getServiceLocator();

        // There is a single job for all engines, so quick check if needed.
        $searchEngineIds = $this->indexableSearchEngineIds($resourceType);
        if (!$searchEngineIds) {
            return;
        }

        $logger = $services->get('Omeka\Logger');
        $messenger = $services->get('ControllerPluginManager')->get('messenger');
        $jobDispatcher = $services->get('Omeka\Job\Dispatcher');
        // For testing purpose.
        $sync = false;
        $strategy = empty($sync) ? null : $services->get('Omeka\Job\DispatchStrategy\Synchronous');

        $jobArgs = [];
        $jobArgs['search_engine_ids'] = array_values(array_unique($searchEngineIds));
        $jobArgs['clear_index'] = false;
        $jobArgs['resource_ids'] = $ids;
        $jobArgs['resource_types'] = [$resourceType];
        $jobArgs['force'] = true;
        try {
            $jobDispatcher->dispatch(\AdvancedSearch\Job\IndexSearch::class, $jobArgs, $strategy);
        } catch (\Throwable $e) {
            $logger->err(
                'Unable to launch indexing metadata: {message}', // @translate
                ['message' => $e->getMessage()]
            );
            $messenger->addWarning(new PsrMessage(
                'Unable to launch indexing metadata: see log.' // @translate
            ));
        }
    }

    public function preUpdateSearchEngineMedia(Event $event): void
    {
        $api = $this->getServiceLocator()->get('Omeka\ApiManager');
        $request = $event->getParam('request');
        $media = $api->read('media', $request->getId())->getContent();
        $data = $request->getContent();
        $data['itemId'] = $media->item()->id();
        $request->setContent($data);
    }

    /**
     * Index a single resource in search engines.
     */
    public function updateSearchEngine(Event $event): void
    {
        if ($this->isBatchUpdate) {
            return;
        }

        /**
         * @var \Omeka\Api\Request $request
         * @var \Omeka\Api\Response $response
         * @var string $resourceType
         */
        $request = $event->getParam('request');
        $response = $event->getParam('response');
        $resourceType = $request->getResource();

        /** @var \Omeka\Entity\Resource $resource */
        $resource = $response->getContent();
        $resourceId = method_exists($resource, 'id') ? (int) $resource->id() : (int) $resource->getId();
        $resourceId = $resourceId ?: (int) $request->getId();

        // Deletions are applied immediately: a deferred reindex job cannot
        // remove a resource that no longer exists.
        if ($request->getOperation() === 'delete') {
            $api = $this->getServiceLocator()->get('Omeka\ApiManager');
            /** @var \AdvancedSearch\Api\Representation\SearchEngineRepresentation[] $searchEngines */
            $searchEngines = $api->search('search_engines')->getContent();
            foreach ($searchEngines as $searchEngine) {
                $isIndexingEnabled = filter_var($searchEngine->setting('is_indexing_enabled', true), FILTER_VALIDATE_BOOLEAN);
                if (!$isIndexingEnabled) {
                    continue;
                }
                if ($searchEngine->indexer()->canIndex($resourceType)
                    && in_array($resourceType, $searchEngine->setting('resource_types', []))
                ) {
                    $this->deleteIndexResource($searchEngine, $resourceType, $resourceId);
                }
            }
            return;
        }

        // Creations and updates are deferred: when many resources are saved in
        // a single request or job (batch create, import...), a single
        // IndexSearch job is dispatched at shutdown over all accumulated ids,
        // instead of indexing each resource synchronously.
        $this->deferIndexResource($resourceType, $resourceId);
    }

    /**
     * Index a single media in search engines.
     */
    public function updateSearchEngineMedia(Event $event): void
    {
        if ($this->isBatchUpdate) {
            return;
        }

        $request = $event->getParam('request');
        $response = $event->getParam('response');
        $itemId = $request->getValue('itemId')
            ?: $response->getContent()->getItem()->getId();

        // A media change is indexed through its parent item (deferred).
        $this->deferIndexResource('items', (int) $itemId);
    }

    /**
     * Defer the indexation of a resource to a single job at shutdown.
     *
     * When many resources are saved in a single request or job (batch create,
     * import...), the per-resource events would index each resource
     * synchronously, which is slow. Instead, ids are accumulated per resource
     * type and one IndexSearch job is dispatched at shutdown over all of them.
     */
    protected function deferIndexResource(string $resourceType, int $resourceId): void
    {
        $engineIds = $this->indexableSearchEngineIds($resourceType);
        if (!$engineIds) {
            return;
        }

        /** @var \Common\Stdlib\DeferredJobDispatch $deferred */
        $deferred = $this->getServiceLocator()->get('Common\DeferredJobDispatch');
        $deferred->defer(
            \AdvancedSearch\Job\IndexSearch::class,
            'advancedsearch_index_search_' . $resourceType,
            $resourceId,
            function (string $key, array $ids) use ($resourceType, $engineIds): array {
                $ids = array_values(array_unique(array_map('intval', $ids)));
                if (!$ids) {
                    return [];
                }
                return [
                    'search_engine_ids' => $engineIds,
                    'clear_index' => false,
                    'resource_ids' => $ids,
                    'resource_types' => [$resourceType],
                    'force' => true,
                ];
            }
        );
    }

    /**
     * Ids of the search engines that index a resource type, with indexing
     * enabled. Cached per request.
     *
     * @return int[]
     */
    protected function indexableSearchEngineIds(string $resourceType): array
    {
        if (array_key_exists($resourceType, $this->indexableSearchEngineIds)) {
            return $this->indexableSearchEngineIds[$resourceType];
        }

        $api = $this->getServiceLocator()->get('Omeka\ApiManager');
        /** @var \AdvancedSearch\Api\Representation\SearchEngineRepresentation[] $searchEngines */
        $searchEngines = $api->search('search_engines')->getContent();
        $engineIds = [];
        foreach ($searchEngines as $searchEngine) {
            $isIndexingEnabled = filter_var($searchEngine->setting('is_indexing_enabled', true), FILTER_VALIDATE_BOOLEAN);
            if (!$isIndexingEnabled) {
                continue;
            }
            $indexer = $searchEngine->indexer();
            if ($indexer->canIndex($resourceType)
                && in_array($resourceType, $searchEngine->setting('resource_types', []))
            ) {
                $engineIds[] = $searchEngine->id();
            }
        }
        $engineIds = array_values(array_unique($engineIds));

        return $this->indexableSearchEngineIds[$resourceType] = $engineIds;
    }

    /**
     * Delete the index for the resource in search engine.
     *
     * @param SearchEngineRepresentation $searchEngine
     * @param string $resourceType
     * @param int $id
     */
    protected function deleteIndexResource(SearchEngineRepresentation $searchEngine, string $resourceType, int $id): void
    {
        $indexer = $searchEngine->indexer();
        try {
            $indexer->deleteResource($resourceType, $id);
        } catch (\Throwable $e) {
            $services = $this->getServiceLocator();
            $logger = $services->get('Omeka\Logger');
            $logger->err(
                'Unable to delete the search index for resource #{resource_id} in search engine "{name}": {message}', // @translate
                ['resource_id' => $id, 'name' => $searchEngine->name(), 'message' => $e->getMessage()]
            );
            $messenger = $services->get('ControllerPluginManager')->get('messenger');
            $messenger->addWarning(new PsrMessage(
                'Unable to delete the search index for the deleted resource #{resource_id} in search engine "{name}": see log.', // @translate
                ['resource_id' => $id, 'name' => $searchEngine->name()]
            ));
        }
    }

    /**
     * Display an error for each external engine unavailable or failed recently.
     */
    public function warnEngineFailures(MvcEvent $event): void
    {
        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');
        $messenger = $services->get('ControllerPluginManager')->get('messenger');
        $isFallback = (bool) $settings->get('advancedsearch_engine_fallback', true);
        $failures = $settings->get('advancedsearch_engine_fallback_last') ?: [];

        /** @var \AdvancedSearch\Api\Representation\SearchEngineRepresentation $searchEngine */
        foreach ($services->get('Omeka\ApiManager')->search('search_engines')->getContent() as $searchEngine) {
            if ($searchEngine->engineAdapterName() === 'internal') {
                continue;
            }
            if (!$searchEngine->engineAdapter()) {
                $messenger->addError(new PsrMessage(
                    $isFallback
                        ? 'The search engine "{name}" is unavailable (missing adapter "{adapter}", module disabled or to upgrade?): the searches use the internal engine.' // @translate
                        : 'The search engine "{name}" is unavailable (missing adapter "{adapter}", module disabled or to upgrade?): the searches return no results.', // @translate
                    ['name' => $searchEngine->name(), 'adapter' => $searchEngine->engineAdapterName()]
                ));
                continue;
            }
            $failure = $failures[$searchEngine->id()] ?? null;
            if ($failure && $failure['time'] > time() - 86400) {
                $messenger->addError(new PsrMessage(
                    'The search engine "{name}" failed on {date}, so the searches used the internal engine: {reason}', // @translate
                    ['name' => $searchEngine->name(), 'date' => date('Y-m-d H:i:s', $failure['time']), 'reason' => $failure['reason']]
                ));
            }
        }
    }

    /**
     * Handle cron execute event from EasyAdmin/Cron module.
     *
     * Triggered by `easyadmin.cron.execute` on `EasyAdmin\Job\CronTasks`.
     */
    public function handleCronExecute(Event $event): void
    {
        $taskId = $event->getParam('task_id');
        if ($taskId !== 'search_index') {
            return;
        }

        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');
        if (!$settings->get('advancedsearch_cron_index')) {
            return;
        }

        $this->runCronIndexSearch();
        $event->setParam('handled', true);
    }

    /**
     * Handle cron reindexation independently when EasyAdmin/Cron is not installed.
     *
     * This method is triggered on view.layout to execute scheduled
     * reindexation without requiring the EasyAdmin or Cron module.
     */
    public function handleCron(Event $event): void
    {
        $services = $this->getServiceLocator();

        /** @var \Omeka\Mvc\Status $status */
        $status = $services->get('Omeka\Status');
        if (!$status->isAdminRequest()) {
            return;
        }

        /** @var \Omeka\Settings\Settings $settings */
        $settings = $services->get('Omeka\Settings');

        if (!$settings->get('advancedsearch_cron_index')) {
            return;
        }

        // Check frequency (at most once per day = 86400 seconds).
        $lastCron = (int) $settings->get('advancedsearch_cron_last');
        $time = time();
        if ($lastCron + 86400 > $time) {
            return;
        }
        $settings->set('advancedsearch_cron_last', $time);

        $this->runCronIndexSearch();
    }

    /**
     * Run the reindexation of all search engines as a background job.
     */
    protected function runCronIndexSearch(): void
    {
        $services = $this->getServiceLocator();
        $api = $services->get('Omeka\ApiManager');
        $logger = $services->get('Omeka\Logger');

        /** @var \AdvancedSearch\Api\Representation\SearchEngineRepresentation[] $searchEngines */
        $searchEngines = $api->search('search_engines')->getContent();
        if (!count($searchEngines)) {
            return;
        }

        $searchEngineIds = [];
        foreach ($searchEngines as $searchEngine) {
            $indexer = $searchEngine->indexer();
            if ($indexer->canIndex('items')
                || $indexer->canIndex('item_sets')
                || $indexer->canIndex('media')
            ) {
                $searchEngineIds[] = $searchEngine->id();
            }
        }
        if (!count($searchEngineIds)) {
            return;
        }

        $jobArgs = [];
        $jobArgs['search_engine_ids'] = $searchEngineIds;
        $jobArgs['clear_index'] = false;
        $jobArgs['force'] = false;

        $dispatcher = $services->get(\Omeka\Job\Dispatcher::class);
        try {
            $dispatcher->dispatch(\AdvancedSearch\Job\IndexSearch::class, $jobArgs);
        } catch (\Throwable $e) {
            $logger->err(
                'AdvancedSearch cron: unable to launch reindexation: {message}', // @translate
                ['message' => $e->getMessage()]
            );
        }
    }

    /**
     * Add the headers.
     *
     * @param Event $event
     */
    public function addHeaders(Event $event): void
    {
        // The admin search field is added via a js hack, because the admin
        // layout doesn't use a partial or a trigger for the sidebar.

        // Avoid issues when the module Common is unavailable.
        $services = $this->getServiceLocator();
        if (!$services->has('Common\EasyMeta')) {
            return;
        }

        $view = $event->getTarget();

        $plugins = $view->getHelperPluginManager();
        /** @var \Omeka\Mvc\Status $status */
        $status = $plugins->get('status');

        // The settings pages display many grouped checkboxes, so the groups
        // are collapsible.
        if ($status->isAdminRequest()) {
            $params = $view->params()->fromRoute();
            // The settings of a site are edited by the action "edit".
            $controller = $params['controller'] ?? null;
            $isSettings = $controller === 'Omeka\Controller\Admin\Setting'
                || $controller === \Omeka\Controller\Admin\SettingController::class
                || (($controller === 'Omeka\Controller\SiteAdmin\Index'
                        || $controller === \Omeka\Controller\SiteAdmin\IndexController::class)
                    && in_array($params['action'] ?? null, ['edit', 'settings'], true));
            if ($isSettings) {
                $assetUrl = $plugins->get('assetUrl');
                $translate = $plugins->get('translate');
                $plugins->get('headLink')
                    ->appendStylesheet($assetUrl('css/advanced-search-settings.css', 'AdvancedSearch'));
                $plugins->get('headScript')
                    ->appendFile($assetUrl('js/advanced-search-settings.js', 'AdvancedSearch'), 'text/javascript', ['defer' => 'defer']);
                // Widget of the editor of pairs for the redirections of the
                // item sets: it is registered in the editor of module Common,
                // so it is loaded after it.
                $plugins->get('headScript')
                    ->appendScript(sprintf('window.AdvancedSearchItemSetsRedirects = %s;', json_encode([
                        'labels' => [
                            'browse' => $translate('Browse'), // @translate
                            'search' => $translate('Search'), // @translate
                            'first' => $translate('First page'), // @translate
                            'custom' => $translate('Page or url'), // @translate
                            'pageOrUrl' => $translate('Slug of a page or url'), // @translate
                        ],
                    ], 320)))
                    ->appendFile($assetUrl('js/item-sets-redirects.js', 'AdvancedSearch'), 'text/javascript', ['defer' => 'defer']);
            }
        }

        if ($status->isSiteRequest()) {
            // The route params are null on an error page, for example when the
            // site is not available.
            $params = $view->params()->fromRoute() ?: [];
            if (($params['controller'] ?? null) === \AdvancedSearch\Controller\SearchController::class) {
                $searchConfig = @$params['id'];
            } else {
                $searchConfig = $view->siteSetting('advancedsearch_main_config');
            }
        } elseif ($status->isAdminRequest()) {
            // A page available only in admin can be set for the side bar, so it
            // is never rendered by a site, that has no route for it.
            $searchConfig = $view->setting('advancedsearch_admin_config')
                ?: $view->setting('advancedsearch_main_config');
        } else {
            return;
        }

        // Always load advanced-search-form assets in admin: the FormQuery
        // delegator only loads them when an Omeka\Form\Element\Query is
        // rendered server-side, so blocks added dynamically via XHR
        // (BrowsePreview, etc.) would otherwise miss the chosen-select init and
        // the sidebar handlers (o:sidebar-content-loaded).
        if ($status->isAdminRequest()) {
            $assetUrl = $plugins->get('assetUrl');
            $plugins->get('headLink')
                ->appendStylesheet($assetUrl('css/advanced-search-form.css', 'AdvancedSearch'));
            $plugins->get('headScript')
                ->appendFile($assetUrl('js/advanced-search-form.js', 'AdvancedSearch'), 'text/javascript', ['defer' => 'defer']);
        }

        // Most themes render their own link to the advanced search of the core
        // next to the quick search form. When the module appends its own link,
        // the script moves the one of the theme to the search page and removes
        // the one of the module, so no theme has to be updated.
        if ($status->isSiteRequest()
            && $plugins->get('siteSetting')('advancedsearch_main_config_replace_quick')
            && $plugins->get('siteSetting')('advancedsearch_main_config_advanced_link', 'dialog')
        ) {
            $plugins->get('headScript')
                ->appendFile($plugins->get('assetUrl')('js/search-quick-replacement.js', 'AdvancedSearch'), 'text/javascript', ['defer' => 'defer']);
        }

        // The quick search may be replaced by the main search form, with a
        // link opening the full form in a dialog, loaded on demand.
        if ($status->isSiteRequest()
            && $plugins->get('siteSetting')('advancedsearch_main_config_replace_quick')
            && $plugins->get('siteSetting')('advancedsearch_main_config_advanced_link', 'dialog') === 'dialog'
        ) {
            $assetUrl = $plugins->get('assetUrl');
            $plugins->get('headLink')
                ->appendStylesheet($assetUrl('css/common-dialog.css', 'Common'));
            $plugins->get('headScript')
                ->appendFile($assetUrl('js/common-dialog.js', 'Common'), 'text/javascript', ['defer' => 'defer'])
                ->appendFile($assetUrl('js/advanced-search-dialog.js', 'AdvancedSearch', true), 'text/javascript', ['defer' => 'defer']);
        }

        if (!$searchConfig) {
            return;
        }

        // A try/catch is required to bypass issues during upgrade.
        try {
            /** @var \AdvancedSearch\Api\Representation\SearchConfigRepresentation $searchConfig */
            $searchConfig = $plugins->get('api')->read('search_configs', [is_numeric($searchConfig) ? 'id' : 'slug' => $searchConfig])->getContent();
        } catch (\Throwable $e) {
            return;
        }

        $formAdapter = $searchConfig->formAdapter();
        $partialHeaders = $formAdapter ? $formAdapter->getFormPartialHeaders() : null;

        if ($status->isAdminRequest()) {
            $basePath = $plugins->get('basePath');
            $assetUrl = $plugins->get('assetUrl');
            $searchUrl = $basePath('admin/' . $searchConfig->slug());
            $script = sprintf('var searchUrl = %s;', json_encode($searchUrl, 320));

            // The search page may replace the quick search of Omeka instead of
            // being added below it, so the side bar has a single search field.
            if ($plugins->get('setting')('advancedsearch_main_config_replace_quick')) {
                $script .= "\nvar searchReplaceQuick = true;";

                // A link to the advanced search is added next to the submit,
                // like the button of the core for its own advanced options.
                // Without a form adapter, the search page has no form, so
                // there is nothing to open.
                $advancedLink = $plugins->get('setting')('advancedsearch_main_config_advanced_link', 'dialog');
                if ($advancedLink && $searchConfig->formAdapter()) {
                    $script .= sprintf("\nvar searchAdvancedLink = %s;", json_encode($advancedLink, 320));
                    $script .= sprintf("\nvar searchAdvancedUrl = %s;", json_encode($searchUrl, 320));
                    if ($advancedLink === 'dialog') {
                        $script .= sprintf("\nvar searchAdvancedFormUrl = %s;", json_encode($searchUrl . '/form', 320));
                        // The form is loaded in the dialog after the page, so
                        // its own assets are added here: the partial headers of
                        // the form adapter are not rendered by the terminal
                        // action that returns it.
                        $plugins->get('headLink')
                            ->prependStylesheet($assetUrl('vendor/chosen-js/chosen.css', 'Omeka'))
                            ->appendStylesheet($assetUrl('css/common-dialog-admin.css', 'Common'))
                            ->appendStylesheet($assetUrl('css/search.css', 'AdvancedSearch'));
                        // The filters are aligned on the grid of the fields,
                        // with the labels on the left, in the admin board and
                        // in the default theme.
                        if ($plugins->get('status')->isAdminRequest()
                            || $plugins->get('currentSite')()?->theme() === 'default'
                        ) {
                            $plugins->get('headLink')
                                ->appendStylesheet($assetUrl('css/search-grid.css', 'AdvancedSearch'));
                        }
                        $plugins->get('headScript')
                            ->appendFile($assetUrl('vendor/chosen-js/chosen.jquery.js', 'Omeka'), 'text/javascript', ['defer' => 'defer'])
                            ->appendFile($assetUrl('vendor/jquery-autocomplete/jquery.autocomplete.min.js', 'Common'), 'text/javascript', ['defer' => 'defer'])
                            ->appendFile($assetUrl('js/search.js', 'AdvancedSearch'), 'text/javascript', ['defer' => 'defer'])
                            ->appendFile($assetUrl('js/common-dialog.js', 'Common'), 'text/javascript', ['defer' => 'defer'])
                            ->appendFile($assetUrl('js/advanced-search-dialog.js', 'AdvancedSearch'), 'text/javascript', ['defer' => 'defer']);
                    }
                }
            }

            $autoSuggestUrl = $searchConfig->subSetting('q', 'suggest_url');
            if (!$autoSuggestUrl) {
                $suggester = $searchConfig->subSetting('q', 'suggester');
                if ($suggester) {
                    $autoSuggestUrl = $searchUrl . '/suggest';
                }
            }
            if ($autoSuggestUrl) {
                $script .= sprintf("\nvar searchAutosuggestUrl = %s;", json_encode($autoSuggestUrl, 320));
                /*
                // Always autosubmit in admin.
                // TODO Add a setting for autosubmit in admin quick form?
                $autoSuggestFillInput = $searchConfig->subSetting('q', 'suggest_fill_input');
                if ($autoSuggestFillInput) {
                    $script .= "\nvar searchAutosuggestFillInput = true;";
                }
                */
            }

            $plugins->get('headLink')
                ->appendStylesheet($assetUrl('css/common-autocomplete.css', 'Common'))
                ->appendStylesheet($assetUrl('css/advanced-search-admin.css', 'AdvancedSearch'));
            $plugins->get('headScript')
                ->appendScript($script)
                ->appendFile($assetUrl('js/advanced-search-admin.js', 'AdvancedSearch'), 'text/javascript', ['defer' => 'defer']);
        }

        if (!$partialHeaders) {
            return;
        }

        // No echo: it should just be a preload.
        $view->vars()->offsetSet('searchConfig', $searchConfig);
        $view->partial($partialHeaders);
    }

    public function addSearchConfigToSite(Event $event): void
    {
        /**
         * @var \Omeka\Settings\Settings $settings
         * @var \Omeka\Settings\SiteSettings $siteSettings
         * @var \Omeka\Mvc\Controller\Plugin\Api $api
         *
         * @var \Omeka\Api\Representation\SiteRepresentation $site
         * @var \AdvancedSearch\Api\Representation\SearchConfigRepresentation $searchConfig
         */
        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');
        $siteSettings = $services->get('Omeka\Settings\Site');
        $api = $services->get('Omeka\ApiManager');
        $site = null;
        $searchConfig = null;

        // Take the search config of the default site or the first site, else the
        // default search config.
        $helpers = $services->get('ViewHelperManager');
        if ($helpers->has('defaultSite')) {
            $defaultSite = $helpers->get('defaultSite');
            $site = $defaultSite();
        } else {
            $defaultSite = (int) $settings->get('default_site');
            if ($defaultSite) {
                try {
                    $site = $api->read('sites', ['id' => $defaultSite])->getContent();
                } catch (\Throwable $e) {
                }
            }
        }
        if ($site) {
            $searchConfigId = (int) $siteSettings->get('advancedsearch_main_config', 0, $site->id());
        } else {
            $searchConfigId = (int) $settings->get('advancedsearch_main_config');
        }
        $searchConfig = null;
        if ($searchConfigId) {
            try {
                $searchConfig = $api->read('search_configs', [is_numeric($searchConfigId) ? 'id' : 'slug' => $searchConfigId])->getContent();
            } catch (\Throwable $e) {
            }
        }
        if (!$searchConfig) {
            try {
                $searchConfig = $api->search('search_configs', ['limit' => 1])->getContent();
                $searchConfig = reset($searchConfig);
            } catch (\Throwable $e) {
            }
        }
        if (!$searchConfig) {
            $searchConfigId = $this->createDefaultSearchConfig();
            $searchConfig = $api->read('search_configs', ['id' => $searchConfigId])->getContent();
        }

        /** @var \Omeka\Entity\Site $site */
        $site = $event->getParam('response')->getContent();

        $siteId = $site->getId();
        $siteSettings->set('advancedsearch_main_config', $searchConfig->id(), $siteId);
        $siteSettings->set('advancedsearch_configs', [$searchConfig->id()], $siteId);
        $siteSettings->set('advancedsearch_item_sets_redirects', ['default' => 'browse'], $siteId);
    }

    public function refreshSearchConfigsList(Event $event): void
    {
        $services = $this->getServiceLocator();
        $connection = $services->get('Omeka\Connection');
        $settings = $services->get('Omeka\Settings');
        $rows = $connection
            ->executeQuery('SELECT `id`, `slug` FROM `search_config` ORDER BY `id` ASC')
            ->fetchAllKeyValue();
        $settings->set('advancedsearch_all_configs', array_map('strval', $rows));
    }

    protected function installResources(): void
    {
        $this->createDefaultSearchConfig();
    }

    protected function createDefaultSearchConfig(): int
    {
        // Note: during installation or upgrade, the api may not be available
        // for the search api adapters, so use direct sql queries.

        $services = $this->getServiceLocator();

        /**
         * @var \Laminas\I18n\View\Helper\Translate $translate
         *
         * Translate is used in search_config.default.php.
         */
        $translate = $services->get('ViewHelperManager')->get('translate');
        $urlHelper = $services->get('ViewHelperManager')->get('url');
        $messenger = $services->get('ControllerPluginManager')->get('messenger');

        /** @var \Doctrine\DBAL\Connection $connection */
        $connection = $services->get('Omeka\Connection');

        // Create the single internal engine: an engine is a real backend, and
        // there is one sql database, so there is one internal engine. The
        // visibility (public on sites, user rights in admin and api) is a
        // property of the query context, applied by the querier, not of the
        // engine. The suggester and the default search config are attached to
        // it.
        $searchEngineId = $this->createInternalSearchEngine($connection, $messenger, $urlHelper, 'Internal');

        // Check if the internal suggester exists.
        $sqlSuggesterId = <<<SQL
            SELECT `id`
            FROM `search_suggester`
            WHERE `engine_id` = $searchEngineId
            ORDER BY `id` ASC
            LIMIT 1;
            SQL;
        $suggesterId = (int) $connection->fetchOne($sqlSuggesterId);

        if (!$suggesterId) {
            $mainIndex = $translate('Main index'); // @translate
            // Create the internal suggester.
            $sql = <<<SQL
                INSERT INTO `search_suggester`
                (`engine_id`, `name`, `settings`, `created`)
                VALUES
                ($searchEngineId, "$mainIndex", ?, NOW());
                SQL;
            $suggesterSettings = require __DIR__ . '/data/configs/search_suggester.internal.php';
            $connection->executeStatement($sql, [
                json_encode($suggesterSettings),
            ]);
            $suggesterId = (int) $connection->fetchOne($sqlSuggesterId);
            $message = new PsrMessage(
                'The {link_url}internal suggester{link_end} (sql) will be available after indexation.', // @translate
                [
                    // Don't use the url helper, the route is not available during install.
                    'link_url' => sprintf('<a href="%s">', htmlspecialchars($urlHelper('admin') . '/search-manager/suggester/' . $suggesterId . '/edit')),
                    'link_end' => '</a>',
                ]
            );
            $message->setEscapeHtml(false);
            $messenger->addSuccess($message);
        }

        // Check if the default search config exists, by slug and globally, so a
        // legacy install keeping its previous engine is not given a duplicate.
        $searchConfigConfig = require __DIR__ . '/data/configs/search_config.default.php';
        $searchConfigId = (int) $connection->fetchOne(
            'SELECT `id` FROM `search_config` WHERE `slug` = ? ORDER BY `id` ASC',
            [$searchConfigConfig['o:slug']]
        );

        if (!$searchConfigId) {
            $sql = <<<SQL
                INSERT INTO `search_config`
                (`engine_id`, `name`, `slug`, `form_adapter`, `settings`, `created`)
                VALUES
                ($searchEngineId, ?, ?, ?, ?, NOW());
                SQL;
            $connection->executeStatement($sql, [
                $searchConfigConfig['o:name'],
                $searchConfigConfig['o:slug'],
                $searchConfigConfig['o:form_adapter'],
                json_encode($searchConfigConfig['o:settings']),
            ]);

            $searchConfigId = (int) $connection->fetchOne(
                'SELECT `id` FROM `search_config` WHERE `slug` = ? ORDER BY `id` ASC',
                [$searchConfigConfig['o:slug']]
            );
            $message = new PsrMessage(
                'The default search config can be {link_1}edited{link_end} and defined in the {link_3}main settings{link_end} for admin search and in each site settings for public search.', // @translate
                [
                    // Don't use the module routes: they are not available during install.
                    'link_end' => '</a>',
                    'link_1' => sprintf('<a href="%s">', htmlspecialchars($urlHelper('admin') . '/search-manager/config/' . $searchConfigId . '/edit')),
                    'link_3' => sprintf('<a href="%s">', htmlspecialchars($urlHelper('admin') . '/setting#advancedsearch_main_config')),
                ]
            );
            $message->setEscapeHtml(false);
            $messenger->addSuccess($message);
        }

        return (int) $searchConfigId;
    }

    /**
     * Create an internal (sql) search engine with a visibility, idempotent by
     * name. Visibility "public" caps the engine to public resources (even for
     * an admin), "all" follows the user rights, "private" limits to private.
     */
    protected function createInternalSearchEngine(
        \Doctrine\DBAL\Connection $connection,
        $messenger,
        $urlHelper,
        string $name
    ): int {
        // The internal engine is a singleton: there is one sql database, so
        // any existing internal engine is reused, whatever its name.
        $existingId = (int) $connection->fetchOne(
            'SELECT `id` FROM `search_engine` WHERE `adapter` = "internal" ORDER BY `id` ASC'
        );
        if ($existingId) {
            return $existingId;
        }

        $searchEngineConfig = require __DIR__ . '/data/configs/search_engine.internal.php';
        $settings = $searchEngineConfig['o:settings'];
        $connection->executeStatement(
            'INSERT INTO `search_engine` (`name`, `adapter`, `settings`, `created`) VALUES (?, ?, ?, NOW());',
            [$name, $searchEngineConfig['o:engine_adapter'], json_encode($settings)]
        );
        $searchEngineId = (int) $connection->fetchOne(
            'SELECT `id` FROM `search_engine` WHERE `adapter` = "internal" AND `name` = ? ORDER BY `id` ASC',
            [$name]
        );

        $message = new PsrMessage(
            'The internal search engine "{name}" (sql) can be edited in the {link_url}search manager{link_end}.', // @translate
            [
                'name' => $name,
                // Don't use the url helper, the route is not available during
                // install.
                'link_url' => sprintf('<a href="%s">', htmlspecialchars($urlHelper('admin') . '/search-manager/engine/' . $searchEngineId . '/edit')),
                'link_end' => '</a>',
            ]
        );
        $message->setEscapeHtml(false);
        $messenger->addSuccess($message);

        return $searchEngineId;
    }
}
