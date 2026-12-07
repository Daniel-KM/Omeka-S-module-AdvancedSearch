'use strict';

$(function() {

    /**
     * Copy search config with confirmation dialog.
     */
    $('.copy-search-config').on('click', function(event) {
        event.preventDefault();
        const url = this.href;
        const message = this.dataset.confirmMessage;
        CommonDialog
            .dialogConfirm({
                heading: Omeka.jsTranslate('Search'),
                message: message,
            })
            .then(function(result) {
                if (result) {
                    window.location.href = url;
                }
            });
    });

    const hasChosenSelect = typeof $.fn.chosen === 'function';

    /**
     * Highlight the options of a variant that differ from its parent.
     *
     * A path like "facet/facets/categorie/label" is the field named
     * "facet[facets][categorie][label]", else its nearest parent field. The
     * items of the facets, filters and sorts get a badge in their list.
     */
    const variant = window.AdvancedSearch && window.AdvancedSearch.variant;
    const form = document.getElementById('search-config-configure-form');
    if (variant && form) {
        const fieldName = (parts) => parts[0] + parts.slice(1).map((part) => '[' + part + ']').join('');
        const findControls = (name) => [...form.querySelectorAll('[name]')].filter((el) => el.name === name || el.name === name + '[]');
        const parentValue = (parts) => parts.reduce((value, part) => (value && typeof value === 'object') ? value[part] : undefined, variant.parentSettings);
        const isList = (parts) => variant.selectionLists.includes(parts.slice(0, 2).join('/'));
        const setValue = (controls, value) => {
            controls.forEach((control) => {
                if (control.type === 'checkbox') {
                    control.checked = Array.isArray(value) ? value.includes(control.value) : !!value && value !== '0';
                } else if (control.type === 'radio') {
                    control.checked = String(control.value) === String(value ?? '');
                } else if (control.multiple) {
                    [...control.options].forEach((option) => { option.selected = Array.isArray(value) && value.map(String).includes(option.value); });
                } else if (control.type !== 'hidden') {
                    control.value = value ?? '';
                }
                control.dispatchEvent(new Event('change', {bubbles: true}));
                if (hasChosenSelect) $(control).trigger('chosen:updated');
            });
        };
        const markItem = (parts) => {
            const fieldset = form.querySelector('fieldset[name="' + CSS.escape(fieldName(parts.slice(0, 3))) + '"]');
            if (!fieldset) return;
            const added = parentValue(parts.slice(0, 3)) === undefined;
            if (fieldset.dataset.variantState !== 'added') {
                fieldset.dataset.variantState = added ? 'added' : 'changed';
            }
        };
        const markField = (parts) => {
            for (let length = parts.length; length > 0; length--) {
                const controls = findControls(fieldName(parts.slice(0, length)));
                if (!controls.length) continue;
                const field = controls[0].closest('.field') || controls[0].parentElement;
                if (field.classList.contains('variant-differs')) return;
                field.classList.add('variant-differs');
                field.title = variant.differsLabel;
                // The value can be reset only when it is the option itself.
                const value = parentValue(parts);
                if (length === parts.length && value !== undefined
                    && (value === null || typeof value !== 'object' || Array.isArray(value))
                ) {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'button variant-reset';
                    button.textContent = variant.resetLabel;
                    button.addEventListener('click', function() {
                        setValue(findControls(fieldName(parts)), value);
                        field.classList.remove('variant-differs');
                        button.remove();
                    });
                    (field.querySelector('.field-meta') || field).appendChild(button);
                }
                return;
            }
        };
        variant.differences.forEach(function(path) {
            const parts = path.split('/');
            if (isList(parts)) {
                // The order and the removed items are listed in the notice;
                // an added item is marked in the list only.
                if (parts.length < 3) return;
                markItem(parts);
                if (parts.length > 3) markField(parts);
                return;
            }
            markField(parts);
        });
        // The lists of items are built by advanced-search-collection.js, that
        // displays the badge too when they are rebuilt.
        form.querySelectorAll('.collection-list > li').forEach(function(li) {
            const state = li.fieldsetRef && li.fieldsetRef.dataset.variantState;
            const summary = li.querySelector('.collection-item-summary');
            if (state && summary && !summary.querySelector('.variant-badge')) {
                summary.insertAdjacentHTML('beforeend', ' <span class="variant-badge variant-badge-' + state + '">' + variant.badges[state] + '</span>');
            }
        });
        // Adding an item of the parent reloads the page, so confirm when the
        // form has unsaved changes.
        let isDirty = false;
        form.addEventListener('input', () => { isDirty = true; });
        form.addEventListener('change', (event) => { if (event.isTrusted) isDirty = true; });
        form.addEventListener('click', (event) => {
            if (event.target.closest('.variant-reset, .collection-item-up, .collection-item-down, .collection-item-remove, .collection-add')) isDirty = true;
        });
        document.querySelectorAll('.variant-add-item').forEach(function(addForm) {
            addForm.addEventListener('submit', function(event) {
                if (!isDirty || addForm.dataset.confirmed) return;
                event.preventDefault();
                CommonDialog
                    .dialogConfirm({heading: Omeka.jsTranslate('Search'), message: variant.unsavedMessage})
                    .then(function(result) {
                        if (result) {
                            addForm.dataset.confirmed = '1';
                            addForm.requestSubmit();
                        }
                    });
            });
        });
        document.querySelectorAll('.section-nav a[href^="#"]').forEach(function(link) {
            const section = document.getElementById(link.getAttribute('href').slice(1));
            if (section && section.querySelector('.variant-differs, [data-variant-state]')) {
                link.classList.add('variant-differs-tab');
                link.title = variant.differsLabel;
            }
        });
    }

    /**
     * Fill the selects of the fields on demand from the shared lists.
     *
     * The capture runs before chosen opens its list on click or focus.
     */
    const fieldOptionLists = JSON.parse(document.getElementById('advanced-search-field-options')?.textContent || '{}');
    const fillFieldSelect = function(select) {
        if (!select || !select.dataset.fieldOptions || select.dataset.fieldOptionsFilled) {
            return;
        }
        select.dataset.fieldOptionsFilled = '1';
        const value = select.value;
        // The current option is replaced by the one of its group.
        select.querySelectorAll('option').forEach(function(option) {
            if (option.value !== '' && option.value === value) option.remove();
        });
        Object.values(fieldOptionLists[select.dataset.fieldOptions] || {}).forEach(function(group) {
            const optgroup = document.createElement('optgroup');
            optgroup.label = group.label || '';
            Object.entries(group.options || {}).forEach(function([optionValue, label]) {
                optgroup.appendChild(new Option(label, optionValue, false, optionValue === value));
            });
            select.appendChild(optgroup);
        });
        if (hasChosenSelect) {
            $(select).trigger('chosen:updated');
        }
    };
    ['mousedown', 'focusin', 'touchstart'].forEach(function(eventName) {
        document.addEventListener(eventName, function(event) {
            const target = event.target instanceof Element ? event.target : null;
            const container = target ? target.closest('.chosen-container') : null;
            fillFieldSelect(container ? container.previousElementSibling : (target && target.matches('select[data-field-options]') ? target : null));
        }, true);
    });

    /**
     * Search configure form.
     *
     * @see module AdvancedSearch asset/js/advanced-search-manager.js
     * @see module SingleSignOn asset/js/single-sign-on-admin.js
     */

    const $formConfig = $('#search-config-configure-form');

    var SearchConfig = (function() {

        var self = {};

        /**
        * Chosen default options.
        * @see https://harvesthq.github.io/chosen/
        */
        self.chosenOptions = {
            allow_single_deselect: true,
            disable_search_threshold: 10,
            width: '100%',
            include_group_label_in_selected: true,
        };

        self.init = function() {
            self.fieldsetUpdateButtons();
            self.fieldsetUpdateLabels();

            // Move the button plus inside the previous fieldset.
            $formConfig.find('.config-fieldset-plus').each(function(no, button) {
                $(button).appendTo($(button).prev('fieldset'));
            });

            // The removal and the reordering of the items are managed by the
            // list of the collection (advanced-search-collection.js).
            $formConfig.on('click', '.config-fieldset-plus', self.fieldsetAppend);

            return self;
        };

        self.fieldsetAppend = function(ev) {
            const $fieldset = $(ev.currentTarget).closest('fieldset');
            const template = $fieldset.find('> span[data-template]').attr('data-template');
            if (template) {
                // The items may be moved in a sub-element by the list of the
                // collection, so search them by their class.
                var maxIndex = -1;
                $fieldset.find('fieldset.form-fieldset-element[name]').each(function(no, item) {
                    const fieldsetName = $(item).attr('name');
                    const fieldsetIndex = parseInt(fieldsetName.replace(/^.*\[(\d+)\]$/, '$1'), 10);
                    if (!isNaN(fieldsetIndex)) maxIndex = Math.max(maxIndex, fieldsetIndex);
                });
                $fieldset.append(template.split('__index__').join(++maxIndex));
                // Move the button plus and the hidden span at last to simplify
                // up/down with new fieldset, without interspersed elements.
                $(ev.currentTarget).appendTo($fieldset)
                $fieldset.find('span[data-template]').appendTo($fieldset)
                self.fieldsetUpdateButtons();
                self.fieldsetUpdateLabels();
                if (hasChosenSelect) {
                    $fieldset.find('.chosen-select').chosen(self.chosenOptions);
                }
            }
            return self;
        };

        self.fieldsetUpdateButtons = function() {
            // Remove the field wrapping new buttons.
            $('.config-fieldset-action').each(function(no, button) {
                const field = button.closest('.field');
                if (field) {
                    $(button).insertBefore(field);
                    field.remove();
                }
            });
            return self;
        };

        self.fieldsetUpdateLabels = function() {
            $('.form-fieldset-collection[data-label-index] > fieldset').each(function(no, fieldset) {
                fieldset = $(fieldset);
                const mainFieldset = fieldset.parent();
                const labelIndex = mainFieldset.data('label-index');
                var legend = fieldset.find('> legend');
                if (!legend.length) {
                    fieldset.prepend('<legend></legend>')
                    legend = fieldset.find('> legend');
                }
                legend.text(labelIndex.replace('{index}', self.fieldsetIndex(fieldset)));
            });
            return self;
        };

        self.fieldsetCount = function(fieldset) {
            fieldset = $(fieldset);
            const mainFieldset = fieldset.parent();
            return mainFieldset.find('> fieldset').length;
        }

        self.fieldsetIndex = function(fieldset) {
            fieldset = $(fieldset);
            const mainFieldset = fieldset.parent();
            return mainFieldset.find('> fieldset').index(fieldset) + 1;
        }

        return self;

    })();

    SearchConfig.init();

    /**
     * External search engine for api.
     */

    /**
     * Add a button to automap the closest field name for the api mapping.
     */
    $('#metadata')
        .before('<button type="button" id="api_mapping_auto" title="' + Omeka.jsTranslate('Try to map automatically the metadata and the properties that are not mapped yet with the fields of the index') + '">' + Omeka.jsTranslate('Automatic mapping of empty values') + '</button>')

    $('#api_mapping_auto').on('click', function(event) {
        event.preventDefault();
        $('#api_mapping_auto')
            .prop('disabled', true)
            .html(Omeka.jsTranslate('Processing…'));
        $('#metadata select:has(option[value=""]:selected)').each(function() {
            var term = $(this).prop('name').replace('form[' + $(this).closest('fieldset').prop('id') + '][', '').replace(']', '');
            var normTerm = term.replace(':', '_');
            var normTermU = term.replace(':', '_') + '_';
            $(this).find('> option').each(function() {
                var value = this.value;
                if (value === term || value === normTerm || value === normTermU) {
                    $(this).prop('selected', true);
                    $(this).parent().trigger('chosen:updated');
                    // Map first index.
                    return false;
                }
                // Separated in order to check full path first.
                if (value.startsWith(term) || value.startsWith(normTermU)) {
                    $(this).prop('selected', true);
                    $(this).parent().trigger('chosen:updated');
                    // Map first index.
                    return false;
                }
            });
        });
        $('#api_mapping_auto')
            .prop('disabled', false)
            .html(Omeka.jsTranslate('Automatic mapping of empty values'));
    });

});
