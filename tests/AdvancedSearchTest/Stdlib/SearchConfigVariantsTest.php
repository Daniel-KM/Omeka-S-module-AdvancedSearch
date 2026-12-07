<?php declare(strict_types=1);

namespace AdvancedSearchTest\Stdlib;

use AdvancedSearch\Stdlib\SearchConfigVariants;
use PHPUnit\Framework\TestCase;

class SearchConfigVariantsTest extends TestCase
{
    protected function parent(): array
    {
        return [
            'results' => ['per_page' => 10, 'sort_list' => ['title asc' => 'Title', 'date desc' => 'Date']],
            'facet' => ['mode' => 'button', 'facets' => [
                'categorie' => ['field' => 'categorie', 'label' => 'Category', 'type' => 'Checkbox'],
                'datation' => ['field' => 'datation', 'label' => 'Date', 'type' => 'Checkbox'],
            ]],
        ];
    }

    public function testNotCustomizedOptionsFollowTheParent(): void
    {
        $old = $this->parent();
        $new = $old;
        $new['results']['per_page'] = 25;
        $new['facet']['facets']['categorie']['type'] = 'Select';
        $this->assertSame($new, SearchConfigVariants::propagate($old, $new, $old));
    }

    public function testCustomizedOptionsAreKept(): void
    {
        $old = $this->parent();
        $variant = $old;
        $variant['results']['per_page'] = 50;
        $variant['facet']['facets']['categorie']['label'] = 'Genre du titre';
        unset($variant['facet']['facets']['datation']);

        $new = $old;
        $new['results']['per_page'] = 25;
        $new['facet']['mode'] = 'link';
        $new['facet']['facets']['categorie']['type'] = 'Select';
        $new['facet']['facets']['technique'] = ['field' => 'technique', 'label' => 'Technique', 'type' => 'Checkbox'];

        $result = SearchConfigVariants::propagate($old, $new, $variant);
        $this->assertSame(50, $result['results']['per_page']);
        $this->assertSame('link', $result['facet']['mode']);
        $this->assertSame(['field' => 'categorie', 'label' => 'Genre du titre', 'type' => 'Select'], $result['facet']['facets']['categorie']);
        // A facet removed by the variant stays removed and a new facet of the
        // parent is not added to a customized selection.
        $this->assertSame(['categorie'], array_keys($result['facet']['facets']));
    }

    public function testNewOptionOfParentIsAdded(): void
    {
        $old = $this->parent();
        $variant = $old;
        $variant['results']['per_page'] = 50;
        $new = $old;
        $new['results']['pagination'] = true;
        $result = SearchConfigVariants::propagate($old, $new, $variant);
        $this->assertTrue($result['results']['pagination']);
    }

    public function testDifferences(): void
    {
        $parent = $this->parent();
        $variant = $parent;
        $variant['results']['per_page'] = 50;
        $variant['facet']['facets']['categorie']['label'] = 'Genre du titre';
        unset($variant['facet']['facets']['datation']);
        $this->assertEqualsCanonicalizing(
            ['results/per_page', 'facet/facets/categorie/label', 'facet/facets/datation'],
            SearchConfigVariants::differences($parent, $variant)
        );
    }

    public function testDifferencesIncludeTheOrderOfASelection(): void
    {
        $parent = $this->parent();
        $variant = $parent;
        $variant['facet']['facets'] = array_reverse($parent['facet']['facets'], true);
        $this->assertSame(['facet/facets'], SearchConfigVariants::differences($parent, $variant));

        // An added or removed item alone is not a change of order.
        $variant = $parent;
        $variant['facet']['facets']['nouvelle'] = ['field' => 'dcterms:type'];
        $this->assertSame(['facet/facets/nouvelle'], SearchConfigVariants::differences($parent, $variant));
    }

    public function testOrderOfParentIsPropagatedUnlessReorderedByVariant(): void
    {
        $old = $this->parent();
        $old['facet']['facets']['type'] = ['field' => 'type', 'label' => 'Type'];
        $new = $old;
        $new['facet']['facets'] = ['type' => $old['facet']['facets']['type']] + $old['facet']['facets'];

        // Customized label and an own item, but the same order.
        $variant = $old;
        $variant['facet']['facets']['categorie']['label'] = 'Genre';
        $variant['facet']['facets'] = array_slice($variant['facet']['facets'], 0, 1, true)
            + ['site' => ['field' => 'site_id']]
            + array_slice($variant['facet']['facets'], 1, null, true);
        $result = SearchConfigVariants::propagate($old, $new, $variant);
        $this->assertSame(['type', 'categorie', 'site', 'datation'], array_keys($result['facet']['facets']));
        $this->assertSame('Genre', $result['facet']['facets']['categorie']['label']);

        // Reordered by the variant: kept.
        $variant = $old;
        $variant['facet']['facets'] = array_reverse($old['facet']['facets'], true);
        $result = SearchConfigVariants::propagate($old, $new, $variant);
        $this->assertSame(['type', 'datation', 'categorie'], array_keys($result['facet']['facets']));
    }

    public function testAddItemOfParentAtItsPlace(): void
    {
        $parent = $this->parent();
        $parent['facet']['facets']['type'] = ['field' => 'type', 'label' => 'Type'];
        $variant = $parent;
        unset($variant['facet']['facets']['datation']);
        $variant = SearchConfigVariants::addItem($parent, $variant, 'facet/facets', 'datation');
        $this->assertSame(['categorie', 'datation', 'type'], array_keys($variant['facet']['facets']));
        $this->assertSame($parent['facet']['facets']['datation'], $variant['facet']['facets']['datation']);
        $this->assertSame($variant, SearchConfigVariants::addItem($parent, $variant, 'facet/facets', 'unknown'));
    }
}
