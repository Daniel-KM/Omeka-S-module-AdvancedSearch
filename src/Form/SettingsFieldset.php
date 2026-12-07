<?php declare(strict_types=1);

namespace AdvancedSearch\Form;

use Common\Form\Element as CommonElement;
use Laminas\Form\Element;
use Laminas\Form\Fieldset;

class SettingsFieldset extends Fieldset
{
    use TraitCommonSettings;

    /**
     * @var array
     */
    protected $searchConfigs = [];

    /**
     * @var array
     */
    protected $searchConfigsApi = [];

    protected $label = 'Advanced Search (admin board)'; // @translate

    /**
     * Not the core group "search": its fieldset id duplicates the quick search
     * of the admin header, whose styles break the fields.
     */
    protected $elementGroups = [
        'standard_search' => 'Standard search (module Advanced Search)', // @translate
        'advanced_search' => 'Search pages and engines (module Advanced Search)', // @translate
    ];

    public function init(): void
    {
        $this
            ->setAttribute('id', 'advanced-search')
            ->setOption('element_groups', $this->elementGroups)
            ->setOption('element_groups_order', ['general', 'display', 'editing', 'search', 'standard_search', 'advanced_search'])

            ->initSearchFields()

            ->add([
                'name' => 'advancedsearch_cron_index',
                'type' => Element\Checkbox::class,
                'options' => [
                    'element_group' => 'advanced_search',
                    'label' => 'Enable automatic reindexation (daily cron)', // @translate
                ],
                'attributes' => [
                    'id' => 'advancedsearch_cron_index',
                ],
            ])
            ->add([
                'name' => 'advancedsearch_engine_fallback',
                'type' => Element\Checkbox::class,
                'options' => [
                    'element_group' => 'advanced_search',
                    'label' => 'Automatic fallback to the internal engine when Solr fails', // @translate
                    'info' => 'When an external engine like Solr is unavailable, the searches use the internal sql engine, without the filters and facets specific to the external engine. An error is displayed on the pages of the search manager. Not recommended for big bases or when full texts are stored in the database.', // @translate
                ],
                'attributes' => [
                    'id' => 'advancedsearch_engine_fallback',
                ],
            ])
            ->add([
                'name' => 'advancedsearch_fulltextsearch_alto',
                'type' => Element\Checkbox::class,
                'options' => [
                    'element_group' => 'standard_search',
                    'label' => 'Index the text of the alto media in the full-text search', // @translate
                    'info' => 'Medias with the media type "application/alto+xml", uploaded or created by the module Iiif Search with the destination "media". The alto files that are not medias (destination "file" of Iiif Search) are not indexed. Applied when the resources are saved: reindex the full-text search for the existing ones. Without effect on Solr, that has its own option.', // @translate
                ],
                'attributes' => [
                    'id' => 'advancedsearch_fulltextsearch_alto',
                ],
            ])
            ->add([
                'name' => 'advancedsearch_main_config',
                'type' => CommonElement\OptionalSelect::class,
                'options' => [
                    'element_group' => 'advanced_search',
                    'label' => 'Default search page', // @translate
                    'info' => 'The default search page of a site is set in the site settings; this one is used when a site has none, so it should be a page available in the sites.', // @translate
                    'value_options' => $this->searchConfigs,
                    'empty_option' => 'Select the default search page…', // @translate
                ],
                'attributes' => [
                    'id' => 'advancedsearch_main_config',
                ],
            ])
            ->add([
                'name' => 'advancedsearch_admin_config',
                'type' => CommonElement\OptionalSelect::class,
                'options' => [
                    'element_group' => 'advanced_search',
                    'label' => 'Default search page in admin side bar', // @translate
                    'info' => 'A page available only in admin can be used here: unlike the default search page above, this one is never rendered by a site.', // @translate
                    'value_options' => $this->searchConfigs,
                    'empty_option' => 'Use the default search page…', // @translate
                ],
                'attributes' => [
                    'id' => 'advancedsearch_admin_config',
                ],
            ])
            ->add([
                'name' => 'advancedsearch_main_config_replace_quick',
                'type' => Element\Checkbox::class,
                'options' => [
                    'element_group' => 'advanced_search',
                    'label' => 'Replace the quick search of the admin side bar by this search page', // @translate
                    'info' => 'By default, the search page is added below the quick search of Omeka, so the side bar has two search fields. When replaced, only the search page remains.', // @translate
                ],
                'attributes' => [
                    'id' => 'advancedsearch_main_config_replace_quick',
                ],
            ])
            ->add([
                'name' => 'advancedsearch_main_config_advanced_link',
                'type' => CommonElement\OptionalRadio::class,
                'options' => [
                    'element_group' => 'advanced_search',
                    'label' => 'Link to the advanced search below the search form', // @translate
                    'info' => 'The dialog loads the form only at the first click, so it does not slow down the pages. A theme that displays its own panel in the header can keep "no" and fetch the url of the form itself.', // @translate
                    'value_options' => [
                        'dialog' => 'Yes, in a dialog', // @translate
                        'page' => 'Yes, to the search page', // @translate
                        '' => 'No', // @translate
                    ],
                ],
                'attributes' => [
                    'id' => 'advancedsearch_main_config_advanced_link',
                    'value' => 'dialog',
                ],
            ])
            ->add([
                'name' => 'advancedsearch_api_config',
                'type' => CommonElement\OptionalSelect::class,
                'options' => [
                    'element_group' => 'advanced_search',
                    'label' => 'Quick api search via external search engine', // @translate
                    'info' => 'The method apiSearch() allows to do a quick search in some cases. It requires a mapping done with the Omeka api and the selected index.', // @translate
                    'value_options' => $this->searchConfigsApi,
                    'empty_option' => 'Select the config for quick api search…', // @translate
                ],
                'attributes' => [
                    'id' => 'advancedsearch_api_config',
                ],
            ])
            ->add([
                'name' => 'advancedsearch_sort_alphabets',
                'type' => CommonElement\ArrayTextarea::class,
                'options' => [
                    'element_group' => 'standard_search',
                    'label' => 'Alphabets to sort properties', // @translate
                    'info' => 'One property by line, with its letters in the order of the alphabet, separated by a space, or with a custom vocab, for example "cidoc:P149_is_identified_by = customvocab:3". Upper and lower cases are sorted together. The other characters are sorted before the letters.', // @translate
                    'as_key_value' => true,
                ],
                'attributes' => [
                    'id' => 'advancedsearch_sort_alphabets',
                    'rows' => 3,
                    'placeholder' => 'cidoc:P149_is_identified_by = ȝ j y ʿ w b p f m n r h ḥ ḫ ẖ s š q k g t ṯ d ḏ',
                ],
            ])
            ->add([
                'name' => 'advancedsearch_sort_ignore',
                'type' => Element\Text::class,
                'options' => [
                    'element_group' => 'standard_search',
                    'label' => 'Characters ignored to sort with an alphabet', // @translate
                    'info' => 'Characters separated by a space, for example the brackets of restitutions.', // @translate
                ],
                'attributes' => [
                    'id' => 'advancedsearch_sort_ignore',
                    'placeholder' => '( ) [ ] ⸢ ⸣ ?',
                ],
            ])
        ;
    }

    public function setSearchConfigs(array $searchConfigs): self
    {
        $this->searchConfigs = $searchConfigs;
        return $this;
    }

    public function setSearchConfigsApi(array $searchConfigsApi): self
    {
        $this->searchConfigsApi = $searchConfigsApi;
        return $this;
    }
}
