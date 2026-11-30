<?php declare(strict_types=1);

namespace AdvancedSearchTest\View;

use AdvancedSearch\FormAdapter\MainFormAdapter;
use AdvancedSearch\Query;
use AdvancedSearch\Response;
use AdvancedSearchTest\AdvancedSearchTestTrait;
use Omeka\Test\AbstractHttpControllerTestCase;

/**
 * The facets with a filter or paginated are loaded by batch, keeping the
 * checked values.
 *
 * @group view
 * @group facet
 */
class FacetLazyTest extends AbstractHttpControllerTestCase
{
    use AdvancedSearchTestTrait;

    /**
     * @var \AdvancedSearch\Api\Representation\SearchConfigRepresentation
     */
    protected $searchConfig;

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
        $this->searchConfig = $this->api()->create('search_configs', [
            'o:name' => 'Facets by batch',
            'o:slug' => 'facets-by-batch',
            'o:search_engine' => ['o:id' => $this->internalSearchEngine()->id()],
            'o:form_adapter' => 'main',
            'o:settings' => [
                'facet' => [
                    'mode' => 'button',
                    // The refine field requires the route of the search page.
                    'display_refine' => false,
                    'facets' => [
                        'dcterms:subject' => ['field' => 'dcterms:subject', 'label' => 'Subject', 'type' => 'CheckboxFilter', 'limit' => 0, 'per_page' => 20, 'more' => 5],
                        'dcterms:creator' => ['field' => 'dcterms:creator', 'label' => 'Creator', 'type' => 'CheckboxFilter', 'limit' => 500],
                        'dcterms:type' => ['field' => 'dcterms:type', 'label' => 'Type', 'type' => 'Checkbox', 'limit' => 50],
                        'dcterms:format' => ['field' => 'dcterms:format', 'label' => 'Format', 'type' => 'Checkbox', 'paginate' => true, 'per_page' => 15],
                        'dcterms:language' => ['field' => 'dcterms:language', 'label' => 'Language', 'type' => 'Tree', 'paginate' => true, 'per_page' => 15],
                    ],
                ],
            ],
        ])->getContent();
    }

    public function tearDown(): void
    {
        $this->api()->delete('search_configs', $this->searchConfig->id());
        $this->logout();
        parent::tearDown();
    }

    public function testPageQueriesTheConfiguredLimits(): void
    {
        // A theme may override the templates, so the page keeps all values.
        $facets = $this->queriedFacets(null);
        $this->assertSame(0, $facets['dcterms:subject']['limit']);
        $this->assertSame(500, $facets['dcterms:creator']['limit']);
        $this->assertSame(50, $facets['dcterms:type']['limit']);
    }

    public function testBatchQueriesOnlyItsFacetWithinTheMaximum(): void
    {
        $facets = $this->queriedFacets(['name' => 'dcterms:creator', 'limit' => 0]);
        $this->assertSame(['dcterms:creator'], array_keys($facets));
        $this->assertSame(500, $facets['dcterms:creator']['limit']);

        $facets = $this->queriedFacets(['name' => 'dcterms:creator', 'limit' => 201]);
        $this->assertSame(201, $facets['dcterms:creator']['limit']);

        $facets = $this->queriedFacets(['name' => 'dcterms:subject', 'limit' => 0]);
        $this->assertSame(0, $facets['dcterms:subject']['limit']);
    }

    public function testFacetsLoadedByBatch(): void
    {
        $facets = $this->searchConfig->subSetting('facet', 'facets');
        $this->assertTrue(MainFormAdapter::isFacetLoadedByBatch($facets['dcterms:subject']));
        $this->assertTrue(MainFormAdapter::isFacetLoadedByBatch($facets['dcterms:format']));
        $this->assertFalse(MainFormAdapter::isFacetLoadedByBatch($facets['dcterms:type']));
        $this->assertFalse(MainFormAdapter::isFacetLoadedByBatch($facets['dcterms:language']));
        // The batch is a multiple of the step or of the page.
        $this->assertSame(100, MainFormAdapter::facetBatchSize($facets['dcterms:subject']));
        $this->assertSame(105, MainFormAdapter::facetBatchSize($facets['dcterms:format']));
        $this->assertSame(100, MainFormAdapter::facetBatchSize($facets['dcterms:creator']));
    }

    public function testCheckedValueOutsideTheBatchIsKept(): void
    {
        $element = $this->renderFacet('dcterms:subject', 101);
        $this->assertStringContainsString('data-has-more="1"', $element);
        $this->assertStringContainsString('data-offset="100"', $element);
        $this->assertStringContainsString('data-step="5"', $element);
        $this->assertStringContainsString('data-paginate="0"', $element);
        $this->assertStringContainsString('facet-batch-more', $element);
        $this->assertSame(101, substr_count($element, '<li class="facet-item'));
        // The state "checked" comes from the arguments of the request, missing
        // without controller, so the presence of the value is checked.
        $this->assertMatchesRegularExpression('~value="Rare(&#x20;| )value"~', $element);
        $this->assertStringNotContainsString('Value 101', $element);
    }

    public function testPaginatedFacetIsLoadedByBatch(): void
    {
        $element = $this->renderFacet('dcterms:format', 120);
        $this->assertStringContainsString('data-offset="105"', $element);
        $this->assertStringContainsString('data-step="15"', $element);
        $this->assertStringContainsString('data-paginate="1"', $element);
        $this->assertStringContainsString('facet-batch-pagination', $element);
        $this->assertStringNotContainsString('facet-see-more-or-less', $element);
        $this->assertSame(106, substr_count($element, '<li class="facet-item'));
    }

    /**
     * Render the list of facets from the element of the facet.
     */
    protected function renderFacet(string $name, int $total): string
    {
        $values = [];
        for ($i = 1; $i <= $total; ++$i) {
            $values[] = ['value' => sprintf('Value %03d', $i), 'count' => 1000 - $i];
        }
        $response = (new Response())
            ->setIsSuccess(true)
            ->setFacetCounts([$name => $values])
            ->setActiveFacets([$name => ['Rare value']]);

        $html = $this->getServiceLocator()->get('ViewRenderer')->partial('search/facets-list', [
            'site' => null,
            'searchConfig' => $this->searchConfig,
            'query' => new Query(),
            'response' => $response,
            'itemSet' => null,
        ]);

        // Only this facet has values, so it is the only one rendered.
        return substr($html, (int) strpos($html, 'id="facet-elements-'));
    }

    protected function queriedFacets(?array $facetBatch): array
    {
        /** @var \AdvancedSearch\FormAdapter\MainFormAdapter $formAdapter */
        $formAdapter = $this->searchConfig->formAdapter();
        $formAdapter->setFacetBatch($facetBatch);
        try {
            $response = $formAdapter->toResponse(['q' => 'test']);
        } finally {
            $formAdapter->setFacetBatch(null);
        }
        return $response->getQuery()->getFacets();
    }
}
