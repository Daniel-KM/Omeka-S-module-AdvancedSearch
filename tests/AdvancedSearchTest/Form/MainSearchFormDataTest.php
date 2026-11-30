<?php declare(strict_types=1);

namespace AdvancedSearchTest\Form;

use AdvancedSearchTest\AdvancedSearchTestTrait;
use Omeka\Test\AbstractHttpControllerTestCase;

/**
 * A hand-written url may set a scalar where the form expects a list.
 *
 * @group form
 */
class MainSearchFormDataTest extends AbstractHttpControllerTestCase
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
            'o:name' => 'Scalar data',
            'o:slug' => 'scalar-data',
            'o:search_engine' => ['o:id' => $this->internalSearchEngine()->id()],
            'o:form_adapter' => 'main',
            'o:settings' => [
                'form' => [
                    'filters' => [
                        'advanced' => [
                            'field' => 'advanced',
                            'label' => 'Advanced',
                            'type' => 'Advanced',
                            'options' => [
                                'default_number' => 1,
                                'max_number' => 3,
                                'fields' => [
                                    'dcterms:title' => ['value' => 'dcterms:title', 'label' => 'Title'],
                                ],
                            ],
                        ],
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

    /**
     * @dataProvider scalarDataProvider
     */
    public function testScalarDataOfCollectionIsIgnored(array $data): void
    {
        $form = $this->searchConfig->form();
        $this->assertTrue($form->has('filter'));
        $form->setData($data)->prepare();
        $this->assertIsArray($form->get('filter')->getValue() ?? []);
    }

    public function testScalarFacetsAreNormalized(): void
    {
        $formAdapter = $this->searchConfig->formAdapter();
        $this->assertArrayNotHasKey('facet', $formAdapter->cleanRequest(['facet' => 'abc']));
        $this->assertSame(['facet' => ['dcterms:subject' => ['abc']]], $formAdapter->cleanRequest(['facet' => ['dcterms:subject' => 'abc']]));
        $this->assertTrue($formAdapter->toResponse(['facet' => ['dcterms:subject' => 'abc']])->isSuccess());
    }

    public function scalarDataProvider(): array
    {
        return [
            [['filter' => 'abc']],
            [['filter' => ['abc']]],
            [['filter' => [['field' => 'dcterms:title', 'type' => 'in', 'val' => 'abc'], 'abc']]],
        ];
    }
}
