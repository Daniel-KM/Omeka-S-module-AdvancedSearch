<?php declare(strict_types=1);

namespace AdvancedSearchTest\Stdlib;

use AdvancedSearchTest\AdvancedSearchTestTrait;
use Omeka\Test\AbstractHttpControllerTestCase;

/**
 * Sort by the values of a property according to their data type.
 *
 * @group stdlib
 */
class SortByValuesTest extends AbstractHttpControllerTestCase
{
    use AdvancedSearchTestTrait;

    /**
     * @var int[] Item ids by name.
     */
    protected $ids = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();

        $relation = $this->getServiceLocator()->get('Common\EasyMeta')->propertyId('dcterms:relation');
        $create = function (string $title, array $relations = []) use ($relation): int {
            $data = ['dcterms:title' => [['type' => 'literal', 'property_id' => 1, '@value' => $title]]];
            foreach ($relations as $value) {
                $data['dcterms:relation'][] = $value + ['property_id' => $relation];
            }
            $id = $this->api()->create('items', $data)->getContent()->id();
            $this->createdResources[] = ['type' => 'items', 'id' => $id];
            return $id;
        };

        $zebra = $create('Zebra');
        $apple = $create('Apple');
        $this->ids = [
            'linked_zebra' => $create('a', [['type' => 'resource:item', 'value_resource_id' => $zebra]]),
            'linked_apple' => $create('b', [['type' => 'resource:item', 'value_resource_id' => $apple]]),
            'literal_mango' => $create('c', [['type' => 'literal', '@value' => 'Mango']]),
            'uri_banana' => $create('d', [['type' => 'uri', '@id' => 'https://example.org/banana', 'o:label' => 'Banana']]),
            'empty' => $create('e'),
            'private_aardvark' => $create('f', [['type' => 'literal', '@value' => 'Aardvark', 'is_public' => false]]),
        ];
    }

    public function tearDown(): void
    {
        $this->loginAdmin();
        $this->cleanupResources();
        parent::tearDown();
    }

    protected function sortedNames(string $sortOrder): array
    {
        $ids = $this->api()->search('items', [
            'id' => array_values($this->ids),
            'sort_by' => 'dcterms:relation',
            'sort_order' => $sortOrder,
        ], ['returnScalar' => 'id'])->getContent();
        $names = array_flip($this->ids);
        return array_map(fn ($id) => $names[$id], array_values($ids));
    }

    public function testSortAscendingWithEmptyLast(): void
    {
        $this->assertSame(
            ['private_aardvark', 'linked_apple', 'uri_banana', 'literal_mango', 'linked_zebra', 'empty'],
            $this->sortedNames('asc')
        );
    }

    public function testSortDescendingWithEmptyLast(): void
    {
        $this->assertSame(
            ['linked_zebra', 'literal_mango', 'uri_banana', 'linked_apple', 'private_aardvark', 'empty'],
            $this->sortedNames('desc')
        );
    }

    public function testSortWithAlphabetAndIgnoredCharacters(): void
    {
        $services = $this->getServiceLocator();
        $searchResources = new \AdvancedSearch\Stdlib\SearchResources(
            $services->get('Omeka\Connection'),
            $services->get('Common\EasyMeta'),
            $services->get('Omeka\Logger'),
            [],
            ['dcterms:relation' => 'z m b a'],
            '[ ]'
        );
        $services->setAllowOverride(true);
        $services->setService('AdvancedSearch\SearchResources', $searchResources);

        // The letters out of the alphabet ("p" of Apple) are sorted first.
        $this->assertSame(
            ['linked_zebra', 'literal_mango', 'uri_banana', 'linked_apple', 'private_aardvark', 'empty'],
            $this->sortedNames('asc')
        );
    }

    public function testPrivateValuesAreSkippedForVisitors(): void
    {
        $this->logout();
        $names = $this->sortedNames('asc');
        $this->assertSame(['linked_apple', 'uri_banana', 'literal_mango', 'linked_zebra'], array_slice($names, 0, 4));
        $this->assertEqualsCanonicalizing(['empty', 'private_aardvark'], array_slice($names, 4));
    }
}
