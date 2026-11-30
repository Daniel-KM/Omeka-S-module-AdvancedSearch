<?php declare(strict_types=1);

/*
 * Copyright Daniel Berthereau 2018-2026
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

namespace AdvancedSearch\Form;

use AdvancedSearch\Form\Element as AdvancedSearchElement;
use AdvancedSearch\Query;
use Common\Form\Element as CommonElement;
use Common\Stdlib\EasyMeta;
use Doctrine\ORM\EntityManager;
use Laminas\Form\Element;
use Laminas\Form\ElementInterface;
use Laminas\Form\Fieldset;
use Laminas\Form\Form;
use Laminas\Form\FormElementManager;
use Laminas\Log\Logger;
use Laminas\Mvc\I18n\Translator;
use Laminas\View\Helper\EscapeHtml;
use Omeka\Api\Manager as ApiManager;
use Omeka\Api\Representation\SiteRepresentation;
use Omeka\Form\Element as OmekaElement;
use Omeka\Permissions\Acl;
use Omeka\Settings\Settings;
use Omeka\Settings\SiteSettings;

class MainSearchForm extends Form
{
    /**
     * Maximum duration of the lists of values in cache, in seconds.
     *
     * TODO Reset the cache when a resource is saved (setting "advancedsearch_values_cache_reset"), so a new value is listed at once, or make the duration an option.
     */
    const VALUES_CACHE_TTL = 3600;

    /**
     * @var \Omeka\Permissions\Acl
     */
    protected $acl;

    /**
     * @var \Omeka\Api\Manager
     */
    protected $api;

    /**
     * @var \Common\Stdlib\EasyMeta
     */
    protected $easyMeta;

    /**
     * @var \Doctrine\ORM\EntityManager
     */
    protected $entityManager;

    /**
     * @var \Laminas\View\Helper\EscapeHtml
     */
    protected $escapeHtml;

    /**
     * @var \Laminas\Form\FormElementManager
     */
    protected $formElementManager;

    /**
     * @var \ItemSetsTree\ViewHelper\ItemSetsTree
     */
    protected $itemSetsTree;

    /**
     * @var \Laminas\Log\Logger
     */
    protected $logger;

    /**
     * @var \Omeka\Settings\Settings
     */
    protected $settings;

    /**
     * @var \Omeka\Settings\SiteSettings
     */
    protected $siteSettings;

    /**
     * @var \Laminas\Mvc\I18n\Translator
     */
    protected $translator;

    /**
     * @var string
     */
    protected $basePath;

    /**
     * @var \AdvancedSearch\Api\Representation\SearchConfigRepresentation
     */
    protected $searchConfig;

    /**
     * @var \Omeka\Api\Representation\SiteRepresentation
     */
    protected $site;

    /**
     * @var int
     */
    protected $siteId;

    /**
     * @var array
     */
    protected $elementAttributes = [];

    /**
     * @var array
     */
    protected $formSettings = [];

    /**
     * @var bool
     */
    protected $skipValues = false;

    /**
     * Variant may be "quick" or "simple", or "csrf" (internal use).
     *
     * @var string
     */
    protected $variant = null;

    /**
     * Normalize advanced filter "val" from query array form to scalar.
     *
     * The URL contract supports "filter[i][val][]=a&filter[i][val][]=b" for
     * multi-value queries (used by the "in", "eq", "list" operators in
     * SearchResources). The form element "filter[i][val]" is a Text input
     * (single scalar), so binding raw query data triggers an "Array to string
     * conversion" warning and renders value="Array" without this flattening.
     *
     * @todo Move this to a dedicated request-to-form normalizer (upstream of
     * setData) once a single entry point exists for query => form data
     * conversion. The query semantics (multi-value val[]) and the form display
     * semantics (single text) legitimately diverge; the bridge belongs to that
     * normalizer, not to setData itself.
     */
    public function setData($data)
    {
        if (is_array($data)) {
            $data = $this->removeScalarDataOfFieldsets($this, $data);
        }
        if (is_array($data) && !empty($data['filter']) && is_array($data['filter'])) {
            foreach ($data['filter'] as $k => $f) {
                if (isset($f['val']) && is_array($f['val'])) {
                    $data['filter'][$k]['val'] = implode(' ', array_filter(array_map('strval', $f['val']), 'strlen'));
                }
            }
        }
        return parent::setData($data);
    }

    /**
     * Set an attribute, and rebind the fields when the id of the form changes.
     *
     * When the option "attribute_form" is set, each field gets the attribute
     * "form" with the id of the form, so it should follow a new id set by the
     * theme, else the fields are submitted with another form.
     */
    public function setAttribute(string $key, $value)
    {
        parent::setAttribute($key, $value);
        $oldId = $this->elementAttributes['form'] ?? null;
        if ($key === 'id' && $oldId && $value && $value !== $oldId) {
            $this->elementAttributes['form'] = $value;
            $this->rebindFormAttribute($this, $oldId, (string) $value);
        }
        return $this;
    }

    /**
     * Remove the scalar data of fieldsets and collections, for example from an
     * url like "?filter=x", that cannot populate them.
     */
    protected function removeScalarDataOfFieldsets(\Laminas\Form\FieldsetInterface $fieldset, array $data): array
    {
        foreach ($fieldset as $element) {
            $name = $element->getName();
            if (!$element instanceof \Laminas\Form\FieldsetInterface || !array_key_exists($name, $data)) {
                continue;
            }
            if (!is_array($data[$name])) {
                unset($data[$name]);
                continue;
            }
            if (!$element instanceof \Laminas\Form\Element\Collection) {
                $data[$name] = $this->removeScalarDataOfFieldsets($element, $data[$name]);
                continue;
            }
            $target = $element->getTargetElement();
            if ($target instanceof \Laminas\Form\FieldsetInterface) {
                $data[$name] = array_map(
                    fn ($entry) => $this->removeScalarDataOfFieldsets($target, $entry),
                    array_filter($data[$name], 'is_array')
                );
            }
        }
        return $data;
    }

    /**
     * Replace the attribute "form" of the fields of a fieldset, recursively.
     */
    protected function rebindFormAttribute(\Laminas\Form\FieldsetInterface $fieldset, string $oldId, string $newId): void
    {
        foreach ($fieldset as $element) {
            if ($element->getAttribute('form') === $oldId) {
                $element->setAttribute('form', $newId);
            }
            if ($element instanceof \Laminas\Form\Element\Collection
                && ($target = $element->getTargetElement()) instanceof ElementInterface
                && $target->getAttribute('form') === $oldId
            ) {
                $target->setAttribute('form', $newId);
            }
            if ($element instanceof \Laminas\Form\FieldsetInterface) {
                $this->rebindFormAttribute($element, $oldId, $newId);
            }
        }
    }

    public function init(): void
    {
        $this->searchConfig = $this->getOption('search_config');
        $this->formSettings = $this->searchConfig ? $this->searchConfig->settings() : [];
        $this->skipValues = (bool) $this->getOption('skip_values');
        $this->variant = $this->getOption('variant');

        $hasVariant = in_array($this->variant, ['quick', 'simple', 'csrf']);
        $hasFormVariant = in_array($this->variant, ['quick', 'simple']);

        // The id is different from the Omeka search to avoid issues in js. The
        // css should be adapted.
        $formId = 'form-search' . ($hasFormVariant ? '-' . $this->variant : '');

        $this
            ->setAttributes([
                'id' => $formId,
                'class' => 'search-form form-search'
                    . ($hasFormVariant ? ' form-search-' . $this->variant : '')
                    . ' ' . $this->getAttribute('class'),
            ]);

        // Omeka adds a csrf automatically in \Omeka\Form\Initializer\Csrf.
        // Remove the csrf, because it is useless for a search form and the url
        // is not copiable (see the core search form that doesn't use it).
        foreach ($this->getElements() as $element) {
            $name = $element->getName();
            if (substr($name, -4) === 'csrf') {
                $this->remove($name);
                break;
            }
        }
        unset($name);

        // TODO Currently, the csrf is removed, so it is never checked.
        if ($this->variant === 'csrf') {
            return;
        }

        // The attribute "form" may be appended to all fields to simplify
        // themes.
        $this->elementAttributes = empty($this->formSettings['form']['attribute_form'])
            ? []
            : ['form' => $formId];

        // The main query is always the first element and submit the last one.

        // TODO Make q a standard filter, managed like all other ones, since all fields have them features.
        // TODO Allow to order and to skip "q" (include it as a standard filter).
        $filter = $this->formSettings['q'] ?? [];
        $filter['rft'] ??= $this->formSettings['form']['rft'] ?? null;
        $element = $this->searchSearch($filter + [
            'has_variant' => $hasVariant,
        ]);
        $this->add($element);

        foreach ($this->formSettings['form']['filters'] ?? [] as $filter) {
            if (empty($filter['field'])) {
                continue;
            }
            if (!isset($filter['type'])) {
                $filter['type'] = '';
            }

            $type = ucfirst(strtolower(basename($filter['type'])));

            // Each filter declares the forms it is displayed in: the
            // advanced search (default), the simple search or both.
            $displayIn = $filter['display_in'] ?? 'advanced';
            if ($hasVariant
                // The type may be missing.
                && !in_array($type, ['Hidden', 'Csrf'])
                // No need to check the field name here: "q", "rft" and "submit"
                // are managed separately.
                && ($this->variant === 'csrf' || !in_array($displayIn, ['simple', 'both']))
            ) {
                continue;
            }
            // The advanced form skips the filters of the simple search only.
            if (!$this->variant && $displayIn === 'simple') {
                continue;
            }

            $element = null;

            // TODO Remove deprecated types, the ones that use a fieldset: everything is an index multi-valued now.

            // Append options and attributes early to simplify process.
            // Options and attributes don't override the ones set here in form.
            // Use a fake empty string in case to avoid issue with formLabel().
            $filter['label'] = ($filter['label'] ?? '') === '' ? ' ' : (string) $filter['label'];
            $filter['options'] ??= [];
            $filter['attributes'] = array_key_exists('attributes', $filter)
                ? $filter['attributes'] + $this->elementAttributes
                : $this->elementAttributes;

            if (!empty($filter['options']['autosuggest'])) {
                $filter = $this->appendAutosuggestAttributes($filter);
            }

            /** @see \AdvancedSearch\Form\Admin\SearchConfigFilterFieldset */
            switch ($type) {
                default:
                    // Check for deprecated types.
                    $method = 'search' . strtr($filter['type'], ['Omeka\\' => '', 'Omeka/' => '', 'omeka\\' => '', 'omeka/' => '']);
                    $element = method_exists($this, $method)
                        ? $this->$method($filter)
                        : $this->searchElement($filter);
                    break;
                case '':
                    // Use an input text by default.
                    $element = $this->searchElement($filter);
                    break;
                case 'Advanced':
                    $element = $this->searchAdvanced($filter);
                    break;
                case 'Checkbox':
                    $element = $this->searchCheckbox($filter);
                    break;
                case 'Hasvalue':
                    $element = $this->searchHasValue($filter);
                    break;
                case 'Csrf':
                case 'Hidden':
                    $element = $this->searchHidden($filter);
                    break;
                case 'Multicheckbox':
                    $values = $this->listValues($filter);
                    $element = $this->searchMultiCheckbox($filter, $values);
                    break;
                case 'Multitext':
                    $element = $this->searchMultiText($filter);
                    break;
                case 'Number':
                    $values = $this->listValuesAttributesMinMax($filter);
                    $element = $this->searchNumber($filter, $values);
                    break;
                case 'Radio':
                    $values = $this->listValues($filter);
                    $element = $this->searchRadio($filter, $values);
                    break;
                case 'Rft':
                    $element = $this->searchRft($filter);
                    break;
                case 'Range':
                    $values = $this->listValuesAttributesMinMax($filter);
                    $element = $this->searchRange($filter, $values);
                    break;
                case 'Rangedouble':
                    $values = $this->listValuesAttributesMinMax($filter);
                    $element = $this->searchRangeDouble($filter, $values);
                    break;
                case 'Select':
                    // The select carries its options: multiple choices and
                    // layout of the values (flat or grouped).
                    $values = $this->listValues($filter);
                    $multiple = !empty($filter['options']['multiple']);
                    $layout = $filter['options']['value_layout'] ?? '';
                    if ($multiple) {
                        $element = $layout === 'flat'
                            ? $this->searchMultiSelectFlat($filter, $values)
                            : ($layout === 'group' ? $this->searchMultiSelectGroup($filter, $values) : $this->searchMultiSelect($filter, $values));
                    } else {
                        $element = $layout === 'flat'
                            ? $this->searchSelectFlat($filter, $values)
                            : ($layout === 'group' ? $this->searchSelectGroup($filter, $values) : $this->searchSelect($filter, $values));
                    }
                    break;
                case 'Text':
                    $element = $this->searchText($filter);
                    break;
                case 'Access':
                    $element = $this->searchAccess($filter);
                    break;
                case 'Itemsetstree':
                case 'Tree':
                    $values = $this->listValues($filter);
                    $element = $this->searchItemSetsTree($filter, $values);
                    break;
                case 'Thesaurus':
                    $values = $this->listValues($filter);
                    $element = $this->searchThesaurus($filter, $values);
                    break;
            }

            if ($element) {
                $this
                    ->add($element);
            }
        }

        if (!empty($this->formSettings['form']['button_reset']) && !in_array($this->variant, ['quick', 'simple', 'csrf'])) {
            $this
                ->add([
                    // Don't use "reset" as name, it is not usable via js:
                    // the method reset() won't be available.
                    'name' => 'form-reset',
                    'type' => Element\Button::class,
                    'options' => [
                        'label' => $this->formSettings['form']['label_reset'] ?? 'Reset', // @translate
                        'label_attributes' => [
                            'class' => 'search-reset',
                        ],
                    ],
                    'attributes' => [
                        'id' => 'search-reset',
                        'type' => 'reset',
                        'class' => 'search-reset button',
                    ] + $this->elementAttributes,
                ]);
        }

        if (!empty($this->formSettings['form']['button_submit'])) {
            $this
                ->add([
                    'name' => 'submit',
                    'type' => Element\Button::class,
                    'options' => [
                        'label' => $this->formSettings['form']['label_submit'] ?? 'Search', // @translate
                        'label_attributes' => [
                            'class' => 'search-submit',
                        ],
                    ],
                    'attributes' => [
                        'id' => 'search-submit',
                        'type' => 'submit',
                        'class' => 'search-submit button',
                    ] + $this->elementAttributes,
                ]);
        }
    }

    /**
     * Add a simple filter to limit search to record or not.
     */
    protected function searchRft(array $filter): ?ElementInterface
    {
        // The style of the button: checkbox or radios, record or full text
        // first.
        switch ($filter['rft'] ?? 'fulltext_checkbox') {
            case 'fulltext_checkbox':
                $element = new Element\Checkbox('rft');
                $element
                    ->setLabel('Search full text') // @translate
                    ->setOptions([
                        'unchecked_value' => 'record',
                        'checked_value' => 'all',
                    ])
                    ->setAttribute('id', 'rft')
                ;
                return $element;
            case 'record_checkbox':
                $element = new Element\Checkbox('rft');
                $element
                    ->setLabel('Record only') // @translate
                    ->setOptions([
                        'unchecked_value' => 'all',
                        'checked_value' => 'record',
                    ])
                    ->setAttribute('id', 'rft')
                ;
                return $element;
            case 'fulltext_radio':
                $element = new CommonElement\OptionalRadio('rft');
                $element
                    // The empty label allows to have a fieldset wrapping radio.
                    ->setLabel(' ')
                    ->setValueOptions([
                        'all' => 'Full text', // @translate
                        'record' => 'Record only', // @translate
                    ])
                    ->setAttribute('id', 'rft')
                    ->setValue('all')
                ;
                return $element;
            case 'record_radio':
                $element = new CommonElement\OptionalRadio('rft');
                $element
                    // The empty label allows to have a fieldset wrapping radio.
                    ->setLabel(' ')
                    ->setValueOptions([
                        'record' => 'Record only', // @translate
                        'all' => 'Full text', // @translate
                    ])
                    ->setAttribute('id', 'rft')
                    ->setValue('record')
                ;
                return $element;
            default:
                return null;
        }
    }


    /**
     * Add a default input element, represented as a text input.
     */
    protected function searchElement(array $filter): ?ElementInterface
    {
        $element = new Element($filter['field']);
        $element
            ->setLabel($filter['label'])
        ;
        return $this->appendOptionsAndAttributes($element, $filter);
    }

    protected function searchAdvanced(array $filter): ?ElementInterface
    {
        // The settings of the advanced filter are stored with the filter.
        $advanced = $this->searchConfig ? $this->searchConfig->advancedFilterSettings() : [];
        if (empty($advanced)) {
            return null;
        }

        $defaultNumber = isset($advanced['default_number']) ? (int) $advanced['default_number'] : 1;
        $maxNumber = isset($advanced['max_number']) ? (int) $advanced['max_number'] : 10;
        if (!$defaultNumber && !$maxNumber) {
            return null;
        }

        $filter += $advanced;
        $filter['search_config'] = $this->getOption('search_config');

        /** @var \AdvancedSearch\Form\SearchFilter\Advanced $advanced */
        $advanced = $this->formElementManager->get(SearchFilter\Advanced::class, $filter);
        if (!$advanced->count()) {
            return null;
        }

        $advanced
            ->setTranslator($this->translator);

        $element = new Element\Collection('filter');

        // To use the label is the simplest to pass the button Plus inside the
        // fieldset of the collection. To add a second element to the form adds
        // it outside of the fieldset.
        // It is placed inside the legend, so a fake legend is appended to keep
        // view clean without css. A flex box order is added to move the button
        // after the advanced filters.
        if ($maxNumber === 1) {
            $element->setLabel($filter['label']);
        } else {
            $label = sprintf(<<<'HTML'
                %1$s</legend>
                <button type="button" name="plus" class="search-filter-action search-filter-plus add-value button" aria-label="%2$s" value=""></button>
                <legend hidden="hidden">
                HTML,
                $this->escapeHtml->__invoke($this->translator->translate($filter['label'])),
                $this->translator->translate('Add a filter') // @translate
            );
            $element
                ->setLabel($label)
                ->setLabelOption('disable_html_escape', true);
        }

        $attributes = [
            'id' => 'search-filters',
            'class' => 'search-filters-advanced'
                . (!empty($filter['field_joiner_not']) ? ' has-joiner-not' : ''),
            'required' => false,
            'data-count-default' => $defaultNumber,
            'data-count-max' => $maxNumber,
        ];

        if (!empty($filter['field_value_autosuggest']) && $this->searchConfig) {
            $attributes['data-autosuggest-url'] = $this->suggestBaseUrl()
                . '/' . $this->searchConfig->slug()
                . '/suggest?mode=values';
        }

        $element
            ->setOptions([
                'count' => $defaultNumber,
                'should_create_template' => true,
                'allow_add' => true,
                'allow_remove' => true,
                'target_element' => $advanced,
            ] + $filter['options'])
            ->setAttributes($attributes + $filter['attributes'])
        ;

        return $element;
    }

    protected function searchCheckbox(array $filter): ?ElementInterface
    {
        $element = new Element\Checkbox($filter['field']);
        $element
            ->setLabel($filter['label'])
        ;
        if (array_key_exists('unchecked_value', $filter['options'])) {
            $element
                ->setOption('unchecked_value', $filter['options']['unchecked_value']);
        }
        if (array_key_exists('checked_value', $filter['options'])) {
            $element
                ->setOption('checked_value', $filter['options']['checked_value']);
        }
        return $this->appendOptionsAndAttributes($element, $filter);
    }

    /**
     * Build a fieldset that injects a "filter[key][field/type/val]"
     * triple into the query when its checkbox is checked.
     *
     * Supported options:
     * - query_type: one of the Omeka filter types. Defaults to "ex"
     *   ("has value"). Other useful values: "eq", "res", "in", "sw",
     *   "ew". Their negative forms (nex, neq, nres…) give "has no value".
     * - checked_value: the value submitted when checked. Required for
     *   types that need a value (eq, res, in…). Defaults to "1".
     * - The key used in "filter[key]" is the filter's slug in the
     *   search form config.
     */
    protected function searchHasValue(array $filter): ?ElementInterface
    {
        $key = $filter['name'] ?? preg_replace(
            '/[^a-z0-9_]/i', '_',
            (string) ($filter['field'] ?? '')
        );
        if ($key === '') {
            return null;
        }

        $queryType = $filter['options']['query_type'] ?? 'ex';
        $checkedValue = $filter['options']['checked_value'] ?? '1';

        $fieldset = new \Laminas\Form\Fieldset('filter');
        $sub = new \Laminas\Form\Fieldset($key);
        $sub
            ->add([
                'name' => 'field',
                'type' => Element\Hidden::class,
                'attributes' => ['value' => $filter['field']],
            ])
            ->add([
                'name' => 'type',
                'type' => Element\Hidden::class,
                'attributes' => ['value' => $queryType],
            ])
            ->add([
                'name' => 'val',
                'type' => Element\Checkbox::class,
                'options' => [
                    'label' => $filter['options']['value_label']
                        ?? $filter['label'],
                    'checked_value' => $checkedValue,
                    'unchecked_value' => '',
                    // Hide from HTTP submit when unchecked so the
                    // filter triple is not sent.
                    'use_hidden_element' => false,
                ],
            ])
        ;
        $fieldset->add($sub);
        return $this->appendOptionsAndAttributes($fieldset, $filter);
    }

    protected function searchHidden(array $filter): ?ElementInterface
    {
        $value = $filter['value'] ?? '';
        if (!is_scalar($value)) {
            $value = json_encode($value, 320);
        }
        $element = new Element\Hidden($filter['field']);
        $element
            ->setValue($value)
        ;
        return $this->appendOptionsAndAttributes($element, $filter);
    }

    protected function searchMultiCheckbox(array $filter, array $valueOptions): ?ElementInterface
    {
        $element = new CommonElement\OptionalMultiCheckbox($filter['field']);
        $element
            ->setLabel($filter['label'])
            ->setValueOptions($valueOptions)
        ;
        return $this->appendOptionsAndAttributes($element, $filter);
    }

    protected function searchMultiSelect(array $filter, array $valueOptions): ?ElementInterface
    {
        $filter['attributes']['multiple'] = true;
        return $this->searchSelect($filter, $valueOptions);
    }

    protected function searchMultiSelectFlat(array $filter, array $valueOptions): ?ElementInterface
    {
        // Flat array if needed.
        $first = reset($valueOptions);
        if (is_array($first)) {
            $result = [];
            foreach ($valueOptions as $valuesGroup) {
                $result += $valuesGroup['options'] ?? [];
            }
            $valueOptions = $result;
        }
        $filter['attributes']['multiple'] = true;
        return $this->searchSelectFlat($filter, $valueOptions);
    }

    protected function searchMultiSelectGroup(array $filter, array $valueOptions): ?ElementInterface
    {
        $filter['attributes']['multiple'] = true;
        return $this->searchSelectGroup($filter, $valueOptions);
    }

    /**
     * Simplify the creation of repeatable text input fields.
     */
    protected function searchMultiText(array $filter): ?ElementInterface
    {
        $element = new AdvancedSearchElement\MultiText($filter['field']);
        $element
            ->setLabel($filter['label'])
        ;
        return $this->appendOptionsAndAttributes($element, $filter);
    }

    protected function searchNumber(array $filter, array $valueOptions): ?ElementInterface
    {
        $filter['attributes']['min'] = $valueOptions['min'];
        $filter['attributes']['max'] = $valueOptions['max'];
        $element = new Element\Number($filter['field']);
        $element
            ->setLabel($filter['label'])
        ;
        return $this->appendOptionsAndAttributes($element, $filter);
    }

    protected function searchRadio(array $filter, array $valueOptions): ?ElementInterface
    {
        $element = new CommonElement\OptionalRadio($filter['field']);
        $element
            ->setLabel($filter['label'])
            ->setValueOptions($valueOptions)
        ;
        return $this->appendOptionsAndAttributes($element, $filter);
    }

    protected function searchRange(array $filter, array $valueOptions): ?ElementInterface
    {
        $filter['attributes']['min'] = $valueOptions['min'];
        $filter['attributes']['max'] = $valueOptions['max'];
        $element = new Element\Range($filter['field']);
        $element
            ->setLabel($filter['label'])
        ;
        return $this->appendOptionsAndAttributes($element, $filter);
    }

    protected function searchRangeDouble(array $filter, array $valueOptions): ?ElementInterface
    {
        $filter['attributes']['min'] = $valueOptions['min'];
        $filter['attributes']['max'] = $valueOptions['max'];
        $element = new AdvancedSearchElement\RangeDouble($filter['field']);
        $options = [
            'label_from' => 'From', // @translate
            'label_to' => 'To', // @translate
        ] + $filter['options'];
        // Forward scale options stored at the top of the filter config to the
        // element so the form helper can render the piecewise slider.
        if (isset($filter['scale_mode'])) {
            $options['scale_mode'] = $filter['scale_mode'];
        }
        if (isset($filter['scale_breakpoints'])) {
            $options['scale_breakpoints'] = $filter['scale_breakpoints'];
        }
        if (isset($filter['scale_show_ticks'])) {
            $options['scale_show_ticks'] = $filter['scale_show_ticks'];
        }
        $element
            ->setLabel($filter['label'])
            ->setOptions($options)
            ->setAttributes([
                'placeholder' => $filter['attributes']['placeholder'] ?? 'YYYY', // @translate
            ] + $filter['attributes'])
        ;
        return $element;
    }

    protected function searchSearch(array $filter): ?ElementInterface
    {
        $hasVariant = $filter['has_variant'];
        $filter['options'] ??= [];
        $filter['attributes'] = ($filter['attributes'] ?? []) + [
            'placeholder' => 'Search',
            // Unlike the placeholder, the aria label is not translated by the
            // form view helpers.
            'aria-label' => $this->translator->translate('Search'), // @translate
        ];

        $autoSuggestUrl = $filter['suggest_url'] ?? null;
        if (!$autoSuggestUrl) {
            $suggester = $filter['suggester'] ?? null;
            if ($suggester) {
                $autoSuggestUrl = $this->suggestBaseUrl()
                . '/' . ($this->searchConfig ? $this->searchConfig->slug() : 'search')
                . '/suggest';
            }
        }

        if ($autoSuggestUrl) {
            $filter['attributes']['class'] = ($filter['attributes']['class'] ?? '') . ' autosuggest';
            $filter['attributes']['data-autosuggest-url'] = $autoSuggestUrl;
            if (!empty($this->formSettings['q']['suggest_fill_input'])) {
                $filter['attributes']['data-autosuggest-fill-input'] = '1';
            }
            if (empty($suggester) && !empty($filter['suggest_url_param_name'])) {
                $filter['attributes']['data-autosuggest-param-name'] = $filter['suggest_url_param_name'];
            }
        }

        $element = new Element\Search('q');
        $element
            ->setLabel($hasVariant ? null : (($filter['label'] ?? '') === '' ? ' ' : $filter['label']))
        ;
        return $this->appendOptionsAndAttributes($element, $filter);
    }

    protected function searchSelect(array $filter, array $valueOptions): ?ElementInterface
    {
        $valueOptions = ['' => ''] + $valueOptions;

        $element = new CommonElement\OptionalSelect($filter['field']);
        $element
            ->setLabel($filter['label'])
            ->setOptions([
                'value_options' => $valueOptions,
                'empty_option' => '',
            ] + $filter['options'])
        ;
        // Use chosen-select by default, but without placeholder, except when
        // set manually.
        if (!isset($filter['attributes']['class'])) {
            $filter['attributes']['class'] = 'chosen-select';
            $filter['attributes']['data-placeholder'] ??= ' ';
        }
        $element
            ->setAttributes($filter['attributes']);

        return $element;
    }

    protected function searchSelectFlat(array $filter, array $valueOptions): ?ElementInterface
    {
        // Flat array if needed.
        $first = reset($valueOptions);
        if (is_array($first)) {
            $result = [];
            foreach ($valueOptions as $valuesGroup) {
                $result += $valuesGroup['options'] ?? [];
            }
            $valueOptions = $result;
        }
        return $this->searchSelect($filter, $valueOptions);
    }

    protected function searchSelectGroup(array $filter, array $valueOptions): ?ElementInterface
    {
        return $this->searchSelect($filter, $valueOptions);
    }

    protected function searchText(array $filter): ?ElementInterface
    {
        $element = new Element\Text($filter['field']);
        $element
            ->setLabel($filter['label'])
        ;
        return $this->appendOptionsAndAttributes($element, $filter);
    }

    /**
     * Manage hierachical item sets for module Item Sets Tree.
     *
     * @todo Find a way to replace specific element for item sets tree.
     */
    protected function searchItemSetsTree(array $filter): ?ElementInterface
    {
        $fieldset = new Fieldset('item_sets_tree');
        $fieldset
            ->setAttributes([
                'id' => 'search-item-sets-tree',
            ])
            ->add([
                'name' => 'id',
                'type' => $filter['type'] === 'MultiCheckbox'
                    ? CommonElement\OptionalMultiCheckbox::class
                    : CommonElement\OptionalSelect::class,
                'options' => [
                    'label' => $filter['label'],
                    'value_options' => $this->skipValues
                        ? []
                        : $this->listItemSetsTree($filter + ['grouped' => $filter['type'] !== 'MultiCheckbox']),
                    'empty_option' => '',
                ] + $filter['options'],
                'attributes' => [
                    'id' => 'search-item-sets-tree',
                    'multiple' => false,
                    'class' => $filter['type'] === 'MultiCheckbox' ? '' : 'chosen-select',
                    // End users understand "collections" more than "item sets".
                    'data-placeholder' => $filter['attributes']['data-placeholder'] ?? 'Select collections…', // @translate
                ] + $filter['attributes'],
            ])
        ;

        return $fieldset;
    }

    /**
     * Manage hierachical values for module Thesaurus.
     *
     * @todo Find a way to replace specific element for thesaurus.
     *
     * @see \AdvancedSearch\Form\MainSearchForm::searchThesaurus()
     * @see \AdvancedSearch\View\Helper\AbstractFacetTree::thesaurusQuick()
     */
    protected function searchThesaurus(array $filter): ?ElementInterface
    {
        // No fallback when the thesaurus select is not present, because the
        // collection id or the customvocab id are not known.
        if (!$this->formElementManager->has(\Thesaurus\Form\Element\ThesaurusSelect::class)) {
            // TODO Add a fallback for ThesaurusSelect.
            return null;
        }

        // TODO Add languages.

        $filterOptions = $filter['options'];
        $thesaurusId = (int) ($filterOptions['thesaurus'] ?? $filter['thesaurus'] ?? 0);
        if (!$thesaurusId) {
            return null;
        }

        $filterOptions['thesaurus'] = $thesaurusId;
        // Set ascendance to true by default, else the type Thesaurus is useless
        // anyway.
        // TODO The option "ascendance" is no more used in ThesaurusSelect.
        $filterOptions['ascendance'] = !in_array($filterOptions['ascendance'] ?? null, [0, false, '0', 'false'], true);

        // A thesaurus search should be like an advanced filter, because the
        // search is done on item id, not value text. The issue is only on
        // internal search, because the index may be managed in solr.
        // So the form adapter manage it directly via main key "thesaurus".

        $fieldset = new Fieldset('thesaurus');
        $fieldset
            ->setAttributes([
                'id' => 'search-thesaurus',
            ]);

        /** @var \Thesaurus\Form\Element\ThesaurusSelect::class $element */
        $element = $this->formElementManager->get(\Thesaurus\Form\Element\ThesaurusSelect::class);
        $element
            ->setName($filter['field'])
            ->setLabel($filter['label'])
            ->setOptions([
                'empty_option' => '',
            ] + $filterOptions)
            ->setAttributes([
                'id' => 'search-thesaurus',
                'multiple' => true,
                'class' => 'chosen-select',
                'data-placeholder' => $filter['attributes']['data-placeholder'] ?? ' ',
            ] + $filter['attributes'])
        ;

        $fieldset
            ->add($element);

        return $fieldset;
    }

    /**
     * Find owners.
     *
     * @deprecated The search type "Owner" is kept for compatibility with old url and should be replaced by an index and a standard html element.
     */
    protected function searchOwner(array $filter): ?ElementInterface
    {
        $fieldset = new Fieldset('owner');
        $fieldset
            ->setAttributes([
                'id' => 'search-owners',
            ])
            ->add([
                'name' => 'id',
                'type' => $filter['type'] === 'MultiCheckbox'
                    ? CommonElement\OptionalMultiCheckbox::class
                    : CommonElement\OptionalSelect::class,
                'options' => [
                    'label' => $filter['label'],
                    'value_options' => $this->skipValues ? [] : $this->listOwners($filter),
                    'empty_option' => '',
                ] + $filter['options'],
                'attributes' => [
                    'id' => 'search-owner-id',
                    'multiple' => true,
                    'class' => $filter['type'] === 'MultiCheckbox' ? '' : 'chosen-select',
                    'data-placeholder' => $filter['attributes']['data-placeholder'] ?? 'Select owners…', // @translate
                ] + $filter['attributes'],
            ])
        ;

        return $fieldset;
    }

    /**
     * Find sites.
     *
     * @deprecated The search type "Site" is kept for compatibility with old url and should be replaced by an index and a standard html element.
     */
    protected function searchSite(array $filter): ?ElementInterface
    {
        $fieldset = new Fieldset('site');
        $fieldset
            ->setAttributes([
                'id' => 'search-sites',
            ])
            ->add([
                'name' => 'id',
                'type' => $filter['type'] === 'MultiCheckbox'
                    ? CommonElement\OptionalMultiCheckbox::class
                    : CommonElement\OptionalSelect::class,
                'options' => [
                    'label' => $filter['label'],
                    'value_options' => $this->skipValues ? [] : $this->listSites($filter),
                    'empty_option' => '',
                ] + $filter['options'],
                'attributes' => [
                    'id' => 'search-site-id',
                    'multiple' => true,
                    'class' => $filter['type'] === 'MultiCheckbox' ? '' : 'chosen-select',
                    'data-placeholder' => $filter['attributes']['data-placeholder'] ?? 'Select sites…', // @translate
                ] + $filter['attributes'],
            ])
        ;

        return $fieldset;
    }

    /**
     * Find resource classes.
     *
     * @deprecated The search type "ResourceClass" is kept for compatibility with old url and should be replaced by an index and a standard html element.
     */
    protected function searchResourceClass(array $filter): ?ElementInterface
    {
        $fieldset = new Fieldset('class');
        $fieldset->setAttributes([
            'id' => 'search-classes',
        ]);

        $filter['grouped'] = $filter['type'] !== 'SelectFlat';
        $valueOptions = $this->listResourceClasses($filter);
        $element = $filter['grouped']
            ? $this->searchMultiSelectGroup($valueOptions)
            : $this->searchMultiSelectFlat($valueOptions);

        $fieldset
            ->add($element);

        return $fieldset;
    }

    /**
     * Find resource templates.
     *
     * @deprecated The search type "ResourceTemplate" is kept for compatibility with old url and should be replaced by an index and a standard html element.
     */
    protected function searchResourceTemplate(array $filter): ?ElementInterface
    {
        $fieldset = new Fieldset('template');
        $fieldset->setAttributes([
            'id' => 'search-templates',
        ]);

        $filter['grouped'] = $filter['type'] !== 'SelectFlat';
        $valueOptions = $this->listResourceTemplates($filter);
        $element = $filter['grouped']
            ? $this->searchMultiSelectGroup($valueOptions)
            : $this->searchMultiSelectFlat($valueOptions);

        $fieldset
            ->add($element);

        return $fieldset;
    }

    /**
     * Find item sets.
     *
     * @deprecated The search type "ItemSet" is kept for compatibility with old url and should be replaced by an index and a standard html element.
     */
    protected function searchItemSet(array $filter): ?ElementInterface
    {
        $fieldset = new Fieldset('item_set');
        $fieldset
            ->setAttributes([
                'id' => 'search-item-sets',
            ])
            ->add([
                'name' => 'id',
                'type' => $filter['type'] === 'MultiCheckbox'
                    ? CommonElement\OptionalMultiCheckbox::class
                    : CommonElement\OptionalSelect::class,
                'options' => [
                    'label' => $filter['label'],
                    'value_options' => $this->skipValues ? [] : $this->listItemSets($filter + ['by_owner' => $filter['type'] !== 'MultiCheckbox']),
                    'empty_option' => '',
                ] + $filter['options'],
                'attributes' => [
                    'id' => 'search-item-set-id',
                    'multiple' => true,
                    'class' => $filter['type'] === 'MultiCheckbox' ? '' : 'chosen-select',
                    // End users understand "collections" more than "item sets".
                    'data-placeholder' => $filter['attributes']['data-placeholder'] ?? 'Select collections…', // @translate
                ] + $filter['attributes'],
            ])
        ;

        return $fieldset;
    }

    /**
     * Manage access levels for module Access.
     *
     * @deprecated The search type "Access" is kept for compatibility with old url and should be replaced by an index and a standard html element.
     */
    protected function searchAccess(array $filter): ?ElementInterface
    {
        $valueOptions = $this->settings->get('access_property_levels', [
            'free' => 'free',
            'reserved' => 'reserved',
            // 'protected' => 'protected',
            'forbidden' => 'forbidden',
        ]);
        unset($valueOptions['protected']);

        // With only three levels, a radio is more direct than a select; the
        // option "select" allows to keep a select.
        $asSelect = !empty($filter['options']['select']);
        unset($filter['options']['select']);
        $fieldset = new Fieldset('access');
        $fieldset
            ->setAttributes([
                'id' => 'search-access',
            ])
            ->add([
                'name' => 'id',
                'type' => $asSelect
                    ? CommonElement\OptionalSelect::class
                    : CommonElement\OptionalRadio::class,
                'options' => [
                    'label' => $filter['label'],
                    'value_options' => $valueOptions,
                    'empty_option' => '',
                ] + $filter['options'],
                'attributes' => [
                    'id' => 'search-access',
                    // 'multiple' => false,
                    'class' => $asSelect ? 'chosen-select' : '',
                    'data-placeholder' => $filter['attributes']['data-placeholder'] ?? 'Select access…', // @translate
                ] + $filter['attributes'],
            ])
        ;

        return $fieldset;
    }

    /**
     * Get the base url of the suggest endpoints, with the site prefix.
     *
     * The prefix "/s/{slug}" is forced: CleanUrl removes it from siteUrl() for
     * the main site, but the suggest routes are only available with it.
     */
    protected function suggestBaseUrl(): string
    {
        return $this->basePath . ($this->site ? '/s/' . $this->site->slug() : '/admin');
    }

    /**
     * Append autosuggest attributes to a filter (class, url, autocomplete off).
     */
    protected function appendAutosuggestAttributes(array $filter): array
    {
        $filter['attributes']['class'] = isset($filter['attributes']['class']) ? $filter['attributes']['class'] . ' autosuggest' : 'autosuggest';
        $filter['attributes']['autocomplete'] = 'off';
        $filter['attributes']['data-autosuggest-url'] ??= $this->suggestBaseUrl()
            . '/' . ($this->searchConfig ? $this->searchConfig->slug() : 'search')
            . '/suggest?field=' . rawurlencode($filter['field']);
        $filter['attributes']['data-autosuggest-fill-input'] ??= '1';
        return $filter;
    }

    protected function appendOptionsAndAttributes(Element $element, array $filter): Element
    {
        if (count($filter['options'])) {
            $element->setOptions($filter['options']);
        }
        if (count($filter['attributes'])) {
            $element->setAttributes($filter['attributes']);
        }
        return $element;
    }

    /**
     * @param array $filter
     * @return array
     */
    protected function listValues(array $filter): array
    {
        $values = $this->listValuesRaw($filter);
        return $this->applyValueLabels($values, $filter);
    }

    /**
     * Override raw [value => label] options with the admin-defined value_labels
     * mapping when provided on the filter config. Supports flat and grouped
     * (multi-level) option arrays. Labels are translated; raw values are kept
     * for keys not present in the mapping.
     */
    protected function applyValueLabels(array $values, array $filter): array
    {
        $valueLabels = \AdvancedSearch\Stdlib\SearchResources::resolveValueLabels($filter, $this->api);
        if (!$valueLabels) {
            return $values;
        }
        $translator = $this->getTranslator();
        $remap = function (array $options) use (&$remap, $valueLabels, $translator): array {
            foreach ($options as $key => $value) {
                if (is_array($value) && isset($value['options']) && is_array($value['options'])) {
                    $options[$key]['options'] = $remap($value['options']);
                } elseif (array_key_exists((string) $key, $valueLabels) && $valueLabels[(string) $key] !== '') {
                    $label = $valueLabels[(string) $key];
                    $options[$key] = $translator ? $translator->translate($label) : $label;
                }
            }
            return $options;
        };
        return $remap($values);
    }

    protected function listValuesRaw(array $filter): array
    {
        if ($this->skipValues) {
            return [];
        }

        // The manual list of values, with optional labels.
        $values = $filter['values'] ?? null;
        if (is_array($values) && $values) {
            $result = [];
            foreach ($values as $value => $label) {
                $value = (string) $value;
                if ($value === '') {
                    continue;
                }
                $result[$value] = is_string($label) && $label !== '' ? $label : $value;
            }
            return $result;
        }
        // Legacy manual list, without labels.
        $valueOptions = $filter['options']['value_options'] ?? null;
        if (is_array($valueOptions)) {
            // Avoid issue with duplicates.
            $valueOptions = array_filter(array_keys(array_flip($valueOptions)), 'strlen');
            return array_combine($valueOptions, $valueOptions);
        }

        // For speed, don't get available fields with the variant "csrf"; the
        // variant "simple" may display some filters now.
        $availableFields = $this->variant === 'csrf' ? [] : $this->getAvailableFields();
        if (!$availableFields) {
            return [];
        }

        // Check specific fields against all available fields.
        // TODO Check the required options for variant "quick" to skip available fields early.
        $field = $filter['field'];
        $nativeField = $availableFields[$field]['from'] ?? null;

        return $this->cacheValues($filter, fn () => $this->listValuesFromSource($field, $nativeField, $filter));
    }

    /**
     * Cache a list of values, computed by the search engine or the database.
     *
     * The lists are the same for all pages and all queries, but they may be
     * long to compute, so they are kept in the shared memory (apcu) when it is
     * available. They are reset after a full indexing and when the search
     * config or the search engine is modified, else they expire after a while.
     */
    protected function cacheValues(array $filter, callable $compute): array
    {
        if (!function_exists('apcu_enabled') || !apcu_enabled()) {
            return $compute();
        }

        $engine = $this->searchConfig->searchEngine();
        $identity = $this->acl->getAuthenticationService()->getIdentity();
        $translator = $this->translator->getTranslator();
        $locale = method_exists($translator, 'getDelegatedTranslator')
            ? $translator->getDelegatedTranslator()->getLocale()
            : '';
        $key = 'advancedsearch_values_' . md5(json_encode([
            $this->searchConfig->id(),
            $this->searchConfig->modified() ? $this->searchConfig->modified()->getTimestamp() : null,
            $engine && $engine->modified() ? $engine->modified()->getTimestamp() : null,
            $this->settings->get('advancedsearch_values_cache_reset'),
            $this->siteId,
            $locale,
            $identity ? $identity->getRole() : null,
            $filter,
        ]));

        $values = apcu_fetch($key, $success);
        if ($success && is_array($values)) {
            return $values;
        }
        $values = $compute();
        apcu_store($key, $values, self::VALUES_CACHE_TTL);
        return $values;
    }

    protected function listValuesFromSource(string $field, ?string $nativeField, array $filter): array
    {
        switch ($nativeField) {
            case 'resource_name':
            case 'resource_type':
                return $this->listResourceTypes($filter);

            case 'id':
            case 'o:id':
                return $this->listResourceIdTitles($filter);

            case 'is_public':
            case 'o:is_public':
                return [
                    '0' => 'Is private', // @translate
                    '1' => 'Is public', // @translate
                ];

            case 'item_set/o:id':
            case 'item_set_id':
            case 'o:item_set':
                return $this->listItemSets($filter);

            case 'owner/o:id':
            case 'owner_id':
            case 'o:owner':
                return $this->listOwners();

            case 'resource_class/o:id':
            case 'resource_class/o:term':
            case 'resource_class_id':
            case 'o:resource_class':
                $filter['grouped'] = in_array($filter['type'] ?? '', ['SelectGroup', 'MultiSelectGroup']);
                return $this->listResourceClasses($filter);

            case 'resource_template/o:id':
            case 'resource_template_id':
            case 'o:resource_template':
                $filter['grouped'] = in_array($filter['type'] ?? '', ['SelectGroup', 'MultiSelectGroup']);
                return $this->listResourceTemplates($filter);

            case 'site/o:id':
            case 'site_id':
            case 'o:site':
                return $this->listSites($filter);

            case 'access':
                // For now, there is a special type for access.
                return $this->settings->get('access_property_levels', [
                    'free' => 'free',
                    'reserved' => 'reserved',
                    // 'protected' => 'protected',
                    'forbidden' => 'forbidden',
                ]);

            case 'item_sets_tree':
                // For now, there is a special type for item sets tree.
                $filter['grouped'] = false;
                return $this->listItemSetsTree($filter);
                break;

            case 'thesaurus':
                // For now, there is a special type for thesaurus.
                $fieldset = $this->searchThesaurus($filter);
                return $fieldset
                    ? $fieldset->get('thesaurus')->getValueOptions()
                    : [];

            default:
                return $this->listValuesForField($field, $filter);
        }
    }

    protected function listValuesAttributesMinMax(array $filter): array
    {
        $min = $filter['attributes']['min'] ?? null;
        $max = $filter['attributes']['max'] ?? null;
        if (is_numeric($min) && is_numeric($max)) {
            return [
                'min' => $min,
                'max' => $max,
            ];
        }
        $values = $this->listValues($filter);

        // Negative numbers are accepted in all cases (int parsing).
        // Option "first_digits" extracts year from dates. Enabled by default.
        $firstDigits = ($filter['options']['first_digits'] ?? true) === true
            || in_array($filter['options']['first_digits'] ?? null, [1, '1', 'true'], true);
        // Filter values that start with a digit or minus sign (dates, years, numbers).
        // This keeps "2023-05-15", "-500", "0", "123" but removes "texte", "".
        $values = $firstDigits
            ? array_filter($values, fn ($v) => is_numeric($v) || preg_match('/^-?\d/', (string) $v))
            : array_filter($values, 'is_numeric');
        $values = array_map('intval', $values);
        if (!count($values)) {
            return [
                'min' => is_numeric($min) ? $min : null,
                'max' => is_numeric($max) ? $max : null,
            ];
        }
        return [
            'min' => is_numeric($min) ? $min : min($values),
            'max' => is_numeric($max) ? $max : max($values),
        ];
    }

    /**
     * Get an associative list of all unique values of a field.
     *
     * The options set in the filter override the options set in field query
     * args, if any.
     */
    protected function listValuesForField(string $field, array $filter = []): array
    {
        $query = new Query();

        $aliases = $this->searchConfig->subSetting('index', 'aliases', []);
        $fieldQueryArgs = $this->searchConfig->subSetting('index', 'query_args', []);

        $locales = $this->getFilterLanguages($filter);
        if ($locales) {
            $fieldQueryArgs[$field]['lang'] = $locales;
        }

        // Default is public only, so set allow when needed.
        $isAllowed = $this->acl->userIsAllowed('Omeka\Controller\Admin\Index', 'browse')
            || $this->acl->userIsAllowed('Omeka\Controller\Site\Index', 'browse');
        if ($isAllowed) {
            $query->setIsPublic(false);
        }

        $query
            ->setAliases($aliases)
            ->setFieldsQueryArgs($fieldQueryArgs)
            ->setSiteId($this->siteId)
        ;

        if (!empty($filter['order'])) {
            $query
                ->setSort($filter['order']);
        }

        if (!empty($filter['limit'])) {
            $query
                ->setLimitPage(1, (int) $filter['limit']);
        }

        $querier = $this->searchConfig->searchEngine()->querier();
        return $querier
            ->setQuery($query)
            ->queryValues($field);
    }

    protected function listItemSets(array $filter = []): array
    {
        $args = [
            'sort_by' => 'dcterms:title',
            'sort_order' => 'asc',
        ];

        if (!empty($filter['limit'])) {
            $args['limit'] = (int) $filter['limit'];
        }

        /** @var \Omeka\Form\Element\ItemSetSelect $select */
        $select = $this->formElementManager->get(\Omeka\Form\Element\ItemSetSelect::class, []);
        if ($this->site) {
            $select->setOptions([
                'query' => ['site_id' => $this->siteId] + $args,
                'disable_group_by_owner' => true,
            ]);
            // By default, sort is case sensitive. So use a case insensitive sort.
            $valueOptions = $select->getValueOptions();
            natcasesort($valueOptions);
        } else {
            $select->setOptions([
                'query' => $args,
                'disable_group_by_owner' => empty($filter['by_owner']),
            ]);
            $valueOptions = $select->getValueOptions();
        }

        return $valueOptions;
    }

    protected function listOwners(array $filter = []): array
    {
        /** @var \Omeka\Form\Element\UserSelect $select */
        $select = $this->formElementManager->get(\Omeka\Form\Element\UserSelect::class, []);
        $values = $select->getValueOptions();
        if (!empty($filter['limit'])) {
            $values = array_slice($values, 0, $filter['limit'], true);
        }
        return $values;
    }

    protected function listResourceClasses(array $filter = []): array
    {
        // The select and module Search Solr use term by default,
        // but the internal adapter manages terms automatically.
        // TODO Clarify name for the list of values for resource class for internal.

        $args = [
            'used' => true,
        ];

        if ($this->site) {
            $args['site_id'] = $this->siteId;
        }

        if (!empty($filter['limit'])) {
            $args['limit'] = (int) $filter['limit'];
        }

        /** @var \Omeka\Form\Element\ResourceClassSelect $element */
        $element = $this->formElementManager->get(OmekaElement\ResourceClassSelect::class);
        $element
            ->setOptions([
                'label' => ' ',
                'term_as_value' => true,
                'empty_option' => '',
                // TODO Manage list of resource classes by site.
                'used_terms' => true,
                'query' => $args,
                'disable_group_by_vocabulary' => empty($filter['grouped']),
            ]);
        return $element->getValueOptions();
    }

    protected function listResourceIdTitles(array $filter = []): array
    {
        // Option "returnScalar" is not available for resources in Omeka S v4.1.
        $resourceTypesDefault = [
            'items',
            'item_sets',
            'media',
            'annotations',
            'digital_objects',
        ];
        if ($this->searchConfig) {
            $searchEngine = $this->searchConfig->searchEngine();
            $resourceTypes = $searchEngine->setting('resource_types');
        }

        $isOldOmeka = version_compare(\Omeka\Module::VERSION, '4.2', '<');

        $args = $this->site
            ? ['site_id' => $this->siteId]
            : [];

        // Sort by title is not available in Omeka S v4.1.
        if (!$isOldOmeka) {
            $args['sort_by'] = 'title';
            $args['sort_order'] = 'asc';
        }

        if (!empty($filter['limit'])) {
            $args['limit'] = (int) $filter['limit'];
        }

        $result = [];
        foreach ($resourceTypes ?: $resourceTypesDefault as $resourceType) {
            // Don't use array_merge because keys are numeric.
            $result = array_replace($result, $this->api->search($resourceType, $args, ['returnScalar' => 'title'])->getContent());
        }

        if ($isOldOmeka) {
            natcasesort($result);
        }

        return $result;
    }

    /**
     * This resource list is mainly used for internal purpose.
     */
    protected function listResourceTypes(array $filter = []): array
    {
        $types = [
            'resources' => 'Resources',
            'items' => 'Items',
            'item_sets' => 'Item sets',
            'media' => 'Media',
            // Value annotations are not resources.
            // 'value_annotations' => 'Value annotations',
            'annotations' => 'Annotations',
            'digital_objects' => 'Digital objects',
        ];
        if (!$this->searchConfig) {
            return ['resources'];
        }
        $searchEngine = $this->searchConfig->searchEngine();
        $searchEngineTypes = $searchEngine->setting('resource_types');
        return $searchEngineTypes
            ? array_intersect_key($types, array_flip($searchEngineTypes))
            : ['resources'];
    }

    protected function listResourceTemplates(array $filter = []): array
    {
        $args = ['used' => true];
        if ($this->site) {
            $args['site_id'] = $this->siteId;
        }

        if (!empty($filter['limit'])) {
            $args['limit'] = (int) $filter['limit'];
        }

        /** @var \Omeka\Form\Element\ResourceTemplateSelect $element */
        $element = $this->formElementManager->get(OmekaElement\ResourceTemplateSelect::class);
        $element
            ->setOptions([
                'label' => ' ',
                'empty_option' => '',
                'disable_group_by_owner' => empty($filter['grouped']),
                'used' => true,
                'query' => $args,
            ]);
        $values = $element->getValueOptions();
        if (!$this->siteSettings
            || !$this->siteSettings->get('advancedsearch_restrict_templates', false)
        ) {
            return $values;
        }
        $appliedValues = $this->siteSettings->get('advancedsearch_apply_templates', []);
        if (!$appliedValues) {
            return $values;
        }
        if (empty($filter['grouped'])) {
            return array_intersect_key($values, array_flip($appliedValues));
        }
        $result = [];
        foreach ($values as $group => $valuesGroup) {
            $list = array_intersect_key($valuesGroup['options'] ?? [], $values);
            if ($list) {
                $result[$group] = $valuesGroup;
                $result[$group]['options'] = $list;
            }
        }
        return $result;
    }

    protected function listSites(array $filter = []): array
    {
        /** @var \Omeka\Form\Element\SiteSelect $select */
        $select = $this->formElementManager->get(\Omeka\Form\Element\SiteSelect::class, []);
        $values = $select->setOption('disable_group_by_owner', true)->getValueOptions();
        natcasesort($values);
        if (!empty($filter['limit'])) {
            $values = array_slice($values, 0, $filter['limit'], true);
        }
        return $values;
    }

    /**
     * @todo Use form element itemSetsTreeSelect when exists (only a view helper for now).
     * @see \ItemSetsTree\ViewHelper\ItemSetsTreeSelect
     */
    protected function listItemSetsTree(array $filter = []): array
    {
        // Fallback when the module ItemSetsTree is not present.
        if (!$this->itemSetsTree) {
            return $this->listItemSets($filter);
        }

        if ($this->formElementManager->has(\ItemSetsTree\Form\Element\ItemSetsTreeSelect::class)) {
            /** @var \ItemSetsTree\Form\Element\ItemSetsTreeSelect $element */
            $element = $this->formElementManager->get(\ItemSetsTree\Form\Element\ItemSetsTreeSelect::class);
            return $element->getValueOptions();
        }

        $options = [];
        if ($this->site) {
            $options['site_id'] = $this->siteId;
        }

        $itemSetsTree = $this->itemSetsTree->getItemSetsTree(null, $options);

        $itemSetsTreeValueOptions = null;
        $itemSetsTreeValueOptions = function ($itemSetsTree, $depth = 0) use (&$itemSetsTreeValueOptions): array {
            $valueOptions = [];
            foreach ($itemSetsTree as $itemSetsTreeNode) {
                $itemSet = $itemSetsTreeNode['itemSet'];
                $valueOptions[$itemSet->id()] = [
                    'value' => $itemSet->id(),
                    'label' => str_repeat('‒', $depth) . ' ' . $itemSet->displayTitle(),
                ];
                $valueOptions = array_merge($valueOptions, $itemSetsTreeValueOptions($itemSetsTreeNode['children'], $depth + 1));
            }
            return $valueOptions;
        };

        $valueOptions = $itemSetsTreeValueOptions($itemSetsTree);

        return array_column($valueOptions, 'label', 'value');
    }

    protected function getFilterLanguages(array $filter): array
    {
        $languages = array_values($filter['languages'] ?? []);
        if ($this->site
            && !empty($filter['language_site'])
            && ($filter['language_site'] === 'site'
                || ($filter['language_site'] === 'site_setting' && $this->siteSettings->get('filter_locale_values', false, $this->siteId))
            )
        ) {
            $locale = $this->siteSettings->get('locale', null, $this->siteId);
            if ($locale) {
                $locales = [
                    $locale,
                    substr($locale, 0, 2),
                    // TODO It should be a null, but $resource->value() requires a string.
                    '',
                ];
                $languages = array_unique(array_merge($locales, $languages));
            }
        }
        return $languages;
    }

    protected function getAvailableFields(): array
    {
        $adapter = $this->searchConfig ? $this->searchConfig->engineAdapter() : null;
        return $adapter ? $adapter->getAvailableFields() : [];
    }

    public function setBasePath(string $basePath): self
    {
        $this->basePath = $basePath;
        return $this;
    }

    public function setSite(?SiteRepresentation $site): self
    {
        $this->site = $site;
        $this->siteId = $site ? $site->id() : null;
        return $this;
    }

    public function setAcl(Acl $acl): self
    {
        $this->acl = $acl;
        return $this;
    }

    public function setApi(ApiManager $api): self
    {
        $this->api = $api;
        return $this;
    }

    public function setEasyMeta(EasyMeta $easyMeta): self
    {
        $this->easyMeta = $easyMeta;
        return $this;
    }

    public function setEntityManager(EntityManager $entityManager): self
    {
        $this->entityManager = $entityManager;
        return $this;
    }

    public function setEscapeHtml(EscapeHtml $escapeHtml): self
    {
        $this->escapeHtml = $escapeHtml;
        return $this;
    }

    public function setFormElementManager(FormElementManager $formElementManager): self
    {
        $this->formElementManager = $formElementManager;
        return $this;
    }

    /**
     * @param \ItemSetsTree\ViewHelper\ItemSetsTree $itemSetsTree
     */
    public function setItemSetsTree($itemSetsTree): self
    {
        $this->itemSetsTree = $itemSetsTree;
        return $this;
    }

    public function setLogger(Logger $logger): self
    {
        $this->logger = $logger;
        return $this;
    }

    public function setSettings(Settings $settings): self
    {
        $this->settings = $settings;
        return $this;
    }

    public function setSiteSettings(?SiteSettings $siteSettings = null): self
    {
        $this->siteSettings = $siteSettings;
        return $this;
    }

    public function setTranslator(Translator $translator): self
    {
        $this->translator = $translator;
        return $this;
    }
}
