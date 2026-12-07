<?php declare(strict_types=1);

namespace AdvancedSearch;

use Common\Stdlib\PsrMessage;

/**
 * @var Module $this
 * @var \Laminas\ServiceManager\ServiceLocatorInterface $services
 * @var string $newVersion
 * @var string $oldVersion
 *
 * @var \Omeka\Api\Manager $api
 * @var \Laminas\Log\Logger $logger
 * @var \Omeka\Settings\Settings $settings
 * @var \Doctrine\DBAL\Connection $connection
 * @var \Omeka\Settings\SiteSettings $siteSettings
 * @var \Doctrine\ORM\EntityManager $entityManager
 * @var \Omeka\Mvc\Controller\Plugin\Messenger $messenger
 */
$plugins = $services->get('ControllerPluginManager');
$api = $plugins->get('api');
$logger = $services->get('Omeka\Logger');
$settings = $services->get('Omeka\Settings');
$translate = $plugins->get('translate');
$translator = $services->get('MvcTranslator');
$connection = $services->get('Omeka\Connection');
$messenger = $plugins->get('messenger');
$siteSettings = $services->get('Omeka\Settings\Site');
$entityManager = $services->get('Omeka\EntityManager');

$config = $services->get('Config');
$localConfig = require dirname(__DIR__, 2) . '/config/module.config.php';

// Themes to skip during upgrade template checks.
$skipThemes = [
    'bootstrap',
    'omekalia',
];
$skipThemeResults = function (?array $result) use ($skipThemes): array {
    if (!$result) {
        return [];
    }
    return array_values(array_filter($result, function ($path) use ($skipThemes) {
        foreach ($skipThemes as $theme) {
            if (strpos($path, 'themes/' . $theme . '/') === 0) {
                return false;
            }
        }
        return true;
    }));
};

if (!method_exists($this, 'checkModuleActiveVersion') || !$this->checkModuleActiveVersion('Common', '3.4.98')) {
    $message = new \Omeka\Stdlib\Message(
        $translate('The module %1$s should be upgraded to version %2$s or later.'), // @translate
        'Common', '3.4.98'
    );
    $messenger->addError($message);
    throw new \Omeka\Module\Exception\ModuleCannotInstallException((string) $translate('Missing requirement. Unable to upgrade.')); // @translate
}

$hasError = false;

if (PHP_VERSION_ID < 80100) {
    $message = new \Omeka\Stdlib\Message(
        $translate('The module %1$s requires PHP %2$s or later.'), // @translate
        'AdvancedSearch', '8.1'
    );
    $messenger->addError($message);
    $hasError = true;
}

if ($hasError) {
    throw new \Omeka\Module\Exception\ModuleCannotInstallException((string) $translate('Missing requirement. Unable to upgrade.')); // @translate
}

if (version_compare($oldVersion, '3.3.6.2', '<')) {
    $this->checkDependencies();

    $sqls = <<<'SQL'
        CREATE TABLE `search_suggester` (
            `id` INT AUTO_INCREMENT NOT NULL,
            `engine_id` INT NOT NULL,
            `name` VARCHAR(190) NOT NULL,
            `settings` LONGTEXT DEFAULT NULL COMMENT '(DC2Type:json)',
            `created` DATETIME NOT NULL,
            `modified` DATETIME DEFAULT NULL,
            INDEX IDX_F64D915AE78C9C0A (`engine_id`),
            PRIMARY KEY(`id`)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB;
        CREATE TABLE `search_suggestion` (
            `id` INT AUTO_INCREMENT NOT NULL,
            `suggester_id` INT NOT NULL,
            `text` VARCHAR(190) NOT NULL,
            `total_all` INT NOT NULL,
            `total_public` INT NOT NULL,
            INDEX IDX_536C3D170913F08 (`suggester_id`),
            INDEX search_text_idx (`text`, `suggester_id`),
            FULLTEXT INDEX IDX_536C3D13B8BA7C7 (`text`),
            PRIMARY KEY(`id`)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB;
        ALTER TABLE `search_suggester` ADD CONSTRAINT FK_F64D915AE78C9C0A FOREIGN KEY (`engine_id`) REFERENCES `search_engine` (`id`) ON DELETE CASCADE;
        ALTER TABLE `search_suggestion` ADD CONSTRAINT FK_536C3D170913F08 FOREIGN KEY (`suggester_id`) REFERENCES `search_suggester` (`id`) ON DELETE CASCADE;
        SQL;
    foreach (array_filter(explode(";\n", $sqls)) as $sql) {
        $connection->executeStatement($sql);
    }
}

if (version_compare($oldVersion, '3.3.6.3', '<')) {
    // During upgrade, no search can be done via api or entity manager, so use
    // connection.
    // $searchConfigPaths = $api->search('search_configs', [], ['returnScalar' => 'path'])->getContent();
    $sql = <<<'SQL'
        SELECT `id`, `path` FROM `search_config` ORDER BY `id` ASC;
        SQL;
    $searchConfigPaths = $connection->fetchAllAssociative($sql);
    $searchConfigPaths = array_column($searchConfigPaths, 'path', 'id');
    $settings->set('advancedsearch_all_configs', $searchConfigPaths);
}

// End of support of direct upgrade of modules Search and derivative modules.

if (version_compare($oldVersion, '3.3.6.7', '<')) {
    $sql = <<<SQL
        UPDATE `search_config`
        SET
            `settings` =
                REPLACE(
                REPLACE(
                REPLACE(
                REPLACE(
                REPLACE(
                REPLACE(
                REPLACE(
                REPLACE(
                REPLACE(
                REPLACE(
                    `settings`,
                '"resource_name"',
                '"resource_type"'
                ),
                '"resource_field"',
                '"id"'
                ),
                '"is_public_field"',
                '"is_public"'
                ),
                '"owner_id_field"',
                '"owner_id"'
                ),
                '"site_id_field"',
                '"site_id"'
                ),
                '"resource_class_id_field"',
                '"resource_class_id"'
                ),
                '"resource_template_id_field"',
                '"resource_template_id"'
                ),
                '"items_set_id_field"',
                '"item_set_id"'
                ),
                '"item_set_id_field"',
                '"item_set_id"'
                ),
                '"items_set_id"',
                '"item_set_id"'
                )
            ;
        SQL;
    $connection->executeStatement($sql);

    // Add the core type when needed.
    $qb = $connection->createQueryBuilder();
    $qb
        ->select('search_config.id', 'search_config.settings')
        ->from('search_config', 'search_config')
        ->innerJoin('search_config', 'search_engine', 'search_engine', 'search_engine.id = search_config.engine_id')
        ->where('search_engine.adapter = "internal"')
        ->orderBy('search_config.id', 'asc');
    $searchConfigsSettings = $connection->executeQuery($qb->getSQL())->fetchAllKeyValue();
    foreach ($searchConfigsSettings as $id => $searchConfigSettings) {
        $searchConfigSettings = json_decode($searchConfigSettings, true) ?: [];
        foreach ($searchConfigSettings['form']['filters'] ?? [] as $key => $filter) {
            if (!is_array($filter) || !isset($filter['field'])) {
                continue;
            }
            if (in_array($filter['field'], [
                'site_id',
                'owner_id',
                'resource_class_id',
                'resource_template_id',
                'item_set_id',
            ])) {
                $searchConfigSettings['form']['filters'][$key]['type'] = trim('Omeka/' . $filter['type'], '/');
            }
        }
        $sql = <<<'SQL'
            UPDATE `search_config`
            SET
                `settings` = ?
            WHERE
                `id` = ?
            ;
            SQL;
        $connection->executeStatement($sql, [
            json_encode($searchConfigSettings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $id,
        ]);
    }

    // Add the default search partial process for internal engine.
    // Add the default multi-fields to internal engine.
    if (file_exists(__DIR__ . '/../../data/search_engines/internal.php')) {
        $searchEngineConfig = require __DIR__ . '/../../data/search_engines/internal.php';
    } else {
        $searchEngineConfig = [];
    }
    $defaultAdapterSettings = $searchEngineConfig['o:settings']['adapter']
        ?? ['default_search_partial_word' => false, 'multifields' => []];
    $qb = $connection->createQueryBuilder();
    $qb
        ->select('id', 'settings')
        ->from('search_engine', 'search_engine')
        ->where('adapter = "internal"')
        ->orderBy('id', 'asc');
    $searchEnginesSettings = $connection->executeQuery($qb->getSQL())->fetchAllKeyValue();
    foreach ($searchEnginesSettings as $id => $searchEngineSettings) {
        $searchEngineSettings = json_decode($searchEngineSettings, true) ?: [];
        $searchEngineSettings['adapter'] = array_replace(
            $defaultAdapterSettings,
            $searchEngineSettings['adapter'] ?? []
        );

        $sql = <<<'SQL'
            UPDATE `search_engine`
            SET
                `settings` = ?
            WHERE
                `id` = ?
            ;
            SQL;
        $connection->executeStatement($sql, [
            json_encode($searchEngineSettings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $id,
        ]);
    }

    /** @var \Omeka\Module\Manager $moduleManager */
    $moduleManager = $services->get('Omeka\ModuleManager');
    $module = $moduleManager->getModule('Reference');
    $version = $module ? $module->getIni('version') : null;
    if ($version && version_compare($version, '3.4.32.3', '<')) {
        $message = new PsrMessage(
            'The module {module} should be updated to version {version}.', // @translate
            ['module' => 'Reference', 'version' => '3.4.32.3']
        );
        $messenger->addWarning($message);
    }

    $message = new PsrMessage(
        'It is now possible to aggregate properties with the internal (sql) adapter. See config of the internal search engine.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'It is now possible to add a pagination per-page to the search page.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'It is now possible to use "not" in advanced filters.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'It is now possible to display the used search filters in the results header.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'Some field types have been renamed for filters in the form. To use the core input elements, the type should be "Omeka" (or prepend "Omeka/" if needed). See the default config page.' // @translate
    );
    $messenger->addWarning($message);
}

if (version_compare($oldVersion, '3.3.6.9', '<')) {
    $message = new PsrMessage(
        'It is now possible to query ressources with linked ressources in the standard advanced form.' // @translate
    );
    $messenger->addWarning($message);
}

if (version_compare($oldVersion, '3.3.6.12', '<')) {
    $message = new PsrMessage(
        'A new option was added to display the resources mixed (by default) or item sets and items separately (old behavior).' // @translate
    );
    $messenger->addWarning($message);
    $message = new PsrMessage(
        'The template for the sort selector has been updated.' // @translate
    );
    $messenger->addWarning($message);
    $message = new PsrMessage(
        'A helper for the pagination per page has been added.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.3.6.15', '<')) {
    $message = new PsrMessage(
        'It’s now possible to search resources by multiples properties, and resources without class, template, item set, site or owner.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.3.6.16', '<')) {
    $message = new PsrMessage(
        'It’s now possible to use facet range with a double select (from/to). With internal sql engine, order is alphabetic only for now: it works for strings and simple four digits years or standard dates, not integer or variable dates. With Solr, only numbers and dates are supported. The theme may need to be updated.' // @translate
    );
    $messenger->addSuccess($message);
    $message = new PsrMessage(
        'The property query types lower/greater have been updated to use alphabetic order, no more date-time only. For integer and date-time, use numeric data types.' // @translate
    );
    $messenger->addWarning($message);
    $message = new PsrMessage(
        'Update your theme to support new features for facets (active facets, button apply facets with id="apply-facets", list of facet values).' // @translate
    );
    $messenger->addWarning($message);
}

if (version_compare($oldVersion, '3.3.6.19', '<')) {
    $sql = <<<'SQL'
        UPDATE `site_page_block`
        SET
            `data` = REPLACE(data, '"search_page":', '"search_config":')
        WHERE
            `data` LIKE '%"search_page":%'
        ;
        SQL;
    $connection->executeStatement($sql);

    $message = new PsrMessage(
        'It’s now possible to search values similar other ones (via {link}Soundex{link_end}, designed for British English phonetic).', // @translate
        ['link' => '<a href="https://en.wikipedia.org/wiki/Soundex">', 'link_end' => '</a>']
    );
    $message->setEscapeHtml(false);
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.7', '<')) {
    $message = new PsrMessage(
        'Some new options were added to manage facets.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.10', '<')) {
    $sql = <<<'SQL'
        UPDATE `search_config`
        SET
            `settings` = REPLACE(`settings`, '"display_button"', '"display_submit"')
        ;
        SQL;
    $connection->executeStatement($sql);
}

if (version_compare($oldVersion, '3.4.11', '<')) {
    $sql = <<<'SQL'
        ALTER TABLE `search_config` CHANGE `created` `created` datetime NOT NULL DEFAULT NOW() AFTER `settings`;
        ALTER TABLE `search_engine` CHANGE `created` `created` datetime NOT NULL DEFAULT NOW() AFTER `settings`;
        ALTER TABLE `search_suggester` CHANGE `created` `created` datetime NOT NULL DEFAULT NOW() AFTER `settings`;
        SQL;
    foreach (array_filter(array_map('trim', explode(";\n", $sql))) as $sql) {
        $connection->executeStatement($sql);
    }

    /** @var \Omeka\Module\Manager $moduleManager */
    $moduleManager = $services->get('Omeka\ModuleManager');
    $module = $moduleManager->getModule('Reference');
    $hasReference = $module
        && version_compare($module->getIni('version'), '3.4.43', '<');
    if ($hasReference) {
        $message = new PsrMessage(
            'It is recommended to upgrade the module "Reference" to improve performance.' // @translate
        );
        $messenger->addWarning($message);
    }
}

if (version_compare($oldVersion, '3.4.12', '<')) {
    $sql = <<<'SQL'
        ALTER TABLE `search_config` CHANGE `created` `created` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `settings`;
        ALTER TABLE `search_engine` CHANGE `created` `created` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `settings`;
        ALTER TABLE `search_suggester` CHANGE `created` `created` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `settings`;
        SQL;
    foreach (array_filter(array_map('trim', explode(";\n", $sql))) as $sql) {
        $connection->executeStatement($sql);
    }
}

if (version_compare($oldVersion, '3.4.14', '<')) {
    /** @see https://github.com/omeka/omeka-s/pull/2096 */
    try {
        $connection->executeStatement('ALTER TABLE `resource` ADD INDEX `idx_public_type_id_title` (`is_public`,`resource_type`,`id`,`title` (190));');
    } catch (\Throwable $e) {
        // Index exists.
    }
    try {
        $connection->executeStatement('ALTER TABLE `value` ADD INDEX `idx_public_resource_property` (`is_public`,`resource_id`,`property_id`);');
    } catch (\Throwable $e) {
        // Index exists.
    }

    /** @see https://github.com/omeka/omeka-s/pull/2105 */
    try {
        $connection->executeStatement('ALTER TABLE `resource` ADD INDEX `is_public` (`is_public`);');
    } catch (\Throwable $e) {
        // Index exists.
    }
    try {
        $connection->executeStatement('ALTER TABLE `value` ADD INDEX `is_public` (`is_public`);');
    } catch (\Throwable $e) {
        // Index exists.
    }
    try {
        $connection->executeStatement('ALTER TABLE `site_page` ADD INDEX `is_public` (`is_public`);');
    } catch (\Throwable $e) {
        // Index exists.
    }

    $settings->set('advancedsearch_index_batch_edit', $settings->get('advancedsearch_disable_index_batch_edit') ? 'none' : 'sync');
    $settings->delete('advancedsearch_disable_index_batch_edit');

    $message = new PsrMessage(
        'A new settings allows to skip indexing after a batch process because an issue can occurs in some cases.' // @translate
    );
    $messenger->addWarning($message);
}

if (version_compare($oldVersion, '3.4.15', '<')) {
    $sql = <<<'SQL'
        DELETE FROM `site_setting`
        WHERE `id` = "advancedsearch_restrict_used_terms";
        SQL;
    $connection->executeStatement($sql);

    $message = new PsrMessage(
        'The performance was improved in many places, in particular for large databases.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'It is now possible to order results by a list of ids with argument "sort_by=ids".' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.16', '<')) {
    $message = new PsrMessage(
        'It is now possible to do a standard search with a sub-query, for example to get all items with creators born in 1789.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.19', '<')) {
    // Repeated because of an issue in previous version.
    $settings->delete('advancedsearch_restrict_used_terms');
    $sql = <<<'SQL'
        DELETE FROM `site_setting`
        WHERE `id` = "advancedsearch_restrict_used_terms";
        SQL;
    $connection->executeStatement($sql);
}

if (version_compare($oldVersion, '3.4.20', '<')) {
    $message = new PsrMessage(
        'When full text is managed in alto files, it is now possible to search full text or record only.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.21', '<')) {
    $message = new PsrMessage(
        'It is now possible to search resources with duplicated values to help curation.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'The speed of the derivative forms were improved and can be called directly from the search config with option "variant". Upgrade your theme if it was customized.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.22', '<')) {
    // Check themes that use old view helpers "FacetActive", "FacetCheckbox" and
    // "FacetLink".
    $checks = [
        'facetActive' => [
            "'facetActive'",
            '"facetActive"',
            '>facetActive(',
            '$facetActive(',
        ],
        'facetCheckbox' => [
            "'facetCheckbox'",
            '"facetCheckbox"',
            '>facetCheckbox(',
            '$facetCheckbox(',
        ],
        'facetLink' => [
            "'facetLink'",
            '"facetLink"',
            '>facetLink(',
            '$facetLink(',
        ],
    ];
    $manageModuleAndResources = $this->getManageModuleAndResources();
    $results = [];
    foreach ($checks as $name => $strings) {
        $results[$name] = $skipThemeResults($manageModuleAndResources->checkStringsInFiles($strings, 'themes/*/view/search/*'));
    }
    $result = array_filter($results);
    if ($result) {
        $result = array_map('array_values', array_map('array_unique', $result));
        $message = new PsrMessage(
            'View helpers "FacetActive", "FacetCheckbox" and "FacetLink" and associate theme files were removed in favor of plural view helpers. Check your theme if you customized it. Matching files: {json}', // @translate
            ['json' => json_encode($result, 448)]
        );
        throw new \Omeka\Module\Exception\ModuleCannotInstallException((string) $message->setTranslator($translator));
    }
}

if (version_compare($oldVersion, '3.4.24', '<')) {
    /**
     * Migrate blocks of this module to new blocks of Omeka S v4.1.
     *
     * Replace filled settting "heading" by a specific block "Heading".
     * Replace filled settting "html" by a specific block "Html".
     * Move setting template to block layout template.
     *
     * @var \Laminas\Log\Logger $logger
     *
     * @see \Omeka\Db\Migrations\MigrateBlockLayoutData
     */

    // Check themes that use "$heading" and "$html" and "$cssClass" in block
    // Searching Form and "$html" and "$captionPosition" in block Media and ExternalContent.
    $strings = [
        'themes/*/view/common/block-layout/external-content*' => [
            '$html',
            '$captionPosition',
        ],
        'themes/*/view/common/block-layout/media-*' => [
            '$html',
            '$captionPosition',
        ],
        'themes/*/view/common/block-layout/*resource-text*' => [
            '$html',
            '$captionPosition',
        ],
        'themes/*/view/common/block-layout/searching-form*' => [
            '$heading',
            '$html',
            '$cssClass',
        ],
    ];
    $manageModuleAndResources = $this->getManageModuleAndResources();
    $results = [];
    foreach ($strings as $path => $strings) {
        $result = $skipThemeResults($manageModuleAndResources->checkStringsInFiles($strings, $path));
        if ($result) {
            $results[] = $result;
        }
    }
    if ($results) {
        $message = new PsrMessage(
            'The variables "$heading", "$html" and "$cssClass" were removed from block Searching Form. Remove them in the following files before upgrade and automatic conversion: {json}', // @translate
            ['json' => json_encode($results, 448)]
        );
        throw new \Omeka\Module\Exception\ModuleCannotInstallException((string) $message->setTranslator($translator));
    }

    $pageRepository = $entityManager->getRepository(\Omeka\Entity\SitePage::class);

    $viewHelpers = $services->get('ViewHelperManager');
    $escape = $viewHelpers->get('escapeHtml');
    $hasBlockPlus = $this->isModuleActive('BlockPlus');

    $pagesUpdated = [];
    $pagesUpdated2 = [];
    foreach ($pageRepository->findAll() as $page) {
        $pageSlug = $page->getSlug();
        $siteSlug = $page->getSite()->getSlug();
        $position = 0;
        foreach ($page->getBlocks() as $block) {
            $block->setPosition(++$position);
            $layout = $block->getLayout();
            if ($layout !== 'searchingForm') {
                continue;
            }
            $data = $block->getData() ?: [];

            $heading = $data['heading'] ?? '';
            if (strlen($heading)) {
                $b = new \Omeka\Entity\SitePageBlock();
                $b->setPage($page);
                $b->setPosition(++$position);
                if ($hasBlockPlus) {
                    $b->setLayout('heading');
                    $b->setData([
                        'text' => $heading,
                        'level' => 2,
                    ]);
                } else {
                    $b->setLayout('html');
                    $b->setData([
                        'html' => '<h2>' . $escape($heading) . '</h2>',
                    ]);
                }
                $entityManager->persist($b);
                $block->setPosition(++$position);
                $pagesUpdated[$siteSlug][$pageSlug] = $pageSlug;
            }
            unset($data['heading']);

            $html = $data['html'] ?? '';
            $hasHtml = !in_array(strtr($html, [' ' => '', "\n" => '', "\r" => '', "\t" => '']), ['', '<div></div>', '<p></p>']);
            if ($hasHtml) {
                $b = new \Omeka\Entity\SitePageBlock();
                $b->setLayout('html');
                $b->setPage($page);
                $b->setPosition(++$position);
                $b->setData([
                    'html' => $html,
                ]);
                $entityManager->persist($b);
                $block->setPosition(++$position);
                $pagesUpdated[$siteSlug][$pageSlug] = $pageSlug;
            }
            unset($data['html']);

            $template = $data['template'] ?? '';
            $layoutData = $block->getLayoutData() ?? [];
            $existingTemplateName = $layoutData['template_name'] ?? null;
            $templateName = pathinfo($template, PATHINFO_FILENAME);
            $templateCheck = 'searching-form';
            if ($templateName
                && $templateName !== $templateCheck
                && (!$existingTemplateName || $existingTemplateName === $templateCheck)
            ) {
                $layoutData['template_name'] = $templateName;
                $pagesUpdated2[$siteSlug][$pageSlug] = $pageSlug;
            }
            unset($data['template']);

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

            $data['search_config'] ??= $data['search_page'] ?? 'default';
            unset($data['search_page']);

            $block->setData($data);
            $block->setLayoutData($layoutData);
        }
    }

    $entityManager->flush();

    if ($pagesUpdated) {
        $result = array_map('array_values', $pagesUpdated);
        $message = new PsrMessage(
            'The settings "heading" and "html" were removed from block Searching Form. New blocks "Heading" or "Html" were prepended to all blocks that had a filled heading or html. You may check pages for styles: {json}', // @translate
            ['json' => json_encode($result, 448)]
        );
        $messenger->addWarning($message);
        $logger->warn($message->getMessage(), $message->getContext());
    }

    if ($pagesUpdated2) {
        $result = array_map('array_values', $pagesUpdated2);
        $message = new PsrMessage(
            'The setting "template" was moved to the new block layout settings available since Omeka S v4.1. You may check pages for styles: {json}', // @translate
            ['json' => json_encode($result, 448)]
        );
        $messenger->addWarning($message);
        $logger->warn($message->getMessage(), $message->getContext());

        $message = new PsrMessage(
            'The template files for the block Searching Form should be moved from "view/common/block-layout" to "view/common/block-template" in your themes. You may check your themes for pages: {json}', // @translate
            ['json' => json_encode($result, 448)]
        );
        $messenger->addError($message);
        $logger->warn($message->getMessage(), $message->getContext());
    }

    $message = new PsrMessage(
        'New options were added in search config: the choice of the theme template (search/search) and an option to display the breadcrumbs.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.24', '<')) {
    // Add sort label.
    $sortLabel = $translate('Sort by');
    $sql = <<<SQL
        UPDATE `search_config`
        SET
            `settings` = REPLACE(`settings`, '"sort":{"fields":', '"sort":{"label":"$sortLabel","fields":')
        ;
        SQL;
    $connection->executeStatement($sql);

    // Add option to enable facets.
    $sql = <<<'SQL'
        UPDATE `search_config`
        SET
            `settings` = REPLACE(`settings`, '"display":{', '"display":{"facets":"after",')
        ;
        SQL;
    $connection->executeStatement($sql);
}

if (version_compare($oldVersion, '3.4.25', '<')) {
    $siteIds = $api->search('sites', [], ['returnScalar' => 'id'])->getContent();
    foreach ($siteIds as $siteId) {
        $siteSettings->setTargetId($siteId);
        $siteSettings->set('advancedsearch_redirect_itemset',
            $siteSettings->get('advancedsearch_redirect_itemset') ? 'first' : ''
        );
    }
    $message = new PsrMessage(
        'The option to redirect item set to search was improved to manage all pages.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.26', '<')) {
    // Fixed upgrade to 3.4.24.
    $sql = <<<'SQL'
        UPDATE `search_config`
        SET
            `settings` = REPLACE(
            REPLACE(
            REPLACE(
            REPLACE(
            REPLACE(
            `settings`,
            '"after""', '"after","'),
            '""search_filters"', ',","search_filters"'),
            '"after"search_filters"', '"after","search_filters"'),
            ':",', ':"",'),
            ':"}', ':""}')
        ;
        SQL;
    $connection->executeStatement($sql);

    // Add option "default_number" for advanced filters.
    $sortLabel = $translate('Sort by');
    $sql = <<<'SQL'
        UPDATE `search_config`
        SET
            `settings` = REPLACE(`settings`, '"max_number":', '"default_number":1,"max_number":')
        ;
        SQL;
    $connection->executeStatement($sql);
}

// Normalize name of a column early.
/** @see https://forum.omeka.org/t/problem-from-failed-update-from-advanced-search-3-4-27-to-3-4-44/27400/2 */
$sql = <<<'SQL'
        ALTER TABLE `search_config`
        CHANGE `path` `slug` varchar(190) NOT NULL AFTER `name`;
        SQL;
try {
    $connection->executeStatement($sql);
} catch (\Throwable $e) {
    // Already done.
}

if (version_compare($oldVersion, '3.4.28', '<')) {
    // TODO Move this in module Common in a new class "UpgradeTheme".
    // The previous version used shell commands, but they may be forbidden by some servers.
    $doUpgrade = !empty($config['advancedsearch_upgrade_3.4.28']);
    $stringsAndMessages = [
        'facetOptions' => [
            'strings' => [
                'themes/*/view/search/*' => [
                    '$facetActives(null, $activeFacets, $options)',
                ],
            ],
            'message' => 'The template for facets was simplified. See view/search/facets-list.phtml. Matching templates: {json}', // @translate
            'commands' => [
                // TODO Missing replacements: facetsOptions.
                'strtr' => [
                    'from_to' => [
                        <<<'PHP'
                        $facetActives(null, $activeFacets, $options)
                        PHP => <<<'PHP'
                            $facetActives(null, $activeFacets, $searchConfig->setting('facet'))
                            PHP,

                        <<<'PHP'
                        $facetElements = $isFacetModeButton ? $plugins->get('facetCheckboxes') : $plugins->get('facetLinks');
                        PHP => <<<'PHP'
                            $facetElements = $plugins->get('facetElements');
                            PHP,

                        '// Facet checkbox can be used in any case anyway, the js checks it.' . "\n" => '',

                        <<<'PHP'
                        $facetSelect = $plugins->get('facetSelect');
                        PHP . "\n" => '',

                        <<<'PHP'
                        $facetSelectRange = $plugins->get('facetSelectRange');
                        PHP . "\n" => '',

                        <<<'PHP'
                        $facetElementsTree = $isFacetModeButton ? $plugins->get('facetCheckboxesTree') : $plugins->get('facetLinksTree');
                        PHP . "\n" => '',

                        <<<'PHP'
                        <?php $facetType = empty($options['facets'][$name]['type']) ? 'Checkbox' : $options['facets'][$name]['type']; ?>
                        PHP . "\n" => '',

                        <<<'PHP'
                        <?php foreach ($facets as $name => $facetValues): ?>
                        PHP . "\n" => <<<'PHP'
                            <?php foreach ($facets as $name => $facetValues): ?>
                                            <?php $facetOptions = $searchFacets[$name]; ?>
                            PHP . "\n",

                        <<<'PHP'
                                        <?php if ($facetType === 'Select'): ?>
                                        <?= $facetSelect($name, $facetValues, $options) ?>
                                        <?php elseif ($facetType === 'SelectRange'): ?>
                                        <?= $facetSelectRange($name, $facetValues, $options) ?>
                                        <?php elseif ($facetType === 'Tree' || $facetType === 'Thesaurus'): ?>
                                        <?= $facetElementsTree($name, $facetValues, $options) ?>
                                        <?php else: ?>
                                        <?= $facetElements($name, $facetValues, $options) ?>
                                        <?php endif; ?>
                        PHP => <<<'PHP'
                                            <?= $facetElements($name, $facetValues, $facetOptions) ?>
                            PHP,

                        <<<'PHP'
                                    <?php if ($facetType === 'Select'): ?>
                                    <?= $facetSelect($name, $facetValues, $options) ?>
                                    <?php elseif ($facetType === 'SelectRange'): ?>
                                    <?= $facetSelectRange($name, $facetValues, $options) ?>
                                    <?php elseif ($facetType === 'Tree'): ?>
                                    <?= $facetElementsTree($name, $facetValues, $options) ?>
                                    <?php else: ?>
                                    <?= $facetElements($name, $facetValues, $options) ?>
                                    <?php endif; ?>
                        PHP => <<<'PHP'
                                        <?= $facetElements($name, $facetValues, $facetOptions) ?>
                            PHP,

                    ],
                    'message' => 'Command "{name}" #{index}/{total} for {key}: file #{count}/{count_total} {file} partially updated.', // @translate
                ],
            ],
        ],
        'facet_filters' => [
            'strings' => [
                'themes/*/view/search/*' => [
                    'facet_filters',
                ],
            ],
            'message' => 'The option "facet_filters" was removed. Update the theme to use facets instead. Matching templates: {json}', // @translate
        ],
        'facetLabel' => [
            'strings' => [
                'themes/*/view/search/*' => [
                    'facetLabel(',
                ],
            ],
            'message' => 'The view helper "facetLabel()" was removed. Update the theme and get the label directly from the each facet config: replace `$facetLabel($name)` by `$facetOptions[\'label\'] ?: $name)`. Matching templates: {json}', // @translate
            'commands' => [
                // TODO Missing replacements: to get facetsOptions.
                'strtr' => [
                    'from_to' => [
                        <<<'PHP'
                            $facetLabel = $plugins->get('facetLabel');
                            PHP . "\n" => '',
                        <<<'PHP'
                            $facetLabel($name)
                            PHP => <<<'PHP'
                                $facetOptions['label'] ?? $name)
                                PHP,
                    ],
                    'message' => 'Command "{name}" #{index}/{total} for {key}: file #{count}/{count_total} {file} partially updated.', // @translate
                ],
            ],
        ],
        'searchForm' => [
            'strings' => [
                'themes/*/view/common/block-layout/searching-form*' => [
                    'searchForm(',
                ],
                'themes/*/view/search/*' => [
                    'searchForm(',
                ],
            ],
            'message' => 'The view helper `searchForm()` was removed. You should replace it with `$searchConfig->renderForm([])`. Matching templates: {json}', // @translate
        ],
        'facets' => [
            'strings' => [
                'themes/*/view/search/*' => [
                    "search/facets'",
                ],
            ],
            'message' => 'The template "search/facets" was renamed "search/facets-list". Update it in your theme. Matching templates: {json}', // @translate
            'commands' => [
                'strtr' => [
                    'from_to' => [
                        "search/facets'" => "search/facets-list'",
                    ],
                ],
                'rename' => [
                    'from_to' => [
                        'search/facets.phtml' => 'search/facets-list.phtml',
                    ],
                ],
            ],
        ],
        'resource-list' => [
            'strings' => [
                'themes/*/view/search/*' => [
                    "search/resource-list'",
                ],
            ],
            'message' => 'The template "search/resource-list" was renamed "search/results". Update your theme. Matching templates: {json}', // @translate
            'commands' => [
                'strtr' => [
                    'from_to' => [
                        "search/resource-list'" => "search/results'",
                    ],
                ],
                'rename' => [
                    'from_to' => [
                        'search/resource-list.phtml' => 'search/results.phtml',
                    ],
                ],
            ],
        ],
        'results-header-footer' => [
            'strings' => [
                'themes/*/view/search/*' => [
                    "search/results-header'",
                    "search/results-footer'",
                ],
            ],
            'message' => 'The templates "search/results-header" and "search/results-footer" were replaced by "search/results-header-footer". Remove them in your theme. Matching templates: {json}', // @translate
        ],
        'per_pages' => [
            'strings' => [
                'themes/*/view/search/*' => [
                    "'per_pages'",
                ],
            ],
            'message' => 'The key "per_pages" was renamed "per_page". Update your theme. Matching templates: {json}', // @translate
            'commands' => [
                'strtr' => [
                    'from_to' => [
                        "'per_pages'" => "'per_page'",
                    ],
                ],
            ],
        ],
    ];
    $manageModuleAndResources = $this->getManageModuleAndResources();
    $results = [];
    foreach ($stringsAndMessages as $key => $stringsAndMessage) foreach ($stringsAndMessage['strings'] as $path => $strings) {
        $result = $skipThemeResults($manageModuleAndResources->checkStringsInFiles($strings, $path));
        if (!$result) {
            continue;
        } elseif (!$doUpgrade || empty($stringsAndMessage['commands'])) {
            $results[$key][] = $result;
            continue;
        }
        // Process upgrade of files.
        // This feature is not documented in readme and not officialy supported,
        // so at your own risk!
        $total = count($stringsAndMessage['commands']);
        $i = 0;
        foreach ($stringsAndMessage['commands'] as $commandName => $commandArgs) switch ($commandName) {
            default:
                ++$i;
                // For debug only.
                throw new \Exception('Command undefined');
            case 'rename':
                ++$i;
                $j = 0;
                foreach ($result as $filename) {
                    $from = OMEKA_PATH . '/' . $filename;
                    $newFilename = strtr($filename, $commandArgs['from_to']);
                    $to = OMEKA_PATH . '/' . $newFilename;
                    if ($from !== $to) {
                        $written = rename($from, $to);
                        if (!$written) {
                            $message = new PsrMessage(
                                'Command "{name}" #{index}/{total} for {key}: file #{count}/{count_total} {file} failed to be renamed {file_new}.', // @translate
                                ['name' => $commandName, 'index' => $i, 'total' => $total, 'key' => $key, 'count' => ++$j, 'count_total' => count($result), 'file' => $filename, 'file_new' => $newFilename]
                            );
                            $messenger->addError($message);
                            $logger->err($message->getMessage(), $message->getContext());
                        } else {
                            $message = new PsrMessage(
                                'Command "{name}" #{index}/{total} for {key}: file #{count}/{count_total} {file} successfully renamed {file_new}.', // @translate
                                ['name' => $commandName, 'index' => $i, 'total' => $total, 'key' => $key, 'count' => ++$j, 'count_total' => count($result), 'file' => $filename, 'file_new' => $newFilename]
                            );
                            $messenger->addSuccess($message);
                            $logger->notice($message->getMessage(), $message->getContext());
                        }
                    }
                }
                break;
            case 'strtr':
                ++$i;
                $j = 0;
                foreach ($result as $filename) {
                    $filepath = OMEKA_PATH . '/' . $filename;
                    $content = file_get_contents($filepath);
                    if ($content) {
                        $content = strtr($content, $commandArgs['from_to']);
                        $written = file_put_contents($filepath, $content);
                        if ($written === false) {
                            $message = new PsrMessage(
                                'Command "{name}" #{index}/{total} for {key}: file #{count}/{count_total}  {file} unwriteable.', // @translate
                                ['name' => $commandName, 'index' => $i, 'total' => $total, 'key' => $key, 'count' => ++$j, 'count_total' => count($result), 'file' => $filename]
                            );
                            $messenger->addError($message);
                            $logger->err($message->getMessage(), $message->getContext());
                        } else {
                            $message = new PsrMessage(
                                $commandArgs['message'] ?? 'Command "{name}" #{index}/{total} for {key}: file #{count}/{count_total}  {file} updated.', // @translate
                                ['name' => $commandName, 'index' => $i, 'total' => $total, 'key' => $key, 'count' => ++$j, 'count_total' => count($result), 'file' => $filename]
                            );
                            $messenger->addSuccess($message);
                            $logger->notice($message->getMessage(), $message->getContext());
                        }
                    } else {
                        $message = new PsrMessage(
                            'Command "{name}" #{index}/{total} for {key}: file #{count}/{count_total} {file} unreadable.', // @translate
                            ['name' => $commandName, 'index' => $i, 'total' => $total, 'key' => $key, 'count' => ++$j, 'count_total' => count($result), 'file' => $filename]
                        );
                        $messenger->addError($message);
                        $logger->err($message->getMessage(), $message->getContext());
                    }
                }
                break;
        }
    }
    if ($results) {
        $messages = [];
        $message = new PsrMessage(
            'The module may break the theme to manage new features, in particular for facets.' // @translate
        );
        $messages[] = $message;
        foreach ($results as $key => $result) {
            $message = new PsrMessage($stringsAndMessages[$key]['message'], ['json' => json_encode($result, 448)]);
            $logger->err($message->getMessage(), $message->getContext());
            $messages[] = $message;
        }
        $messenger->addErrors($messages);
    }

    $stringsAndMessages = [
        'searchingForm' => [
            'strings' => [
                'themes/*/common/search-form*' => [
                    'searchingForm(',
                ],
                'themes/*/view/common/block-layout/search*' => [
                    'searchingForm(',
                ],
                'themes/*/view/common/block-layout/searching-form*' => [
                    'searchingForm(',
                ],
                'themes/*/view/search/index/search*' => [
                    'searchingForm(',
                ],
            ],
            'message' => 'The view helper `searchingForm()` is deprecated. Replace it with `$searchConfig->renderForm([])`. Matching templates: {json}', // @translate
        ],
        'title' => [
            'strings' => [
                'themes/*/view/search/results.phtml' => [
                    '* @var string $title',
                ],
                'themes/*/view/search/resource-list.phtml' => [
                    '* @var string $title',
                ],
            ],
            'message' => 'The title of the result part is no more appended in template "search/resource-list" or "search/results", but in main search template. Update your theme. Matching templates: {json}', // @translate
        ],
    ];
    $manageModuleAndResources = $this->getManageModuleAndResources();
    $results = [];
    foreach ($stringsAndMessages as $key => $stringsAndMessage) foreach ($stringsAndMessage['strings'] as $path => $strings) {
        $result = $skipThemeResults($manageModuleAndResources->checkStringsInFiles($strings, $path));
        if ($result) {
            $results[$key][] = $result;
        }
    }
    if ($results) {
        foreach ($results as $key => $result) {
            $message = new PsrMessage($stringsAndMessages[$key]['message'], ['json' => json_encode($result, 448)]);
            $logger->warn($message->getMessage(), $message->getContext());
            $messenger->addWarning($message);
        }
    }

    // The process can be repeated in case of issue.

    // Update name of the navigation link.
    $sql = <<<'SQL'
        UPDATE `site`
        SET
            `navigation` = REPLACE(`navigation`, '"type":"searchPage"', '"type":"searchingPage"')
        ;
        SQL;
    $connection->executeStatement($sql);
    $sql = <<<'SQL'
        UPDATE `site`
        SET
            `navigation` = REPLACE(`navigation`, '"type":"search-page"', '"type":"searchingPage"')
        ;
        SQL;
    $connection->executeStatement($sql);

    // Normalize name of a column.
    $sql = <<<'SQL'
        ALTER TABLE `search_config`
        CHANGE `path` `slug` varchar(190) NOT NULL AFTER `name`
        ;
        SQL;
    try {
        $connection->executeStatement($sql);
    } catch (\Throwable $e) {
        // Already done.
    }

    // There may be issue with cache when changing a column name.
    if (function_exists('opcache_reset')) {
        opcache_reset();
    }
    if (function_exists('apcu_clear_cache')) {
        apcu_clear_cache();
    }
    @clearstatcache(true);

    $message = new PsrMessage(
        'New options were added in search config: the choice of the theme template (search/search) and an option to display the breadcrumbs.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'New options were added to define the thumbnail.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'It is now possible to sort by relevance with the internal querier.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'The default template for the list of results was updated to use css flex. Check your theme.' // @translate
    );
    $messenger->addWarning($message);

    if (array_key_exists('advancedsearch_skip_exception', $config)) {
        $message = new PsrMessage(
            'The key "{key}" can be removed from the file config/local.config.php.', // @translate
            ['key' => 'advancedsearch_skip_exception']
        );
        $messenger->addNotice($message);
    }
    if (array_key_exists('advancedsearch_upgrade_3.4.28', $config)) {
        $message = new PsrMessage(
            'The key "{key}" can be removed from the file config/local.config.php.', // @translate
            ['key' => 'advancedsearch_upgrade_3.4.28']
        );
        $messenger->addNotice($message);
    }
}

if (version_compare($oldVersion, '3.4.29', '<')) {
    // Updated search page.

    $message = new PsrMessage(
        'The html/css class names were simplified in the search page, in particular for facets. You should check your theme if you customized it.' // @translate
    );
    $messenger->addWarning($message);

    $stringsAndMessages = [
        'search-facet' => [
            'strings' => [
                'themes/*/view/search/*' => [
                    'search-facet',
                ],
            ],
            'message' => 'The template for facets was simplified. See view/search/facets-list.phtml. Matching templates: {json}', // @translate
        ],
    ];
    $manageModuleAndResources = $this->getManageModuleAndResources();
    $results = [];
    foreach ($stringsAndMessages as $key => $stringsAndMessage) foreach ($stringsAndMessage['strings'] as $path => $strings) {
        $result = $skipThemeResults($manageModuleAndResources->checkStringsInFiles($strings, $path));
        if (!$result) {
            continue;
        }
        $results[$key][] = $result;
    }
    if ($results) {
        foreach ($results as $key => $result) {
            $message = new PsrMessage($stringsAndMessages[$key]['message'], ['json' => json_encode($result, 448)]);
            $logger->err($message->getMessage(), $message->getContext());
            $messenger->addWarning($message);
        }
    }

    // Convert each facet as array to configure each of them separately.
    // Move mapping config to mapper.
    $qb = $connection->createQueryBuilder();
    $qb
        ->select('search_config.id', 'search_config.settings')
        ->from('search_config', 'search_config')
        ->where('search_config.settings IS NOT NULL')
        ->orderBy('search_config.id', 'asc');
    $searchConfigs = $connection->executeQuery($qb->getSQL())->fetchAllKeyValue();
    foreach ($searchConfigs as $id => $searchConfigSettings) {
        $searchConfigSettings = json_decode($searchConfigSettings, true);
        $facetConfig = $searchConfigSettings['facet'] ?? [];
        $facetMode = ($facetConfig['mode'] ?? null) === 'link' ? 'link' : 'button';
        // Invert option to filter available or all facets when option is set.
        if (isset($facetConfig['list']) || empty($facetConfig['display_list'])) {
            $facetList = ($facetConfig['list'] ?? '') === 'all' ? 'all' : 'available';
        } else {
            $facetList = ($facetConfig['display_list'] ?? '') === 'available' ? 'all' : 'available';
        }
        $facetConfigNew = [
            'label' => $facetConfig['label'] ?? $translate('Facets'),
            'label_no_facets' => $facetConfig['label_no_facets'] ?? $translate('No facets'),
            'mode' => $facetMode,
            'list' => $facetList,
            'display_active' => !empty($facetConfig['display_active']),
            'label_active_facets' => $facetConfig['label_active_facets'] ?? $translate('Active facets'),
            'display_submit' => $facetConfig['display_submit'] ?? 'above',
            'label_submit' => $facetConfig['label_submit'] ?? $translate('Apply facets'),
            'display_reset' => $facetConfig['display_reset'] ?? 'above',
            'label_reset' => $facetConfig['label_reset'] ?? $translate('Reset facets'),
            'facets' => [],
        ];
        $languages = $searchConfigSettings['facet']['languages'] ?? [];
        $order = $searchConfigSettings['facet']['order'] ?? '';
        $limit = (int) ($searchConfigSettings['facet']['limit'] ?? 25);
        $displayCount = !empty($searchConfigSettings['facet']['display_count']);
        foreach ($searchConfigSettings['facet']['facets'] ?? [] as $facetKey => $facet) {
            if (!is_array($facet)) {
                $facet = ['field' => is_string($facet) ? $facet : (string) $facetKey];
            }
            $field = $facet['field'] ?? $facet['name'] ?? (is_string($facetKey) ? $facetKey : null);
            if (!$field) {
                continue;
            }
            // Options are no more used for facets.
            $optionsOptions = empty($facet['options'])
                ? []
                : (is_scalar($facet['options']) ? [$facet['options']] : $facet['options']);
            $newFacet = [
                'field' => $field,
                'languages' => $facet['languages'] ?? $languages,
                'label' => $facet['label'] ?? $field,
                'type' => empty($facet['type']) ? 'Checkbox' : $facet['type'],
                'order' => $facet['order'] ?? $order,
                'limit' => $facet['limit'] ?? $limit,
                'display_count' => $facet['display_count'] ?? $displayCount,
                // Store the facet mode in each facet to simplify theme.
                'mode' => $facetMode,
            ];
            // Until this version, only two options were managed for facets:
            // thesaurus and main types, exclusively.
            if (strcasecmp($newFacet['type'], 'thesaurus') === 0) {
                if (empty($optionsOptions)) {
                    $newFacet['thesaurus'] = 0;
                } elseif (count($optionsOptions) === 1) {
                    $newFacet['thesaurus'] = (int) reset($optionsOptions);
                } else {
                    $newFacet['thesaurus'] = empty($optionsOptions['id']) && empty($optionsOptions['thesaurus'])
                        ? (int) reset($optionsOptions)
                        : (int) ($optionsOptions['thesaurus'] ?? $optionsOptions['id'] ?? 0);
                }
            } elseif ($optionsOptions) {
                $newFacet['main_types'] = $optionsOptions;
            }
            $facetConfigNew['facets'][$field] = $newFacet;
        }
        $searchConfigSettings['facet'] = $facetConfigNew;
        $connection->executeStatement(
            'UPDATE `search_config` SET `settings` = :settings WHERE `id` = :id',
            [
                'settings' => json_encode($searchConfigSettings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'id' => $id,
            ],
            [
                'settings' => \Doctrine\DBAL\ParameterType::STRING,
                'id' => \Doctrine\DBAL\ParameterType::INTEGER,
            ],
        );
    }

    $message = new PsrMessage(
        'It is now possible to have a specific config for each facet (index, type, size, display, etc.).' // @translate
    );
    $messenger->addSuccess($message);

    // Check for internal querier.
    $qb = $connection->createQueryBuilder();
    $qb
        ->select('search_config.id')
        ->from('search_config', 'search_config')
        ->innerJoin('search_config', 'search_engine', 'search_engine', 'search_engine.id = search_config.engine_id')
        ->where($qb->expr()->eq('search_engine.adapter', ':adapter'))
        ->orderBy('search_engine.id', 'asc');
    $searchConfigs = $connection->executeQuery($qb->getSQL(), ['adapter' => 'internal'])->fetchFirstColumn();
    if ($searchConfigs) {
        $message = new PsrMessage(
            'The option to display available or all facets was inverted and the same for the internal engine.' // @translate
        );
        $messenger->addWarning($message);
    }
}

if (version_compare($oldVersion, '3.4.31', '<')) {
    // Check for upgraded features.
    $stringsAndMessages = [
        'settings-search' => [
            'strings' => [
                'themes/*/view/search/*' => [
                    "etting('search',",
                ],
            ],
            'message' => 'The search config setting "search" was renamed "request". Check your theme. Matching templates: {json}', // @translate
        ],
        'settings-autosuggest' => [
            'strings' => [
                'themes/*/view/search/*' => [
                    "etting('autosuggest',",
                ],
            ],
            'message' => 'The search config setting "autosuggest" was renamed "q" and sub-settings too. Check your theme. Matching templates: {json}', // @translate
        ],
        'settings-per-page-list' => [
            'strings' => [
                'themes/*/view/search/*' => [
                    "etting('pagination', 'per_page')",
                ],
            ],
            'message' => 'The search config setting "pagination/per_page" was renamed "display/per_page_list". Check your theme. Matching templates: {json}', // @translate
        ],
        'settings-sort' => [
            'strings' => [
                'themes/*/view/search/*' => [
                    "etting('sort',",
                ],
            ],
            'message' => 'The search config setting "sort/fields" was renamed "display/sort_list" and label "sort/label" was renamed "display/label_sort". Check your theme. Matching templates: {json}', // @translate
        ],
        'resource-name' => [
            'strings' => [
                'themes/*/view/search/*' => [
                    '$resourceName',
                ],
            ],
            'message' => 'The variable "$resourceName" was renamed "$resourceType". Check your theme. Matching templates: {json}', // @translate
        ],
        'search-sort-urls' => [
            'strings' => [
                'themes/*/view/search/*' => [
                    'search-sort-urls',
                ],
            ],
            'message' => 'The template for sort-selector was simplified. See view/search/sort-selector.phtml. Check your theme. Matching templates: {json}', // @translate
        ],
        'searching-filters' => [
            'strings' => [
                'themes/*/view/search/*' => [
                    'searchingFilters(',
                ],
            ],
            'message' => 'The use of the view helper searchingFilters() is deprecated. Use $searchConfig->renderSearchFilters() instead. Check your theme. Matching templates: {json}', // @translate
        ],
    ];
    $manageModuleAndResources = $this->getManageModuleAndResources();
    $results = [];
    foreach ($stringsAndMessages as $key => $stringsAndMessage) foreach ($stringsAndMessage['strings'] as $path => $strings) {
        $result = $skipThemeResults($manageModuleAndResources->checkStringsInFiles($strings, $path));
        if (!$result) {
            continue;
        }
        $results[$key][] = $result;
    }
    if ($results) {
        foreach ($results as $key => $result) {
            $message = new PsrMessage($stringsAndMessages[$key]['message'], ['json' => json_encode($result, 448)]);
            $logger->err($message->getMessage(), $message->getContext());
            $messenger->addWarning($message);
        }
    }

    // Add a unique name as key to filters.
    $qb = $connection->createQueryBuilder();
    $qb
        ->select('id', 'settings')
        ->from('search_engine', 'search_engine')
        // Only upgrade internal options.
        ->where('adapter = "internal"')
        ->orderBy('id', 'asc');
    $searchEngineSettings = $connection->executeQuery($qb->getSQL())->fetchAllKeyValue();
    foreach ($searchEngineSettings as $key => $searchEngineSetting) {
        $searchEngineSettings[$key] = json_decode($searchEngineSetting, true) ?: [];
    }

    $qb = $connection->createQueryBuilder();
    $qb
        ->select('id', 'engine_id')
        ->from('search_config', 'search_config')
        ->orderBy('id', 'asc');
    $searchConfigsEngines = $connection->executeQuery($qb->getSQL())->fetchAllKeyValue();

    $qb = $connection->createQueryBuilder();
    $qb
        ->select('id', 'settings')
        ->from('search_config', 'search_config')
        ->orderBy('id', 'asc');
    $searchConfigsSettings = $connection->executeQuery($qb->getSQL())->fetchAllKeyValue();
    foreach ($searchConfigsSettings as $id => $searchConfigSettings) {
        $searchEngineId = $searchConfigsEngines[$id] ?? null;
        // Renamed the main option for request.
        $searchConfigSettings = json_decode($searchConfigSettings, true) ?: [];
        $searchConfigSettings = ['request' => $searchConfigSettings['search'] ?? []] + $searchConfigSettings;
        unset($searchConfigSettings['search']);
        // Renamed the option "autosuggest" as "q".
        $autoSuggest = $searchConfigSettings['autosuggest'] ?? null;
        if ($autoSuggest) {
            // suggest limit is an old setting.
            $searchConfigSettings['q'] = $autoSuggest;
            $searchConfigSettings['q']['suggester'] = $autoSuggest['suggester'] ?? null;
            $searchConfigSettings['q']['suggest_url'] = $autoSuggest['url'] ?? null;
            $searchConfigSettings['q']['suggest_url_param_name'] = $autoSuggest['url_param_name'] ?? null;
            $searchConfigSettings['q']['suggest_limit'] = $autoSuggest['limit'] ?? null;
            $searchConfigSettings['q']['suggest_fill_input'] = $autoSuggest['fill_input'] ?? null;
            unset($searchConfigSettings['autosuggest'], $searchConfigSettings['q']['url'], $searchConfigSettings['q']['url_param_name'], $searchConfigSettings['q']['limit'], $searchConfigSettings['q']['fill_input']);
        }
        // Move a request settings to "q".
        $searchConfigSettings['q']['fulltext_search'] = $searchConfigSettings['request']['fulltext_search'] ?? null;
        unset($searchConfigSettings['request']['fulltext_search']);
        if (!empty($searchEngineSettings[$searchEngineId])) {
            // Append internal adapter settings to "q".
            $searchConfigSettings['q']['default_search_partial_word'] = !empty($searchEngineSettings[$searchEngineId]['adapter']['default_search_partial_word']);
            // Append internal adapter multi-fields to "index/aliases".
            $searchConfigSettings['index']['aliases'] = $searchEngineSettings[$searchEngineId]['adapter']['multifields'] ?? [];
        }
        // Renamed the option "sort".
        $searchConfigSettings['display']['label_sort'] = $searchConfigSettings['sort']['label'] ?? $searchConfigSettings['display']['label_sort'] ?? null;
        $searchConfigSettings['display']['sort_list'] = $searchConfigSettings['sort']['fields'] ?? $searchConfigSettings['display']['sort_list'] ?? [];
        unset($searchConfigSettings['sort']);
        // Renamed the option "pagination".
        $searchConfigSettings['display']['per_page_list'] = $searchConfigSettings['pagination']['per_pages'] ?? $searchConfigSettings['display']['per_page_list'] ?? [];
        unset($searchConfigSettings['pagination']);
        // Add sort by relevance for internal engine.
        if (!empty($searchEngineSettings[$searchEngineId])) {
            $searchConfigSettings['display']['sort_list']['relevance desc'] ??= ['name' => 'relevance desc', 'label' => $translate('Relevance')];
        }
        // Set old options.
        $searchConfigSettings['display']['by_resource_type'] = true;
        $filters = [];
        foreach ($searchConfigSettings['form']['filters'] ?? [] as $key => $filter) {
            if (!is_array($filter)) {
                continue;
            }
            $field = $filter['field'] ?? $filter['name'] ?? (is_string($key) ? $key : '');
            $type = $filter['type'] ?? '';

            // Normally, there is only one advanced.
            if ($field === 'advanced' || $key === 'advanced' || mb_strtolower($type) === 'advanced') {
                // Key is always "advanced" for advanced filters, so no
                // duplicate.
                $name = 'advanced';
                $type = 'Advanced';
                // Preserve sub-options of advanced filter, if any, before
                // normalizing keys so that values stored under the legacy
                // "options" sub-key are not lost.
                if (!empty($filter['options']) && is_array($filter['options'])) {
                    foreach ($filter['options'] as $optKey => $optVal) {
                        if (!array_key_exists($optKey, $filter)) {
                            $filter[$optKey] = $optVal;
                        }
                    }
                }
                // Normalize some keys.
                $filter['default_number'] = isset($filter['default_number']) ? (int) $filter['default_number'] : 1;
                $filter['max_number'] = isset($filter['max_number']) ? (int) $filter['max_number'] : 10;
                $filter['field_joiner'] = isset($filter['field_joiner']) ? !empty($filter['field_joiner']) : true;
                $filter['field_joiner_not'] = isset($filter['field_joiner_not']) ? !empty($filter['field_joiner_not']) : true;
                $filter['field_operator'] = isset($filter['field_operator']) ? !empty($filter['field_operator']) : true;
                $filter['field_operators'] = isset($filter['field_operators']) ? (array) $filter['field_operators'] : [];
                // Move advanced fields as last key for end user.
                $filterFields = $filter['fields'] ?? [];
                unset($filter['fields']);
                $filter['fields'] = $filterFields;
            } else {
                if (!$field) {
                    continue;
                }
                // Normally, there is no name. The key is numeric, except when
                // the upgrade is done twice,
                $name = $filter['name'] ?? (is_numeric($key) ? $field : $key);
                $name = mb_strtolower(strtr($name, ['-' => '_',  ':' => '_']));
                if (isset($filters[$name])) {
                    $name .= '_' . $key;
                }
                // Simplify Omeka types: they are now deducted from the field.
                if (mb_strtolower(mb_substr($type, 0, 5)) === 'omeka') {
                    $type = trim(substr($type, 5), '/');
                    // Force type for specific fields.
                    $cleanField = preg_replace('/[^a-z]+/u', '', strtolower($field));
                    if (substr($cleanField, 0, 12) === 'resourcename' || substr($cleanField, 0, 12) === 'resourcetype') {
                        $type = 'Select';
                    } elseif ((substr($cleanField, 0, 2) === 'id' || substr($cleanField, 0, 3) === 'oid')
                        && (substr($cleanField, 0, 10) !== 'identifier')
                    ) {
                        $type = 'Select';
                    } elseif (substr($cleanField, 0, 8) === 'ispublic' || substr($cleanField, 0, 9) === 'oispublic') {
                        $type = 'Checkbox';
                    } elseif (substr($cleanField, 0, 5) === 'owner' || substr($cleanField, 0, 6) === 'oowner') {
                        $type = 'Select';
                    } elseif (substr($cleanField, 0, 4) === 'site' || substr($cleanField, 0, 5) === 'osite') {
                        $type = 'Select';
                    } elseif (substr($cleanField, 0, 13) === 'resourceclass' || substr($cleanField, 0, 14) === 'oresourceclass') {
                        $type = 'Select';
                    } elseif (substr($cleanField, 0, 16) === 'resourcetemplate' || substr($cleanField, 0, 17) === 'oresourcetemplate') {
                        $type = 'Select';
                    } elseif (substr($cleanField, 0, 7) === 'itemset' || substr($cleanField, 0, 8) === 'oitemset') {
                        $type = 'Select';
                    } elseif (substr($cleanField, 0, 6) === 'access' || substr($cleanField, 0, 7) === 'oaccess') {
                        $type = 'Select';
                    } elseif (substr($cleanField, 0, 12) === 'itemsetstree' || substr($cleanField, 0, 13) === 'oitemsetstree') {
                        $type = 'Tree';
                    } elseif (substr($cleanField, 0, 9) === 'thesaurus' || substr($cleanField, 0, 10) === 'othesaurus') {
                        $type = 'Thesaurus';
                    } else {
                        $message = new PsrMessage(
                            'The search type "{type}" is no more managed and should be migrated manually in search config #{search_config_id}.', // @translate
                            ['type' => $filter['type'], 'search_config_id' => $id]
                        );
                        $messenger->addWarning($message);
                    }
                }
                // Renamed DateRange.
                if ($type === 'DateRange') {
                    $type = 'RangeDouble';
                    $filter['options']['first_digits'] = true;
                } elseif ($type === 'ItemSetsTree') {
                    $type = 'Tree';
                }
                // Manage specific options for filters.
                // Use the old process of MainSearchForm to get values options.
                if (array_key_exists('options', $filter)) {
                    if (strcasecmp($type, 'thesaurus') === 0) {
                        if (empty($filter['options']['id']) && empty($filter['options']['thesaurus'])) {
                            $filter['thesaurus'] = (int) reset($filter['options']);
                        } else {
                            $filter['thesaurus'] = (int) ($filter['options']['thesaurus'] ?? $filter['options']['id'] ?? 0);
                        }
                    } elseif (strcasecmp($type, 'checkbox') === 0 && count($filter['options']) === 2) {
                        $filter['unchecked_value'] = reset($filter['options']);
                        $filter['checked_value'] = end($filter['options']);
                    } elseif (strcasecmp($type, 'hidden') === 0) {
                        $filter['value'] = is_scalar($filter['options']) ? (string) $filter['options'] : reset($filter['options']);
                    } else {
                        if (is_string($filter['options'])) {
                            // TODO Explode may use another string than "|".
                            $filter['options'] = ['value_options' => array_filter(array_map('trim', explode('|', $filter['options'])), 'strlen')];
                        } elseif (!is_array($filter['options'])) {
                            $filter['options'] = ['value_options' => [(string) $filter['options'] => (string) $filter['options']]];
                        } elseif (array_key_exists('value_options', $filter['options'])) {
                            // Already migrated.
                        } else {
                            $filter['options'] = ['value_options' => $filter['options']];
                        }
                        // Avoid issue with duplicates.
                        // Avoid issue with duplicates.
                        // Check if options values contain only scalar first:
                        // issue may occur when the upgrade is done multiple
                        // times.
                        if ($filter['options']['value_options'] && !array_filter($filter['options']['value_options'], 'is_array')) {
                            // Filter out non-string/non-integer values (null, bool, float) to avoid array_flip() warning.
                            $filter['options']['value_options'] = array_filter($filter['options']['value_options'], function ($v) { return is_string($v) || is_int($v); });
                            $filter['options']['value_options'] = array_filter(array_keys(array_flip($filter['options']['value_options'])), 'strlen');
                        }
                    }
                }
            }
            unset($filter['options']);

            if (empty($type)) {
                unset($filter['type']);
            } else {
                $filter['type'] = $type;
            }
            unset($filter['name']);
            $filters[$name] = $filter;
        }

        // Auto-populate form.filters from index.aliases when filters
        // were not explicitly configured (pre-3.4.31 behavior).
        if (empty($filters) && !empty($searchConfigSettings['index']['aliases'])) {
            foreach ($searchConfigSettings['index']['aliases'] as $aliasName => $alias) {
                $name = mb_strtolower(strtr($aliasName, ['-' => '_', ':' => '_']));
                $filters[$name] = [
                    'field' => $aliasName,
                    'label' => $alias['label'] ?? $aliasName,
                ];
            }
        }

        // Manage advanced filters separately, except label, field and type.
        $advanced = $filters['advanced'] ?? [];
        if ($advanced) {
            $filters['advanced'] = [
                'field' => 'advanced',
                'label' => $advanced['label'] ?? '',
                'type' => 'Advanced',
            ];
            unset($advanced['field'], $advanced['label'], $advanced['type']);
        }

        $searchConfigSettings['form']['filters'] = $filters;
        $searchConfigSettings['form']['advanced'] = $advanced;

        foreach ($searchConfigSettings as $k => $v) {
            if ($v === null || $v === '' || $v === []) {
                unset($searchConfigSettings[$k]);
            } elseif (is_array($v)) {
                foreach ($v as $kk => $vv) {
                    if ($vv === null || $vv === '' || $vv === []) {
                        unset($searchConfigSettings[$k][$kk]);
                    }
                }
            }
        }

        $sql = 'UPDATE `search_config` SET `settings` = ? WHERE `id` = ?;';
        $connection->executeStatement($sql, [json_encode($searchConfigSettings, 320), $id]);
    }

    // Engines.
    $sql = <<<'SQL'
        UPDATE `search_engine`
        SET
            `settings` = REPLACE(`settings`, '"resources":', '"resource_types":')
        ;
        SQL;
    $connection->executeStatement($sql);

    // Suggest.
    $sql = 'UPDATE `search_suggester` SET `name` = ? WHERE `name` = ?;';
    $connection->executeStatement($sql, [$translate('Main index'), 'Internal suggester (sql)']);

    $siteIds = $api->search('sites', [], ['returnScalar' => 'id'])->getContent();
    foreach ($siteIds as $siteId) {
        $siteSettings->setTargetId($siteId);
        $siteSettings->set('advancedsearch_property_improved', true);
    }
    $settings->set('advancedsearch_property_improved', true);

    $message = new PsrMessage(
        'The form simple filters is now simpler to manage.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'Each simple filter can have a specific input type instead of a html input text. When a specific type is set, it is automatically filled with values from the field.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'Filters are now standard Omeka or Laminas html elements, so any options and attributes can be passed from the config.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'The advanced filters was restructured and new options were added to manage most common needs.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'The autosuggester is now auto-submitting the selected suggestion. An option was added to keep old behavior (fill the input and stay on form).' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'The autosuggester can be enabled for any filter in advanced search form.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'It is now possible to display all resources (item sets, items, etc.) together in results or to separate them, like in previous versions.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'A new element was added to the standard advanced search for a thumbnail attached to a resource.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'A new element was added to the standard advanced search to filter properties. It allows to avoid to override the default element to search properties. An option is added in main settings and site settings to set them.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'You should check all your search engines: form, filters, results, sort, facets. It may be simpler to remove all your specific search files and to update only the css.' // @translate
    );
    $messenger->addWarning($message);
}

if (version_compare($oldVersion, '3.4.32', '<')) {
    $qb = $connection->createQueryBuilder();
    $qb
        ->select('id', 'settings')
        ->from('search_config', 'search_config')
        ->orderBy('id', 'asc');
    $searchConfigsSettings = $connection->executeQuery($qb->getSQL())->fetchAllKeyValue();
    foreach ($searchConfigsSettings as $id => $searchConfigSettings) {
        $searchEngineId = $searchConfigsEngines[$id] ?? null;
        $searchConfigSettings = json_decode($searchConfigSettings, true) ?: [];
        $facetMode = $searchConfigSettings['facet']['mode'] ?? '';
        if ($facetMode === 'link') {
            foreach ($searchConfigSettings['facet']['facets'] ?? [] as $key => $facet) {
                if (!is_array($facet)) {
                    continue;
                }
                $facetType = $searchConfigSettings['facet']['facets'][$key]['type'] ?? '';
                if (in_array($facetType, ['', 'Checkbox'])) {
                    $searchConfigSettings['facet']['facets'][$key]['type'] = 'Link';
                } elseif (in_array($facetType, ['', 'Tree'])) {
                    $searchConfigSettings['facet']['facets'][$key]['type'] = 'TreeLink';
                } elseif (in_array($facetType, ['', 'Thesaurus'])) {
                    $searchConfigSettings['facet']['facets'][$key]['type'] = 'ThesaurusLink';
                }
                $searchConfigSettings['facet']['facets'][$key]['mode'] = 'link';
            }
            $sql = 'UPDATE `search_config` SET `settings` = ? WHERE `id` = ?;';
            $connection->executeStatement($sql, [json_encode($searchConfigSettings, 320), $id]);
        }
    }
}

if (version_compare($oldVersion, '3.4.33', '<')) {
    // Display item sets first in results when they are separated.
    $qb = $connection->createQueryBuilder();
    $qb
        ->select('id', 'settings')
        ->from('search_engine', 'search_engine')
        ->orderBy('id', 'asc');
    $searchEngineSettings = $connection->executeQuery($qb->getSQL())->fetchAllKeyValue();
    foreach ($searchEngineSettings as $id => $searchEngineSettings) {
        $searchEngineSettings = json_decode($searchEngineSettings, true) ?: [];
        $resourceTypes = $searchEngineSettings['resource_types'] ?? ['items'];
        if ($pos = array_search('item_sets', $resourceTypes)) {
            unset($resourceTypes[$pos]);
            array_unshift($searchEngineSettings['resource_types'], 'item_sets');
            $searchEngineSettings['resource_types'] = array_values(array_unique($searchEngineSettings['resource_types']));
            $sql = 'UPDATE `search_engine` SET `settings` = ? WHERE `id` = ?;';
            $connection->executeStatement($sql, [json_encode($searchEngineSettings, 320), $id]);
        }
    }
}

if (version_compare($oldVersion, '3.4.34', '<')) {
    $message = new PsrMessage(
        'It is now possible to configure a search engine to index only public resources.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.35', '<')) {
    $siteIds = $api->search('sites', [], ['returnScalar' => 'id'])->getContent();
    foreach ($siteIds as $siteId) {
        $siteSettings->setTargetId($siteId);
        // The old default was "first", but the new one is "browse".
        $redirect = $siteSettings->get('advancedsearch_redirect_itemset', 'browse') ?: 'browse';
        if ($redirect === 'first') {
            $siteSettings->set('advancedsearch_redirect_itemset_browse', []);
            $siteSettings->set('advancedsearch_redirect_itemset_search', []);
            $siteSettings->set('advancedsearch_redirect_itemset_search_first', ['all']);
            $siteSettings->set('advancedsearch_redirect_itemset_page_url', []);
            $siteSettings->set('advancedsearch_redirect_itemsets', ['default' => 'first']);
        } elseif ($redirect === 'all') {
            $siteSettings->set('advancedsearch_redirect_itemset_browse', []);
            $siteSettings->set('advancedsearch_redirect_itemset_search', ['all']);
            $siteSettings->set('advancedsearch_redirect_itemset_search_first', []);
            $siteSettings->set('advancedsearch_redirect_itemset_page_url', []);
            $siteSettings->set('advancedsearch_redirect_itemsets', ['default' => 'search']);
        } else {
            $siteSettings->set('advancedsearch_redirect_itemset_browse', ['all']);
            $siteSettings->set('advancedsearch_redirect_itemset_search', []);
            $siteSettings->set('advancedsearch_redirect_itemset_search_first', []);
            $siteSettings->set('advancedsearch_redirect_itemset_page_url', []);
            $siteSettings->set('advancedsearch_redirect_itemsets', ['default' => 'browse']);
        }
        // The old option is not removed for now for compatibility with old themes (search, links).
        // $siteSettings->delete('advancedsearch_redirect_itemset');
    }

    $message = new PsrMessage(
        'It is now possible to configure the redirect to search for each item set separately in site settings.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'Any item set can be redirected to the search page or any site page or url.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.36', '<')) {
    $strings = [
        'name="reset"',
        "->has('reset')",
    ];
    $manageModuleAndResources = $this->getManageModuleAndResources();
    $result = $skipThemeResults($manageModuleAndResources->checkStringsInFiles($strings, 'themes/*/view/search/*'));
    if ($result) {
        $message = new PsrMessage(
            'The form element "reset" was renamed "form-reset" to avoid issues with javascript. You should fix your theme first: {json}', // @translate
            ['json' => json_encode($result, 448)]
        );
        $logger->err($message->getMessage(), $message->getContext());
        // throw new \Omeka\Module\Exception\ModuleCannotInstallException((string) $message->setTranslator($translator));
    }

    $settings->delete('advancedsearch_configs');

    // Fixes navigation issues: make search configs available when they are used
    // in site navigation.
    // Adapted from \Omeka\Site\Navigation\Translator::ToZend().
    $listNavSearchConfigs = null;
    $listNavSearchConfigs = function (array $linksIn, array &$navSearchConfigs) use (&$listNavSearchConfigs) {
        foreach ($linksIn as $data) {
            if ($data['type'] === 'searchingPage') {
                $navSearchConfigs[] = $data['data']['advancedsearch_config_id'];
            }
            if (!empty($data['links'])) {
                $listNavSearchConfigs($data['links'], $navSearchConfigs);
            }
        }
        return $navSearchConfigs;
    };
    // Navigation is not a scalar field, so use full site representation.
    $sites = $api->search('sites')->getContent();
    foreach ($sites as $site) {
        $navSearchConfigs = [];
        $listNavSearchConfigs($site->navigation() ?: [], $navSearchConfigs);
        if ($navSearchConfigs) {
            $siteSettings->setTargetId($site->id());
            $searchConfigIdsForSite = $siteSettings->get('advancedsearch_configs', []);
            $searchConfigIdsForSite = array_unique(array_filter(array_map('intval', $searchConfigIdsForSite)));
            sort($searchConfigIdsForSite);
            $newSearchConfigIdsForSite = array_unique(array_filter(array_map('intval', array_merge($searchConfigIdsForSite, $navSearchConfigs))));
            sort($newSearchConfigIdsForSite);
            if ($searchConfigIdsForSite !== $newSearchConfigIdsForSite) {
                $siteSettings->set('advancedsearch_configs', $newSearchConfigIdsForSite);
                $message = new PsrMessage(
                    'Some search page configs were enabled for site "{site_slug}", because the navigation uses them.', // @translate
                    ['site_slug' => $site->slug()]
                );
                $messenger->addWarning($message);
            }
        }
    }
}

if (version_compare($oldVersion, '3.4.37', '<')) {
    $strings = [
        "etting('display',",
    ];
    $manageModuleAndResources = $this->getManageModuleAndResources();
    $result = $skipThemeResults($manageModuleAndResources->checkStringsInFiles($strings, 'themes/*/view/search/*'));
    if ($result) {
        $message = new PsrMessage(
            'The search config setting "display" was renamed "results". Check your theme. Matching templates: {json}', // @translate
            ['json' => json_encode($result, 448)]
        );
        $logger->err($message->getMessage(), $message->getContext());
        $messenger->addError($message);
    }

    $siteIds = $api->search('sites', [], ['returnScalar' => 'id'])->getContent();
    foreach ($siteIds as $siteId) {
        $siteSettings->setTargetId($siteId);
        $siteSettings->set('advancedsearch_metadata_improved', true);
        $siteSettings->set('advancedsearch_media_type_improved', true);
    }
    $settings->set('advancedsearch_metadata_improved', true);
    $settings->set('advancedsearch_media_type_improved', true);

    $listSearchFields = $localConfig['advancedsearch']['search_fields'] ?: [];
    $defaultSelectedSearchFieldsAdmin = [];
    $defaultSelectedSearchFieldsSite = [];
    foreach ($listSearchFields as $key => $searchField) {
        if (!array_key_exists('default_admin', $searchField) || $searchField['default_admin'] === true) {
            $defaultSelectedSearchFieldsAdmin[] = $key;
        }
        if (!array_key_exists('default_site', $searchField) || $searchField['default_site'] === true) {
            $defaultSelectedSearchFieldsSite[] = $key;
        }
    }
    $settings->set('advancedsearch_search_fields', $defaultSelectedSearchFieldsAdmin);
    foreach ($siteIds as $siteId) {
        $siteSettings->setTargetId($siteId);
        $current = $siteSettings->get('advancedsearch_search_fields', $defaultSelectedSearchFieldsSite);
        $siteSettings->set('advancedsearch_search_fields', $current ?: $defaultSelectedSearchFieldsSite);
    }

    $message = new PsrMessage(
        'New site settings and main settings were added to manage standard search form or improved search elements.' // @translate
    );
    $messenger->addSuccess($message);

    $qb = $connection->createQueryBuilder();
    $qb
        ->select('id', 'settings')
        ->from('search_config', 'search_config')
        ->orderBy('id', 'asc');
    $searchConfigsSettings = $connection->executeQuery($qb->getSQL())->fetchAllKeyValue();
    foreach ($searchConfigsSettings as $id => $searchConfigSettings) {
        $searchConfigSettings = json_decode($searchConfigSettings, true) ?: [];
        if (!isset($searchConfigSettings['results'])) {
            $searchConfigSettings = ['results' => $searchConfigSettings['display'] ?? []] + $searchConfigSettings;
            unset($searchConfigSettings['display']);
        }
        $sql = 'UPDATE `search_config` SET `settings` = ? WHERE `id` = ?;';
        $connection->executeStatement($sql, [json_encode($searchConfigSettings, 320), $id]);
    }

    // Engines.
    $sql = <<<'SQL'
        UPDATE `search_engine`
        SET
            `settings` = REPLACE(`settings`, '"adapter":', '"engine_adapter":')
        ;
        SQL;
    $connection->executeStatement($sql);
}

if (version_compare($oldVersion, '3.4.38', '<')) {
    $qb = $connection->createQueryBuilder();
    $qb
        ->select('id', 'settings')
        ->from('search_config', 'search_config')
        ->orderBy('id', 'asc');
    $searchConfigsSettings = $connection->executeQuery($qb->getSQL())->fetchAllKeyValue();
    foreach ($searchConfigsSettings as $id => $searchConfigSettings) {
        $searchConfigSettings = json_decode($searchConfigSettings, true) ?: [];
        $searchConfigSettings['form']['rft'] = $searchConfigSettings['q']['fulltext_search']
            ?? $searchConfigSettings['form']['rft'] ?? null;
        unset($searchConfigSettings['q']['fulltext_search']);
        if (empty($searchConfigSettings['index']['aliases']['full_text'])) {
            $searchConfigSettings['index']['aliases']['full_text'] = [
                'name' => 'full_text',
                'label' => $translate('Full text'), // @translate
                'fields' => [
                    'bibo:content',
                    'extracttext:extracted_text',
                ],
            ];
        }
        $sql = 'UPDATE `search_config` SET `settings` = ? WHERE `id` = ?;';
        $connection->executeStatement($sql, [json_encode($searchConfigSettings, 320), $id]);
    }

    $message = new PsrMessage(
        'The option "Record or Full text" is now configurable with alias "full_text" to define properties with full text.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.39', '<')) {
    $settings->delete('advancedsearch_property_improved');
    $settings->delete('advancedsearch_resource_metadata_improved');
    $settings->delete('advancedsearch_media_type_improved');
    $siteIds = $api->search('sites', [], ['returnScalar' => 'id'])->getContent();
    foreach ($siteIds as $siteId) {
        $siteSettings->setTargetId($siteId);
        $siteSettings->delete('advancedsearch_property_improved');
        $siteSettings->delete('advancedsearch_resource_metadata_improved');
        $siteSettings->delete('advancedsearch_media_type_improved');
    }
}

if (version_compare($oldVersion, '3.4.40', '<')) {
    if (!$this->isModuleActive('Reference')) {
        $messenger->addWarning('The module Reference is required to use the facets with the default internal adapter, but not for the Solr adapter.'); // @translate
    } elseif (!$this->isModuleVersionAtLeast('Reference', '3.4.52')) {
        $messenger->addWarning(new PsrMessage(
            'The module {module} should be upgraded to version {version} or later.', // @translate
            ['module' => 'Reference', 'version' => '3.4.52']
        ));
    }
}

if (version_compare($oldVersion, '3.4.41', '<')) {
    // There may not be unique resource types in search configs (see previous upgrade 3.4.33).
    $qb = $connection->createQueryBuilder();
    $qb
        ->select('id', 'settings')
        ->from('search_config', 'search_config')
        ->orderBy('id', 'asc');
    $searchConfigsSettings = $connection->executeQuery($qb->getSQL())->fetchAllKeyValue();
    foreach ($searchConfigsSettings as $id => $searchConfigSettings) {
        $searchConfigSettings = json_decode($searchConfigSettings, true) ?: [];
        $searchConfigSettings['resource_types'] = array_values(array_unique($searchConfigSettings['resource_types'] ?? []));
        $sql = 'UPDATE `search_config` SET `settings` = ? WHERE `id` = ?;';
        $connection->executeStatement($sql, [json_encode($searchConfigSettings, 320), $id]);
    }
}

if (version_compare($oldVersion, '3.4.42', '<')) {
    $message = new PsrMessage(
        'It is now possible to limit filters and facets to the language of the site.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.43', '<')) {
    // Fix item set pages.
    $siteIds = $api->search('sites', [], ['returnScalar' => 'id'])->getContent();
    foreach ($siteIds as $siteId) {
        $siteSettings->setTargetId($siteId);
        $this->finalizeSiteSettings();
    }

    $settings->delete('advancedsearch_index_batch_edit');

    $message = new PsrMessage(
        'Json-ld data are appended to results when enabled. You may need to add triggers if the theme is customized.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.45', '<')) {
    $qb = $connection->createQueryBuilder();
    $qb
        ->select('id', 'settings')
        ->from('search_config', 'search_config')
        ->orderBy('id', 'asc');
    $searchConfigsSettings = $connection->executeQuery($qb->getSQL())->fetchAllKeyValue();
    foreach ($searchConfigsSettings as $id => $searchConfigSettings) {
        $searchConfigSettings = json_decode($searchConfigSettings, true) ?: [];
        $k = 0;
        $filters = [];
        foreach ($searchConfigSettings['form']['filters'] ?? [] as $fKey => $filter) {
            if (!is_array($filter)) {
                continue;
            }
            $field = $filter['field'] ?? $filter['name'] ?? (is_string($fKey) ? $fKey : '');
            if ($field === '') {
                continue;
            }
            if (isset($filters[$field])) {
                $field = $field . '_' . ++$k;
            }
            $filters[$field] = $filter;
        }
        $searchConfigSettings['form']['filters'] = $filters;
        $k = 0;
        $facets = [];
        foreach ($searchConfigSettings['facet']['facets'] ?? [] as $fKey => $facet) {
            if (!is_array($facet)) {
                continue;
            }
            $field = $facet['field'] ?? $facet['name'] ?? (is_string($fKey) ? $fKey : '');
            if ($field === '') {
                continue;
            }
            if (isset($facets[$field])) {
                $field = $field . '_' . ++$k;
            }
            $facets[$field] = $facet;
        }
        $searchConfigSettings['facet']['facets'] = $facets;
        $sql = 'UPDATE `search_config` SET `settings` = ? WHERE `id` = ?;';
        $connection->executeStatement($sql, [json_encode($searchConfigSettings, 320), $id]);
    }
}

if (version_compare($oldVersion, '3.4.47', '<')) {
    $message = new PsrMessage(
        'A new order for facets was added: order by total descendant, then alphabetically for hidden values.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.49', '<')) {
    // Rename site settings for redirects.
    $siteIds = $api->search('sites', [], ['returnScalar' => 'id'])->getContent();
    $oldToNews = [
        'advancedsearch_redirect_itemset_browse' => 'advancedsearch_item_sets_redirect_browse',
        'advancedsearch_redirect_itemset_search' => 'advancedsearch_item_sets_redirect_search',
        'advancedsearch_redirect_itemset_search_first' => 'advancedsearch_item_sets_redirect_search_first',
        'advancedsearch_redirect_itemset_page_url' => 'advancedsearch_item_sets_redirect_page_url',
        'advancedsearch_redirect_itemsets' => 'advancedsearch_item_sets_redirects',
    ];
    foreach ($siteIds as $siteId) {
        $siteSettings->setTargetId($siteId);
        foreach ($oldToNews as $old => $new) {
            $val = $siteSettings->get($old);
            if ($val !== null) {
                $siteSettings->set($new, $val);
            }
            if ($old !== 'advancedsearch_redirect_itemsets') {
                $siteSettings->delete($old);
            }
        }
    }

    $message = new PsrMessage(
        'A resource page block has been added, in particular to search inside an item set.' // @translate
    );
    $messenger->addSuccess($message);
    $message = new PsrMessage(
        'The css of the sidebar for facets and the css for structure of a thesaurus or a a hierarchy of item sets were simplified. You may check the search page.' // @translate
    );
    $messenger->addWarning($message);
}

if (version_compare($oldVersion, '3.4.51', '<')) {
    $message = new PsrMessage(
        'It is now possible to redirect the page to browse item sets to a search page.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.53', '<')) {
    $message = new PsrMessage(
        'The class `search-results-list` was renamed `search-result-list` in view template `search/results`. Check it if the theme is customized.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'It is now possible to add boost multiplier for specific index (Solr only).' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.55', '<')) {
    $message = new PsrMessage(
        'New options were added: quick filter on advanced form, specific properties in results, and auto-scroll to results.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.56', '<')) {
    /** @var \Omeka\Module\Manager $moduleManager */
    $moduleManager = $services->get('Omeka\ModuleManager');
    $module = $moduleManager->getModule('Reference');
    $hasReference = $module
        && version_compare($module->getIni('version'), '3.4.57', '<');
    if ($hasReference) {
        $message = new PsrMessage(
            'It is recommended to upgrade the module "Reference" to improve performance.' // @translate
        );
        $messenger->addWarning($message);
    }

    // Rename facet option "integer" to "first_digits" for consistency with filters.
    // The option is now enabled by default for RangeDouble and SelectRange facets.
    $qb = $connection->createQueryBuilder();
    $qb
        ->select('id', 'settings')
        ->from('search_config', 'search_config')
        ->orderBy('id', 'asc');
    $searchConfigsSettings = $connection->executeQuery($qb->getSQL())->fetchAllKeyValue();
    foreach ($searchConfigsSettings as $id => $searchConfigSettings) {
        $searchConfigSettings = json_decode($searchConfigSettings, true) ?: [];
        $hasChange = false;
        foreach ($searchConfigSettings['facet']['facets'] ?? [] as $name => $facet) {
            if (!is_array($facet)) {
                continue;
            }
            if (array_key_exists('integer', $facet)) {
                $searchConfigSettings['facet']['facets'][$name]['first_digits'] = $facet['integer'];
                unset($searchConfigSettings['facet']['facets'][$name]['integer']);
                $hasChange = true;
            }
        }
        if ($hasChange) {
            $sql = 'UPDATE `search_config` SET `settings` = ? WHERE `id` = ?;';
            $connection->executeStatement($sql, [json_encode($searchConfigSettings, 320), $id]);
        }
    }

    $message = new PsrMessage(
        'The facet option "integer" was renamed "first_digits" for consistency with filters. It is now enabled by default for RangeDouble and SelectRange facets to extract years from dates.' // @translate
    );
    $messenger->addSuccess($message);

    // Move min/max/step from root level of facet config to "attributes" for
    // consistency with filters (where min/max/step are HTML input attributes).
    // Also move them from "options" to "attributes" if they were there.
    $qb = $connection->createQueryBuilder();
    $qb
        ->select('id', 'settings')
        ->from('search_config', 'search_config')
        ->orderBy('id', 'asc');
    $searchConfigsSettings = $connection->executeQuery($qb->getSQL())->fetchAllKeyValue();
    foreach ($searchConfigsSettings as $id => $searchConfigSettings) {
        $searchConfigSettings = json_decode($searchConfigSettings, true) ?: [];
        $hasChange = false;
        foreach ($searchConfigSettings['facet']['facets'] ?? [] as $name => $facet) {
            if (!is_array($facet)) {
                continue;
            }
            $attributes = $facet['attributes'] ?? [];
            $options = $facet['options'] ?? [];
            // Move min/max/step from root level to attributes.
            foreach (['min', 'max', 'step'] as $key) {
                if (array_key_exists($key, $facet) && !array_key_exists($key, $attributes)) {
                    $attributes[$key] = $facet[$key];
                    unset($searchConfigSettings['facet']['facets'][$name][$key]);
                    $hasChange = true;
                }
                // Also move from options to attributes if present.
                if (array_key_exists($key, $options) && !array_key_exists($key, $attributes)) {
                    $attributes[$key] = $options[$key];
                    unset($searchConfigSettings['facet']['facets'][$name]['options'][$key]);
                    $hasChange = true;
                }
            }
            if ($hasChange && $attributes) {
                $searchConfigSettings['facet']['facets'][$name]['attributes'] = $attributes;
            }
        }
        if ($hasChange) {
            $sql = 'UPDATE `search_config` SET `settings` = ? WHERE `id` = ?;';
            $connection->executeStatement($sql, [json_encode($searchConfigSettings, 320), $id]);
        }
    }

    $message = new PsrMessage(
        'The facet options "min", "max", and "step" were moved to "attributes" for consistency with filters. They are now HTML input attributes like for filters.' // @translate
    );
    $messenger->addSuccess($message);
}

// The table of the suggestions is aligned with checks of the schema, not with
// "IF EXISTS", that MySQL does not support. The duplicates must be removed
// before the unique index, else it cannot be created.
$alignSuggestionTable = function () use ($connection): void {
    $columns = $connection->fetchFirstColumn(
        'SELECT `COLUMN_NAME` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = "search_suggestion"'
    );
    $indexes = [];
    foreach ($connection->fetchAllAssociative(
        'SELECT `INDEX_NAME`, `NON_UNIQUE`, `COLUMN_NAME` FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = "search_suggestion" ORDER BY `INDEX_NAME`, `SEQ_IN_INDEX`'
    ) as $row) {
        $indexes[$row['INDEX_NAME']]['unique'] = !$row['NON_UNIQUE'];
        $indexes[$row['INDEX_NAME']]['columns'][] = $row['COLUMN_NAME'];
    }

    if (isset($indexes['search_text_idx'])) {
        $connection->executeStatement('ALTER TABLE `search_suggestion` DROP INDEX `search_text_idx`');
    }
    foreach (['total_all', 'total_public'] as $column) {
        if (in_array($column, $columns, true)) {
            $connection->executeStatement("ALTER TABLE `search_suggestion` DROP COLUMN `$column`");
        }
    }

    foreach ($indexes as $index) {
        if ($index['unique'] && $index['columns'] === ['suggester_id', 'text']) {
            return;
        }
    }
    // The duplicates are found by a grouping on a provisional index: without
    // it, a self-join on the text compares all the rows of a suggester two by
    // two and takes hours on a big base, and MySQL 5.6 fails on the internal
    // temporary table of the grouping ("Duplicate entry for key group_key").
    // The ids are stored in a temporary table, since MySQL cannot delete from a
    // table read in the same query. They are distinct, because a row may match
    // several groups when the grouping separates texts that the comparison
    // considers equal.
    if (!isset($indexes['tmp_suggester_text'])) {
        $connection->executeStatement('ALTER TABLE `search_suggestion` ADD INDEX `tmp_suggester_text` (`suggester_id`, `text`)');
    }
    $connection->executeStatement('DROP TEMPORARY TABLE IF EXISTS `_suggestion_duplicate`');
    $connection->executeStatement('CREATE TEMPORARY TABLE `_suggestion_duplicate` (`id` INT NOT NULL, PRIMARY KEY (`id`))');
    $connection->executeStatement(
        'INSERT INTO `_suggestion_duplicate` (`id`) SELECT DISTINCT `s`.`id` FROM `search_suggestion` `s` JOIN (SELECT `suggester_id`, `text`, MIN(`id`) AS `min_id` FROM `search_suggestion` GROUP BY `suggester_id`, `text` HAVING COUNT(*) > 1) `d` ON `d`.`suggester_id` = `s`.`suggester_id` AND `d`.`text` = `s`.`text` AND `s`.`id` > `d`.`min_id`'
    );
    $connection->executeStatement('DELETE `s` FROM `search_suggestion` `s` JOIN `_suggestion_duplicate` `d` ON `d`.`id` = `s`.`id`');
    $connection->executeStatement('DROP TEMPORARY TABLE `_suggestion_duplicate`');
    $connection->executeStatement('ALTER TABLE `search_suggestion` ADD UNIQUE INDEX `suggester_text_idx` (`suggester_id`, `text`)');
    $connection->executeStatement('ALTER TABLE `search_suggestion` DROP INDEX `tmp_suggester_text`');
};

if (version_compare($oldVersion, '3.4.57', '<')) {
    // Optimize suggester: per-site indexing with separate counts for admin/public.
    // Create new table search_suggestion_site for per-site suggestion counts.
    // site_id = 0 means global admin index (all resources including private).
    // total = all resources (public + private) for admin
    // total_public = public resources only for visitors
    $sqls = <<<'SQL'
        CREATE TABLE IF NOT EXISTS `search_suggestion_site` (
            `id` INT AUTO_INCREMENT NOT NULL,
            `suggestion_id` INT NOT NULL,
            `site_id` INT NOT NULL DEFAULT 0,
            `total` INT NOT NULL DEFAULT 0,
            `total_public` INT NOT NULL DEFAULT 0,
            INDEX (`site_id`),
            UNIQUE INDEX (`suggestion_id`, `site_id`),
            PRIMARY KEY(`id`),
            CONSTRAINT FK_suggestion FOREIGN KEY (`suggestion_id`) REFERENCES `search_suggestion` (`id`) ON DELETE CASCADE
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB;
        SQL;
    foreach (array_filter(explode(";\n", $sqls)) as $sql) {
        try {
            $connection->executeStatement($sql);
        } catch (\Throwable $e) {
            // Table may already exist.
        }
    }

    // Migrate existing data: total_all becomes total (admin), total_public stays.
    // site_id = 0 for global index.
    $sql = <<<'SQL'
        INSERT INTO `search_suggestion_site` (`suggestion_id`, `site_id`, `total`, `total_public`)
        SELECT `id`, 0, `total_all`, `total_public`
        FROM `search_suggestion`
        WHERE `total_all` > 0
        ON DUPLICATE KEY UPDATE `total` = VALUES(`total`), `total_public` = VALUES(`total_public`);
        SQL;
    try {
        $connection->executeStatement($sql);
    } catch (\Throwable $e) {
        // Ignore if no data or already migrated.
    }

    // Remove old columns and update index.
    $alignSuggestionTable();
}

if (version_compare($oldVersion, '3.4.58', '<')) {
    // Fix navigation link type "search-page" (from old module Search) not
    // covered during upgrade to 3.4.29 (added above too now).
    $sql = <<<'SQL'
        UPDATE `site`
        SET
            `navigation` = REPLACE(`navigation`, '"type":"search-page"', '"type":"searchingPage"')
        ;
        SQL;
    $connection->executeStatement($sql);

    // Fix: auto-populate form.filters from index.aliases for configs that were
    // upgraded from before 3.4.31 without explicit filters. The settings nested
    // under form.default by the previous upgrades to 3.4.37 are moved back to
    // form first, so the filters and the advanced filter are kept and converted
    // by the next steps.
    $sql = 'SELECT `id`, `settings` FROM `search_config`';
    $searchConfigs = $connection->executeQuery($sql)->fetchAllKeyValue();
    foreach ($searchConfigs as $id => $searchConfigJson) {
        $searchConfigSettings = json_decode($searchConfigJson, true) ?: [];
        $changed = false;
        if (is_array($searchConfigSettings['form']['default'] ?? null)) {
            $default = $searchConfigSettings['form']['default'];
            unset($default['name'], $searchConfigSettings['form']['default']);
            if (empty($searchConfigSettings['form']['filters'])) {
                unset($searchConfigSettings['form']['filters']);
            }
            $searchConfigSettings['form'] = $default + $searchConfigSettings['form'];
            $changed = true;
        }
        $filters = $searchConfigSettings['form']['filters'] ?? [];
        // Only rebuild from aliases when there is no filter at all.
        if (empty($filters) && !empty($searchConfigSettings['index']['aliases'])) {
            foreach ($searchConfigSettings['index']['aliases'] as $aliasName => $alias) {
                $name = mb_strtolower(strtr($aliasName, ['-' => '_', ':' => '_']));
                $filters[$name] = [
                    'field' => $aliasName,
                    'label' => $alias['label'] ?? $aliasName,
                ];
            }
            $searchConfigSettings['form']['filters'] = $filters;
            $changed = true;
        }
        if ($changed) {
            $sql = 'UPDATE `search_config` SET `settings` = ? WHERE `id` = ?';
            $connection->executeStatement($sql, [
                json_encode($searchConfigSettings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                $id,
            ]);
        }
    }
}

if (version_compare($oldVersion, '3.4.59', '<')) {
    // Normalize stored queries to standard Omeka core format.

    // AdvancedSearch may:
    // - store "property" values as arrays (multi-property select),
    // - use non-standard keys ("term" instead of "property"),
    // - store "site_id" as array.
    // Fix these or convert to "filter" format when not simplifiable.
    // Applies to all storage locations: settings, site settings, page blocks,
    // bulk exports, navigation.

    $corePropertyTypes = [
        'eq',
        'neq',
        'in',
        'nin',
        'sw',
        'nsw',
        'ew',
        'new',
        'res',
        'nres',
        'ex',
        'nex',
        'dt',
        'ndt',
    ];
    $jsonFlags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /**
     * Normalize a query array to standard Omeka core format.
     *
     * @return array|null Normalized query, or null if unchanged.
     */
    $normalizeQuery = function ($query) use ($corePropertyTypes): ?array {
        if (!is_array($query) || empty($query)) {
            return null;
        }

        $modified = false;

        // Normalize "property" entries.
        if (!empty($query['property'])
            && is_array($query['property'])
        ) {
            $newProperty = [];
            $newFilter = $query['filter'] ?? [];

            foreach ($query['property'] as $entry) {
                if (!is_array($entry)) {
                    continue;
                }

                // Fix "term" key => "property".
                if (isset($entry['term'])
                    && !isset($entry['property'])
                ) {
                    $entry['property'] = $entry['term'];
                    unset($entry['term']);
                    $modified = true;
                }

                $prop = $entry['property'] ?? null;
                $type = $entry['type'] ?? 'eq';
                $joiner = $entry['joiner'] ?? 'and';
                $text = $entry['text'] ?? '';

                // Fix array property to scalar.
                $isMultiProp = false;
                if (is_array($prop)) {
                    if (count($prop) <= 1) {
                        $prop = (string) reset($prop);
                        $modified = true;
                    } else {
                        $isMultiProp = true;
                    }
                }

                // Fix array text to scalar.
                $isMultiVal = false;
                if (is_array($text)) {
                    if (count($text) <= 1) {
                        $text = (string) reset($text);
                        $modified = true;
                    } else {
                        $isMultiVal = true;
                    }
                }

                // Check joiner validity for core format.
                $isInvalidJoiner = !in_array(
                    $joiner, ['and', 'or']
                );

                // Standard type + single property + single value + valid joiner
                // => keep as core property format.
                if (!$isMultiProp
                    && !$isMultiVal
                    && !$isInvalidJoiner
                    && in_array($type, $corePropertyTypes)
                ) {
                    $newProperty[] = [
                        'property' => (string) $prop,
                        'type' => $type,
                        'text' => $text,
                        'joiner' => $joiner,
                    ];
                } else {
                    // Convert to filter format.
                    $newFilter[] = [
                        'field' => $prop,
                        'type' => $type,
                        'val' => $text,
                        'join' => $isInvalidJoiner
                            ? 'and'
                            : ($joiner === 'or'
                                ? 'or' : 'and'),
                    ];
                    $modified = true;
                }
            }

            if ($modified) {
                if ($newProperty) {
                    $query['property'] = $newProperty;
                } else {
                    unset($query['property']);
                }
                if ($newFilter) {
                    $query['filter'] = $newFilter;
                }
            }
        }

        // Normalize "filter" entries: flatten single-element arrays in "field"
        // and "val".
        if (!empty($query['filter'])
            && is_array($query['filter'])
        ) {
            foreach ($query['filter'] as &$entry) {
                if (!is_array($entry)) {
                    continue;
                }
                if (isset($entry['field'])
                    && is_array($entry['field'])
                    && count($entry['field']) === 1
                ) {
                    $entry['field'] = (string) reset(
                        $entry['field']
                    );
                    $modified = true;
                }
                if (isset($entry['val'])
                    && is_array($entry['val'])
                    && count($entry['val']) === 1
                ) {
                    $entry['val'] = (string) reset(
                        $entry['val']
                    );
                    $modified = true;
                }
            }
            unset($entry);
        }

        // Normalize "site_id": array => scalar or in_sites.
        if (isset($query['site_id'])
            && is_array($query['site_id'])
        ) {
            if (count($query['site_id']) <= 1) {
                $query['site_id'] = (string) reset(
                    $query['site_id']
                );
            } else {
                $query['in_sites'] = $query['site_id'];
                unset($query['site_id']);
            }
            $modified = true;
        }

        return $modified ? $query : null;
    };

    /**
     * Normalize a url-encoded query string.
     *
     * @return string|null Normalized string, or null if unchanged.
     */
    $normalizeQueryString = function ($queryString)
        use ($normalizeQuery): ?string
    {
        if (!is_string($queryString)
            || $queryString === ''
        ) {
            return null;
        }
        // Guard against double-encoded values (e.g. `%255B` for `%5B`):
        // urldecode once before parsing so the parser sees the real string.
        if (preg_match(
            '/%25(5B|5D|3D|26|3F|2F|22|27|20|2B|3A|3B)/i',
            $queryString
        )) {
            $queryString = rawurldecode($queryString);
        }
        parse_str($queryString, $query);
        if (!is_array($query) || empty($query)) {
            return null;
        }
        $normalized = $normalizeQuery($query);
        if ($normalized === null) {
            return null;
        }
        return http_build_query(
            $normalized, '', '&', PHP_QUERY_RFC3986
        );
    };

    // Helper to update a setting.
    $updateSetting = function (
        string $table,
        string $idColumn,
        string $key,
        $data,
        ?string $siteIdColumn = null,
        ?int $siteId = null
    ) use ($connection, $jsonFlags): void {
        $where = "`$idColumn` = ?";
        $params = [
            json_encode($data, $jsonFlags),
            $key,
        ];
        if ($siteIdColumn && $siteId !== null) {
            $where .= " AND `$siteIdColumn` = ?";
            $params[] = $siteId;
        }
        $sql = "UPDATE `$table` SET `value` = ? WHERE $where";
        $connection->executeStatement($sql, $params);
    };

    // Keys that may contain a query (array or string).
    $queryKeys = [
        'query', 'query_filter', 'resource_query',
    ];
    /**
     * Recursively walk an array and normalize query values.
     */
    $walkAndNormalize = function (
        &$data, &$modified
    ) use (
        &$walkAndNormalize,
        $normalizeQuery, $normalizeQueryString, $queryKeys
    ): void {
        if (!is_array($data)) {
            return;
        }
        foreach ($data as $key => &$value) {
            if (in_array($key, $queryKeys, true)) {
                if (is_array($value)) {
                    $n = $normalizeQuery($value);
                    if ($n !== null) {
                        $value = $n;
                        $modified = true;
                    }
                } elseif (is_string($value)) {
                    $n = $normalizeQueryString($value);
                    if ($n !== null) {
                        $value = $n;
                        $modified = true;
                    }
                }
            } elseif (is_array($value)) {
                $walkAndNormalize($value, $modified);
            }
        }
        unset($value);
    };

    /**
     * Check if an array looks like a query.
     *
     * An array may have "property" or "filter" entries with expected sub-keys.
     */
    $isQueryLike = function ($data): bool {
        if (!is_array($data)) {
            return false;
        }
        if (!empty($data['property'])
            && is_array($data['property'])
        ) {
            foreach ($data['property'] as $entry) {
                if (is_array($entry)
                    && (isset($entry['type'])
                        || isset($entry['joiner'])
                        || isset($entry['text'])
                        || isset($entry['term']))
                ) {
                    return true;
                }
            }
        }
        if (!empty($data['filter'])
            && is_array($data['filter'])
        ) {
            foreach ($data['filter'] as $entry) {
                if (is_array($entry)
                    && (isset($entry['type'])
                        || isset($entry['join'])
                        || isset($entry['field']))
                ) {
                    return true;
                }
            }
        }
        if (isset($data['site_id'])
            && is_array($data['site_id'])
        ) {
            return true;
        }
        return false;
    };

    /**
     * Recursively detect and normalize query structures anywhere in
     * a data tree: direct query arrays, url-encoded query strings,
     * or nested structures.
     *
     * Unlike $walkAndNormalize (which only triggers on known key
     * names), this detects query-like structures by their content,
     * so it catches queries stored under any key name by any module.
     */
    $deepNormalize = function (
        &$data, &$modified, int $depth = 0
    ) use (
        &$deepNormalize, $normalizeQuery,
        $normalizeQueryString, $walkAndNormalize,
        $isQueryLike, $queryKeys
    ): void {
        if ($depth > 20 || !is_array($data)) {
            return;
        }
        // If this array is itself a query, normalize it.
        if ($isQueryLike($data)) {
            $n = $normalizeQuery($data);
            if ($n !== null) {
                $data = $n;
                $modified = true;
            }
            return;
        }
        foreach ($data as $key => &$value) {
            // Known query keys: delegate to walk.
            if (in_array($key, $queryKeys, true)) {
                if (is_array($value)) {
                    $n = $normalizeQuery($value);
                    if ($n !== null) {
                        $value = $n;
                        $modified = true;
                    }
                } elseif (is_string($value)
                    && $value !== ''
                ) {
                    $n = $normalizeQueryString($value);
                    if ($n !== null) {
                        $value = $n;
                        $modified = true;
                    }
                }
                continue;
            }
            // Url-encoded query string detection.
            if (is_string($value) && $value !== '') {
                if (strpos($value, 'property%5B') !== false
                    || strpos($value, 'property[') !== false
                    || strpos($value, 'filter%5B') !== false
                    || strpos($value, 'filter[') !== false
                ) {
                    $n = $normalizeQueryString($value);
                    if ($n !== null) {
                        $value = $n;
                        $modified = true;
                    }
                }
                continue;
            }
            // Recurse into sub-arrays.
            if (is_array($value)) {
                $deepNormalize(
                    $value, $modified, $depth + 1
                );
            }
        }
        unset($value);
    };

    $normalizedCount = 0;

    // 1. Global settings: scan all values for query structures (covers
    // DynamicItemSets, OaiPmhRepository, AdvancedResourceTemplate, Sparql,
    // BlockPlus models, and any unknown module).
    $sql = 'SELECT `id`, `value` FROM `setting`';
    $allSettings = $connection->executeQuery($sql)
        ->fetchAllKeyValue();
    foreach ($allSettings as $settingKey => $rawValue) {
        if ($rawValue === null || $rawValue === '') {
            continue;
        }
        $data = json_decode($rawValue, true);
        if ($data === null) {
            continue;
        }
        $settingModified = false;
        if (is_array($data)) {
            $deepNormalize($data, $settingModified);
        } elseif (is_string($data) && $data !== '') {
            // Json-encoded string (e.g. url-encoded query).
            if (strpos($data, 'property%5B') !== false
                || strpos($data, 'property[') !== false
                || strpos($data, 'filter%5B') !== false
                || strpos($data, 'filter[') !== false
            ) {
                $n = $normalizeQueryString($data);
                if ($n !== null) {
                    $data = $n;
                    $settingModified = true;
                }
            }
        }
        if ($settingModified) {
            $updateSetting(
                'setting', 'id', $settingKey, $data
            );
            ++$normalizedCount;
        }
    }

    // 2. Site settings: scan all values for query structures (covers
    // prevnext queries, theme page_models, and any unknown module).
    $sql = 'SELECT `id`, `site_id`, `value` FROM `site_setting`';
    $allSiteSettings = $connection->executeQuery($sql)
        ->fetchAllAssociative();
    foreach ($allSiteSettings as $row) {
        $rawValue = $row['value'];
        if ($rawValue === null || $rawValue === '') {
            continue;
        }
        $data = json_decode($rawValue, true);
        if ($data === null) {
            continue;
        }
        $settingModified = false;
        if (is_array($data)) {
            $deepNormalize($data, $settingModified);
        } elseif (is_string($data) && $data !== '') {
            if (strpos($data, 'property%5B') !== false
                || strpos($data, 'property[') !== false
                || strpos($data, 'filter%5B') !== false
                || strpos($data, 'filter[') !== false
            ) {
                $n = $normalizeQueryString($data);
                if ($n !== null) {
                    $data = $n;
                    $settingModified = true;
                }
            }
        }
        if ($settingModified) {
            $sql = 'UPDATE `site_setting`'
                . ' SET `value` = ?'
                . ' WHERE `id` = ? AND `site_id` = ?';
            $connection->executeStatement($sql, [
                json_encode($data, $jsonFlags),
                $row['id'],
                $row['site_id'],
            ]);
            ++$normalizedCount;
        }
    }

    // 3. Page blocks: recursively normalize any query key in block data
    // (covers browsePreview, searchingForm, reference, timeline, bibliography,
    // tagCloud, mappingMapSearch, topicsList, etc.).
    $sql = <<<'SQL'
        SELECT `id`, `data`
        FROM `site_page_block`
        WHERE `data` LIKE '%"query"%'
            OR `data` LIKE '%"query_filter"%'
            OR `data` LIKE '%"resource_query"%'
        SQL;
    $blocks = $connection->executeQuery($sql)
        ->fetchAllKeyValue();
    $blockCount = 0;
    foreach ($blocks as $blockId => $blockData) {
        $data = json_decode($blockData, true);
        if (!is_array($data)) {
            continue;
        }
        $blockModified = false;
        $walkAndNormalize($data, $blockModified);
        if ($blockModified) {
            $sql = 'UPDATE `site_page_block`'
                . ' SET `data` = ? WHERE `id` = ?';
            $connection->executeStatement($sql, [
                json_encode($data, $jsonFlags),
                $blockId,
            ]);
            ++$blockCount;
        }
    }
    $normalizedCount += $blockCount;

    // 4. Site navigation: browse links with query strings.
    $sql = 'SELECT `id`, `navigation` FROM `site`'
        . ' WHERE `navigation` LIKE \'%"query"%\'';
    $sites = $connection->executeQuery($sql)
        ->fetchAllKeyValue();
    foreach ($sites as $siteId => $navJson) {
        $nav = json_decode($navJson, true);
        if (!is_array($nav)) {
            continue;
        }
        $navModified = false;
        // Recursive walk through navigation tree.
        $walkNav = function (&$links)
            use (&$walkNav, $normalizeQueryString,
                &$navModified): void
        {
            foreach ($links as &$link) {
                if (isset($link['data']['query'])
                    && is_string($link['data']['query'])
                ) {
                    $n = $normalizeQueryString(
                        $link['data']['query']
                    );
                    if ($n !== null) {
                        $link['data']['query'] = $n;
                        $navModified = true;
                    }
                }
                if (!empty($link['links'])) {
                    $walkNav($link['links']);
                }
            }
            unset($link);
        };
        $walkNav($nav);
        if ($navModified) {
            $sql = 'UPDATE `site` SET `navigation` = ?'
                . ' WHERE `id` = ?';
            $connection->executeStatement($sql, [
                json_encode($nav, $jsonFlags),
                $siteId,
            ]);
            ++$normalizedCount;
        }
    }

    // 5. Bulk export: formatter.query in params and config.
    $bulkTables = [
        'bulk_export' => 'params',
        'bulk_exporter' => 'config',
    ];
    foreach ($bulkTables as $table => $column) {
        try {
            $sql = "SELECT `id`, `$column` FROM `$table`"
                . " WHERE `$column` LIKE '%query%'";
            $rows = $connection->executeQuery($sql)
                ->fetchAllKeyValue();
        } catch (\Throwable $e) {
            continue;
        }
        foreach ($rows as $rowId => $rowJson) {
            $rowData = json_decode($rowJson, true);
            if (!is_array($rowData)) {
                continue;
            }
            $queryString = $rowData['formatter']['query']
                ?? null;
            if (!is_string($queryString)
                || $queryString === ''
            ) {
                continue;
            }
            $normalized = $normalizeQueryString($queryString);
            if ($normalized !== null) {
                $rowData['formatter']['query'] = $normalized;
                $sql = "UPDATE `$table`"
                    . " SET `$column` = ? WHERE `id` = ?";
                $connection->executeStatement($sql, [
                    json_encode($rowData, $jsonFlags),
                    $rowId,
                ]);
                ++$normalizedCount;
            }
        }
    }

    // 6. Site item pool: json query in site.item_pool.
    $sql = 'SELECT `id`, `item_pool` FROM `site` WHERE `item_pool` IS NOT NULL AND `item_pool` != "[]"';
    $sites = $connection->executeQuery($sql)
        ->fetchAllKeyValue();
    foreach ($sites as $siteId => $poolJson) {
        $pool = json_decode($poolJson, true);
        if (!is_array($pool) || empty($pool)) {
            continue;
        }
        $normalized = $normalizeQuery($pool);
        if ($normalized !== null) {
            $sql = 'UPDATE `site` SET `item_pool` = ?'
                . ' WHERE `id` = ?';
            $connection->executeStatement($sql, [
                json_encode($normalized, $jsonFlags),
                $siteId,
            ]);
            ++$normalizedCount;
        }
    }

    // 7. Module tables with url-encoded query columns.
    // Each entry: [table, id_column, query_column].
    $moduleTables = [
        ['collecting_prompt', 'id', 'resource_query'],
        ['faceted_browse_category', 'id', 'query'],
        ['datavis_vis', 'id', 'query'],
        ['search_request', 'id', 'query'],
        ['scripto_project', 'id', 'item_pool'],
    ];
    foreach ($moduleTables as [$table, $idCol, $queryCol]) {
        try {
            $sql = "SELECT `$idCol`, `$queryCol` FROM `$table`"
                . " WHERE `$queryCol` IS NOT NULL"
                . " AND `$queryCol` != ''";
            $rows = $connection->executeQuery($sql)
                ->fetchAllKeyValue();
        } catch (\Throwable $e) {
            continue;
        }
        foreach ($rows as $rowId => $queryString) {
            $normalized = $normalizeQueryString($queryString);
            if ($normalized !== null) {
                $sql = "UPDATE `$table`"
                    . " SET `$queryCol` = ?"
                    . " WHERE `$idCol` = ?";
                $connection->executeStatement(
                    $sql, [$normalized, $rowId]
                );
                ++$normalizedCount;
            }
        }
    }

    // 8. Resource template property data: resource_query in json data column.
    try {
        $connection->executeQuery(
            'SELECT 1 FROM `resource_template_property_data`'
            . ' LIMIT 1'
        );
        $sql = <<<'SQL'
            SELECT `id`, `data`
            FROM `resource_template_property_data`
            WHERE `data` LIKE '%resource_query%'
            SQL;
        $rows = $connection->executeQuery($sql)
            ->fetchAllKeyValue();
        foreach ($rows as $rowId => $rowJson) {
            $rowData = json_decode($rowJson, true);
            if (!is_array($rowData)) {
                continue;
            }
            $rq = $rowData['resource_query'] ?? null;
            if (!is_string($rq) || $rq === '') {
                continue;
            }
            $normalized = $normalizeQueryString($rq);
            if ($normalized !== null) {
                $rowData['resource_query'] = $normalized;
                $sql = 'UPDATE `resource_template_property_data`'
                    . ' SET `data` = ? WHERE `id` = ?';
                $connection->executeStatement($sql, [
                    json_encode($rowData, $jsonFlags),
                    $rowId,
                ]);
                ++$normalizedCount;
            }
        }
    } catch (\Throwable $e) {
        // Table does not exist.
    }

    if ($normalizedCount) {
        $message = new PsrMessage(
            '{count} stored queries have been normalized to standard Omeka format.', // @translate
            ['count' => $normalizedCount]
        );
        $messenger->addSuccess($message);
    }

    $deprecated = 'common/advanced-search/properties-improved';

    // Admin settings: replace properties-improved with properties + filters.
    $searchFields = $settings->get('advancedsearch_search_fields') ?: [];
    if (in_array($deprecated, $searchFields)) {
        $searchFields = array_diff($searchFields, [$deprecated]);
        if (!in_array('common/advanced-search/properties', $searchFields)) {
            $searchFields[] = 'common/advanced-search/properties';
        }
        if (!in_array('common/advanced-search/filters', $searchFields)) {
            $searchFields[] = 'common/advanced-search/filters';
        }
        $settings->set('advancedsearch_search_fields', array_values($searchFields));
    }

    // Site settings: replace properties-improved with filters only and remove
    // properties when filters is added.
    $siteIds = $api->search('sites', [], ['returnScalar' => 'id'])->getContent();
    foreach ($siteIds as $siteId) {
        $siteSettings->setTargetId($siteId);
        $searchFields = $siteSettings->get('advancedsearch_search_fields') ?: [];
        if (in_array($deprecated, $searchFields)) {
            $searchFields = array_diff($searchFields, [$deprecated]);
            if (!in_array('common/advanced-search/filters', $searchFields)) {
                $searchFields[] = 'common/advanced-search/filters';
            }
            $searchFields = array_diff($searchFields, ['common/advanced-search/properties']);
            $siteSettings->set('advancedsearch_search_fields', array_values($searchFields));
        }
    }

    $message = new PsrMessage(
        'The deprecated search field "properties-improved" has been removed and replaced by "properties" and "filters" in admin, or "filters" only in sites.' // @translate
    );
    $messenger->addWarning($message);

    $message = new PsrMessage(
        'The rss/atom feed feature for search pages has been moved to the module {link}Feed{link_end}. Install it to keep feed urls on search pages.', // @translate
        [
            'link' => '<a href="https://gitlab.com/Daniel-KM/Omeka-S-module-Feed" target="_blank" rel="noopener">',
            'link_end' => '</a>',
        ]
    );
    $message->setEscapeHtml(false);
    $messenger->addWarning($message);

    $settings->set(
        'advancedsearch_cron_index',
        $settings->get('advancedsearch_cron_index', false)
    );

    $message = new PsrMessage(
        'Automatic daily reindexation is now disabled by default. Enable it in the main settings if needed.' // @translate
    );
    $messenger->addWarning($message);

    // Set default filter options for all sites.
    $siteDefaults = $localConfig['advancedsearch']['site_settings'];
    $newSiteSettings = [
        'advancedsearch_filter_types',
        'advancedsearch_filter_value_autosuggest_whitelist',
        'advancedsearch_filter_value_autosuggest_blacklist',
        'advancedsearch_filter_joiner_not',
    ];
    $siteIds = $api->search('sites', [], ['returnScalar' => 'id'])->getContent();
    foreach ($siteIds as $siteId) {
        $siteSettings->setTargetId($siteId);
        foreach ($newSiteSettings as $key) {
            $current = $siteSettings->get($key);
            if ($current === null) {
                $siteSettings->set($key, $siteDefaults[$key]);
            }
        }
    }

    // Same for admin settings.
    $adminDefaults = $localConfig['advancedsearch']['settings'];
    $newAdminSettings = [
        'advancedsearch_filter_types',
        'advancedsearch_filter_value_autosuggest_whitelist',
        'advancedsearch_filter_value_autosuggest_blacklist',
        'advancedsearch_filter_joiner_not',
    ];
    foreach ($newAdminSettings as $key) {
        $current = $settings->get($key);
        if ($current === null) {
            $settings->set($key, $adminDefaults[$key]);
        }
    }

    $message = new PsrMessage(
        'New options are available for standard and module search filters: configurable query types, joiner "not" (simplifies negative operators), and autocompletion on filter values (requires module Reference or SearchSolr). Check main settings and site settings.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.61', '<')) {
    // Fix double-encoded url-encoded query strings introduced by upgrade
    // 3.4.59 when a value already encoded once (e.g.
    // `property%5B0%5D%5Bproperty%5D=…`) was processed a second time, producing
    // sequences like `%255B`, `%255D`, `%253D`, `%2526`. Detection: presence of
    // `%25` followed by hex matching reserved url chars. Fix: urldecode once,
    // then re-encode to a clean canonical RFC3986 form.
    $jsonFlags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    $isDoubleEncoded = function (string $s): bool {
        return (bool) preg_match(
            '/%25(5B|5D|3D|26|3F|2F|22|27|20|2B|3A|3B)/i',
            $s
        );
    };

    $fixDoubleEncoded = function (string $s) use ($isDoubleEncoded): ?string {
        if (!$isDoubleEncoded($s)) {
            return null;
        }
        $decoded = rawurldecode($s);
        if (!is_string($decoded) || $decoded === $s) {
            return null;
        }
        parse_str($decoded, $arr);
        if (!is_array($arr) || empty($arr)) {
            return null;
        }
        return http_build_query($arr, '', '&', PHP_QUERY_RFC3986);
    };

    $fixWalker = function (&$data, &$modified) use (&$fixWalker, $fixDoubleEncoded): void {
        if (is_string($data)) {
            $n = $fixDoubleEncoded($data);
            if ($n !== null) {
                $data = $n;
                $modified = true;
            }
            return;
        }
        if (!is_array($data)) {
            return;
        }
        foreach ($data as &$v) {
            $fixWalker($v, $modified);
        }
        unset($v);
    };

    $fixCount = 0;

    // Json columns to walk recursively.
    $jsonColumns = [
        ['setting', 'id', 'value'],
        ['site_setting', null, 'value'],
        ['site_page_block', 'id', 'data'],
        ['site', 'id', 'navigation'],
        ['site', 'id', 'item_pool'],
    ];
    foreach ($jsonColumns as [$table, $idColumn, $column]) {
        try {
            $rows = $connection->executeQuery("SELECT * FROM `$table`")->fetchAllAssociative();
        } catch (\Throwable $e) {
            continue;
        }
        foreach ($rows as $row) {
            $rawValue = $row[$column] ?? null;
            if ($rawValue === null || $rawValue === '') {
                continue;
            }
            $data = json_decode($rawValue, true);
            if ($data === null) {
                continue;
            }
            $rowModified = false;
            $fixWalker($data, $rowModified);
            if (!$rowModified) {
                continue;
            }
            if ($table === 'site_setting') {
                $connection->executeStatement(
                    'UPDATE `site_setting` SET `value` = ? WHERE `id` = ? AND `site_id` = ?',
                    [json_encode($data, $jsonFlags), $row['id'], $row['site_id']]
                );
            } else {
                $connection->executeStatement(
                    "UPDATE `$table` SET `$column` = ? WHERE `id` = ?",
                    [json_encode($data, $jsonFlags), $row['id']]
                );
            }
            ++$fixCount;
        }
    }

    // Raw url-encoded query columns.
    $rawQueryTables = [
        ['collecting_prompt', 'id', 'resource_query'],
        ['faceted_browse_category', 'id', 'query'],
        ['datavis_vis', 'id', 'query'],
        ['search_request', 'id', 'query'],
    ];
    foreach ($rawQueryTables as [$table, $idColumn, $column]) {
        try {
            $rows = $connection->executeQuery(
                "SELECT `$idColumn`, `$column` FROM `$table` WHERE `$column` IS NOT NULL AND `$column` != ''"
            )->fetchAllKeyValue();
        } catch (\Throwable $e) {
            continue;
        }
        foreach ($rows as $rowId => $rawValue) {
            if (!is_string($rawValue)) {
                continue;
            }
            $n = $fixDoubleEncoded($rawValue);
            if ($n === null) {
                continue;
            }
            $connection->executeStatement(
                "UPDATE `$table` SET `$column` = ? WHERE `$idColumn` = ?",
                [$n, $rowId]
            );
            ++$fixCount;
        }
    }

    // Bulk export formatter.query.
    foreach (['bulk_export' => 'params', 'bulk_exporter' => 'config'] as $table => $column) {
        try {
            $rows = $connection->executeQuery("SELECT `id`, `$column` FROM `$table`")->fetchAllKeyValue();
        } catch (\Throwable $e) {
            continue;
        }
        foreach ($rows as $rowId => $rowJson) {
            $rowData = json_decode($rowJson, true);
            if (!is_array($rowData)) {
                continue;
            }
            $queryString = $rowData['formatter']['query'] ?? null;
            if (!is_string($queryString) || $queryString === '') {
                continue;
            }
            $n = $fixDoubleEncoded($queryString);
            if ($n === null) {
                continue;
            }
            $rowData['formatter']['query'] = $n;
            $connection->executeStatement(
                "UPDATE `$table` SET `$column` = ? WHERE `id` = ?",
                [json_encode($rowData, $jsonFlags), $rowId]
            );
            ++$fixCount;
        }
    }

    if ($fixCount) {
        $message = new PsrMessage(
            'Fixed {count} entries with double-encoded query strings introduced by the previous upgrade.', // @translate
            ['count' => $fixCount]
        );
        $messenger->addSuccess($message);
    }

    // Initialize the new site setting used by the resource page block
    // "Resource navigation (resourceNav)". This block displays a prev/next
    // navigation on the item/show page within the first N ids of the last
    // search, collection (item set) or user selection, stored in the user
    // session. Listeners are attached to the AdvancedSearch search page, the
    // Omeka item browse (item set show context) and the Selection show template
    // via the standard view.browse.after event.
    $siteIds = $api->search('sites', [], ['returnScalar' => 'id'])->getContent();
    $renames = [
        'advancedsearch_nav_resource_limit' => 'advancedsearch_resource_nav_limit',
        'advancedsearch_nav_resource_types' => 'advancedsearch_resource_nav_types',
        'advancedsearch_nav_resource_display' => 'advancedsearch_resource_nav_display',
        'advancedsearch_nav_resource_fallback_item_set' => 'advancedsearch_resource_nav_fallback_item_set',
    ];
    foreach ($siteIds as $siteId) {
        $siteSettings->setTargetId($siteId);
        foreach ($renames as $oldKey => $newKey) {
            $oldValue = $siteSettings->get($oldKey);
            if ($oldValue !== null && $siteSettings->get($newKey) === null) {
                $siteSettings->set($newKey, $oldValue);
            }
            if ($oldValue !== null) {
                $siteSettings->delete($oldKey);
            }
        }
        if ($siteSettings->get('advancedsearch_resource_nav_limit') === null) {
            $siteSettings->set('advancedsearch_resource_nav_limit', 25);
        }
        if ($siteSettings->get('advancedsearch_resource_nav_types') === null) {
            $siteSettings->set('advancedsearch_resource_nav_types', ['search', 'collection', 'selection']);
        }
        if ($siteSettings->get('advancedsearch_resource_nav_display') === null) {
            $siteSettings->set('advancedsearch_resource_nav_display', ['type_label', 'context_label', 'position']);
        }
    }

    $message = new PsrMessage(
        'A new resource page block "Resource navigation" allows to display a previous/next navigation on the item page within the first results of the last search, item set or user selection.' // @translate
    );
    $messenger->addSuccess($message);

    // Re-enable filter types "resq" and "nresq" (resource with property
    // having a specific value) in the admin filter types setting.
    $filterTypes = $settings->get('advancedsearch_filter_types', []);
    if (is_array($filterTypes) && $filterTypes) {
        $added = false;
        foreach (['resq', 'nresq'] as $type) {
            if (!in_array($type, $filterTypes, true)) {
                $filterTypes[] = $type;
                $added = true;
            }
        }
        if ($added) {
            $settings->set('advancedsearch_filter_types', array_values($filterTypes));
        }
    }

    // Keep legacy behavior for existing configs: filters with remove links.
    // New configs default to "link_remove".
    $sql = 'SELECT `id`, `settings` FROM `search_config`';
    $searchConfigs = $connection->executeQuery($sql)->fetchAllKeyValue();
    foreach ($searchConfigs as $scId => $scJson) {
        $scSettings = json_decode($scJson, true) ?: [];
        if (!isset($scSettings['results']['search_filters_mode'])) {
            $scSettings['results']['search_filters_mode'] = 'links';
            $connection->executeStatement(
                'UPDATE `search_config` SET `settings` = ? WHERE `id` = ?',
                [
                    json_encode($scSettings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    $scId,
                ]
            );
        }
    }

    $message = new PsrMessage(
        'A new option "Query filters display" is available in search page settings for results, that can be read only or with links (previous default).' // @translate
    );
    $messenger->addSuccess($message);

    // Enable display of field labels in active filters and active facets for
    // existing configs to keep the previous behavior.
    $sql = 'SELECT `id`, `settings` FROM `search_config`';
    $searchConfigs = $connection->executeQuery($sql)->fetchAllKeyValue();
    foreach ($searchConfigs as $scId => $scJson) {
        $scSettings = json_decode($scJson, true) ?: [];
        $changed = false;
        if (!isset($scSettings['results']['search_filters_field_label'])) {
            $scSettings['results']['search_filters_field_label'] = '1';
            $changed = true;
        }
        if (!isset($scSettings['results']['active_facets_field_label'])) {
            $scSettings['results']['active_facets_field_label'] = '1';
            $changed = true;
        }
        if ($changed) {
            $connection->executeStatement(
                'UPDATE `search_config` SET `settings` = ? WHERE `id` = ?',
                [
                    json_encode($scSettings, $jsonFlags),
                    $scId,
                ]
            );
        }
    }

    $message = new PsrMessage(
        'New options were added to display or hide the field label in active filters and active facets.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.62', '<')) {
    // Normalize stored "hidden_query_filters" of every search_config from the
    // legacy URL format (property[N][property|type|text],
    // filter[N][field|type|val]) to the flat format consumed by InternalQuerier
    // and SolariumQuerier. The legacy format was silently ignored by
    // AdvancedSearch (it iterates by field name and skips unknown top-level
    // keys "property" and "filter"). Same fix for
    // advancedsearch_hidden_query_filters_per_config in site settings.

    // Class not yet visible via PSR-4 in some upgrade contexts: load it.
    require_once dirname(__DIR__, 2) . '/src/Stdlib/SearchResources.php';

    $migratedConfigs = 0;
    $rows = $connection
        ->executeQuery('SELECT `id`, `settings` FROM `search_config` ORDER BY `id` ASC')
        ->fetchAllAssociative();
    foreach ($rows as $row) {
        $settingsConfig = json_decode($row['settings'] ?? '', true);
        if (!is_array($settingsConfig)) {
            continue;
        }
        $current = $settingsConfig['request']['hidden_query_filters'] ?? null;
        if (!is_array($current) || !$current) {
            continue;
        }
        $normalized = \AdvancedSearch\Stdlib\SearchResources::normalizeHiddenQueryFilters($current);
        if ($normalized === $current) {
            continue;
        }
        $settingsConfig['request']['hidden_query_filters'] = $normalized;
        $connection->executeStatement(
            'UPDATE `search_config` SET `settings` = :settings WHERE `id` = :id',
            [
                'settings' => json_encode($settingsConfig, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'id' => (int) $row['id'],
            ]
        );
        ++$migratedConfigs;
    }

    $migratedSites = 0;
    $siteIds = $api->search('sites', [], ['returnScalar' => 'id'])->getContent();
    foreach ($siteIds as $siteId) {
        $siteSettings->setTargetId($siteId);
        $perConfig = $siteSettings->get('advancedsearch_hidden_query_filters_per_config', []);
        if (!is_array($perConfig) || !$perConfig) {
            continue;
        }
        $changed = false;
        foreach ($perConfig as $slug => $filters) {
            if (!is_array($filters) || !$filters) {
                continue;
            }
            $normalized = \AdvancedSearch\Stdlib\SearchResources::normalizeHiddenQueryFilters($filters);
            if ($normalized !== $filters) {
                $perConfig[$slug] = $normalized;
                $changed = true;
            }
        }
        if ($changed) {
            $siteSettings->set('advancedsearch_hidden_query_filters_per_config', $perConfig);
            ++$migratedSites;
        }
    }

    if ($migratedConfigs || $migratedSites) {
        $message = new PsrMessage(
            'Migrated hidden query filters to the flat format: {configs} search config(s) and {sites} site setting(s) updated. The legacy URL form (property[N][property|type|text]) was silently ignored by AdvancedSearch.', // @translate
            ['configs' => $migratedConfigs, 'sites' => $migratedSites]
        );
        $messenger->addSuccess($message);
    }

    // The "per page" facet setting no longer enables pagination by itself: a
    // new checkbox "Enable pagination" now controls it. To keep already
    // paginated facets paginated after the upgrade, enable it for every facet
    // that has a "per_page" greater than 0. The default "per_page" is now 10,
    // so set it on facets that still have 0 (pagination stays disabled for them
    // until the checkbox is set).
    $rows = $connection
        ->executeQuery('SELECT `id`, `settings` FROM `search_config` ORDER BY `id` ASC')
        ->fetchAllAssociative();
    foreach ($rows as $row) {
        $settingsConfig = json_decode($row['settings'] ?? '', true);
        if (!is_array($settingsConfig) || empty($settingsConfig['facet']['facets'])) {
            continue;
        }
        $changed = false;
        foreach ($settingsConfig['facet']['facets'] as $name => $facet) {
            if (!is_array($facet)) {
                continue;
            }
            if ((int) ($facet['per_page'] ?? 0) > 0) {
                if (empty($facet['paginate'])) {
                    $settingsConfig['facet']['facets'][$name]['paginate'] = true;
                    $changed = true;
                }
            } else {
                $settingsConfig['facet']['facets'][$name]['per_page'] = 10;
                $changed = true;
            }
        }
        if ($changed) {
            $connection->executeStatement(
                'UPDATE `search_config` SET `settings` = :settings WHERE `id` = :id',
                [
                    'settings' => json_encode($settingsConfig, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    'id' => (int) $row['id'],
                ]
            );
        }
    }

    $message = new PsrMessage(
        'A new option allows to enable the pagination for facets. You may need to check your facets if you use a custom theme.' // @translate
    );
    $messenger->addWarning($message);
}

/************************
 * Fixes for old upgrades
 */

// Data integrity for search config references. Runs on every upgrade to repair
// sites broken by stale `advancedsearch_all_configs` or by per-site
// `advancedsearch_configs` not listing the ids referenced by main/items/media/
// item_sets/item_sets_browse settings or by site navigation. Without this, a
// search-page route may be missing while MvcListeners forces the matched route
// to its slug on item set redirects, crashing the site.
$allConfigs = $connection
    ->executeQuery('SELECT `id`, `slug` FROM `search_config` ORDER BY `id` ASC')
    ->fetchAllKeyValue();
$allConfigs = array_map('strval', $allConfigs);
$allConfigIds = array_map('intval', array_keys($allConfigs));

// Refresh main settings: id => slug map used to register routes.
$settings->set('advancedsearch_all_configs', $allConfigs);

$listNavSearchConfigs = function (array $linksIn, array &$navSearchConfigs) use (&$listNavSearchConfigs) {
    foreach ($linksIn as $data) {
        if (($data['type'] ?? '') === 'searchingPage'
            && !empty($data['data']['advancedsearch_config_id'])
        ) {
            $navSearchConfigs[] = (int) $data['data']['advancedsearch_config_id'];
        }
        if (!empty($data['links'])) {
            $listNavSearchConfigs($data['links'], $navSearchConfigs);
        }
    }
    return $navSearchConfigs;
};

$referenceKeys = [
    'advancedsearch_main_config',
    'advancedsearch_items_config',
    'advancedsearch_media_config',
    'advancedsearch_item_sets_config',
    'advancedsearch_item_sets_browse_config',
];

$sites = $api->search('sites')->getContent();
$repairedSites = [];
foreach ($sites as $site) {
    $siteSettings->setTargetId($site->id());
    $current = $siteSettings->get('advancedsearch_configs', []) ?: [];
    $current = array_values(array_unique(array_filter(array_map('intval', is_array($current) ? $current : []))));

    $referenced = [];
    foreach ($referenceKeys as $key) {
        $value = (int) $siteSettings->get($key);
        if ($value && in_array($value, $allConfigIds, true)) {
            $referenced[] = $value;
        } elseif ($value && !in_array($value, $allConfigIds, true)) {
            // Stale reference to a deleted search_config: clear it.
            $siteSettings->delete($key);
        }
    }

    $navSearchConfigs = [];
    $listNavSearchConfigs($site->navigation() ?: [], $navSearchConfigs);
    foreach ($navSearchConfigs as $navId) {
        if ($navId && in_array($navId, $allConfigIds, true)) {
            $referenced[] = $navId;
        }
    }

    // Drop ids that no longer exist in search_config.
    $current = array_values(array_intersect($current, $allConfigIds));
    $merged = array_values(array_unique(array_merge($current, $referenced)));
    sort($merged);
    sort($current);
    if ($current !== $merged) {
        $siteSettings->set('advancedsearch_configs', $merged);
        $repairedSites[] = $site->slug();
    }
}

if ($repairedSites) {
    $message = new PsrMessage(
        'Search config availability was repaired for sites referencing search pages absent from "Available search pages": {sites}.', // @translate
        ['sites' => implode(', ', $repairedSites)]
    );
    $messenger->addWarning($message);
}

// Cleanup of dead settings written by historical upgrade blocks but never read
// nor removed by any later block. Idempotent.
$deadMainKeys = [
    // Set at 3.4.37, never read in code, only "_property_improved",
    // "_resource_metadata_improved" and "_media_type_improved" were deleted at
    // 3.4.39, leaving "_metadata_improved" orphaned.
    'advancedsearch_metadata_improved',
];
foreach ($deadMainKeys as $key) {
    $settings->delete($key);
}
$siteIdsAll = $api->search('sites', [], ['returnScalar' => 'id'])->getContent();
foreach ($siteIdsAll as $siteId) {
    $siteSettings->setTargetId($siteId);
    foreach ($deadMainKeys as $key) {
        $siteSettings->delete($key);
    }
}

if (version_compare($oldVersion, '3.4.63', '<')) {
    // Ensure the internal engines exist: a public-capped one and an admin
    // one. The call is idempotent (each engine is created only when missing
    // by name), so it adds the engines absent from installs predating the
    // public/admin split, without touching any legacy engine, suggester or
    // default search config.
    $this->createDefaultSearchConfig();

    // The form adapter "api" was removed: the api queries are normalized
    // generically (Query::fromApiQuery), without any config, so the specific
    // adapter and its conversion settings are useless. The configs using it are
    // switched to the standard form adapter; they keep their engine, so the api
    // redirection (main setting "advancedsearch_api_config") still works as is.
    $apiConfigs = $connection->fetchAllKeyValue(
        "SELECT `id`, `name` FROM `search_config` WHERE `form_adapter` = 'api'"
    );
    if ($apiConfigs) {
        $connection->executeStatement(
            "UPDATE `search_config` SET `form_adapter` = 'main' WHERE `form_adapter` = 'api'"
        );
        $messenger->addWarning(new PsrMessage(
            'The form adapter "api" was removed: api queries are now handled natively by every engine. The search configs using it were switched to the standard form adapter and keep their engine: {names}. The api redirection of the main settings is unchanged.', // @translate
            ['names' => implode(', ', $apiConfigs)]
        ));
    }
}

if (version_compare($oldVersion, '3.4.64', '<')) {
    // The format of the search config settings changed. An older SearchSolr
    // cannot read it, so it is disabled instead of blocking this upgrade. The
    // message is added at the end of the upgrade.
    $searchSolrIsActive = $connection->fetchOne("SELECT `is_active` FROM `module` WHERE `id` = 'SearchSolr'");
    if ($searchSolrIsActive !== false && !$this->isModuleVersionAtLeast('SearchSolr', '3.5.70')) {
        $searchSolrMinVersion = '3.5.70';
        if ($searchSolrIsActive) {
            $connection->executeStatement("UPDATE `module` SET `is_active` = 0 WHERE `id` = 'SearchSolr'");
            $searchSolrDisabled = true;
        }
    }


    // The engine specific settings of a search page (field boosts, minimum
    // match, tie breaker) move from the section "index" to the reserved section
    // "engine", filled by the module of the engine (e.g. SearchSolr).
    $configs = $connection->fetchAllAssociative(
        'SELECT `id`, `settings` FROM `search_config` ORDER BY `id` ASC'
    );
    foreach ($configs as $configRow) {
        $configSettings = json_decode((string) $configRow['settings'], true) ?: [];
        $hasChange = false;
        foreach (['field_boosts', 'minimum_match', 'tie_breaker'] as $key) {
            if (array_key_exists($key, $configSettings['index'] ?? [])) {
                $value = $configSettings['index'][$key];
                unset($configSettings['index'][$key]);
                if ($value !== '' && $value !== null && $value !== []
                    && ($configSettings['engine'][$key] ?? '') === ''
                ) {
                    $configSettings['engine'][$key] = $value;
                }
                $hasChange = true;
            }
        }
        if ($hasChange) {
            $connection->executeStatement(
                'UPDATE `search_config` SET `settings` = ? WHERE `id` = ?;',
                [json_encode($configSettings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), (int) $configRow['id']]
            );
        }
    }

    // The settings of the advanced filter (number of filters, joiners,
    // operators, fields…) are stored with the filter of type "Advanced"
    // instead of a separate section "form.advanced".
    $configs = $connection->fetchAllAssociative(
        'SELECT `id`, `settings` FROM `search_config` ORDER BY `id` ASC'
    );
    foreach ($configs as $configRow) {
        $configSettings = json_decode((string) $configRow['settings'], true) ?: [];
        if (!array_key_exists('advanced', $configSettings['form'] ?? [])) {
            continue;
        }
        $advanced = $configSettings['form']['advanced'] ?: [];
        unset($configSettings['form']['advanced']);
        $filters = $configSettings['form']['filters'] ?? [];
        foreach ($filters as $key => $filter) {
            if ($key === 'advanced' || ($filter['type'] ?? '') === 'Advanced' || ($filter['field'] ?? '') === 'advanced') {
                $filters[$key] = $filter + $advanced;
                // Move the fields as last key for end user.
                $fields = $filters[$key]['fields'] ?? [];
                unset($filters[$key]['fields']);
                $filters[$key]['fields'] = $fields;
                break;
            }
        }
        $configSettings['form']['filters'] = $filters;
        $connection->executeStatement(
            'UPDATE `search_config` SET `settings` = ? WHERE `id` = ?;',
            [json_encode($configSettings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), (int) $configRow['id']]
        );
    }

    // The manual list of values of a filter is a dedicated setting "values"
    // ("value" => "label"), no more the option "value_options".
    $configs = $connection->fetchAllAssociative(
        'SELECT `id`, `settings` FROM `search_config` ORDER BY `id` ASC'
    );
    foreach ($configs as $configRow) {
        $configSettings = json_decode((string) $configRow['settings'], true) ?: [];
        $hasChange = false;
        foreach ($configSettings['form']['filters'] ?? [] as $key => $filter) {
            if (empty($filter['options']['value_options']) || !empty($filter['values'])) {
                continue;
            }
            // The legacy list has no label: only the values were used.
            $values = [];
            foreach ((array) $filter['options']['value_options'] as $v) {
                $v = is_scalar($v) ? trim((string) $v) : '';
                if ($v !== '') {
                    $values[$v] = '';
                }
            }
            unset($filter['options']['value_options']);
            if (empty($filter['options'])) {
                unset($filter['options']);
            }
            $filter['values'] = $values;
            $configSettings['form']['filters'][$key] = $filter;
            $hasChange = true;
        }
        if ($hasChange) {
            $connection->executeStatement(
                'UPDATE `search_config` SET `settings` = ? WHERE `id` = ?;',
                [json_encode($configSettings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), (int) $configRow['id']]
            );
        }
    }

    // The facet types "Link", "TreeLink" and "ThesaurusLink" are the types
    // "Checkbox", "Tree" and "Thesaurus" with the option "as_link".
    $configs = $connection->fetchAllAssociative(
        'SELECT `id`, `settings` FROM `search_config` ORDER BY `id` ASC'
    );
    $linkTypes = ['Link' => 'Checkbox', 'TreeLink' => 'Tree', 'ThesaurusLink' => 'Thesaurus'];
    foreach ($configs as $configRow) {
        $configSettings = json_decode((string) $configRow['settings'], true) ?: [];
        $hasChange = false;
        foreach ($configSettings['facet']['facets'] ?? [] as $key => $facet) {
            $type = $facet['type'] ?? '';
            if (!isset($linkTypes[$type])) {
                continue;
            }
            $facet['type'] = $linkTypes[$type];
            $facet['as_link'] = true;
            $configSettings['facet']['facets'][$key] = $facet;
            $hasChange = true;
        }
        if ($hasChange) {
            $connection->executeStatement(
                'UPDATE `search_config` SET `settings` = ? WHERE `id` = ?;',
                [json_encode($configSettings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), (int) $configRow['id']]
            );
        }
    }

    // The position of the block of facets is a setting of the facets
    // ("facet.position"), no more of the results ("results.facets").
    $configs = $connection->fetchAllAssociative(
        'SELECT `id`, `settings` FROM `search_config` ORDER BY `id` ASC'
    );
    foreach ($configs as $configRow) {
        $configSettings = json_decode((string) $configRow['settings'], true) ?: [];
        if (!isset($configSettings['results']['facets'])) {
            continue;
        }
        $configSettings['facet']['position'] ??= $configSettings['results']['facets'];
        unset($configSettings['results']['facets']);
        $connection->executeStatement(
            'UPDATE `search_config` SET `settings` = ? WHERE `id` = ?;',
            [json_encode($configSettings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), (int) $configRow['id']]
        );
    }

    // The quick filter is a standard filter displayed in the simple search,
    // no more a specialized setting of the form.
    $configs = $connection->fetchAllAssociative(
        'SELECT `id`, `settings` FROM `search_config` ORDER BY `id` ASC'
    );
    foreach ($configs as $configRow) {
        $configSettings = json_decode((string) $configRow['settings'], true) ?: [];
        $quickField = $configSettings['form']['quick_filter'] ?? '';
        $hasChange = array_intersect_key($configSettings['form'] ?? [], array_flip(['quick_filter', 'quick_filter_label', 'quick_filter_values', 'quick_filter_advanced']));
        if (!$hasChange) {
            continue;
        }
        if ($quickField) {
            $values = [];
            foreach ($configSettings['form']['quick_filter_values'] ?? [] as $k => $v) {
                $values[(string) $k] = (string) $v;
            }
            $filter = [
                'field' => $quickField,
                'label' => (string) ($configSettings['form']['quick_filter_label'] ?? ''),
                'type' => 'Select',
                'display_in' => empty($configSettings['form']['quick_filter_advanced']) ? 'simple' : 'both',
            ];
            if ($values) {
                $filter['values'] = $values;
            }
            $name = $quickField;
            if (isset($configSettings['form']['filters'][$name])) {
                $name .= '_quick';
            }
            $configSettings['form']['filters'][$name] = $filter;
        }
        unset(
            $configSettings['form']['quick_filter'],
            $configSettings['form']['quick_filter_label'],
            $configSettings['form']['quick_filter_values'],
            $configSettings['form']['quick_filter_advanced']
        );
        $connection->executeStatement(
            'UPDATE `search_config` SET `settings` = ? WHERE `id` = ?;',
            [json_encode($configSettings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), (int) $configRow['id']]
        );
    }

    // The record or full text button is a standard filter of type "Rft", no
    // more a specialized setting of the form.
    $configs = $connection->fetchAllAssociative(
        'SELECT `id`, `settings` FROM `search_config` ORDER BY `id` ASC'
    );
    foreach ($configs as $configRow) {
        $configSettings = json_decode((string) $configRow['settings'], true) ?: [];
        if (!array_key_exists('rft', $configSettings['form'] ?? [])) {
            continue;
        }
        $rft = $configSettings['form']['rft'];
        unset($configSettings['form']['rft']);
        if ($rft) {
            $configSettings['form']['filters']['rft'] = [
                'field' => 'rft',
                'type' => 'Rft',
                'rft' => $rft,
            ];
        }
        $connection->executeStatement(
            'UPDATE `search_config` SET `settings` = ? WHERE `id` = ?;',
            [json_encode($configSettings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), (int) $configRow['id']]
        );
    }

    // The sort selector is stored flat: "name => label".
    $configs = $connection->fetchAllAssociative(
        'SELECT `id`, `settings` FROM `search_config` ORDER BY `id` ASC'
    );
    foreach ($configs as $configRow) {
        $configSettings = json_decode((string) $configRow['settings'], true) ?: [];
        $sortList = $configSettings['results']['sort_list'] ?? [];
        if (!$sortList || !is_array(reset($sortList))) {
            continue;
        }
        $configSettings['results']['sort_list'] = array_map(fn ($sort) => is_array($sort) ? (string) ($sort['label'] ?? '') : (string) $sort, $sortList);
        $connection->executeStatement(
            'UPDATE `search_config` SET `settings` = ? WHERE `id` = ?;',
            [json_encode($configSettings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), (int) $configRow['id']]
        );
    }

    // The settings of the advanced filter are options of the filter, with a
    // list of elements of a row instead of a boolean by element.
    $configs = $connection->fetchAllAssociative(
        'SELECT `id`, `settings` FROM `search_config` ORDER BY `id` ASC'
    );
    foreach ($configs as $configRow) {
        $configSettings = json_decode((string) $configRow['settings'], true) ?: [];
        $filter = $configSettings['form']['filters']['advanced'] ?? null;
        if (!$filter || isset($filter['options']['field_elements'])) {
            continue;
        }
        $elements = array_keys(array_filter([
            'joiner' => !empty($filter['field_joiner']),
            'joiner_not' => !empty($filter['field_joiner_not']),
            'operator' => !empty($filter['field_operator']),
            'autosuggest' => !empty($filter['field_value_autosuggest']),
        ]));
        $options = array_filter([
            'default_number' => isset($filter['default_number']) ? (int) $filter['default_number'] : 1,
            'max_number' => isset($filter['max_number']) ? (int) $filter['max_number'] : 10,
            'field_elements' => $elements,
            'field_operators' => $filter['field_operators'] ?? [],
            'fields' => $filter['fields'] ?? [],
        ], fn ($v) => $v !== [] && $v !== '');
        unset(
            $filter['default_number'], $filter['max_number'],
            $filter['field_joiner'], $filter['field_joiner_not'],
            $filter['field_operator'], $filter['field_value_autosuggest'],
            $filter['field_operators'], $filter['fields']
        );
        $filter['options'] = $options + ($filter['options'] ?? []);
        $configSettings['form']['filters']['advanced'] = $filter;
        $connection->executeStatement(
            'UPDATE `search_config` SET `settings` = ? WHERE `id` = ?;',
            [json_encode($configSettings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), (int) $configRow['id']]
        );
    }

    // The select filter stores its type as "Select" and its variants as
    // options ("multiple" and "value_layout").
    $configs = $connection->fetchAllAssociative(
        'SELECT `id`, `settings` FROM `search_config` ORDER BY `id` ASC'
    );
    $selectTypes = [
        'SelectFlat' => [false, 'flat'],
        'SelectGroup' => [false, 'group'],
        'MultiSelect' => [true, ''],
        'MultiSelectFlat' => [true, 'flat'],
        'MultiSelectGroup' => [true, 'group'],
    ];
    foreach ($configs as $configRow) {
        $configSettings = json_decode((string) $configRow['settings'], true) ?: [];
        $hasChange = false;
        foreach ($configSettings['form']['filters'] ?? [] as $key => $filter) {
            $type = $filter['type'] ?? '';
            if (!isset($selectTypes[$type])) {
                continue;
            }
            [$multiple, $layout] = $selectTypes[$type];
            $filter['type'] = 'Select';
            if ($multiple) {
                $filter['options']['multiple'] = true;
            }
            if ($layout) {
                $filter['options']['value_layout'] = $layout;
            }
            $configSettings['form']['filters'][$key] = $filter;
            $hasChange = true;
        }
        if ($hasChange) {
            $connection->executeStatement(
                'UPDATE `search_config` SET `settings` = ? WHERE `id` = ?;',
                [json_encode($configSettings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), (int) $configRow['id']]
            );
        }
    }

    // The mode is stored once, no more copied in each facet.
    $configs = $connection->fetchAllAssociative(
        'SELECT `id`, `settings` FROM `search_config` ORDER BY `id` ASC'
    );
    foreach ($configs as $configRow) {
        $configSettings = json_decode((string) $configRow['settings'], true) ?: [];
        $hasChange = false;
        foreach ($configSettings['facet']['facets'] ?? [] as $key => $facet) {
            if (isset($facet['mode'])) {
                unset($configSettings['facet']['facets'][$key]['mode']);
                $hasChange = true;
            }
        }
        if ($hasChange) {
            $connection->executeStatement(
                'UPDATE `search_config` SET `settings` = ? WHERE `id` = ?;',
                [json_encode($configSettings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), (int) $configRow['id']]
            );
        }
    }

    // Complete the conversion of the facets: the legacy option "integer"
    // becomes "first_digits", the bounds move from the html attributes to the
    // root, and the keys duplicated in the free options are removed.
    $configs = $connection->fetchAllAssociative(
        'SELECT `id`, `settings` FROM `search_config` ORDER BY `id` ASC'
    );
    $facetRootKeys = ['boolean_filter', 'field_end', 'paginate', 'language_site', 'languages', 'thesaurus', 'min', 'max', 'step', 'first_digits', 'scale_mode', 'scale_breakpoints', 'scale_show_ticks', 'value_labels', 'value_labels_table', 'field', 'label', 'type', 'order', 'limit', 'state', 'more', 'per_page', 'display_count', 'as_link', 'mode'];
    foreach ($configs as $configRow) {
        $configSettings = json_decode((string) $configRow['settings'], true) ?: [];
        $hasChange = false;
        foreach ($configSettings['facet']['facets'] ?? [] as $key => $facet) {
            $original = $facet;
            if (array_key_exists('integer', $facet)) {
                $facet['first_digits'] ??= $facet['integer'];
                unset($facet['integer']);
            }
            foreach (['min', 'max', 'step'] as $k) {
                if (isset($facet['attributes'][$k])) {
                    $facet[$k] ??= $facet['attributes'][$k];
                    unset($facet['attributes'][$k]);
                }
            }
            if (empty($facet['attributes'])) {
                unset($facet['attributes']);
            }
            foreach ($facetRootKeys as $k) {
                if (isset($facet['options'][$k]) && array_key_exists($k, $facet)) {
                    unset($facet['options'][$k]);
                }
            }
            if (empty($facet['options'])) {
                unset($facet['options']);
            }
            if ($facet !== $original) {
                $configSettings['facet']['facets'][$key] = $facet;
                $hasChange = true;
            }
        }
        if ($hasChange) {
            $connection->executeStatement(
                'UPDATE `search_config` SET `settings` = ? WHERE `id` = ?;',
                [json_encode($configSettings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), (int) $configRow['id']]
            );
        }
    }
    // Check the themes that override the templates whose data contract
    // changed with the new format of the search config settings.
    $themeChecks = [];

    // The position of the facets is read from "facet.position" instead of
    // "results.facets" in search.phtml. A theme reading the old key without
    // the new one displays the facets at the default position only.
    foreach (glob(OMEKA_PATH . '/themes/*/view/search/search.phtml') as $file) {
        $content = (string) file_get_contents($file);
        $readsOldKey = strpos($content, "'results', 'facets'") !== false
            || strpos($content, '"results", "facets"') !== false
            || strpos($content, "['facets']") !== false;
        $readsNewKey = strpos($content, "'facet', 'position'") !== false
            || strpos($content, '"facet", "position"') !== false;
        if ($readsOldKey && !$readsNewKey) {
            $themeChecks['search.phtml (facet position)'][] = mb_substr($file, mb_strlen(OMEKA_PATH) + 1);
        }
    }

    // The properties of the results support a map with labels and the pseudo
    // properties "header" and "body" in results.phtml. A theme rendering the
    // setting without them skips these new options.
    foreach (glob(OMEKA_PATH . '/themes/*/view/search/results.phtml') as $file) {
        $content = (string) file_get_contents($file);
        $readsProperties = strpos($content, "'results', 'properties'") !== false
            || strpos($content, '"results", "properties"') !== false;
        $handlesPseudo = strpos($content, "'header'") !== false
            || strpos($content, '"header"') !== false;
        if ($readsProperties && !$handlesPseudo) {
            $themeChecks['results.phtml (properties header/body)'][] = mb_substr($file, mb_strlen(OMEKA_PATH) + 1);
        }
    }

    // The settings of the record or full text search moved from "form.rft" to
    // the options of the filter "rft".
    $manageModuleAndResources = $this->getManageModuleAndResources();
    $result = $skipThemeResults($manageModuleAndResources->checkStringsInFiles(
        ["'form', 'rft'", '"form", "rft"'],
        'themes/*/view/search/*'
    ));
    if ($result) {
        $themeChecks['rft (settings moved to filter options)'] = array_values(array_unique($result));
    }

    foreach ($themeChecks as $check => $files) {
        $themeChecks[$check] = $skipThemeResults($files);
    }
    $themeChecks = array_filter($themeChecks);
    if ($themeChecks) {
        $messenger->addWarning(new PsrMessage(
            'The format of the search config settings was simplified (position of the facets, properties of the results, record or full text filter). Check and update the listed theme templates: {json}', // @translate
            ['json' => json_encode($themeChecks, 448)]
        ));
    }

    // The four lists of item sets to redirect are merged into the single map
    // "advancedsearch_item_sets_redirects", that is already the only one read.
    // An item set could be set in two lists, and the merge silently kept the
    // mode "browse", so the applied redirection was not the expected one.
    $siteIds = $api->search('sites', [], ['returnScalar' => 'id'])->getContent();
    $conflictsBySite = [];
    foreach ($siteIds as $siteId) {
        $siteId = (int) $siteId;
        $getList = function (string $name) use ($siteSettings, $siteId): array {
            $value = $siteSettings->get($name, [], $siteId);
            return is_array($value) ? $value : [];
        };

        $browse = array_fill_keys($getList('advancedsearch_item_sets_redirect_browse'), 'browse');
        $search = array_fill_keys($getList('advancedsearch_item_sets_redirect_search'), 'search');
        $first = array_fill_keys($getList('advancedsearch_item_sets_redirect_search_first'), 'first');
        $pageUrl = $getList('advancedsearch_item_sets_redirect_page_url');

        // Keep the previous precedence, so the stored redirections don't change.
        $default = 'browse';
        foreach (['first' => $first, 'search' => $search, 'browse' => $browse] as $mode => $list) {
            if (isset($list['all'])) {
                $default = $mode;
            }
        }
        unset($browse['all'], $search['all'], $first['all']);

        // An item set set in two lists keeps the mode of the first list.
        $conflicts = array_keys(array_intersect_key($browse, $search)
            + array_intersect_key($browse, $first)
            + array_intersect_key($search, $first));
        if ($conflicts) {
            $conflictsBySite[$siteId] = $conflicts;
        }

        $merged = ['default' => $default] + $browse + $search + $first + $pageUrl;

        $siteSettings->set('advancedsearch_item_sets_redirects', $merged, $siteId);

        $siteSettings->delete('advancedsearch_item_sets_redirect_browse', $siteId);
        $siteSettings->delete('advancedsearch_item_sets_redirect_search', $siteId);
        $siteSettings->delete('advancedsearch_item_sets_redirect_search_first', $siteId);
        $siteSettings->delete('advancedsearch_item_sets_redirect_page_url', $siteId);
        // The two aliases kept for old themes are removed too.
        $siteSettings->delete('advancedsearch_redirect_itemsets', $siteId);
        $siteSettings->delete('advancedsearch_redirect_itemset', $siteId);
    }

    $messenger->addSuccess(new PsrMessage(
        'The four lists of redirection of the item sets are merged into the single setting "Redirection of the page of an item set" for {count} sites.', // @translate
        ['count' => count($siteIds)]
    ));

    if ($conflictsBySite) {
        $messenger->addWarning(new PsrMessage(
            'Some item sets were set in more than one list of redirection: the first mode was kept, as before, but it may not be the expected one. Check the setting for these sites and item sets: {json}', // @translate
            ['json' => json_encode($conflictsBySite, 448)]
        ));
    }

    // The two aliases are removed, so warn the themes that still read them.
    $themesWithAlias = [];
    foreach (glob(OMEKA_PATH . '/themes/*/view', GLOB_ONLYDIR) ?: [] as $themeView) {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($themeView));
        foreach ($iterator as $file) {
            if ($file->isFile()
                && $file->getExtension() === 'phtml'
                && strpos((string) file_get_contents($file->getPathname()), 'advancedsearch_redirect_itemset') !== false
            ) {
                $themesWithAlias[] = mb_substr($file->getPathname(), mb_strlen(OMEKA_PATH) + 1);
            }
        }
    }
    if ($themesWithAlias) {
        $messenger->addWarning(new PsrMessage(
            'The site settings "advancedsearch_redirect_itemset" and "advancedsearch_redirect_itemsets" are removed: use "advancedsearch_item_sets_redirects". Update the listed theme templates: {json}', // @translate
            ['json' => json_encode($themesWithAlias, 448)]
        ));
    }

    // The 84 query types for the filters are reduced to the 39 displayed ones:
    // the negative types are derived from their positive one and the
    // duplicates are families and variants.
    // The autoloader of the module is not available during the upgrade.
    require_once dirname(__DIR__, 2) . '/src/Stdlib/SearchResources.php';
    $reduce = fn ($types) => is_array($types)
        ? \AdvancedSearch\Stdlib\SearchResources::collapseFilterTypes($types)
        : [];

    $settings->set('advancedsearch_filter_types', $reduce($settings->get('advancedsearch_filter_types')));

    foreach ($api->search('sites', [], ['returnScalar' => 'id'])->getContent() as $siteId) {
        $siteId = (int) $siteId;
        $siteSettings->set(
            'advancedsearch_filter_types',
            $reduce($siteSettings->get('advancedsearch_filter_types', [], $siteId)),
            $siteId
        );
    }

    $messenger->addSuccess(new PsrMessage(
        'The query types for the filters are simplified: 39 types are displayed in the settings instead of 84, since the negative ones are derived and the duplicates are families and variants.' // @translate
    ));

    // The default sort is now the most recent resources first. The sort list of
    // a search config is updated only when it was never customized, that is
    // when it contains exactly the keys of a previous default, in the same
    // order: any other list is a choice of the user and is kept as is.
    // The sort "relevance asc" is rarely available, so it is not taken in
    // account in the comparison, on both sides.
    $previousDefaultSorts = [
        'relevance desc',
        'dcterms:title asc',
        'dcterms:title desc',
        'dcterms:date asc',
        'dcterms:date desc',
    ];

    $newSorts = [
        'id desc' => 'Most recent', // @translate
        'id asc' => 'Oldest', // @translate
    ];

    $updated = [];
    $skipped = [];
    $searchConfigs = $connection->fetchAllKeyValue(
        'SELECT `id`, `settings` FROM `search_config`'
    );
    foreach ($searchConfigs as $searchConfigId => $searchConfigSettings) {
        $searchConfigSettings = json_decode((string) $searchConfigSettings, true) ?: [];
        $sortList = $searchConfigSettings['results']['sort_list'] ?? [];
        if (!is_array($sortList) || !count($sortList)) {
            continue;
        }
        $name = $connection->fetchOne(
            'SELECT `name` FROM `search_config` WHERE `id` = :id',
            ['id' => $searchConfigId]
        );
        $sortKeys = array_values(array_diff(array_keys($sortList), ['relevance asc']));
        if ($sortKeys !== $previousDefaultSorts) {
            $skipped[] = $name;
            continue;
        }
        $searchConfigSettings['results']['sort_list'] = $newSorts + $sortList;
        $connection->executeStatement(
            'UPDATE `search_config` SET `settings` = :settings WHERE `id` = :id',
            [
                'settings' => json_encode($searchConfigSettings, 320),
                'id' => $searchConfigId,
            ]
        );
        $updated[] = $name;
    }

    if ($updated) {
        $messenger->addSuccess(new PsrMessage(
            'The sorts "Most recent" and "Oldest" were prepended to the search pages that kept the default sort list, so the results are now displayed from the most recent one: {names}.', // @translate
            ['names' => implode(', ', $updated)]
        ));
    }
    if ($skipped) {
        $messenger->addWarning(new PsrMessage(
            'The default sort is now the most recent resources first. The sort list of these search pages was customized, so it was not modified: {names}. The sorts "id desc" and "id asc" can be added manually.', // @translate
            ['names' => implode(', ', $skipped)]
        ));
    }

    $messenger->addSuccess(new PsrMessage(
        'A new option allows to replace the quick search of the theme and of the admin board by the form of the main search page, with a link to the advanced search, in a dialog or to the search page. See the main settings and the site settings.' // @translate
    ));

    $messenger->addWarning(new PsrMessage(
        'The joiner "not" of the advanced filters now implies the joiner "and"/"or": the select was not displayed at all when only "not" was checked, so the option had no effect. Check the search pages that use it.' // @translate
    ));

    // Some old configs kept sub-arrays in the settings of the filters, for
    // example the html attributes of the sub-elements of the filter "advanced",
    // that are no more managed. They are lists of strings since a long time, so
    // remove the remaining values that are arrays, else the config of the
    // search page cannot be displayed.
    $configs = $connection->fetchAllAssociative(
        'SELECT `id`, `settings` FROM `search_config` ORDER BY `id` ASC'
    );
    $cleaned = [];
    foreach ($configs as $configRow) {
        $configSettings = json_decode((string) $configRow['settings'], true) ?: [];
        $hasChange = false;
        foreach ($configSettings['form']['filters'] ?? [] as $key => $filter) {
            if (!is_array($filter)) {
                continue;
            }
            foreach (['attributes', 'values', 'field_operators'] as $name) {
                if (empty($filter[$name]) || !is_array($filter[$name])) {
                    continue;
                }
                $list = array_filter($filter[$name], 'is_scalar');
                if ($list === $filter[$name]) {
                    continue;
                }
                if ($list) {
                    $configSettings['form']['filters'][$key][$name] = $list;
                } else {
                    unset($configSettings['form']['filters'][$key][$name]);
                }
                $hasChange = true;
            }
        }
        if ($hasChange) {
            $connection->executeStatement(
                'UPDATE `search_config` SET `settings` = :settings WHERE `id` = :id',
                [
                    'settings' => json_encode($configSettings, 320),
                    'id' => (int) $configRow['id'],
                ]
            );
            $cleaned[] = (int) $configRow['id'];
        }
    }

    if ($cleaned) {
        $messenger->addWarning(new PsrMessage(
            'Some obsolete settings of the filters were removed in {count} search pages, in particular the html attributes of the sub-elements of the filter "advanced". Check them.', // @translate
            ['count' => count($cleaned)]
        ));
    }
}

if (version_compare($oldVersion, '3.4.65', '<')) {
    $messenger->addWarning(new PsrMessage(
        'The facets of the internal engine no more count the values selected in the facet itself, like the Solr engine, so the other values of a facet stay available once a value is selected. Set the joiner "and" on a facet to keep the previous behaviour. Check the search pages.' // @translate
    ));

    // The option for the search on a partial word is no more a checkbox: the
    // search on the beginning of the words was added, that uses the index of
    // the full text, unlike the search anywhere in the values.
    $configs = $connection->fetchAllAssociative(
        'SELECT `id`, `settings` FROM `search_config` ORDER BY `id` ASC'
    );
    $partialWords = [];
    foreach ($configs as $configRow) {
        $configSettings = json_decode((string) $configRow['settings'], true) ?: [];
        $partialWord = $configSettings['q']['default_search_partial_word'] ?? null;
        if ($partialWord === null || is_string($partialWord)) {
            continue;
        }
        // The only previous mode was the search anywhere in the values.
        $configSettings['q']['default_search_partial_word'] = $partialWord ? 'anywhere' : '';
        $connection->executeStatement(
            'UPDATE `search_config` SET `settings` = :settings WHERE `id` = :id',
            [
                'settings' => json_encode($configSettings, 320),
                'id' => (int) $configRow['id'],
            ]
        );
        if ($partialWord) {
            $partialWords[] = (int) $configRow['id'];
        }
    }

    if ($partialWords) {
        $messenger->addWarning(new PsrMessage(
            'The search on a partial word can now be done on the beginning of the words, that uses the index of the full text and is hundreds of times quicker than the search anywhere in the values, kept in {count} search pages. Check them.', // @translate
            ['count' => count($partialWords)]
        ));
    }
}

if (version_compare($oldVersion, '3.4.65', '<')) {
    // The default search page of the admin side bar is a specific setting now:
    // the main one is used by the sites that have no setting, so it must be a
    // page available in the sites. A page available only in admin was rendered
    // by the theme of a site when no site route was matched, for example on an
    // error page, and the missing route broke the whole page.
    $mainConfig = $settings->get('advancedsearch_main_config');
    if ($mainConfig) {
        $settings->set('advancedsearch_admin_config', $mainConfig);

        // The main setting is used when no site route is matched, but the page
        // may be rendered by the theme of a site, so it must be a page
        // available in a site: else it takes the one of the main site.
        $siteIds = $connection->fetchFirstColumn('SELECT `id` FROM `site` ORDER BY `id` ASC');
        $inSite = false;
        foreach ($siteIds as $siteId) {
            $siteSettings->setTargetId((int) $siteId);
            $availables = $siteSettings->get('advancedsearch_configs', []) ?: [];
            $availables = array_map('intval', is_array($availables) ? $availables : [$availables]);
            if (in_array((int) $mainConfig, $availables, true)) {
                $inSite = true;
                break;
            }
        }

        if (!$inSite) {
            $mainSiteId = (int) $settings->get('default_site');
            $replacement = null;
            if ($mainSiteId) {
                $siteSettings->setTargetId($mainSiteId);
                $replacement = (int) $siteSettings->get('advancedsearch_main_config') ?: null;
            }
            $settings->set('advancedsearch_main_config', $replacement);
            $messenger->addWarning(new PsrMessage(
                'The default search page was available only in admin, so it was moved to the new setting for the admin side bar and replaced by the one of the main site ({config}): a page that no site can display broke the sites when the theme rendered its form. Check the main settings.', // @translate
                ['config' => $replacement ?: '-']
            ));
        }
    }
}

if (version_compare($oldVersion, '3.4.68', '<')) {
    // The previous upgrades left the form settings under form.default and
    // replaced the filters by the aliases, so the advanced filter was lost.
    // Furthermore, the submit button became optional without any upgrade, so
    // the configs saved before have no button.
    $repaired = [];
    $configs = $connection->fetchAllAssociative(
        'SELECT `id`, `settings` FROM `search_config` ORDER BY `id` ASC'
    );
    foreach ($configs as $configRow) {
        $configSettings = json_decode((string) $configRow['settings'], true) ?: [];
        if (!is_array($configSettings['form'] ?? null)) {
            continue;
        }
        $hasChange = false;
        $default = $configSettings['form']['default'] ?? null;
        if (is_array($default)) {
            $advanced = $default['advanced'] ?? [];
            $filters = [];
            foreach ($default['filters'] ?? [] as $key => $filter) {
                if ($key === 'advanced' || ($filter['type'] ?? '') === 'Advanced') {
                    $key = 'advanced';
                    $elements = array_keys(array_filter([
                        'joiner' => !empty($advanced['field_joiner']),
                        'joiner_not' => !empty($advanced['field_joiner_not']),
                        'operator' => !empty($advanced['field_operator']),
                        'autosuggest' => !empty($advanced['field_value_autosuggest']),
                    ]));
                    $filter['options'] = array_filter([
                        'default_number' => isset($advanced['default_number']) ? (int) $advanced['default_number'] : 1,
                        'max_number' => isset($advanced['max_number']) ? (int) $advanced['max_number'] : 10,
                        'field_elements' => $elements,
                        'field_operators' => $advanced['field_operators'] ?? [],
                        'fields' => $advanced['fields'] ?? [],
                    ], fn ($v) => $v !== [] && $v !== '') + ($filter['options'] ?? []);
                }
                $filters[$key] = $filter;
            }
            // The filters rebuilt from the aliases have no type.
            foreach ($configSettings['form']['filters'] ?? [] as $key => $filter) {
                $isRebuilt = $filters
                    && empty($filter['type'])
                    && isset($configSettings['index']['aliases'][$filter['field'] ?? '']);
                if (!isset($filters[$key]) && !$isRebuilt) {
                    $filters[$key] = $filter;
                }
            }
            unset($default['name'], $default['filters'], $default['advanced']);
            unset($configSettings['form']['default'], $configSettings['form']['filters']);
            $configSettings['form'] = $default + $configSettings['form'] + ['filters' => $filters];
            $repaired[] = (int) $configRow['id'];
            $hasChange = true;
        }
        if (!array_key_exists('button_submit', $configSettings['form'])) {
            $configSettings['form']['button_submit'] = true;
            $configSettings['form']['label_submit'] ??= $translate('Search');
            $hasChange = true;
        }
        if ($hasChange) {
            $connection->executeStatement(
                'UPDATE `search_config` SET `settings` = ? WHERE `id` = ?;',
                [json_encode($configSettings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), (int) $configRow['id']]
            );
        }
    }
    if ($repaired) {
        $messenger->addWarning(new PsrMessage(
            'The form of the search configs #{ids} was restored after a previous upgrade. Check the filters.', // @translate
            ['ids' => implode(', #', $repaired)]
        ));
    }

    if (!$this->isModuleActive('JobQueue')) {
        $message = new PsrMessage(
            'The optional module {link}Job Queue{link_end} can be installed to avoid running the same background jobs several times in parallel and to limit the number of heavy jobs running at the same time.', // @translate
            ['link' => '<a href="https://gitlab.com/Daniel-KM/Omeka-S-module-JobQueue" target="_blank" rel="noopener">', 'link_end' => '</a>']
        );
        $message->setEscapeHtml(false);
        $messenger->addNotice($message);
    }

    // The simple args of the url (site, item set, class…) are now separate
    // conditions, like in the api: with Solr, the values of a multi-valued arg
    // are joined with "or" and no more with "and". Warn about the stored links
    // to a search page with such an arg.
    $slugs = $connection->fetchFirstColumn('SELECT `c`.`slug` FROM `search_config` `c` JOIN `search_engine` `e` ON `e`.`id` = `c`.`engine_id` WHERE `e`.`adapter` = "solarium"');
    $queries = [
        'block' => 'SELECT `b`.`id`, CONCAT(`s`.`slug`, "/", `p`.`slug`), `b`.`data` FROM `site_page_block` `b` JOIN `site_page` `p` ON `p`.`id` = `b`.`page_id` JOIN `site` `s` ON `s`.`id` = `p`.`site_id`',
        'navigation' => 'SELECT `id`, `slug`, `navigation` FROM `site`',
        'menu' => 'SELECT `site_id`, `id`, `value` FROM `site_setting` WHERE `id` LIKE "menu\_menu:%"',
    ];
    $regex = $slugs
        ? '~/(?:' . implode('|', array_map(fn ($slug) => preg_quote($slug, '~'), $slugs)) . ')\?([^"\s<>]+)~'
        : null;
    $found = [];
    foreach ($regex ? $queries : [] as $type => $sql) {
        foreach ($connection->fetchAllNumeric($sql) as [$id, $label, $value]) {
            preg_match_all($regex, html_entity_decode(stripslashes((string) $value)), $matches);
            foreach ($matches[1] as $queryString) {
                parse_str($queryString, $args);
                foreach ($args as $name => $arg) {
                    if (is_array($arg) && count($arg) > 1 && preg_match('~^(?:site|item_set|resource_class|resource_template|owner)_id~', (string) $name)) {
                        $found[] = "$type #$id ($label)";
                        continue 3;
                    }
                }
            }
        }
    }
    if ($found) {
        $message = new PsrMessage(
            'With Solr, the multiple values of a simple arg of the url (site, item set, class, template, owner) are now joined with "or", like in the api, and no more with "and". Check the links to the search pages in: {list}.', // @translate
            ['list' => implode(', ', array_slice(array_unique($found), 0, 50))]
        );
        $messenger->addWarning($message);
        $logger->warn($message->getMessage(), $message->getContext());
    }

    // The input type "MultiText" was displayed as a select of the values.
    $found = [];
    foreach ($connection->fetchAllKeyValue('SELECT `id`, `settings` FROM `search_config`') as $id => $configSettings) {
        $configSettings = json_decode((string) $configSettings, true) ?: [];
        foreach ($configSettings['form']['filters'] ?? [] as $filter) {
            if (strtolower(basename(strtr((string) ($filter['type'] ?? ''), '\\', '/'))) === 'multitext') {
                $found[] = '#' . $id . ' (' . ($filter['field'] ?? '') . ')';
            }
        }
    }
    if ($found) {
        $message = new PsrMessage(
            'The input type "Text (multiple, with a separator)" is now a text input and no more a select of the values. Set the type "Select" if needed in the search configs: {list}.', // @translate
            ['list' => implode(', ', $found)]
        );
        $messenger->addWarning($message);
        $logger->warn($message->getMessage(), $message->getContext());
    }
}

if (version_compare($oldVersion, '3.4.70', '<')) {
    // The lists of values of the search forms are now cached.
    $settings->set('advancedsearch_values_cache_reset', time());

    // The old checkbox of the partial word search stored "1" or "0" as string,
    // that the upgrade to 3.4.65 skipped. A missing value is the full text.
    $configs = $connection->fetchAllAssociative(
        'SELECT `id`, `settings` FROM `search_config` ORDER BY `id` ASC'
    );
    $partialWords = [];
    foreach ($configs as $configRow) {
        $configSettings = json_decode((string) $configRow['settings'], true) ?: [];
        $partialWord = $configSettings['q']['default_search_partial_word'] ?? null;
        if (in_array($partialWord, ['', 'start', 'anywhere'], true)) {
            continue;
        }
        $partialWord = in_array($partialWord, ['1', 1, true], true) ? '1' : '';
        $configSettings['q']['default_search_partial_word'] = $partialWord === '1' ? 'anywhere' : '';
        $connection->executeStatement(
            'UPDATE `search_config` SET `settings` = :settings WHERE `id` = :id',
            [
                'settings' => json_encode($configSettings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'id' => $configRow['id'],
            ]
        );
        if ($partialWord === '1') {
            $partialWords[] = (int) $configRow['id'];
        }
    }
    if ($partialWords) {
        $messenger->addWarning(new PsrMessage(
            'The search on a partial word anywhere in the values is slow on big bases. The search on the beginning of the words uses the index of the full text and is hundreds of times quicker. Check the search pages #{ids}.', // @translate
            ['ids' => implode(', #', $partialWords)]
        ));
    }
}
if (version_compare($oldVersion, '3.4.71', '<')) {
    // A search config may be a variant of another one, whose settings are
    // inherited. The block may be replayed, so the column is checked.
    $hasParent = (bool) $connection->executeQuery("SHOW COLUMNS FROM `search_config` LIKE 'parent_id'")->fetchOne();
    if (!$hasParent) {
        $connection->executeStatement('ALTER TABLE `search_config` ADD `parent_id` INT DEFAULT NULL AFTER `engine_id`');
        $connection->executeStatement('CREATE INDEX IDX_D684063727ACA70 ON `search_config` (`parent_id`)');
        $connection->executeStatement('ALTER TABLE `search_config` ADD CONSTRAINT FK_D684063727ACA70 FOREIGN KEY (`parent_id`) REFERENCES `search_config` (`id`)');
    }

    // The site setting "advancedsearch_hidden_query_filters_per_config" is
    // replaced by a variant of the search config with the hidden filters,
    // used by the site in place of the search config. The variant keeps the
    // slug, because the routes are defined per site.
    require_once dirname(__DIR__, 2) . '/src/Stdlib/SearchResources.php';
    $configsById = [];
    foreach ($connection->fetchAllAssociative('SELECT * FROM `search_config` ORDER BY `id` ASC') as $row) {
        $configsById[(int) $row['id']] = $row;
    }
    $configSettingNames = [
        'advancedsearch_main_config',
        'advancedsearch_items_config',
        'advancedsearch_media_config',
        'advancedsearch_item_sets_config',
        'advancedsearch_item_sets_browse_config',
        'advancedsearch_items_browse_config',
    ];
    $createdVariants = [];
    $skippedFilters = [];
    $rows = $connection->fetchAllAssociative(
        "SELECT `site_id`, `value` FROM `site_setting` WHERE `id` = 'advancedsearch_hidden_query_filters_per_config'"
    );
    foreach ($rows as $row) {
        $siteId = (int) $row['site_id'];
        $perConfig = json_decode((string) $row['value'], true);
        $siteSettings->setTargetId($siteId);
        $siteConfigIds = array_map('intval', (array) $siteSettings->get('advancedsearch_configs', []));
        foreach (is_array($perConfig) ? $perConfig : [] as $slug => $extraFilters) {
            if (is_string($extraFilters)) {
                parse_str(ltrim($extraFilters, "? \t\n\r\0\x0B"), $extraFilters);
            }
            if (!is_array($extraFilters) || !$extraFilters) {
                continue;
            }
            // The config of the site with this slug, else any config.
            $config = null;
            foreach ($configsById as $id => $configRow) {
                if ($configRow['slug'] === (string) $slug && (!$config || in_array($id, $siteConfigIds, true))) {
                    $config = $configRow;
                }
            }
            if (!$config) {
                $skippedFilters[] = sprintf('%s: %s = %s', $connection->fetchOne('SELECT `slug` FROM `site` WHERE `id` = ?', [$siteId]), $slug, preg_replace('~\\[\\d+\\]~', '[]', urldecode(http_build_query($extraFilters))));
                continue;
            }
            $configId = (int) $config['id'];
            $configSettings = json_decode((string) $config['settings'], true) ?: [];
            $hiddenFilters = $configSettings['request']['hidden_query_filters'] ?? [];
            $configSettings['request']['hidden_query_filters'] = \AdvancedSearch\Stdlib\SearchResources::normalizeHiddenQueryFilters(
                $hiddenFilters ? array_merge_recursive($hiddenFilters, $extraFilters) : $extraFilters
            );
            $siteSlug = (string) $connection->fetchOne('SELECT `slug` FROM `site` WHERE `id` = ?', [$siteId]);
            $connection->insert('search_config', [
                'engine_id' => $config['engine_id'],
                'parent_id' => $configId,
                'name' => mb_substr(sprintf('%s (%s)', $config['name'], $siteSlug), 0, 190),
                'slug' => $config['slug'],
                'form_adapter' => $config['form_adapter'],
                'settings' => json_encode($configSettings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'created' => (new \DateTime())->format('Y-m-d H:i:s'),
            ]);
            $variantId = (int) $connection->lastInsertId();
            $createdVariants[] = $variantId;

            // Use the variant in the site.
            $siteSettings->set('advancedsearch_configs', array_values(array_unique(array_map(
                fn ($id) => $id === $configId ? $variantId : $id,
                array_map('intval', (array) $siteSettings->get('advancedsearch_configs', []))
            ))));
            foreach ($configSettingNames as $name) {
                if ((int) $siteSettings->get($name) === $configId) {
                    $siteSettings->set($name, $variantId);
                }
            }
            $blocks = $connection->fetchAllAssociative(
                "SELECT `b`.`id`, `b`.`data` FROM `site_page_block` `b` JOIN `site_page` `p` ON `p`.`id` = `b`.`page_id` WHERE `p`.`site_id` = ? AND `b`.`layout` = 'searchingForm'",
                [$siteId]
            );
            foreach ($blocks as $block) {
                $data = json_decode((string) $block['data'], true) ?: [];
                if ((int) ($data['search_config'] ?? 0) === $configId) {
                    $data['search_config'] = is_int($data['search_config']) ? $variantId : (string) $variantId;
                    $connection->update('site_page_block', ['data' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)], ['id' => $block['id']]);
                }
            }
        }
    }
    $connection->executeStatement("DELETE FROM `site_setting` WHERE `id` = 'advancedsearch_hidden_query_filters_per_config'");
    if ($createdVariants) {
        // The routes are registered from this map.
        $settings->set('advancedsearch_all_configs', array_map('strval', $connection
            ->executeQuery('SELECT `id`, `slug` FROM `search_config` ORDER BY `id` ASC')
            ->fetchAllKeyValue()));
        $messenger->addWarning(new PsrMessage(
            'The hidden filters of the search pages set per site are replaced by variants of the search pages, used by the sites: #{ids}.', // @translate
            ['ids' => implode(', #', $createdVariants)]
        ));
    }
    if ($skippedFilters) {
        $message = new PsrMessage(
            'These hidden filters set per site were removed, because their search page does not exist: {list}.', // @translate
            ['list' => implode('; ', $skippedFilters)]
        );
        $messenger->addWarning($message);
        $logger->warn($message->getMessage(), $message->getContext());
    }
}


// This block of the version 3.4.66 is the last one, after the newer versions:
// it stores the new version of the module before dispatching the reindexing of
// the suggesters, because the job runs in another process that loads the module
// only when its version is the current one. So the job must start when all the
// other upgrades, in particular the restored search configs, are done.
if (version_compare($oldVersion, '3.4.66', '<')) {
    // The upgrade to 3.4.57 failed silently on MySQL, that does not support
    // "IF EXISTS" in "ALTER TABLE", so the old columns without default value
    // made any indexing of the suggestions fail.
    $alignSuggestionTable();

    // The upgrade to 3.4.57 migrated only the global suggestions (site_id = 0),
    // but a site reads its own rows, so the suggesters indexed for the sites
    // without any site row are reindexed.
    $sql = <<<'SQL'
        SELECT `search_suggester`.`id`, `search_suggester`.`settings`
        FROM `search_suggester`
        JOIN `search_engine` ON `search_engine`.`id` = `search_suggester`.`engine_id`
        WHERE `search_engine`.`adapter` = 'internal'
            AND NOT EXISTS (
                SELECT 1
                FROM `search_suggestion` s
                JOIN `search_suggestion_site` ss ON ss.`suggestion_id` = s.`id`
                WHERE s.`suggester_id` = `search_suggester`.`id`
                    AND ss.`site_id` <> 0
            )
        SQL;
    $siteIds = array_map('intval', $connection->fetchFirstColumn('SELECT `id` FROM `site`'));
    // The autoloader of the module is not available during the upgrade, but
    // the dispatcher checks the job class.
    require_once dirname(__DIR__, 2) . '/src/Job/IndexSuggestions.php';
    $reindexed = [];
    foreach ($connection->fetchAllKeyValue($sql) as $suggesterId => $suggesterSettings) {
        $suggesterSettings = json_decode((string) $suggesterSettings, true) ?: [];
        $sites = ($suggesterSettings['sites'] ?? null) ?: ['admin', 'all'];
        $sites = is_array($sites) ? $sites : [$sites];
        if (!in_array('all', $sites) && !array_intersect(array_map('intval', $sites), $siteIds)) {
            continue;
        }
        $reindexed[] = (int) $suggesterId;
    }

    // The job runs in another process, that loads the module only when its
    // version is the current one, so the version is stored before: this block
    // is the last one of the upgrade. An inactive module is not loaded at all.
    $isActive = (bool) $connection->fetchOne('SELECT `is_active` FROM `module` WHERE `id` = ?', ['AdvancedSearch']);
    if ($reindexed && $isActive) {
        $connection->executeStatement('UPDATE `module` SET `version` = ? WHERE `id` = ?', [$newVersion, 'AdvancedSearch']);
        $jobDispatcher = $services->get('Omeka\Job\Dispatcher');
        foreach ($reindexed as $suggesterId) {
            $jobDispatcher->dispatch(\AdvancedSearch\Job\IndexSuggestions::class, [
                'search_suggester_id' => $suggesterId,
                'force' => true,
            ]);
        }
        $messenger->addWarning(new PsrMessage(
            'The suggestions of the sites were missing since the upgrade to version 3.4.57, so the suggesters #{ids} are being reindexed in background.', // @translate
            ['ids' => implode(', #', $reindexed)]
        ));
    } elseif ($reindexed) {
        $messenger->addWarning(new PsrMessage(
            'The suggestions of the sites are missing since the upgrade to version 3.4.57: reindex the suggesters #{ids} once the module is active.', // @translate
            ['ids' => implode(', #', $reindexed)]
        ));
    }
}

// SearchSolr depends on the format of the search pages, so it should be
// upgraded after this module.
$searchSolrModule = $services->get('Omeka\ModuleManager')->getModule('SearchSolr');
if (!empty($searchSolrDisabled)) {
    $messenger->addWarning(new PsrMessage(
        'The module SearchSolr was disabled, because its version cannot read the new format of the search pages: update its directory to version {version} or above, upgrade it, then enable it again.', // @translate
        ['version' => $searchSolrMinVersion]
    ));
} elseif (!empty($searchSolrMinVersion)) {
    $messenger->addWarning(new PsrMessage(
        'The module SearchSolr cannot read the new format of the search pages: update its directory to version {version} or above, then upgrade it.', // @translate
        ['version' => $searchSolrMinVersion]
    ));
} elseif ($searchSolrModule && $searchSolrModule->getState() === \Omeka\Module\Manager::STATE_NEEDS_UPGRADE) {
    $messenger->addWarning(new PsrMessage(
        'The module SearchSolr must be upgraded too.' // @translate
    ));
}
