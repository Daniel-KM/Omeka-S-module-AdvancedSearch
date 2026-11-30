<?php declare(strict_types=1);

namespace AdvancedSearch\EngineAdapter;

use Common\Stdlib\EasyMeta;
use Doctrine\DBAL\Connection;
use Laminas\I18n\Translator\TranslatorInterface;

class Internal extends AbstractEngineAdapter
{
    /**
     * @var \Doctrine\DBAL\Connection
     */
    protected $connection;

    /**
     * @var \Common\Stdlib\EasyMeta
     */
    protected $easyMeta;

    /**
     * @param \Laminas\I18n\Translator\TranslatorInterface
     */
    protected $translator;

    protected $label = 'Internal [sql]'; // @translate

    // TODO No specific engine config, but specificities in config configure.
    protected $configFieldsetClass = null;

    protected $indexerClass = \AdvancedSearch\Indexer\InternalIndexer::class;

    protected $querierClass = \AdvancedSearch\Querier\InternalQuerier::class;

    public function __construct(Connection $connection, EasyMeta $easyMeta, TranslatorInterface $translator)
    {
        $this->connection = $connection;
        $this->easyMeta = $easyMeta;
        $this->translator = $translator;
    }

    public function getAvailableFields(): array
    {
        static $availableFields;

        if (isset($availableFields)) {
            return $availableFields;
        }

        // Special fields of Omeka.
        // The mapping is set by default.
        $fields = $this->getDefaultFields();

        // Display specific fields first, but keep standard fields.
        $aliases = $this->searchConfig
            ? $this->searchConfig->subSetting('index', 'aliases', [])
            : [];
        // Don't bypass default fields with the specific ones.
        $fields = array_merge($fields, $aliases);

        $propertyLabelsByTerms = $this->easyMeta->propertyLabels();
        foreach ($propertyLabelsByTerms as $term => $label) {
            $propertyLabelsByTerms[$term] = ['name' => $term, 'label' => $label];
        }

        return $availableFields = array_merge($fields, $propertyLabelsByTerms);
    }

    public function getAvailableFacetFields(): array
    {
        return $this->getAvailableFields();
    }

    public function getAvailableSortFields(): array
    {
        static $sortFields;

        if (isset($sortFields)) {
            return $sortFields;
        }

        $availableFields = $this->getAvailableFields();

        $directionLabels = [
            'asc' => $this->translator->translate('Asc'),
            'desc' => $this->translator->translate('Desc'),
        ];

        // There is no default score sort, except for full text search.
        // According to mysql, the default for relevance is "desc".
        $sortFields = [
            'relevance desc' => [
                'name' => 'relevance desc',
                'label' => $this->translator->translate('Relevance'), // @translate
            ],
            'relevance asc' => [
                'name' => 'relevance asc',
                'label' => $this->translator->translate('Relevance (inversed)'), // @translate
            ],
        ];

        foreach ($availableFields as $name => $availableField) {
            $fieldName = $availableField['name'];
            $fieldLabel = $availableField['label'];
            foreach ($directionLabels as $direction => $labelDirection) {
                $name = $fieldName . ' ' . $direction;
                $sortFields[$name] = [
                    'name' => $name,
                    'label' => $fieldLabel ? $fieldLabel . ' ' . $labelDirection : '',
                ];
            }
        }

        // Kept for compatibility: the properties are sorted by data type.
        foreach ($this->getNumericSortFields() as $fieldName => $fieldLabel) {
            foreach ($directionLabels as $direction => $labelDirection) {
                $name = $fieldName . ' ' . $direction;
                $sortFields[$name] = [
                    'name' => $name,
                    'label' => $fieldLabel . ' ' . $labelDirection,
                ];
            }
        }

        return $sortFields;
    }

    public function getAvailableFieldsForSelect(): array
    {
        static $fields;

        if (isset($fields)) {
            return $fields;
        }

        // Special fields of Omeka.
        $defaultFields = $this->getDefaultFields();

        // Only the properties with values or used in the config are listed, so
        // the forms remain light with many vocabularies.
        $propertyLabelsByTerms = array_intersect_key($this->easyMeta->propertyLabels(), array_flip($this->getUsedPropertyTerms()));
        foreach ($propertyLabelsByTerms as &$label) {
            $label = $this->translator->translate($label);
        }
        unset($label);
        asort($propertyLabelsByTerms);

        // Don't bypass default fields with the specific ones, so remove them.
        $aliases = $this->searchConfig
            ? $this->searchConfig->subSetting('index', 'aliases', [])
            : [];
        $aliases = array_diff_key($aliases, $defaultFields, $propertyLabelsByTerms);

        $fields = [];
        $fields['metadata'] = [
            'label' => 'Metadata', // @translate
            'options' => array_column($defaultFields, 'label', 'name'),
        ];
        $fields['aliases'] = [
            'label' => 'Aliases and aggregated fields', // @translate
            'options' => array_replace(
                array_column($aliases, 'name', 'name'),
                array_filter(array_column($aliases, 'label', 'name'))
            ),
        ];

        // Set Dublin Core terms and types first vocabularies.
        // There is no property in dctype.
        $properties = ['dcterms' => []];
        $vocabularies = $this->easyMeta->vocabularyLabels();
        foreach ($vocabularies as $prefix => $label) {
            $properties[$prefix] = [
                'label' => $label,
                'options' => [],
            ];
            foreach ($propertyLabelsByTerms as $term => $label) {
                if (strtok($term, ':') === $prefix) {
                    $properties[$prefix]['options'][$term] = $label;
                }
            }
        }

        $fields += $properties;

        $fields = array_filter($fields);

        return $fields;
    }

    /**
     * Get the terms of the properties with values or used in the search config.
     */
    protected function getUsedPropertyTerms(): array
    {
        static $usedTerms = [];

        $configId = $this->searchConfig ? $this->searchConfig->id() : 0;
        if (isset($usedTerms[$configId])) {
            return $usedTerms[$configId];
        }

        $propertyIds = $this->connection
            ->executeQuery('SELECT `property_id` FROM `value` GROUP BY `property_id`')
            ->fetchFirstColumn();
        $terms = array_values($this->easyMeta->propertyTerms($propertyIds));

        // Keep the properties set in the config, even without value.
        if ($this->searchConfig) {
            preg_match_all('~[\w-]+:[\w.-]+~u', json_encode($this->searchConfig->settings(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $matches);
            $terms = array_merge($terms, array_values($this->easyMeta->propertyTerms(array_unique($matches[0]))));
        }

        return $usedTerms[$configId] = array_values(array_unique($terms));
    }

    public function getAvailableFacetFieldsForSelect(): array
    {
        return $this->getAvailableFieldsForSelect();
    }

    public function getAvailableSortFieldsForSelect(): array
    {
        static $sortFields;

        if (isset($sortFields)) {
            return $sortFields;
        }

        $availableFields = $this->getAvailableFieldsForSelect();

        $directionLabels = [
            'asc' => $this->translator->translate('ascendant'), // @translate
            'desc' => $this->translator->translate('descendant'), // @translate
        ];

        // There is no default score sort, except for full text search.
        // According to mysql, the default for relevance is "desc".
        $sortFields = [
            'relevance desc' => $this->translator->translate('Relevance'), // @translate
            'relevance asc' => $this->translator->translate('Relevance (inversed)'), // @translate
        ];

        foreach ($availableFields as $name => $availableField) {
            if (!is_array($availableField)) {
                $sortFields[$name] = $availableField;
                continue;
            }
            // Manage grouped fields.
            $sortFields[$name] = $availableField;
            $options = [];
            foreach ($availableField['options'] ?? [] as $optionName => $optionLabel) {
                foreach ($directionLabels as $direction => $labelDirection) {
                    $sortName = $optionName . ' ' . $direction;
                    $options[$sortName] = strlen((string) $optionLabel) ? $optionLabel . ' ' . $labelDirection : $sortName;
                }
            }
            $sortFields[$name]['options'] = $options;
        }

        return $sortFields;
    }

    /**
     * Get the numeric sorts of the module NumericDataTypes for used properties.
     *
     * The keys are the sorts of the module, like "numeric:integer:12".
     */
    protected function getNumericSortFields(): array
    {
        static $numericFields;

        if (isset($numericFields)) {
            return $numericFields;
        }

        $numericFields = [];
        $propertyLabels = $this->easyMeta->propertyLabels();
        $propertyTerms = array_flip($this->easyMeta->propertyIds());
        foreach (['integer', 'timestamp', 'interval', 'duration'] as $type) {
            if (!$this->easyMeta->dataTypeName('numeric:' . $type)) {
                continue;
            }
            $propertyIds = $this->connection->executeQuery(
                "SELECT DISTINCT `property_id` FROM `numeric_data_types_$type`"
            )->fetchFirstColumn();
            foreach ($propertyIds as $propertyId) {
                $term = $propertyTerms[$propertyId] ?? null;
                if ($term) {
                    $numericFields["numeric:$type:$propertyId"] = sprintf(
                        '%1$s (%2$s)',
                        $this->translator->translate($propertyLabels[$term] ?? $term),
                        $this->translator->translate($type)
                    );
                }
            }
        }

        return $numericFields;
    }

    protected function getDefaultFields(): array
    {
        // Field names are directly managed by the form adapter and the querier.
        // It's always possible to use the standard names anyway.

        return [
            // The resource name: "items", "item_sets", etc.
            'resource_type' => [
                'name' => 'resource_type',
                'label' => 'Resource type', // @translate
                'from' => 'resource_type',
                'to' => 'resource_type',
            ],
              'id' => [
                'name' => 'id',
                'label' => 'Resource id', // @translate
                'from' => 'id',
                'to' => 'id',
            ],
            // Public field cannot be managed with internal adapter.
            /*
            'is_public' => [
                'name' => 'is_public',
                'label' => 'Public',
                'from' => 'is_public',
                'to' => 'is_public',
            ],
            */
            // TODO Manage query on owner (only one in core).
            'owner_id' => [
                'name' => 'owner_id',
                'label' => 'Owner',
                'from' => 'owner/o:id',
                'to' => 'owner_id',
            ],
            'site_id' => [
                'name' => 'site_id',
                'label' => 'Site',
                'from' => 'site/o:id',
                'to' => 'site_id',
            ],
            'resource_class_id' => [
                'name' => 'resource_class_id',
                'label' => 'Resource class',
                'from' => 'resource_class/o:id',
                'to' => 'resource_class_id',
            ],
            'resource_template_id' => [
                'name' => 'resource_template_id',
                'label' => 'Resource template',
                'from' => 'resource_template/o:id',
                'to' => 'resource_template_id',
            ],
            'item_set_id' => [
                'name' => 'item_set_id',
                'label' => 'Item set',
                'from' => 'item_set/o:id',
                'to' => 'item_set_id',
            ],
            // Module Access.
            'access' => [
                'name' => 'access',
                'label' => 'Access',
                'from' => 'access',
                'to' => 'access',
            ],
            // Module Item Sets Tree.
            'item_sets_tree' => [
                'name' => 'item_sets_tree',
                'label' => 'Item sets tree',
                'from' => 'item_sets_tree',
                'to' => 'item_sets_tree',
            ],
            // Module Thesaurus.
            'thesaurus' => [
                'name' => 'thesaurus',
                'label' => 'Thesaurus',
                'from' => 'item/o:id',
                'to' => 'thesaurus',
            ],
        ];
    }
}
